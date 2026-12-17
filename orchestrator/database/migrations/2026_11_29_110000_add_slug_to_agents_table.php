<?php

use App\Models\Agent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'slug')) {
                $table->string('slug', 60)->nullable()->after('name');
            }
        });

        // Backfill determinista por id (mismo idiom que fs_slug de usuario).
        $rows = DB::table('agents')
            ->whereNull('slug')
            ->orderBy('id')
            ->get(['id', 'name']);

        $taken = array_values(DB::table('agents')->whereNotNull('slug')->pluck('slug')->all());

        foreach ($rows as $row) {
            $slug = Agent::resolveSlug((string) $row->name, $taken);
            DB::table('agents')->where('id', $row->id)->update(['slug' => $slug]);
            $taken[] = $slug;
        }

        // El indice global de nombre deja de existir: name es display libre.
        // Se reemplaza por un indice unico parcial sobre slug.
        DB::statement('DROP INDEX IF EXISTS agents_name_active');

        // Comprobación portable de índice (sqlite/postgres).
        $dialect = DB::getDriverName();
        $query = $dialect === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type='index' AND name='agents_slug_active'"
            : "SELECT indexname FROM pg_indexes WHERE indexname='agents_slug_active'";
        $slugIndexExists = count(DB::select($query)) > 0;
        if (! $slugIndexExists) {
            DB::statement('CREATE UNIQUE INDEX agents_slug_active ON agents (slug) WHERE deleted_at IS NULL');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS agents_slug_active');
        DB::statement('CREATE UNIQUE INDEX agents_name_active ON agents (name) WHERE deleted_at IS NULL');

        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('slug');
        });
    }
};
