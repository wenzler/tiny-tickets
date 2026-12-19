/**
 * Work Plaza — self-service portal and manager-approval plugin app.
 * Catalogue browsing, item-specific request forms, own requests/incidents,
 * approval inbox, feedback links and published help articles.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDateTime } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderWorkPlazaSidebar } from '../ui/plugin-sidebar.js';

const TABS = ['offerings', 'requests', 'incidents', 'approvals', 'feedback', 'help'];
const REQUEST_STATUS_TONES = { new: 'warning', approved: 'info', in_progress: 'warning', fulfilled: 'success', rejected: 'danger', cancelled: 'secondary' };
const VISIBILITY_LABELS = { public: 'Public', stakeholder: 'Stakeholder', internal: 'Internal' };

function humanizeKey(key) {
  return String(key || '').replace(/_/g, ' ').replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/^./, (c) => c.toUpperCase());
}

function formatValue(value) {
  if (value === null || value === undefined) return '—';
  if (Array.isArray(value)) return value.length ? value.map((v) => (typeof v === 'object' ? v.label || v.value || JSON.stringify(v) : String(v))).join(', ') : '—';
  if (typeof value === 'object') return Object.entries(value).map(([k, v]) => `${humanizeKey(k)}: ${formatValue(v)}`).join(' · ');
  return String(value);
}

function statusTone(status) {
  return REQUEST_STATUS_TONES[status] || 'primary';
}

function requestCardHtml(r) {
  return `<article class="tt-card mb-3" data-plaza-request-card="${escapeHtml(r.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(r.reference)}</span>
            ${badge(r.statusLabel || r.status, statusTone(r.status), 'bi-cart-check')}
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
            ${badge(i.statusLabel || i.status, 'info', i.statusIcon || 'bi-ticket')}
            ${badge(i.priorityLabel || i.priority || '', 'secondary', 'bi-flag')}
          </div>
          <h2 class="h6 fw-bold mb-1">${escapeHtml(i.title)}</h2>
          <div class="small text-body-secondary">${escapeHtml(i.categoryLabel || '')} · Updated ${escapeHtml(formatDateTime(i.updatedAt, store.timezone()))}${i.expectedResolutionAt ? ` · Expected resolution ${escapeHtml(formatDateTime(i.expectedResolutionAt, store.timezone()))}` : ''}</div>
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

  function activeTabFromHash() {
    const raw = window.location.hash || '';
    const query = raw.includes('?') ? raw.slice(raw.indexOf('?') + 1) : '';
    const match = /(?:^|&)tab=([^&]+)/.exec(query);
    const value = match ? decodeURIComponent(match[1]) : 'offerings';
    return TABS.includes(value) ? value : 'offerings';
  }

  function renderOfferingCards() {
    const host = shell.contentEl.querySelector('#plaza-offering-list');
    if (!host) return;
    const search = (shell.contentEl.querySelector('#plaza-offering-search')?.value || '').trim().toLowerCase();
    const category = shell.contentEl.querySelector('#plaza-offering-category')?.value || '';
    const filtered = offerings.filter((item) => {
      if (category && String(item.category || '').toLowerCase() !== category) return false;
      if (search && !`${item.name} ${item.description} ${item.category}`.toLowerCase().includes(search)) return false;
      return true;
    });
    const countEl = shell.contentEl.querySelector('#plaza-offering-count');
    if (countEl) countEl.textContent = `${filtered.length} offering${filtered.length === 1 ? '' : 's'}`;
    if (!filtered.length) {
      host.innerHTML = '<div class="tt-empty text-center py-4 text-body-secondary">No offerings match these filters.</div>';
      return;
    }
    host.innerHTML = `<div class="row g-3">${filtered.map((item) => `<div class="col-md-6 col-xl-4">
      <article class="tt-card h-100" data-plaza-offering="${escapeHtml(item.id)}">
        <div class="tt-card-body d-flex flex-column h-100">
          <div class="d-flex align-items-center gap-2 mb-2">
            <span class="tt-stat-icon" style="--stat-color: var(--bs-${escapeHtml(item.color || 'primary')});width:38px;height:38px;"><i class="bi ${escapeHtml(item.icon || 'bi-box-seam')}" aria-hidden="true"></i></span>
            <div><div class="small text-body-secondary">${escapeHtml(humanizeKey(item.category || 'other'))}</div><h2 class="h6 fw-bold mb-0">${escapeHtml(item.name)}</h2></div>
          </div>
          <p class="small text-body-secondary flex-grow-1">${escapeHtml(item.description || '')}</p>
          <div class="d-flex flex-wrap gap-1 mb-2">
            ${item.cost !== null && item.cost !== undefined ? `<span class="tt-chip"><i class="bi bi-cash-coin" aria-hidden="true"></i>${escapeHtml(String(item.cost))} ${escapeHtml(item.currency || '')}</span>` : ''}
            ${item.approvalRequired ? '<span class="tt-chip"><i class="bi bi-check2-square" aria-hidden="true"></i>Manager approval</span>' : ''}
            ${item.fulfilmentDurationMinutes ? `<span class="tt-chip"><i class="bi bi-hourglass" aria-hidden="true"></i>${escapeHtml(String(item.fulfilmentDurationMinutes))} min</span>` : ''}
          </div>
          <button type="button" class="btn btn-primary btn-sm" data-plaza-request-offering="${escapeHtml(item.id)}"${overview?.permissions?.canSubmitRequests ? '' : ' disabled'}><i class="bi bi-send me-1" aria-hidden="true"></i>Request</button>
        </div>
      </article>
    </div>`).join('')}</div>`;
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
    host.innerHTML = filtered.map((a) => `<article class="tt-card mb-3" data-plaza-help-card="${escapeHtml(a.id)}">
      <div class="tt-card-body d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><span class="tt-chip">${escapeHtml(humanizeKey(a.category || 'other'))}</span><span class="small text-body-secondary">${escapeHtml(a.reference || '')}</span></div>
          <h2 class="h6 fw-bold mb-1">${escapeHtml(a.title)}</h2>
          <p class="small text-body-secondary mb-0">${escapeHtml(a.summary || '')}</p>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-plaza-help-open="${escapeHtml(a.id)}"><i class="bi bi-book me-1" aria-hidden="true"></i>Read</button>
      </div>
    </article>`).join('');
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
                ${badge(approval.statusLabel || approval.status || 'Pending', 'warning', 'bi-hourglass-split')}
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
    const modal = openModal({
      title: `Request ${item.name}`,
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(item.description || '')}</p>
        ${item.cost !== null && item.cost !== undefined ? `<div class="mb-3">${badge(`${item.cost} ${item.currency || ''}`, 'secondary', 'bi-cash-coin')} ${item.approvalRequired ? badge('Manager approval required', 'warning', 'bi-check2-square') : ''}</div>` : ''}
        <div data-plaza-request-form></div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
    });
    const renderer = new FormRenderer({
      form: { id: `plaza-offering-${item.code || item.id}`, fields, submitLabel: 'Submit request' },
      meta: store.state.meta,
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
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${badge(request.statusLabel || request.status, statusTone(request.status), 'bi-cart-check')}${request.approvalPending ? badge('Awaiting manager approval', 'warning', 'bi-hourglass-split') : ''}</div>
        <p>${escapeHtml(request.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Offering</dt><dd>${escapeHtml(request.catalogueItemName || 'Service request')}</dd></div>
          ${request.estimatedCost !== null && request.estimatedCost !== undefined ? `<div class="tt-info-row"><dt>Estimated cost</dt><dd>${escapeHtml(String(request.estimatedCost))} ${escapeHtml(request.currency || '')}</dd></div>` : ''}
          <div class="tt-info-row"><dt>Status</dt><dd>${escapeHtml(request.statusLabel || request.status)}</dd></div>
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
      bodyHtml: `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${badge(incident.statusLabel || incident.status, 'info', incident.statusIcon || 'bi-ticket')}${badge(incident.priorityLabel || incident.priority || '', 'secondary', 'bi-flag')}</div>
        <p>${escapeHtml(incident.description || '')}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Status</dt><dd>${escapeHtml(incident.statusLabel || incident.status)}</dd></div>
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
      const data = await dataSource.listPlazaCatalogue();
      offerings = Array.isArray(data.items) ? data.items : [];
      const categories = Array.from(new Set(offerings.map((item) => item.category || 'other'))).sort();
      shell.contentEl.innerHTML = `<div data-work-plaza-tab="offerings">
        <div class="tt-card mb-3"><div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
            <div><h2 class="tt-card-title mb-1"><i class="bi bi-shop-window me-1" aria-hidden="true"></i>Offerings</h2><p class="tt-card-subtitle mb-0">Choose an eligible offering and submit its request form.</p></div>
            <span class="tt-chip" id="plaza-offering-count"></span>
          </div>
          <div class="row g-2 align-items-end">
            <div class="col-md-7"><label class="form-label small" for="plaza-offering-search">Search offerings</label><input class="form-control form-control-sm" id="plaza-offering-search" type="search" placeholder="Name, description or category"></div>
            <div class="col-md-5"><label class="form-label small" for="plaza-offering-category">Category</label><select class="form-select form-select-sm" id="plaza-offering-category"><option value="">All categories</option>${categories.map((c) => `<option value="${escapeHtml(c)}">${escapeHtml(humanizeKey(c))}</option>`).join('')}</select></div>
          </div>
          ${canSubmit ? '' : '<div class="alert alert-warning small mt-3 mb-0" role="note">Your account does not have permission to submit requests.</div>'}
        </div></div>
        <div id="plaza-offering-list"></div>
      </div>`;
      renderOfferingCards();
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
  shell.contentEl.addEventListener('input', (event) => {
    if (event.target.id === 'plaza-offering-search') renderOfferingCards();
    if (event.target.id === 'plaza-help-search') renderHelpCards();
  });
  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.id === 'plaza-offering-category') renderOfferingCards();
  });
}
