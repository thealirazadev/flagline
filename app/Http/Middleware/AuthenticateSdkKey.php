<?php

namespace App\Http\Middleware;

use App\Models\Environment;
use App\Support\KeyGenerator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves `Authorization: Bearer <sdk_key>` to its environment, or answers 401. The
 * key an environment had before its last rotation is accepted until its grace window
 * ends (app:rotate-sdk-key).
 */
class AuthenticateSdkKey
{
    public const ATTRIBUTE = 'flagline.environment';

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->bearerToken();
        $match = Environment::forSdkKey($key);

        if ($match === null) {
            Log::warning('sdk.auth_failed', [
                'key_prefix' => $key === '' ? null : substr($key, 0, strlen(KeyGenerator::SDK_KEY_PREFIX) + 2).'...',
                'ip' => $request->ip(),
            ]);

            return self::error(401, 'unauthorized', 'The SDK key is missing or not recognized.');
        }

        [$environment, $previousKey] = $match;

        if ($previousKey) {
            // Lets operators find the deployments that still need the rotated key.
            Log::notice('sdk.previous_key_used', [
                'environment' => $environment->name,
                'expires_at' => $environment->previous_sdk_key_expires_at?->toIso8601String(),
                'ip' => $request->ip(),
            ]);
        }

        $request->attributes->set(self::ATTRIBUTE, $environment);

        return $next($request);
    }

    /** The API error envelope (docs/api-contracts.md). */
    public static function error(int $status, string $code, string $message): Response
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
