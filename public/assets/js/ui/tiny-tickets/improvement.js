/**
 * Continual improvement workspace: post-closure CSAT feedback, post-incident
 * reviews (PIR) and the owned improvement action register.
 */
import { tinyTicketsDataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal, openModal } from '../../ui/modal.js';
import { appendWorkflowPanel } from '../../ui/workflow-panel.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { reportsTreeHtml } from '../../ui/reports-tree.js';
import { initDataTable } from '../../ui/table.js';
import { renderDecoration } from '../../ui/decoration.js';
import { renderStatCard, renderEmptyState, renderAlert, renderCardHead } from '../../ui/components.js';
import {
  improvementPirStatusBadge as statusBadge,
  improvementScoreBadge as scoreBadge,
} from '../../ui/decorators/improvement.js';
import { t } from '../../i18n/messages.js';

function renderScore(score) { return renderDecoration(scoreBadge(score)); }

function sourceLabel(source) {
  const map = {
    pir: 'pages.improvement.sourcePir',
    problem: 'pages.improvement.sourceProblem',
    feedback: 'pages.improvement.sourceFeedback',
    change_failure: 'pages.improvement.sourceChangeFailure',
    release_failure: 'pages.improvement.sourceReleaseFailure',
    audit: 'pages.improvement.sourceAudit',
    other: 'pages.improvement.sourceOther',
  };
  return map[source] ? t(map[source]) : source || t('pages.improvement.sourceOther');
}

function tz() { return store.timezone(); }

