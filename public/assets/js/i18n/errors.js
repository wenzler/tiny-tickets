/**
 * Client-side localization for API error envelopes.
 *
 * The API keeps a stable `error.code` plus structured details and a fallback
 * English message. Known codes resolve through the browser message catalogs;
 * unknown/specific codes keep the server fallback so no information is lost.
 */
import { tOptional } from './messages.js';

export function localizeApiError(error) {
  const code = error && typeof error === 'object'
    ? (error.code || (error.error && error.error.code) || '')
    : '';
  const fallback = error && typeof error === 'object'
    ? String(error.message || (error.error && error.error.message) || '')
    : String(error || '');
  if (!code) return fallback;
  const details = error && typeof error === 'object' ? (error.details || (error.error && error.error.details) || {}) : {};
  const params = details && typeof details.params === 'object' && details.params !== null ? details.params : {};
  const localized = tOptional(`errors.code.${code}`, params);
  return localized === null ? fallback : localized;
}

export function localizedValidationSummary() {
  return tOptional('errors.code.validation_failed') || tOptional('ui.formRenderer.validationSummary') || 'Please correct the highlighted fields.';
}

export function localizeFieldErrors(fields, fieldErrors) {
  if (!fields || typeof fields !== 'object') return fields;
  const specs = fieldErrors && typeof fieldErrors === 'object' ? fieldErrors : {};
  const localized = {};
  for (const [field, fallback] of Object.entries(fields)) {
    const spec = specs[field];
    const translated = spec && spec.code
      ? tOptional(String(spec.code), spec.params && typeof spec.params === 'object' ? spec.params : {})
      : null;
    localized[field] = translated === null ? fallback : translated;
  }
  return localized;
}
