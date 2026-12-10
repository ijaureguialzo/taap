<?php

namespace App\Models;

use Database\Factories\AgentMemorySynthesisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Síntesis persistida entre turnos para un agente (D1/D4). Una fila por
 * agente (la vigente); la anterior se reemplaza. `event_range` describe la
 * ventana de eventos agregados; `hash` detecta contenido idéntico.
 *
 * @property-read Agent|null $agent
 */
class AgentMemorySynthesis extends Model
{
    /** @use HasFactory<AgentMemorySynthesisFactory> */
    use HasFactory;

    protected $table = 'agent_memory_synthesis';

    public $timestamps = false;

    protected $fillable = ['agent_id', 'body', 'event_range', 'generated_at', 'hash'];

    protected function casts(): array
    {
        return ['generated_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }
}
