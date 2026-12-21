import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { escapeHtml, badge, toast, formatDateTime, formatDuration } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { attachRequesterAutocomplete } from '../ui/requester-autocomplete.js';
import { contactButton } from '../ui/contacts.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { initServerTable, refreshServerTable } from '../ui/table.js';
import { renderDecoration } from '../ui/decoration.js';
import { serviceRequestStatusBadge } from '../ui/decorators/service-requests.js';
import { incidentPriorityBadge } from '../ui/decorators/incidents.js';
import { slaStateBadge } from '../ui/decorators/sla.js';
import { renderFilterBar, renderChip, renderLinkChip } from '../ui/components.js';
import { metaLabel } from '../ui/meta.js';

function serviceRequestSlaHtml(sla) {
  if (!sla) return '';
  const sourceLabels = { service_request_policy: 'Service request policy', contract: 'Contract entitlement', priority_sla: 'Priority SLA' };
  const tz = store.timezone();
  return `<div class="tt-rule-test-result mt-3" data-service-request-sla>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
      <h3 class="h6 fw-bold mb-0"><i class="bi bi-hourglass-split me-1 text-primary" aria-hidden="true"></i>Service request SLA clocks</h3>
      <span class="small text-body-secondary">${escapeHtml(sourceLabels[sla.policySource] || sla.policySource || 'Service request policy')} &middot; Calendar: ${escapeHtml(sla.calendarName || '24/7 fallback')} (${escapeHtml(sla.calendarTimezone || 'UTC')})</span>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-2">
      ${(() => { const b = slaStateBadge(sla.responseState, { icon: 'bi-reply' }); return renderDecoration({ ...b, label: `Response ${sla.responseTargetMinutes} min - ${b.label}` }); })()}
      ${(() => { const b = slaStateBadge(sla.resolutionState, { icon: 'bi-check2-circle' }); return renderDecoration({ ...b, label: `Fulfilment ${sla.resolutionTargetMinutes} min - ${b.label}` }); })()}
      ${sla.paused ? badge(`Paused ${formatDuration(sla.pausedMs || 0)}`, 'warning', 'bi-pause-circle') : ''}
      ${sla.nearBreach ? badge('Near breach', 'warning', 'bi-hourglass-split') : ''}
    </div>
    <div class="small text-body-secondary">
      Response due ${escapeHtml(formatDateTime(sla.responseDueAt, tz))}${sla.firstResponseAt ? ` &middot; first response ${escapeHtml(formatDateTime(sla.firstResponseAt, tz))}` : ''}
      &middot; Fulfilment due ${escapeHtml(formatDateTime(sla.resolutionDueAt, tz))}${sla.resolvedAt ? ` &middot; fulfilled ${escapeHtml(formatDateTime(sla.resolvedAt, tz))}` : ''}
    </div>
    ${Array.isArray(sla.pauseHistory) && sla.pauseHistory.length ? `<div class="small text-body-secondary mt-1"><strong>Pause history:</strong> ${sla.pauseHistory.map((entry) => `${escapeHtml(String(entry.status || '').replace(/_/g, ' '))} at ${escapeHtml(formatDateTime(entry.pausedAt, tz))}${entry.resumedAt ? ' -> ' + escapeHtml(formatDateTime(entry.resumedAt, tz)) : ' (ongoing)'}`).join(' &middot; ')}</div>` : ''}
  </div>`;
}

