<?php

namespace App\Livewire\Settings;

use App\Enums\AgentRuntime;
use App\Jobs\KnowledgeReembed;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use App\Models\UserMemoryRoom;
use App\Services\AuditLogger;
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

    /* Disponibilidad de runtimes (configure-agent-runtime-availability D3) */

    /** Ids de runtime habilitados para crear agentes (los desmarcados quedan deshabilitados).
     * @var list<string>
     */
    public array $enabledRuntimes = [];

    /* Bases de conocimiento (knowledge-bases D9) */

    public ?int $knowledgeEmbeddingModelId = null;

    public ?int $knowledgeVisionModelId = null;

    /* Sala de lectura compartida (admin) */

    public ?int $salaUserId = null;

    public ?int $salaEditId = null;

    public string $salaEditBody = '';

    public function mount(): void
    {
        $settings = app(Settings::class);
        $this->enabledRuntimes = $settings->enabledRuntimeIds();
        $this->modeloCuratorId = $settings->curatorModelId();
        $this->knowledgeEmbeddingModelId = $settings->embeddingModelId();
        $this->knowledgeVisionModelId = $settings->visionModelId();

        $firstRoom = UserMemoryRoom::query()->orderBy('id')->first();
        if ($firstRoom) {
            $this->salaUserId = $firstRoom->user_id;
        }
    }

    /** Guarda el modelo del curador + los dos ajustes de bases de conocimiento. */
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

        // Ajustes de bases de conocimiento (knowledge-bases D9): validados
        // con el mismo criterio que el modelo de curador.
        $settings = app(Settings::class);

        $embeddingError = $settings->validateEmbeddingModel($this->knowledgeEmbeddingModelId);
        if ($embeddingError !== null) {
            $this->addError('knowledgeEmbeddingModelId', __('settings.knowledge_embedding_invalid'));

            return;
        }

        $visionError = $settings->validateVisionModel($this->knowledgeVisionModelId);
        if ($visionError !== null) {
            $this->addError('knowledgeVisionModelId', __('settings.knowledge_vision_invalid'));

            return;
        }

        $oldEmbedding = $settings->embeddingModelId();
        $oldVision = $settings->visionModelId();

        app(Settings::class)->setCuratorModelId($this->modeloCuratorId);
        $settings->setEmbeddingModelId($this->knowledgeEmbeddingModelId);
        $settings->setVisionModelId($this->knowledgeVisionModelId);

        // Auditoría de los cambios de ajustes de bases de conocimiento.
        $user = Auth::user();
        if ($user) {
            if ($oldEmbedding !== $this->knowledgeEmbeddingModelId) {
                app(AuditLogger::class)->log($user, 'knowledge.embedding_model_changed', 'settings', 'knowledge.embedding_model', [
                    'from' => $oldEmbedding,
                    'to' => $this->knowledgeEmbeddingModelId,
                ]);
            }
            if ($oldVision !== $this->knowledgeVisionModelId) {
                app(AuditLogger::class)->log($user, 'knowledge.vision_model_changed', 'settings', 'knowledge.vision_model', [
                    'from' => $oldVision,
                    'to' => $this->knowledgeVisionModelId,
                ]);
            }
        }

        // El cambio del modelo de embeddings invalida los vectores: encolar
        // el re-embedding (KnowledgeReembed corre en la cola).
        if ($this->knowledgeEmbeddingModelId !== null && $oldEmbedding !== $this->knowledgeEmbeddingModelId) {
            KnowledgeReembed::dispatch();
        }

        session()->flash('success', __('settings.system_saved'));
    }

    /**
     * Guarda la disponibilidad de runtimes para creación (D3): acción de
     * guardado PROPIA de la tarjeta de runtimes, independiente del guardado
     * del curador y de las bases de conocimiento (que no debe quedar
     * bloqueada por ellos ni disparar re-embedding). Acepta arrays vacíos
     * (todos deshabilitados) y rechaza identificadores ajenos al registro.
     */
    public function guardarRuntimes(): void
    {
        // La ruta la protege role:admin, pero el endpoint de Livewire puede
        // llamar la acción directa: se rechaza también aquí.
        if (! Auth::user()?->isAdmin()) {
            abort(403);
        }

        $supported = AgentRuntime::supported();

        $this->validate([
            'enabledRuntimes' => ['array'],
        ], [
            'enabledRuntimes.array' => __('settings.runtime_invalid'),
        ]);

        $invalid = array_diff($this->enabledRuntimes, $supported);
        if ($invalid !== []) {
            $this->addError('enabledRuntimes', __('settings.runtime_invalid'));

            return;
        }

        // Selección vacía = todos deshabilitados (D3); el resto se deriva.
        $this->enabledRuntimes = array_values(array_unique($this->enabledRuntimes));
        $disabled = array_values(array_diff($supported, $this->enabledRuntimes));
        app(Settings::class)->setDisabledRuntimeIds($disabled);

        $this->enabledRuntimes = app(Settings::class)->enabledRuntimeIds();

        session()->flash('success', __('settings.runtimes_saved'));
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

        // Selectors de bases de conocimiento (knowledge-bases D9):
        // embeddings = solo openai-compatible + capability embedding;
        // visión = solo models con capability vision.
        $embeddingModels = $models->filter(
            fn (Model $m) => $m->isEmbedding()
                && in_array($m->provider?->type, ModelProvider::OPENAI_COMPATIBLE_TYPES, true)
        )->values();
        $visionModels = $models->filter(
            fn (Model $m) => in_array('vision', $m->capabilityList(), true)
        )->values();

        $usersWithRooms = User::query()
            ->whereHas('memoryRooms')
            ->withCount('memoryRooms')
            ->orderBy('name')
            ->get();

        $supportedRuntimes = AgentRuntime::supported();

        $rows = $this->salaUserId
            ? UserMemoryRoom::with('entryAgent')
                ->where('user_id', $this->salaUserId)
                ->orderBy('id')
                ->get()
            : collect();

        return view('livewire.settings.index', [
            'supportedRuntimes' => $supportedRuntimes,
            'models' => $models,
            'embeddingModels' => $embeddingModels,
            'visionModels' => $visionModels,
            'usersWithRooms' => $usersWithRooms,
            'salaRows' => $rows,
            'selectedRooms' => $this->salaUserId
                ? $usersWithRooms->firstWhere('id', $this->salaUserId)
                : null,
        ]);
    }
}
