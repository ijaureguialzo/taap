<?php

namespace App\Livewire\Agents;

use App\Agents\AgentManager;
use App\Agents\QuotaExceededException;
use App\Models\Agent;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    /** @var array<int> */
    public array $selected = [];

    /**
     * Estado en vivo por agente (actualizado por el canal Reverb).
     *
     * @var array<int, string>
     */
    public array $liveStatus = [];

    public function updatedSearch(): void
    {
        $this->resetPage();

        // Poda la selección a los ids que siguen apareciendo con el filtro.
        $visibleIds = $this->filteredQuery()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->selected = array_values(array_intersect($this->selected, $visibleIds));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function receiveAgentEvent(array $payload): void
    {
        $id = $payload['agent_id'] ?? null;
        $type = $payload['type'] ?? null;

        if ($type === 'status.change' && $id !== null && ! empty($payload['payload']['status'])) {
            $this->liveStatus[(int) $id] = (string) $payload['payload']['status'];
        }
    }

    /* ==================== selección ==================== */

    public function toggleSelect(int $id): void
    {
        $agent = $this->scopedAgentsQuery()->whereKey($id)->first();
        if (! $agent) {
            return;
        }

        $idx = array_search($id, $this->selected, true);
        if ($idx === false) {
            $this->selected[] = $id;
        } else {
            unset($this->selected[$idx]);
            $this->selected = array_values($this->selected);
        }
    }

    public function toggleSelectAll(): void
    {
        $visibleIds = $this->filteredQuery()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $allSelected = $visibleIds !== []
            && count(array_intersect($visibleIds, $this->selected)) === count($visibleIds);

        if ($allSelected) {
            $this->selected = array_values(array_diff($this->selected, $visibleIds));
        } else {
            foreach ($visibleIds as $id) {
                if (! in_array($id, $this->selected, true)) {
                    $this->selected[] = $id;
                }
            }
        }
    }

    /* ==================== operaciones por fila ==================== */

    public function startAgent(int $id): void
    {
        $agent = $this->scopedAgentsQuery()->whereKey($id)->first();
        if (! $agent) {
            return;
        }

        $manager = app(AgentManager::class);

        if (! $agent->status->isRunning()) {
            try {
                $manager->assertQuota(Auth::user());
            } catch (QuotaExceededException $e) {
                session()->flash('error', $e->getMessage());

                return;
            }
        }

        try {
            $agent = $manager->start($agent);
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        } finally {
            $this->markRow($agent->refresh());
        }
    }

    public function stopAgent(int $id): void
    {
        $agent = $this->scopedAgentsQuery()->whereKey($id)->first();
        if (! $agent) {
            return;
        }

        try {
            $agent = app(AgentManager::class)->stop($agent);
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        } finally {
            $this->markRow($agent->refresh());
        }
    }

    public function restartAgent(int $id): void
    {
        $agent = $this->scopedAgentsQuery()->whereKey($id)->first();
        if (! $agent) {
            return;
        }

        // El reinicio NO exige cuota (ni si el agente está detenido):
        // igual que la parada (spec agent-lifecycle, "Restart does not
        // require quota"). Solo los arranques la exigen.
        $manager = app(AgentManager::class);

        try {
            $agent = $manager->restart($agent);
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        } finally {
            $this->markRow($agent->refresh());
        }
    }

    /* ==================== operaciones de borrado ==================== */

    /**
     * Borrado por fila: solo agentes dentro del alcance del servidor.
     * La consulta con alcance es la autorización real (los ids del navegador
     * no lo son); un agente ajeno se ignora sin invocar la terminación.
     */
    public function deleteAgent(int $id): void
    {
        $agent = $this->scopedAgentsQuery()->whereKey($id)->first();
        if (! $agent) {
            return;
        }

        try {
            $this->destroyAgent($agent, Auth::user());
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->removeDeletedAgent($agent->id);
        session()->flash('success', __('agents.agent_deleted', ['name' => $agent->name]));
        $this->resetPage();
    }

    /**
     * Borrado masivo con mejor esfuerzo: cada agente pasa por el helper
     * (terminación + soft delete + auditoría admin). Un fallo no detiene el
     * lote; los fallidos se conservan en la selección para reintentar.
     */
    public function deleteSelected(): void
    {
        $user = Auth::user();
        $deleted = 0;
        $failed = 0;

        foreach ($this->selectedAgents() as $agent) {
            try {
                $this->destroyAgent($agent, $user);
                $this->removeDeletedAgent($agent->id);
                $deleted++;
            } catch (\Throwable $e) {
                report($e);
                session()->flash('error', $e->getMessage());
                $failed++;
            }
        }

        if ($deleted > 0) {
            $this->resetPage();
        }

        session()->flash('success', __('agents.bulk_delete_result', ['deleted' => $deleted, 'failed' => $failed]));
    }

    /**
     * Reproduce la semántica vigente de borrado (Settings, API destroy):
     * primero terminación de recursos, después una transacción con soft
     * delete y auditoría (solo admin). Sin transacción global: Docker y el
     * sistema de archivos no participan en ella.
     */
    protected function destroyAgent(Agent $agent, User $user): void
    {
        $agentName = $agent->name;
        $agentId = $agent->id;

        app(AgentManager::class)->terminate($agent);

        DB::transaction(function () use ($user, $agent, $agentId, $agentName) {
            $agent->delete(); // soft delete (la fila)

            if ($user->isAdmin()) {
                app(AuditLogger::class)->log($user, 'agent.destroyed', 'agent', (string) $agentId, ['name' => $agentName]);
            }
        });
    }

    /* ==================== operaciones masivas ==================== */

    public function startSelected(): void
    {
        $user = Auth::user();
        $manager = app(AgentManager::class);
        $started = 0;
        $skipped = 0;

        foreach ($this->selectedAgents() as $agent) {
            if ($agent->status->isRunning()) {
                continue;
            }

            try {
                $manager->assertQuota($user);
            } catch (QuotaExceededException) {
                $skipped++;

                continue;
            }

            try {
                $agent = $manager->start($agent);
                $started++;
            } catch (\Throwable $e) {
                report($e);
                session()->flash('error', $e->getMessage());
                $skipped++;
            } finally {
                $this->markRow($agent->refresh());
            }
        }

        session()->flash('success', __('agents.bulk_result', ['started' => $started, 'skipped' => $skipped]));
    }

    public function stopSelected(): void
    {
        $manager = app(AgentManager::class);
        $stopped = 0;

        foreach ($this->selectedAgents() as $agent) {
            if (! $agent->status->isRunning()) {
                continue;
            }

            try {
                $agent = $manager->stop($agent);
                $stopped++;
            } catch (\Throwable $e) {
                report($e);
                session()->flash('error', $e->getMessage());
            } finally {
                $this->markRow($agent->refresh());
            }
        }

        session()->flash('success', __('agents.bulk_result', ['started' => $stopped, 'skipped' => 0]));
    }

    public function restartSelected(): void
    {
        $manager = app(AgentManager::class);
        $restarted = 0;
        $skipped = 0;

        foreach ($this->selectedAgents() as $agent) {
            if (! $agent->container_name) {
                continue;
            }

            // El reinicio NO exige cuota (fila y masivo, igual que parada):
            // solo los arranques la exigen.
            try {
                $agent = $manager->restart($agent);
                $restarted++;
            } catch (\Throwable $e) {
                report($e);
                session()->flash('error', $e->getMessage());
                $skipped++;
            } finally {
                $this->markRow($agent->refresh());
            }
        }

        session()->flash('success', __('agents.bulk_result', ['started' => $restarted, 'skipped' => $skipped]));
    }

    /* ==================== render ==================== */

    public function render(): View
    {
        $user = Auth::user();

        $agents = $this->filteredQuery()
            ->with(['model', 'model.provider', 'owner'])
            ->withCount('messages')
            ->latest('id')
            ->paginate(15)
            ->appends(request()->except('page'));

        $visibleCount = (int) $this->filteredQuery()->count();

        return view('livewire.agents.index', [
            'agents' => $agents,
            'canCreate' => $user->canCreateAgent(),
            'selectedCount' => count($this->selected),
            'visibleCount' => $visibleCount,
            'allSelected' => $visibleCount > 0 && count($this->selected) >= $visibleCount,
            'indeterminate' => count($this->selected) > 0 && count($this->selected) < $visibleCount,
        ]);
    }

    /* ==================== internos ==================== */

    /**
     * Alcance del usuario (admin: todos; no admin: solo los suyos), más el filtro.
     *
     * @return Builder<Agent>
     */
    protected function filteredQuery()
    {
        $user = Auth::user();

        return Agent::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('owner_id', $user->id))
            ->when($this->search !== '', function ($q) {
                $q->where(function ($q) {
                    $q->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('description', 'like', '%'.$this->search.'%');
                });
            });
    }

    /**
     * Alcance del usuario sin el filtro (para las operaciones masivas).
     *
     * @return Builder<Agent>
     */
    protected function scopedAgentsQuery()
    {
        $user = Auth::user();

        return Agent::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->where('owner_id', $user->id));
    }

    /**
     * Agentes seleccionados validados contra el alcance de la lista.
     *
     * @return Collection<int, Agent>
     */
    protected function selectedAgents()
    {
        return $this->scopedAgentsQuery()
            ->whereIn('id', $this->selected)
            ->get();
    }

    /**
     * Refleja en la fila el estado real tras la acción (botón/badge).
     */
    protected function markRow(Agent $agent): void
    {
        $this->liveStatus[$agent->id] = $agent->status->value;
    }

    /**
     * Retira un agente eliminado de la selección y del estado en vivo.
     */
    protected function removeDeletedAgent(int $id): void
    {
        $this->selected = array_values(array_diff($this->selected, [$id]));
        unset($this->liveStatus[$id]);
    }
}
