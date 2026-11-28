<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Livewire\Agents\Detail;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

/**
 * Allowlist de sitios por agente (per-agent-egress-allowlist, web): la
 * sección "Sitios permitidos" persiste la lista con la misma validación de
 * la API, reconfigura egress sin recrear el contenedor, y auditoría
 * agent.sites.changed para admins (misma transacción).
 */
class DetailAllowedSitesTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $admin;

    protected Agent $agent;

    protected MockObject $egressMock;

    protected function setUp(): void
    {
        parent::setUp();

        // El ciclo de vida no se toca (ni start/restart/provision): el
        // guardado de la ficha solo emite sync y BridgeApplyConfig (que va
        // a la cola fake).
        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->never())->method('provision');
        $this->app->instance(AgentManager::class, $manager);

        Queue::fake();

        $this->owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana@t.test', 'fs_slug' => 'ana']);
        $this->admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin@t.test', 'fs_slug' => 'administrador']);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Asistente',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
        ]);

        app()->setLocale('es');
    }

    protected function detail(int $syncCount = 1)
    {
        // El componente mount() carga el agente; configuramos el mock de
        // egress por test (una llamada al guardar, cero al rechazar).
        $this->egressMock = $this->createMock(EgressSync::class);
        if ($syncCount === 0) {
            $this->egressMock->expects($this->never())->method('sync');
        } else {
            $this->egressMock->expects($this->exactly($syncCount))->method('sync');
        }
        $this->app->instance(EgressSync::class, $this->egressMock);

        return Livewire::test(Detail::class, ['agent' => $this->agent]);
    }

    public function test_valid_sites_persist_and_reconfigure_egress(): void
    {
        $this->actingAs($this->owner);

        $this->detail()
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', "example.com\ngithub.com")
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertSame(['example.com', 'github.com'], $this->agent->refresh()->allowedSites());
        $this->assertTrue($this->agent->internet_enabled);
    }

    public function test_invalid_entry_keeps_list_and_shows_error(): void
    {
        $this->actingAs($this->owner);

        $this->detail(0)
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'https://example.com')
            ->call('saveConfig')
            ->assertHasErrors('allowed_sites_text');

        // La lista no se persiste (mock del egress comprobado una vez ya no
        // aplica: el 422 no llega al sync).
        $this->assertSame([], $this->agent->refresh()->allowedSites());
    }

    public function test_wildcard_alone_persists(): void
    {
        $this->actingAs($this->owner);

        $this->detail()
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', '*')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertSame(['*'], $this->agent->refresh()->allowedSites());
    }

    public function test_admin_audits_site_change(): void
    {
        $this->actingAs($this->admin);

        $this->detail()
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'example.com')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->admin->id,
            'action' => 'agent.sites.changed',
            'target_type' => 'agent',
            'target_id' => (string) $this->agent->id,
        ]);

        $entry = DB::table('audit_log')->where('action', 'agent.sites.changed')->first();
        $metadata = json_decode((string) $entry->metadata, associative: true);
        $this->assertSame([], $metadata['previous']);
        $this->assertSame(['example.com'], $metadata['new']);
    }

    public function test_owner_does_not_get_audited(): void
    {
        $this->actingAs($this->owner);

        $this->detail()
            ->set('internet_enabled', true)
            ->set('allowed_sites_text', 'example.com')
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('audit_log', [
            'action' => 'agent.sites.changed',
        ]);
    }

    public function test_internet_toggle_does_not_recreate_the_container(): void
    {
        $this->actingAs($this->owner);

        $this->detail()
            ->set('internet_enabled', true)
            ->call('saveConfig')
            ->assertHasNoErrors();

        $this->assertTrue($this->agent->refresh()->internet_enabled);
    }
}
