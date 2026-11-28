<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            // Allowlist de sitios por agente (hostnames, JSON array). Default
            // [] = solo hosts de modelo (posture actual). La puerta maestra
            // internet_enabled la ignora por completo.
            $table->json('allowed_sites')->default('[]')->after('config');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('allowed_sites');
        });
    }
};
