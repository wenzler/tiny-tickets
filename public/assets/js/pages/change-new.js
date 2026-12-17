/**
 * New change request page. The form is rendered from config/forms/change.json
 * and creates a draft; approval and implementation happen on the change page.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderChangeNewPage(navCtx) {
  const shell = renderShell({
    path: '/changes',
    title: 'New change request',
    subtitle: 'Describe the change, its schedule and affected CIs. The change is saved as a draft and must be submitted for change manager approval.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to changes</a>',
    contentHtml: `
      <div class="row g-4">
        <div class="col-xl-8">
          <div class="tt-card tt-card-body" id="new-change-card">
            <div class="tt-skeleton tt-skeleton-lg mb-3" style="width:40%"></div>
            <div class="tt-skeleton mb-2"></div>
            <div class="tt-skeleton mb-2" style="width:85%"></div>
            <div class="tt-skeleton" style="width:60%"></div>
          </div>
        </div>
        <div class="col-xl-4">
          <div class="tt-card mb-4">
            <div class="tt-card-head">
              <h2 class="tt-card-title"><i class="bi bi-check2-circle" aria-hidden="true"></i>Approval procedure</h2>
            </div>
            <div class="tt-card-body pt-0">
              <div class="tt-info-list">
                <div class="d-flex gap-2"><i class="bi bi-1-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">Draft</div><div class="small text-body-secondary">Prepare the change and submit it for approval when complete.</div></div></div>
                <div class="d-flex gap-2"><i class="bi bi-2-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">Change manager approval</div><div class="small text-body-secondary">A <strong>change manager</strong> approves or rejects the submitted change. Creators can never approve or reject their own changes.</div></div></div>
                <div class="d-flex gap-2"><i class="bi bi-3-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">Implementation</div><div class="small text-body-secondary">Approved changes move to Current when implementation starts and to Past when completed, failed/rolled back or cancelled.</div></div></div>
              </div>
              <div class="alert alert-info small mt-3 mb-0" role="note"><i class="bi bi-people me-1" aria-hidden="true"></i>Rejected changes can be edited and resubmitted; editing returns them to draft.</div>
            </div>
          </div>
          <div class="tt-card mb-4">
            <div class="tt-card-head">
              <h2 class="tt-card-title"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i>Collision handling</h2>
            </div>
            <div class="tt-card-body pt-0">
              <p class="small text-body-secondary">Tiny Tickets checks every change against other <strong>approved</strong> and <strong>in-progress</strong> changes that affect the same CIs.</p>
              <ul class="small text-body-secondary mb-0">
                <li>Overlapping planned windows on a shared CI block approval.</li>
                <li>An in-progress change on a shared CI blocks approval and start of another change, regardless of its window.</li>
                <li>Draft and submitted changes show collision warnings so the schedule or CIs can be adjusted before approval.</li>
              </ul>
            </div>
          </div>
          <div class="tt-card">
            <div class="tt-card-head">
              <h2 class="tt-card-title"><i class="bi bi-eye" aria-hidden="true"></i>Who sees what</h2>
            </div>
            <div class="tt-card-body pt-0">
              <p class="small text-body-secondary mb-0">Change roles (<strong>change_coordinator</strong>, <strong>change_manager</strong>) and master administrators see all changes in full. CI owners see basic information once a change is approved — limited to their own CIs, without implementation plans, approvals or audit data.</p>
            </div>
          </div>
        </div>
      </div>`,
  });

  let template;
  try {
    template = await dataSource.getForm('change');
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load the change form');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const card = shell.app.querySelector('#new-change-card');
  const host = document.createElement('div');
  card.replaceChildren(host);

  const renderer = new FormRenderer({
    form: template,
    meta: store.state.meta,
    permissions: store.state.permissions,
    context: {},
    submitLabel: 'Create draft change',
    busyLabel: 'Creating draft…',
    onValuesChange: () => scheduleCalendar(),
    onSubmit: async (values) => {
      const created = await dataSource.createChange(values);
      toast(`${created.reference} was created as a draft. Submit it for approval when ready.`, { type: 'success', title: 'Change created' });
      window.location.hash = `#/changes/${encodeURIComponent(created.id)}`;
      return created;
    },
  });
  renderer.mount(host);

  // Calendar day/week strip showing nearby changes to help pick a collision-free window.
  const calCard = document.createElement('div');
  calCard.className = 'tt-card mb-4';
  calCard.innerHTML = '<div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-calendar3" aria-hidden="true"></i>Nearby change calendar</h2></div><div class="tt-card-body pt-0" data-change-calendar><span class="small text-body-secondary">Pick a planned start to load nearby changes.</span></div>';
  const rightCol = shell.app.querySelector('.col-xl-4');
  if (rightCol) rightCol.insertBefore(calCard, rightCol.firstChild);
  const calHost = calCard.querySelector('[data-change-calendar]');
  let calTimer = null;
  function scheduleCalendar() { window.clearTimeout(calTimer); calTimer = window.setTimeout(refreshCalendar, 250); }
  function utcDate(iso) { return iso && /^\d{4}-\d{2}-\d{2}/.test(iso) ? iso.slice(0, 10) : new Date().toISOString().slice(0, 10); }
  function addDays(dateStr, n) { const d = new Date(dateStr + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
  async function refreshCalendar() {
    if (!navCtx.isCurrent()) return;
    const v = renderer.getValues();
    const start = utcDate(v.plannedStart);
    const from = addDays(start, -1); const to = addDays(start, 8);
    const selectedAssets = Array.isArray(v.assetIds) ? v.assetIds : [];
    try {
      const data = await dataSource.getChangeCalendar(from, to);
      const changes = data.changes || [];
      const days = [];
      for (let i = 0; i < 8; i++) {
        const day = addDays(start, i);
        const dayChanges = changes.filter((c) => c.plannedStart.slice(0, 10) <= day && c.plannedEnd.slice(0, 10) >= day);
        days.push(`<div class="mb-2"><div class="small fw-semibold ${day === start ? 'text-primary' : ''}">${escapeHtml(day)}${day === start ? ' · planned start' : ''}</div>${dayChanges.length ? dayChanges.map((c) => {
          const shared = selectedAssets.length && Array.isArray(c.assetIds) && c.assetIds.some((id) => selectedAssets.includes(id));
          return `<a class="d-block small text-decoration-none mb-1" href="#/changes/${encodeURIComponent(c.id)}" title="${escapeHtml(c.title)}">${badge(c.statusLabel || c.status, c.statusColor || 'secondary')} <span class="tt-mono">${escapeHtml(c.reference)}</span>${shared ? ' <span class="text-danger">⚠ shared CI</span>' : ''} <span class="text-body-secondary">${escapeHtml(c.plannedStart.slice(11, 16))}–${escapeHtml(c.plannedEnd.slice(11, 16))} ${escapeHtml(c.title)}</span></a>`;
        }).join('') : '<div class="small text-body-secondary">Free</div>'}</div>`);
      }
      calHost.innerHTML = days.join('');
    } catch (error) {
      calHost.innerHTML = `<span class="small text-body-secondary">${escapeHtml(error.message || 'Calendar unavailable.')}</span>`;
    }
  }
  scheduleCalendar();
}
