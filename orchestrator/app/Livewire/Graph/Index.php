<?php

namespace App\Livewire\Graph;

use App\Agents\AgentManager;
use App\Enums\FsMountMode;
use App\Models\Agent;
use App\Models\AgentConnection;
use App\Models\GraphLayout;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FileSystemException;
use App\Services\FilesystemService;
use App\Services\GraphPayload;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Json;
use Livewire\Component;

/**
 * Grafo de agentes (agent-graph): página Livewire que sirve de fuente de
 * verdad (render()) y de mutación del editor del lienzo (design D1/D2/D3).
 *
 * El lienzo (Vue) llama a estos métodos con `$wire.call(...)`; todos los
 * métodos públicos son `#[Json]` para que la respuesta lleve el payload
 * completo (no hay re-render de la vista: el canvas se refresca desde el
 * servidor, no desde estado local).
 *
 * Las conexiones reutilizan las tablas y el comportamiento del ajustes del
 * agente: KB/MCP/FS reinician el agente y disparan los mismos eventos de
 * auditoría; las aristas de comunicación persisten en `agent_connections`.
 */
class Index extends Component
{
    /* ──────────────────────────────────────────────────────────── */
    /* Lectura */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Payload completo del grafo para el usuario actual.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function graphPayload(): array
    {
        return (new GraphPayload(Auth::user()))->build();
    }

    /* ──────────────────────────────────────────────────────────── */
    /* Layouts (drag + persist + reset) */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Persiste el payload del layout del usuario (drag en el lienzo).
     *
     * @param  array<string, array{x: float, y: float}>  $layout
     * @return array<string, mixed>
     */
    #[Json]
    public function persistLayout(array $layout = []): array
    {
        $user = Auth::user();

        $layout = collect($layout)
            ->mapWithKeys(function ($pos, $nodeId) {
                if (! is_string($nodeId) || ! is_array($pos)) {
                    return [];
                }
                $x = isset($pos['x']) ? (float) $pos['x'] : null;
                $y = isset($pos['y']) ? (float) $pos['y'] : null;
                if ($x === null || $y === null || ! is_finite($x) || ! is_finite($y)) {
                    return [];
                }

                return [$nodeId => ['x' => $x, 'y' => $y]];
            })
            ->all();

        GraphLayout::updateOrCreate(
            ['user_id' => $user->id],
            ['payload' => $layout, 'updated_at' => now()],
        );

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * Reset del layout: vacía el payload persistido.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function resetLayout(): array
    {
        $user = Auth::user();

        GraphLayout::updateOrCreate(
            ['user_id' => $user->id],
            ['payload' => [], 'updated_at' => now()],
        );

        return $this->ok((new GraphPayload($user))->build());
    }

    /* ──────────────────────────────────────────────────────────── */
    /* Creación y borrado de aristas desde el lienzo */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Crea una conexión entre dos nodos (comunicación o recurso).
     * Devuelve {ok:true, payload} o {ok:false, error, payload}.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function connectEdge(string $sourceId, string $targetId): array
    {
        $user = Auth::user();
        [$agentNode, $resourceNode] = $this->resolvePair($sourceId, $targetId);

        if (! $agentNode) {
            return $this->fail('El par no es admisible: se requiere un agente del otro lado.');
        }

        $agent = Agent::find($agentNode['id']);
        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        // Comunicación agent↔agent
        if ($resourceNode['type'] === 'agent') {
            $peer = Agent::find($resourceNode['id']);
            if (! $peer) {
                return $this->fail('El otro agente no existe.');
            }
            if ($peer->id === $agent->id) {
                return $this->fail('No puedes conectar un agente consigo mismo.');
            }
            if ($agent->owner_id !== $peer->owner_id) {
                return $this->fail('Solo puedes conectar agentes de tu propia propiedad.');
            }
            if (AgentConnection::existsFor($agent->id, $peer->id)) {
                return $this->fail('Los agentes ya están conectados.');
            }

            DB::transaction(function () use ($user, $agent, $peer) {
                AgentConnection::create([
                    'agent_id' => $agent->id,
                    'peer_agent_id' => $peer->id,
                    'created_at' => now(),
                ]);

                $this->audit($user, 'agent.connection.created', $agent->id, $peer->id);
            });

            return $this->ok((new GraphPayload($user))->build());
        }

        // KB
        if ($resourceNode['type'] === 'knowledge-base') {
            return $this->connectKnowledgeBase($user, $agent, (int) $resourceNode['id']);
        }

        // MCP
        if ($resourceNode['type'] === 'mcp-server') {
            return $this->connectMcpServer($user, $agent, (int) $resourceNode['id']);
        }

        // FS (la arista agent↔carpeta se crea con modo read_write)
        if ($resourceNode['type'] === 'fs-folder') {
            return $this->connectFsFolder($user, $agent, $resourceNode['id'], 'read_write');
        }

        return $this->fail('Tipo de conexión no admisible.');
    }

    /**
     * Elimina una arista del lienzo (comunicación o recurso).
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function disconnectEdge(string $sourceId, string $targetId): array
    {
        $user = Auth::user();
        [$agentNode, $resourceNode] = $this->resolvePair($sourceId, $targetId);

        if (! $agentNode) {
            return $this->fail('El par no es admisible: se requiere un agente del otro lado.');
        }

        $agent = Agent::find($agentNode['id']);
        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        // Comunicación agent↔agent
        if ($resourceNode['type'] === 'agent') {
            $peer = Agent::find($resourceNode['id']);
            if (! $peer) {
                return $this->fail('El otro agente no existe.');
            }
            if ($agent->owner_id !== $peer->owner_id) {
                return $this->fail('Solo puedes desconectar pares de tu propia propiedad.');
            }
            if (! AgentConnection::existsFor($agent->id, $peer->id)) {
                return $this->fail('Los agentes no están conectados.');
            }

            DB::transaction(function () use ($user, $agent, $peer) {
                AgentConnection::where(function ($q) use ($agent, $peer) {
                    $q->where('agent_id', $agent->id)->where('peer_agent_id', $peer->id)
                        ->orWhere('agent_id', $peer->id)->where('peer_agent_id', $agent->id);
                })->delete();

                $this->audit($user, 'agent.connection.removed', $agent->id, $peer->id);
            });

            return $this->ok((new GraphPayload($user))->build());
        }

        if ($resourceNode['type'] === 'knowledge-base') {
            return $this->disconnectKnowledgeBase($user, $agent, (int) $resourceNode['id']);
        }

        if ($resourceNode['type'] === 'mcp-server') {
            return $this->disconnectMcpServer($user, $agent, (int) $resourceNode['id']);
        }

        if ($resourceNode['type'] === 'fs-folder') {
            return $this->disconnectFsFolder($user, $agent, $resourceNode['id']);
        }

        return $this->fail('Tipo de conexión no admisible.');
    }

    /* ──────────────────────────────────────────────────────────── */
    /* Panel de agente: KB / MCP / FS */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Alterna la conexión de una base de conocimiento con el agente.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function toggleKnowledgeBase(int $agentId, int $knowledgeBaseId): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);

        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        $kb = KnowledgeBase::find($knowledgeBaseId);
        if (! $kb) {
            return $this->fail('La base de conocimiento no existe.');
        }
        if (! $kb->canReadFor($user)) {
            return $this->fail('No tienes acceso a esta base de conocimiento.');
        }