export async function renderServiceRequestsPage(navCtx) {
  const canCreate = store.can('app:tiny_tickets:service_requests.create') || store.can('app:tiny_tickets:service_requests.manage');
  const shell = renderShell({
    path: '/service-requests', title: 'Service requests', subtitle: 'Catalogue requests, approval and fulfilment - separate from incidents.',
    actionsHtml: canCreate ? '<button class="btn btn-primary" data-action="new-sr"><i class="bi bi-plus-lg me-1"></i>New request</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading service requests...</div></div>',
  });
  const isStaff = store.can('app:tiny_tickets:service_requests.viewAll') || store.can('app:tiny_tickets:service_requests.manage') || store.can('app:tiny_tickets:service_requests.viewGroup');
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const queueFilter = navCtx.query?.supportGroupId || '';
  const requestParams = () => ({ ...(openedBy === 'me' ? { openedBy: 'me' } : {}), ...(queueFilter ? { supportGroupId: queueFilter } : {}) });
  const groups = store.state.meta?.groups || [];
  const requestHref = (id) => `#/service-requests?open=${encodeURIComponent(id)}`;

  shell.contentEl.innerHTML = `${isStaff ? renderFilterBar({
    ariaLabel: 'Filter service requests',
    filtersHtml: `<div class="tt-filter"><label for="sr-opened-by">Opened by</label><select class="form-select" id="sr-opened-by"><option value="">Anyone</option><option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option></select></div><div class="tt-filter"><label for="sr-queue-filter">Support queue</label><select class="form-select" id="sr-queue-filter"><option value="">All visible queues</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${queueFilter === g.id ? ' selected' : ''}>${escapeHtml(g.name)}</option>`).join('')}</select></div>`,
  }) : ''}
    <section class="tt-card tt-table-card" aria-label="Service requests list">
      <div class="tt-card-body tt-card-body-flush">
        <table id="service-requests-table" aria-label="Service requests"></table>
      </div>
    </section>`;

  const columns = [
    {
      field: 'reference',
      title: 'Request',
      sortable: true,
      class: 'tt-col-request',
      formatter: (value, row) => {
        const href = requestHref(row.id);
        return `
          <div data-sr-card="${escapeHtml(row.id)}">
            <a class="tt-ticket-number" href="${href}" data-action="open-sr" data-id="${escapeHtml(row.id)}">${escapeHtml(row.reference)}</a>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}" data-action="open-sr" data-id="${escapeHtml(row.id)}">${escapeHtml(row.title)}</a></div>
            <div class="tt-change-reason">${escapeHtml(row.description || '')}</div>
          </div>`;
      },
    },
    {
      field: 'status',
      title: 'Status',
      sortable: true,
      class: 'tt-col-status',
      width: 160,
      formatter: (value, row) => `${renderDecoration(serviceRequestStatusBadge(row.status))}
        <span class="d-block mt-1">${renderDecoration(incidentPriorityBadge(row))}</span>`,
    },
    {
      field: 'createdAt',
      title: 'Details',
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-box-seam" aria-hidden="true"></i>${escapeHtml(row.catalogueItemName || metaLabel('serviceCatalog', row.catalogItem, row.catalogItem || ''))}</span>
          <span><i class="bi bi-person" aria-hidden="true"></i>Requester: ${escapeHtml(row.requesterName || '')}</span>
          ${row.supportGroupName ? `<span><i class="bi bi-people" aria-hidden="true"></i>Queue: ${escapeHtml(row.supportGroupName)}</span>` : ''}
          ${row.assigneeName ? `<span><i class="bi bi-person-check" aria-hidden="true"></i>Assignee: ${escapeHtml(row.assigneeName)}</span>` : ''}
        </div>`,
    },
  ];

  initServerTable('#service-requests-table', {
    entityLabel: 'service requests',
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: 'Search service requests...',
    rowAttributes: (row) => ({ 'data-sr-row': row.id }),
    onRowClick: (row) => openDetail(row.id),
    queryParams: requestParams,
    fetchPage: (params) => dataSource.listServiceRequests({ ...params, table: '1', ...requestParams() }).then((page) => {
      const rows = Array.isArray(page?.rows) ? page.rows : Array.isArray(page?.items) ? page.items : [];
      return { total: typeof page?.total === 'number' ? page.total : rows.length, rows };
    }),
    onError: (error) => {
      if (error && error.status !== 401) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load service requests');
    },
  });

  if (navCtx.query?.open && navCtx.isCurrent()) {
    openDetail(navCtx.query.open);
  }
  async function openDetail(id) {
    try {
      const r = await dataSource.getServiceRequest(id);
      const actions = [];
      if (r.status === 'new' && store.can('app:tiny_tickets:service_requests.approve')) actions.push('approve','reject');
      if (['new','approved'].includes(r.status) && store.can('app:tiny_tickets:service_requests.manage')) actions.push('start');
      if (['approved','in_progress'].includes(r.status) && store.can('app:tiny_tickets:service_requests.manage')) actions.push('fulfill');
      if (!['fulfilled','rejected','cancelled'].includes(r.status)) actions.push('cancel');
      if (['rejected','cancelled'].includes(r.status)) actions.push('reopen');
      const modal = openModal({ title: `${r.reference} - ${r.title}`, bodyHtml: `<div class="mb-2">${renderDecoration(serviceRequestStatusBadge(r.status))}</div><p>${escapeHtml(r.description)}</p><dl class="tt-info-list"><div class="tt-info-row"><dt>Requester</dt><dd>${contactButton(r.requestedById, r.requesterName)} &middot; ${escapeHtml(r.requesterEmail)}${r.requesterJobTitle ? `<div class="tt-cell-sub">${escapeHtml(r.requesterJobTitle)}</div>` : ''}${r.requesterPhone ? `<div class="tt-cell-sub">${escapeHtml(r.requesterPhone)}</div>` : ''}${r.requesterLocation ? `<div class="tt-cell-sub">${escapeHtml(r.requesterLocation)}</div>` : ''}</dd></div><div class="tt-info-row"><dt>Catalogue item</dt><dd>${escapeHtml(r.catalogueItemName || metaLabel('serviceCatalog', r.catalogItem, r.catalogItem || ''))}${r.catalogueItemVersion ? ` ${renderChip({ contentHtml: `v${escapeHtml(String(r.catalogueItemVersion))}` })}` : ''}</dd></div>${r.estimatedCost !== null && r.estimatedCost !== undefined ? `<div class="tt-info-row"><dt>Estimated cost</dt><dd>${escapeHtml(String(r.estimatedCost))} ${escapeHtml(r.currency || '')}</dd></div>` : ''}${r.approvalPolicy?.required ? `<div class="tt-info-row"><dt>Approval policy</dt><dd>${escapeHtml(r.approvalPolicy.approverType || 'required')}${r.approvalPolicy.thresholdCost !== null && r.approvalPolicy.thresholdCost !== undefined ? ` &middot; threshold ${escapeHtml(String(r.approvalPolicy.thresholdCost))}` : ''}</dd></div>` : ''}<div class="tt-info-row"><dt>Support queue</dt><dd>${escapeHtml(r.supportGroupName || r.supportGroupId || '-')}${r.assigneeName ? ` ${renderChip({ label: r.assigneeName })}` : ''}</dd></div><div class="tt-info-row"><dt>Category</dt><dd>${escapeHtml(metaLabel('serviceRequestCategories', r.category, r.category || ''))}</dd></div><div class="tt-info-row"><dt>CIs</dt><dd>${(r.assets||[]).map(a=>renderLinkChip({ className: 'me-1', href: `#/${store.can('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(a.id)}`, label: a.ciNumber + ' - ' + a.name })).join('') || '-'}</dd></div></dl>${serviceRequestSlaHtml(r.sla)}${r.formData && Object.keys(r.formData).length ? `<div class="mt-3"><h3 class="h6 fw-bold">Submitted request fields</h3><dl class="tt-info-list">${Object.entries(r.formData).map(([k,v])=>`<div class="tt-info-row"><dt>${escapeHtml(k)}</dt><dd>${escapeHtml(Array.isArray(v) ? v.map((entry) => (entry && typeof entry === 'object' ? `${entry.ciNumber || ''} ${entry.name || ''}`.trim() : String(entry))).join(', ') : (v && typeof v === 'object' ? `${v.ciNumber || ''} ${v.name || ''}`.trim() : (v === null || v === undefined ? '-' : String(v))))}</dd></div>`).join('')}</dl></div>` : ''}${actions.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${actions.map(a=>`<button class="btn btn-sm btn-${a==='cancel'||a==='reject'?'danger':'primary'}" data-sr-action="${a}">${a}</button>`).join('')}</div>` : ''}` });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'service_request',
        entityId: r.id,
        canUpload: store.can('app:tiny_tickets:service_requests.manage') || store.can('app:tiny_tickets:service_requests.create'),
      }));
      appendWorkflowPanel(shell, { parentType: 'service_request', parentId: r.id, container: modal.body });
      modal.el.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-sr-action]'); if (!b) return;
        const action = b.dataset.srAction; const note = ['reject','cancel','fulfill'].includes(action) ? window.prompt(action === 'fulfill' ? 'Fulfilment notes?' : `${action} reason?`) : '';
        if (['reject','cancel'].includes(action) && !note) return;
        try { await dataSource.actionServiceRequest(id, { action, reason: note || '', note: note || '' }); modal.hide(); refreshServerTable('#service-requests-table', { resetPage: true }); toast(`Request ${action}ed.`, { type: 'success' }); } catch (err) { toast(err.message || 'Action failed.', { type: 'danger' }); }
      });
      modal.show();
    } catch (e) { toast(e.message || 'Unable to open request.', { type: 'danger' }); }
  }
  async function refreshRequests() {
    refreshServerTable('#service-requests-table', { resetPage: true });
  }

  async function openLegacyNewRequest() {
    try {
      const created = await openFormModal({ title: 'New service request', formName: 'service_request', values: { catalogItem: 'other', category: 'other', priority: 'medium', assetIds: [] }, submitLabel: 'Submit request', onRenderer: (renderer) => attachRequesterAutocomplete(renderer), onSubmit: (v) => dataSource.createServiceRequest(v) });
      if (created) { toast(`${created.reference} submitted.`, { type: 'success' }); await refreshRequests(); }
    } catch (err) { toast(err.message || 'Unable to create request.', { type: 'danger' }); }
  }

  async function openNewRequest() {
    let catalog;
    try { catalog = await dataSource.getServiceCatalog(); } catch (err) { catalog = { items: [] }; }
    const items = Array.isArray(catalog?.items) ? catalog.items : [];
    if (!items.length) { await openLegacyNewRequest(); return; }
    let ciReferences = [];
    if (items.some((item) => (item.formFields || []).some((field) => field.type === 'ci-select' || field.type === 'ci-multiselect'))) {
      try {
        const response = await dataSource.listAssets();
        ciReferences = (response.rows || []).map((asset) => ({
          id: asset.id, ciNumber: asset.ciNumber, name: asset.name, type: asset.type,
          label: `${asset.ciNumber || asset.id} - ${asset.name || ''}`,
        }));
      } catch (error) {
        ciReferences = [];
      }
    }
    const modal = openModal({
      title: 'New service request',
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<div class="mb-3"><label class="form-label fw-semibold" for="sr-catalogue-select">Service catalogue item</label><select class="form-select" id="sr-catalogue-select">${items.map((item) => `<option value="${escapeHtml(item.id)}">${escapeHtml(item.name)}${item.category ? ` &middot; ${escapeHtml(item.category)}` : ''}</option>`).join('')}</select><div class="form-text" data-sr-cat-desc></div></div><div data-sr-cat-form-host></div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    const select = modal.el.querySelector('#sr-catalogue-select');
    const descEl = modal.el.querySelector('[data-sr-cat-desc]');
    const host = modal.el.querySelector('[data-sr-cat-form-host]');
    let renderedItemId = '';
    const renderItemForm = () => {
      const item = items.find((x) => x.id === select.value) || items[0];
      if (!item) return;
      renderedItemId = item.id;
      descEl.textContent = item.description || 'Complete the request fields below.';
      const fields = Array.isArray(item.formFields) && item.formFields.length
        ? item.formFields
        : [{ name: 'title', label: 'Summary', type: 'text', required: true, col: 12 }, { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12, rows: 3 }];
      const renderer = new FormRenderer({
        form: { id: `catalogue-${item.code || item.id}`, fields, submitLabel: 'Submit request' },
        meta: { ...store.state.meta, ciReferences },
        permissions: store.state.permissions,
        values: {},
        formId: `sr-cat-form-${item.id}`,
        onSubmit: async (values) => {
          const created = await dataSource.createServiceRequest({ catalogueItemId: item.id, formData: values });
          if (created) {
            modal.hide();
            toast(`${created.reference || 'Request'} submitted from ${created.catalogueItemName || item.name}.`, { type: 'success' });
            await refreshRequests();
          }
        },
      });
      host.innerHTML = '';
      renderer.mount(host);
      attachRequesterAutocomplete(renderer);
    };
    select.addEventListener('change', renderItemForm);
    renderItemForm();
    modal.show();
  }

  shell.contentEl.addEventListener('change', (e) => {
    if (e.target.id !== 'sr-opened-by' && e.target.id !== 'sr-queue-filter') return;
    const opened = shell.contentEl.querySelector('#sr-opened-by')?.value || '';
    const queue = shell.contentEl.querySelector('#sr-queue-filter')?.value || '';
    const q = new URLSearchParams();
    if (opened === 'me') q.set('openedBy', 'me');
    if (queue !== '') q.set('supportGroupId', queue);
    window.location.hash = `#/service-requests${q.toString() ? '?' + q.toString() : ''}`;
  });
  shell.app.addEventListener('click', async (e) => {
    if (e.target.closest('[data-action="new-sr"]')) {
      await openNewRequest();
      return;
    }
    const trigger = e.target.closest('[data-action="open-sr"]');
    if (trigger) {
      e.preventDefault();
      openDetail(trigger.dataset.id);
    }
  });
}
