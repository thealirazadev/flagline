<?php

declare(strict_types=1);

use Flagline\Evaluator;
use Flagline\Reason;

$document = fn (array $flag) => ['schema_version' => 1, 'version' => 1, 'flags' => ['f' => $flag]];
$stringFlag = ['type' => 'string', 'enabled' => true, 'killed' => false, 'variants' => ['a', 'b'],
    'off_variant' => 1, 'rules' => [], 'fallthrough' => ['variant' => 0]];

it('converts boolean variants for a bool default', function () use ($document) {
    $detail = Evaluator::evaluate($document(booleanFlag()), 'f', ['key' => 'u'], false);

    expect($detail->value)->toBeTrue()->and($detail->reason)->toBe(Reason::FALLTHROUGH);
});

it('serves the off variant as false for a disabled boolean flag', function () use ($document) {
    expect(Evaluator::evaluate($document(booleanFlag(false)), 'f', ['key' => 'u'], true)->value)->toBeFalse();
});

it('returns the default with wrong_type when a string flag is read as a bool', function () use ($document, $stringFlag) {
    $detail = Evaluator::evaluate($document($stringFlag), 'f', ['key' => 'u'], true);

    expect($detail->value)->toBeTrue()->and($detail->reason)->toBe(Reason::WRONG_TYPE)->and($detail->isDefault)->toBeTrue();
});

it('reads a boolean flag as its variant strings with a string default', function () use ($document) {
    expect(Evaluator::evaluate($document(booleanFlag()), 'f', ['key' => 'u'], 'x')->value)->toBe('true');
});

it('falls back to the default for a variant index outside the list', function () use ($document, $stringFlag) {
    $detail = Evaluator::evaluate($document(['fallthrough' => ['variant' => 7]] + $stringFlag), 'f', ['key' => 'u'], 'dflt');

    expect($detail->value)->toBe('dflt')->and($detail->reason)->toBe(Reason::FALLTHROUGH)->and($detail->isDefault)->toBeTrue();
});

it('serves the off variant when rollout weights fall short of 10000', function () use ($document, $stringFlag) {
    $flag = ['fallthrough' => ['rollout' => [['variant' => 0, 'weight' => 0]]]] + $stringFlag;

    expect(Evaluator::evaluate($document($flag), 'f', ['key' => 'u'], 'x')->value)->toBe('b');
});

it('tolerates malformed documents and contexts without throwing', function (mixed $flag, array $context) {
    $detail = Evaluator::evaluate(['flags' => ['f' => $flag]], 'f', $context, 'dflt');

    expect($detail->value)->toBeString();
})->with([
    'flag is a string' => ['nope', ['key' => 'u']],
    'rules not a list' => [['enabled' => true, 'rules' => ['x' => 1], 'variants' => ['a']], ['key' => 'u']],
    'clause garbage' => [['enabled' => true, 'rules' => [['clauses' => [1, null]]], 'variants' => ['a']], ['key' => 'u']],
    'clause missing op' => [['enabled' => true, 'rules' => [['clauses' => [['attribute' => 'a', 'values' => ['x']]], 'serve' => ['variant' => 0]]], 'variants' => ['a']], ['attributes' => ['a' => 'x']]],
    'context key not a string' => [['enabled' => true, 'fallthrough' => ['rollout' => [['variant' => 0, 'weight' => 10000]]], 'variants' => ['a']], ['key' => 42]],
    'attributes not an array' => [['enabled' => true, 'rules' => [['clauses' => [['attribute' => 'a', 'op' => 'eq', 'values' => ['x']]]]], 'variants' => ['a']], ['attributes' => 'x']],
]);
