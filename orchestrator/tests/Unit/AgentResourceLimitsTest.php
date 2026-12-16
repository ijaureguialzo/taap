<?php

namespace Tests\Unit;

use App\Agents\AgentManager;
use App\Agents\ConfigRenderer;
use App\Models\Agent;
use App\Support\DockerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Límites de recursos por agente (agent-resource-limits 2.1/2.2, design D1):
 * el spec generado declara `cpu`/`memory` y `DockerClient::createContainer`
 * los traduce a `--cpus`/`--memory`. Como `run()` es protegido, el test
 * captura las llamadas con una subclase (misma zona que AgentContainerLabelsTest).
 */
class AgentResourceLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected $bases = [];

    protected function setUp(): void
    {
        parent::setUp();

        $root = sys_get_temp_dir().'/taap-limits-'.uniqid();
        mkdir($root.'/agents', 0777, true);
        mkdir($root.'/fs', 0777, true);
        $this->bases = ['agents' => $root.'/agents', 'fs' => $root.'/fs'];
        config([
            'taap.agents.data_base' => $this->bases['agents'],
            'taap.agents.data_host_base' => $this->bases['agents'],
            'taap.fs.fs_base' => $this->bases['fs'],
            'taap.fs.fs_host_base' => $this->bases['fs'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob(sys_get_temp_dir().'/taap-limits-*') ?: [] as $dir) {
            exec('rm -rf '.escapeshellarg($dir));
        }

        parent::tearDown();
    }

    /** @return array{nanoCpus: int, memory: int}|null */
    protected function stubDocker(Agent $agent, ?array $limits): DockerClient
    {
        $renderer = new ConfigRenderer($this->bases['agents'], $this->bases['fs']);
        $rendered = $renderer->render($agent);
        $mounts = array_map(fn (string $v) => $this->parseMount($v), $rendered);

        $docker = $this->createMock(DockerClient::class);
        $docker->method('status')->willReturn('running');
        $docker->method('mounts')->willReturn($mounts);
        $docker->method('restartPolicy')->willReturn('unless-stopped');
        $docker->method('resourceLimits')->willReturn($limits);

        return $docker;
    }

    /** Traduce una línea `-v host:dest[:modo]` al formato de DockerClient::mounts(). */
    protected function parseMount(string $volume): array
    {
        $parts = explode(':', $volume);

        return [
            'source' => $parts[0] ?? '',
            'dest' => $parts[1] ?? '',
            'rw' => ! (count($parts) > 2 && end($parts) === 'ro'),
        ];
    }

    protected function needsRecreate(Agent $agent, DockerClient $docker): bool
    {
        $renderer = new ConfigRenderer($this->bases['agents'], $this->bases['fs']);
        $manager = new AgentManager($docker, $renderer);

        return $manager->needsMountRecreate($agent);
    }

    protected function specForAgent(Agent $agent): array
    {
        $docker = $this->createMock(DockerClient::class);
        $manager = new class($docker, $this->createMock(ConfigRenderer::class)) extends AgentManager
        {
            /** Exposición pública de specFor() para el test (protegida). */
            public function spec(Agent $agent, array $mounts): array
            {
                return $this->specFor($agent, $mounts);
            }
        };

        return $manager->spec($agent, []);
    }

    public function test_spec_declares_cpu_and_memory_limits(): void
    {
        $agent = Agent::factory()->create(['cpu' => 2.5, 'memory' => '1g']);

        $spec = $this->specForAgent($agent);

        $this->assertSame(2.5, $spec['cpu']);
        $this->assertSame('1g', $spec['memory']);
    }

    public function test_spec_has_null_limits_when_unset(): void
    {
        $agent = Agent::factory()->create(['cpu' => null, 'memory' => null]);

        $spec = $this->specForAgent($agent);

        $this->assertNull($spec['cpu']);
        $this->assertNull($spec['memory']);
    }

    public function test_create_container_adds_cpus_and_memory_flags(): void
    {
        $client = new class('docker') extends DockerClient
        {
            /** @var list<string> */
            public array $captured = [];

            protected function run(array $args, bool $json = true, bool $allowFail = false): string
            {
                $this->captured = $args;

                return 'cid-1';
            }
        };

        $client->createContainer([
            'agent_id' => 1,
            'name' => 'n',
            'image' => 'img',
            'networks' => [],
            'cpu' => 2.5,
            'memory' => '1g',
        ]);

        $cpusPos = array_search('--cpus', $client->captured, true);
        $this->assertNotFalse($cpusPos, '--cpus debe aparecer');
        $this->assertSame('2.5', $client->captured[$cpusPos + 1]);
        $memoryPos = array_search('--memory', $client->captured, true);
        $this->assertNotFalse($memoryPos, '--memory debe aparecer');
        $this->assertSame('1g', $client->captured[$memoryPos + 1]);
    }

    // MARK: provision/start (2.3)

    public function test_provision_passes_limits_to_container_spec(): void
    {
        $agent = Agent::factory()->create([
            'container_name' => null,
            'ip' => null,
            'cpu' => 2,
            'memory' => '512m',
        ]);

        $captured = [];
        $docker = $this->createMock(DockerClient::class);
        $docker->method('status')->willReturn(null);
        $docker->method('allocateIp')->willReturn('10.0.0.9');
        $docker->method('imageExists')->willReturn(true);
        $docker->method('createContainer')->willReturnCallback(function (array $spec) use (&$captured) {
            $captured['spec'] = $spec;

            return 'cid-1';
        });
        $docker->method('publishedPort')->willReturn(null);

        $renderer = new ConfigRenderer($this->bases['agents'], $this->bases['fs']);
        $manager = new AgentManager($docker, $renderer);
        $manager->provision($agent);

        $this->assertSame(2.0, $captured['spec']['cpu']);
        $this->assertSame('512m', $captured['spec']['memory']);
    }

    // MARK: needsMountRecreate (2.2)

    public function test_unchanged_limits_do_not_recreate(): void
    {
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-1', 'cpu' => 2.5, 'memory' => '1g']);
        $docker = $this->stubDocker($agent, ['nanoCpus' => 2500000000, 'memory' => 1073741824]);

        $this->assertFalse($this->needsRecreate($agent, $docker));
    }

    public function test_changed_cpu_recreates(): void
    {
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-2', 'cpu' => 2.5, 'memory' => null]);
        $docker = $this->stubDocker($agent, ['nanoCpus' => 1000000000, 'memory' => 0]);

        $this->assertTrue($this->needsRecreate($agent, $docker));
    }

    public function test_changed_memory_recreates(): void
    {
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-3', 'cpu' => null, 'memory' => '1g']);
        $docker = $this->stubDocker($agent, ['nanoCpus' => 0, 'memory' => 536870912]);

        $this->assertTrue($this->needsRecreate($agent, $docker));
    }

    public function test_null_limits_with_no_limit_do_not_recreate(): void
    {
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-4', 'cpu' => null, 'memory' => null]);
        $docker = $this->stubDocker($agent, ['nanoCpus' => 0, 'memory' => 0]);

        $this->assertFalse($this->needsRecreate($agent, $docker));
    }

    public function test_unset_limits_with_limit_recreates(): void
    {
        // El contenedor sigue con el límite anterior: hay que recrear para
        // quitarlo (null en la spec = sin límite = 0 en el contenedor).
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-5', 'cpu' => null, 'memory' => null]);
        $docker = $this->stubDocker($agent, ['nanoCpus' => 1000000000, 'memory' => 536870912]);

        $this->assertTrue($this->needsRecreate($agent, $docker));
    }

    public function test_uninspectable_limits_do_not_recreate(): void
    {
        // El inspect falla: degradación segura, no recrear por límites.
        $agent = Agent::factory()->create(['container_name' => 'taap-agent-limits-6', 'cpu' => 2.5, 'memory' => '1g']);
        $docker = $this->stubDocker($agent, null);

        $this->assertFalse($this->needsRecreate($agent, $docker));
    }

    public function test_create_container_omits_flags_when_limits_null(): void
    {
        $client = new class('docker') extends DockerClient
        {
            /** @var list<string> */
            public array $captured = [];

            protected function run(array $args, bool $json = true, bool $allowFail = false): string
            {
                $this->captured = $args;

                return 'cid-1';
            }
        };

        $client->createContainer([
            'agent_id' => 1,
            'name' => 'n',
            'image' => 'img',
            'networks' => [],
            'cpu' => null,
            'memory' => null,
        ]);

        $this->assertNotContains('--cpus', $client->captured);
        $this->assertNotContains('--memory', $client->captured);
    }
}
