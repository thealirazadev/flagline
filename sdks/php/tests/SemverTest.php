<?php

declare(strict_types=1);

use Flagline\Semver;

it('orders the semver 2.0.0 precedence example', function () {
    $ordered = ['1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta', '1.0.0-beta.2',
        '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0', '1.0.1', '1.1.0', '2.0.0', '10.0.0'];

    foreach ($ordered as $i => $lower) {
        foreach (array_slice($ordered, $i + 1) as $higher) {
            expect(Semver::compare($lower, $higher))->toBe(-1, "$lower < $higher")
                ->and(Semver::compare($higher, $lower))->toBe(1, "$higher > $lower");
        }
        expect(Semver::compare($lower, $lower))->toBe(0);
    }
});

it('ignores build metadata', function () {
    expect(Semver::compare('1.2.3+a', '1.2.3+b'))->toBe(0);
});

it('compares numbers beyond the integer range without overflow', function () {
    expect(Semver::compare('99999999999999999999.0.0', '99999999999999999998.0.0'))->toBe(1);
});

it('rejects what is not a semantic version', function (string $value) {
    expect(Semver::parse($value))->toBeNull()->and(Semver::compare($value, '1.0.0'))->toBeNull();
})->with(['', '1', '1.2', 'v1.2.3', '1.2.3.4', '01.2.3', '1.02.3', '1.2.3-', '1.2.3-01', '1.2.3+', ' 1.2.3', "1.2.3\n"]);
