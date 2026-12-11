<?php

namespace Tests\Feature;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Services\EmbeddingClient;
use App\Services\KnowledgeChunker;
use App\Services\KnowledgeConverter;
use App\Services\KnowledgePipeline;
use App\Services\VisionCaptioner;
use App\Support\EmbeddingSchema;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pipeline de ingestión + re-embedding (task 4.5) sobre BD sqlite (sin
 * pgvector): /data/kb simula el root, el esquema vector es no-op y el
 * embedding se mockea (no se llama a red).
 */
class KnowledgePipelineTest extends TestCase
{
    use RefreshDatabase;

    protected string $kbRoot;

    protected User $owner;

    protected ModelProvider $provider;

    protected Model $embeddingModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kbRoot = sys_get_temp_dir().'/kb-test-'.uniqid();
        mkdir($this->kbRoot, 0755, true);

        $this->owner = User::factory()->create();

        $this->provider = ModelProvider::factory()->create([
            'name' => 'prov-embed',
            'type' => 'openai',
            'base_url' => 'http://gw.local:8000/v1',
            'api_key' => 'sk-test',
            'created_by' => $this->owner->id,
        ]);

        $this->embeddingModel = Model::factory()->create([
            'provider_id' => $this->provider->id,
            'model_id' => 'embedding-model',
            'name' => 'Embedding 4',
            'capabilities' => ['embedding'],
            'embedding_dim' => 4,
        ]);

