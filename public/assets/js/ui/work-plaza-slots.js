/**
 * Work Plaza - self-service portal and manager-approval plugin app.
 * Catalogue browsing, item-specific request forms, own requests/incidents,
 * approval inbox, feedback links and published help articles.
 */
import { humanizeKey } from './formatters.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { registerFrameworkSlot } from '../framework/slots.js';
import { FormRenderer } from './form-renderer.js';
import { openModal } from './modal.js';
import { escapeHtml, badge, toast, formatDateTime, confirmDialog } from '../core/dom.js';
import { renderDecoration } from './decoration.js';
import { workPlazaRequestStatusBadge } from './decorators/work-plaza.js';
import { incidentPriorityBadge, incidentStatusBadge } from './decorators/incidents.js';
import { workflowStatusBadge } from './decorators/operations.js';
import { metaLabel } from './meta.js';
import { renderEmptyState, renderAlert, renderChip } from './components.js';
import { initDataTable } from './table.js';
import { t, tOptional } from '../i18n/messages.js';
import { pricingChipsHtml, productCardHtml, requestCardHtml, incidentCardHtml, feedbackCardHtml, timelineHtml, formDataRowsHtml } from './work-plaza-widgets.js';


const WORK_PLAZA_TAB_ROUTES = {
  offerings: '/plaza',
  requests: '/plaza/requests',
  products: '/plaza/products',
  incidents: '/plaza/incidents',
  approvals: '/plaza/approvals',
  feedback: '/plaza/feedback',
  help: '/plaza/help',
};

function workPlazaPath(tab = 'offerings') {
  return WORK_PLAZA_TAB_ROUTES[tab] || WORK_PLAZA_TAB_ROUTES.offerings;
}

function unwrapApi(payload) {
  return payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
}

function workPlazaApi(api) {
  const call = async (objectId, operation, options = {}) => unwrapApi(await api.methodClient.invoke('work_plaza', objectId, operation, options));
  return {
    getOverview: () => call('app:work_plaza:overview', 'read'),
    listCategories: () => call('app:work_plaza:offering', 'categories'),
    listCatalogue: (params = {}) => call('app:work_plaza:offering', 'list', { query: params }),
    listCis: (params = {}) => call('app:work_plaza:offering', 'ci_references', { query: params }),
    listRequests: () => call('app:work_plaza:request', 'list'),
    getRequest: (id) => call('app:work_plaza:request', 'read', { params: { id } }),
    createRequest: (body) => call('app:work_plaza:request', 'create', { body }),
    actionRequest: (id, body) => call('app:work_plaza:request', 'action', { params: { id }, body }),
    messageRequest: (id, body) => call('app:work_plaza:request', 'message', { params: { id }, body }),
    listIncidents: () => call('app:work_plaza:incident', 'list'),
    getIncident: (id) => call('app:work_plaza:incident', 'read', { params: { id } }),
    replyIncident: (id, body) => call('app:work_plaza:incident', 'reply', { params: { id }, body }),
    listApprovals: () => call('app:work_plaza:approval', 'list'),
    decideApproval: (id, body) => call('app:work_plaza:approval', 'decide', { params: { id }, body }),
    listProducts: (params = {}) => call('app:work_plaza:product', 'list', { query: params }),
    removeProduct: (id, body) => call('app:work_plaza:product', 'remove', { params: { id }, body }),
    updateProduct: (id, body) => call('app:work_plaza:product', 'update', { params: { id }, body }),
    listFeedback: () => call('app:work_plaza:feedback', 'list'),
    listHelp: (params = {}) => call('app:work_plaza:help', 'list', { query: params }),
    getHelp: (id) => call('app:work_plaza:help', 'read', { params: { id } }),
  };
}

