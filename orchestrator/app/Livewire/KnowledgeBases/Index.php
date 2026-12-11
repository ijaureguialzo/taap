<?php

namespace App\Livewire\KnowledgeBases;

use App\Models\KnowledgeBase;
use App\Services\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Listado de bases de conocimiento (knowledge-bases D6/D8): acceso por
 * usuario (owner/admin/shares), alta (cualquiera puede crear la suya) y
 * borrado (owner/admin).
 */
class Index extends Component
{
    public bool $creating = false;

    public string $name = '';

    public string $description = '';

    public ?string $error = null;

    public function startCreate(): void
    {
        $this->reset('name', 'description', 'error');
        $this->creating = true;
    }

    public function cancel(): void
    {
        $this->reset('name', 'description', 'error');
        $this->creating = false;
    }

    public function save(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = Auth::user();

        $kb = KnowledgeBase::create([
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'owner_id' => $user->id,
        ]);

        app(AuditLogger::class)->log($user, 'knowledge_base.created', 'knowledge_base', (string) $kb->id, [
            'name' => $kb->name,
        ]);

        $this->cancel();
        session()->flash('success', __('knowledge.created'));
        $this->redirectRoute('knowledge-bases.show', $kb->id, navigate: true);
    }

    public function delete(int $id): void
    {
        $user = Auth::user();
        $kb = KnowledgeBase::whereKey($id)->first();

        if (! $kb || $kb->effectiveLevelFor($user) === null) {
            return;
        }

        if (! $kb->canWriteFor($user)) {
            session()->flash('error', 'No tienes permiso para eliminar esta base.');

            return;
        }

        $slug = $kb->slug;
        app(AuditLogger::class)->log($user, 'knowledge_base.deleted', 'knowledge_base', (string) $kb->id, [
            'name' => $kb->name,
        ]);

        // Borrar archivos originales en disco (el resto lo gestiona el cascade)
        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$slug;
        if (is_dir($kbDir)) {
            $this->removeDirectory($kbDir);
        }

        $kb->delete();

        session()->flash('success', __('knowledge.deleted'));
    }

    protected function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    public function render(): View
    {
        $user = Auth::user();

        $kbes = KnowledgeBase::with('owner')->orderByDesc('created_at')->get()
            ->filter(fn (KnowledgeBase $kb) => $kb->effectiveLevelFor($user) !== null)
            ->values()
            ->map(fn (KnowledgeBase $kb) => [
                'id' => $kb->id,
                'name' => $kb->name,
                'slug' => $kb->slug,
                'description' => $kb->description,
                'owner' => $kb->owner?->name ?? '—',
                'share_level' => $kb->share_level,
                'files_count' => $kb->files()->count(),
                'shares_count' => $kb->shares()->count(),
                'agents_count' => $kb->agentConnections()->count(),
                'level' => $kb->effectiveLevelFor($user),
                'can_write' => $kb->canWriteFor($user),
            ]);

        return view('livewire.knowledge-bases.index', [
            'kbes' => $kbes,
        ]);
    }
}
