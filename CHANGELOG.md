# Changelog

## Unreleased

### Added
- Targeting rules with clauses (`eq`, `in`, `contains`, `semver_*`), a no-JS rule
  builder with add/remove clause rows and up/down reordering, percentage rollouts for rules
  and the fallthrough (basis points summing to 10000), a reshuffle warning when a save
  lowers a weight, and rules published in the ruleset document.
- Ruleset distribution: `GET /api/v1/ruleset` with SDK key
  auth, the JSON error envelope, ETag/304 revalidation, a per-key rate limit, the kill
  switch with synchronous publish, the `app:prune-rulesets` retention command, and a test
  for the publish-conflict retry.
- CI on PHP 8.2, 8.3, and 8.4 with an 85% coverage gate.

### Changed
- The TypeScript SDK needs Node 20 or newer (Node 18 is end of life). Its tests run on Vitest 4
  across Node 20, 22, and 24.

### Fixed
- When every flag key in an environment was a number in order (`0`, or `0` and `1`), the
  server wrote the document's `flags` as a JSON list instead of an object, because PHP holds
  such keys as integers. The TypeScript SDK refused that document, so it served defaults for
  every flag. `flags` is now always an object; the next publish in an affected environment
  replaces the stored document.
- `app:create-environment` and `app:rotate-sdk-key` wrote no audit row, because
  `audit_logs.user_id` was required and artisan commands have no operator. The column is now
  nullable, rows carry an `actor` (`user` or `cli`), both commands record
  `environment.created` and `environment.sdk_key_rotated` (key prefixes only, never a key or
  secret), and the trail shows `CLI` as their actor. Run `php artisan migrate` after upgrading.
- The ruleset rate limit was keyed by the SDK key alone, so every SDK instance of an
  environment shared one 120 a minute budget and a fleet of more than 60 instances at the
  default poll was answered 429, although the docs said hundreds of instances were fine. The
  limit is now per SDK key and client address (`FLAGLINE_SDK_RATE_LIMIT` still sets the number),
  and the docs state it: instances behind one NAT address or an untrusted proxy share a budget.
- PHP SDK: a variant index or rollout weight written as an integral float (`1.0`, `2000.0`)
  was ignored, so the PHP SDK served the default where the TypeScript SDK served the variant.
  JSON has one number type; both SDKs now read `2.0` as `2`, and the shared vectors cover it.
- TypeScript SDK: calling `stop()` and then `start()` while the first fetch was still in flight
  left two polling timers running, so the client polled twice as often until stopped.
- A publish that lost its version race and retried could silently drop the change it was
  publishing (a kill, a state or flag edit, an archive, a rule edit, move or delete), because
  the retry saved models that still held the rolled back values. Mutations now re-read first.
- `app:create-environment` left existing flags without state rows in the new environment, so
  they could not be edited there and were missing from its document; they now start off and
  are published.
- Rules of an archived flag could still be moved or deleted.
- `If-None-Match` now uses the weak comparison and accepts `*`, so a client behind a
  compressing proxy still gets 304s.
- The SDK route lists the throttle before key authentication, so guesses at unknown keys are
  rate limited by declaration rather than by middleware priority sorting.
- `laravel/framework` 12.64.0 had a critical TokenGuard advisory; upgraded to 12.69.0 with
  patched `league/commonmark`, `league/flysystem`, and Symfony HTTP packages.
