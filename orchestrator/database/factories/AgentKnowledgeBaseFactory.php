<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\AgentKnowledgeBase;
use App\Models\KnowledgeBase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentKnowledgeBase>
 */
class AgentKnowledgeBaseFactory extends Factory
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
            'knowledge_base_id' => KnowledgeBase::factory(),
        ];
    }
}
