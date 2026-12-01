<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caps how many distinct unrecognized SDK keys one client address may present per
 * minute. Wraps `sdk.key` and only looks at its outcome: a request that authenticated
 * is never counted and never refused, so a flood of bad keys from a shared address (a
 * proxy that is not trusted, a NAT) cannot take the ruleset, and with it the kill
 * switch, away from SDKs holding a valid key. Past the cap, unrecognized keys from the
 * address are answered 429 with Retry-After instead of 401, and one warning is logged.
 *
 * Distinct keys are what count, so a deployment still polling with one stale key keeps
 * getting a 401 that names the problem. Resistance to guessing comes from the key's
 * entropy (docs/decisions.md, section 7); this check makes a scan visible and tells
 * the client to back off. The budget is per `$request->ip()`, so behind a reverse
 * proxy TRUSTED_PROXIES has to list it (config/trustedproxy.php).
 */
class ThrottleUnknownSdkKeys
{
    public const WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $limit = (int) config('flagline.sdk_key_guess_limit');

        if ($limit <= 0 || ! self::wasRefusedByKeyCheck($request, $response)) {
            return $response;
        }

        $budget = 'sdk-unknown-keys:'.$request->ip();

        if (RateLimiter::tooManyAttempts($budget, $limit)) {
            return AuthenticateSdkKey::error(429, 'rate_limited', 'Too many unrecognized SDK keys from this address. Check the key the SDK is configured with.')
                ->withHeaders(['Retry-After' => max(1, RateLimiter::availableIn($budget))]);
        }

        self::count($request, $budget, $limit);

        return $response;
    }

    private static function wasRefusedByKeyCheck(Request $request, Response $response): bool
    {
        return $response->getStatusCode() === 401
            && ! $request->attributes->has(AuthenticateSdkKey::ATTRIBUTE);
    }

    /**
     * Spend one unit of the address's budget the first time it presents this key in
     * the window. Only a digest of the key is kept, never the key itself.
     */
    private static function count(Request $request, string $budget, int $limit): void
    {
        $seen = $budget.':'.hash('sha256', (string) $request->bearerToken());

        if (! Cache::add($seen, true, self::WINDOW_SECONDS)) {
            return;
        }

        if (RateLimiter::hit($budget, self::WINDOW_SECONDS) === $limit) {
            Log::warning('sdk.unknown_key_limit_reached', [
                'ip' => $request->ip(),
                'distinct_keys' => $limit,
                'window_seconds' => self::WINDOW_SECONDS,
            ]);
        }
    }
}
