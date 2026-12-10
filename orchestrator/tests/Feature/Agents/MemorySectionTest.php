<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Models\Agent;
use App\Models\AgentMemory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Memoria (agent-memory-and-communication 2.1): la sección «Memoria» de los
 * ajustes del agente lista y busca recuerdos, y el acceso es propietario/admin.
 */
class MemorySectionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $this->app->instance(AgentManager::class, $manager);

        $this->user = User::factory()->create(['fs_slug' => 'memory-owner']);
        $this->agent = Agent::factory()->create(['owner_id' => $this->user->id, 'name' => 'Agente memoria']);

        app()->setLocale('es');
    }

    /* ───────────── acceso ───────────── */

    public function test_owner_can_see_the_memory_section(): void
    {
        $this->actingAs($this->user);

        $this->agent->memories()->create(['created_by' => 'user', 'body' => 'recuerda la cita con Ana']);

        $this->get(route('agents.advanced', $this->agent))->assertOk();
    }

    public function test_other_user_is_denied(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other);

        $this->get(route('agents.advanced', $this->agent))->assertNotFound();
    }

    public function test_admin_can_see_other_owner_memory_section(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->get(route('agents.advanced', $this->agent))->assertOk();
    }

    /* ───────────── CRUD desde la sección ───────────── */

    public function test_owner_can_create_edit_and_delete_memories(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $this->agent]);

        $component->set('memoriaNueva', 'recuerdo nuevo')
            ->call('crearMemoria')
            ->assertHasNoErrors();

        $memory = $this->agent->memories()->first();
        $this->assertNotNull($memory);
        $this->assertSame('recuerdo nuevo', $memory->body);
        $this->assertSame('user', $memory->created_by);

        $component->call('abrirEdicionMemoria', $memory->id)
            ->set('memoriaEditBody', 'recuerdo editado')
            ->call('guardarEdicionMemoria')
            ->assertHasNoErrors();

        $this->assertSame('recuerdo editado', $this->agent->memories()->find($memory->id)->body);

        $component->call('borrarMemoria', $memory->id);
        $this->assertSame(0, $this->agent->memories()->count());
    }

    public function test_admin_can_edit_and_delete_memories_of_another_owner(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $memory = $this->agent->memories()->create(['created_by' => 'user', 'body' => 'del propietario']);

        $component = Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $this->agent]);
        $component->call('abrirEdicionMemoria', $memory->id)
            ->set('memoriaEditBody', 'editado por admin')
            ->call('guardarEdicionMemoria');

        $this->assertSame('editado por admin', $this->agent->memories()->find($memory->id)->body);

        $component->call('borrarMemoria', $memory->id);
        $this->assertSame(0, $this->agent->memories()->count());
    }

    public function test_search_filters_the_list(): void
    {
        $this->actingAs($this->user);
        $this->agent->memories()->create(['created_by' => 'user', 'body' => 'comprar leche']);
        $this->agent->memories()->create(['created_by' => 'user', 'body' => 'programar reunión']);

        $component = Livewire::test(\App\Livewire\Agents\Settings::class, ['agent' => $this->agent])
            ->set('memoriaBusqueda', 'leche');

        $this->assertStringContainsString('comprar leche', $component->html());
        $this->assertStringNotContainsString('programar reunión', $component->html());
    }
}
