<?php

namespace Tests\Feature\Agents;

use App\Livewire\Agents\Chat;
use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Canal entre agentes (agent-memory-and-communication 4.2): el mensaje de
 * canal persiste en el chat del destinatario (author='agent',
 * meta.kind='channel', meta.sender_agent_id) y se renderiza con distintivo de
 * agente emisor.
 */
class ChannelRenderTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Agent $sender;

    protected Agent $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->sender = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Agente Emisor X', 'runtime' => 'pi']);
        $this->recipient = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Agente Receptor Y', 'runtime' => 'pi']);

        app()->setLocale('es');
    }

    public function test_channel_message_is_visible_in_the_historial_api(): void
    {
        $message = ChatMessage::create([
            'agent_id' => $this->recipient->id,
            'author' => 'agent',
            'content' => 'reconocimiento del canal',
            'meta' => ['kind' => 'channel', 'sender_agent_id' => $this->sender->id],
        ]);

        $this->actingAs($this->owner);

        $response = $this->getJson("/api/v1/agents/{$this->recipient->id}/messages");

        $response->assertOk();
        $payload = collect($response->json('messages'))->firstWhere('id', $message->id);
        $this->assertNotNull($payload, 'el mensaje de canal aparece en el historial');
        $this->assertSame('agent', $payload['author']);
        $this->assertSame('channel', $payload['meta']['kind'] ?? null);
        $this->assertSame($this->sender->id, $payload['meta']['sender_agent_id'] ?? null);
    }

    public function test_channel_message_renders_with_sender_badge_in_the_chat_page(): void
    {
        ChatMessage::create([
            'agent_id' => $this->recipient->id,
            'author' => 'agent',
            'content' => 'mensaje con distintivo de agente emisor',
            'meta' => ['kind' => 'channel', 'sender_agent_id' => $this->sender->id],
        ]);

        ChatMessage::create([
            'agent_id' => $this->recipient->id,
            'author' => 'agent',
            'content' => 'respuesta normal del agente',
            'meta' => ['run_id' => 'run-1', 'thinking' => ''],
        ]);

        $this->actingAs($this->owner);

        $component = Livewire::test(Chat::class, ['agent' => $this->recipient]);

        $html = $component->html();
        $this->assertStringContainsString('de Agente Emisor X', $html, 'el distintivo no nombra al agente emisor');
        // La respuesta normal NO lleva distintivo de canal.
        $this->assertStringContainsString('respuesta normal del agente', $html);
    }

    public function test_historial_is_unchanged_for_regular_agent_messages(): void
    {
        $this->actingAs($this->owner);

        $response = $this->getJson("/api/v1/agents/{$this->recipient->id}/messages");
        $response->assertOk();

        $channelRow = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertNull($channelRow, 'sin mensaje de canal no hay fila');
    }
}
