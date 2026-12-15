# etk-ticket

Create, sign and verify [ETK1](../SPEC.md) event ticket QR codes in Node.js (20 or
newer) and modern browsers. No network calls.

```bash
npm install etk-ticket
```

Full walkthrough: [integration guide](../docs/integration-guide.md). Key handling:
[keys](../docs/keys.md).

## Issue a ticket

```ts
import { generateKeyPair, TicketIssuer } from 'etk-ticket';

// Once: create a key pair. Keep privateKey secret; register publicKey with the
// verification service.
const keys = await generateKeyPair();

const issuer = await TicketIssuer.create({
  organizerId: '7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d', // assigned by the verification service
  privateKey: keys.privateKey,
});

const ticket = await issuer.issue(
  {
    organizerEventId: 'JAZZ-2027-03',
    title: 'Spring Jazz Night',
    startsAt: new Date('2027-03-20T19:00:00Z'),
    endsAt: new Date('2027-03-20T23:00:00Z'),
  },
  { seating: 'B/12/7', category: 'VIP' },
);

// Optional: { holder: 'Jana Nováková' } adds the buyer's name for an ID check at the
// door. It is readable by anyone who sees the QR code, so use it only when needed.

ticket.ticketId;       // UUID — keep it, you need it to cancel the ticket
ticket.token;          // text content of the QR code, "ETK1:…"
await ticket.svg();    // QR code as an SVG string
await ticket.png();    // QR code as PNG bytes
```

Examples for putting the code on a web page, in a PDF and in an email, and how large
it must be drawn, are in the [integration guide](https://github.com/intuitivelabs/etk-ticket/blob/main/docs/integration-guide.md#put-the-qr-on-the-ticket).

Entry is allowed from 6 hours before the start until 6 hours after the end unless
you pass `validFrom` / `validUntil`.

## Keep the private key elsewhere

`privateKey` may be any object with a 4-byte `kid` and a `sign(data)` function, so
the key can stay in a key-management service or hardware module:

```ts
import { kidOf, TicketIssuer, type Signer } from 'etk-ticket';

const signer: Signer = { kid: await kidOf(publicKeyBytes), sign: (data) => myKms.sign(data) };
const issuer = await TicketIssuer.create({ organizerId, privateKey: signer });
```

## Verify a ticket

```ts
import { verifyTicket, isWithinValidity } from 'etk-ticket';

const result = await verifyTicket(scannedText, (kid) => trustedKeys.get(kid));
if (result.ok && isWithinValidity(result.payload, Date.now() / 1000)) {
  // genuine and within its time window; still check it has not been used or cancelled
}
```

## Command line

```bash
npx etk keygen
```

```bash
ETK_PRIVATE_KEY=… npx etk sign ticket.json --out qr.png
```

```bash
npx etk decode 'ETK1:…' --public-key …
```

`ticket.json`: `{ "organizerId": "…", "event": { "organizerEventId": "…", "title": "…", "startsAt": "…", "endsAt": "…" }, "seating": "…", "category": "…" }`

## Development

```bash
npm install
npm test
npm run build
```

The tests include the shared conformance vectors in `../test-vectors`.

## Licence

Copyright 2026 ipteles s.r.o. Licensed under the Apache License 2.0.
