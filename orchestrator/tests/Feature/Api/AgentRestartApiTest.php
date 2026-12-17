<?php

namespace Tests\Feature\Api;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Contrato de restart (agent-restart-realtime): `POST /agents/{id}/restart`
 * reinicia el contenedor y devuelve el agente con el estado «starting».
 */
class AgentRestartApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('restart')->willReturnCallback(function (Agent $agent) {
            $agent->forceFill(['status' => AgentStatus::Starting, 'started_at' => now()])->save();

            return $agent;
        });
        $this->app->instance(AgentManager::class, $manager);

        Queue::fake();
        $this->app->instance(EgressSync::class, $this->createMock(EgressSync::class));

        $this->user = User::factory()->create();
        $this->actingAs($this->user, 'sanctum');

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
        ]);
    }

    public function test_restart_returns_agent_with_starting_status(): void
    {
        $response = $this->postJson('/api/v1/agents/'.$this->agent->id.'/restart');

        $response->assertOk()->assertJsonPath('agent.status', 'starting');
    }
}
