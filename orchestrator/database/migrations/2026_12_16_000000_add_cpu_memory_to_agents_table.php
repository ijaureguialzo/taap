<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Límites de recursos por agente (agent-resource-limits, design D1):
 * `cpu` decimal(5,2) nullable (espejo de agent_templates.cpu) y `memory`
 * string(32) nullable (formato Docker, p. ej. 512m/1g/1024k).
 * null = sin límite. Sin backfill: las filas existentes quedan ilimitadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->decimal('cpu', 5, 2)->nullable()->after('allowed_sites');
            $table->string('memory', 32)->nullable()->after('cpu');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('memory');
            $table->dropColumn('cpu');
        });
    }
};
