/**
 * Report incident page. The entire form is rendered from config/forms/ticket_create.json
 * by FormRenderer; the page only supplies context and a side panel explaining
 * the priority matrix, SLA targets and email privacy behaviour.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { attachRequesterAutocomplete } from '../ui/requester-autocomplete.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

function formatTarget(minutes) {
  const m = Number(minutes) || 0;
  if (m >= 60) {
    const hours = Math.floor(m / 60);
    const mins = m % 60;
    return mins ? `${hours} h ${mins} min` : `${hours} h`;
  }
  return `${m} min`;
}

export async function renderTicketNewPage(navCtx) {
  const shell = renderShell({
    path: '/tickets',
    title: 'Report an incident',
    subtitle: 'Tell us what is not working. Fields marked with an asterisk are required.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to incidents</a>',
    contentHtml: `
      <div class="row g-4">
        <div class="col-xl-8">
          <div class="tt-card tt-card-body" id="new-ticket-card">
            <div class="tt-skeleton tt-skeleton-lg mb-3" style="width:40%"></div>
            <div class="tt-skeleton mb-2"></div>
            <div class="tt-skeleton mb-2" style="width:85%"></div>
            <div class="tt-skeleton" style="width:60%"></div>
          </div>
        </div>
        <div class="col-xl-4" id="new-ticket-aside"></div>
      </div>`,
  });

  let template;
  try {
    template = await dataSource.getForm('ticket_create');
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load the incident form');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const meta = store.state.meta;
  const card = shell.app.querySelector('#new-ticket-card');
  const host = document.createElement('div');
  card.replaceChildren(host);

  const renderer = new FormRenderer({
    form: template,
    meta,
    permissions: store.state.permissions,
    context: {},
    onSubmit: async (values) => {
      const created = await dataSource.createTicket(values);
      toast(`${created.number} has been logged${created.assigneeName ? ' and assigned to ' + created.assigneeName : ''}.`, { type: 'success', title: 'Incident created' });
      window.location.hash = `#/tickets/${encodeURIComponent(created.id)}`;
      return created;
    },
  });
  renderer.mount(host);
  attachRequesterAutocomplete(renderer);

  // Side panel: priority matrix, SLA targets and privacy notes.
  const impacts = meta.impacts || [];
  const urgencies = meta.urgencies || [];
  const matrix = meta.priorityMatrix || {};
  const priorities = meta.priorities || [];
  const priorityById = Object.fromEntries(priorities.map((p) => [p.id, p]));
  const aside = shell.app.querySelector('#new-ticket-aside');
  aside.innerHTML = `
    <div class="tt-card mb-4">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>How priority is calculated</h2>
          <p class="tt-card-subtitle">A 3×3 impact/urgency matrix. Major incidents are always P1 Critical.</p>
        </div>
      </div>
      <div class="tt-card-body pt-0">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-2 tt-matrix-table" aria-label="Priority matrix">
            <thead>
              <tr>
                <th scope="col" class="small text-body-secondary fw-semibold">Impact</th>
                ${urgencies.map((u) => `<th scope="col" class="small text-body-secondary fw-semibold text-center">${escapeHtml(u.shortLabel || u.label)}</th>`).join('')}
              </tr>
            </thead>
            <tbody>
              ${impacts.map((impact) => `
                <tr>
                  <th scope="row" class="small fw-semibold">${escapeHtml(impact.shortLabel || impact.label)}</th>
                  ${urgencies.map((urgency) => {
                    const priority = priorityById[(matrix[impact.id] || {})[urgency.id]] || { shortLabel: '—', color: 'secondary', icon: 'bi-flag' };
                    return `<td class="text-center">${badge(priority.shortLabel || priority.label, priority.color, priority.icon)}</td>`;
                  }).join('')}
                </tr>`).join('')}
            </tbody>
          </table>
        </div>
        <div class="tt-aside-list mt-3">
          ${priorities.map((p) => `
            <div class="d-flex align-items-start justify-content-between gap-3 border-top pt-2" style="border-color: var(--tt-border) !important;">
              <div>${badge(p.label, p.color, p.icon)}</div>
              <div class="small text-body-secondary text-end">
                Respond in <strong class="text-body">${escapeHtml(formatTarget(p.responseMinutes))}</strong><br>
                Resolve in <strong class="text-body">${escapeHtml(formatTarget(p.resolutionMinutes))}</strong>
              </div>
            </div>`).join('')}
        </div>
      </div>
    </div>
    <div class="tt-card">
      <div class="tt-card-head">
        <h2 class="tt-card-title"><i class="bi bi-shield-check" aria-hidden="true"></i>What happens next</h2>
      </div>
      <div class="tt-card-body pt-0">
        <div class="tt-info-list">
          <div class="d-flex gap-2"><i class="bi bi-1-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">Priority and SLA clocks start</div><div class="small text-body-secondary">Response and resolution targets are set from the calculated priority.</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-2-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">Routing rules pick a team</div><div class="small text-body-secondary">The first matching active rule routes the incident and may assign an agent automatically.</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-3-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">A minimal acknowledgement email</div><div class="small text-body-secondary">If email updates are enabled, the requester receives the incident number and status only — no internal notes, tracking or marketing. Every email includes an unsubscribe link.</div></div></div>
        </div>
        <div class="alert alert-info small mt-3 mb-0" role="note">
          <i class="bi bi-lock me-1" aria-hidden="true"></i>Internal notes and resolution notes are never included in requester emails.
        </div>
      </div>
    </div>`;
}
