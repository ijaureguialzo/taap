<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\AgentConnection;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\ChannelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Envío entre agentes (agent-memory-and-communication 4.3): servicio + API +
 * UI del chat, con validación de propietario. 202 para una entrega válida;
 * 400 para la misma-persona, 403 para usuarios ajenos, 404 para agentes
 * invisibles y 422 para entrada inválida.
 */
class ChannelSendApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Agent $sender;

    protected Agent $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->sender = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Emisor', 'runtime' => 'pi', 'status' => 'idle']);
        $this->recipient = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Receptor', 'runtime' => 'pi', 'status' => 'idle']);

        // Par conectado por defecto (agent-graph, design D7): el canal exige
        // conexión explícita. Los tests del comportamiento anti-conexión lo
        // eliminan o usan pares sin conexión.
        AgentConnection::create(['agent_id' => $this->sender->id, 'peer_agent_id' => $this->recipient->id]);

        app()->setLocale('es');
    }

    protected function postMessage(Agent $recipient, array $body, ?string $token = null)
    {
        $payload = array_merge(['sender_agent_id' => $this->sender->id, 'body' => 'prueba del canal'], $body);

        return $this->postJson("/api/v1/agents/{$recipient->id}/channel/messages", $payload);
    }

    /* ───────────── servicio ───────────── */

    public function test_service_dispatches_and_records_the_channel_message(): void
    {
        $this->actingAs($this->owner);

        app(ChannelService::class)->send($this->sender, $this->recipient, 'mensaje del servicio');

        $row = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertNotNull($row);
        $this->assertSame($this->sender->id, $row->sender_agent_id);
        $this->assertSame('processed', $row->status);

        $this->assertNotNull(ChatMessage::where('agent_id', $this->recipient->id)->where('author', 'agent')->where('meta->kind', 'channel')->first());
    }

    public function test_service_rejects_self_send_and_cross_owner(): void
    {
        $otherUser = User::factory()->create();
        $otherRecipient = Agent::factory()->create(['owner_id' => $otherUser->id]);

        $this->expectException(\RuntimeException::class);
        app(ChannelService::class)->send($this->sender, $otherRecipient, 'x');

        $this->expectException(\RuntimeException::class);
        app(ChannelService::class)->send($this->sender, $this->sender, 'x');
    }

    /* ───────────── API ───────────── */

    public function test_api_accepts_a_valid_send_with_202(): void
    {
        $this->actingAs($this->owner);

        $this->postMessage($this->recipient, [])
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'sender_agent_id' => $this->sender->id, 'recipient_agent_id' => $this->recipient->id]);

        $this->assertNotNull(AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first());
    }

    public function test_api_returns_400_on_self_send(): void
    {
        $this->actingAs($this->owner);

        $this->postMessage($this->sender, ['sender_agent_id' => $this->sender->id])
            ->assertStatus(400)
            ->assertJsonStructure(['error']);

        $this->assertNull(AgentChannelMessage::where('sender_agent_id', $this->sender->id)->first());
    }

    public function test_api_returns_403_when_sender_belongs_to_another_user(): void
    {
        $admin = User::factory()->admin()->create();
        $otherUser = User::factory()->create();
        $agentOfOther = Agent::factory()->create(['owner_id' => $otherUser->id]);

        $anotherRecipient = Agent::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($admin);

        // Admin puede ver todos los agentes, pero el canal es por usuario:
        // el emisor (otro usuario) y el destinatario (nuestro) no comparten
        // dueño → 403 y NO entrega.
        $this->postMessage($anotherRecipient, ['sender_agent_id' => $agentOfOther->id])
            ->assertStatus(403)
            ->assertJsonStructure(['error']);

        $this->assertNull(AgentChannelMessage::where('sender_agent_id', $agentOfOther->id)->first());
    }

    public function test_api_returns_404_when_recipient_is_not_visible(): void
    {
        $other = User::factory()->create();
        $otherRecipient = Agent::factory()->create(['owner_id' => $other->id]);

        $this->actingAs($this->owner);

        $this->postMessage($otherRecipient, [])
            ->assertStatus(404);

        $this->assertNull(AgentChannelMessage::where('recipient_agent_id', $otherRecipient->id)->first());
    }

    public function test_api_returns_404_when_sender_is_not_visible(): void
    {
        $other = User::factory()->create();
        $agentOfOther = Agent::factory()->create(['owner_id' => $other->id]);

        $this->actingAs($this->owner);

        $this->postMessage($this->recipient, ['sender_agent_id' => $agentOfOther->id])
            ->assertStatus(404);
    }

    public function test_api_returns_422_on_empty_body(): void
    {
        $this->actingAs($this->owner);

        $this->postMessage($this->recipient, ['body' => ''])
            ->assertStatus(422);

        $this->assertNull(AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first());
    }

    /* ───────────── UI (chat) ───────────── */

    public function test_chat_page_offers_the_channel_control_and_sends_via_it(): void
    {
        $this->actingAs($this->owner);

        $component = Livewire::test(\App\Livewire\Agents\Chat::class, ['agent' => $this->recipient]);

        $component->assertSee('Enviar a otro agente')
            ->call('toggleChannelMode')
            ->set('channelRecipient', $this->sender->id)
            ->set('channelBody', 'hola desde la UI')
            ->call('sendToAgent');

        $row = AgentChannelMessage::where('recipient_agent_id', $this->sender->id)->first();
        $this->assertNotNull($row, 'la UI genera el mensaje de canal');
        $this->assertSame($this->recipient->id, $row->sender_agent_id);
        $this->assertSame('hola desde la UI', $row->body);
    }

    public function test_chat_channel_send_rejects_empty_body(): void
    {
        $this->actingAs($this->owner);

        $component = Livewire::test(\App\Livewire\Agents\Chat::class, ['agent' => $this->recipient])
            ->call('toggleChannelMode')
            ->set('channelRecipient', $this->sender->id)
            ->set('channelBody', '   ')
            ->call('sendToAgent');

        $this->assertNull(AgentChannelMessage::where('recipient_agent_id', $this->sender->id)->first());
    }

    /* ───────────── canal sin conexión (agent-graph 2.3) ───────────── */

    public function test_service_rejects_unconnected_pair_with_runtime_exception(): void
    {
        AgentConnection::query()->delete();

        $this->expectException(\App\Services\AgentConnectionMissingException::class);
        $this->expectExceptionMessage('Los agentes no tienen conexión explícita');

        app(ChannelService::class)->send($this->sender, $this->recipient, 'hola');

        $this->assertNull(AgentChannelMessage::where('sender_agent_id', $this->sender->id)->first());
    }

    public function test_api_returns_403_for_unconnected_pair(): void
    {
        $this->actingAs($this->owner);
        AgentConnection::query()->delete();

        $this->postMessage($this->recipient, [])
            ->assertStatus(403)
            ->assertJsonStructure(['error']);

        $this->assertNull(AgentChannelMessage::where('sender_agent_id', $this->sender->id)->first());
    }

    public function test_chat_dropdown_lists_only_connected_pairs(): void
    {
        $this->actingAs($this->owner);
        $unconnected = Agent::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Ajeno al canal']);

        $component = Livewire::test(\App\Livewire\Agents\Chat::class, ['agent' => $this->sender])
            ->call('toggleChannelMode');

        $component->assertSee('Receptor');
        $component->assertDontSee('Ajeno al canal');
    }

    public function test_chat_channel_send_rejects_unconnected_pair_and_persists_nothing(): void
    {
        $this->actingAs($this->owner);
        AgentConnection::query()->delete();

        $component = Livewire::test(\App\Livewire\Agents\Chat::class, ['agent' => $this->sender])
            ->call('toggleChannelMode')
            ->set('channelRecipient', $this->recipient->id)
            ->set('channelBody', 'mensaje rechazado')
            ->call('sendToAgent');

        $component->assertSee('no tienen conexión explícita');

        $this->assertNull(AgentChannelMessage::where('sender_agent_id', $this->sender->id)->first());
    }
}
