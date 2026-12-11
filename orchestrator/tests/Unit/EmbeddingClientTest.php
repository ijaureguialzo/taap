<?php

namespace Tests\Unit;

use App\Models\Model;
use App\Models\ModelProvider;
use App\Services\EmbeddingClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * EmbeddingClient (knowledge-bases D3/D4.1): POST {base_url}/embeddings con
 * la clave del proveedor, batch de 64 y vectores en el orden de entrada.
 */
class EmbeddingClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_embeds_a_single_text_in_batch_of_one(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 0, 'embedding' => [0.1, 0.2, 0.3]],
        ]], 200)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 3]);

        $result = app(EmbeddingClient::class)->embedBatch($provider, $model, ['hola']);

        $this->assertCount(1, $result);
        $this->assertSame([0.1, 0.2, 0.3], $result[0]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/embeddings')
                && $request->hasHeader('Authorization', 'Bearer sk-test')
                && $request['model'] === 'm-emb'
                && $request['input'] === ['hola'];
        });
    }

    public function test_requests_the_declared_embedding_dimension(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 0, 'embedding' => [0.1, 0.2]],
        ]], 200)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 2]);

        app(EmbeddingClient::class)->embedBatch($provider, $model, ['hola']);

        Http::assertSent(function ($request) {
            return $request['dimensions'] === 2;
        });
    }

    public function test_omits_dimensions_when_model_declares_none(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 0, 'embedding' => [0.1, 0.2]],
        ]], 200)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding']]);

        app(EmbeddingClient::class)->embedBatch($provider, $model, ['hola']);

        Http::assertSent(function ($request) {
            return ! array_key_exists('dimensions', $request->data());
        });
    }

    public function test_embeds_in_batches_of_64_in_order(): void
    {
        $texts = [];
        for ($i = 0; $i < 130; $i++) {
            $texts[] = 'texto-'.$i;
        }

        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $body = $request->data();
            $calls[] = $body;
            $data = [];
            foreach (array_values($body['input']) as $i => $_) {
                $data[] = ['index' => $i, 'embedding' => [(float) $i, 1.0]];
            }

            return Http::response(['data' => $data], 200);
        });

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 2]);

        $result = app(EmbeddingClient::class)->embedBatch($provider, $model, $texts);

        $this->assertCount(130, $result);
        $this->assertCount(3, $calls); // 64 + 64 + 2 -> 3 llamadas
        $this->assertSame(64, count($calls[0]['input']));
        $this->assertSame(64, count($calls[1]['input']));
        $this->assertSame(2, count($calls[2]['input']));
        $this->assertSame([0.0, 1.0], $result[0]);
        $this->assertSame([1.0, 1.0], $result[129]);
    }

    public function test_throws_on_http_failure(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 3]);

        $this->expectException(\RuntimeException::class);

        app(EmbeddingClient::class)->embedBatch($provider, $model, ['hola']);
    }

    public function test_throws_on_malformed_response(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 0, 'embedding' => [0.1]],
        ]], 200)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 3]);

        // Un solo vector para dos inputs del chunk → malformado
        $this->expectException(\RuntimeException::class);

        app(EmbeddingClient::class)->embedBatch($provider, $model, ['uno', 'dos']);
    }

    public function test_empty_input_returns_empty(): void
    {
        Http::fake([]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 3]);

        $this->assertSame([], app(EmbeddingClient::class)->embedBatch($provider, $model, []));

        Http::assertNothingSent();
    }

    public function test_reorders_by_index_when_response_is_out_of_order(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 1, 'embedding' => [0.9, 0.7]],
            ['index' => 0, 'embedding' => [0.1, 0.2]],
        ]], 200)]);

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'm-emb', 'capabilities' => ['embedding'], 'embedding_dim' => 2]);

        $result = app(EmbeddingClient::class)->embedBatch($provider, $model, ['uno', 'dos']);

        $this->assertSame([[0.1, 0.2], [0.9, 0.7]], $result);
    }
}
