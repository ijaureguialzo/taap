<?php

namespace Database\Factories;

use App\Models\KnowledgeBase;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeBase>
 */
class KnowledgeBaseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'slug' => fake()->unique()->slug(),
            'description' => null,
            'owner_id' => User::factory(),
            'share_level' => null,
        ];
    }

    public function withShareLevel(string $level): static
    {
        return $this->state(fn (array $attributes) => [
            'share_level' => $level,
        ]);
    }
}
