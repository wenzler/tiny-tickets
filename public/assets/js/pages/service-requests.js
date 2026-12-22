import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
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
import { t } from '../i18n/messages.js';

function serviceRequestSlaHtml(sla) {
  if (!sla) return '';
  const sourceLabels = {
    service_request_policy: t('pages.serviceRequests.sourceServiceRequestPolicy'),
    contract: t('pages.serviceRequests.sourceContract'),
    priority_sla: t('pages.serviceRequests.sourcePrioritySla'),
  };
  const tz = store.timezone();
  const pauseHistory = Array.isArray(sla.pauseHistory) ? sla.pauseHistory.map((entry) => {
    const status = String(entry.status || '').replace(/_/g, ' ');
    const paused = formatDateTime(entry.pausedAt, tz);
    return entry.resumedAt
      ? t('pages.serviceRequests.pauseEntryResumed', { status, paused, resumed: formatDateTime(entry.resumedAt, tz) })
      : t('pages.serviceRequests.pauseEntryOngoing', { status, paused });
  }).join(' - ') : '';
  return `<div class="tt-rule-test-result mt-3" data-service-request-sla>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
      <h3 class="h6 fw-bold mb-0"><i class="bi bi-hourglass-split me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.serviceRequests.slaClocksTitle'))}</h3>
      <span class="small text-body-secondary">${escapeHtml(sourceLabels[sla.policySource] || sla.policySource || t('pages.serviceRequests.sourceServiceRequestPolicy'))} - ${escapeHtml(t('pages.serviceRequests.slaCalendar', { calendar: sla.calendarName || t('pages.serviceRequests.fallbackCalendar'), timezone: sla.calendarTimezone || 'UTC' }))}</span>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-2">
      ${(() => { const b = slaStateBadge(sla.responseState, { icon: 'bi-reply' }); const stateLabel = b.labelKey ? t(b.labelKey) : b.label; return renderDecoration({ ...b, label: t('pages.serviceRequests.slaResponse', { target: sla.responseTargetMinutes, label: stateLabel }), labelKey: null }); })()}
      ${(() => { const b = slaStateBadge(sla.resolutionState, { icon: 'bi-check2-circle' }); const stateLabel = b.labelKey ? t(b.labelKey) : b.label; return renderDecoration({ ...b, label: t('pages.serviceRequests.slaFulfilment', { target: sla.resolutionTargetMinutes, label: stateLabel }), labelKey: null }); })()}
      ${sla.paused ? badge(t('pages.serviceRequests.slaPaused', { duration: formatDuration(sla.pausedMs || 0) }), 'warning', 'bi-pause-circle') : ''}
      ${sla.nearBreach ? badge(t('pages.serviceRequests.nearBreach'), 'warning', 'bi-hourglass-split') : ''}
    </div>
    <div class="small text-body-secondary">
      ${escapeHtml(t('pages.serviceRequests.responseDue', { due: formatDateTime(sla.responseDueAt, tz) }))}${sla.firstResponseAt ? ` - ${escapeHtml(t('pages.serviceRequests.firstResponse', { when: formatDateTime(sla.firstResponseAt, tz) }))}` : ''}
      - ${escapeHtml(t('pages.serviceRequests.fulfilmentDue', { due: formatDateTime(sla.resolutionDueAt, tz) }))}${sla.resolvedAt ? ` - ${escapeHtml(t('pages.serviceRequests.fulfilledAt', { when: formatDateTime(sla.resolvedAt, tz) }))}` : ''}
    </div>
    ${pauseHistory ? `<div class="small text-body-secondary mt-1"><strong>${escapeHtml(t('pages.serviceRequests.pauseHistory'))}</strong> ${escapeHtml(pauseHistory)}</div>` : ''}
  </div>`;
}

const ACTION_KEYS = {
  approve: { label: 'actionApprove', toast: 'toastApproved' },
  reject: { label: 'actionReject', toast: 'toastRejected' },
  start: { label: 'actionStart', toast: 'toastStarted' },
  fulfill: { label: 'actionFulfill', toast: 'toastFulfilled' },
  cancel: { label: 'actionCancel', toast: 'toastCancelled' },
  reopen: { label: 'actionReopen', toast: 'toastReopened' },
};

function actionLabel(action) {
  const entry = ACTION_KEYS[action];
  return entry ? t(`pages.serviceRequests.${entry.label}`) : action;
}

