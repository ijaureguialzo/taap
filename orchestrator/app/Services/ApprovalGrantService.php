<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;

/**
 * Grants de «permitir siempre» (comando exacto normalizado) de los agentes.
 *
 * La BD (`agent_approval_grants`) es la fuente de verdad; el fichero
 * `/data/approvals.json` del volumen del agente es DERIVADO — se regenera
 * atómicamente (tmp + rename) tras cada operación. El sidecar lo lee en
 * cada `canUseTool` (fail-closed).
 *
 * El audit (`agent.approval.granted` / `agent.approval.revoked`) vive aquí
 * para que no se duplique entre la web, la API y el orquestador.
 */
class ApprovalGrantService
{
    /** Base del orquestador (`taap.agents.data_base`); el volumen del agente vive en <base>/<id>/data. */
    protected ?string $base = null;

    public function __construct(?string $base = null)
    {
        $this->base = $base;
    }

    /**
     * Persiste (o refresca) un grant exacto para el agente. Idempotente: si
     * el grant ya existe (mismo agent_id + grant_key) se actualiza la
     * descripción legible y se mantiene el created_by original; si no, se
     * crea con el actor. Regenera el fichero y audita `agent.approval.granted`.
     */
    public function persist(Agent $agent, string $grantKey, string $display, User $actor): AgentApprovalGrant
    {
        $grant = AgentApprovalGrant::firstOrNew([
            'agent_id' => $agent->id,
            'grant_key' => $grantKey,
        ]);

        $exists = $grant->exists;
        $grant->display = $display;
        if (! $exists) {
            $grant->created_by = $actor->id;
        }
        $grant->save();

        $this->regenerate($agent);

        app(AuditLogger::class)->log(
            $actor,
            'agent.approval.granted',
            'agent',
            (string) $agent->id,
            ['display' => $display, 'grant_key' => $grantKey],
        );

        return $grant;
    }

    /**
     * Revoca un grant por su clave exacta. Devuelve true si existía (y la
     * revocación auditada); false si no estaba — en cuyo caso no se toca
     * el fichero ni se audita.
     */
    public function revoke(Agent $agent, string $grantKey, User $actor): bool
    {
        $grant = AgentApprovalGrant::where('agent_id', $agent->id)
            ->where('grant_key', $grantKey)
            ->first();

        if (! $grant) {
            return false;
        }

        $display = $grant->display;
        $grant->delete();

        $this->regenerate($agent);

        app(AuditLogger::class)->log(
            $actor,
            'agent.approval.revoked',
            'agent',
            (string) $agent->id,
            ['display' => $display, 'grant_key' => $grantKey],
        );

        return true;
    }

    /**
     * Lista los grants del agente (orden estable por created_at).
     *
     * @return Collection<int, AgentApprovalGrant>
     */
    public function grantsFor(Agent $agent)
    {
        return AgentApprovalGrant::where('agent_id', $agent->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /** Ruta del fichero derivado en el volumen del agente (host). */
    public function filePath(Agent $agent): string
    {
        return $this->basePath($agent).'/approvals.json';
    }

    /**
     * Regenera el fichero derivado con los grants actuales del agente
     * (escritura atómica: tmp + rename). Sin grants: fichero válido vacío.
     */
    public function regenerate(Agent $agent): void
    {
        $path = $this->filePath($agent);
        File::ensureDirectoryExists(dirname($path));

        $grants = $this->grantsFor($agent)->map(fn (AgentApprovalGrant $g) => [
            'grant_key' => $g->grant_key,
            'display' => $g->display,
        ])->values()->all();

        $payload = [
            'version' => 1,
            'agent_id' => $agent->id,
            'grants' => $grants,
        ];

        $tmp = $path.'.tmp';
        File::put($tmp, json_encode($payload, JSON_UNESCAPED_SLASHES)."\n");
        rename($tmp, $path);
    }

    protected function basePath(Agent $agent): string
    {
        $base = $this->base ?? (string) config('taap.agents.data_base', '/var/lib/taap/agents');

        return rtrim($base, '/').'/'.$agent->id.'/data';
    }
}
