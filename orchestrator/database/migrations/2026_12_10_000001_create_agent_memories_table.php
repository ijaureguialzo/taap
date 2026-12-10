<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * agent_memories (agent-memory-and-communication D1): recuerdos de texto
 * persistidos por agente. El `agent_id` identifica el agente CUYO recuerdo
 * es; `author_agent_id` registra el agente que lo escribió (null si lo
 * escribió el humano desde la sección Memoria). created_by: user|agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('author_agent_id')->nullable()->constrained('agents')->cascadeOnDelete();
            $table->enum('created_by', ['user', 'agent'])->default('user')->index();
            $table->text('body');
            $table->timestamps();

            $table->index(['agent_id', 'created_at']);
            $table->index(['author_agent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_memories');
    }
};
