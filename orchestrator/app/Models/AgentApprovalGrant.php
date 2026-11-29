<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Grant de «permitir siempre» para un comando exacto de un agente (design
 * de agent-approval-grants): persistido por agente, nunca global ni por
 * usuario. El comando se guarda normalizado (trim + espacios colapsados).
 */
class AgentApprovalGrant extends Model
{
    protected $fillable = [
        'agent_id',
        'command',
        'created_by',
    ];

    /* ---------- relacion */

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
