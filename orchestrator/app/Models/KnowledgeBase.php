<?php

namespace App\Models;

use Database\Factories\KnowledgeBaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Base de conocimiento (knowledge-bases D1/D7): el cuaderno de referencia
 * por usuario. `share_level` null = solo owner/admin; read|read_write =
 * alcance "todos los usuarios" (salvo el owner, que es siempre full).
 *
 * @property-read User|null $owner
 */
class KnowledgeBase extends Model
{
    /** @use HasFactory<KnowledgeBaseFactory> */
    use HasFactory;

    protected $table = 'knowledge_bases';

    protected $fillable = [
        'name', 'slug', 'description', 'owner_id', 'share_level',
    ];

    protected function casts(): array
    {
        return [
            'share_level' => 'string',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<KnowledgeBaseShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(KnowledgeBaseShare::class);
    }

    /**
     * @return HasMany<KnowledgeBaseFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(KnowledgeBaseFile::class);
    }

    /**
     * @return HasMany<AgentKnowledgeBase, $this>
     */
    public function agentConnections(): HasMany
    {
        return $this->hasMany(AgentKnowledgeBase::class);
    }

    /**
     * @return BelongsToMany<Agent, $this> (a través de agent_knowledge_bases).
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_knowledge_bases', 'knowledge_base_id', 'agent_id');
    }

    /**
     * Acceso del usuario al KB (spec compartición D7): owner siempre
     * full; admin full; shares de nivel read|read_write; scope "all" si
     * share_level >= read. Devuelve el nivel efectivo o null si no hay.
     */
    public function effectiveLevelFor(User $user): ?string
    {
        if ($this->owner_id === $user->id || $user->isAdmin()) {
            return 'read_write';
        }

        $share = $this->shares()->where('user_id', $user->id)->first();
        if ($share) {
            return $share->level;
        }

        if (filled($this->share_level)) {
            return $this->share_level;
        }

        return null;
    }

    /* Slug estable al crear (idempotente): libre en nombre (display),
       único en slug. */
    protected static function booted(): void
    {
        static::creating(function (KnowledgeBase $kb) {
            if (blank($kb->slug)) {
                $taken = array_values(static::whereKeyNot($kb->id)->whereNotNull('slug')->pluck('slug')->all());
                $kb->slug = static::resolveSlug((string) $kb->name, $taken);
            }
        });
    }

    public static function slugifyName(string $name): string
    {
        $slug = trim(Str::slug($name), '-');

        return $slug !== '' ? $slug : 'kb';
    }

    /**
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
     * El nivel es `read_write` (o full) para ese usuario.
     */
    public function canWriteFor(User $user): bool
    {
        $level = $this->effectiveLevelFor($user);

        return $level === 'read_write';
    }

    public function canReadFor(User $user): bool
    {
        return $this->effectiveLevelFor($user) !== null;
    }
}
