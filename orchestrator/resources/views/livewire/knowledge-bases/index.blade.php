<div class="knowledge-bases">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0"><x-icon name="book-open" class="me-2" />{{ __('knowledge.title') }}</h1>
            <p class="text-muted small mb-0">{{ __('knowledge.subtitle') }}</p>
        </div>
        <button class="btn btn-primary btn-sm" wire:click="startCreate">
            <x-icon name="plus-lg" class="me-1" />{{ __('knowledge.create') }}
        </button>
    </div>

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

    @if ($creating)
        <div class="card mb-4">
            <div class="card-body">
                <h2 class="h6 mb-3">{{ __('knowledge.create_title') }}</h2>
                <div class="row g-2 mb-3">
                    <div class="col-md-8">
                        <label class="form-label small" for="kb-name">{{ __('knowledge.name') }} *</label>
                        <input type="text" id="kb-name" wire:model="name" class="form-control" placeholder="{{ __('knowledge.name') }}…">
                        @error('name')<small class="text-danger">{{ $message }}</small>@enderror
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small" for="kb-desc">{{ __('knowledge.description') }}</label>
                        <textarea id="kb-desc" wire:model="description" class="form-control" rows="2" maxlength="2000"></textarea>
                        @error('description')<small class="text-danger">{{ $message }}</small>@enderror
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-primary btn-sm" wire:click="save"><x-icon name="check-lg" class="me-1" />{{ __('knowledge.save') }}</button>
                    <button class="btn btn-outline-secondary btn-sm" wire:click="cancel">{{ __('knowledge.cancel') }}</button>
                </div>
            </div>
        </div>
    @endif

    @if ($kbes->isEmpty())
        <div class="text-center text-muted py-5">
            <x-icon name="book-open" class="me-2" style="font-size: 2rem" />
            <p>{{ __('knowledge.empty') }}</p>
        </div>
    @else
        <div class="row g-3">
            @foreach ($kbes as $kb)
                <div class="col-md-6 col-lg-4">
                    <div class="card h-100">
                        <div class="card-body d-flex flex-column">
                            <h3 class="h5 mb-1">
                                <a href="{{ route('knowledge-bases.show', $kb['id']) }}" wire:navigate class="text-decoration-none">{{ $kb['name'] }}</a>
                            </h3>
                            <small class="text-muted mb-2">{{ $kb['owner'] }}</small>
                            @if ($kb['description'])
                                <p class="small text-secondary mb-2">{{ $kb['description'] }}</p>
                            @endif
                            <div class="small text-muted mt-auto">
                                <span class="badge bg-secondary">{{ $kb['files_count'] }} <small class="fw-normal">{{ __('knowledge.files') }}</small></span>
                                <span class="badge bg-secondary">{{ $kb['agents_count'] }} <small class="fw-normal">{{ __('knowledge.agents_title') }}</small></span>
                                @if ($kb['share_level'])
                                    <span class="badge bg-info text-dark">{{ $kb['share_level'] === 'read_write' ? __('knowledge.share_all_read_write') : __('knowledge.share_all_read') }}</span>
                                @endif
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-2">
                                <a href="{{ route('knowledge-bases.show', $kb['id']) }}" wire:navigate class="btn btn-sm btn-outline-primary">{{ __('knowledge.files') }}</a>
                                @if ($kb['can_write'])
                                    <button class="btn btn-sm btn-outline-danger" wire:click="delete({{ $kb['id'] }})" data-confirm="{{ __('knowledge.delete_confirm', ['name' => $kb['name']]) }}">
                                        <x-icon name="trash3" />
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <script>
        (function () {
            const FLAG = '__taapKbIndexSetup_';
            if (window[FLAG]) return;
            window[FLAG] = true;
            document.addEventListener('click', (e) => {
                const btn = e.target && e.target.closest ? e.target.closest('[data-confirm]') : null;
                if (!btn) return;
                if (!btn.closest('.knowledge-bases')) return;
                if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
            });
        })();
    </script>
</div>
