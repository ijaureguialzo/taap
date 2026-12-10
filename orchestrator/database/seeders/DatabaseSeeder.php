<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed de la aplicacion (ver TaapSeeder: admin + proveedores, modelos y agentes configurados).
     */
    public function run(): void
    {
        $this->call(TaapSeeder::class);
    }
}
