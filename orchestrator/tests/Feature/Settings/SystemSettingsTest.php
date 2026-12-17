<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Index;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Models\UserMemoryRoom;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajustes del sistema (agent-memory-and-communication 3.2): página admin tras
 * «Salud», con el modelo del curador (validado contra el registro) y la sala
 * de lectura compartida editable por admin.
 */
class SystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['email' => 'ss-admin@taap.test']);
        $this->owner = User::factory()->create(['email' => 'ss-owner@taap.test']);

        app()->setLocale('es');
    }

    protected function systemPage()
    {
        return Livewire::test(Index::class);
    }

    /* ───────────── acceso ───────────── */

    public function test_admin_sees_the_page(): void
    {
        $this->actingAs($this->admin);

        $this->get(route('settings.index'))->assertOk();
    }

    public function test_non_admin_gets_403_on_the_page(): void
    {
        $this->actingAs($this->owner);

        $this->get(route('settings.index'))->assertForbidden();
    }

    /* ───────────── modelo del curador ───────────── */

    public function test_admin_can_save_a_valid_curator_model(): void
    {
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://upstream-system.test', 'api_key' => 'k']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'gpt-system', 'name' => 'GPT System']);

        $this->actingAs($this->admin);

        $this->systemPage()
            ->set('modeloCuratorId', $model->id)
            ->call('guardar')
            ->assertHasNoErrors();

        $this->assertSame($model->id, app(Settings::class)->curatorModelId());
    }

    public function test_invalid_model_is_rejected_and_config_stays_unchanged(): void
    {
        $settings = app(Settings::class);
        $settings->setCuratorModelId(null);

        $this->actingAs($this->admin);

        $this->systemPage()
            ->set('modeloCuratorId', 999999)
            ->call('guardar')
            ->assertHasErrors(['modeloCuratorId']);

        $this->assertNull(app(Settings::class)->curatorModelId());
    }

    public function test_model_with_unavailable_provider_is_rejected(): void
    {
        $settings = app(Settings::class);
        $settings->setCuratorModelId(null);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://upstream-broken.test', 'api_key' => 'k', 'status' => 'error']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'broken-model']);

        $this->actingAs($this->admin);

        $this->systemPage()
            ->set('modeloCuratorId', $model->id)
            ->call('guardar')
            ->assertHasErrors(['modeloCuratorId']);

        $this->assertNull(app(Settings::class)->curatorModelId());
    }

    /* ───────────── sala de lectura (admin) ───────────── */

    public function test_admin_can_edit_and_delete_room_rows_of_any_user(): void
    {
        $agent = Agent::factory()->create(['owner_id' => $this->owner->id]);
        $row = UserMemoryRoom::factory()->create([
            'user_id' => $this->owner->id,
            'entry_agent_id' => $agent->id,
            'entry_body' => 'recuerdo original',
        ]);

        $this->actingAs($this->admin);

        $component = $this->systemPage();
        $component->call('salaSeleccionarUsuario', $this->owner->id);

        $this->assertSame($this->owner->id, $component->get('salaUserId'));

        $component->call('abrirEdicionSala', $row->id)
            ->set('salaEditBody', 'recuerdo editado por admin')
            ->call('guardarEdicionSala')
            ->assertHasNoErrors();

        $this->assertSame('recuerdo editado por admin', $row->fresh()->entry_body);

        $component->call('borrarFilaSala', $row->id);

        $this->assertNull(UserMemoryRoom::find($row->id));
    }
}
