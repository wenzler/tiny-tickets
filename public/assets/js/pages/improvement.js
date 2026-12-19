/**
 * Continual improvement workspace: post-closure CSAT feedback, post-incident
 * reviews (PIR) and the owned improvement action register.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';
import { initDataTable } from '../ui/table.js';

function scoreBadge(score) {
  if (!score) return badge('No score', 'secondary', 'bi-dash');
  const tone = score >= 4 ? 'success' : score === 3 ? 'warning' : 'danger';
  return badge(`${score} / 5`, tone, 'bi-star-fill');
}

function statusBadge(status) {
  const map = { draft: ['secondary', 'bi-pencil'], in_review: ['info', 'bi-eye'], published: ['success', 'bi-check-circle'], closed: ['secondary', 'bi-archive'] };
  const [tone, icon] = map[status] || ['secondary', 'bi-question'];
  return badge(status.replace('_', ' '), tone, icon);
}

function actionStatusBadge(status) {
  const map = { open: ['warning', 'bi-circle'], in_progress: ['info', 'bi-arrow-repeat'], done: ['success', 'bi-check-circle-fill'], cancelled: ['secondary', 'bi-slash-circle'] };
  const [tone, icon] = map[status] || ['secondary', 'bi-question'];
  return badge(status.replace('_', ' '), tone, icon);
}

function priorityBadge(priority) {
  const tone = priority === 'high' ? 'danger' : priority === 'low' ? 'secondary' : 'warning';
  return badge(priority, tone, 'bi-flag');
}

function sourceLabel(source) {
  const map = { pir: 'Post-incident review', problem: 'Problem / known error', feedback: 'Customer feedback', change_failure: 'Failed change', release_failure: 'Failed / rolled-back release', audit: 'Audit finding', other: 'Other' };
  return map[source] || source || 'Other';
}

function tz() { return store.timezone(); }

export async function renderImprovementPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:improvement.manage') || store.can('app:tiny_tickets:tickets.viewAll');
  const shell = renderShell({
    path: navCtx.path || '/improvement',
    title: 'Improvement report',
    subtitle: 'Close the loop after incidents: satisfaction feedback, post-incident reviews, and owned improvement actions with due dates.',
    actionsHtml: `${canManage ? '<button type="button" class="btn btn-outline-secondary" data-action="new-pir"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>New PIR</button> <button type="button" class="btn btn-primary" data-action="new-action"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New action</button>' : ''}`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading continual improvement…</div></div>',
  });

  let feedbackData = { items: [], summary: {} };
  let pirs = [];
  let actionsData = { items: [], summary: {} };

  function statCard(tone, icon, label, value, hint) {
    return `<div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-${tone}"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(label)}</span><span class="tt-stat-icon"><i class="bi ${icon}" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(value))}</div><div class="tt-stat-hint">${escapeHtml(hint)}</div></div></div>`;
  }

  function render() {
    const fs = feedbackData.summary || {};
    const as = actionsData.summary || {};
    const feedbackRows = Array.isArray(feedbackData.items) ? feedbackData.items : [];
    const actionRows = Array.isArray(actionsData.items) ? actionsData.items : [];
    const submitted = feedbackRows.filter((f) => f.status === 'submitted');
    const pending = feedbackRows.filter((f) => f.status !== 'submitted');
    const now = store.nowMs();

    shell.contentEl.innerHTML = `${reportsTreeHtml('improvement')}

      <div class="row g-3 mb-4">
        ${statCard(fs.averageScore !== null && fs.averageScore !== undefined ? 'success' : 'primary', 'bi-star-fill', 'CSAT average', fs.averageScore !== null && fs.averageScore !== undefined ? `${fs.averageScore} / 5` : '—', `${fs.responses || 0} response${fs.responses === 1 ? '' : 's'} · ${fs.pending || 0} awaiting`)}
        ${statCard('primary', 'bi-emoji-smile', 'Satisfaction', fs.satisfactionPercent !== null && fs.satisfactionPercent !== undefined ? `${fs.satisfactionPercent}%` : '—', 'Scores of 4 or 5')}
        ${statCard('warning', 'bi-journal-text', 'PIRs', pirs.length, `${pirs.filter((p) => p.status === 'draft' || p.status === 'in_review').length} open review${pirs.filter((p) => p.status === 'draft' || p.status === 'in_review').length === 1 ? '' : 's'}`)}
        ${statCard(as.overdue > 0 ? 'danger' : 'success', 'bi-clipboard2-check', 'Improvement actions', as.total || 0, `${as.open || 0} open · ${as.inProgress || 0} in progress · ${as.overdue || 0} overdue`)}
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" aria-labelledby="improvement-feedback-title">
            <div class="tt-card-head">
              <div>
                <h2 class="tt-card-title" id="improvement-feedback-title"><i class="bi bi-chat-heart" aria-hidden="true"></i>Post-closure feedback</h2>
                <p class="tt-card-subtitle">Tenant-wide across all post-closure feedback invitations. One short survey link is included in closure emails; per-service satisfaction is shown on the <a href="#/reports">service report</a> (visible to improvement roles only).</p>
              </div>
            </div>
            <div class="tt-card-body pt-1">
              ${submitted.length ? `<div class="tt-list-tight">${submitted.slice(0, 12).map((f) => `
                <div class="border-bottom py-2" data-feedback-id="${escapeHtml(f.id)}">
                  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div class="d-flex align-items-center gap-2">
                      ${scoreBadge(f.score)}
                      <a class="fw-semibold small" href="#/tickets/${encodeURIComponent(f.ticketId)}">${escapeHtml(f.ticketNumber || 'Incident')}</a>
                      ${f.resolved === true ? badge('Resolved first time', 'success', 'bi-check-circle') : f.resolved === false ? badge('Not fully resolved', 'warning', 'bi-arrow-counterclockwise') : ''}
                    </div>
                    <span class="small text-body-secondary">${escapeHtml(formatDateTime(f.submittedAt, tz()))}</span>
                  </div>
                  <div class="small text-body-secondary mt-1">${escapeHtml(f.ticketTitle || '')}</div>
                  ${f.comment ? `<div class="small mt-2">${escapeHtml(f.comment)}</div>` : ''}
                  ${f.consentContact ? '<div class="small text-success mt-1"><i class="bi bi-telephone me-1" aria-hidden="true"></i>Requester consented to follow-up contact</div>' : ''}
                </div>`).join('')}</div>` : '<div class="tt-empty text-center py-4 small">No feedback responses yet. Feedback links are emailed automatically when an incident is resolved or closed.</div>'}
              ${pending.length ? `<div class="small text-body-secondary mt-3">${pending.length} invitation${pending.length === 1 ? '' : 's'} awaiting response${pending.filter((f) => f.expired).length ? ` (${pending.filter((f) => f.expired).length} expired)` : ''}.</div>` : ''}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card mb-4" aria-labelledby="improvement-pir-title">
            <div class="tt-card-head">
              <div>
                <h2 class="tt-card-title" id="improvement-pir-title"><i class="bi bi-journal-text" aria-hidden="true"></i>Post-incident reviews</h2>
                <p class="tt-card-subtitle">Major incidents automatically get a draft PIR on resolution/closure. Any resolved or closed incident can be reviewed.</p>
              </div>
            </div>
            <div class="tt-card-body pt-1">
              ${pirs.length ? `<div class="tt-list-tight">${pirs.map((p) => `
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 border-bottom py-2" data-pir-id="${escapeHtml(p.id)}">
                  <div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                      ${statusBadge(p.status)}
                      ${p.ticketNumber ? `<a class="tt-mono small" href="#/tickets/${encodeURIComponent(p.ticketId || '')}">${escapeHtml(p.ticketNumber)}</a>` : ''}
                      <span class="fw-semibold small">${escapeHtml(p.title)}</span>
                    </div>
                    <div class="small text-body-secondary mt-1">${p.facilitatorName ? `Facilitated by ${escapeHtml(p.facilitatorName)} · ` : ''}Updated ${escapeHtml(formatDateTime(p.updatedAt, tz()))}</div>
                    ${p.rootCause ? `<div class="small mt-1"><strong>Root cause:</strong> ${escapeHtml(p.rootCause.slice(0, 180))}${p.rootCause.length > 180 ? '…' : ''}</div>` : ''}
                  </div>
                  <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-action="workflow-pir" data-pir-id="${escapeHtml(p.id)}"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>Tasks &amp; approvals</button>
                    ${canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-pir" data-pir-id="${escapeHtml(p.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>` : ''}
                  </div>
                </div>`).join('')}</div>` : '<div class="tt-empty text-center py-4 small">No post-incident reviews yet.</div>'}
            </div>
          </section>
        </div>
      </div>

      <section class="tt-card" aria-labelledby="improvement-actions-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="improvement-actions-title"><i class="bi bi-clipboard2-check" aria-hidden="true"></i>Improvement register</h2>
            <p class="tt-card-subtitle">Owned actions from PIRs, problems, customer feedback, failed changes and audits. Overdue open actions are highlighted.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          ${actionRows.length ? '<table id="improvement-actions-table" aria-label="Improvement actions"></table>' : '<div class="tt-empty text-center py-4 small">No improvement actions yet. Add one from a PIR, a recurring problem or a low CSAT score.</div>'}
        </div>
      </section>`;
    if (actionRows.length) {
      initDataTable('#improvement-actions-table', {
        data: actionRows,
        entityLabel: 'improvement actions',
        searchPlaceholder: 'Search improvement actions...',
        pagination: actionRows.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-improvement-action-id': row.id, ...(row.overdue ? { class: 'table-danger' } : {}) }),
        onRowClick: canManage ? (row) => openActionEditor(row) : null,
        columns: [
          {
            field: 'title',
            title: 'Action',
            sortable: true,
            formatter: (value, a) => `<div class="fw-semibold">${escapeHtml(a.title)}</div>${a.description ? `<div class="small text-body-secondary">${escapeHtml(a.description.slice(0, 160))}${a.description.length > 160 ? '...' : ''}</div>` : ''}${a.benefit ? `<div class="small text-success mt-1"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(a.benefit)}</div>` : ''}`,
          },
          {
            field: 'sourceType',
            title: 'Source',
            sortable: true,
            formatter: (value, a) => `<span class="small">${escapeHtml(sourceLabel(a.sourceType))}</span>${a.sourceLabel ? `<div class="small text-body-secondary">${escapeHtml(a.sourceLabel)}</div>` : ''}`,
          },
          {
            field: 'ownerName',
            title: 'Owner',
            sortable: true,
            formatter: (value, a) => (a.ownerName ? `<span class="small">${escapeHtml(a.ownerName)}</span>` : '<span class="small text-body-secondary">Unassigned</span>'),
          },
          {
            field: 'priority',
            title: 'Priority',
            sortable: true,
            formatter: (value, a) => priorityBadge(a.priority),
          },
          {
            field: 'status',
            title: 'Status',
            sortable: true,
            formatter: (value, a) => actionStatusBadge(a.status),
          },
          {
            field: 'dueDate',
            title: 'Due',
            sortable: true,
            formatter: (value, a) => `<span class="small">${a.dueDate ? escapeHtml(a.dueDate) : '<span class="text-body-secondary">No due date</span>'}${a.overdue ? '<div class="text-danger small">Overdue</div>' : ''}</span>`,
          },
          {
            field: 'id',
            title: '',
            sortable: false,
            align: 'right',
            formatter: (value, a) => (canManage ? `<span class="tt-row-actions"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-action" data-action-id="${escapeHtml(a.id)}" aria-label="Edit action" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-action" data-action-id="${escapeHtml(a.id)}" aria-label="Delete action" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i></button></span>` : ''),
          },
        ],
      });
    }
  }

  async function load() {
    try {
      const [fb, pr, ac] = await Promise.all([
        dataSource.listFeedback(),
        dataSource.listPirs(),
        dataSource.listImprovementActions(),
      ]);
      feedbackData = fb || feedbackData;
      pirs = Array.isArray(pr) ? pr : [];
      actionsData = ac || actionsData;
      if (!navCtx.isCurrent()) return;
      render();
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load continual improvement');
    }
  }

  async function eligibleTickets() {
    const [resolved, closed] = await Promise.all([
      dataSource.listTickets({ status: 'resolved', limit: 100, sort: 'updatedAt', order: 'desc' }),
      dataSource.listTickets({ status: 'closed', limit: 100, sort: 'updatedAt', order: 'desc' }),
    ]);
    const seen = new Set();
    return [...(resolved.rows || []), ...(closed.rows || [])].filter((t) => {
      if (seen.has(t.id)) return false;
      seen.add(t.id);
      return true;
    });
  }

  function populatePirTicketOptions(renderer, tickets, current) {
    const field = renderer.fields.find((f) => f.name === 'ticketId');
    if (!field) return;
    const options = tickets.map((t) => ({ value: t.id, label: `${t.number} · ${t.title}` }));
    if (current && current.ticketId && !options.some((o) => o.value === current.ticketId)) {
      options.unshift({ value: current.ticketId, label: `${current.ticketNumber || 'Incident'} · ${current.title}` });
    }
    field.options = options;
    field.emptyOption = current ? 'No linked incident' : 'Select a resolved or closed incident';
    const wrapper = renderer.wrappers.ticketId;
    const select = wrapper?.querySelector('select');
    if (select) {
      select.innerHTML = renderer.selectOptionsHtml(field, renderer.optionsFor(field), renderer.values.ticketId || '');
    }
  }

  async function openPirEditor(pir = null) {
    let tickets = [];
    if (!pir) {
      try {
        tickets = await eligibleTickets();
      } catch (error) {
        toast(error.message || 'Unable to load resolved/closed incidents.', { type: 'danger', title: 'PIR unavailable' });
        return;
      }
      if (!tickets.length) {
        toast('Resolve or close an incident first — a PIR must be linked to a resolved or closed incident, or created as a standalone review after selecting one becomes possible.', { type: 'info', title: 'No eligible incidents' });
      }
    }
    try {
      const saved = await openFormModal({
        title: pir ? `Edit ${pir.title}` : 'New post-incident review',
        formName: 'pir',
        size: 'modal-xl',
        values: pir ? {
          ticketId: pir.ticketId || '',
          status: pir.status || 'draft',
          title: pir.title || '',
          facilitatorId: pir.facilitatorId || '',
          summary: pir.summary || '',
          timelineNotes: pir.timelineNotes || '',
          rootCause: pir.rootCause || '',
          whatWentWell: pir.whatWentWell || '',
          whatWentPoorly: pir.whatWentPoorly || '',
          lessonsLearned: pir.lessonsLearned || '',
        } : { ticketId: tickets[0]?.id || '', status: 'draft', title: '', facilitatorId: '', summary: '', timelineNotes: '', rootCause: '', whatWentWell: '', whatWentPoorly: '', lessonsLearned: '' },
        intro: pir
          ? `<div class="alert alert-info small">Linked incident: <strong>${escapeHtml(pir.ticketNumber || 'None')}</strong>. Use the improvement register for owned follow-up actions.</div>`
          : `<p class="text-body-secondary small mb-3">Pick a resolved or closed incident. Leave the title blank to derive it from the incident. Adding a PIR automatically links it to the incident record.</p>`,
        submitLabel: pir ? 'Save PIR' : 'Create PIR',
        onRenderer: (renderer) => populatePirTicketOptions(renderer, tickets, pir),
        onSubmit: async (values) => {
          if (pir) return dataSource.updatePir(pir.id, { ...values, ticketId: pir.ticketId || undefined });
          return dataSource.createPir(values);
        },
      });
      if (saved) {
        toast(`PIR “${saved.title}” saved.`, { type: 'success', title: 'PIR saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the PIR.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function openActionEditor(action = null) {
    const today = new Date().toISOString().slice(0, 10);
    try {
      const saved = await openFormModal({
        title: action ? `Edit improvement action` : 'New improvement action',
        formName: 'improvement_action',
        size: 'modal-lg',
        values: action ? {
          title: action.title || '',
          description: action.description || '',
          sourceType: action.sourceType || 'other',
          sourceId: action.sourceId || '',
          sourceLabel: action.sourceLabel || '',
          priority: action.priority || 'medium',
          status: action.status || 'open',
          ownerId: action.ownerId || '',
          dueDate: action.dueDate || '',
          benefit: action.benefit || '',
          progressNotes: action.progressNotes || '',
        } : { sourceType: 'other', priority: 'medium', status: 'open', ownerId: '', dueDate: today, sourceId: '', sourceLabel: '' },
        submitLabel: action ? 'Save action' : 'Create action',
        onSubmit: async (values) => (action ? dataSource.updateImprovementAction(action.id, values) : dataSource.createImprovementAction(values)),
      });
      if (saved) {
        toast(`Improvement action “${saved.title}” saved.`, { type: 'success', title: 'Action saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the action.', { type: 'danger', title: 'Save failed' });
    }
  }

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'new-pir') {
      openPirEditor(null);
    } else if (action === 'new-action') {
      openActionEditor(null);
    } else if (action === 'workflow-pir') {
      const pir = pirs.find((p) => p.id === button.dataset.pirId);
      if (!pir) return;
      const modal = openModal({
        title: `Tasks & approvals — ${pir.title}`,
        size: 'modal-xl',
        scrollable: true,
        bodyHtml: '<div class="small text-body-secondary">Loading tasks and approvals…</div>',
      });
      const host = document.createElement('div');
      modal.body.innerHTML = '';
      modal.body.appendChild(host);
      appendWorkflowPanel(shell, { parentType: 'pir', parentId: pir.id, container: host });
      modal.show();
    } else if (action === 'edit-pir') {
      const pir = pirs.find((p) => p.id === button.dataset.pirId);
      if (pir) openPirEditor(pir);
    } else if (action === 'edit-action') {
      const item = (actionsData.items || []).find((a) => a.id === button.dataset.actionId);
      if (item) openActionEditor(item);
    } else if (action === 'delete-action') {
      const item = (actionsData.items || []).find((a) => a.id === button.dataset.actionId);
      if (!item) return;
      const ok = await confirmDialog({
        title: `Delete “${item.title}”?`,
        message: 'This permanently removes the action from the improvement register. Linked PIRs, problems and tickets are not changed.',
        confirmLabel: 'Delete action',
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteImprovementAction(item.id);
        toast(`Improvement action “${item.title}” deleted.`, { type: 'success', title: 'Action deleted' });
        await load();
      } catch (error) {
        toast(error.message || 'Unable to delete the action.', { type: 'danger', title: 'Delete failed' });
      }
    }
  });

  await load();
}
