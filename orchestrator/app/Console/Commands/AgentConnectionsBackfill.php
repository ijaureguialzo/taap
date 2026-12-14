<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\AgentConnection;
use Illuminate\Console\Command;

/**
 * agent_connections (agent-graph, design D4): crea una conexión por cada
 * par de agentes que comparten propietario (backfill del canal al
 * desplegar). Idempotente: los pares ya conectados no se duplican.
 *
 * Normalización: agent_id < peer_agent_id siempre.
 */
class AgentConnectionsBackfill extends Command
{
    protected $signature = 'agent-connections:backfill {--dry-run : Solo contar, no escribir}';

    protected $description = 'Crea una conexión por cada par de agentes del mismo propietario (agent_connections)';

    public function handle(): int
    {
        $created = 0;
        $existing = 0;
        $checked = 0;

        foreach (Agent::query()->orderBy('id')->get()->groupBy('owner_id') as $ownerId => $agents) {
            if ($agents->count() < 2) {
                continue;
            }

            $ids = $agents->pluck('id')->all();

            foreach ($ids as $pos => $a) {
                foreach (array_slice($ids, $pos + 1) as $b) {
                    $checked++;
                    [$agentId, $peerId] = $a < $b ? [$a, $b] : [$b, $a];

                    if (AgentConnection::where('agent_id', $agentId)->where('peer_agent_id', $peerId)->exists()) {
                        $existing++;

                        continue;
                    }

                    $created++;
                    if (! $this->option('dry-run')) {
                        AgentConnection::create([
                            'agent_id' => $agentId,
                            'peer_agent_id' => $peerId,
                            'created_at' => now(),
                        ]);
                    }
                }
            }
        }

        $this->info("agent-connections: {$checked} pares evaluados, {$created} creados, {$existing} ya existentes.");

        return self::SUCCESS;
    }
}
