<?php

namespace Tests\Feature\Agents;

use App\Enums\AgentRuntime;
use App\Livewire\Agents\Create;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Formulario de creación (agent-slug-identity): los nombres son libres —
 * dos agentes... misma cuenta o distinta — pueden compartir nombre. El
 * slug se asigna en la creación y se desambigua.
 */
class CreateFormDuplicateNameTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Model $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $provider = ModelProvider::factory()->create([
            'name' => 'prov-test',
            'type' => 'openai',
            'created_by' => $this->user->id,
        ]);
        $this->model = Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'm-test',
            'name' => 'Modelo test',
        ]);
    }

    protected function createViaWeb(string $name): void
    {
        Livewire::test(Create::class, [
            'name' => $name,
            'runtime' => 'pi',
            'model_id' => $this->model->id,
        ])->call('submit');
    }

    public function test_same_user_can_create_two_agents_with_same_name(): void
    {
        $this->createViaWeb('Asistente');
        $this->createViaWeb('Asistente');

        $agents = Agent::where('name', 'Asistente')->orderBy('id')->get();
        $this->assertCount(2, $agents);

        $this->assertEquals(['asistente', 'asistente-2'], $agents->pluck('slug')->all());
    }

    public function test_free_display_name_with_spaces_and_accents_is_accepted(): void
    {
        $this->createViaWeb('Mi Ángenta');

        $agents = Agent::where('name', 'Mi Ángenta')->get();
        $this->assertCount(1, $agents);
        $this->assertSame('mi-angenta', $agents->first()->slug);
    }
}
