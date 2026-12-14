<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Services\ApprovalGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Grants «permitir siempre» de un agente (exact-command-approval-grants):
 * lista (GET) y revocación (DELETE), owner/admin. La revocación pasa por el
 * mismo servicio que la web/API: BD, fichero derivado y auditoría.
 */
class AgentApprovalGrantController extends Controller
{
    public function index(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);

        $grants = app(ApprovalGrantService::class)->grantsFor($agent)->map(function (AgentApprovalGrant $g) {
            $g->loadMissing('createdBy');

            return [
                'id' => $g->id,
                'grant_key' => $g->grant_key,
                'display' => $g->display,
                'created_by' => $g->createdBy?->only(['id', 'name']),
                'created_at' => $g->created_at?->toIso8601String(),
            ];
        })->values();

        return response()->json(['grants' => $grants]);
    }

    public function destroy(Request $request, Agent $agent, AgentApprovalGrant $grant): JsonResponse
    {
        $this->authorize($request, $agent);

        if ($grant->agent_id !== $agent->id) {
            abort(404);
        }

        app(ApprovalGrantService::class)->revoke($agent, $grant->grant_key, $request->user());

        return response()->json(['ok' => true]);
    }

    protected function authorize(Request $request, Agent $agent): void
    {
        $user = $request->user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404); // no existe y no es tuyo
        }
    }
}
