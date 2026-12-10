<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\User;
use App\Models\UserMemoryRoom;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserMemoryRoom>
 */
class UserMemoryRoomFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'entry_agent_id' => Agent::factory(),
            'entry_body' => fake()->sentence(),
        ];
    }
}
