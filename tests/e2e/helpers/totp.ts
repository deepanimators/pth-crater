import { createHmac } from 'crypto'

const ALPHA = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
export function base32Decode(s: string): Buffer {
  let bits = ''
  for (const c of s.replace(/=+$/, '').toUpperCase()) bits += ALPHA.indexOf(c).toString(2).padStart(5, '0')
  const out: number[] = []
  for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2))
  return Buffer.from(out)
}
/** RFC 6238 TOTP (SHA1, 6 digits, 30s). `offsetSteps` lets a caller use the next window to dodge replay protection. */
export function totp(secret: string, offsetSteps = 0, time = Date.now()): string {
  const step = Math.floor(time / 30000) + offsetSteps
  const buf = Buffer.alloc(8)
  buf.writeBigUInt64BE(BigInt(step))
  const h = createHmac('sha1', base32Decode(secret)).update(buf).digest()
  const o = h[h.length - 1] & 0xf
  const code = (((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3]) % 1_000_000
  return String(code).padStart(6, '0')
}
