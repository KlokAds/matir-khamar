<?php

namespace App\Http\Middleware;

use App\Models\KlokToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * /mcp: a Klok token in "Authorization: Bearer ...", checked on every request (no session, no
 * cookies). Klok then works with the permissions of the owner who holds the token, and what it
 * books is booked by the "Klok" user, so pages and the audit log show it came from Klok.
 */
class AuthenticateKlokToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        $token = $plain !== '' ? KlokToken::findActive($plain) : null;

        if ($token === null) {
            return $this->error(401, 'Missing, wrong or revoked Klok token. Make a new one on the server: php artisan klok:token');
        }

        $owner = $token->user;

        if (! $owner->is_active || ! $owner->hasAbility('view-reports')) {
            return $this->error(403, 'The person this token belongs to is switched off or may not see the accounts any more.');
        }

        $key = 'klok-mcp:'.$token->id;
        $perMinute = max(1, (int) config('khamar.klok_requests_per_minute', 120));

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return $this->error(429, 'Too many requests. Wait a minute and try again.')
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        $assistant = KlokToken::assistant();
        Auth::setUser($assistant);
        $request->setUserResolver(fn () => $assistant);
        $request->attributes->set('klokOwner', $owner);
        $request->attributes->set('klokToken', $token);
        app()->setLocale('en');

        // Once a minute is enough to show when the token was last used.
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }

    private function error(int $status, string $message): JsonResponse
    {
        // A JSON-RPC shaped body, so MCP clients show the reason.
        return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $message]], $status);
    }
}
