<?php

namespace App\Livewire\Agents;

use App\Agents\AgentManager;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AgentTemplate;
use App\Models\Model;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Create extends Component
{
    public string $name = '';

    public string $description = '';

    public string $runtime = 'pi';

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
    protected function compatibleProviderTypes(): array
    {
        return AgentRuntime::fromString($this->runtime)->compatibleProviderTypes();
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
        if ($this->template_id !== null) {
            $template = AgentTemplate::where('owner_id', Auth::id())->find($this->template_id);

            if ($template) {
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
            'runtime' => ['required', Rule::in(AgentRuntime::supported())],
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
        $models = Model::pickableForAgent(Model::with('provider')
            ->whereHas('provider', fn ($q) => $q->whereIn('type', $this->compatibleProviderTypes()))
            ->get())
            ->keyBy('id');
        $discarded = $this->discarded_model_id !== null
            ? Model::with('provider')->find($this->discarded_model_id)
            : null;

        return view('livewire.agents.create', [
            'models' => $models,
            'runtimes' => AgentRuntime::supported(),
            'templates' => AgentTemplate::where('owner_id', Auth::id())->orderBy('name')->get(),
            'application_enabled' => $this->template_id !== null,
            'canCreate' => Auth::user()->canCreateAgent(),
            'discarded_model' => $discarded,
        ]);
    }
}
