<?php

namespace App\Agents;

use App\Enums\AgentStatus;
use App\Jobs\SendAgentFailureNotification;
use App\Models\Agent;
use App\Models\AgentEventRow;
use App\Models\ChatMessage;
use App\Services\ChannelMessageDispatcher;
use App\Support\Settings;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Support\Facades\Log;

/**
 * Unico punto de entrada de los eventos normalizados (design.md D2).
 *
 * - Persiste la cronologia (agent_events)
 * - Difunde a la Web/iOS por el canal Reverb `agent.{id}` (publicacion
 *   directa desde el proceso emisor, sin salto de worker: realtime-chat-
 *   streaming D1)
 * - Coalesce los deltas (message/thinking) en una ventana fija (~150 ms)
 * - Efectos de estado: run/agent_start -> working; settled -> idle;
 *   message.final -> ChatMessage; status.change -> agents.status
 */
class EventSink
{
    /**
     * Cadencia de coalescencia de deltas (constante de código, design D2):
     * los deltas se acumulan y se publican como un único evento por ventana,
     * de modo que la tasa de eventos esté limitada por la cadencia y no por
     * la tasa de tokens del modelo.
     */
    protected const DELTA_WINDOW_MS = 150;

    /**
     * Buffer de deltas por agente (design D2): el texto/razonamiento se
     * acumula en el orden emitido y se publica como un único evento por
     * ventana de coalescencia (~150 ms). Un evento no-delta fuerza un flush
     * inmediato del buffer antes de publicarse.
     *
     * @var array<int, array{run_id: ?string, content: string, thinking: string, window_start: float}>
     */
    protected array $deltaBuffers = [];

    public function dispatch(Agent $agent, AgentEvent $event): void
    {
        if ($this->isDelta($event->type)) {
            $this->handleDelta($agent, $event);

            return;
        }

        // Un evento no-delta fuerza el flush inmediato del buffer antes de
        // publicarse: el cliente nunca ve un message.final antes que los
        // deltas que lo componen (design D2).
        $this->flushDeltaBuffer($agent, force: true);

        $this->dispatchNonDelta($agent, $event);
    }

    protected function isDelta(string $type): bool
    {
        return $type === 'message.delta' || $type === 'thinking.delta';
    }

    /**
     * Los deltas se acumulan en el buffer por agente y se publican como un
     * único evento por ventana de coalescencia (design D2). El efecto de
     * estado (working) se aplica como antes.
     */
    protected function handleDelta(Agent $agent, AgentEvent $event): void
    {
        $id = $agent->id;
        $this->deltaBuffers[$id] ??= [
            'run_id' => null,
            'content' => '',
            'thinking' => '',
            'window_start' => microtime(true) * 1000,
        ];

        // Publicar ANTES de acumular: si la ventana anterior venció, el
        // buffer acumulado se publica como un único evento por tipo (el
        // siguiente delta abre una ventana nueva).
        $this->flushDeltaBuffer($agent, force: false);

        $buffer = $this->deltaBuffers[$id];
        $runId = $event->payload['run_id'] ?? null;
        if ($runId !== null) {
            $buffer['run_id'] = (string) $runId;
        }

        $content = (string) ($event->payload['content'] ?? '');
        if ($event->type === 'message.delta') {
            $buffer['content'] .= $content;
        } else {
            $buffer['thinking'] .= $content;
        }
        $this->deltaBuffers[$id] = $buffer;

        // El efecto de estado se aplica como antes: el agente pasa a
        // «trabajando» (applySideEffects gestiona message/thinking.delta).
        $this->applySideEffects($agent, new AgentEventRow([
            'agent_id' => $agent->id,
            'type' => $event->type,
            'payload' => $event->payload,
            'occurred_at' => $event->at,
        ]));
    }

    /**
     * Publica los deltas acumulados (un evento por tipo, en el orden
     * emitido). Si `$force` es false, solo publica cuando ha vencido la
     * ventana de coalescencia (~150 ms) desde el arranque de la ventana
     * (o desde el flush anterior).
     */
    protected function flushDeltaBuffer(Agent $agent, bool $force): void
    {
        $id = $agent->id;
        $buffer = $this->deltaBuffers[$id] ?? null;
        if ($buffer === null) {
            return;
        }

        $now = microtime(true) * 1000;
        if (! $force && ($now - $buffer['window_start']) < self::DELTA_WINDOW_MS) {
            return; // la ventana aún no vence: se sigue acumulando
        }

        if ($buffer['content'] === '' && $buffer['thinking'] === '') {
            return; // nada acumulado que publicar
        }

        if ($buffer['content'] !== '') {
            $this->publish($agent, 'message.delta', ['run_id' => $buffer['run_id'], 'content' => $buffer['content']]);
        }
        if ($buffer['thinking'] !== '') {
            $this->publish($agent, 'thinking.delta', ['run_id' => $buffer['run_id'], 'content' => $buffer['thinking']]);
        }

        $this->deltaBuffers[$id] = [
            'run_id' => $buffer['run_id'],
            'content' => '',
            'thinking' => '',
            'window_start' => $now,
        ];
    }

