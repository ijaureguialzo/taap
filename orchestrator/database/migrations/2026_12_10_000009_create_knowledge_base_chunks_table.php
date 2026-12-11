<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chunks de una KB (knowledge-bases D4): texto chunkeado + metadata.
 * En postgres la columna `embedding` es `vector` SIN dimensión (design D4
 * revisado: el índice HNSW exige columna con dimensión, la columna se
 * dimensiona en caliente al cambiar el modelo de embeddings, vía
 * EmbeddingSchema). En sqlite (sin pgvector) la columna no se crea: las
 * pruebas sobre sqlite no embeben (el acceso a los vectores vive en el
 * bridge MCP / búsqueda, sobre postgres).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_base_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_base_file_id')->constrained('knowledge_base_files')->cascadeOnDelete();
            $table->unsignedInteger('ord')->default(0);
            $table->text('content');
            $table->string('original_name', 255)->nullable();
            $table->string('mime', 128)->nullable();
            $table->timestamps();

            $table->index(['knowledge_base_file_id', 'ord'], 'kb_chunks_file_ord_index');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE knowledge_base_chunks ADD COLUMN embedding vector');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_base_chunks');
    }
};
