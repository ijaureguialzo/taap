<?php

namespace Tests\Feature\Agents;

use App\Agents\AgentManager;
use App\Enums\AgentRuntime;
use App\Enums\AgentStatus;
use App\Livewire\Agents\Detail;
use App\Models\Agent;
use App\Models\AgentApprovalGrant;
use App\Models\User;
use App\Services\ApprovalGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Tarjeta «Grants «siempre»» del detalle del agente (3.3): listado visible,
 * revocación persiste y refresca, tarjeta vacía sin grants.
 */
class DetailGrantsTest extends TestCase
{
    use RefreshDatabase;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->createMock(AgentManager::class);
        $manager->method('restart')->willReturnCallback(fn ($a) => $a);
        $this->app->instance(AgentManager::class, $manager);

        Queue::fake();

        $this->base = sys_get_temp_dir().'/taap-detail-grants-'.uniqid();
        config(['taap.agents.data_base' => $this->base]);

        $this->user = User::factory()->create(['fs_slug' => 'ana']);
        $this->actingAs($this->user);

        app()->setLocale('es');
    }

    protected function tearDown(): void
    {
        $base = $this->base;
        parent::tearDown();
        if (is_dir($base)) {
            exec('rm -rf '.escapeshellarg($base));
        }
    }

    protected function makeAgent(): Agent
    {
        return Agent::factory()->create([
            'owner_id' => $this->user->id,
            'runtime' => AgentRuntime::Claude,
            'status' => AgentStatus::Idle,
        ]);
    }

    protected function grantFor(Agent $agent, string $grantKey = "Bash\n{\"command\":\"git status\"}", string $display = 'git status'): AgentApprovalGrant
    {
        return AgentApprovalGrant::create([
            'agent_id' => $agent->id,
            'grant_key' => $grantKey,
            'display' => $display,
            'created_by' => $this->user->id,
        ]);
    }

    protected function filePath(Agent $agent): string
    {
        return $this->base.'/'.$agent->id.'/data/approvals.json';
    }

    public function test_grants_card_lists_grants(): void
    {
        $agent = $this->makeAgent();
        $this->grantFor($agent);

        $this->grantFor($agent, "Bash\n{\"command\":\"ls\"}", 'ls');

        Livewire::test(Detail::class, ['agent' => $agent])
            ->assertSee('Grants «siempre»', escape: false)
            ->assertSee('git status')
            ->assertSee('ls');
    }

    public function test_revoke_persists_and_refreshes_card_and_file(): void
    {
        $agent = $this->makeAgent();
        $grant = $this->grantFor($agent);

        // El fichero inicial (como lo dejaría el servicio)
        app(ApprovalGrantService::class)->regenerate($agent);
        $this->assertFileExists($this->filePath($agent));

        $this->assertDatabaseHas('agent_approval_grants', ['id' => $grant->id]);

        Livewire::test(Detail::class, ['agent' => $agent])
            ->call('revokeGrant', $grant->id)
            ->assertDontSee('git status');

        $this->assertDatabaseMissing('agent_approval_grants', ['id' => $grant->id]);

        $payload = json_decode(file_get_contents($this->filePath($agent)), true);
        $this->assertSame([], $payload['grants']);

        $this->assertDatabaseHas('audit_log', [
            'actor_id' => $this->user->id,
            'action' => 'agent.approval.revoked',
            'target_id' => (string) $agent->id,
        ]);
    }

    public function test_revoke_unknown_grant_is_a_safe_noop(): void
    {
        $agent = $this->makeAgent();
        $this->grantFor($agent);

        Livewire::test(Detail::class, ['agent' => $agent])
            ->call('revokeGrant', 999999)
            ->assertSee('git status');

        $this->assertSame(1, $agent->grants()->count() ?? 0, 'el grant no desaparece');
    }

    public function test_empty_grants_card_shows_empty_state(): void
    {
        $agent = $this->makeAgent();

        Livewire::test(Detail::class, ['agent' => $agent])
            ->assertSee('Grants «siempre»', escape: false)
            ->assertSee('Sin grants de «permitir siempre».', escape: false);
    }
}
