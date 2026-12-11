<?php

namespace Tests\Unit;

use App\Models\Model;
use App\Models\ModelProvider;
use App\Services\VisionCaptioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Caption de imágenes con el modelo de visión global (task 4.3):
 * chat completions con image_url data-URL.
 */
class VisionCaptionerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_data_url_image_and_returns_caption(): void
    {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => 'Un gato acostado sobre la mesa.']]],
        ], 200)]);

        $imagePath = tempnam(sys_get_temp_dir(), 'kb-img').'.jpg';
        file_put_contents($imagePath, 'fake-jpeg-bytes');

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'vision-model', 'capabilities' => ['vision']]);

        $caption = app(VisionCaptioner::class)->caption($provider, $model, $imagePath);

        $this->assertSame('Un gato acostado sobre la mesa.', $caption);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return str_contains($request->url(), '/chat/completions')
                && $request->hasHeader('Authorization', 'Bearer sk-test')
                && $body['model'] === 'vision-model'
                && str_starts_with($body['messages'][0]['content'][1]['image_url']['url'], 'data:image/jpeg;base64,');
        });

        @unlink($imagePath);
    }

    public function test_throws_on_http_failure_and_empty_content(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $imagePath = tempnam(sys_get_temp_dir(), 'kb-img').'.png';
        file_put_contents($imagePath, 'fake-png-bytes');

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'vision-model', 'capabilities' => ['vision']]);

        $this->expectException(\RuntimeException::class);

        app(VisionCaptioner::class)->caption($provider, $model, $imagePath);

        @unlink($imagePath);
    }

    public function test_throws_on_empty_caption(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '']]]], 200)]);

        $imagePath = tempnam(sys_get_temp_dir(), 'kb-img').'.png';
        file_put_contents($imagePath, 'fake-png-bytes');

        $provider = ModelProvider::factory()->create(['type' => 'openai', 'base_url' => 'http://gw.local:8000/v1', 'api_key' => 'sk-test']);
        $model = Model::factory()->create(['provider_id' => $provider->id, 'model_id' => 'vision-model', 'capabilities' => ['vision']]);

        $this->expectException(\RuntimeException::class);

        app(VisionCaptioner::class)->caption($provider, $model, $imagePath);

        @unlink($imagePath);
    }
}
