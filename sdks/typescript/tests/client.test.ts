import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { FlaglineClient, type FlaglineClientOptions } from "../src/client.js";
import { sign } from "../src/signature.js";
import type { ErrorReason } from "../src/types.js";
import { SECRET, booleanFlag, document, fakeFetch, signed } from "./helpers.js";

function setup(queue: Array<Response | Error>, overrides: Partial<FlaglineClientOptions> = {}) {
  const errors: ErrorReason[] = [];
  const fake = fakeFetch(queue);
  const client = new FlaglineClient({
    baseUrl: "https://flags.example.test/",
    sdkKey: "fl_sdk_test",
    signingSecret: SECRET,
    fetch: fake.fetch,
    onError: (reason) => errors.push(reason),
    ...overrides,
  });

  return { client, errors, ...fake };
}

describe("FlaglineClient", () => {
  let clients: FlaglineClient[] = [];
  const track = <T extends { client: FlaglineClient }>(value: T): T => {
    clients.push(value.client);
    return value;
  };

  afterEach(() => {
    clients.forEach((client) => client.stop());
    clients = [];
    vi.useRealTimers();
  });

  it("returns defaults with not_ready before the first document", () => {
    const { client, requests } = track(setup([]));

    expect(client.boolVariation("f", { key: "u" }, true)).toBe(true);
    expect(client.variationDetail("f", { key: "u" }, "x")).toEqual({ value: "x", reason: "not_ready" });
    expect(client.ready).toBe(false);
    expect(requests).toHaveLength(0);
  });

  it("fetches with the bearer key and evaluates locally", async () => {
    const { client, requests, errors } = track(setup([signed(document(3, { f: booleanFlag() }))]));
    await client.start();

    expect(requests).toHaveLength(1);
    expect(requests[0]!.url).toBe("https://flags.example.test/api/v1/ruleset");
    expect(requests[0]!.headers["Authorization"]).toBe("Bearer fl_sdk_test");
    expect(requests[0]!.headers["If-None-Match"]).toBeUndefined();
    expect(requests[0]!.init?.redirect).toBe("manual");
    expect(client.boolVariation("f", { key: "u" }, false)).toBe(true);
    expect(client.variation("f", { key: "u" }, "x")).toBe("true");
    expect(client.variationDetail("f", { key: "u" }, false)).toEqual({ value: true, reason: "fallthrough" });
    expect(client.version).toBe(3);
    expect(errors).toEqual([]);
  });

  it("revalidates with If-None-Match and keeps the document on a 304", async () => {
    const { client, requests, errors } = track(
      setup([signed(document(1, { f: booleanFlag() }), '"1-aaaa"'), new Response(null, { status: 304 })]),
    );
    await client.start();
    await client.refresh();

    expect(requests[1]!.headers["If-None-Match"]).toBe('"1-aaaa"');
    expect(client.boolVariation("f", { key: "u" }, false)).toBe(true);
    expect(errors).toEqual([]);
  });

  it("picks up a new version, such as a kill, on the next fetch", async () => {
    const { client } = track(
      setup([signed(document(1, { f: booleanFlag() })), signed(document(2, { f: booleanFlag({ killed: true }) }), '"2-b"')]),
    );
    await client.start();
    await client.refresh();

    expect(client.variationDetail("f", { key: "u" }, true)).toEqual({ value: false, reason: "killed" });
    expect(client.version).toBe(2);
  });

  const failures: Array<[string, () => Response | Error, ErrorReason]> = [
    ["network error", () => new TypeError("fetch failed"), "network"],
    ["server error", () => new Response("{}", { status: 500 }), "http_status"],
    ["unauthorized", () => new Response("{}", { status: 401 }), "http_status"],
    ["redirect", () => new Response(null, { status: 302, headers: { Location: "https://elsewhere.test/" } }), "http_status"],
    ["tampered body", () => new Response(JSON.stringify(document(2)), { headers: { "X-Flagline-Signature": "sha256=00" } }), "signature_mismatch"],
    ["missing signature", () => new Response(JSON.stringify(document(2))), "signature_mismatch"],
    ["signed with another secret", () => signed(document(2), '"2"', "fl_sig_other"), "signature_mismatch"],
    ["unknown schema version", () => signed({ ...document(2), schema_version: 2 }), "schema_version"],
    ["signed garbage", () => new Response("not json", { headers: { "X-Flagline-Signature": sign("not json", SECRET) } }), "schema_version"],
    ["signed invalid UTF-8", () => {
      const bytes = new Uint8Array([0x7b, 0xff, 0x7d]);
      return new Response(bytes, { headers: { "X-Flagline-Signature": sign(bytes, SECRET) } });
    }, "schema_version"],
    ["no flags object", () => signed({ schema_version: 1, version: 2 }), "schema_version"],
  ];

  it.each(failures)("keeps the last good document after: %s", async (_name, failure, reason) => {
    const { client, errors } = track(setup([signed(document(1, { f: booleanFlag() })), failure()]));
    await client.start();
    await client.refresh();

    expect(errors).toEqual([reason]);
    expect(client.boolVariation("f", { key: "u" }, false)).toBe(true);
    expect(client.version).toBe(1);
  });

  it("verifies the exact bytes, including multibyte text", async () => {
    const body = JSON.stringify(document(1, { "ünïcode-flag": booleanFlag() }));
    const response = new Response(body, { headers: { "X-Flagline-Signature": sign(body, SECRET) } });
    const { client, errors } = track(setup([response]));
    await client.start();

    expect(errors).toEqual([]);
    expect(client.boolVariation("ünïcode-flag", { key: "u" }, false)).toBe(true);
  });

  it("treats a 304 without a cached document as an error", async () => {
    const { client, errors } = track(setup([new Response(null, { status: 304 })]));
    await client.start();

    expect(errors).toEqual(["http_status"]);
    expect(client.ready).toBe(false);
  });

  it("aborts a request that outlives the timeout", async () => {
    vi.useFakeTimers();
    const errors: ErrorReason[] = [];
    const hanging = ((_url: string, init?: RequestInit) =>
      new Promise((_resolve, reject) => {
        init?.signal?.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError")));
      })) as typeof fetch;
    const client = new FlaglineClient({
      baseUrl: "https://flags.example.test",
      sdkKey: "k",
      signingSecret: SECRET,
      timeoutSeconds: 3,
      fetch: hanging,
      onError: (reason) => errors.push(reason),
    });
    clients.push(client);

    const started = client.start();
    await vi.advanceTimersByTimeAsync(3000);
    await started;

    expect(errors).toEqual(["network"]);
  });

  it("never lets a throwing error callback escape", async () => {
    const { client } = track(
      setup([new TypeError("down")], {
        onError: () => {
          throw new Error("callback bug");
        },
      }),
    );

    await expect(client.start()).resolves.toBeUndefined();
    expect(client.variation("f", {}, "safe")).toBe("safe");
  });

  it("shares one request between concurrent refreshes", async () => {
    const { client, requests } = track(setup([signed(document(1))]));

    await Promise.all([client.refresh(), client.refresh(), client.refresh()]);

    expect(requests).toHaveLength(1);
  });

  describe("polling", () => {
    beforeEach(() => {
      vi.useFakeTimers();
    });

    it("polls within the jittered interval and stops on stop()", async () => {
      const { client, requests } = track(
        setup([signed(document(1)), new Response(null, { status: 304 }), new Response(null, { status: 304 })], { pollSeconds: 30 }),
      );
      await client.start();
      expect(requests).toHaveLength(1);

      await vi.advanceTimersByTimeAsync(26_900);
      expect(requests).toHaveLength(1);

      await vi.advanceTimersByTimeAsync(6_200);
      expect(requests).toHaveLength(2);

      client.stop();
      await vi.advanceTimersByTimeAsync(120_000);
      expect(requests).toHaveLength(2);
    });

    it("keeps polling after a failed fetch", async () => {
      const { client } = track(setup([new TypeError("down"), signed(document(1))]));
      await client.start();
      expect(client.ready).toBe(false);

      await vi.advanceTimersByTimeAsync(33_001);
      expect(client.ready).toBe(true);
    });

    it("keeps one polling schedule when restarted while the first fetch is in flight", async () => {
      const { client, requests } = track(
        setup(
          [signed(document(1)), new Response(null, { status: 304 }), new Response(null, { status: 304 })],
          { pollSeconds: 30 },
        ),
      );
      const first = client.start();
      client.stop();
      const second = client.start();
      await Promise.all([first, second]);
      expect(requests).toHaveLength(1);

      await vi.advanceTimersByTimeAsync(33_100);
      expect(requests).toHaveLength(2);

      client.stop();
      await vi.advanceTimersByTimeAsync(120_000);
      expect(requests).toHaveLength(2);
    });

    it("ignores a second start()", async () => {
      const { client, requests } = track(setup([signed(document(1))]));
      await client.start();
      await client.start();

      expect(requests).toHaveLength(1);
    });
  });

  it.each<[string, Partial<FlaglineClientOptions>]>([
    ["sdkKey", { sdkKey: "" }],
    ["signingSecret", { signingSecret: undefined as unknown as string }],
    ["baseUrl", { baseUrl: "flags.example.test" }],
    ["pollSeconds", { pollSeconds: 4 }],
    ["timeoutSeconds", { timeoutSeconds: 0 }],
  ])("rejects invalid %s up front", (name, overrides) => {
    expect(() => setup([], overrides)).toThrow(name);
  });
});
