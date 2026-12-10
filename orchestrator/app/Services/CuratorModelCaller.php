<?php

namespace App\Services;

use App\Models\Model;
use App\Models\ModelProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Llamada del curador a un modelo del registro (agent-memory-and-communication
 * D4). La hacen los agentes a través del Model Proxy; el curador, sin agentId
 * propio, reutiliza el MISMO camino de upstream (mismas claves, mismos
 * headers, misma base): las claves de proveedor jamás salen del orquestador.
 *
 * Soporta los dos formatos que el registro permite: `anthropic` (v1/messages)
 * y `openai`/`other` (chat/completions).
 */
class CuratorModelCaller
{
    /**
     * @throws \RuntimeException si la llamada falla o la respuesta no trae texto usable.
     */
    public function complete(ModelProvider $provider, Model $model, string $prompt): string
    {
        $isAnthropic = $provider->type === 'anthropic';
        $base = rtrim((string) $provider->base_url, '/');
        $apiKey = (string) $provider->api_key;

        if ($isAnthropic) {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->timeout(120)->post($base.'/v1/messages', [
                'model' => $model->model_id,
                'max_tokens' => 1024,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);
        } else {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'content-type' => 'application/json',
            ])->timeout(120)->post($base.'/v1/chat/completions', [
                'model' => $model->model_id,
                'max_tokens' => 1024,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);
        }

        if ($response->failed()) {
            throw new \RuntimeException("upstream respondió HTTP {$response->status()}");
        }

        $json = $response->json() ?? [];

        if ($isAnthropic) {
            $text = (string) ($json['content'][0]['text'] ?? '');
        } else {
            $text = (string) ($json['choices'][0]['message']['content'] ?? '');
        }

        $text = trim($text);

        if ($text === '') {
            Log::warning('CuratorModelCaller: upstream sin texto usable (HTTP '.$response->status().')');

            throw new \RuntimeException('upstream respondió sin contenido de texto');
        }

        return $text;
    }
}
