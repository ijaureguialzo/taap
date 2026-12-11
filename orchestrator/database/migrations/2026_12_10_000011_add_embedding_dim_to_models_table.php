<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dimensión del embedding por modelo (knowledge-bases D11 + opción 3
 * del cambio): los modelos con capability `embedding` la declaran; el
 * ajuste global usa ese valor para dimensionar la columna `embedding`
 * y crear el índice HNSW. Nullable (los modelos sin embedding la dejan a null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('models', function (Blueprint $table) {
            $table->unsignedInteger('embedding_dim')->nullable()->after('capabilities');
        });
    }

    public function down(): void
    {
        Schema::table('models', function (Blueprint $table) {
            $table->dropColumn('embedding_dim');
        });
    }
};
