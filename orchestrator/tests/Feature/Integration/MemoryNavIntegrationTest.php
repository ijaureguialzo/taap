<?php

namespace Tests\Feature\Integration;

use App\Agents\AgentManager;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Navegación e integración (agent-memory-and-communication 5.2): la página
 * «Ajustes del sistema» aparece tras «Salud» solo para admins y la sección
 * «Memoria» se renderiza con los recuerdos del agente.
 */
class MemoryNavIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function fakeManager(): void
    {
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));
    }

    public function test_admin_sees_system_settings_after_health_in_the_sidebar(): void
    {
        $this->fakeManager();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $response = $this->get(route('health.index'));
        $response->assertOk();

        $html = $response->getContent();

        $healthPos = strpos($html, route('health.index'));
        $settingsPos = strpos($html, route('settings.index'));

        $this->assertNotFalse($healthPos, 'la barra lateral no enlaza Salud');
        $this->assertNotFalse($settingsPos, 'la barra lateral no enlaza Ajustes del sistema');
        $this->assertGreaterThan($healthPos, $settingsPos, '«Ajustes del sistema» debe ir tras «Salud»');
    }

    public function test_non_admin_does_not_see_system_settings_in_the_sidebar(): void
    {
        $this->fakeManager();
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->get(route('health.index'))->assertForbidden();

        $response = $this->get(route('agents.index'));
        $response->assertOk();
        $this->assertStringNotContainsString(route('settings.index'), $response->getContent());
        $this->assertStringNotContainsString('/system-settings', $response->getContent());
    }

    public function test_owner_sees_the_memory_section_on_the_settings_page(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $agent->memories()->create(['created_by' => 'user', 'body' => 'recordar la cita con Ana']);

        $this->actingAs($owner);

        $response = $this->get(route('agents.advanced', $agent));
        $response->assertOk();
        $response->assertSee('recordar la cita con Ana');
        $response->assertSee('Memoria');
    }
}
