<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Jobs\BridgeApplyConfig;
use App\Livewire\Agents\Detail;
use App\Livewire\Agents\Settings;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Coherencia web/API de dispatch (agent-restart-realtime): el reinicio
 * por configuración dispara `BridgeApplyConfig` solo cuando el cambio afecta
 * a la config renderizada o al spec del contenedor. internet_enabled /
 * allowed_sites / working_dir / name no reinician.
 */
class ConfigRestartDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Model $model;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('start')->willReturnArgument(0);
        $manager->method('restart')->willReturnArgument(0);
        $this->app->instance(AgentManager::class, $manager);

        $egress = $this->createMock(EgressSync::class);
        $egress->expects($this->any())->method('sync');
        $this->app->instance(EgressSync::class, $egress);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-dispatch',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $this->model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-dispatch',
            'name' => 'M dispatch',
        ]);
    }

    protected function agent(array $overrides = []): Agent
    {
        return Agent::factory()->create(array_merge([
            'owner_id' => $this->user->id,
            'name' => 'Asistente '.uniqid(),
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'model_id' => $this->model->id,
            'auto_restart' => true,
        ], $overrides));
    }

    /* ------- web (panel simple + vista avanzada) ------- */

    public function test_web_sites_only_change_does_not_dispatch_restart(): void
    {
        // Los sitios viven en la vista avanzada (el panel simple solo tiene
        // modelo/prompt/Internet): un cambio de sitios reconfigura egress sin
        // reiniciar.
        Queue::fake();

        $agent = $this->agent();

        Livewire::test(Settings::class, ['agent' => $agent])
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'example.com')
            ->call('saveConfig');

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_web_model_change_dispatches_restart(): void
    {
        Queue::fake();

        $agent = $this->agent();

        Livewire::test(Detail::class, ['agent' => $agent])
            ->set('system_prompt', 'nuevo prompt')
            ->call('saveConfig');

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_web_auto_restart_change_dispatches_restart(): void
    {
        // El auto-restart vive en la vista avanzada.
        Queue::fake();

        $agent = $this->agent();

        Livewire::test(Settings::class, ['agent' => $agent])
            ->set('auto_restart', false)
            ->call('saveConfig');

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    /* ------- API ------- */

    public function test_api_rename_does_not_dispatch_restart(): void
    {
        Queue::fake();

        $agent = $this->agent();

        $this->actingAs($this->user, 'sanctum');
        $this->putJson('/api/v1/agents/'.$agent->id, ['name' => 'Renombrado'])->assertOk();

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_api_auto_restart_change_dispatches_restart(): void
    {
        Queue::fake();

        $agent = $this->agent();

        $this->actingAs($this->user, 'sanctum');
        $this->putJson('/api/v1/agents/'.$agent->id, ['name' => 'Asistente', 'auto_restart' => false])->assertOk();

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_api_sites_only_change_does_not_dispatch_restart(): void
    {
        Queue::fake();

        $agent = $this->agent();

        $this->actingAs($this->user, 'sanctum');
        $this->putJson('/api/v1/agents/'.$agent->id, [
            'name' => 'Asistente',
            'internet_enabled' => true,
            'allowed_sites' => ['example.com'],
        ])->assertOk();

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_api_model_change_dispatches_restart(): void
    {
        Queue::fake();

        $agent = $this->agent();
        $otherModel = Model::factory()->create([
            'provider_id' => $this->model->provider_id,
            'model_id' => 'm-otra',
            'name' => 'Otra',
        ]);

        $this->actingAs($this->user, 'sanctum');
        $this->putJson('/api/v1/agents/'.$agent->id, ['name' => 'Asistente', 'model_id' => $otherModel->id])->assertOk();

        Queue::assertPushed(BridgeApplyConfig::class);
    }
}
