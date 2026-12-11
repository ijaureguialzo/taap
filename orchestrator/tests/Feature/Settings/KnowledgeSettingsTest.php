<?php

namespace Tests\Feature\Settings;

use App\Jobs\KnowledgeReembed;
use App\Livewire\Settings\Index;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajustes de bases de conocimiento (knowledge-bases D9): selectors con los
 * modelos válidos, validación del guardado (embedding: solo openai+embedding;
 * visión: solo models con vision) y auditoría. El cambio de embeddings
 * dispara el re-embedding (KnowledgeReembed); el de visión no.
 */
class KnowledgeSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected ModelProvider $openai;

    protected Model $embeddingModel;

    protected Model $visionModel;

    protected Model $chatModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
        app()->setLocale('es');

        $this->openai = ModelProvider::factory()->create([
            'name' => 'prov-openai',
            'type' => 'openai',
            'created_by' => $this->admin->id,
        ]);

        $this->embeddingModel = Model::factory()->create([
            'provider_id' => $this->openai->id,
            'model_id' => 'text-embedding-3',
            'name' => 'Embedding 3',
            'capabilities' => ['embedding'],
            'embedding_dim' => 1536,
        ]);

        $this->visionModel = Model::factory()->create([
            'provider_id' => $this->openai->id,
            'model_id' => 'vision-model',
            'name' => 'Modelo visión',
            'capabilities' => ['vision'],
        ]);

        $this->chatModel = Model::factory()->create([
            'provider_id' => $this->openai->id,
            'model_id' => 'chat-model',
            'name' => 'Modelo chat',
            'capabilities' => ['tools'],
        ]);
    }

    /* ── selectors ─────────────────────────────── */

    public function test_section_lists_only_valid_models_in_selectors(): void
    {
        $html = Livewire::test(Index::class)->html();

        $this->assertStringContainsString('Bases de conocimiento', $html);
        // Embedding selector: solo modelos con embedding (no chat)
        $this->assertStringContainsString('Embedding 3', $html);
        preg_match('/<select id="knowledge-embedding".*?<\/select>/s', $html, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('Modelo chat', $m[0]);
        $this->assertStringNotContainsString('Modelo visión', $m[0]);
        // Vision selector: solo modelos con vision (no chat)
        preg_match('/<select id="knowledge-vision".*?<\/select>/s', $html, $v);
        $this->assertNotEmpty($v);
        $this->assertStringContainsString('Modelo visión', $v[0]);
        $this->assertStringNotContainsString('Modelo chat', $v[0]);
    }

    /* ── validación ────────────────────────────── */

    public function test_save_with_valid_models_persists_and_audits(): void
    {
        Queue::fake();

        Livewire::test(Index::class)
            ->set('knowledgeEmbeddingModelId', $this->embeddingModel->id)
            ->set('knowledgeVisionModelId', $this->visionModel->id)
            ->call('guardar');

        $settings = app(Settings::class);
        $this->assertSame($this->embeddingModel->id, $settings->embeddingModelId());
        $this->assertSame($this->visionModel->id, $settings->visionModelId());

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->admin->id,
            'action' => 'knowledge.embedding_model_changed',
        ]);
        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->admin->id,
            'action' => 'knowledge.vision_model_changed',
        ]);
    }

    public function test_save_with_non_embedding_model_is_rejected_without_mutation(): void
    {
        Livewire::test(Index::class)
            ->set('knowledgeEmbeddingModelId', $this->chatModel->id)
            ->call('guardar')
            ->assertHasErrors('knowledgeEmbeddingModelId');

        $settings = app(Settings::class);
        $this->assertNull($settings->embeddingModelId());

        // El job de re-embedding NO se encola cuando el guardado es inválido
        Queue::fake();
    }

    public function test_save_with_non_vision_model_is_rejected_without_mutation(): void
    {
        Livewire::test(Index::class)
            ->set('knowledgeVisionModelId', $this->embeddingModel->id)
            ->call('guardar')
            ->assertHasErrors('knowledgeVisionModelId');

        $settings = app(Settings::class);
        $this->assertNull($settings->visionModelId());
    }

    public function test_save_with_invalid_embedding_model_does_not_dispatch_reembed(): void
    {
        Queue::fake();

        // El modelo chat no tiene capability embedding: error, no hay nada guardado
        Livewire::test(Index::class)
            ->set('knowledgeEmbeddingModelId', $this->chatModel->id)
            ->call('guardar')
            ->assertHasErrors('knowledgeEmbeddingModelId');

        Queue::assertNotPushed(KnowledgeReembed::class);
    }

    /* ── disparo del re-embedding ───────────────── */

    public function test_embedding_model_change_dispatches_reembed(): void
    {
        Queue::fake();

        Livewire::test(Index::class)
            ->set('knowledgeEmbeddingModelId', $this->embeddingModel->id)
            ->call('guardar');

        Queue::assertPushed(KnowledgeReembed::class, 1);
    }

    public function test_embedding_model_save_without_change_does_not_dispatch_reembed(): void
    {
        Queue::fake();

        $settings = app(Settings::class);
        $settings->setEmbeddingModelId($this->embeddingModel->id);

        // Ya está el mismo modelo: solo se guarda (sin cambio) -> sin job
        Livewire::test(Index::class)
            ->set('knowledgeEmbeddingModelId', $this->embeddingModel->id)
            ->call('guardar');

        Queue::assertNotPushed(KnowledgeReembed::class);
    }

    public function test_vision_model_change_does_not_dispatch_reembed(): void
    {
        Queue::fake();

        Livewire::test(Index::class)
            ->set('knowledgeVisionModelId', $this->visionModel->id)
            ->call('guardar');

        Queue::assertNotPushed(KnowledgeReembed::class);
    }

    public function test_vision_model_selection_persists(): void
    {
        Livewire::test(Index::class)
            ->set('knowledgeVisionModelId', $this->visionModel->id)
            ->call('guardar');

        $settings = app(Settings::class);
        $this->assertSame($this->visionModel->id, $settings->visionModelId());
    }
}
