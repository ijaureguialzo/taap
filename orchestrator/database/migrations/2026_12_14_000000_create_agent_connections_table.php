<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * agent_connections (agent-graph design D4): conexión simétrica entre pares
 * de agentes del mismo propietario (comunicación del canal entre agentes).
 * Par normalizado (agent_id < peer_agent_id) con índice único: una fila por
 * par. `created_at` sin `updated_at` (no se necesita).
 *
 * El backfill (una conexión por cada par de agentes del mismo propietario)
 * corre como Artisan command de la propia migración, para preservar el
 * comportamiento actual del canal al desplegar. El command es idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('peer_agent_id')->constrained('agents')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['agent_id', 'peer_agent_id']);
        });

        Artisan::call('agent-connections:backfill');
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_connections');
    }
};
