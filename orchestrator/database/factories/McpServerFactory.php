<?php

namespace Database\Factories;

use App\Models\McpServer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<McpServer>
 */
class McpServerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'type' => 'http',
            'command' => null,
            'args' => null,
            'url' => 'https://example.test/mcp',
            'enabled' => true,
            'created_by' => User::factory(),
        ];
    }

    public function stdio(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'stdio',
            'command' => 'node',
            'args' => ['/srv/mcp/server.js'],
            'url' => null,
        ]);
    }

    public function http(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'http',
            'url' => 'https://example.test/mcp',
            'command' => null,
            'args' => null,
        ]);
    }
}
