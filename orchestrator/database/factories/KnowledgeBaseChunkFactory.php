<?php

namespace Database\Factories;

use App\Models\KnowledgeBaseChunk;
use App\Models\KnowledgeBaseFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeBaseChunk>
 */
class KnowledgeBaseChunkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'knowledge_base_file_id' => KnowledgeBaseFile::factory(),
            'ord' => 0,
            'content' => fake()->text(1500),
            'original_name' => 'archivo.md',
            'mime' => 'text/markdown',
        ];
    }
}