        $this->settings()->setEmbeddingModelId($this->embeddingModel->id);
    }

    protected function tearDown(): void
    {
        $this->deleteRecursive($this->kbRoot);

        parent::tearDown();
    }

    protected function deleteRecursive(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    protected function settings(): Settings
    {
        return app(Settings::class);
    }

    /** Stub determinista: 1 vector por texto, dimensiones según el modelo. */
    protected function stubEmbedder(): EmbeddingClient
    {
        $dim = (int) $this->embeddingModel->embedding_dim;

        return new class($dim) extends EmbeddingClient
        {
            public function __construct(private int $dim) {}

            public function embedBatch(ModelProvider $provider, Model $model, array $texts): array
            {
                return array_map(fn ($_) => array_fill(0, $this->dim, 0.5), $texts);
            }
        };
    }

    protected function pipeline(string $binary = 'markitdown'): KnowledgePipeline
    {
        return new KnowledgePipeline(
            new KnowledgeConverter($binary),
            $this->stubEmbedder(),
            app(KnowledgeChunker::class),
            app(VisionCaptioner::class),
            $this->settings(),
            app(EmbeddingSchema::class),
        );
    }

    protected function kb(): KnowledgeBase
    {
        return KnowledgeBase::factory()->create([
            'owner_id' => $this->owner->id,
            'slug' => 'kb-test',
            'name' => 'KB Test',
        ]);
    }

    protected function fileOnDisk(string $name, string $content, string $kbSlug = 'kb-test'): KnowledgeBaseFile
    {
        $dir = $this->kbRoot.'/'.$kbSlug;
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($dir.'/'.$name, $content);

        return KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $this->kb()->id,
            'original_name' => $name,
            'mime' => 'text/markdown',
            'path' => $name,
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);
    }

    /* ── ingest ────────────────────────────── */

    public function test_ingest_markdown_file_reaches_ready_with_chunks(): void
    {
        $file = $this->fileOnDisk('notas.md', "# Notas\n\n".str_repeat('texto de muestra. ', 300));

        $this->pipeline()->ingest($file->load('knowledgeBase'), $this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->status);
        $this->assertNull($file->error_message);

        $chunks = $file->chunks()->orderBy('ord')->get();
        $this->assertGreaterThan(1, $chunks->count());
        $this->assertSame(0, $chunks->first()->ord);
        $this->assertStringContainsString('Notas', $chunks->first()->content);

        // El .md derivado existe junto al original
        $this->assertFileExists($this->kbRoot.'/kb-test/notas.md');
    }

    public function test_ingest_is_idempotent_after_reprocessing(): void
    {
        $file = $this->fileOnDisk('idem.md', "# Idem\n\n".str_repeat('párrafo. ', 200));

        $pipeline = $this->pipeline();
        $pipeline->ingest($file->load('knowledgeBase'), $this->kbRoot);
        $firstCount = $file->chunks()->count();

        $pipeline->ingest($file->load('knowledgeBase'), $this->kbRoot);
        $secondCount = $file->chunks()->count();

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame($firstCount, $secondCount);
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->refresh()->status);
    }

    public function test_ingest_without_embedding_model_fails_with_clear_message(): void
    {
        app(Settings::class)->setEmbeddingModelId(null);
        $file = $this->fileOnDisk('sin-modelo.md', 'contenido de prueba');

        $this->pipeline()->ingest($file->load('knowledgeBase'), $this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
        $this->assertStringContainsString('modelo de embeddings', (string) $file->error_message);
        $this->assertSame(0, $file->chunks()->count());
    }

    public function test_ingest_unsupported_extension_fails(): void
    {
        $file = $this->fileOnDisk('prohibido.bin', 'contenido');

        $this->pipeline()->ingest($file->load('knowledgeBase'), $this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
        $this->assertStringContainsString('formato no soportado', (string) $file->error_message);
    }

    public function test_ingest_missing_original_file_fails(): void
    {
        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $this->kb()->id,
            'original_name' => 'inexistente.md',
            'path' => 'inexistente.md',
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        $this->pipeline()->ingest($file->load('knowledgeBase'), $this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
    }

    public function test_ingest_document_file_converts_via_markitdown(): void
    {
        $binary = '/tmp/kb-venv/bin/markitdown';
        if (! is_file($binary)) {
            $this->markTestSkipped('markitdown no disponible en /tmp/kb-venv');
        }

        // fixture.md también acepta input directo; usamos un documento real:
        // el fixture PDF de la conversión (copiado a KB temp)
        $fixture = dirname(__DIR__).'/Fixtures/kb/fixture.pdf';
        $dir = $this->kbRoot.'/kb-test';
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        copy($fixture, $dir.'/fixture.pdf');

        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $this->kb()->id,
            'original_name' => 'fixture.pdf',
            'mime' => 'application/pdf',
            'path' => 'fixture.pdf',
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        $this->pipeline($binary)->ingest($file->load('knowledgeBase'), $this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->status);
        $this->assertSame(1, $file->chunks()->count()); // un chunk pequeño del fixture
    }

    /* ── reembed ──────────────────────────── */

    public function test_reembed_all_reconstructs_chunks_from_derived_markdown(): void
    {
        $file = $this->fileOnDisk('reemb.md', "# Re-embed\n\n".str_repeat('contenido re-embed. ', 200));

        $pipeline = $this->pipeline();
        $pipeline->ingest($file->load('knowledgeBase'), $this->kbRoot);
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->refresh()->status);

        // Borrar los chunks como si el modelo hubiera cambiado
        $file->chunks()->delete();
        $this->assertSame(0, $file->chunks()->count());

        $pipeline->reembedAll($this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->status);
        $this->assertGreaterThan(1, $file->chunks()->count());
        $this->assertStringContainsString('Re-embed', $file->chunks()->first()->content);
    }

    public function test_reembed_all_fails_gracefully_on_missing_derived_file(): void
    {
        $file = $this->fileOnDisk('sin-derivado.md', "# X\n\ncontenido");
        $file->update(['status' => KnowledgeBaseFile::STATUS_READY]);

        // Eliminar el .md derivado directamente para forzar el camino fallido
        @unlink($this->kbRoot.'/kb-test/sin-derivado.md');

        $this->pipeline()->reembedAll($this->kbRoot);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
        $this->assertStringContainsString('markdown', (string) $file->error_message);
    }
}
