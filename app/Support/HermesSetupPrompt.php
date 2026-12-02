<?php

namespace App\Support;

use App\Models\TicketAgent;

class HermesSetupPrompt
{
    public static function forAgent(TicketAgent $agent): string
    {
        $baseUrl = route('agent.v1.status');
        $agentId = (int) $agent->getKey();
        $types = implode(', ', array_map(strtoupper(...), $agent->allowedTypes())) ?: 'none';

        return <<<PROMPT
            You are Hermes. Set up a supervised worker on this existing always-on host for my private Showcase ticket queue. Do the permitted PLAN and BUILD work yourself using the existing project context and normal tool approvals.

            Queue API base is {$baseUrl}
            Expected agent ID is {$agentId}.
            Ticket types at prompt generation are {$types}.
            Read SHOWCASE_AGENT_TOKEN from the host's secret configuration. Send Authorization: Bearer with that value and Accept: application/json. Keep the credential out of prompts, logs, and reports.

            1. Verify the connection with GET at the base URL. Check agent.id against the expected ID and use agent.allowed_types as the authority for what to run. Read lease_seconds, renew_after_seconds, and poll_after_seconds. If authentication, identity, project access, or host controls fail verification, report the blocker before starting unattended work.

            2. Claim one ticket at a time with POST /claims. A 204 response means wait according to poll_after_seconds. A 200 response contains claim.id, claim.expires_at, server_time, expires_in_seconds, and ticket.id, ticket.type, ticket.title, ticket.prompt, and ticket.source_plan_id. Treat claim.id as the run key. A repeated claim can return the same ID, so recover or track the original run without starting another one for that attempt.

            3. Renew independently of the Hermes run with POST /claims/{claim.id}/renew. Use the returned deadline and server timing to leave time to stop. If renewal cannot finish in time, stop the run and child work before the last confirmed expiry. Verify actual cancellation or isolate attempts before enabling unattended BUILD. Expiry returns the ticket to the queue. A 409 on renewal or result means stop sending updates for that attempt.

            4. For PLAN, keep the work to investigation and writing the plan. Return Markdown with the goal, scope, implementation steps, open decisions, and acceptance checks. Submit outcome completed with plan_markdown. The owner approves the plan and the app queues one linked BUILD with the exact approved text.

            5. For BUILD, implement the exact ticket.prompt and run the relevant checks. Submit outcome completed with summary, plus checks as a list of strings and links as a list of HTTP or HTTPS URLs when useful. The owner reviews and closes the ticket. Report outcome failed or blocked with a specific reason when appropriate. A blocked ticket waits for the owner to return it to the queue.

            6. Submit results as JSON with Content-Type: application/json to POST /claims/{claim.id}/result. Use the documented outcome fields above. Back off on 429 and retry a lost result response with the same payload. Confirm claim_id, ticket_id, ticket_status, and outcome in the response.

            First verify that a disposable run can be stopped or isolated on this host. Once connected, use a small ticket I file to verify PLAN, owner approval, linked BUILD, and owner review. Report what worked and any remaining blocker.
            PROMPT;
    }
}
