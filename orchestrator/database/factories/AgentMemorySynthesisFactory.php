<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\AgentMemorySynthesis;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentMemorySynthesis>
 */
class AgentMemorySynthesisFactory extends Factory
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
            'body' => fake()->paragraph(),
            'event_range' => '2026-12-10T00:00:00Z -> 2026-12-10T01:00:00Z',
            'generated_at' => now(),
            'hash' => hash('sha256', fake()->uuid()),
        ];
    }
}
