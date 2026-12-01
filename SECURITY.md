# Security policy

## Supported versions

Only the latest commit on `main` receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
(Security tab, "Report a vulnerability") or email thealirazadev@gmail.com with steps to
reproduce. You should get a reply within 72 hours.

## How flagline protects flag data

- SDK keys are bearer credentials that only read the ruleset of one environment; unknown
  or malformed keys get a 401 envelope and are logged by prefix, never in full.
- A leaked SDK key is replaced with `php artisan app:rotate-sdk-key {environment}`: the old
  key keeps working for a grace window (60 minutes by default) so SDKs can be redeployed, or
  stops at once with `--grace=0`.
- Rulesets are signed with HMAC-SHA256 under a per-environment signing secret that is
  stored encrypted and never transmitted; SDKs verify the exact bytes before parsing.
- `GET /api/v1/ruleset` is throttled per presented key (default 120 requests/minute).
- SDK keys carry about 190 random bits, which is what makes guessing them impractical.
  Distinct unrecognized keys are also capped per client address (default 20/minute, then
  429); requests with a valid key are never refused by that cap. Behind a reverse proxy,
  set `TRUSTED_PROXIES` so the cap and the auth logs see client addresses, not the proxy's.
- Every dashboard change is audited with before/after state and published atomically.
- Rule input is validated server-side: operator enum, value counts and lengths, semver
  values, and rollout weights that must sum to exactly 10000.
