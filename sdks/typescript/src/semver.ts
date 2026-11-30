/**
 * Semantic version parsing and precedence (semver 2.0.0) for the semver_* clause operators.
 * A value that does not parse makes the clause false; it is never an error.
 */
const PATTERN =
  /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/;

const DIGITS = /^\d+$/;

export interface ParsedSemver {
  /** Digit strings, so arbitrarily large numbers compare without precision loss. */
  major: string;
  minor: string;
  patch: string;
  prerelease: string[];
}

export function parse(value: string): ParsedSemver | null {
  const match = PATTERN.exec(value);
  if (match === null) {
    return null;
  }

  return {
    major: match[1]!,
    minor: match[2]!,
    patch: match[3]!,
    prerelease: match[4] ? match[4].split(".") : [],
  };
}

/** Precedence of a relative to b: -1, 0 or 1; null when either does not parse. */
export function compare(a: string, b: string): -1 | 0 | 1 | null {
  const left = parse(a);
  const right = parse(b);
  if (left === null || right === null) {
    return null;
  }

  return (
    compareNumeric(left.major, right.major) ||
    compareNumeric(left.minor, right.minor) ||
    compareNumeric(left.patch, right.patch) ||
    comparePrerelease(left.prerelease, right.prerelease)
  );
}

function comparePrerelease(left: string[], right: string[]): -1 | 0 | 1 {
  // A version without a prerelease has higher precedence than one with.
  if (left.length === 0 || right.length === 0) {
    return sign(Number(left.length === 0) - Number(right.length === 0));
  }

  const count = Math.min(left.length, right.length);
  for (let i = 0; i < count; i++) {
    const l = left[i]!;
    const r = right[i]!;
    const leftNumeric = DIGITS.test(l);
    const rightNumeric = DIGITS.test(r);

    let order: -1 | 0 | 1;
    if (leftNumeric && rightNumeric) {
      order = compareNumeric(l, r);
    } else if (leftNumeric) {
      order = -1;
    } else if (rightNumeric) {
      order = 1;
    } else {
      // ASCII order, as PHP's strcmp: identifiers are restricted to [0-9A-Za-z-].
      order = l < r ? -1 : l > r ? 1 : 0;
    }
    if (order !== 0) {
      return order;
    }
  }

  return sign(left.length - right.length);
}

/** Compares canonical digit strings (no leading zeros) without number overflow. */
function compareNumeric(left: string, right: string): -1 | 0 | 1 {
  if (left.length !== right.length) {
    return sign(left.length - right.length);
  }

  return left < right ? -1 : left > right ? 1 : 0;
}

function sign(n: number): -1 | 0 | 1 {
  return n < 0 ? -1 : n > 0 ? 1 : 0;
}
