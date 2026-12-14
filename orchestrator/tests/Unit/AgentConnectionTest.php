<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\AgentConnection;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * agent_connections (agent-graph, design D4): la migración crea la tabla
 * y delega el backfill en un comando Artisan; el par es normalizado e
 * único por (agent_id, peer_agent_id).
 */
class AgentConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_creates_the_table(): void
    {
        $this->assertTrue(Schema::hasTable('agent_connections'));
    }

    public function test_connection_is_normalized_and_unique_per_pair(): void
    {
        $owner = User::factory()->create();
        $a = Agent::factory()->create(['owner_id' => $owner->id]);
        $b = Agent::factory()->create(['owner_id' => $owner->id]);

        $conn = AgentConnection::create(['agent_id' => $b->id, 'peer_agent_id' => $a->id]);

        $this->assertTrue($conn->agent_id < $conn->peer_agent_id);
        $this->assertSame(
            [min($a->id, $b->id), max($a->id, $b->id)],
            [$conn->agent_id, $conn->peer_agent_id],
        );

        $this->expectException(QueryException::class);

        AgentConnection::create(['agent_id' => $a->id, 'peer_agent_id' => $b->id]);
    }

    public function test_exists_for_finds_pair_in_any_order(): void
    {
        $owner = User::factory()->create();
        $a = Agent::factory()->create(['owner_id' => $owner->id]);
        $b = Agent::factory()->create(['owner_id' => $owner->id]);

        $this->assertFalse(AgentConnection::existsFor($a->id, $b->id));

        AgentConnection::create(['agent_id' => $a->id, 'peer_agent_id' => $b->id]);

        $this->assertTrue(AgentConnection::existsFor($a->id, $b->id));
        $this->assertTrue(AgentConnection::existsFor($b->id, $a->id));
    }

    public function test_backfill_creates_a_connection_per_same_owner_pair(): void
    {
        $owner = User::factory()->create();
        $a = Agent::factory()->create(['owner_id' => $owner->id]);
        $b = Agent::factory()->create(['owner_id' => $owner->id]);
        $c = Agent::factory()->create(['owner_id' => $owner->id]);
        $outsider = Agent::factory()->create(['owner_id' => User::factory()->create()->id]);

        Artisan::call('agent-connections:backfill');

        $pairs = AgentConnection::query()
            ->get()
            ->map(fn (AgentConnection $c) => [min($c->agent_id, $c->peer_agent_id), max($c->agent_id, $c->peer_agent_id)])
            ->all();

        usort($pairs, fn (array $x, array $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);

        $this->assertSame([
            [min($a->id, $b->id), max($a->id, $b->id)],
            [min($a->id, $c->id), max($a->id, $c->id)],
            [min($b->id, $c->id), max($b->id, $c->id)],
        ], $pairs);

        // Sin conexión con agentes de otros propietarios.
        $this->assertFalse(AgentConnection::existsFor($a->id, $outsider->id));
    }

    public function test_backfill_is_idempotent(): void
    {
        $owner = User::factory()->create();
        Agent::factory()->count(3)->create(['owner_id' => $owner->id]);

        Artisan::call('agent-connections:backfill');
        $first = AgentConnection::count();
        Artisan::call('agent-connections:backfill');

        $this->assertSame($first, AgentConnection::count());
    }

    public function test_factory_creates_normalized_pair(): void
    {
        $conn = AgentConnection::factory()->create();

        $this->assertLessThan($conn->peer_agent_id, $conn->agent_id);
        $this->assertTrue(AgentConnection::existsFor($conn->agent_id, $conn->peer_agent_id));
    }
}