function actionToast(action) {
  const entry = ACTION_KEYS[action];
  return entry ? t(`pages.serviceRequests.${entry.toast}`) : t('pages.serviceRequests.actionFailed');
}

export async function renderServiceRequestsPage(navCtx) {
  const canCreate = hasCapability('app:tiny_tickets:service_requests.create') || hasCapability('app:tiny_tickets:service_requests.manage');
  const shell = renderShell({
    path: '/service-requests', title: t('pages.serviceRequests.title'), subtitle: t('pages.serviceRequests.subtitle'),
    actionsHtml: canCreate ? `<button class="btn btn-primary" data-action="new-sr"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.serviceRequests.newRequest'))}</button>` : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.serviceRequests.loading'))}</div></div>`,
  });
  const isStaff = hasCapability('app:tiny_tickets:service_requests.viewAll') || hasCapability('app:tiny_tickets:service_requests.manage') || hasCapability('app:tiny_tickets:service_requests.viewGroup');
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const queueFilter = navCtx.query?.supportGroupId || '';
  const requestParams = () => ({ ...(openedBy === 'me' ? { openedBy: 'me' } : {}), ...(queueFilter ? { supportGroupId: queueFilter } : {}) });
  const groups = store.state.meta?.groups || [];
  const requestHref = (id) => `#/service-requests?open=${encodeURIComponent(id)}`;

  shell.contentEl.innerHTML = `${isStaff ? renderFilterBar({
    ariaLabel: t('pages.serviceRequests.filterAria'),
    filtersHtml: `<div class="tt-filter"><label for="sr-opened-by">${escapeHtml(t('pages.serviceRequests.openedBy'))}</label><select class="form-select" id="sr-opened-by"><option value="">${escapeHtml(t('pages.serviceRequests.anyone'))}</option><option value="me"${openedBy === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.serviceRequests.openedByMe'))}</option></select></div><div class="tt-filter"><label for="sr-queue-filter">${escapeHtml(t('pages.serviceRequests.supportQueue'))}</label><select class="form-select" id="sr-queue-filter"><option value="">${escapeHtml(t('pages.serviceRequests.allQueues'))}</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${queueFilter === g.id ? ' selected' : ''}>${escapeHtml(g.name)}</option>`).join('')}</select></div>`,
  }) : ''}
    <section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.serviceRequests.listAria'))}">
      <div class="tt-card-body tt-card-body-flush">
        <table id="service-requests-table" aria-label="${escapeHtml(t('pages.serviceRequests.tableAria'))}"></table>
      </div>
    </section>`;

  const columns = [
    {
      field: 'reference',
      title: t('pages.serviceRequests.colRequest'),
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
      title: t('pages.serviceRequests.colStatus'),
      sortable: true,
      class: 'tt-col-status',
      width: 160,
      formatter: (value, row) => `${renderDecoration(serviceRequestStatusBadge(row.status))}
        <span class="d-block mt-1">${renderDecoration(incidentPriorityBadge(row))}</span>`,
    },
    {
      field: 'createdAt',
      title: t('pages.serviceRequests.colDetails'),
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-box-seam" aria-hidden="true"></i>${escapeHtml(row.catalogueItemName || metaLabel('serviceCatalog', row.catalogItem, row.catalogItem || ''))}</span>
          <span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(t('pages.serviceRequests.requester', { name: row.requesterName || '' }))}</span>
          ${row.supportGroupName ? `<span><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('pages.serviceRequests.queue', { name: row.supportGroupName }))}</span>` : ''}
          ${row.assigneeName ? `<span><i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(t('pages.serviceRequests.assignee', { name: row.assigneeName }))}</span>` : ''}
        </div>`,
    },
  ];

  initServerTable('#service-requests-table', {
    entityLabel: t('pages.serviceRequests.entity'),
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: t('pages.serviceRequests.searchPlaceholder'),
    rowAttributes: (row) => ({ 'data-sr-row': row.id }),
    onRowClick: (row) => openDetail(row.id),
    queryParams: requestParams,
    fetchPage: (params) => dataSource.listServiceRequests({ ...params, table: '1', ...requestParams() }).then((page) => {
      const rows = Array.isArray(page?.rows) ? page.rows : Array.isArray(page?.items) ? page.items : [];
      return { total: typeof page?.total === 'number' ? page.total : rows.length, rows };
    }),
    onError: (error) => {
      if (error && error.status !== 401) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.serviceRequests.unableLoad'));
    },
  });

  if (navCtx.query?.open && navCtx.isCurrent()) {
    openDetail(navCtx.query.open);
  }
  async function openDetail(id) {
    try {
      const r = await dataSource.getServiceRequest(id);
      const actions = [];
      const canAction = (operation, fallback) => canOperation('service_request', operation, r, { capabilityFallback: fallback });
      if (r.status === 'new' && canAction('approve', 'app:tiny_tickets:service_requests.approve')) actions.push('approve','reject');
      if (['new','approved'].includes(r.status) && canAction('start', 'app:tiny_tickets:service_requests.manage')) actions.push('start');
      if (['approved','in_progress'].includes(r.status) && canAction('fulfill', 'app:tiny_tickets:service_requests.manage')) actions.push('fulfill');
      if (!['fulfilled','rejected','cancelled'].includes(r.status) && canAction('cancel', 'app:tiny_tickets:service_requests.manage')) actions.push('cancel');
      if (['rejected','cancelled'].includes(r.status) && canAction('reopen', 'app:tiny_tickets:service_requests.manage')) actions.push('reopen');
      const modal = openModal({ title: `${r.reference} - ${r.title}`, bodyHtml: `<div class="mb-2">${renderDecoration(serviceRequestStatusBadge(r.status))}</div><p>${escapeHtml(r.description)}</p><dl class="tt-info-list"><div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.requesterLabel'))}</dt><dd>${contactButton(r.requestedById, r.requesterName)} - ${escapeHtml(r.requesterEmail)}${r.requesterJobTitle ? `<div class="tt-cell-sub">${escapeHtml(r.requesterJobTitle)}</div>` : ''}${r.requesterPhone ? `<div class="tt-cell-sub">${escapeHtml(r.requesterPhone)}</div>` : ''}${r.requesterLocation ? `<div class="tt-cell-sub">${escapeHtml(r.requesterLocation)}</div>` : ''}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.catalogueItem'))}</dt><dd>${escapeHtml(r.catalogueItemName || metaLabel('serviceCatalog', r.catalogItem, r.catalogItem || ''))}${r.catalogueItemVersion ? ` ${renderChip({ contentHtml: `v${escapeHtml(String(r.catalogueItemVersion))}` })}` : ''}</dd></div>${r.estimatedCost !== null && r.estimatedCost !== undefined ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.estimatedCost'))}</dt><dd>${escapeHtml(String(r.estimatedCost))} ${escapeHtml(r.currency || '')}</dd></div>` : ''}${r.approvalPolicy?.required ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.approvalPolicy'))}</dt><dd>${escapeHtml(r.approvalPolicy.approverType || 'required')}${r.approvalPolicy.thresholdCost !== null && r.approvalPolicy.thresholdCost !== undefined ? ` - ${escapeHtml(t('pages.serviceRequests.threshold', { value: r.approvalPolicy.thresholdCost }))}` : ''}</dd></div>` : ''}<div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.supportQueue'))}</dt><dd>${escapeHtml(r.supportGroupName || r.supportGroupId || '-')}${r.assigneeName ? ` ${renderChip({ label: r.assigneeName })}` : ''}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.category'))}</dt><dd>${escapeHtml(metaLabel('serviceRequestCategories', r.category, r.category || ''))}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('pages.serviceRequests.cis'))}</dt><dd>${(r.assets||[]).map(a=>renderLinkChip({ className: 'me-1', href: `#/${hasCapability('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(a.id)}`, label: a.ciNumber + ' - ' + a.name })).join('') || '-'}</dd></div></dl>${serviceRequestSlaHtml(r.sla)}${r.formData && Object.keys(r.formData).length ? `<div class="mt-3"><h3 class="h6 fw-bold">${escapeHtml(t('pages.serviceRequests.submittedFields'))}</h3><dl class="tt-info-list">${Object.entries(r.formData).map(([k,v])=>`<div class="tt-info-row"><dt>${escapeHtml(k)}</dt><dd>${escapeHtml(Array.isArray(v) ? v.map((entry) => (entry && typeof entry === 'object' ? `${entry.ciNumber || ''} ${entry.name || ''}`.trim() : String(entry))).join(', ') : (v && typeof v === 'object' ? `${v.ciNumber || ''} ${v.name || ''}`.trim() : (v === null || v === undefined ? '-' : String(v))))}</dd></div>`).join('')}</dl></div>` : ''}${actions.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${actions.map(a=>`<button class="btn btn-sm btn-${a==='cancel'||a==='reject'?'danger':'primary'}" data-sr-action="${a}">${escapeHtml(actionLabel(a))}</button>`).join('')}</div>` : ''}` });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'service_request',
        entityId: r.id,
        canUpload: hasCapability('app:tiny_tickets:service_requests.manage') || hasCapability('app:tiny_tickets:service_requests.create'),
      }));
      appendWorkflowPanel(shell, { parentType: 'service_request', parentId: r.id, container: modal.body });
      modal.el.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-sr-action]'); if (!b) return;
        const action = b.dataset.srAction; const note = ['reject','cancel','fulfill'].includes(action) ? window.prompt(action === 'fulfill' ? t('pages.serviceRequests.fulfilPrompt') : t('pages.serviceRequests.reasonPrompt', { action: actionLabel(action) })) : '';
        if (['reject','cancel'].includes(action) && !note) return;
        try { await dataSource.actionServiceRequest(id, { action, reason: note || '', note: note || '' }); modal.hide(); refreshServerTable('#service-requests-table', { resetPage: true }); toast(actionToast(action), { type: 'success' }); } catch (err) { toast(err.message || t('pages.serviceRequests.actionFailed'), { type: 'danger' }); }
      });
      modal.show();
    } catch (e) { toast(e.message || t('pages.serviceRequests.openFailed'), { type: 'danger' }); }
  }
  async function refreshRequests() {
    refreshServerTable('#service-requests-table', { resetPage: true });
  }

  async function openLegacyNewRequest() {
    try {
      const created = await openFormModal({ title: t('pages.serviceRequests.newRequestTitle'), formName: 'service_request', values: { catalogItem: 'other', category: 'other', priority: 'medium', assetIds: [] }, submitLabel: t('pages.serviceRequests.submitRequest'), onRenderer: (renderer) => attachRequesterAutocomplete(renderer), onSubmit: (v) => dataSource.createServiceRequest(v) });
      if (created) { toast(t('pages.serviceRequests.submittedToast', { reference: created.reference }), { type: 'success' }); await refreshRequests(); }
    } catch (err) { toast(err.message || t('pages.serviceRequests.createFailed'), { type: 'danger' }); }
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
      title: t('pages.serviceRequests.newRequestTitle'),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<div class="mb-3"><label class="form-label fw-semibold" for="sr-catalogue-select">${escapeHtml(t('pages.serviceRequests.catalogueItemLabel'))}</label><select class="form-select" id="sr-catalogue-select">${items.map((item) => `<option value="${escapeHtml(item.id)}">${escapeHtml(item.name)}${item.category ? ` - ${escapeHtml(item.category)}` : ''}</option>`).join('')}</select><div class="form-text" data-sr-cat-desc></div></div><div data-sr-cat-form-host></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.serviceRequests.close'))}</button>`,
    });
    const select = modal.el.querySelector('#sr-catalogue-select');
    const descEl = modal.el.querySelector('[data-sr-cat-desc]');
    const host = modal.el.querySelector('[data-sr-cat-form-host]');
    let renderedItemId = '';
    const renderItemForm = () => {
      const item = items.find((x) => x.id === select.value) || items[0];
      if (!item) return;
      renderedItemId = item.id;
      descEl.textContent = item.description || t('pages.serviceRequests.completeFields');
      const fields = Array.isArray(item.formFields) && item.formFields.length
        ? item.formFields
        : [{ name: 'title', label: t('pages.serviceRequests.defaultSummary'), type: 'text', required: true, col: 12 }, { name: 'description', label: t('pages.serviceRequests.defaultDetails'), type: 'textarea', required: true, col: 12, rows: 3 }];
      const renderer = new FormRenderer({
        form: { id: `catalogue-${item.code || item.id}`, fields, submitLabel: t('pages.serviceRequests.submitRequest') },
        meta: { ...store.state.meta, ciReferences },
        permissions: store.state.permissions,
        values: {},
        formId: `sr-cat-form-${item.id}`,
        onSubmit: async (values) => {
          const created = await dataSource.createServiceRequest({ catalogueItemId: item.id, formData: values });
          if (created) {
            modal.hide();
            toast(t('pages.serviceRequests.submittedFromToast', { reference: created.reference || t('pages.serviceRequests.fallbackRequest'), item: created.catalogueItemName || item.name }), { type: 'success' });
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
