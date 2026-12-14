<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Grant de «permitir siempre» (comando exacto normalizado) de un agente.
 * La BD es la fuente de verdad; /data/approvals.json se deriva de aquí.
 */
class AgentApprovalGrant extends Model
{
    protected $fillable = [
        'agent_id',
        'grant_key',
        'display',
        'created_by',
    ];

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
