<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * user_memory_rooms (agent-memory-and-communication D1/D6): sala de lectura
 * compartida por usuario. Una fila por recuerdo copiado (entry_agent_id es el
 * agente cuya memoria se copió; entry_body el contenido). La sala es de solo
 * lectura para los demás agentes del usuario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_memory_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('entry_agent_id')->constrained('agents')->cascadeOnDelete();
            $table->text('entry_body');
            $table->timestamps();

            $table->index(['user_id', 'entry_agent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_memory_rooms');
    }
};
