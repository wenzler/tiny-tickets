/**
 * Static, browser-side message catalog runtime.
 *
 * UI code refers to stable message keys; catalogs are ordinary static ES
 * modules loaded lazily and cached by the browser. English is the fallback
 * catalog. There is no locale API and no server-side translation call.
 */
export const SUPPORTED_LOCALES = [
  { id: 'en', label: 'English' },
  { id: 'de', label: 'Deutsch' },
  { id: 'ru', label: 'Русский' },
];
export const LOCALE_STORAGE_KEY = 'tiny-tickets-locale';
const SUPPORTED_IDS = SUPPORTED_LOCALES.map((entry) => entry.id);
const catalogs = new Map();
const listeners = new Set();
let currentLocale = 'en';
let initPromise = null;

function normalizeLocale(value) {
  const raw = String(value || '').trim().toLowerCase();
  if (!raw) return '';
  const base = raw.split(/[-_]/)[0];
  return SUPPORTED_IDS.includes(base) ? base : '';
}

export function registerCatalog(locale, catalog) {
  const id = normalizeLocale(locale) || 'en';
  catalogs.set(id, catalog && typeof catalog === 'object' ? { ...catalog } : {});
}

export function hasCatalog(locale) {
  return catalogs.has(normalizeLocale(locale));
}

export function getLocale() {
  return currentLocale;
}

export function subscribeLocale(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function interpolate(template, params = {}) {
  return String(template).replace(/\{([a-zA-Z0-9_]+)\}/g, (match, key) => (
    Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : match
  ));
}

/** Translate a stable message key with optional {placeholder} params. */
export function t(key, params = {}) {
  const messageKey = String(key ?? '');
  if (!messageKey) return '';
  const active = catalogs.get(currentLocale);
  const fallback = catalogs.get('en');
  const activeValue = active && Object.prototype.hasOwnProperty.call(active, messageKey) ? active[messageKey] : '';
  const template = typeof activeValue === 'string' && activeValue.trim() !== ''
    ? activeValue
    : (fallback && Object.prototype.hasOwnProperty.call(fallback, messageKey) ? fallback[messageKey] : messageKey);
  return interpolate(template, params);
}

/** Translate only when the key exists in the active or English catalog. */
/** Translate a plural message using `<key>.one|few|many|other` catalog entries. */
export function tp(key, count, params = {}) {
  const number = Number(count) || 0;
  let category = 'other';
  try {
    category = new Intl.PluralRules(currentLocale).select(number);
  } catch (error) {
    category = number === 1 ? 'one' : 'other';
  }
  const candidates = [`${key}.${category}`, `${key}.other`, key];
  for (const candidate of candidates) {
    const value = tOptional(candidate, { ...params, count });
    if (value !== null) return value;
  }
  return String(key);
}

export function tOptional(key, params = {}) {
  const messageKey = String(key ?? '');
  if (!messageKey) return null;
  const active = catalogs.get(currentLocale);
  const fallback = catalogs.get('en');
  if (active && Object.prototype.hasOwnProperty.call(active, messageKey) && String(active[messageKey] ?? '').trim() !== '') return interpolate(active[messageKey], params);
  if (fallback && Object.prototype.hasOwnProperty.call(fallback, messageKey)) return interpolate(fallback[messageKey], params);
  return null;
}

export async function loadCatalog(locale) {
  const id = normalizeLocale(locale) || 'en';
  if (!catalogs.has(id)) {
    const module = await import(`./locales/${id}.js`);
    registerCatalog(id, module.default);
  }
  return catalogs.get(id);
}

export function detectLocale() {
  try {
    const url = new URL(window.location.href);
    const queryLocale = normalizeLocale(url.searchParams.get('lang'));
    if (queryLocale) return queryLocale;
  } catch (error) {
    /* ignore malformed URLs */
  }
  try {
    const saved = normalizeLocale(window.localStorage.getItem(LOCALE_STORAGE_KEY));
    if (saved) return saved;
  } catch (error) {
    /* storage may be unavailable */
  }
  const languages = Array.isArray(navigator.languages) && navigator.languages.length
    ? navigator.languages
    : [navigator.language];
  for (const language of languages) {
    const match = normalizeLocale(language);
    if (match) return match;
  }
  return 'en';
}

export function setLocale(locale, { persist = true } = {}) {
  const id = normalizeLocale(locale) || 'en';
  currentLocale = id;
  if (typeof document !== 'undefined') document.documentElement.lang = id;
  if (persist && typeof window !== 'undefined') {
    try {
      window.localStorage.setItem(LOCALE_STORAGE_KEY, id);
    } catch (error) {
      /* storage may be unavailable */
    }
  }
  listeners.forEach((listener) => {
    try { listener(id); } catch (error) { console.error('Locale listener failed', error); }
  });
  return id;
}

/** Load English plus the detected/saved locale before first render. */
export async function initI18n() {
  if (initPromise) return initPromise;
  initPromise = (async () => {
    await loadCatalog('en');
    const locale = detectLocale();
    if (locale !== 'en') await loadCatalog(locale);
    setLocale(locale, { persist: false });
    return locale;
  })();
  return initPromise;
}

export function resetI18nForTests() {
  initPromise = null;
  currentLocale = 'en';
}
