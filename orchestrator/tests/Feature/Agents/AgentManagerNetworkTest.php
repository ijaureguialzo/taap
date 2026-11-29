<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\ConfigRenderer;
use App\Enums\AgentRuntime;
use App\Models\Agent;
use App\Support\DockerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Red de agentes (agent-egress-enforcement): los agentes solo se adjuntan
 * a taap-internal (sin default route ni NAT). host.docker.internal es un
 * opt-in de desarrollo local (TAAP_HOST_GATEWAY), no el default.
 */
class AgentManagerNetworkTest extends TestCase
{
    use RefreshDatabase;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = Agent::factory()->create([
            'runtime' => AgentRuntime::Pi,
            'status' => 'offline',
            'container_name' => 'taap-agent-test-net',
            'ip' => '10.163.3.30',
        ]);

        config(['taap.agents.network_internal' => 'taap-internal']);
    }

    private function specFor(AgentManager $manager, array $mounts = []): array
    {
        $ref = new \ReflectionMethod(AgentManager::class, 'specFor');
        $ref->setAccessible(true);

        return $ref->invoke($manager, $this->agent, $mounts);
    }

    public function test_agent_has_no_egress_network_and_no_extra_hosts_by_default(): void
    {
        config(['taap.agents.host_gateway' => false]);

        $manager = new AgentManager($this->createMock(DockerClient::class), $this->createMock(ConfigRenderer::class));
        $spec = $this->specFor($manager);

        $networks = array_column($spec['networks'], 'name');
        $this->assertSame(['taap-internal'], $networks, 'el agente solo ve la red interna (sin NAT)');

        $this->assertSame([], $spec['extraHosts'], 'extraHosts vacio por defecto (no hay host.docker.internal)');
        $this->assertStringNotContainsString('host.docker.internal', $spec['env']['no_proxy']);
    }

    public function test_host_gateway_is_opt_in_and_not_default(): void
    {
        config(['taap.agents.host_gateway' => true]);

        $manager = new AgentManager($this->createMock(DockerClient::class), $this->createMock(ConfigRenderer::class));
        $spec = $this->specFor($manager);

        $this->assertSame(['host.docker.internal:host-gateway'], $spec['extraHosts']);
        $this->assertStringContainsString('host.docker.internal', $spec['env']['no_proxy']);

        $networks = array_column($spec['networks'], 'name');
        $this->assertSame(['taap-internal'], $networks, 'el host-gateway no re-adjunta la red de egress');
    }
}
