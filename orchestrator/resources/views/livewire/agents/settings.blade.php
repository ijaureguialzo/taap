<div class="agent-settings" data-agent-id="{{ $agent->id }}" style="max-width: 860px">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div class="d-flex align-items-center gap-3">
            <div>
                <h1 class="h3 mb-0"><x-icon name="gear" class="me-2" />{{ __('agents.advanced_title') }}</h1>
                <div class="text-muted">{{ $agent->name }}</div>
            </div>
            <x-status-badge :status="$agent->status" />
        </div>
        <a href="{{ route('agents.show', $agent) }}" wire:navigate class="btn btn-outline-secondary btn-sm">
            <x-icon name="arrow-left" label="{{ __('actions.back') }}" />{{ __('actions.back') }}
        </a>
    </div>

    {{-- Configuracion --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="gear" class="me-1" />{{ __('actions.edit') }}</div>
        <div class="card-body">
            <div class="mb-2">
                <label class="form-label small">{{ __('agents.model') }}</label>
                <select wire:model="model_id" class="form-select form-select-sm">
                    <option value="">—</option>
                    @foreach ($models as $m)
                        <option value="{{ $m->id }}">{{ $m->name }} ({{ $m->provider?->name }})</option>
                    @endforeach
                </select>
            </div>
            <div class="mb-2">
                <label class="form-label small">{{ __('agents.system_prompt') }}</label>
                <textarea wire:model="system_prompt" rows="3" class="form-control form-control-sm"></textarea>
            </div>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" wire:model="internet_enabled" id="d-internet">
                <label class="form-check-label small" for="d-internet">{{ __('agents.internet') }}</label>
            </div>
            <div class="mb-2">
                <label class="form-label small" for="d-allowed-sites">{{ __('agents.allowed_sites') }}</label>
                <textarea id="d-allowed-sites" wire:model="allowed_sites_text" rows="3"
                          class="form-control form-control-sm" placeholder="example.com"
                          x-bind:disabled="!$wire.internet_enabled"
                          @if (! $internet_enabled) disabled @endif></textarea>
                <small class="text-muted">{{ __('agents.allowed_sites_hint') }}</small>
                <small x-cloak x-show="!$wire.internet_enabled" class="text-muted d-block">{{ __('agents.allowed_sites_ignored') }}</small>
                @error('allowed_sites_text')
                    <small class="text-danger d-block">{{ $message }}</small>
                @enderror
            </div>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" wire:model="auto_restart" id="d-restart">
                <label class="form-check-label small" for="d-restart">{{ __('agents.auto_restart') }}</label>
            </div>
            <div class="border rounded p-2 mb-3">
                <label class="form-label small fw-semibold"><x-icon name="gear" class="me-1" />{{ __('agents.limits') }}</label>
                <div class="row g-2 align-items-center">
                    <div class="col-6">
                        <label class="form-label small text-muted" for="d-cpu">{{ __('agents.limits_cpu') }}</label>
                        <input type="number" step="0.25" min="0" max="32" id="d-cpu"
                               wire:model="cpu" class="form-control form-control-sm @error('cpu') is-invalid @enderror"
                               placeholder="2">
                        @error('cpu')<small class="text-danger d-block">{{ $message }}</small>@enderror
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted" for="d-memory">{{ __('agents.limits_memory') }}</label>
                        <input type="text" id="d-memory" wire:model="memory"
                               class="form-control form-control-sm @error('memory') is-invalid @enderror"
                               placeholder="512m">
                        @error('memory')<small class="text-danger d-block">{{ $message }}</small>@enderror
                    </div>
                </div>
                <small class="text-muted d-block mt-1">{{ __('agents.limits_hint') }}</small>
            </div>
            <button class="btn btn-primary btn-sm" wire:click="saveConfig"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
        </div>
    </div>

    {{-- Memoria (agent-memory-and-communication 2.1) --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="bookmarks" class="me-1" />{{ __('agents.memory_title') }}</div>
        <div class="card-body">
            <div class="d-flex gap-2 mb-3">
                <input type="text" wire:model.live.debounce.300ms="memoriaBusqueda"
                       class="form-control form-control-sm flex-grow-1"
                       placeholder="{{ __('agents.memory_search_ph') }}">
                <button class="btn btn-outline-secondary btn-sm" wire:click="crearMemoria"><x-icon name="plus-lg" class="me-1" />{{ __('agents.memory_add') }}</button>
                <button class="btn btn-outline-primary btn-sm" wire:click="compartirMemoria"><x-icon name="share" class="me-1" />{{ __('agents.memory_share') }}</button>
            </div>
            <div class="mb-2">
                <textarea wire:model="memoriaNueva" rows="2" class="form-control form-control-sm"
                          placeholder="{{ __('agents.memory_new_ph') }}"></textarea>
            </div>
            <small class="text-muted d-block mb-2">{{ __('agents.memory_share_hint') }}</small>
            @if ($memorias->isEmpty())
                <p class="text-muted small mb-2">{{ trim($memoriaBusqueda) === '' ? __('agents.memory_empty') : __('agents.memory_no_results') }}</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($memorias as $m)
                        <li class="border-bottom py-2" data-memory-id="{{ $m->id }}">
                            @if ($memoriaEditId === $m->id)
                                <textarea wire:model="memoriaEditBody" rows="2" class="form-control form-control-sm mb-2"></textarea>
                                @error('memoriaEditBody')
                                    <small class="text-danger d-block">{{ $message }}</small>
                                @enderror
                                <div class="d-flex gap-2 align-items-center">
                                    <button class="btn btn-primary btn-sm" wire:click="guardarEdicionMemoria"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
                                    <button class="btn btn-outline-secondary btn-sm" wire:click="cancelarEdicionMemoria">{{ __('actions.cancel') }}</button>
                                </div>
                            @else
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div class="flex-grow-1">
                                        <p class="mb-1 small">{{ $m->body }}</p>
                                        <small class="text-muted">
                                            <span class="badge text-bg-secondary">{{ $m->created_by === 'agent' ? __('agents.memory_agent') : __('agents.memory_user') }}</span>
                                            {{ $m->created_at?->diffForHumans() }}
                                        </small>
                                    </div>
                                    <div class="d-flex gap-1 flex-shrink-0">
                                        <button class="btn btn-outline-secondary btn-sm" wire:click="abrirEdicionMemoria({{ $m->id }})"><x-icon name="pencil" class="me-1" />{{ __('actions.edit') }}</button>
                                        <button class="btn btn-outline-danger btn-sm" wire:click="borrarMemoria({{ $m->id }})"
                                                data-confirm="{{ __('agents.memory_delete_confirm') }}">
                                            <x-icon name="trash3" label="{{ __('agents.memory_delete') }}" />
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- Bases de conocimiento (knowledge-bases D6) --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="book" class="me-1" />{{ __('agents.knowledge_bases') }}</div>
        <div class="card-body">
            @if ($knowledgeBases->isEmpty())
                <p class="text-muted small mb-0">—</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($knowledgeBases as $kb)
                        @php $isConnected = in_array($kb->id, $connectedKbIds, true); @endphp
                        <li class="d-flex align-items-center gap-2 border-bottom py-2" data-kb-id="{{ $kb->id }}">
                            <x-icon name="book" class="me-1" />
                            <div class="flex-grow-1">
                                <span class="small fw-semibold">{{ $kb->name }}</span>
                                @if ($kb->description)
                                    <span class="text-muted small"> — {{ $kb->description }}</span>
                                @endif
                            </div>
                            <button class="btn btn-sm {{ $isConnected ? 'btn-outline-secondary' : 'btn-outline-primary' }}"
                                    wire:click="toggleKnowledgeBase({{ $kb->id }})">
                                {{ $isConnected ? __('agents.disconnect') : __('agents.connect') }}
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- Carpetas del FS compartido (shared-filesystem 7.1) --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="folder2" class="me-1" />{{ __('agents.fs_folders') }}</div>
        <div class="card-body">
            @forelse ($fsMounts as $m)
                <div class="d-flex align-items-center gap-2 mb-2">
                    <code class="small flex-grow-1 break-all">{{ $m['display'] }}</code>
                    @if ($m['external'])
                        <span class="badge text-bg-secondary" title="{{ __('agents.fs_external') }}">{{ __('agents.fs_external') }}</span>
                    @endif
                    <select class="form-select form-select-sm w-auto"
                            x-on:change="$wire.updateFsMode('{{ $m['id'] }}', $event.target.value)">
                        @foreach (['disabled' => 'fs_mode.disabled', 'read_only' => 'fs_mode.read_only', 'read_write' => 'fs_mode.read_write'] as $value => $label)
                            <option value="{{ $value }}" @selected($m['mode'] === $value)>{{ __('agents.'.$label) }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-outline-danger btn-sm" wire:click="removeFsMount('{{ $m['id'] }}')"
                            data-confirm="{{ __('agents.fs_removed') }}">
                        <x-icon name="trash3" label="{{ __('agents.fs_remove') }}" class="me-1" />
                    </button>
                </div>
            @empty
                <p class="text-muted small mb-2">{{ __('agents.fs_empty') }}</p>
            @endforelse

            <div class="border rounded p-2 mt-2">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <button class="btn btn-outline-secondary btn-sm" wire:click="fsBrowseTo('/')">/
                    </button>
                    <code class="small flex-grow-1 break-all">{{ $fsBrowse }}</code>
                    <button class="btn btn-outline-secondary btn-sm" wire:click="fsSelectDir">{{ __('agents.fs_select') }}</button>
                </div>
                <table class="table table-sm table-bordered align-middle mb-2">
                    <tbody>
                        @forelse ($fsEntries as $e)
                            <tr>
                                <td>
                                    <button class="btn btn-link btn-sm p-0 text-start" wire:click="fsBrowseTo('{{ $fsBrowse === '/' ? '/' : rtrim($fsBrowse, '/') }}/{{ $e['name'] }}')">
                                        <x-icon name="folder2" class="me-1" />{{ $e['name'] }}
                                    </button>
                                </td>
                                <td class="text-end small text-muted">{{ __('files.type.dir') }}</td>
                            </tr>
                        @empty
                            <tr><td class="text-muted small">{{ __('files.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="d-flex gap-2">
                    <input type="text" wire:model="newFsPath" class="form-control form-control-sm flex-grow-1"
                           placeholder="{{ __('agents.fs_path_ph') }}" wire:keydown.enter="addFsMount">
                    <select wire:model="newFsMode" class="form-select form-select-sm w-auto">
                        @foreach (['disabled' => 'fs_mode.disabled', 'read_only' => 'fs_mode.read_only', 'read_write' => 'fs_mode.read_write'] as $value => $label)
                            <option value="{{ $value }}">{{ __('agents.'.$label) }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-primary btn-sm" wire:click="addFsMount"><x-icon name="plus-lg" class="me-1" />{{ __('agents.fs_add') }}</button>
                </div>
                @if ($fsError)
                    <div class="text-danger small mt-1">{{ $fsError }}</div>
                @endif
            </div>
        </div>
    </div>

    {{-- Borrado --}}
    <div class="card border-danger">
        <div class="card-body py-2">
            <button class="btn btn-outline-danger btn-sm" wire:click="delete"
                    data-confirm="{{ __('agents.delete_confirm') }}">
                <x-icon name="trash3" label="{{ __('agents.delete') }}" class="me-1" />{{ __('agents.delete') }}
            </button>
        </div>
    </div>

    <script>
        // Confirm de borrado por DELEGACION en `document` (sobrevive a
        // cualquier morph; un listener unido al nodo moria si el boton
        // se reemplaza). Un solo listener para toda la vida de la pagina.
        (() => {
            const FLAG = '__taapSettingsSetup_' + {{ $agent->id }};
            // Flag a nivel de window (NO en el nodo): el morph de Livewire
            // re-sincroniza los atributos del nodo raiz con el HTML del
            // servidor y BORRA cualquier data-attr client-only; un flag en
            // el nodo se perdia en el primer update.
            if (window[FLAG]) return;
            window[FLAG] = true;
            if (!window['__taapSettingsConfirm_' + {{ $agent->id }}]) {
                window['__taapSettingsConfirm_' + {{ $agent->id }}] = true;
                document.addEventListener('click', (e) => {
                    const btn = e.target && e.target.closest ? e.target.closest('[data-confirm]') : null;
                    if (!btn) return;
                    if (!btn.closest('.agent-settings[data-agent-id="' + {{ $agent->id }} + '"]')) return;
                    if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
                });
            }
        })();
    </script>
</div>
