<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extensión pgvector (knowledge-bases D1): `vector` para las columnas de
 * embedding. Solo en postgres; en sqlite no aplica (las pruebas no embeben).
 * Dedicated migration: CREATE EXTENSION va en su propia migración para
 * que un fallo posterior (p. ej. un índice) no la revierta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
    }

    public function down(): void
    {
        // La extensión la pueden necesitar otros despliegues: se queda.
    }
};
