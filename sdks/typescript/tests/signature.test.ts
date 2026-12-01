import { createHmac } from "node:crypto";
import { describe, expect, it } from "vitest";
import { sign, verify } from "../src/signature.js";

describe("signature", () => {
  it("signs with the documented format", () => {
    expect(sign("{}", "secret")).toBe("sha256=" + createHmac("sha256", "secret").update("{}").digest("hex"));
  });

  it("verifies only the exact bytes, secret and header", () => {
    const header = sign('{"a":1}', "secret");

    expect(verify('{"a":1}', header, "secret")).toBe(true);
    expect(verify(new TextEncoder().encode('{"a":1}'), header, "secret")).toBe(true);
    expect(verify('{"a": 1}', header, "secret")).toBe(false);
    expect(verify('{"a":1}', header, "other")).toBe(false);
    expect(verify('{"a":1}', header.toUpperCase(), "secret")).toBe(false);
    expect(verify('{"a":1}', header.slice(0, -1), "secret")).toBe(false);
    expect(verify('{"a":1}', null, "secret")).toBe(false);
  });
});
