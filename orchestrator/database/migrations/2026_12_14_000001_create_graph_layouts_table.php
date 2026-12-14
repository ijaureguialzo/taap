<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * graph_layouts (agent-graph design D6): un payload JSON por usuario,
 * indexado por id de nodo ("agent:1", "kb:3", "mcp:2", "fs:/ruta").
 * `payload` es la única fuente de posiciones del lienzo; el reset es una
 * escritura vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('graph_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->json('payload')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('graph_layouts');
    }
};
