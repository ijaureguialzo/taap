<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\AgentChannelMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentChannelMessage>
 */
class AgentChannelMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sender_agent_id' => Agent::factory(),
            'recipient_agent_id' => Agent::factory(),
            'body' => fake()->sentence(),
            'status' => 'pending',
        ];
    }

    public function processed(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'processed']);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'failed']);
    }
}
