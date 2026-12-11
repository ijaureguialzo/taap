<?php

namespace App\Models;

use Database\Factories\KnowledgeBaseShareFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Share de una KB (knowledge-bases D7): alcance "usuarios seleccionados"
 * con nivel read|read_write.
 */
class KnowledgeBaseShare extends Model
{
    /** @use HasFactory<KnowledgeBaseShareFactory> */
    use HasFactory;

    protected $table = 'knowledge_base_shares';

    protected $fillable = ['knowledge_base_id', 'user_id', 'level'];

    /**
     * @return BelongsTo<KnowledgeBase, $this>
     */
    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class, 'knowledge_base_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
