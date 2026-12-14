<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\AgentConnectionMissingException;
use App\Services\ChannelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Envío entre agentes del canal por usuario (agent-memory-and-communication
 * D5). Entrega asíncrona: el job encola la entrega; la respuesta fluye como
 * siempre. El envío se autoriza por propietario (o admin).
 */
class ChannelController extends Controller
{
    public function store(Request $request, Agent $agent): JsonResponse
    {
        // El destinatario debe ser visible al actor (404 si no).
        $recipient = $agent;
        $this->authorizeRecipient($request, $recipient);

        $data = $request->validate([
            'sender_agent_id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:32000'],
        ]);

        $sender = Agent::find((int) $data['sender_agent_id']);
        if (! $sender) {
            return response()->json(['error' => 'Agente emisor no encontrado'], 404);
        }

        // El emisor debe ser visible al actor (404 si no): un agente ajeno no
        // se divulga por el canal ni se entrega.
        $this->authorizeSender($request, $sender);

        // Canal por usuario: emisor y destinatario deben compartir dueño
        // (spec agent-communication: rechaza con 403/404 y no entrega).
        if ($sender->owner_id !== $recipient->owner_id) {
            return response()->json(['error' => 'No puedes enviar un mensaje a un agente que pertenece a otro usuario.'], 403);
        }

        try {
            app(ChannelService::class)->send($sender, $recipient, (string) $data['body']);
        } catch (AgentConnectionMissingException $e) {
            // Canal sin conexión explícita (agent-graph, design D7): 403.
            return response()->json(['error' => $e->getMessage()], 403);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }

        return response()->json([
            'ok' => true,
            'sender_agent_id' => $sender->id,
            'recipient_agent_id' => $recipient->id,
        ], 202);
    }

    /** 404 si el destinatario no es visible al actor (mismo criterio que ChatController). */
    protected function authorizeRecipient(Request $request, Agent $agent): void
    {
        $user = $request->user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404);
        }
    }

    /** 404 si el emisor no es visible al actor. */
    protected function authorizeSender(Request $request, Agent $agent): void
    {
        $user = $request->user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404);
        }
    }
}
