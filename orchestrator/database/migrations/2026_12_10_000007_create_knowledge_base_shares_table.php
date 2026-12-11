<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shares de una KB (knowledge-bases D7): alcance "usuarios seleccionados"
 * con un nivel por usuario. Nivel read|read_write.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_base_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('level', 16)->default('read'); // read|read_write
            $table->timestamps();

            $table->unique(['knowledge_base_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_base_shares');
    }
};
