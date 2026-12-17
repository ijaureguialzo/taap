<?php

namespace App\Services;

use App\Models\KnowledgeBaseFile;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Support\EmbeddingSchema;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Pipeline de ingestión de un archivo (knowledge-bases D3):
 * original → convertir (MarkItDown o read directo o caption de visión) →
 * chunk → embed → guardar → ready. También mantiene los re-embeddings
 * (D5) desde los ajustes del sistema.
 */
class KnowledgePipeline
{
    public function __construct(
        protected KnowledgeConverter $converter,
        protected EmbeddingClient $embedder,
        protected KnowledgeChunker $chunker,
        protected VisionCaptioner $captioner,
        protected Settings $settings,
        protected EmbeddingSchema $schema,
    ) {}

    /**
     * Convierte el archivo y escribe el Markdown derivado a disco.
     * Devuelve el Markdown.
     */
    public function convert(KnowledgeBaseFile $file, string $kbDir): string
    {
        $path = $kbDir.'/'.$file->path;

        if (! is_file($path)) {
            throw new RuntimeException('archivo no encontrado: '.$file->path);
        }

        $derivedBasename = $this->derivedName($file);
        $derivedPath = $kbDir.'/'.$derivedBasename.'.md';

        // Imagen: caption con el modelo de visión global (D3)
        if ($this->converter->isImage($file->original_name)) {
            $visionId = $this->settings->visionModelId();
            $visionModel = $visionId ? Model::with('provider')->find($visionId) : null;

            if (! $visionModel) {
                throw new RuntimeException('sin modelo de visión configurado');
            }

            $caption = $this->captioner->caption($visionModel->provider, $visionModel, $path);

            $this->writeDerivedMarkdown($derivedPath, $caption);

            return $caption;
        }

        // Texto/Markdown: lectura directa
        if ($this->converter->isTextRead($file->original_name)) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('no se pudo leer el archivo: '.$file->original_name);
            }

            $this->writeDerivedMarkdown($derivedPath, $content);

