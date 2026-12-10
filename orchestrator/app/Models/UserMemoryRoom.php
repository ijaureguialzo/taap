<?php

namespace App\Models;

use Database\Factories\UserMemoryRoomFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sala de lectura compartida por usuario (agent-memory-and-communication
 * D1/D6). Una fila por recuerdo copiado: `entry_agent_id` es el agente cuya
 * memoria se copió; `entry_body` el contenido tal cual. Solo lectura para
 * los demás agentes del usuario.
 *
 * @property-read Agent|null $entryAgent
 * @property-read User|null $user
 */
class UserMemoryRoom extends Model
{
    /** @use HasFactory<UserMemoryRoomFactory> */
    use HasFactory;

    protected $table = 'user_memory_rooms';

    protected $fillable = ['user_id', 'entry_agent_id', 'entry_body'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function entryAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'entry_agent_id');
    }
}
