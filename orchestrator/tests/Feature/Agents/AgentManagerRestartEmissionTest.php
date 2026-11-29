<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentEvent;
use App\Agents\AgentManager;
use App\Agents\ConfigRenderer;
use App\Agents\EventSink;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AgentEventRow;
use App\Models\User;
use App\Support\DockerClient;
use Illuminate\Support\Facades\Queue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Restart visible (agent-restart-realtime): restart() emite
 * status.change(starting) y marca resueltas las aprobaciones pendientes,
 * igual que start()/stop() emiten sus transiciones.
 */
class AgentManagerRestartEmissionTest extends TestCase
{
    use RefreshDatabase;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->app->instance(ConfigRenderer::class, $this->createMock(ConfigRenderer::class));
        $this->agent = Agent::factory()->create([
            'owner_id' => User::factory()->create()->id,
            'status' => AgentStatus::Idle->value,
            'container_name' => 'taap-agent-restart-test',
            'container_id' => 'cid-restart',
        ]);
    }

    private function stubDockerForRestart(): DockerClient
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->method('status')->willReturn('running');
        $docker->method('restartPolicy')->willReturn('unless-stopped');
        $docker->method('mounts')->willReturn([]);
        $docker->method('restart');
        $docker->method('createContainer')->willReturn('cid-new');
        $docker->method('start');
        $docker->method('stop');
        $docker->method('remove');
        $docker->method('publishedPort')->willReturn(null);

        return $docker;
    }

    public function test_restart_emits_starting_event_and_resolves_pending_approvals(): void
    {
        $docker = $this->stubDockerForRestart();
        $this->app->instance(DockerClient::class, $docker);

        // Aprobación pendiente (simula un turno que muere en el restart)
        AgentEventRow::create([
            'agent_id' => $this->agent->id,
            'type' => 'approval.request',
            'payload' => ['id' => 'apr-dead', 'resolved' => false, 'prompt' => 'git status'],
            'occurred_at' => now(),
        ]);

        $manager = new AgentManager($docker, $this->app->make(ConfigRenderer::class));
        $manager->restart($this->agent->refresh());

        $this->agent->refresh();
        $this->assertSame(AgentStatus::Starting, $this->agent->status);

        // La aprobación pendiente quedó resuelta (la tarjeta desaparece)
        $row = AgentEventRow::where('agent_id', $this->agent->id)
            ->where('type', 'approval.request')
            ->where('payload->id', 'apr-dead')
            ->first();
        $this->assertTrue($row->payload['resolved'] ?? false, 'la aprobación pendiente se marca resuelta');
        $this->assertSame('agent-restarted', $row->payload['reason'] ?? null);

        // La transición starting se emitió (una fila)
        $startingRows = AgentEventRow::where('agent_id', $this->agent->id)
            ->where('type', 'status.change')
            ->where('payload->status', 'starting')
            ->count();
        $this->assertSame(1, $startingRows);
    }

    public function test_restart_with_mount_change_recreates_container(): void
    {
        $calls = ['create' => 0];
        $docker = $this->createMock(DockerClient::class);
        $docker->method('status')->willReturn('running');
        $docker->method('restartPolicy')->willReturn('unless-stopped');
        $docker->method('mounts')->willReturn([]);
        $docker->method('restart')->willReturnCallback(fn () => $this->fail('no debe hacer docker restart: el set de mounts cambió'));
        $docker->method('createContainer')->willReturnCallback(
            function () use (&$calls) { $calls['create']++; return 'cid-recreated'; },
        );
        $docker->method('start');
        $docker->method('stop');
        $docker->method('remove');
        $docker->method('publishedPort')->willReturn(null);
        $this->app->instance(DockerClient::class, $docker);

        $renderer = $this->app->make(ConfigRenderer::class);
        $renderer->method('render')->willReturn(['/host/ana/proyectos:/ana/proyectos:rw']);

        $agent = $this->agent->refresh();
        $agent->fsMounts()->create(['path' => '/ana/proyectos', 'mode' => 'read_write']);

        $manager = new AgentManager($docker, $renderer);

        $manager->restart($agent->refresh());

        $this->assertSame(1, $calls['create'], 'el set de mounts cambió: se recrea el contenedor');
        $this->assertSame('cid-recreated', $agent->refresh()->container_id);
    }

    public function test_restart_policy_change_recreates_container(): void
    {
        $currentPolicy = 'unless-stopped';
        $docker = $this->createMock(DockerClient::class);
        $docker->method('status')->willReturn('running');
        $docker->method('restartPolicy')->willReturnCallback(
            fn () => $currentPolicy,
        );
        $docker->method('mounts')->willReturn([]);
        $docker->method('createContainer')->willReturn('cid-recreated');
        $docker->method('start');
        $docker->method('restart')->willReturnCallback(fn () => $this->fail('no debe hacer docker restart: la política cambió'));
        $docker->method('stop');
        $docker->method('remove');
        $docker->method('publishedPort')->willReturn(null);

        $this->app->instance(DockerClient::class, $docker);

        $manager = new AgentManager($docker, $this->app->make(ConfigRenderer::class));

        $agent = $this->agent;
        $agent->forceFill(['auto_restart' => false])->save(); // cambia la política: no vs unless-stopped

        $before = null;
        $manager->restart($agent->refresh());

        // el contenedor se recreó (createContainer llamado vía recreateContainer)
        $this->assertSame('cid-recreated', $agent->refresh()->container_id);
    }
}
