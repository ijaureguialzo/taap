<?php

namespace App\Http\Controllers\Proxy;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Services\EmbeddingClient;
use App\Support\DockerClient;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Puerta MCP (design.md D7): un unico endpoint por agente que reenvia las
 * peticiones JSON-RPC al servidor MCP de destino segun ?server=<nombre>:
 *
 *   - tipo url  : HTTP POST directo a su URL (con sus headers/secrets)
 *   - tipo stdio: se ejecuta DENTRO del contenedor del agente (docker exec)
 *                 -> la aislacion de la red interna tambien cubre sus tools
 *
 * v1: protocolo request/response (sin canal SSE de notificaciones).
 */
class McpBridgeController extends Controller
{
    public function __construct(protected DockerClient $docker) {}

    public function __invoke(Request $request, Agent $agent): JsonResponse
    {
        $token = AgentToken::where('agent_id', $agent->id)->first();
        $bearer = $request->header('Authorization', '');
        if (! $token || ! str_starts_with($bearer, 'Bearer ') || ! hash_equals($token->token_hash, hash('sha256', substr($bearer, 7)))) {
            return $this->rpcError(null, -32000, 'token de agente inválido');
        }

        $serverName = (string) $request->query('server', '');

        // Servidor «base_conocimiento» (knowledge-bases D6): se resuelve
        // dentro del bridge (no es un servidor de catálogo). Todas las
        // herramientas operan sobre las bases de conocimiento conectadas al
        // agente.
        if ($serverName === 'base_conocimiento') {
            $body = $request->all();

            return new JsonResponse($this->handleKnowledgeBases($body, $agent), 200);
        }

        // Servidor «memoria» (agent-memory-and-communication D3): se
        // resuelve dentro del bridge (no es un servidor de catálogo ni se
        // renderiza en la imagen del agente). Todas las herramientas operan
        // sobre la memoria privada del propio agente.
        if ($serverName === 'memoria') {
            $body = $request->all();

            return new JsonResponse($this->handleMemory($body, $agent), 200);
        }

        $server = $agent->mcpServers()
            ->get()
            ->first(fn (McpServer $s) => $s->name === $serverName && $s->enabled);

        if (! $server) {
            return $this->rpcError($request->json('id'), -32000, "server MCP no asignado a este agente: {$serverName}");
        }

        $body = $request->all();

        try {
            $result = $server->type === 'stdio'
                ? $this->forwardStdio($agent, $server, $body)
                : $this->forwardUrl($server, $body);

            if ($result === null) {
                return $this->rpcError($body['id'] ?? null, -32000, 'sin respuesta del server MCP');
            }

            return new JsonResponse($result, 200);
        } catch (\Throwable $e) {
            Log::warning("MCP bridge {$agent->id}/{$serverName}: {$e->getMessage()}");

            return $this->rpcError($body['id'] ?? null, -32000, 'error en el server MCP: '.$e->getMessage());
        }
    }