async function renderWorkPlazaScreen(api, activeTab, root, contentEl) {
  const tab = activeTab;
  const path = workPlazaPath(tab);
  const query = api?.routeQuery || {};
  const navCtx = { path, query, params: api?.routeParams || {}, isCurrent: () => true };
  const shell = {
    contentEl,
    root,
    setHeader(meta = {}) {
      const titleEl = document.querySelector('[data-framework-title]');
      if (titleEl && meta.title) titleEl.textContent = meta.title;
      const subEl = document.querySelector('[data-framework-subtitle]');
      if (subEl && meta.subtitle) subEl.textContent = meta.subtitle;
    },
  };
  const apiClient = workPlazaApi(api);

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

  function plazaHref({ tab = 'offerings', category = '', search = '', scope = '' } = {}) {
    const q = new URLSearchParams();
    if (category) q.set('category', category);
    if (search) q.set('search', search);
    if (scope) q.set('scope', scope);
    const qs = q.toString();
    return `#${workPlazaPath(tab)}${qs ? '?' + qs : ''}`;
  }

  function renderListTable(selector, { columns, rows, entityLabel, rowAttributes = null, pagination = true, search = true, searchPlaceholder = undefined }) {
    if (!document.querySelector(selector)) return;
    initDataTable(selector, {
      columns,
      data: rows,
      entityLabel,
      pagination: pagination && rows.length > 10,
      search,
      ...(searchPlaceholder ? { searchPlaceholder } : {}),
      ...(rowAttributes ? { rowAttributes } : {}),
    });
  }

  function offeringCardsHtml() {
    return offeringState.items.map((item) => `<div class="col-md-6 col-xl-4">
      <article class="tt-card h-100" data-plaza-offering="${escapeHtml(item.id)}">
        <div class="tt-card-body d-flex flex-column h-100">
          <div class="d-flex align-items-center gap-2 mb-2">
            <span class="tt-stat-icon tt-stat-icon--item" style="--stat-color: var(--bs-${escapeHtml(item.color || 'primary')});"><i class="bi ${escapeHtml(item.icon || 'bi-box-seam')}" aria-hidden="true"></i></span>
            <div><div class="small text-body-secondary">${escapeHtml(humanizeKey(item.category || 'other'))}</div><h2 class="h6 fw-bold mb-0">${escapeHtml(item.name)}</h2></div>
          </div>
          <p class="small text-body-secondary flex-grow-1">${escapeHtml(item.description || '')}</p>
          <div class="d-flex flex-wrap gap-1 mb-2">
            ${pricingChipsHtml(item)}
            ${item.billingModel === 'subscription' ? renderChip({ contentHtml: `<i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.subscription'))}` }) : ''}
            ${item.approvalRequired ? renderChip({ contentHtml: `<i class="bi bi-check2-square" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.managerApproval'))}` }) : ''}
            ${item.fulfilmentDurationMinutes ? `${renderChip({ contentHtml: `<i class="bi bi-hourglass" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.fulfilmentMinutes', { minutes: item.fulfilmentDurationMinutes }))}` })}` : ''}
          </div>
          <button type="button" class="btn btn-primary btn-sm" data-plaza-request-offering="${escapeHtml(item.id)}"${canOperation('work_plaza_overview', 'submit_request', overview) ? '' : ' disabled'}><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.request'))}</button>
        </div>
      </article>
    </div>`).join('');
  }

  function renderOfferingCards() {
    const host = shell.contentEl.querySelector('#plaza-offering-list');
    if (!host) return;
    const countEl = shell.contentEl.querySelector('#plaza-offering-count');
    if (countEl) countEl.textContent = t(offeringState.total === 1 ? 'pages.workPlaza.offeringsCountOne' : 'pages.workPlaza.offeringsCountMany', { count: offeringState.total });
    if (!offeringState.items.length) {
      host.innerHTML = renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.workPlaza.noOfferingsMatch')) });
      return;
    }
    host.innerHTML = `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-offerings-table" aria-label="${escapeHtml(t('pages.workPlaza.browseOfferings'))}"></table></div></section>${offeringState.items.length < offeringState.total ? `<div class="text-center mt-3"><button type="button" class="btn btn-outline-secondary btn-sm" data-plaza-load-more><i class="bi bi-arrow-down-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.loadMoreOfferings'))}</button></div>` : ''}`;
    renderListTable('#plaza-offerings-table', {
      columns: [
        { field: 'name', title: t('pages.workPlaza.columns.offering'), sortable: true, formatter: (value, row) => `<div class="tt-card tt-plaza-row-card" data-plaza-offering="${escapeHtml(row.id)}">
          <div class="tt-card-body d-flex flex-column h-100">
            <div class="d-flex align-items-center gap-2 mb-2">
              <span class="tt-stat-icon tt-stat-icon--item" style="--stat-color: var(--bs-${escapeHtml(row.color || 'primary')});"><i class="bi ${escapeHtml(row.icon || 'bi-box-seam')}" aria-hidden="true"></i></span>
              <div><div class="small text-body-secondary">${escapeHtml(humanizeKey(row.category || 'other'))}</div><h2 class="h6 fw-bold mb-0">${escapeHtml(row.name)}</h2></div>
            </div>
            <p class="small text-body-secondary flex-grow-1">${escapeHtml(row.description || '')}</p>
            <div class="d-flex flex-wrap gap-1 mb-2">
              ${pricingChipsHtml(row)}
              ${row.billingModel === 'subscription' ? renderChip({ contentHtml: `<i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.subscription'))}` }) : ''}
              ${row.approvalRequired ? renderChip({ contentHtml: `<i class="bi bi-check2-square" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.managerApproval'))}` }) : ''}
              ${row.fulfilmentDurationMinutes ? `${renderChip({ contentHtml: `<i class="bi bi-hourglass" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.fulfilmentMinutes', { minutes: row.fulfilmentDurationMinutes }))}` })}` : ''}
            </div>
            <button type="button" class="btn btn-primary btn-sm" data-plaza-request-offering="${escapeHtml(row.id)}"${canOperation('work_plaza_overview', 'submit_request', overview) ? '' : ' disabled'}><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.request'))}</button>
          </div>
        </div>` },
      ],
      rows: offeringState.items,
      entityLabel: t('pages.workPlaza.offeringsEntity'),
      rowAttributes: (row) => ({ 'data-plaza-offering-row': row.id }),
      searchPlaceholder: t('pages.workPlaza.searchOfferingsPlaceholder'),
    });
  }

  function categoryLabel(id) {
    const found = categories.find((c) => String(c.id) === String(id));
    return found ? found.label : humanizeKey(id || '');
  }

  function renderCategoryLanding() {
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings" data-plaza-category-entry>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-1"><i class="bi bi-shop-window me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.browseCategories'))}</h2>
        <p class="tt-card-subtitle mb-3">${escapeHtml(t('pages.workPlaza.browseCategoriesHint'))}</p>
        <form class="row g-2 align-items-end" data-plaza-offering-search-form>
          <div class="col-md-8"><label class="form-label small" for="plaza-offering-search">${escapeHtml(t('pages.workPlaza.searchOfferings'))}</label><input class="form-control form-control-sm" id="plaza-offering-search" type="search" placeholder="${escapeHtml(t('pages.workPlaza.searchOfferingsPlaceholder'))}"></div>
          <div class="col-md-4"><button class="btn btn-primary btn-sm w-100" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.searchOfferings'))}</button></div>
        </form>
      </div></div>
      ${categories.length ? `<div class="row g-3" data-plaza-category-grid>${categories.map((c) => `<div class="col-sm-6 col-xl-4">
        <a class="tt-card h-100 d-block text-decoration-none text-reset" href="${plazaHref({ category: c.id })}" data-plaza-category="${escapeHtml(c.id)}">
          <div class="tt-card-body">
            <span class="tt-stat-icon tt-stat-icon--md mb-3" style="--stat-color: var(--bs-${escapeHtml(c.color || 'primary')});"><i class="bi ${escapeHtml(c.icon || 'bi-tag')}" aria-hidden="true"></i></span>
            <h2 class="h6 fw-bold mb-1">${escapeHtml(c.label || c.id)}</h2>
            <p class="small text-body-secondary mb-0">${escapeHtml(c.description || '')}</p>
          </div>
        </a>
      </div>`).join('')}</div>` : renderEmptyState({ title: t('pages.workPlaza.noCategories') })}
    </div>`;
  }

  async function renderCatalogueListing(category, search) {
    offeringState.category = category;
    offeringState.search = search;
    offeringState.offset = 0;
    try {
      const data = await apiClient.listCatalogue({ category, search, limit: offeringState.limit, offset: 0 });
      offeringState.items = Array.isArray(data.items) ? data.items : [];
      offeringState.total = Number(data.total || offeringState.items.length);
    } catch (error) {
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings">${renderAlert({ tone: "danger", icon: null, role: "alert", contentHtml: `${escapeHtml(error.message || t('pages.workPlaza.unableLoadOfferings'))}` })}</div>`;
      return;
    }
    const categoryMeta = categories.find((c) => String(c.id) === String(category));
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings" data-plaza-catalogue>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-2">
          <div>
            <a class="btn btn-sm btn-outline-secondary mb-2" href="${plazaHref({})}" data-plaza-categories-back><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.categories'))}</a>
            <h2 class="tt-card-title mb-1">${category ? `<i class="bi ${escapeHtml(categoryMeta?.icon || 'bi-tag')} me-1" aria-hidden="true"></i>${escapeHtml(categoryMeta?.label || categoryLabel(category))}` : `<i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.searchResults'))}`}</h2>
            <p class="tt-card-subtitle mb-0">${categoryMeta?.description ? escapeHtml(categoryMeta.description) : escapeHtml(t('pages.workPlaza.searchResultsSubtitle'))}</p>
          </div>
          ${renderChip({ contentHtml: `` })}
        </div>
        <form class="row g-2 align-items-end" data-plaza-offering-search-form>
          <div class="col-md-8"><label class="form-label small" for="plaza-offering-search">${escapeHtml(t('pages.workPlaza.searchOfferings'))}</label><input class="form-control form-control-sm" id="plaza-offering-search" type="search" value="${escapeHtml(search)}" placeholder="${escapeHtml(t('pages.workPlaza.searchOfferingsPlaceholder'))}"></div>
          <div class="col-md-4"><button class="btn btn-primary btn-sm w-100" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.searchButton'))}</button></div>
        </form>
        ${canOperation('work_plaza_overview', 'submit_request', overview) ? '' : renderAlert({ tone: "warning", icon: null, className: "mt-3 mb-0", contentHtml: escapeHtml(t('pages.workPlaza.noSubmitPermission')) })}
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
      host.innerHTML = renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t(productScope === 'all' ? 'pages.workPlaza.noProductInventory' : 'pages.workPlaza.noOwnProducts')) });
      return;
    }
    host.innerHTML = `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-products-table" aria-label="${escapeHtml(t(productScope === 'all' ? 'pages.workPlaza.productInventoryHeading' : 'pages.workPlaza.myProductsHeading'))}"></table></div></section>`;
    renderListTable('#plaza-products-table', {
      columns: [{
        field: 'offeringName',
        title: t('pages.workPlaza.columns.product'),
        sortable: true,
        formatter: (value, row) => productCardHtml(row, productScope === 'all', canOperation('work_plaza_overview', 'submit_request', overview)),
      }],
      rows: products,
      entityLabel: t('pages.workPlaza.productsEntity'),
      rowAttributes: (row) => ({ 'data-plaza-product-row': row.id }),
    });
  }

  async function openProductRemoval(product) {
    if (!canOperation('work_plaza_overview', 'submit_request', overview)) {
      toast(t('pages.workPlaza.cannotSubmitRequests'), { type: 'warning' });
      return;
    }
    const offering = product.removalOffering || {
      id: product.removalCatalogItemId,
      name: t('pages.workPlaza.productRemovalFallback'),
      formFields: [
        { name: 'title', label: t('pages.workPlaza.requestSummaryLabel'), type: 'text', required: true, col: 12 },
        { name: 'description', label: t('pages.workPlaza.removalDetailsLabel'), type: 'textarea', required: true, col: 12, rows: 3 },
      ],
    };
    const fields = Array.isArray(offering.formFields) && offering.formFields.length
      ? offering.formFields
      : [
        { name: 'title', label: t('pages.workPlaza.requestSummaryLabel'), type: 'text', required: true, col: 12 },
        { name: 'description', label: t('pages.workPlaza.removalDetailsLabel'), type: 'textarea', required: true, col: 12, rows: 3 },
      ];
    const values = {};
    fields.forEach((field) => {
      if (field.name === 'title') values[field.name] = t('pages.workPlaza.removeProductPrefill', { product: product.offeringName || t('pages.workPlaza.productFallback') });
      else if (field.name === 'description') values[field.name] = t('pages.workPlaza.removeProductDescription', { quantity: product.quantity || 1, product: product.offeringName || t('pages.workPlaza.productFallback') });
      else if (field.default !== undefined) values[field.name] = field.default;
      else if (field.type === 'checkbox-group' || field.type === 'ci-multiselect') values[field.name] = [];
    });
    const modal = openModal({
      title: t('pages.workPlaza.requestRemovalTitle', { product: product.offeringName || t('pages.workPlaza.productLabel') }),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.workPlaza.removalRequestBefore'))} <strong>${escapeHtml(offering.name || t('pages.workPlaza.removalOfferingFallback'))}</strong>${escapeHtml(t('pages.workPlaza.removalRequestAfter'))}</p><div data-plaza-removal-form></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.close'))}</button>`,
    });
    const renderer = new FormRenderer({
      form: { id: `plaza-removal-${product.id}`, fields, submitLabel: t('pages.workPlaza.submitRemovalRequest') },
      meta: store.state.meta,
      permissions: store.state.permissions,
      values,
      formId: `plaza-removal-form-${product.id}`,
      onSubmit: async (formData) => {
        const created = await apiClient.removeProduct(product.id, { formData });
        modal.hide();
        toast(t('pages.workPlaza.removalRequestToast', { reference: created.request?.reference || t('pages.workPlaza.submittedFallback') }), { type: 'success', title: t('pages.workPlaza.removalRequestedTitle') });
        window.location.hash = plazaHref({ tab: 'requests' });
        return created;
      },
    });
    renderer.mount(modal.el.querySelector('[data-plaza-removal-form]'));
    modal.show();
  }

  function renderHelpCards() {
    const host = shell.contentEl.querySelector('#plaza-help-list');
    if (!host) return;
    if (!helpArticles.length) {
      host.innerHTML = renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.workPlaza.noHelpArticles')) });
      return;
    }
    host.innerHTML = `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-help-table" aria-label="${escapeHtml(t('pages.workPlaza.helpArticlesHeading'))}"></table></div></section>`;
    renderListTable('#plaza-help-table', {
      columns: [{
        field: 'title',
        title: t('pages.workPlaza.columns.article'),
        sortable: true,
        formatter: (value, article) => `<article class="tt-change-card" role="button" tabindex="0" data-plaza-help-card="${escapeHtml(article.id)}" data-plaza-help-open="${escapeHtml(article.id)}">
          <div class="tt-change-card-top">
            <div class="d-flex flex-wrap gap-2 align-items-center">${renderChip({ label: humanizeKey(article.category || 'other') })}<span class="small text-body-secondary">${escapeHtml(article.reference || '')}</span></div>
            <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
          </div>
          <div class="tt-change-card-title">${escapeHtml(article.title)}</div>
          <div class="tt-change-card-desc">${escapeHtml(article.summary || '')}</div>
        </article>`,
      }],
      rows: helpArticles,
      entityLabel: t('pages.workPlaza.helpEntity'),
      searchPlaceholder: t('pages.workPlaza.searchHelpPlaceholder'),
      rowAttributes: (row) => ({ 'data-plaza-help-row': row.id }),
    });
  }

  function renderApprovals() {
    const host = shell.contentEl.querySelector('#plaza-approvals-list');
    if (!host) return;
    if (!approvals.length) {
      host.innerHTML = renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.workPlaza.noPendingApprovals')) });
      return;
    }
    host.innerHTML = `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-approvals-table" aria-label="${escapeHtml(t('pages.workPlaza.approvalInboxHeading'))}"></table></div></section>`;
    renderListTable('#plaza-approvals-table', {
      columns: [{
        field: 'title',
        title: t('pages.workPlaza.columns.approval'),
        formatter: (value, row) => {
          const approval = row.approval || {};
          const request = row.request || {};
          return `<article class="tt-card tt-plaza-row-card" data-plaza-approval-card="${escapeHtml(approval.id || '')}">
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
            <div class="min-w-0">
              <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                ${renderDecoration(workflowStatusBadge(approval.status || 'pending', { tone: 'warning', icon: 'bi-hourglass-split' }))}
                <span class="tt-ticket-number">${escapeHtml(request.reference || approval.parentId || '')}</span>
                <span class="small text-body-secondary">${escapeHtml(approval.chainName || t('pages.workPlaza.serviceRequestApprovalFallback'))}</span>
              </div>
              <h2 class="h6 fw-bold mb-1">${escapeHtml(request.title || approval.title || t('pages.workPlaza.serviceRequestFallback'))}</h2>
              <p class="small text-body-secondary mb-1">${escapeHtml(request.description || '')}</p>
              <div class="small text-body-secondary">${escapeHtml(request.catalogueItemName || t('pages.workPlaza.offeringFallback'))} - ${escapeHtml(t('pages.workPlaza.requestedBy', { requester: request.requesterName || t('pages.workPlaza.requesterFallback') }))} - ${escapeHtml(request.createdAt ? formatDateTime(request.createdAt, store.timezone()) : '')}</div>
              ${request.estimatedCost !== null && request.estimatedCost !== undefined ? `<div class="small mt-1">${escapeHtml(t('pages.workPlaza.estimatedCostLine', { amount: String(request.estimatedCost), currency: request.currency || '' }))}</div>` : ''}
            </div>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-sm btn-success" data-plaza-approve="${escapeHtml(approval.id || '')}"${canOperation('work_plaza_approval', 'decide', approval, { capabilityFallback: ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve'] }) ? '' : ' disabled'}><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.approve'))}</button>
              <button type="button" class="btn btn-sm btn-outline-danger" data-plaza-reject="${escapeHtml(approval.id || '')}"${canOperation('work_plaza_approval', 'decide', approval, { capabilityFallback: ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve'] }) ? '' : ' disabled'}><i class="bi bi-x-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.reject'))}</button>
            </div>
          </div>
        </div>
      </article>`;
        },
      }],
      rows: approvals.map((row) => ({ id: row.approval?.id || row.request?.id || '', ...row })),
      entityLabel: t('pages.workPlaza.approvalsEntity'),
      rowAttributes: (row) => ({ 'data-plaza-approval-row': row.id || '' }),
    });
  }

  async function openOfferingModal(item) {
    if (!canOperation('work_plaza_overview', 'submit_request', overview)) {
      toast(t('pages.workPlaza.cannotSubmitRequests'), { type: 'warning' });
      return;
    }
    const fields = Array.isArray(item.formFields) && item.formFields.length
      ? item.formFields
      : [{ name: 'title', label: t('pages.workPlaza.summaryLabel'), type: 'text', required: true, col: 12 }, { name: 'description', label: t('pages.workPlaza.detailsLabel'), type: 'textarea', required: true, col: 12, rows: 3 }];
    let ciReferences = [];
    if (fields.some((field) => field.type === 'ci-select' || field.type === 'ci-multiselect')) {
      try {
        const refs = await apiClient.listCis({ limit: 100 });
        ciReferences = Array.isArray(refs?.items) ? refs.items : [];
      } catch (error) {
        ciReferences = [];
      }
    }
    const modal = openModal({
      title: t('pages.workPlaza.requestItemTitle', { name: item.name }),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(item.description || '')}</p>
        <div class="d-flex flex-wrap gap-2 mb-3">${pricingChipsHtml(item)} ${item.billingModel === 'subscription' ? badge(t('pages.workPlaza.subscriptionFulfilmentBadge'), 'info', 'bi-arrow-repeat') : ''} ${item.approvalRequired ? badge(t('pages.workPlaza.approvalRequiredBadge'), 'warning', 'bi-check2-square') : ''}</div>
        <div data-plaza-request-form></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.close'))}</button>`,
    });
    const renderer = new FormRenderer({
      form: { id: `plaza-offering-${item.code || item.id}`, fields, submitLabel: t('pages.workPlaza.submitRequest') },
      meta: { ...store.state.meta, ciReferences },
      permissions: store.state.permissions,
      values: {},
      formId: `plaza-offering-form-${item.id}`,
      onSubmit: async (values) => {
        const created = await apiClient.createRequest({ catalogueItemId: item.id, formData: values });
        modal.hide();
        toast(t(created.approvalPending ? 'pages.workPlaza.requestSubmittedApprovalToast' : 'pages.workPlaza.requestSubmittedToast', { reference: created.reference || t('pages.workPlaza.requestLabel') }), { type: 'success', title: t('pages.workPlaza.requestSubmittedTitle') });
        window.location.hash = plazaHref({ tab: 'requests' });
        return created;
      },
    });
    renderer.mount(modal.el.querySelector('[data-plaza-request-form]'));
    modal.show();
  }

  async function openRequestDetail(id) {
    let request;
    try {
      request = await apiClient.getRequest(id);
    } catch (error) {
      toast(error.message || t('pages.workPlaza.unableLoadRequest'), { type: 'danger' });
      return;
    }
    const modal = openModal({
      title: `${request.reference} - ${request.title}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${renderDecoration(workPlazaRequestStatusBadge(request))}${request.approvalPending ? badge(t('pages.workPlaza.awaitingManagerApproval'), 'warning', 'bi-hourglass-split') : ''}</div>
        <p>${escapeHtml(request.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.offeringLabel'))}</dt><dd>${escapeHtml(request.catalogueItemName || t('pages.workPlaza.serviceRequestFallback'))}</dd></div>
          ${request.estimatedCost !== null && request.estimatedCost !== undefined ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.estimatedCostLabel'))}</dt><dd>${escapeHtml(String(request.estimatedCost))} ${escapeHtml(request.currency || '')}</dd></div>` : ''}
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.statusLabel'))}</dt><dd>${escapeHtml(tOptional(workPlazaRequestStatusBadge(request).labelKey) ?? workPlazaRequestStatusBadge(request).label)}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.submittedLabel'))}</dt><dd>${escapeHtml(formatDateTime(request.createdAt, store.timezone()))}</dd></div>
        </dl>
        ${formDataRowsHtml(request.formData)}
        <div class="mt-3"><h3 class="h6 fw-bold">${escapeHtml(t('pages.workPlaza.updatesTitle'))}</h3>${timelineHtml(request.events || [])}</div>
        ${canOperation('work_plaza_request', 'message', request) ? `<div class="mt-3"><label class="form-label small fw-semibold" for="plaza-request-message">${escapeHtml(t('pages.workPlaza.addFollowUpMessage'))}</label><textarea class="form-control form-control-sm" id="plaza-request-message" rows="3" maxlength="2000" placeholder="${escapeHtml(t('pages.workPlaza.followUpPlaceholder'))}"></textarea><div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div><button type="button" class="btn btn-primary btn-sm mt-2" data-plaza-send-request-message="${escapeHtml(request.id)}"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.sendMessage'))}</button></div>` : ''}
        <div class="d-flex flex-wrap gap-2 mt-3">
          ${canOperation('work_plaza_request', 'cancel', request) ? `<button type="button" class="btn btn-outline-danger btn-sm" data-plaza-request-action="cancel" data-request-id="${escapeHtml(request.id)}">${escapeHtml(t('pages.workPlaza.cancelRequest'))}</button>` : ''}
          ${canOperation('work_plaza_request', 'reopen', request) ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-plaza-request-action="reopen" data-request-id="${escapeHtml(request.id)}">${escapeHtml(t('pages.workPlaza.reopenRequest'))}</button>` : ''}
        </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.close'))}</button>`,
    });
    modal.el.addEventListener('click', async (event) => {
      const send = event.target.closest('[data-plaza-send-request-message]');
      if (send) {
        const body = modal.el.querySelector('#plaza-request-message')?.value || '';
        const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
        if (body.trim().length < 3) { errorEl.textContent = t('pages.workPlaza.enterMessageError'); errorEl.classList.remove('d-none'); return; }
        send.disabled = true;
        try {
          await apiClient.messageRequest(request.id, { body });
          modal.hide();
          toast(t('pages.workPlaza.followUpSentToast'), { type: 'success' });
          await reloadCurrent();
        } catch (error) {
          send.disabled = false;
          errorEl.textContent = error.message || t('pages.workPlaza.unableSendMessage');
          errorEl.classList.remove('d-none');
        }
        return;
      }
      const actionBtn = event.target.closest('[data-plaza-request-action]');
      if (actionBtn) {
        const action = actionBtn.dataset.plazaRequestAction;
        const reason = action === 'cancel' ? window.prompt(t('pages.workPlaza.cancelPrompt')) : '';
        if (action === 'cancel' && !reason) return;
        actionBtn.disabled = true;
        try {
          await apiClient.actionRequest(request.id, { action, reason: reason || '' });
          modal.hide();
          toast(t(action === 'cancel' ? 'pages.workPlaza.requestCancelledToast' : 'pages.workPlaza.requestReopenedToast'), { type: 'success' });
          await reloadCurrent();
        } catch (error) {
          actionBtn.disabled = false;
          toast(error.message || t('pages.workPlaza.unableUpdateRequest'), { type: 'danger' });
        }
      }
    });
    modal.show();
  }

  async function openIncidentDetail(id) {
    let incident;
    try {
      incident = await apiClient.getIncident(id);
    } catch (error) {
      toast(error.message || t('pages.workPlaza.unableOpenIncident'), { type: 'danger' });
      return;
    }
    const feedback = incident.feedback;
    const modal = openModal({
      title: `${incident.number} - ${incident.title}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${renderDecoration(incidentStatusBadge(incident))}${renderDecoration(incidentPriorityBadge(incident))}</div>
        <p>${escapeHtml(incident.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.statusLabel'))}</dt><dd>${escapeHtml(metaLabel('statuses', incident.status, incident.status || ''))}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.createdLabel'))}</dt><dd>${escapeHtml(formatDateTime(incident.createdAt, store.timezone()))}</dd></div>
          ${incident.expectedResponseAt ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.expectedFirstResponseLabel'))}</dt><dd>${escapeHtml(formatDateTime(incident.expectedResponseAt, store.timezone()))}</dd></div>` : ''}
          ${incident.expectedResolutionAt ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.expectedResolutionLabel'))}</dt><dd>${escapeHtml(formatDateTime(incident.expectedResolutionAt, store.timezone()))}</dd></div>` : ''}
          ${incident.resolvedAt ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.workPlaza.resolvedLabel'))}</dt><dd>${escapeHtml(formatDateTime(incident.resolvedAt, store.timezone()))}</dd></div>` : ''}
        </dl>
        ${feedback?.url ? renderAlert({ tone: "info", icon: null, className: "justify-content-between mt-3", contentHtml: `<span>${escapeHtml(t('pages.workPlaza.feedbackPrompt'))}</span><a class="btn btn-sm btn-primary" href="${escapeHtml(feedback.url)}">${escapeHtml(t('pages.workPlaza.giveFeedback'))}</a>` }) : ''}
        <div class="mt-3"><h3 class="h6 fw-bold">${escapeHtml(t('pages.workPlaza.updatesPublicRepliesTitle'))}</h3>${timelineHtml(incident.timeline || [])}</div>
        ${canOperation('work_plaza_incident', 'reply', incident, { capabilityFallback: ['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update'] }) ? `<div class="mt-3"><label class="form-label small fw-semibold" for="plaza-incident-reply">${escapeHtml(t('pages.workPlaza.replyToServiceDesk'))}</label><textarea class="form-control form-control-sm" id="plaza-incident-reply" rows="3" maxlength="5000" placeholder="${escapeHtml(t('pages.workPlaza.replyPlaceholder'))}"></textarea>${incident.replyReopens ?? incident.access?.reply_reopens ? `<div class="form-text">${escapeHtml(t('pages.workPlaza.replyReopensNote'))}</div>` : ''}<div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div><button type="button" class="btn btn-primary btn-sm mt-2" data-plaza-send-incident-reply="${escapeHtml(incident.id)}"><i class="bi bi-reply me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.sendReply'))}</button></div>` : ''}`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.close'))}</button>`,
    });
    modal.el.addEventListener('click', async (event) => {
      const send = event.target.closest('[data-plaza-send-incident-reply]');
      if (!send) return;
      const body = modal.el.querySelector('#plaza-incident-reply')?.value || '';
      const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
      if (body.trim().length < 2) { errorEl.textContent = t('pages.workPlaza.enterReplyError'); errorEl.classList.remove('d-none'); return; }
      send.disabled = true;
      try {
        const before = incident.status;
        const updated = await apiClient.replyIncident(incident.id, { body });
        modal.hide();
        toast(t(['resolved', 'closed'].includes(before) && !['resolved', 'closed'].includes(updated.status) ? 'pages.workPlaza.replyReopenedToast' : 'pages.workPlaza.replySentToast'), { type: 'success' });
        await reloadCurrent();
      } catch (error) {
        send.disabled = false;
        errorEl.textContent = error.message || t('pages.workPlaza.unableSendReply');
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
      title: t(reject ? 'pages.workPlaza.rejectRequestTitle' : 'pages.workPlaza.approveRequestTitle', { reference: request.reference || t('pages.workPlaza.serviceRequestLowerFallback') }),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(request.title || approval.title || '')}</p>
        ${formDataRowsHtml(request.formData)}
        <label class="form-label small fw-semibold mt-3" for="plaza-decision-note">${escapeHtml(t(reject ? 'pages.workPlaza.rejectionReasonLabel' : 'pages.workPlaza.approvalNoteLabel'))}</label>
        <textarea class="form-control form-control-sm" id="plaza-decision-note" rows="3" maxlength="1000" placeholder="${escapeHtml(t(reject ? 'pages.workPlaza.rejectionReasonPlaceholder' : 'pages.workPlaza.approvalNotePlaceholder'))}"></textarea>
        <div class="alert alert-danger small d-none mt-2" data-plaza-modal-error role="alert"></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.cancel'))}</button><button type="button" class="btn ${reject ? 'btn-danger' : 'btn-success'}" data-plaza-save-decision>${escapeHtml(t(reject ? 'pages.workPlaza.rejectRequestSubmit' : 'pages.workPlaza.approveRequestSubmit'))}</button>`,
    });
    modal.el.addEventListener('click', async (event) => {
      const save = event.target.closest('[data-plaza-save-decision]');
      if (!save) return;
      const note = modal.el.querySelector('#plaza-decision-note')?.value.trim() || '';
      const errorEl = modal.el.querySelector('[data-plaza-modal-error]');
      if (reject && note.length < 3) { errorEl.textContent = t('pages.workPlaza.rejectionReasonRequiredError'); errorEl.classList.remove('d-none'); return; }
      save.disabled = true;
      try {
        await apiClient.decideApproval(approval.id, { action, note });
        modal.hide();
        toast(t(reject ? 'pages.workPlaza.requestRejectedToast' : 'pages.workPlaza.requestApprovedToast', { reference: request.reference || t('pages.workPlaza.serviceRequestFallback') }), { type: 'success', title: t('pages.workPlaza.decisionRecordedTitle') });
        await reloadCurrent();
      } catch (error) {
        save.disabled = false;
        errorEl.textContent = error.message || t('pages.workPlaza.unableRecordDecision');
        errorEl.classList.remove('d-none');
      }
    });
    modal.show();
  }

  async function openHelpModal(id) {
    try {
      const article = await apiClient.getHelp(id);
      const modal = openModal({
        title: article.title,
        size: 'modal-lg',
        scrollable: true,
        bodyHtml: `<div class="d-flex flex-wrap gap-2 mb-2">${renderChip({ contentHtml: `${escapeHtml(humanizeKey(article.category || 'other'))}` })}<span class="small text-body-secondary">${escapeHtml(article.reference || '')}</span></div>
          ${article.summary ? `<p class="text-body-secondary">${escapeHtml(article.summary)}</p>` : ''}
          <div class="small tt-pre-wrap" >${escapeHtml(article.body || '')}</div>`,
        footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.workPlaza.close'))}</button>`,
      });
      modal.show();
    } catch (error) {
      toast(error.message || t('pages.workPlaza.unableOpenHelpArticle'), { type: 'danger' });
    }
  }

  async function reloadCurrent() {
    try {
      overview = await apiClient.getOverview();
      await renderTab(tab);
    } catch (error) {
      toast(error.message || t('pages.workPlaza.unableRefresh'), { type: 'danger' });
    }
  }

  async function renderTab(activeTab) {
    const canSubmit = canOperation('work_plaza_overview', 'submit_request', overview);
    if (activeTab === 'offerings') {
      try {
        const data = await apiClient.listCategories();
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
      const data = await apiClient.listRequests();
      requests = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="requests">
        <h2 class="tt-section-title"><i class="bi bi-cart-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.myRequestsHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(requests.length))}` })}</h2>
        ${requests.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-requests-table" aria-label="${escapeHtml(t('pages.workPlaza.myRequestsHeading'))}"></table></div></section>` : renderEmptyState({ title: t('pages.workPlaza.noRequestsYet'), actionsHtml: `<a class="btn btn-sm btn-primary" href="#/plaza">${escapeHtml(t('pages.workPlaza.browseOfferings'))}</a>` })}
      </div>`;
      if (requests.length) renderListTable('#plaza-requests-table', {
        columns: [{ field: 'reference', title: t('pages.workPlaza.columns.request'), sortable: true, formatter: (value, row) => requestCardHtml(row) }],
        rows: requests,
        entityLabel: t('pages.workPlaza.requestsEntity'),
        rowAttributes: (row) => ({ 'data-plaza-request-row': row.id }),
      });
      return;
    }
    if (activeTab === 'products') {
      const canManageProducts = canOperation('work_plaza_overview', 'manage_products', overview);
      productScope = canManageProducts && navCtx.query?.scope === 'all' ? 'all' : 'own';
      const data = await apiClient.listProducts(productScope === 'all' ? { scope: 'all' } : {});
      products = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="products">
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
          <h2 class="tt-section-title mb-0"><i class="bi bi-box-seam me-1" aria-hidden="true"></i>${escapeHtml(t(productScope === 'all' ? 'pages.workPlaza.productInventoryHeading' : 'pages.workPlaza.myProductsHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(products.length))}` })}</h2>
          ${canManageProducts ? `<div class="btn-group btn-group-sm" role="group" aria-label="${escapeHtml(t('pages.workPlaza.inventoryScopeAria'))}"><a class="btn btn-outline-secondary${productScope === 'own' ? ' active' : ''}" href="${plazaHref({ tab: 'products' })}">${escapeHtml(t('pages.workPlaza.myProductsHeading'))}</a><a class="btn btn-outline-secondary${productScope === 'all' ? ' active' : ''}" href="${plazaHref({ tab: 'products', scope: 'all' })}">${escapeHtml(t('pages.workPlaza.allProducts'))}</a></div>` : ''}
        </div>
        <p class="small text-body-secondary">${escapeHtml(t('pages.workPlaza.productsIntro'))}</p>
        <div id="plaza-products-list"></div>
      </div>`;
      renderProductsList();
      return;
    }
    if (activeTab === 'incidents') {
      const data = await apiClient.listIncidents();
      incidents = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="incidents">
        <h2 class="tt-section-title"><i class="bi bi-ticket-perforated me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.myIncidentsHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(incidents.length))}` })}</h2>
        ${incidents.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-incidents-table" aria-label="${escapeHtml(t('pages.workPlaza.myIncidentsHeading'))}"></table></div></section>` : renderEmptyState({ title: t('pages.workPlaza.noIncidents') })}
      </div>`;
      if (incidents.length) renderListTable('#plaza-incidents-table', {
        columns: [{ field: 'number', title: t('pages.workPlaza.columns.incident'), sortable: true, formatter: (value, row) => incidentCardHtml(row) }],
        rows: incidents,
        entityLabel: t('pages.workPlaza.incidentsEntity'),
        rowAttributes: (row) => ({ 'data-plaza-incident-row': row.id }),
      });
      return;
    }
    if (activeTab === 'approvals') {
      if (!canOperation('work_plaza_overview', 'view_approvals', overview)) {
        shell.contentEl.innerHTML = `<div data-work-plaza-tab="approvals">${renderEmptyState({ title: t('pages.workPlaza.approvalsUnavailable') })}</div>`;
        return;
      }
      const data = await apiClient.listApprovals();
      approvals = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="approvals">
        <h2 class="tt-section-title"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.approvalInboxHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(approvals.length))}` })}</h2>
        <p class="small text-body-secondary">${escapeHtml(t('pages.workPlaza.approvalInboxIntro'))}</p>
        <div id="plaza-approvals-list"></div>
      </div>`;
      renderApprovals();
      return;
    }
    if (activeTab === 'feedback') {
      const data = await apiClient.listFeedback();
      feedback = Array.isArray(data.items) ? data.items : [];
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="feedback">
        <h2 class="tt-section-title"><i class="bi bi-chat-heart me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.feedbackHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(feedback.length))}` })}</h2>
        ${feedback.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="plaza-feedback-table" aria-label="${escapeHtml(t('pages.workPlaza.feedbackHeading'))}"></table></div></section>` : renderEmptyState({ title: t('pages.workPlaza.noFeedback') })}
      </div>`;
      if (feedback.length) renderListTable('#plaza-feedback-table', {
        columns: [{ field: 'ticketNumber', title: t('pages.workPlaza.columns.feedback'), sortable: true, formatter: (value, row) => feedbackCardHtml(row) }],
        rows: feedback,
        entityLabel: t('pages.workPlaza.feedbackEntity'),
        rowAttributes: (row) => ({ 'data-plaza-feedback-row': row.id }),
      });
      return;
    }
    const data = await apiClient.listHelp();
    helpArticles = Array.isArray(data.items) ? data.items : [];
    shell.contentEl.innerHTML = `<div data-work-plaza-tab="help">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2"><h2 class="tt-section-title mb-0"><i class="bi bi-question-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workPlaza.helpArticlesHeading'))} ${renderChip({ contentHtml: `${escapeHtml(String(helpArticles.length))}` })}</h2></div>
      <div id="plaza-help-list"></div>
    </div>`;
    renderHelpCards();
  }

  try {
    overview = await apiClient.getOverview();
    if (!navCtx.isCurrent()) return;
    shell.setHeader({
      title: t('pages.workPlaza.title'),
      subtitle: t('pages.workPlaza.portalSubtitle', { tenant: overview.portal.tenantName }),
      actionsHtml: '',
    });
    await renderTab(tab);
  } catch (error) {
    shell.contentEl.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", contentHtml: `${escapeHtml(error?.message || t('pages.workPlaza.unableLoadTitle'))}` });
    return;
  }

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
      if (!(await confirmDialog({ title: t('pages.workPlaza.markRemovedConfirmTitle'), message: t('pages.workPlaza.markRemovedConfirmMessage', { product: product.offeringName || t('pages.workPlaza.thisProductFallback'), user: product.userName || t('pages.workPlaza.thisUserFallback') }), confirmLabel: t('pages.workPlaza.markRemovedConfirmLabel'), variant: 'danger' }))) return;
      try {
        await apiClient.updateProduct(product.id, { status: 'removed', note: t('pages.workPlaza.markRemovedNote') });
        toast(t('pages.workPlaza.productMarkedRemovedToast'), { type: 'success' });
        await reloadCurrent();
      } catch (error) {
        toast(error.message || t('pages.workPlaza.unableUpdateProduct'), { type: 'danger' });
      }
      return;
    }
    const loadMore = event.target.closest('[data-plaza-load-more]');
    if (loadMore) {
      loadMore.disabled = true;
      const nextOffset = offeringState.items.length;
      try {
        const data = await apiClient.listCatalogue({ category: offeringState.category, search: offeringState.search, limit: offeringState.limit, offset: nextOffset });
        const incoming = Array.isArray(data.items) ? data.items : [];
        offeringState.items = [...offeringState.items, ...incoming];
        offeringState.total = Number(data.total || offeringState.total);
        offerings = offeringState.items;
        renderOfferingCards();
      } catch (error) {
        loadMore.disabled = false;
        toast(error.message || t('pages.workPlaza.unableLoadMoreOfferings'), { type: 'danger' });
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
  shell.contentEl.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    const help = event.target.closest('[data-plaza-help-open]');
    if (!help || event.target !== help) return;
    event.preventDefault();
    openHelpModal(help.dataset.plazaHelpOpen);
  });
}

