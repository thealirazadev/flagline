<?php

declare(strict_types=1);

use Flagline\Http\StreamTransport;

it('parses the status and lowercases header names', function () {
    [$status, $headers] = StreamTransport::parseHeaders([
        'HTTP/1.1 200 OK',
        'ETag: "3-abc"',
        'X-Flagline-Signature: sha256=ff',
        'Content-Type: application/json',
    ]);

    expect($status)->toBe(200)->and($headers)->toBe([
        'etag' => '"3-abc"',
        'x-flagline-signature' => 'sha256=ff',
        'content-type' => 'application/json',
    ]);
});

it('keeps only the final response after an interim one', function () {
    [$status, $headers] = StreamTransport::parseHeaders(['HTTP/1.1 100 Continue', 'X-Old: 1', 'HTTP/1.1 304 Not Modified', 'ETag: "1-a"']);

    expect($status)->toBe(304)->and($headers)->toBe(['etag' => '"1-a"']);
});
