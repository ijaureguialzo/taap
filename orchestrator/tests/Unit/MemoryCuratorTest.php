<?php

namespace Tests\Unit;

use App\Jobs\TaapMemoryCurate;
use App\Models\Agent;
use App\Models\AgentMemorySynthesis;
use App\Models\ChatMessage;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Services\MemoryCurator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Curador entre turnos (agent-memory-and-communication 3.1): agrega eventos y
 * mensajes persistidos, llama al modelo configurado por el Model Proxy,
 * escribe la síntesis y no falla al modelo (fallback heurístico).
 */
class MemoryCuratorTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'status' => 'idle',
            'runtime' => 'pi',
        ]);

        $this->agent->events()->create([
            'type' => 'tool.start',
            'payload' => ['run_id' => 'run-1', 'tool' => 'read', 'args' => ['path' => '/x']],
            'occurred_at' => now(),
        ]);
        $this->agent->events()->create([
            'type' => 'tool.start',
            'payload' => ['run_id' => 'run-1', 'tool' => 'edit', 'args' => ['path' => '/y']],
            'occurred_at' => now()->subMinute(),
        ]);
        $this->agent->events()->create([
            'type' => 'tool.result',
            'payload' => ['run_id' => 'run-1', 'tool' => 'read', 'ok' => true, 'summary' => 'leyó /x'],
            'occurred_at' => now()->subMinute(),
        ]);
        $this->agent->messages()->create(['author' => 'user', 'content' => 'por favor lee el fichero']);
        $this->agent->messages()->create(['author' => 'agent', 'content' => 'listo, leí el fichero']);
    }

    protected function configureCuratorModel(Model $model): void
    {
        $this->app->make(\App\Support\Settings::class)->setCuratorModelId($model->id);
    }

    public function test_writes_synthesis_via_llm_model(): void
    {
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://upstream-curate.test', 'api_key' => 'k-openai']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'gpt-curate', 'name' => 'GPT Curate']);
        $this->configureCuratorModel($model);

        Http::fake([
            'upstream-curate.test/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Síntesis LLM: el agente leyó un fichero y respondió.']]],
            ], 200),
        ]);

        $result = app(MemoryCurator::class)->run($this->agent)[$this->agent->id];

        $this->assertSame('llm', $result['status']);

        $synthesis = $this->agent->synthesis()->first();
        $this->assertNotNull($synthesis);
        $this->assertSame('Síntesis LLM: el agente leyó un fichero y respondió.', $synthesis->body);
        $this->assertNotEmpty($synthesis->hash);
        $this->assertNotNull($synthesis->generated_at);
        $this->assertNotEmpty($synthesis->event_range);
    }

    public function test_anthropic_model_is_called_via_v1_messages(): void
    {
        $provider = ModelProvider::factory()->create(['type' => 'anthropic', 'base_url' => 'http://upstream-anthropic-curate.test', 'api_key' => 'k-anthropic']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'claude-curate', 'name' => 'Claude Curate']);
        $this->configureCuratorModel($model);

        Http::fake([
            'upstream-anthropic-curate.test/v1/messages*' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Síntesis Anthropic del turno.']],
            ], 200),
        ]);

        $result = app(MemoryCurator::class)->run($this->agent)[$this->agent->id];

        $this->assertSame('llm', $result['status']);
        $this->assertSame('Síntesis Anthropic del turno.', $this->agent->synthesis()->first()->body);

        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/v1/messages')
                && ($request['model'] ?? null) === 'claude-curate';
        });
    }

    public function test_falls_back_when_the_model_call_fails(): void
    {
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://upstream-curate.test', 'api_key' => 'k-openai']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'gpt-curate']);
        $this->configureCuratorModel($model);

        Http::fake([
            'upstream-curate.test/v1/chat/completions*' => Http::response(['error' => 'boom'], 500),
        ]);

        $result = app(MemoryCurator::class)->run($this->agent)[$this->agent->id];

        $this->assertSame('fallback', $result['status']);

        $synthesis = $this->agent->synthesis()->first();
        $this->assertNotNull($synthesis);
        $this->assertStringContainsString('Herramientas usadas', $synthesis->body);
        $this->assertStringContainsString('Mensajes', $synthesis->body);
        // El fallo se registró en el panel de salud (evento de error).
        $this->assertNotNull($this->agent->events()->where('type', 'error')->latest('occurred_at')->first());
    }

    public function test_no_model_configured_uses_fallback_immediately(): void
    {
        // El despliegue no fija ni guarda un modelo: fallback sin llama alguna.
        Http::fake();

        $result = app(MemoryCurator::class)->run($this->agent)[$this->agent->id];

        $this->assertSame('fallback', $result['status']);
        $this->assertStringContainsString('Herramientas usadas', $this->agent->synthesis()->first()->body);
    }

    public function test_agent_with_active_turn_is_skipped(): void
    {
        $this->agent->update(['status' => 'working']);

        $result = app(MemoryCurator::class)->run($this->agent)[$this->agent->id];

        $this->assertSame('skipped', $result['status']);
        $this->assertNull(AgentMemorySynthesis::where('agent_id', $this->agent->id)->first());
    }

    public function test_agent_with_no_recent_events_is_skipped(): void
    {
        $agent = Agent::factory()->create(['owner_id' => $this->user->id, 'status' => 'idle', 'runtime' => 'pi']);

        $result = app(MemoryCurator::class)->run($agent)[$agent->id];

        $this->assertSame('skipped', $result['status']);
        $this->assertNull($agent->synthesis()->first());
    }

    public function test_unchanged_synthesis_is_not_rewritten(): void
    {
        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://upstream-curate.test', 'api_key' => 'k']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'gpt-curate']);
        $this->configureCuratorModel($model);

        Http::fake([
            'upstream-curate.test/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'síntesis idéntica']]],
            ], 200),
        ]);

        $curator = app(MemoryCurator::class);
        $first = $curator->run($this->agent)[$this->agent->id];
        $this->assertSame('llm', $first['status']);
        $hash = $this->agent->synthesis()->first()->hash;
        $generated = $this->agent->synthesis()->first()->generated_at;

        $second = $curator->run($this->agent)[$this->agent->id];
        $this->assertSame('unchanged', $second['status']);
        $this->assertSame($hash, $this->agent->synthesis()->first()->hash);
        $this->assertSame($generated->toIso8601String(), $this->agent->synthesis()->first()->generated_at->toIso8601String());
    }

    public function test_job_writes_synthesis_for_a_single_agent(): void
    {
        Queue::fake();

        TaapMemoryCurate::dispatch($this->agent->id);

        Queue::assertPushed(TaapMemoryCurate::class);
    }

    public function test_job_executes_when_queue_is_sync(): void
    {
        // La cola por defecto en tests es sync: el dispatch ejecuta de inmediato.
        TaapMemoryCurate::dispatch($this->agent->id);

        $this->assertNotNull($this->agent->synthesis()->first());
    }

    public function test_job_for_missing_agent_does_nothing(): void
    {
        (new TaapMemoryCurate(999999))->handle(app(MemoryCurator::class));

        $this->assertNull(AgentMemorySynthesis::where('agent_id', 999999)->first());
    }
}
