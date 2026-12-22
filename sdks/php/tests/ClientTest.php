<?php

declare(strict_types=1);

use Flagline\Client;
use Flagline\ErrorReason;
use Flagline\Http\Response;
use Flagline\Http\TransportException;
use Flagline\Signature;

beforeEach(function () {
    $this->now = 1000.0;
    $this->errors = [];
    $this->transport = new FakeTransport;
    $this->client = fn (array $options = []) => new Client($options + [
        'base_url' => 'https://flags.example.test/',
        'sdk_key' => 'fl_sdk_test',
        'signing_secret' => SECRET,
        'transport' => $this->transport,
        'clock' => fn () => $this->now,
        'on_error' => function (string $reason, string $detail) {
            $this->errors[] = $reason;
        },
    ]);
});

it('returns defaults with not_ready before the first document', function () {
    $client = ($this->client)();

    expect($client->boolVariation('f', ['key' => 'u'], true))->toBeTrue()
        ->and($client->variationDetail('f', ['key' => 'u'], 'x'))->toBe(['value' => 'x', 'reason' => 'not_ready', 'rule_index' => null])
        ->and($client->isReady())->toBeFalse()
        ->and($this->transport->requests)->toBe([]);
});

it('fetches with the bearer key and evaluates locally', function () {
    $this->transport->queue = [signedResponse(document(3, ['f' => booleanFlag()]))];
    $client = ($this->client)();
    $client->start();

    expect($this->transport->requests)->toHaveCount(1)
        ->and($this->transport->requests[0]['url'])->toBe('https://flags.example.test/api/v1/ruleset')
        ->and($this->transport->requests[0]['headers']['Authorization'])->toBe('Bearer fl_sdk_test')
        ->and($this->transport->requests[0]['headers'])->not->toHaveKey('If-None-Match')
        ->and($this->transport->requests[0]['timeout'])->toBe(3.0)
        ->and($client->boolVariation('f', ['key' => 'u'], false))->toBeTrue()
        ->and($client->variation('f', ['key' => 'u'], 'x'))->toBe('true')
        ->and($client->version())->toBe(3)
        ->and($this->errors)->toBe([]);
});

it('revalidates with If-None-Match and keeps the document on a 304', function () {
    $this->transport->queue = [signedResponse(document(1, ['f' => booleanFlag()]), '"1-aaaa"'), new Response(304, ['ETag' => '"1-aaaa"'], '')];
    $client = ($this->client)();
    $client->start();
    $client->refresh();

    expect($this->transport->requests[1]['headers']['If-None-Match'])->toBe('"1-aaaa"')
        ->and($client->boolVariation('f', ['key' => 'u'], false))->toBeTrue()
        ->and($this->errors)->toBe([]);
});

it('picks up a new version, such as a kill, on the next fetch', function () {
    $killed = ['killed' => true] + booleanFlag();
    $this->transport->queue = [signedResponse(document(1, ['f' => booleanFlag()])), signedResponse(document(2, ['f' => $killed]), '"2-bbbb"')];
    $client = ($this->client)();
    $client->start();
    $client->refresh();

    expect($client->variationDetail('f', ['key' => 'u'], true))->toBe(['value' => false, 'reason' => 'killed', 'rule_index' => null])
        ->and($client->version())->toBe(2);
});

it('keeps the last good document when a fetch fails', function (Response|TransportException $failure, string $reason) {
    $this->transport->queue = [signedResponse(document(1, ['f' => booleanFlag()])), $failure];
    $client = ($this->client)();
    $client->start();
    $client->refresh();

    expect($this->errors)->toBe([$reason])
        ->and($client->boolVariation('f', ['key' => 'u'], false))->toBeTrue()
        ->and($client->version())->toBe(1);
})->with(fn () => [
    'network error' => [new TransportException('timed out'), ErrorReason::NETWORK],
    'server error' => [new Response(500, [], '{"error":{}}'), ErrorReason::HTTP_STATUS],
    'unauthorized' => [new Response(401, [], '{"error":{}}'), ErrorReason::HTTP_STATUS],
    'tampered body' => [new Response(200, ['X-Flagline-Signature' => 'sha256=00'], json_encode(document(2))), ErrorReason::SIGNATURE_MISMATCH],
    'missing signature' => [new Response(200, [], json_encode(document(2))), ErrorReason::SIGNATURE_MISMATCH],
    'signed with another secret' => [signedResponse(document(2), '"2"', 'fl_sig_other'), ErrorReason::SIGNATURE_MISMATCH],
    'unknown schema version' => [signedResponse(['schema_version' => 2] + document(2)), ErrorReason::SCHEMA_VERSION],
    'signed garbage' => [new Response(200, ['X-Flagline-Signature' => Signature::sign('not json', SECRET)], 'not json'), ErrorReason::SCHEMA_VERSION],
    'no flags object' => [signedResponse(['schema_version' => 1, 'version' => 2]), ErrorReason::SCHEMA_VERSION],
]);

it('treats a 304 without a cached document as an error, not a document', function () {
    $this->transport->queue = [new Response(304, [], '')];
    $client = ($this->client)();
    $client->start();

    expect($this->errors)->toBe([ErrorReason::HTTP_STATUS])->and($client->isReady())->toBeFalse();
});

it('never lets a throwing error callback escape', function () {
    $this->transport->queue = [new TransportException('down')];
    $client = ($this->client)(['on_error' => fn () => throw new RuntimeException('callback bug')]);
    $client->start();

    expect($client->variation('f', [], 'safe'))->toBe('safe');
});

