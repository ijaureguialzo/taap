<?php

namespace Tests\Unit;

use App\Agents\EventSink;
use App\Agents\PiAdapter;
use App\Models\Agent;
use App\Models\User;
use App\Support\DockerClient;
use App\Support\ProcessStreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Timeout de aprobacion de Pi (agent-approval-grants): el drain auto-resuelve
 * una aprobacion pendiente que expira como deny (como Codex), y limpia el
 * registro pendiente.
 */
final class PiAdapterApprovalTimeoutTest extends TestCase
{
    use RefreshDatabase;

    protected string $dir;
    protected EventSink $sink;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->dir = sys_get_temp_dir().'/taap-pi-timeout-'.uniqid();
        mkdir($this->dir.'/rpc', 0777, true);
        $this->sink = new EventSink;
    }

    protected function tearDown(): void
    {
        foreach ((array) @scandir($this->dir.'/rpc') as $f) {
            if ($f !== '.' && $f !== '..') {
                @unlink($this->dir.'/rpc/'.$f);
            }
        }
        @rmdir($this->dir.'/rpc');
        @rmdir($this->dir);

        parent::tearDown();
    }

    private function makeAdapter(Agent $agent): PiAdapter
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('rpcDir')->willReturn($this->dir.'/rpc');
        $docker->method('status')->willReturn('running');
        $docker->method('coprocessAlive')->willReturn(true);
        $streams = $this->createMock(ProcessStreams::class);
        $docker->method('attachReader')->willReturn($streams);
        $docker->method('startWriter')->willReturn($streams);
        $docker->method('killCoprocess');

        return new PiAdapter($docker, $this->sink);
    }

    private function agent(array $config = []): Agent
    {
        $user = User::factory()->create();

        return Agent::factory()->create([
            'owner_id' => $user->id,
            'runtime' => 'pi',
            'status' => 'starting',
            'container_name' => 'taap-agent-pi-test-'.uniqid(),
            'container_id' => 'cid-test',
            'config' => $config,
        ]);
    }

    private function out(array|string $obj): void
    {
        $line = is_string($obj) ? $obj : json_encode($obj);
        file_put_contents($this->dir.'/rpc/out', $line."\n", FILE_APPEND);
    }

    public function test_expired_approval_auto_resolves_deny(): void
    {
        $agent = $this->agent(['approval_timeout_seconds' => 1]);
        $adapter = $this->makeAdapter($agent);
        $adapter->attach($agent);

        $this->out([
            'type' => 'extension_ui_request',
            'method' => 'select',
            'id' => 'apr-timeout-1',
            'title' => 'git status',
            'options' => ['once', 'always', 'deny'],
            'timeout' => 250,
        ]);

        $adapter->drain($agent);
        $this->assertDatabaseMissing('agent_events', ['type' => 'approval.resolved']);

        // Forza el timestamp de la aprobacion a ser antiguo (simulando el
        // select vivo mas tiempo que el timeout).
        $ref = new \ReflectionProperty(PiAdapter::class, 'sessions');
        $ref->setAccessible(true);
        $sessions = $ref->getValue($adapter);
        $sessions[$agent->id]['approvals']['apr-timeout-1'] = microtime(true) - 100;
        $ref->setValue($adapter, $sessions);

        $adapter->drain($agent);

        $this->assertDatabaseHas('agent_events', [
            'agent_id' => $agent->id,
            'type' => 'approval.resolved',
        ]);
    }
}
