/**
 * Presentation builders for Work Plaza portal cards, status chips, timelines
 * and submitted request form data.
 */
import { humanizeKey } from '../ui/formatters.js';
import { store } from '../core/store.js';
import { escapeHtml, badge, formatDateTime } from '../core/dom.js';
import { renderDecoration } from '../ui/decoration.js';
import { workPlazaRequestStatusBadge } from '../ui/decorators/work-plaza.js';
import { incidentPriorityBadge, incidentStatusBadge } from '../ui/decorators/incidents.js';
import { metaLabel } from '../ui/meta.js';
import { pricingLinesForItem, formatPricingLine } from '../ui/pricing.js';
import { renderChip } from '../ui/components.js';

export const TABS = ['offerings', 'requests', 'products', 'incidents', 'approvals', 'feedback', 'help'];
export const VISIBILITY_LABELS = { public: 'Public', stakeholder: 'Stakeholder', internal: 'Internal' };

function formatValue(value) {
  if (value === null || value === undefined) return '-';
  if (Array.isArray(value)) return value.length ? value.map((v) => formatValue(v)).join(', ') : '-';
  if (typeof value === 'object') {
    if (value.ciNumber || value.name) return `${value.ciNumber || ''} - ${value.name || ''}`.replace(/^ - /, '').replace(/ - $/, '');
    if (value.label) return String(value.label);
    if (value.value !== undefined) return formatValue(value.value);
    return Object.entries(value).map(([k, v]) => `${humanizeKey(k)}: ${formatValue(v)}`).join(' - ');
  }
  return String(value);
}

export function pricingChipsHtml(item, dataAttrs = '') {
  const lines = pricingLinesForItem(item);
  if (!lines.length) return '';
  return lines.map((line) => {
    return `${renderChip({ dataAttrs: { "data-plaza-price": `${escapeHtml(line.unit || 'currency')}` }, contentHtml: `<i class="bi ${line.unit === 'token' ? 'bi-coin' : 'bi-cash-coin'}" aria-hidden="true"></i>${escapeHtml(formatPricingLine(line))}` })}`;
  }).join('');
}

