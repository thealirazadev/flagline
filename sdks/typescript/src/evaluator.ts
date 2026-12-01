import { bucket } from "./bucketer.js";
import { compare } from "./semver.js";
import type { Context, EvaluationDetail, Reason, RulesetDocument } from "./types.js";

type Json = Record<string, unknown>;

/**
 * Pure, local evaluation of one flag against a context (docs/architecture.md, "Evaluation
 * spec"). Never throws and never does IO; a malformed document degrades to the caller's
 * default rather than an exception in the host application.
 *
 * A boolean default asks for a boolean flag and a boolean value: a string flag then returns
 * the default with reason wrong_type.
 */
export function evaluate<T extends string | boolean>(
  document: RulesetDocument | null,
  flagKey: string,
  context: Context,
  defaultValue: T,
): EvaluationDetail<T> {
  if (document === null) {
    return fallback(defaultValue, "not_ready");
  }

  const flags = isObject(document["flags"]) ? document["flags"] : null;
  const flag = flags !== null && Object.hasOwn(flags, flagKey) ? flags[flagKey] : undefined;
  if (!isObject(flag)) {
    return fallback(defaultValue, "flag_not_found");
  }

  if (typeof defaultValue === "boolean" && flag["type"] !== "boolean") {
    return fallback(defaultValue, "wrong_type");
  }

  if (flag["killed"] === true) {
    return offVariant(flag, defaultValue, "killed");
  }

  if (flag["enabled"] !== true) {
    return offVariant(flag, defaultValue, "off");
  }

  const userKey = typeof context?.key === "string" ? context.key : "";
  const attributes: Json = isObject(context?.attributes) ? context.attributes : {};

  const rules = listOf(flag["rules"]);
  for (let index = 0; index < rules.length; index++) {
    const rule = rules[index];
    if (isObject(rule) && ruleMatches(rule, userKey, attributes)) {
      return serve(flagKey, flag, rule["serve"], userKey, defaultValue, "rule_match", index);
    }
  }

  return serve(flagKey, flag, flag["fallthrough"], userKey, defaultValue, "fallthrough");
}

/** Every clause must match (a rule with no clauses matches everyone). */
function ruleMatches(rule: Json, userKey: string, attributes: Json): boolean {
  return listOf(rule["clauses"]).every((clause) => isObject(clause) && clauseMatches(clause, userKey, attributes));
}

function clauseMatches(clause: Json, userKey: string, attributes: Json): boolean {
  const attribute = clause["attribute"];
  if (typeof attribute !== "string") {
    return false;
  }

  // The special name "key" reads context.key; only string attribute values count, so a
  // number or boolean never matches by accident of how one language stringifies it.
  let actual: string | null;
  if (attribute === "key") {
    actual = userKey === "" ? null : userKey;
  } else {
    const value = Object.hasOwn(attributes, attribute) ? attributes[attribute] : undefined;
    actual = typeof value === "string" ? value : null;
  }
  if (actual === null) {
    return false;
  }

  const op = clause["op"];
  const values = listOf(clause["values"]).filter((value): value is string => typeof value === "string");
  const first = values[0];

  if (op === "in") {
    return values.includes(actual);
  }
  if (first === undefined) {
    return false;
  }

  switch (op) {
    case "eq":
      return actual === first;
    case "contains":
      return actual.includes(first);
    case "semver_eq":
      return compare(actual, first) === 0;
    case "semver_gt":
      return compare(actual, first) === 1;
    case "semver_gte": {
      const order = compare(actual, first);
      return order === 0 || order === 1;
    }
    case "semver_lt":
      return compare(actual, first) === -1;
    case "semver_lte": {
      const order = compare(actual, first);
      return order === 0 || order === -1;
    }
    default:
      // An operator from a newer server is unknown here: the clause cannot match.
      return false;
  }
}

/**
 * Resolves a serve: a fixed variant index, or a rollout walked in array order where the
 * first entry with bucket < cumulative weight wins.
 */
function serve<T extends string | boolean>(
  flagKey: string,
  flag: Json,
  served: unknown,
  userKey: string,
  defaultValue: T,
  reason: Reason,
  ruleIndex?: number,
): EvaluationDetail<T> {
  if (!isObject(served)) {
    return fallback(defaultValue, reason, ruleIndex);
  }

  if (Array.isArray(served["rollout"])) {
    if (userKey === "") {
      return offVariant(flag, defaultValue, "no_user_key");
    }

    const userBucket = bucket(flagKey, userKey);
    let cumulative = 0;
    for (const entry of served["rollout"]) {
      const weight = isObject(entry) ? entry["weight"] : undefined;
      cumulative += Number.isInteger(weight) ? (weight as number) : 0;
      if (userBucket < cumulative) {
        return variant(flag, isObject(entry) ? entry["variant"] : undefined, defaultValue, reason, ruleIndex);
      }
    }

    // Weights that do not reach 10000 are a malformed document; be conservative.
    return offVariant(flag, defaultValue, reason, ruleIndex);
  }

  return variant(flag, served["variant"], defaultValue, reason, ruleIndex);
}

function offVariant<T extends string | boolean>(
  flag: Json,
  defaultValue: T,
  reason: Reason,
  ruleIndex?: number,
): EvaluationDetail<T> {
  return variant(flag, flag["off_variant"], defaultValue, reason, ruleIndex);
}

function variant<T extends string | boolean>(
  flag: Json,
  index: unknown,
  defaultValue: T,
  reason: Reason,
  ruleIndex?: number,
): EvaluationDetail<T> {
  const variants = listOf(flag["variants"]);
  const value = Number.isInteger(index) ? variants[index as number] : undefined;

  if (typeof value !== "string") {
    return fallback(defaultValue, reason, ruleIndex);
  }

  if (typeof defaultValue === "boolean") {
    if (value !== "true" && value !== "false") {
      return fallback(defaultValue, reason, ruleIndex);
    }

    return detail((value === "true") as T, reason, ruleIndex);
  }

  return detail(value as T, reason, ruleIndex);
}

function fallback<T extends string | boolean>(defaultValue: T, reason: Reason, ruleIndex?: number): EvaluationDetail<T> {
  return detail(defaultValue, reason, ruleIndex);
}

function detail<T extends string | boolean>(value: T, reason: Reason, ruleIndex?: number): EvaluationDetail<T> {
  return reason === "rule_match" && ruleIndex !== undefined ? { value, reason, ruleIndex } : { value, reason };
}

function isObject(value: unknown): value is Json {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function listOf(value: unknown): unknown[] {
  return Array.isArray(value) ? value : [];
}
