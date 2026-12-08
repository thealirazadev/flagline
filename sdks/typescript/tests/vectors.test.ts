import { describe, expect, it } from "vitest";
import { bucket, murmur3 } from "../src/bucketer.js";
import { evaluate } from "../src/evaluator.js";
import type { Context, RulesetDocument } from "../src/types.js";
import { vectors } from "./helpers.js";

interface BucketingVector {
  flag_key: string;
  user_key: string;
  hash: number;
  bucket: number;
}

interface EvaluationVector {
  name: string;
  document: RulesetDocument | null;
  context: Context;
  flag_key: string;
  default: string | boolean;
  expected_value: string | boolean;
  expected_reason: string;
  expected_rule_index?: number;
}

describe("shared bucketing vectors", () => {
  it.each(vectors<BucketingVector>("bucketing.json"))("$flag_key:$user_key", (vector) => {
    expect(murmur3(`${vector.flag_key}:${vector.user_key}`)).toBe(vector.hash);
    expect(bucket(vector.flag_key, vector.user_key)).toBe(vector.bucket);
  });
});

describe("shared evaluation vectors", () => {
  it.each(vectors<EvaluationVector>("evaluation.json"))("$name", (vector) => {
    const detail = evaluate(vector.document, vector.flag_key, vector.context, vector.default);

    expect(detail.value).toBe(vector.expected_value);
    expect(detail.reason).toBe(vector.expected_reason);
    expect(detail.ruleIndex).toBe(vector.expected_rule_index);
  });
});
