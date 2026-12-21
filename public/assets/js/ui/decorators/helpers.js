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
 * Build a badge descriptor from metadata entries only. Rows carry stable
 * identifiers/codes; labels, tones and icons come from the metadata bundle or
 * the domain decorator fallback catalog.
 */
export function catalogOrRowBadge(row, { listName, id, fallbackLabel = '', fallbackTone = 'secondary', fallbackIcon = null, labelKeyPrefix = null } = {}) {
  const entry = id !== undefined && id !== null ? catalogEntry(listName, id) : null;
  const label = entry?.label ?? fallbackLabel ?? (id ? humanize(id) : '');
  const tone = entry?.color ?? fallbackTone;
  const icon = entry?.icon ?? fallbackIcon;
  const labelKey = labelKeyPrefix && id !== undefined && id !== null ? `${labelKeyPrefix}.${id}` : null;
  return badgeDescriptor({ label, labelKey, tone, icon });
}
