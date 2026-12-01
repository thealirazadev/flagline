<?php

declare(strict_types=1);

namespace Flagline;

/**
 * Deterministic percentage bucketing: murmur3_32("{flag_key}:{user_key}", seed 0) mod 10000.
 * PHP's built-in murmur3a is canonical MurmurHash3_x86_32, so no hashing code ships here.
 */
final class Bucketer
{
    public const BUCKETS = 10000;

    /** The unsigned 32-bit MurmurHash3_x86_32 of the UTF-8 bytes, seed 0. */
    public static function hash(string $input): int
    {
        return (int) hexdec(hash('murmur3a', $input));
    }

    /** A bucket in [0, 10000). */
    public static function bucket(string $flagKey, string $userKey): int
    {
        return self::hash($flagKey.':'.$userKey) % self::BUCKETS;
    }
}
