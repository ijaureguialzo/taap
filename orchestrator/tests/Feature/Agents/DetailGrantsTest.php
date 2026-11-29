<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Models\Agent;
use App\Models\User;
use App\Support\ApprovalGrants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Gestión de grants de «siempre» en la ficha del agente (agent-approval-grants,
 * web): la lista se muestra y los grants se revocan desde la ficha.
 */
class DetailGrantsTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $admin;
    protected Agent $agent;
    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/taap-grants-web-tests-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);

        $manager = $this->createMock(AgentManager::class);
        $manager->expects($this->never())->method('provision');
        $this->app->instance(AgentManager::class, $manager);

        $this->owner = User::factory()->create(['name' => 'Ana', 'email' => 'ana-'.uniqid().'@t.test']);
        $this->admin = User::factory()->admin()->create(['name' => 'Admin', 'email' => 'admin-'.uniqid().'@t.test']);

        $this->agent = Agent::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Asistente '.uniqid(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->base);
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
            $p = $dir.'/'.$file;
            is_dir($p) ? $this->rrmdir($p) : unlink($p);
        }
        rmdir($dir);
    }

    public function test_grants_listed_and_revoke_removes_and_writes_file(): void
    {
        $this->actingAs($this->owner);

        $grant = ApprovalGrants::add($this->agent, 'git status', $this->owner->id);
        ApprovalGrants::add($this->agent, 'npm test', $this->owner->id);

        $component = Livewire::test(\App\Livewire\Agents\Detail::class, ['agent' => $this->agent]);
        $component->assertSee('git status')->assertSee('npm test');

        $component->call('revokeGrant', $grant->id)
            ->assertSee('npm test')
            ->assertDontSee('git status');

        $this->assertDatabaseMissing('agent_approval_grants', [
            'agent_id' => $this->agent->id,
            'command' => 'git status',
        ]);

        $json = json_decode(file_get_contents($this->base.'/'.$this->agent->id.'/data/approvals.json'), true);
        $this->assertSame(['npm test'], array_column($json['grants'], 'command'));
    }

    public function test_admin_audit_on_revoke(): void
    {
        $this->actingAs($this->admin);

        $grant = ApprovalGrants::add($this->agent, 'git status', $this->owner->id);

        Livewire::test(\App\Livewire\Agents\Detail::class, ['agent' => $this->agent])
            ->call('revokeGrant', $grant->id);

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->admin->id,
            'action' => 'agent.approval.revoked',
            'target_type' => 'agent',
            'target_id' => (string) $this->agent->id,
        ]);
    }
}
