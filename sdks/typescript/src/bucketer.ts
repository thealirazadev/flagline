/**
 * Deterministic percentage bucketing:
 * murmur3_32(utf8("{flag_key}:{user_key}"), seed 0) mod 10000.
 * A dependency-free MurmurHash3_x86_32, proven against the shared vectors.
 */
export const BUCKETS = 10000;

const encoder = new TextEncoder();

/** The unsigned 32-bit MurmurHash3_x86_32 of the input's UTF-8 bytes. */
export function murmur3(input: string, seed = 0): number {
  const bytes = encoder.encode(input);
  const length = bytes.length;
  const blocks = length - (length % 4);
  let h = seed >>> 0;

  for (let i = 0; i < blocks; i += 4) {
    let k = (bytes[i]! | (bytes[i + 1]! << 8) | (bytes[i + 2]! << 16) | (bytes[i + 3]! << 24)) >>> 0;
    k = Math.imul(k, 0xcc9e2d51);
    k = (k << 15) | (k >>> 17);
    k = Math.imul(k, 0x1b873593);
    h ^= k;
    h = (h << 13) | (h >>> 19);
    h = (Math.imul(h, 5) + 0xe6546b64) | 0;
  }

  // Tail: the 1 to 3 bytes after the last full block, little-endian.
  const tail = length & 3;
  if (tail > 0) {
    let k = 0;
    for (let i = tail - 1; i >= 0; i--) {
      k = (k << 8) | bytes[blocks + i]!;
    }
    k = Math.imul(k, 0xcc9e2d51);
    k = (k << 15) | (k >>> 17);
    k = Math.imul(k, 0x1b873593);
    h ^= k;
  }

  h ^= length;
  h ^= h >>> 16;
  h = Math.imul(h, 0x85ebca6b);
  h ^= h >>> 13;
  h = Math.imul(h, 0xc2b2ae35);
  h ^= h >>> 16;

  return h >>> 0;
}

/** A bucket in [0, 10000). */
export function bucket(flagKey: string, userKey: string): number {
  return murmur3(`${flagKey}:${userKey}`) % BUCKETS;
}
