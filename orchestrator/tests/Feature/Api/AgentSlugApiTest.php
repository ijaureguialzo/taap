<?php

namespace Tests\Feature\Api;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Slug global + nombre libre en la API (agent-slug-identity): dos usuarios
 * crean un agente con el mismo nombre (201 + slugs distintos), el payload
 * incluye el slug, y renombrar no cambia el slug.
 */
class AgentSlugApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $userA;

    protected User $userB;

    protected Model $model;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('provision')->willReturnArgument(0);
        $manager->method('start')->willReturnCallback(
            function (Agent $agent): Agent {
                $agent->forceFill(['status' => AgentStatus::Starting, 'started_at' => now()])->save();

                return $agent;
            },
        );
        $this->app->instance(AgentManager::class, $manager);
        Queue::fake();

        $egress = $this->createMock(EgressSync::class);
        $egress->method('sync');
        $this->app->instance(EgressSync::class, $egress);

        $this->userA = User::factory()->create(['name' => 'Ana', 'email' => 'ana-'.uniqid().'@t.test']);
        $this->userB = User::factory()->create(['name' => 'Ben', 'email' => 'ben-'.uniqid().'@t.test']);

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-slug',
            'type' => 'openai',
            'created_by' => $this->userA->id,
        ]);
        $this->model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-slug',
            'name' => 'M slug',
        ]);
    }

    private function payloadFor(Model $model, string $name): array
    {
        return [
            'name' => $name,
            'runtime' => 'pi',
            'model_id' => $model->id,
        ];
    }

    public function test_two_users_same_name_both_created_with_distinct_slugs(): void
    {
        $this->actingAs($this->userA, 'sanctum');
        $this->postJson('/api/v1/agents', $this->payloadFor($this->model, 'Pi'))
            ->assertStatus(201);

        $this->actingAs($this->userB, 'sanctum');
        $this->postJson('/api/v1/agents', $this->payloadFor($this->model, 'Pi'))
            ->assertStatus(201);

        $agents = Agent::where('name', 'Pi')->orderBy('id')->get();
        $this->assertCount(2, $agents);
        $this->assertSame('pi', $agents[0]->slug);
        $this->assertSame('pi-2', $agents[1]->slug);
    }

    public function test_payload_includes_slug_and_rename_keeps_it(): void
    {
        $this->actingAs($this->userA, 'sanctum');

        $create = $this->postJson('/api/v1/agents', $this->payloadFor($this->model, 'Asistente'));
        $create->assertStatus(201)->assertJsonPath('agent.slug', 'asistente');

        $slug = $create->json('agent.slug');

        $update = $this->putJson('/api/v1/agents/'.$create->json('agent.id'), [
            'name' => 'Renombrado ahora',
        ]);
        $update->assertStatus(200);

        $agent = Agent::find($create->json('agent.id'));
        $this->assertSame('Renombrado ahora', $agent->name);
        $this->assertSame($slug, $agent->slug);
        $update->assertJsonPath('agent.slug', $slug);
    }
}
