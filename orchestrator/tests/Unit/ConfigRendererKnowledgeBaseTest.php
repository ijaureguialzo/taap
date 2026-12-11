<?php

namespace Tests\Unit;

use App\Agents\ConfigRenderer;
use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\KnowledgeBase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bloque de prompt de bases de conocimiento (knowledge-bases D6): el
 * prompt del agente lista las KBs conectadas (nombre y descripción), en
 * los runtimes que renderizan system_prompt (pi/claude/opencode).
 */
class ConfigRendererKnowledgeBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function bases(): array
    {
        $root = sys_get_temp_dir().'/taap-kbprompt-'.uniqid();
        mkdir($root, 0777, true);
        mkdir($root.'/fs', 0777, true);
        config([
            'taap.agents.data_base' => $root.'/agents',
            'taap.agents.data_host_base' => $root.'/agents',
            'taap.fs.fs_base' => $root.'/fs',
            'taap.fs.fs_host_base' => $root.'/fs',
        ]);

        return [$root.'/agents', $root.'/fs'];
    }

    protected function tearDown(): void
    {
        foreach (glob(sys_get_temp_dir().'/taap-kbprompt-*') ?: [] as $dir) {
            if (is_dir($dir)) {
                exec('rm -rf '.escapeshellarg($dir));
            }
        }

        parent::tearDown();
    }

    protected function agent(string $runtime, string $prompt = 'Eres un agente de test.'): Agent
    {
        $user = User::factory()->create();
        $agent = Agent::factory()->create([
            'owner_id' => $user->id,
            'runtime' => $runtime,
            'system_prompt' => $prompt,
        ]);
        $token = AgentToken::issueFor($agent);
        $token->save();

        return $agent;
    }

    public function test_pi_prompt_includes_connected_knowledge_bases(): void
    {
        [$agents, $fs] = $this->bases();
        $agent = $this->agent('pi');
        $kb = KnowledgeBase::factory()->create(['name' => 'Manual interno', 'description' => 'Guía de escalado']);
        $agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);

        (new ConfigRenderer($agents, $fs))->render($agent);

        $env = file_get_contents($agents.'/'.$agent->id.'/config/agent.env');
        $this->assertStringContainsString('Connected knowledge bases', $env);
        $this->assertStringContainsString('Manual interno', $env);
        $this->assertStringContainsString('Guía de escalado', $env);
        $this->assertStringContainsString('Eres un agente de test.', $env);
    }

    public function test_claude_json_prompt_includes_connected_knowledge_bases(): void
    {
        [$agents, $fs] = $this->bases();
        $agent = $this->agent('claude');
        $kb = KnowledgeBase::factory()->create(['name' => 'Manual externo', 'description' => 'Docs']);
        $agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);

        (new ConfigRenderer($agents, $fs))->render($agent);

        $cfg = json_decode(file_get_contents($agents.'/'.$agent->id.'/config/claude.json'), true);
        $this->assertStringContainsString('Connected knowledge bases', $cfg['system_prompt']);
        $this->assertStringContainsString('Manual externo', $cfg['system_prompt']);
        $this->assertStringContainsString('Docs', $cfg['system_prompt']);
        $this->assertStringContainsString('Eres un agente de test.', $cfg['system_prompt']);
    }

    public function test_opencode_prompt_includes_connected_knowledge_bases(): void
    {
        [$agents, $fs] = $this->bases();
        $agent = $this->agent('opencode');
        $kb = KnowledgeBase::factory()->create(['name' => 'Manual opencode', 'description' => 'Docs']);
        $agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);

        (new ConfigRenderer($agents, $fs))->render($agent);

        $cfg = json_decode(file_get_contents($agents.'/'.$agent->id.'/config/opencode/opencode.json'), true);
        $this->assertStringContainsString('Connected knowledge bases', $cfg['instructions']);
        $this->assertStringContainsString('Manual opencode', $cfg['instructions']);
    }

    public function test_no_connected_kbes_leaves_prompt_unchanged(): void
    {
        [$agents, $fs] = $this->bases();
        $agent = $this->agent('pi', 'Prompt base.');

        (new ConfigRenderer($agents, $fs))->render($agent);

        $env = file_get_contents($agents.'/'.$agent->id.'/config/agent.env');
        $this->assertStringNotContainsString('Connected knowledge bases', $env);
        $this->assertStringContainsString('Prompt base.', $env);
    }
}
