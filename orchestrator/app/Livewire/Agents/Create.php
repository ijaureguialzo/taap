<?php

namespace App\Livewire\Agents;

use App\Agents\AgentManager;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AgentTemplate;
use App\Models\Model;
use App\Support\Settings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Create extends Component
{
    public string $name = '';

    public string $description = '';

    /** Runtime elegido; null si no hay runtimes habilitados (estado vacío). */
    public ?string $runtime = null;

    public ?int $model_id = null;

    /**
     * Modelo descartado al cambiar de runtime (id): el aviso lo cita con
     * su proveedor; si el runtime vuelve a ser compatible se restaura.
     */
    public ?int $discarded_model_id = null;

    public bool $internet_enabled = false;

    public bool $auto_restart = true;

    /* Límites de recursos (agent-resource-limits 4.2) */

    public string $cpu = '';

    public string $memory = '';

    public string $system_prompt = '';

    /** Plantilla seleccionada en el picker (null = sin plantilla). */
    public ?int $template_id = null;

    /** Errores de plantilla (p. ej. runtime deshabilitado al aplicarla). */
    public ?string $templateError = null;

    /** Nombre de la plantilla usada y aplicada (flash). */
    public ?string $last_template_name = null;

    /**
     * Tipos de proveedor compatibles con el runtime elegido (ios-
     * model-runtime-compatibility 1.2, design D1): delega en el enum, la
     * unica fuente de verdad, que tambien usan los filtros y validaciones
     * de la API v1.
     *
     * @return list<string>
     */
    /** Runtimes habilitados para crear agentes (lectura fresca del ajuste).
     * @return list<string>
     */
    protected function enabledRuntimes(): array
    {
        return app(Settings::class)->enabledRuntimeIds();
    }

    /** @return list<string> */
    protected function compatibleProviderTypes(): array
    {
        if ($this->runtime === null) {
            return [];
        }

        return AgentRuntime::fromString($this->runtime)->compatibleProviderTypes();
    }

    /**
     * Carga inicial: selecciona el runtime habilitado (D4). Si el runtime
     * actual ya no es habilitado, la selección se recalcula desde el
     * registro; si no hay ninguno, la selección queda nula y los modelos se
     * omiten por completo (sin resolver un runtime vacío).
     */
    public function mount(): void
    {
        $enabled = $this->enabledRuntimes();

        if ($enabled === []) {
            $this->runtime = null;
            $this->model_id = null;
            $this->discarded_model_id = null;

            return;
        }

        if ($this->runtime === null || ! in_array($this->runtime, $enabled, true)) {
            $this->runtime = $enabled[0];
            $this->reconcileModelWithRuntime();
        }
    }

    /**
     * Al cambiar de runtime, el modelo elegido puede quedar incompatible:
     * se descarta (model_id -> null) con un aviso visible (reportado: el
     * limpiado era en silencio y el submit fallaba con un error generico
     * que no llevaba a ningun sitio). Si hay un modelo descartado y el
     * runtime nuevo vuelve a ser compatible, se restaura sin obligar al
     * usuario a re-seleccionarlo.
     */
    public function updatedRuntime(): void
    {
        $this->reconcileModelWithRuntime();
    }

    /** Comprobación de compatibilidad del modelo con el runtime actual. */
    protected function reconcileModelWithRuntime(): void
    {
        if ($this->runtime === null) {
            $this->model_id = null;
            $this->discarded_model_id = null;

            return;
        }

        $runtime = AgentRuntime::fromString($this->runtime);

        if ($this->model_id !== null) {
            $model = Model::with('provider')->find($this->model_id);
            if ($model && $model->isCompatibleWith($runtime)) {
                // Sigue compatible: un descarte previo queda resuelto.
                $this->discarded_model_id = null;
            } else {
                $this->discarded_model_id = $this->model_id;
                $this->model_id = null;
            }
        }

        if ($this->discarded_model_id !== null) {
            $discarded = Model::with('provider')->find($this->discarded_model_id);
            if ($discarded && $discarded->isCompatibleWith($runtime)) {
                $this->model_id = $this->discarded_model_id;
                $this->discarded_model_id = null;
            }
        }
    }

    /**
     * Al elegir (de nuevo) un modelo, el aviso de descarte deja de aplicar.
     */
    public function updatedModelId(): void
    {
        if ($this->model_id !== null) {
            $this->discarded_model_id = null;
        }
    }

    /**
     * Aplica una plantilla del usuario: pre-rellena runtime, modelo e
     * Internet. El usuario puede modificar/confirmar antes de crear.
     */
    public function applyTemplate(): void
    {
        $this->templateError = null;

        if ($this->template_id !== null) {
            $template = AgentTemplate::where('owner_id', Auth::id())->find($this->template_id);

            if ($template) {
                // Re-validar el runtime al aplicar (D5): un formulario abierto
                // cuando el runtime estaba habilitado no debe aplicar una
                // plantilla cuya runtime se deshabilitó después.
                if (! in_array($template->runtime, $this->enabledRuntimes(), true)) {
                    $this->templateError = __('agents.template_runtime_disabled', ['name' => $template->name]);

                    return;
                }

                $this->runtime = $template->runtime;
                $this->internet_enabled = $template->internet;

                if ($template->model_id !== null) {
                    $model = Model::with('provider')->find($template->model_id);
                    if ($model && ! $model->isEmbedding() && $model->isCompatibleWith(AgentRuntime::fromString($template->runtime))) {
                        $this->model_id = $model->id;
                        $this->discarded_model_id = null;
                    } else {
                        // El modelo no sigue siendo compatible con el runtime
                        // de la plantilla: se descarta con aviso (el submit
                        // lo valida igual).
                        $this->model_id = null;
                        $this->discarded_model_id = $template->model_id;
                    }
                } else {
                    $this->model_id = null;
                    $this->discarded_model_id = null;
                }

                // Límites: pre-rellenar desde la plantilla (modificables
                // antes de crear; se aplican al provisionar).
                $this->cpu = $template->cpu !== null ? (string) $template->cpu : '';
                $this->memory = $template->memory ?? '';

                $this->last_template_name = $template->name;
                session()->flash('success', __('agents.template_applied', ['name' => $template->name]));
            }
        }
    }

    public function submit(): void
    {
        $this->validate([
            // El nombre es libre (display puro); el slug se genera al
            // crear (unico global, estable — ver agent-slug-identity).
            'name' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'runtime' => ['required', Rule::in($this->enabledRuntimes())],
            'model_id' => ['required', 'exists:models,id', function (string $attribute, mixed $value, \Closure $fail) {
                $model = Model::with('provider')->find((int) $value);
                if (! $model) {
                    $fail(__('agents.model_incompatible_format'));

                    return;
                }
                if ($model->isEmbedding()) {
                    // Los modelos de embeddings no son seleccionables por agente.
                    $fail(__('agents.model_incompatible_embedding'));

                    return;
                }
                if (! $model->isCompatibleWith(AgentRuntime::fromString($this->runtime))) {
                    $fail(__('agents.model_incompatible_format'));
                }
            }],
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'cpu' => ['nullable', 'numeric', 'min:0', 'max:32'],
            'memory' => ['nullable', 'string', 'max:32', 'regex:/^\d+(\.\d+)?(b|k|kb|kib|m|mb|mib|g|gb|gib|t|tb)$/i'],
        ], [
            'memory.regex' => __('agents.limits_invalid_memory'),
        ]);

        $user = Auth::user();

        try {
            $agent = Agent::create([
                'name' => $this->name,
                'description' => $this->description ?: null,
                'runtime' => AgentRuntime::fromString($this->runtime),
                'model_id' => $this->model_id,
                'system_prompt' => $this->system_prompt ?: null,
                'internet_enabled' => $this->internet_enabled,
                'auto_restart' => $this->auto_restart,
                'owner_id' => $user->id,
                'status' => AgentStatus::Offline,
                'image' => config('taap.runtimes.'.$this->runtime.'.image'),
                'cpu' => $this->normalizedCpu($this->cpu),
                'memory' => $this->memory === '' ? null : $this->memory,
            ]);

            $agent->save();

            app(AgentManager::class)->provision($agent);
            app(AgentManager::class)->start($agent);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', __('agents.title').': '.$e->getMessage());

            return;
        }

        $this->redirectRoute('agents.show', $agent->refresh(), navigate: true);
    }

    /** Parsea un valor de CPU de formulario ('' → null). */
    protected function normalizedCpu(string $value): ?float
    {
        if ($value === '') {
            return null;
        }

        return round((float) $value, 2);
    }

    public function render(): View
    {
        $enabled = $this->enabledRuntimes();

        // Selección nula (sin runtimes): no se resuelve un runtime vacío;
        // la lista de modelos es vacía (D4).
        $runtime = $this->runtime !== null ? AgentRuntime::fromString($this->runtime) : null;

        $models = collect();
        if ($runtime !== null) {
            $models = Model::pickableForAgent(Model::with('provider')
                ->whereHas('provider', fn ($q) => $q->whereIn('type', $runtime->compatibleProviderTypes()))
                ->get())
                ->keyBy('id');
        }

        $discarded = $this->discarded_model_id !== null
            ? Model::with('provider')->find($this->discarded_model_id)
            : null;

        // Plantillas visibles: solo las de runtimes habilitados (D5); las
        // demás se conservan en el servicio pero no se muestran.
        $templates = AgentTemplate::where('owner_id', Auth::id())
            ->whereIn('runtime', $enabled)
            ->orderBy('name')
            ->get();

        return view('livewire.agents.create', [
            'models' => $models,
            'runtimes' => $enabled,
            'runtime' => $this->runtime,
            'templates' => $templates,
            'application_enabled' => $this->template_id !== null,
            'canCreate' => Auth::user()->canCreateAgent(),
            'discarded_model' => $discarded,
            'noRuntimeAvailable' => $enabled === [],
        ]);
    }
}
