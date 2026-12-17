<?php

namespace App\Livewire\KnowledgeBases;

use App\Jobs\KnowledgeIngest;
use App\Models\Agent;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportFileUploads\WithFileUploads;

/**
 * Detalle de base de conocimiento (knowledge-bases D8): archivos (subida,
 * estados, reprocesos, borrado), shares + alcance de compartición, y
 * conexiones de agentes. Escritura: owner + admin + read_write (mismo
 * criterio que la compartición).
 */
class Show extends Component
{
    use WithFileUploads;

    public KnowledgeBase $kb;

    /** @var UploadedFile|TemporaryUploadedFile|string|null */
    public $uploadFile = null;

    /** @var bool El temp upload fue rechazado (p. ej. por el tope de tamano) */
    public bool $tempUploadErrored = false;

    public ?string $error = null;

    public ?string $success = null;

    /* shares */
    public ?int $newShareUserId = null;

    public string $newShareLevel = 'read';

    /* scope "all" */
    public ?string $shareLevel = null;

    public function mount(KnowledgeBase $kb): void
    {
        $user = Auth::user();

        if (! $user || $kb->effectiveLevelFor($user) === null) {
            abort(404);
        }

        $this->kb = $kb;
        $this->shareLevel = $kb->share_level;

    }

    /* ────── acciones ────── */

