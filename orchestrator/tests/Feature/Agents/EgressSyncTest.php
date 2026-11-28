<?php

namespace Tests\Feature\Agents;

use App\Agents\EgressSync;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use App\Support\DockerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Per-agent-egress-allowlist (design D3): el fragmento de squid se genera
 * por agente — ACLs/reglas para los sitios permitidos, cualquier sitio
 * para "*", nada para agentes con Internet apagado o sin lista - y el
 * taap_internet muere (no se usa). Determinismo: orden por id de agente.
 */
class EgressSyncTest extends TestCase
{
    use RefreshDatabase;

    protected string $aclFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aclFile = sys_get_temp_dir().'/taap-acl-'.uniqid().'.conf';
        config(['taap.egress_acl_file' => $this->aclFile]);
    }

    protected function tearDown(): void
    {
        @unlink($this->aclFile);
        parent::tearDown();
    }

    protected function dockerStub(): DockerClient
    {
        $process = $this->createMock(Process::class);
        $process->expects($this->once())->method('run');

        return new class($process) extends DockerClient
        {
            private $process;

            public function __construct($process)
            {
                parent::__construct('docker-noop');
                $this->process = $process;
            }

            public function exec(string $name, array $command, bool $tty = false): Process
            {
                return $this->process;
            }
        };
    }

    protected function agent(array $attributes): Agent
    {
        return Agent::factory()->create(array_merge([
            'owner_id' => User::factory()->create()->id,
            'ip' => '10.163.3.5',
            'status' => AgentStatus::Idle,
        ], $attributes));
    }

    public function test_generates_per_agent_rules(): void
    {
        $owner = User::factory()->create();
        $this->agent(['owner_id' => $owner->id, 'ip' => '10.163.3.10', 'internet_enabled' => true, 'allowed_sites' => ['example.com', 'github.com']]);
        $this->agent(['owner_id' => $owner->id, 'ip' => '10.163.3.11', 'internet_enabled' => true, 'allowed_sites' => ['*']]);

        $sync = new EgressSync($this->dockerStub());
        $sync->sync();

        $acl = file_get_contents($this->aclFile);

        // taap_agents lista ambas IPs
        $this->assertStringContainsString('acl taap_agents src 10.163.3.10 10.163.3.11', $acl);
        // agent_a: ACLs + reglas de url y CONNECT
        $this->assertMatchesRegularExpression('/acl agent_\d+ src 10\.163\.3\.10/', $acl);
        $this->assertMatchesRegularExpression('/acl agent_\d+_sites_url url_regex \^https\?:\/\//', $acl);
        $this->assertMatchesRegularExpression('/acl agent_\d+_sites_dns dstdomain \.example\.com \.github\.com/', $acl);
        $this->assertMatchesRegularExpression('/http_access allow agent_\d+ agent_\d+_sites_url/', $acl);
        $this->assertMatchesRegularExpression('/http_access allow agent_\d+ agent_\d+_sites_dns connect_m/', $acl);
        // agent_b con "*": ACL simple + regla "cualquier sitio"
        $this->assertMatchesRegularExpression('/acl agent_\d+ src 10\.163\.3\.11/', $acl);
        $this->assertMatchesRegularExpression('/http_access allow agent_\d+\s*$/m', $acl);
        // model_hosts y centinela siguen presentes
        $this->assertStringContainsString('model_hosts_url', $acl);
        $this->assertStringContainsString('url_regex ^.!', $acl);
        // taap_internet desaparece
        $this->assertStringNotContainsString('taap_internet', $acl);
        // getId coherente
        $this->assertStringContainsString('agent_1', $acl);
        $this->assertStringContainsString('agent_2', $acl);
    }

    public function test_empty_or_disabled_sites_produce_no_rules(): void
    {
        $owner = User::factory()->create();
        $this->agent(['owner_id' => $owner->id, 'ip' => '10.163.3.12', 'internet_enabled' => true, 'allowed_sites' => []]);
        $this->agent(['owner_id' => $owner->id, 'ip' => '10.163.3.13', 'internet_enabled' => false, 'allowed_sites' => ['example.com']]);

        $sync = new EgressSync($this->dockerStub());
        $sync->sync();

        $acl = file_get_contents($this->aclFile);

        $this->assertMatchesRegularExpression('/acl taap_agents src 10\.163\.3\.12 10\.163\.3\.13/', $acl);
        $this->assertStringNotContainsString('sites_url', $acl);
        $this->assertStringNotContainsString('sites_dns', $acl);
        $this->assertStringNotContainsString('http_access allow agent_', $acl);
    }

    public function test_agents_without_ip_are_skipped(): void
    {
        $owner = User::factory()->create();
        $this->agent(['owner_id' => $owner->id, 'ip' => null, 'internet_enabled' => true, 'allowed_sites' => ['example.com']]);

        $sync = new EgressSync($this->dockerStub());
        $sync->sync();

        $acl = file_get_contents($this->aclFile);

        $this->assertStringNotContainsString('sites_url', $acl);
        // Sin IPs en absoluto => centinela sin agentes
        $this->assertStringContainsString('acl taap_agents src 127.0.0.1', $acl);
    }
}