function mountWorkPlazaSlot(api, tab) {
  const root = document.createElement('div');
  root.className = 'tt-work-plaza-widget';
  const contentEl = document.createElement('div');
  contentEl.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.workPlaza.loading'))}</div></div>`;
  root.appendChild(contentEl);
  setTimeout(() => {
    void renderWorkPlazaScreen(api, tab, root, contentEl).catch((error) => {
      contentEl.innerHTML = renderAlert({ tone: 'danger', icon: null, role: 'alert', contentHtml: escapeHtml(error?.message || t('pages.workPlaza.unableLoadTitle')) });
    });
  }, 0);
  return root;
}

export async function workPlazaOfferingsSlot(api) { return mountWorkPlazaSlot(api, 'offerings'); }
export async function workPlazaRequestsSlot(api) { return mountWorkPlazaSlot(api, 'requests'); }
export async function workPlazaProductsSlot(api) { return mountWorkPlazaSlot(api, 'products'); }
export async function workPlazaIncidentsSlot(api) { return mountWorkPlazaSlot(api, 'incidents'); }
export async function workPlazaApprovalsSlot(api) { return mountWorkPlazaSlot(api, 'approvals'); }
export async function workPlazaFeedbackSlot(api) { return mountWorkPlazaSlot(api, 'feedback'); }
export async function workPlazaHelpSlot(api) { return mountWorkPlazaSlot(api, 'help'); }

export function registerWorkPlazaSlots() {
  registerFrameworkSlot('work-plaza-offerings', workPlazaOfferingsSlot);
  registerFrameworkSlot('work-plaza-requests', workPlazaRequestsSlot);
  registerFrameworkSlot('work-plaza-products', workPlazaProductsSlot);
  registerFrameworkSlot('work-plaza-incidents', workPlazaIncidentsSlot);
  registerFrameworkSlot('work-plaza-approvals', workPlazaApprovalsSlot);
  registerFrameworkSlot('work-plaza-feedback', workPlazaFeedbackSlot);
  registerFrameworkSlot('work-plaza-help', workPlazaHelpSlot);
}

registerWorkPlazaSlots();
