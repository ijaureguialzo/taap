<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseChunk;
use App\Models\KnowledgeBaseFile;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Servidor MCP «base_conocimiento» (knowledge-bases D6): las tools
 * list_bases y consultar_base_conocimiento operan sobre las bases conectadas
 * al agente (vía la puerta del bridge con el token del agente).
 */
class KnowledgeBaseBridgeTest extends TestCase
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

    protected function bridge(array $body, string $server = 'base_conocimiento')
    {
        return $this->postJson("/api/mcp/agents/{$this->agent->id}/bridge?server={$server}", $body, [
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

    protected function connectedKb(string $name = 'Manual', ?string $description = 'Docs de referencia'): KnowledgeBase
    {
        $kb = KnowledgeBase::factory()->create([
            'owner_id' => $this->user->id,
            'name' => $name,
            'description' => $description,
        ]);
        $this->agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);

        return $kb;
    }

    /* ── initialize / tools/list ─────────────────── */

    public function test_tools_list_returns_both_tools(): void
    {
        $response = $this->rpc('tools/list', []);

        $response->assertOk();
        $names = collect($response->json('result.tools'))->map(fn ($t) => $t['name'])->all();
        $this->assertSame(['list_bases', 'consultar_base_conocimiento'], $names);
    }

    public function test_initialize_responds_with_server_info(): void
    {
        $response = $this->rpc('initialize', ['protocolVersion' => '2024-11-05', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0.0']]);

        $response->assertOk();
        $this->assertSame('base_conocimiento', $response->json('result.serverInfo.name'));
    }

    /* ── list_bases ──────────────────────────── */

    public function test_list_bases_returns_connected_kbes(): void
    {
        $this->connectedKb('Manual interno', 'Guía interna');
        $this->connectedKb('Manual externo', null);

        $response = $this->rpc('tools/call', ['name' => 'list_bases', 'arguments' => []]);

        $response->assertOk();
        $text = $response->json('result.content.0.text');

        $this->assertStringContainsString('Manual interno', $text);
        $this->assertStringContainsString('Guía interna', $text);
        $this->assertStringContainsString('Manual externo', $text);
    }

    public function test_list_bases_with_no_connections(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'list_bases', 'arguments' => []]);

        $response->assertOk();
        $this->assertStringContainsString('Sin bases', $response->json('result.content.0.text'));
    }

    /* ── consultar_base_conocimiento ────────────── */

    public function test_consultar_fails_without_base_id(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['consulta' => 'algo']]);

        $response->assertOk();
        $this->assertStringContainsString('base_id', $response->json('error.message'));
    }

    public function test_consultar_fails_without_consulta(): void
    {
        $kb = $this->connectedKb();

        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['base_id' => $kb->id, 'consulta' => '']]);

        $response->assertOk();
        $this->assertStringContainsString('consulta', $response->json('error.message'));
    }

    public function test_consultar_rejects_unconnected_kb(): void
    {
        $kb = KnowledgeBase::factory()->create(['owner_id' => $this->user->id, 'name' => 'Ajena']);

        // El agente NO está conectado a esta KB
        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['base_id' => $kb->id, 'consulta' => 'test']]);

        $response->assertOk();
        $this->assertStringContainsString('no conectada', $response->json('error.message'));
    }

    public function test_consultar_without_embedding_model_returns_clear_error(): void
    {
        $kb = $this->connectedKb('KB con embedding');

        // Sin modelo de embeddings configurado
        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['base_id' => $kb->id, 'consulta' => 'test']]);

        $response->assertOk();
        $this->assertStringContainsString('embeddings', $response->json('error.message'));
    }

    public function test_consultar_on_sqlite_returns_honest_error_without_pgvector(): void
    {
        $kb = $this->connectedKb('KB sqlite');
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'emb', 'capabilities' => ['embedding'], 'embedding_dim' => 4]);
        app(\App\Support\Settings::class)->setEmbeddingModelId($model->id);

        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            'data' => [['index' => 0, 'embedding' => [0.1, 0.2, 0.3, 0.4]]],
        ], 200)]);

        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['base_id' => $kb->id, 'consulta' => 'test']]);

        $response->assertOk();
        $this->assertStringContainsString('búsqueda vectorial', $response->json('error.message'));
    }

    public function test_invalid_token_returns_error(): void
    {
        $response = $this->postJson("/api/mcp/agents/{$this->agent->id}/bridge?server=base_conocimiento", [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ], ['Authorization' => 'Bearer wrong-token']);

        $response->assertOk();
        $this->assertStringContainsString('token', $response->json('error.message'));
    }

    public function test_unknown_tool_returns_error(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'no_existe', 'arguments' => []]);

        $response->assertOk();
        $this->assertStringContainsString('no_existe', $response->json('error.message'));
    }

    public function test_query_embedding_is_called_with_the_embedding_model(): void
    {
        $kb = $this->connectedKb('KB consulta');
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'emb-q', 'capabilities' => ['embedding'], 'embedding_dim' => 4]);
        app(\App\Support\Settings::class)->setEmbeddingModelId($model->id);

        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([
            'data' => [['index' => 0, 'embedding' => [0.1, 0.2, 0.3, 0.4]]],
        ], 200)]);

        $response = $this->rpc('tools/call', ['name' => 'consultar_base_conocimiento', 'arguments' => ['base_id' => $kb->id, 'consulta' => 'hola']]);

        $response->assertOk();
        // el servidor HTTP fue llamado con la consulta
        \Illuminate\Support\Facades\Http::assertSent(fn ($req) => str_contains($req->url(), '/embeddings'));
        // sqlite: búsqueda no disponible → error legible
        $this->assertStringContainsString('búsqueda vectorial', $response->json('error.message'));
    }
}
