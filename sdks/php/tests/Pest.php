<?php

declare(strict_types=1);

use Flagline\Http\Response;
use Flagline\Http\Transport;
use Flagline\Http\TransportException;
use Flagline\Signature;

/** @return list<array<string, mixed>> */
function vectors(string $file): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../test-vectors/'.$file), true, 512, JSON_THROW_ON_ERROR);
}

const SECRET = 'fl_sig_test_secret';

/** A signed 200 response for a document. */
function signedResponse(array $document, string $etag = '"1-abc"', string $secret = SECRET): Response
{
    $body = json_encode($document, JSON_THROW_ON_ERROR);

    return new Response(200, ['ETag' => $etag, 'X-Flagline-Signature' => Signature::sign($body, $secret)], $body);
}

function document(int $version = 1, array $flags = []): array
{
    return [
        'schema_version' => 1,
        'environment' => 'test',
        'version' => $version,
        'published_at' => '2026-11-30T00:00:00Z',
        'flags' => $flags === [] ? new stdClass : $flags,
    ];
}

function booleanFlag(bool $enabled = true): array
{
    return [
        'type' => 'boolean', 'enabled' => $enabled, 'killed' => false,
        'variants' => ['true', 'false'], 'off_variant' => 1,
        'rules' => [], 'fallthrough' => ['variant' => 0],
    ];
}

/** Replays queued responses (or exceptions) and records every request. */
final class FakeTransport implements Transport
{
    /** @var list<array{url: string, headers: array<string, string>, timeout: float}> */
    public array $requests = [];

    /** @param  list<Response|TransportException>  $queue */
    public function __construct(public array $queue = []) {}

    public function get(string $url, array $headers, float $timeoutSeconds): Response
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeoutSeconds];
        $next = array_shift($this->queue) ?? throw new TransportException('no response queued');

        if ($next instanceof TransportException) {
            throw $next;
        }

        return $next;
    }
}
