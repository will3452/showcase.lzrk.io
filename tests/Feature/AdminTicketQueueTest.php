<?php

namespace Tests\Feature;

use App\Filament\Resources\TicketAgents\Pages\CreateTicketAgent;
use App\Filament\Resources\TicketAgents\Pages\EditTicketAgent;
use App\Filament\Resources\Tickets\Pages\CreateTicket;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Models\Ticket;
use App\Models\TicketAgent;
use App\Models\User;
use App\Services\TicketQueue;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class AdminTicketQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticket_and_agent_pages_require_the_owner_login(): void
    {
        $this->get('/admin/tickets')->assertRedirect('/admin/login');
        $this->get('/admin/agents')->assertRedirect('/admin/login');

        $this->actingAs(User::factory()->create(['is_owner' => false]));
        $this->get('/admin/tickets')->assertForbidden();
        $this->get('/admin/agents')->assertForbidden();
    }

    public function test_owner_imports_an_editable_markdown_prompt_and_files_a_build(): void
    {
        $this->signInAsOwner();
        $prompt = "# Tighten spacing\n\n    Keep this indentation.\n\n";

        Livewire::test(CreateTicket::class)
            ->fillForm(['type' => 'build', 'title' => 'Tighten spacing'])
            ->callAction('importPrompt', ['file' => [UploadedFile::fake()->createWithContent('prompt.md', $prompt)]])
            ->assertHasNoActionErrors()
            ->assertFormSet(['prompt' => $prompt])
            ->fillForm(['prompt' => $prompt.'Add the 320 px check.'])
            ->call('create')
            ->assertHasNoFormErrors();

        $ticket = Ticket::query()->sole();
        $this->assertSame('open', $ticket->status);
        $this->assertSame($prompt.'Add the 320 px check.', $ticket->prompt);
    }

    public function test_hermes_setup_command_pins_installer_files_and_keeps_credentials_private(): void
    {
        $agent = TicketAgent::query()->create(['name' => 'Hermes', 'can_build' => true]);
        $token = $agent->issueToken();
        $agentUrl = 'https://private-showcase.example.test/admin/agents/'.$agent->id.'/edit';

        $this->get($agentUrl)->assertRedirect('https://private-showcase.example.test/admin/login');
        $this->signInAsOwner();

        $this->get($agentUrl)
            ->assertOk()
            ->assertSeeText('Copy setup command')
            ->assertSeeText('https://private-showcase.example.test/api/agent/v1')
            ->assertSeeText('https://private-showcase.example.test/hermes/install.sh')
            ->assertSeeText('--agent-id '.$agent->id)
            ->assertSee('$(pwd -P)')
            ->assertSeeText(hash_file('sha256', public_path('hermes/install.sh')))
            ->assertSeeText(hash_file('sha256', public_path('hermes/worker.py')))
            ->assertSeeText(hash_file('sha256', public_path('hermes/runtime.py')))
            ->assertDontSeeText('Copy installation prompt')
            ->assertDontSee($token)
            ->assertDontSee($agent->token_hash);
    }

    public function test_owner_issues_credentials_and_approves_and_closes_tickets_from_the_admin(): void
    {
        $this->signInAsOwner();
        Livewire::test(CreateTicketAgent::class)
            ->fillForm(['name' => 'Hermes', 'ticket_types' => ['plan', 'build']])
            ->call('create')
            ->assertHasNoFormErrors();

        $agent = TicketAgent::query()->sole();
        Livewire::test(EditTicketAgent::class, ['record' => $agent->id])
            ->callAction('issueToken')
            ->assertHasNoActionErrors()
            ->assertDispatched('ticket-agent-token-issued');
        $this->assertNotNull($agent->refresh()->token_hash);
        $this->get('/admin/agents')->assertOk()->assertSeeText('Hermes');

        Livewire::test(CreateTicket::class)
            ->fillForm(['type' => 'plan', 'title' => 'Plan spacing changes', 'prompt' => 'Plan a mobile layout fix.'])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = Ticket::query()->sole();
        $this->get('/admin/tickets')->assertOk()->assertSeeText($plan->title);
        $queue = app(TicketQueue::class);
        $planAttempt = $queue->claim($agent);
        $queue->report($agent, $planAttempt->id, ['outcome' => 'completed', 'plan_markdown' => "# Plan\n\nAdjust mobile spacing.\n"]);

        Livewire::test(ViewTicket::class, ['record' => $plan->id])
            ->callAction('approvePlan')
            ->assertHasNoActionErrors();

        $build = Ticket::query()->where('source_plan_id', $plan->id)->sole();
        $this->assertSame('open', $build->status);
        $buildAttempt = $queue->claim($agent);
        $queue->report($agent, $buildAttempt->id, ['outcome' => 'completed', 'summary' => 'Adjusted the mobile layout.']);

        Livewire::test(ViewTicket::class, ['record' => $build->id])
            ->callAction('closeBuild')
            ->assertHasNoActionErrors();

        $this->assertSame('closed', $build->refresh()->status);
        Livewire::test(EditTicketAgent::class, ['record' => $agent->id])
            ->callAction('revokeToken')
            ->assertHasNoActionErrors();
        $this->assertNotNull($agent->refresh()->revoked_at);
    }

    private function signInAsOwner(): void
    {
        $this->actingAs(User::factory()->create(['is_owner' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
