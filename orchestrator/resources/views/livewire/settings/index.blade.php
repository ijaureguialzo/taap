<div class="settings-system" x-data>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><x-icon name="gear" class="me-2" />{{ __('settings.system_title') }}</h1>
        <a href="{{ route('health.index') }}" wire:navigate class="btn btn-outline-secondary btn-sm">← {{ __('actions.back') }}</a>
    </div>

    {{-- Modelo del curador (agent-memory-and-communication D7) --}}
    <div class="card mb-4" style="max-width: 860px">
        <div class="card-header"><x-icon name="memory" class="me-1" />{{ __('settings.curator_model_title') }}</div>
        <div class="card-body">
            <p class="small text-muted">{{ __('settings.curator_model_hint') }}</p>
            <div class="mb-3">
                <label class="form-label small" for="modelo-curator">{{ __('settings.curator_model_label') }}</label>
                <select id="modelo-curator" wire:model="modeloCuratorId" class="form-select">
                    <option value="">— {{ __('settings.curator_model_none') }}</option>
                    @foreach ($models as $m)
                        <option value="{{ $m->id }}">{{ $m->name }} ({{ $m->provider?->name }})</option>
                    @endforeach
                </select>
                @error('modeloCuratorId')
                    <small class="text-danger d-block">{{ $message }}</small>
                @enderror
            </div>
            <button class="btn btn-primary btn-sm" wire:click="guardar"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
            <p class="small text-muted mt-3 mb-0">{{ __('settings.curator_model_current', ['model' => $models->firstWhere('id', $modeloCuratorId)?->name ?? __('settings.curator_model_none')]) }}</p>
        </div>
    </div>

    {{-- Bases de conocimiento (knowledge-bases D9) --}}
    <div class="card mb-4" style="max-width: 860px">
        <div class="card-header"><x-icon name="book" class="me-1" />{{ __('settings.knowledge_title') }}</div>
        <div class="card-body">
            <p class="small text-muted">{{ __('settings.knowledge_hint') }}</p>
            <div class="mb-3">
                <label class="form-label small" for="knowledge-embedding">{{ __('settings.knowledge_embedding_label') }}</label>
                <select id="knowledge-embedding" wire:model="knowledgeEmbeddingModelId" class="form-select">
                    <option value="">— {{ __('settings.knowledge_embedding_none') }}</option>
                    @foreach ($embeddingModels as $m)
                        <option value="{{ $m->id }}">{{ $m->name }} ({{ $m->provider?->name }})</option>
                    @endforeach
                </select>
                @error('knowledgeEmbeddingModelId')
                    <small class="text-danger d-block">{{ $message }}</small>
                @enderror
            </div>
            <div class="mb-3">
                <label class="form-label small" for="knowledge-vision">{{ __('settings.knowledge_vision_label') }}</label>
                <select id="knowledge-vision" wire:model="knowledgeVisionModelId" class="form-select">
                    <option value="">— {{ __('settings.knowledge_vision_none') }}</option>
                    @foreach ($visionModels as $m)
                        <option value="{{ $m->id }}">{{ $m->name }} ({{ $m->provider?->name }})</option>
                    @endforeach
                </select>
                @error('knowledgeVisionModelId')
                    <small class="text-danger d-block">{{ $message }}</small>
                @enderror
            </div>
            <button class="btn btn-primary btn-sm" wire:click="guardar"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
            <p class="small text-muted mt-3 mb-0">{{ __('settings.knowledge_embedding_current', ['model' => $embeddingModels->firstWhere('id', $knowledgeEmbeddingModelId)?->name ?? __('settings.knowledge_embedding_none')]) }}</p>
            <p class="small text-muted mt-1 mb-0">{{ __('settings.knowledge_vision_current', ['model' => $visionModels->firstWhere('id', $knowledgeVisionModelId)?->name ?? __('settings.knowledge_vision_none')]) }}</p>
            <p class="small text-muted mt-1 mb-0">{{ __('settings.knowledge_embedding_reembed_note') }}</p>
        </div>
    </div>

    {{-- Runtimes disponibles para creación (configure-agent-runtime-availability D3) --}}
    <div class="card mb-4" style="max-width: 860px">
        <div class="card-header"><x-icon name="robot" class="me-1" />{{ __('settings.runtimes_title') }}</div>
        <div class="card-body">
            <p class="small text-muted">{{ __('settings.runtimes_hint') }}</p>
            <div class="d-flex flex-column gap-2 mb-3">
                @foreach ($supportedRuntimes as $runtimeId)
                    <label class="form-check">
                        <input type="checkbox" class="form-check-input" wire:model.live="enabledRuntimes" value="{{ $runtimeId }}">
                        <span class="form-check-label">{{ \App\Enums\AgentRuntime::fromString($runtimeId)->label() }}</span>
                    </label>
                @endforeach
            </div>
            @error('enabledRuntimes')
                <small class="text-danger d-block">{{ $message }}</small>
            @enderror
            <button class="btn btn-primary btn-sm" wire:click="guardarRuntimes"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
            <p class="small text-muted mt-3 mb-0">{{ __('settings.runtimes_current', ['count' => count($enabledRuntimes), 'total' => count($supportedRuntimes)]) }}</p>
        </div>
    </div>

    {{-- Sala de lectura compartida (admin) --}}
    <div class="card mb-4" style="max-width: 860px">
        <div class="card-header"><x-icon name="bookmarks" class="me-1" />{{ __('settings.room_title') }}</div>
        <div class="card-body">
            @if ($usersWithRooms->isEmpty())
                <p class="text-muted small mb-0">{{ __('settings.room_empty') }}</p>
            @else
                <div class="d-flex gap-2 flex-wrap mb-3">
                    @foreach ($usersWithRooms as $u)
                        <button class="btn btn-sm {{ $salaUserId === $u->id ? 'btn-primary' : 'btn-outline-secondary' }}"
                                wire:click="salaSeleccionarUsuario({{ $u->id }})">
                            {{ $u->name }} <span class="badge bg-secondary">{{ $u->memory_rooms_count }}</span>
                        </button>
                    @endforeach
                </div>
                @if ($salaUserId)
                    <p class="small text-muted">
                        {{ __('settings.room_of', ['user' => $selectedRooms?->name ?? '—']) }}
                    </p>
                    @if ($salaRows->isEmpty())
                        <p class="small text-muted">{{ __('settings.room_empty') }}</p>
                    @else
                        <ul class="list-unstyled mb-0">
                            @foreach ($salaRows as $row)
                                <li class="border-bottom py-2" data-room-id="{{ $row->id }}">
                                    @if ($salaEditId === $row->id)
                                        <textarea wire:model="salaEditBody" rows="2" class="form-control form-control-sm mb-2"></textarea>
                                        @error('salaEditBody')
                                            <small class="text-danger d-block">{{ $message }}</small>
                                        @enderror
                                        <div class="d-flex gap-2 align-items-center">
                                            <button class="btn btn-primary btn-sm" wire:click="guardarEdicionSala"><x-icon name="check-lg" class="me-1" />{{ __('actions.save') }}</button>
                                            <button class="btn btn-outline-secondary btn-sm" wire:click="cancelarEdicionSala">{{ __('actions.cancel') }}</button>
                                        </div>
                                    @else
                                        <div class="d-flex justify-content-between align-items-start gap-2">
                                            <p class="mb-1 small flex-grow-1">{{ $row->entry_body }}</p>
                                            <div class="d-flex gap-1 flex-shrink-0 align-items-center">
                                                <span class="badge text-bg-secondary">{{ $row->entryAgent?->name ?? '#'.$row->entry_agent_id }}</span>
                                                <button class="btn btn-outline-secondary btn-sm" wire:click="abrirEdicionSala({{ $row->id }})"><x-icon name="pencil" class="me-1" />{{ __('actions.edit') }}</button>
                                                <button class="btn btn-outline-danger btn-sm" wire:click="borrarFilaSala({{ $row->id }})"
                                                        data-confirm="{{ __('settings.room_delete_confirm') }}">
                                                    <x-icon name="trash3" label="{{ __('settings.room_delete') }}" />
                                                </button>
                                            </div>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            @endif
        </div>
    </div>

    <script>
        (function () {
            const FLAG = '__taapSettingsSystemSetup_';
            if (window[FLAG]) return;
            window[FLAG] = true;
            document.addEventListener('click', (e) => {
                const btn = e.target && e.target.closest ? e.target.closest('[data-confirm]') : null;
                if (!btn) return;
                if (!btn.closest('.settings-system')) return;
                if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
            });
        })();
    </script>
</div>
