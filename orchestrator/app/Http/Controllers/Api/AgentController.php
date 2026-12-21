<?php

namespace App\Http\Controllers\Api;

use App\Agents\AgentManager;
use App\Agents\ConfigRenderer;
use App\Agents\EgressSync;
use App\Agents\QuotaExceededException;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Enums\FsMountMode;
use App\Http\Controllers\Controller;
use App\Jobs\BridgeApplyConfig;
use App\Models\Agent;
use App\Models\Model;
use App\Services\AuditLogger;
use App\Support\AllowedSites;
use App\Support\Settings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AgentController extends Controller
{
    public function __construct(protected AgentManager $manager) {}

    public function index(Request $request): JsonResponse
    {
        $agents = Agent::query()
            ->visibleTo($request->user())
            ->with(['model:id,provider_id', 'model.provider:id,name', 'token:id,token_prefix', 'fsMounts'])
            ->latest('id')
            ->get();

        return response()->json([
            'agents' => $agents->map(fn (Agent $a) => $this->payload($a)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // La disponibilidad es administrativa (D1/D2): la creación exige un
        // runtime habilitado; el registro interno sigue intacto para el resto
        // de la API.
        $enabled = app(Settings::class)->enabledRuntimeIds();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'runtime' => ['required', Rule::in($enabled)],
            'model_id' => ['nullable', 'integer', 'exists:models,id', fn ($attribute, $value, Closure $fail) => $this->assertModelFormatCompatible($request, $value, $request->input('runtime'), $fail)],
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'internet_enabled' => ['boolean'],
            'allowed_sites' => ['nullable', 'array', function ($attribute, $value, Closure $fail) {
                foreach (AllowedSites::validate($value)['errors'] as $error) {
                    $fail($error);
                }
            }],
            'working_dir' => ['nullable', 'string', 'max:255'],
            ...$this->resourceLimitRules(),
            'mcp_server_ids' => ['array'],
            'mcp_server_ids.*' => ['integer', 'exists:mcp_servers,id'],
            // Carpetas del FS compartido (shared-filesystem): path canonico
            // (desde la raiz /fs) + modo disabled/read_only/read_write.
            'fs_mounts' => ['nullable', 'array'],
            'fs_mounts.*.path' => ['required_with:fs_mounts', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._\-\/]*$/', 'not_regex:/\.\./'],
            'fs_mounts.*.mode' => ['required_with:fs_mounts', Rule::in(FsMountMode::values())],
        ]);

        try {
            $this->manager->assertQuota($request->user());
        } catch (QuotaExceededException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $agent = new Agent([
            'owner_id' => $request->user()->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'runtime' => $data['runtime'],
            'model_id' => $data['model_id'] ?? null,
            'system_prompt' => $data['system_prompt'] ?? null,
            'internet_enabled' => (bool) ($data['internet_enabled'] ?? false),
            'allowed_sites' => AllowedSites::assertValid($data['allowed_sites'] ?? null),
            'working_dir' => $data['working_dir'] ?? null,
            'image' => config('taap.runtimes.'.$data['runtime'].'.image'),
            'status' => AgentStatus::Offline,
            'cpu' => $data['cpu'] ?? null,
            'memory' => $data['memory'] ?? null,
        ]);
        $agent->save();

        if (! empty($data['mcp_server_ids'])) {
            /** @var list<int> $mcpIds */
            $mcpIds = $data['mcp_server_ids'];
            $agent->mcpServers()->sync(collect($mcpIds)->mapWithKeys(fn (int $id) => [$id => []])->all());
        }

        $this->syncFsMounts($agent, $data['fs_mounts'] ?? null);

        $agent = $this->manager->provision($agent);
        $this->manager->start($agent);

        $agent->load('model', 'model.provider', 'token', 'fsMounts');

        return response()->json(['agent' => $this->payload($agent)], 201);
    }

    public function show(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);
        $agent->load(['model', 'model.provider', 'token', 'mcpServers', 'fsMounts']);

        return response()->json([
            'agent' => $this->payload($agent, full: true),
        ]);
    }

    public function update(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            // El runtime no es editable por la API: la compatibilidad se
            // comprueba contra el runtime ACTUAL del agente.
            'model_id' => ['nullable', 'integer', 'exists:models,id', fn ($attribute, $value, Closure $fail) => $this->assertModelFormatCompatible($request, $value, $agent->runtime, $fail)],
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'internet_enabled' => ['boolean'],
            'allowed_sites' => ['nullable', 'array', function ($attribute, $value, Closure $fail) {
                foreach (AllowedSites::validate($value)['errors'] as $error) {
                    $fail($error);
                }
            }],
            'auto_restart' => ['boolean'],
            ...$this->resourceLimitRules(),
            'working_dir' => ['nullable', 'string', 'max:255'],
            'mcp_server_ids' => ['array'],
            'mcp_server_ids.*' => ['integer', 'exists:mcp_servers,id'],
            // Carpetas del FS compartido (shared-filesystem): path canonico
            // (desde la raiz /fs) + modo disabled/read_only/read_write.
            'fs_mounts' => ['nullable', 'array'],
            'fs_mounts.*.path' => ['required_with:fs_mounts', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._\-\/]*$/', 'not_regex:/\.\./'],
            'fs_mounts.*.mode' => ['required_with:fs_mounts', Rule::in(FsMountMode::values())],
        ]);

        $current = $request->user();
        $oldSites = $agent->allowedSites();
        $newSites = array_key_exists('allowed_sites', $data) && $data['allowed_sites'] !== null
            ? AllowedSites::validate($data['allowed_sites'])['sites']
            : $oldSites;
        $sitesChanged = $oldSites !== $newSites;

        // Cambio que afecta a la config renderizada o al spec del contenedor
        // (modelo, prompt, auto_restart, mcp_server_ids): dispara BridgeApplyConfig.
        // internet_enabled/allowed_sites/working_dir no reinician (EgressSync).
        $systemPromptChanged = array_key_exists('system_prompt', $data)
            && $data['system_prompt'] !== $agent->system_prompt;
        $modelChanged = array_key_exists('model_id', $data)
            && $data['model_id'] !== $agent->model_id;
        $autoRestartChanged = array_key_exists('auto_restart', $data)
            && $data['auto_restart'] !== $agent->auto_restart;
        $mcpChanged = array_key_exists('mcp_server_ids', $data);
        $fsChanged = array_key_exists('fs_mounts', $data)
            && $this->fsMountsDiffer($agent, $data['fs_mounts']);
        $limitsChanged = (array_key_exists('cpu', $data) && $this->normalizedCpu($data['cpu']) !== $this->normalizedCpu($agent->cpu))
            || (array_key_exists('memory', $data) && ($data['memory'] ?? null) !== $agent->memory);
        // El cambio de límites es un cambio de spec inmutable post-create:
        // se aplica igual que los mounts, con restart() directo (la
        // recreación la detecta needsMountRecreate, para CUALQUIER runtime,
        // incluído Claude cuyo applyConfig no reinicia).
        $configChanged = $systemPromptChanged || $modelChanged || $autoRestartChanged || $mcpChanged || $fsChanged;

        DB::transaction(function () use ($agent, $data, $current, $oldSites, $newSites, $sitesChanged) {
            $agent->fill([
                'name' => $data['name'] ?? $agent->name,
                'description' => $data['description'] ?? $agent->description,
                'model_id' => $data['model_id'] ?? $agent->model_id,
                'system_prompt' => $data['system_prompt'] ?? $agent->system_prompt,
                'internet_enabled' => $data['internet_enabled'] ?? $agent->internet_enabled,
                'auto_restart' => $data['auto_restart'] ?? $agent->auto_restart,
                'cpu' => array_key_exists('cpu', $data) ? $data['cpu'] : $agent->cpu,
                'memory' => array_key_exists('memory', $data) ? $data['memory'] : $agent->memory,
                'working_dir' => $data['working_dir'] ?? $agent->working_dir,
                'allowed_sites' => $newSites,
            ]);
            $agent->save();

            if (array_key_exists('mcp_server_ids', $data)) {
                /** @var list<int> $mcpIds */
                $mcpIds = $data['mcp_server_ids'];
                $agent->mcpServers()->sync(collect($mcpIds)->mapWithKeys(fn (int $id) => [$id => []])->all());
            }

            // Auditoria solo a admins (mismo patron que agent.destroyed)
            if ($current?->isAdmin() && $sitesChanged) {
                app(AuditLogger::class)->log($current, 'agent.sites.changed', 'agent', (string) $agent->id, [
                    'previous' => $oldSites,
                    'new' => $newSites,
                ]);
            }
        });

        // Los mounts cambian el spec del contenedor: se aplica el flujo 6.5
        // sincronamente (recrea si cambian; la sesion se conserva en el
        // volumen). El dispatch va fuera de la transaccion de mutacion.
        if ($fsChanged || $limitsChanged) {
            // Cambio de spec inmutable post-create (mounts / límites): se
            // aplica con restart() sincronico (recrea si needsMountRecreate).
            if ($fsChanged) {
                $this->syncFsMounts($agent, $data['fs_mounts']);
            }
            $this->manager->restart($agent->refresh());
        } elseif ($configChanged) {
            // Cambio de config renderizada (modelo/prompt/auto_restart/MCP):
            // el agente se aplica vía BridgeApplyConfig con la misma emisión
            // starting de restart().
            app(ConfigRenderer::class)->render($agent);
            app(EgressSync::class)->sync();
            BridgeApplyConfig::dispatch($agent->id);
        } else {
            app(EgressSync::class)->sync();
        }

        $agent->load('model', 'model.provider', 'token', 'fsMounts');

        return response()->json(['agent' => $this->payload($agent)]);
    }

    public function destroy(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);

        $this->manager->terminate($agent);

        DB::transaction(function () use ($request, $agent) {
            $agentName = $agent->name;
            $agentId = $agent->id;
            $agent->delete();

            $current = $request->user();
            if ($current?->isAdmin()) {
                app(AuditLogger::class)->log($current, 'agent.destroyed', 'agent', (string) $agentId, ['name' => $agentName]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /* ------- acciones de ciclo de vida ------- */

    public function start(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);

        if (! $request->user()->isAdmin() && ! $request->user()->canCreateAgent()) {
            // La cuota cuenta agentes "en ejecucion": al arrancar uno parado
            // no se crea uno nuevo, pero lo dejamos si hay hueco
        }

        $this->manager->start($agent);

        return response()->json(['agent' => $this->payload($agent->refresh())]);
    }

    public function stop(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);
        $this->manager->stop($agent);

        return response()->json(['agent' => $this->payload($agent->refresh())]);
    }

    public function restart(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);
        $this->manager->restart($agent);

        return response()->json(['agent' => $this->payload($agent->refresh())]);
    }

    public function status(Request $request, Agent $agent): JsonResponse
    {
        $this->authorize($request, $agent);
        $agent->refresh();

        return response()->json([
            'agent' => $this->payload($agent),
        ]);
    }

    /* ------- helpers ------- */

    /**
     * Validacion de compatibilidad modelo↔runtime (ios-model-runtime-compatibility,
     * design D4): defensa en profundidad (con el filtro de GET /models el
     * cliente rara vez la ve, pero protege a cualquier cliente que eluda el
     * filtro). Mismo criterio que la web via Model::isCompatibleWith.
     */
    protected function assertModelFormatCompatible(Request $request, mixed $modelId, AgentRuntime|string|null $runtime, Closure $fail): void
    {
        if ($modelId === null) {
            return;
        }

        $runtime = $runtime instanceof AgentRuntime ? $runtime : AgentRuntime::tryFrom((string) $runtime);
        if ($runtime === null) {
            return; // runtime invalido: su propia regla ya reporta el error
        }

        $model = Model::with('provider')->find((int) $modelId);

        if (! $model?->isCompatibleWith($runtime)) {
            $fail(__('agents.model_format_mismatch', [
                'format' => $model === null || $model->provider === null ? '?' : $model->provider->type,
                'runtime' => $runtime->label(),
            ]));
        }
    }

    protected function authorize(Request $request, Agent $agent): void
    {
        $user = $request->user();
        if (! $user->isAdmin() && $agent->owner_id !== $user->id) {
            abort(404); // no existe y no es tuyo
        }
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Reglas de validación de los límites de recursos (design D2):
     * cpu nullable numeric [0,32]; memory nullable con formato Docker.
     *
     * @return array<string, list<mixed>>
     */
    protected function resourceLimitRules(): array
    {
        return [
            'cpu' => ['nullable', 'numeric', 'min:0', 'max:32'],
            'memory' => ['nullable', 'string', 'max:32', 'regex:/^\d+(\.\d+)?(b|k|kb|kib|m|mb|mib|g|gb|gib|t|tb)$/i'],
        ];
    }

    /** Normaliza un valor de cpu (float) para compararlo con tolerancia. */
    protected function normalizedCpu(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }

    /**
     * ¿La lista de carpetas del payload difiere de la actual? (mismo path +
     * modo, sin orden). Permite evitar sync + restart cuando el payload es
     * idéntico.
     *
     * @param  list<array{path: string, mode: string}>|null  $fsMounts
     */
    protected function fsMountsDiffer(Agent $agent, ?array $fsMounts): bool
    {
        if ($fsMounts === null) {
            return false;
        }

        $current = $agent->fsMounts->map(fn ($m) => $m->path.'|'.$m->mode->value)->sort()->values()->all();
        $new = collect($fsMounts)
            ->map(fn ($m) => $m['path'].'|'.FsMountMode::from($m['mode'])->value)
            ->sort()
            ->values()
            ->all();

        return $current !== $new;
    }

    /**
     * Sincroniza agent_fs_mounts con el payload recibido (null = no toca;
     * [] = borra todos). path canonico desde la raiz del arbol + modo.
     *
     * @param  list<array{path: string, mode: string}>|null  $fsMounts
     */
    protected function syncFsMounts(Agent $agent, ?array $fsMounts): void
    {
        if ($fsMounts === null) {
            return;
        }

        $agent->fsMounts()->delete();
        foreach ($fsMounts as $m) {
            $agent->fsMounts()->create([
                'path' => $m['path'],
                'mode' => FsMountMode::from($m['mode']),
            ]);
        }
        $agent->unsetRelation('fsMounts');
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Agent $agent, bool $full = false): array
    {
        $data = [
            'id' => $agent->id,
            'name' => $agent->name,
            'slug' => $agent->slug,
            'description' => $agent->description,
            'runtime' => $agent->runtime->value,
            'status' => $agent->status->value,
            'model' => $agent->model ? [
                'id' => $agent->model->id,
                'name' => $agent->model->name,
                'provider' => $agent->model->provider?->name,
            ] : null,
            'internet_enabled' => $agent->internet_enabled,
            'allowed_sites' => $agent->allowedSites(),
            'auto_restart' => $agent->auto_restart,
            'cpu' => $agent->cpu !== null ? (float) $agent->cpu : null,
            'memory' => $agent->memory,
            'system_prompt' => $full ? $agent->system_prompt : null,
            'working_dir' => $agent->working_dir,
            'token_prefix' => $agent->token?->token_prefix,
            'owner' => [
                'id' => $agent->owner_id,
                'name' => $agent->owner?->name,
            ],
            'fs_mounts' => $agent->fsMounts->map(fn ($m) => [
                'id' => $m->id,
                'path' => $m->path,
                'mode' => $m->mode->value,
            ])->values()->all(),
            'last_active_at' => $agent->last_active_at?->toIso8601String(),
            'created_at' => $agent->created_at?->toIso8601String(),
            'mcp_servers' => $full
                ? $agent->mcpServers->filter()->map(fn ($s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'type' => $s->type,
                ])->values()->all()
                : null,
        ];

        return $data;
    }
}
