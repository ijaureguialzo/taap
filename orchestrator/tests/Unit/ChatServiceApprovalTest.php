<?php

namespace Tests\Unit;

use App\Agents\ChatService;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\AgentEventRow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * ChatService::resolveApproval con «siempre» (3.1): lee la fila de
 * approval.request pendiente (por id) y persiste el grant exacto vía
 * ApprovalGrantService (fichero + auditoría). «Una vez» no persiste nada.
 */
class ChatServiceApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/taap-chat-grant-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $base = $this->base;
        parent::tearDown();
        if (is_dir($base)) {
            exec('rm -rf '.escapeshellarg($base));
        }
    }

    protected function makeAgent(): Agent
    {
        $owner = User::factory()->create();

        return Agent::factory()->create([
            'owner_id' => $owner->id,
            'runtime' => AgentRuntime::Claude,
            'status' => AgentStatus::WaitingApproval,
        ]);
    }

    protected function requestRow(Agent $agent, string $approvalId, string $prompt, array $extra = []): AgentEventRow
    {
        return AgentEventRow::create([
            'agent_id' => $agent->id,
            'type' => 'approval.request',
            'payload' => array_merge([
                'run_id' => 'r-1',
                'id' => $approvalId,
                'prompt' => $prompt,
                'options' => [['value' => 'once', 'label' => 'Approve'], ['value' => 'always', 'label' => 'Allow always'], ['value' => 'deny', 'label' => 'Deny']],
                'resolved' => false,
            ], $extra),
            'occurred_at' => now(),
        ]);
    }

    protected function filePayload(Agent $agent): array
    {
        return json_decode(file_get_contents($this->base.'/'.$agent->id.'/data/approvals.json'), true);
    }

    public function test_approve_always_persists_grant_and_audits(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $grantKey = "Bash\n{\"command\":\"git status\"}";

        $this->requestRow($agent, 'ap-always', 'Tool Bash wants to:\ncommand: git status', [
            'grant_key' => $grantKey,
            'display' => 'git status',
        ]);

        app(ChatService::class)->resolveApproval($agent, $actor, 'ap-always', true, 'always');

        $grant = AgentApprovalGrant::where('agent_id', $agent->id)->where('grant_key', $grantKey)->first();
        $this->assertNotNull($grant, 'approve-always persiste el grant');
        $this->assertSame('git status', $grant->display);
        $this->assertSame($actor->id, $grant->created_by);

        $payload = $this->filePayload($agent);
        $this->assertSame([
            ['grant_key' => $grantKey, 'display' => 'git status'],
        ], $payload['grants']);

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $actor->id,
            'action' => 'agent.approval.granted',
            'target_type' => 'agent',
            'target_id' => (string) $agent->id,
        ]);
    }

    public function test_approve_once_persists_nothing(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();
        $grantKey = "Bash\n{\"command\":\"git status\"}";

        $this->requestRow($agent, 'ap-once', 'Tool Bash wants to:\ncommand: git status', [
            'grant_key' => $grantKey,
            'display' => 'git status',
        ]);

        app(ChatService::class)->resolveApproval($agent, $actor, 'ap-once', true, 'once');

        $this->assertSame(0, AgentApprovalGrant::where('agent_id', $agent->id)->count(), 'approve-once no persiste');
        $this->assertFileDoesNotExist($this->base.'/'.$agent->id.'/data/approvals.json');
        $this->assertDatabaseMissing('audit_log', [
            'actor_id' => $actor->id,
            'action' => 'agent.approval.granted',
        ]);
    }

    public function test_always_without_grant_key_persists_nothing(): void
    {
        $agent = $this->makeAgent();
        $actor = User::factory()->create();

        // Runtime que no emite grant_key (p. ej. legacy o Pi)
        $this->requestRow($agent, 'ap-legacy', 'Tool Bash wants to:\ncommand: ls');

        app(ChatService::class)->resolveApproval($agent, $actor, 'ap-legacy', true, 'always');

        $this->assertSame(0, AgentApprovalGrant::where('agent_id', $agent->id)->count());
        $this->assertDatabaseMissing('audit_log', [
            'actor_id' => $actor->id,
            'action' => 'agent.approval.granted',
        ]);
    }
}
