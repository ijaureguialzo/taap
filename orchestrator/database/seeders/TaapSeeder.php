<?php

namespace Database\Seeders;

use App\Enums\AgentStatus;
use App\Enums\UserRole;
use App\Models\Agent;
use App\Models\McpServer;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Database\Seeder;

class TaapSeeder extends Seeder
{
    public function run(): void
    {
        // Usuario admin inicial (contrasena: taap1234 - cambiar en el primer login)
        $admin = User::firstOrCreate(
            ['email' => 'admin@taap.local'],
            [
                'name' => 'Administrador',
                'password' => 'taap1234',
                'role' => UserRole::Admin,
                'locale' => 'es',
                'email_verified_at' => now(),
                'agent_quota' => 10,
            ]
        );

        // Proveedores configurados (Model Proxy)
        $ollama = ModelProvider::firstOrCreate(
            ['name' => 'ollama'],
            [
                'type' => 'anthropic',
                'base_url' => 'http://host.docker.internal:11434',
                'created_by' => $admin->id,
            ]
        );

        $splash = ModelProvider::firstOrCreate(
            ['name' => 'splash'],
            [
                'type' => 'openai',
                'base_url' => 'http://host.docker.internal:8000/v1',
                'created_by' => $admin->id,
            ]
        );

        $embeddings = ModelProvider::firstOrCreate(
            ['name' => 'embeddings'],
            [
                'type' => 'openai',
                'base_url' => 'http://host.docker.internal:11434/v1',
                'created_by' => $admin->id,
            ]
        );

        // Modelos configurados (name/ctx/max del estado actual)
        $models = [];
        foreach ([
            ['provider' => $ollama, 'model_id' => 'qwen3.5:0.8b-mlx', 'name' => 'Qwen-3.5-8b-mlx', 'context_window' => null, 'max_tokens' => null],
            ['provider' => $splash, 'model_id' => 'mlx-community/Inkling-2-Mini-4bit', 'name' => 'Inkling-2-Mini-4bit', 'context_window' => null, 'max_tokens' => null],
            ['provider' => $embeddings, 'model_id' => 'qwen3-embedding:latest', 'name' => 'Qwen-3-embedding', 'context_window' => null, 'max_tokens' => null],
        ] as $data) {
            $models[$data['model_id']] = Model::firstOrCreate(
                ['provider_id' => $data['provider']->id, 'model_id' => $data['model_id']],
                [
                    'name' => $data['name'],
                    'context_window' => $data['context_window'],
                    'max_tokens' => $data['max_tokens'],
                ]
            );
        }

        // Agentes configurados (offline; se provisionan al arrancar)
        foreach ([
            ['name' => 'Uno', 'runtime' => 'pi', 'model_id' => 'mlx-community/Inkling-2-Mini-4bit'],
            ['name' => 'Dos', 'runtime' => 'hermes', 'model_id' => 'mlx-community/Inkling-2-Mini-4bit'],
            ['name' => 'Tres', 'runtime' => 'claude', 'model_id' => 'qwen3.5:0.8b-mlx'],
            ['name' => 'Cuatro', 'runtime' => 'codex', 'model_id' => 'mlx-community/Inkling-2-Mini-4bit'],
            ['name' => 'Cinco', 'runtime' => 'opencode', 'model_id' => 'mlx-community/Inkling-2-Mini-4bit'],
        ] as $data) {
            Agent::firstOrCreate(
                ['name' => $data['name']],
                [
                    'owner_id' => $admin->id,
                    'runtime' => $data['runtime'],
                    'status' => AgentStatus::Offline,
                    'image' => (string) config("taap.runtimes.{$data['runtime']}.image"),
                    'internet_enabled' => false,
                    'auto_restart' => true,
                    'model_id' => $models[$data['model_id']]->id,
                ]
            );
        }

        // Servidor MCP de ejemplo (filesystem via stdio, dentro del contenedor)
        McpServer::firstOrCreate(
            ['name' => 'filesystem'],
            [
                'type' => 'stdio',
                'command' => 'npx',
                'args' => ['-y', '@modelcontextprotocol/server-filesystem', '/workspace'],
                'created_by' => $admin->id,
            ]
        );
    }
}
