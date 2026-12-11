<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Dimensiona la columna `embedding` de `knowledge_base_chunks` y crea el
 * índice HNSW según el modelo global de embeddings configurado (knowledge-
 * bases D4, opción 3): la columna nace `vector` sin dimensión; al cambiar
 * el modelo de embeddings se re-dimensiona aquí (drop index → borrar
 * chunks obsoletos → ALTER TYPE vector(N) → CREATE INDEX) y los datos se
 * re-embeben después por KnowledgeReembed.
 */
class EmbeddingSchema
{
    /** @return ?int dimensión actual (null = sin dimensión / sqlite) */
    public function currentDimension(): ?int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $row = DB::selectOne("SELECT atttypmod FROM pg_attribute WHERE attrelid = 'knowledge_base_chunks'::regclass AND attname = 'embedding'");
        if ($row === null || ! isset($row->atttypmod)) {
            return null;
        }

        $mod = (int) $row->atttypmod;

        return $mod > 0 ? $mod : null;
    }

    /**
     * Asegura la dimensión `$dimension` en la columna embedding (postgres).
     * No-op en sqlite o si ya está en esa dimensión.
     *
     * @throws \RuntimeException si no se puede alterar
     */
    public function ensure(?int $dimension): void
    {
        if ($dimension === null) {
            return;
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $current = $this->currentDimension();
        if ($current === $dimension) {
            return;
        }

        // Los chunks existentes son del modelo anterior: se borran (el
        // re-embedding los repone). La KB sigue utilizable a nivel de archivos.
        DB::statement('DROP INDEX IF EXISTS knowledge_base_chunks_embedding_hnsw');
        DB::table('knowledge_base_chunks')->delete();

        DB::statement("ALTER TABLE knowledge_base_chunks ALTER COLUMN embedding TYPE vector({$dimension}) USING embedding::vector({$dimension})");
        DB::statement('CREATE INDEX IF NOT EXISTS knowledge_base_chunks_embedding_hnsw ON knowledge_base_chunks USING hnsw (embedding vector_cosine_ops)');
    }
}
