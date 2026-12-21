/**
 * Shared data-field i18n registry. Data layouts, forms, columns and view
 * rows refer to stable field names; translations live once under
 * `fields.<name>` instead of being repeated per form or page.
 */
import { t, tOptional } from '../i18n/messages.js';
import { humanizeId } from './meta.js';

export function fieldLabelKey(name) {
  const field = String(name ?? '').trim();
  return field ? `fields.${field}` : '';
}

export function fieldLabel(name, fallback = '') {
  const key = fieldLabelKey(name);
  if (key) {
    const translated = tOptional(key);
    if (translated !== null) return translated;
  }
  return fallback || humanizeId(name) || String(name ?? '');
}

export function fieldLabelOrName(field = {}, fallback = '') {
  if (field && typeof field === 'object') {
    if (field.labelMessageKey) return t(field.labelMessageKey);
    const shared = field.name ? tOptional(fieldLabelKey(field.name)) : null;
    if (shared !== null) return shared;
    return field.label || field.name || fallback;
  }
  return fieldLabel(field, fallback);
}