it('polls only once the jittered interval has elapsed', function () {
    $this->transport->queue = [signedResponse(document()), new Response(304, [], ''), new Response(304, [], '')];
    $client = ($this->client)(['poll_seconds' => 30]);

    expect($client->poll())->toBeFalse(); // not started

    $client->start();
    $this->now += 26.9; // below 30 - 10%
    expect($client->poll())->toBeFalse();

    $this->now += 6.2; // past 30 + 10%
    expect($client->poll())->toBeTrue()->and($this->transport->requests)->toHaveCount(2);

    $client->stop();
    $this->now += 100;
    expect($client->poll())->toBeFalse()->and($this->transport->requests)->toHaveCount(2);
});

it('schedules the next poll after a failed fetch too', function () {
    $this->transport->queue = [new TransportException('down'), signedResponse(document())];
    $client = ($this->client)();
    $client->start();

    expect($client->poll())->toBeFalse();
    $this->now += 34;
    expect($client->poll())->toBeTrue()->and($client->isReady())->toBeTrue();
});

it('rejects invalid configuration up front', function (array $options, string $message) {
    expect(fn () => ($this->client)($options))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'missing key' => [['sdk_key' => ''], 'sdk_key'],
    'missing secret' => [['signing_secret' => null], 'signing_secret'],
    'relative url' => [['base_url' => 'flags.example.test'], 'base_url'],
    'poll too fast' => [['poll_seconds' => 4], 'poll_seconds'],
    'zero timeout' => [['timeout_seconds' => 0], 'timeout_seconds'],
]);

describe('cache_path', function () {
    beforeEach(function () {
        $this->dir = sys_get_temp_dir().'/flagline-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->path = $this->dir.'/ruleset.json';
    });

    afterEach(function () {
        array_map('unlink', array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
        @rmdir($this->dir);
    });

    it('reuses a fresh cached document without a request', function () {
        $this->transport->queue = [signedResponse(document(4, ['f' => booleanFlag()]), '"4-cccc"')];
        ($this->client)(['cache_path' => $this->path])->start();

        $this->now += 10;
        $second = ($this->client)(['cache_path' => $this->path]);
        $second->start();

        expect($this->transport->requests)->toHaveCount(1)
            ->and($second->version())->toBe(4)
            ->and($second->boolVariation('f', ['key' => 'u'], false))->toBeTrue();
    });

    it('revalidates a stale cached document with If-None-Match', function () {
        $this->transport->queue = [signedResponse(document(4), '"4-cccc"'), new Response(304, [], ''), new Response(304, [], '')];
        ($this->client)(['cache_path' => $this->path])->start();

        $this->now += 31;
        $second = ($this->client)(['cache_path' => $this->path]);
        $second->start();

        expect($this->transport->requests)->toHaveCount(2)
            ->and($this->transport->requests[1]['headers']['If-None-Match'])->toBe('"4-cccc"')
            ->and($second->version())->toBe(4);

        // The 304 refreshed the cache's age, so the next process skips the request.
        $this->now += 10;
        ($this->client)(['cache_path' => $this->path])->start();
        expect($this->transport->requests)->toHaveCount(2);
    });

    it('backs off for one interval after a failed revalidation instead of retrying per request', function () {
        $this->transport->queue = [signedResponse(document(4, ['f' => booleanFlag()]), '"4-cccc"'), new TransportException('down')];
        ($this->client)(['cache_path' => $this->path])->start();

        $this->now += 31;
        ($this->client)(['cache_path' => $this->path])->start();

        $this->now += 1;
        $third = ($this->client)(['cache_path' => $this->path]);
        $third->start();

        expect($this->transport->requests)->toHaveCount(2)
            ->and($this->errors)->toBe([ErrorReason::NETWORK])
            ->and($third->version())->toBe(4)
            ->and($third->boolVariation('f', ['key' => 'u'], false))->toBeTrue();

        // One interval later the next process tries the server again.
        $this->transport->queue = [new Response(304, [], '')];
        $this->now += 34;
        ($this->client)(['cache_path' => $this->path])->start();
        expect($this->transport->requests)->toHaveCount(3);
    });

    it('re-verifies the cache file and ignores a tampered one', function () {
        $this->transport->queue = [signedResponse(document(4, ['f' => booleanFlag()])), signedResponse(document(5, ['f' => booleanFlag()]))];
        ($this->client)(['cache_path' => $this->path])->start();

        $entry = json_decode(file_get_contents($this->path), true);
        $entry['body'] = str_replace('"enabled":true', '"enabled":false', $entry['body']);
        file_put_contents($this->path, json_encode($entry));

        $second = ($this->client)(['cache_path' => $this->path]);
        $second->start();

        expect($this->errors)->toBe([ErrorReason::SIGNATURE_MISMATCH])
            ->and($second->version())->toBe(5)
            ->and($this->transport->requests)->toHaveCount(2);
    });

    it('ignores an unreadable cache file and an unwritable directory', function () {
        file_put_contents($this->path, 'not json');
        $this->transport->queue = [signedResponse(document(1))];
        $client = ($this->client)(['cache_path' => $this->dir.'/missing-dir/ruleset.json']);
        $client->start();

        $reader = ($this->client)(['cache_path' => $this->path]);
        $this->transport->queue = [signedResponse(document(2))];
        $reader->start();

        expect($client->version())->toBe(1)->and($reader->version())->toBe(2)->and($this->errors)->toBe([]);
    });
});
