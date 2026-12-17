<?php

namespace App\Models;

use App\Agents\AgentManager;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Agent extends Model
{
    /**
     * Relaciones nullable en runtime (no todo agente tiene token/modelo):
     * el tag @property-read anula la inferencia de la relacion y la marca
     * como nullable, como lo es de verdad.
     *
     * @property-read AgentToken|null $token
     * @property-read \App\Models\Model|null $model
     * @property-read AgentRuntime $runtime
     * @property-read AgentStatus $status
     */
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'owner_id', 'name', 'slug', 'description', 'runtime', 'status', 'container_name',
        'container_id', 'ip', 'image', 'internet_enabled', 'auto_restart', 'model_id',
        'system_prompt', 'working_dir', 'config', 'allowed_sites', 'last_active_at', 'started_at',
        'cpu', 'memory',
    ];

    protected function casts(): array
    {
        return [
            'runtime' => AgentRuntime::class,
            'status' => AgentStatus::class,
            'internet_enabled' => 'boolean',
            'auto_restart' => 'boolean',
            'config' => 'array',
            'allowed_sites' => 'array',
            'cpu' => 'float',
            'memory' => 'string',
            'last_active_at' => 'datetime',
            'started_at' => 'datetime',
        ];
    }

    /* ---------- relaciones ---------- */

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<\App\Models\Model, $this>
     */
    public function model(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Model::class);
    }

    /**
     * @return HasOne<AgentToken, $this>
     */
    public function token(): HasOne
    {
        return $this->hasOne(AgentToken::class);
    }

    /**
     * @return BelongsToMany<McpServer, $this>
     */
    public function mcpServers(): BelongsToMany
    {
        return $this->belongsToMany(McpServer::class, 'agent_mcp_servers');
    }

    /**
     * @return HasMany<ChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * Carpetas del FS compartido conectadas (shared-filesystem, design D4).
     *
     * @return HasMany<AgentFsMount, $this>
     */
    public function fsMounts(): HasMany
    {
        return $this->hasMany(AgentFsMount::class)->orderBy('id');
    }

    /**
     * @return HasMany<AgentMemory, $this>
     */
    public function memories(): HasMany
    {
        return $this->hasMany(AgentMemory::class);
    }

    /**
     * Bases de conocimiento conectadas al agente (knowledge-bases D6).
     *
     * @return HasMany<AgentKnowledgeBase, $this>
     */
    public function knowledgeBaseConnections(): HasMany
    {
        return $this->hasMany(AgentKnowledgeBase::class, 'agent_id');
    }

    /**
     * KBs conectadas (vía agent_knowledge_bases).
     *
     * @return BelongsToMany<KnowledgeBase, $this>
     */
    public function knowledgeBases(): BelongsToMany
    {
        return $this->belongsToMany(KnowledgeBase::class, 'agent_knowledge_bases', 'agent_id', 'knowledge_base_id');
    }

    /**
     * Grants «permitir siempre» (comando exacto) del agente.
     *
     * @return HasMany<AgentApprovalGrant, $this>
     */
    public function grants(): HasMany
    {
        return $this->hasMany(AgentApprovalGrant::class);
    }

    /**
     * Síntesis entre turnos vigente (agent-memory-and-communication D4).
     *
     * @return HasOne<AgentMemorySynthesis, $this>
     */
    public function synthesis(): HasOne
    {
        return $this->hasOne(AgentMemorySynthesis::class);
    }

    /**
     * @return HasMany<AgentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AgentEvent::class);
    }

    /* ---------- helpers de dominio ---------- */

    /**
     * Slug estable al crear (idempotente): libre en nombre (display), unico en slug.
     */
    protected static function booted(): void
    {
        static::creating(function (Agent $agent) {
            if (blank($agent->slug)) {
                $taken = array_values(static::whereKeyNot($agent->id)->whereNotNull('slug')->pluck('slug')->all());
                $agent->slug = static::resolveSlug((string) $agent->name, $taken);
            }
        });
    }

    /**
     * Slug base derivado del nombre transliterado; si el nombre no produce
     * alfanuméricos, el nombre literal se usa como fallback.
     */
    public static function slugifyName(string $name): string
    {
        $slug = trim(Str::slug($name), '-');

        return $slug !== '' ? $slug : 'agent';
    }

    /**
     * Slug desambiguado contra los slugs existentes: `pi`, `pi-2`, `pi-3`...
     *
     * @param  list<string>  $taken
     */
    public static function resolveSlug(string $name, array $taken): string
    {
        $base = static::slugifyName($name);
        $candidate = $base;
        $suffix = 1;

        while (in_array($candidate, $taken, true)) {
            $candidate = $base.'-'.(++$suffix);
        }

        return $candidate;
    }

    /**
     * Sitios permitidos normalizados (null -> []). Los valores vienen ya
     * normalizados (minúsculas, deduplicados y ordenados) desde el guardado.
     *
     * @return list<string>
     */
    public function allowedSites(): array
    {
        $sites = $this->allowed_sites;

        return is_array($sites) ? array_values($sites) : [];
    }

    public function isRunning(): bool
    {
        return $this->status->isRunning();
    }

    /**
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('owner_id', $userId);
    }

    /** El admin ve todos; el usuario, los suyos. */
    /**
     * @param  Builder<Agent>  $query
     * @return Builder<Agent>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin()
            ? $query
            : $query->ownedBy($user->id);
    }

    /** Token plano del agente (generado una vez; nunca se vuelve a mostrar completo). */
    public function plainToken(): ?string
    {
        static $cache = [];
        if (! $this->token) {
            return null;
        }

        return $cache[$this->token->id] ?? $this->token->token;
    }

    /** Nombre de contenedor derivado (estable). */
    public function containerNameAttribute(?string $value): ?string
    {
        return $value;
    }

    public function defaultContainerName(): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $this->name));
        $slug = trim(substr($slug, 0, 40), '-');

        return config('taap.agents.container_prefix').$this->id.'-'.$slug;
    }

    /** Ruta del Model Proxy que este agente debe usar. */
    public function modelProxyUrl(): string
    {
        return '/api/proxy/agents/'.$this->id;
    }

    /** Puerto base de la puerta MCP expuesta por el orquestador. */
    public function mcpBridgeUrl(): string
    {
        return '/api/mcp/agents/'.$this->id.'/bridge';
    }

    public function manager(): AgentManager
    {
        return app(AgentManager::class);
    }
}
