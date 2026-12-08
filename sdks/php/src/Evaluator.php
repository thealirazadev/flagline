<?php

declare(strict_types=1);

namespace Flagline;

/**
 * Pure, local evaluation of one flag against a context (docs/architecture.md, "Evaluation
 * spec"). Never throws and never does IO; a malformed document degrades to the caller's
 * default rather than an exception in the host application.
 */
final class Evaluator
{
    /**
     * @param  array<string, mixed>|null  $document  the decoded ruleset, or null before the first fetch
     * @param  array{key?: mixed, attributes?: mixed}  $context
     * @param  string|bool  $default  a bool default asks for a boolean flag and a bool value
     */
    public static function evaluate(?array $document, string $flagKey, array $context, string|bool $default): EvaluationDetail
    {
        if ($document === null) {
            return self::fallback($default, Reason::NOT_READY);
        }

        $flag = is_array($document['flags'] ?? null) ? ($document['flags'][$flagKey] ?? null) : null;
        if (! is_array($flag)) {
            return self::fallback($default, Reason::FLAG_NOT_FOUND);
        }

        if (is_bool($default) && ($flag['type'] ?? null) !== 'boolean') {
            return self::fallback($default, Reason::WRONG_TYPE);
        }

        if (($flag['killed'] ?? false) === true) {
            return self::offVariant($flag, $default, Reason::KILLED);
        }

        if (($flag['enabled'] ?? false) !== true) {
            return self::offVariant($flag, $default, Reason::OFF);
        }

        $userKey = is_string($context['key'] ?? null) ? $context['key'] : '';
        $attributes = is_array($context['attributes'] ?? null) ? $context['attributes'] : [];

        foreach (self::listOf($flag['rules'] ?? null) as $index => $rule) {
            if (is_array($rule) && self::ruleMatches($rule, $userKey, $attributes)) {
                return self::serve($flagKey, $flag, $rule['serve'] ?? null, $userKey, $default, Reason::RULE_MATCH, $index);
            }
        }

        return self::serve($flagKey, $flag, $flag['fallthrough'] ?? null, $userKey, $default, Reason::FALLTHROUGH);
    }

    /**
     * Every clause must match (a rule with no clauses matches everyone).
     *
     * @param  array<string, mixed>  $rule
     * @param  array<array-key, mixed>  $attributes
     */
    private static function ruleMatches(array $rule, string $userKey, array $attributes): bool
    {
        foreach (self::listOf($rule['clauses'] ?? null) as $clause) {
            if (! is_array($clause) || ! self::clauseMatches($clause, $userKey, $attributes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $clause
     * @param  array<array-key, mixed>  $attributes
     */
    private static function clauseMatches(array $clause, string $userKey, array $attributes): bool
    {
        $attribute = $clause['attribute'] ?? null;
        if (! is_string($attribute)) {
            return false;
        }

        // The special name "key" reads context.key; only string attribute values count, so
        // an int or bool never matches by accident of how one language stringifies it.
        $actual = $attribute === 'key'
            ? ($userKey === '' ? null : $userKey)
            : (is_string($attributes[$attribute] ?? null) ? $attributes[$attribute] : null);
        if ($actual === null) {
            return false;
        }

        $op = $clause['op'] ?? null;
        $values = array_values(array_filter(self::listOf($clause['values'] ?? null), 'is_string'));
        $first = $values[0] ?? null;

        if ($op === 'in') {
            return in_array($actual, $values, true);
        }
        if ($first === null) {
            return false;
        }

        return match ($op) {
            'eq' => $actual === $first,
            'contains' => str_contains($actual, $first),
            'semver_eq' => Semver::compare($actual, $first) === 0,
            'semver_gt' => Semver::compare($actual, $first) === 1,
            'semver_gte' => in_array(Semver::compare($actual, $first), [0, 1], true),
            'semver_lt' => Semver::compare($actual, $first) === -1,
            'semver_lte' => in_array(Semver::compare($actual, $first), [0, -1], true),
            // An operator from a newer server is unknown here: the clause cannot match.
            default => false,
        };
    }

    /**
     * Resolves a serve: a fixed variant index, or a rollout walked in array order where the
     * first entry with bucket < cumulative weight wins.
     *
     * @param  array<string, mixed>  $flag
     */
    private static function serve(
        string $flagKey,
        array $flag,
        mixed $serve,
        string $userKey,
        string|bool $default,
        string $reason,
        ?int $ruleIndex = null
    ): EvaluationDetail {
        if (! is_array($serve)) {
            return self::fallback($default, $reason, $ruleIndex);
        }

        if (is_array($serve['rollout'] ?? null)) {
            if ($userKey === '') {
                return self::offVariant($flag, $default, Reason::NO_USER_KEY);
            }

            $bucket = Bucketer::bucket($flagKey, $userKey);
            $cumulative = 0;
            foreach (self::listOf($serve['rollout']) as $entry) {
                $cumulative += (is_array($entry) ? self::integer($entry['weight'] ?? null) : null) ?? 0;
                if ($bucket < $cumulative) {
                    return self::variant($flag, $entry['variant'] ?? null, $default, $reason, $ruleIndex);
                }
            }

            // Weights that do not reach 10000 are a malformed document; be conservative.
            return self::offVariant($flag, $default, $reason, $ruleIndex);
        }

        return self::variant($flag, $serve['variant'] ?? null, $default, $reason, $ruleIndex);
    }

    /** @param  array<string, mixed>  $flag */
    private static function offVariant(array $flag, string|bool $default, string $reason, ?int $ruleIndex = null): EvaluationDetail
    {
        return self::variant($flag, $flag['off_variant'] ?? null, $default, $reason, $ruleIndex);
    }

    /** @param  array<string, mixed>  $flag */
    private static function variant(array $flag, mixed $index, string|bool $default, string $reason, ?int $ruleIndex): EvaluationDetail
    {
        $variants = self::listOf($flag['variants'] ?? null);
        $index = self::integer($index);
        $value = is_int($index) ? ($variants[$index] ?? null) : null;

        if (! is_string($value)) {
            return self::fallback($default, $reason, $ruleIndex);
        }

        if (is_bool($default)) {
            return match ($value) {
                'true' => new EvaluationDetail(true, $reason, $ruleIndex),
                'false' => new EvaluationDetail(false, $reason, $ruleIndex),
                default => self::fallback($default, $reason, $ruleIndex),
            };
        }

        return new EvaluationDetail($value, $reason, $ruleIndex);
    }

    private static function fallback(string|bool $default, string $reason, ?int $ruleIndex = null): EvaluationDetail
    {
        return new EvaluationDetail($default, $reason, $ruleIndex, true);
    }

    /**
     * A JSON integer. JSON has one number type, so 2.0 is the integer 2, as it is to the
     * TypeScript SDK; a fractional, infinite or non-number value is not an integer. Integral
     * floats past the int range stay floats, which can only miss a variant index.
     */
    private static function integer(mixed $value): int|float|null
    {
        if (is_int($value)) {
            return $value;
        }
        if (! is_float($value) || ! is_finite($value) || floor($value) !== $value) {
            return null;
        }

        return abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }
}
