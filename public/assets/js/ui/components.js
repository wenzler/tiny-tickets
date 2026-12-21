/**
 * Shared presentational components built on static HTML templates. Each
 * function returns escaped HTML (strings) for easy composition with pages and
 * bootstrap-table cells; templates escape text through the DOM textContent.
 */
import { renderTemplateHtml, hasTemplate } from './view.js';
import { t, tOptional } from '../i18n/messages.js';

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

function resolveLabel(label, labelKey) {
  if (labelKey) {
    const translated = tOptional(labelKey);
    if (translated !== null) return translated;
  }
  if ((label === null || label === undefined || label === '') && labelKey) return t(labelKey);
  return label;
}

export function renderBadge({ label = '', labelKey = null, tone = 'secondary', icon = null, className = '' } = {}) {
  label = resolveLabel(label, labelKey);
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

export function renderChip({ label = '', labelKey = null, tone = null, icon = null, className = '', contentHtml = '', title = '', dataAttrs = {} } = {}) {
  label = resolveLabel(label, labelKey);
  const safeTone = tone ? normalizeTone(tone, null) : null;
  const safeIcon = normalizeIcon(icon);
  const rootClass = classNames(safeTone ? `tt-chip--${safeTone}` : '', className);
  const iconClass = safeIcon || '';
  const html = renderTemplateHtml('tt-chip', {
    label: label === null || label === undefined ? '' : label,
    contentHtml,
    title,
    dataAttrs,
    rootClass,
    icon: safeIcon,
    iconClass,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {}).filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name)).map(([name, value]) => ` ${name}="${escape(value)}"`).join('');
  return `<span class="${classNames('tt-chip', rootClass)}"${title ? ` title="${escape(title)}"` : ''}${extra}>${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}<span>${label ? escape(label) : contentHtml}</span></span>`;
}

export function renderLinkChip({ href = '', label = '', labelKey = null, tone = null, icon = null, className = '', contentHtml = '', title = '', dataAttrs = {} } = {}) {
  label = resolveLabel(label, labelKey);
  const safeTone = tone ? normalizeTone(tone, null) : null;
  const safeIcon = normalizeIcon(icon);
  const rootClass = classNames(safeTone ? `tt-chip--${safeTone}` : '', className);
  const iconClass = safeIcon || '';
  const html = renderTemplateHtml('tt-link-chip', {
    href,
    label: label === null || label === undefined ? '' : label,
    contentHtml,
    title,
    dataAttrs,
    rootClass,
    icon: safeIcon,
    iconClass,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {}).filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name)).map(([name, value]) => ` ${name}="${escape(value)}"`).join('');
  return `<a class="${classNames('tt-chip text-decoration-none', rootClass)}" href="${escape(href)}"${title ? ` title="${escape(title)}"` : ''}${extra}>${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}${label ? escape(label) : contentHtml}</a>`;
}

export function renderEmptyState({ icon = 'bi-inbox', title = '', titleKey = null, message = '', messageKey = null, contentHtml = '', actionsHtml = '', className = '', dataAttrs = {} } = {}) {
  title = resolveLabel(title, titleKey);
  message = resolveLabel(message, messageKey);
  const safeIcon = normalizeIcon(icon) || 'bi-inbox';
  const rootClass = classNames(className);
  const iconClass = classNames(safeIcon, 'fs-2 d-block mb-2');
  const html = renderTemplateHtml('tt-empty-state', {
    title: title === null || title === undefined ? '' : title,
    message: message === null || message === undefined ? '' : message,
    rootClass,
    iconClass,
    contentHtml,
    actions: actionsHtml,
    dataAttrs,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {})
    .filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name))
    .map(([name, value]) => ` ${name}="${escape(value)}"`)
    .join('');
  return `<div class="${classNames('tt-empty text-center py-4', rootClass)}"${extra}><i class="bi ${escape(iconClass)}" aria-hidden="true"></i>${title ? `<div class="fw-semibold text-body mb-1">${escape(title)}</div>` : ''}${message ? `<div class="small">${escape(message)}</div>` : ''}${contentHtml || ''}${actionsHtml ? `<div class="mt-3">${actionsHtml}</div>` : ''}</div>`;
}

