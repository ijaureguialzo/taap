<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentEvent;
use App\Agents\EventSink;
use App\Models\Agent;
use App\Models\AgentEventRow;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingBroadcaster;
use Tests\TestCase;

/**
 * EventSink (realtime-chat-streaming, design D1/D2):
 * - los deltas (message/thinking) se acumulan en un buffer por agente y se
 *   publican como un único evento por ventana de coalescencia (~150 ms);
 * - un evento no-delta fuerza el flush inmediato del buffer antes de
 *   publicarse (el cliente nunca ve un message.final antes que los deltas);
 * - la publicacion es directa al servidor de eventos desde el proceso emisor
 *   (sin salto de worker), con timeout corto y try/catch.
 */
class EventSinkTest extends TestCase
{
    use RefreshDatabase;

    protected function agent(string $state = 'running'): Agent
    {
        $owner = User::factory()->create();

        return Agent::factory()->$state()->create(['owner_id' => $owner->id]);
    }

    /**
     * Las publicaciones de un tipo de evento dado, en el orden emitido.
     *
     * @return list<array{channels: list<string>, event: string, payload: array}>
     */
    protected function publishedOf(string $type): array
    {
        return array_values(array_filter(
            $this->broadcasts(),
            fn (array $b) => ($b['payload']['type'] ?? '') === $type,
        ));
    }

    public function test_deltas_in_the_same_window_are_coalesced_into_a_single_event(): void
    {
        // Working: sin efecto de estado (un idle pasaría a working y
        // persistiría la status.change, no el delta).
        $agent = $this->agent('working');
        $sink = new EventSink;

        foreach (['hola ', 'mundo ', '!!'] as $chunk) {
            $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', $chunk));
        }

        // La ventana aún no vence: NADA se publica todavía (todo se
        // acumula en el buffer).
        $this->assertSame([], $this->publishedOf('message.delta'));

        // Espera a que venza la ventana y dispara el siguiente delta: el
        // buffer acumulado se publica como UN único evento con el texto
        // en el orden emitido; el delta nuevo queda en la ventana siguiente.
        usleep(200_000);
        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', '.'));

        $deltas = $this->publishedOf('message.delta');
        $this->assertCount(1, $deltas, 'N deltas en la misma ventana -> un único evento');
        $this->assertSame(['agent.'.$agent->id], $deltas[0]['channels']);
        $this->assertSame('agent-event', $deltas[0]['event']);
        $this->assertSame('hola mundo !!', $deltas[0]['payload']['payload']['content']);
        $this->assertSame('run-1', $deltas[0]['payload']['payload']['run_id']);

        // El delta nuevo sigue acumulado (la ventana que vio es nueva).
        $this->assertCount(1, $this->publishedOf('message.delta'));

        // No persiste como fila (spec agent-chat: los deltas solo el final).
        $this->assertSame(0, AgentEventRow::where('agent_id', $agent->id)->count());
    }

    public function test_thinking_deltas_in_the_same_window_are_coalesced_into_a_single_event(): void
    {
        $agent = $this->agent('working');
        $sink = new EventSink;

        foreach (['pensando ', 'más ', '…'] as $chunk) {
            $sink->dispatch($agent->refresh(), AgentEvent::thinkingDelta('run-1', $chunk));
        }

        $this->assertSame([], $this->publishedOf('thinking.delta'));

        usleep(200_000);
        $sink->dispatch($agent->refresh(), AgentEvent::thinkingDelta('run-1', '?'));

        $deltas = $this->publishedOf('thinking.delta');
        $this->assertCount(1, $deltas);
        $this->assertSame('pensando más …', $deltas[0]['payload']['payload']['content']);
    }

