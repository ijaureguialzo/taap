<?php

namespace Tests\Feature\Api;

use App\Jobs\KnowledgeIngest;
use App\Models\Agent;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * API v1 de bases de conocimiento (task 6.1): paridad web con el mismo
 * criterio de permisos (owner/admin/shares read/read_write).
 */
class KnowledgeBaseApiTest extends TestCase
{
    use RefreshDatabase;

    protected string $kbRoot;

    protected User $owner;

    protected User $admin;

    protected User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kbRoot = sys_get_temp_dir().'/kb-api-'.uniqid();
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

    /* ── CRUD ──────────────────────── */

    public function test_owner_lists_only_visible_kbes(): void
    {
        KnowledgeBase::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Mía']);
        KnowledgeBase::factory()->create(['owner_id' => $this->admin->id, 'name' => 'De admin']);

        $response = $this->actingAs($this->owner, 'sanctum')->getJson('/api/v1/knowledge-bases');

        $response->assertOk();
        $names = collect($response->json('knowledge_bases'))->pluck('name')->all();
        $this->assertContains('Mía', $names);
        $this->assertNotContains('De admin', $names);
    }

    public function test_owner_creates_kb(): void
    {
        $response = $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/knowledge-bases', [
            'name' => 'API KB',
            'description' => 'desc',
        ]);

        $response->assertStatus(201);
        $this->assertSame('API KB', $response->json('knowledge_base.name'));
        $this->assertSame($this->owner->id, $response->json('knowledge_base.owner_id'));
    }

    public function test_owner_updates_kb_and_admin_can_delete_others_kb(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/v1/knowledge-bases/'.$kb->id, [
            'name' => 'Renombrada',
            'description' => 'nueva',
        ])->assertOk()->assertJsonPath('knowledge_base.name', 'Renombrada');

        $this->actingAs($this->admin, 'sanctum')->deleteJson('/api/v1/knowledge-bases/'.$kb->id)->assertOk();

        $this->assertNull(KnowledgeBase::find($kb->id));
    }

    public function test_non_shared_user_gets_404_on_show(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->other, 'sanctum')->getJson('/api/v1/knowledge-bases/'.$kb->id)->assertStatus(404);
    }

    public function test_read_only_share_cannot_update(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $kb->shares()->create(['user_id' => $this->other->id, 'level' => 'read']);

        $this->actingAs($this->other, 'sanctum')->putJson('/api/v1/knowledge-bases/'.$kb->id, [
            'name' => 'Intruso',
        ])->assertStatus(403);
    }

    /* ── archivos ──────────────────────── */

    public function test_owner_lists_files_and_upload_creates_and_queues_job(): void
    {
        Queue::fake();

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $file = UploadedFile::fake()->createWithContent('notas.md', "# Nota\n\ncontenido", 'text/markdown');

        $response = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/knowledge-bases/'.$kb->id.'/files', [
                'file' => $file,
            ]);

        $response->assertStatus(201);
        $this->assertSame('notas.md', $response->json('file.original_name'));
        $this->assertSame(KnowledgeBaseFile::STATUS_PENDING, $response->json('file.status'));
        $this->assertFileExists($this->kbRoot.'/'.$kb->slug.'/notas.md');

        Queue::assertPushed(KnowledgeIngest::class, 1);

        $list = $this->actingAs($this->owner, 'sanctum')->getJson('/api/v1/knowledge-bases/'.$kb->id.'/files');
        $list->assertOk();
        $this->assertCount(1, $list->json('files'));
    }

    public function test_share_read_can_list_files_but_not_upload(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $kb->files()->create([
            'original_name' => 'a.md', 'mime' => 'text/markdown', 'path' => 'a.md', 'size_bytes' => 100, 'status' => KnowledgeBaseFile::STATUS_READY,
        ]);
        $kb->shares()->create(['user_id' => $this->other->id, 'level' => 'read']);

        $list = $this->actingAs($this->other, 'sanctum')->getJson('/api/v1/knowledge-bases/'.$kb->id.'/files');
        $list->assertOk();
        $this->assertCount(1, $list->json('files'));

        $file = UploadedFile::fake()->createWithContent('b.md', '# B');

        $this->actingAs($this->other, 'sanctum')
            ->post('/api/v1/knowledge-bases/'.$kb->id.'/files', ['file' => $file])
            ->assertStatus(403);
    }

    public function test_upload_over_size_limit_returns_413(): void
    {
        config(['taap.fs.upload_max_size' => 10]);

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        $file = UploadedFile::fake()->createWithContent('grande.md', str_repeat('x', 100));

        $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/knowledge-bases/'.$kb->id.'/files', ['file' => $file])
            ->assertStatus(413);
    }

    public function test_reprocess_and_delete_file_via_api(): void
    {
        Queue::fake();

        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $file = $kb->files()->create([
            'original_name' => 'r.md', 'mime' => 'text/markdown', 'path' => 'r.md', 'size_bytes' => 10,
            'status' => KnowledgeBaseFile::STATUS_FAILED, 'error_message' => 'fallo',
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/knowledge-bases/'.$kb->id.'/files/'.$file->id.'/reprocess')
            ->assertOk()
            ->assertJsonPath('file.status', KnowledgeBaseFile::STATUS_PENDING);

        Queue::assertPushed(KnowledgeIngest::class, 1);

        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson('/api/v1/knowledge-bases/'.$kb->id.'/files/'.$file->id)
            ->assertOk();

        $this->assertNull(KnowledgeBaseFile::find($file->id));
    }

    /* ── shares ──────────────────────── */

    public function test_owner_manages_shares_and_share_level(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);

        // share an image
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/knowledge-bases/'.$kb->id.'/shares', [
            'user_id' => $this->other->id,
            'level' => 'read_write',
        ])->assertStatus(201);

        $this->assertDatabaseHas('knowledge_base_shares', [
            'knowledge_base_id' => $kb->id,
            'user_id' => $this->other->id,
            'level' => 'read_write',
        ]);

        // update share level
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/knowledge-bases/'.$kb->id.'/shares', [
            'user_id' => $this->other->id,
            'level' => 'read',
        ])->assertStatus(201);

        $this->assertDatabaseHas('knowledge_base_shares', [
            'knowledge_base_id' => $kb->id,
            'user_id' => $this->other->id,
            'level' => 'read',
        ]);

        // share-level "all"
        $this->actingAs($this->owner, 'sanctum')->putJson('/api/v1/knowledge-bases/'.$kb->id.'/share-level', [
            'share_level' => 'read',
        ])->assertJsonPath('share_level', 'read');

        // shares list
        $list = $this->actingAs($this->owner, 'sanctum')->getJson('/api/v1/knowledge-bases/'.$kb->id.'/shares');
        $list->assertOk();
        $this->assertCount(1, $list->json('shares'));

        // remove share
        $shareId = (int) $list->json('shares.0.id');
        $this->actingAs($this->owner, 'sanctum')->deleteJson('/api/v1/knowledge-bases/'.$kb->id.'/shares/'.$shareId)->assertOk();
        $this->assertDatabaseMissing('knowledge_base_shares', ['id' => $shareId]);
    }

    /* ── agentes ──────────────────────── */

    public function test_owner_connects_and_disconnects_agent(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $agent = Agent::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/knowledge-bases/'.$kb->id.'/agents', [
            'agent_id' => $agent->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);

        $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/knowledge-bases/'.$kb->id.'/agents', [
            'agent_id' => $agent->id,
        ])->assertStatus(422);

        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson('/api/v1/knowledge-bases/'.$kb->id.'/agents/'.$agent->id)
            ->assertOk();

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);
    }

    public function test_agent_list_shows_connected_agents(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->owner->id]);
        $agent = Agent::factory()->create(['owner_id' => $this->owner->id]);
        $kb->agentConnections()->create(['agent_id' => $agent->id]);

        $list = $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/knowledge-bases/'.$kb->id.'/agents');

        $list->assertOk();
        $this->assertCount(1, $list->json('agents'));
        $this->assertSame($agent->name, $list->json('agents.0.agent.name'));
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/knowledge-bases')
            ->assertStatus(401);
    }
}
