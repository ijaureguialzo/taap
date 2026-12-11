<?php

namespace App\Services;

use App\Models\Model;
use App\Models\ModelProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente de embeddings (knowledge-bases D3): POST `{base_url}/embeddings`
 * (OpenAI-compatible) con la clave del proveedor. La clave del proveedor
 * NUNCA sale del orquestador (pipeline de ingesta + bridge MCP lo usan
 * internamente).
 *
 * Devuelve, en el orden de entrada, un array de vectores (lista de floats).
 * Batches de ~64 inputs por llamada (límite pragmático del endpoint).
 */
class EmbeddingClient
{
    /** Máximo de textos por llamada al endpoint. */
    public const BATCH_SIZE = 64;

    /** Timeout de red por llamada (segundos). */
    public const TIMEOUT = 120;

    /**
     * Embebe una lista de textos en batches.
     *
     * @param  list<string>  $texts
     * @return list<array<float>> un vector por cada texto de entrada
     *
     * @throws \RuntimeException si el endpoint falla o la respuesta está mal formada
     */
    public function embedBatch(ModelProvider $provider, Model $model, array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        $base = rtrim((string) $provider->base_url, '/');
        $apiKey = (string) $provider->api_key;
        $url = $base.'/embeddings';

        $out = [];

        foreach (array_chunk(array_values($texts), self::BATCH_SIZE) as $chunk) {
            // Pide la dimensión declarada por el modelo (qwen3-embedding y
            // modelos con reducción de dimensión la soportan); si el modelo
            // no declara dimensión o el proveedor devuelve otra, el vector se
            // guarda tal cual y la inserción dirá la dimensión real.
            $payload = [
                'model' => $model->model_id,
                'input' => array_values($chunk),
            ];
            $dim = $model->embeddingDimension();
            if ($dim !== null) {
                $payload['dimensions'] = $dim;
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(self::TIMEOUT)->post($url, $payload);

            if (! $response->successful()) {
                Log::warning("EmbeddingClient: HTTP {$response->status()}");

                throw new \RuntimeException("embeddings upstream respondió HTTP {$response->status()}");
            }

            $json = $response->json() ?? [];
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];

            // La respuesta puede venir desordenada: reordenar por `index`.
            $vectors = [];
            foreach ($data as $item) {
                $idx = is_array($item) && isset($item['index']) ? (int) $item['index'] : null;
                $embedding = is_array($item['embedding'] ?? null) ? $item['embedding'] : null;

                if ($idx !== null && $embedding !== null) {
                    $vectors[$idx] = array_map('floatval', $embedding);
                }
            }

            if (count($vectors) !== count($chunk)) {
                throw new \RuntimeException('embeddings upstream respondió con menos vectores que inputs');
            }

            foreach (array_values($chunk) as $pos => $_) {
                $out[] = $vectors[$pos] ?? [];
            }
        }

        return $out;
    }
}
