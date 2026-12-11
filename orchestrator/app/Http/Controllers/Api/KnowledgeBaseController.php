<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\KnowledgeIngest;
use App\Models\Agent;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseFile;
use App\Models\KnowledgeBaseShare;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * API v1 de bases de conocimiento (knowledge-bases D8): CRUD + shares +
 * archivos + conexiones de agentes, fachada delgada sobre los mismos
 * invariantes que la web (permisos idénticos).
 *
 * Errores: 404 si el usuario no tiene acceso (ni revelar existencia);
 * 403 si no tiene permiso de escritura; 422 en validación.
 */
class KnowledgeBaseController extends Controller
{
    /* ────── CRUD de KB ────── */

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $kbes = KnowledgeBase::with('owner')->orderByDesc('created_at')->get()
            ->filter(fn (KnowledgeBase $kb) => $kb->effectiveLevelFor($user) !== null)
            ->values()
            ->map(fn (KnowledgeBase $kb) => $this->kbPayload($kb));

        return response()->json(['knowledge_bases' => $kbes]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = $request->user();

        $kb = KnowledgeBase::create([
            'name' => trim((string) $data['name']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'owner_id' => $user->id,
        ]);

        app(AuditLogger::class)->log($user, 'knowledge_base.created', 'knowledge_base', (string) $kb->id, [
            'name' => $kb->name,
        ]);

        return response()->json(['knowledge_base' => $this->kbPayload($kb->load('owner'))], 201);
    }

    public function show(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($kb, $user);

        return response()->json(['knowledge_base' => $this->kbPayload($kb->load('owner'))]);
    }

    public function update(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $old = ['name' => $kb->name, 'description' => $kb->description];

        $kb->update([
            'name' => trim((string) $data['name']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
        ]);

        if ($old['name'] !== $kb->name || $old['description'] !== $kb->description) {
            app(AuditLogger::class)->log($user, 'knowledge_base.updated', 'knowledge_base', (string) $kb->id, [
                'name' => $kb->name,
            ]);
        }

        return response()->json(['knowledge_base' => $this->kbPayload($kb->load('owner'))]);
    }

    public function destroy(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $slug = $kb->slug;

        app(AuditLogger::class)->log($user, 'knowledge_base.deleted', 'knowledge_base', (string) $kb->id, [
            'name' => $kb->name,
        ]);

        // Archivos originales en disco (el resto lo gestiona el cascade)
        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$slug;
        if (is_dir($kbDir)) {
            $this->removeDirectory($kbDir);
        }

        $kb->delete();

        return response()->json(['ok' => true]);
    }

    /* ────── Archivos ────── */

    public function files(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($kb, $user);

        $files = $kb->files()->orderBy('id')->get()->map(fn (KnowledgeBaseFile $f) => $this->filePayload($f));

        return response()->json(['files' => $files]);
    }

    public function storeFile(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $data = $request->validate([
            'file' => ['required', 'file'],
        ]);

        /** @var UploadedFile $file */
        $file = $data['file'];

        $maxBytes = (int) config('taap.fs.upload_max_size', 1024 * 1024 * 1024);
        if ($file->getSize() > $maxBytes) {
            return response()->json(['message' => 'El fichero supera el tamano maximo de subida'], 413);
        }

        $name = basename((string) $file->getClientOriginalName());
        if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || $name === '.' || $name === '..') {
            return response()->json(['message' => 'Nombre de archivo inválido'], 422);
        }

        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$kb->slug;
        if (! is_dir($kbDir)) {
            try {
                if (! @mkdir($kbDir, 0755, true) && ! is_dir($kbDir)) {
                    throw new \RuntimeException('no se pudo crear el directorio de la base');
                }
            } catch (\Throwable $e) {
                return response()->json(['message' => 'No se pudo crear el directorio de la base de conocimiento: '.$e->getMessage()], 500);
            }
        }

        $dest = $this->uniquePath($kbDir, $name);
        if (! copy($file->getRealPath(), $dest)) {
            return response()->json(['message' => 'No se pudo guardar el archivo'], 500);
        }

        $stored = $kb->files()->create([
            'original_name' => $name,
            'mime' => $file->getClientMimeType(),
            'path' => basename($dest),
            'size_bytes' => (int) filesize($dest),
            'sha256' => hash_file('sha256', $dest),
            'status' => KnowledgeBaseFile::STATUS_PENDING,
        ]);

        app(AuditLogger::class)->log($user, 'knowledge_base.file_uploaded', 'knowledge_base', (string) $kb->id, [
            'file_id' => $stored->id,
            'name' => $name,
        ]);

        KnowledgeIngest::dispatch($stored->id);

        return response()->json(['file' => $this->filePayload($stored)], 201);
    }

    public function destroyFile(Request $request, KnowledgeBase $kb, KnowledgeBaseFile $file): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        if ($file->knowledge_base_id !== $kb->id) {
            abort(404);
        }

        $kbDir = rtrim((string) config('taap.knowledge.kb_base', '/data/kb'), '/').'/'.$kb->slug;
        $this->removeFile($kbDir.'/'.$file->path);
        $this->removeFile($kbDir.'/'.$this->derivedNameOf($file).'.md');

        $fileId = $file->id;
        $fileName = $file->original_name;
        $file->delete();

        app(AuditLogger::class)->log($user, 'knowledge_base.file_deleted', 'knowledge_base', (string) $kb->id, [
            'file_id' => $fileId,
            'name' => $fileName,
        ]);

        return response()->json(['ok' => true]);
    }

    public function reprocessFile(Request $request, KnowledgeBase $kb, KnowledgeBaseFile $file): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        if ($file->knowledge_base_id !== $kb->id) {
            abort(404);
        }

