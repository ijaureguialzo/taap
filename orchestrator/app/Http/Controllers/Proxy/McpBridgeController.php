<?php

namespace App\Http\Controllers\Proxy;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\McpServer;
use App\Support\DockerClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * @param  list<string>  $fieldDocs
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
