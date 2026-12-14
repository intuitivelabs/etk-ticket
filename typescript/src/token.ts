import { base45Decode, base45Encode } from './base45.ts';
import { toHex } from './bytes.ts';
import { cborDecode, cborEncode, Tagged, type CborValue } from './cbor.ts';
import { verifySignature, type Signer } from './keys.ts';
import { bytesToUuid, uuidToBytes } from './uuid.ts';

export const TOKEN_PREFIX = 'ETK1:';
const COSE_SIGN1_TAG = 18;
const COSE_ALG_EDDSA = -8;
const HDR_ALG = 1;
const HDR_KID = 4;

export const LIMITS = { organizerEventId: 32, title: 48, seating: 32, category: 16, holder: 48 } as const;

/** What a ticket's QR code carries. Times are Unix seconds (UTC). */
export interface TicketPayload {
  ticketId: string;
  eventId: string;
  organizerEventId: string;
  title: string;
  startsAt: number;
  validFrom: number;
  validUntil: number;
  seating?: string;
  category?: string;
  /**
   * Name of the ticket holder, for checking against an ID at the door. Optional.
   * Personal data, readable by anyone who sees the QR code: include it only when needed.
   */
  holder?: string;
}

const utf8 = new TextEncoder();
const byteLength = (s: string): number => utf8.encode(s).length;

/** Shortens text to at most `max` UTF-8 bytes without cutting a character in half. */
export function truncateUtf8(s: string, max: number): string {
  let out = '';
  let n = 0;
  for (const ch of s) {
    const l = byteLength(ch);
    if (n + l > max) break;
    out += ch;
    n += l;
  }
  return out;
}

function checkText(name: string, v: unknown, max: number): string {
  if (typeof v !== 'string') throw new Error(`${name} must be text`);
  if (byteLength(v) > max) throw new Error(`${name} is longer than ${max} bytes`);
  return v;
}
function checkTime(name: string, v: unknown): number {
  if (typeof v !== 'number' || !Number.isSafeInteger(v) || v < 0) throw new Error(`${name} must be Unix seconds`);
  return v;
}

function encodePayload(p: TicketPayload): Uint8Array {
  const m = new Map<number, CborValue>();
  m.set(1, uuidToBytes(p.ticketId));
  m.set(2, uuidToBytes(p.eventId));
  m.set(3, checkText('organizerEventId', p.organizerEventId, LIMITS.organizerEventId));
  m.set(4, truncateUtf8(checkText('title', p.title, 1024), LIMITS.title));
  m.set(5, checkTime('startsAt', p.startsAt));
  m.set(6, checkTime('validFrom', p.validFrom));
  m.set(7, checkTime('validUntil', p.validUntil));
  if (p.validUntil < p.validFrom) throw new Error('validUntil is before validFrom');
  if (p.seating !== undefined && p.seating !== '') m.set(8, checkText('seating', p.seating, LIMITS.seating));
  if (p.category !== undefined && p.category !== '') m.set(9, checkText('category', p.category, LIMITS.category));
  if (p.holder !== undefined && p.holder !== '') m.set(10, truncateUtf8(checkText('holder', p.holder, 1024), LIMITS.holder));
  return cborEncode(m as Map<number | string, CborValue>);
}

function decodePayload(bytes: Uint8Array): TicketPayload {
  const m = cborDecode(bytes);
  if (!(m instanceof Map)) throw new Error('payload is not a map');
  const bstr16 = (k: number): Uint8Array => {
    const v = m.get(k);
    if (!(v instanceof Uint8Array) || v.length !== 16) throw new Error(`field ${k} must be a 16-byte ID`);
    return v;
  };
  const p: TicketPayload = {
    ticketId: bytesToUuid(bstr16(1)),
    eventId: bytesToUuid(bstr16(2)),
    organizerEventId: checkText('organizerEventId', m.get(3), LIMITS.organizerEventId),
    title: checkText('title', m.get(4), LIMITS.title),
    startsAt: checkTime('startsAt', m.get(5)),
    validFrom: checkTime('validFrom', m.get(6)),
    validUntil: checkTime('validUntil', m.get(7)),
  };
  if (m.has(8)) p.seating = checkText('seating', m.get(8), LIMITS.seating);
  if (m.has(9)) p.category = checkText('category', m.get(9), LIMITS.category);
  if (m.has(10)) p.holder = checkText('holder', m.get(10), LIMITS.holder);
  return p;
}

