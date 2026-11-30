<?php

declare(strict_types=1);

namespace Flagline;

/**
 * X-Flagline-Signature: "sha256=" + lowercase hex HMAC-SHA256(signing_secret, body), computed
 * by the server over the exact body bytes. Verified before the body is parsed.
 */
final class Signature
{
    private const PREFIX = 'sha256=';

    public static function sign(string $body, string $secret): string
    {
        return self::PREFIX.hash_hmac('sha256', $body, $secret);
    }

    /** Constant-time; a missing header verifies as false. */
    public static function verify(string $body, ?string $header, string $secret): bool
    {
        return $header !== null && hash_equals(self::sign($body, $secret), $header);
    }
}
