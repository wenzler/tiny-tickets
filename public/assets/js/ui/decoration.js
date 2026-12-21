/**
 * Value/object decoration layer.
 *
 * Pages and table columns describe what a value means (badge, chip, date,
 * money, unit, domain status) instead of building Bootstrap markup inline.
 * Domain decorators return small descriptors; this module renders descriptors
 * through the shared templates/components and escapes all plain text.
 */
import { escapeHtml, formatDate, formatDateTime, relativeTime } from '../core/dom.js';
import { store } from '../core/store.js';
import { renderBadge, renderChip, renderEmptyState, renderInfoRow, renderRowActions } from './components.js';
import { formatMoney, formatNumber, formatUnitValue } from './formatters.js';
import { DECORATORS } from './decorators/index.js';
import { t } from '../i18n/messages.js';

function rowField(row, field, fallback = undefined) {
  if (!field || !row || typeof row !== 'object') return fallback;
  return Object.prototype.hasOwnProperty.call(row, field) ? row[field] : fallback;
}

const BUILT_IN_RENDERERS = {
  text(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const empty = options.empty ?? '—';
    return { kind: 'text', text: raw === null || raw === undefined || raw === '' ? empty : raw };
  },
  badge(value, row, options = {}) {
    const rawLabel = options.labelField ? rowField(row, options.labelField) : (options.label !== undefined ? options.label : value);
    const rawTone = options.toneField ? rowField(row, options.toneField, options.tone) : options.tone;
    const rawIcon = options.iconField ? rowField(row, options.iconField, options.icon) : options.icon;
    return {
      kind: 'badge',
      label: rawLabel === null || rawLabel === undefined ? (options.empty ?? '') : rawLabel,
      tone: rawTone || 'secondary',
      icon: rawIcon || null,
      className: options.className || '',
    };
  },
  chip(value, row, options = {}) {
    const rawLabel = options.labelField ? rowField(row, options.labelField) : (options.label !== undefined ? options.label : value);
    const rawTone = options.toneField ? rowField(row, options.toneField, options.tone) : options.tone;
    const rawIcon = options.iconField ? rowField(row, options.iconField, options.icon) : options.icon;
    return {
      kind: 'chip',
      label: rawLabel === null || rawLabel === undefined ? (options.empty ?? '') : rawLabel,
      tone: rawTone || null,
      icon: rawIcon || null,
      className: options.className || '',
    };
  },
  date(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    if (!raw) return { kind: 'text', text: options.empty ?? '—' };
    const tz = options.timezone || store.timezone();
    return { kind: 'text', text: options.dateOnly ? formatDate(raw, tz) : formatDateTime(raw, tz) };
  },
  relativeTime(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    if (!raw) return { kind: 'text', text: options.empty ?? '—' };
    const tz = options.timezone || store.timezone();
    return { kind: 'text', text: relativeTime(raw, store.nowMs(), tz) };
  },
  money(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const currency = options.currencyField ? rowField(row, options.currencyField) : options.currency;
    return { kind: 'text', text: formatMoney(raw, currency || 'EUR', { precision: options.precision ?? null }) };
  },
  number(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    return { kind: 'text', text: formatNumber(raw, { precision: options.precision ?? 2 }) };
  },
  unit(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const unit = options.unitField ? rowField(row, options.unitField, options.unit) : options.unit;
    return { kind: 'text', text: formatUnitValue(raw, unit || 'count', { precision: options.precision ?? null }) };
  },
  mono(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    return { kind: 'html', html: `<span class="tt-mono">${escapeHtml(raw ?? options.empty ?? '')}</span>` };
  },
  muted(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    if (raw === null || raw === undefined || raw === '') return { kind: 'html', html: `<span class="text-body-secondary">${escapeHtml(options.empty ?? '—')}</span>` };
    return { kind: 'html', html: `<span class="text-body-secondary">${escapeHtml(raw)}</span>` };
  },
  textMain(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const rawClass = options.bold ? 'fw-semibold ' : 'fw-normal ';
    return { kind: 'html', html: `<span class="tt-cell-main ${rawClass}${escapeHtml(options.className || '')}">${escapeHtml(raw ?? options.empty ?? '')}</span>` };
  },
  codePill(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const prefix = options.prefix ?? '';
    return { kind: 'html', html: `<span class="tt-code-pill">${escapeHtml(prefix)}${escapeHtml(raw ?? '')}</span>` };
  },
  mainSub(value, row, options = {}) {
    const main = options.mainField ? rowField(row, options.mainField, value) : (options.field ? rowField(row, options.field, value) : value);
    const sub = options.subField ? rowField(row, options.subField, options.subFallback ?? '') : (options.sub ?? '');
    const mainClass = options.bold ? 'tt-cell-main fw-semibold' : 'tt-cell-main';
    return { kind: 'html', html: `<span class="${mainClass}">${escapeHtml(main ?? options.empty ?? '')}</span><span class="tt-cell-sub">${escapeHtml(sub ?? '')}</span>` };
  },
  booleanBadge(value, row, options = {}) {
    const raw = options.field ? rowField(row, options.field, value) : value;
    const truthy = Boolean(raw);
    const label = truthy ? (options.trueLabel ?? t('ui.decoration.yes')) : (options.falseLabel ?? t('ui.decoration.no'));
    const tone = truthy ? (options.trueTone ?? 'success') : (options.falseTone ?? 'secondary');
    const icon = truthy ? (options.trueIcon ?? 'bi-check-circle') : (options.falseIcon ?? 'bi-slash-circle');
    return { kind: 'badge', label, tone, icon };
  },
};