    public function test_non_delta_event_flushes_the_buffer_before_publishing(): void
    {
        $agent = $this->agent('working');
        $sink = new EventSink;

        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'hola '));
        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'mundo'));
        $this->assertSame([], $this->publishedOf('message.delta'), 'sin flush no hay publicación');

        $sink->dispatch($agent->refresh(), AgentEvent::messageFinal('run-1', 'hola mundo', 'razonamiento'));

        // El delta se publica ANTES que el message.final que lo cierra:
        // el cliente jamás ve el final antes que los deltas que lo componen.
        $types = array_map(fn (array $b) => $b['payload']['type'] ?? '', $this->broadcasts());
        $deltaIdx = array_search('message.delta', $types, true);
        $finalIdx = array_search('message.final', $types, true);
        $this->assertNotFalse($deltaIdx, 'falta la publicación del delta acumulado');
        $this->assertNotFalse($finalIdx, 'falta la publicación del message.final');
        $this->assertLessThan($finalIdx, $deltaIdx, 'el delta debe precede al final');

        $delta = $this->publishedOf('message.delta')[0];
        $this->assertSame('hola mundo', $delta['payload']['payload']['content']);
        $this->assertSame(['agent.'.$agent->id], $delta['channels']);

        // El final también se persistió (solo una vez).
        $this->assertSame(1, ChatMessage::where('agent_id', $agent->id)->where('author', 'agent')->count());
    }

    public function test_non_delta_events_keep_persisting_and_publishing(): void
    {
        $agent = $this->agent();
        $sink = new EventSink;

        $sink->dispatch($agent->refresh(), AgentEvent::runStart('run-1'));

        // run.start + la status.change('working') que el sink aplica como
        // efecto de estado (el agente estaba idle).
        $this->assertSame(1, AgentEventRow::where('agent_id', $agent->id)->where('type', 'run.start')->count());
        $this->assertTrue(
            collect($this->broadcasts())->contains(fn (array $b) => ($b['payload']['type'] ?? '') === 'run.start')
        );
        $this->assertSame('working', $agent->refresh()->status->value, 'el delta de estado se aplica y difunde');
    }

    public function test_message_delta_is_not_queued_and_publish_is_direct(): void
    {
        // Sin salto de worker: un delta NO genera ningún job BroadcastEvent.
        Queue::fake();

        $agent = $this->agent('working');
        $sink = new EventSink;

        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'hola'));
        usleep(200_000);
        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'mundo'));

        Queue::assertNotPushed(BroadcastEvent::class);

        // La publicación directa se intentó (el broadcaster de test la
        // capturó) con timeout corto configurado en la conexión.
        $deltas = $this->publishedOf('message.delta');
        $this->assertCount(1, $deltas, 'el delta acumulado se publicó por el canal directo');
        $this->assertSame(['agent.'.$agent->id], $deltas[0]['channels']);
        $this->assertSame(2, config('broadcasting.connections.reverb.client_options.timeout'));

        // Los deltas no se persisten.
        $this->assertSame(0, AgentEventRow::where('agent_id', $agent->id)->count());
    }

    public function test_publish_failure_is_caught_and_logged_and_the_turn_continues(): void
    {
        $agent = $this->agent('working');
        $sink = new EventSink;

        $failing = new class extends RecordingBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = []): void
            {
                throw new \RuntimeException('Reverb caido');
            }
        };
        $this->app->make(BroadcastManager::class)->extend('recording', fn () => $failing);

        Log::spy();

        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'hola'));
        usleep(200_000);
        // No debe lanzar: el fallo de publicación se registra y el turno continúa.
        $sink->dispatch($agent->refresh(), AgentEvent::messageDelta('run-1', 'mundo'));

        Log::shouldHaveReceived('warning');
        $this->assertSame(0, AgentEventRow::where('agent_id', $agent->id)->count());
    }

    public function test_message_final_persists_thinking_in_meta_separated_from_content(): void
    {
        $agent = $this->agent();
        $sink = new EventSink;

        $sink->dispatch($agent->refresh(), AgentEvent::messageFinal(
            'run-1',
            'La respuesta final.',
            'El razonamiento completo del turno.'
        ));

        $message = ChatMessage::where('agent_id', $agent->id)->latest('id')->first();
        $this->assertNotNull($message);
        $this->assertSame('agent', $message->author);
        $this->assertSame('La respuesta final.', $message->content, 'el contenido NO incluye el razonamiento fundido');
        $this->assertSame(['run_id' => 'run-1', 'thinking' => 'El razonamiento completo del turno.'], $message->meta);

        $this->assertTrue(
            collect($this->broadcasts())->contains(fn (array $b) => ($b['payload']['type'] ?? '') === 'message.final')
        );
    }

    public function test_message_final_without_thinking_persists_empty_meta_thinking(): void
    {
        $agent = $this->agent();
        $sink = new EventSink;

        $sink->dispatch($agent->refresh(), AgentEvent::messageFinal('run-1', 'Solo texto.'));

        $message = ChatMessage::where('agent_id', $agent->id)->latest('id')->first();
        $this->assertSame(['run_id' => 'run-1', 'thinking' => ''], $message->meta);
    }

    public function test_re_emitted_identical_final_is_still_deduplicated(): void
    {
        // Pi reemite message_end del historial al re-adjuntar: el anti-dup de
        // (run_id, contenido, razonamiento) sigue cubriéndolo.
        $agent = $this->agent();
        $sink = new EventSink;
        $event = AgentEvent::messageFinal('run-1', 'Hola.', 'Pensé esto.');

        $sink->dispatch($agent->refresh(), $event);
        $sink->dispatch($agent->refresh(), $event);

        $this->assertSame(1, ChatMessage::where('agent_id', $agent->id)->count());
    }
}
