<?php

namespace App\Models;

use Database\Factories\KnowledgeBaseFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Archivo original de una KB (knowledge-bases D2/D3): path relativo al
 * directorio de la KB + status pending|converting|ready|failed.
 *
 * @property-read KnowledgeBase|null $knowledgeBase
 */
class KnowledgeBaseFile extends Model
{
    /** @use HasFactory<KnowledgeBaseFileFactory> */
    use HasFactory;

    protected $table = 'knowledge_base_files';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONVERTING = 'converting';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'knowledge_base_id', 'original_name', 'mime', 'path', 'size_bytes',
        'sha256', 'status', 'error_message',
    ];

    /**
     * @return BelongsTo<KnowledgeBase, $this>
     */
    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class, 'knowledge_base_id');
    }

    /**
     * @return HasMany<KnowledgeBaseChunk, $this>
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeBaseChunk::class, 'knowledge_base_file_id');
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
