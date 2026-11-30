import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { sign } from "../src/signature.js";

export const SECRET = "fl_sig_test_secret";

export function vectors<T>(file: string): T[] {
  return JSON.parse(readFileSync(fileURLToPath(new URL(`../../test-vectors/${file}`, import.meta.url)), "utf8")) as T[];
}

export function document(version = 1, flags: Record<string, unknown> = {}): Record<string, unknown> {
  return { schema_version: 1, environment: "test", version, published_at: "2026-11-30T00:00:00Z", flags };
}

export function booleanFlag(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    type: "boolean",
    enabled: true,
    killed: false,
    variants: ["true", "false"],
    off_variant: 1,
    rules: [],
    fallthrough: { variant: 0 },
    ...overrides,
  };
}

export function signed(doc: unknown, etag = '"1-abc"', secret = SECRET): Response {
  const body = JSON.stringify(doc);
  return new Response(body, { status: 200, headers: { ETag: etag, "X-Flagline-Signature": sign(body, secret) } });
}

export interface Recorded {
  url: string;
  headers: Record<string, string>;
  init: RequestInit | undefined;
}

/** A fetch that replays queued responses (or errors) and records every request. */
export function fakeFetch(queue: Array<Response | Error>) {
  const requests: Recorded[] = [];
  const fetch = async (input: string | URL | Request, init?: RequestInit): Promise<Response> => {
    requests.push({ url: String(input), headers: { ...(init?.headers as Record<string, string>) }, init });
    const next = queue.shift();
    if (next === undefined) {
      throw new TypeError("fetch failed: no response queued");
    }
    if (next instanceof Error) {
      throw next;
    }
    return next;
  };

  return { fetch: fetch as typeof globalThis.fetch, requests, queue };
}
