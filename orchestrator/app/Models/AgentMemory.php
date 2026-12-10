<?php

namespace App\Models;

use Database\Factories\AgentMemoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Recuerdo de texto persistido por un agente (agent-memory-and-communication
 * D1). `created_by` es user|agent: el humano desde la sección Memoria o el
 * propio agente vía MCP. `author_agent_id` registra el agente que lo
 * escribió (null si lo escribió el humano).
 *
 * @property-read Agent|null $authorAgent
 */
class AgentMemory extends Model
{
    /** @use HasFactory<AgentMemoryFactory> */
    use HasFactory;

    protected $table = 'agent_memories';

    protected $fillable = ['agent_id', 'author_agent_id', 'created_by', 'body'];

    protected function casts(): array
    {
        return ['created_by' => 'string'];
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function authorAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'author_agent_id');
    }
}
