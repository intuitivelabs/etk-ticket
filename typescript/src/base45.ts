// Base45 (RFC 9285). Output uses only characters of the QR alphanumeric set.
const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';
const INDEX = new Map<string, number>([...ALPHABET].map((c, i) => [c, i]));

export function base45Encode(bytes: Uint8Array): string {
  let out = '';
  for (let i = 0; i < bytes.length; i += 2) {
    if (i + 1 < bytes.length) {
      const n = bytes[i]! * 256 + bytes[i + 1]!;
      out += ALPHABET[n % 45]! + ALPHABET[Math.floor(n / 45) % 45]! + ALPHABET[Math.floor(n / 2025)]!;
    } else {
      const n = bytes[i]!;
      out += ALPHABET[n % 45]! + ALPHABET[Math.floor(n / 45)]!;
    }
  }
  return out;
}

export function base45Decode(text: string): Uint8Array {
  if (text.length % 3 === 1) throw new Error('base45: invalid length');
  const out: number[] = [];
  const val = (i: number): number => {
    const v = INDEX.get(text[i]!);
    if (v === undefined) throw new Error('base45: invalid character');
    return v;
  };
  for (let i = 0; i < text.length; i += 3) {
    if (i + 2 < text.length) {
      const n = val(i) + val(i + 1) * 45 + val(i + 2) * 2025;
      if (n > 0xffff) throw new Error('base45: invalid triplet');
      out.push(n >> 8, n & 0xff);
    } else {
      const n = val(i) + val(i + 1) * 45;
      if (n > 0xff) throw new Error('base45: invalid pair');
      out.push(n);
    }
  }
  return Uint8Array.from(out);
}
