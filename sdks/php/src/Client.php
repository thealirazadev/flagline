<?php

declare(strict_types=1);

namespace Flagline;

use Closure;
use Flagline\Http\StreamTransport;
use Flagline\Http\Transport;
use InvalidArgumentException;

/**
 * The flagline client. Evaluation is local and never touches the network; fetching happens
 * only in start(), poll() and refresh().
 *
 * PHP has no background thread, so "polling" means calling poll() from wherever the
 * process already loops: a worker's tick, an Octane request hook, a scheduler. poll() is
 * cheap when nothing is due. For request-scoped PHP-FPM, set cache_path: start() then reuses
 * the cached document while it is younger than poll_seconds and revalidates it with
 * If-None-Match (a 304) after that, instead of downloading the full document per request.
 */
final class Client
{
    public const DEFAULT_POLL_SECONDS = 30;

    public const MIN_POLL_SECONDS = 5;

    public const DEFAULT_TIMEOUT_SECONDS = 3;

    /** Each poll interval is randomized by plus or minus this fraction. */
    public const JITTER = 0.1;

    private readonly Fetcher $fetcher;

    private readonly float $pollSeconds;

    private readonly ?FileCache $cache;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private bool $running = false;

    private ?float $nextPollAt = null;

    /**
     * @param  array{
     *     base_url: string,
     *     sdk_key: string,
     *     signing_secret: string,
     *     poll_seconds?: int|float,
     *     timeout_seconds?: int|float,
     *     on_error?: callable(string, string): void,
     *     cache_path?: string|null,
     *     transport?: Transport,
     *     clock?: callable(): float,
     * }  $options
     *
     * @throws InvalidArgumentException on missing credentials or out-of-range settings
     */
    public function __construct(array $options)
    {
        foreach (['base_url', 'sdk_key', 'signing_secret'] as $required) {
            if (! is_string($options[$required] ?? null) || $options[$required] === '') {
                throw new InvalidArgumentException("flagline: the {$required} option is required.");
            }
        }

        $baseUrl = $options['base_url'];
        if (! preg_match('#^https?://#i', $baseUrl)) {
            throw new InvalidArgumentException('flagline: base_url must start with http:// or https://.');
        }

        $this->pollSeconds = (float) ($options['poll_seconds'] ?? self::DEFAULT_POLL_SECONDS);
        if ($this->pollSeconds < self::MIN_POLL_SECONDS) {
            throw new InvalidArgumentException('flagline: poll_seconds must be at least '.self::MIN_POLL_SECONDS.'.');
        }

        $timeout = (float) ($options['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS);
        if ($timeout <= 0) {
            throw new InvalidArgumentException('flagline: timeout_seconds must be greater than 0.');
        }

        $onError = $options['on_error'] ?? null;
        $this->clock = Closure::fromCallable($options['clock'] ?? static fn (): float => microtime(true));
        $this->cache = isset($options['cache_path']) && $options['cache_path'] !== '' ? new FileCache($options['cache_path']) : null;

        $this->fetcher = new Fetcher(
            $baseUrl,
            $options['sdk_key'],
            $options['signing_secret'],
            $timeout,
            $options['transport'] ?? new StreamTransport,
            $onError === null ? static function (): void {} : Closure::fromCallable($onError),
        );
    }

    /**
     * Load the cached document if there is one, then fetch unless it is still fresh.
     * Never throws; failures go to on_error and evaluations return defaults until a
     * document arrives.
     */
    public function start(): void
    {
        $this->running = true;

        $cached = $this->cache?->read();
        if ($cached !== null && $this->fetcher->accept($cached['body'], $cached['signature'], $cached['etag'])) {
            $age = $this->now() - $cached['fetched_at'];
            if ($age >= 0 && $age < $this->pollSeconds) {
                $this->nextPollAt = $cached['fetched_at'] + $this->interval();

                return;
            }
        }

        $this->fetchNow();
    }

    /**
     * Fetch if the poll interval has elapsed. Returns true when a request was made.
     */
    public function poll(): bool
    {
        if (! $this->running || ($this->nextPollAt !== null && $this->now() < $this->nextPollAt)) {
            return false;
        }

        $this->fetchNow();

        return true;
    }

    /** Fetch now, regardless of the interval. */
    public function refresh(): void
    {
        $this->fetchNow();
    }

    /** Stop polling. The last good document stays in memory and keeps serving evaluations. */
    public function stop(): void
    {
        $this->running = false;
    }

    public function isReady(): bool
    {
        return $this->fetcher->document() !== null;
    }

    /** The version of the document being evaluated, or null before the first one. */
    public function version(): ?int
    {
        $version = $this->fetcher->document()['version'] ?? null;

        return is_int($version) ? $version : null;
    }

    /**
     * The variant value for a flag, or $default when it cannot be evaluated.
     *
     * @param  array{key?: string, attributes?: array<string, string>}  $context
     */
    public function variation(string $flagKey, array $context, string $default): string
    {
        return (string) Evaluator::evaluate($this->fetcher->document(), $flagKey, $context, $default)->value;
    }

    /**
     * A boolean flag as a bool; $default for a string flag (reason wrong_type).
     *
     * @param  array{key?: string, attributes?: array<string, string>}  $context
     */
    public function boolVariation(string $flagKey, array $context, bool $default): bool
    {
        return (bool) Evaluator::evaluate($this->fetcher->document(), $flagKey, $context, $default)->value;
    }

    /**
     * Value, reason and rule index. A bool $default evaluates like boolVariation.
     *
     * @param  array{key?: string, attributes?: array<string, string>}  $context
     * @return array{value: string|bool, reason: string, rule_index: int|null}
     */
    public function variationDetail(string $flagKey, array $context, string|bool $default): array
    {
        return Evaluator::evaluate($this->fetcher->document(), $flagKey, $context, $default)->toArray();
    }

    private function fetchNow(): void
    {
        $succeeded = $this->fetcher->fetch();
        $now = $this->now();
        $this->nextPollAt = $now + $this->interval();

        // A failed revalidation rewrites the age of the document already held, too, so the
        // next requests wait one interval before trying again, as poll() does. Otherwise
        // every request of an FPM pool would retry while the server is down, and each would
        // wait out the full timeout.
        $snapshot = $this->fetcher->snapshot();
        if ($snapshot !== null) {
            $this->cache?->write($snapshot, $now);
        }
    }

    /** The poll interval with plus or minus 10 percent jitter, so fleets do not poll in lockstep. */
    private function interval(): float
    {
        return $this->pollSeconds * (1 - self::JITTER + 2 * self::JITTER * (mt_rand() / mt_getrandmax()));
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
