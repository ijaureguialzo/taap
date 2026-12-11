<?php

namespace Database\Factories;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeBaseFile>
 */
class KnowledgeBaseFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'knowledge_base_id' => KnowledgeBase::factory(),
            'original_name' => fake()->unique()->word().'.md',
            'mime' => 'text/markdown',
            'path' => fake()->unique()->word().'.md',
            'size_bytes' => 1024,
            'sha256' => hash('sha256', fake()->text(64)),
            'status' => KnowledgeBaseFile::STATUS_PENDING,
            'error_message' => null,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => KnowledgeBaseFile::STATUS_READY,
            'error_message' => null,
        ]);
    }

    public function failed(?string $message = null): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => KnowledgeBaseFile::STATUS_FAILED,
            'error_message' => $message ?? 'fallo de prueba',
        ]);
    }
}
