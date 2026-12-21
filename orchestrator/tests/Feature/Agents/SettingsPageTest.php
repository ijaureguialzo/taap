<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Jobs\BridgeApplyConfig;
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
 * Vista avanzada de configuración del agente: render completo (cabecera/ficha
 * + formulario + carpetas + borrado), guardado completo (modelo/prompt/Internet/
 * sitios/auto-restart → BridgeApplyConfig + EgressSync) y borrado con redirect a
 * la lista de agentes.
 */
class SettingsPageTest extends TestCase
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

        $egress = $this->createMock(EgressSync::class);
        $egress->expects($this->any())->method('sync');
        $this->app->instance(EgressSync::class, $egress);

        $this->user = User::factory()->create(['fs_slug' => 'ana']);
        $this->actingAs($this->user);

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-settings',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $this->model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-settings',
            'name' => 'M settings',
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

    protected function settings()
    {
        return Livewire::test(Settings::class, ['agent' => $this->agent]);
    }

    public function test_renders_full_advanced_page(): void
    {
        $html = $this->settings()->html();

        // Ficha (cabecera con título, nombre del agente y badge de estado)
        $this->assertStringContainsString('Configuración avanzada', $html);
        $this->assertStringContainsString('Asistente', $html);
        $this->assertStringContainsString('live-status', $html);

        // Formulario de configuración completo
        $this->assertStringContainsString('wire:model="model_id"', $html);
        $this->assertStringContainsString('wire:model="system_prompt"', $html);
        $this->assertStringContainsString('wire:model="internet_enabled"', $html);
        $this->assertStringContainsString('wire:model="allowed_sites_text"', $html);
        $this->assertStringContainsString('wire:model="auto_restart"', $html);
        $this->assertStringContainsString('wire:model="cpu"', $html);
        $this->assertStringContainsString('wire:model="memory"', $html);
        $this->assertStringContainsString('wire:click="saveConfig"', $html);

        // Carpetas del FS compartido (lista + picker + añadir)
        $this->assertStringContainsString('Carpetas compartidas', $html);
        $this->assertStringContainsString('Seleccionar este directorio', $html);
        $this->assertStringContainsString('Añadir carpeta', $html);

        // Borrado con confirmación
        $this->assertStringContainsString('Eliminar el agente, su contenedor y su área persistente', $html);
        $this->assertStringContainsString('Eliminar', $html);
    }

    public function test_full_save_stores_all_fields_and_dispatches_bridge(): void
    {
        $this->settings()
            ->set('system_prompt', 'nuevo prompt')
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'example.com')
            ->set('auto_restart', false)
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->agent->refresh();
        $this->assertSame('nuevo prompt', $this->agent->system_prompt);
        $this->assertTrue($this->agent->internet_enabled);
        $this->assertSame(['example.com'], $this->agent->allowedSites());
        $this->assertFalse($this->agent->auto_restart);

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_model_change_stores_model_and_dispatches_bridge(): void
    {
        $otherProvider = ModelProvider::factory()->create([
            'name' => 'prov-settings-2',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $otherModel = Model::factory()->create([
            'provider_id' => $otherProvider->id,
            'model_id' => 'm-otra',
            'name' => 'Otra',
        ]);

        $this->settings()
            ->set('model_id', $otherModel->id)
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertSame($otherModel->id, $this->agent->refresh()->model_id);

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_internet_only_change_skips_bridge(): void
    {
        $this->settings()
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'example.com')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->agent->refresh();
        $this->assertTrue($this->agent->internet_enabled);
        $this->assertSame(['example.com'], $this->agent->allowedSites());

        Queue::assertNotPushed(BridgeApplyConfig::class);
    }

    public function test_limits_save_stores_limits_and_dispatches_bridge_apply_config(): void
    {
        $this->settings()
            ->set('cpu', '2.5')
            ->set('memory', '1g')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->agent->refresh();
        $this->assertSame(2.5, $this->agent->cpu);
        $this->assertSame('1g', $this->agent->memory);

        Queue::assertPushed(BridgeApplyConfig::class);
    }

    public function test_limits_validation_rejects_invalid_values(): void
    {
        $this->settings()
            ->set('cpu', '99')
            ->call('saveConfig')
            ->assertHasErrors('cpu');

        $this->settings()
            ->set('memory', 'no es memoria')
            ->call('saveConfig')
            ->assertHasErrors('memory');

        $this->assertNull($this->agent->refresh()->cpu);
        $this->assertNull($this->agent->refresh()->memory);
    }

    public function test_delete_redirects_to_index_and_soft_deletes(): void
    {
        $this->settings()
            ->call('delete')
            ->assertRedirect(route('agents.index'));

        $this->assertSoftDeleted('agents', ['id' => $this->agent->id]);
        Queue::assertNotPushed(BridgeApplyConfig::class);
    }
}
