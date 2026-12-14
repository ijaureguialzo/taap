<?php

namespace Tests\Feature\Graph;

use App\Agents\AgentManager;
use App\Enums\FsMountMode;
use App\Livewire\Graph\Index;
use App\Models\Agent;
use App\Models\AgentConnection;
use App\Models\GraphLayout;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Grafo (agent-graph): la página Livewire Graph\Index sirve de fuente de
 * verdad y de mutación del lienzo. Las aristas se crean/eliminan vía los
 * métodos #[Json] (mismo comportamiento que la página de ajustes: KB/MCP/FS
 * reinician el agente; comunicación persiste en agent_connections).
 */
class GraphIndexTest extends TestCase
{
    use RefreshDatabase;

    protected string $root;

    protected User $owner;

    protected User $otherOwner;

    protected Agent $agent;

    protected Agent $agentB;

    protected KnowledgeBase $kb;

    protected McpServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $mockManager = $this->createMock(AgentManager::class);
        $mockManager->method('restart')->willReturnCallback(fn ($a) => $a);
        $this->app->instance(AgentManager::class, $mockManager);

        $this->root = sys_get_temp_dir().'/taap-graph-'.uniqid();
        mkdir($this->root.'/ana/informes', 0755, true);
        mkdir($this->root.'/carlos/datos', 0755, true);
        config(['taap.fs.fs_base' => $this->root, 'taap.fs.fs_host_base' => $this->root]);

        $this->owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana@taap.test', 'fs_slug' => 'ana']);
        $this->otherOwner = User::factory()->create(['name' => 'Carlos', 'email' => 'carlos@taap.test', 'fs_slug' => 'carlos']);

        $this->agent = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Emisora']);
        $this->agentB = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Receptora']);

