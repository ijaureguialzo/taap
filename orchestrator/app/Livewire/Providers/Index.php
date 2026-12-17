<?php

namespace App\Livewire\Providers;

use App\Models\Agent;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Services\AuditLogger;
use App\Support\UpstreamIdentity;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Index extends Component
{
    public bool $creating = false;

    public string $name = '';

    public string $type = 'openai';

    public string $base_url = '';

    public string $api_key = '';

    public ?int $edit_id = null;

    /** El proveedor ya tiene clave guardada (el formulario la enmascara). */
    public bool $key_set = false;

    public bool $delete_key = false;

    public function startCreate(): void
    {
        $this->reset('name', 'type', 'base_url', 'api_key', 'edit_id');
        $this->key_set = false;
        $this->delete_key = false;
        $this->creating = true;
    }

    public function cancel(): void
    {
        $this->creating = false;
        $this->startEdit(null);
    }

    public function startEdit(?int $id = null): void
    {
        $this->creating = $id !== null;
        $this->edit_id = $id;
        if ($id) {
            $p = ModelProvider::findOrFail($id);
            $this->name = $p->name;
            $this->type = $p->type;
            $this->base_url = $p->base_url;
            // La clave NO se envia en claro al navegador: campo vacio =
            // conservar la existente; texto nuevo = sustituirla.
            $this->key_set = filled($p->api_key);
            $this->api_key = '';
        } else {
            $this->reset('name', 'type', 'base_url', 'api_key');
            $this->key_set = false;
        }
        $this->delete_key = false;
    }

    public function save(): void
    {
        if (! $this->adminOnly()) {
            return;
        }

        $this->validate([
            'name' => ['required', 'string', 'max:64', Rule::unique('model_providers', 'name')->ignore($this->edit_id)],
            'type' => ['required', Rule::in(['openai', 'anthropic', 'other'])],
            'base_url' => ['required', 'url', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:512'],
        ]);

        if ($this->delete_key && $this->key_set) {
            $key = null;
        } elseif ($this->api_key !== '') {
            $key = $this->api_key;
        } elseif ($this->key_set) {
            // Campo vacio con clave existente: se conserva (no se toca).
            $key = null;
        } else {
            $key = null;
        }

        $data = [
            'name' => $this->name,
            'type' => $this->type,
            'base_url' => $this->base_url,
        ];

        $id = DB::transaction(function () use ($data, $key) {
            $auditor = app(AuditLogger::class);
            $current = Auth::user();

            if ($this->edit_id) {
                if ($key !== null || $this->delete_key) {
                    $data['api_key'] = $key;
                }
                // Catalogo compartido (D1): un admin puede editar CUALQUIER
                // provider; la barrera de acceso es la guarda de rol, no el creador.
                // created_by NO se toca: es campo de auditoria (quien lo creo).
                ModelProvider::whereKey($this->edit_id)->update($data);
                $auditor->log($current, 'provider.updated', 'provider', (string) $this->edit_id, ['name' => $data['name']]);

                return $this->edit_id;
            }

            $data['api_key'] = $key;
            $data['created_by'] = Auth::user()->id;
            $created = ModelProvider::create($data);
            $auditor->log($current, 'provider.created', 'provider', (string) $created->id, ['name' => $data['name']]);

            return $created->id;
        });

        $provider = ModelProvider::query()->findOrFail($id);

        // Comprobacion al guardar (D3): el provider queda persistido en
        // cualquier caso; el resultado (salud) y, para openai/other, el
        // descubrimiento de modelos (D4) dependen de la respuesta.
        [$ok, $models, $code] = $this->probe($provider, $provider->api_key);
        $provider->forceFill([
            'status' => $ok ? ModelProvider::STATUS_OK : ModelProvider::STATUS_ERROR,
            'last_checked_at' => now(),
        ])->save();

        if ($ok) {
            // Descubrimiento para todos los formatos (anthropic-model-
            // discovery D2): el data[] del sondeo tiene el mismo shape.
            ['created' => $created, 'updated' => $updated] = $this->discoverModels($provider, $models ?? []);
            session()->flash('success', $this->discoveryFlash($created, $updated, false));
        } else {
            session()->flash('error', $code
                ? __('providers.saved_unhealthy').' ('.$code.')'
                : __('providers.saved_unhealthy'));
        }

        $this->creating = false;
        $this->edit_id = null;
    }

    public function check(?int $id): void
    {
        if (! $this->adminOnly()) {
            return;
        }

        $p = ModelProvider::findOrFail($id);

        [$ok, $models, $code] = $this->probe($p, $p->api_key);

        $p->forceFill([
            'status' => $ok ? ModelProvider::STATUS_OK : ModelProvider::STATUS_ERROR,
            'last_checked_at' => now(),
        ])->save();

        if ($ok) {
            // Mismo descubrimiento que save() (D4): el sondeo da la lista del
            // endpoint, y el merge no es destructivo (no toca los valores
            // curados a mano).
            ['created' => $created, 'updated' => $updated] = $this->discoverModels($p, $models ?? []);
            session()->flash('success', $this->discoveryFlash($created, $updated, true));
        } else {
            session()->flash('error', $code
                ? __('providers.check_fail').' ('.$code.')'
                : __('providers.check_fail'));
        }
    }

    public function delete(int $id): void
    {
        if (! $this->adminOnly()) {
            return;
        }

        DB::transaction(function () use ($id) {
            // Barrera: guarda de rol (D1); created_by queda como auditoria.
            $provider = ModelProvider::whereKey($id)->first();
            ModelProvider::whereKey($id)->delete();

            if ($provider) {
                app(AuditLogger::class)->log(Auth::user(), 'provider.deleted', 'provider', (string) $id, ['name' => $provider->name]);
            }
        });
    }

    /**
     * Barrera de acceso (D1): la UI oculta los botones a los no-admins,
     * pero el servidor es la barrera real — una escritura de un
     * no-administrador devuelve un error claro, sin mutacion parcial.
     */
    protected function adminOnly(): bool
    {
        if (Auth::user()?->isAdmin()) {
            return true;
        }

        session()->flash('error', __('providers.admin_only'));

        return false;
    }

    /**
     * Comprobar el endpoint de modelos (design D3): el path depende del
     * formato — para openai/other `{base_url}/models` (el base_url ya
     * incluye su /v1) y para anthropic `{base_url}/v1/models` (su base_url
     * no lo lleva): la misma convencion que usa
     * ModelProxyController::upstreamPath.
     *
     * @return array{0: bool, 1: ?array<mixed>, 2: ?int}
     *                                                   [exito, data[] del endpoint o null, codigo HTTP (null si
     *                                                   fallo de conexion/timeout)]
     */
    protected function probe(ModelProvider $provider, ?string $apiKey): array
    {
        // Auth por formato, igual que el proxy (anthropic-model-discovery
        // D1): Anthropic exige x-api-key + anthropic-version, no Bearer.
        $headers = UpstreamIdentity::authHeaders((string) $provider->type, $apiKey);
        // Misma identidad upstream que el proxy (agent-runtime-reliability
        // D1): los gateways que validan Host (llama.cpp, uvicorn...) solo
        // lo aceptan por 127.0.0.1; sin el mapeo el probe cae en 403 aunque
        // el gateway sirva el trafico de agentes.
        if ($host = UpstreamIdentity::hostFor($provider->base_url)) {
            $headers['Host'] = $host;
        }

        $url = rtrim($provider->base_url, '/').($provider->type === 'anthropic' ? '/v1/models' : '/models');

        try {
            $res = Http::timeout(15)->withHeaders($headers)->get($url);
        } catch (\Throwable) {
            return [false, null, null]; // timeout o error de conexion
        }

        if (! $res->successful()) {
            return [false, null, $res->status()];
        }

        $data = $res->json('data');

        return [true, is_array($data) ? $data : [], null];
    }

    /**
     * Descubrimiento (design D4 + add-decision-model-capability D2/D3/D4):
     * merge aditivo para TODAS las filas del endpoint — las ausentes se
     * crean; las existentes reciben las capabilities detectadas que les
     * falten y los campos vacíos rellenos con el valor del endpoint. Lo
     * curado a mano (capabilities explícitas, campos rellenos, filas sin
     * señal) nunca se sobrescribe ni se borra (el podado es acción manual
     * en la página de modelos).
     *
     * @param  array<mixed>  $entries  `data[]` del endpoint
     * @return array{created: int, updated: int}
     */
    protected function discoverModels(ModelProvider $provider, array $entries): array
    {
        $created = 0;
        $updated = 0;
        $seen = [];

        foreach ($entries as $entry) {
            $modelId = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (! is_string($modelId) || $modelId === '' || isset($seen[$modelId])) {
                continue;
            }
            $seen[$modelId] = true; // dedupe dentro de la propia respuesta

            $capabilities = $this->discoveredCapabilities($entry);
            $fields = $this->discoveredFields($entry, $provider->type);

            $existing = Model::where('provider_id', $provider->id)
                ->where('model_id', $modelId)
                ->first();

            if ($existing) {
                $updates = [];

                // Capabilities: unión aditiva (las curadas se conservan).
                $mergedCaps = array_values(array_unique([...$existing->capabilityList(), ...$capabilities]));
                if ($mergedCaps !== $existing->capabilityList()) {
                    $updates['capabilities'] = $mergedCaps;
                }

                // Campos: solo si están vacíos / no curados.
                if ($fields['name'] !== null
                    && ($existing->name === null || $existing->name === '' || $existing->name === $modelId)
                    && $fields['name'] !== $existing->name) {
                    $updates['name'] = $fields['name'];
                }
                if ($fields['context_window'] !== null && ! filled($existing->context_window)) {
                    $updates['context_window'] = $fields['context_window'];
                }
                if ($fields['max_tokens'] !== null && ! filled($existing->max_tokens)) {
                    $updates['max_tokens'] = $fields['max_tokens'];
                }

                if ($updates !== []) {
                    $existing->update($updates);
                    $updated++;
                }

                continue;
            }

            Model::create([
                'provider_id' => $provider->id,
                'model_id' => $modelId,
                'name' => $fields['name'] ?? $modelId,
                'context_window' => $fields['context_window'],
                'max_tokens' => $fields['max_tokens'],
                'capabilities' => $capabilities,
            ]);
            $created++;
        }

        return ['created' => $created, 'updated' => $updated];
    }

    /**
     * Flash del descubrimiento (design D4): distingue modelos creados de
     * actualizados.
     */
    protected function discoveryFlash(int $created, int $updated, bool $checked): string
    {
        if ($created > 0 && $updated > 0) {
            return $checked
                ? __('providers.check_ok_created_updated', ['created' => $created, 'updated' => $updated])
                : __('providers.discovered_created_updated', ['created' => $created, 'updated' => $updated]);
        }
        if ($created > 0) {
            return $checked
                ? __('providers.check_ok_discovered', ['count' => $created])
                : __('providers.discovered', ['count' => $created]);
        }
        if ($updated > 0) {
            return $checked
                ? __('providers.check_ok_updated', ['count' => $updated])
                : __('providers.discovered_updated', ['count' => $updated]);
        }

        return $checked ? __('providers.check_ok') : __('providers.saved');
    }

    /**
     * Hints de capacidades estructurados del endpoint (knowledge-bases D11
     * + add-decision-model-capability D2): architecture.vision (OpenRouter),
     * input_modalities/modalities (OpenAI-compatible), capabilities.image_input
     * y structured_outputs (Anthropic), supported_parameters con
     * response_format (OpenAI-compatible/other). Se registran en filas
     * NUEVAS y se fusionan aditivamente en las existentes.
     *
     * @param  array<string, mixed>|mixed  $entry
     * @return list<string>
     */
    protected function discoveredCapabilities(mixed $entry): array
    {
        if (! is_array($entry)) {
            return [];
        }

        $capabilities = is_array($entry['capabilities'] ?? null) ? $entry['capabilities'] : [];
        $architecture = is_array($entry['architecture'] ?? null) ? $entry['architecture'] : [];

        $visionHint =
            ($architecture['vision'] ?? null) === true
            || $this->modalitiesHint($architecture, 'input_modalities')
            || $this->modalitiesHint($architecture, 'modalities')
            || $this->modalitiesHint($entry, 'input_modalities')
            || $this->modalitiesHint($entry, 'modalities')
            || ((is_array($capabilities['image_input'] ?? null) ? ($capabilities['image_input']['supported'] ?? null) : null) === true);

        $decisionHint =
            ((is_array($capabilities['structured_outputs'] ?? null) ? ($capabilities['structured_outputs']['supported'] ?? null) : null) === true)
            || $this->supportedParameterHint($entry);

        $caps = [];
        if ($visionHint) {
            $caps[] = 'vision';
        }
        if ($decisionHint) {
            $caps[] = 'decision';
        }

        return $caps;
    }

    /**
     * Señal `decision` vía `supported_parameters` (OpenAI-compatible/other):
     * el formato trae la lista como array de strings (o, ocasionalmente,
     * como string separado por comas); se compara en minúsculas.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function supportedParameterHint(array $entry): bool
    {
        $value = $entry['supported_parameters'] ?? null;

        $tokens = [];
        if (is_string($value)) {
            $tokens = explode(',', $value);
        } elseif (is_array($value)) {
            $tokens = $value;
        }

        foreach ($tokens as $token) {
            if (is_string($token) && trim($token) !== '' && strtolower(trim($token)) === 'response_format') {
                return true;
            }
        }

        return false;
    }

    /**
     * Campos estructurales del endpoint (add-decision-model-capability D3):
     * `name` (display_name en Anthropic / name en OpenAI-compatible/other),
     * `context_window` (max_input_tokens en Anthropic / context_length en
     * OpenAI-compatible/other) y `max_tokens` (Anthropic). Solo lectura.
     *
     * @param  array<string, mixed>  $entry
     * @return array{name: ?string, context_window: ?int, max_tokens: ?int}
     */
    protected function discoveredFields(array $entry, string $format): array
    {
        $isAnthropic = $format === 'anthropic';

        $name = null;
        if ($isAnthropic) {
            $display = $entry['display_name'] ?? null;
            if (is_string($display) && trim($display) !== '') {
                $name = trim($display);
            }
        } else {
            $rawName = $entry['name'] ?? null;
            if (is_string($rawName) && trim($rawName) !== '') {
                $name = trim($rawName);
            }
        }

        $contextWindow = $isAnthropic
            ? $this->positiveInt($entry['max_input_tokens'] ?? null)
            : $this->positiveInt($entry['context_length'] ?? null);

        $maxTokens = $isAnthropic ? $this->positiveInt($entry['max_tokens'] ?? null) : null;

        return ['name' => $name, 'context_window' => $contextWindow, 'max_tokens' => $maxTokens];
    }

    /**
     * Un entero estricto positivo desde un campo del endpoint (los gateways
     * a veces lo mandan como string).
     */
    protected function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
            $n = (int) trim($value);

            return $n > 0 ? $n : null;
        }
        if (is_float($value) && $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Un campo de modalidades (object o lista) apunta a visión si su
     * valor contiene un token de imagen/visión.
     *
     * @param  array<string, mixed>  $source
     */
    protected function modalitiesHint(array $source, string $key): bool
    {
        $value = $source[$key] ?? null;

        if (is_string($value)) {
            $tokens = [$value];
        } elseif (is_array($value)) {
            $tokens = $value;
        } else {
            return false;
        }

        foreach ($tokens as $token) {
            if (is_string($token) && in_array(strtolower(trim($token)), ['image', 'vision', 'input_image', 'image_url'], true)) {
                return true;
            }
        }

        return false;
    }

    public function render(): View
    {
        // Catalogo compartido (D1): todo usuario autenticado ve TODOS los
        // proveedores; el scope por created_by se retira.
        $providers = ModelProvider::withCount('models')
            ->latest('id')
            ->get();

        // Impacto del borrado (D6): n.º de modelos y de agentes que usan
        // los modelos de cada proveedor, para el texto de confirmacion.
        $agentCounts = $this->agentCountsByProvider(
            $providers->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );

        $confirms = $providers->mapWithKeys(
            fn (ModelProvider $p): array => [
                $p->id => $this->providerConfirmText($p, (int) ($agentCounts[(int) $p->id] ?? 0)),
            ],
        );

        return view('livewire.providers.index', [
            'providers' => $providers,
            'confirms' => $confirms,
            'isAdmin' => Auth::user()->isAdmin(),
        ]);
    }

    /**
     * Agentes que usan los modelos de cada proveedor (D6: el borrado de un
     * proveedor deja a esos agentes sin modelo: la cadena es models
     * (cascadeOnDelete) -> agents.model_id (nullOnDelete) y el proxy lo
     * hace visible con un 422).
     *
     * @param  array<int>  $providerIds
     * @return array<int, int> providerId => n.º de agentes que usan sus modelos
     */
    protected function agentCountsByProvider(array $providerIds): array
    {
        $counts = [];
        foreach ($providerIds as $pid) {
            $counts[$pid] = 0;
        }

        Agent::query()
            ->whereNotNull('model_id')
            ->whereHas('model', fn ($q) => $q->whereIn('provider_id', $providerIds))
            // select explicit: el shortcut `model:provider_id` deja model=null
            // en esta version de Laravel (la clave no se anade sola).
            ->with(['model' => fn ($q) => $q->select('id', 'provider_id')])
            ->get()
            ->each(function (Agent $a) use (&$counts): void {
                $pid = $a->model?->provider_id;
                if ($pid !== null) {
                    $counts[(int) $pid] = ($counts[(int) $pid] ?? 0) + 1;
                }
            });

        return $counts;
    }

    protected function providerConfirmText(ModelProvider $p, int $agentCount): string
    {
        if ($p->models_count === 0 && $agentCount === 0) {
            return __('providers.delete').'?';
        }

        return __('providers.delete_impact', [
            'name' => $p->name,
            'models' => $p->models_count,
            'agents' => $agentCount,
        ]);
    }
}
