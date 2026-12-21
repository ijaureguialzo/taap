<?php

namespace Tests\Unit;

use App\Enums\AgentRuntime;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Disponibilidad de runtimes (configure-agent-runtime-availability,
 * design D1/D2): Settings persiste la lista JSON de runtimes desactivados
 * y calcula los habilitados como el registro menos los desactivados. La
 * lectura es defensiva (clave ausente, JSON inválido o valores desconocidos
 * nunca ocultan runtimes válidos); un runtime nuevo del registro queda
 * habilitado por defecto aunque la selección ya estuviera guardada.
 */
class RuntimeAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function settings(): Settings
    {
        return app(Settings::class);
    }

    public function test_missing_key_means_all_runtimes_enabled(): void
    {
        $this->assertSame([], $this->settings()->disabledRuntimeIds());
        $this->assertSame(AgentRuntime::supported(), $this->settings()->enabledRuntimeIds());
    }

    public function test_partial_selection_is_persisted_and_read_back(): void
    {
        $this->settings()->setDisabledRuntimeIds(['pi', 'claude']);

        $this->assertSame(['pi', 'claude'], $this->settings()->disabledRuntimeIds());
        $this->assertSame(
            ['hermes', 'codex', 'opencode'],
            $this->settings()->enabledRuntimeIds(),
            'orden de registro menos los desactivados'
        );
    }

    public function test_empty_selection_enables_every_runtime(): void
    {
        // Selección parcial primero, para comprobar que vaciarla la desvanece.
        $this->settings()->setDisabledRuntimeIds(['pi']);
        $this->settings()->setDisabledRuntimeIds([]);

        $this->assertSame([], $this->settings()->disabledRuntimeIds());
        $this->assertSame(AgentRuntime::supported(), $this->settings()->enabledRuntimeIds());
    }

    public function test_all_runtimes_disabled_enables_none(): void
    {
        $this->settings()->setDisabledRuntimeIds(AgentRuntime::supported());

        $this->assertSame(AgentRuntime::supported(), $this->settings()->disabledRuntimeIds());
        $this->assertSame([], $this->settings()->enabledRuntimeIds());
    }

    public function test_invalid_json_is_ignored_and_all_runtimes_stay_enabled(): void
    {
        $this->settings()->set(Settings::DISABLED_RUNTIMES_KEY, 'esto-no-es-json');

        $this->assertSame([], $this->settings()->disabledRuntimeIds());
        $this->assertSame(AgentRuntime::supported(), $this->settings()->enabledRuntimeIds());
    }

    public function test_non_list_json_is_ignored_and_all_runtimes_stay_enabled(): void
    {
        $this->settings()->set(Settings::DISABLED_RUNTIMES_KEY, json_encode(['pi' => true]));

        $this->assertSame([], $this->settings()->disabledRuntimeIds());
        $this->assertSame(AgentRuntime::supported(), $this->settings()->enabledRuntimeIds());
    }

    public function test_unknown_ids_are_ignored_and_never_hide_valid_runtimes(): void
    {
        $this->settings()->set(Settings::DISABLED_RUNTIMES_KEY, json_encode(['pi', 'no-existe-runtime', 42, 'codex']));

        $this->assertSame(['pi', 'codex'], $this->settings()->disabledRuntimeIds());
        $this->assertSame(['hermes', 'claude', 'opencode'], $this->settings()->enabledRuntimeIds());
    }

    public function test_setter_ignores_ids_outside_the_registry(): void
    {
        $this->settings()->setDisabledRuntimeIds(['pi', 'fantasma']);

        $this->assertSame(['pi'], $this->settings()->disabledRuntimeIds());
        $this->assertSame(['hermes', 'claude', 'codex', 'opencode'], $this->settings()->enabledRuntimeIds());
    }

    public function test_new_runtime_added_to_the_registry_is_enabled_by_default(): void
    {
        // Selección guardada antes de que existiera el runtime.
        $supported = [...AgentRuntime::supported(), 'future-runtime'];
        $this->settings()->setDisabledRuntimeIds(['pi'], $supported);

        // Lectura con el registro extendido: el runtime nuevo está habilitado.
        $this->assertSame(
            ['hermes', 'claude', 'codex', 'opencode', 'future-runtime'],
            $this->settings()->enabledRuntimeIds($supported)
        );
    }

    public function test_stored_value_for_an_unknown_runtime_never_hides_valid_ones(): void
    {
        // Una versión más nueva pudo guardar un runtime retirado o aún no
        // conocido; la lectura defensiva lo ignora sin bloquear a los válidos.
        $supported = [...AgentRuntime::supported(), 'future-runtime'];
        $this->settings()->set(Settings::DISABLED_RUNTIMES_KEY, json_encode(['pi', 'future-runtime']));

        $this->assertSame(['pi', 'future-runtime'], $this->settings()->disabledRuntimeIds($supported));

        $this->assertSame(['hermes', 'claude', 'codex', 'opencode'], $this->settings()->enabledRuntimeIds());
    }
}
