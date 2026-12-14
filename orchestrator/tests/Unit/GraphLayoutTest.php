<?php

namespace Tests\Unit;

use App\Models\GraphLayout;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * graph_layouts (agent-graph, design D6): una fila por usuario, payload
 * JSON indexado por id de nodo, con cast a array.
 */
class GraphLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_creates_the_table_with_unique_user(): void
    {
        $this->assertTrue(Schema::hasTable('graph_layouts'));
    }

    public function test_factory_creates_layout_with_payload_cast_to_array(): void
    {
        $layout = GraphLayout::factory()->create();

        $this->assertIsArray($layout->payload);
        $this->assertSame(['x' => 120, 'y' => 260], $layout->payload['agent:1'] ?? []);

        // Recarga persistida: el payload vuelve a venir como array.
        $fresh = $layout->fresh();
        $this->assertSame($layout->payload, $fresh->payload);
    }

    public function test_user_has_at_most_one_layout_per_user(): void
    {
        $user = User::factory()->create();

        GraphLayout::factory()->create(['user_id' => $user->id]);

        $this->expectException(QueryException::class);

        GraphLayout::factory()->create(['user_id' => $user->id]);
    }

    public function test_payload_can_be_reset_to_empty(): void
    {
        $layout = GraphLayout::factory()->create();

        $layout->payload = [];
        $layout->save();

        $this->assertSame([], $layout->fresh()->payload);
    }
}
