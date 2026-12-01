import { describe, expect, it } from "vitest";
import { murmur3 } from "../src/bucketer.js";

// Published MurmurHash3_x86_32 reference values.
describe("murmur3", () => {
  it.each([
    ["", 0, 0],
    ["", 1, 0x514e28b7],
    ["", 0xffffffff, 0x81f16f39],
    ["\0\0\0\0", 0, 0x2362f9de],
    ["aaaa", 0x9747b28c, 0x5a97808a],
    ["aaa", 0x9747b28c, 0x283e0130],
    ["aa", 0x9747b28c, 0x5d211726],
    ["a", 0x9747b28c, 0x7fa09ea6],
    ["Hello, world!", 0x9747b28c, 0x24884cba],
    ["The quick brown fox jumps over the lazy dog", 0x9747b28c, 0x2fa826cd],
  ])("hashes %j with seed %i", (input, seed, expected) => {
    expect(murmur3(input, seed)).toBe(expected);
  });

  it("hashes the UTF-8 bytes, not UTF-16 code units", () => {
    expect(murmur3("\u03c0", 0x9747b28c)).toBe(0x445626f5);
    expect(murmur3("\u03c0".repeat(8), 0x9747b28c)).toBe(0xd58063c1);
  });
});
