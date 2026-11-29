<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use App\Support\ApprovalGrants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Grants de «permitir siempre» de Pi (agent-approval-grants): normalización
 * de comando, unicidad por agente, fichero derivado atómico.
 */
final class ApprovalGrantsTest extends TestCase
{
    use RefreshDatabase;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/taap-grants-tests-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);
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

    protected function agent(): Agent
    {
        $owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana-'.uniqid().'@t.test']);

        return Agent::factory()->create(['owner_id' => $owner->id, 'name' => 'Asistente '.uniqid()]);
    }

    public function test_normalize_trims_and_collapses_whitespace(): void
    {
        $this->assertSame('git status', ApprovalGrants::normalize("  git   status\n  "));
        $this->assertSame('ls -la /workspace', ApprovalGrants::normalize("ls\t-la\n /workspace"));
        $this->assertSame('', ApprovalGrants::normalize("   \n\t  "));
    }

    public function test_add_persists_and_is_idempotent_per_agent(): void
    {
        $agent = $this->agent();

        $grant1 = ApprovalGrants::add($agent, 'git status', $agent->owner_id);
        $grant2 = ApprovalGrants::add($agent, '  git   status  ', $agent->owner_id);

        $this->assertSame($grant1->id, $grant2->id);
        $this->assertSame(1, AgentApprovalGrant::where('agent_id', $agent->id)->count());
    }

    public function test_grants_are_scoped_per_agent(): void
    {
        $agentA = $this->agent();
        $agentB = $this->agent();

        ApprovalGrants::add($agentA, 'git status', $agentA->owner_id);

        $this->assertSame(0, AgentApprovalGrant::where('agent_id', $agentB->id)->count());
    }

    public function test_write_file_contains_only_this_agent_grants(): void
    {
        $agentA = $this->agent();
        $agentB = $this->agent();

        ApprovalGrants::add($agentA, 'git status', $agentA->owner_id);
        ApprovalGrants::add($agentA, 'npm test', $agentA->owner_id);
        ApprovalGrants::add($agentB, 'docker ps', $agentB->owner_id);

        $file = $this->base.'/'.$agentA->id.'/data/approvals.json';
        $this->assertFileExists($file);

        $json = json_decode(file_get_contents($file), true);
        $this->assertSame(1, $json['v']);
        $this->assertSame(['git status', 'npm test'], array_column($json['grants'], 'command'));
    }

    public function test_revoke_removes_grant_and_rewrites_file(): void
    {
        $agent = $this->agent();

        ApprovalGrants::add($agent, 'git status', $agent->owner_id);
        $this->assertTrue(ApprovalGrants::revoke($agent, '  git   status '));

        $this->assertSame(0, AgentApprovalGrant::where('agent_id', $agent->id)->count());

        $json = json_decode(file_get_contents($this->base.'/'.$agent->id.'/data/approvals.json'), true);
        $this->assertSame([], $json['grants']);
    }
}
