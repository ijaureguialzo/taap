<?php

namespace App\Services;

use App\Models\Model;
use App\Models\ModelProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Caption de imágenes con el modelo de visión global (knowledge-bases D3):
 * chat-completions con `content: [{type: text, ...}, {type: image_url, ...}]`
 * y la imagen como data-URL base64. La clave del proveedor no sale del
 * orquestador.
 */
class VisionCaptioner
{
    /** Timeout de red (segundos). */
    public const TIMEOUT = 180;

    /**
     * Genera el caption de una imagen.
     *
     * @param  string  $imagePath  ruta absoluta (JPEG/PNG)
     * @return string el texto caption generado
     *
     * @throws \RuntimeException si la solicitud falla o la respuesta no trae caption usable
     */
    public function caption(ModelProvider $provider, Model $model, string $imagePath): string
    {
        $content = @file_get_contents($imagePath);
        if ($content === false) {
            throw new \RuntimeException('no se pudo leer la imagen: '.$imagePath);
        }

        $extension = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
        $mime = $extension === 'png' ? 'image/png' : 'image/jpeg';

        $dataUrl = 'data:'.$mime.';base64,'.base64_encode($content);

        $base = rtrim((string) $provider->base_url, '/');
        $apiKey = (string) $provider->api_key;

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(self::TIMEOUT)->post($base.'/chat/completions', [
            'model' => $model->model_id,
            'max_tokens' => 512,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'Describe esta imagen en español para consultarla más tarde (descripción concisa de lo visible).'],
                    ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                ],
            ]],
        ]);

        if (! $response->successful()) {
            Log::warning("VisionCaptioner: HTTP {$response->status()}");

            throw new \RuntimeException("vision upstream respondió HTTP {$response->status()}");
        }

        $json = $response->json() ?? [];
        $text = (string) ($json['choices'][0]['message']['content'] ?? '');
        $text = trim($text);

        if ($text === '') {
            throw new \RuntimeException('upstream respondió sin caption usable');
        }

        return $text;
    }
}
