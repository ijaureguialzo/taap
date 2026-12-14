<?php

namespace Tests\Unit;

use App\Enums\AgentStatus;
use App\Enums\FsMountMode;
use App\Models\Agent;
use App\Models\AgentConnection;
use App\Models\AgentFsMount;
use App\Models\GraphLayout;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;
use App\Services\GraphPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GraphPayload (agent-graph design D1/D3): grafo global por visibilidad +
 * nodos accesibles + aristas derivadas de las tablas pivot.
 */
class GraphPayloadTest extends TestCase
{
    use RefreshDatabase;

    protected function fixture(): array
    {
        $owner = User::factory()->create();
        $agentA = Agent::factory()->create(['owner_id' => $owner->id, 'name' => 'Agente A']);
        $agentB = Agent::factory()->create(['owner_id' => $owner->id, 'name' => 'Agente B', 'status' => AgentStatus::Working]);
        $foreignAgent = Agent::factory()->create(['owner_id' => User::factory()->create()->id, 'name' => 'Agente ajena']);

        $ownKb = KnowledgeBase::factory()->create(['owner_id' => $owner->id, 'name' => 'KB propia']);
        $foreignKb = KnowledgeBase::factory()->create(['owner_id' => User::factory()->create()->id, 'name' => 'KB ajena']);

        $ownServer = McpServer::factory()->create(['created_by' => $owner->id, 'name' => 'Servidora propia']);
        $foreignServer = McpServer::factory()->create(['created_by' => User::factory()->create()->id, 'name' => 'Servidora ajena']);

        $agentA->knowledgeBaseConnections()->create(['knowledge_base_id' => $ownKb->id]);
        $agentB->knowledgeBaseConnections()->create(['knowledge_base_id' => $ownKb->id]);
        $agentA->mcpServers()->sync([$ownServer->id]);

        $agentA->fsMounts()->create(['path' => '/ana/informe', 'mode' => FsMountMode::ReadOnly]);
        $agentB->fsMounts()->create(['path' => '/ana/otro', 'mode' => FsMountMode::ReadWrite]);

        AgentConnection::create(['agent_id' => $agentA->id, 'peer_agent_id' => $agentB->id]);

        GraphLayout::factory()->create([
            'user_id' => $owner->id,
            'payload' => ['agent:'.$agentA->id => ['x' => 120, 'y' => 260]],
        ]);

        return [
            'owner' => $owner,
            'agentA' => $agentA,
            'agentB' => $agentB,
            'foreignAgent' => $foreignAgent,
            'ownKb' => $ownKb,
            'foreignKb' => $foreignKb,
            'ownServer' => $ownServer,
            'foreignServer' => $foreignServer,
        ];
    }

    public function test_payload_contains_visible_nodes_edges_and_state(): void
    {
        $f = $this->fixture();

        $payload = (new GraphPayload($f['owner']))->build();

        $nodeIds = collect($payload['nodes'])->pluck('id')->all();
        $this->assertContains('agent:'.$f['agentA']->id, $nodeIds);
        $this->assertContains('agent:'.$f['agentB']->id, $nodeIds);
        $this->assertNotContains('agent:'.$f['foreignAgent']->id, $nodeIds);

        $this->assertContains('kb:'.$f['ownKb']->id, $nodeIds);
        $this->assertNotContains('kb:'.$f['foreignKb']->id, $nodeIds);

        $this->assertContains('mcp:'.$f['ownServer']->id, $nodeIds);
        $this->assertNotContains('mcp:'.$f['foreignServer']->id, $nodeIds);

        $this->assertContains('fs:/ana/informe', $nodeIds);
        $this->assertContains('fs:/ana/otro', $nodeIds);

        $edgeMap = collect($payload['edges'])->mapWithKeys(fn ($e) => [$e['id'] => $e]);

        $comm = $edgeMap->get('edge:comm:'.$f['agentA']->id.'->'.$f['agentB']->id);
        $this->assertNotNull($comm);
        $this->assertSame('communication', $comm['type']);
        $this->assertTrue($comm['editable']);

        $kbEdge = $edgeMap->filter(fn ($e) => $e['type'] === 'knowledge-base');
        $this->assertCount(2, $kbEdge);

        $mcpEdge = $edgeMap->filter(fn ($e) => $e['type'] === 'mcp-server');
        $this->assertCount(1, $mcpEdge);
        $this->assertSame($f['ownServer']->id, $mcpEdge->first()['mcp_server_id']);

        $fsEdge = $edgeMap->filter(fn ($e) => $e['type'] === 'fs-folder');
        $this->assertCount(2, $fsEdge);
        $this->assertSame('read_only', $fsEdge->firstWhere('path', '/ana/informe')['mode']);
        $this->assertSame('read_write', $fsEdge->firstWhere('path', '/ana/otro')['mode']);

        $this->assertSame(['agent:'.$f['agentA']->id => ['x' => 120, 'y' => 260]], $payload['layout']);
        $this->assertTrue($payload['can_write']);

        $agentBNode = collect($payload['nodes'])->firstWhere('id', 'agent:'.$f['agentB']->id);
        $this->assertSame('working', $agentBNode['status']);

        $statusMap = $payload['status_map'];
        foreach (['idle', 'working', 'error', 'offline', 'starting', 'waiting-approval', 'stopped'] as $s) {
            $this->assertArrayHasKey($s, $statusMap);
        }
    }

    public function test_payload_shows_all_nodes_for_admin_and_marks_own_edges_editable(): void
    {
        $f = $this->fixture();
        $admin = User::factory()->admin()->create();
        $adminAgent = Agent::factory()->create(['owner_id' => $admin->id, 'name' => 'Admin A']);
        $adminAgent2 = Agent::factory()->create(['owner_id' => $admin->id, 'name' => 'Admin B']);
        AgentConnection::create(['agent_id' => $adminAgent->id, 'peer_agent_id' => $adminAgent2->id]);

        $payload = (new GraphPayload($admin))->build();

        $nodeIds = collect($payload['nodes'])->pluck('id')->all();
        $this->assertContains('agent:'.$f['foreignAgent']->id, $nodeIds);
        $this->assertContains('kb:'.$f['foreignKb']->id, $nodeIds);
        $this->assertContains('mcp:'.$f['foreignServer']->id, $nodeIds);

        $commEdges = collect($payload['edges'])->filter(fn ($e) => $e['type'] === 'communication');

        $ownEdge = $commEdges->firstWhere('agent_id', $adminAgent->id);
        $this->assertNotNull($ownEdge);
        $this->assertTrue($ownEdge['editable'], 'la arista entre los agentes del admin es editable');

        $foreignEdge = $commEdges->firstWhere('agent_id', $f['agentA']->id);
        $this->assertNotNull($foreignEdge);
        $this->assertFalse($foreignEdge['editable'], 'el admin no edita la arista de otro propietario (design D7)');
    }

    public function test_payload_returns_empty_edges_when_nothing_is_connected(): void
    {
        $owner = User::factory()->create();
        Agent::factory()->create(['owner_id' => $owner->id, 'name' => 'Solo']);

        $payload = (new GraphPayload($owner))->build();

        $this->assertSame([], $payload['edges']);
        $this->assertCount(1, $payload['nodes']);
        $this->assertSame([], $payload['layout']);
    }
}