    /**
     * Sube el archivo al directorio del KB y encola la ingesta.
     */
    public function doUpload(): void
    {
        $user = Auth::user();

        if (! $user || ! $this->kb->canWriteFor($user)) {
            $this->error = 'No tienes permiso para subir archivos a esta base.';

            return;
        }

        $source = null;
        $name = null;

        // Forma real (request/synth): TemporaryUploadedFile; en tests o forma
        // deshidratada: la path firmada como string.
        if ($this->uploadFile instanceof TemporaryUploadedFile) {
            $source = (string) $this->uploadFile->getPathname();
            $name = $this->uploadFile->getClientOriginalName();
        } elseif (is_string($this->uploadFile) && $this->uploadFile !== '' && is_file($this->uploadFile)) {
            $source = $this->uploadFile;
            $name = basename($this->uploadFile);
        }

        if ($source === null || ! is_file($source)) {
            // Sin fichero disponible (temp upload rechazado o nada seleccionado):
            // si fue el temp upload el que fallo, el mensaje exacto lo muestra
            // el bloque @error('uploadFile'); si no fue rechazado, el culpable
            // es el usuario (nada pendiente).
            $this->error = $this->tempUploadErrored
                ? __('knowledge.upload_error')
                : __('knowledge.no_file');
            $this->uploadFile = null;
            $this->tempUploadErrored = false;

            return;
        }

        $maxBytes = (int) config('taap.fs.upload_max_size', 1024 * 1024 * 1024);
        if (filesize($source) > $maxBytes) {
            $this->error = 'El fichero supera el tamano maximo de subida';
            $temporary = $this->uploadFile instanceof TemporaryUploadedFile;
            $this->uploadFile = null;
            $this->tempUploadErrored = false;
            if ($temporary) {
                @unlink($source);
            }

            return;
        }

        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$this->kb->slug;
        if (! is_dir($kbDir)) {
            try {
                if (! @mkdir($kbDir, 0755, true) && ! is_dir($kbDir)) {
                    throw new \RuntimeException('no se pudo crear el directorio de la base');
                }
            } catch (\Throwable $e) {
                $this->error = 'No se pudo crear el directorio de la base de conocimiento: '.$e->getMessage();
                $this->uploadFile = null;
                $this->tempUploadErrored = false;

                return;
            }
        }

        $dest = $kbDir.'/'.$name;
        // Evitar colisiones de nombre: sufijo incremental
        $dest = $this->uniquePath($kbDir, $name);

        try {
            if (! copy($source, $dest)) {
                throw new \RuntimeException('no se pudo copiar el archivo');
            }
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            $temporary = $this->uploadFile instanceof TemporaryUploadedFile;
            $this->uploadFile = null;
            $this->tempUploadErrored = false;
            if ($temporary) {
                @unlink($source);
            }

            return;
        }

        $size = filesize($dest);
        $sha = hash_file('sha256', $dest);

        $file = $this->kb->files()->create([
            'original_name' => $name,
            'mime' => $this->mimeOf($name),
            'path' => basename($dest),
            'size_bytes' => $size,
            'sha256' => $sha,
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        app(AuditLogger::class)->log($user, 'knowledge_base.file_uploaded', 'knowledge_base', (string) $this->kb->id, [
            'file_id' => $file->id,
            'name' => $name,
        ]);

        KnowledgeIngest::dispatch($file->id);

        $temporary = $this->uploadFile instanceof TemporaryUploadedFile;
        $this->uploadFile = null;
        $this->tempUploadErrored = false;
        if ($temporary) {
            @unlink($source);
        }

        $this->success = __('knowledge.uploaded');
        $this->error = null;
    }

    /**
     * Llamada por el JS de upload cuando el temp upload es rechazado
     * (p. ej. por el tope de tamano): el mensaje exacto lo muestra el
     * bloque @error('uploadFile'); esto solo marca la flag para el
     * mensaje descriptico de doUpload.
     */
    public function onUploadError(): void
    {
        $this->tempUploadErrored = true;
    }

    /**
     * Re-procesa un archivo (re-ejecuta la ingesta en cola).
     */
    public function reprocess(int $fileId): void
    {
        $user = Auth::user();
        $file = $this->kb->files()->whereKey($fileId)->first();

        if (! $file || ! $this->kb->canWriteFor($user)) {
            return;
        }

        $file->update(['status' => KnowledgeBaseFile::STATUS_PENDING, 'error_message' => null]);

        KnowledgeIngest::dispatch($file->id);

        app(AuditLogger::class)->log($user, 'knowledge_base.file_reprocessed', 'knowledge_base', (string) $this->kb->id, [
            'file_id' => $file->id,
        ]);

        $this->success = __('knowledge.reprocessed');
        $this->error = null;
    }

    /**
     * Borra un archivo (row + archivos en disco).
     */
    public function deleteFile(int $fileId): void
    {
        $user = Auth::user();
        $file = $this->kb->files()->whereKey($fileId)->first();

        if (! $file || ! $this->kb->canWriteFor($user)) {
            return;
        }

        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$this->kb->slug;
        $this->removeFile($kbDir.'/'.$file->path);
        $this->removeFile($kbDir.'/'.$this->derivedNameOf($file).'.md');

        $file->delete();

        app(AuditLogger::class)->log($user, 'knowledge_base.file_deleted', 'knowledge_base', (string) $this->kb->id, [
            'file_id' => $file->id,
            'name' => $file->original_name,
        ]);

        $this->success = __('knowledge.file_deleted');
        $this->error = null;
    }

    /**
     * Guarda el alcance de compartición "all" (solo owner/admin).
     */
    public function saveShareLevel(?string $level): void
    {
        $user = Auth::user();

        if (! $user || ! $this->kb->canWriteFor($user)) {
            return;
        }

        if ($level !== null && ! in_array($level, ['read', 'read_write'], true)) {
            $this->error = 'Alcance inválido.';

            return;
        }

        $old = $this->kb->share_level;
        $this->kb->update(['share_level' => $level]);
        $this->shareLevel = $level;

        app(AuditLogger::class)->log($user, 'knowledge_base.share_level_changed', 'knowledge_base', (string) $this->kb->id, [
            'from' => $old,
            'to' => $level,
        ]);

        $this->success = __('knowledge.share_level_saved');
        $this->error = null;
    }

    /**
     * Añade/actualiza un share para un usuario.
     */
    public function addShare(int $userId, string $level): void
    {
        $user = Auth::user();

        if (! $user || ! $this->kb->canWriteFor($user)) {
            return;
        }

        if (! in_array($level, ['read', 'read_write'], true)) {
            return;
        }

        if ($userId === $this->kb->owner_id) {
            $this->error = 'El owner ya tiene acceso completo.';

            return;
        }

        $target = User::find($userId);
        if (! $target) {
            return;
        }

        $this->kb->shares()->updateOrCreate(
            ['user_id' => $target->id],
            ['level' => $level]
        );

        app(AuditLogger::class)->log($user, 'knowledge_base.share_added', 'knowledge_base', (string) $this->kb->id, [
            'user_id' => $target->id,
            'level' => $level,
        ]);

        $this->newShareUserId = null;
        $this->newShareLevel = 'read';
        $this->success = __('knowledge.share_added', ['user' => $target->name]);
        $this->error = null;
    }

    /**
     * Elimina un share de un usuario.
     */
    public function removeShare(int $shareId): void
    {
        $user = Auth::user();
        $share = $this->kb->shares()->whereKey($shareId)->first();

        if (! $share || ! $this->kb->canWriteFor($user)) {
            return;
        }

        $userName = $share->user->name;

        $share->delete();

        app(AuditLogger::class)->log($user, 'knowledge_base.share_removed', 'knowledge_base', (string) $this->kb->id, [
            'user_id' => $share->user_id,
        ]);

        $this->success = __('knowledge.share_removed', ['user' => $userName]);
        $this->error = null;
    }

    /**
     * Alterna la conexión de un agente a la KB.
     */
    public function toggleAgent(int $agentId): void
    {
        $user = Auth::user();

        if (! $user || ! $this->kb->canWriteFor($user)) {
            return;
        }

        $existing = $this->kb->agentConnections()->where('agent_id', $agentId)->first();

        if ($existing) {
            $this->kb->agentConnections()->where('agent_id', $agentId)->delete();

            app(AuditLogger::class)->log($user, 'knowledge_base.agent_disconnected', 'knowledge_base', (string) $this->kb->id, [
                'agent_id' => $agentId,
            ]);

            $this->success = __('knowledge.agent_disconnected');
        } else {
            $this->kb->agentConnections()->create(['agent_id' => $agentId]);

            app(AuditLogger::class)->log($user, 'knowledge_base.agent_connected', 'knowledge_base', (string) $this->kb->id, [
                'agent_id' => $agentId,
            ]);

            $this->success = __('knowledge.agent_connected');
        }

        $this->error = null;
    }

    /* ────── render ────── */

    public function render(): View
    {
        $user = Auth::user();

        $files = $this->kb->files()->orderBy('id')->get()->map(fn ($f) => [
            'id' => $f->id,
            'original_name' => $f->original_name,
            'mime' => $f->mime,
            'size_bytes' => $f->size_bytes,
            'status' => $f->status,
            'error_message' => $f->error_message,
            'created_at' => $f->created_at?->diffForHumans(),
        ]);

        $shares = $this->kb->shares()->with('user')->orderBy('id')->get()->map(fn ($s) => [
            'id' => $s->id,
            'user_id' => $s->user_id,
            'user' => $s->user->name,
            'level' => $s->level,
        ]);

        $connected = $this->kb->agentConnections()->with('agent')->orderBy('id')->get()->map(fn ($c) => [
            'id' => $c->id,
            'agent_id' => $c->agent_id,
            'agent' => $c->agent->name,
        ]);

        $allAgents = Agent::whereNotNull('name')->orderBy('name')->get();

        $users = User::orderBy('name')->get();

        return view('livewire.knowledge-bases.show', [
            'files' => $files,
            'shares' => $shares,
            'connected' => $connected,
            'allAgents' => $allAgents,
            'users' => $users,
            'canWrite' => $this->kb->canWriteFor($user),
            'isOwner' => $this->kb->owner_id === $user->id,
            'isAdmin' => $user->isAdmin(),
        ]);
    }

    /* ────── helpers ────── */

    protected function uniquePath(string $dir, string $name): string
    {
        $dest = $dir.'/'.$name;
        if (! file_exists($dest)) {
            return $dest;
        }

        $base = pathinfo($name, PATHINFO_FILENAME);
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $ext = $ext !== '' ? '.'.$ext : '';

        $i = 1;
        do {
            $candidate = $dir.'/'.$base.'-'.$i.$ext;
            $i++;
        } while (file_exists($candidate));

        return $candidate;
    }

    protected function mimeOf(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match ($ext) {
            'md', 'markdown' => 'text/markdown',
            'txt', 'text' => 'text/plain',
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'html', 'htm' => 'text/html',
            'csv' => 'text/csv',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'epub' => 'application/epub+zip',
            'zip' => 'application/zip',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }

    protected function derivedNameOf(KnowledgeBaseFile $file): string
    {
        $name = pathinfo($file->original_name, PATHINFO_FILENAME);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? 'archivo';

        return trim($name, '-.') !== '' ? trim($name, '-.') : 'archivo';
    }

    protected function removeFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