const rendererRegistry = new Map();

/** Register a named cell renderer (value,row,options,column) => descriptor. */
export function registerCellRenderer(name, renderer) {
  if (typeof renderer === 'function') rendererRegistry.set(String(name), renderer);
}

export function resolveCellRenderer(renderer) {
  if (typeof renderer === 'function') return renderer;
  if (typeof renderer !== 'string') return null;
  if (rendererRegistry.has(renderer)) return rendererRegistry.get(renderer);
  if (Object.prototype.hasOwnProperty.call(DECORATORS, renderer)) return DECORATORS[renderer];
  if (Object.prototype.hasOwnProperty.call(BUILT_IN_RENDERERS, renderer)) return BUILT_IN_RENDERERS[renderer];
  return null;
}

/** Render a descriptor (or array of descriptors) to escaped HTML. */
export function renderDecoration(descriptor) {
  if (descriptor === null || descriptor === undefined) return '';
  if (Array.isArray(descriptor)) return descriptor.map(renderDecoration).join('');
  if (typeof descriptor === 'string') return escapeHtml(descriptor);
  if (typeof descriptor !== 'object') return escapeHtml(descriptor);
  switch (descriptor.kind) {
    case 'badge':
      return renderBadge(descriptor);
    case 'chip':
      return renderChip(descriptor);
    case 'empty':
      return renderEmptyState(descriptor);
    case 'infoRow':
      return renderInfoRow(descriptor);
    case 'rowActions':
      return renderRowActions(descriptor.actionsHtml ?? '');
    case 'html':
      return String(descriptor.html ?? '');
    case 'text':
      return escapeHtml(descriptor.text ?? '');
    case 'stack':
      return (descriptor.parts || []).map(renderDecoration).join('');
    default:
      if (descriptor.label !== undefined) return renderBadge(descriptor);
      return '';
  }
}

/**
 * Build a bootstrap-table formatter from a declarative column `cell` config.
 * Supported shapes:
 *   cell: 'incident.status'
 *   cell: { renderer: 'incident.status' }
 *   cell: { renderer: 'badge', label: 'Active', tone: 'success', icon: 'bi-check2' }
 *   cell: { renderer: (value, row, options) => descriptor }
 */
export function createCellFormatter(column) {
  const cell = column?.cell;
  if (!cell) return null;
  const options = cell && typeof cell === 'object' && !Array.isArray(cell) ? cell : {};
  const rendererName = typeof cell === 'string' ? cell : options.renderer;
  const renderer = resolveCellRenderer(rendererName);
  if (!renderer) return null;
  return (value, row, col) => renderDecoration(renderer(value, row, options, col || column));
}
