<?php

declare(strict_types=1);

namespace Flagline;

/**
 * Semantic version parsing and precedence (semver 2.0.0) for the semver_* clause
 * operators. A value that does not parse makes the clause false; it is never an error.
 */
final class Semver
{
    private const PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
        .'(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?'
        .'(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/D';

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<string>}|null major, minor and
     *                                                                      patch as digit strings (no overflow on huge numbers), then prerelease identifiers
     */
    public static function parse(string $value): ?array
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            return null;
        }

        $prerelease = isset($m[4]) && $m[4] !== '' ? explode('.', $m[4]) : [];

        return [$m[1], $m[2], $m[3], $prerelease];
    }

    /**
     * Precedence of $a relative to $b: -1, 0 or 1; null when either does not parse.
     * Build metadata is ignored.
     */
    public static function compare(string $a, string $b): ?int
    {
        $left = self::parse($a);
        $right = self::parse($b);
        if ($left === null || $right === null) {
            return null;
        }

        for ($i = 0; $i < 3; $i++) {
            $order = self::compareNumeric($left[$i], $right[$i]);
            if ($order !== 0) {
                return $order;
            }
        }

        return self::comparePrerelease($left[3], $right[3]);
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private static function comparePrerelease(array $left, array $right): int
    {
        // A version without a prerelease has higher precedence than one with.
        if ($left === [] || $right === []) {
            return ($left === []) <=> ($right === []);
        }

        $count = min(count($left), count($right));
        for ($i = 0; $i < $count; $i++) {
            $leftNumeric = ctype_digit($left[$i]);
            $rightNumeric = ctype_digit($right[$i]);

            $order = match (true) {
                $leftNumeric && $rightNumeric => self::compareNumeric($left[$i], $right[$i]),
                $leftNumeric => -1,
                $rightNumeric => 1,
                default => strcmp($left[$i], $right[$i]) <=> 0,
            };
            if ($order !== 0) {
                return $order;
            }
        }

        return count($left) <=> count($right);
    }

    /** Compares canonical digit strings (no leading zeros) without integer overflow. */
    private static function compareNumeric(string $left, string $right): int
    {
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right) <=> 0;
    }
}
