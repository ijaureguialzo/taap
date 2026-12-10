<?php

namespace App\Models;

use Database\Factories\AgentChannelMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje persistido del canal entre agentes del mismo usuario
 * (agent-memory-and-communication D1/D5). `status`: pending|processed|failed.
 *
 * @property-read Agent|null $sender
 * @property-read Agent|null $recipient
 */
class AgentChannelMessage extends Model
{
    /** @use HasFactory<AgentChannelMessageFactory> */
    use HasFactory;

    protected $table = 'agent_channel_messages';

    protected $fillable = ['sender_agent_id', 'recipient_agent_id', 'body', 'status'];

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'sender_agent_id');
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'recipient_agent_id');
    }
}
