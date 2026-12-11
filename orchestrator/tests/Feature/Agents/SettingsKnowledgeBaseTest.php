<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Livewire\Agents\Settings;
use App\Models\Agent;
use App\Models\KnowledgeBase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Sección "Bases de conocimiento" en ajustes del agente (knowledge-bases D6):
 * checkboxes de conexión (conexión requiere nivel read en la KB).
 */
class SettingsKnowledgeBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function fakeManager(): void
    {
        $this->app->instance(AgentManager::class, $this->createMock(AgentManager::class));
    }

    public function test_section_lists_kbes_user_can_read_and_marks_connections(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);

        $own = KnowledgeBase::factory()->create(['owner_id' => $owner->id, 'name' => 'Mi KB']);
        $shared = KnowledgeBase::factory()->create(['owner_id' => $owner->id, 'name' => 'Compartida']);
        $shared->shares()->create(['user_id' => $owner->id, 'level' => 'read']);
        $hidden = KnowledgeBase::factory()->create(['owner_id' => User::factory()->create()->id, 'name' => 'Ajena']);

        $agent->knowledgeBaseConnections()->create(['knowledge_base_id' => $own->id]);

        $this->actingAs($owner);

        $html = Livewire::test(Settings::class, ['agent' => $agent])->html();

        $this->assertStringContainsString('Bases de conocimiento', $html);
        $this->assertStringContainsString('Mi KB', $html);
        $this->assertStringContainsString('Compartida', $html);
        $this->assertStringNotContainsString('Ajena', $html);

        // La conexión de Mi KB debe estar marcada (botón desconectar)
        $this->assertStringContainsString('Desconectar de la KB', $html);
    }

    public function test_toggle_connects_and_disconnects_agent_to_kb(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $kb = KnowledgeBase::factory()->create(['owner_id' => $owner->id, 'name' => 'KB Conectable']);

        $this->actingAs($owner);

        $component = Livewire::test(Settings::class, ['agent' => $agent]);

        $component->call('toggleKnowledgeBase', $kb->id)->assertHasNoErrors();

        $this->assertDatabaseHas('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);

        $component->call('toggleKnowledgeBase', $kb->id)->assertHasNoErrors();

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);
    }

    public function test_toggle_is_idempotent_for_same_kb(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $kb = KnowledgeBase::factory()->create(['owner_id' => $owner->id]);

        $this->actingAs($owner);

        $component = Livewire::test(Settings::class, ['agent' => $agent]);

        $component->call('toggleKnowledgeBase', $kb->id);
        $component->call('toggleKnowledgeBase', $kb->id);

        $this->assertSame(0, $agent->knowledgeBaseConnections()->where('knowledge_base_id', $kb->id)->count());
    }

    public function test_toggle_rejects_kb_without_read_access(): void
    {
        $this->fakeManager();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $agent = Agent::factory()->create(['owner_id' => $owner->id]);
        $kb = KnowledgeBase::factory()->create(['owner_id' => $other->id]);

        $this->actingAs($owner);

        Livewire::test(Settings::class, ['agent' => $agent])
            ->call('toggleKnowledgeBase', $kb->id)
            ->assertHasErrors('knowledgeBases');

        $this->assertDatabaseMissing('agent_knowledge_bases', [
            'agent_id' => $agent->id,
            'knowledge_base_id' => $kb->id,
        ]);
    }
}
