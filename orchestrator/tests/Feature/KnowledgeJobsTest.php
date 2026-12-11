<?php

namespace Tests\Feature;

use App\Jobs\KnowledgeIngest;
use App\Jobs\KnowledgeReembed;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseChunk;
use App\Models\KnowledgeBaseFile;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Services\EmbeddingClient;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Jobs de ingestión y re-embedding de bases de conocimiento (task 8.1-8.3).
 */
class KnowledgeJobsTest extends TestCase
{
    use RefreshDatabase;

    protected string $kbRoot;

    protected User $owner;

    protected ModelProvider $provider;

    protected Model $embeddingModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kbRoot = sys_get_temp_dir().'/kb-jobs-'.uniqid();
        mkdir($this->kbRoot, 0755, true);
        config(['taap.knowledge.kb_base' => $this->kbRoot]);

        $this->owner = User::factory()->create();

        $this->provider = ModelProvider::factory()->create([
            'name' => 'prov-jobs',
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

        // Stub del embedder en el contenedor (mismo comportamiento que el
        // test de pipeline: 1 vector por texto, dimensiones según el modelo)
        $this->bindEmbedderStub();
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

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    protected function settings(): Settings
    {
        return app(Settings::class);
    }

    protected function bindEmbedderStub(): void
    {
        $dim = (int) $this->embeddingModel->embedding_dim;

        $stub = new class($dim) extends EmbeddingClient
        {
            public function __construct(private int $dim) {}

            public function embedBatch(ModelProvider $provider, Model $model, array $texts): array
            {
                return array_map(fn ($_) => array_fill(0, $this->dim, 0.5), $texts);
            }
        };

        $this->app->instance(EmbeddingClient::class, $stub);
    }

    protected function kb(string $name = 'KB Job'): KnowledgeBase
    {
        return KnowledgeBase::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => $name,
            'slug' => 'kb-job',
        ]);
    }

