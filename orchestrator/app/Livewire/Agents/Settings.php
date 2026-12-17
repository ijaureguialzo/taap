<?php

namespace App\Livewire\Agents;

use App\Agents\AgentManager;
use App\Agents\EgressSync;
use App\Enums\FsMountMode;
use App\Jobs\BridgeApplyConfig;
use App\Models\Agent;
use App\Models\AgentMemory;
use App\Models\KnowledgeBase;
use App\Models\Model;
use App\Models\User;
use App\Models\UserMemoryRoom;
use App\Services\AuditLogger;
use App\Services\FileSystemException;
use App\Services\FilesystemService;
use App\Support\AllowedSites;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class Settings extends Component
{
    public Agent $agent;

    public string $system_prompt = '';

    public bool $internet_enabled = false;

    public string $allowed_sites_text = '';

    public bool $auto_restart = false;

    public ?int $model_id = null;

    /* Límites de recursos (agent-resource-limits 4.1) */

    public string $cpu = '';

    public string $memory = '';

    /* Memoria (agent-memory-and-communication 2.1) */

    public string $memoriaBusqueda = '';

    public string $memoriaNueva = '';

    public ?int $memoriaEditId = null;

    public string $memoriaEditBody = '';

    /* Carpetas del FS compartido (shared-filesystem 7.1) */

    /** Directorio que muestra el picker (notacion virtual del sujeto). */
    public string $fsBrowse = '/';

    /** Ruta a añadir (virtual del sujeto: el propietario navega desde su home). */
    public ?string $newFsPath = null;

    public string $newFsMode = 'read_write';

    /** @var list<array{name: string, type: string, size: int, mtime: string}> */
    public array $fsEntries = [];

    public ?string $fsError = null;

    public function mount(Agent $agent): void
    {
        $user = Auth::user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404);
        }

        $this->agent = $agent;
        $this->system_prompt = (string) $agent->system_prompt;
        $this->internet_enabled = $agent->internet_enabled;
        $this->allowed_sites_text = implode("\n", $agent->allowedSites());
        $this->auto_restart = $agent->auto_restart;
        $this->model_id = $agent->model_id;
        $this->cpu = $agent->cpu !== null ? (string) $agent->cpu : '';
        $this->memory = $agent->memory ?? '';
        $this->fsRefreshBrowse();
    }

    public function saveConfig(): void
    {
        $this->validate([
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'model_id' => ['nullable', 'exists:models,id'],
            'cpu' => ['nullable', 'numeric', 'min:0', 'max:32'],
            'memory' => ['nullable', 'string', 'max:32', 'regex:/^\d+(\.\d+)?(b|k|kb|kib|m|mb|mib|g|gb|gib|t|tb)$/i'],
        ], [
            'memory.regex' => __('agents.limits_invalid_memory'),
        ]);

        if (! empty($this->model_id)) {
            $model = Model::with('provider')->find($this->model_id);
            if ($model && ($model->isEmbedding() || ! $model->isCompatibleWith($this->agent->runtime))) {
                $this->addError('model_id', __('agents.model_incompatible_format'));

                return;
            }
        }

        // Allowlist de sitios por agente (per-agent-egress-allowlist):
        // normalizada y validada con la misma regla que la API.
        $sitesResult = AllowedSites::validate($this->allowed_sites_text);
        if ($sitesResult['errors'] !== []) {
            $this->addError('allowed_sites_text', implode(' ', $sitesResult['errors']));

            return;
        }
        $newSites = $sitesResult['sites'];
        $oldSites = $this->agent->allowedSites();

        // Límites de recursos (agent-resource-limits): spec inmutable post-create.
        // Se aplican igual que auto_restart, vía BridgeApplyConfig → applyConfig →
        // restart() → needsMountRecreate (recreación con los nuevos límites).
        $limitsChanged = $this->normalizedCpu($this->cpu) !== $this->normalizedCpu($this->agent->cpu)
            || $this->memory !== ($this->agent->memory ?? '');

        // Cambio que afecta a la config renderizada o al spec del contenedor
        // (modelo, prompt, auto_restart, límites): el agente se aplica vía
        // BridgeApplyConfig. internet_enabled/allowed_sites/working_dir no
        // reinician (EgressSync).
        $configChanged = $this->agent->system_prompt !== ($this->system_prompt ?: null)
            || $this->agent->model_id !== ($this->model_id ?? null)
            || $this->agent->auto_restart !== $this->auto_restart
            || $limitsChanged;

        $sitesChanged = $oldSites !== $newSites;
        $user = Auth::user();

        DB::transaction(function () use ($newSites, $oldSites, $sitesChanged, $user) {
            $agent = $this->agent;
            $agent->system_prompt = $this->system_prompt ?: null;
            $agent->auto_restart = $this->auto_restart;
            $agent->cpu = $this->normalizedCpu($this->cpu);
            $agent->memory = $this->memory === '' ? null : $this->memory;
            if (($this->model_id ?? 0) > 0) {
                $agent->model_id = $this->model_id;
            }
            $agent->allowed_sites = $newSites;
            $agent->internet_enabled = $this->internet_enabled;
            $agent->save();

            // Auditoria solo a admins (mismo patron que agent.destroyed)
            if ($user->isAdmin() && $sitesChanged) {
                app(AuditLogger::class)->log($user, 'agent.sites.changed', 'agent', (string) $agent->id, [
                    'previous' => $oldSites,
                    'new' => $newSites,
                ]);
            }
        });

        // Model/prompt/limits changed: the agent applies it without losing
        // the session (Pi/Hermes/Codex/OpenCode restart + resume; Claude on
        // the next turn).
        if ($configChanged) {
            BridgeApplyConfig::dispatch($this->agent->id);
        }

        // Reconfigurar el egress: no hace falta recrear el contenedor.
        app(EgressSync::class)->sync();

        session()->flash('success', __('actions.save'));
    }

    /** Parsea un valor de CPU ('' / null → null; float con tolerancia). */
    protected function normalizedCpu(mixed $value): ?float
    {
        if ($value === '' || $value === null) {
            return null;
        }

        return round((float) $value, 2);
    }

    public function delete(): void
    {
        $manager = app(AgentManager::class);
        $current = auth()->user();
        $isAdmin = $current?->isAdmin() ?? false;
        $agentName = $this->agent->name;
        $agentId = $this->agent->id;

        try {
            $manager->terminate($this->agent);
            DB::transaction(function () use ($current, $isAdmin, $agentId, $agentName) {
                $this->agent->delete(); // soft delete (la fila)

                if ($isAdmin) {
                    app(AuditLogger::class)->log($current, 'agent.destroyed', 'agent', (string) $agentId, ['name' => $agentName]);
                }
            });
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->redirectRoute('agents.index', navigate: true);
    }

    /* Carpetas del FS compartido (shared-filesystem 7.1) */

    /**
     * El picker navega desde la raiz del SUJETO (FilesystemService):
     * el propietario desde su home (`/` = su <fs_slug>); el admin desde la
     * raiz del arbol. La notacion virtual es la misma que usa la pagina de
     * Archivos; al guardar se traduce al path canónico desde la raiz /fs.
     */
    public function fsRefreshBrowse(): void
    {
        $user = Auth::user();

        try {
            $listing = app(FilesystemService::class)->list($user, $this->fsBrowse === '' ? '/' : $this->fsBrowse);
            $this->fsBrowse = $listing['path'];
            // El picker elige carpetas: los ficheros no se listan.
            $this->fsEntries = array_values(array_filter(
                $listing['entries'],
                fn (array $e) => $e['type'] === 'dir',
            ));
            $this->fsError = null;
        } catch (FileSystemException $e) {
            $this->fsError = $e->getMessage();
            $this->fsEntries = [];
        }
    }

    public function fsBrowseTo(string $dir): void
    {
        $this->fsBrowse = $dir;
        $this->fsRefreshBrowse();
    }

    /** El picker "selecciona" el directorio en el que esta parado. */
    public function fsSelectDir(): void
    {
        $this->newFsPath = $this->fsBrowse;
    }

    /**
     * Añade (o actualiza) una carpeta en la lista del agente y aplica el
     * cambio reiniciando el agente (flujo 6.5): los bind mounts son
     * inmutables tras el create, la sesion se conserva en el volumen.
     */
    public function addFsMount(): void
    {
        $user = Auth::user();
        $input = trim((string) $this->newFsPath);

        if ($input === '') {
            $this->fsError = __('agents.fs_path_required');

            return;
        }

        // El resolve contiene el path en la raiz del sujeto: el propietario
        // no puede salirse de su home (un `../otro-usuario/x` -> 404); el
        // admin puede apuntar a cualquier parte del arbol.
        try {
            $physical = app(FilesystemService::class)->resolve($user, $input);
        } catch (FileSystemException $e) {
            $this->fsError = $user->isAdmin() ? $e->getMessage() : __('agents.fs_outside_home');

            return;
        }

        if (! is_dir($physical)) {
            $this->fsError = __('agents.fs_not_dir');

            return;
        }

        $mountPath = $this->mountPathFor($user, $input);
        $this->agent->fsMounts()->updateOrCreate(
            ['path' => $mountPath],
            ['mode' => $this->newFsMode],
        );

        $this->newFsPath = null;
        $this->fsError = null;
        $this->applyFsChange();
        session()->flash('success', __('agents.fs_saved'));
    }

    public function updateFsMode(string $id, string $mode): void
    {
        FsMountMode::from($mode); // valida el valor
        $this->agent->fsMounts()->whereKey($id)->update(['mode' => $mode]);
        $this->applyFsChange();
        session()->flash('success', __('agents.fs_saved'));
    }

    public function removeFsMount(string $id): void
    {
        $this->agent->fsMounts()->whereKey($id)->delete();
        $this->applyFsChange();
        session()->flash('success', __('agents.fs_removed'));
    }

    /** Aplica el cambio de mounts reiniciando (6.5) sin perder la sesion. */
    protected function applyFsChange(): void
    {
        try {
            app(AgentManager::class)->restart($this->agent->refresh());
            session()->flash('warning', __('agents.fs_apply_note'));
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        }
    }

    /**
     * La notacion virtual del sujeto al path canónico desde la raiz /fs
     * (la convencion de agent_fs_mounts, sin el prefijo /fs): el admin ya
     * navega desde la raiz; el propietario desde su home (<fs_slug>).
     */
    protected function mountPathFor(User $user, string $virtual): string
    {
        $v = $virtual;
        // Si el path no empieza en '/' ni en './' se antepone el separador
        // (un 'proyectos' relativo a la home es '/proyectos').
        if ($v !== '' && $v[0] !== '/' && ! str_starts_with($v, './')) {
            $v = '/'.$v;
        }
        $fromRoot = $user->isAdmin()
            ? $v
            : '/'.((string) $user->fs_slug).$v;
        $path = '/'.ltrim($fromRoot, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /**
     * Notacion de la vista para una ruta canonica (Formato de rutas Unix):
     * el propietario la ve relativa a su home; el admin, relativa a la
     * raiz fisica. El prefijo /fs del punto de montaje del agente es
     * interno del contenedor y no se muestra.
     */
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

    /* ───────────── Memoria (2.1 + 2.4) ───────────── */

    /**
     * Memoria del agente, filtrada por la búsqueda (case-insensitive).
     *
     * @return Collection<int, AgentMemory>
     */
    protected function memorias()
    {
        $q = trim($this->memoriaBusqueda);

        return $this->agent->memories()
            ->when($q !== '', fn ($query) => $query->where('body', 'like', "%{$q}%"))
            ->orderByDesc('created_at')
            ->get();
    }

    /** El acceso lo garantizó mount(); se re-verifica en cada acción. */
    protected function assertCanManageMemories(): void
    {
        $user = Auth::user();
        if ($user === null || (! $user->isAdmin() && $this->agent->owner_id !== $user->id)) {
            abort(403);
        }
    }

    public function updatedMemoriaBusqueda(): void
    {
        // Livewire: la lista se re-renderiza en cada update (render()).
    }

    public function crearMemoria(): void
    {
        $this->assertCanManageMemories();

        $body = trim($this->memoriaNueva);
        if ($body === '') {
            return;
        }

        $this->agent->memories()->create([
            'agent_id' => $this->agent->id,
            'created_by' => 'user',
            'body' => $body,
        ]);

        $this->memoriaNueva = '';
        session()->flash('success', __('agents.memory_saved'));
    }

    public function abrirEdicionMemoria(int $id): void
    {
        $this->assertCanManageMemories();

        $memory = $this->agent->memories()->whereKey($id)->first();
        if (! $memory) {
            return;
        }

        $this->memoriaEditId = $memory->id;
        $this->memoriaEditBody = (string) $memory->body;
    }

    public function cancelarEdicionMemoria(): void
    {
        $this->memoriaEditId = null;
        $this->memoriaEditBody = '';
    }

    public function guardarEdicionMemoria(): void
    {
        $this->assertCanManageMemories();

        if ($this->memoriaEditId === null) {
            return;
        }

        $body = trim($this->memoriaEditBody);
        if ($body === '') {
            $this->addError('memoriaEditBody', __('agents.memory_required'));

            return;
        }

        $memory = $this->agent->memories()->whereKey($this->memoriaEditId)->first();
        if (! $memory) {
            $this->cancelarEdicionMemoria();

            return;
        }

        $memory->update(['body' => $body]);

        $user = Auth::user();
        if ($user) {
            app(AuditLogger::class)->log($user, 'memory.edited', 'agent', (string) $this->agent->id, ['id' => $memory->id]);
        }

        $this->cancelarEdicionMemoria();
        session()->flash('success', __('agents.memory_saved'));
    }

    public function borrarMemoria(int $id): void
    {
        $this->assertCanManageMemories();

        $memory = $this->agent->memories()->whereKey($id)->first();
        if (! $memory) {
            return;
        }

        $memory->delete();

        $user = Auth::user();
        if ($user) {
            app(AuditLogger::class)->log($user, 'memory.deleted', 'agent', (string) $this->agent->id, ['id' => $id]);
        }

        if ($this->memoriaEditId === $id) {
            $this->cancelarEdicionMemoria();
        }
        session()->flash('success', __('agents.memory_deleted'));
    }

    /* ────── Bases de conocimiento (knowledge-bases D6) ────── */

    /**
     * Alterna la conexión de una KB al agente (patrón FS mounts/MCP):
     * la conexión surte efecto re-renderizando la config del agente y
     * reiniciándolo sin perder la sesión.
     */
    public function toggleKnowledgeBase(int $knowledgeBaseId): void
    {
        $this->assertCanManageMemories();

        $kb = KnowledgeBase::find($knowledgeBaseId);
        if (! $kb) {
            return;
        }

        // Permiso de lectura (conexión requiere nivel read o read_write en la KB)
        $user = Auth::user();
        if (! $user || ! $kb->canReadFor($user)) {
            $this->addError('knowledgeBases', 'No tienes acceso a esta base de conocimiento.');

            return;
        }

        $existing = $this->agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->first();

        if ($existing) {
            $this->agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->delete();
            app(AuditLogger::class)->log($user, 'knowledge_base.agent_disconnected', 'agent', (string) $this->agent->id, [
                'knowledge_base_id' => $kb->id,
            ]);
            $flashMessage = __('agents.knowledge_base_disconnected');
        } else {
            $this->agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $kb->id]);
            app(AuditLogger::class)->log($user, 'knowledge_base.agent_connected', 'agent', (string) $this->agent->id, [
                'knowledge_base_id' => $kb->id,
            ]);
            $flashMessage = __('agents.knowledge_base_connected');
        }

        try {
            app(AgentManager::class)->restart($this->agent->refresh());
            session()->flash('success', $flashMessage);
        } catch (\Throwable $e) {
            report($e);
            session()->flash('error', $e->getMessage());
        }
    }

    /**
     * 2.4 — Copia la memoria actual del agente en la sala de lectura
     * compartida del usuario (borra las filas previas del agente y las
     * sustituye por la copia actual). Nadie puede escribir en la sala por
     * otros caminos (MCP incluido): solo la lectura desde el prompt.
     */
    public function compartirMemoria(): void
    {
        $this->assertCanManageMemories();

        $ownerId = $this->agent->owner_id;

        UserMemoryRoom::where('user_id', $ownerId)
            ->where('entry_agent_id', $this->agent->id)
            ->delete();

        $memories = $this->agent->memories()->orderBy('id')->get();
        foreach ($memories as $memory) {
            UserMemoryRoom::create([
                'user_id' => $ownerId,
                'entry_agent_id' => $this->agent->id,
                'entry_body' => $memory->body,
            ]);
        }

        $user = Auth::user();
        if ($user) {
            app(AuditLogger::class)->log($user, 'memory.shared', 'agent', (string) $this->agent->id, [
                'memories' => $memories->count(),
            ]);
        }

        session()->flash('success', __('agents.memory_shared', ['count' => $memories->count()]));
    }

    public function render(): View
    {
        $user = Auth::user();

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
        $models = Model::pickableForAgent(Model::with('provider')
            ->whereHas('provider', fn ($q) => $q->whereIn('type', $types))
            ->get())
            ->keyBy('id');
        // El modelo actual se mantiene en la lista aunque haya cambiado de
        // formato (que se vea lo que usa el agente).
        if ($this->agent->model && ! $models->has($this->agent->model->id)) {
            $this->agent->model->loadMissing('provider');
            $models[$this->agent->model->id] = $this->agent->model;
        }

        // Carpetas del FS compartido (7.1): canonicas desde la raiz /fs;
        // "externa" = fuera de la home del propietario del agente.
        $owner = $this->agent->owner;
        $home = '/'.((string) $owner->fs_slug);
        // Bases de conocimiento (knowledge-bases D6): KBs a las que el
        // usuario tiene al menos lectura (la conexión requiere nivel read).
        $accessible = KnowledgeBase::orderBy('name')->get()
            ->filter(fn (KnowledgeBase $kb) => $kb->canReadFor($user))
            ->values();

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

        // KBs conectadas (para el marcado en el checkbox)
        $connectedIds = $this->agent->knowledgeBaseConnections()->pluck('knowledge_base_id')->all();

        return view('livewire.agents.settings', [
            'models' => $models,
            'fsMounts' => $fsMounts,
            'memorias' => $this->memorias(),
            'knowledgeBases' => $accessible,
            'connectedKbIds' => $connectedIds,
        ]);
    }
}
