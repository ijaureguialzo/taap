<?php

namespace App\Livewire\Agents;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Agents\Timeline;
use App\Enums\AgentStatus;
use App\Enums\FsMountMode;
use App\Jobs\BridgeApplyConfig;
use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\Model;
use App\Models\User;
use App\Services\AgentLogs;
use App\Services\ApprovalGrantService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class Detail extends Component
{
    public Agent $agent;

    public string $system_prompt = '';

    public bool $internet_enabled = false;

    public ?int $model_id = null;

    /** Estado en vivo (canal Reverb) para el badge del header. */
    public ?string $liveStatus = null;

    /* Visor de logs del agente (agent-log-viewer) */

    /** Visibilidad del visor de logs (solo se carga al pedirlo). */
    public bool $showLogs = false;

    public int $logsTail = 200;

    public string $logsOutput = '';

    public string $logsStatus = 'ok';

    /** @var Collection<int, AgentApprovalGrant> */
    public $grants;

    public function toggleLogs(): void
    {
        $this->showLogs = ! $this->showLogs;

        if ($this->showLogs) {
            $this->refreshLogs();
        }
    }

    public function refreshLogs(): void
    {
        $result = app(AgentLogs::class)->tail($this->agent, $this->logsTail);
        $this->logsStatus = $result['status'];
        $this->logsOutput = implode("\n", $result['lines']);
    }

    public function setLogsTail(int $tail): void
    {
        if (in_array($tail, [50, 200, 500], true)) {
            $this->logsTail = $tail;
            if ($this->showLogs) {
                $this->refreshLogs();
            }
        }
    }

    public function mount(Agent $agent): void
    {
        $user = Auth::user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404);
        }

        $this->agent = $agent;
        $this->system_prompt = (string) $agent->system_prompt;
        $this->internet_enabled = $agent->internet_enabled;
        $this->model_id = $agent->model_id;
        $this->liveStatus = $agent->status->value;
        $this->refreshGrants();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function agentEvent(array $payload): void
    {
        if (($payload['agent_id'] ?? null) != $this->agent->id) {
            return;
        }
        if ($payload['type'] === 'status.change') {
            $this->liveStatus = $payload['payload']['status'] ?? $this->liveStatus;
        }
    }

    public function lifecycle(string $action): void
    {
        $manager = app(AgentManager::class);

        try {
            $this->agent = match ($action) {
                'start' => $manager->start($this->agent),
                'stop' => $manager->stop($this->agent),
                'restart' => $manager->restart($this->agent),
                default => $this->agent,
            };
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        }

        $this->agent->refresh();
        $this->liveStatus = $this->agent->status->value;
    }

    /**
     * Guarda modelo/prompt/Internet del panel simple. Los sitios, el
     * auto-restart y las carpetas viven en la vista avanzada.
     */
    public function saveConfig(): void
    {
        $this->validate([
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'model_id' => ['nullable', 'exists:models,id'],
        ]);

        // Cambio que afecta a la config renderizada o al spec del contenedor
        // (modelo, prompt): el agente se aplica vía BridgeApplyConfig sin
        // perder la sesion. internet_enabled no reinicia (EgressSync).
        $configChanged = $this->agent->system_prompt !== ($this->system_prompt ?: null)
            || $this->agent->model_id !== ($this->model_id ?? null);

        $agent = $this->agent;
        $agent->system_prompt = $this->system_prompt ?: null;
        if (($this->model_id ?? 0) > 0) {
            $agent->model_id = $this->model_id;
        }
        $agent->internet_enabled = $this->internet_enabled;
        $agent->save();

        if ($configChanged) {
            BridgeApplyConfig::dispatch($this->agent->id);
        }

        // Reconfigurar el egress: no hace falta recrear el contenedor.
        app(EgressSync::class)->sync();

        session()->flash('success', __('actions.save'));
    }

    /**
     * Notacion de la vista para una ruta canonica (Formato de rutas Unix):
     * el propietario la ve relativa a su home; el admin, relativa a la
     * raiz fisica. El prefijo /fs del punto de montaje del agente es
     * interno del contenedor y no se muestra.
     */
    /**
     * Revoca un grant (comando exacto) del agente vía ApprovalGrantService
     * (BD + fichero derivado + auditoría) y refresca la lista.
     */
    public function revokeGrant(int $grantId): void
    {
        $user = Auth::user();
        $grant = AgentApprovalGrant::where('agent_id', $this->agent->id)
            ->whereKey($grantId)
            ->first();

        if ($grant === null) {
            return;
        }

        app(ApprovalGrantService::class)->revoke($this->agent, $grant->grant_key, $user);
        $this->refreshGrants();
        session()->flash('success', __('agents.grants_revoked'));
    }

    /** Refresca los grants visibles (post-revocación / post-mount). */
    protected function refreshGrants(): void
    {
        $this->grants = app(ApprovalGrantService::class)->grantsFor($this->agent)->values();
    }

    protected function fsDisplayPath(User $user, string $path, string $ownerHome): string
    {
        if ($user->isAdmin()) {
            return $path;
        }

        if ($path === $ownerHome) {
            return '/';
        }

        if (str_starts_with($path, $ownerHome.'/')) {
            return substr($path, strlen($ownerHome));
        }

        // Externa: ruta completa (la vista la marca como externa).
        return $path;
    }

    public function render(): View
    {
        $user = Auth::user();
        $canManage = $user->isAdmin() || $user->id === $this->agent->owner_id;

        $status = $this->agent->status;
        if ($this->liveStatus) {
            try {
                $status = AgentStatus::fromString($this->liveStatus);
            } catch (\Throwable) {
                // valor desconocido: mantener el de BD
            }
        }

        // Modelos compatibles con el runtime del agente (spec
        // model-management: los de formato incompatible quedan fuera).
        $types = [];
        $formats = $this->agent->runtime->modelFormats();
        if (in_array('anthropic', $formats, true)) {
            $types[] = 'anthropic';
        }
        if (in_array('openai', $formats, true) || $formats === []) {
            $types = array_merge(['openai', 'other'], $types);
        }
        $models = Model::with('provider')
            ->whereHas('provider', fn ($q) => $q->whereIn('type', $types))
            ->get()
            ->keyBy('id');
        // El modelo actual se mantiene en la lista aunque haya cambiado de
        // formato (que se vea lo que usa el agente).
        if ($this->agent->model && ! $models->has($this->agent->model->id)) {
            $this->agent->model->loadMissing('provider');
            $models[$this->agent->model->id] = $this->agent->model;
        }

        // 7.2: lineas de tiempo (ventanas de trabajo, design D6).
        $windows = app(Timeline::class)->windows($this->agent->id);

        // Carpetas del FS compartido (7.1): canonicas desde la raiz /fs;
        // "externa" = fuera de la home del propietario del agente. Solo
        // lectura en el panel simple (la edicion vive en la vista avanzada).
        $owner = $this->agent->owner;
        $home = '/'.((string) $owner->fs_slug);
        $fsMounts = $this->agent->fsMounts()
            ->orderBy('path')
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'path' => $m->path,
                'display' => $this->fsDisplayPath($user, (string) $m->path, $home),
                'mode' => $m->mode instanceof FsMountMode ? $m->mode->value : (string) $m->mode,
                'external' => ! ($m->path === $home || str_starts_with($m->path, $home.'/')),
            ])
            ->values()
            ->all();

        // Capacidades declaradas en el registro, por grupo (design D12)
        $capabilities = ['format' => [], 'session' => null, 'apply' => null];
        foreach ($this->agent->runtime->capabilities() as $cap) {
            $group = match ($cap) {
                'openai', 'anthropic' => 'format',
                'native', 'turn' => 'session',
                'restart', 'next-turn' => 'apply',
                default => null,
            };
            if ($group === null) {
                continue;
            }
            if ($group === 'format') {
                $capabilities['format'][] = $cap; // runtimes duales declaran los dos
            } else {
                $capabilities[$group] = $cap;
            }
        }
        $capabilities['format'] = $capabilities['format'] === [] ? null : $capabilities['format'];

        // Límites de recursos (agent-resource-limits 4.3): «CPU n · MEM X»
        // (o «—» si el agente no tiene límites).
        $agent = $this->agent;
        if ($agent->cpu === null && $agent->memory === null) {
            $limitsLabel = '—';
        } else {
            $parts = [];
            if ($agent->cpu !== null) {
                // (string) cast keeps the dot decimal mark («CPU 2.5»).
                $parts[] = 'CPU '.(string) round((float) $agent->cpu, 2);
            }
            if ($agent->memory !== null) {
                $parts[] = 'MEM '.$agent->memory;
            }
            $limitsLabel = implode(' · ', $parts);
        }

        return view('livewire.agents.detail', [
            'status' => $status,
            'canManage' => $canManage,
            'limitsLabel' => $limitsLabel,
            'grants' => $this->grants,
            'models' => $models,
            'windows' => $windows,
            'capabilities' => $capabilities,
            'fsMounts' => $fsMounts,
            'logsOutput' => $this->showLogs ? $this->logsOutput : '',
            'logsStatus' => $this->logsStatus,
            'showLogs' => $this->showLogs,
            'logsTail' => $this->logsTail,
        ]);
    }
}
