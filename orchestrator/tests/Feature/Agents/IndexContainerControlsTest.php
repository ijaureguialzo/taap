<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\ConfigRenderer;
use App\Agents\EgressSync;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Livewire\Agents\Index;
use App\Models\Agent;
use App\Models\User;
use App\Support\DockerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Controles de contenedor en la tabla de agentes (selección + botones por fila
 * y masivos): ciclo de vida por fila, selección (fila/cabecera), pie masivo y
 * alcance por rol. Mock de AgentManager con el comportamiento real de
 * start/stop/restart (escritura de estado en la BD) y la cuota REAL contra la
 * base de datos (assertQuota delegado a una instancia real del manager).
 */
class IndexContainerControlsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Agent $agent;

    /** @var array<string, int> */
    protected array $calls = ['start' => 0, 'stop' => 0, 'restart' => 0];

    protected function setUp(): void
    {
        parent::setUp();

        $calls = &$this->calls;

        $real = new AgentManager(
            $this->createMock(DockerClient::class),
            $this->createMock(ConfigRenderer::class),
        );

        $manager = $this->createMock(AgentManager::class);
        $manager->method('assertQuota')
            ->willReturnCallback(fn (User $user) => $real->assertQuota($user));
        $manager->method('start')->willReturnCallback(function (Agent $a) use (&$calls) {
            $calls['start']++;
            $a->status = AgentStatus::Starting;
            $a->save();

            return $a;
        });
        $manager->method('stop')->willReturnCallback(function (Agent $a) use (&$calls) {
            $calls['stop']++;
            $a->status = AgentStatus::Stopped;
            $a->save();

            return $a;
        });
        $manager->method('restart')->willReturnCallback(function (Agent $a) use (&$calls) {
            $calls['restart']++;
            $a->status = AgentStatus::Starting;
            $a->save();

            return $a;
        });
        $this->app->instance(AgentManager::class, $manager);

        $egress = $this->createMock(EgressSync::class);
        $egress->expects($this->never())->method('sync');
        $this->app->instance(EgressSync::class, $egress);

        Queue::fake();

        $this->user = User::factory()->admin()->create();
        $this->actingAs($this->user);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'name' => 'Ana',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'container_name' => 'taap-agent-ana-test',
        ]);

        app()->setLocale('es');
    }

    /* ---------------- helpers ---------------- */

    protected function index()
    {
        return Livewire::test(Index::class);
    }

    protected function makeAgent(array $attrs): Agent
    {
        return Agent::factory()->create(array_merge([
            'owner_id' => $this->user->id,
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Stopped,
            'container_name' => 'taap-agent-test-'.fake()->unique()->numberBetween(100000, 999999),
        ], $attrs));
    }

    protected function restartButtonHtml(string $html, int $agentId): ?string
    {
        if (preg_match('/<button[^>]*wire:click="restartAgent\('.$agentId.'\)"[^>]*>/', $html, $m)) {
            return $m[0];
        }

        return null;
    }

    protected function rowDeleteButtonHtml(string $html, int $agentId): ?string
    {
        if (preg_match('/<button[^>]*wire:click="deleteAgent\('.$agentId.'\)"[^>]*>/', $html, $m)) {
            return $m[0];
        }

        return null;
    }

    protected function bulkButtonHtml(string $html, string $method): ?string
    {
        if (preg_match('/<button[^>]*wire:click="'.$method.'\(\)"[^>]*>/', $html, $m)) {
            return $m[0];
        }

        return null;
    }

    /* ---------------- por fila ---------------- */

    public function test_stop_agent_from_row(): void
    {
        $test = $this->index();

        $test->call('stopAgent', $this->agent->id);

        $this->assertSame(1, $this->calls['stop']);
        $this->assertSame(AgentStatus::Stopped, $this->agent->refresh()->status);
    }

    public function test_start_agent_from_row_starts_stopped_agent(): void
    {
        $stopped = $this->makeAgent(['name' => 'Parado']);

        $test = $this->index();
        $test->call('startAgent', $stopped->id);

        $this->assertSame(1, $this->calls['start']);
        $this->assertSame(AgentStatus::Starting, $stopped->refresh()->status);
    }

    public function test_start_refused_by_quota_shows_error_and_keeps_agent_stopped(): void
    {
        // 1 en ejecución (el agente de setUp) y la cuota al 1: el arranque
        // del agente parado se rechaza.
        $this->user->agent_quota = 1;
        $this->user->save();
        $stopped = $this->makeAgent(['name' => 'Parado']);

        $test = $this->index();
        $test->call('startAgent', $stopped->id);

        $this->assertSame(0, $this->calls['start']);
        $this->assertSame(AgentStatus::Stopped, $stopped->refresh()->status);
        $this->assertStringContainsString('Límite de agentes en ejecución', $test->html());
    }

    public function test_restart_from_row_restarts_agent(): void
    {
        $test = $this->index();

        $test->call('restartAgent', $this->agent->id);

        $this->assertSame(1, $this->calls['restart']);
        $this->assertSame(AgentStatus::Starting, $this->agent->refresh()->status);
    }

    public function test_restart_disabled_without_container(): void
    {
        $without = $this->makeAgent(['name' => 'Sin contenedor', 'container_name' => null]);

        $html = $this->index()->html();

        $button = $this->restartButtonHtml($html, $without->id);
        $this->assertNotNull($button, 'la fila del agente sin contenedor debe estar presente');
        $this->assertStringContainsString('disabled', $button);

        $enabled = $this->restartButtonHtml($html, $this->agent->id);
        $this->assertNotNull($enabled);
        $this->assertStringNotContainsString('disabled', $enabled);
    }

    public function test_non_admin_cannot_operate_others_agents(): void
    {
        // El admin de setUp ya tiene un agente (en ejecución); el nuevo
        // usuario (no admin) no puede ver ni operar agentes ajenos.
        $owner = User::factory()->create();
        $other = Agent::factory()->create([
            'owner_id' => $owner->id,
            'name' => 'Ajena',
            'status' => AgentStatus::Idle,
            'container_name' => 'taap-agent-other-test',
        ]);

        $user = User::factory()->create(['agent_quota' => 5]);
        $this->actingAs($user);
        $this->user = $user;

        $test = $this->index();

        $html = $test->html();
        $this->assertStringNotContainsString('Ajena', $html);

        $test->call('stopAgent', $other->id);
        $this->assertSame(0, $this->calls['stop']);

        $test->call('restartAgent', $other->id);
        $this->assertSame(0, $this->calls['restart']);

        $test->call('startAgent', $other->id);
        $this->assertSame(0, $this->calls['start']);

        $test->call('toggleSelect', $other->id);
        $this->assertNotContains($other->id, $test->get('selected') ?? []);
    }

    /* ---------------- borrado por fila ---------------- */

    public function test_user_deletes_own_agent_from_row(): void
    {
        $user = User::factory()->create();
        $owned = Agent::factory()->create([
            'owner_id' => $user->id,
            'name' => 'Propiedad',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'container_name' => 'taap-agent-owned-test',
        ]);

        $this->actingAs($user);
        $this->user = $user;

        $test = $this->index();
        $test->call('deleteAgent', $owned->id);

        $this->assertSoftDeleted('agents', ['id' => $owned->id]);
        $this->assertDatabaseMissing('audit_log', [
            'action' => 'agent.destroyed',
            'target_id' => (string) $owned->id,
        ]);
        $this->assertStringContainsString('eliminado', $test->html());
    }

    public function test_admin_deletes_another_users_agent_from_row_with_audit(): void
    {
        $owner = User::factory()->create();
        $other = Agent::factory()->create([
            'owner_id' => $owner->id,
            'name' => 'Ajena',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'container_name' => 'taap-agent-other-test',
        ]);

        $test = $this->index();
        $test->call('deleteAgent', $other->id);

        $this->assertSoftDeleted('agents', ['id' => $other->id]);
        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->user->id,
            'action' => 'agent.destroyed',
            'target_type' => 'agent',
            'target_id' => (string) $other->id,
        ]);
    }

    public function test_non_admin_cannot_delete_another_users_agent_from_row(): void
    {
        $owner = User::factory()->create();
        $other = Agent::factory()->create([
            'owner_id' => $owner->id,
            'name' => 'Ajena',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Idle,
            'container_name' => 'taap-agent-other-test',
        ]);

        $user = User::factory()->create();
        $this->actingAs($user);
        $this->user = $user;

        $test = $this->index();
        $test->call('deleteAgent', $other->id);

        $this->assertNotSoftDeleted('agents', ['id' => $other->id]);
        $this->assertDatabaseMissing('audit_log', [
            'action' => 'agent.destroyed',
            'target_id' => (string) $other->id,
        ]);
    }

    public function test_row_deletion_failure_keeps_agent_and_flashes_error(): void
    {
        $manager = $this->createMock(AgentManager::class);
        $manager->method('terminate')->willThrowException(new \RuntimeException('terminate failed'));
        $this->app->instance(AgentManager::class, $manager);

        $test = $this->index();
        $test->call('deleteAgent', $this->agent->id);

        $this->assertNotSoftDeleted('agents', ['id' => $this->agent->id]);
        $this->assertStringContainsString('terminate failed', $test->html());
    }

    public function test_row_deletion_prunes_selection_and_live_status(): void
    {
        $test = $this->index();
        $test->call('toggleSelect', $this->agent->id);
        $test->call('receiveAgentEvent', [
            'agent_id' => $this->agent->id,
            'type' => 'status.change',
            'payload' => ['status' => 'working'],
        ]);

        $test->call('deleteAgent', $this->agent->id);

        $this->assertNotContains($this->agent->id, $test->get('selected') ?? []);
        $this->assertArrayNotHasKey($this->agent->id, $test->get('liveStatus') ?? []);
    }

    public function test_last_agent_on_page_restores_valid_page(): void
    {
        // Ana (setUp) queda como el único agente de la página 2 (16 en total).
        for ($i = 1; $i <= 15; $i++) {
            $this->makeAgent(['name' => 'Plata '.$i]);
        }

        $test = $this->index();
        $test->call('gotoPage', 2);

        $test->call('deleteAgent', $this->agent->id);

        $html = $test->html();
        $this->assertStringContainsString('data-agent-count="15"', $html, 'la lista vuelve a la página 1 con resultados');
        $this->assertNotContains($this->agent->id, $test->get('selected') ?? []);
    }

    public function test_row_delete_button_renders_confirm_in_all_languages(): void
    {
        foreach ([
            'es' => 'Eliminar el agente, su contenedor y su área persistente',
            'en' => 'Delete the agent, its container and its persistent area',
            'eu' => 'Ezabatu agentea, bere kontainailea eta bere datu-eremua',
        ] as $locale => $expected) {
            app()->setLocale($locale);

            $html = $this->index()->html();

            $button = $this->rowDeleteButtonHtml($html, $this->agent->id);
            $this->assertNotNull($button, "el botón de borrado por fila existe en '$locale'");
            $this->assertStringContainsString($expected, $button, "el botón muestra el aviso en '$locale'");
        }

        app()->setLocale('es');
    }

    /* ---------------- selección ---------------- */

    public function test_toggle_select_switches_membership(): void
    {
        $second = $this->makeAgent(['name' => 'Segundo']);

        $test = $this->index();

        $test->call('toggleSelect', $this->agent->id);
        $this->assertSame([$this->agent->id], $test->get('selected'));

        $test->call('toggleSelect', $second->id);
        $this->assertEqualsCanonicalizing([$this->agent->id, $second->id], $test->get('selected'));

        $test->call('toggleSelect', $this->agent->id);
        $this->assertSame([$second->id], $test->get('selected'));
    }

    public function test_select_all_covers_filtered_set_all_pages(): void
    {
        // 18 agentes en total (15 por página -> 2 páginas).
        for ($i = 1; $i < 18; $i++) {
            $this->makeAgent(['name' => 'Agente '.$i]);
        }

        $test = $this->index();

        $test->call('toggleSelectAll');

        $this->assertSame(
            18,
            count($test->get('selected')),
            '«Seleccionar todos» selecciona todo el conjunto filtrado (todas las páginas)'
        );

        $test->call('toggleSelectAll');
        $this->assertSame([], $test->get('selected'), '«Seleccionar todos» deseleccionado limpia la selección');
    }

    public function test_partial_selection_shows_indeterminate_state(): void
    {
        $this->makeAgent(['name' => 'Segundo']);

        $test = $this->index();

        $test->call('toggleSelect', $this->agent->id);

        $html = $test->html();
        $this->assertStringContainsString('data-indeterminate="true"', $html);
        $this->assertStringNotContainsString('data-indeterminate="false"', $html);
    }

    public function test_selection_persists_across_pagination(): void
    {
        // 18 agentes en total (15 por página).
        for ($i = 1; $i < 18; $i++) {
            $this->makeAgent(['name' => 'Agente '.$i]);
        }

        $test = $this->index();

        $test->call('toggleSelectAll');

        $test->call('gotoPage', 2);

        $this->assertSame(18, count($test->get('selected')), 'la selección persiste al cambiar de página');
    }

    public function test_search_filter_prunes_selection(): void
    {
        $match = $this->makeAgent(['name' => 'reportaje']);
        $this->makeAgent(['name' => 'descubrimiento']);

        $test = $this->index();
        $test->call('toggleSelectAll');
        $this->assertGreaterThanOrEqual(3, count($test->get('selected')));

        $test->set('search', 'reportaje');

        $selected = array_map('intval', $test->get('selected'));
        sort($selected);

        $this->assertSame(
            [$match->id],
            $selected,
            'el cambio de filtro podaría la selección a los ids que siguen visibles'
        );
    }

    /* ---------------- masivos ---------------- */

    public function test_bulk_start_respects_quota_and_reports_result(): void
    {
        // La cuota 1 la deja libre: el agente de setUp (en ejecución) pasa a
        // detenido para que la cuota solo rechace el segundo arranque.
        $this->agent->update(['status' => AgentStatus::Stopped]);
        $this->user->agent_quota = 1;
        $this->user->save();

        $stoppedA = $this->makeAgent(['name' => 'A']);
        $stoppedB = $this->makeAgent(['name' => 'B']);

        $test = $this->index();
        $test->set('selected', [$stoppedA->id, $stoppedB->id]);
        $test->call('startSelected');

        $this->assertSame(1, $this->calls['start']);
        $this->assertSame(AgentStatus::Starting, $stoppedA->refresh()->status);
        $this->assertSame(AgentStatus::Stopped, $stoppedB->refresh()->status);
        $this->assertStringContainsString(
            (string) __('agents.bulk_result', ['started' => 1, 'skipped' => 1]),
            $test->html()
        );
    }

    public function test_bulk_stop_operates_only_on_selected_subset(): void
    {
        $withContainer = $this->makeAgent(['name' => 'En ejecución', 'status' => AgentStatus::Idle]);
        $other = $this->makeAgent(['name' => 'Otro', 'status' => AgentStatus::Idle]);

        $test = $this->index();

        // Selecciona el agente de setUp (página 1) y otro (página 2, 18 agentes).
        for ($i = 0; $i < 16; $i++) {
            $this->makeAgent(['name' => 'Plata '.$i]);
        }

        $page2First = $this->makeAgent(['name' => 'Página2', 'status' => AgentStatus::Idle]);

        $test->set('selected', [$this->agent->id, $page2First->id]);
        $test->call('stopSelected');

        $this->assertSame(2, $this->calls['stop'], 'solo los agentes seleccionados se detienen');
        $this->assertSame(AgentStatus::Stopped, $this->agent->refresh()->status);
        $this->assertSame(AgentStatus::Stopped, $page2First->refresh()->status);
        $this->assertSame(AgentStatus::Idle, $withContainer->refresh()->status);
        $this->assertSame(AgentStatus::Idle, $other->refresh()->status);
    }

    public function test_bulk_restart_only_selected_with_container(): void
    {
        $withContainer = $this->makeAgent([
            'name' => 'Con contenedor',
            'container_name' => 'taap-agent-c',
        ]);
        $withoutContainer = $this->makeAgent([
            'name' => 'Sin contenedor',
            'container_name' => null,
        ]);

        $test = $this->index();
        $test->set('selected', [$withContainer->id, $withoutContainer->id]);
        $test->call('restartSelected');

        $this->assertSame(1, $this->calls['restart']);
        $this->assertSame(AgentStatus::Starting, $withContainer->refresh()->status);
        $this->assertSame(AgentStatus::Stopped, $withoutContainer->refresh()->status);
    }

    public function test_bulk_buttons_disabled_with_empty_selection(): void
    {
        $test = $this->index();

        $html = $test->html();

        $start = $this->bulkButtonHtml($html, 'startSelected');
        $stop = $this->bulkButtonHtml($html, 'stopSelected');
        $restart = $this->bulkButtonHtml($html, 'restartSelected');

        $this->assertNotNull($start, 'el botón «Iniciar seleccionados» existe');
        $this->assertNotNull($stop);
        $this->assertNotNull($restart);

        foreach ([$start, $stop, $restart] as $button) {
            $this->assertStringContainsString('disabled', $button, 'los tres botones masivos están deshabilitados con selección vacía');
        }
        $this->assertStringContainsString('0 seleccionados', $html);

        $test->call('toggleSelect', $this->agent->id);

        $html = $test->html();

        foreach (['startSelected', 'stopSelected', 'restartSelected'] as $method) {
            $button = $this->bulkButtonHtml($html, $method);
            $this->assertNotNull($button);
            $this->assertStringNotContainsString('disabled', $button, "el botón {$method} se activa con selección");
        }
    }

    /* ---------------- borrado masivo ---------------- */

    public function test_bulk_delete_operates_across_pages_and_prunes_selection(): void
    {
        // Ana (setUp) + 17 agentes: la página 2 tiene los 3 más antiguos.
        for ($i = 1; $i < 18; $i++) {
            $this->makeAgent(['name' => 'Plata '.$i]);
        }

        $test = $this->index();
        $test->call('toggleSelectAll');

        $selected = $test->get('selected') ?? [];
        $this->assertSame(18, count($selected), 'la selección abarca las dos páginas');

        $test->call('deleteSelected');

        foreach ($selected as $id) {
            $this->assertSoftDeleted('agents', ['id' => (int) $id]);
        }
        $this->assertSame([], $test->get('selected') ?? [], 'la selección queda limpia');
    }

    public function test_bulk_delete_audits_admin_per_success(): void
    {
        $other = Agent::factory()->create([
            'owner_id' => $this->user->id,
            'name' => 'Segundo',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Stopped,
            'container_name' => 'taap-agent-second-test',
        ]);

        $test = $this->index();
        $test->set('selected', [$this->agent->id, $other->id]);
        $test->call('deleteSelected');

        $this->assertSoftDeleted('agents', ['id' => $this->agent->id]);
        $this->assertSoftDeleted('agents', ['id' => $other->id]);
        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->user->id,
            'action' => 'agent.destroyed',
            'target_id' => (string) $this->agent->id,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->user->id,
            'action' => 'agent.destroyed',
            'target_id' => (string) $other->id,
        ]);
    }

    public function test_bulk_delete_is_limited_to_owned_agents_for_non_admin(): void
    {
        $owner = User::factory()->create();
        $other = Agent::factory()->create([
            'owner_id' => $owner->id,
            'name' => 'Ajena',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Stopped,
            'container_name' => 'taap-agent-other-bulk-test',
        ]);

        $user = User::factory()->create();
        $owned = Agent::factory()->create([
            'owner_id' => $user->id,
            'name' => 'Propiedad',
            'runtime' => AgentRuntime::Pi,
            'status' => AgentStatus::Stopped,
            'container_name' => 'taap-agent-owned-bulk-test',
        ]);

        $this->actingAs($user);
        $this->user = $user;

        $test = $this->index();
        $test->set('selected', [$owned->id, $other->id]);
        $test->call('deleteSelected');

        $this->assertSoftDeleted('agents', ['id' => $owned->id]);
        $this->assertNotSoftDeleted('agents', ['id' => $other->id]);
        $this->assertDatabaseMissing('audit_log', [
            'action' => 'agent.destroyed',
            'target_id' => (string) $owned->id,
        ]);
    }

    public function test_bulk_delete_continues_after_individual_failure_and_keeps_failed_selected(): void
    {
        $ok = $this->makeAgent(['name' => 'OK']);
        $fail = $this->makeAgent(['name' => 'Fallido']);

        // Que el borrado del fallido lance excepción: un mock propio con terminate().
        $manager = $this->createMock(AgentManager::class);
        $manager->method('terminate')->willReturnCallback(function (Agent $a) use ($fail) {
            if ($a->id === $fail->id) {
                throw new \RuntimeException('terminate failed');
            }
        });
        $this->app->instance(AgentManager::class, $manager);

        $test = $this->index();
        $test->set('selected', [$this->agent->id, $ok->id, $fail->id]);
        $test->call('deleteSelected');

        $this->assertSoftDeleted('agents', ['id' => $this->agent->id]);
        $this->assertSoftDeleted('agents', ['id' => $ok->id]);
        $this->assertNotSoftDeleted('agents', ['id' => $fail->id]);
        $this->assertSame([$fail->id], array_map('intval', $test->get('selected') ?? []), 'el fallido permanece seleccionado');

        $html = $test->html();
        $this->assertStringContainsString(
            (string) __('agents.bulk_delete_result', ['deleted' => 2, 'failed' => 1]),
            $html
        );
        $this->assertStringContainsString('terminate failed', $html, 'el error del lote aparece');
    }

    public function test_bulk_delete_button_state_and_confirm_in_all_languages(): void
    {
        foreach ([
            'es' => '¿Eliminar 2 agentes?',
            'en' => 'Delete 2 agents?',
            'eu' => 'Ezabatu 2 agentea?',
        ] as $locale => $expected) {
            app()->setLocale($locale);

            $test = $this->index();
            $test->set('selected', [$this->agent->id, $this->makeAgent(['name' => 'Segundo'])->id]);

            $html = $test->html();

            $button = $this->bulkButtonHtml($html, 'deleteSelected');
            $this->assertNotNull($button, "el botón «Eliminar seleccionados» existe en '$locale'");
            $this->assertStringNotContainsString('disabled', $button, "el botón se activa con selección en '$locale'");
            $this->assertStringContainsString($expected, $button, "el aviso de borrado masivo muestra el recuento en '$locale'");
        }

        app()->setLocale('es');
    }

    public function test_bulk_delete_button_disabled_without_selection_in_all_languages(): void
    {
        foreach (['es', 'en', 'eu'] as $locale) {
            app()->setLocale($locale);

            $html = $this->index()->html();

            $button = $this->bulkButtonHtml($html, 'deleteSelected');
            $this->assertNotNull($button, "el botón existe en '$locale'");
            $this->assertStringContainsString('disabled', $button, "el botón está deshabilitado sin selección en '$locale'");
        }

        app()->setLocale('es');
    }

    public function test_bulk_delete_confirm_shows_count(): void
    {
        app()->setLocale('es');

        $test = $this->index();
        $test->set('selected', [$this->agent->id, $this->makeAgent(['name' => 'Segundo'])->id]);

        $html = $test->html();
        $button = $this->bulkButtonHtml($html, 'deleteSelected');

        $this->assertNotNull($button);
        $this->assertStringContainsString('¿Eliminar 2 agentes?', $button);
    }

    public function test_bulk_delete_result_alert_in_all_languages(): void
    {
        // El resumen del borrado masivo aparece en los tres idiomas.
        $expected = [
            'es' => '2 eliminados, 0 fallidos',
            'en' => '2 deleted, 0 failed',
            'eu' => '2 ezabatuta, 0 huts egin',
        ];

        foreach ($expected as $locale => $phrase) {
            $a = $this->makeAgent(['name' => 'A-'.$locale]);
            $b = $this->makeAgent(['name' => 'B-'.$locale]);
            app()->setLocale($locale);

            $test = $this->index();
            $test->set('selected', [$a->id, $b->id]);
            $test->call('deleteSelected');

            $this->assertStringContainsString($phrase, $test->html(), "el resumen aparece en '$locale'");
        }

        app()->setLocale('es');
    }

    public function test_restart_from_row_does_not_require_quota_even_when_stopped(): void
    {
        // La cuota al 1 (el agente de setUp está en ejecución): el reinicio
        // de un agente parado NO debe fallar por cuota (fila).
        $this->user->agent_quota = 1;
        $this->user->save();
        $stopped = $this->makeAgent(['name' => 'Parado']);

        $test = $this->index();
        $test->call('restartAgent', $stopped->id);

        $this->assertSame(1, $this->calls['restart']);
        $this->assertSame(AgentStatus::Starting, $stopped->refresh()->status);
    }

    public function test_bulk_restart_does_not_require_quota_when_quota_exhausted(): void
    {
        $this->user->agent_quota = 1;
        $this->user->save();
        $stoppedA = $this->makeAgent(['name' => 'A']);
        $stoppedB = $this->makeAgent(['name' => 'B']);

        $test = $this->index();
        $test->set('selected', [$stoppedA->id, $stoppedB->id]);
        $test->call('restartSelected');

        $this->assertSame(2, $this->calls['restart'], 'ambos reinicios proceden sin cuota');
        $this->assertSame(AgentStatus::Starting, $stoppedA->refresh()->status);
        $this->assertSame(AgentStatus::Starting, $stoppedB->refresh()->status);
    }

    public function test_start_agent_still_refused_by_quota_after_restart_change(): void
    {
        // Control: el arranque sigue exigiendo cuota (no regresar a 6.1).
        $this->user->agent_quota = 1;
        $this->user->save();
        $stopped = $this->makeAgent(['name' => 'Parado']);

        $test = $this->index();
        $test->call('startAgent', $stopped->id);

        $this->assertSame(0, $this->calls['start']);
        $this->assertSame(AgentStatus::Stopped, $stopped->refresh()->status);
    }

    public function test_receive_agent_event_updates_live_status_in_silence(): void
    {
        $test = $this->index();

        $test->call('receiveAgentEvent', [
            'agent_id' => $this->agent->id,
            'type' => 'status.change',
            'payload' => ['status' => 'working'],
        ]);

        $this->assertSame('working', $test->get('liveStatus')[$this->agent->id]);
    }
}
