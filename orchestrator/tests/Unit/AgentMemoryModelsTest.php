<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Models\AgentChannelMessage;
use App\Models\AgentMemory;
use App\Models\AgentMemorySynthesis;
use App\Models\User;
use App\Models\UserMemoryRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verificación de los modelos/factories de memoria y canal (1.2): se
 * instancian con relaciones coherentes y las relaciones cargan.
 */
class AgentMemoryModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_memory_factory_instantiates_with_relations(): void
    {
        $agent = Agent::factory()->create();

        $memory = AgentMemory::factory()->create(['agent_id' => $agent->id]);

        $this->assertSame($agent->id, $memory->agent->id);
        $this->assertSame('user', $memory->created_by);
        $this->assertNull($memory->author_agent_id);
        $this->assertNotEmpty($memory->body);
    }

    public function test_agent_memory_factory_written_by_agent_state(): void
    {
        $agent = Agent::factory()->create();

        $memory = AgentMemory::factory()->writtenByAgent()->create([
            'agent_id' => $agent->id,
            'author_agent_id' => $agent->id,
        ]);

        $this->assertSame('agent', $memory->created_by);
        $this->assertSame($agent->id, $memory->authorAgent->id);
    }

    public function test_agent_memory_synthesis_factory_instantiates_with_relation(): void
    {
        $agent = Agent::factory()->create();

        $synthesis = AgentMemorySynthesis::factory()->create(['agent_id' => $agent->id]);

        $this->assertSame($agent->id, $synthesis->agent->id);
        $this->assertNotEmpty($synthesis->body);
        $this->assertNotNull($synthesis->generated_at);
        $this->assertNotEmpty($synthesis->hash);
    }

    public function test_user_memory_room_factory_instantiates_with_relations(): void
    {
        $user = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $user->id]);

        $room = UserMemoryRoom::factory()->create([
            'user_id' => $user->id,
            'entry_agent_id' => $agent->id,
        ]);

        $this->assertSame($user->id, $room->user->id);
        $this->assertSame($agent->id, $room->entryAgent->id);
        $this->assertNotEmpty($room->entry_body);
    }

    public function test_agent_channel_message_factory_instantiates_with_relations_and_states(): void
    {
        $sender = Agent::factory()->create();
        $recipient = Agent::factory()->create();

        $pending = AgentChannelMessage::factory()->create([
            'sender_agent_id' => $sender->id,
            'recipient_agent_id' => $recipient->id,
        ]);
        $this->assertSame('pending', $pending->status);
        $this->assertSame($sender->id, $pending->sender->id);
        $this->assertSame($recipient->id, $pending->recipient->id);

        $processed = AgentChannelMessage::factory()->processed()->create();
        $this->assertSame('processed', $processed->status);

        $failed = AgentChannelMessage::factory()->failed()->create();
        $this->assertSame('failed', $failed->status);
    }
}