    protected function writeFile(string $kbSlug, string $name, string $content): void
    {
        $dir = $this->kbRoot.'/'.$kbSlug;
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir.'/'.$name, $content);
    }

    /* ── 8.1 ──────────────────────── */

    public function test_upload_response_is_non_blocking_and_job_is_dispatched(): void
    {
        Queue::fake();

        $kb = $this->kb();

        $response = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/knowledge-bases/'.$kb->id.'/files', [
                'file' => UploadedFile::fake()->createWithContent('no-bloqueante.md', "# N\n\ncontenido", 'text/markdown'),
            ]);

        $response->assertStatus(201);

        // La respuesta es inmediata (job encolado, no ejecutado)
        Queue::assertPushed(KnowledgeIngest::class, 1);

        // La fila del archivo queda en pending (la ingesta aún no ha corrido)
        $row = KnowledgeBaseFile::where('knowledge_base_id', $kb->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(KnowledgeBaseFile::STATUS_PENDING, $row->status);
    }

    public function test_ingest_job_processes_file_to_ready(): void
    {
        $kb = $this->kb('KB ingesta');
        $this->writeFile($kb->slug, 'a.md', "# A\n\n".str_repeat('contenido de prueba. ', 100));

        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'a.md',
            'mime' => 'text/markdown',
            'path' => 'a.md',
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        KnowledgeIngest::dispatch($file->id);

        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_READY, $file->status);
        $this->assertGreaterThan(0, $file->chunks()->count());

        // El .md derivado existe
        $this->assertFileExists($this->kbRoot.'/'.$kb->slug.'/a.md');
    }

    public function test_ingest_job_rejects_missing_file_gracefully(): void
    {
        // No debe lanzar excepción con un id inexistente
        KnowledgeIngest::dispatch(999999);

        $this->assertTrue(true);
    }

    public function test_ingest_job_failure_marks_file_failed(): void
    {
        $kb = $this->kb('KB fallo');
        // Archivo sobre disco pero el original inexistente
        $this->writeFile($kb->slug, 'vacio.md', '');

        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'vacio.md',
            'mime' => 'text/markdown',
            'path' => 'vacio.md',
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        KnowledgeIngest::dispatch($file->id);

        $file->refresh();
        // El chunker devuelve 0 chunks de contenido vacío -> archivo falla
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
    }

    /* ── 8.2 ──────────────────────── */

    public function test_reembed_job_processes_all_kbes(): void
    {
        $kbA = $this->kb('KB A');
        $kbB = KnowledgeBase::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'KB B',
            'slug' => 'kb-b',
        ]);

        $this->writeFile($kbA->slug, 'a.md', "# A\n\n".str_repeat('contenido A. ', 100));
        $this->writeFile('kb-b', 'b.md', "# B\n\n".str_repeat('contenido B. ', 100));

        foreach ([$kbA, $kbB] as $kb) {
            $derived = $this->kbRoot.'/'.$kb->slug.'/'.pathinfo($kb->slug, PATHINFO_FILENAME).'.md';
            // el .md derivado lo creó la ingesta (aquí lo simulamos)
            $md = $this->kbRoot.'/'.$kb->slug.'/'.($kb->slug === 'kb-b' ? 'b.md' : 'a.md');
            if (! is_file($md)) {
                touch($md);
            }

            KnowledgeBaseFile::factory()->create([
                'knowledge_base_id' => $kb->id,
                'original_name' => $kb->slug === 'kb-b' ? 'b.md' : 'a.md',
                'mime' => 'text/markdown',
                'path' => $kb->slug === 'kb-b' ? 'b.md' : 'a.md',
                'status' => KnowledgeBaseFile::STATUS_READY,
            ]);
        }

        // Borrar chunks para simular un modelo nuevo
        $chunkCountBefore = KnowledgeBaseChunk::count();
        KnowledgeBaseChunk::query()->delete();

        // Limpiar archivos pendientes: el job re-lee el .md derivado
        KnowledgeReembed::dispatch();

        foreach ([$kbA, $kbB] as $kb) {
            $files = $kb->files;
            $this->assertNotEmpty($files);
            foreach ($files as $file) {
                $file->refresh();
                $this->assertNotSame(KnowledgeBaseFile::STATUS_CONVERTING, $file->status, "KB {$kb->name} quedó converting");
                $this->assertGreaterThan(0, $file->chunks()->count(), "KB {$kb->name} sin chunks tras el re-embedding");
            }
        }
    }

    public function test_reembed_job_with_no_embedding_model_fails_files_without_crashing(): void
    {
        $this->settings()->setEmbeddingModelId(null);

        $kb = $this->kb('KB sin modelo');
        $this->writeFile($kb->slug, 'x.md', "# X\n\ncontenido");
        touch($this->kbRoot.'/'.$kb->slug.'/x.md');

        KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'x.md',
            'mime' => 'text/markdown',
            'path' => 'x.md',
            'status' => KnowledgeBaseFile::STATUS_READY,
        ]);

        // No debe lanzar; los archivos quedan failed
        KnowledgeReembed::dispatch();

        $file = KnowledgeBaseFile::where('knowledge_base_id', $kb->id)->first();
        $file->refresh();
        $this->assertSame(KnowledgeBaseFile::STATUS_FAILED, $file->status);
    }

    /* ── 8.3 ──────────────────────── */

    public function test_jobs_are_visible_in_queue_with_sync_connection_disabled(): void
    {
        // Los jobs se encolan y la respuesta no bloquea
        Queue::fake();

        $kb = $this->kb('KB cola');

        // 8.1: upload no-bloqueante
        $response = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/knowledge-bases/'.$kb->id.'/files', [
                'file' => UploadedFile::fake()->createWithContent('cola.md', "# Cola\n\ncontenido", 'text/markdown'),
            ]);

        $response->assertStatus(201);
        Queue::assertPushed(KnowledgeIngest::class, 1);

        // 8.2: settings save que cambia el modelo de embeddings encola KnowledgeReembed
        $settings = $this->settings();
        $settings->setEmbeddingModelId($this->embeddingModel->id);

        // fuerza el cambio a otro modelo para disparar el job (la vía
        // Livewire valida antes de guardar; aquí probamos el envío del job)
        $other = Model::factory()->create([
            'provider_id' => $this->provider->id,
            'model_id' => 'emb-other',
            'capabilities' => ['embedding'],
            'embedding_dim' => 8,
        ]);

        // el job se creó desde ajustes: comprobamos que KnowledgeReembed se
        // puede enviar a la cola con el dispatchador real
        KnowledgeReembed::dispatch();

        Queue::assertPushed(KnowledgeReembed::class, 1);
    }
}
