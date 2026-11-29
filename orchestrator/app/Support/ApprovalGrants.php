<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Grants de «permitir siempre» de Pi (design D1/D2): normalización,
 * escritura atómica del fichero de grants en el volumen del agente.
 *
 * El fichero es derivado de la BD (fuente de verdad): lo reescribe el
 * orquestador en cada grant/revoke. El extension lee en cada tool_call y
 * trata un fichero ausente/corrupto como «sin grants» (fail-closed).
 */
class ApprovalGrants
{
    public const MAX_COMMAND = 1000;

    /**
     * Normaliza un comando bash: trim + espacios colapsados.
     */
    public static function normalize(string $command): string
    {
        return trim(preg_replace('/\s+/', ' ', $command) ?? '');
    }

    /**
     * Escritura atómica del fichero de grants en el volumen del agente.
     */
    public static function writeFile(Agent $agent): void
    {
        $dir = rtrim((string) config('taap.agents.data_base', '/var/lib/taap/agents'), '/').'/'.$agent->id.'/data';
        $file = $dir.'/approvals.json';

        try {
            File::ensureDirectoryExists($dir);

            $grants = $agent->approvalGrants()
                ->orderBy('command')
                ->get()
                ->map(fn (AgentApprovalGrant $g) => [
                    'command' => $g->command,
                    'at' => $g->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();

            $json = json_encode(['v' => 1, 'grants' => $grants], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
            $tmp = $file.'.tmp.'.getmypid().'.'.time();
            File::put($tmp, $json);
            rename($tmp, $file);
        } catch (\Throwable $e) {
            Log::warning('ApprovalGrants: no se pudo escribir el fichero de grants: '.$e->getMessage());
        }
    }

    /**
     * Añade un grant de «siempre» para el comando (ya normalizado por el
     * caller). Idempotente: si ya existe, no duplica.
     */
    public static function add(Agent $agent, string $command, ?int $userId): AgentApprovalGrant
    {
        $command = self::normalize($command);

        $existing = AgentApprovalGrant::where('agent_id', $agent->id)
            ->where('command', $command)
            ->first();

        if ($existing) {
            return $existing;
        }

        $grant = AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'command' => $command,
            'created_by' => $userId,
        ]);

        self::writeFile($agent);

        return $grant;
    }

    /**
     * Revoca el grant de un comando normalizado (idempotente).
     */
    public static function revoke(Agent $agent, string $command): bool
    {
        $command = self::normalize($command);

        $deleted = AgentApprovalGrant::where('agent_id', $agent->id)
            ->where('command', $command)
            ->delete();

        self::writeFile($agent);

        return $deleted > 0;
    }
}
