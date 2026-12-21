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
  return tOptional('errors.code.validation_failed') || 'Please correct the highlighted fields.';
}
