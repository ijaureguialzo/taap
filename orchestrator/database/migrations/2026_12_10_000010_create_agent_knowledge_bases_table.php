<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conexión agente <-> KB (knowledge-bases D6): checkboxes en ajustes del
 * agente (patrón MCP). Unique (agent_id, knowledge_base_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_knowledge_bases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['agent_id', 'knowledge_base_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_knowledge_bases');
    }
};
