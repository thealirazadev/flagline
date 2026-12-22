# Testing - flagline

## Strategy

- **Automated first.** Every feature ships with Pest tests (on PHPUnit) for the Laravel app. They
  run against in-memory SQLite (`phpunit.xml` sets `DB_CONNECTION=sqlite`,
  `DB_DATABASE=:memory:`) with `RefreshDatabase`, so the suite needs no running database.
- **Feature tests over the HTTP surface.** Most tests drive the dashboard and the API through real
  requests, then assert on the stored config, the audit rows and the published ruleset document,
  because the guarantees that matter (atomic publish, versioning, signing) are only visible end to
  end.
- **No network.** The suite makes no outbound calls.
- **Manual checks** cover what automation does not observe well: keyboard passes through the
  dashboard and timing a kill against a live polling client.

## What gets covered

Unit: `KeyGenerator` (SDK key and signing secret format, length, no repeats).

Feature:
- Auth: login, wrong password with a safe error, validation, throttling per email and IP, logout,
  guests redirected to the login page, no registration route.
- Flag CRUD and validation: boolean flags get exactly `true`/`false`, string flags keep variant
  order and need at least two distinct variants, key pattern and length, duplicate keys, name
  length, key and type never updated, archive hides the flag and makes it read-only, index search
  and filters, the no-JS variant round trip.
- Per-environment state: new flags default to off with `false` off and `true` fallthrough, changes
  in one environment leave the others alone, variants from another flag are rejected, archived
  flags refuse state changes.
- Rule builder: add, reorder and delete rules with priorities resequenced and one version bump per
  step, a stale double delete, rollout weights that must sum to 10000, rollout serves by variant
  index, semver clause validation, forged operators and oversized values, clause rows added and
  removed without saving, and the weight-lowering warning.
- Kill switch: kill and restore publish synchronously and are audited; killing an already killed
  flag publishes nothing.
- Audit trail: one row per mutation with before and after snapshots, no row for a rejected
  mutation, filters, empty states, pagination.
- Ruleset API: 200 with ETag and a signature over the exact bytes, 304 on a matching, weak, listed
  or wildcard ETag, a stable version-0 document for a fresh environment, a dashboard change
  visible on the next fetch, the error envelope for bad keys, methods and paths, and rate
  limiting per key and client address, including a repeated unknown key.
- Unknown SDK keys: the per-address cap on distinct unrecognized keys (429 with `Retry-After`
  past it), valid keys always served and never counted, a repeated stale key counted once,
  separate budgets per address, the window ending, one log line, turning it off, and client
  addresses read through a trusted proxy.
- Publishing: one retry when another publisher takes the version first, no retry for a conflict
  the mutation raised, and every dashboard mutation (kill, state, flag edit, archive, rule edit,
  move, delete) still landing after a retry.
- Environments: `app:create-environment` validation, credentials printed once, existing
  flags starting off and published in the new environment, and the `CLI` audit rows for creation
  and key rotation (no credentials in them, none for a refused command, `CLI` in the trail).
- Retention: `app:prune-rulesets` keeps the newest versions and still serves the latest, and
  leaves environments under the limit alone.
- Server to SDK contract: flags configured through the dashboard are fetched from
  `/api/v1/ruleset` and handed to the PHP SDK (`sdks/php/src`, autoloaded for tests only), which
  verifies the signature and evaluates them: rollout buckets, rule order after a move, a kill,
  and an archived flag. The TypeScript SDK is held to the same results by the shared vectors.

PHP SDK (`sdks/php`, its own Pest suite):
- Shared vectors: every bucketing vector (hash and bucket via `hash('murmur3a')`) and every
  evaluation vector (value, reason, rule index) in `sdks/test-vectors/`.
- Evaluator edge cases: boolean conversion, `wrong_type`, out-of-range variant indexes, rollout
  weights short of 10000, and malformed documents and contexts that must not throw.
- Semver precedence (the semver 2.0.0 ordering example, huge numbers, rejected forms) and
  signature verification over exact bytes.
- Client with a fake transport: bearer auth, 304 revalidation, kill pickup, every failure kind
  keeping the last good document with the right `on_error` reason, a throwing callback, the
  jittered poll schedule, configuration errors, and the `cache_path` file (fresh reuse, 304
  refresh, tamper detection, unreadable or unwritable paths).
- `StreamTransport` against a real `php -S` fixture server: headers, error statuses, a 304 round
  trip, redirects not followed, the timeout, and a refused connection.

## Exact commands

```bash
# Full suite, one file, formatting
php artisan test
php artisan test tests/Feature/RulesetEndpointTest.php
./vendor/bin/pint --test

# What CI runs for tests (needs the pcov or xdebug extension for coverage)
./vendor/bin/pest --coverage --min=85

# PHP SDK (independent package with its own dev dependencies)
cd sdks/php && composer install && vendor/bin/pest
```

First-time app setup:

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan app:create-user you@example.com
```

## CI

`.github/workflows/ci.yml` runs on every push and pull request to `main`, as a matrix over PHP 8.2,
8.3 and 8.4 with the `pdo_sqlite` and `sqlite3` extensions and pcov for coverage:

1. `composer install --no-interaction --prefer-dist --no-progress`
2. `vendor/bin/pint --test`
3. `vendor/bin/pest --coverage --min=85` (fails below 85 percent coverage of `app/`)

A second job runs the same suite on PHP 8.3 against PostgreSQL 16, the supported alternative
engine and the one the publish retry is for. The job's `DB_*` variables take precedence over
`phpunit.xml`; set `DB_CONNECTION=pgsql` and the other `DB_*` variables in the environment to do
the same locally against a throwaway database.

`.github/workflows/sdk-php.yml` runs the PHP SDK suite on PHP 8.2 to 8.4 when `sdks/php` or
`sdks/test-vectors` change. Root Pint also covers `sdks/php`.

## Before merging

1. `./vendor/bin/pint --test` clean.
2. The suite green, with new tests for the behavior that changed.
