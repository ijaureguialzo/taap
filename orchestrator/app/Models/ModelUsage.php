<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fila de telemetría de una petición al Model Proxy (model-usage-tracking).
 * Solo lectura desde la app: escritura best-effort una vez por respuesta.
 *
 * @property int $requests
 * @property int $tokens_in
 * @property int $tokens_out
 * @property int $errors
 * @property float|null $latency_avg
 */
class ModelUsage extends Model
{
    public $timestamps = false;

    protected $table = 'model_usage';

    protected $fillable = [
        'id',
        'agent_id',
        'provider_id',
        'model_id',
        'tokens_input',
        'tokens_output',
        'status',
        'latency_ms',
        'stream',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'stream' => 'boolean',
    ];

    /**
     * @return BelongsTo<Agent, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    /**
     * @return BelongsTo<ModelProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ModelProvider::class, 'provider_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function model(): BelongsTo
    {
        return $this->belongsTo(Model::class, 'model_id');
    }
}
