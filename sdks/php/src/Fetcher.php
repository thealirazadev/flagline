<?php

declare(strict_types=1);

namespace Flagline;

use Closure;
use Flagline\Http\Transport;
use Flagline\Http\TransportException;
use JsonException;
use Throwable;

/**
 * Conditional GET of the ruleset, verification, and the last good document. Nothing that
 * fails here replaces the last good document: a network error, a non-200, a bad signature
 * or an unknown schema_version is reported through the error callback and ignored.
 */
final class Fetcher
{
    public const PATH = '/api/v1/ruleset';

    public const SUPPORTED_SCHEMA_VERSIONS = [1];

    public const USER_AGENT = 'flagline-php/0.1.0';

    /** @var array<string, mixed>|null */
    private ?array $document = null;

    private ?string $etag = null;

    private ?string $body = null;

    private ?string $signature = null;

    /** @param  Closure(string, string): void  $onError */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $sdkKey,
        private readonly string $signingSecret,
        private readonly float $timeoutSeconds,
        private readonly Transport $transport,
        private readonly Closure $onError,
    ) {}

    /** True when the server answered and the document in memory is its current one. */
    public function fetch(): bool
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->sdkKey,
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ];
        if ($this->document !== null && $this->etag !== null) {
            $headers['If-None-Match'] = $this->etag;
        }

        try {
            $response = $this->transport->get(rtrim($this->baseUrl, '/').self::PATH, $headers, $this->timeoutSeconds);
        } catch (TransportException $e) {
            $this->report(ErrorReason::NETWORK, $e->getMessage());

            return false;
        }

        if ($response->status === 304 && $this->document !== null) {
            return true;
        }

        if ($response->status !== 200) {
            $this->report(ErrorReason::HTTP_STATUS, 'HTTP '.$response->status);

            return false;
        }

        return $this->accept($response->body, $response->header('X-Flagline-Signature'), $response->header('ETag'));
    }

    /**
     * Verify, decode and keep a document, from the server or from a cache. The signature is
     * checked over the raw bytes before anything is parsed.
     */
    public function accept(string $body, ?string $signature, ?string $etag): bool
    {
        if (! Signature::verify($body, $signature, $this->signingSecret)) {
            $this->report(ErrorReason::SIGNATURE_MISMATCH, 'the body does not match X-Flagline-Signature; check the signing secret');

            return false;
        }

        try {
            $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $document = null;
        }

        $schema = is_array($document) ? ($document['schema_version'] ?? null) : null;
        if (! in_array($schema, self::SUPPORTED_SCHEMA_VERSIONS, true) || ! is_array($document['flags'] ?? null)) {
            $this->report(ErrorReason::SCHEMA_VERSION, sprintf(
                'unsupported ruleset document (schema_version %s); this SDK understands %s',
                is_scalar($schema) ? (string) $schema : 'missing',
                implode(', ', self::SUPPORTED_SCHEMA_VERSIONS),
            ));

            return false;
        }

        [$this->document, $this->body, $this->signature, $this->etag] = [$document, $body, $signature, $etag];

        return true;
    }

    /** @return array<string, mixed>|null */
    public function document(): ?array
    {
        return $this->document;
    }

    /** @return array{etag: string|null, body: string, signature: string}|null */
    public function snapshot(): ?array
    {
        if ($this->body === null || $this->signature === null) {
            return null;
        }

        return ['etag' => $this->etag, 'body' => $this->body, 'signature' => $this->signature];
    }

    private function report(string $reason, string $detail): void
    {
        try {
            ($this->onError)($reason, $detail);
        } catch (Throwable) {
            // A broken error callback must never break flag evaluation.
        }
    }
}
