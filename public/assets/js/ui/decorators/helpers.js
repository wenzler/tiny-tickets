/**
 * Helpers shared by domain decoration modules. Decorators return plain
 * presentation descriptors (kind/label/tone/icon) built from stable IDs and
 * raw row data — never HTML.
 */
import { store } from '../../core/store.js';

export function humanize(value) {
  const text = String(value ?? '').replace(/_/g, ' ').trim();
  if (!text) return '';
  return text.replace(/\b\w/g, (letter) => letter.toUpperCase());
}

export function catalogEntry(listName, id) {
  const list = store.state.meta && Array.isArray(store.state.meta[listName]) ? store.state.meta[listName] : [];
  return list.find((item) => String(item.id ?? item.value) === String(id)) || null;
}

export function badgeDescriptor({ label = '', tone = 'secondary', icon = null, className = '' } = {}) {
  return { kind: 'badge', label, tone, icon, className };
}

export function chipDescriptor({ label = '', tone = null, icon = null, className = '' } = {}) {
  return { kind: 'chip', label, tone, icon, className };
}

/**
 * Build a badge descriptor from metadata first, then API label fields as a
 * fallback. `prefix` is e.g. status/type/risk; row fields are `${prefix}Label`,
 * `${prefix}Color`, `${prefix}Icon`; metadata fields are label/color/icon.
 */
export function catalogOrRowBadge(row, { listName, id, fallbackLabel = '', fallbackTone = 'secondary', fallbackIcon = null, prefix = '' } = {}) {
  const entry = id !== undefined && id !== null ? catalogEntry(listName, id) : null;
  const label = entry?.label ?? (prefix && row ? row[`${prefix}Label`] : null) ?? row?.label ?? fallbackLabel ?? (id ? humanize(id) : '');
  const tone = entry?.color ?? (prefix && row ? row[`${prefix}Color`] : null) ?? row?.color ?? fallbackTone;
  const icon = entry?.icon ?? (prefix && row ? row[`${prefix}Icon`] : null) ?? row?.icon ?? fallbackIcon;
  return badgeDescriptor({ label, tone, icon });
}
