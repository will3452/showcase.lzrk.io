<?php

namespace App\Services;

use App\Exceptions\TicketQueueConflict;
use App\Models\Ticket;
use App\Models\TicketAgent;
use App\Models\TicketAttempt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketQueue
{
    public function claim(TicketAgent $agent): ?TicketAttempt
    {
        return DB::transaction(function () use ($agent): ?TicketAttempt {
            $agent = $this->lockAgent($agent);
            $types = $agent->allowedTypes();
            abort_if($types === [], 403, 'This agent cannot claim tickets.');

            // A retry after a lost response returns the same claim without issuing a second attempt.
            $active = TicketAttempt::query()
                ->where('ticket_agent_id', $agent->id)
                ->where('status', TicketAttempt::STATUS_ACTIVE)
                ->first();

            if ($active !== null) {
                $ticket = $this->lockTicket($active->ticket_id);
                $attempt = $this->latestAttempt($ticket);

                if ($attempt?->is($active) && $attempt->status === TicketAttempt::STATUS_ACTIVE
                    && $ticket->status === Ticket::STATUS_IN_PROGRESS && ! $this->expire($ticket, $attempt)) {
                    $this->authorizeType($agent, $ticket);

                    return $attempt->setRelation('ticket', $ticket);
                }
            }

            $afterId = 0;

            while ($ticket = $this->nextTicket($types, $afterId)) {
                $afterId = $ticket->id;

                if ($ticket->status === Ticket::STATUS_IN_PROGRESS && ! $this->expire($ticket, $this->latestAttempt($ticket))) {
                    continue;
                }

                $ticket->forceFill(['status' => Ticket::STATUS_IN_PROGRESS])->save();

                return $ticket->attempts()->create([
                    'ticket_agent_id' => $agent->id,
                    'expires_at' => now()->addSeconds($this->leaseSeconds()),
                ])->setRelation('ticket', $ticket);
            }

            return null;
        }, 5);
    }

    public function renew(TicketAgent $agent, int $attemptId): TicketAttempt
    {
        return DB::transaction(function () use ($agent, $attemptId): TicketAttempt {
            [$ticket, $attempt] = $this->lockAgentAttempt($agent, $attemptId);
            $this->requireActive($ticket, $attempt);
            $attempt->forceFill(['expires_at' => now()->addSeconds($this->leaseSeconds())])->save();

            return $attempt->setRelation('ticket', $ticket);
        }, 5);
    }

    public function report(TicketAgent $agent, int $attemptId, array $result): TicketAttempt
    {
        return DB::transaction(function () use ($agent, $attemptId, $result): TicketAttempt {
            [$ticket, $attempt] = $this->lockAgentAttempt($agent, $attemptId);

            if ($ticket->status !== Ticket::STATUS_OPEN && $attempt->result !== null
                && $this->sameResult($attempt->result, $result)) {
                return $attempt->setRelation('ticket', $ticket);
            }

            $this->requireActive($ticket, $attempt);
            $this->validateResult($ticket, $result);

            $attempt->forceFill([
                'status' => $result['outcome'],
                'finished_at' => now(),
                'result' => $result,
            ])->save();

            $ticket->forceFill([
                'status' => $result['outcome'] === TicketAttempt::STATUS_COMPLETED
                    ? Ticket::STATUS_FOR_REVIEW
                    : Ticket::STATUS_BLOCKED,
            ])->save();

            return $attempt->setRelation('ticket', $ticket);
        }, 5);
    }

    public function approvePlan(Ticket $ticket, int $expectedAttemptId): Ticket
    {
        return DB::transaction(function () use ($ticket, $expectedAttemptId): Ticket {
            $ticket = $this->lockTicket($ticket->id);
            $attempt = $this->requireAttempt($ticket, $expectedAttemptId);

            if ($ticket->type !== Ticket::TYPE_PLAN || $attempt->status !== TicketAttempt::STATUS_COMPLETED) {
                throw new TicketQueueConflict('Only a completed PLAN can be approved.');
            }

            if ($ticket->status === Ticket::STATUS_CLOSED) {
                $build = $ticket->linkedBuild()->first();

                if ($build?->approved_attempt_id === $expectedAttemptId) {
                    return $build;
                }
            }

            if ($ticket->status !== Ticket::STATUS_FOR_REVIEW) {
                throw new TicketQueueConflict('The PLAN is no longer waiting for approval.');
            }

            $plan = $attempt->result['plan_markdown'] ?? null;

            if (! is_string($plan) || trim($plan) === '') {
                throw new TicketQueueConflict('The PLAN result has no plan text to approve.');
            }

            $build = $ticket->linkedBuild()->make([
                'type' => Ticket::TYPE_BUILD,
                'title' => $ticket->title,
                'prompt' => $plan,
            ]);
            $build->forceFill(['approved_attempt_id' => $attempt->id])->save();
            $this->close($ticket);

            return $build;
        }, 5);
    }

    public function closeBuild(Ticket $ticket, int $expectedAttemptId): Ticket
    {
        return DB::transaction(function () use ($ticket, $expectedAttemptId): Ticket {
            $ticket = $this->lockTicket($ticket->id);
            $attempt = $this->requireAttempt($ticket, $expectedAttemptId);

            if ($ticket->type !== Ticket::TYPE_BUILD || $attempt->status !== TicketAttempt::STATUS_COMPLETED
                || ! in_array($ticket->status, [Ticket::STATUS_FOR_REVIEW, Ticket::STATUS_CLOSED], true)) {
                throw new TicketQueueConflict('Only a completed BUILD can be closed.');
            }

            if ($ticket->status === Ticket::STATUS_FOR_REVIEW) {
                $this->close($ticket);
            }

            return $ticket;
        }, 5);
    }

    public function requeueBlocked(Ticket $ticket, int $expectedAttemptId): Ticket
    {
        return DB::transaction(function () use ($ticket, $expectedAttemptId): Ticket {
            $ticket = $this->lockTicket($ticket->id);
            $attempt = $this->requireAttempt($ticket, $expectedAttemptId);

            if (! in_array($attempt->status, [TicketAttempt::STATUS_BLOCKED, TicketAttempt::STATUS_FAILED], true)
                || ! in_array($ticket->status, [Ticket::STATUS_BLOCKED, Ticket::STATUS_OPEN], true)) {
                throw new TicketQueueConflict('Only a blocked ticket can be returned to the queue.');
            }

            if ($ticket->status === Ticket::STATUS_BLOCKED) {
                $ticket->forceFill(['status' => Ticket::STATUS_OPEN])->save();
            }

            return $ticket;
        }, 5);
    }

    public function expireClaims(): int
    {
        $expired = 0;
        $candidateIds = TicketAttempt::query()
            ->where('status', TicketAttempt::STATUS_ACTIVE)
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit(100)
            ->pluck('ticket_id');

        foreach ($candidateIds as $ticketId) {
            $didExpire = DB::transaction(function () use ($ticketId): bool {
                $ticket = $this->lockTicket($ticketId);

                return $this->expire($ticket, $this->latestAttempt($ticket));
            }, 5);

            $expired += (int) $didExpire;
        }

        return $expired;
    }

    private function nextTicket(array $types, int $afterId): ?Ticket
    {
        return Ticket::query()
            ->where('id', '>', $afterId)
            ->whereIn('type', $types)
            ->where(fn (Builder $query): Builder => $query
                ->where('status', Ticket::STATUS_OPEN)
                ->orWhere(fn (Builder $query): Builder => $query
                    ->where('status', Ticket::STATUS_IN_PROGRESS)
                    ->whereHas('attempts', fn (Builder $attempts): Builder => $attempts
                        ->where('status', TicketAttempt::STATUS_ACTIVE)
                        ->where('expires_at', '<=', now()))))
            ->oldest('id')
            ->lockForUpdate()
            ->first();
    }

    private function expire(Ticket $ticket, ?TicketAttempt $attempt): bool
    {
        if ($ticket->status !== Ticket::STATUS_IN_PROGRESS || $attempt?->status !== TicketAttempt::STATUS_ACTIVE
            || $attempt->expires_at->isFuture()) {
            return false;
        }

        $attempt->forceFill(['status' => TicketAttempt::STATUS_EXPIRED, 'finished_at' => $attempt->expires_at])->save();
        $ticket->forceFill(['status' => Ticket::STATUS_OPEN])->save();

        return true;
    }

    private function lockAgent(TicketAgent $agent): TicketAgent
    {
        abort_if($agent->token_hash === null, 401, 'Agent credential is invalid.');

        $authenticated = TicketAgent::query()
            ->whereKey($agent->id)
            ->whereNull('revoked_at')
            ->where('token_hash', $agent->token_hash);

        // Acquire the write lock before reading so SQLite does not need to upgrade a read transaction.
        (clone $authenticated)->update(['last_seen_at' => now()]);
        $current = $authenticated->lockForUpdate()->first();

        abort_unless($current !== null && hash_equals($current->token_hash, $agent->token_hash), 401, 'Agent credential is invalid.');

        return $current;
    }

    private function authorizeType(TicketAgent $agent, Ticket $ticket): void
    {
        abort_unless(in_array($ticket->type, $agent->allowedTypes(), true), 403, 'This agent cannot work on this ticket type.');
    }

    private function lockAgentAttempt(TicketAgent $agent, int $attemptId): array
    {
        $agent = $this->lockAgent($agent);
        $owned = TicketAttempt::query()->where('ticket_agent_id', $agent->id)->findOrFail($attemptId);
        $ticket = $this->lockTicket($owned->ticket_id);
        $this->authorizeType($agent, $ticket);

        return [$ticket, $this->requireAttempt($ticket, $attemptId)];
    }

    private function lockTicket(int $ticketId): Ticket
    {
        $ticket = Ticket::query()->whereKey($ticketId);

        // SQLite ignores FOR UPDATE. Reserve a writer before inspecting the ticket's state.
        if (DB::connection()->getDriverName() === 'sqlite') {
            (clone $ticket)->toBase()->update(['status' => DB::raw('status')]);
        }

        return $ticket->lockForUpdate()->firstOrFail();
    }

    private function latestAttempt(Ticket $ticket): ?TicketAttempt
    {
        return $ticket->attempts()->latest('id')->lockForUpdate()->first();
    }

    private function requireAttempt(Ticket $ticket, int $attemptId): TicketAttempt
    {
        $attempt = $this->latestAttempt($ticket);

        if ($attempt?->id !== $attemptId) {
            throw new TicketQueueConflict('This is no longer the current attempt.');
        }

        return $attempt;
    }

    private function requireActive(Ticket $ticket, TicketAttempt $attempt): void
    {
        if ($ticket->status !== Ticket::STATUS_IN_PROGRESS || $attempt->status !== TicketAttempt::STATUS_ACTIVE
            || ! $attempt->expires_at->isFuture()) {
            throw new TicketQueueConflict('This claim is no longer active.');
        }
    }

    private function validateResult(Ticket $ticket, array $result): void
    {
        $outcome = $result['outcome'] ?? null;

        if (! in_array($outcome, [TicketAttempt::STATUS_COMPLETED, TicketAttempt::STATUS_BLOCKED, TicketAttempt::STATUS_FAILED], true)) {
            throw ValidationException::withMessages(['outcome' => 'Choose completed, blocked, or failed.']);
        }

        $field = $outcome === TicketAttempt::STATUS_COMPLETED
            ? ($ticket->type === Ticket::TYPE_PLAN ? 'plan_markdown' : 'summary')
            : 'reason';

        if (! is_string($result[$field] ?? null) || trim($result[$field]) === '') {
            throw ValidationException::withMessages([$field => 'This field is required for this result.']);
        }
    }

    private function sameResult(array $stored, array $incoming): bool
    {
        ksort($stored);
        ksort($incoming);

        return $stored === $incoming;
    }

    private function close(Ticket $ticket): void
    {
        $ticket->forceFill(['status' => Ticket::STATUS_CLOSED, 'closed_at' => now()])->save();
    }

    private function leaseSeconds(): int
    {
        return (int) config('showcase.ticket_lease_seconds', 120);
    }
}
