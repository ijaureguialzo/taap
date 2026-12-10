<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\AgentMemory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentMemory>
 */
class AgentMemoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_id' => Agent::factory(),
            'author_agent_id' => null,
            'created_by' => 'user',
            'body' => fake()->sentence(),
        ];
    }

    /** Recuerdo escrito por el propio agente vía MCP (autor = ese agente). */
    public function writtenByAgent(): static
    {
        return $this->state(fn (array $attributes) => [
            'created_by' => 'agent',
        ]);
    }
}
