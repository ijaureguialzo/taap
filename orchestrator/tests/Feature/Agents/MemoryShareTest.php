<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\AgentMemory;
use App\Models\AgentToken;
use App\Models\User;
use App\Models\UserMemoryRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Compartir recuerdos (agent-memory-and-communication 2.4): el botón copia la
 * memoria del agente en la sala de lectura compartida del usuario; la sala es
 * de solo lectura (los demás caminos — MCP, EDICIÓN, etc. — no la escriben).
 */
class MemoryShareTest extends TestCase
{
    use RefreshDatabase;

    protected function fakeManager(): void
    {
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));
    }

    public function test_share_copies_memories_into_the_user_room_and_replaces_stale_rows(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);

        $m1 = $agent->memories()->create(['created_by' => 'user', 'body' => 'recuerdo uno']);
        $m2 = $agent->memories()->create(['created_by' => 'agent', 'author_agent_id' => $agent->id, 'body' => 'recuerdo dos']);

        // Fila previa obsoleta a reemplazar
        UserMemoryRoom::factory()->create(['user_id' => $owner->id, 'entry_agent_id' => $agent->id, 'entry_body' => 'recuerdo obsoleto']);

        $this->actingAs($owner);

        Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $agent])
            ->call('compartirMemoria')
            ->assertHasNoErrors();

        $rows = UserMemoryRoom::where('user_id', $owner->id)->where('entry_agent_id', $agent->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('recuerdo uno', $rows[0]->entry_body);
        $this->assertSame('recuerdo dos', $rows[1]->entry_body);
    }

    public function test_share_with_empty_memory_clears_the_room_rows(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $agent->memories()->create(['created_by' => 'user', 'body' => 'borrable']);

        $this->actingAs($owner);
        $component = Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $agent]);
        $component->call('compartirMemoria');
        $this->assertSame(1, UserMemoryRoom::where('entry_agent_id', $agent->id)->count());

        $agent->memories()->delete();
        $component->call('compartirMemoria');
        $this->assertSame(0, UserMemoryRoom::where('entry_agent_id', $agent->id)->count());
    }

    public function test_other_agents_room_is_untouched_by_sharing(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agentA = Agent::factory()->create(['owner_id' => $owner->id]);
        $agentB = Agent::factory()->create(['owner_id' => $owner->id]);

        $agentA->memories()->create(['created_by' => 'user', 'body' => 'memoria de A']);
        $agentB->memories()->create(['created_by' => 'user', 'body' => 'memoria de B']);
        UserMemoryRoom::factory()->create(['user_id' => $owner->id, 'entry_agent_id' => $agentB->id, 'entry_body' => 'recuerdo de B compartido']);

        $this->actingAs($owner);
        Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $agentA])
            ->call('compartirMemoria');

        $rowsB = UserMemoryRoom::where('entry_agent_id', $agentB->id)->get();
        $this->assertCount(1, $rowsB);
        $this->assertSame('recuerdo de B compartido', $rowsB->first()->entry_body);

        $rowsA = UserMemoryRoom::where('entry_agent_id', $agentA->id)->get();
        $this->assertCount(1, $rowsA);
        $this->assertSame('memoria de A', $rowsA->first()->entry_body);
    }

    public function test_room_stays_read_only_for_agents(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $agent->memories()->create(['created_by' => 'user', 'body' => 'recuerdo']);

        $this->actingAs($owner);
        Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $agent])
            ->call('compartirMemoria');

        $roomsBefore = UserMemoryRoom::where('user_id', $owner->id)->count();

        $token = AgentToken::issueFor($agent);
        $token->save();

        // Las herramientas MCP recordar/releer/olvidar NO escriben en la sala
        // (recordar/olvidar solo tocan agent_memories).
        $this->rpc($agent, $token->token, 'recordar', ['texto' => 'nuevo recuerdo'], 1);
        $this->rpc($agent, $token->token, 'releer', ['consulta' => ''], 2);
        $this->rpc($agent, $token->token, 'olvidar', ['id' => $agent->memories()->first()->id], 3);

        $this->assertSame($roomsBefore, UserMemoryRoom::where('user_id', $owner->id)->count(), 'la sala no recibe cambios desde los agentes');
        $this->assertSame('recuerdo', UserMemoryRoom::where('entry_agent_id', $agent->id)->first()->entry_body);
    }

    protected function rpc(Agent $agent, string $token, string $tool, array $args, int $id = 1)
    {
        return $this->postJson("/api/mcp/agents/{$agent->id}/bridge?server=memoria", [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $args],
        ], ['Authorization' => 'Bearer '.$token]);
    }
}
