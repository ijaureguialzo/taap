<?php

namespace App\Jobs;

use App\Agents\AgentManager;
use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Services\ChannelMessageDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job del canal entre agentes (agent-memory-and-communication D5):
 *
 * - Persiste el mensaje de canal (pending) con autor y destinatario.
 * - Si el destinatario no está vivo, lo arranca (AgentManager::start); la
 *   entrega se desencadena cuando pase a reposo (el EventSink lo hace en
 *   cuanto el estado es idle).
 * - Si el destinatario está en reposo, entrega inmediatamente.
 * - «Síncrono» = el trabajo arranca de inmediato; la respuesta sigue fluyendo
 *   como siempre (el envío no espera al modelo).
 */
class AgentChannelSend implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 7200;

    public function __construct(
        public int $senderAgentId,
        public int $recipientAgentId,
        public string $body,
    ) {}

    public function handle(AgentManager $manager, ChannelMessageDispatcher $dispatcher): void
    {
        $recipient = Agent::find($this->recipientAgentId);
        $sender = Agent::find($this->senderAgentId);

        if (! $recipient || ! $sender) {
            Log::warning("AgentChannelSend: agente desconocido (sender {$this->senderAgentId}, recipient {$this->recipientAgentId})");

            return;
        }

        $channelMessage = AgentChannelMessage::create([
            'sender_agent_id' => $sender->id,
            'recipient_agent_id' => $recipient->id,
            'body' => $this->body,
            'status' => 'pending',
        ]);

        // Si el destinatario está detenido/offline, arrancar el contenedor:
        // la entrega ocurre cuando el estado pase a idle (EventSink hook).
        if (! $recipient->status->isRunning()) {
            try {
                $manager->start($recipient);
            } catch (\Throwable $e) {
                Log::error("AgentChannelSend: no se pudo arrancar al destinatario {$recipient->id}: {$e->getMessage()}");
                $channelMessage->update(['status' => 'failed']);

                return;
            }
        }

        // Entrega inmediata si el destinatario está en reposo; si está ocupado
        // o arranca, la entrega queda pendiente hasta que el estado pase a idle.
        $dispatcher->dispatchNext($recipient->refresh());
    }
}
