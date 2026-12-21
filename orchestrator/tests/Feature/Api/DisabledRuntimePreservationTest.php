<?php

namespace Tests\Feature\Api;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Comportamiento tras desactivar un runtime (configure-agent-runtime-
 * availability D2 / agent-lifecycle "Agentes existentes tras desactivar su
 * runtime"): listar, mostrar, chat, reiniciar y editar un agente existente
 * NO se ven alterados por la desactivación; solo los puntos de creación.
 */
class DisabledRuntimePreservationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('restart')->willReturnCallback(function (Agent $agent) {
            $agent->forceFill(['status' => AgentStatus::Starting])->save();

            return $agent;
        });
        $this->app->instance(AgentManager::class, $manager);

        Queue::fake();
        $this->app->instance(EgressSync::class, $this->createMock(EgressSync::class));

        $this->user = User::factory()->create();
        $this->actingAs($this->user, 'sanctum');

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-openai',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-openai',
            'name' => 'Modelo OpenAI',
        ]);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'model_id' => $model->id,
            'status' => AgentStatus::Idle,
        ]);

        app(Settings::class)->setDisabledRuntimeIds(['pi']);
    }

    public function test_agent_list_still_includes_the_agent(): void
    {
        $this->getJson('/api/v1/agents')
            ->assertOk()
            ->assertJsonFragment(['id' => $this->agent->id, 'runtime' => 'pi']);
    }

    public function test_agent_detail_and_chat_remain_available(): void
    {
        $this->getJson("/api/v1/agents/{$this->agent->id}")
            ->assertOk()
            ->assertJsonPath('agent.runtime', 'pi');

        $this->getJson("/api/v1/agents/{$this->agent->id}/messages")
            ->assertOk();
    }

    public function test_restart_still_works(): void
    {
        $this->postJson("/api/v1/agents/{$this->agent->id}/restart")
            ->assertOk()
            ->assertJsonPath('agent.status', 'starting');
    }

    public function test_update_still_works_and_keeps_the_runtime(): void
    {
        $provider = ModelProvider::factory()->create([
            'name' => 'prov-other',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $newModel = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-new',
            'name' => 'Modelo nuevo',
        ]);

        $this->putJson("/api/v1/agents/{$this->agent->id}", [
            'name' => $this->agent->name,
            'model_id' => $newModel->id,
        ])->assertOk();

        $this->agent->refresh();
        $this->assertSame($newModel->id, $this->agent->model_id);
        $this->assertSame('pi', $this->agent->runtime->value);
    }

    public function test_creation_is_still_rejected_even_though_the_agent_survives(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'nuevo-agente',
            'runtime' => 'pi',
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('agents', ['name' => 'nuevo-agente']);
    }
}
