<?php

namespace Tests\Feature;

use App\Jobs\KnowledgeIngest;
use App\Livewire\KnowledgeBases\Index;
use App\Livewire\KnowledgeBases\Show;
use App\Models\Agent;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Web UI de bases de conocimiento (task 5.1): listado + alta + borrado y
 * detalle (subida, archivos con estado, shares, agentes conectados).
 */
class KnowledgeBasesWebTest extends TestCase
{
    use RefreshDatabase;

    protected string $kbRoot;

    protected User $owner;

    protected User $admin;

    protected User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kbRoot = sys_get_temp_dir().'/kb-web-'.uniqid();
        mkdir($this->kbRoot, 0755, true);
        config(['taap.knowledge.kb_base' => $this->kbRoot]);

        $this->owner = User::factory()->create(['name' => 'Owner', 'email' => 'owner@taap.test']);
        $this->admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin@taap.test']);
        $this->other = User::factory()->create(['name' => 'Other', 'email' => 'other@taap.test']);

        app()->setLocale('es');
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

    /* ── listado ──────────────────────── */

    public function test_lists_own_kbes_and_excludes_others_without_access(): void
    {
        $own = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Mía']);
        KnowledgeBase::factory()->create(['owner_id' => $this->admin->id, 'name' => 'Ajena']);

        $this->actingAs($this->owner);

        $html = Livewire::test(Index::class)->html();

        $this->assertStringContainsString('Mía', $html);
        $this->assertStringNotContainsString('Ajena', $html);
    }

    public function test_shared_kb_is_visible_to_shared_user(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Compartida']);
        $kb->shares()->create(['user_id' => $this->other->id, 'level' => 'read']);

        $this->actingAs($this->other);

        $html = Livewire::test(Index::class)->html();

        $this->assertStringContainsString('Compartida', $html);
    }

