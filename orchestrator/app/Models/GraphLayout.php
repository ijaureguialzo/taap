<?php

namespace App\Models;

use Database\Factories\GraphLayoutFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Layout del grafo del usuario (agent-graph design D6): una fila por
 * usuario, `payload` JSON indexado por id de nodo — `{"agent:1": {"x": 1, "y": 2}}`.
 */
class GraphLayout extends Model
{
    /** @use HasFactory<GraphLayoutFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'graph_layouts';

    protected $fillable = [
        'user_id',
        'payload',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
