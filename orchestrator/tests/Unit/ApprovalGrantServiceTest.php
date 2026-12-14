<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use App\Services\ApprovalGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ApprovalGrantService (1.2): persist/revoke/regenerate. El fichero
 * derivado /data/approvals.json (en el root del volumen del agente) se
 * reescribe atómicamente en cada operación con solo los grants del agente.
 */
class ApprovalGrantServiceTest extends TestCase
{
    use RefreshDatabase;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/taap-grants-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);
    }

    protected function tearDown(): void
    {
        $base = $this->base;
        unset($this->base);
        parent::tearDown();
        if (is_dir($base)) {
            exec('rm -rf '.escapeshellarg($base));
        }
    }

    protected function service(): ApprovalGrantService
    {
        return new ApprovalGrantService($this->base);
    }

    protected function filePath(Agent $agent): string
    {
        return $this->base.'/'.$agent->id.'/data/approvals.json';
    }

    protected function makeAgent(): Agent
    {
        $owner = User::factory()->create();

        return Agent::factory()->create(['owner_id' => $owner->id]);
    }

    public function test_persist_creates_file_in_volume_root_with_grant(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();

        $this->service()->persist($agent, "Bash\n{\"command\":\"git status\"}", 'git status', $actor);

        $this->assertFileExists($this->filePath($agent));

        $payload = json_decode(file_get_contents($this->filePath($agent)), true);
        $this->assertSame(1, $payload['version']);
        $this->assertSame($agent->id, $payload['agent_id']);
        $this->assertSame([
            ['grant_key' => "Bash\n{\"command\":\"git status\"}", 'display' => 'git status'],
        ], $payload['grants']);
    }

    public function test_regenerate_contains_only_this_agents_grants(): void
    {
        $agentA = $this->makeAgent();
        $agentB = $this->makeAgent();
        $actor = User::factory()->create();
        $service = $this->service();

        $service->persist($agentA, "Bash\n{\"command\":\"git status\"}", 'git status', $actor);
        $service->persist($agentA, "Bash\n{\"command\":\"ls\"}", 'ls', $actor);
        $service->persist($agentB, "Bash\n{\"command\":\"pwd\"}", 'pwd', $actor);

        $payload = json_decode(file_get_contents($this->filePath($agentA)), true);
        $this->assertCount(2, $payload['grants']);
        $this->assertSame(
            ["Bash\n{\"command\":\"git status\"}", "Bash\n{\"command\":\"ls\"}"],
            array_column($payload['grants'], 'grant_key'),
        );

        $payloadB = json_decode(file_get_contents($this->filePath($agentB)), true);
        $this->assertCount(1, $payloadB['grants']);
        $this->assertSame("Bash\n{\"command\":\"pwd\"}", $payloadB['grants'][0]['grant_key']);
    }

    public function test_revoke_removes_grant_and_regenerates_the_file(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $service = $this->service();

        $service->persist($agent, "Bash\n{\"command\":\"git status\"}", 'git status', $actor);
        $service->persist($agent, "Bash\n{\"command\":\"ls\"}", 'ls', $actor);

        $this->assertTrue($service->revoke($agent, "Bash\n{\"command\":\"ls\"}", $actor));

        $payload = json_decode(file_get_contents($this->filePath($agent)), true);
        $this->assertSame(["Bash\n{\"command\":\"git status\"}"], array_column($payload['grants'], 'grant_key'));
        $this->assertSame(1, AgentApprovalGrant::where('agent_id', $agent->id)->count());
    }

    public function test_revoke_unknown_key_is_noop_and_keeps_file(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $service = $this->service();

        $service->persist($agent, "Bash\n{\"command\":\"git status\"}", 'git status', $actor);
        $before = file_get_contents($this->filePath($agent));

        $this->assertFalse($service->revoke($agent, "Bash\n{\"command\":\"nope\"}", $actor));
        $this->assertSame($before, file_get_contents($this->filePath($agent)));
        $this->assertSame(1, AgentApprovalGrant::where('agent_id', $agent->id)->count());
    }

    public function test_persist_is_idempotent_and_updates_display(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $service = $this->service();

        $first = $service->persist($agent, "Bash\n{\"command\":\"git status\"}", 'git status', $actor);
        $second = $service->persist($agent, "Bash\n{\"command\":\"git status\"}", 'git status (actualizado)', $actor);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('git status (actualizado)', $second->display);
        $this->assertSame(1, AgentApprovalGrant::where('agent_id', $agent->id)->count());

        $payload = json_decode(file_get_contents($this->filePath($agent)), true);
        $this->assertSame('git status (actualizado)', $payload['grants'][0]['display']);
    }

    public function test_file_is_valid_json_even_with_zero_grants(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $service = $this->service();

        $service->persist($agent, "Bash\n{\"command\":\"ls\"}", 'ls', $actor);
        $service->revoke($agent, "Bash\n{\"command\":\"ls\"}", $actor);

        $this->assertFileExists($this->filePath($agent));
        $payload = json_decode(file_get_contents($this->filePath($agent)), true);
        $this->assertSame(1, $payload['version']);
        $this->assertSame([], $payload['grants']);
    }
}
