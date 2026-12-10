<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Agents\ChatService;
use App\Agents\EventSink;
use App\Agents\RuntimeAdapters;
use App\Enums\AgentStatus;
use App\Jobs\AgentChannelSend;
use App\Jobs\BridgeSendMessage;
use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\AgentToken;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\ChannelMessageDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Canal entre agentes (agent-memory-and-communication 4.1, design D5):
 * entrega inmediata si el destinatario está listo, encolado FIFO si ocupado,
 * arranque si offline.
 */
class ChannelSendTest extends TestCase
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

        Queue::fake();
    }

    protected function dispatch(string $body = 'hola receptor'): void
    {
        (new AgentChannelSend($this->sender->id, $this->recipient->id, $body))
            ->handle(
                $this->app->make(AgentManager::class),
                $this->app->make(ChannelMessageDispatcher::class),
            );
    }

    public function test_idle_recipient_is_delivered_immediately(): void
    {
        $this->dispatch('mensaje a receptor en reposo');

        $channelMessage = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertNotNull($channelMessage);
        $this->assertSame('processed', $channelMessage->status);

        $chatMessage = ChatMessage::where('agent_id', $this->recipient->id)
            ->where('author', 'agent')->latest('id')->first();
        $this->assertNotNull($chatMessage);
        $this->assertSame('mensaje a receptor en reposo', $chatMessage->content);
        $this->assertSame('channel', $chatMessage->meta['kind'] ?? null);
        $this->assertSame($this->sender->id, $chatMessage->meta['sender_agent_id'] ?? null);

        Queue::assertPushed(BridgeSendMessage::class);
    }

    public function test_working_recipient_is_queued_and_processed_on_idle(): void
    {
        $this->recipient->update(['status' => 'working']);

        $this->dispatch('mensaje para ocupado');

        $channelMessage = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertSame('pending', $channelMessage->status);

        // Sin entregar aún: no hay mensaje en el chat del destinatario.
        $this->assertSame(0, ChatMessage::where('agent_id', $this->recipient->id)->count());

        // Al terminar el turno (estado -> idle) se entrega FIFO.
        app(EventSink::class)->dispatch($this->recipient->refresh(), \App\Agents\AgentEvent::statusChange('idle'));

        $channelMessage = $channelMessage->fresh();
        $this->assertSame('processed', $channelMessage->status);

        $chatMessage = ChatMessage::where('agent_id', $this->recipient->id)
            ->where('author', 'agent')->latest('id')->first();
        $this->assertNotNull($chatMessage);
        $this->assertSame('mensaje para ocupado', $chatMessage->content);
        $this->assertSame('channel', $chatMessage->meta['kind'] ?? null);

        Queue::assertPushed(BridgeSendMessage::class);
    }

    public function test_offline_recipient_is_started_and_processed_on_ready(): void
    {
        $this->recipient->update(['status' => 'offline']);

        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->once())->method('start')->willReturnCallback(function (Agent $agent): Agent {
            $agent->forceFill(['status' => AgentStatus::Starting])->save();

            return $agent->refresh();
        });
        $this->app->instance(AgentManager::class, $manager);

        $this->dispatch('mensaje offline');

        $channelMessage = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertSame('pending', $channelMessage->status);

        // Sin entregar aún (aún Starting). El arranque disparó el arranque.
        $this->assertSame(0, ChatMessage::where('agent_id', $this->recipient->id)->count());

        // Cuando el agente responde (idle): entrega.
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));
        app(EventSink::class)->dispatch($this->recipient->refresh(), \App\Agents\AgentEvent::statusChange('idle'));

        $channelMessage = $channelMessage->fresh();
        $this->assertSame('processed', $channelMessage->status);

        $chatMessage = ChatMessage::where('agent_id', $this->recipient->id)
            ->where('author', 'agent')->latest('id')->first();
        $this->assertNotNull($chatMessage);
        $this->assertSame('mensaje offline', $chatMessage->content);
    }

    public function test_failed_start_marks_the_channel_message_failed(): void
    {
        $this->recipient->update(['status' => 'offline']);

        $manager = $this->createMock(AgentManager::class);
        $manager->method('start')->willThrowException(new \RuntimeException('docker caído'));
        $this->app->instance(AgentManager::class, $manager);

        $this->dispatch('mensaje fallido');

        $channelMessage = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->first();
        $this->assertSame('failed', $channelMessage->status);
        $this->assertSame(0, ChatMessage::where('agent_id', $this->recipient->id)->count());
    }

    public function test_fifo_order_is_preserved_across_multiple_pending_messages(): void
    {
        $this->recipient->update(['status' => 'working']);

        $this->dispatch('primer mensaje');
        $this->dispatch('segundo mensaje');

        Queue::assertNotPushed(BridgeSendMessage::class);

        // Cuando el agente termina, se entrega el primero (FIFO).
        app(EventSink::class)->dispatch($this->recipient->refresh(), \App\Agents\AgentEvent::statusChange('idle'));

        $rows = AgentChannelMessage::where('recipient_agent_id', $this->recipient->id)->orderBy('id')->get();
        $this->assertSame(['processed', 'pending'], $rows->pluck('status')->all());

        $chatMessages = ChatMessage::where('agent_id', $this->recipient->id)->where('author', 'agent')->orderBy('id')->get();
        $this->assertSame('primer mensaje', $chatMessages->first()->content);
    }
}
