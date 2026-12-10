<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * agent_memory_synthesis (agent-memory-and-communication D1/D4): una fila
 * por agente (la síntesis vigente generada por el curador). `event_range`
 * es una cadena legible de la ventana de eventos agregados; `hash` compara
 * contenido para evitar reescribir síntesis iguales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_memory_synthesis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->text('body');
            $table->string('event_range', 255)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->string('hash', 64)->nullable();

            $table->unique('agent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_memory_synthesis');
    }
};
