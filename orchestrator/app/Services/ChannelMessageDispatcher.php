<?php

namespace App\Services;

use App\Agents\ChatService;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Jobs\BridgeSendMessage;
use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\ChatMessage;
use Illuminate\Support\Facades\Log;

/**
 * Entrega FIFO de mensajes del canal entre agentes (agent-memory-and-communication
 * D5). A los mensajes pendientes de un destinatario, se entrega EN ORDEN (el
 * primero en entrar) cuando el destinatario está en reposo (idle).
 *
 * El delivery persiste el mensaje de canal en el chat del destinatario como
 * mensaje de autoría de agente (`author='agent'`, `meta.kind='channel'`,
 * `meta.sender_agent_id`) y lo entrega al runtime por la misma vía que un
 * mensaje del usuario (bridge queue o coproceso Hermes). El wrapper de memoria
 * vive solo en el delivery (MemoryContextBuilder); el mensaje persistido es
 * original.
 */
class ChannelMessageDispatcher
{
    public function __construct(protected ChatService $chat) {}

    /**
     * Entrega el mensaje pendiente más antiguo del destinatario, si el
     * destinatario está listo (idle). No-op si no hay nada pendiente o si no
     * está en reposo (el que llama se encarga de reintentar cuando cambie el
     * estado, p. ej. el EventSink al pasar a idle).
     */
    public function dispatchNext(Agent $agent): void
    {
        $agent = $agent->refresh();

        if ($agent->status !== AgentStatus::Idle) {
            return;
        }

        $row = AgentChannelMessage::where('recipient_agent_id', $agent->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->first();

        if (! $row) {
            return;
        }

        $message = ChatMessage::create([
            'agent_id' => $agent->id,
            'author' => 'agent',
            'user_id' => null,
            'content' => $row->body,
            'meta' => ['kind' => 'channel', 'sender_agent_id' => $row->sender_agent_id],
        ]);

        try {
            if ($agent->runtime === AgentRuntime::Hermes) {
                $this->chat->spawnHermesTurn($agent, $message);
            } else {
                BridgeSendMessage::dispatch($agent->id, $row->body, null)->onQueue('taap-bridge');
            }

            $row->update(['status' => 'processed']);
            $agent->forceFill(['last_active_at' => now()])->save();
        } catch (\Throwable $e) {
            Log::error("ChannelMessageDispatcher: fallo al entregar (agente {$agent->id}): {$e->getMessage()}");
            $row->update(['status' => 'failed']);
        }
    }
}
