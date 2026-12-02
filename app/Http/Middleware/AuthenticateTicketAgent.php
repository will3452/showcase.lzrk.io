<?php

namespace App\Http\Middleware;

use App\Models\TicketAgent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateTicketAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $agent = null;

        if (preg_match('/\ABearer ([A-Za-z0-9_-]{32,128})\z/i', $request->header('Authorization', ''), $matches) === 1) {
            $agent = TicketAgent::query()
                ->where('token_hash', hash('sha256', $matches[1]))
                ->whereNull('revoked_at')
                ->first();
        }

        abort_unless($agent, 401, 'A valid agent credential is required.', ['WWW-Authenticate' => 'Bearer realm="showcase-agent"']);

        $request->attributes->set(TicketAgent::class, $agent);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
