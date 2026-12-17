<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Livewire\Agents\Settings;
use App\Livewire\Settings\Index;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserMemoryRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Auditoría de las acciones de memoria y sala (agent-memory-and-communication 5.1):
 * compartir/editar/borrar memoria y sala quedan registradas en audit_log.
 */
class MemoryAuditTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));

        $this->owner = User::factory()->create();
        $this->agent = Agent::factory()->create(['owner_id' => $this->owner->id]);

        app()->setLocale('es');
    }

    protected function auditEntries(string $action)
    {
        return AuditLog::where('action', $action)->get();
    }

    public function test_share_edit_delete_memory_are_logged(): void
    {
        $this->actingAs($this->owner);

        $memory = $this->agent->memories()->create(['created_by' => 'user', 'body' => 'recuerdo secreto de prueba']);

        $component = Livewire::test(Settings::class, ['agent' => $this->agent]);

        $component->call('compartirMemoria');
        $entries = $this->auditEntries('memory.shared');
        $this->assertCount(1, $entries);
        $this->assertSame($this->owner->id, $entries->first()->actor_id);
        $this->assertSame($this->agent->id, (int) $entries->first()->target_id);
        $this->assertSame(1, $entries->first()->metadata['memories']);
        $this->assertStringNotContainsString('recuerdo secreto', json_encode($entries->first()->metadata));

        $component->call('abrirEdicionMemoria', $memory->id)
            ->set('memoriaEditBody', 'recuerdo editado')
            ->call('guardarEdicionMemoria');
        $entries = $this->auditEntries('memory.edited');
        $this->assertCount(1, $entries);
        $this->assertSame($memory->id, $entries->first()->metadata['id']);

        $component->call('borrarMemoria', $memory->id);
        $entries = $this->auditEntries('memory.deleted');
        $this->assertCount(1, $entries);
        $this->assertSame($memory->id, $entries->first()->metadata['id']);
    }

    public function test_room_edit_and_delete_are_logged_by_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $row = UserMemoryRoom::factory()->create([
            'user_id' => $this->owner->id,
            'entry_agent_id' => $this->agent->id,
            'entry_body' => 'recuerdo original',
        ]);

        $component = Livewire::test(Index::class);

        $component->call('salaSeleccionarUsuario', $this->owner->id)
            ->call('abrirEdicionSala', $row->id)
            ->set('salaEditBody', 'recuerdo editado por admin')
            ->call('guardarEdicionSala');

        $entries = $this->auditEntries('room.edited');
        $this->assertCount(1, $entries);
        $this->assertSame($admin->id, $entries->first()->actor_id);
        $this->assertSame($row->id, (int) $entries->first()->target_id);
        $this->assertSame($this->agent->id, $entries->first()->metadata['agent_id']);

        $component->call('borrarFilaSala', $row->id);

        $entries = $this->auditEntries('room.deleted');
        $this->assertCount(1, $entries);
        $this->assertSame($row->id, (int) $entries->first()->target_id);
        $this->assertSame($this->agent->id, $entries->first()->metadata['agent_id']);
    }

    public function test_no_audit_entry_when_action_is_blocked(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        // Sin permiso: el componente monta con 404 (no hay acción que audite).
        $this->get(route('agents.advanced', $this->agent))->assertNotFound();

        $this->assertCount(0, $this->auditEntries('memory.shared'));
        $this->assertCount(0, $this->auditEntries('memory.deleted'));
    }
}