export function renderInfoRow({ label = '', labelKey = null, valueHtml = '', muted = false } = {}) {
  label = resolveLabel(label, labelKey);
  const valueClass = muted ? 'fw-normal text-body-secondary' : '';
  const html = renderTemplateHtml('tt-info-row', {
    label: label === null || label === undefined ? '' : label,
    valueClass,
    value: valueHtml,
  });
  if (html !== null) return html;
  return `<div class="tt-info-row"><dt>${escape(label)}</dt><dd${valueClass ? ` class="${valueClass}"` : ''}>${valueHtml ?? ''}</dd></div>`;
}

export function renderFilterBar({ ariaLabel = '', role = 'search', filtersHtml = '', actionsHtml = '', className = '', dataAttrs = {} } = {}) {
  const html = renderTemplateHtml('tt-filter-bar', {
    ariaLabel,
    role,
    filters: filtersHtml,
    actions: actionsHtml,
    className,
    dataAttrs,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {})
    .filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name))
    .map(([name, value]) => ` ${name}="${escape(value)}"`)
    .join('');
  return `<div class="${classNames('tt-filter-bar', className)}" role="${escape(role)}" aria-label="${escape(ariaLabel)}"${extra}><span class="tt-filter-slot">${filtersHtml}</span>${actionsHtml ? `<div class="tt-filter-actions">${actionsHtml}</div>` : ''}</div>`;
}

export function renderLinkStatCard({ label = '', value = '', tone = 'primary', icon = null, href = '#', dataAttrs = {} } = {}) {
  const safeTone = normalizeTone(tone, 'primary');
  const safeIcon = normalizeIcon(icon);
  const toneClass = `tt-stat-icon--${safeTone}`;
  const iconClass = safeIcon || '';
  const html = renderTemplateHtml('tt-stat-link-card', {
    href,
    dataAttrs,
    toneClass,
    iconClass,
    value: value === null || value === undefined ? '' : value,
    label: label === null || label === undefined ? '' : label,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {})
    .filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name))
    .map(([name, val]) => ` ${name}="${escape(val)}"`)
    .join('');
  return `<div class="col-6 col-xl-3"><a class="tt-card h-100 d-block text-decoration-none text-reset" href="${escape(href)}"${extra}><div class="tt-card-body d-flex align-items-center gap-3"><span class="tt-stat-icon ${toneClass}" aria-hidden="true"><i class="bi ${escape(iconClass)}"></i></span><div><div class="fs-4 fw-bold">${escape(value)}</div><div class="small text-body-secondary">${escape(label)}</div></div></div></a></div>`;
}

export function renderSkeletonLines(lines = [70, 100, 85], { className = '' } = {}) {
  const widths = Array.isArray(lines) && lines.length ? lines : [70, 100, 85];
  return `<div class="${classNames(className)}">${widths.map((width) => `<div class="tt-skeleton mb-2" aria-hidden="true" style="width:${Math.max(5, Math.min(100, Number(width) || 100))}%"></div>`).join('')}</div>`;
}

export function renderLoadingCard({ lines = [70, 100, 85], className = '', title = '' } = {}) {
  return `<div class="${classNames('tt-card', className)}"><div class="tt-card-body">${title ? `<div class="small fw-semibold text-body-secondary mb-2">${escape(title)}</div>` : ''}${renderSkeletonLines(lines)}</div></div>`;
}

export function renderCardHead({ titleHtml = '', subtitleHtml = '', extraHtml = '', actionsHtml = '', headingId = '', titleClass = '', headClass = '', dataAttrs = {} } = {}) {
  const html = renderTemplateHtml('tt-card-head', {
    titleHtml,
    subtitleHtml,
    extraHtml,
    actionsHtml,
    headingId,
    titleClass: classNames(titleClass),
    headClass: classNames(headClass),
    dataAttrs,
  });
  if (html !== null) return html;
  const headExtra = Object.entries(dataAttrs || {}).filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name)).map(([name, value]) => ` ${name}="${escape(value)}"`).join('');
  return `<div class="${classNames('tt-card-head', headClass)}"${headExtra}><div>${titleHtml ? `<h2 class="${classNames('tt-card-title', titleClass)}"${headingId ? ` id="${escape(headingId)}"` : ''}>${titleHtml}</h2>` : ''}${subtitleHtml ? `<p class="tt-card-subtitle">${subtitleHtml}</p>` : ''}${extraHtml ? `<div>${extraHtml}</div>` : ''}</div>${actionsHtml ? `<div class="tt-card-actions">${actionsHtml}</div>` : ''}</div>`;
}

