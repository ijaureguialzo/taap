<?php

namespace Tests\Feature\Api;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Endpoints de grants de «permitir siempre» (agent-approval-grants, API):
 * POST persiste el grant y lo audita (admin), DELETE lo revoca, la lista
 * refleja los grants del agente, y un 404 de otro usuario's agente.
 */
class ApprovalGrantsApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $admin;
    protected User $outsider;

    protected Agent $agent;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/taap-grants-api-tests-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);

        $this->owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana-'.uniqid().'@t.test']);
        $this->admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin-'.uniqid().'@t.test']);
        $this->outsider = User::factory()->create(['name' => 'Out', 'email' => 'out-'.uniqid().'@t.test']);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Asistente '.uniqid(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->base);
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
            $p = $dir.'/'.$file;
            is_dir($p) ? $this->rrmdir($p) : unlink($p);
        }
        rmdir($dir);
    }

    private function authAs(User $user): void
    {
        $this->actingAs($user, 'sanctum');
    }

    public function test_store_persists_grant_and_returns_201(): void
    {
        $this->authAs($this->owner);

        $response = $this->postJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', [
            'command' => '  git   status  ',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('grant.command', 'git status');

        $this->assertDatabaseHas('agent_approval_grants', [
            'agent_id' => $this->agent->id,
            'command' => 'git status',
        ]);
    }

    public function test_list_shows_only_this_agents_grants(): void
    {
        $this->authAs($this->owner);

        $other = Agent::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Otro '.uniqid(),
        ]);

        $this->postJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', ['command' => 'git status'])->assertStatus(201);
        $this->postJson('/api/v1/agents/'.$other->id.'/approval-grants', ['command' => 'docker ps'])->assertStatus(201);

        $response = $this->getJson('/api/v1/agents/'.$this->agent->id.'/approval-grants');
        $response->assertStatus(200);

        $commands = array_column($response->json('grants'), 'command');
        $this->assertSame(['git status'], $commands);
    }

    public function test_destroy_revokes_grant(): void
    {
        $this->authAs($this->owner);

        $this->postJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', ['command' => 'npm test'])->assertStatus(201);

        $response = $this->deleteJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', ['command' => 'npm test']);

        $response->assertStatus(200)->assertJsonPath('revoked', true);
        $this->assertDatabaseMissing('agent_approval_grants', [
            'agent_id' => $this->agent->id,
            'command' => 'npm test',
        ]);
    }

    public function test_admin_audit_on_grant(): void
    {
        $this->authAs($this->admin);

        $this->postJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', ['command' => 'git status'])->assertStatus(201);

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->admin->id,
            'action' => 'agent.approval.granted',
            'target_type' => 'agent',
            'target_id' => (string) $this->agent->id,
        ]);
    }

    public function test_outsider_gets_404(): void
    {
        $this->authAs($this->outsider);

        $this->postJson('/api/v1/agents/'.$this->agent->id.'/approval-grants', ['command' => 'git status'])
            ->assertStatus(404);
        $this->getJson('/api/v1/agents/'.$this->agent->id.'/approval-grants')
            ->assertStatus(404);
    }
}
