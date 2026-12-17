<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\AgentRuntimeAdapter;
use App\Agents\ChatService;
use App\Agents\MemoryContextBuilder;
use App\Agents\RuntimeAdapters;
use App\Models\Agent;
use App\Models\AgentMemorySynthesis;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\UserMemoryRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Memoria inyectada en cada turno (agent-memory-and-communication 2.3,
 * design D2): el runtime recibe memoria + síntesis + sala compartida prefijados
 * al mensaje, sin tocar el mensaje persistido en el chat.
 */
class MemoryContextInjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivered_prompt_includes_memory_synthesis_and_room_but_history_is_clean(): void
    {
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id, 'status' => 'idle', 'runtime' => 'pi']);

        $agent->memories()->create(['created_by' => 'user', 'body' => 'la cita con Ana es el jueves']);
        $agent->memories()->create(['created_by' => 'agent', 'author_agent_id' => $agent->id, 'body' => 'la clave del modelo empieza por A']);

        $synthesis = AgentMemorySynthesis::factory()->create(['agent_id' => $agent->id, 'body' => 'síntesis: progreso del turno anterior', 'event_range' => '2026-12-09T00:00Z -> 2026-12-10T00:00Z']);

        UserMemoryRoom::factory()->create([
            'user_id' => $owner->id,
            'entry_agent_id' => $agent->id,
            'entry_body' => 'recuerdo compartido de prueba',
        ]);

        $manager = $this->createMock(AgentManager::class);
        $this->app->instance(AgentManager::class, $manager);

        $delivered = null;
        $adapter = $this->createMock(AgentRuntimeAdapter::class);
        $adapter->method('writeMessage')->willReturnCallback(function ($a, $content, $userId = null) use (&$delivered) {
            $delivered = $content;
        });
        $adapters = $this->createMock(RuntimeAdapters::class);
        $adapters->method('for')->willReturn($adapter);
        $this->app->instance(RuntimeAdapters::class, $adapters);

        $message = app(ChatService::class)->send($agent->refresh(), $owner, 'hola');

        // Historial: el mensaje persistido es el mensaje ORIGINAL (sin wrapper).
        $this->assertSame('hola', $message->content);

        $persisted = ChatMessage::where('agent_id', $agent->id)->where('author', 'user')->first();
        $this->assertNotNull($persisted);
        $this->assertSame('hola', $persisted->content);
        $this->assertNotSame($message->content, null);

        // Entrega al runtime: memoria + síntesis + sala + el mensaje original.
        $this->assertNotNull($delivered);
        $this->assertStringContainsString('[Memoria del agente]', $delivered);
        $this->assertStringContainsString('la cita con Ana es el jueves', $delivered);
        $this->assertStringContainsString('[Síntesis entre turnos]', $delivered);
        $this->assertStringContainsString('síntesis: progreso del turno anterior', $delivered);
        $this->assertStringContainsString('[Sala compartida del usuario]', $delivered);
        $this->assertStringContainsString('recuerdo compartido de prueba', $delivered);
        $this->assertStringEndsWith('hola', $delivered);

        // El wrapper NO contamina el historial: la búsqueda ve el contenido limpio.
        $this->assertNotSame('hola', $delivered);
    }

    public function test_no_memories_means_no_wrapper_added(): void
    {
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id, 'status' => 'idle', 'runtime' => 'pi']);

        $manager = $this->createMock(AgentManager::class);
        $this->app->instance(AgentManager::class, $manager);

        $delivered = null;
        $adapter = $this->createMock(AgentRuntimeAdapter::class);
        $adapter->method('writeMessage')->willReturnCallback(function ($a, $content, $userId = null) use (&$delivered) {
            $delivered = $content;
        });
        $adapters = $this->createMock(RuntimeAdapters::class);
        $adapters->method('for')->willReturn($adapter);
        $this->app->instance(RuntimeAdapters::class, $adapters);

        $message = app(ChatService::class)->send($agent->refresh(), $owner, 'hola');

        $this->assertSame('hola', $message->content);
        $this->assertSame('hola', $delivered);
    }

    public function test_context_builder_clips_long_memories(): void
    {
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $agent->memories()->create(['created_by' => 'user', 'body' => str_repeat('x', 1200)]);

        $builder = new MemoryContextBuilder;
        $wrapped = $builder->wrap($agent, 'hola');

        $this->assertStringContainsString('[Memoria del agente]', $wrapped);
        $this->assertStringContainsString('…', $wrapped);
        $this->assertStringNotContainsString(str_repeat('x', 1200), $wrapped);
    }
}
