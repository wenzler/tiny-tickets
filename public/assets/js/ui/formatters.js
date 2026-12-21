/**
 * Locale-aware number/money/unit formatters. API values stay raw; pages and
 * decoration descriptors format them at render time using Intl.
 */
const DEFAULT_LOCALE = 'en-GB';

const UNIT_SUFFIX = {
  minutes: 'min',
  hours: 'h',
  days: 'd',
};

export function formatNumber(value, { precision = 2, locale = DEFAULT_LOCALE } = {}) {
  if (value === null || value === undefined || value === '') return '—';
  const number = Number(value);
  if (!Number.isFinite(number)) return String(value);
  const maximumFractionDigits = Number.isInteger(precision) ? Math.max(0, precision) : 2;
  return new Intl.NumberFormat(locale, {
    minimumFractionDigits: 0,
    maximumFractionDigits,
  }).format(number);
}

export function formatMoney(amount, currency = 'EUR', { locale = DEFAULT_LOCALE, precision = null } = {}) {
  if (amount === null || amount === undefined || amount === '') return '—';
  const value = Number(amount);
  if (!Number.isFinite(value)) return `${currency || ''} ${String(amount)}`.trim();
  const digits = Number.isInteger(precision) ? precision : (Math.abs(value) >= 100 ? 0 : 2);
  const code = String(currency || 'EUR').toUpperCase();
  try {
    return new Intl.NumberFormat(locale, {
      style: 'currency',
      currency: code,
      minimumFractionDigits: 0,
      maximumFractionDigits: digits,
    }).format(value);
  } catch (error) {
    return `${code} ${formatNumber(value, { precision: digits, locale })}`;
  }
}

export function formatUnitValue(value, unit = 'count', { precision = null, locale = DEFAULT_LOCALE } = {}) {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value !== 'number') return String(value);
  const digits = Number.isInteger(precision) ? precision : (unit === 'percent' ? 1 : 2);
  if (unit === 'percent') {
    return `${formatNumber(value, { precision: digits, locale })}%`;
  }
  if (Object.prototype.hasOwnProperty.call(UNIT_SUFFIX, unit)) {
    return `${formatNumber(value, { precision: digits, locale })} ${UNIT_SUFFIX[unit]}`;
  }
  return formatNumber(value, { precision: digits, locale });
}

/** Day-month-year short date used in project/sales tables (plain text; callers escape). */
export function formatShortDate(value) {
  if (!value) return '—';
  const text = String(value);
  const match = text.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!match) return text;
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const monthIndex = Number(match[2]) - 1;
  return `${Number(match[3])} ${months[monthIndex] || match[2]} ${match[1]}`;
}

export function formatHours(hours) {
  const value = Number(hours) || 0;
  return `${Number.isInteger(value) ? value : value.toFixed(1)} h`;
}

/** Currency-code-prefixed fixed-decimal amount, e.g. "GBP 24,000.00". */
export function formatMoneyCode(amount, currency = '', { precision = 2, locale = DEFAULT_LOCALE } = {}) {
  if (amount === null || amount === undefined || amount === '') return '—';
  const number = Number(amount);
  if (!Number.isFinite(number)) return `${currency || ''} ${String(amount)}`.trim();
  const digits = Number.isInteger(precision) ? Math.max(0, precision) : 2;
  const formatted = new Intl.NumberFormat(locale, {
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(number);
  return `${String(currency || '').toUpperCase()} ${formatted}`.trim();
}

/** mm:ss countdown/clocks for stand-ups and ceremonies. */
export function formatClock(seconds) {
  const s = Math.max(0, Math.round(Number(seconds) || 0));
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

/** Human-readable SLA target from minutes, e.g. "1 h 30 min" or "45 min". */
export function formatTargetMinutes(minutes) {
  const m = Number(minutes) || 0;
  if (m >= 60) {
    const hours = Math.floor(m / 60);
    const mins = m % 60;
    return mins ? `${hours} h ${mins} min` : `${hours} h`;
  }
  return `${m} min`;
}

export function humanizeKey(key) {
  return String(key || '')
    .replace(/_/g, ' ')
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/^./, (c) => c.toUpperCase());
}

/** Short UTC date + HH:mm for audit/record headers. */
export function formatShortDateTimeUtc(value) {
  if (!value) return '—';
  const date = formatShortDate(value);
  const time = String(value).slice(11, 16);
  return time ? `${date} ${time} UTC` : date;
}

/** Compact UTC timestamp for privacy/audit summaries. */
export function formatDateTimeUtc(value) {
  if (!value) return '-';
  return `${String(value).slice(0, 16).replace('T', ' ')} UTC`;
}
