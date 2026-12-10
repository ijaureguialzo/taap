<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Servidor MCP «memoria» (agent-memory-and-communication 2.2): las tools
 * recordar/releer/olvidar operan sobre la memoria privada del propio agente,
 * a través de la puerta (bridge) con el token del agente.
 */
class MemoryMcpBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->agent = Agent::factory()->create(['owner_id' => $this->user->id]);

        $token = AgentToken::issueFor($this->agent);
        $token->save();
        $this->token = $token->token;
    }

    protected function bridge(array $body)
    {
        return $this->postJson("/api/mcp/agents/{$this->agent->id}/bridge?server=memoria", $body, [
            'Authorization' => 'Bearer '.$this->token,
        ]);
    }

    protected function rpc(string $method, array $params, int $id = 1)
    {
        return $this->bridge([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]);
    }

    public function test_tools_list_lists_recordar_releer_olvidar(): void
    {
        $response = $this->rpc('tools/list', []);

        $response->assertOk();
        $tools = collect($response->json('result.tools'))->map(fn ($t) => $t['name'])->all();
        $this->assertSame(['recordar', 'releer', 'olvidar'], $tools);
    }

    public function test_initialize_responds_with_protocol(): void
    {
        $response = $this->rpc('initialize', ['protocolVersion' => '2024-11-05', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0.0']]);

        $response->assertOk();
        $this->assertSame('memoria', $response->json('result.serverInfo.name'));
        $this->assertSame('2024-11-05', $response->json('result.protocolVersion'));
    }

    public function test_recordar_creates_memory_written_by_agent(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'recordar', 'arguments' => ['texto' => 'la cita con Ana es el jueves']]);

        $response->assertOk();
        $this->assertStringContainsString('Recuerdo guardado', $response->json('result.content.0.text'));

        $memory = $this->agent->memories()->first();
        $this->assertNotNull($memory);
        $this->assertSame('la cita con Ana es el jueves', $memory->body);
        $this->assertSame('agent', $memory->created_by);
        $this->assertSame($this->agent->id, $memory->author_agent_id);
    }

    public function test_releer_returns_only_own_memories_with_optional_filter(): void
    {
        $this->agent->memories()->create(['agent_id' => $this->agent->id, 'created_by' => 'user', 'body' => 'comprar leche']);
        $this->agent->memories()->create(['agent_id' => $this->agent->id, 'created_by' => 'user', 'body' => 'programar reunión']);

        $response = $this->rpc('tools/call', ['name' => 'releer', 'arguments' => ['consulta' => 'leche']]);

        $response->assertOk();
        $text = $response->json('result.content.0.text');
        $this->assertStringContainsString('comprar leche', $text);
        $this->assertStringNotContainsString('programar reunión', $text);
    }

    public function test_olvidar_deletes_own_memory_only(): void
    {
        $memory = $this->agent->memories()->create(['agent_id' => $this->agent->id, 'created_by' => 'user', 'body' => 'borrame']);

        $response = $this->rpc('tools/call', ['name' => 'olvidar', 'arguments' => ['id' => $memory->id]]);

        $response->assertOk();
        $this->assertSame(0, $this->agent->memories()->count());
        $this->assertStringContainsString('eliminado', $response->json('result.content.0.text'));
    }

    public function test_memory_tools_do_not_touch_other_agents_memory(): void
    {
        $otherAgent = Agent::factory()->create(['owner_id' => $this->user->id]);
        $otherAgent->memories()->create(['agent_id' => $otherAgent->id, 'created_by' => 'user', 'body' => 'recuerdo ajeno']);

        $before = $otherAgent->memories()->count();

        $this->rpc('tools/call', ['name' => 'recordar', 'arguments' => ['texto' => 'mi propio']], 2);
        $this->rpc('tools/call', ['name' => 'releer', 'arguments' => ['consulta' => '']], 3);
        $this->rpc('tools/call', ['name' => 'olvidar', 'arguments' => ['id' => $otherAgent->memories()->first()->id]], 4);

        $this->assertSame($before, $otherAgent->memories()->count());
        $this->assertSame(1, $this->agent->memories()->count());
    }

    public function test_invalid_token_is_rejected(): void
    {
        $response = $this->postJson("/api/mcp/agents/{$this->agent->id}/bridge?server=memoria", [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ], ['Authorization' => 'Bearer wrong-token']);

        $response->assertOk();
        $this->assertStringContainsString('inválido', $response->json('error.message'));
    }

    public function test_notifications_do_not_require_id(): void
    {
        $response = $this->bridge(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $response->assertOk();
        $this->assertSame('2.0', $response->json('jsonrpc'));
    }

    public function test_unknown_server_is_still_rejected(): void
    {
        $response = $this->postJson("/api/mcp/agents/{$this->agent->id}/bridge?server=inexistente", [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        ], ['Authorization' => 'Bearer '.$this->token]);

        $response->assertOk();
        $this->assertStringContainsString('no asignado', $response->json('error.message'));
    }
}
