/**
 * Work Plaza — self-service portal and manager-approval plugin app.
 * Catalogue browsing, item-specific request forms, own requests/incidents,
 * approval inbox, feedback links and published help articles.
 */
import { dataSource } from '../data/index.js';
import { humanizeKey } from '../ui/formatters.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDateTime, confirmDialog } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderWorkPlazaSidebar } from '../ui/plugin-sidebar.js';
import { renderDecoration } from '../ui/decoration.js';
import { workPlazaRequestStatusBadge } from '../ui/decorators/work-plaza.js';
import { incidentPriorityBadge, incidentStatusBadge } from '../ui/decorators/incidents.js';
import { workflowStatusBadge } from '../ui/decorators/operations.js';
import { metaLabel } from '../ui/meta.js';

const TABS = ['offerings', 'requests', 'products', 'incidents', 'approvals', 'feedback', 'help'];
const VISIBILITY_LABELS = { public: 'Public', stakeholder: 'Stakeholder', internal: 'Internal' };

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

function pricingLines(item) {
  if (Array.isArray(item?.pricing) && item.pricing.length) return item.pricing;
  if (item?.cost !== null && item?.cost !== undefined && item?.cost !== '') {
    return [{ unit: 'currency', amount: Number(item.cost), cadence: item.billingModel === 'subscription' ? 'monthly' : 'one_time', perSeat: false, currency: item.currency || '' }];
  }
  return [];
}

function pricingChipsHtml(item, dataAttrs = '') {
  const lines = pricingLines(item);
  if (!lines.length) return '';
  return lines.map((line) => {
    const amount = Number(line.amount);
    const amountLabel = Number.isFinite(amount) ? (Number.isInteger(amount) ? String(amount) : String(Number(amount.toFixed(2)))) : String(line.amount ?? '');
    const unitLabel = line.unit === 'token' ? `${amountLabel} token${amount === 1 ? '' : 's'}` : `${amountLabel} ${line.currency || ''}`.trim();
    const seatLabel = line.perSeat ? ' / seat' : '';
    const cadenceLabel = line.cadence === 'monthly' ? ' / month' : ' one-time';
    return `<span class="tt-chip"${dataAttrs} data-plaza-price="${escapeHtml(line.unit || 'currency')}"><i class="bi ${line.unit === 'token' ? 'bi-coin' : 'bi-cash-coin'}" aria-hidden="true"></i>${escapeHtml(unitLabel + seatLabel + cadenceLabel)}</span>`;
  }).join('');
}

