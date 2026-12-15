# ETK1 ticket format

Version 1 · status: draft

ETK1 is a format for event tickets that can be checked without a network connection.
The whole ticket is carried in a QR code and signed by its issuer; a scanner that
holds the issuer's public key can decide on its own whether the ticket is genuine.

This document is the reference for implementations in any language. An
implementation conforms if it passes the vectors in `test-vectors/vectors.json`
(section 9).

The key words MUST, MUST NOT, SHOULD and MAY are used as in RFC 2119.

## 1. Overview

```
token = "ETK1:" + Base45( COSE_Sign1 )
```

- The envelope is a COSE_Sign1 structure (RFC 9052) encoded in CBOR (RFC 8949).
- The signature algorithm is EdDSA with curve Ed25519 (RFC 8032).
- The bytes are encoded with Base45 (RFC 9285), whose alphabet is the QR code
  alphanumeric set. The prefix `ETK1:` also lies in that set, so the whole token can
  be stored in a single alphanumeric-mode QR segment.

A typical token is about 300 characters.

## 2. Payload

The payload is a CBOR map with unsigned-integer keys.

| Key | Name | CBOR type | Required | Constraints |
|---|---|---|---|---|
| 1 | ticket ID | byte string | yes | exactly 16 bytes (a UUID in network byte order) |
| 2 | event ID | byte string | yes | exactly 16 bytes (a UUID); see section 5 |
| 3 | organizer's event ID | text string | yes | at most 32 bytes of UTF-8 |
| 4 | event title | text string | yes | at most 48 bytes of UTF-8 |
| 5 | event start | unsigned integer | yes | Unix time in seconds, UTC |
| 6 | valid from | unsigned integer | yes | Unix time in seconds, UTC |
| 7 | valid until | unsigned integer | yes | Unix time in seconds, UTC; not before key 6 |
| 8 | seating | text string | no | at most 32 bytes of UTF-8; omitted when empty |
| 9 | category | text string | no | at most 16 bytes of UTF-8; omitted when empty |
| 10 | holder name | text string | no | at most 48 bytes of UTF-8; omitted when empty; see the privacy rule below |

Rules for issuers:

- A title or holder name longer than 48 bytes MUST be shortened to at most 48 bytes
  without splitting a UTF-8 character. Other over-long fields MUST be rejected.
- Optional fields that are absent or empty MUST be omitted, not encoded as empty
  strings or null.
- Tokens are signed, not encrypted: anyone who sees the QR code can read every field.
  The holder name (key 10) is the only field intended for personal data. Issuers
  SHOULD omit it unless staff need to compare it with an identity document, and MUST
  NOT put personal data in any other field.

Rules for verifiers:

- A payload that lacks a required key, has a value of the wrong type, or exceeds a
  length limit MUST be rejected.
- Unknown keys MUST be ignored, so that later minor revisions can add fields.

## 3. Encoding

All CBOR produced by an issuer MUST be deterministic:

- integers and lengths in their shortest form;
- definite lengths only;
- map keys sorted by their encoded bytes (shorter first, then bytewise);
- no floating-point values.

Deterministic encoding together with Ed25519 means that the same payload signed with
the same key always yields the same token. Verifiers MUST verify the signature over
the bytes as received and MUST NOT re-encode before verifying.

## 4. Envelope and signature

```
COSE_Sign1 = 18([ protected, unprotected, payload, signature ])
```

| Element | Content |
|---|---|
| `protected` | byte string containing the CBOR map `{ 1: -8, 4: kid }` |
| `unprotected` | empty map |
| `payload` | byte string containing the payload map of section 2 |
| `signature` | byte string, 64 bytes |

- Header parameter 1 (`alg`) MUST be −8 (EdDSA). Verifiers MUST reject any other value.
- Header parameter 4 (`kid`) MUST be a 4-byte byte string: the first 4 bytes of the
  SHA-256 hash of the 32-byte raw Ed25519 public key.
- Issuers SHOULD emit CBOR tag 18. Verifiers MUST accept the structure with or
  without the tag.