        $file->update(['status' => KnowledgeBaseFile::STATUS_PENDING, 'error_message' => null]);

        KnowledgeIngest::dispatch($file->id);

        app(AuditLogger::class)->log($user, 'knowledge_base.file_reprocessed', 'knowledge_base', (string) $kb->id, [
            'file_id' => $file->id,
        ]);

        return response()->json(['file' => $this->filePayload($file->refresh())]);
    }

    /* ────── Shares ────── */

    public function shares(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($kb, $user);

        $shares = $kb->shares()->with('user')->orderBy('id')->get()
            ->map(fn (KnowledgeBaseShare $s) => $this->sharePayload($s));

        return response()->json([
            'share_level' => $kb->share_level,
            'shares' => $shares,
        ]);
    }

    public function storeShare(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'level' => ['required', 'in:read,read_write'],
        ]);

        if ((int) $data['user_id'] === (int) $kb->owner_id) {
            return response()->json(['message' => 'El owner ya tiene acceso completo'], 422);
        }

        $share = $kb->shares()->updateOrCreate(
            ['user_id' => (int) $data['user_id']],
            ['level' => $data['level']]
        );

        app(AuditLogger::class)->log($user, 'knowledge_base.share_added', 'knowledge_base', (string) $kb->id, [
            'user_id' => $share->user_id,
            'level' => $share->level,
        ]);

        return response()->json(['share' => $this->sharePayload($share->load('user'))], 201);
    }

    public function destroyShare(Request $request, KnowledgeBase $kb, KnowledgeBaseShare $share): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        if ($share->knowledge_base_id !== $kb->id) {
            abort(404);
        }

        $share->delete();

        app(AuditLogger::class)->log($user, 'knowledge_base.share_removed', 'knowledge_base', (string) $kb->id, [
            'user_id' => $share->user_id,
        ]);

        return response()->json(['ok' => true]);
    }

    public function putShareLevel(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $data = $request->validate([
            'share_level' => ['nullable', 'in:read,read_write'],
        ]);

        $old = $kb->share_level;
        $kb->update(['share_level' => $data['share_level']]);

        if ($old !== $kb->share_level) {
            app(AuditLogger::class)->log($user, 'knowledge_base.share_level_changed', 'knowledge_base', (string) $kb->id, [
                'from' => $old,
                'to' => $kb->share_level,
            ]);
        }

        return response()->json(['share_level' => $kb->share_level]);
    }

    /* ────── Conexiones de agentes ────── */

    public function agents(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($kb, $user);

        $agents = $kb->agentConnections()->with('agent')->orderBy('id')->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'agent_id' => $c->agent_id,
                'agent' => $c->agent ? ['id' => $c->agent->id, 'name' => $c->agent->name] : null,
            ]);

        return response()->json(['agents' => $agents]);
    }

    public function storeAgent(Request $request, KnowledgeBase $kb): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $data = $request->validate([
            'agent_id' => ['required', 'integer', 'exists:agents,id'],
        ]);

        $agent = Agent::find((int) $data['agent_id']);
        if (! $agent) {
            return response()->json(['message' => 'Agente no encontrado'], 422);
        }

        if ($kb->agentConnections()->where('agent_id', $agent->id)->exists()) {
            return response()->json(['message' => 'Agente ya conectado a esta base'], 422);
        }

        $kb->agentConnections()->create(['agent_id' => $agent->id]);

        app(AuditLogger::class)->log($user, 'knowledge_base.agent_connected', 'knowledge_base', (string) $kb->id, [
            'agent_id' => $agent->id,
        ]);

        return response()->json(['agent' => ['id' => $agent->id, 'name' => $agent->name]], 201);
    }

    public function destroyAgent(Request $request, KnowledgeBase $kb, Agent $agent): JsonResponse
    {
        $user = $request->user();
        $this->authorizeWrite($kb, $user);

        $conn = $kb->agentConnections()->where('agent_id', $agent->id)->first();

        if (! $conn) {
            return response()->json(['message' => 'El agente no está conectado a esta base'], 422);
        }

        $conn->delete();

        app(AuditLogger::class)->log($user, 'knowledge_base.agent_disconnected', 'knowledge_base', (string) $kb->id, [
            'agent_id' => $agent->id,
        ]);

        return response()->json(['ok' => true]);
    }

    /* ────── helpers ────── */

    protected function authorizeRead(KnowledgeBase $kb, User $user): void
    {
        if (! $kb->canReadFor($user)) {
            abort(404);
        }
    }

    protected function authorizeWrite(KnowledgeBase $kb, User $user): void
    {
        if (! $kb->canWriteFor($user)) {
            abort(403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function kbPayload(KnowledgeBase $kb): array
    {
        return [
            'id' => $kb->id,
            'name' => $kb->name,
            'slug' => $kb->slug,
            'description' => $kb->description,
            'owner_id' => $kb->owner_id,
            'owner' => $kb->owner?->name,
            'share_level' => $kb->share_level,
            'files_count' => $kb->files()->count(),
            'shares_count' => $kb->shares()->count(),
            'agents_count' => $kb->agentConnections()->count(),
            'created_at' => $kb->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function filePayload(KnowledgeBaseFile $file): array
    {
        return [
            'id' => $file->id,
            'knowledge_base_id' => $file->knowledge_base_id,
            'original_name' => $file->original_name,
            'mime' => $file->mime,
            'path' => $file->path,
            'size_bytes' => $file->size_bytes,
            'sha256' => $file->sha256,
            'status' => $file->status,
            'error_message' => $file->error_message,
            'created_at' => $file->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function sharePayload(KnowledgeBaseShare $share): array
    {
        return [
            'id' => $share->id,
            'user_id' => $share->user_id,
            'user' => $share->user?->name,
            'level' => $share->level,
        ];
    }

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
}
