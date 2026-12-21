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

export function badgeDescriptor({ label = '', labelKey = null, tone = 'secondary', icon = null, className = '' } = {}) {
  return { kind: 'badge', label, labelKey, tone, icon, className };
}

export function chipDescriptor({ label = '', labelKey = null, tone = null, icon = null, className = '' } = {}) {
  return { kind: 'chip', label, labelKey, tone, icon, className };
}

/**
 * Build a badge descriptor from metadata first, then API label fields as a
 * fallback. `prefix` is e.g. status/type/risk; row fields are `${prefix}Label`,
 * `${prefix}Color`, `${prefix}Icon`; metadata fields are label/color/icon.
 */
export function catalogOrRowBadge(row, { listName, id, fallbackLabel = '', fallbackTone = 'secondary', fallbackIcon = null, prefix = '', labelKeyPrefix = null } = {}) {
  const entry = id !== undefined && id !== null ? catalogEntry(listName, id) : null;
  const label = entry?.label ?? (prefix && row ? row[`${prefix}Label`] : null) ?? row?.label ?? fallbackLabel ?? (id ? humanize(id) : '');
  const tone = entry?.color ?? (prefix && row ? row[`${prefix}Color`] : null) ?? row?.color ?? fallbackTone;
  const icon = entry?.icon ?? (prefix && row ? row[`${prefix}Icon`] : null) ?? row?.icon ?? fallbackIcon;
  const labelKey = labelKeyPrefix && id !== undefined && id !== null ? `${labelKeyPrefix}.${id}` : null;
  return badgeDescriptor({ label, labelKey, tone, icon });
}
