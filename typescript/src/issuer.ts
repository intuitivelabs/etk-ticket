import { localSigner, type Signer } from './keys.ts';
import { qrPng, qrSvg, type QrOptions } from './qr.ts';
import { signTicket, type TicketPayload } from './token.ts';
import { eventIdFor, uuidV4 } from './uuid.ts';

export interface IssuerEvent {
  /** Your own event identifier, as registered with the verification service. */
  organizerEventId: string;
  title: string;
  startsAt: Date;
  /** When the event ends. Used for the default validity window. */
  endsAt: Date;
  /** Entry allowed from. Default: 6 hours before start. */
  validFrom?: Date;
  /** Entry allowed until. Default: 6 hours after end. */
  validUntil?: Date;
}

export interface IssueOptions {
  seating?: string;
  category?: string;
  /** Ticket holder's name, shown to door staff. Optional; see the privacy note in the README. */
  holder?: string;
  /** Supply your own ticket UUID; otherwise a random one is generated. */
  ticketId?: string;
}

export interface IssuedTicket {
  ticketId: string;
  eventId: string;
  /** Text content of the QR code. */
  token: string;
  svg(options?: QrOptions): Promise<string>;
  png(options?: QrOptions): Promise<Uint8Array>;
}

const secs = (d: Date): number => Math.floor(d.getTime() / 1000);
const HOURS_6 = 6 * 3600;

/**
 * Issues tickets on the organizer's own system, without calling the verification
 * service. The matching public key must be registered with the service once, so
 * that scanners trust tickets signed here.
 */
export class TicketIssuer {
  #organizerId: string;
  #signer: Signer;
  private constructor(organizerId: string, signer: Signer) {
    this.#organizerId = organizerId;
    this.#signer = signer;
  }

  /** @param privateKey base64url private key from `generateKeyPair()`, or any `Signer`. */
  static async create(opts: { organizerId: string; privateKey: string | Signer }): Promise<TicketIssuer> {
    const signer = typeof opts.privateKey === 'string' ? await localSigner(opts.privateKey) : opts.privateKey;
    return new TicketIssuer(opts.organizerId, signer);
  }

  eventId(organizerEventId: string): Promise<string> {
    return eventIdFor(this.#organizerId, organizerEventId);
  }

  async issue(event: IssuerEvent, options: IssueOptions = {}): Promise<IssuedTicket> {
    const payload: TicketPayload = {
      ticketId: options.ticketId ?? uuidV4(),
      eventId: await this.eventId(event.organizerEventId),
      organizerEventId: event.organizerEventId,
      title: event.title,
      startsAt: secs(event.startsAt),
      validFrom: event.validFrom ? secs(event.validFrom) : secs(event.startsAt) - HOURS_6,
      validUntil: event.validUntil ? secs(event.validUntil) : secs(event.endsAt) + HOURS_6,
      seating: options.seating,
      category: options.category,
      holder: options.holder,
    };
    const token = await signTicket(payload, this.#signer);
    return {
      ticketId: payload.ticketId,
      eventId: payload.eventId,
      token,
      svg: (o) => qrSvg(token, o),
      png: (o) => qrPng(token, o),
    };
  }
}
