<?php

namespace App\Models;

use App\Enums\AgentRuntime;
use Database\Factories\ModelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * @property-read ModelProvider|null $provider
 */
class Model extends EloquentModel
{
    /** @use HasFactory<ModelFactory> */
    use HasFactory;

    protected $table = 'models';

    protected $fillable = [
        'provider_id', 'model_id', 'name', 'context_window', 'max_tokens', 'capabilities', 'is_default', 'embedding_dim',
    ];

    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ModelProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ModelProvider::class, 'provider_id');
    }

    /**
     * Capacidades como array de strings (la BD puede tener jsonb irregular:
     * se conservan solo los strings, como hace la web al precargar).
     *
     * @return list<string>
     */
    public function capabilityList(): array
    {
        $caps = [];
        foreach ($this->capabilities ?? [] as $cap) {
            if (is_string($cap)) {
                $caps[] = $cap;
            }
        }

        return $caps;
    }

    /**
     * Modelo de embeddings (capability `embedding`, knowledge-bases D11):
     * solo proveedores openai-compatible, excluido de la selección de agentes.
     */
    public function isEmbedding(): bool
    {
        return in_array('embedding', $this->capabilityList(), true);
    }

    /**
     * Dimensión declarada del embedding del modelo (para el ajuste global y
     * el dimensionado de la columna vector de chunks). Null si no es un
     * modelo de embeddings.
     */
    public function embeddingDimension(): ?int
    {
        if (! $this->isEmbedding()) {
            return null;
        }

        return filled($this->embedding_dim) ? (int) $this->embedding_dim : null;
    }

    /**
     * @return HasMany<Agent, $this>
     */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    /**
     * Modelos seleccionables como modelo de agente (spec model-management):
     * solo los que NO tienen capability `embedding` (los embedding son de la
     * plataforma, no de un agente; son solo para el ajuste global).
     *
     * @param  Collection<int, Model>  $models
     * @return Collection<int, Model>
     */
    public static function pickableForAgent(Collection $models): Collection
    {
        return $models->filter(fn (Model $m) => ! $m->isEmbedding())->values();
    }

    public function fullId(): string
    {
        return $this->provider->name.'/'.$this->model_id;
    }

    /**
     * Si el formato del proveedor de este modelo lo consume el runtime
     * (delegate a AgentRuntime::compatibleProviderTypes, la unica fuente de
     * verdad). Un modelo cuyo proveedor ha sido borrado es incompatible
     * (no se puede comprobar el formato).
     */
    public function isCompatibleWith(AgentRuntime $runtime): bool
    {
        return in_array($this->provider?->type, $runtime->compatibleProviderTypes(), true);
    }
}
