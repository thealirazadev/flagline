import { evaluate } from "./evaluator.js";
import { Fetcher, type FetchFunction } from "./fetcher.js";
import type { Context, ErrorReason, EvaluationDetail } from "./types.js";

export interface FlaglineClientOptions {
  /** The flagline server, e.g. https://flags.internal.example.com. */
  baseUrl: string;
  /** The environment's SDK key (bearer credential). */
  sdkKey: string;
  /** The environment's signing secret (verification credential, never sent). */
  signingSecret: string;
  /** Poll interval in seconds; minimum 5, default 30. Each poll is jittered by plus or minus 10 percent. */
  pollSeconds?: number;
  /** Per-request timeout in seconds; default 3. */
  timeoutSeconds?: number;
  /** Called for every failed poll; the last good document keeps serving. */
  onError?: (reason: ErrorReason, detail: string) => void;
  /** Override the HTTP client (a proxy-aware fetch, or a fake in tests). Defaults to global fetch. */
  fetch?: FetchFunction;
}

export const DEFAULT_POLL_SECONDS = 30;
export const MIN_POLL_SECONDS = 5;
export const DEFAULT_TIMEOUT_SECONDS = 3;
export const JITTER = 0.1;

/**
 * The flagline client. Evaluation is local and synchronous and never touches the network;
 * a background timer polls with If-None-Match, and the timer is unref'd so it never keeps
 * the process alive on its own.
 */
export class FlaglineClient {
  private readonly fetcher: Fetcher;
  private readonly pollSeconds: number;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private running = false;
  private inFlight: Promise<boolean> | null = null;

  constructor(options: FlaglineClientOptions) {
    for (const name of ["baseUrl", "sdkKey", "signingSecret"] as const) {
      if (typeof options?.[name] !== "string" || options[name] === "") {
        throw new TypeError(`flagline: the ${name} option is required.`);
      }
    }
    if (!/^https?:\/\//i.test(options.baseUrl)) {
      throw new TypeError("flagline: baseUrl must start with http:// or https://.");
    }

    this.pollSeconds = options.pollSeconds ?? DEFAULT_POLL_SECONDS;
    if (!Number.isFinite(this.pollSeconds) || this.pollSeconds < MIN_POLL_SECONDS) {
      throw new RangeError(`flagline: pollSeconds must be at least ${MIN_POLL_SECONDS}.`);
    }

    const timeoutSeconds = options.timeoutSeconds ?? DEFAULT_TIMEOUT_SECONDS;
    if (!Number.isFinite(timeoutSeconds) || timeoutSeconds <= 0) {
      throw new RangeError("flagline: timeoutSeconds must be greater than 0.");
    }

    const fetchFunction = options.fetch ?? globalThis.fetch;
    if (typeof fetchFunction !== "function") {
      throw new TypeError("flagline: no fetch implementation; use Node 18+ or pass the fetch option.");
    }

    this.fetcher = new Fetcher({
      baseUrl: options.baseUrl,
      sdkKey: options.sdkKey,
      signingSecret: options.signingSecret,
      timeoutSeconds,
      fetch: fetchFunction,
      onError: options.onError ?? (() => {}),
    });
  }

  /**
   * Fetch once, then keep polling. Resolves after the first fetch attempt, whether or not
   * it succeeded; never rejects. Calling it again while running does nothing.
   */
  async start(): Promise<void> {
    if (this.running) {
      return;
    }
    this.running = true;
    await this.poll();
  }

  /** Stop polling. The last good document stays in memory and keeps serving evaluations. */
  stop(): void {
    this.running = false;
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }

  /** Fetch now, outside the schedule. Concurrent calls share one request. */
  refresh(): Promise<boolean> {
    if (this.inFlight === null) {
      this.inFlight = this.fetcher.fetch().finally(() => {
        this.inFlight = null;
      });
    }

    return this.inFlight;
  }

  get ready(): boolean {
    return this.fetcher.document !== null;
  }

  /** The version of the document being evaluated, or null before the first one. */
  get version(): number | null {
    const version = this.fetcher.document?.["version"];
    return Number.isInteger(version) ? (version as number) : null;
  }

  /** The variant value for a flag, or defaultValue when it cannot be evaluated. */
  variation(flagKey: string, context: Context, defaultValue: string): string {
    return evaluate(this.fetcher.document, flagKey, context, defaultValue).value;
  }

  /** A boolean flag as a boolean; defaultValue for a string flag (reason wrong_type). */
  boolVariation(flagKey: string, context: Context, defaultValue: boolean): boolean {
    return evaluate(this.fetcher.document, flagKey, context, defaultValue).value;
  }

  /** Value, reason and rule index. A boolean default evaluates like boolVariation. */
  variationDetail<T extends string | boolean>(flagKey: string, context: Context, defaultValue: T): EvaluationDetail<T> {
    return evaluate(this.fetcher.document, flagKey, context, defaultValue);
  }

  private async poll(): Promise<void> {
    await this.refresh();
    this.schedule();
  }

  private schedule(): void {
    if (!this.running) {
      return;
    }

    // A stop() and start() while a fetch is in flight leaves two polls awaiting it; only
    // the last one may keep a timer, or the client would poll twice as often from then on.
    if (this.timer !== null) {
      clearTimeout(this.timer);
    }

    // Plus or minus 10 percent, so a fleet started together does not poll in lockstep.
    const delay = this.pollSeconds * 1000 * (1 - JITTER + 2 * JITTER * Math.random());
    this.timer = setTimeout(() => void this.poll(), delay);
    this.timer.unref?.();
  }
}
