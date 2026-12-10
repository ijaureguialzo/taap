<?php

namespace App\Livewire\Settings;

use App\Models\Model;
use App\Services\AuditLogger;
use App\Models\User;
use App\Models\UserMemoryRoom;
use App\Support\Settings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Ajustes del sistema (agent-memory-and-communication 3.2, design D7).
 * Página admin para ajustes generales del sistema: en esta versión configura
 * el modelo del curador entre turnos y permite al admin ver/editar la sala de
 * lectura compartida de cualquier usuario.
 */
class Index extends Component
{
    public ?int $modeloCuratorId = null;

    /* Sala de lectura compartida (admin) */

    public ?int $salaUserId = null;

    public ?int $salaEditId = null;

    public string $salaEditBody = '';

    public function mount(): void
    {
        $settings = app(Settings::class);
        $this->modeloCuratorId = $settings->curatorModelId();

        $firstRoom = UserMemoryRoom::query()->orderBy('id')->first();
        if ($firstRoom) {
            $this->salaUserId = $firstRoom->user_id;
        }
    }

    /** Guarda el modelo del curador (validado contra el registro). */
    public function guardar(): void
    {
        $this->validate([
            'modeloCuratorId' => ['nullable', 'integer', 'exists:models,id'],
        ], [
            'modeloCuratorId.exists' => __('settings.model_invalid'),
            'modeloCuratorId.integer' => __('settings.model_invalid'),
        ]);

        $model = $this->modeloCuratorId ? Model::with('provider')->find($this->modeloCuratorId) : null;

        if ($model && (! $model->provider || $model->provider->status === 'error')) {
            // Proveedor ausente o no disponible: el modelo no se puede usar.
            $this->addError('modeloCuratorId', __('settings.model_invalid'));

            return;
        }

        app(Settings::class)->setCuratorModelId($this->modeloCuratorId);
        session()->flash('success', __('settings.system_saved'));
    }

    /** Cambia el usuario cuyos recuerdos compartidos se muestran. */
    public function salaSeleccionarUsuario(int $userId): void
    {
        $this->salaUserId = $userId;
        $this->salaEditId = null;
        $this->salaEditBody = '';
    }

    public function abrirEdicionSala(int $id): void
    {
        $row = UserMemoryRoom::with('entryAgent')->whereKey($id)->first();
        if (! $row) {
            return;
        }

        $this->salaEditId = $row->id;
        $this->salaEditBody = (string) $row->entry_body;
    }

    public function cancelarEdicionSala(): void
    {
        $this->salaEditId = null;
        $this->salaEditBody = '';
    }

    public function guardarEdicionSala(): void
    {
        if ($this->salaEditId === null) {
            return;
        }

        $body = trim($this->salaEditBody);
        if ($body === '') {
            $this->addError('salaEditBody', __('settings.room_required'));

            return;
        }

        $row = UserMemoryRoom::whereKey($this->salaEditId)->first();
        if (! $row) {
            $this->cancelarEdicionSala();

            return;
        }

        $row->update(['entry_body' => $body]);

        $user = Auth::user();
        if ($user) {
            app(AuditLogger::class)->log($user, 'room.edited', 'room', (string) $row->id, [
                'agent_id' => $row->entry_agent_id,
            ]);
        }

        $this->cancelarEdicionSala();
        session()->flash('success', __('settings.room_saved'));
    }

    public function borrarFilaSala(int $id): void
    {
        $row = UserMemoryRoom::whereKey($id)->first();
        if (! $row) {
            return;
        }

        $row->delete();

        $user = Auth::user();
        if ($user) {
            app(AuditLogger::class)->log($user, 'room.deleted', 'room', (string) $id, [
                'agent_id' => $row->entry_agent_id,
            ]);
        }

        if ($this->salaEditId === $id) {
            $this->cancelarEdicionSala();
        }
        session()->flash('success', __('settings.room_deleted'));
    }

    public function render(): View
    {
        $models = Model::with('provider')->orderBy('name')->get();

        $usersWithRooms = User::query()
            ->whereHas('memoryRooms')
            ->withCount('memoryRooms')
            ->orderBy('name')
            ->get();

        $rows = $this->salaUserId
            ? UserMemoryRoom::with('entryAgent')
                ->where('user_id', $this->salaUserId)
                ->orderBy('id')
                ->get()
            : collect();

        return view('livewire.settings.index', [
            'models' => $models,
            'usersWithRooms' => $usersWithRooms,
            'salaRows' => $rows,
            'selectedRooms' => $this->salaUserId
                ? $usersWithRooms->firstWhere('id', $this->salaUserId)
                : null,
        ]);
    }
}
