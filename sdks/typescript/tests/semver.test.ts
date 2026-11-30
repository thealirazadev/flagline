import { describe, expect, it } from "vitest";
import { compare, parse } from "../src/semver.js";

describe("semver", () => {
  it("orders the semver 2.0.0 precedence example", () => {
    const ordered = ["1.0.0-alpha", "1.0.0-alpha.1", "1.0.0-alpha.beta", "1.0.0-beta", "1.0.0-beta.2",
      "1.0.0-beta.11", "1.0.0-rc.1", "1.0.0", "1.0.1", "1.1.0", "2.0.0", "10.0.0"];

    ordered.forEach((lower, i) => {
      for (const higher of ordered.slice(i + 1)) {
        expect(compare(lower, higher), `${lower} < ${higher}`).toBe(-1);
        expect(compare(higher, lower), `${higher} > ${lower}`).toBe(1);
      }
      expect(compare(lower, lower)).toBe(0);
    });
  });

  it("ignores build metadata", () => {
    expect(compare("1.2.3+a", "1.2.3+b")).toBe(0);
  });

  it("compares numbers beyond the safe integer range exactly", () => {
    expect(compare("99999999999999999999.0.0", "99999999999999999998.0.0")).toBe(1);
  });

  it.each(["", "1", "1.2", "v1.2.3", "1.2.3.4", "01.2.3", "1.02.3", "1.2.3-", "1.2.3-01", "1.2.3+", " 1.2.3", "1.2.3\n"])(
    "rejects %j",
    (value) => {
      expect(parse(value)).toBeNull();
      expect(compare(value, "1.0.0")).toBeNull();
    },
  );
});
