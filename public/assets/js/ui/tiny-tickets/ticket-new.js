/**
 * Report incident page. The entire form is rendered from config/forms/ticket_create.json
 * by FormRenderer; the page only supplies context and a side panel explaining
 * the priority matrix, SLA targets and email privacy behaviour.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { formatTargetMinutes as formatTarget } from '../formatters.js';
import { store } from '../../core/store.js';

import { attachRequesterAutocomplete } from '../requester-autocomplete.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { renderAlert, renderCardHead } from '../components.js';
import { createFormScreen, mountFormScreen } from '../form-screen.js';
import { renderShell } from './shell.js';
import { bindNewTicketKnowledgeSuggestions } from '../knowledge-panel.js';
import { t } from '../../i18n/messages.js';

export async function renderTicketNewPage(navCtx) {
  const screen = createFormScreen({
    shellRenderer: renderShell,
    path: '/tickets',
    title: t('pages.ticketNew.title'),
    subtitle: t('pages.ticketNew.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.ticketNew.backToIncidents'))}</a>`,
    formCardId: 'new-ticket-card',
  });
  const shell = screen.shell;
  const meta = store.state.meta;
  const renderer = await mountFormScreen(screen, navCtx, {
    formName: 'ticket_create',
    errorTitle: t('pages.ticketNew.loadFormError'),
    formOptions: {
      context: {},
      onSubmit: async (values) => {
        const created = await dataSource.createTicket(values);
        toast(created.assigneeName ? t('pages.ticketNew.createdAssignedToast', { number: created.number, assignee: created.assigneeName }) : t('pages.ticketNew.createdToast', { number: created.number }), { type: 'success', title: t('pages.ticketNew.createdTitle') });
        window.location.hash = `#/tickets/${encodeURIComponent(created.id)}`;
        return created;
      },
    },
    onMounted: (instance) => {
      attachRequesterAutocomplete(instance);
      const host = screen.asideHost.querySelector('[data-new-knowledge-suggestions]');
      bindNewTicketKnowledgeSuggestions(host, instance);
    },
  });
  if (!renderer) return;

  // Side panel: priority matrix, SLA targets and privacy notes.
  const impacts = meta.impacts || [];
  const urgencies = meta.urgencies || [];
  const matrix = meta.priorityMatrix || {};
  const priorities = meta.priorities || [];
  const priorityById = Object.fromEntries(priorities.map((p) => [p.id, p]));
  const aside = screen.asideHost;
  aside.innerHTML = `
    <div class="tt-card tt-table-card mb-4">
      ${renderCardHead({ titleHtml: `<i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>${escapeHtml(t('pages.ticketNew.priorityCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.ticketNew.priorityCardSubtitle')) })}
      <div class="tt-card-body pt-0">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-2 tt-matrix-table" aria-label="${escapeHtml(t('pages.ticketNew.priorityMatrixAria'))}">
            <thead>
              <tr>
                <th scope="col" class="small text-body-secondary fw-semibold">${escapeHtml(t('pages.ticketNew.matrixImpact'))}</th>
                ${urgencies.map((u) => `<th scope="col" class="small text-body-secondary fw-semibold text-center">${escapeHtml(u.shortLabel || u.label)}</th>`).join('')}
              </tr>
            </thead>
            <tbody>
              ${impacts.map((impact) => `
                <tr>
                  <th scope="row" class="small fw-semibold">${escapeHtml(impact.shortLabel || impact.label)}</th>
                  ${urgencies.map((urgency) => {
                    const priority = priorityById[(matrix[impact.id] || {})[urgency.id]] || { shortLabel: '-', color: 'secondary', icon: 'bi-flag' };
                    return `<td class="text-center">${badge(priority.shortLabel || priority.label, priority.color, priority.icon)}</td>`;
                  }).join('')}
                </tr>`).join('')}
            </tbody>
          </table>
        </div>
        <div class="tt-aside-list mt-3">
          ${priorities.map((p) => `
            <div class="d-flex align-items-start justify-content-between gap-3 border-top pt-2 tt-border-soft" >
              <div>${badge(p.label, p.color, p.icon)}</div>
              <div class="small text-body-secondary text-end">
                ${escapeHtml(t('pages.ticketNew.respondIn'))} <strong class="text-body">${escapeHtml(formatTarget(p.responseMinutes))}</strong><br>
                ${escapeHtml(t('pages.ticketNew.resolveIn'))} <strong class="text-body">${escapeHtml(formatTarget(p.resolutionMinutes))}</strong>
              </div>
            </div>`).join('')}
        </div>
      </div>
    </div>
    <div class="tt-card mb-4" data-new-ticket-knowledge-card>
      ${renderCardHead({ titleHtml: `<i class="bi bi-journal-bookmark" aria-hidden="true"></i>${escapeHtml(t('ui.knowledgePanel.newTicketTitle'))}`, subtitleHtml: escapeHtml(t('ui.knowledgePanel.newTicketSubtitle')) })}
      <div class="tt-card-body pt-1" data-new-knowledge-suggestions>
        ${renderAlert({ tone: 'secondary', icon: 'bi-journal-bookmark', className: 'mb-0', contentHtml: escapeHtml(t('ui.knowledgePanel.newTicketHint')) })}
      </div>
    </div>
    <div class="tt-card">
      ${renderCardHead({ titleHtml: `<i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.ticketNew.nextCardTitle'))}` })}
      <div class="tt-card-body pt-0">
        <div class="tt-info-list">
          <div class="d-flex gap-2"><i class="bi bi-1-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('pages.ticketNew.stepPriorityTitle'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.ticketNew.stepPriorityBody'))}</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-2-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('pages.ticketNew.stepRoutingTitle'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.ticketNew.stepRoutingBody'))}</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-3-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('pages.ticketNew.stepEmailTitle'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.ticketNew.stepEmailBody'))}</div></div></div>
        </div>
        ${renderAlert({ tone: "info", icon: "bi-lock", className: "mt-3 mb-0", contentHtml: escapeHtml(t('pages.ticketNew.privacyNote')) })}
      </div>
    </div>`;
}
