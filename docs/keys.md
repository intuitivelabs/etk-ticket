# Keys: create, install, share, rotate

A ticket is trusted because it is signed with your **private key** and scanners hold
the matching **public key**.

| | Private key | Public key |
|---|---|---|
| What it does | Signs tickets | Lets scanners check tickets |
| Who has it | Only your ticketing system | The verification service and every scanner |
| Secret? | **Yes.** Whoever has it can create valid tickets for all your events. | No. It must reach the service unaltered, though. |
| Form | 32 bytes, as 43 characters of base64url | 32 bytes, as 43 characters of base64url |

Each key pair also has a **key ID** (`kid`, 8 hex characters), computed from the
public key. Every ticket names the key that signed it.

## 1. Create a key pair

On the machine where tickets will be signed, or on an administrator's machine you
trust:

```bash
npx etk keygen
```

```json
{
  "privateKey": "…43 characters…",
  "publicKey": "…43 characters…",
  "kid": "21fe31df"
}
```

or in code: `const keys = await generateKeyPair()`.

With PHP: `php php/bin/etk.php keygen`, or `Etk\Keys::generate()` in code.

The output appears once and is not saved anywhere. Do not create keys on shared
machines, paste them into chat or email, or leave them in shell history or CI logs.

Create **separate key pairs for testing and production.**

## 2. Install the private key

Give it to your application as a secret, the same way you handle a database
password or a payment-provider key.

| Option | How |
|---|---|
| Secret manager (recommended) | Store it in your platform's secret store (AWS Secrets Manager, Google Secret Manager, Azure Key Vault, HashiCorp Vault, Kubernetes Secret) and inject it as the `ETK_PRIVATE_KEY` environment variable. |
| Environment variable | Set `ETK_PRIVATE_KEY` in the service's protected configuration. Not in a file under version control. |
| File | Readable by the application user only (`chmod 600`), outside the web root and the repository. |
| Key-management service or hardware module | The key never leaves it; see below. |

```ts
const issuer = await TicketIssuer.create({
  organizerId: process.env.ETK_ORGANIZER_ID!,
  privateKey: process.env.ETK_PRIVATE_KEY!,
});
```

Never commit the key, bake it into a container image, send it to a browser or mobile
app, or write it to logs.

**Backup.** Losing the private key is an inconvenience, not a disaster: create a new
pair and register it. Tickets already issued stay valid as long as the old *public*
key stays registered. A backup is therefore optional — and every copy is one more
place it can leak from.

### Keeping the key in a key-management service

If your KMS or HSM supports Ed25519 signing, create the key there and give the
library a signing function instead of the key itself:

```ts
import { kidOf, TicketIssuer, type Signer } from 'etk-ticket';

const signer: Signer = {
  kid: await kidOf(publicKeyBytes),                 // 32 raw bytes exported from the KMS
  sign: async (data) => myKms.signEd25519(data),    // must return the 64-byte signature
};
const issuer = await TicketIssuer.create({ organizerId, privateKey: signer });
```

The signature must be plain Ed25519 over the data as given (no pre-hashing).

## 3. Share the public key

Only the public key leaves your system. Register it with the verification service
using your API key:

```bash
curl -X POST "$ETK_URL/v1/keys" \
  -H "authorization: Bearer $ETK_API_KEY" -H 'content-type: application/json' \
  -d '{"public_key":"…your publicKey…"}'
```

```json
{ "kid": "21fe31df", "organizer_id": "7d9c2b1a-3e4f-4a5b-8c6d-9e0f1a2b3c4d" }
```

**Check that the returned `kid` equals the one from step 1.** That confirms the
service received exactly your key.

The service then hands the key to scanners enrolled for your events. Scanners accept
it for your events only; it cannot validate another organizer's tickets.

**Timing.** Scanners pick up new keys when they sync — within minutes when online,
and at enrollment. Register a key at least a day before the first event that uses
it, so that every scanner has it even if the venue has no connectivity.

The API key used here is itself a secret, with its own storage rules; it is not the
signing key and cannot create tickets.

## 4. Rotate

Routine replacement, for example yearly or when staff with access leave:

1. Create a new key pair.
2. Register the new public key. Several keys can be registered at once.
3. Wait until scanners have synced (a day is ample).
4. Switch your application to the new private key.
5. Keep the old public key registered until the last event with tickets signed by it
   is over, then ask the service to retire it.
6. Destroy the old private key.

Tickets signed with the old key keep working throughout.

## 5. If the private key may have leaked

1. Tell the verification service at once and ask it to **revoke** the key. From the
   scanners' next sync, every ticket signed with it is rejected — genuine ones too.
2. Create and register a new key pair.
3. Re-issue the affected tickets with the new key and send them to the holders.

Scanners that are offline keep accepting the old key until they sync, so act before
doors open if you can.

## 6. The API key

The API key is issued by the verification service, not created by you. It lets your
system register public keys and events, report and cancel tickets, and read
statistics. It cannot sign tickets.

- **Receiving it.** The service shows it once, when it is created, and keeps only a
  fingerprint: nobody can look it up later. Have it handed over through a channel
  meant for secrets — a shared password-manager entry, a one-time secret link, or
  read out on a call — and not by email, chat or a ticket system.
- **Storing it.** Like the private key: secret store or protected environment
  variable (`ETK_API_KEY`), never in the repository, a browser or logs.
- **One key per use.** Ask for separate keys for your ticketing system and for each
  person who signs in to the web management app. A single one can then be withdrawn
  without disturbing the rest.
- **If it may have leaked, or its user leaves.** Ask the service to revoke it and
  issue a new one. Revocation is immediate. Tickets already issued are not affected,
  because they depend on the signing key, not on the API key. Then review recent
  cancellations and newly registered public keys for anything you did not do.

## Quick reference

| Item | Where it lives | Who may see it |
|---|---|---|
| Private key | Your secret store | Your ticketing application only |
| Public key | Registered at the service; on scanners | Anyone |
| Key ID | In every ticket | Anyone |
| Organizer ID | Your configuration | Not secret |
| API key | Your secret store | Your ticketing application only |
