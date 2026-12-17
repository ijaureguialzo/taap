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

    protected function provider(array $attrs = []): ModelProvider
    {
        return ModelProvider::factory()->create($attrs + [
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

    public function test_anthropic_image_input_hint_creates_vision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-vision', 'capabilities' => ['image_input' => ['supported' => true]]],
        ]], 200)]);

        $p = $this->provider(['type' => 'anthropic']);

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'claude-vision')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision'], $model->capabilities);
    }

    public function test_anthropic_structured_outputs_hint_creates_decision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-structured', 'capabilities' => ['structured_outputs' => ['supported' => true]]],
        ]], 200)]);

        $p = $this->provider(['type' => 'anthropic']);

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'claude-structured')->first();
        $this->assertNotNull($model);
        $this->assertSame(['decision'], $model->capabilities);
    }

    public function test_structured_outputs_unsupported_creates_model_without_decision(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-plain', 'capabilities' => ['structured_outputs' => ['supported' => false]]],
        ]], 200)]);

        $p = $this->provider(['type' => 'anthropic']);

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'claude-plain')->first();
        $this->assertNotNull($model);
        $this->assertSame([], $model->capabilities);
    }

    public function test_supported_parameters_response_format_hint_creates_decision_model(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'gw-dec', 'supported_parameters' => ['tools', 'response_format']],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'gw-dec')->first();
        $this->assertNotNull($model);
        $this->assertSame(['decision'], $model->capabilities);
    }

    public function test_supported_parameters_response_format_hint_is_case_insensitive(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'gw-dec-upper', 'supported_parameters' => ['RESPONSE_FORMAT']],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'gw-dec-upper')->first();
        $this->assertNotNull($model);
        $this->assertSame(['decision'], $model->capabilities);
    }

    public function test_supported_parameters_without_response_format_creates_model_without_decision(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'gw-plain', 'supported_parameters' => ['tools', 'streaming']],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'gw-plain')->first();
        $this->assertNotNull($model);
        $this->assertSame([], $model->capabilities);
    }

    public function test_anthropic_decision_and_vision_signals_together(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-both', 'capabilities' => [
                'image_input' => ['supported' => true],
                'structured_outputs' => ['supported' => true],
            ]],
        ]], 200)]);

        $p = $this->provider(['type' => 'anthropic']);

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'claude-both')->first();
        $this->assertNotNull($model);
        $this->assertSame(['vision', 'decision'], $model->capabilities);
    }

    public function test_discovery_fills_empty_fields_for_new_openai_models(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'gw-model', 'name' => 'Modelo del gateway', 'context_length' => 128000],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'gw-model')->first();
        $this->assertNotNull($model);
        $this->assertSame('Modelo del gateway', $model->name);
        $this->assertSame(128000, $model->context_window);
        $this->assertNull($model->max_tokens);
    }

    public function test_discovery_fills_empty_fields_for_new_anthropic_models(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-fill', 'display_name' => 'Claude Filled', 'max_input_tokens' => 200000, 'max_tokens' => 64000],
        ]], 200)]);

        $p = $this->provider(['type' => 'anthropic']);

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'claude-fill')->first();
        $this->assertSame('Claude Filled', $model->name);
        $this->assertSame(200000, $model->context_window);
        $this->assertSame(64000, $model->max_tokens);
    }

    public function test_discovery_keeps_model_id_name_when_endpoint_reports_none(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'plain-model'],
        ]], 200)]);

        $p = $this->provider();

        Livewire::test(Index::class)->call('check', $p->id);

        $model = Model::where('model_id', 'plain-model')->first();
        $this->assertSame('plain-model', $model->name);
        $this->assertNull($model->context_window);
        $this->assertNull($model->max_tokens);
    }

    public function test_existing_row_gets_aditivo_merge_and_never_loses_data(): void
    {
        $p = $this->provider();
        $existing = Model::factory()->create([
            'provider_id' => $p->id,
            'model_id' => 'curated-model',
            'name' => 'Nombre curado',
            'context_window' => 8000,
            'capabilities' => ['tools'],
        ]);

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'curated-model', 'name' => 'Nombre del endpoint', 'context_length' => 128000, 'supported_parameters' => ['response_format']],
        ]], 200)]);

        Livewire::test(Index::class)->call('check', $p->id);

        $existing->refresh();
        // Aditivo: decision añadida, caps y campos curados intactos
        $this->assertSame(['tools', 'decision'], $existing->capabilities);
        $this->assertSame('Nombre curado', $existing->name);
        $this->assertSame(8000, $existing->context_window);
    }

    public function test_existing_row_with_technical_default_name_gets_endpoint_name(): void
    {
        $p = $this->provider();
        $existing = Model::factory()->create([
            'provider_id' => $p->id,
            'model_id' => 'tec-model',
            'name' => 'tec-model', // nombre tecnico (default de creacion)
            'capabilities' => [],
        ]);

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'tec-model', 'name' => 'Nombre bonito'],
        ]], 200)]);

        Livewire::test(Index::class)->call('check', $p->id);

        $existing->refresh();
        $this->assertSame('Nombre bonito', $existing->name);
    }

    public function test_existing_row_fills_only_empty_fields(): void
    {
        $p = $this->provider(['type' => 'anthropic']);
        $existing = Model::factory()->create([
            'provider_id' => $p->id,
            'model_id' => 'claude-row',
            'name' => 'Claude curado',
            'context_window' => 50000,
            'max_tokens' => null,
            'capabilities' => [],
        ]);

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'claude-row', 'display_name' => 'Claude Endpoint', 'max_input_tokens' => 200000, 'max_tokens' => 64000],
        ]], 200)]);

        Livewire::test(Index::class)->call('check', $p->id);

        $existing->refresh();
        $this->assertSame(50000, $existing->context_window); // curado: intacto
        $this->assertSame(64000, $existing->max_tokens); // vacio: rellenado
        $this->assertSame('Claude curado', $existing->name); // curado: intacto
    }

    public function test_row_without_endpoint_signal_is_preserved(): void
    {
        $p = $this->provider();
        $existing = Model::factory()->create([
            'provider_id' => $p->id,
            'model_id' => 'retirado',
            'name' => 'Modelo retirado',
            'capabilities' => ['tools'],
        ]);

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'otro-model'],
        ]], 200)]);

        Livewire::test(Index::class)->call('check', $p->id);

        $existing->refresh();
        $this->assertSame('Modelo retirado', $existing->name);
        $this->assertSame(['tools'], $existing->capabilities);
    }
}
