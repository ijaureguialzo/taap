<?php

namespace App\Agents;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Support\DockerClient;
use Illuminate\Support\Str;

/**
 * Adaptador Pi (superficie nativa: `pi --mode rpc`, JSONL por stdio).
 *
 * La maquinaria de la superficie (coprocesos, drain, watchdog, cola) vive
 * en {@see StdioRpcAdapter}; este aportara el dialecto RPC de pi-coding-agent.
 * Mapa de eventos (ver docs/rpc.md y json.md de pi-coding-agent):
 *   agent_start            -> run.start
 *   agent_settled{aborted}-> run.end
 *   message_update (delta) -> message.delta
 *   message_update (thinking_delta) -> thinking.delta
 *   message_end (assistant)-> message.final (con bloques thinking en `thinking`)
 *   tool_execution_start   -> tool.start
 *   tool_execution_end     -> tool.result
 *   extension_ui_request   -> approval.request (dialogos)
 */
class PiAdapter extends StdioRpcAdapter
{
    public function __construct(
        DockerClient $docker,
        EventSink $sink,
    ) {
        parent::__construct($docker, $sink);
    }

    protected function name(): string
    {
        return 'Pi';
    }

    /** Sondeo get_state del modo RPC (la respuesta marca "ready" en el sink). */
    public function probePayload(Agent $agent): array
    {
        return ['type' => 'get_state', 'id' => 'taap-ready-'.$agent->id.'-'.time()];
    }

    public function sendUserMessage(Agent $agent, string $content, ?int $userId = null): void
    {
        if (! $this->ensureAttached($agent)) {
            throw new \RuntimeException('No hay sesion RPC viva para el agente');
        }

        // Si el agente está en plena corrida, cola el mensaje (FIFO)
        $extra = $agent->status === AgentStatus::Working
            ? ['streamingBehavior' => 'followUp']
            : [];

        $this->writePrompt($agent, $content, $extra);
    }

    /**
     * Envio de mensaje sin adjuntar: escribe el prompt en el IPC (el bucle
     * writer del bridge lo entrega al FIFO). El worker de cola no spawnea
     * coprocesos: evita writer duplicados.
     */
    public function writeMessage(Agent $agent, string $content, ?int $userId = null): void
    {
        // Sin attach aqui: el bridge es el unico que spawnea coprocesos
        // (evita writer duplicados por carrera). El prompt queda en el
        // fichero y el bucle writer del bridge lo entrega al FIFO.
        if (! isset($this->sessions[$agent->id])) {
            $dir = $this->docker->rpcDir($agent->id);
            if (! is_dir($dir)) {
                throw new \RuntimeException('No hay area RPC para el agente');
            }
        }

        $extra = $agent->status->value === 'working'
            ? ['streamingBehavior' => 'followUp']
            : [];

        $this->writePrompt($agent, $content, $extra);
    }

    public function resolveApproval(Agent $agent, string $approvalId, bool $approved, ?string $note = null): void
    {
        // La UI envia la opcion elegida en `note` (`once`/`always`/`deny`);
        // un texto libre se pasa como nota y la opcion se deduce del booleano.
        $option = in_array($note, ['once', 'always', 'deny'], true)
            ? $note
            : ($approved ? 'once' : 'deny');
        $note = in_array($note, ['once', 'always', 'deny'], true) ? null : $note;

        // El shape cubre los tres dialogos del modo RPC: confirm lee
        // `confirmed`, select/input leen `value`. Sin `confirmed`, un
        // confirm aprobado se resolveria como denegado. Para select el
        // valor es la opcion elegida (el extension lo lee literal).
        if (isset($this->sessions[$agent->id]['approvals'][$approvalId])) {
            unset($this->sessions[$agent->id]['approvals'][$approvalId]);
        }

        $this->write($agent, [
            'id' => $approvalId,
            'type' => 'extension_ui_response',
            'confirmed' => $approved,
            'value' => in_array($option, ['once', 'always', 'deny'], true) ? $option : 'ok',
            'cancelled' => false,
        ]);

        $this->sink->dispatch($agent, AgentEvent::approvalResolved(null, $approvalId, $approved, $option));
    }

