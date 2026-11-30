<?php

declare(strict_types=1);

use Flagline\Signature;

it('signs with the documented format', function () {
    expect(Signature::sign('{}', 'secret'))->toBe('sha256='.hash_hmac('sha256', '{}', 'secret'));
});

it('verifies only the exact bytes, secret and header', function () {
    $header = Signature::sign('{"a":1}', 'secret');

    expect(Signature::verify('{"a":1}', $header, 'secret'))->toBeTrue()
        ->and(Signature::verify('{"a": 1}', $header, 'secret'))->toBeFalse()
        ->and(Signature::verify('{"a":1}', $header, 'other'))->toBeFalse()
        ->and(Signature::verify('{"a":1}', strtoupper($header), 'secret'))->toBeFalse()
        ->and(Signature::verify('{"a":1}', null, 'secret'))->toBeFalse();
});
