# etk-ticket for PHP

Create, sign and verify [ETK1](../SPEC.md) event ticket QR codes in PHP. No network
calls, no Composer packages: one file.

| Needs | |
|---|---|
| PHP | 7.2 or newer, 64-bit |
| Extension | `sodium` (part of PHP since 7.2; check with `php -m`). Without it, [paragonie/sodium_compat](https://github.com/paragonie/sodium_compat) provides the same functions. |

## Install

Copy [`src/EtkTicket.php`](src/EtkTicket.php) into your project and load it:

```php
require __DIR__ . '/EtkTicket.php';
```

## Create a key pair (once)

```bash
php bin/etk.php keygen
```

```json
{
    "privateKey": "…43 characters…",
    "publicKey": "…43 characters…",
    "kid": "21fe31df"
}
```

or in code: `$keys = Etk\Keys::generate();`

- **privateKey** signs tickets. Keep it secret, on the server that issues tickets: in
  an environment variable or in a file outside the web root and the repository.
- **publicKey** goes to the verification service, which hands it to the scanners. It
  is not secret.
- **kid** is the key's short name. The service shows the same value when it has
  received your public key correctly.

More on storing, sharing and replacing keys: [docs/keys.md](../docs/keys.md).

## Issue a ticket

```php
use Etk\TicketIssuer;

$issuer = new TicketIssuer(
    '7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d',   // your organizer ID, from the verification service
    getenv('ETK_PRIVATE_KEY')                  // your private key
);

$prague = new DateTimeZone('Europe/Prague');
$event = [
    'organizerEventId' => 'JAZZ-2027-03',      // your own event identifier
    'title'    => 'Spring Jazz Night',
    'startsAt' => new DateTimeImmutable('2027-03-20 20:00', $prague),
    'endsAt'   => new DateTimeImmutable('2027-03-21 00:00', $prague),
];

// when an order is paid:
$ticket = $issuer->issue($event, ['seating' => 'B/12/7', 'category' => 'VIP']);

$ticket['ticketId'];   // UUID — store it with the sale; you need it to cancel the ticket
$ticket['eventId'];    // UUID of the event at the verification service
$ticket['token'];      // text content of the QR code, "ETK1:…"
```

Draw `$ticket['token']` with the QR library you already use: as plain text, with
error-correction level M and a white margin of 4 modules. How large the code must be
is in the [integration guide](../docs/integration-guide.md#how-large-the-code-must-be);
the simple rule is 40 × 40 mm.

### The fields

| Field | Required | Meaning |
|---|---|---|
| organizer ID | yes | Who you are at the verification service. A UUID the service assigns to you once. Not secret. |
| `organizerEventId` | yes | Your own identifier of the event, at most 32 bytes. The event must be registered at the service under exactly this identifier. |
| `title` | yes | Event name shown on the scanner. Longer than 48 bytes is shortened. |
| `startsAt`, `endsAt` | yes | Start and end of the event, as `DateTimeInterface` or Unix seconds. |
| `validFrom`, `validUntil` | no | When entry is allowed. Default: from 6 hours before the start until 6 hours after the end. |
| `ticketId` | no | UUID of this one ticket. Left out, a random one is created. |
| `seating` | no | Seat or table, at most 32 bytes. |
| `category` | no | Kind of ticket, at most 16 bytes. |
| `holder` | no | Name of the ticket holder, shown to door staff. Longer than 48 bytes is shortened. |

- **One ticket admits one person once.** A second scan of the same code is reported
  as already used. For an order of three people, issue three tickets.
- **The same input gives the same token.** To print a ticket again, store the token,
  or store `ticketId` and pass it to `issue()` again with the same data. Without
  `ticketId` every call creates a new, different ticket.
- **All text must be UTF-8.** Convert data held in another encoding first, for
  example `iconv('Windows-1250', 'UTF-8', $name)`. Text that is not UTF-8 is refused.
- **Times are points in time, not local clock readings.** Build them with an explicit
  time zone, as above.
- **The QR code is signed, not encrypted.** Anyone who photographs it can read every
  field. `holder` is the only field meant for personal data; leave it out unless the
  name is checked at the door.

Wrong input raises `Etk\EtkException`.

## Verify a ticket

```php
use Etk\Token;

$result = Token::verify($scannedText, function (string $kid) use ($trustedKeys) {
    return $trustedKeys[$kid] ?? null;            // public key in base64url, or null
});
if ($result['ok'] && Token::isWithinValidity($result['payload'], time())) {
    // genuine and within its time window; still check it has not been used or cancelled
}
```

When `ok` is false, `reason` is `format`, `unknown_key` or `bad_signature`.

## Command line

```bash
php bin/etk.php keygen
ETK_PRIVATE_KEY=… php bin/etk.php sign ticket.json
php bin/etk.php decode 'ETK1:…' --public-key <publicKey>
```

`ticket.json` has the same shape as for the TypeScript tool; see the
[integration guide](../docs/integration-guide.md#7-without-nodejs-the-command-line-tool).
`decode` shows a ticket's fields and whether its signature is valid.

## Tests

```bash
php test/run.php
```

runs the shared [conformance vectors](../test-vectors/vectors.json): every vector must
verify as marked, and signing its payload must reproduce its token exactly.

## Licence

Copyright 2026 ipteles s.r.o. Licensed under the Apache License 2.0 — see [LICENSE](../LICENSE).
