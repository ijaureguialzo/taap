<?php

namespace Tests\Feature\Models;

use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Livewire\Agents\Create;
use App\Livewire\Agents\Settings;
use App\Livewire\Models\Index;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Capability `embedding` en el catálogo (knowledge-bases D11): formulario,
 * validación (solo proveedores openai-compatible + embedding_dim), y
 * exclusión del selector de agentes (web y API).
 */
class EmbeddingCapabilityTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
        app()->setLocale('es');
    }

    protected function openaiProvider(string $name = 'prov-openai'): ModelProvider
    {
        return ModelProvider::factory()->create([
            'name' => $name,
            'type' => 'openai',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_admin_creates_embedding_model_on_openai_provider(): void
    {
        $provider = $this->openaiProvider();

        Livewire::test(Index::class, [
            'provider_id' => $provider->id,
            'model_id' => 'text-embedding-3',
            'name' => 'Embeddings 3',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1536,
        ])->call('save');

        $model = Model::where('model_id', 'text-embedding-3')->first();
        $this->assertNotNull($model);
        $this->assertContains('embedding', $model->capabilities);
        $this->assertSame(1536, $model->embedding_dim);
    }

    public function test_admin_creates_embedding_model_on_other_provider(): void
    {
        $other = ModelProvider::factory()->create([
            'name' => 'prov-other',
            'type' => 'other',
            'created_by' => $this->admin->id,
        ]);

        Livewire::test(Index::class, [
            'provider_id' => $other->id,
            'model_id' => 'embed-other',
            'name' => 'Embeddings other',
            'capabilities' => ['embedding'],
            'embedding_dim' => 768,
        ])->call('save');

        $this->assertSame(768, Model::where('model_id', 'embed-other')->first()->embedding_dim);
    }

    public function test_embedding_model_on_anthropic_provider_is_rejected(): void
    {
        $anthropic = ModelProvider::factory()->create([
            'name' => 'prov-anthropic',
            'type' => 'anthropic',
            'created_by' => $this->admin->id,
        ]);

        Livewire::test(Index::class, [
            'provider_id' => $anthropic->id,
            'model_id' => 'embed-anthropic',
            'name' => 'Embeddings anthropic',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1024,
        ])->call('save')
            ->assertHasErrors('capabilities');

        $this->assertNull(Model::where('model_id', 'embed-anthropic')->first());
    }

    public function test_embedding_model_requires_embedding_dim(): void
    {
        $provider = $this->openaiProvider();

        Livewire::test(Index::class, [
            'provider_id' => $provider->id,
            'model_id' => 'text-embedding-missing-dim',
            'name' => 'Missing dim',
            'capabilities' => ['embedding'],
            'embedding_dim' => null,
        ])->call('save')
            ->assertHasErrors('embedding_dim');

        $this->assertNull(Model::where('model_id', 'text-embedding-missing-dim')->first());
    }

    public function test_embedding_model_not_selectable_in_create_form(): void
    {
        $provider = $this->openaiProvider();
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'embedding-model',
            'name' => 'Modelo embedding',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1536,
        ]);
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'chat-model',
            'name' => 'Modelo chat',
        ]);

        $html = Livewire::test(Create::class)->html();

        $this->assertStringContainsString('Modelo chat', $html);
        $this->assertStringNotContainsString('Modelo embedding', $html);
    }

    public function test_embedding_model_not_selectable_in_agent_settings(): void
    {
        $provider = $this->openaiProvider();
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'embedding-model',
            'name' => 'Modelo embedding',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1536,
        ]);
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'chat-model',
            'name' => 'Modelo chat',
        ]);

        $agent = Agent::factory()->create([
            'owner_id' => $this->admin->id,
            'name' => 'Agente settings',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
        ]);

        $html = Livewire::test(Settings::class, ['agent' => $agent])->html();

        $this->assertStringContainsString('Modelo chat', $html);
        $this->assertStringNotContainsString('Modelo embedding', $html);
    }

    public function test_api_store_rejects_embedding_model_on_anthropic_provider(): void
    {
        $anthropic = ModelProvider::factory()->create([
            'name' => 'prov-anthropic',
            'type' => 'anthropic',
            'created_by' => $this->admin->id,
        ]);

        $response = $this->postJson('/api/v1/models', [
            'provider_id' => $anthropic->id,
            'model_id' => 'embed-anthropic',
            'name' => 'Embeddings anthropic',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1024,
        ]);

        $response->assertStatus(422);
        $this->assertNull(Model::where('model_id', 'embed-anthropic')->first());
    }

    public function test_api_runtime_filter_excludes_embedding_models(): void
    {
        $provider = $this->openaiProvider();
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'embedding-model',
            'name' => 'Modelo embedding',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1536,
        ]);
        Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => 'chat-model',
            'name' => 'Modelo chat',
        ]);

        $response = $this->getJson('/api/v1/models?runtime=pi');

        $response->assertOk();
        $names = collect($response->json('models'))->pluck('model_id')->all();
        $this->assertContains('chat-model', $names);
        $this->assertNotContains('embedding-model', $names);
    }
}