            return $content;
        }

        // Documental: MarkItDown → escribe el .md derivado
        if ($this->converter->isDocument($file->original_name)) {
            $content = $this->converter->convertToMarkdown($path, $derivedPath);

            if (! is_file($derivedPath)) {
                $this->writeDerivedMarkdown($derivedPath, $content);
            }

            return $content;
        }

        throw new RuntimeException('formato no soportado: '.$file->original_name);
    }

    /**
     * Convierte + chunkea + embebe + guarda el archivo; termina en ready
     * (o failed con mensaje legible).
     */
    public function ingest(KnowledgeBaseFile $file, string $kbRoot): void
    {
        $kbDir = $kbRoot.'/'.$this->kbSlug($file);
        $file->update(['status' => KnowledgeBaseFile::STATUS_CONVERTING, 'error_message' => null]);

        try {
            $content = $this->convert($file, $kbDir);

            $chunks = $this->chunker->chunk($content);

            if ($chunks === []) {
                throw new RuntimeException('el archivo no produjo contenido consultable');
            }

            $embeddingInfo = $this->embeddingInfo();
            if (! $embeddingInfo) {
                throw new RuntimeException('sin modelo de embeddings configurado');
            }

            $this->ensureEmbeddingSchema();

            $vectors = $this->embedder->embedBatch($embeddingInfo['provider'], $embeddingInfo['model'], $chunks);

            $file->chunks()->delete();
            foreach ($chunks as $i => $chunk) {
                $file->chunks()->create($this->chunkData($chunk, $i, $file, $vectors[$i] ?? null));
            }

            $file->update(['status' => KnowledgeBaseFile::STATUS_READY, 'error_message' => null]);
        } catch (\Throwable $e) {
            Log::warning("KnowledgePipeline::ingest archivo #{$file->id}: {$e->getMessage()}");
            $file->update(['status' => KnowledgeBaseFile::STATUS_FAILED, 'error_message' => $e->getMessage()]);
        }
    }

    /**
     * Re-embed de todas las KBs (knowledge-bases D5): re-lee el Markdown
     * derivado de cada archivo (no vuelve a correr MarkItDown ni el modelo
     * de visión), re-chunkea y re-embebe.
     */
    public function reembedAll(string $kbRoot): void
    {
        // Asegura el esquema ANTES de re-leer nada: si no se puede (p. ej.
        // no hay modelo de embeddings), no se toca la KB.
        $this->ensureEmbeddingSchema();

        $files = KnowledgeBaseFile::with('knowledgeBase')->whereIn('status', [
            KnowledgeBaseFile::STATUS_READY,
            KnowledgeBaseFile::STATUS_FAILED,
            KnowledgeBaseFile::STATUS_CONVERTING,
        ])->orderBy('id')->get();

        foreach ($files as $file) {
            $kbDir = $kbRoot.'/'.($file->knowledgeBase !== null ? $file->knowledgeBase->slug : 'unknown');
            $derived = $kbDir.'/'.$this->derivedName($file).'.md';

            if (! is_file($derived)) {
                // Sin Markdown derivado: no se puede re-embeber (la ingesta
                // lo crea; si falló, el archivo queda failed para re-procesar).
                $file->update(['status' => KnowledgeBaseFile::STATUS_FAILED, 'error_message' => 'sin markdown derivado']);

                continue;
            }

            try {
                $file->update(['status' => KnowledgeBaseFile::STATUS_CONVERTING, 'error_message' => null]);
                $content = @file_get_contents($derived);
                if ($content === false || trim($content) === '') {
                    throw new RuntimeException('markdown derivado vacío');
                }

                $chunks = $this->chunker->chunk($content);

                $embeddingInfo = $this->embeddingInfo();
                if (! $embeddingInfo) {
                    throw new RuntimeException('sin modelo de embeddings configurado');
                }

                $vectors = $this->embedder->embedBatch($embeddingInfo['provider'], $embeddingInfo['model'], $chunks);

                $file->chunks()->delete();
                foreach ($chunks as $i => $chunk) {
                    $file->chunks()->create($this->chunkData($chunk, $i, $file, $vectors[$i] ?? null));
                }

                $file->update(['status' => KnowledgeBaseFile::STATUS_READY, 'error_message' => null]);
            } catch (\Throwable $e) {
                Log::warning("KnowledgePipeline::reembedAll archivo #{$file->id}: {$e->getMessage()}");
                $file->update(['status' => KnowledgeBaseFile::STATUS_FAILED, 'error_message' => $e->getMessage()]);
            }
        }
    }

    /**
     * Nombre del Markdown derivado (sin extensión) del archivo.
     */
    public function derivedName(KnowledgeBaseFile $file): string
    {
        return $this->sanitize(pathinfo($file->original_name, PATHINFO_FILENAME));
    }

    protected function sanitize(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? 'archivo';

        return trim($name, '-.') !== '' ? trim($name, '-.') : 'archivo';
    }

    protected function kbSlug(KnowledgeBaseFile $file): string
    {
        return $file->knowledgeBase !== null ? $file->knowledgeBase->slug : 'unknown';
    }

    protected function writeDerivedMarkdown(string $path, string $content): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $content);
    }

    /**
     * @return array{provider: ModelProvider, model: Model}|null
     */
    protected function embeddingInfo(): ?array
    {
        $embeddingId = $this->settings->embeddingModelId();

        if (! $embeddingId) {
            return null;
        }

        $model = Model::with('provider')->find($embeddingId);

        if (! $model || ! $model->isEmbedding() || ! $model->provider) {
            return null;
        }

        return ['provider' => $model->provider, 'model' => $model];
    }

    /**
     * Asegura el esquema vector con el modelo actual de embeddings.
     * No-op si no hay modelo configurado (los vectores no se guardan;
     * los chunks quedan sin embedding).
     */
    protected function ensureEmbeddingSchema(): void
    {
        $embeddingId = $this->settings->embeddingModelId();
        $model = $embeddingId ? Model::with('provider')->find($embeddingId) : null;
        $dim = $model?->embeddingDimension();

        $this->schema->ensure($dim);
    }

    /**
     * @param  array<float>|null  $embedding
     * @return array<string, mixed>
     */
    protected function chunkData(string $content, int $ord, KnowledgeBaseFile $file, ?array $embedding): array
    {
        $data = [
            'ord' => $ord,
            'content' => $content,
            'original_name' => $file->original_name,
            'mime' => $file->mime,
        ];

        if (DB::connection()->getDriverName() === 'pgsql') {
            $data['embedding'] = $embedding;
        }

        return $data;
    }
}