        if ($agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->exists()) {
            return $this->disconnectKnowledgeBase($user, $agent, $kb->id);
        }

        return $this->connectKnowledgeBase($user, $agent, $kb->id);
    }

    /**
     * Alterna la conexión de un servidor MCP con el agente.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function toggleMcpServer(int $agentId, int $mcpServerId): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);

        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        $server = McpServer::find($mcpServerId);
        if (! $server) {
            return $this->fail('El servidor MCP no existe.');
        }

        if ($agent->mcpServers()->whereKey($server->id)->exists()) {
            return $this->disconnectMcpServer($user, $agent, $server->id);
        }

        return $this->connectMcpServer($user, $agent, $server->id);
    }

    /**
     * Alterna la comunicación entre dos agentes.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function toggleCommunication(int $agentId, int $peerAgentId): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);
        $peer = Agent::find($peerAgentId);

        if (! $agent || ! $peer) {
            return $this->fail('Agente no encontrado.');
        }
        if ($agent->owner_id !== $peer->owner_id) {
            return $this->fail('Solo puedes conectar agentes de tu propia propiedad.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        if (AgentConnection::existsFor($agent->id, $peer->id)) {
            return $this->disconnectEdge('agent:'.$agent->id, 'agent:'.$peer->id);
        }

        return $this->connectEdge('agent:'.$agent->id, 'agent:'.$peer->id);
    }

    /* ──────────────────────────────────────────────────────────── */
    /* FS (panel) */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Añade (o actualiza) una carpeta del FS al agente; reinicia el agente.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function addFsMount(int $agentId, ?string $path = null, ?string $mode = null): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);

        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        $input = trim((string) $path);
        if ($input === '') {
            return $this->fail(__('agents.fs_path_required'));
        }

        try {
            $mode = FsMountMode::from($mode ?: 'read_write')->value;
        } catch (\Throwable) {
            return $this->fail('Modo de montaje inválido.');
        }

        try {
            $physical = app(FilesystemService::class)->resolve($user, $input);
        } catch (FileSystemException $e) {
            return $this->fail($user->isAdmin() ? $e->getMessage() : __('agents.fs_outside_home'));
        }

        if (! is_dir($physical)) {
            return $this->fail(__('agents.fs_not_dir'));
        }

        $canonical = $this->canonicalMountPath($user, $input);

        $agent->fsMounts()->updateOrCreate(
            ['path' => $canonical],
            ['mode' => $mode],
        );

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * Cambia el modo de un montaje del agente.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function updateFsMode(int $agentId, string $path, string $mode): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);

        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        try {
            $modeValue = FsMountMode::from($mode);
        } catch (\Throwable) {
            return $this->fail('Modo de montaje inválido.');
        }

        $mount = $agent->fsMounts()->where('path', $path)->first();
        if (! $mount) {
            return $this->fail('El montaje no existe.');
        }

        $mount->mode = $modeValue;
        $mount->save();

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * Elimina el montaje del agente.
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function removeFsMount(int $agentId, string $path): array
    {
        $user = Auth::user();
        $agent = Agent::find($agentId);

        if (! $agent) {
            return $this->fail('El agente no existe.');
        }
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            return $this->fail('No tienes acceso a este agente.');
        }

        $agent->fsMounts()->where('path', $path)->delete();

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * Lista los directorios del picker (notación virtual del sujeto).
     *
     * @return array<string, mixed>
     */
    #[Json]
    public function fsBrowseEntries(string $dir): array
    {
        $user = Auth::user();

        try {
            $listing = app(FilesystemService::class)->list($user, $dir === '' ? '/' : $dir);

            return [
                'ok' => true,
                'path' => $listing['path'],
                'entries' => array_values(array_filter(
                    $listing['entries'],
                    fn (array $e) => ($e['type'] ?? '') === 'dir',
                )),
            ];
        } catch (FileSystemException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /* ──────────────────────────────────────────────────────────── */
    /* Render */
    /* ──────────────────────────────────────────────────────────── */

    public function render(): View
    {
        return view('livewire.graph.index', [
            'payload' => (new GraphPayload(Auth::user()))->build(),
        ]);
    }

    /* ──────────────────────────────────────────────────────────── */
    /* Internals */
    /* ──────────────────────────────────────────────────────────── */

    /**
     * Resuelve el par (agente, recurso) del lienzo: el agente es siempre
     * "de un lado". Devuelve [agente, recurso] o [null, null].
     *
     * @return array{0: array{type: 'agent', id: int}|null, 1: array{type: 'agent'|'knowledge-base'|'mcp-server', id: int}|array{type: 'fs-folder', id: string}|null}
     */
    protected function resolvePair(string $sourceId, string $targetId): array
    {
        $source = $this->parseNodeId($sourceId);
        $target = $this->parseNodeId($targetId);

        if (! $source || ! $target) {
            return [null, null];
        }

        if ($source['type'] === 'agent') {
            return [$source, $target];
        }
        if ($target['type'] === 'agent') {
            return [$target, $source];
        }

        return [null, null];
    }

    /**
     * @return array{type: 'agent'|'knowledge-base'|'mcp-server', id: int}|array{type: 'fs-folder', id: string}|null
     */
    protected function parseNodeId(string $nodeId): ?array
    {
        $colon = strpos($nodeId, ':');
        if ($colon === false) {
            return null;
        }

        $prefix = substr($nodeId, 0, $colon);
        $rest = substr($nodeId, $colon + 1);

        return match ($prefix) {
            'agent' => ['type' => 'agent', 'id' => (int) $rest],
            'kb' => ['type' => 'knowledge-base', 'id' => (int) $rest],
            'mcp' => ['type' => 'mcp-server', 'id' => (int) $rest],
            'fs' => ['type' => 'fs-folder', 'id' => $rest],
            default => null,
        };
    }

    /**
     * @param  User  $user
     */
    protected function audit($user, string $action, int $agentId, ?int $peerAgentId): void
    {
        app(AuditLogger::class)->log($user, $action, 'agent', (string) $agentId, array_filter([
            'peer_agent_id' => $peerAgentId,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function ok(array $payload): array
    {
        return ['ok' => true, 'payload' => $payload];
    }

    /**
     * @return array<string, mixed>
     */
    protected function fail(string $message): array
    {
        return ['ok' => false, 'error' => $message, 'payload' => (new GraphPayload(Auth::user()))->build()];
    }

    protected function restartAgent(Agent $agent): void
    {
        try {
            app(AgentManager::class)->restart($agent->refresh());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function connectKnowledgeBase($user, Agent $agent, int $kbId): array
    {
        $kb = KnowledgeBase::find($kbId);
        if (! $kb) {
            return $this->fail('La base de conocimiento no existe.');
        }
        if (! $kb->canReadFor($user)) {
            return $this->fail('No tienes acceso a esta base de conocimiento.');
        }
        if ($agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->exists()) {
            return $this->fail('El agente ya está conectado a la KB.');
        }

        DB::transaction(function () use ($user, $agent, $kb) {
            $agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);

            app(AuditLogger::class)->log($user, 'knowledge_base.agent_connected', 'agent', (string) $agent->id, [
                'knowledge_base_id' => $kb->id,
            ]);
        });

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function disconnectKnowledgeBase($user, Agent $agent, int $kbId): array
    {
        $kb = KnowledgeBase::find($kbId);
        if (! $kb) {
            return $this->fail('La base de conocimiento no existe.');
        }
        $existing = $agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->first();
        if (! $existing) {
            return $this->fail('El agente no está conectado a la KB.');
        }

        DB::transaction(function () use ($user, $agent, $kb) {
            $agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->delete();

            app(AuditLogger::class)->log($user, 'knowledge_base.agent_disconnected', 'agent', (string) $agent->id, [
                'knowledge_base_id' => $kb->id,
            ]);
        });

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function connectMcpServer($user, Agent $agent, int $serverId): array
    {
        $server = McpServer::find($serverId);
        if (! $server) {
            return $this->fail('El servidor MCP no existe.');
        }
        if ($agent->mcpServers()->whereKey($server->id)->exists()) {
            return $this->fail('El agente ya está conectado al servidor MCP.');
        }

        DB::transaction(function () use ($user, $agent, $server) {
            $agent->mcpServers()->attach($server->id);

            app(AuditLogger::class)->log($user, 'mcp_server.agent_connected', 'agent', (string) $agent->id, [
                'mcp_server_id' => $server->id,
            ]);
        });

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function disconnectMcpServer($user, Agent $agent, int $serverId): array
    {
        $server = McpServer::find($serverId);
        if (! $server) {
            return $this->fail('El servidor MCP no existe.');
        }
        $existing = $agent->mcpServers()->whereKey($server->id)->exists();
        if (! $existing) {
            return $this->fail('El agente no está conectado al servidor MCP.');
        }

        DB::transaction(function () use ($user, $agent, $server) {
            $agent->mcpServers()->detach($server->id);

            app(AuditLogger::class)->log($user, 'mcp_server.agent_disconnected', 'agent', (string) $agent->id, [
                'mcp_server_id' => $server->id,
            ]);
        });

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * Crea el montaje en la carpeta canónica (ruta ya normalizada como
     * agent_fs_mounts.path). Modo por defecto read_write.
     */
    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function connectFsFolder($user, Agent $agent, string $path, string $mode): array
    {
        $base = app(FilesystemService::class)->base();
        $physical = rtrim($base, '/').'/'.ltrim($path, '/');

        if (! is_dir($physical)) {
            return $this->fail(__('agents.fs_not_dir'));
        }
        if ($agent->fsMounts()->where('path', $path)->exists()) {
            return $this->fail('El agente ya tiene esta carpeta montada.');
        }

        $agent->fsMounts()->create(['path' => $path, 'mode' => $mode]);

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * @param  User  $user
     * @return array<string, mixed>
     */
    protected function disconnectFsFolder($user, Agent $agent, string $path): array
    {
        $mount = $agent->fsMounts()->where('path', $path)->first();
        if (! $mount) {
            return $this->fail('El agente no tiene esta carpeta montada.');
        }

        $agent->fsMounts()->where('path', $path)->delete();

        $this->restartAgent($agent);

        return $this->ok((new GraphPayload($user))->build());
    }

    /**
     * La notación virtual del sujeto al path canónico desde la raíz /fs.
     */
    /**
     * @param  User  $user
     */
    protected function canonicalMountPath($user, string $virtual): string
    {
        $v = $virtual;
        if ($v !== '' && $v[0] !== '/' && ! str_starts_with($v, './')) {
            $v = '/'.$v;
        }
        $fromRoot = $user->isAdmin()
            ? $v
            : '/'.((string) $user->fs_slug).$v;
        $path = '/'.ltrim($fromRoot, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
