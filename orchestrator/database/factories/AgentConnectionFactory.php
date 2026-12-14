<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\AgentConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentConnection>
 */
class AgentConnectionFactory extends Factory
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
            'peer_agent_id' => Agent::factory(),
            'created_at' => now(),
        ];
    }

    public function pair(Agent $a, Agent $b): static
    {
        return $this->state(fn (array $attributes) => [
            'agent_id' => $a->id,
            'peer_agent_id' => $b->id,
        ]);
    }
}
