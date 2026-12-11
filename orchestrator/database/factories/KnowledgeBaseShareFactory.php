<?php

namespace Database\Factories;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeBaseShare>
 */
class KnowledgeBaseShareFactory extends Factory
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
            'user_id' => User::factory(),
            'level' => 'read',
        ];
    }

    public function readWrite(): static
    {
        return $this->state(fn (array $attributes) => [
            'level' => 'read_write',
        ]);
    }
}
