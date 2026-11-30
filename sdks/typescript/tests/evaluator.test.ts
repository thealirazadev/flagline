import { describe, expect, it } from "vitest";
import { evaluate } from "../src/evaluator.js";
import { booleanFlag } from "./helpers.js";

const doc = (flag: unknown) => ({ schema_version: 1, version: 1, flags: { f: flag } });
const stringFlag = {
  type: "string",
  enabled: true,
  killed: false,
  variants: ["a", "b"],
  off_variant: 1,
  rules: [],
  fallthrough: { variant: 0 },
};

describe("evaluate", () => {
  it("converts boolean variants for a boolean default", () => {
    expect(evaluate(doc(booleanFlag()), "f", { key: "u" }, false)).toEqual({ value: true, reason: "fallthrough" });
    expect(evaluate(doc(booleanFlag({ enabled: false })), "f", { key: "u" }, true)).toEqual({ value: false, reason: "off" });
  });

  it("returns the default with wrong_type for a string flag read as a boolean", () => {
    expect(evaluate(doc(stringFlag), "f", { key: "u" }, true)).toEqual({ value: true, reason: "wrong_type" });
  });

  it("reads a boolean flag as its variant strings with a string default", () => {
    expect(evaluate(doc(booleanFlag()), "f", { key: "u" }, "x").value).toBe("true");
  });

  it("falls back to the default for a variant index outside the list", () => {
    expect(evaluate(doc({ ...stringFlag, fallthrough: { variant: 7 } }), "f", { key: "u" }, "dflt")).toEqual({
      value: "dflt",
      reason: "fallthrough",
    });
  });

  it("serves the off variant when rollout weights fall short of 10000", () => {
    const flag = { ...stringFlag, fallthrough: { rollout: [{ variant: 0, weight: 0 }] } };
    expect(evaluate(doc(flag), "f", { key: "u" }, "x").value).toBe("b");
  });

  it("does not resolve flag keys or attributes through the prototype chain", () => {
    expect(evaluate(doc(stringFlag), "constructor", { key: "u" }, "x").reason).toBe("flag_not_found");
    const flag = { ...stringFlag, rules: [{ clauses: [{ attribute: "toString", op: "in", values: ["x"] }], serve: { variant: 1 } }] };
    expect(evaluate(doc(flag), "f", { key: "u", attributes: {} }, "x").reason).toBe("fallthrough");
  });

  it.each([
    ["flag is a string", "nope", { key: "u" }],
    ["rules not a list", { enabled: true, rules: { x: 1 }, variants: ["a"] }, { key: "u" }],
    ["clause garbage", { enabled: true, rules: [{ clauses: [1, null] }], variants: ["a"] }, { key: "u" }],
    ["context key not a string", { enabled: true, fallthrough: { rollout: [{ variant: 0, weight: 10000 }] }, variants: ["a"] }, { key: 42 }],
    ["attributes not an object", { enabled: true, rules: [{ clauses: [{ attribute: "a", op: "eq", values: ["x"] }] }], variants: ["a"] }, { attributes: "x" }],
    ["context missing", { enabled: true, variants: ["a"], fallthrough: { variant: 0 } }, undefined],
  ])("tolerates a malformed document or context: %s", (_name, flag, context) => {
    expect(() => evaluate(doc(flag), "f", context as never, "dflt")).not.toThrow();
  });
});