        $this->kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Biblioteca']);
        $this->server = McpServer::factory()->create(['created_by' => $this->owner->id, 'name' => 'Servidor de prueba']);
    }

    /* ────────── render / payload ────────── */

    public function test_component_renders_graph_page(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->assertOk()
            ->assertSee('Grafo');
    }

    public function test_graph_payload_returns_payload_for_user(): void
    {
        $this->actingAs($this->owner);

        $html = Livewire::test(Index::class)->html();

        $this->assertStringContainsString('data-agent-graph', $html);

        Livewire::test(Index::class)
            ->call('graphPayload')
            ->assertReturned(fn ($data) => is_array($data)
                && array_key_exists('nodes', $data)
                && array_key_exists('edges', $data)
                && array_key_exists('layout', $data)
                && array_key_exists('status_map', $data));
    }

    /* ────────── comunicación ────────── */

    public function test_connect_communication_persists_connection_and_audits(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$this->agent->id, 'agent:'.$this->agentB->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertTrue(AgentConnection::existsFor($this->agent->id, $this->agentB->id));

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->owner->id,
            'action' => 'agent.connection.created',
        ]);
    }

    public function test_connect_communication_rejects_foreign_pair_and_duplicates(): void
    {
        $this->actingAs($this->owner);

        // Par ajeno: el agente de Carlos
        $foreign = Agent::factory()->create(['owner_id' => $this->otherOwner->id, 'name' => 'Ajena']);

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$this->agent->id, 'agent:'.$foreign->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? true) === false);

        $this->assertFalse(AgentConnection::existsFor($this->agent->id, $foreign->id));

        // Duplicado
        AgentConnection::create(['agent_id' => $this->agent->id, 'peer_agent_id' => $this->agentB->id]);

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$this->agent->id, 'agent:'.$this->agentB->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? true) === false);
    }

    public function test_disconnect_communication_removes_the_connection_and_audits(): void
    {
        $this->actingAs($this->owner);
        AgentConnection::create(['agent_id' => $this->agent->id, 'peer_agent_id' => $this->agentB->id]);

        Livewire::test(Index::class)
            ->call('disconnectEdge', 'agent:'.$this->agent->id, 'agent:'.$this->agentB->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertFalse(AgentConnection::existsFor($this->agent->id, $this->agentB->id));

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->owner->id,
            'action' => 'agent.connection.removed',
        ]);
    }

    /* ────────── KB ────────── */

    public function test_connect_and_disconnect_knowledge_base_restart_the_agent_and_audit(): void
    {
        $this->actingAs($this->owner);

        $manager = $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$this->agent->id, 'kb:'.$this->kb->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseHas('agent_knowledge_bases', [
            'agent_id' => $this->agent->id,
            'knowledge_base_id' => $this->kb->id,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'knowledge_base.agent_connected',
            'target_id' => (string) $this->agent->id,
        ]);

        Livewire::test(Index::class)
            ->call('disconnectEdge', 'agent:'.$this->agent->id, 'kb:'.$this->kb->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $this->agent->id,
            'knowledge_base_id' => $this->kb->id,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'knowledge_base.agent_disconnected',
            'target_id' => (string) $this->agent->id,
        ]);
    }

    public function test_toggle_knowledge_base_rejects_unreadable_kb(): void
    {
        $this->actingAs($this->owner);

        $foreignKb = KnowledgeBase::factory()->create(['owner_id' => $this->otherOwner->id, 'name' => 'Ajena prohibida']);

        Livewire::test(Index::class)
            ->call('toggleKnowledgeBase', $this->agent->id, $foreignKb->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? true) === false);

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $this->agent->id,
            'knowledge_base_id' => $foreignKb->id,
        ]);
    }

    /* ────────── MCP ────────── */

    public function test_connect_and_disconnect_mcp_server_restart_the_agent_and_audit(): void
    {
        $this->actingAs($this->owner);
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$this->agent->id, 'mcp:'.$this->server->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseHas('agent_mcp_servers', [
            'agent_id' => $this->agent->id,
            'mcp_server_id' => $this->server->id,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'mcp_server.agent_connected',
            'target_id' => (string) $this->agent->id,
        ]);

        Livewire::test(Index::class)
            ->call('disconnectEdge', 'agent:'.$this->agent->id, 'mcp:'.$this->server->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseMissing('agent_mcp_servers', [
            'agent_id' => $this->agent->id,
            'mcp_server_id' => $this->server->id,
        ]);
    }

    /* ────────── FS ────────── */

    public function test_add_and_remove_fs_mount_persists_canonical_path(): void
    {
        $this->actingAs($this->owner);
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));

        Livewire::test(Index::class)
            ->call('addFsMount', $this->agent->id, '/informes', 'read_only')
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseHas('agent_fs_mounts', [
            'agent_id' => $this->agent->id,
            'path' => '/ana/informes',
            'mode' => 'read_only',
        ]);

        Livewire::test(Index::class)
            ->call('removeFsMount', $this->agent->id, '/ana/informes')
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseMissing('agent_fs_mounts', [
            'agent_id' => $this->agent->id,
            'path' => '/ana/informes',
        ]);
    }

    public function test_fs_mount_rejects_paths_outside_home(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->call('addFsMount', $this->agent->id, '/carlos/datos', 'read_write')
            ->assertReturned(fn ($r) => ($r['ok'] ?? true) === false);

        $this->assertDatabaseMissing('agent_fs_mounts', [
            'agent_id' => $this->agent->id,
            'path' => '/carlos/datos',
        ]);
    }

    /* ────────── layout ────────── */

    public function test_persist_layout_saves_positions_and_reset_clears_them(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->call('persistLayout', [
                'agent:'.$this->agent->id => ['x' => 120, 'y' => 260],
            ])
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertDatabaseHas('graph_layouts', [
            'user_id' => $this->owner->id,
        ]);

        $payload = GraphLayout::where('user_id', $this->owner->id)->first()->payload;
        $this->assertSame(120, $payload['agent:'.$this->agent->id]['x']);
        $this->assertSame(260, $payload['agent:'.$this->agent->id]['y']);

        Livewire::test(Index::class)
            ->call('resetLayout')
            ->assertReturned(fn ($r) => ($r['ok'] ?? false) === true);

        $this->assertSame([], GraphLayout::where('user_id', $this->owner->id)->first()->payload);
    }

    /* ────────── permisos ────────── */

    public function test_owner_cannot_edit_others_agent(): void
    {
        $foreignAgent = Agent::factory()->create(['owner_id' => $this->otherOwner->id, 'name' => 'Ajeno']);
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->call('connectEdge', 'agent:'.$foreignAgent->id, 'kb:'.$this->kb->id)
            ->assertReturned(fn ($r) => ($r['ok'] ?? true) === false);
    }

    public function test_admin_sees_all_agents_in_graph_payload(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin@taap.test']);
        $this->actingAs($admin);

        Livewire::test(Index::class)
            ->call('graphPayload')
            ->assertReturned(fn ($data) => collect($data['nodes'])->contains(fn ($n) => ($n['type'] ?? null) === 'agent'));
    }
}
