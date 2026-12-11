<?php

namespace App\Jobs;

use App\Models\KnowledgeBaseFile;
use App\Services\KnowledgePipeline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Job de ingestión de base de conocimiento (knowledge-bases D3/D5):
 * original → convertir → chunk → embed → guardar → ready/failed.
 */
class KnowledgeIngest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $fileId) {}

    public function handle(): void
    {
        $file = KnowledgeBaseFile::with('knowledgeBase')->find($this->fileId);

        if (! $file) {
            return; // el archivo ya no existe
        }

        $root = (string) config('taap.knowledge.kb_base', '/data/kb');

        app(KnowledgePipeline::class)->ingest($file, $root);
    }
}
