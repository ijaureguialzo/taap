<?php

namespace App\Services;

use App\Enums\FsMountMode;
use App\Models\Agent;
use App\Models\AgentConnection;
use App\Models\AgentFsMount;
use App\Models\AgentKnowledgeBase;
use App\Models\AgentMcpServer;
use App\Models\GraphLayout;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;

/**
 * Graph payload builder (agent-graph design D1/D3): construye el payload
 * que pinta el lienzo — nodos de agente/KB/MCP/FS y las aristas derivadas
 * del par de nodos (fuentes de verdad: agent_connections y las tablas pivot
 * agent_knowledge_bases / agent_mcp_servers / agent_fs_mounts).
 */
class GraphPayload
{
    public function __construct(private User $user) {}

    /**
     * @return array{
     *     nodes: list<array<string, mixed>>,
     *     edges: list<array<string, mixed>>,
     *     layout: array<string, array{x: float, y: float}>,
     *     can_write: bool,
     *     status_map: array<string, array{icon: string, label: string}>
     * }
     */
    public function build(): array
    {
        $user = $this->user;
        $isAdmin = $user->isAdmin();

        $agents = Agent::query()->visibleTo($user)->with(['model'])->orderBy('name')->get();
        $agentIds = $agents->pluck('id')->all();
        $agentById = $agents->keyBy('id');

        $kbs = KnowledgeBase::query()->orderBy('name')->get()
            ->filter(fn (KnowledgeBase $kb) => $kb->canReadFor($user))
            ->values();

        $servers = McpServer::query()
            ->when(! $isAdmin, fn ($q) => $q->where('created_by', $user->id))
            ->orderBy('name')
            ->get();

        $mounts = AgentFsMount::query()
            ->whereIn('agent_id', $agentIds)
            ->orderBy('path')
            ->get();

        $connections = AgentConnection::query()
            ->where(fn ($q) => $q->whereIn('agent_id', $agentIds)->orWhereIn('peer_agent_id', $agentIds))
            ->get();

        $nodes = [];

        // ── Nodos de agente ────────────────────────────────────────────
        foreach ($agents as $agent) {
            $nodes[] = [
                'id' => 'agent:'.$agent->id,
                'type' => 'agent',
                'label' => $agent->name,
                'agent_id' => $agent->id,
                'status' => $agent->status->value,
                'runtime' => $agent->runtime->value,
                'description' => $agent->description,
                'model_name' => $agent->model?->name,
            ];
        }

        // ── Nodos de KB (accesibles: lectura) ───────────────────────────
        foreach ($kbs as $kb) {
            $nodes[] = [
                'id' => 'kb:'.$kb->id,
                'type' => 'knowledge-base',
                'label' => $kb->name,
                'knowledge_base_id' => $kb->id,
                'description' => $kb->description,
            ];
        }

        // ── Nodos de servidor MCP (catálogo) ────────────────────────────
        foreach ($servers as $server) {
            $nodes[] = [
                'id' => 'mcp:'.$server->id,
                'type' => 'mcp-server',
                'label' => $server->name,
                'mcp_server_id' => $server->id,
                'transport' => $server->type,
                'enabled' => (bool) $server->enabled,
            ];
        }

        // ── Nodos de carpeta FS (una entrada por ruta) ──────────────────
        foreach ($mounts->pluck('path')->unique() as $path) {
            $nodes[] = [
                'id' => 'fs:'.$path,
                'type' => 'fs-folder',
                'label' => $this->folderLabel($path),
                'path' => $path,
            ];
        }

        // ── Aristas ─────────────────────────────────────────────────────
        $edges = [];

        // Comunicación (agent↔agent): visible entre agentes visibles.
        foreach ($connections as $connection) {
            $a = $connection->agent_id;
            $b = $connection->peer_agent_id;
            $agentA = $agentById->get($a);
            $agentB = $agentById->get($b);

            if (! $agentA || ! $agentB) {
                continue; // grafo global: ambos extremos deben ser visibles
            }

            // Design D7: la arista agent↔agent se edita solo sobre pares
            // del mismo propietario (el admin ve todas pero no edita pares
            // ajenos; la edición de MCP/KB/FS sí es administradora).
            $editable = $agentA->owner_id === $user->id && $agentB->owner_id === $user->id;

            $edges[] = [
                'id' => 'edge:comm:'.$a.'->'.$b,
                'source' => 'agent:'.$a,
                'target' => 'agent:'.$b,
                'type' => 'communication',
                'agent_id' => $a,
                'peer_agent_id' => $b,
                'editable' => $editable,
            ];
        }

        // knowledge-base: pivot agent_knowledge_bases
        $kbIds = $kbs->pluck('id')->all();
        $kbEdges = AgentKnowledgeBase::query()
            ->whereIn('agent_id', $agentIds)
            ->whereIn('knowledge_base_id', $kbIds)
            ->get();
        foreach ($kbEdges as $row) {
            $agent = $agentById->get((int) $row->agent_id);
            if (! $agent) {
                continue;
            }
            $edges[] = [
                'id' => 'edge:kb:'.$agent->id.'->'.$row->knowledge_base_id,
                'source' => 'agent:'.$agent->id,
                'target' => 'kb:'.$row->knowledge_base_id,
                'type' => 'knowledge-base',
                'agent_id' => $agent->id,
                'knowledge_base_id' => $row->knowledge_base_id,
                'editable' => $isAdmin || $agent->owner_id === $user->id,
            ];
        }

        // mcp-server: pivot agent_mcp_servers
        $mcpIds = $servers->pluck('id')->all();
        $mcpEdges = AgentMcpServer::query()
            ->whereIn('agent_id', $agentIds)
            ->whereIn('mcp_server_id', $mcpIds)
            ->get();
        foreach ($mcpEdges as $row) {
            $agent = $agentById->get((int) $row->agent_id);
            if (! $agent) {
                continue;
            }
            $edges[] = [
                'id' => 'edge:mcp:'.$agent->id.'->'.$row->mcp_server_id,
                'source' => 'agent:'.$agent->id,
                'target' => 'mcp:'.$row->mcp_server_id,
                'type' => 'mcp-server',
                'agent_id' => $agent->id,
                'mcp_server_id' => $row->mcp_server_id,
                'editable' => $isAdmin || $agent->owner_id === $user->id,
            ];
        }

        // fs-folder: pivot agent_fs_mounts (con modo)
        foreach ($mounts as $mount) {
            $agent = $agentById->get((int) $mount->agent_id);
            if (! $agent) {
                continue;
            }
            $mode = $mount->mode instanceof FsMountMode ? $mount->mode->value : (string) $mount->mode;
            $path = (string) $mount->path;
            $edges[] = [
                'id' => 'edge:fs:'.$agent->id.'->'.$path,
                'source' => 'agent:'.$agent->id,
                'target' => 'fs:'.$path,
                'type' => 'fs-folder',
                'mode' => $mode,
                'agent_id' => $agent->id,
                'path' => $path,
                'editable' => $isAdmin || $agent->owner_id === $user->id,
            ];
        }

        $payload = GraphLayout::query()
            ->where('user_id', $user->id)
            ->first();

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'layout' => $payload === null ? [] : $payload->payload,
            'can_write' => true,
            'status_map' => $this->statusMap(),
        ];
    }

    /**
     * Mapa de estado del agente para el badge en vivo (mismo mapa que el
     * badge del servidor, inyectado una sola vez por render).
     *
     * @return array<string, array{icon: string, label: string}>
     */
    private function statusMap(): array
    {
        $icons = [
            'starting' => 'arrow-repeat',
            'working' => 'lightning-charge',
            'waiting-approval' => 'hourglass-split',
            'error' => 'exclamation-octagon',
            'stopped' => 'stop-circle',
            'offline' => 'cloud-slash',
            'idle' => 'pause-circle',
        ];

        $map = [];
        foreach ($icons as $state => $icon) {
            $map[$state] = ['icon' => $icon, 'label' => __('status.'.$state)];
        }

        return $map;
    }

    private function folderLabel(string $path): string
    {
        $parts = array_values(array_filter(explode('/', $path), fn ($p) => $p !== ''));

        return $parts === [] ? $path : ($parts[count($parts) - 1] ?: $path);
    }
}
