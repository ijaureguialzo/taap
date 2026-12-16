<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Enums\FsMountMode;
use App\Jobs\BridgeApplyConfig;
use App\Livewire\Agents\Detail;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Panel simple (tarjeta «Configuración» del detalle del agente):
 * modelo/prompt/Internet con la semántica de guardado del panel (BridgeApplyConfig
 * solo si cambian modelo/prompt, EgressSync siempre), listado de solo lectura de
 * carpetas (sin botones de edición) y enlace a la vista avanzada.
 */
class DetailSimplePanelTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected Model $model;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('restart')->willReturnCallback(fn ($a) => $a);
        $this->app->instance(AgentManager::class, $manager);

        Queue::fake();

        $this->user = User::factory()->create(['fs_slug' => 'ana']);
        $this->actingAs($this->user);

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-panel',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $this->model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-panel',
            'name' => 'M panel',
        ]);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'name' => 'Asistente',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'model_id' => $this->model->id,
        ]);

        app()->setLocale('es');
    }

    protected function detail(int $syncCount = 1)
    {
        $egress = $this->createMock(EgressSync::class);
        if ($syncCount === 0) {
            $egress->expects($this->never())->method('sync');
        } else {
            $egress->expects($this->exactly($syncCount))->method('sync');
        }
        $this->app->instance(EgressSync::class, $egress);

        return Livewire::test(Detail::class, ['agent' => $this->agent]);
    }

    public function test_save_model_change_dispatches_bridge_and_syncs_egress(): void
    {
        $otherProvider = ModelProvider::factory()->create([
            'name' => 'prov-panel-2',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $otherModel = Model::factory()->create([
            'provider_id' => $otherProvider->id,
            'model_id' => 'm-otra',
            'name' => 'Otra',
        ]);

        $this->detail()
            ->set('model_id', $otherModel->id)
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertSame($otherModel->id, $this->agent->refresh()->model_id);

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_save_prompt_change_dispatches_bridge_and_syncs_egress(): void
    {
        $this->detail()
            ->set('system_prompt', 'nuevo prompt')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertSame('nuevo prompt', $this->agent->refresh()->system_prompt);

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_save_internet_only_skips_bridge_and_syncs_egress(): void
    {
        $this->detail()
            ->set('internet_enabled', true)
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertTrue($this->agent->refresh()->internet_enabled);

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_save_no_change_syncs_egress_without_bridge(): void
    {
        $this->detail()
            ->call('saveConfig')
            ->assertHasNoErrors();

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_folders_list_is_read_only(): void
    {
        $this->agent->fsMounts()->create(['path' => '/ana/proyectos', 'mode' => FsMountMode::ReadOnly->value]);

        $html = $this->detail(0)->html();

        $this->assertStringContainsString('/proyectos', $html, 'la ruta se muestra relativa al home del propietario');
        $this->assertStringContainsString('Solo lectura', $html, 'el badge de modo se muestra');
        $this->assertStringContainsString('Solo lectura (edita en la configuración avanzada)', $html);

        // Sin botones de edición (añadir/modo/borrar)
        $this->assertStringNotContainsString('addFsMount', $html);
        $this->assertStringNotContainsString('removeFsMount', $html);
        $this->assertStringNotContainsString('updateFsMode', $html);
        $this->assertStringNotContainsString('Añadir carpeta', $html);
    }

    public function test_limits_row_shows_cpu_and_memory(): void
    {
        $this->agent->update(['cpu' => 2.5, 'memory' => '1g']);

        $html = $this->detail(0)->html();

        $this->assertStringContainsString('Límites', $html);
        $this->assertStringContainsString('CPU 2.5', $html);
        $this->assertStringContainsString('MEM 1g', $html);
    }

    public function test_limits_row_shows_dash_when_unset(): void
    {
        $html = $this->detail(0)->html();

        $this->assertStringContainsString('Límites', $html);
        $this->assertStringContainsString('—', $html);
    }

    public function test_links_to_advanced_page(): void
    {
        $html = $this->detail(0)->html();

        $this->assertStringContainsString('Configuración avanzada →', $html);
        $this->assertStringContainsString(route('agents.advanced', $this->agent), $html);
    }
}
