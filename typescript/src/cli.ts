#!/usr/bin/env node
// Command-line helper: etk keygen | etk sign <ticket.json> | etk decode <token>
import { readFileSync, writeFileSync } from 'node:fs';
import { decodeTicket, fromBase64Url, generateKeyPair, qrPng, qrSvg, TicketIssuer, verifyTicket } from './index.ts';

const [cmd, ...args] = process.argv.slice(2);
const flag = (name: string): string | undefined => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 ? args[i + 1] : undefined;
};

async function main(): Promise<void> {
  if (cmd === 'keygen') {
    const kp = await generateKeyPair();
    console.log(JSON.stringify(kp, null, 2));
    console.error('\nKeep privateKey secret. Register publicKey with the verification service.');
  } else if (cmd === 'sign') {
    // ticket.json: { organizerId, event: { organizerEventId, title, startsAt, endsAt }, seating?, category?, holder? }
    const key = process.env.ETK_PRIVATE_KEY;
    if (!key) throw new Error('set ETK_PRIVATE_KEY to your private key');
    const spec = JSON.parse(readFileSync(args[0]!, 'utf8'));
    const issuer = await TicketIssuer.create({ organizerId: spec.organizerId, privateKey: key });
    const t = await issuer.issue(
      { ...spec.event, startsAt: new Date(spec.event.startsAt), endsAt: new Date(spec.event.endsAt) },
      { seating: spec.seating, category: spec.category, holder: spec.holder },
    );
    const out = flag('out');
    if (out?.endsWith('.png')) writeFileSync(out, await qrPng(t.token));
    else if (out) writeFileSync(out, await qrSvg(t.token));
    console.log(JSON.stringify({ ticketId: t.ticketId, eventId: t.eventId, token: t.token }, null, 2));
  } else if (cmd === 'decode') {
    const token = args[0]!;
    const pub = flag('public-key');
    const d = decodeTicket(token);
    let signature = 'not checked (pass --public-key)';
    if (pub) signature = (await verifyTicket(token, () => fromBase64Url(pub))).ok ? 'valid' : 'INVALID';
    console.log(JSON.stringify({ kid: d.kid, signature, payload: d.payload }, null, 2));
  } else {
    console.error('usage: etk keygen | etk sign <ticket.json> [--out qr.svg|qr.png] | etk decode <token> [--public-key <key>]');
    process.exit(2);
  }
}
main().catch((e) => { console.error(String(e.message ?? e)); process.exit(1); });