function productCardHtml(product, scopeAll, canSubmit) {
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
            ${product.productKey ? `<span class="tt-chip tt-mono">${escapeHtml(product.productKey)}</span>` : ''}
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

function requestCardHtml(r) {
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

function incidentCardHtml(i) {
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

function feedbackCardHtml(f) {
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

function timelineHtml(items) {
  if (!Array.isArray(items) || !items.length) return '<div class="small text-body-secondary">No updates yet.</div>';
  return `<div class="tt-timeline">${items.map((item) => `<div class="py-2 border-bottom" data-plaza-timeline-item="${escapeHtml(item.kind || 'event')}">
      <div class="d-flex flex-wrap justify-content-between gap-2 small text-body-secondary"><span>${escapeHtml(item.authorName || (item.kind === 'reply' ? 'Reply' : 'Update'))}</span><span>${escapeHtml(formatDateTime(item.at, store.timezone()))}</span></div>
      <div class="small mt-1" style="white-space:pre-wrap">${escapeHtml(item.kind === 'reply' ? (item.body || '') : (item.message || ''))}</div>
    </div>`).join('')}</div>`;
}

function formDataRowsHtml(formData) {
  const entries = Object.entries(formData || {});
  if (!entries.length) return '';
  return `<div class="mt-3"><h3 class="h6 fw-bold">Submitted details</h3><dl class="tt-info-list">${entries.map(([k, v]) => `<div class="tt-info-row"><dt>${escapeHtml(humanizeKey(k))}</dt><dd>${escapeHtml(formatValue(v))}</dd></div>`).join('')}</dl></div>`;
}

export async function renderWorkPlazaPage(navCtx) {
  const path = navCtx.path || '/plaza';
  const requestedTab = String(navCtx.query?.tab || 'offerings');
  const tab = TABS.includes(requestedTab) ? requestedTab : 'offerings';
  const shell = renderShell({
    path,
    title: 'Work Plaza',
    subtitle: 'Self-service offerings, requests and approvals.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading Work Plaza…</div></div>',
  });

  let overview = null;
  let offerings = [];
  let requests = [];
  let incidents = [];
  let approvals = [];
  let feedback = [];
  let helpArticles = [];
  let categories = [];
  let products = [];
  let productScope = 'own';
  const offeringState = { category: '', search: '', items: [], total: 0, offset: 0, limit: 12 };

  function activeTabFromHash() {
    const raw = window.location.hash || '';
    const query = raw.includes('?') ? raw.slice(raw.indexOf('?') + 1) : '';
    const match = /(?:^|&)tab=([^&]+)/.exec(query);
    const value = match ? decodeURIComponent(match[1]) : 'offerings';
    return TABS.includes(value) ? value : 'offerings';
  }

  function plazaHref({ tab = 'offerings', category = '', search = '' } = {}) {
    const q = new URLSearchParams();
    if (tab && tab !== 'offerings') q.set('tab', tab);
    if (category) q.set('category', category);
    if (search) q.set('search', search);
    const qs = q.toString();
    return `#/plaza${qs ? '?' + qs : ''}`;
  }

  function offeringCardsHtml() {
    return offeringState.items.map((item) => `<div class="col-md-6 col-xl-4">
      <article class="tt-card h-100" data-plaza-offering="${escapeHtml(item.id)}">
        <div class="tt-card-body d-flex flex-column h-100">
          <div class="d-flex align-items-center gap-2 mb-2">
            <span class="tt-stat-icon" style="--stat-color: var(--bs-${escapeHtml(item.color || 'primary')});width:38px;height:38px;"><i class="bi ${escapeHtml(item.icon || 'bi-box-seam')}" aria-hidden="true"></i></span>
            <div><div class="small text-body-secondary">${escapeHtml(humanizeKey(item.category || 'other'))}</div><h2 class="h6 fw-bold mb-0">${escapeHtml(item.name)}</h2></div>
          </div>
          <p class="small text-body-secondary flex-grow-1">${escapeHtml(item.description || '')}</p>
          <div class="d-flex flex-wrap gap-1 mb-2">
            ${pricingChipsHtml(item)}
            ${item.billingModel === 'subscription' ? '<span class="tt-chip"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>Subscription</span>' : ''}
            ${item.approvalRequired ? '<span class="tt-chip"><i class="bi bi-check2-square" aria-hidden="true"></i>Manager approval</span>' : ''}
            ${item.fulfilmentDurationMinutes ? `<span class="tt-chip"><i class="bi bi-hourglass" aria-hidden="true"></i>${escapeHtml(String(item.fulfilmentDurationMinutes))} min</span>` : ''}
          </div>
          <button type="button" class="btn btn-primary btn-sm" data-plaza-request-offering="${escapeHtml(item.id)}"${overview?.permissions?.canSubmitRequests ? '' : ' disabled'}><i class="bi bi-send me-1" aria-hidden="true"></i>Request</button>
        </div>
      </article>
    </div>`).join('');
  }

  function renderOfferingCards() {
    const host = shell.contentEl.querySelector('#plaza-offering-list');
    if (!host) return;
    const countEl = shell.contentEl.querySelector('#plaza-offering-count');
    if (countEl) countEl.textContent = `${offeringState.total} offering${offeringState.total === 1 ? '' : 's'}`;
    if (!offeringState.items.length) {
      host.innerHTML = '<div class="tt-empty text-center py-4 text-body-secondary">No offerings match this category or search.</div>';
      return;
    }
    host.innerHTML = `<div class="row g-3">${offeringCardsHtml()}</div>${offeringState.items.length < offeringState.total ? '<div class="text-center mt-3"><button type="button" class="btn btn-outline-secondary btn-sm" data-plaza-load-more><i class="bi bi-arrow-down-circle me-1" aria-hidden="true"></i>Load more offerings</button></div>' : ''}`;
  }

  function categoryLabel(id) {
    const found = categories.find((c) => String(c.id) === String(id));
    return found ? found.label : humanizeKey(id || '');
  }

  function renderCategoryLanding() {
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings" data-plaza-category-entry>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-1"><i class="bi bi-shop-window me-1" aria-hidden="true"></i>Browse categories</h2>
        <p class="tt-card-subtitle mb-3">Choose a category to see eligible offerings, or search the catalogue.</p>
        <form class="row g-2 align-items-end" data-plaza-offering-search-form>
          <div class="col-md-8"><label class="form-label small" for="plaza-offering-search">Search offerings</label><input class="form-control form-control-sm" id="plaza-offering-search" type="search" placeholder="Search offerings by name or description"></div>
          <div class="col-md-4"><button class="btn btn-primary btn-sm w-100" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i>Search offerings</button></div>
        </form>
      </div></div>
      ${categories.length ? `<div class="row g-3" data-plaza-category-grid>${categories.map((c) => `<div class="col-sm-6 col-xl-4">
        <a class="tt-card h-100 d-block text-decoration-none text-reset" href="${plazaHref({ category: c.id })}" data-plaza-category="${escapeHtml(c.id)}">
          <div class="tt-card-body">
            <span class="tt-stat-icon mb-3" style="--stat-color: var(--bs-${escapeHtml(c.color || 'primary')});width:44px;height:44px;font-size:1.1rem;"><i class="bi ${escapeHtml(c.icon || 'bi-tag')}" aria-hidden="true"></i></span>
            <h2 class="h6 fw-bold mb-1">${escapeHtml(c.label || c.id)}</h2>
            <p class="small text-body-secondary mb-0">${escapeHtml(c.description || '')}</p>
          </div>
        </a>
      </div>`).join('')}</div>` : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No catalogue categories have been configured yet.</div></div>'}
    </div>`;
  }

  async function renderCatalogueListing(category, search) {
    offeringState.category = category;
    offeringState.search = search;
    offeringState.offset = 0;
    try {
      const data = await dataSource.listPlazaCatalogue({ category, search, limit: offeringState.limit, offset: 0 });
      offeringState.items = Array.isArray(data.items) ? data.items : [];
      offeringState.total = Number(data.total || offeringState.items.length);
    } catch (error) {
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings"><div class="alert alert-danger" role="alert">${escapeHtml(error.message || 'Unable to load offerings.')}</div></div>`;
      return;
    }
    const categoryMeta = categories.find((c) => String(c.id) === String(category));
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings" data-plaza-catalogue>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-2">
          <div>
            <a class="btn btn-sm btn-outline-secondary mb-2" href="${plazaHref({})}" data-plaza-categories-back><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Categories</a>
            <h2 class="tt-card-title mb-1">${category ? `<i class="bi ${escapeHtml(categoryMeta?.icon || 'bi-tag')} me-1" aria-hidden="true"></i>${escapeHtml(categoryMeta?.label || categoryLabel(category))}` : '<i class="bi bi-search me-1" aria-hidden="true"></i>Search results'}</h2>
            <p class="tt-card-subtitle mb-0">${categoryMeta?.description ? escapeHtml(categoryMeta.description) : 'Eligible offerings matching your search.'}</p>
          </div>
          <span class="tt-chip" id="plaza-offering-count"></span>
        </div>
        <form class="row g-2 align-items-end" data-plaza-offering-search-form>
          <div class="col-md-8"><label class="form-label small" for="plaza-offering-search">Search offerings</label><input class="form-control form-control-sm" id="plaza-offering-search" type="search" value="${escapeHtml(search)}" placeholder="Search offerings by name or description"></div>
          <div class="col-md-4"><button class="btn btn-primary btn-sm w-100" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i>Search</button></div>
        </form>
        ${overview?.permissions?.canSubmitRequests ? '' : '<div class="alert alert-warning small mt-3 mb-0" role="note">Your account does not have permission to submit requests.</div>'}
      </div></div>
      <div id="plaza-offering-list"></div>
    </div>`;
    offerings = offeringState.items;
    renderOfferingCards();
  }

  function renderProductsList() {
    const host = shell.contentEl.querySelector('#plaza-products-list');
    if (!host) return;
    if (!products.length) {
      host.innerHTML = `<div class="tt-empty text-center py-4 text-body-secondary">${productScope === 'all' ? 'No product inventory entries in this tenant.' : 'You have no active or removed products yet.'}</div>`;
      return;
    }
    host.innerHTML = products.map((product) => productCardHtml(product, productScope === 'all', overview?.permissions?.canSubmitRequests !== false)).join('');
  }

  async function openProductRemoval(product) {
    if (!overview?.permissions?.canSubmitRequests) {
      toast('Your account cannot submit service requests.', { type: 'warning' });
      return;
    }
    const offering = product.removalOffering || {
      id: product.removalCatalogItemId,
      name: 'Product removal',
      formFields: [
        { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
        { name: 'description', label: 'Removal details', type: 'textarea', required: true, col: 12, rows: 3 },
      ],
    };
    const fields = Array.isArray(offering.formFields) && offering.formFields.length
      ? offering.formFields
      : [
        { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
        { name: 'description', label: 'Removal details', type: 'textarea', required: true, col: 12, rows: 3 },
      ];
    const values = {};
    fields.forEach((field) => {
      if (field.name === 'title') values[field.name] = `Remove ${product.offeringName || 'product'}`;
      else if (field.name === 'description') values[field.name] = `Please remove ${product.quantity || 1} x ${product.offeringName || 'product'} from my Work Plaza products.`;
      else if (field.default !== undefined) values[field.name] = field.default;
      else if (field.type === 'checkbox-group' || field.type === 'ci-multiselect') values[field.name] = [];
    });
    const modal = openModal({
      title: `Request removal - ${product.offeringName || 'Product'}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<p class="small text-body-secondary">Submitting a removal request starts a normal service request against <strong>${escapeHtml(offering.name || 'the removal offering')}</strong>. The product stays active until the service desk fulfils the request.</p><div data-plaza-removal-form></div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    const renderer = new FormRenderer({
      form: { id: `plaza-removal-${product.id}`, fields, submitLabel: 'Submit removal request' },
      meta: store.state.meta,
      permissions: store.state.permissions,
      values,
      formId: `plaza-removal-form-${product.id}`,
      onSubmit: async (formData) => {
        const created = await dataSource.removePlazaProduct(product.id, { formData });
        modal.hide();
        toast(`Removal request ${created.request?.reference || 'submitted'}.`, { type: 'success', title: 'Removal requested' });
        window.location.hash = '#/plaza?tab=requests';
        return created;
      },
    });
    renderer.mount(modal.el.querySelector('[data-plaza-removal-form]'));
    modal.show();
  }

  function renderHelpCards() {
    const host = shell.contentEl.querySelector('#plaza-help-list');
    if (!host) return;
    const search = (shell.contentEl.querySelector('#plaza-help-search')?.value || '').trim().toLowerCase();
    const filtered = helpArticles.filter((a) => !search || `${a.title} ${a.summary} ${a.category} ${(a.tags || []).join(' ')}`.toLowerCase().includes(search));
    if (!filtered.length) {
      host.innerHTML = '<div class="tt-empty text-center py-4 text-body-secondary">No help articles match your search.</div>';
      return;
    }
    host.innerHTML = `<div class="tt-change-list">${filtered.map((a) => `<article class="tt-change-card" role="button" tabindex="0" data-plaza-help-card="${escapeHtml(a.id)}" data-plaza-help-open="${escapeHtml(a.id)}">
      <div class="tt-change-card-top">
        <div class="d-flex flex-wrap gap-2 align-items-center"><span class="tt-chip">${escapeHtml(humanizeKey(a.category || 'other'))}</span><span class="small text-body-secondary">${escapeHtml(a.reference || '')}</span></div>
        <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
      </div>
      <div class="tt-change-card-title">${escapeHtml(a.title)}</div>
      <div class="tt-change-card-desc">${escapeHtml(a.summary || '')}</div>
    </article>`).join('')}</div>`;
  }

  function renderApprovals() {
    const host = shell.contentEl.querySelector('#plaza-approvals-list');
    if (!host) return;
    if (!approvals.length) {
      host.innerHTML = '<div class="tt-empty text-center py-4 text-body-secondary">No service requests are waiting for your approval.</div>';
      return;
    }
    host.innerHTML = approvals.map((row) => {
      const approval = row.approval || {};
      const request = row.request || {};
      return `<article class="tt-card mb-3" data-plaza-approval-card="${escapeHtml(approval.id || '')}">
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
            <div class="min-w-0">
              <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                ${renderDecoration(workflowStatusBadge(approval.status || 'pending', { tone: 'warning', icon: 'bi-hourglass-split' }))}
                <span class="tt-ticket-number">${escapeHtml(request.reference || approval.parentId || '')}</span>
                <span class="small text-body-secondary">${escapeHtml(approval.chainName || 'Service request approval')}</span>
              </div>
              <h2 class="h6 fw-bold mb-1">${escapeHtml(request.title || approval.title || 'Service request')}</h2>
              <p class="small text-body-secondary mb-1">${escapeHtml(request.description || '')}</p>
              <div class="small text-body-secondary">${escapeHtml(request.catalogueItemName || 'Offering')} · Requested by ${escapeHtml(request.requesterName || 'Requester')} · ${escapeHtml(request.createdAt ? formatDateTime(request.createdAt, store.timezone()) : '')}</div>
              ${request.estimatedCost !== null && request.estimatedCost !== undefined ? `<div class="small mt-1">Estimated cost: ${escapeHtml(String(request.estimatedCost))} ${escapeHtml(request.currency || '')}</div>` : ''}
            </div>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-sm btn-success" data-plaza-approve="${escapeHtml(approval.id || '')}"${approval.permissions?.canDecide ? '' : ' disabled'}><i class="bi bi-check2 me-1" aria-hidden="true"></i>Approve</button>
              <button type="button" class="btn btn-sm btn-outline-danger" data-plaza-reject="${escapeHtml(approval.id || '')}"${approval.permissions?.canDecide ? '' : ' disabled'}><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Reject</button>
            </div>
          </div>
        </div>
      </article>`;
    }).join('');
  }

  async function openOfferingModal(item) {
    if (!overview?.permissions?.canSubmitRequests) {
      toast('Your account cannot submit service requests.', { type: 'warning' });
      return;
    }
    const fields = Array.isArray(item.formFields) && item.formFields.length
      ? item.formFields
      : [{ name: 'title', label: 'Summary', type: 'text', required: true, col: 12 }, { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12, rows: 3 }];
    let ciReferences = [];
    if (fields.some((field) => field.type === 'ci-select' || field.type === 'ci-multiselect')) {
      try {
        const refs = await dataSource.listPlazaCis({ limit: 100 });
        ciReferences = Array.isArray(refs?.items) ? refs.items : [];
      } catch (error) {
        ciReferences = [];
      }
    }
    const modal = openModal({
      title: `Request ${item.name}`,
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(item.description || '')}</p>
        <div class="d-flex flex-wrap gap-2 mb-3">${pricingChipsHtml(item)} ${item.billingModel === 'subscription' ? badge('Subscription - added to My products on fulfilment', 'info', 'bi-arrow-repeat') : ''} ${item.approvalRequired ? badge('Manager approval required', 'warning', 'bi-check2-square') : ''}</div>
        <div data-plaza-request-form></div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    const renderer = new FormRenderer({
      form: { id: `plaza-offering-${item.code || item.id}`, fields, submitLabel: 'Submit request' },
      meta: { ...store.state.meta, ciReferences },
      permissions: store.state.permissions,
      values: {},
      formId: `plaza-offering-form-${item.id}`,
      onSubmit: async (values) => {
        const created = await dataSource.createPlazaRequest({ catalogueItemId: item.id, formData: values });
        modal.hide();
        toast(`${created.reference || 'Request'} submitted${created.approvalPending ? ' for manager approval' : ''}.`, { type: 'success', title: 'Request submitted' });
        window.location.hash = '#/plaza?tab=requests';
        return created;
      },
    });
    renderer.mount(modal.el.querySelector('[data-plaza-request-form]'));
    modal.show();
  }

  async function openRequestDetail(id) {
    let request;
    try {
      request = await dataSource.getPlazaRequest(id);
    } catch (error) {
      toast(error.message || 'Unable to load the request.', { type: 'danger' });
      return;
    }
    const modal = openModal({
      title: `${request.reference} — ${request.title}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${renderDecoration(workPlazaRequestStatusBadge(request))}${request.approvalPending ? badge('Awaiting manager approval', 'warning', 'bi-hourglass-split') : ''}</div>
        <p>${escapeHtml(request.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Offering</dt><dd>${escapeHtml(request.catalogueItemName || 'Service request')}</dd></div>
          ${request.estimatedCost !== null && request.estimatedCost !== undefined ? `<div class="tt-info-row"><dt>Estimated cost</dt><dd>${escapeHtml(String(request.estimatedCost))} ${escapeHtml(request.currency || '')}</dd></div>` : ''}
          <div class="tt-info-row"><dt>Status</dt><dd>${escapeHtml(workPlazaRequestStatusBadge(request).label)}</dd></div>
          <div class="tt-info-row"><dt>Submitted</dt><dd>${escapeHtml(formatDateTime(request.createdAt, store.timezone()))}</dd></div>
        </dl>
        ${formDataRowsHtml(request.formData)}
        <div class="mt-3"><h3 class="h6 fw-bold">Updates</h3>${timelineHtml(request.events || [])}</div>
        ${request.permissions?.canMessage ? `<div class="mt-3"><label class="form-label small fw-semibold" for="plaza-request-message">Add a follow-up message</label><textarea class="form-control form-control-sm" id="plaza-request-message" rows="3" maxlength="2000" placeholder="Ask a question or add details for the service desk"></textarea><div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div><button type="button" class="btn btn-primary btn-sm mt-2" data-plaza-send-request-message="${escapeHtml(request.id)}"><i class="bi bi-send me-1" aria-hidden="true"></i>Send message</button></div>` : ''}
        <div class="d-flex flex-wrap gap-2 mt-3">
          ${request.permissions?.canCancel ? `<button type="button" class="btn btn-outline-danger btn-sm" data-plaza-request-action="cancel" data-request-id="${escapeHtml(request.id)}">Cancel request</button>` : ''}
          ${request.permissions?.canReopen ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-plaza-request-action="reopen" data-request-id="${escapeHtml(request.id)}">Reopen request</button>` : ''}
        </div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    modal.el.addEventListener('click', async (event) => {
      const send = event.target.closest('[data-plaza-send-request-message]');
      if (send) {
        const body = modal.el.querySelector('#plaza-request-message')?.value || '';
        const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
        if (body.trim().length < 3) { errorEl.textContent = 'Enter a message before sending.'; errorEl.classList.remove('d-none'); return; }
        send.disabled = true;
        try {
          await dataSource.messagePlazaRequest(request.id, { body });
          modal.hide();
          toast('Follow-up message sent to the service desk.', { type: 'success' });
          await reloadCurrent();
        } catch (error) {
          send.disabled = false;
          errorEl.textContent = error.message || 'Unable to send the message.';
          errorEl.classList.remove('d-none');
        }
        return;
      }
      const actionBtn = event.target.closest('[data-plaza-request-action]');
      if (actionBtn) {
        const action = actionBtn.dataset.plazaRequestAction;
        const reason = action === 'cancel' ? window.prompt('Why are you cancelling this request?') : '';
        if (action === 'cancel' && !reason) return;
        actionBtn.disabled = true;
        try {
          await dataSource.actionPlazaRequest(request.id, { action, reason: reason || '' });
          modal.hide();
          toast(`Request ${action === 'cancel' ? 'cancelled' : 'reopened'}.`, { type: 'success' });
          await reloadCurrent();
        } catch (error) {
          actionBtn.disabled = false;
          toast(error.message || 'Unable to update the request.', { type: 'danger' });
        }
      }
    });
    modal.show();
  }

  async function openIncidentDetail(id) {
    let incident;
    try {
      incident = await dataSource.getPlazaIncident(id);
    } catch (error) {
      toast(error.message || 'Unable to open the incident.', { type: 'danger' });
      return;
    }
    const feedback = incident.feedback;
    const modal = openModal({
      title: `${incident.number} — ${incident.title}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${renderDecoration(incidentStatusBadge(incident))}${renderDecoration(incidentPriorityBadge(incident))}</div>
        <p>${escapeHtml(incident.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Status</dt><dd>${escapeHtml(metaLabel('statuses', incident.status, incident.status || ''))}</dd></div>
          <div class="tt-info-row"><dt>Created</dt><dd>${escapeHtml(formatDateTime(incident.createdAt, store.timezone()))}</dd></div>
          ${incident.expectedResponseAt ? `<div class="tt-info-row"><dt>Expected first response</dt><dd>${escapeHtml(formatDateTime(incident.expectedResponseAt, store.timezone()))}</dd></div>` : ''}
          ${incident.expectedResolutionAt ? `<div class="tt-info-row"><dt>Expected resolution</dt><dd>${escapeHtml(formatDateTime(incident.expectedResolutionAt, store.timezone()))}</dd></div>` : ''}
          ${incident.resolvedAt ? `<div class="tt-info-row"><dt>Resolved</dt><dd>${escapeHtml(formatDateTime(incident.resolvedAt, store.timezone()))}</dd></div>` : ''}
        </dl>
        ${feedback?.url ? `<div class="alert alert-info small d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3"><span>How did we do? Share post-closure feedback for this incident.</span><a class="btn btn-sm btn-primary" href="${escapeHtml(feedback.url)}">Give feedback</a></div>` : ''}
        <div class="mt-3"><h3 class="h6 fw-bold">Updates &amp; public replies</h3>${timelineHtml(incident.timeline || [])}</div>
        ${incident.permissions?.canReply ? `<div class="mt-3"><label class="form-label small fw-semibold" for="plaza-incident-reply">Reply to the service desk</label><textarea class="form-control form-control-sm" id="plaza-incident-reply" rows="3" maxlength="5000" placeholder="Add an update or ask a question"></textarea>${incident.permissions.replyReopens ? '<div class="form-text">Replying to a resolved or closed incident reopens it automatically.</div>' : ''}<div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div><button type="button" class="btn btn-primary btn-sm mt-2" data-plaza-send-incident-reply="${escapeHtml(incident.id)}"><i class="bi bi-reply me-1" aria-hidden="true"></i>Send reply</button></div>` : ''}`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    modal.el.addEventListener('click', async (event) => {
      const send = event.target.closest('[data-plaza-send-incident-reply]');
      if (!send) return;
      const body = modal.el.querySelector('#plaza-incident-reply')?.value || '';
      const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
      if (body.trim().length < 2) { errorEl.textContent = 'Enter a reply before sending.'; errorEl.classList.remove('d-none'); return; }
      send.disabled = true;
      try {
        const before = incident.status;
        const updated = await dataSource.replyPlazaIncident(incident.id, { body });
        modal.hide();
        toast(['resolved', 'closed'].includes(before) && !['resolved', 'closed'].includes(updated.status) ? 'Reply sent and the incident was reopened.' : 'Reply sent to the service desk.', { type: 'success' });
        await reloadCurrent();
      } catch (error) {
        send.disabled = false;
        errorEl.textContent = error.message || 'Unable to send the reply.';
        errorEl.classList.remove('d-none');
      }
    });
    modal.show();
  }

  function openApprovalDecision(row, action) {
    const approval = row.approval || {};
    const request = row.request || {};
    const reject = action === 'reject';
    const modal = openModal({
      title: `${reject ? 'Reject' : 'Approve'} ${request.reference || 'service request'}`,
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(request.title || approval.title || '')}</p>
        ${formDataRowsHtml(request.formData)}
        <label class="form-label small fw-semibold mt-3" for="plaza-decision-note">${reject ? 'Rejection reason (required)' : 'Approval note (optional)'}</label>
        <textarea class="form-control form-control-sm" id="plaza-decision-note" rows="3" maxlength="1000" placeholder="${reject ? 'Explain why this request is not approved' : 'Optional note for the requester'}"></textarea>
        <div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn ${reject ? 'btn-danger' : 'btn-success'}" data-plaza-save-decision>${reject ? 'Reject request' : 'Approve request'}</button>`,
    });
    modal.el.addEventListener('click', async (event) => {
      const save = event.target.closest('[data-plaza-save-decision]');
      if (!save) return;
      const note = modal.el.querySelector('#plaza-decision-note')?.value.trim() || '';
      const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
      if (reject && note.length < 3) { errorEl.textContent = 'Enter a rejection reason (at least 3 characters).'; errorEl.classList.remove('d-none'); return; }
      save.disabled = true;
      try {
        await dataSource.decidePlazaApproval(approval.id, { action, note });
        modal.hide();
        toast(`${request.reference || 'Service request'} ${reject ? 'rejected' : 'approved'}.`, { type: 'success', title: 'Decision recorded' });
        await reloadCurrent();
      } catch (error) {
        save.disabled = false;
        errorEl.textContent = error.message || 'Unable to record the decision.';
        errorEl.classList.remove('d-none');
      }
    });
    modal.show();
  }

  async function openHelpModal(id) {
    try {
      const article = await dataSource.getPlazaHelp(id);
      const modal = openModal({
        title: article.title,
        size: 'modal-lg',
        scrollable: true,
        bodyHtml: `<div class="d-flex flex-wrap gap-2 mb-2"><span class="tt-chip">${escapeHtml(humanizeKey(article.category || 'other'))}</span><span class="small text-body-secondary">${escapeHtml(article.reference || '')}</span></div>
          ${article.summary ? `<p class="text-body-secondary">${escapeHtml(article.summary)}</p>` : ''}
          <div class="small" style="white-space:pre-wrap">${escapeHtml(article.body || '')}</div>`,
        footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
      });
      modal.show();
    } catch (error) {
      toast(error.message || 'Unable to open the help article.', { type: 'danger' });
    }
  }

  async function reloadCurrent() {
    try {
      overview = await dataSource.getPlazaOverview();
      renderWorkPlazaSidebar(shell, tab);
      await renderTab(tab);
    } catch (error) {
      toast(error.message || 'Unable to refresh Work Plaza.', { type: 'danger' });
    }
  }

  async function renderTab(activeTab) {
    const canSubmit = overview?.permissions?.canSubmitRequests !== false;
    if (activeTab === 'offerings') {
      try {
        const data = await dataSource.listPlazaCategories();
        categories = Array.isArray(data.items) ? data.items : (Array.isArray(data) ? data : []);
      } catch (error) {
        categories = [];
      }
      const category = String(navCtx.query?.category || '');
      const search = String(navCtx.query?.search || '').trim();
      if (!category && !search) {
        renderCategoryLanding();
        return;
      }
      await renderCatalogueListing(category, search);
      return;
    }
    if (activeTab === 'requests') {
      const data = await dataSource.listPlazaRequests();
      requests = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="requests">
        <h2 class="tt-section-title"><i class="bi bi-cart-check me-1" aria-hidden="true"></i>My requests <span class="tt-chip">${escapeHtml(String(requests.length))}</span></h2>
        ${requests.length ? requests.map(requestCardHtml).join('') : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">You have not submitted any service requests yet. <a href="#/plaza">Browse offerings</a> to get started.</div></div>'}
      </div>`;
      return;
    }
    if (activeTab === 'products') {
      const canManageProducts = Boolean(overview?.permissions?.canManageProducts);
      productScope = canManageProducts && navCtx.query?.scope === 'all' ? 'all' : 'own';
      const data = await dataSource.listPlazaProducts(productScope === 'all' ? { scope: 'all' } : {});
      products = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="products">
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
          <h2 class="tt-section-title mb-0"><i class="bi bi-box-seam me-1" aria-hidden="true"></i>${productScope === 'all' ? 'Product inventory' : 'My products'} <span class="tt-chip">${escapeHtml(String(products.length))}</span></h2>
          ${canManageProducts ? `<div class="btn-group btn-group-sm" role="group" aria-label="Inventory scope"><a class="btn btn-outline-secondary${productScope === 'own' ? ' active' : ''}" href="#/plaza?tab=products">My products</a><a class="btn btn-outline-secondary${productScope === 'all' ? ' active' : ''}" href="#/plaza?tab=products&scope=all">All products</a></div>` : ''}
        </div>
        <p class="small text-body-secondary">Products and subscriptions activated from fulfilled Work Plaza requests. Removing a product submits a normal removal request; the product stays active until fulfilment.</p>
        <div id="plaza-products-list"></div>
      </div>`;
      renderProductsList();
      return;
    }
    if (activeTab === 'incidents') {
      const data = await dataSource.listPlazaIncidents();
      incidents = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="incidents">
        <h2 class="tt-section-title"><i class="bi bi-ticket-perforated me-1" aria-hidden="true"></i>My incidents <span class="tt-chip">${escapeHtml(String(incidents.length))}</span></h2>
        ${incidents.length ? incidents.map(incidentCardHtml).join('') : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No incidents have been reported with your email address.</div></div>'}
      </div>`;
      return;
    }
    if (activeTab === 'approvals') {
      if (!overview?.permissions?.canViewApprovals) {
        shell.contentEl.innerHTML = '<div data-work-plaza-tab="approvals"><div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">The manager approval inbox is not available for your account.</div></div></div>';
        return;
      }
      const data = await dataSource.listPlazaApprovals();
      approvals = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="approvals">
        <h2 class="tt-section-title"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>Approval inbox <span class="tt-chip">${escapeHtml(String(approvals.length))}</span></h2>
        <p class="small text-body-secondary">Pending service requests assigned to you through the shared approval chain. Decisions update the request, its audit event and notify the requester.</p>
        <div id="plaza-approvals-list"></div>
      </div>`;
      renderApprovals();
      return;
    }
    if (activeTab === 'feedback') {
      const data = await dataSource.listPlazaFeedback();
      feedback = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="feedback">
        <h2 class="tt-section-title"><i class="bi bi-chat-heart me-1" aria-hidden="true"></i>Feedback <span class="tt-chip">${escapeHtml(String(feedback.length))}</span></h2>
        ${feedback.length ? feedback.map(feedbackCardHtml).join('') : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No feedback invitations or responses for your incidents yet.</div></div>'}
      </div>`;
      return;
    }
    const data = await dataSource.listPlazaHelp();
    helpArticles = Array.isArray(data.items) ? data.items : [];
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="help">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2"><h2 class="tt-section-title mb-0"><i class="bi bi-question-circle me-1" aria-hidden="true"></i>Help &amp; self-service articles <span class="tt-chip">${escapeHtml(String(helpArticles.length))}</span></h2></div>
      <div class="mb-3"><label class="form-label small" for="plaza-help-search">Search published help articles</label><input class="form-control form-control-sm" id="plaza-help-search" type="search" placeholder="Search help articles"></div>
      <div id="plaza-help-list"></div>
    </div>`;
    renderHelpCards();
  }

  try {
    overview = await dataSource.getPlazaOverview();
    if (!navCtx.isCurrent()) return;
    renderWorkPlazaSidebar(shell, tab);
    shell.setHeader({
      title: 'Work Plaza',
      subtitle: `${overview.portal.tenantName} · Offerings, requests, approvals and help`,
      actionsHtml: '',
    });
    await renderTab(tab);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path, title: 'Unable to load Work Plaza', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;

  shell.contentEl.addEventListener('click', async (event) => {
    const removeProduct = event.target.closest('[data-plaza-remove-product]');
    if (removeProduct) {
      const product = products.find((row) => row.id === removeProduct.dataset.plazaRemoveProduct);
      if (product) await openProductRemoval(product);
      return;
    }
    const dismissProduct = event.target.closest('[data-plaza-dismiss-product]');
    if (dismissProduct) {
      const product = products.find((row) => row.id === dismissProduct.dataset.plazaDismissProduct);
      if (!product) return;
      if (!(await confirmDialog({ title: 'Mark product removed?', message: `Mark ${product.offeringName || 'this product'} as removed for ${product.userName || 'this user'}? Use this to reconcile stale or ghost inventory entries.`, confirmLabel: 'Mark removed', variant: 'danger' }))) return;
      try {
        await dataSource.updatePlazaProduct(product.id, { status: 'removed', note: 'Marked removed by Work Plaza product inventory manager.' });
        toast('Product inventory entry marked removed.', { type: 'success' });
        await reloadCurrent();
      } catch (error) {
        toast(error.message || 'Unable to update the product.', { type: 'danger' });
      }
      return;
    }
    const loadMore = event.target.closest('[data-plaza-load-more]');
    if (loadMore) {
      loadMore.disabled = true;
      const nextOffset = offeringState.items.length;
      try {
        const data = await dataSource.listPlazaCatalogue({ category: offeringState.category, search: offeringState.search, limit: offeringState.limit, offset: nextOffset });
        const incoming = Array.isArray(data.items) ? data.items : [];
        offeringState.items = [...offeringState.items, ...incoming];
        offeringState.total = Number(data.total || offeringState.total);
        offerings = offeringState.items;
        renderOfferingCards();
      } catch (error) {
        loadMore.disabled = false;
        toast(error.message || 'Unable to load more offerings.', { type: 'danger' });
      }
      return;
    }
    const requestOffering = event.target.closest('[data-plaza-request-offering]');
    if (requestOffering) {
      const item = offerings.find((row) => row.id === requestOffering.dataset.plazaRequestOffering);
      if (item) await openOfferingModal(item);
      return;
    }
    const openRequest = event.target.closest('[data-plaza-open-request]');
    if (openRequest) { await openRequestDetail(openRequest.dataset.plazaOpenRequest); return; }
    const openIncident = event.target.closest('[data-plaza-open-incident]');
    if (openIncident) { await openIncidentDetail(openIncident.dataset.plazaOpenIncident); return; }
    const approve = event.target.closest('[data-plaza-approve]');
    if (approve) {
      const row = approvals.find((r) => r.approval?.id === approve.dataset.plazaApprove);
      if (row) openApprovalDecision(row, 'approve');
      return;
    }
    const reject = event.target.closest('[data-plaza-reject]');
    if (reject) {
      const row = approvals.find((r) => r.approval?.id === reject.dataset.plazaReject);
      if (row) openApprovalDecision(row, 'reject');
      return;
    }
    const help = event.target.closest('[data-plaza-help-open]');
    if (help) { await openHelpModal(help.dataset.plazaHelpOpen); }
  });
  shell.contentEl.addEventListener('submit', (event) => {
    const form = event.target.closest('[data-plaza-offering-search-form]');
    if (!form) return;
    event.preventDefault();
    const search = (form.querySelector('#plaza-offering-search')?.value || '').trim();
    const category = offeringState.category || String(navCtx.query?.category || '');
    window.location.hash = plazaHref({ category, search });
  });
  shell.contentEl.addEventListener('input', (event) => {
    if (event.target.id === 'plaza-help-search') renderHelpCards();
  });
  shell.contentEl.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    const help = event.target.closest('[data-plaza-help-open]');
    if (!help || event.target !== help) return;
    event.preventDefault();
    openHelpModal(help.dataset.plazaHelpOpen);
  });
}