    /**
     * Ruta de un evento no-delta: persiste la fila, aplica los efectos de
     * estado y difunde. Un message.final REEMITIDO (pi lo reemite del
     * historial al re-adjuntar) NO se difunde: el cliente ya lo procesó y un
     * segundo message.final cerraria de nuevo el esqueleto / la tarjeta de
     * aprobacion. Se comprueba ANTES de applySideEffects: una vez persistido,
     * el final propio ya seria el "ultimo" y la comprobación siempre daría
     * duplicado.
     */
    protected function dispatchNonDelta(Agent $agent, AgentEvent $event): void
    {
        $row = new AgentEventRow([
            'agent_id' => $agent->id,
            'type' => $event->type,
            'payload' => $event->payload,
            'occurred_at' => $event->at,
        ]);
        $row->save();

        $finalDuplicate = $event->type === 'message.final'
            && $this->finalIsDuplicate($agent, $event->payload);

        $this->applySideEffects($agent, $row);

        if (! $finalDuplicate) {
            $this->publish($agent, $event->type, $event->payload, $event->at->format('c'));
        }
    }

    /**
     * Publicación directa al servidor de eventos (Reverb) desde el proceso
     * emisor (design D1): sin salto de worker. El timeout de la llamada vive
     * en el cliente HTTP del broadcaster (config/broadcasting.php);
     * try/catch: si Reverb está caído, se registra el fallo y el turno
     * continúa (el cliente tiene el respaldo de sondeo, design D4).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function publish(Agent $agent, string $type, array $payload, ?string $at = null): void
    {
        try {
            app(BroadcastFactory::class)
                ->connection()
                ->broadcast(
                    ['agent.'.$agent->id],
                    'agent-event',
                    [
                        'agent_id' => $agent->id,
                        'type' => $type,
                        'payload' => $payload,
                        'at' => $at ?? now()->toIso8601String(),
                    ],
                );
        } catch (\Throwable $e) {
            Log::warning('EventSink: fallo al publicar el evento '.$type.' (agent '.$agent->id.'): '.$e->getMessage());
        }
    }

    protected function applySideEffects(Agent $agent, AgentEventRow $row): void
    {
        $payload = $row->payload ?? [];

        switch ($row->type) {
            case 'run.start':
            case 'message.delta':
            case 'thinking.delta':
                if (! $agent->status->isRunning() || $agent->status !== AgentStatus::Working) {
                    $this->setStatus($agent, AgentStatus::Working);
                }
                break;

            case 'run.end':
            case 'status.change':
                $status = $payload['status'] ?? null;
                if ($status) {
                    $map = [
                        // el runtime esta vivo y la sesion responde: "listo"
                        'ready' => AgentStatus::Idle,
                        'idle' => AgentStatus::Idle,
                        'working' => AgentStatus::Working,
                        'waiting-approval' => AgentStatus::WaitingApproval,
                        'error' => AgentStatus::Error,
                        'stopped' => AgentStatus::Stopped,
                        'offline' => AgentStatus::Offline,
                        'starting' => AgentStatus::Starting,
                    ];
                    if (isset($map[$status])) {
                        $this->setStatus($agent, $map[$status]);
                    }
                } elseif ($row->type === 'run.end') {
                    $this->setStatus($agent, AgentStatus::Idle);
                    // Si el turno termina con aprobaciones colgadas (abort),
                    // quedan sin efecto: la tarjeta de la web no debe
                    // reaparecer con una aprobacion de un turno muerto.
                    $this->resolvePendingApprovals($agent, 'run-ended');
                }
                break;

            case 'message.final':
                if (! $this->finalIsDuplicate($agent, $payload)) {
                    ChatMessage::create([
                        'agent_id' => $agent->id,
                        'author' => 'agent',
                        'content' => (string) ($payload['content'] ?? ''),
                        'meta' => [
                            'run_id' => $payload['run_id'] ?? null,
                            'thinking' => (string) ($payload['thinking'] ?? ''),
                        ],
                    ]);
                    $agent->forceFill(['last_active_at' => $row->occurred_at])->save();
                }
                break;

            case 'approval.request':
                if ($agent->status !== AgentStatus::WaitingApproval) {
                    $this->setStatus($agent, AgentStatus::WaitingApproval);
                }
                break;

            case 'approval.resolved':
                // Marca la fila del request como resuelta (sino queda
                // para siempre en pending_approvals; el whereNot con NULL
                // la escondia).
                $reqId = $payload['id'] ?? null;
                if ($reqId !== null) {
                    $requestRow = AgentEventRow::where('agent_id', $agent->id)
                        ->where('type', 'approval.request')
                        ->where('payload->id', $reqId)
                        ->where('payload->resolved', '!=', true)
                        ->latest('occurred_at')
                        ->first();
                    if ($requestRow) {
                        $p = $requestRow->payload;
                        $p['resolved'] = true;
                        $p['approved'] = $payload['approved'] ?? null;
                        $requestRow->forceFill(['payload' => $p])->save();
                    }
                }
                if ($agent->status === AgentStatus::WaitingApproval) {
                    $this->setStatus($agent, AgentStatus::Idle);
                }
                break;

            case 'error':
                Log::warning('Agente '.$agent->id.': '.($payload['message'] ?? 'error sin detalle'));
                break;
        }
    }

    /**
     * Anti-duplicidad (pi reemite `message_end` del historial al
     * re-adjuntar/probar): el ultimo final persistido con el mismo
     * (run_id, contenido, razonamiento) se considera reemision.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function finalIsDuplicate(Agent $agent, array $payload): bool
    {
        $last = ChatMessage::where('agent_id', $agent->id)
            ->where('author', 'agent')
            ->latest('id')
            ->first();

        return (bool) ($last && $last->content === (string) ($payload['content'] ?? '')
            && ($last->meta['run_id'] ?? null) === ($payload['run_id'] ?? null)
            && ($last->meta['thinking'] ?? '') === (string) ($payload['thinking'] ?? ''));
    }

    /**
     * Marca como resueltas (superadas) las aprobaciones colgadas del
     * agente: no tienen ya sentido (el turno ha terminado o el agente se
     * ha detenido) y la web las re-montaria como tarjeta en cada carga.
     */
    public function resolvePendingApprovals(Agent $agent, string $reason): void
    {
        AgentEventRow::where('agent_id', $agent->id)
            ->where('type', 'approval.request')
            ->whereNot('payload->resolved', true)
            ->get()
            ->each(function (AgentEventRow $row) use ($reason): void {
                $p = $row->payload ?? [];
                $p['resolved'] = true;
                $p['outcome'] = 'superseded';
                $p['reason'] = $reason;
                $row->forceFill(['payload' => $p])->save();
            });
    }

