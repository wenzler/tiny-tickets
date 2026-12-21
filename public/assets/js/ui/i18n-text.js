/**
 * Localized text blocks live in the data structure they describe (forms,
 * config). A localized text block is a plain object with `en` plus any
 * translated locale codes; plain strings are literal data (technical terms,
 * codes, user data) and are returned unchanged.
 */
import { getLocale } from '../i18n/messages.js';

export const SUPPORTED_LOCALES = ['en', 'de', 'ru'];

export function isLocalizedText(value) {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return false;
  if (typeof value.en !== 'string') return false;
  return Object.keys(value).some((key) => SUPPORTED_LOCALES.includes(key));
}

/** Pick the active locale from a localized text block, falling back to English. */
export function localizedText(value, fallback = '') {
  if (isLocalizedText(value)) {
    const locale = getLocale();
    const candidate = value[locale];
    if (typeof candidate === 'string' && candidate.trim() !== '') return candidate;
    return value.en;
  }
  if (value === null || value === undefined) return fallback;
  return String(value);
}