    public function applyConfig(Agent $agent): void
    {
        // Pi lee agent.env (MODEL, SYSTEM_PROMPT) y models.json solo en el
        // arranque del proceso: el cambio exige REINICIO del contenedor
        // (la sesion se reanuda con --session-id; diseño en agents/pi/
        // Dockerfile). Sin restart, el proceso vivo sigue usando el modelo
        // anterior (peticion 404 silenciosa: el usuario no veia respuesta).
        // Sin attach() aqui: el daemon TaapBridgeCommand re-adjunta el IPC
        // en su proximo ciclo (el attach desde el job de cola dejo
        // coprocesos huérfanos - d71bcef).
        app(AgentManager::class)->restart($agent);
    }

    public function drain(Agent $agent): array
    {
        $events = parent::drain($agent);

        // Timeout de aprobacion (config `approval_timeout_seconds`): sin
        // respuesta, la aprobacion que caduco se auto-resuelve como deny
        // (como Codex).
        $timeout = (int) ($agent->config['approval_timeout_seconds'] ?? 0);
        if ($timeout > 0) {
            $session = $this->sessions[$agent->id] ?? null;
            if (is_array($session)) {
                $now = microtime(true);
                foreach ($session['approvals'] ?? [] as $approvalId => $at) {
                    if (($now - (float) $at) < $timeout) {
                        continue;
                    }
                    unset($session['approvals'][$approvalId]);
                    $this->resolveApproval($agent, (string) $approvalId, false, 'timeout');
                }
            }
        }

        return $events;
    }

