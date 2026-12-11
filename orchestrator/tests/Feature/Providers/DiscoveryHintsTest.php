<?php

namespace Tests\Feature\Providers;

use App\Livewire\Providers\Index;
use App\Models\Model;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Hints de capacidades del endpoint de descubrimiento (knowledge-bases
 * D11): `architecture.vision` y `input_modalities`/`modalities` se registran
 * en las filas NUEVAS (nunca se tocan las curadas a mano).
 */
class DiscoveryHintsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
        app()->setLocale('es');
    }

    protected function provider(): ModelProvider
    {
        return ModelProvider::factory()->create([
            'name' => 'prov-hints',
            'type' => 'openai',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_architecture_vision_hint_creates_vision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'vision-model', 'architecture' => ['vision' => true]],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('provider_id', $p->id)->where('model_id', 'vision-model')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision'], $model->capabilities);
    }

    public function test_architecture_vision_hint_false_creates_model_without_vision(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'plain-model', 'architecture' => ['vision' => false]],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'plain-model')->first();
        $this->assertNotNull($model);
        $this->assertSame([], $model->capabilities);
    }

    public function test_input_modalities_image_hint_creates_vision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'vision-modalities', 'input_modalities' => ['text', 'image']],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'vision-modalities')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision'], $model->capabilities);
    }

    public function test_modalities_image_hint_creates_vision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'vision-modalities-2', 'modalities' => ['text', 'image']],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'vision-modalities-2')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision'], $model->capabilities);
    }

    public function test_architecture_input_modalities_hint_creates_vision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'vision-nested', 'architecture' => ['input_modalities' => ['image']]],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'vision-nested')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision'], $model->capabilities);
    }

    public function test_existing_row_with_explicit_capabilities_is_never_touched(): void
    {
        $p = $this->provider();
        $existing = Model::factory()->create([
            'provider_id' => $p->id,
            'model_id' => 'curated-model',
            'name' => 'Mi modelo curado',
            'capabilities' => ['tools', 'vision'],
        ]);

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'curated-model', 'architecture' => ['vision' => true]],
            ['id' => 'new-model', 'input_modalities' => ['text', 'image']],
        ]], 200)]);

        Livewire::test(Index::class)->call('check', $p->id);

        $existing->refresh();
        $this->assertSame('Mi modelo curado', $existing->name);
        $this->assertSame(['tools', 'vision'], $existing->capabilities);

        $new = Model::where('model_id', 'new-model')->first();
        $this->assertNotNull($new);
        $this->assertSame(['vision'], $new->capabilities);
    }

    public function test_discovery_untouched_capabilities_for_plain_entries(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'plain-model'],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'plain-model')->first();
        $this->assertNotNull($model);
        $this->assertSame([], $model->capabilities);
    }
}
