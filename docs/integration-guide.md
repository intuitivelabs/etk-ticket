# Integration guide

How to issue ETK1 tickets from an existing ticketing system with the TypeScript
library. Key handling has its own page: [keys.md](keys.md).

## What you need

| From | What |
|---|---|
| Your verification service (the party that runs the scanners) | Your **organizer ID** (a UUID), an **API key**, and the service's base URL |
| Your side | Node.js 20 or newer, and a place to keep one secret (the private key) |

The API key is a secret and is shown only once, when it is created. Ask for it
through a channel meant for secrets, not by email or chat, and store it like the
private key; details in [keys.md](keys.md#6-the-api-key).

## Overview

```
once          1. install the library
              2. create a key pair, register the public key      → keys.md
per event     3. tell the service the event exists
per ticket    4. sign the ticket, put the QR on it                (no network)
on refund     5. cancel the ticket at the service
optional      6. report issued tickets in bulk
```

## 1. Install

```bash
npm install etk-ticket
```

The package is an ES module with TypeScript types included. In a CommonJS project,
load it with `const etk = await import('etk-ticket')`.

Using PHP? There is a PHP library with the same functions: [php/](../php). Any other
language: run the command-line tool from your system (section 7), or implement
signing from [SPEC.md](../SPEC.md) — see the main README.

## 2. Keys

Follow [keys.md](keys.md). At the end you have a private key available to your
application as a secret, and its public key registered with the service.

## 3. Register each event (once per event)

Scanners are invited to an event, so the service must know it. Use your own event
identifier in the URL; it may be at most 32 bytes.

```bash
curl -X PUT "$ETK_URL/v1/events/JAZZ-2027-03" \
  -H "authorization: Bearer $ETK_API_KEY" -H 'content-type: application/json' \
  -d '{"title":"Spring Jazz Night","venue":"Lucerna Hall","starts_at":"2027-03-20T19:00:00Z","ends_at":"2027-03-20T23:00:00Z","reentry":false}'
```

The title, start and end you sign into tickets (step 4) should match what you
register here. The event ID inside each ticket is derived from your organizer ID and
your event identifier, so the library and the service always agree on it.

## 4. Sign tickets

Create the issuer once at start-up and reuse it.

```ts
import { TicketIssuer } from 'etk-ticket';

const issuer = await TicketIssuer.create({
  organizerId: process.env.ETK_ORGANIZER_ID!,
  privateKey: process.env.ETK_PRIVATE_KEY!,
});

const event = {
  organizerEventId: 'JAZZ-2027-03',
  title: 'Spring Jazz Night',
  startsAt: new Date('2027-03-20T19:00:00Z'),
  endsAt: new Date('2027-03-20T23:00:00Z'),
};

// when an order is paid:
const ticket = await issuer.issue(event, { seating: 'B/12/7', category: 'VIP' });
await db.saveTicket(order.id, ticket.ticketId, ticket.token);   // you need ticketId to cancel
```

**Store `ticketId` with the sale.** It is the only handle for cancelling the ticket.
If you want re-running a job to produce the same ticket instead of a second one, pass
your own UUID: `issuer.issue(event, { ticketId: order.ticketUuid })`.

Field limits (UTF-8 bytes): seating 32, category 16, your event identifier 32. A
title longer than 48 bytes is shortened; the others raise an error.

**Holder's name (optional).** For personalised tickets, pass the buyer's name and the
scanner shows it to door staff, who can compare it with an ID:

```ts
const ticket = await issuer.issue(event, { seating: 'B/12/7', holder: 'Jana Nováková' });
```

A name longer than 48 bytes is shortened. The QR content is signed, not encrypted:
anyone who photographs the ticket can read the name, and scanners upload it with the
scan. Leave it out unless you need the check at the door, tell buyers that their name
is on the ticket, and never put personal data in any other field.

### Put the QR on the ticket

`ticket.svg()` and `ticket.png()` draw the code, white margin included. The SVG has
no fixed size and fills whatever box you put it in; the PNG is 8 pixels per module
unless you pass `scale`. If you only kept the token text, `qrSvg(token)` and
`qrPng(token)` give the same result.

**Save it as a file**

```ts
import { writeFile } from 'node:fs/promises';

await writeFile('ticket-qr.svg', await ticket.svg());
await writeFile('ticket-qr.png', await ticket.png());            // 520–648 pixels wide
```

**Later, from the stored token**

```ts
import { qrSvg, qrPng } from 'etk-ticket';

const token = await db.loadToken(order.id);                      // "ETK1:…"
const svg = await qrSvg(token);
const png = await qrPng(token, { scale: 10 });                   // 10 pixels per module
```

**Web page** — put the SVG text straight into the page and size the box around it:

```ts
const page = `<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Your ticket</title>
<style>
  .qr { width: 40mm; min-width: 250px; max-width: 100%; background: #fff; }
  .qr svg { display: block; width: 100%; height: auto; }
</style>
<h1>Spring Jazz Night</h1>
<p>Row B, seat 12/7 · VIP</p>
<div class="qr">${await ticket.svg()}</div>`;
```

**PDF** — with [PDFKit](https://pdfkit.org) (`npm install pdfkit`); other PDF
libraries take the same PNG bytes:

```ts
import PDFDocument from 'pdfkit';
import { createWriteStream } from 'node:fs';

const MM = 72 / 25.4;                                            // PDF points per millimetre
const doc = new PDFDocument({ size: 'A4', margin: 20 * MM });
doc.pipe(createWriteStream('ticket.pdf'));
doc.fontSize(18).text('Spring Jazz Night');
doc.image(Buffer.from(await ticket.png({ scale: 12 })), 20 * MM, 40 * MM, { width: 40 * MM });
doc.end();
```

**Email** — with [Nodemailer](https://nodemailer.com) (`npm install nodemailer`).
Attach the PNG and show it inline; many mail programs block linked images and remove
inline SVG:

```ts
await transport.sendMail({
  from: 'tickets@example.com',
  to: buyer.email,
  subject: 'Your ticket for Spring Jazz Night',
  html: '<p>Show this code at the door.</p>' +
        '<img src="cid:ticket-qr" width="280" height="280" alt="Ticket QR code">',
  attachments: [{ filename: 'ticket-qr.png', content: Buffer.from(await ticket.png()), cid: 'ticket-qr' }],
});
```

**Your own QR renderer** — encode `ticket.token` as text with error-correction level
M and a quiet zone of 4 modules.

### How large the code must be

The more text a ticket carries, the more squares ("modules") the code has, and the
larger it must be drawn to stay readable. Sizes below include the white margin.

| Ticket | Modules per side | Recommended size | Never smaller than |
|---|---|---|---|
| Typical: short event identifier and title, seat, category, with or without a name | 65 | 33 × 33 mm | 26 mm |
| Every field at its maximum length, no name | 73 | 37 × 37 mm | 29 mm |
| Every field at its maximum length, with a name | 81 | 40 × 40 mm | 33 mm |

**Simple rule: reserve 40 × 40 mm for the code, white margin included.** That fits
every possible ticket. The numbers follow from one module being 0.5 mm wide
(recommended) or 0.4 mm (minimum).

| Medium | Requirement |
|---|---|
| Print, PDF | Use the SVG, or the PNG at its default scale (8 pixels per module, 520–648 pixels wide) placed at the size above. Do not enlarge a small PNG. |
| Phone screen (ticket page, wallet, email) | Show it at least 40 mm wide, which is about 250 CSS pixels, and let it grow to the screen width. Never show it smaller than the PNG's module grid allows: each module needs at least 3 whole device pixels. |
| Scaled PNG in HTML | Scale by whole factors only and add `image-rendering: pixelated`, or use the SVG, so edges stay sharp. |
| Thermal receipt printer (203 dpi) | 4 printer dots per module: 324 dots, 40.5 mm, for the largest code. Fits 58 mm paper. |

Always:

- Dark modules on a white or very light background. Not inverted, no coloured or
  photographic background, no logo over the code.
- Keep the white margin (4 modules, built into `svg()` and `png()`) free of text,
  lines and folds.
- PNG or SVG only. JPEG blurs the edges.
- Matte paper rather than glossy; avoid placing the code across a fold.

To see what a ticket needs: `qrVersion(ticket.token)` returns the QR version `v`; the
code is `17 + 4·v` modules wide, plus 8 for the margin. Shorter event identifiers,
titles and seat labels give a smaller code.

Print a sample from your own printer and scan it with the scanner app before the
first event, in the lighting of the venue if you can.

## 5. Cancel a ticket

```bash
curl -X POST "$ETK_URL/v1/events/$EVENT_ID/tickets/$TICKET_ID/cancel" -H "authorization: Bearer $ETK_API_KEY"
```

`$EVENT_ID` is `await issuer.eventId('JAZZ-2027-03')`, also returned by the call in
step 3. Scanners learn of the cancellation at their next sync. `/reinstate` in place
of `/cancel` undoes it.

Cancellation is the one operation that needs the service. If the call fails, retry
it; cancelling twice is harmless.

## 6. Report issued tickets (optional)

The service learns of a ticket when it is first scanned. Reporting tickets earlier,
in bulk and at any time, gives exact "issued" figures in its statistics:

```bash
curl -X POST "$ETK_URL/v1/events/$EVENT_ID/tickets/register" \
  -H "authorization: Bearer $ETK_API_KEY" -H 'content-type: application/json' \
  -d '[{"token":"ETK1:…","external_ref":"ORD-1042-1"}]'
```

Up to 500 per call. Issuing never waits for this; a nightly job is fine.

## 7. Without Node.js: the command-line tool

```bash
ETK_PRIVATE_KEY=… npx etk sign ticket.json --out qr.png
```

`ticket.json`:

```json
{
  "organizerId": "7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d",
  "event": { "organizerEventId": "JAZZ-2027-03", "title": "Spring Jazz Night",
             "startsAt": "2027-03-20T19:00:00Z", "endsAt": "2027-03-20T23:00:00Z" },
  "seating": "B/12/7",
  "category": "VIP"
}
```

It prints `ticketId`, `eventId` and `token` as JSON and writes the QR image.

## 8. Check your integration

```bash
npx etk decode 'ETK1:…' --public-key "$ETK_PUBLIC_KEY"
```

shows the ticket's fields and whether the signature is valid. Then scan one test
ticket with a scanner enrolled for the event before you go live.

## Checklist

- [ ] Private key is in a secret store, not in the repository or in logs
- [ ] Public key registered; the key ID returned by the service matches yours
- [ ] Event registered with the same identifier, title and times you sign
- [ ] `ticketId` stored with every sale
- [ ] Refund flow calls cancel, with retry
- [ ] One test ticket scanned successfully
