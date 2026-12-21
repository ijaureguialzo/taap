<div wire:init="$set('liveStatus', [])" class="agents-index" data-agent-count="{{ $agents->count() }}">
    {{-- El aviso de las acciones (arrancar/parar/reiniciar/selección) se
         muestra AQUI (dentro del componente): en una actualización Livewire el
         layout no se re-renderiza. El flash se consume al terminar la
         actualización (aviso de un uso). --}}
    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show">
            {{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><x-icon name="robot" class="me-2" />{{ __('agents.title') }}</h1>
        <a href="{{ route('agents.create') }}" class="btn btn-primary">
            <x-icon name="plus-lg" class="me-1" />{{ __('agents.new') }}
        </a>
    </div>

    <div class="mb-3">
        <input type="search" wire:model.live.300ms="search"
               class="form-control" style="max-width: 320px"
               placeholder="{{ __('agents.title') }}…" />
    </div>

    @if ($agents->isEmpty())
        <div class="card">
            <div class="card-body text-center text-muted py-5">
                <p class="fs-5 mb-1">{{ __('agents.empty') }}</p>
                @if (! $canCreate)
                    <p class="small">{{ __('agents.quota') }}</p>
                @endif
            </div>
        </div>
    @else
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="text-center">
                                <input type="checkbox" class="form-check-input"
                                       wire:click="toggleSelectAll()"
                                       data-select-all
                                       data-indeterminate="{{ $indeterminate ? 'true' : 'false' }}"
                                       @checked($allSelected)
                                       aria-label="{{ __('agents.select_all') }}">
                            </th>
                            <th>{{ __('agents.name') }}</th>
                            <th>{{ __('agents.runtime') }}</th>
                            <th>{{ __('agents.model') }}</th>
                            <th>{{ __('agents.status') }}</th>
                            <th>{{ __('agents.container') }}</th>
                            <th class="text-end">{{ __('agents.ip') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($agents as $agent)
                            @php
                                $live = $this->liveStatus[$agent->id] ?? null;
                                $status = $live ? \App\Enums\AgentStatus::fromString($live) : $agent->status;
                                $isRunning = $status->isRunning();
                            @endphp
                            <tr wire:navigate>
                                <td class="text-center">
                                    <input type="checkbox" class="form-check-input"
                                           wire:click="toggleSelect({{ $agent->id }})"
                                           @checked(in_array($agent->id, $selected, true))
                                           aria-label="{{ $agent->name }}">
                                </td>
                                <td>
                                    <a href="{{ route('agents.show', $agent) }}" class="fw-semibold text-decoration-none" wire:navigate>
                                        {{ $agent->name }}
                                    </a>
                                    @if ($agent->description)
                                        <div class="small text-muted">{{ \Illuminate\Support\Str::limit($agent->description, 60) }}</div>
                                    @endif
                                </td>
                                <td><span class="badge bg-secondary">{{ $agent->runtime->value }}</span></td>
                                <td class="small">{{ $agent->model?->name ?? '—' }}</td>
                                <td>
                                <x-status-badge :status="$status" :agent-id="$agent->id" />
                                </td>
                                <td>
                                    <button class="btn btn-sm {{ $isRunning ? 'btn-outline-warning' : 'btn-success' }}"
                                            wire:click="{{ $isRunning ? 'stopAgent' : 'startAgent' }}({{ $agent->id }})">
                                        <x-icon :name="$isRunning ? 'stop-circle' : 'play-fill'" class="me-1" />
                                        {{ $isRunning ? __('agents.stop') : __('agents.start') }}
                                    </button>
                                    <button class="btn btn-sm btn-outline-secondary"
                                            wire:click="restartAgent({{ $agent->id }})"
                                            @disabled(! $agent->container_name)>
                                        <x-icon name="arrow-repeat" class="me-1" />
                                        {{ __('agents.restart') }}
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger"
                                            wire:click="deleteAgent({{ $agent->id }})"
                                            data-confirm="{{ __('agents.delete_confirm') }}"
                                            aria-label="{{ __('agents.delete') }}">
                                        <x-icon name="trash3" class="me-1" />
                                        {{ __('agents.delete') }}
                                    </button>
                                </td>
                                <td class="text-end small text-muted">{{ $agent->ip ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="7">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <span class="small text-muted">{{ __('agents.selected_count', ['count' => $selectedCount]) }}</span>
                                    <div class="d-flex gap-2">
                                        <button class="btn btn-sm btn-primary"
                                                wire:click="startSelected()"
                                                @disabled($selectedCount === 0)>
                                            <x-icon name="play-fill" class="me-1" />
                                            {{ __('agents.start_selected') }}
                                        </button>
                                        <button class="btn btn-sm btn-outline-warning"
                                                wire:click="stopSelected()"
                                                @disabled($selectedCount === 0)>
                                            <x-icon name="stop-circle" class="me-1" />
                                            {{ __('agents.stop_selected') }}
                                        </button>
                                        <button class="btn btn-sm btn-outline-secondary"
                                                wire:click="restartSelected()"
                                                @disabled($selectedCount === 0)>
                                            <x-icon name="arrow-repeat" class="me-1" />
                                            {{ __('agents.restart_selected') }}
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger"
                                                wire:click="deleteSelected()"
                                                data-confirm="{{ __('agents.delete_selected_confirm', ['count' => $selectedCount]) }}"
                                                @disabled($selectedCount === 0)>
                                            <x-icon name="trash3" class="me-1" />
                                            {{ __('agents.delete_selected') }}
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="mt-3">
            {{ $agents->links() }}
        </div>
    @endif

    <script>
        // Confirmación de borrado (fila y masiva): un listener delegado en
        // `document` para toda la vida de la página (un listener unido al
        // nodo moría si el botón se reemplazaba). Idempotente por página.
        (() => {
            const FLAG = '__taapAgentsIndexConfirm';
            if (window[FLAG]) return;
            window[FLAG] = true;
            document.addEventListener('click', (e) => {
                const btn = e.target && e.target.closest ? e.target.closest('[data-confirm]') : null;
                if (!btn) return;
                if (!btn.closest('.agents-index')) return;
                if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
            });
        })();

        // Estado en vivo (4.1): un canal público `agent.{id}` por agente
        // visible, vía el helper compartido (re-suscripción 30 s +
        // connected). Antes usaba `Echo.private` (el canal difunde sin
        // auth: con private la web no resolvía el authentication endpoint
        // y los badges quedaban congelados) y sin re-suscripción.
        // Este <script> inline corre ANTES que los módulos (app.js y
        // livewire.js): si las dependencias aun no existen, reintenta.
        (() => {
            const root = document.querySelector('.agents-index');
            if (!root) return;

            const FLAG = '__taapAgentsIndexSetup';
            // Resuelve la INSTANCIA actual del componente en cada evento: el
            // morph del padre re-hidrata el componente y la instancia
            // capturada una sola vez queda muerta (los updates morirían
            // en silencio).
            const currentWire = () => {
                const el = document.querySelector('.agents-index');
                return el ? window.Livewire.find(el.getAttribute('wire:id')) : null;
            };
            const setup = () => {
                if (window[FLAG]) return; // idempotente
                window[FLAG] = true;
                try {
                    root.querySelectorAll('[data-agent-id]').forEach(el => {
                        const id = el.dataset.agentId;
                        window.TaapAgents.subscribeAgent(id, (payload) => {
                            if (payload.type !== 'status.change') return;
                            const s = payload.payload?.status;
                            if (!s) return;
                            const wire = currentWire();
                            if (wire) wire.receiveAgentEvent(payload);
                            // El badge de la fila (el nodo puede haber sido
                            // sustituido por un morph: se resuelve de nuevo).
                            const badge = (el.closest('tr') || el).querySelector('.live-status[data-status-map]');
                            if (badge) window.TaapAgents.applyStatus(badge, s);
                        });
                    });
                } catch (e) {
                    window[FLAG] = false; // permitir retry
                    console.warn('taap: agents-index setup', e);
                }
            };
            const ready = () => window.TaapAgents && window.Livewire;
            if (ready()) {
                setup();
            } else {
                let tries = 0;
                const timer = setInterval(() => {
                    if (ready()) setup();
                    if (window[FLAG] || ++tries > 200) clearInterval(timer); // ~10s
                }, 50);
            }
        })();

        // Checkbox «Seleccionar todos»: estado indeterminado computado en
        // render (la propiedad `.indeterminate` del DOM no viaja en el HTML,
        // se aplica aquí). El morph no resetea propiedades del DOM: se re-
        // aplica tras cada morph y al cargar.
        (() => {
            const apply = () => {
                const box = document.querySelector('[data-select-all]');
                if (box) box.indeterminate = box.dataset.indeterminate === 'true';
            };
            apply();
            const hook = () => {
                if (window.Livewire && window.Livewire.hook) {
                    window.Livewire.hook('morphed', apply);
                    return true;
                }
                return false;
            };
            if (!hook()) {
                let tries = 0;
                const timer = setInterval(() => {
                    if (hook()) clearInterval(timer);
                    else if (++tries > 200) clearInterval(timer);
                }, 50);
            }
        })();
    </script>
</div>
