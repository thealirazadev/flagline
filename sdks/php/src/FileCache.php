<?php

declare(strict_types=1);

namespace Flagline;

use JsonException;

/**
 * The last good ruleset on disk, so request-scoped PHP (FPM) does not refetch the full
 * document on every request. Entries are re-verified against the signing secret when read,
 * so the file is a cache, not a trust boundary. Writes are atomic (temp file + rename).
 */
final class FileCache
{
    public function __construct(private readonly string $path) {}

    /** @return array{etag: string|null, body: string, signature: string, fetched_at: float}|null */
    public function read(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }

        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }

        try {
            $entry = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($entry)
            || ! is_string($entry['body'] ?? null)
            || ! is_string($entry['signature'] ?? null)
            || ! (is_string($entry['etag'] ?? null) || ($entry['etag'] ?? null) === null)
            || ! is_numeric($entry['fetched_at'] ?? null)) {
            return null;
        }

        return [
            'etag' => $entry['etag'],
            'body' => $entry['body'],
            'signature' => $entry['signature'],
            'fetched_at' => (float) $entry['fetched_at'],
        ];
    }

    /** @param  array{etag: string|null, body: string, signature: string}  $snapshot */
    public function write(array $snapshot, float $fetchedAt): bool
    {
        $directory = dirname($this->path);
        if (! is_dir($directory) || ! is_writable($directory)) {
            return false;
        }

        $temporary = @tempnam($directory, '.flagline-');
        if ($temporary === false || dirname($temporary) !== realpath($directory)) {
            // tempnam falls back to the system temp dir, where rename may cross devices.
            if ($temporary !== false) {
                @unlink($temporary);
            }

            return false;
        }

        $payload = json_encode($snapshot + ['fetched_at' => $fetchedAt], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false || @file_put_contents($temporary, $payload) === false || ! @rename($temporary, $this->path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }
}
