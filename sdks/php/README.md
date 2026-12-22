# flagline-php

The PHP SDK for flagline. It fetches an environment's signed ruleset document and evaluates
every flag in memory, so a flag check is a function call with no network round trip, and it
keeps answering from the last good document when the flag server is unreachable.

- PHP 8.2 or newer (64-bit), zero runtime dependencies: `hash('murmur3a')`, `hash_hmac`, and
  PHP's own HTTP stream wrapper (no curl needed).
- Same evaluation as the TypeScript SDK, proven by the shared vectors in `../test-vectors/`.

## Usage

```php
use Flagline\Client;

$client = new Client([
    'base_url' => 'https://flags.internal.example.com',
    'sdk_key' => getenv('FLAGLINE_SDK_KEY'),
    'signing_secret' => getenv('FLAGLINE_SIGNING_SECRET'),
    'poll_seconds' => 30,        // minimum 5; jittered by plus or minus 10 percent
    'timeout_seconds' => 3,
    'on_error' => fn (string $reason, string $detail) => $log->warning("flagline: $reason ($detail)"),
    'cache_path' => '/var/cache/app/flagline-production.json', // optional, see below
]);
$client->start(); // never throws

$context = ['key' => 'user-42', 'attributes' => ['plan' => 'pro', 'app_version' => '2.5.1']];

$client->boolVariation('checkout-redesign', $context, false);
$client->variation('pricing-page-copy', $context, 'control');
$client->variationDetail('checkout-redesign', $context, false);
// ['value' => true, 'reason' => 'rule_match', 'rule_index' => 0]
```

`variation`, `boolVariation` and `variationDetail` never throw and never touch the network.
Until a document arrives they return the default with reason `not_ready`. A bool default
asks for a boolean flag: reading a string flag that way returns the default with reason
`wrong_type`.

Context attribute values are strings. Any other type counts as a missing attribute, so its
clauses are false; cast numbers yourself (`(string) $age`) if you target them.

## Keeping the document fresh

PHP has no background thread, so the client fetches only in `start()`, `poll()` and
`refresh()`.

**Long-running processes** (Octane, queue workers, daemons): call `$client->poll()` from the
loop you already have. It returns immediately until the jittered interval has elapsed, then
makes one conditional request (`If-None-Match`, so usually a 304).

**PHP-FPM and other request-scoped code**: set `cache_path` to a file in a directory the PHP
user can write. `start()` then reuses the cached document while it is younger than
`poll_seconds` (no request at all), and otherwise revalidates it with one conditional request.
A failed revalidation resets that age as well, so while the server is unreachable the pool
retries once per interval rather than on every request, each of which would wait out
`timeout_seconds`.
The file is written atomically and re-verified against the signing secret on every read, so a
tampered or foreign file is rejected (reported as `signature_mismatch`) rather than trusted.
Use one file per environment.

`refresh()` fetches immediately; `stop()` stops `poll()` and keeps the last document in
memory. `isReady()` and `version()` report what is being evaluated.

## Failure handling

Every response's `X-Flagline-Signature` is verified over the exact body bytes, in constant
time, before the body is parsed. A network error or timeout, a status other than 200 or 304,
a signature mismatch, or an unknown `schema_version` keeps the last good document and calls
`on_error` with `network`, `http_status`, `signature_mismatch` or `schema_version`. An
exception thrown by `on_error` itself is swallowed. Redirects are not followed, so the SDK key
is only ever sent to `base_url`.

Worst-case propagation of a change, a kill included, is the poll interval plus 10 percent
jitter plus `timeout_seconds`: 36 seconds at the defaults, provided `poll()` (or `start()` with
`cache_path`) runs at least that often.

To route requests through your own HTTP client or a proxy, pass an implementation of
`Flagline\Http\Transport` as the `transport` option.

## Development

```bash
composer install
vendor/bin/pest     # includes ../test-vectors and a php -S fixture server
```
