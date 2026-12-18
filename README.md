# ETK ticket — offline-verifiable event ticket QR codes

ETK1 is an open format for event tickets that a scanner can check without a network
connection: the ticket is carried in the QR code and signed by its issuer.

This repository holds the format and the libraries that implement it. Use it to
issue tickets from your own ticketing system, without calling any API per ticket.

| Path | Contents |
|---|---|
| [SPEC.md](SPEC.md) | The format, independent of any programming language |
| [test-vectors/](test-vectors) | Conformance vectors every implementation must pass |
| [typescript/](typescript) | Library and command-line tool for Node.js and browsers |
| [php/](php) | Library and command-line tool for PHP 7.2 and newer |
| [docs/integration-guide.md](docs/integration-guide.md) | Step by step: adding ticket signing to an existing ticketing system |
| [docs/keys.md](docs/keys.md) | Creating, installing, sharing and rotating keys |

## Implementations

| Language | Sign | Verify | QR image | Status |
|---|---|---|---|---|
| TypeScript / JavaScript | yes | yes | SVG, PNG | available |
| PHP | yes | yes | use your own QR library | available |

Implementations in other languages are welcome. Each lives in its own top-level
folder, follows SPEC.md, and runs the shared test vectors in its test suite. The
smallest useful implementation is *sign* — payload in, token out; drawing the QR code
can be left to any standard QR library.

## How it fits together

1. You generate an Ed25519 key pair and register the **public** key with the
   verification service that runs your scanners.
2. Your system signs each ticket locally with the private key and puts the resulting
   text into a QR code.
3. Scanners trust your public key for your events only, and check tickets offline.

## Licence

Copyright 2026 ipteles s.r.o. Licensed under the Apache License 2.0 — see [LICENSE](LICENSE).
