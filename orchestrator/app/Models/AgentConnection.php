<?php

namespace App\Models;

use App\Models\Agent;
use Database\Factories\AgentConnectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conexión simétrica entre dos agentes del mismo propietario
 * (agent-graph design D4): una fila por par, normalizado
 * (`agent_id < peer_agent_id`). La arista agent↔agent del grafo y la
 * comprobación del canal la leen de aquí; es la fuente de verdad de la
 * comunicación entre agentes.
 *
 * @property int $agent_id
 * @property int $peer_agent_id
 * @property-read Agent $agent
 * @property-read Agent $peerAgent
 */
class AgentConnection extends Model
{
    /** @use HasFactory<AgentConnectionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'agent_connections';

    protected $fillable = [
        'agent_id',
        'peer_agent_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /**
     * Normalización del par (agent_id < peer_agent_id): se fuerza en
     * `saving` para que cualquier camino de escritura (factory, command,
     * Livewire) produzca filas normalizadas.
     */
    protected static function booted(): void
    {
        static::saving(function (AgentConnection $connection) {
            $connection->normalize();
        });
    }

    public function normalize(): void
    {
        [$agentId, $peerId] = self::normalizedPair((int) $this->agent_id, (int) $this->peer_agent_id);
        $this->agent_id = $agentId;
        $this->peer_agent_id = $peerId;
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
    public function peerAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'peer_agent_id');
    }

    /**
     * Pares normalizados (agent_id < peer_agent_id).
     *
     * @return array{0: int, 1: int}
     */
    public static function normalizedPair(int $a, int $b): array
    {
        return $a < $b ? [$a, $b] : [$b, $a];
    }

    /**
     * ¿Existe la conexión entre estos dos agentes?
     */
    public static function existsFor(int $a, int $b): bool
    {
        [$agentId, $peerId] = self::normalizedPair($a, $b);

        return self::query()
            ->where('agent_id', $agentId)
            ->where('peer_agent_id', $peerId)
            ->exists();
    }

    /**
     * Crear (idempotente) la conexión de un par ya normalizado.
     */
    public static function createFor(int $agentA, int $agentB): self
    {
        [$agentId, $peerId] = self::normalizedPair($agentA, $agentB);

        return self::firstOrCreate(
            ['agent_id' => $agentId, 'peer_agent_id' => $peerId],
            ['agent_id' => $agentId, 'peer_agent_id' => $peerId, 'created_at' => now()],
        );
    }

    /**
     * @param  Builder<AgentConnection>  $query
     * @return Builder<AgentConnection>
     */
    public function scopeForAgent(Builder $query, Agent|int $agent): Builder
    {
        $id = $agent instanceof Agent ? $agent->id : $agent;

        return $query->where(function (Builder $q) use ($id) {
            $q->where('agent_id', $id)->orWhere('peer_agent_id', $id);
        });
    }
}
