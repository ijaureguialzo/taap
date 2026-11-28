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
 * (agents-compose-project-grouping): los contenedores de agentes nacen
 * agrupados bajo la carpeta `taap-agents` de Docker Desktop: etiquetas
 * compose (`com.docker.compose.project`/`service`) ademas de las `taap.*`
 * operativas que ya usan el orquestador.
 */
class AgentContainerLabelsTest extends TestCase
{
    use RefreshDatabase;

    protected function specForAgent(Agent $agent): array
    {
        $docker = $this->createMock(DockerClient::class);
        $manager = new class($docker, $this->createMock(ConfigRenderer::class)) extends AgentManager
        {
            /** Exposicion publica de specFor() para el test (protegida). */
            public function spec(Agent $agent, array $mounts): array
            {
                return $this->specFor($agent, $mounts);
            }
        };

        return $manager->spec($agent, []);
    }

    public function test_agent_container_gets_compose_labels_beside_taap_labels(): void
    {
        $agent = Agent::factory()->create();

        $spec = $this->specForAgent($agent);

        $this->assertSame('taap-agents', $spec['labels']['com.docker.compose.project']);
        $this->assertSame('agent', $spec['labels']['com.docker.compose.service']);

        // Las etiquetas operativas preexistentes se mantienen intactas.
        $this->assertSame(AgentRuntime::Pi->value, $spec['labels']['taap.runtime']);
        $this->assertSame((string) $agent->owner_id, $spec['labels']['taap.owner']);
        $this->assertSame((string) config('taap.instance', 'default'), $spec['labels']['taap.instance']);
    }

    public function test_compose_labels_are_stable_across_runtimes(): void
    {
        foreach ([AgentRuntime::Pi, AgentRuntime::Hermes, AgentRuntime::Claude] as $runtime) {
            $agent = Agent::factory()->create(['runtime' => $runtime]);

            $spec = $this->specForAgent($agent);

            $this->assertSame('taap-agents', $spec['labels']['com.docker.compose.project']);
            $this->assertSame('agent', $spec['labels']['com.docker.compose.service']);
        }
    }
}
