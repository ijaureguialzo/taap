<?php

namespace App\Models;

use Database\Factories\AgentKnowledgeBaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conexión agente <-> KB (knowledge-bases D6): checkboxes en ajustes del
 * agente (patrón MCP).
 */
class AgentKnowledgeBase extends Model
{
    /** @use HasFactory<AgentKnowledgeBaseFactory> */
    use HasFactory;

    protected $table = 'agent_knowledge_bases';

    protected $fillable = ['agent_id', 'knowledge_base_id'];

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    /**
     * @return BelongsTo<KnowledgeBase, $this>
     */
    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class, 'knowledge_base_id');
    }
}