export function productCardHtml(product, scopeAll, canSubmit) {
  const active = product.status === 'active';
  const action = active && product.canRemove && !scopeAll
    ? `<button type="button" class="btn btn-outline-danger btn-sm" data-plaza-remove-product="${escapeHtml(product.id)}"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Unsubscribe / request removal</button>`
    : '';
  const managerAction = scopeAll && active
    ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-plaza-dismiss-product="${escapeHtml(product.id)}"><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Mark removed</button>`
    : '';
  return `<article class="tt-card mb-3" data-plaza-product-card="${escapeHtml(product.id)}" data-product-status="${escapeHtml(product.status)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
            ${badge(active ? 'Active' : 'Removed', active ? 'success' : 'secondary', active ? 'bi-check-circle' : 'bi-dash-circle')}
            <span class="fw-semibold">${escapeHtml(product.offeringName || 'Product')}</span>
            ${product.productKey ? `${renderChip({ className: "tt-mono", contentHtml: `${escapeHtml(product.productKey)}` })}` : ''}
            ${scopeAll ? `<span class="small text-body-secondary">${escapeHtml(product.userName || '')}${product.userEmail ? ` (${escapeHtml(product.userEmail)})` : ''}</span>` : ''}
          </div>
          <div class="small text-body-secondary mb-1">Quantity: <strong>${escapeHtml(String(product.quantity ?? 1))}</strong>${product.sourceRequestReference ? ` - Activated from ${escapeHtml(product.sourceRequestReference)}` : ''}${product.removalRequestReference ? ` - Removal request ${escapeHtml(product.removalRequestReference)}` : ''}${product.activatedAt ? ` - Activated ${escapeHtml(formatDateTime(product.activatedAt, store.timezone()))}` : ''}</div>
          ${!active && product.removedAt ? `<div class="small text-body-secondary">Removed ${escapeHtml(formatDateTime(product.removedAt, store.timezone()))}</div>` : ''}
          <div class="d-flex flex-wrap gap-1 mt-2">${pricingChipsHtml(product)}</div>
        </div>
        <div class="d-flex flex-wrap gap-2">${action}${managerAction}</div>
      </div>
      ${active && product.canRemove && !product.removalOffering ? '<div class="small text-body-secondary mt-2">Removal request details could not be loaded; contact the service desk if the action fails.</div>' : ''}
      ${active && !product.canRemove && !scopeAll ? '<div class="small text-body-secondary mt-2">No removal request is configured for this offering.</div>' : ''}
      ${!canSubmit && active && !scopeAll ? '<div class="small text-body-secondary mt-2">Your account cannot submit removal requests.</div>' : ''}
    </div>
  </article>`;
}

export function requestCardHtml(r) {
  return `<article class="tt-card mb-3" data-plaza-request-card="${escapeHtml(r.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(r.reference)}</span>
            ${renderDecoration(workPlazaRequestStatusBadge(r))}
            ${r.approvalPending ? badge('Awaiting manager approval', 'warning', 'bi-hourglass-split') : ''}
          </div>
          <h2 class="h6 fw-bold mb-1">${escapeHtml(r.title)}</h2>
          <p class="small text-body-secondary mb-1">${escapeHtml(r.description || '')}</p>
          <div class="small text-body-secondary">${escapeHtml(r.catalogueItemName || 'Service request')}${r.estimatedCost !== null && r.estimatedCost !== undefined ? ` · ${escapeHtml(String(r.estimatedCost))} ${escapeHtml(r.currency || '')}` : ''} · Updated ${escapeHtml(formatDateTime(r.updatedAt, store.timezone()))}</div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-plaza-open-request="${escapeHtml(r.id)}"><i class="bi bi-eye me-1" aria-hidden="true"></i>Details</button>
      </div>
    </div>
  </article>`;
}

export function incidentCardHtml(i) {
  return `<article class="tt-card mb-3" data-plaza-incident-card="${escapeHtml(i.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(i.number)}</span>
            ${renderDecoration(incidentStatusBadge(i))}
            ${renderDecoration(incidentPriorityBadge(i))}
          </div>
          <h2 class="h6 fw-bold mb-1">${escapeHtml(i.title)}</h2>
          <div class="small text-body-secondary">${escapeHtml(metaLabel('categories', i.category, i.category || ''))} · Updated ${escapeHtml(formatDateTime(i.updatedAt, store.timezone()))}${i.expectedResolutionAt ? ` · Expected resolution ${escapeHtml(formatDateTime(i.expectedResolutionAt, store.timezone()))}` : ''}</div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-plaza-open-incident="${escapeHtml(i.id)}"><i class="bi bi-eye me-1" aria-hidden="true"></i>Open</button>
      </div>
    </div>
  </article>`;
}

export function feedbackCardHtml(f) {
  const submitted = f.status === 'submitted';
  return `<article class="tt-card mb-3" data-plaza-feedback-card="${escapeHtml(f.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div>
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(f.ticketNumber)}</span>
            ${submitted ? badge(`${f.score} / 5`, f.score >= 4 ? 'success' : f.score === 3 ? 'warning' : 'danger', 'bi-star-fill') : (f.expired ? badge('Expired', 'secondary', 'bi-clock-history') : badge('Awaiting feedback', 'info', 'bi-chat-heart'))}
          </div>
          <h2 class="h6 fw-bold mb-1">${escapeHtml(f.ticketTitle)}</h2>
          ${submitted ? `<div class="small text-body-secondary">Submitted ${escapeHtml(f.submittedAt ? formatDateTime(f.submittedAt, store.timezone()) : '')}${f.comment ? ` · ${escapeHtml(f.comment)}` : ''}</div>` : `<div class="small text-body-secondary">Feedback link expires ${escapeHtml(f.expiresAt ? formatDateTime(f.expiresAt, store.timezone()) : '—')}</div>`}
        </div>
        ${!submitted && f.url ? `<a class="btn btn-sm btn-primary" href="${escapeHtml(f.url)}"><i class="bi bi-chat-heart me-1" aria-hidden="true"></i>Give feedback</a>` : ''}
      </div>
    </div>
  </article>`;
}

export function timelineHtml(items) {
  if (!Array.isArray(items) || !items.length) return '<div class="small text-body-secondary">No updates yet.</div>';
  return `<div class="tt-timeline">${items.map((item) => `<div class="py-2 border-bottom" data-plaza-timeline-item="${escapeHtml(item.kind || 'event')}">
      <div class="d-flex flex-wrap justify-content-between gap-2 small text-body-secondary"><span>${escapeHtml(item.authorName || (item.kind === 'reply' ? 'Reply' : 'Update'))}</span><span>${escapeHtml(formatDateTime(item.at, store.timezone()))}</span></div>
      <div class="small mt-1 tt-pre-wrap" >${escapeHtml(item.kind === 'reply' ? (item.body || '') : (item.message || ''))}</div>
    </div>`).join('')}</div>`;
}

export function formDataRowsHtml(formData) {
  const entries = Object.entries(formData || {});
  if (!entries.length) return '';
  return `<div class="mt-3"><h3 class="h6 fw-bold">Submitted details</h3><dl class="tt-info-list">${entries.map(([k, v]) => `<div class="tt-info-row"><dt>${escapeHtml(humanizeKey(k))}</dt><dd>${escapeHtml(formatValue(v))}</dd></div>`).join('')}</dl></div>`;
}