function sigStructure(protectedBytes: Uint8Array, payloadBytes: Uint8Array): Uint8Array {
  return cborEncode(['Signature1', protectedBytes, new Uint8Array(0), payloadBytes]);
}

/** Builds and signs a ticket. Returns the text to put in the QR code (`ETK1:…`). */
export async function signTicket(payload: TicketPayload, signer: Signer): Promise<string> {
  if (signer.kid.length !== 4) throw new Error('key ID must be 4 bytes');
  const protectedBytes = cborEncode(new Map<number | string, CborValue>([[HDR_ALG, COSE_ALG_EDDSA], [HDR_KID, signer.kid]]));
  const payloadBytes = encodePayload(payload);
  const signature = await signer.sign(sigStructure(protectedBytes, payloadBytes));
  if (signature.length !== 64) throw new Error('signer returned a signature of the wrong length');
  const envelope = new Tagged(COSE_SIGN1_TAG, [protectedBytes, new Map(), payloadBytes, signature]);
  return TOKEN_PREFIX + base45Encode(cborEncode(envelope));
}

export interface DecodedTicket {
  payload: TicketPayload;
  /** Key ID as 8 hex characters. */
  kid: string;
  signature: Uint8Array;
  /** The exact bytes the signature covers. */
  signedBytes: Uint8Array;
}

/** Parses a token WITHOUT checking its signature. Throws if it is malformed. */
export function decodeTicket(token: string): DecodedTicket {
  if (!token.startsWith(TOKEN_PREFIX)) throw new Error('not an ETK1 ticket');
  let env = cborDecode(base45Decode(token.slice(TOKEN_PREFIX.length)));
  if (env instanceof Tagged) {
    if (env.tag !== COSE_SIGN1_TAG) throw new Error('unexpected CBOR tag');
    env = env.value;
  }
  if (!Array.isArray(env) || env.length !== 4) throw new Error('not a COSE_Sign1 structure');
  const [prot, , payloadBytes, signature] = env;
  if (!(prot instanceof Uint8Array) || !(payloadBytes instanceof Uint8Array) || !(signature instanceof Uint8Array)) {
    throw new Error('malformed COSE_Sign1 structure');
  }
  const hdr = cborDecode(prot);
  if (!(hdr instanceof Map) || hdr.get(HDR_ALG) !== COSE_ALG_EDDSA) throw new Error('unsupported signature algorithm');
  const kid = hdr.get(HDR_KID);
  if (!(kid instanceof Uint8Array) || kid.length !== 4) throw new Error('missing key ID');
  return { payload: decodePayload(payloadBytes), kid: toHex(kid), signature, signedBytes: sigStructure(prot, payloadBytes) };
}

export type VerifyResult =
  | { ok: true; payload: TicketPayload; kid: string }
  | { ok: false; reason: 'format' | 'unknown_key' | 'bad_signature'; detail?: string };

/** Looks up a trusted public key (32 raw bytes) by key ID (8 hex characters). */
export type KeyResolver = (kid: string) => Uint8Array | undefined | Promise<Uint8Array | undefined>;

/** Verifies format and signature. Does not check dates, event or cancellation. */
export async function verifyTicket(token: string, resolveKey: KeyResolver): Promise<VerifyResult> {
  let decoded: DecodedTicket;
  try {
    decoded = decodeTicket(token.trim());
  } catch (e) {
    return { ok: false, reason: 'format', detail: (e as Error).message };
  }
  const key = await resolveKey(decoded.kid);
  if (!key) return { ok: false, reason: 'unknown_key' };
  if (!(await verifySignature(key, decoded.signature, decoded.signedBytes))) return { ok: false, reason: 'bad_signature' };
  return { ok: true, payload: decoded.payload, kid: decoded.kid };
}

/** True when `now` (Unix seconds) is inside the ticket's validity window, allowing for clock error. */
export function isWithinValidity(p: TicketPayload, now: number, toleranceSeconds = 300): boolean {
  return now >= p.validFrom - toleranceSeconds && now <= p.validUntil + toleranceSeconds;
}
