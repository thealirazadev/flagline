<?php

declare(strict_types=1);

use Flagline\Bucketer;
use Flagline\Evaluator;

it('hashes and buckets exactly like the shared vectors', function (array $vector) {
    expect(Bucketer::hash($vector['flag_key'].':'.$vector['user_key']))->toBe($vector['hash'])
        ->and(Bucketer::bucket($vector['flag_key'], $vector['user_key']))->toBe($vector['bucket']);
})->with(fn () => array_map(fn ($vector) => [$vector], vectors('bucketing.json')));

it('evaluates exactly like the shared vectors', function (array $vector) {
    $detail = Evaluator::evaluate($vector['document'], $vector['flag_key'], $vector['context'], $vector['default']);

    expect($detail->value)->toBe($vector['expected_value'])
        ->and($detail->reason)->toBe($vector['expected_reason'])
        ->and($detail->ruleIndex)->toBe($vector['expected_rule_index'] ?? null);
})->with(fn () => array_combine(
    array_column(vectors('evaluation.json'), 'name'),
    array_map(fn ($vector) => [$vector], vectors('evaluation.json')),
));
