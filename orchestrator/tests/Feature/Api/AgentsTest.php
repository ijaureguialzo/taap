<?php

namespace Tests\Feature\Api;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Validacion de formato modelo↔runtime en la API de agentes (ios-model-
 * runtime-compatibility, spec model-management "Compatibilidad modelo-
 * runtime en la API"): POST/PUT /agents devuelve 422 con un mensaje claro
 * que nombra formato y runtime, y el agente no queda con ese modelo.
 */
class AgentsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user, 'sanctum');

        // El ciclo de vida no se toca en estos tests: mocks que no usan
        // Docker (mismo patron que ChatSendTest).
        $manager = $this->createMock(AgentManager::class);
        $manager->method('provision')->willReturnArgument(0);
        $manager->method('start')->willReturnCallback(
            function (Agent $agent): Agent {
                $agent->forceFill(['status' => AgentStatus::Starting, 'started_at' => now()])->save();

                return $agent;
            },
        );
        $this->app->instance(AgentManager::class, $manager);

        // La cola va fake: BridgeApplyConfig no aplica config contra un
        // contenedor que no existe en el entorno de test.
        Queue::fake();

        // Egress: mock para que el update no escriba el fragmento ni ejecute
        // docker (el test de sync en update verifica directamente).
        $this->syncMock = $this->createMock(EgressSync::class);
        $this->syncMock->expects($this->any())->method('sync');
        $this->app->instance(EgressSync::class, $this->syncMock);
    }

    protected function provider(string $type, string $name): ModelProvider
    {
        return ModelProvider::factory()->create([
            'name' => $name,
            'type' => $type,
            'created_by' => $this->user->id,
        ]);
    }

    protected function model(ModelProvider $provider, string $modelId): Model
    {
        return Model::factory()->create([
            'provider_id' => $provider->id,
            'model_id' => $modelId,
            'name' => 'Modelo '.$modelId,
        ]);
    }

    /* ---------- store ---------- */

    public function test_store_rejects_model_with_incompatible_format(): void
    {
        $anthropic = $this->provider('anthropic', 'prov-anthropic');
        $model = $this->model($anthropic, 'm-anthropic');

        $res = $this->postJson('/api/v1/agents', [
            'name' => 'mi-agente',
            'runtime' => 'pi',
            'model_id' => $model->id,
        ])->assertUnprocessable();

        // Mensaje claro que nombra el formato y el runtime (es: locale
        // del usuario por el middleware SetLocale).
        $message = $res->json('errors.model_id.0');
        $this->assertStringContainsString('anthropic', $message);
        $this->assertStringContainsString('Pi', $message);

        // El agente no queda creado
        $this->assertDatabaseCount('agents', 0);
    }

    public function test_store_accepts_compatible_model(): void
    {
        $openai = $this->provider('openai', 'prov-openai');
        $model = $this->model($openai, 'm-openai');

        $this->postJson('/api/v1/agents', [
            'name' => 'mi-agente',
            'runtime' => 'pi',
            'model_id' => $model->id,
        ])->assertCreated();

        $agent = Agent::first();
        $this->assertSame($model->id, $agent->model_id);
        $this->assertSame('pi', $agent->runtime->value);
    }

    public function test_store_without_model_is_valid(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'sin-modelo',
            'runtime' => 'pi',
        ])->assertCreated();

        $this->assertNull(Agent::first()->model_id);
    }

    /* ---------- update ---------- */

    public function test_update_rejects_incompatible_model_and_keeps_the_previous_one(): void
    {
        $openai = $this->provider('openai', 'prov-openai');
        $anthropic = $this->provider('anthropic', 'prov-anthropic');
        $mOpenai = $this->model($openai, 'm-openai');
        $mAnthropic = $this->model($anthropic, 'm-anthropic');

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'model_id' => $mOpenai->id,
            'status' => AgentStatus::Offline,
        ]);

        $res = $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'model_id' => $mAnthropic->id,
        ])->assertUnprocessable();

        $message = $res->json('errors.model_id.0');
        $this->assertStringContainsString('anthropic', $message);
        $this->assertStringContainsString('Pi', $message);

        // El agente conserva su modelo anterior (el runtime no es editable
        // por la API: la compatibilidad se comprueba contra el actual).
        $agent->refresh();
        $this->assertSame($mOpenai->id, $agent->model_id);
    }

    public function test_update_accepts_compatible_model(): void
    {
        $openai = $this->provider('openai', 'prov-openai');
        $mOne = $this->model($openai, 'm-one');
        $mTwo = $this->model($openai, 'm-two');

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'model_id' => $mOne->id,
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'model_id' => $mTwo->id,
        ])->assertOk();

        $agent->refresh();
        $this->assertSame($mTwo->id, $agent->model_id);
    }

    /* ---------- allowed_sites ---------- */

    public function test_store_accepts_and_persists_allowed_sites(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'con-sitios',
            'runtime' => 'pi',
            'internet_enabled' => true,
            'allowed_sites' => ['github.com', 'example.com', 'github.com'],
        ])->assertCreated();

        // Normalizado: dedupe + ordenados
        $this->assertSame(['example.com', 'github.com'], Agent::first()->allowedSites());
    }

    public function test_store_rejects_invalid_sites(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'bad',
            'runtime' => 'pi',
            'allowed_sites' => ['not a host', 'https://example.com'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['allowed_sites']);

        $this->assertDatabaseCount('agents', 0);
    }

    public function test_update_persists_and_exposes_allowed_sites(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'allowed_sites' => ['example.com', 'github.com'],
        ])->assertOk()->assertJsonPath('agent.allowed_sites', ['example.com', 'github.com']);

        $this->assertSame(['example.com', 'github.com'], $agent->refresh()->allowedSites());
    }

    public function test_update_rejects_wildcard_with_other_sites(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'allowed_sites' => ['*', 'example.com'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['allowed_sites']);

        $this->assertSame([], $agent->refresh()->allowedSites());
    }

    public function test_update_does_not_recreate_container_on_internet_toggle(): void
    {
        // Sin provision: el cambio de Internet ya no recrea el contenedor.
        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->never())->method('provision');
        $this->app->instance(AgentManager::class, $manager);

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'internet_enabled' => true,
        ])->assertOk();

        $this->assertTrue($agent->refresh()->internet_enabled);
    }

    public function test_update_audits_site_change_for_admins(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'sanctum');

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'allowed_sites' => ['example.com'],
        ])->assertOk();

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $admin->id,
            'action' => 'agent.sites.changed',
            'target_type' => 'agent',
            'target_id' => (string) $agent->id,
        ]);
    }

    public function test_update_does_not_audit_for_non_admins(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'allowed_sites' => ['example.com'],
        ])->assertOk();

        $this->assertDatabaseMissing('audit_log', ['action' => 'agent.sites.changed']);
    }

    /* ---------- fs_mounts (shared-filesystem 9.1) ---------- */

    public function test_store_with_fs_mounts_syncs_them(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'con-carpeta',
            'runtime' => 'pi',
            'fs_mounts' => [
                ['path' => '/ana/proyectos', 'mode' => 'read_write'],
                ['path' => '/admin/docs', 'mode' => 'read_only'],
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('agent_fs_mounts', [
            'agent_id' => 1, 'path' => '/ana/proyectos', 'mode' => 'read_write',
        ]);
        $this->assertDatabaseHas('agent_fs_mounts', [
            'agent_id' => 1, 'path' => '/admin/docs', 'mode' => 'read_only',
        ]);

        // El payload expone los mounts (contrato estable para la app iOS)
        $this->getJson('/api/v1/agents/1')
            ->assertOk()
            ->assertJsonPath('agent.fs_mounts.0.path', '/ana/proyectos')
            ->assertJsonPath('agent.fs_mounts.1.mode', 'read_only');
    }

    public function test_update_fs_mounts_syncs_and_applies(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Idle,
        ]);

        // Un mock propio: el update con fs_mounts debe llamar a restart (6.5)
        $manager = $this->createMock(AgentManager::class);
        $manager->method('provision')->willReturnArgument(0);
        // Dos PUT con fs_mounts => dos restart (6.5): al montar y al desmontar
        $manager->expects($this->exactly(2))->method('restart')->willReturnArgument(0);
        $this->app->instance(AgentManager::class, $manager);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'fs_mounts' => [['path' => '/ana', 'mode' => 'read_only']],
        ])->assertOk()->assertJsonPath('agent.fs_mounts.0.path', '/ana');

        $this->assertDatabaseHas('agent_fs_mounts', [
            'agent_id' => $agent->id, 'path' => '/ana', 'mode' => 'read_only',
        ]);

        // `fs_mounts: []` vacia los mounts
        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'fs_mounts' => [],
        ])->assertOk();
        $this->assertDatabaseCount('agent_fs_mounts', 0);
    }

    public function test_fs_mounts_validation_rejects_bad_paths_and_modes(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'v1',
            'runtime' => 'pi',
            'fs_mounts' => [['path' => 'sin-barras', 'mode' => 'read_write']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['fs_mounts.0.path']);

        $this->postJson('/api/v1/agents', [
            'name' => 'v2',
            'runtime' => 'pi',
            'fs_mounts' => [['path' => '/ana', 'mode' => 'rw']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['fs_mounts.0.mode']);

        // Path con .. = salto de raiz: se niega (mismo principio del D6)
        $this->postJson('/api/v1/agents', [
            'name' => 'v3',
            'runtime' => 'pi',
            'fs_mounts' => [['path' => '/ana/../outside', 'mode' => 'rw']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['fs_mounts.0.path', 'fs_mounts.0.mode']);

        $this->assertDatabaseCount('agents', 0);
    }

    /* ---------- límites de recursos (3.1/3.2/3.3) ---------- */

    public function test_store_persists_and_exposes_cpu_and_memory_limits(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'con-limites',
            'runtime' => 'pi',
            'cpu' => 2.5,
            'memory' => '1g',
        ])->assertCreated()
            ->assertJsonPath('agent.cpu', 2.5)
            ->assertJsonPath('agent.memory', '1g');

        $agent = Agent::first();
        $this->assertSame(2.5, $agent->refresh()->cpu);
        $this->assertSame('1g', $agent->memory);
    }

    public function test_show_and_index_payloads_expose_limits(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Idle,
            'cpu' => 2.5,
            'memory' => '1g',
        ]);

        $this->getJson("/api/v1/agents/{$agent->id}")
            ->assertOk()
            ->assertJsonPath('agent.cpu', 2.5)
            ->assertJsonPath('agent.memory', '1g');

        $this->getJson('/api/v1/agents')
            ->assertOk()
            ->assertJsonPath('agents.0.cpu', 2.5)
            ->assertJsonPath('agents.0.memory', '1g');
    }

    public function test_store_rejects_invalid_cpu_and_memory_with_clear_message(): void
    {
        $this->postJson('/api/v1/agents', [
            'name' => 'bad-cpu',
            'runtime' => 'pi',
            'cpu' => 33,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cpu']);

        $this->postJson('/api/v1/agents', [
            'name' => 'bad-memory',
            'runtime' => 'pi',
            'memory' => '512kk',
        ])->assertUnprocessable()->assertJsonValidationErrors(['memory']);

        $this->postJson('/api/v1/agents', [
            'name' => 'bad-negative',
            'runtime' => 'pi',
            'cpu' => -1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cpu']);

        $this->assertDatabaseCount('agents', 0);
    }

    public function test_update_rejects_invalid_limits_and_keeps_previous_values(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'cpu' => 2,
            'memory' => '512m',
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'cpu' => 99,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cpu']);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'memory' => 'no es memoria',
        ])->assertUnprocessable()->assertJsonValidationErrors(['memory']);

        $agent->refresh();
        $this->assertSame(2.0, $agent->cpu);
        $this->assertSame('512m', $agent->memory);
    }

    public function test_update_with_changed_limits_recreates_via_restart_and_returns_new_payload(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Idle,
            'cpu' => 2,
            'memory' => '512m',
        ]);

        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->once())->method('restart')->willReturnArgument(0);
        $this->app->instance(AgentManager::class, $manager);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'cpu' => 4,
            'memory' => '2g',
        ])->assertOk()
            ->assertJsonPath('agent.cpu', 4)
            ->assertJsonPath('agent.memory', '2g');

        $this->assertSame(4.0, $agent->refresh()->cpu);
        $this->assertSame('2g', $agent->memory);
    }

    public function test_update_with_unchanged_limits_does_not_restart(): void
    {
        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Idle,
            'cpu' => 2,
            'memory' => '512m',
        ]);

        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->never())->method('restart');
        $this->app->instance(AgentManager::class, $manager);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'cpu' => 2,
            'memory' => '512m',
        ])->assertOk();
    }

    /* ---------- egress reconfigure ---------- */

    public function test_update_triggers_egress_sync_with_new_sites(): void
    {
        $sync = $this->createMock(EgressSync::class);
        $sync->expects($this->once())->method('sync');
        $this->app->instance(EgressSync::class, $sync);

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'allowed_sites' => ['example.com'],
        ])->assertOk();
    }

    /* ────────── disponibilidad de runtimes (configure-agent-runtime-availability) ────────── */

    public function test_store_rejects_disabled_runtime_with_422_without_creating_or_provisioning(): void
    {
        $openai = $this->provider('openai', 'prov-openai');
        $model = $this->model($openai, 'm-openai');

        app(Settings::class)->setDisabledRuntimeIds(['pi']);

        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->never())->method('provision');

        $this->app->instance(AgentManager::class, $manager);

        $this->postJson('/api/v1/agents', [
            'name' => 'mi-agente',
            'runtime' => 'pi',
            'model_id' => $model->id,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('agents', 0);
    }

    public function test_store_rejects_stale_form_when_runtime_disabled_before_submit(): void
    {
        // El formulario se abrió con pi habilitado (el runtime sigue en el
        // registro): la creación válida se hace antes de la desactivación…
        $this->postJson('/api/v1/agents', [
            'name' => 'agente-antes',
            'runtime' => 'pi',
        ])->assertCreated();

        // …y después, cuando el admin deshabilita pi, el mismo formulario
        // (runtime obsoleto en el payload) ya no puede crearlo.
        app(Settings::class)->setDisabledRuntimeIds(['pi']);

        $this->postJson('/api/v1/agents', [
            'name' => 'agente-despues',
            'runtime' => 'pi',
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('agents', ['name' => 'agente-despues']);
    }

    public function test_all_runtimes_disabled_rejects_every_creation(): void
    {
        app(Settings::class)->setDisabledRuntimeIds(AgentRuntime::supported());

        $this->postJson('/api/v1/agents', [
            'name' => 'sin-runtime',
            'runtime' => 'pi',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('agents', 0);
    }

    public function test_update_of_agent_with_disabled_runtime_is_unchanged(): void
    {
        // El runtime desactivado para creación NO debe afectar a la edición
        // de un agente existente (D2: update no cambia).
        app(Settings::class)->setDisabledRuntimeIds(['pi']);

        $openai = $this->provider('openai', 'prov-openai');
        $mOne = $this->model($openai, 'm-one');
        $mTwo = $this->model($openai, 'm-two');

        $agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => 'pi',
            'model_id' => $mOne->id,
            'status' => AgentStatus::Offline,
        ]);

        $this->putJson("/api/v1/agents/{$agent->id}", [
            'name' => $agent->name,
            'model_id' => $mTwo->id,
        ])->assertOk();

        $agent->refresh();
        $this->assertSame($mTwo->id, $agent->model_id);
        $this->assertSame('pi', $agent->runtime->value);
    }
}
