<?php

namespace App\Services;

use App\Jobs\AgentChannelSend;
use App\Models\Agent;
use App\Models\AgentConnection;
use RuntimeException;

/**
 * Envío entre agentes (agent-memory-and-communication D5): servicio de envío
 * con validación de propietario. El canal es por usuario: el emisor y el
 * destinatario deben pertenecer al mismo usuario, y el envío es asíncrono
 * (el job encola la entrega; la respuesta fluye como siempre).
 */
class ChannelService
{
    /**
     * Encola la entrega del mensaje de canal.
     *
     * @throws RuntimeException si emisor y destinatario no comparten dueño,
     *                          el emisor es el destinatario, o el mensaje
     *                          está vacío.
     */
    public function send(Agent $sender, Agent $recipient, string $body): void
    {
        if ($sender->owner_id !== $recipient->owner_id) {
            throw new RuntimeException('No puedes enviar un mensaje a un agente que pertenece a otro usuario.');
        }

        if ($sender->id === $recipient->id) {
            throw new RuntimeException('No puedes enviarte a ti mismo.');
        }

        // Canal gated por conexión explícita (agent-graph, design D7): el
        // par debe estar persistido en agent_connections (simétrico).
        if (! AgentConnection::existsFor($sender->id, $recipient->id)) {
            throw new AgentConnectionMissingException('Los agentes no tienen conexión explícita.');
        }

        $body = trim($body);
        if ($body === '') {
            throw new RuntimeException('El mensaje no puede estar vacío.');
        }

        AgentChannelSend::dispatch($sender->id, $recipient->id, $body)->onQueue('taap-bridge');
    }
}
