import QRCode from 'qrcode';

export interface QrOptions {
  /** Pixels per QR module for PNG output. Default 8. */
  scale?: number;
  /** Quiet zone in modules. Default 4, the minimum scanners expect. */
  margin?: number;
}

const base = (o: QrOptions) => ({ errorCorrectionLevel: 'M' as const, margin: o.margin ?? 4 });

export function qrSvg(token: string, options: QrOptions = {}): Promise<string> {
  return QRCode.toString(token, { ...base(options), type: 'svg' });
}

export async function qrPng(token: string, options: QrOptions = {}): Promise<Uint8Array> {
  return new Uint8Array(await QRCode.toBuffer(token, { ...base(options), type: 'png', scale: options.scale ?? 8 }));
}

/** QR version (1–40) the token needs; useful to check a ticket stays easy to scan. */
export function qrVersion(token: string, options: QrOptions = {}): number {
  return QRCode.create(token, base(options)).version;
}
