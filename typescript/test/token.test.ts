import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { test } from 'node:test';
import {
  base45Decode, base45Encode, decodeTicket, eventIdFor, fromHex, generateKeyPair, isWithinValidity, localSigner,
  qrPng, qrSvg, qrVersion, signTicket, TicketIssuer, toBase64Url, toHex, uuidV5, verifyTicket, type TicketPayload,
} from '../src/index.ts';
import { cborDecode, cborEncode } from '../src/cbor.ts';

const enc = (s: string) => new TextEncoder().encode(s);

test('base45 matches RFC 9285 examples', () => {
  assert.equal(base45Encode(enc('AB')), 'BB8');
  assert.equal(base45Encode(enc('Hello!!')), '%69 VD92EX0');
  assert.equal(base45Encode(enc('base-45')), 'UJCLQE7W581');
  assert.equal(new TextDecoder().decode(base45Decode('QED8WEX0')), 'ietf!');
  assert.throws(() => base45Decode('GGW'));
  assert.throws(() => base45Decode('a'));
});

test('cbor round-trips and matches RFC 8949 examples', () => {
  assert.equal(toHex(cborEncode(1000000)), '1a000f4240');
  assert.equal(toHex(cborEncode(-1000)), '3903e7');
  assert.equal(toHex(cborEncode([1, [2, 3]])), '8201820203');
  assert.equal(toHex(cborEncode(new Map<number | string, number>([[2, 1], [1, 2]]))), 'a201020201');
  assert.equal(toHex(cborEncode(1000000000000)), '1b000000e8d4a51000');
  assert.deepEqual(cborDecode(fromHex('8201820203')), [1, [2, 3]]);
  assert.throws(() => cborDecode(fromHex('0101')));
  assert.throws(() => cborDecode(fromHex('9f01ff')));
});