export function renderCard({ title = '', titleHtml = '', subtitle = '', icon = null, actionsHtml = '', contentHtml = '', headingId = '', className = '', bodyClass = '', dataAttrs = {} } = {}) {
  const safeIcon = normalizeIcon(icon);
  const iconClass = safeIcon || '';
  const heading = titleHtml || escape(title || '');
  const hasHead = Boolean(title || titleHtml || subtitle || actionsHtml);
  const html = renderTemplateHtml('tt-section-card', {
    headingId,
    rootClass: classNames(className),
    dataAttrs,
    hasHead,
    icon: safeIcon,
    iconClass,
    title: heading,
    subtitle,
    actions: actionsHtml,
    bodyClass: classNames(bodyClass),
    content: contentHtml,
  });
  if (html !== null) return html;
  return `<section class="${classNames('tt-card', className)}"${headingId ? ` aria-labelledby="${escape(headingId)}"` : ''}>${hasHead ? `<div class="tt-card-head"><div>${title ? `<h2 class="tt-card-title"${headingId ? ` id="${escape(headingId)}"` : ''}>${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}${heading}</h2>` : ''}${subtitle ? `<p class="tt-card-subtitle">${escape(subtitle)}</p>` : ''}</div>${actionsHtml ? `<div class="tt-card-actions">${actionsHtml}</div>` : ''}</div>` : ''}<div class="${classNames('tt-card-body', bodyClass)}">${contentHtml}</div></section>`;
}

export function renderTableSkeleton() {
  return renderTemplateHtml('tt-table-skeleton', {}) ?? '<div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton mb-2" style="width:88%"></div><div class="tt-skeleton" style="width:72%"></div></div>';
}

export function renderTableCard({ id = '', headingId = '', title = '', subtitle = '', icon = null, contentHtml = '' } = {}) {
  const safeIcon = normalizeIcon(icon);
  const iconClass = safeIcon || '';
  const html = renderTemplateHtml('tt-table-card', {
    headingId,
    title,
    subtitle,
    icon: safeIcon,
    iconClass,
    content: contentHtml,
  });
  if (html !== null) return id ? html.replace('<section ', `<section id="${escape(id)}" `) : html;
  return `<section${id ? ` id="${escape(id)}"` : ''} class="tt-card tt-table-card"${headingId ? ` aria-labelledby="${escape(headingId)}"` : ''}><div class="tt-card-head"><div><h2 class="tt-card-title"${headingId ? ` id="${escape(headingId)}"` : ''}>${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}${escape(title)}</h2>${subtitle ? `<p class="tt-card-subtitle">${escape(subtitle)}</p>` : ''}</div></div><div class="tt-card-body tt-card-body-flush">${contentHtml}</div></section>`;
}

export function renderRowActions(actionsHtml = '') {
  const html = renderTemplateHtml('tt-row-actions', { actions: actionsHtml });
  if (html !== null) return html;
  return `<span class="tt-row-actions">${actionsHtml ?? ''}</span>`;
}

export function renderAlert({ tone = 'info', icon = 'bi-info-circle', contentHtml = '', contentKey = null, className = '', role = 'note', dataAttrs = {} } = {}) {
  if (contentKey && !contentHtml) contentHtml = t(contentKey);
  const safeTone = normalizeTone(tone, 'info');
  const safeIcon = normalizeIcon(icon);
  const alertClass = classNames(`alert-${safeTone}`, 'small', className);
  const iconClass = safeIcon ? classNames(safeIcon) : '';
  const html = renderTemplateHtml('tt-alert', {
    alertClass,
    icon: safeIcon,
    iconClass,
    role,
    dataAttrs,
    content: contentHtml,
  });
  if (html !== null) return html;
  const extra = Object.entries(dataAttrs || {})
    .filter(([name]) => /^data-[a-z0-9:_-]+$/i.test(name))
    .map(([name, value]) => ` ${name}="${escape(value)}"`)
    .join('');
  return `<div class="${classNames('alert tt-alert', alertClass)}" role="${escape(role)}"${extra}>${safeIcon ? `<i class="bi ${escape(iconClass)}" aria-hidden="true"></i>` : ''}<div class="tt-alert-content">${contentHtml ?? ''}</div></div>`;
}

export function renderStatCard({ label = '', labelKey = null, value = '', hint = '', hintKey = null, tone = 'primary', icon = null, className = '', columnClass = '' } = {}) {
  label = resolveLabel(label, labelKey);
  hint = resolveLabel(hint, hintKey);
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
