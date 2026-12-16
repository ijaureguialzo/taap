<?php

namespace Tests\Unit;

use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slug estable por agente (agent-slug-identity): asignado una vez en la
 * creación, único global, desambiguado con sufijo numérico, estable al
 * renombrar. El nombre queda display puro (sin validación de unicidad).
 */
class AgentSlugTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['name' => 'Ana', 'email' => 'ana-'.uniqid().'@t.test']);
    }

    public function test_same_name_across_users_gets_distinct_slugs(): void
    {
        $ownerA = $this->owner();
        $ownerB = $this->owner();

        $agentA = Agent::factory()->create(['owner_id' => $ownerA->id, 'name' => 'Pi']);
        $agentB = Agent::factory()->create(['owner_id' => $ownerB->id, 'name' => 'Pi']);

        $this->assertSame('pi', $agentA->slug);
        $this->assertSame('pi-2', $agentB->slug);
        $this->assertNotSame($agentA->slug, $agentB->slug);
    }

    public function test_rename_keeps_slug_stable(): void
    {
        $owner = $this->owner();
        $agent = Agent::factory()->create(['owner_id' => $owner->id, 'name' => 'Asistente']);
        $slug = $agent->slug;

        $agent->update(['name' => 'Renombrado Nada']);

        $this->assertSame($slug, $agent->refresh()->slug, 'el slug no se re-genera al renombrar');
    }

    public function test_slug_is_assigned_when_creating_with_blank_slug(): void
    {
        $owner = $this->owner();

        $agent = Agent::create([
            'owner_id' => $owner->id,
            'name' => 'Mi Agente!',
            'runtime' => AgentRuntime::Pi->value,
            'status' => AgentStatus::Offline->value,
            'image' => 'taap/pi:local',
        ]);

        $this->assertSame('mi-agente', $agent->slug);
    }

    public function test_resolve_slug_disambiguates_against_existing(): void
    {
        $taken = ['pi', 'pi-2'];

        $this->assertSame('pi-3', Agent::resolveSlug('Pi', $taken));
        $this->assertSame('otra-cosa', Agent::resolveSlug('Otra cosa', $taken));
    }

    public function test_agent_can_be_created_with_cpu_and_memory_limits(): void
    {
        $owner = $this->owner();

        $agent = Agent::factory()->create([
            'owner_id' => $owner->id,
            'cpu' => 2.5,
            'memory' => '1g',
        ])->refresh();

        $this->assertSame(2.5, $agent->cpu);
        $this->assertSame('1g', $agent->memory);
    }

    public function test_agent_defaults_to_null_limits(): void
    {
        $owner = $this->owner();

        $agent = Agent::factory()->create(['owner_id' => $owner->id])->refresh();

        $this->assertNull($agent->cpu);
        $this->assertNull($agent->memory);
    }

    public function test_slug_is_unique_across_agents_in_database(): void
    {
        $ownerA = $this->owner();
        $ownerB = $this->owner();

        $a = Agent::factory()->create(['owner_id' => $ownerA->id, 'name' => 'Asistente']);
        $b = Agent::factory()->create(['owner_id' => $ownerB->id, 'name' => 'Asistente']);
        $c = Agent::factory()->create(['owner_id' => $ownerA->id, 'name' => 'Asistente']);

        $slugs = [$a->slug, $b->slug, $c->slug];
        $this->assertCount(3, array_unique($slugs), 'los slugs son únicos globalmente');
        $this->assertSame('asistente', $a->slug);
        $this->assertSame('asistente-2', $b->slug);
        $this->assertSame('asistente-3', $c->slug);
    }
}
