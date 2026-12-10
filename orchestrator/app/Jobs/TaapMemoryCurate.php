<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Services\MemoryCurator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Job del orquestador (agent-memory-and-communication D4): síntesis entre
 * turnos. Corre cada N minutos (config taap.memory.curate_interval_minutes)
 * para los agentes en reposo; un turno activo hace que el agente se salte.
 */
class TaapMemoryCurate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /** null = todos los agentes; un id = solo ese agente. */
    public function __construct(public ?int $agentId = null) {}

    public function handle(MemoryCurator $curator): void
    {
        $agent = $this->agentId !== null ? Agent::find($this->agentId) : null;

        if ($this->agentId !== null && ! $agent) {
            return; // el agente ya no existe
        }

        $curator->run($agent);
    }
}
