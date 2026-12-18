/**
 * PULSE EVENTS — HMAC-SHA256 QR Ticket Signer & Verifier
 * Предназначен для Code-ноды в n8n (Node.js 18+) и для стойки check-in.
 */

const crypto = require('crypto');

const ALLOWED_FORMATS = new Set(['Бизнес-форум', 'Гала-ужин', 'Корпоратив']);

const TIER_PRICES_RUB = {
  VIP: 35000,
  Business: 18000,
  Standard: 9500,
  Online: 4500,
};

/**
 * Нормализация телефона в формат E.164 (+7XXXXXXXXXX).
 */
function normalizePhone(rawPhone) {
  let digits = String(rawPhone || '').replace(/\D/g, '');
  if (digits.length === 11 && digits.startsWith('8')) {
    digits = '7' + digits.slice(1);
  }
  if (digits.length < 10 || digits.length > 15) {
    throw new Error('INVALID_PHONE: ожидается корректный номер телефона');
  }
  return `+${digits}`;
}

/**
 * Генерация читаемого ID билета формата PLS-XXXXXX.
 */
function generateTicketId() {
  return `PLS-${crypto.randomInt(100000, 999999)}`;
}

/**
 * Вычисление укороченной 16-символьной HMAC-SHA256 подписи в верхнем регистре.
 */
function computeSignature({ ticketId, phone, format, tierKey, issuedAt }, secret) {
  const canonical = `${ticketId}|${phone}|${format}|${tierKey}|${issuedAt}`;
  return crypto
    .createHmac('sha256', secret)
    .update(canonical)
    .digest('hex')
    .slice(0, 16)
    .toUpperCase();
}

/**
 * Выпуск подписанного QR-пропуска.
 */
function issueSignedPass(input, secret = process.env.PULSE_TICKET_SECRET || 'pulse_events_hmac_secret_2026') {
  const name = String(input.name || '').trim();
  if (name.length < 2) {
    throw new Error('INVALID_NAME: укажите имя гостя (от 2 символов)');
  }

  const phone = normalizePhone(input.phone);
  const format = ALLOWED_FORMATS.has(input.format) ? input.format : 'Бизнес-форум';
  const tier = String(input.tier || 'Business · 18 000 ₽').trim();
  const tierKey =
    Object.keys(TIER_PRICES_RUB).find((key) => tier.toLowerCase().includes(key.toLowerCase())) || 'Business';

  const ticketId = input.ticketId || generateTicketId();
  const issuedAt = input.issuedAt || Math.floor(Date.now() / 1000);
  const signature = computeSignature({ ticketId, phone, format, tierKey, issuedAt }, secret);
  const qrPayload = `PULSE|${ticketId}|${issuedAt}|${signature}`;
  const qrImageUrl = `https://api.qrserver.com/v1/create-qr-code/?size=360x360&margin=12&data=${encodeURIComponent(qrPayload)}`;

  return {
    ticketId,
    name,
    phone,
    format,
    tier,
    tierKey,
    amountRub: TIER_PRICES_RUB[tierKey],
    issuedAt,
    signature,
    qrPayload,
    qrImageUrl,
    status: 'confirmed',
    registeredAt: new Date(issuedAt * 1000).toISOString(),
  };
}

/**
 * Верификация QR-пропуска на входе с защитой от timing-атак.
 */
function verifySignedPass(qrPayload, guestRecord, secret = process.env.PULSE_TICKET_SECRET || 'pulse_events_hmac_secret_2026') {
  const parts = String(qrPayload || '').trim().split('|');
  if (parts.length !== 4 || parts[0] !== 'PULSE') {
    return { valid: false, reason: 'MALFORMED_PAYLOAD' };
  }

  const [, ticketId, issuedAtStr, providedSig] = parts;
  const issuedAt = Number(issuedAtStr);
  if (!Number.isFinite(issuedAt)) {
    return { valid: false, reason: 'INVALID_TIMESTAMP' };
  }

  const expectedSig = computeSignature(
    {
      ticketId,
      phone: normalizePhone(guestRecord.phone),
      format: guestRecord.format,
      tierKey: guestRecord.tierKey,
      issuedAt,
    },
    secret
  );

  const a = Buffer.from(providedSig, 'utf8');
  const b = Buffer.from(expectedSig, 'utf8');
  if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
    return { valid: false, reason: 'SIGNATURE_MISMATCH' };
  }

  return { valid: true, ticketId, issuedAt };
}

// Точка входа для n8n Code Node (если запущено внутри n8n)
if (typeof $input !== 'undefined') {
  const item = $input.first().json;
  const payload = item.body || item;
  const signed = issueSignedPass(payload);
  // eslint-disable-next-line no-undef
  return [{ json: { ...payload, ...signed } }];
}

module.exports = {
  normalizePhone,
  generateTicketId,
  computeSignature,
  issueSignedPass,
  verifySignedPass,
};
