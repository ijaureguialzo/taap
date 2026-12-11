<?php

namespace Tests\Unit;

use App\Agents\ConfigRenderer;
use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Renderizado del servidor MCP `base_conocimiento` en todos los runtimes
 * (knowledge-bases D6): mismo patrón que los servidores de catálogo
 * (HTTP a la puerta del orquestador con el token de agente).
 */
class ConfigRendererBaseConocimientoTest extends TestCase
{
    use RefreshDatabase;

    protected function base(): string
    {
        $dir = sys_get_temp_dir().'/taap-kbrender-'.uniqid();
        mkdir($dir, 0777, true);

        return $dir;
    }

    protected function tearDown(): void
    {
        foreach (glob(sys_get_temp_dir().'/taap-kbrender-*') ?: [] as $dir) {
            if (is_dir($dir)) {
                exec('rm -rf '.escapeshellarg($dir));
            }
        }

        parent::tearDown();
    }

    protected function agent(string $runtime, string $prompt = 'Eres un agente de test.'): Agent
    {
        $user = User::factory()->create();
        $provider = ModelProvider::factory()->create(['created_by' => $user->id]);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-kb', 'name' => 'MKB']);
        $agent = Agent::factory()->create([
            'owner_id' => $user->id,
            'runtime' => $runtime,
            'model_id' => $model->id,
            'system_prompt' => $prompt,
        ]);
        $token = AgentToken::issueFor($agent);
        $token->save();

        return $agent;
    }

    public function test_pi_mcp_json_includes_base_conocimiento(): void
    {
        $agent = $this->agent('pi');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $cfg = json_decode(file_get_contents($base.'/'.$agent->id.'/data/mcp.json'), true);
        $this->assertArrayHasKey('base_conocimiento', $cfg['mcpServers']);
        $this->assertStringContainsString('?server=base_conocimiento', $cfg['mcpServers']['base_conocimiento']['url']);
        $this->assertStringContainsString('Bearer ', $cfg['mcpServers']['base_conocimiento']['headers']['Authorization']);
    }

    public function test_hermes_config_yaml_includes_base_conocimiento(): void
    {
        $agent = $this->agent('hermes');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $parsed = Yaml::parse(file_get_contents($base.'/'.$agent->id.'/data/config.yaml'));
        $this->assertArrayHasKey('base_conocimiento', $parsed['mcp_servers']);
        $this->assertStringContainsString('?server=base_conocimiento', $parsed['mcp_servers']['base_conocimiento']['url']);
        $this->assertStringContainsString('Bearer ', $parsed['mcp_servers']['base_conocimiento']['headers']['Authorization']);
    }

    public function test_claude_json_includes_base_conocimiento(): void
    {
        $agent = $this->agent('claude');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $cfg = json_decode(file_get_contents($base.'/'.$agent->id.'/config/claude.json'), true);
        $this->assertArrayHasKey('base_conocimiento', $cfg['mcp_servers']);
        $this->assertStringContainsString('?server=base_conocimiento', $cfg['mcp_servers']['base_conocimiento']['url']);
        $this->assertStringContainsString('Bearer ', $cfg['mcp_servers']['base_conocimiento']['headers']['Authorization']);
    }

    public function test_codex_args_include_base_conocimiento(): void
    {
        $agent = $this->agent('codex');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $args = array_values(array_filter(explode("\n", (string) file_get_contents($base.'/'.$agent->id.'/config/codex-args.env'))));
        $this->assertContains('mcp_servers.base_conocimiento.url="'.rtrim((string) config('taap.proxy.internal_url'), '/').'/api/mcp/agents/'.$agent->id.'/bridge?server=base_conocimiento"', $args);
        $this->assertContains('mcp_servers.base_conocimiento.http_headers.Authorization="Bearer '.$agent->token->token.'"', $args);
    }

    public function test_opencode_json_includes_base_conocimiento(): void
    {
        $agent = $this->agent('opencode');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $cfg = json_decode(file_get_contents($base.'/'.$agent->id.'/config/opencode/opencode.json'), true);
        $this->assertArrayHasKey('base_conocimiento', $cfg['mcp']);
        $this->assertStringContainsString('?server=base_conocimiento', $cfg['mcp']['base_conocimiento']['url']);
        $this->assertTrue($cfg['mcp']['base_conocimiento']['enabled']);
        $this->assertStringContainsString('Bearer ', $cfg['mcp']['base_conocimiento']['headers']['Authorization']);
    }

    public function test_base_conocimiento_rendered_even_without_catalog_mcp_servers(): void
    {
        $agent = $this->agent('pi');

        $base = $this->base();
        (new ConfigRenderer($base))->render($agent);

        $cfg = json_decode(file_get_contents($base.'/'.$agent->id.'/data/mcp.json'), true);
        $this->assertArrayHasKey('base_conocimiento', $cfg['mcpServers']);
    }
}