    /**
     * Dialecto RPC de Pi -> AgentEvent.
     *
     * @param  array<string, mixed>  $event
     * @return list<AgentEvent>
     */
    protected function normalize(array $event, int $agentId): array
    {
        $type = $event['type'] ?? '';
        // Pi no lleva run_id en sus eventos RPC: se correlaciona localmente.
        // agent_start abre una corrida (id nuevo) y agent_settled la cierra;
        // todo lo intermedio hereda el id.
        if ($type === 'agent_start') {
            $runId = Str::uuid();
            $this->sessions[$agentId]['run_id'] = $runId;
        } else {
            $runId = $this->sessions[$agentId]['run_id'] ?? $event['run_id'] ?? null;
        }
        $out = [];

        switch ($type) {
            case 'response':
                if (($event['command'] ?? '') === 'get_state' && ($event['success'] ?? false)) {
                    $out[] = AgentEvent::statusChange('ready');
                } elseif (($event['success'] ?? false) === false) {
                    $out[] = AgentEvent::error((string) ($event['error'] ?? 'comando RPC falló'));
                }
                break;

            case 'agent_start':
                $out[] = AgentEvent::runStart((string) ($runId ?? Str::uuid()));
                $out[] = AgentEvent::statusChange('working');
                break;

            case 'agent_settled':
                $out[] = AgentEvent::runEnd((string) ($runId ?? 'run'), ! ($event['aborted'] ?? false));
                $out[] = AgentEvent::statusChange('idle');
                $this->sessions[$agentId]['run_id'] = null;
                break;

            case 'message_update':
                $inner = $event['assistantMessageEvent'] ?? [];
                $innerType = ($inner['type'] ?? '');
                if ($innerType === 'text_delta') {
                    $out[] = AgentEvent::messageDelta($runId, (string) ($inner['delta'] ?? ''));
                } elseif ($innerType === 'thinking_delta') {
                    // El bloque de razonamiento tiene su propio evento (json.md:
                    // thinking_start/thinking_delta/thinking_end): antes caía en
                    // el elseif genérico y se fundía en message.delta.
                    $out[] = AgentEvent::thinkingDelta($runId, (string) ($inner['delta'] ?? ''));
                } elseif (isset($inner['delta'])) {
                    $out[] = AgentEvent::messageDelta($runId, (string) $inner['delta']);
                }
                break;

            case 'message_end':
                $message = $event['message'] ?? [];
                if (($message['role'] ?? '') === 'assistant') {
                    $content = $this->assistantText($message);
                    if ($content !== '') {
                        // Bloques thinking del mensaje -> `thinking` del final
                        // (antes se descartaban). Mensajes sin texto (p. ej.
                        // solo toolcall) siguen sin emitir final: el razonamiento
                        // de esos pasos ya se vio en vivo por thinking.delta.
                        $out[] = AgentEvent::messageFinal($runId, $content, $this->assistantThinking($message));
                    }
                }
                break;

            case 'tool_execution_start':
                $out[] = AgentEvent::toolStart(
                    $runId,
                    (string) ($event['toolName'] ?? 'tool'),
                    (array) ($event['args'] ?? [])
                );
                break;

            case 'tool_execution_update':
                $partial = $event['partialResult']['content'][0]['text'] ?? null;
                if ($partial !== null) {
                    $out[] = AgentEvent::toolResult($runId, (string) ($event['toolName'] ?? 'tool'), true, (string) $partial);
                }
                break;

            case 'tool_execution_end':
                $text = $event['result']['content'][0]['text'] ?? '';
                $out[] = AgentEvent::toolResult(
                    $runId,
                    (string) ($event['toolName'] ?? 'tool'),
                    ! ($event['isError'] ?? false),
                    (string) $text
                );
                break;

            case 'extension_ui_request':
                // confirm: {title, message}; select: {title: comando, options}
                $method = (string) ($event['method'] ?? '');
                // Registro de la aprobacion pendiente (timeout por agente,
                // como Codex): el drain auto-resuelve las expiradas.
                if (! isset($this->sessions[$agentId]['approvals']) || ! is_array($this->sessions[$agentId]['approvals'])) {
                    $this->sessions[$agentId]['approvals'] = [];
                }
                $approvalId = (string) ($event['id'] ?? Str::uuid());
                $this->sessions[$agentId]['approvals'][$approvalId] = microtime(true);
                $title = (string) ($event['title'] ?? '');
                $body = trim((string) ($event['message'] ?? $event['prompt'] ?? ''));
                $label = $title !== '' && $body !== '' ? $title.': '.$body
                    : ($title !== '' ? $title : ($body !== '' ? $body : 'Se requiere una decision'));

                $options = (array) ($event['options'] ?? []);
                $command = null;
                if ($method === 'select' && $title !== '') {
                    // La extension (taap-approval.ts) usa el titulo como el comando
                    // exacto: es el prompt que sigue el dialog y lo persiste el
                    // orquestador para grants de «siempre» (BD).
                    $command = $title;
                    $options = array_map(
                        fn ($opt) => is_array($opt)
                            ? ['value' => (string) ($opt['value'] ?? ''), 'label' => (string) ($opt['label'] ?? $opt['value'] ?? '')]
                            : ['value' => (string) $opt, 'label' => match ($opt) {
                                'once' => 'Permitir',
                                'always' => 'Permitir siempre',
                                'deny' => 'Denegar',
                                default => (string) $opt,
                            }],
                        $options
                    );
                }

                $out[] = AgentEvent::approvalRequest(
                    $runId,
                    (string) ($event['id'] ?? Str::uuid()),
                    $label,
                    $options,
                    $command
                );
                break;

            default:
                // compaction, turn_*, session, etc.: se registran crudos
                if (in_array($type, ['compaction_start', 'compaction_end', 'auto_retry_start', 'auto_retry_end', 'extension_error'], true)) {
                    $out[] = AgentEvent::error("{$type}");
                }
        }

        return $out;
    }

    /** @param array<string, mixed> $message */
    protected function assistantText(array $message): string
    {
        $content = $message['content'] ?? '';
        if (is_string($content)) {
            return $content;
        }

        $parts = [];
        foreach ((array) $content as $block) {
            if (is_array($block) && isset($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return implode('', $parts);
    }

    /**
     * Bloques de razonamiento del mensaje final (ThinkingContent de
     * message-types.md: {type:"thinking", thinking, thinkingSignature?}).
     *
     * @param array<string, mixed> $message
     */
    protected function assistantThinking(array $message): string
    {
        $content = $message['content'] ?? '';
        if (! is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'thinking' && isset($block['thinking'])) {
                $parts[] = (string) $block['thinking'];
            }
        }

        return implode('', $parts);
    }
}
