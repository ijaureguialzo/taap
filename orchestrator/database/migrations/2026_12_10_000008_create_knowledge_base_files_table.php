<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archivos originales de una KB (knowledge-bases D2/D3). `path` es el
 * path RELATIVO dentro del directorio de la KB (/data/kb/<slug>/); el
 * Markdown derivado vive a su lado (<basename>.md). status:
 * pending|converting|ready|failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_base_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->string('original_name', 255);
            $table->string('mime', 128)->nullable();
            $table->string('path', 255); // relativo al dir de la KB
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->string('status', 16)->default('pending')->index(); // pending|converting|ready|failed
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['knowledge_base_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_base_files');
    }
};