The signature is computed over the COSE `Sig_structure`:

```
Sig_structure = [ "Signature1", protected, h'', payload ]
```

encoded in CBOR, where `protected` and `payload` are the byte strings exactly as they
appear in the envelope and `h''` is an empty byte string.

## 5. Event ID

The event ID is a name-based UUID (version 5, RFC 4122/9562):

```
event ID = UUIDv5( namespace = organizer UUID, name = organizer's event ID as UTF-8 )
```

The organizer UUID is assigned by the verification service. Deriving the event ID
lets an issuer compute it without contacting the service, and guarantees that the
issuer and the service agree on it.

## 6. Verification

Given a scanned text, a verifier:

1. MUST reject it unless it starts with `ETK1:`.
2. Base45-decodes the remainder and parses the envelope (sections 3–4).
3. Looks up the public key for `kid` among the keys it trusts **for this event's
   organizer**. If there is none, rejects.
4. Verifies the Ed25519 signature over `Sig_structure`. If it fails, rejects.
5. Parses and validates the payload (section 2).

A verifier that passes steps 1–5 knows the ticket is genuine. Whether to admit the
holder is a separate decision that also depends on the event being checked, the
current time against keys 6 and 7 (a tolerance of 5 minutes for clock error is
RECOMMENDED), and whether the ticket has been used or cancelled. Those rules belong
to the scanning application, not to this format.

A key ID is a lookup hint, not a proof: two keys can share a `kid`. A verifier MUST
rely on the signature check, and a key registry SHOULD refuse a second key with a
`kid` already in use.

## 7. QR code

- Error-correction level M is RECOMMENDED.
- A quiet zone of 4 modules MUST be kept.
- With the field limits above, a token fits QR version 14 or lower (version 12
  without a holder name). A typical ticket needs version 10.

| Ticket | Token length | QR version | Modules per side | With quiet zone |
|---|---|---|---|---|
| Typical (short identifiers, seat, category, with or without a name) | about 280–310 characters | 10 | 57 | 65 |
| Every field at its limit, no holder name | 418 | 12 | 65 | 73 |
| Every field at its limit, with holder name | 494 | 14 | 73 | 81 |

Rendering, for scanning with a phone camera at arm's length or closer:

- One module SHOULD be at least 0.5 mm wide and MUST NOT be smaller than 0.4 mm in
  print. For the largest code that is 40 mm (minimum 33 mm) per side including the
  quiet zone; for a typical code 33 mm (minimum 26 mm).
- On a screen the code SHOULD be shown at least as large as in print, and each module
  MUST cover a whole number of device pixels, at least 3.
- Modules MUST be dark on a light background (not inverted), with sharp edges: no
  smoothing, no lossy compression, nothing drawn over the code.

## 8. Versioning

The prefix carries the major version. A change that an existing verifier could
misread uses a new prefix (`ETK2:`). Additions that old verifiers can safely ignore —
new optional payload keys — stay within `ETK1:`.

## 9. Conformance vectors

`test-vectors/vectors.json` contains an Ed25519 test key pair and a list of cases.

```json
{
  "privateKey": "<32-byte seed, base64url>",
  "publicKey": "<32 bytes, base64url>",
  "kid": "<8 hex characters>",
  "cases": [ { "name": "…", "token": "ETK1:…", "valid": true, "payload": { … } } ]
}
```

- **Verifying:** for every case, verification against `publicKey` MUST succeed
  exactly when `valid` is true, and for valid cases the decoded fields MUST equal
  `payload` (a `null` or missing seating, category or holder means the key is absent).
- **Signing:** for every valid case, signing `payload` with `privateKey` MUST produce
  exactly `token`.

The test key is public. It MUST NOT be trusted by any real verifier.

## 10. Security considerations

- Whoever holds a private key can issue tickets for every event of the organizer the
  key is registered to. Keep it in a key-management service or equivalent.
- A token can be copied. The format proves that a ticket was issued, not that its
  bearer is the only one holding it; preventing double use is the scanning system's
  job.
- Tokens are readable by anyone. Do not add names, contact details or other personal
  data.