    /**
     * Responde a las peticiones JSON-RPC del servidor «memoria» (recordar /
     * releer / olvidar) contra la memoria privada del agente. La respuesta
     * sigue el formato MCP v1 (tools/list + tools/call).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function handleMemory(array $body, Agent $agent): array
    {
        $id = $body['id'] ?? null;
        $method = (string) ($body['method'] ?? '');

        switch ($method) {
            case 'initialize':
                return $this->memoryOk($id, [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => new \stdClass],
                    'serverInfo' => ['name' => 'memoria', 'version' => '1.0.0'],
                ]);

            case 'tools/list':
                return $this->memoryOk($id, ['tools' => [
                    $this->memoryTool('recordar', 'Guarda un recuerdo en la memoria privada del agente. El texto no puede estar vacío.', ['texto' => 'string']),
                    $this->memoryTool('releer', 'Lista los recuerdos del agente (texto completo), opcionalmente filtrando por consulta.', ['consulta' => 'string']),
                    $this->memoryTool('olvidar', 'Borra un recuerdo del agente por su id.', ['id' => 'number']),
                ]]);

            case 'tools/call':
                $params = (array) ($body['params'] ?? []);
                $name = (string) ($params['name'] ?? '');
                $args = (array) ($params['arguments'] ?? []);

                return match ($name) {
                    'recordar' => $this->memoryRecordar($id, $args, $agent),
                    'releer' => $this->memoryReleer($id, $args, $agent),
                    'olvidar' => $this->memoryOlvidar($id, $args, $agent),
                    default => $this->memoryError($id, "herramienta desconocida: {$name}"),
                };

            default:
                // notificaciones (notifications/initialized) y otros: acknowledge sin contenido
                if ($id === null) {
                    return ['jsonrpc' => '2.0', 'id' => null, 'result' => new \stdClass];
                }

                return $this->memoryError($id, "método no soportado: {$method}");
        }
    }

    /**
     * Responde a las peticiones JSON-RPC del servidor «base_conocimiento»
     * (list_bases / consultar_base_conocimiento) contra las bases de
     * conocimiento conectadas al agente. La respuesta sigue el formato MCP v1.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function handleKnowledgeBases(array $body, Agent $agent): array
    {
        $id = $body['id'] ?? null;
        $method = (string) ($body['method'] ?? '');

        switch ($method) {
            case 'initialize':
                return $this->kbOk($id, [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => new \stdClass],
                    'serverInfo' => ['name' => 'base_conocimiento', 'version' => '1.0.0'],
                ]);

            case 'tools/list':
                return $this->kbOk($id, ['tools' => [
                    $this->kbTool('list_bases', 'Lista las bases de conocimiento conectadas a este agente (id, nombre, descripción).', []),
                    $this->kbTool('consultar_base_conocimiento', 'Consulta una base de conocimiento conectada: devuelve los chunks top-N ordenados por similitud coseno con la consulta.', ['base_id' => 'number', 'consulta' => 'string', 'n' => 'number']),
                ]]);

            case 'tools/call':
                $params = (array) ($body['params'] ?? []);
                $name = (string) ($params['name'] ?? '');
                $args = (array) ($params['arguments'] ?? []);

                return match ($name) {
                    'list_bases' => $this->kbListBases($id, $args, $agent),
                    'consultar_base_conocimiento' => $this->kbConsult($id, $args, $agent),
                    default => $this->kbError($id, "herramienta desconocida: {$name}"),
                };

            default:
                if ($id === null) {
                    return ['jsonrpc' => '2.0', 'id' => null, 'result' => new \stdClass];
                }

                return $this->kbError($id, "método no soportado: {$method}");
        }
    }

    /**
     * @param  array<string, string>  $fieldDocs
     * @return array<string, mixed>
     */
    protected function kbTool(string $name, string $description, array $fieldDocs): array
    {
        $properties = [];
        foreach ($fieldDocs as $field => $type) {
            $properties[$field] = ['type' => $type, 'description' => $field];
        }

        $required = array_keys($properties);

        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function kbListBases(mixed $id, array $args, Agent $agent): array
    {
        $kbes = $agent->knowledgeBases()->orderBy('name')->get();

        $lines = $kbes->map(fn (KnowledgeBase $kb) => '- #'.$kb->id.' '.$kb->name.($kb->description ? " — {$kb->description}" : ''))->all();
        $text = $lines === [] ? 'Sin bases de conocimiento conectadas.' : implode("\n", $lines);

        return $this->kbOk($id, [
            'content' => [['type' => 'text', 'text' => $text]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function kbConsult(mixed $id, array $args, Agent $agent): array
    {
        $baseId = (int) ($args['base_id'] ?? 0);
        $consulta = trim((string) ($args['consulta'] ?? $args['query'] ?? ''));
        $n = (int) ($args['n'] ?? 5);

        if ($baseId <= 0) {
            return $this->kbError($id, 'consultar_base_conocimiento requiere base_id (número)');
        }

        if ($consulta === '') {
            return $this->kbError($id, 'consultar_base_conocimiento requiere una consulta no vacía');
        }

        if ($n < 1) {
            $n = 1;
        }

        if ($n > 20) {
            $n = 20;
        }

        // Conexión obligatoria: la KB debe estar conectada a este agente
        $connection = $agent->knowledgeBaseConnections()->where('knowledge_base_id', $baseId)->first();
        if (! $connection) {
            return $this->kbError($id, 'base de conocimiento no conectada a este agente');
        }

        $embeddingInfo = $this->embeddingInfo();

        if (! $embeddingInfo) {
            return $this->kbError($id, 'sin modelo de embeddings configurado');
        }

        try {
            $queryEmbedding = app(EmbeddingClient::class)->embedBatch($embeddingInfo['provider'], $embeddingInfo['model'], [$consulta])[0] ?? null;
        } catch (\Throwable $e) {
            return $this->kbError($id, "no se pudo generar el embedding de la consulta: {$e->getMessage()}");
        }

        if (! is_array($queryEmbedding) || $queryEmbedding === []) {
            return $this->kbError($id, 'el modelo de embeddings no devolvió ningún vector');
        }

        // La búsqueda vectorial exige pgvector; sin él (p. ej. sqlite) no
        // hay vectores: devolvemos un error legible en vez de fingir un score.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $this->kbError($id, 'búsqueda vectorial no disponible (requiere postgres + pgvector)');
        }

        try {
            $rows = DB::table('knowledge_base_chunks as kc')
                ->join('knowledge_base_files as kbfile', 'kbfile.id', '=', 'kc.knowledge_base_file_id')
                ->where('kbfile.knowledge_base_id', $baseId)
                ->select('kc.ord', 'kc.content', 'kc.original_name', 'kc.mime')
                ->selectVectorDistance('kc.embedding', $queryEmbedding, 'distance')
                ->orderByVectorDistance('kc.embedding', $queryEmbedding)
                ->limit($n)
                ->get();
        } catch (\Throwable $e) {
            return $this->kbError($id, "la búsqueda falló: {$e->getMessage()}");
        }

        if ($rows->isEmpty()) {
            return $this->kbOk($id, [
                'content' => [['type' => 'text', 'text' => 'Sin resultados en la base de conocimiento.']],
            ]);
        }

        $lines = $rows->map(function ($row) {
            $distance = $row->distance !== null ? (float) $row->distance : null;
            $score = $distance !== null ? 1.0 - $distance : null;
            $scoreLabel = $score !== null ? sprintf('%.3f', $score) : '—';
            $content = mb_substr((string) $row->content, 0, 600);

            return sprintf("#%d (score: %s) [%s]\n%s", (int) $row->ord, $scoreLabel, (string) $row->original_name, $content);
        })->all();

        return $this->kbOk($id, [
            'content' => [['type' => 'text', 'text' => implode("\n\n", $lines)]],
        ]);
    }

    /**
     * @return array{provider: ModelProvider, model: Model}|null
     */
    protected function embeddingInfo(): ?array
    {
        $embeddingId = app(Settings::class)->embeddingModelId();

        if (! $embeddingId) {
            return null;
        }

        $model = Model::with('provider')->find($embeddingId);

        if (! $model || ! $model->isEmbedding() || ! $model->provider) {
            return null;
        }

        return ['provider' => $model->provider, 'model' => $model];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function kbOk(mixed $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    protected function kbError(mixed $id, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32000, 'message' => $message],
        ];
    }

    /**
     * @param  array<string, string>  $fieldDocs
     * @return array<string, mixed>
     */
    protected function memoryTool(string $name, string $description, array $fieldDocs): array
    {
        $properties = [];
        foreach ($fieldDocs as $field => $type) {
            $properties[$field] = ['type' => $type, 'description' => $field];
        }

        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => array_keys($properties),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function memoryRecordar(mixed $id, array $args, Agent $agent): array
    {
        $texto = trim((string) ($args['texto'] ?? $args['body'] ?? ''));
        if ($texto === '') {
            return $this->memoryError($id, 'recordar requiere un texto no vacío (campo "texto")');
        }

        $memory = $agent->memories()->create([
            'created_by' => 'agent',
            'author_agent_id' => $agent->id,
            'body' => $texto,
        ]);

        return $this->memoryOk($id, [
            'content' => [['type' => 'text', 'text' => "Recuerdo guardado (#{$memory->id})."]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function memoryReleer(mixed $id, array $args, Agent $agent): array
    {
        $consulta = trim((string) ($args['consulta'] ?? $args['query'] ?? ''));

        $items = $agent->memories()
            ->when($consulta !== '', fn ($q) => $q->where('body', 'like', "%{$consulta}%"))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $lines = $items->map(fn ($m) => "#{$m->id}: {$m->body}")->all();
        $text = $lines === [] ? 'Sin recuerdos que coincidan.' : implode("\n", $lines);

        return $this->memoryOk($id, [
            'content' => [['type' => 'text', 'text' => $text]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function memoryOlvidar(mixed $id, array $args, Agent $agent): array
    {
        $memoryId = (int) ($args['id'] ?? 0);
        if ($memoryId <= 0) {
            return $this->memoryError($id, 'olvidar requiere un id entero (campo "id")');
        }

        $memory = $agent->memories()->whereKey($memoryId)->first();
        if (! $memory) {
            return $this->memoryError($id, "recuerdo #{$memoryId} no encontrado");
        }

        $memory->delete();

        return $this->memoryOk($id, [
            'content' => [['type' => 'text', 'text' => "Recuerdo #{$memoryId} eliminado."]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function memoryOk(mixed $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    protected function memoryError(mixed $id, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32000, 'message' => $message],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    protected function forwardUrl(McpServer $server, array $body): ?array
    {
        if (! $server->url) {
            return null;
        }

        $headers = array_merge(['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'], (array) $server->headers);

        $response = Http::withHeaders($headers)
            ->timeout(120)
            ->post($server->url, $body);

        if (! $response->successful() && $response->status() !== 202) {
            throw new \RuntimeException('HTTP '.$response->status());
        }

        $text = trim($response->body());
        if ($text === '' || $text === 'null') {
            return null;
        }

        // Puede venir envuelto en SSE (data: {...})
        if (str_starts_with($text, 'data:')) {
            $text = substr($text, 5);
        }
        $text = trim(preg_replace('/^data:\s*/m', '', $text));

        return json_decode($text, true);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    protected function forwardStdio(Agent $agent, McpServer $server, array $body): ?array
    {
        if (! $server->command) {
            return null;
        }

        $args = ['exec', '-i'];
        foreach ((array) $server->env as $key => $value) {
            $args[] = '--env';
            $args[] = "{$key}=".$value;
        }

        $process = new Process(array_merge($args, [$agent->container_name, $server->command, ...((array) $server->args)]));
        $process->setTimeout(120);
        $process->setInput(json_encode($body)."\n");
        $process->run();

        $output = trim($process->getOutput());
        if ($output === '') {
            $error = trim($process->getErrorOutput());
            if ($error !== '') {
                throw new \RuntimeException($error);
            }

            return null;
        }

        // El server stdio responde JSON por linea; tomamos la ultima valida
        foreach (array_reverse(preg_split('/\R/', $output) ?: []) as $line) {
            if ($decoded = json_decode(trim($line), true)) {
                return $decoded;
            }
        }

        return null;
    }

    protected function rpcError(mixed $id, int $code, string $message): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], 200);
    }
}
