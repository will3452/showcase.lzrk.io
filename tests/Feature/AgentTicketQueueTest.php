<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TicketAgent;
use App\Models\User;
use App\Services\TicketQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentTicketQueueTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/agent/v1';

    public function test_agent_api_requires_an_active_bearer_credential_even_with_an_owner_session(): void
    {
        [$agent, $token] = $this->agent('Hermes');
        $this->assertSame(hash('sha256', $token), $agent->refresh()->token_hash);

        $this->getJson(self::API)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_owner' => true]))
            ->postJson(self::API.'/claims')->assertUnauthorized();

        $identity = $this->withToken($token)->getJson(self::API)
            ->assertOk()
            ->assertJsonPath('agent.name', 'Hermes')
            ->assertJsonPath('agent.allowed_types', ['plan', 'build'])
            ->assertDontSee($token);
        $this->assertStringContainsString('no-store', $identity->headers->get('Cache-Control', ''));

        $replacement = $agent->issueToken();
        $this->withToken($token)->getJson(self::API)->assertUnauthorized();
        $this->withToken($replacement)->getJson(self::API)->assertOk();
        $agent->revokeToken();
        $this->getJson(self::API)->assertUnauthorized();
    }

    public function test_allowed_types_and_active_claims_are_enforced_per_agent(): void
    {
        [, $plannerToken] = $this->agent('Planner', build: false);
        [, $builderToken] = $this->agent('Builder', plan: false);
        $build = $this->ticket('build');
        $plan = $this->ticket('plan');

        $claim = $this->withToken($plannerToken)->postJson(self::API.'/claims')
            ->assertOk()
            ->assertJsonPath('ticket.id', $plan->id)
            ->assertJsonStructure(['claim' => ['id', 'expires_at'], 'server_time', 'expires_in_seconds']);
        $attempt = $plan->attempts()->sole();
        $this->assertSame('in_progress', $plan->refresh()->status);
        $this->assertSame('open', $build->refresh()->status);

        $this->postJson(self::API.'/claims')->assertOk()->assertJsonPath('claim.id', $claim->json('claim.id'));
        $this->assertSame(1, $plan->attempts()->count());

        $this->withToken($builderToken)->postJson(self::API.'/claims')->assertOk();
        $this->assertSame('in_progress', $build->refresh()->status);
        $this->postJson(self::API.'/claims/'.$attempt->id.'/renew')
            ->assertNotFound()->assertDontSee($plan->prompt);
    }

    public function test_a_reviewed_plan_queues_exactly_one_build_with_the_exact_plan_and_owner_closes_it(): void
    {
        [, $token] = $this->agent('Hermes');
        $plan = $this->ticket('plan');
        $markdown = "# Plan\n\n    Indented instruction\n\n";
        $queue = app(TicketQueue::class);

        $this->withToken($token)->postJson(self::API.'/claims')->assertOk();
        $planAttempt = $plan->attempts()->sole();
        $this->postJson(self::API.'/claims/'.$planAttempt->id.'/result', ['outcome' => 'completed'])
            ->assertUnprocessable();
        $this->postJson(self::API.'/claims/'.$planAttempt->id.'/result', [
            'outcome' => 'completed',
            'plan_markdown' => $markdown,
        ])->assertSuccessful();

        $this->assertSame('for_review', $plan->refresh()->status);
        $this->assertSame($markdown, $planAttempt->refresh()->result['plan_markdown']);
        $build = $queue->approvePlan($plan, $planAttempt->id);
        $this->assertSame($build->id, $queue->approvePlan($plan, $planAttempt->id)->id);
        $this->assertSame($plan->id, $build->source_plan_id);
        $this->assertSame($markdown, $build->prompt);
        $this->assertSame(1, Ticket::query()->where('type', 'build')->count());

        $this->postJson(self::API.'/claims')->assertOk()->assertJsonFragment(['prompt' => $markdown]);
        $buildAttempt = $build->attempts()->sole();
        $this->postJson(self::API.'/claims/'.$buildAttempt->id.'/result', [
            'outcome' => 'completed',
            'summary' => 'Updated the mobile layout.',
            'checks' => ['The layout fits at 320 px.'],
        ])->assertSuccessful();

        $this->assertSame('for_review', $build->refresh()->status);
        $queue->closeBuild($build, $buildAttempt->id);
        $this->assertSame('closed', $build->refresh()->status);
    }

    public function test_claim_expiry_releases_the_ticket_and_rejects_old_updates_after_reassignment(): void
    {
        $this->freezeTime();
        config(['showcase.ticket_lease_seconds' => 120]);
        [, $hermesToken] = $this->agent('Hermes');
        [, $otherToken] = $this->agent('Second worker');
        $ticket = $this->ticket('build');

        $this->withToken($hermesToken)->postJson(self::API.'/claims')->assertOk();
        $old = $ticket->attempts()->sole();
        $originalExpiry = $old->expires_at;
        $this->travel(70)->seconds();
        $this->postJson(self::API.'/claims/'.$old->id.'/renew')->assertSuccessful();
        $this->assertTrue($old->refresh()->expires_at->greaterThan($originalExpiry));

        $this->travel(51)->seconds();
        $this->withToken($otherToken)->postJson(self::API.'/claims')->assertNoContent();
        $this->travel(70)->seconds();

        $this->withToken($hermesToken)->postJson(self::API.'/claims/'.$old->id.'/renew')->assertConflict();
        $this->withToken($otherToken)->postJson(self::API.'/claims')->assertOk();
        $this->assertSame('expired', $old->refresh()->status);
        $this->assertSame(2, $ticket->attempts()->count());
        $this->withToken($hermesToken)->postJson(self::API.'/claims/'.$old->id.'/result', [
            'outcome' => 'completed',
            'summary' => 'An old result.',
        ])->assertConflict();
        $this->assertNull($old->refresh()->result);
        $this->assertSame('in_progress', $ticket->refresh()->status);
    }

    public function test_a_reported_blocker_leaves_the_ticket_parked_until_the_owner_requeues_it(): void
    {
        $this->freezeTime();
        [, $token] = $this->agent('Hermes');
        $ticket = $this->ticket('build');

        $this->withToken($token)->postJson(self::API.'/claims')->assertOk();
        $attempt = $ticket->attempts()->sole();
        $result = ['outcome' => 'blocked', 'reason' => 'The test fixture is missing.'];
        $this->postJson(self::API.'/claims/'.$attempt->id.'/result', $result)->assertSuccessful();
        $this->postJson(self::API.'/claims/'.$attempt->id.'/result', $result)->assertSuccessful();
        $this->travel(1)->hour();
        $this->postJson(self::API.'/claims')->assertNoContent();
        $this->assertSame('blocked', $ticket->refresh()->status);

        app(TicketQueue::class)->requeueBlocked($ticket, $attempt->id);
        $this->postJson(self::API.'/claims')->assertOk();
        $this->assertSame(2, $ticket->attempts()->count());
        $this->assertSame('blocked', $attempt->refresh()->status);
        $this->assertSame($result['reason'], $attempt->result['reason']);
    }

    private function ticket(string $type): Ticket
    {
        return Ticket::query()->create([
            'title' => ucfirst($type).' the mobile layout',
            'type' => $type,
            'prompt' => 'Make the Selected work summary fit at 320 px.',
        ]);
    }

    /** @return array{TicketAgent, string} */
    private function agent(string $name, bool $plan = true, bool $build = true): array
    {
        $agent = TicketAgent::query()->create(['name' => $name, 'can_plan' => $plan, 'can_build' => $build]);

        return [$agent, $agent->issueToken()];
    }
}