    protected function setStatus(Agent $agent, AgentStatus $status): void
    {
        if ($agent->status === $status) {
            return;
        }

        $previous = $agent->status;

        Log::info("EventSink: setStatus {$agent->id} ".$agent->status->value.' -> '.$status->value.' de: '.collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4))->map(fn ($f) => ($f['class'] ?? '?').'::'.$f['function'])->implode(' <- '));
        $agent->status = $status;
        if ($status === AgentStatus::Working || $status === AgentStatus::Idle) {
            $agent->last_active_at = now();
        }
        $agent->save();

        // Webhook saliente al fallo (agent-failure-notifications): encolamos
        // la notificación fuera del camino crítico; los fallos del webhook no
        // bloquean ni cambian la transición.
        if ($status === AgentStatus::Error) {
            $settings = app(Settings::class);
            // El job re-chequea la configuración al procesarse: encendemos
            // el job solo si el webhook está configurado (evita un job vacío).
            if ($settings->failureWebhookUrl()) {
                SendAgentFailureNotification::dispatch(
                    $agent->id,
                    $previous->value,
                    $status->value,
                    $this->causeForError($agent)
                );
            }
        }

        // Canal entre agentes (agent-memory-and-communication D5): al pasar a
        // reposo, el mensaje pendiente más antiguo se entrega FIFO.
        if ($status === AgentStatus::Idle) {
            try {
                app(ChannelMessageDispatcher::class)->dispatchNext($agent->refresh());
            } catch (\Throwable $e) {
                Log::warning('EventSink: fallo entregando mensaje de canal (agente '.$agent->id.'): '.$e->getMessage());
            }
        }

        // Avisamos el cambio a quien no vio los eventos intermedios
        $this->dispatch(
            $agent->refresh(),
            AgentEvent::statusChange($status->value)
        );
    }

    /** Última causa de error de un agente (payload del evento más reciente). */
    protected function causeForError(Agent $agent): string
    {
        $last = $agent->events()
            ->where('type', 'error')
            ->latest('occurred_at')
            ->first();

        $payload = (array) ($last === null ? [] : $last->payload);

        return (string) ($payload['message'] ?? 'error');
    }
}
