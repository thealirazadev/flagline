# flagline-node

The TypeScript SDK for flagline. It polls an environment's signed ruleset document and
evaluates every flag in memory, so a flag check is a synchronous function call with no
network round trip, and it keeps answering from the last good document when the flag server
is unreachable.

- Node 18 or newer, ESM, zero runtime dependencies (`node:crypto` and global `fetch`).
- Same evaluation as the PHP SDK, proven by the shared vectors in `../test-vectors/`.

## Usage

```typescript
import { FlaglineClient } from "flagline-node";

const client = new FlaglineClient({
  baseUrl: "https://flags.internal.example.com",
  sdkKey: process.env.FLAGLINE_SDK_KEY!,
  signingSecret: process.env.FLAGLINE_SIGNING_SECRET!,
  pollSeconds: 30, // minimum 5; each poll is jittered by plus or minus 10 percent
  timeoutSeconds: 3,
  onError: (reason, detail) => logger.warn({ reason, detail }, "flagline"),
});
await client.start(); // resolves after the first fetch attempt; never rejects

const context = { key: "user-42", attributes: { plan: "pro", app_version: "2.5.1" } };

client.boolVariation("checkout-redesign", context, false);
client.variation("pricing-page-copy", context, "control");
client.variationDetail("checkout-redesign", context, false);
// { value: true, reason: "rule_match", ruleIndex: 0 }

client.stop();
```

`variation`, `boolVariation` and `variationDetail` never throw and never touch the network.
Until the first document arrives they return the default with reason `not_ready`.

Context attribute values are strings. Any other type counts as a missing attribute, so its
clauses are false; convert numbers yourself (`String(age)`) if you target them.

## Fetching and failure handling

- Polls `GET {baseUrl}/api/v1/ruleset` with `If-None-Match`; the steady state is a 304.
- The body's `X-Flagline-Signature` is verified over the exact bytes, in constant time,
  before parsing. A mismatch, an unknown `schema_version`, a non-200 status, a network error
  or a timeout (which covers reading the body) keeps the last good document and calls
  `onError` with `signature_mismatch`, `schema_version`, `http_status` or `network`.
- Redirects are not followed, so the SDK key is only ever sent to `baseUrl`.
- The poll timer is unref'd and never keeps the process alive on its own; `refresh()` fetches
  immediately, and concurrent refreshes share one request.
- Pass `fetch` to use a proxy-aware or instrumented fetch implementation.

Worst-case propagation of a change, a kill included, is `pollSeconds` plus 10 percent jitter
plus `timeoutSeconds`: 36 seconds at the defaults.

## Development

```bash
npm ci
npm run typecheck
npm test            # Vitest, including ../test-vectors
npm run build       # emits dist/
```
