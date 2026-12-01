<?php

declare(strict_types=1);

use Flagline\Client;
use Flagline\Http\StreamTransport;
use Flagline\Http\TransportException;

/*
 * StreamTransport and Client against a real HTTP server (`php -S` with a fixture router),
 * so status lines, headers, 304s and timeouts are parsed from real responses.
 */

beforeAll(function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $GLOBALS['fixtureServer'] = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/Fixtures/server.php'],
        [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
    );
    $GLOBALS['fixtureUrl'] = "http://127.0.0.1:{$port}";

    for ($i = 0; $i < 50; $i++) {
        $connection = @fsockopen('127.0.0.1', $port);
        if ($connection !== false) {
            fclose($connection);

            return;
        }
        usleep(100_000);
    }

    throw new RuntimeException('the fixture server did not start');
});

afterAll(function () {
    proc_terminate($GLOBALS['fixtureServer']);
    proc_close($GLOBALS['fixtureServer']);
});

function fixtureClient(string $base, array &$errors): Client
{
    return new Client([
        'base_url' => $base,
        'sdk_key' => 'fl_sdk_test',
        'signing_secret' => SECRET,
        'timeout_seconds' => 1,
        'on_error' => function (string $reason, string $detail) use (&$errors) {
            $errors[] = $reason;
        },
    ]);
}

it('reads status, headers and body from a real response', function () {
    $response = (new StreamTransport)->get($GLOBALS['fixtureUrl'].'/api/v1/ruleset', ['Authorization' => 'Bearer fl_sdk_test'], 2.0);

    expect($response->status)->toBe(200)
        ->and($response->header('etag'))->toBe('"7-fixture"')
        ->and($response->header('X-Flagline-Signature'))->toStartWith('sha256=')
        ->and(json_decode($response->body, true)['version'])->toBe(7);
});

it('returns error statuses as responses rather than exceptions', function () {
    $response = (new StreamTransport)->get($GLOBALS['fixtureUrl'].'/api/v1/ruleset', [], 2.0);

    expect($response->status)->toBe(401)->and($response->body)->toContain('unauthorized');
});

it('fetches, verifies and revalidates end to end', function () {
    $errors = [];
    $client = fixtureClient($GLOBALS['fixtureUrl'], $errors);
    $client->start();
    $client->refresh(); // 304

    expect($errors)->toBe([])
        ->and($client->version())->toBe(7)
        ->and($client->boolVariation('f', ['key' => 'u'], false))->toBeTrue();
});

it('does not follow redirects away from the base URL', function () {
    $errors = [];
    fixtureClient($GLOBALS['fixtureUrl'].'/moved', $errors)->start();

    expect($errors)->toBe(['http_status']);
});

it('gives up on a server slower than the timeout', function () {
    $started = microtime(true);
    $errors = [];
    fixtureClient($GLOBALS['fixtureUrl'].'/slow', $errors)->start();

    expect($errors)->toBe(['network'])->and(microtime(true) - $started)->toBeLessThan(2.5);
});

it('reports a refused connection as a transport failure with its cause', function () {
    expect(fn () => (new StreamTransport)->get('http://127.0.0.1:9/api/v1/ruleset', [], 1.0))
        ->toThrow(TransportException::class, 'Connection refused');
});
