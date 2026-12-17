<?php

namespace App\Support;

use App\Models\Model;
use App\Models\ModelProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Configuración persistida en la tabla `settings` (clave -> valor).
 * La fuente de verdad es la BD; los defaults aquí resuelven las claves
 * que aun no existen (p. ej. un despliegue anterior a la migración),
 * de modo que el sistema nunca depende de una fila presente.
 */
class Settings
{
    /** Valores por defecto para claves aún no persistidas.
     *
     * @var array<string, string>
     */
    protected static array $defaults = [
        'registration_enabled' => 'true',
    ];

    public function get(string $key): ?string
    {
        $value = DB::table('settings')->where('key', $key)->value('value');

        if ($value === null) {
            return self::$defaults[$key] ?? null;
        }

        return $value;
    }

    public function set(string $key, ?string $value): void
    {
        if ($value === null) {
            DB::table('settings')->where('key', $key)->delete();

            return;
        }

        DB::table('settings')->updateOrInsert(
            ['key' => $key],
            ['value' => $value, 'updated_at' => now()]
        );
    }

    public function boolean(string $key, bool $default = false): bool
    {
        $raw = $this->get($key);

        if ($raw === null) {
            return $default;
        }

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    public function isRegistrationEnabled(): bool
    {
        return $this->boolean('registration_enabled', true);
    }

    public function setRegistrationEnabled(bool $enabled): void
    {
        $this->set('registration_enabled', $enabled ? 'true' : 'false');
    }

    /* Bases de conocimiento (knowledge-bases D9): modelo de embeddings y modelo de visión. */

    /**
     * Modelo de embeddings global (id de la fila `models`), o null si no hay
     * modelo configurado. La BD gana sobre la config.
     */
    public function embeddingModelId(): ?int
    {
        $raw = $this->get('knowledge.embedding_model');

        if (filled($raw)) {
            return (int) $raw;
        }

        $fromConfig = config('taap.knowledge.embedding_model');

        return filled($fromConfig) ? (int) $fromConfig : null;
    }

    public function setEmbeddingModelId(?int $id): void
    {
        $this->set('knowledge.embedding_model', $id === null ? null : (string) $id);
    }

    /**
     * Modelo de visión global (id de la fila `models`), o null si no hay
     * modelo configurado. La BD gana sobre la config.
     */
    public function visionModelId(): ?int
    {
        $raw = $this->get('knowledge.vision_model');

        if (filled($raw)) {
            return (int) $raw;
        }

        $fromConfig = config('taap.knowledge.vision_model');

        return filled($fromConfig) ? (int) $fromConfig : null;
    }

    public function setVisionModelId(?int $id): void
    {
        $this->set('knowledge.vision_model', $id === null ? null : (string) $id);
    }

    /**
     * Valida el modelo de embeddings: debe existir, tener la capability
     * `embedding`, ser de un proveedor openai-compatible y declarar su
     * dimensión (knowledge-bases D9/D11). Devuelve el mensaje de error o
     * null si es válido.
     */
    public function validateEmbeddingModel(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $model = Model::with('provider')->find($id);

        if (! $model || ! $model->isEmbedding()) {
            return 'El modelo no tiene la capability embedding.';
        }

        if (! in_array($model->provider?->type, ModelProvider::OPENAI_COMPATIBLE_TYPES, true)) {
            return 'Los modelos de embeddings solo son válidos sobre proveedores OpenAI-compatible.';
        }

        if (empty($model->embedding_dim)) {
            return 'El modelo de embeddings debe declarar su dimensión.';
        }

        return null;
    }

    /**
     * Valida el modelo de visión: debe existir y tener la capability
     * `vision` (knowledge-bases D9). Devuelve el mensaje de error o null.
     */
    public function validateVisionModel(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $model = Model::with('provider')->find($id);

        if (! $model || ! in_array('vision', $model->capabilityList(), true)) {
            return 'El modelo no tiene la capability vision.';
        }

        return null;
    }

    /* Memoria (agent-memory-and-communication): modelo del curador. */

    /**
     * Modelo del curador (id de la fila `models`), o null si no hay modelo
     * configurado (o el despliegue no fija uno). La BD gana sobre la config.
     */
    public function curatorModelId(): ?int
    {
        $raw = $this->get('memory.curator_model');

        if (filled($raw)) {
            return (int) $raw;
        }

        $fromConfig = config('taap.memory.curator_model');

        return filled($fromConfig) ? (int) $fromConfig : null;
    }

    public function setCuratorModelId(?int $id): void
    {
        $this->set('memory.curator_model', $id === null ? null : (string) $id);
    }

    /** Webhook saliente de fallo de agente (agent-failure-notifications). */
    public function failureWebhookUrl(): ?string
    {
        $url = $this->get('failure_webhook_url');

        return filled($url) ? $url : null;
    }

    public function setFailureWebhookUrl(?string $url): void
    {
        $this->set('failure_webhook_url', filled($url) ? trim((string) $url) : null);
    }

    public function failureWebhookSecret(): ?string
    {
        $raw = $this->get('failure_webhook_secret');

        if (! filled($raw)) {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function setFailureWebhookSecret(?string $secret): void
    {
        if (! filled($secret)) {
            $this->set('failure_webhook_secret', null);

            return;
        }

        $this->set('failure_webhook_secret', Crypt::encryptString((string) $secret));
    }

    public function storeLastNotification(string $agentId, string $status, ?int $httpCode, ?string $error): void
    {
        $encoded = json_encode([
            'status' => $status,
            'http_code' => $httpCode,
            'error' => $error,
            'at' => now()->toIso8601String(),
        ]);
        if ($encoded === false) {
            return;
        }

        $this->set('failure_notification_last_'.$agentId, $encoded);
    }

    /** @return array{status: string, http_code: ?int, error: ?string, at: ?string}|null */
    public function lastNotification(string $agentId): ?array
    {
        $raw = $this->get('failure_notification_last_'.$agentId);

        if (! filled($raw)) {
            return null;
        }

        $data = json_decode($raw, true);

        if (! is_array($data)) {
            return null;
        }

        return [
            'status' => (string) ($data['status'] ?? ''),
            'http_code' => isset($data['http_code']) && is_int($data['http_code']) ? $data['http_code'] : null,
            'error' => isset($data['error']) && is_string($data['error']) ? $data['error'] : null,
            'at' => isset($data['at']) && is_string($data['at']) ? $data['at'] : null,
        ];
    }
}
