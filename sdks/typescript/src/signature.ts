import { createHmac, timingSafeEqual } from "node:crypto";

/**
 * X-Flagline-Signature: "sha256=" + lowercase hex HMAC-SHA256(signing_secret, body), computed
 * by the server over the exact body bytes. Verified before the body is parsed.
 */
export function sign(body: Uint8Array | string, secret: string): string {
  return "sha256=" + createHmac("sha256", secret).update(body).digest("hex");
}

/** Constant-time; a missing header verifies as false. */
export function verify(body: Uint8Array | string, header: string | null | undefined, secret: string): boolean {
  if (header === null || header === undefined) {
    return false;
  }

  const expected = Buffer.from(sign(body, secret));
  const actual = Buffer.from(header);

  return expected.length === actual.length && timingSafeEqual(expected, actual);
}
