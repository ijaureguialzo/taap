<?php

namespace App\Models;

use Database\Factories\KnowledgeBaseChunkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chunk de una KB (knowledge-bases D4): texto + metadata + embedding.
 * `embedding` solo existe en postgres (pgvector); en sqlite no hay columna.
 *
 * @property-read KnowledgeBaseFile|null $knowledgeBaseFile
 */
class KnowledgeBaseChunk extends Model
{
    /** @use HasFactory<KnowledgeBaseChunkFactory> */
    use HasFactory;

    protected $table = 'knowledge_base_chunks';

    protected $fillable = [
        'knowledge_base_file_id', 'ord', 'content', 'original_name', 'mime', 'embedding',
    ];

    protected $casts = [
        'embedding' => 'array',
    ];

    /**
     * @return BelongsTo<KnowledgeBaseFile, $this>
     */
    public function knowledgeBaseFile(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBaseFile::class, 'knowledge_base_file_id');
    }
}