test('uuid v5 matches the RFC 4122 known value', async () => {
  assert.equal(await uuidV5('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'www.example.com'), '2ed6657d-e927-568b-95e1-2665a8aea6a2');
});

const payload: TicketPayload = {
  ticketId: '3f2b8c1e-9a4d-4e6f-8b7a-1c2d3e4f5a6b',
  eventId: '0b6f1d2e-7c8a-5b9d-a0e1-f2a3b4c5d6e7',
  organizerEventId: 'JAZZ-2027-03',
  title: 'Spring Jazz Night — Lucerna Hall',
  startsAt: 1805569200,
  validFrom: 1805547600,
  validUntil: 1805605200,
  seating: 'B/12/7',
  category: 'VIP',
};

test('sign, decode, verify', async () => {
  const kp = await generateKeyPair();
  const signer = await localSigner(kp.privateKey);
  const token = await signTicket(payload, signer);
  assert.match(token, /^ETK1:[0-9A-Z $%*+\-./:]+$/);
  assert.deepEqual(decodeTicket(token).payload, payload);
  const keys = (kid: string) => (kid === kp.kid ? signer.publicKey : undefined);
  assert.deepEqual(await verifyTicket(token, keys), { ok: true, payload, kid: kp.kid });
  assert.ok(token.length < 340, `token is ${token.length} chars`);
  assert.ok(qrVersion(token) <= 12, `QR version ${qrVersion(token)}`);

  // SPEC section 7: every field at its limit still fits version 14 (12 without a holder name).
  const full: TicketPayload = { ...payload, organizerEventId: 'x'.repeat(32), title: 'T'.repeat(48), seating: 's'.repeat(32), category: 'c'.repeat(16) };
  assert.ok(qrVersion(await signTicket(full, signer)) <= 12);
  assert.ok(qrVersion(await signTicket({ ...full, holder: 'h'.repeat(48) }, signer)) <= 14);
});

test('rejects tampering, unknown keys and foreign codes', async () => {
  const a = await localSigner((await generateKeyPair()).privateKey);
  const b = await localSigner((await generateKeyPair()).privateKey);
  const token = await signTicket(payload, a);
  const other = await signTicket({ ...payload, seating: 'A/1/1' }, { kid: a.kid, sign: b.sign });
  const keys = (kid: string) => (kid === toHex(a.kid) ? a.publicKey : undefined);
  assert.equal((await verifyTicket(other, keys)).ok, false);
  assert.deepEqual(await verifyTicket(token, () => undefined), { ok: false, reason: 'unknown_key' });
  assert.equal(((await verifyTicket('https://example.com', keys)) as { reason: string }).reason, 'format');
  assert.equal(((await verifyTicket('ETK1:%%%', keys)) as { reason: string }).reason, 'format');
  // flip one character in the body
  const i = token.length - 10;
  const flipped = token.slice(0, i) + (token[i] === 'A' ? 'B' : 'A') + token.slice(i + 1);
  assert.equal((await verifyTicket(flipped, keys)).ok, false);
});

test('field limits and validity window', async () => {
  const s = await localSigner((await generateKeyPair()).privateKey);
  await assert.rejects(signTicket({ ...payload, seating: 'x'.repeat(33) }, s));
  await assert.rejects(signTicket({ ...payload, ticketId: 'nope' }, s));
  const long = await signTicket({ ...payload, title: 'Ž'.repeat(40) }, s);
  assert.equal(decodeTicket(long).payload.title, 'Ž'.repeat(24));
  assert.equal(isWithinValidity(payload, payload.startsAt), true);
  assert.equal(isWithinValidity(payload, payload.validUntil + 301), false);
  assert.equal(isWithinValidity(payload, payload.validFrom - 301), false);
});

test('TicketIssuer signs locally and renders QR images', async () => {
  const kp = await generateKeyPair();
  const organizerId = '7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d';
  const issuer = await TicketIssuer.create({ organizerId, privateKey: kp.privateKey });
  const t = await issuer.issue(
    { organizerEventId: 'JAZZ-2027-03', title: 'Spring Jazz Night', startsAt: new Date('2027-03-20T19:00:00Z'), endsAt: new Date('2027-03-20T23:00:00Z') },
    { seating: 'B/12/7' },
  );
  assert.equal(t.eventId, await eventIdFor(organizerId, 'JAZZ-2027-03'));
  const p = decodeTicket(t.token).payload;
  assert.equal(p.validFrom, p.startsAt - 6 * 3600);
  assert.equal(p.category, undefined);
  assert.match(await t.svg(), /^<svg/);
  assert.deepEqual([...(await t.png()).slice(1, 4)], [0x50, 0x4e, 0x47]);
});

// Shared test vectors: the scanner app must accept and reject exactly the same tokens.
test('test vectors are stable', async () => {
  const seed = fromHex('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60');
  const signer = await localSigner(seed);
  const valid = await signTicket(payload, signer);
  const minimal = await signTicket({ ...payload, seating: undefined, category: undefined }, signer);
  const named = { ...payload, holder: 'Jana Nováková' };
  const withHolder = await signTicket(named, signer);
  const wrongKey = await signTicket(payload, { kid: signer.kid, sign: (await localSigner((await generateKeyPair()).privateKey)).sign });
  const file = new URL('../../test-vectors/vectors.json', import.meta.url);
  const vectors = {
    comment: 'Conformance vectors for ETK1 (see SPEC.md). Ed25519 and the CBOR encoding are deterministic, so an implementation that signs the given payload with the given test key must produce exactly the given token.',
    privateKey: toBase64Url(seed),
    publicKey: toBase64Url(signer.publicKey),
    kid: toHex(signer.kid),
    cases: [
      { name: 'valid full ticket', token: valid, valid: true, payload },
      { name: 'valid without seating and category', token: minimal, valid: true, payload: { ...payload, seating: null, category: null } },
      { name: 'payload altered after signing', token: valid.slice(0, 60) + (valid[60] === '7' ? '8' : '7') + valid.slice(61), valid: false },
      { name: 'not an ETK1 code', token: 'https://example.com/ticket/123', valid: false },
      { name: 'valid with holder name', token: withHolder, valid: true, payload: named },
    ],
  };
  assert.equal(valid, (await signTicket(payload, signer)));
  const decodedNamed = await verifyTicket(withHolder, () => signer.publicKey);
  assert.equal(decodedNamed.ok && decodedNamed.payload.holder, 'Jana Nováková');
  // A long name is shortened to 48 bytes without splitting a character; an empty one is omitted.
  const long = await verifyTicket(await signTicket({ ...payload, holder: 'é'.repeat(40) }, signer), () => signer.publicKey);
  assert.equal(long.ok && long.payload.holder, 'é'.repeat(24));
  assert.equal(await signTicket({ ...payload, holder: '' }, signer), valid);
  assert.equal((await verifyTicket(wrongKey, () => signer.publicKey)).ok, false);
  for (const c of vectors.cases) assert.equal((await verifyTicket(c.token, () => signer.publicKey)).ok, c.valid, c.name);
  if (existsSync(file)) {
    const onDisk = JSON.parse(readFileSync(file, 'utf8'));
    assert.deepEqual(onDisk.cases.map((c: { token: string }) => c.token), vectors.cases.map((c) => c.token));
  } else {
    writeFileSync(file, JSON.stringify(vectors, null, 2) + '\n');
  }
});