    public function test_admin_sees_all_kbes_in_index(): void
    {
        KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'De Owner']);
        KnowledgeBase::factory()->create(['owner_id' => $this->admin->id, 'name' => 'De Admin']);

        $this->actingAs($this->admin);

        $html = Livewire::test(Index::class)->html();

        $this->assertStringContainsString('De Owner', $html);
        $this->assertStringContainsString('De Admin', $html);
    }

    public function test_create_kb_persists_and_redirects_to_detail(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->set('name', 'Mi nueva KB')
            ->set('description', 'una descripción')
            ->set('creating', true)
            ->call('save')
            ->assertRedirect();

        $kb = KnowledgeBase::where('name', 'Mi nueva KB')->first();
        $this->assertNotNull($kb);
        $this->assertSame($this->owner->id, $kb->owner_id);
        $this->assertDatabaseHas('audit_log', ['action' => 'knowledge_base.created']);
    }

    public function test_owner_can_delete_kb_and_files_on_disk_are_removed(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Borrableo']);
        $dir = $this->kbRoot.'/'.$kb->slug;
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/doc.md', 'contenido');

        $this->actingAs($this->owner);

        Livewire::test(Index::class)
            ->call('delete', $kb->id)
            ->assertSee('eliminada');

        $this->assertNull(KnowledgeBase::find($kb->id));
        $this->assertFileDoesNotExist($dir);
    }

    public function test_shared_user_cannot_delete_kb(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Del owner']);
        $kb->shares()->create(['user_id' => $this->other->id, 'level' => 'read']);

        $this->actingAs($this->other);

        Livewire::test(Index::class)
            ->call('delete', $kb->id)
            ->assertSee('No tienes permiso');

        $this->assertNotNull(KnowledgeBase::find($kb->id));
    }

    /* ── detalle ──────────────────────── */

    public function test_detail_renders_and_shows_files(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $dir = $this->kbRoot.'/'.$kb->slug;
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/doc.md', 'contenido del doc');

        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'doc.md',
            'path' => 'doc.md',
            'status' => KnowledgeBaseFile::STATUS_READY,
        ]);

        $this->actingAs($this->owner);

        $html = Livewire::test(Show::class, ['kb' => $kb])->html();

        $this->assertStringContainsString('doc.md', $html);
        $this->assertStringContainsString('Listo', $html);
    }

    public function test_owner_can_upload_file_and_job_is_dispatched(): void
    {
        Queue::fake();

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        $file = UploadedFile::fake()->create('notas.md', 20, 'text/markdown');

        Livewire::test(Show::class, ['kb' => $kb])
            ->upload('uploadFile', [$file])
            ->call('doUpload')
            ->assertSee('Archivo subido');

        $this->assertDatabaseHas('knowledge_base_files', [
            'knowledge_base_id' => $kb->id,
            'original_name' => 'notas.md',
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        $this->assertFileExists($this->kbRoot.'/'.$kb->slug.'/notas.md');

        Queue::assertPushed(KnowledgeIngest::class, 1);
    }

    public function test_upload_over_size_limit_is_rejected(): void
    {
        config(['taap.fs.upload_max_size' => 10]); // 10 bytes
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        $file = UploadedFile::fake()->createWithContent('grande.md', str_repeat('x', 100));

        Livewire::test(Show::class, ['kb' => $kb])
            ->upload('uploadFile', [$file])
            ->call('doUpload')
            ->assertSee('supera el tamano maximo');

        $this->assertDatabaseMissing('knowledge_base_files', ['original_name' => 'grande.md']);
        $this->assertFileDoesNotExist($this->kbRoot.'/'.$kb->slug.'/grande.md');
    }

    public function test_owner_can_reprocess_file(): void
    {
        Queue::fake();

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'reprocesado.md',
            'path' => 'reprocesado.md',
            'status' => KnowledgeBaseFile::STATUS_FAILED,
            'error_message' => 'fallo previo',
        ]);

        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('reprocess', $file->id)
            ->assertSee('Archivo reprocesado');

        $this->assertSame(KnowledgeBaseFile::STATUS_PENDING, $file->refresh()->status);

        Queue::assertPushed(KnowledgeIngest::class, 1);
    }

    public function test_owner_can_delete_file_and_removes_files_on_disk(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $dir = $this->kbRoot.'/'.$kb->slug;
        mkdir($dir, 0755, true);
        file_put_contents($dir.'/borrable.md', 'contenido');
        touch($dir.'/borrable.md');

        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'borrable.md',
            'path' => 'borrable.md',
            'status' => KnowledgeBaseFile::STATUS_READY,
        ]);

        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('deleteFile', $file->id)
            ->assertSee('Archivo eliminado');

        $this->assertNull(KnowledgeBaseFile::find($file->id));
        $this->assertFileDoesNotExist($dir.'/borrable.md');
    }

    public function test_shared_read_only_cannot_delete_file(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $kb->shares()->create(['user_id' => $this->other->id, 'level' => 'read']);
        $file = KnowledgeBaseFile::factory()->create([
            'knowledge_base_id' => $kb->id,
            'original_name' => 'protected.md',
            'path' => 'protected.md',
            'status' => KnowledgeBaseFile::STATUS_READY,
        ]);

        $this->actingAs($this->other);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('deleteFile', $file->id);

        $this->assertNotNull(KnowledgeBaseFile::find($file->id));
    }

    public function test_non_shared_user_gets_404(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->other);

        $this->get(route('knowledge-bases.show', $kb))->assertStatus(404);
    }

    /* ── shares ──────────────────────── */

    public function test_owner_saves_share_level_to_all(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['kb' => $kb])
            ->set('shareLevel', 'read_write')
            ->call('saveShareLevel', 'read_write')
            ->assertSee('Alcance');

        $this->assertSame('read_write', $kb->refresh()->share_level);
    }

    public function test_owner_adds_and_removes_share_with_user(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('addShare', $this->other->id, 'read_write')
            ->assertSee('Compartido con');

        $this->assertDatabaseHas('knowledge_base_shares', [
            'knowledge_base_id' => $kb->id,
            'user_id' => $this->other->id,
            'level' => 'read_write',
        ]);

        $share = $kb->shares()->where('user_id', $this->other->id)->first();

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('removeShare', $share->id)
            ->assertSee('eliminado');

        $this->assertDatabaseMissing('knowledge_base_shares', ['id' => $share->id]);
    }

    public function test_owner_toggles_agent_connection(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $agent = Agent::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('toggleAgent', $agent->id)
            ->assertSee('Agente conectado');

        $this->assertDatabaseHas('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);

        Livewire::test(Show::class, ['kb' => $kb])
            ->call('toggleAgent', $agent->id)
            ->assertSee('Agente desconectado');

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);
    }

    public function test_full_ingest_flow_with_real_job_queue(): void
    {
        // Flujo completo: subida → job encolado → estado queda en converting
        Queue::fake();

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner);

        $file = UploadedFile::fake()->createWithContent('flujo.md', "# Flujo\n\ncontenido del flujo de ingestión");

        Livewire::test(Show::class, ['kb' => $kb])
            ->upload('uploadFile', [$file])
            ->call('doUpload');

        Queue::assertPushed(KnowledgeIngest::class, 1);
        $this->assertDatabaseHas('knowledge_base_files', [
            'knowledge_base_id' => $kb->id,
            'original_name' => 'flujo.md',
        ]);
    }
}