export async function renderImprovementPage(navCtx) {
  const actionFallback = ['app:tiny_tickets:improvement.manage', 'app:tiny_tickets:tickets.viewAll'];
  const pirFallback = ['app:tiny_tickets:improvement.manage', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:tickets.viewAll'];
  const canCreatePir = canOperation('pir', 'create', null, { capabilityFallback: pirFallback });
  const canManageActions = canOperation('improvement_action', 'create', null, { capabilityFallback: actionFallback });
  const canManage = canCreatePir || canManageActions;
  const shell = renderShell({
    path: navCtx.path || '/improvement',
    title: t('pages.improvement.title'),
    subtitle: t('pages.improvement.subtitle'),
    actionsHtml: `${canManage ? `<button type="button" class="btn btn-outline-secondary" data-action="new-pir"><i class="bi bi-journal-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.newPir'))}</button> <button type="button" class="btn btn-primary" data-action="new-action"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.newAction'))}</button>` : ''}`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.improvement.loading'))}</div></div>`,
  });

  let feedbackData = { items: [], summary: {} };
  let pirs = [];
  let actionsData = { items: [], summary: {} };

  function render() {
    const fs = feedbackData.summary || {};
    const as = actionsData.summary || {};
    const feedbackRows = Array.isArray(feedbackData.items) ? feedbackData.items : [];
    const actionRows = Array.isArray(actionsData.items) ? actionsData.items : [];
    const submitted = feedbackRows.filter((f) => f.status === 'submitted');
    const pending = feedbackRows.filter((f) => f.status !== 'submitted');
    const openPirs = pirs.filter((p) => p.status === 'draft' || p.status === 'in_review').length;
    const now = store.nowMs();
    const csatHint = t(fs.responses === 1 ? 'pages.improvement.csatAvgHintOne' : 'pages.improvement.csatAvgHintMany', {
      responses: fs.responses || 0,
      pending: fs.pending || 0,
    });
    const pirsHint = t(openPirs === 1 ? 'pages.improvement.pirsHintOne' : 'pages.improvement.pirsHintMany', { count: openPirs });
    const actionsHint = t('pages.improvement.statActionsHint', {
      open: as.open || 0,
      inProgress: as.inProgress || 0,
      overdue: as.overdue || 0,
    });
    const serviceReportLink = `<a href="#/reports">${escapeHtml(t('pages.improvement.serviceReport'))}</a>`;
    const expiredCount = pending.filter((f) => f.expired).length;
    const pendingText = pending.length
      ? `<div class="small text-body-secondary mt-3">${escapeHtml(t(pending.length === 1 ? 'pages.improvement.pendingOne' : 'pages.improvement.pendingMany', {
          count: pending.length,
          expired: expiredCount ? t('pages.improvement.pendingExpired', { count: expiredCount }) : '',
        }))}</div>`
      : '';

    shell.contentEl.innerHTML = `${reportsTreeHtml('improvement')}

      <div class="row g-3 mb-4">
        ${renderStatCard({ tone: fs.averageScore !== null && fs.averageScore !== undefined ? 'success' : 'primary', icon: 'bi-star-fill', label: t('pages.improvement.statCsatAvg'), value: fs.averageScore !== null && fs.averageScore !== undefined ? `${fs.averageScore} / 5` : '-', hint: csatHint, columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: 'primary', icon: 'bi-emoji-smile', label: t('pages.improvement.statSatisfaction'), value: fs.satisfactionPercent !== null && fs.satisfactionPercent !== undefined ? `${fs.satisfactionPercent}%` : '-', hint: t('pages.improvement.statSatisfactionHint'), columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: 'warning', icon: 'bi-journal-text', label: t('pages.improvement.statPirs'), value: pirs.length, hint: pirsHint, columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: as.overdue > 0 ? 'danger' : 'success', icon: 'bi-clipboard2-check', label: t('pages.improvement.statActions'), value: as.total || 0, hint: actionsHint, columnClass: 'col-6 col-xl-3' })}
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" aria-labelledby="improvement-feedback-title">
            ${renderCardHead({ titleHtml: `<i class="bi bi-chat-heart" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.feedbackTitle'))}`, subtitleHtml: t('pages.improvement.feedbackSubtitle', { serviceReport: serviceReportLink }), headingId: "improvement-feedback-title" })}
            <div class="tt-card-body pt-1">
              ${submitted.length ? `<div class="tt-list-tight">${submitted.slice(0, 12).map((f) => `
                <div class="border-bottom py-2" data-feedback-id="${escapeHtml(f.id)}">
                  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div class="d-flex align-items-center gap-2">
                      ${renderScore(f.score)}
                      <a class="fw-semibold small" href="#/tickets/${encodeURIComponent(f.ticketId)}">${escapeHtml(f.ticketNumber || t('pages.tickets.colIncident'))}</a>
                      ${f.resolved === true ? badge(t('pages.improvement.feedbackResolvedFirst'), 'success', 'bi-check-circle') : f.resolved === false ? badge(t('pages.improvement.feedbackNotResolved'), 'warning', 'bi-arrow-counterclockwise') : ''}
                    </div>
                    <span class="small text-body-secondary">${escapeHtml(formatDateTime(f.submittedAt, tz()))}</span>
                  </div>
                  <div class="small text-body-secondary mt-1">${escapeHtml(f.ticketTitle || '')}</div>
                  ${f.comment ? `<div class="small mt-2">${escapeHtml(f.comment)}</div>` : ''}
                  ${f.consentContact ? `<div class="small text-success mt-1"><i class="bi bi-telephone me-1" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.feedbackConsentContact'))}</div>` : ''}
                </div>`).join('')}</div>` : renderEmptyState({ title: t('pages.improvement.feedbackEmpty'), className: 'small' })}
              ${pendingText}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card mb-4" aria-labelledby="improvement-pir-title">
            ${renderCardHead({ titleHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.pirsTitle'))}`, subtitleHtml: escapeHtml(t('pages.improvement.pirsSubtitle')), headingId: "improvement-pir-title" })}
            <div class="tt-card-body pt-1">
              ${pirs.length ? `<div class="tt-list-tight">${pirs.map((p) => `
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 border-bottom py-2" data-pir-id="${escapeHtml(p.id)}">
                  <div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                      ${renderDecoration(statusBadge(p.status))}
                      ${p.ticketNumber ? `<a class="tt-mono small" href="#/tickets/${encodeURIComponent(p.ticketId || '')}">${escapeHtml(p.ticketNumber)}</a>` : ''}
                      <span class="fw-semibold small">${escapeHtml(p.title)}</span>
                    </div>
                    <div class="small text-body-secondary mt-1">${p.facilitatorName ? `${escapeHtml(t('pages.improvement.facilitatedBy', { name: p.facilitatorName }))} - ` : ''}${escapeHtml(t('pages.improvement.updatedAt', { date: formatDateTime(p.updatedAt, tz()) }))}</div>
                    ${p.rootCause ? `<div class="small mt-1"><strong>${escapeHtml(t('pages.improvement.rootCause'))}</strong> ${escapeHtml(p.rootCause.slice(0, 180))}${p.rootCause.length > 180 ? '...' : ''}</div>` : ''}
                  </div>
                  <div class="d-flex flex-wrap gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-action="workflow-pir" data-pir-id="${escapeHtml(p.id)}"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.pirsTasks'))}</button>
                    ${canOperation('pir', 'update', p, { capabilityFallback: pirFallback }) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-pir" data-pir-id="${escapeHtml(p.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.edit'))}</button>` : ''}
                  </div>
                </div>`).join('')}</div>` : renderEmptyState({ title: t('pages.improvement.pirsEmpty'), className: 'small' })}
            </div>
          </section>
        </div>
      </div>

      <section class="tt-card tt-table-card" aria-labelledby="improvement-actions-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard2-check" aria-hidden="true"></i>${escapeHtml(t('pages.improvement.registerTitle'))}`, subtitleHtml: escapeHtml(t('pages.improvement.registerSubtitle')), headingId: "improvement-actions-title" })}
        <div class="tt-card-body tt-card-body-flush">
          ${actionRows.length ? `<table id="improvement-actions-table" aria-label="${escapeHtml(t('pages.improvement.statActions'))}"></table>` : renderEmptyState({ title: t('pages.improvement.registerEmpty'), className: 'small' })}
        </div>
      </section>`;
    if (actionRows.length) {
      initDataTable('#improvement-actions-table', {
        data: actionRows,
        entityLabel: t('pages.improvement.registerEntity'),
        searchPlaceholder: t('pages.improvement.registerSearchPlaceholder'),
        pagination: actionRows.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-improvement-action-id': row.id, ...(row.overdue ? { class: 'table-danger' } : {}) }),
        onRowClick: (row) => { if (canOperation('improvement_action', 'update', row, { capabilityFallback: actionFallback })) openActionEditor(row); },
        columns: [
          {
            field: 'title',
            title: t('pages.improvement.colAction'),
            sortable: true,
            formatter: (value, a) => `<div class="fw-semibold">${escapeHtml(a.title)}</div>${a.description ? `<div class="small text-body-secondary">${escapeHtml(a.description.slice(0, 160))}${a.description.length > 160 ? '...' : ''}</div>` : ''}${a.benefit ? `<div class="small text-success mt-1"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(a.benefit)}</div>` : ''}`,
          },
          {
            field: 'sourceType',
            title: t('pages.improvement.colSource'),
            sortable: true,
            formatter: (value, a) => `<span class="small">${escapeHtml(sourceLabel(a.sourceType))}</span>${a.sourceLabel ? `<div class="small text-body-secondary">${escapeHtml(a.sourceLabel)}</div>` : ''}`,
          },
          {
            field: 'ownerName',
            title: t('pages.problemDetail.owner'),
            sortable: true,
            formatter: (value, a) => (a.ownerName ? `<span class="small">${escapeHtml(a.ownerName)}</span>` : `<span class="small text-body-secondary">${escapeHtml(t('pages.problemDetail.unassigned'))}</span>`),
          },
          {
            field: 'priority',
            title: t('pages.tickets.priority'),
            sortable: true,
            cell: { renderer: 'improvement.priority' },
          },
          {
            field: 'status',
            title: t('pages.routing.colStatus'),
            sortable: true,
            cell: { renderer: 'improvement.actionStatus' },
          },
          {
            field: 'dueDate',
            title: t('pages.improvement.colDue'),
            sortable: true,
            formatter: (value, a) => `<span class="small">${a.dueDate ? escapeHtml(a.dueDate) : `<span class="text-body-secondary">${escapeHtml(t('pages.improvement.noDueDate'))}</span>`}${a.overdue ? `<div class="text-danger small">${escapeHtml(t('pages.improvement.overdue'))}</div>` : ''}</span>`,
          },
          {
            field: 'id',
            title: '',
            sortable: false,
            align: 'right',
            formatter: (value, a) => {
              const canEdit = canOperation('improvement_action', 'update', a, { capabilityFallback: actionFallback });
              const canDelete = canOperation('improvement_action', 'delete', a, { capabilityFallback: actionFallback });
              if (!canEdit && !canDelete) return '';
              return `<span class="tt-row-actions">${canEdit ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-action" data-action-id="${escapeHtml(a.id)}" aria-label="${escapeHtml(t('pages.improvement.actionEditAria'))}" title="${escapeHtml(t('pages.releases.edit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}${canDelete ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-action" data-action-id="${escapeHtml(a.id)}" aria-label="${escapeHtml(t('pages.improvement.actionDeleteLabel'))}" title="${escapeHtml(t('catalogue.fields.delete'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}</span>`;
            },
          },
        ],
      });
    }
  }

  async function load() {
    try {
      const [fb, pr, ac] = await Promise.all([
        tinyTicketsDataSource.listFeedback(),
        tinyTicketsDataSource.listPirs(),
        tinyTicketsDataSource.listImprovementActions(),
      ]);
      feedbackData = fb || feedbackData;
      pirs = Array.isArray(pr) ? pr : [];
      actionsData = ac || actionsData;
      if (!navCtx.isCurrent()) return;
      render();
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.improvement.unableLoad'));
    }
  }

  async function eligibleTickets() {
    const [resolved, closed] = await Promise.all([
      tinyTicketsDataSource.listTickets({ status: 'resolved', limit: 100, sort: 'updatedAt', order: 'desc' }),
      tinyTicketsDataSource.listTickets({ status: 'closed', limit: 100, sort: 'updatedAt', order: 'desc' }),
    ]);
    const seen = new Set();
    return [...(resolved.rows || []), ...(closed.rows || [])].filter((ticket) => {
      if (seen.has(ticket.id)) return false;
      seen.add(ticket.id);
      return true;
    });
  }

  function populatePirTicketOptions(renderer, tickets, current) {
    const field = renderer.fields.find((f) => f.name === 'ticketId');
    if (!field) return;
    const options = tickets.map((ticket) => ({ value: ticket.id, label: `${ticket.number} - ${ticket.title}` }));
    if (current && current.ticketId && !options.some((o) => o.value === current.ticketId)) {
      options.unshift({ value: current.ticketId, label: `${current.ticketNumber || t('pages.tickets.colIncident')} - ${current.title}` });
    }
    field.options = options;
    field.emptyOption = current ? t('pages.improvement.pirTicketEmptyCurrent') : t('pages.improvement.pirTicketEmptyNew');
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
        toast(error.message || t('pages.improvement.pirTicketsLoadFailed'), { type: 'danger', title: t('pages.improvement.pirUnavailableTitle') });
        return;
      }
      if (!tickets.length) {
        toast(t('pages.improvement.pirNoTicketsMessage'), { type: 'info', title: t('pages.improvement.pirNoTicketsTitle') });
      }
    }
    try {
      const saved = await openFormModal({
        title: pir ? t('pages.improvement.editPirTitle', { title: pir.title }) : t('pages.improvement.newPirTitle'),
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
          ? renderAlert({ tone: "info", icon: null, contentHtml: t('pages.improvement.pirEditIntro', { incident: `<strong>${escapeHtml(pir.ticketNumber || t('pages.improvement.none'))}</strong>` }) })
          : `<p class="text-body-secondary small mb-3">${escapeHtml(t('pages.improvement.pirNewIntro'))}</p>`,
        submitLabel: pir ? t('pages.improvement.savePirSubmit') : t('pages.improvement.createPirSubmit'),
        onRenderer: (renderer) => populatePirTicketOptions(renderer, tickets, pir),
        onSubmit: async (values) => {
          if (pir) return tinyTicketsDataSource.updatePir(pir.id, { ...values, ticketId: pir.ticketId || undefined });
          return tinyTicketsDataSource.createPir(values);
        },
      });
      if (saved) {
        toast(t('pages.improvement.pirSavedToast', { title: saved.title }), { type: 'success', title: t('pages.improvement.pirSavedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.improvement.pirSaveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function openActionEditor(action = null) {
    const today = new Date().toISOString().slice(0, 10);
    try {
      const saved = await openFormModal({
        title: action ? t('pages.improvement.editActionTitle') : t('pages.improvement.newActionTitle'),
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
        submitLabel: action ? t('pages.improvement.actionSaveSubmit') : t('pages.improvement.actionCreateSubmit'),
        onSubmit: async (values) => (action ? tinyTicketsDataSource.updateImprovementAction(action.id, values) : tinyTicketsDataSource.createImprovementAction(values)),
      });
      if (saved) {
        toast(t('pages.improvement.actionSavedToast', { title: saved.title }), { type: 'success', title: t('pages.improvement.actionSavedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.improvement.actionSaveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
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
        title: t('pages.improvement.workflowTitle', { title: pir.title }),
        size: 'modal-xl',
        scrollable: true,
        bodyHtml: `<div class="small text-body-secondary">${escapeHtml(t('pages.improvement.workflowLoading'))}</div>`,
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
        title: t('pages.improvement.actionDeleteTitle', { title: item.title }),
        message: t('pages.improvement.actionDeleteMessage'),
        confirmLabel: t('pages.improvement.actionDeleteLabel'),
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await tinyTicketsDataSource.deleteImprovementAction(item.id);
        toast(t('pages.improvement.actionDeletedToast', { title: item.title }), { type: 'success', title: t('pages.improvement.actionDeletedTitle') });
        await load();
      } catch (error) {
        toast(error.message || t('pages.improvement.actionDeleteFailedMessage'), { type: 'danger', title: t('pages.routing.deleteFailedTitle') });
      }
    }
  });

  await load();
}
