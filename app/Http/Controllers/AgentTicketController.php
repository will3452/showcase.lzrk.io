<?php

namespace App\Http\Controllers;

use App\Models\TicketAgent;
use App\Models\TicketAttempt;
use App\Services\TicketQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class AgentTicketController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        $leaseSeconds = (int) config('showcase.ticket_lease_seconds');

        return response()->json([
            'agent' => [
                'id' => $agent->getKey(),
                'name' => $agent->name,
                'allowed_types' => $agent->allowedTypes(),
            ],
            'lease_seconds' => $leaseSeconds,
            'renew_after_seconds' => max(1, intdiv($leaseSeconds, 3)),
            'poll_after_seconds' => 5,
        ]);
    }

    public function claim(Request $request, TicketQueue $queue): JsonResponse|Response
    {
        $claim = $queue->claim($this->agent($request));

        if ($claim === null) {
            return response()->noContent();
        }

        $ticket = $claim->ticket;

        return response()->json([
            ...$this->lease($claim),
            'ticket' => [
                'id' => $ticket->getKey(),
                'type' => $ticket->type,
                'title' => $ticket->title,
                'prompt' => $ticket->prompt,
                'source_plan_id' => $ticket->source_plan_id,
            ],
        ]);
    }

    public function renew(Request $request, TicketQueue $queue, int $attempt): JsonResponse
    {
        return response()->json($this->lease($queue->renew($this->agent($request), $attempt)));
    }

    public function result(Request $request, TicketQueue $queue, int $attempt): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'Send the result as JSON.');

        $result = Validator::make($request->json()->all(), [
            'outcome' => ['required', 'in:completed,blocked,failed'],
            'plan_markdown' => ['sometimes', 'string', 'max:50000'],
            'summary' => ['sometimes', 'string', 'max:10000'],
            'reason' => ['sometimes', 'string', 'max:10000'],
            'checks' => ['sometimes', 'array', 'list', 'max:30'],
            'checks.*' => ['required', 'string', 'max:1000'],
            'links' => ['sometimes', 'array', 'list', 'max:20'],
            'links.*' => ['required', 'url:http,https', 'max:2048'],
        ])->validate();

        $claim = $queue->report($this->agent($request), $attempt, $result);

        return response()->json([
            'claim_id' => $claim->getKey(),
            'ticket_id' => (int) $claim->ticket_id,
            'ticket_status' => $claim->ticket->status,
            'outcome' => $claim->result['outcome'],
        ]);
    }

    private function agent(Request $request): TicketAgent
    {
        return $request->attributes->get(TicketAgent::class);
    }

    private function lease(TicketAttempt $claim): array
    {
        $now = now();

        return [
            'claim' => [
                'id' => $claim->getKey(),
                'expires_at' => $claim->expires_at->toISOString(),
            ],
            'server_time' => $now->toISOString(),
            'expires_in_seconds' => max(0, (int) $now->diffInSeconds($claim->expires_at)),
        ];
    }
}
