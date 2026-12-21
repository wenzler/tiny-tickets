/**
 * Shared data-field label helper. Form definitions carry localized label
 * blocks directly in their data structure; this helper resolves them and
 * humanises an unmatched data field name.
 */
import { localizedText } from './i18n-text.js';
import { humanizeId } from './meta.js';

export function fieldLabel(name, fallback = '') {
  return fallback || localizedText(name, '') || humanizeId(name);
}

export function fieldLabelOrName(field = {}, fallback = '') {
  if (field && typeof field === 'object') {
    const label = localizedText(field.label, '');
    if (label) return label;
    return field.name || fallback;
  }
  return fieldLabel(field, fallback);
}
