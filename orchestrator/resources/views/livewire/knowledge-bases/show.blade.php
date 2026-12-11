<div class="knowledge-base-show" data-kb-id="{{ $kb->id }}">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h3 mb-0"><x-icon name="book-open" class="me-2" />{{ $kb->name }}</h1>
            <small class="text-muted">{{ $kb->owner?->name ?? '—' }}</small>
            @if ($kb->description)
                <p class="text-muted small mt-1 mb-0">{{ $kb->description }}</p>
            @endif
        </div>
        <a href="{{ route('knowledge-bases.index') }}" wire:navigate class="btn btn-outline-secondary btn-sm"><x-icon name="arrow-left" class="me-1" />{{ __('actions.back') }}</a>
    </div>

    @if ($success)
        <div class="alert alert-success py-2 small">{{ $success }}</div>
    @endif
    @if ($error)
        <div class="alert alert-danger py-2 small">{{ $error }}</div>
    @endif

    {{-- Archivos --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="file-earmark-text" class="me-1" />{{ __('knowledge.files') }}</div>
        <div class="card-body">
            @if ($canWrite)
                <div class="d-flex gap-2 align-items-center mb-2">
                    <input type="file" wire:model="uploadFile" class="form-control form-control-sm"
                           x-on:livewire-upload-error="$wire.onUploadError()">
                    <button class="btn btn-primary btn-sm" wire:click="doUpload" wire:disabled="!$uploadFile">
                        <x-icon name="cloud-arrow-up" class="me-1" />{{ __('knowledge.upload') }}
                    </button>
                </div>
                <p class="text-muted small mb-2">{{ __('knowledge.upload_hint') }}</p>
            @endif

            @error('uploadFile')
                <div class="alert alert-danger small py-2 mb-2">{{ $message }}</div>
            @enderror

            @if ($files->isEmpty())
                <p class="text-muted small mb-0">{{ __('knowledge.no_files') }}</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr class="table-light">
                                <th>{{ __('knowledge.name') }}</th>
                                <th>{{ __('knowledge.files') }}</th>
                                <th>Estado</th>
                                <th class="text-end">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($files as $file)
                                <tr data-file-id="{{ $file['id'] }}">
                                    <td class="small">{{ $file['original_name'] }}</td>
                                    <td class="small text-muted">{{ number_format($file['size_bytes'] / 1024, 1) }} KB</td>
                                    <td>
                                        @php $status = $file['status']; @endphp
                                        <span class="badge bg-{{ $status === 'ready' ? 'success' : ($status === 'failed' ? 'danger' : ($status === 'converting' ? 'warning' : 'secondary')) }}">
                                            {{ __('knowledge.statuses.'.$status) }}
                                        </span>
                                        @if ($status === 'failed' && $file['error_message'])
                                            <br><small class="text-muted">{{ $file['error_message'] }}</small>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        @if ($canWrite)
                                            <button class="btn btn-sm btn-outline-secondary me-1" wire:click="reprocess({{ $file['id'] }})" data-confirm="{{ __('knowledge.reprocess_confirm', ['name' => $file['original_name']]) }}">
                                                <x-icon name="arrow-repeat" />
                                            </button>
                                            <button class="btn btn-sm btn-outline-danger" wire:click="deleteFile({{ $file['id'] }})" data-confirm="{{ __('knowledge.delete_file_confirm', ['name' => $file['original_name']]) }}">
                                                <x-icon name="trash3" />
                                            </button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- Compartición --}}
    <div class="card mb-4">
        <div class="card-header"><x-icon name="people" class="me-1" />{{ __('knowledge.shares_title') }}</div>
        <div class="card-body">
            @if ($canWrite)
                <form wire:submit="saveShareLevel($shareLevel ? $shareLevel : null)" class="mb-3">
                    <label class="form-label small" for="share-all">{{ __('knowledge.share_level_title') }}</label>
                    <select id="share-all" wire:model="shareLevel" class="form-select form-select-sm">
                        <option value="">— {{ __('knowledge.share_all_none') }}</option>
                        <option value="read">{{ __('knowledge.share_all_read') }}</option>
                        <option value="read_write">{{ __('knowledge.share_all_read_write') }}</option>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary mt-2"><x-icon name="check-lg" class="me-1" />{{ __('knowledge.save') }}</button>
                </form>

                <form wire:submit="addShare($newShareUserId, $newShareLevel)" class="d-flex gap-2 align-items-end">
                    <div class="flex-grow-1">
                        <label class="form-label small" for="share-user">{{ __('knowledge.shares_title') }}</label>
                        <select id="share-user" wire:model="newShareUserId" class="form-select form-select-sm">
                            <option value="">—</option>
                            @foreach ($users as $u)
                                @if ($u->id === $kb->owner_id)
                                    @continue
                                @endif
                                <option value="{{ $u->id }}">{{ $u->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label small" for="share-level">Nivel</label>
                        <select id="share-level" wire:model="newShareLevel" class="form-select form-select-sm">
                            <option value="read">{{ __('knowledge.share_level_read') }}</option>
                            <option value="read_write">{{ __('knowledge.share_level_read_write') }}</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-sm btn-outline-primary"><x-icon name="plus-lg" class="me-1" />{{ __('knowledge.share_add') }}</button>
                </form>
            @endif

            @if ($shares->isEmpty())
                <p class="text-muted small mt-3 mb-0">{{ __('knowledge.no_shares') }}</p>
            @else
                <ul class="list-unstyled mt-3 mb-0">
                    @foreach ($shares as $share)
                        <li class="d-flex justify-content-between align-items-center border-bottom py-2">
                            <span class="small">{{ $share['user'] }}</span>
                            <span class="d-flex align-items-center gap-2">
                                <span class="badge bg-secondary">{{ $share['level'] === 'read_write' ? __('knowledge.share_level_read_write') : __('knowledge.share_level_read') }}</span>
                                @if ($canWrite)
                                    <button class="btn btn-sm btn-outline-danger" wire:click="removeShare({{ $share['id'] }})">
                                        <x-icon name="x-lg" />
                                    </button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- Agentes conectados --}}
    <div class="card">
        <div class="card-header"><x-icon name="robot" class="me-1" />{{ __('knowledge.agents_title') }}</div>
        <div class="card-body">
            @if ($allAgents->isEmpty())
                <p class="text-muted small mb-0">{{ __('knowledge.no_agents') }}</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($allAgents as $agent)
                        @php $isConnected = $connected->firstWhere('agent_id', $agent->id); @endphp
                        <li class="d-flex justify-content-between align-items-center border-bottom py-2">
                            <span class="small"><x-icon name="robot" class="me-1" />{{ $agent->name }}</span>
                            @if ($canWrite)
                                @if ($isConnected)
                                    <button class="btn btn-sm btn-outline-secondary" wire:click="toggleAgent({{ $agent->id }})">
                                        <x-icon name="check-lg" class="me-1" />{{ __('knowledge.connected') }}
                                    </button>
                                @else
                                    <button class="btn btn-sm btn-outline-primary" wire:click="toggleAgent({{ $agent->id }})">
                                        <x-icon name="plus-lg" class="me-1" />{{ __('knowledge.connect') }}
                                    </button>
                                @endif
                            @else
                                <span class="badge bg-secondary">{{ $isConnected ? __('knowledge.connected') : '' }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <script>
        (function () {
            const FLAG = '__taapKbShowSetup_';
            if (window[FLAG]) return;
            window[FLAG] = true;
            document.addEventListener('click', (e) => {
                const btn = e.target && e.target.closest ? e.target.closest('[data-confirm]') : null;
                if (!btn) return;
                if (!btn.closest('.knowledge-base-show')) return;
                if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
            });
        })();
    </script>
</div>
