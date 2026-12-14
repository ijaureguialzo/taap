<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tabla agent_approval_grants (exact-command-approval-grants 1.1): la
 * migración la crea y el modelo persiste/borra con la relación agents
 * (cascadeOnDelete).
 */
class AgentApprovalGrantTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_persists_with_relations(): void
    {
        $agent = Agent::factory()->create();
        $actor = User::factory()->create();

        $grant = AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'git status',
            'created_by' => $actor->id,
        ]);

        $this->assertNotNull($grant->id);
        $this->assertSame($agent->id, $grant->agent->id);
        $this->assertSame($actor->id, $grant->createdBy->id);
        $this->assertSame('git status', $grant->display);
    }

    public function test_unique_per_agent_and_grant_key(): void
    {
        $agent = Agent::factory()->create();

        AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'git status',
        ]);

        $this->expectException(QueryException::class);

        AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'otra descripción',
        ]);
    }

    public function test_same_grant_key_in_different_agents_is_allowed(): void
    {
        $agentA = Agent::factory()->create();
        $agentB = Agent::factory()->create();

        $grantA = AgentApprovalGrant::create([
            'agent_id' => $agentA->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'git status',
        ]);

        $this->assertNotNull($grantA->id);

        $grantB = AgentApprovalGrant::create([
            'agent_id' => $agentB->id,
            'grant_key' => "Bash\n{\"command\":\"git status\"}",
            'display' => 'git status',
        ]);

        $this->assertNotNull($grantB->id);
        $this->assertSame(2, AgentApprovalGrant::where('grant_key', "Bash\n{\"command\":\"git status\"}")->count());
    }

    public function test_cascade_delete_removes_grants_with_agent(): void
    {
        $agent = Agent::factory()->create();

        AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => "Bash\n{\"command\":\"ls\"}",
            'display' => 'ls',
        ]);

        $agent->forceDelete();

        $this->assertSame(0, AgentApprovalGrant::where('agent_id', $agent->id)->count());
    }
}
