<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * agent_channel_messages (agent-memory-and-communication D1/D5): mensajes
 * persistidos del canal entre agentes del mismo usuario. `status` es
 * pending|processed|failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_channel_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('recipient_agent_id')->constrained('agents')->cascadeOnDelete();
            $table->text('body');
            $table->enum('status', ['pending', 'processed', 'failed'])->default('pending')->index();
            $table->timestamps();

            $table->index(['recipient_agent_id', 'status']);
            $table->index(['sender_agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_channel_messages');
    }
};
