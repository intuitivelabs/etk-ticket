import { concat, fromHex, toHex } from './bytes.ts';

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function isUuid(s: unknown): s is string {
  return typeof s === 'string' && UUID_RE.test(s);
}
export function uuidToBytes(s: string): Uint8Array {
  if (!isUuid(s)) throw new Error(`invalid UUID: ${s}`);
  return fromHex(s.replace(/-/g, ''));
}
export function bytesToUuid(b: Uint8Array): string {
  if (b.length !== 16) throw new Error('UUID must be 16 bytes');
  const h = toHex(b);
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
export function uuidV4(): string {
  return crypto.randomUUID();
}
/** Name-based UUID (version 5, SHA-1). */
export async function uuidV5(namespace: string, name: string): Promise<string> {
  const data = concat(uuidToBytes(namespace), new TextEncoder().encode(name));
  const hash = new Uint8Array(await crypto.subtle.digest('SHA-1', data as BufferSource)).slice(0, 16);
  hash[6] = (hash[6]! & 0x0f) | 0x50;
  hash[8] = (hash[8]! & 0x3f) | 0x80;
  return bytesToUuid(hash);
}
/**
 * The event UUID is derived from the organizer's UUID and the organizer's own event ID,
 * so an organizer's system can compute it without asking the verification service.
 */
export function eventIdFor(organizerId: string, organizerEventId: string): Promise<string> {
  return uuidV5(organizerId, organizerEventId);
}
