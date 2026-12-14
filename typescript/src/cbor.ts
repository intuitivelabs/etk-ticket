// Minimal deterministic CBOR (RFC 8949) for the subset ETK1 uses:
// integers, byte strings, text strings, arrays, maps, tags. No floats, no indefinite lengths.
export class Tagged {
  tag: number;
  value: CborValue;
  constructor(tag: number, value: CborValue) {
    this.tag = tag;
    this.value = value;
  }
}
export type CborValue = number | string | Uint8Array | CborValue[] | Map<number | string, CborValue> | Tagged;

const utf8 = new TextEncoder();
const utf8Strict = new TextDecoder('utf-8', { fatal: true });

function head(major: number, n: number, out: number[]): void {
  const m = major << 5;
  if (!Number.isSafeInteger(n) || n < 0) throw new Error('cbor: unsupported integer');
  if (n < 24) out.push(m | n);
  else if (n < 0x100) out.push(m | 24, n);
  else if (n < 0x10000) out.push(m | 25, n >> 8, n & 0xff);
  else if (n < 0x100000000) out.push(m | 26, (n >>> 24) & 0xff, (n >>> 16) & 0xff, (n >>> 8) & 0xff, n & 0xff);
  else {
    const hi = Math.floor(n / 0x100000000);
    const lo = n % 0x100000000;
    out.push(m | 27, (hi >>> 24) & 0xff, (hi >>> 16) & 0xff, (hi >>> 8) & 0xff, hi & 0xff,
      (lo >>> 24) & 0xff, (lo >>> 16) & 0xff, (lo >>> 8) & 0xff, lo & 0xff);
  }
}

function compareBytes(a: number[], b: number[]): number {
  if (a.length !== b.length) return a.length - b.length;
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return a[i]! - b[i]!;
  return 0;
}

function enc(v: CborValue, out: number[]): void {
  if (typeof v === 'number') {
    if (!Number.isSafeInteger(v)) throw new Error('cbor: only integers are supported');
    if (v >= 0) head(0, v, out);
    else head(1, -1 - v, out);
  } else if (typeof v === 'string') {
    const b = utf8.encode(v);
    head(3, b.length, out);
    for (const x of b) out.push(x);
  } else if (v instanceof Uint8Array) {
    head(2, v.length, out);
    for (const x of v) out.push(x);
  } else if (Array.isArray(v)) {
    head(4, v.length, out);
    for (const x of v) enc(x, out);
  } else if (v instanceof Map) {
    const entries = [...v.entries()].map(([k, val]) => {
      const kb: number[] = [];
      enc(k, kb);
      return { kb, val };
    });
    entries.sort((a, b) => compareBytes(a.kb, b.kb));
    head(5, entries.length, out);
    for (const e of entries) {
      for (const x of e.kb) out.push(x);
      enc(e.val, out);
    }
  } else if (v instanceof Tagged) {
    head(6, v.tag, out);
    enc(v.value, out);
  } else {
    throw new Error('cbor: unsupported value');
  }
}

export function cborEncode(v: CborValue): Uint8Array {
  const out: number[] = [];
  enc(v, out);
  return Uint8Array.from(out);
}

export function cborDecode(bytes: Uint8Array): CborValue {
  let pos = 0;
  const need = (n: number): void => {
    if (pos + n > bytes.length) throw new Error('cbor: truncated');
  };
  const readArg = (info: number): number => {
    if (info < 24) return info;
    const len = info === 24 ? 1 : info === 25 ? 2 : info === 26 ? 4 : info === 27 ? 8 : 0;
    if (len === 0) throw new Error('cbor: unsupported length encoding');
    need(len);
    let n = 0;
    for (let i = 0; i < len; i++) n = n * 256 + bytes[pos++]!;
    if (!Number.isSafeInteger(n)) throw new Error('cbor: integer too large');
    return n;
  };
  const item = (depth: number): CborValue => {
    if (depth > 8) throw new Error('cbor: nesting too deep');
    need(1);
    const b = bytes[pos++]!;
    const major = b >> 5;
    const n = readArg(b & 0x1f);
    switch (major) {
      case 0: return n;
      case 1: return -1 - n;
      case 2: { need(n); const v = bytes.slice(pos, pos + n); pos += n; return v; }
      case 3: { need(n); const v = utf8Strict.decode(bytes.subarray(pos, pos + n)); pos += n; return v; }
      case 4: {
        if (n > bytes.length) throw new Error('cbor: truncated');
        const arr: CborValue[] = [];
        for (let i = 0; i < n; i++) arr.push(item(depth + 1));
        return arr;
      }
      case 5: {
        if (n > bytes.length) throw new Error('cbor: truncated');
        const map = new Map<number | string, CborValue>();
        for (let i = 0; i < n; i++) {
          const k = item(depth + 1);
          if (typeof k !== 'number' && typeof k !== 'string') throw new Error('cbor: unsupported map key');
          if (map.has(k)) throw new Error('cbor: duplicate map key');
          map.set(k, item(depth + 1));
        }
        return map;
      }
      case 6: return new Tagged(n, item(depth + 1));
      default: throw new Error('cbor: unsupported type');
    }
  };
  const v = item(0);
  if (pos !== bytes.length) throw new Error('cbor: trailing data');
  return v;
}
