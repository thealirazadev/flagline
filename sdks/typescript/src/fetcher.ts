import { verify } from "./signature.js";
import type { ErrorReason, RulesetDocument } from "./types.js";

export const RULESET_PATH = "/api/v1/ruleset";
export const SUPPORTED_SCHEMA_VERSIONS: readonly number[] = [1];
export const USER_AGENT = "flagline-node/0.1.0";

export type FetchFunction = typeof globalThis.fetch;

export interface FetcherOptions {
  baseUrl: string;
  sdkKey: string;
  signingSecret: string;
  timeoutSeconds: number;
  fetch: FetchFunction;
  onError: (reason: ErrorReason, detail: string) => void;
}

const decoder = new TextDecoder("utf-8", { fatal: true });

/**
 * Conditional GET of the ruleset, verification, and the last good document. Nothing that
 * fails here replaces the last good document: a network error, a non-200, a bad signature
 * or an unknown schema_version is reported through onError and ignored.
 */
export class Fetcher {
  private current: RulesetDocument | null = null;
  private etag: string | null = null;
  private readonly url: string;

  constructor(private readonly options: FetcherOptions) {
    this.url = options.baseUrl.replace(/\/+$/, "") + RULESET_PATH;
  }

  get document(): RulesetDocument | null {
    return this.current;
  }

  /** True when the server answered and the document in memory is its current one. */
  async fetch(): Promise<boolean> {
    const headers: Record<string, string> = {
      Authorization: `Bearer ${this.options.sdkKey}`,
      Accept: "application/json",
      "User-Agent": USER_AGENT,
    };
    if (this.current !== null && this.etag !== null) {
      headers["If-None-Match"] = this.etag;
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), this.options.timeoutSeconds * 1000);

    let status: number;
    let body: Uint8Array;
    let signature: string | null;
    let etag: string | null;
    try {
      // redirect: "manual" keeps the SDK key from following a redirect to another host.
      const response = await this.options.fetch(this.url, { headers, signal: controller.signal, redirect: "manual" });
      status = response.status;
      signature = response.headers.get("x-flagline-signature");
      etag = response.headers.get("etag");
      // The body is read inside the deadline too: a server that stalls mid-body is a timeout.
      body = new Uint8Array(await response.arrayBuffer());
    } catch (error) {
      this.report("network", controller.signal.aborted ? `timed out after ${this.options.timeoutSeconds}s` : describe(error));
      return false;
    } finally {
      clearTimeout(timer);
    }

    if (status === 304 && this.current !== null) {
      return true;
    }

    if (status !== 200) {
      this.report("http_status", `HTTP ${status}`);
      return false;
    }

    return this.accept(body, signature, etag);
  }

  /** Verify the exact bytes, then decode and keep the document. */
  accept(body: Uint8Array, signature: string | null, etag: string | null): boolean {
    if (!verify(body, signature, this.options.signingSecret)) {
      this.report("signature_mismatch", "the body does not match X-Flagline-Signature; check the signing secret");
      return false;
    }

    let document: unknown;
    try {
      document = JSON.parse(decoder.decode(body));
    } catch {
      document = null;
    }

    const record = isRecord(document) ? document : null;
    const schema = record?.["schema_version"];
    if (record === null || !SUPPORTED_SCHEMA_VERSIONS.includes(schema as number) || !isRecord(record["flags"])) {
      this.report(
        "schema_version",
        `unsupported ruleset document (schema_version ${schema === undefined ? "missing" : String(schema)}); ` +
          `this SDK understands ${SUPPORTED_SCHEMA_VERSIONS.join(", ")}`,
      );
      return false;
    }

    this.current = record;
    this.etag = etag;
    return true;
  }

  private report(reason: ErrorReason, detail: string): void {
    try {
      this.options.onError(reason, detail);
    } catch {
      // A broken error callback must never break flag evaluation.
    }
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function describe(error: unknown): string {
  if (error instanceof Error) {
    const cause = error.cause instanceof Error ? `: ${error.cause.message}` : "";
    return `${error.message}${cause}`;
  }

  return String(error);
}
