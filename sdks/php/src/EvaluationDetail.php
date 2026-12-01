<?php

declare(strict_types=1);

namespace Flagline;

/**
 * The result of one evaluation. $value is the variant string, or the caller's default when
 * the evaluation could not produce a variant.
 */
final class EvaluationDetail
{
    public function __construct(
        public readonly string|bool $value,
        public readonly string $reason,
        public readonly ?int $ruleIndex = null,
        public readonly bool $isDefault = false,
    ) {}

    /** @return array{value: string|bool, reason: string, rule_index: int|null} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'reason' => $this->reason, 'rule_index' => $this->ruleIndex];
    }
}
