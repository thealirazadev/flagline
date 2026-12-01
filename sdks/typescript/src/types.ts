/** Who a flag is evaluated for. Attribute values are strings; anything else counts as missing. */
export interface Context {
  key?: string;
  attributes?: Record<string, string>;
}

/** Why an evaluation produced its value. Exhaustive, and identical in every SDK. */
export type Reason =
  | "not_ready"
  | "flag_not_found"
  | "killed"
  | "off"
  | "rule_match"
  | "fallthrough"
  | "no_user_key"
  | "wrong_type";

/** The reasons passed to the onError callback. */
export type ErrorReason = "network" | "http_status" | "signature_mismatch" | "schema_version";

export interface EvaluationDetail<T extends string | boolean = string | boolean> {
  value: T;
  reason: Reason;
  /** Set only when reason is rule_match. */
  ruleIndex?: number;
}

/** A decoded schema-v1 ruleset document. Fields are read defensively, never trusted. */
export type RulesetDocument = Record<string, unknown>;
