/**
 * Shared presentational components built on static HTML templates. Each
 * function returns escaped HTML (strings) for easy composition with pages and
 * bootstrap-table cells; templates escape text through the DOM textContent.
 */
import { renderTemplateHtml, hasTemplate } from './view.js';

const SAFE_TONE = /^[a-z0-9_-]+$/;
const SAFE_ICON = /^bi-[a-z0-9-]+$/;

function escape(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function normalizeTone(tone, fallback = 'secondary') {
  const value = String(tone ?? '').trim().toLowerCase();
  return SAFE_TONE.test(value) ? value : fallback;
}

export function normalizeIcon(icon) {
  const value = String(icon ?? '').trim();
  return SAFE_ICON.test(value) ? value : null;
}

function classNames(...values) {
  return values
    .flatMap((value) => String(value ?? '').split(/\s+/))
    .filter((token) => /^[a-zA-Z0-9_-]+$/.test(token))
    .join(' ');
}

export function renderBadge({ label = '', tone = 'secondary', icon = null, className = '' } = {}) {
  const safeTone = normalizeTone(tone);
  const safeIcon = normalizeIcon(icon);
  const rootClass = classNames(`tt-badge--${safeTone}`, className);
  const iconClass = safeIcon ? classNames(safeIcon, 'me-1') : '';
  const html = renderTemplateHtml('tt-badge', {
    label: label === null || label === undefined ? '' : label,
    rootClass,
    icon: safeIcon,
    iconClass,
  });
  if (html !== null) return html;
  return `<span class="${classNames('badge rounded-pill tt-badge', rootClass)}">${safeIcon ? `<i class="bi ${iconClass}" aria-hidden="true"></i>` : ''}${escape(label)}</span>`;
}

export function renderChip({ label = '', tone = null, icon = null, className = '' } = {}) {
  const safeTone = tone ? normalizeTone(tone, null) : null;
  const safeIcon = normalizeIcon(icon);
  const rootClass = classNames(safeTone ? `tt-chip--${safeTone}` : '', className);
  const iconClass = safeIcon || '';
  const html = renderTemplateHtml('tt-chip', {
    label: label === null || label === undefined ? '' : label,
    rootClass,
    icon: safeIcon,
    iconClass,
  });
  if (html !== null) return html;
  return `<span class="${classNames('tt-chip', rootClass)}">${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}<span>${escape(label)}</span></span>`;
}

export function renderEmptyState({ icon = 'bi-inbox', title = '', message = '', className = '' } = {}) {
  const safeIcon = normalizeIcon(icon) || 'bi-inbox';
  const rootClass = classNames(className);
  const iconClass = classNames(safeIcon, 'fs-2 d-block mb-2');
  const html = renderTemplateHtml('tt-empty-state', {
    title: title === null || title === undefined ? '' : title,
    message: message === null || message === undefined ? '' : message,
    rootClass,
    iconClass,
  });
  if (html !== null) return html;
  return `<div class="${classNames('tt-empty text-center py-4', rootClass)}"><i class="bi ${escape(iconClass)}" aria-hidden="true"></i><div class="fw-semibold text-body mb-1">${escape(title)}</div>${message ? `<div class="small">${escape(message)}</div>` : ''}</div>`;
}

export function renderInfoRow({ label = '', valueHtml = '', muted = false } = {}) {
  const valueClass = muted ? 'fw-normal text-body-secondary' : '';
  const html = renderTemplateHtml('tt-info-row', {
    label: label === null || label === undefined ? '' : label,
    valueClass,
    value: valueHtml,
  });
  if (html !== null) return html;
  return `<div class="tt-info-row"><dt>${escape(label)}</dt><dd${valueClass ? ` class="${valueClass}"` : ''}>${valueHtml ?? ''}</dd></div>`;
}

export function renderRowActions(actionsHtml = '') {
  const html = renderTemplateHtml('tt-row-actions', { actions: actionsHtml });
  if (html !== null) return html;
  return `<span class="tt-row-actions">${actionsHtml ?? ''}</span>`;
}

export function renderStatCard({ label = '', value = '', hint = '', tone = 'primary', icon = null, className = '', columnClass = '' } = {}) {
  const safeTone = normalizeTone(tone, 'primary');
  const safeIcon = normalizeIcon(icon);
  const toneClass = classNames(`tt-stat-${safeTone}`, className);
  const iconClass = safeIcon || '';
  const card = renderTemplateHtml('tt-stat-card', {
    label: label === null || label === undefined ? '' : label,
    value: value === null || value === undefined ? '' : value,
    hint: hint === null || hint === undefined ? '' : hint,
    toneClass,
    icon: safeIcon,
    iconClass,
  }) ?? `<div class="${classNames('tt-card tt-stat-card', toneClass)}"><div class="tt-stat-top"><span class="tt-stat-icon"><i class="bi ${escape(iconClass)}" aria-hidden="true"></i></span><span class="tt-stat-label">${escape(label)}</span></div><div class="tt-stat-value">${escape(value)}</div>${hint ? `<div class="tt-stat-hint">${escape(hint)}</div>` : ''}</div>`;
  const column = classNames(columnClass);
  return column ? `<div class="${column}">${card}</div>` : card;
}

/** Positional helper for detail info rows; delegates to the shared template. */
export function infoRow(label, valueHtml, muted = false) {
  return renderInfoRow({ label, valueHtml, muted });
}

export function templatesAvailable() {
  return hasTemplate('tt-badge');
}
