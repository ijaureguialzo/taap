<?php

namespace App\Jobs;

use App\Services\KnowledgePipeline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Job de re-embedding (knowledge-bases D5): re-lee el Markdown derivado de
 * cada archivo, vuelve a chunkear y re-embebe con el modelo actual tras un
 * cambio de embedding (también dimensiona la columna vector y crea el
 * índice HNSW — opción 3 de D4).
 */
class KnowledgeReembed implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct() {}

    public function handle(): void
    {
        $root = (string) config('taap.knowledge.kb_base', '/data/kb');

        app(KnowledgePipeline::class)->reembedAll($root);
    }
}
