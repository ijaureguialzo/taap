<?php

namespace Tests\Feature\Api;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use App\Services\ApprovalGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API v1 de grants «permitir siempre» (3.2): listar y revocar por agente.
 * Owner y admin; 404 para los demás (no existe y no es tuyo).
 */
class AgentApprovalGrantsApiTest extends TestCase
{
    use RefreshDatabase;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/taap-grants-api-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);
    }

    protected function tearDown(): void
    {
        $base = $this->base;
        parent::tearDown();
        if (is_dir($base)) {
            exec('rm -rf '.escapeshellarg($base));
        }
    }

    protected function filePayload(Agent $agent): ?array
    {
        $path = $this->base.'/'.$agent->id.'/data/approvals.json';
        if (! file_exists($path)) {
            return null;
        }

        return json_decode(file_get_contents($path), true);
    }

    protected function makeAgentWithGrant(User $owner): array
    {
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $grant = AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'git status',
            'created_by' => $owner->id,
        ]);

        return [$agent, $grant];
    }

    public function test_owner_lists_grants(): void
    {
        $owner = User::factory()->create();
        [$agent, $grant] = $this->makeAgentWithGrant($owner);
        $this->actingAs($owner, 'sanctum');

        $this->getJson("/api/v1/agents/{$agent->id}/approval-grants")
            ->assertOk()
            ->assertJsonCount(1, 'grants')
            ->assertJsonPath('grants.0.display', 'git status')
            ->assertJsonPath('grants.0.grant_key', $grant->grant_key)
            ->assertJsonPath('grants.0.created_by.id', $owner->id);
    }

    public function test_admin_lists_any_agents_grants(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->admin()->create();
        [$agent, $grant] = $this->makeAgentWithGrant($owner);
        $this->actingAs($admin, 'sanctum');

        $this->getJson("/api/v1/agents/{$agent->id}/approval-grants")
            ->assertOk()
            ->assertJsonCount(1, 'grants');
    }

    public function test_non_owner_is_denied_404(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        [$agent] = $this->makeAgentWithGrant($owner);
        $this->actingAs($other, 'sanctum');

        $this->getJson("/api/v1/agents/{$agent->id}/approval-grants")
            ->assertStatus(404);
    }

    public function test_owner_revokes_grant_and_file_is_regenerated(): void
    {
        $owner = User::factory()->create();
        [$agent, $grant] = $this->makeAgentWithGrant($owner);
        $actor = $owner;

        // Regenerar el fichero como haría el servicio (persistencia previa)
        app(ApprovalGrantService::class)->regenerate($agent);
        $this->assertNotNull($this->filePayload($agent));

        $this->actingAs($actor, 'sanctum');

        $this->deleteJson("/api/v1/agents/{$agent->id}/approval-grants/{$grant->id}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('agent_approval_grants', ['id' => $grant->id]);
        $payload = $this->filePayload($agent);
        $this->assertSame([], $payload['grants']);

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $owner->id,
            'action' => 'agent.approval.revoked',
            'target_type' => 'agent',
            'target_id' => (string) $agent->id,
        ]);
    }

    public function test_revoke_other_agent_grant_is_404(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        [$agent, $grant] = $this->makeAgentWithGrant($owner);

        $agent2 = Agent::factory()->create(['owner_id' => $owner->id]);
        $this->actingAs($other, 'sanctum');

        // El grant pertenece a otro agente del mismo/otro propietario
        $this->deleteJson("/api/v1/agents/{$agent2->id}/approval-grants/{$grant->id}")
            ->assertStatus(404);
    }

    public function test_revoke_unknown_grant_is_404(): void
    {
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $this->actingAs($owner, 'sanctum');

        $this->deleteJson("/api/v1/agents/{$agent->id}/approval-grants/999999")
            ->assertStatus(404);
    }

    public function test_non_owner_revoke_is_404(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        [$agent, $grant] = $this->makeAgentWithGrant($owner);
        $this->actingAs($other, 'sanctum');

        $this->deleteJson("/api/v1/agents/{$agent->id}/approval-grants/{$grant->id}")
            ->assertStatus(404);

        $this->assertDatabaseHas('agent_approval_grants', ['id' => $grant->id]);
    }
}
