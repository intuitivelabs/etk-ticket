import { concat, fromBase64Url, fromHex, toBase64Url, toHex } from './bytes.ts';

const ED25519 = { name: 'Ed25519' } as const;
const PKCS8_PREFIX = fromHex('302e020100300506032b657004220420');

/** Something that can produce an Ed25519 signature: a local key, or a remote key service. */
export interface Signer {
  /** 4-byte key ID placed in every token. */
  kid: Uint8Array;
  sign(data: Uint8Array): Promise<Uint8Array>;
}

export interface KeyPair {
  /** 32-byte private seed, base64url. Keep secret. */
  privateKey: string;
  /** 32-byte public key, base64url. Register this with the verification service. */
  publicKey: string;
  /** Key ID (8 hex characters), derived from the public key. */
  kid: string;
}

/** Key ID = first 4 bytes of SHA-256 over the raw public key. */
export async function kidOf(publicKey: Uint8Array): Promise<Uint8Array> {
  if (publicKey.length !== 32) throw new Error('Ed25519 public key must be 32 bytes');
  return new Uint8Array(await crypto.subtle.digest('SHA-256', publicKey as BufferSource)).slice(0, 4);
}

async function importSeed(seed: Uint8Array, extractable: boolean): Promise<CryptoKey> {
  if (seed.length !== 32) throw new Error('Ed25519 private seed must be 32 bytes');
  return crypto.subtle.importKey('pkcs8', concat(PKCS8_PREFIX, seed) as BufferSource, ED25519, extractable, ['sign']);
}

export async function publicKeyFromSeed(seed: Uint8Array): Promise<Uint8Array> {
  const jwk = await crypto.subtle.exportKey('jwk', await importSeed(seed, true));
  return fromBase64Url(jwk.x!);
}

export async function generateKeyPair(): Promise<KeyPair> {
  const seed = crypto.getRandomValues(new Uint8Array(32));
  const pub = await publicKeyFromSeed(seed);
  return { privateKey: toBase64Url(seed), publicKey: toBase64Url(pub), kid: toHex(await kidOf(pub)) };
}

/** A signer backed by a private seed held in memory. */
export async function localSigner(privateKey: string | Uint8Array): Promise<Signer & { publicKey: Uint8Array }> {
  const seed = typeof privateKey === 'string' ? fromBase64Url(privateKey) : privateKey;
  const key = await importSeed(seed, false);
  const publicKey = await publicKeyFromSeed(seed);
  const kid = await kidOf(publicKey);
  return {
    kid,
    publicKey,
    sign: async (data) => new Uint8Array(await crypto.subtle.sign(ED25519, key, data as BufferSource)),
  };
}

export async function verifySignature(publicKey: Uint8Array, signature: Uint8Array, data: Uint8Array): Promise<boolean> {
  if (publicKey.length !== 32 || signature.length !== 64) return false;
  try {
    const key = await crypto.subtle.importKey('raw', publicKey as BufferSource, ED25519, false, ['verify']);
    return await crypto.subtle.verify(ED25519, key, signature as BufferSource, data as BufferSource);
  } catch {
    return false;
  }
}
