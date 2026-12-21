/**
 * Release detail page: linked changes, UTC deployment window, go/no-go
 * checklist, deployment start, outcome/rollback recording, linked incidents,
 * PIRs and improvement actions.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { toReleaseView } from '../transformers/view-models.js';
import { timelineHtml } from '../ui/ticket-widgets.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { openReleaseEditor } from '../ui/release-editor.js';
import { infoRow } from '../ui/components.js';
import { incidentStatusBadge } from '../ui/decorators/incidents.js';
import { renderDecoration } from '../ui/decoration.js';
import { changeStatusBadge, releaseOutcomeBadge, releaseOutcomeLabel, releaseStatusBadge, releaseVerificationBadge, releaseVerificationLabel } from '../ui/decorators/changes.js';
import { improvementPirStatusBadge } from '../ui/decorators/improvement.js';


function changeLinkCard(change) {
  return `
    <a class="tt-collision-item" href="#/changes/${encodeURIComponent(change.id)}" data-release-change="${escapeHtml(change.id)}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="tt-ticket-number">${escapeHtml(change.reference)}</span>
        ${renderDecoration(changeStatusBadge(change))}
      </div>
      <div class="fw-semibold small mt-1">${escapeHtml(change.title)}</div>
      <div class="small text-body-secondary mt-1"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(change.windowLabel || '')} (UTC)</div>
      ${(change.assets || []).length ? `<div class="small text-body-secondary mt-1"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${change.assets.map((a) => escapeHtml(`${a.ciNumber} ${a.name}`)).join(', ')}</div>` : ''}
    </a>`;
}

function statusAlertHtml(vm) {
  const readiness = vm.readiness || {};
  const blockers = [];
  if (!readiness.hasChanges) blockers.push('link at least one approved change');
  if ((readiness.unapprovedChangeCount || 0) > 0) blockers.push(`${readiness.unapprovedChangeCount} linked change${readiness.unapprovedChangeCount === 1 ? ' is' : 's are'} not approved`);
  if (!readiness.goNoGoComplete) blockers.push(`${readiness.goNoGoRemaining} go/no-go check${readiness.goNoGoRemaining === 1 ? '' : 's'} incomplete`);
  if ((readiness.collisionCount || 0) > 0) blockers.push(`${readiness.collisionCount} change collision${readiness.collisionCount === 1 ? '' : 's'}`);
  if ((readiness.freezeConflictCount || 0) > 0) blockers.push(`${readiness.freezeConflictCount} freeze conflict${readiness.freezeConflictCount === 1 ? '' : 's'}`);
  const blockerText = blockers.length ? ` Before deployment: ${blockers.join('; ')}.` : '';

  if (vm.status === 'planned') {
    return `<div class="alert ${blockers.length ? 'alert-info' : 'alert-success'} small d-flex gap-2 align-items-start" role="note"><i class="bi bi-calendar2-plus mt-1" aria-hidden="true"></i><div><strong>Planned.</strong> Review linked changes and complete the go/no-go checklist before marking the release ready.${escapeHtml(blockerText)}</div></div>`;
  }
  if (vm.status === 'ready') {
    return `<div class="alert ${vm.readiness?.canDeploy ? 'alert-success' : 'alert-warning'} small d-flex gap-2 align-items-start" role="note"><i class="bi bi-clipboard-check mt-1" aria-hidden="true"></i><div><strong>Ready for deployment.</strong>${vm.readiness?.canDeploy ? ' All linked changes are approved and no collisions or freezes block the release window.' : escapeHtml(blockerText || ' Resolve readiness blockers before starting deployment.')}</div></div>`;
  }
  if (vm.status === 'deploying') {
    return `<div class="alert alert-warning small d-flex gap-2 align-items-start" role="note"><i class="bi bi-rocket-takeoff mt-1" aria-hidden="true"></i><div><strong>Deployment in progress.</strong> Linked changes moved to in progress. Record the deployment outcome when finished.</div></div>`;
  }
  if (vm.status === 'deployed') {
    return `<div class="alert alert-success small d-flex gap-2 align-items-start" role="note"><i class="bi bi-check2-circle mt-1" aria-hidden="true"></i><div><strong>Deployment completed</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.verificationResult ? ' Verification: ' + escapeHtml(releaseVerificationLabel(vm.verificationResult)) + '.' : ''}${vm.outcomeNotes ? ' ' + escapeHtml(vm.outcomeNotes) : ''}</div></div>`;
  }
  if (vm.status === 'rolled_back') {
    return `<div class="alert alert-danger small d-flex gap-2 align-items-start" role="alert"><i class="bi bi-arrow-counterclockwise mt-1" aria-hidden="true"></i><div><strong>${escapeHtml(releaseOutcomeLabel(vm.outcome) || 'Rolled back')}</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.verificationResult ? ' Verification: ' + escapeHtml(releaseVerificationLabel(vm.verificationResult)) + '.' : ''}${vm.rollbackReason ? ' Reason: ' + escapeHtml(vm.rollbackReason) : ''}${vm.outcomeNotes ? ' ' + escapeHtml(vm.outcomeNotes) : ''}</div></div>`;
  }
  if (vm.status === 'cancelled') {
    return `<div class="alert alert-secondary small d-flex gap-2 align-items-start" role="note"><i class="bi bi-slash-circle mt-1" aria-hidden="true"></i><div><strong>Cancelled.</strong> ${escapeHtml(vm.cancelReason || '')}</div></div>`;
  }
  return '';
}

function detailHtml(vm) {
  const permissions = vm.permissions || {};
  const readiness = vm.readiness || {};
  const changes = Array.isArray(vm.linkedChanges) ? vm.linkedChanges : [];
  const collisions = Array.isArray(vm.collisions) ? vm.collisions : [];
  const freezes = Array.isArray(vm.freezeConflicts) ? vm.freezeConflicts : [];
  const incidents = Array.isArray(vm.incidents) ? vm.incidents : [];
  const pirs = Array.isArray(vm.linkedPirs) ? vm.linkedPirs : [];
  const actions = Array.isArray(vm.improvementActions) ? vm.improvementActions : [];
  const goNoGo = Array.isArray(vm.goNoGo) ? vm.goNoGo : [];
  const doneCount = goNoGo.filter((item) => item.done).length;

  return `
    <div class="tt-breadcrumb"><a href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Releases</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="release-summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(releaseStatusBadge(vm))}
              ${vm.version ? badge(`v${vm.version}`, 'secondary', 'bi-tag') : ''}
              ${vm.outcome ? renderDecoration(releaseOutcomeBadge(vm)) : ''}
              ${vm.verificationResult ? renderDecoration(releaseVerificationBadge(vm)) : ''}
              ${vm.hasCollisions ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.hasFreezeConflict ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow') : ''}
            </div>
            <div class="tt-detail-meta mb-3">
              <span><span class="tt-mono">${escapeHtml(vm.reference)}</span></span>
              <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
            </div>
            ${statusAlertHtml(vm)}
            <h2 class="tt-card-title mb-2" id="release-summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>Release scope</h2>
            <div class="tt-prose mb-0">${escapeHtml(vm.description || '')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-changes-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-changes-title"><i class="bi bi-diagram-2" aria-hidden="true"></i>Linked changes (${escapeHtml(String(changes.length))})</h2>
              <p class="tt-card-subtitle">All linked changes must be approved before deployment. New or changed links can be edited while planned or ready.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${changes.length ? `<div class="tt-list-tight">${changes.map(changeLinkCard).join('')}</div>` : '<div class="tt-empty small py-3">No changes are linked yet. Edit the release to select approved changes.</div>'}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-gonogo-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-gonogo-title"><i class="bi bi-clipboard-check" aria-hidden="true"></i>Go/no-go checklist</h2>
              <p class="tt-card-subtitle">All checks must be complete before marking the release ready and starting deployment. ${escapeHtml(String(doneCount))} of ${escapeHtml(String(goNoGo.length))} complete.</p>
            </div>
            <div>${goNoGo.length && doneCount === goNoGo.length ? badge('All checks complete', 'success', 'bi-check2-circle') : badge(`${goNoGo.length - doneCount} remaining`, 'warning', 'bi-hourglass-split')}</div>
          </div>
          <div class="tt-card-body pt-1" data-release-gonogo>
            ${goNoGo.length ? `<div class="tt-list-tight">${goNoGo.map((item) => `
              <label class="d-flex align-items-start gap-2 border-bottom py-2 mb-0" for="gng_${escapeHtml(item.id)}">
                <input class="form-check-input mt-1" type="checkbox" id="gng_${escapeHtml(item.id)}" data-go-no-go-item="${escapeHtml(item.id)}"${item.done ? ' checked' : ''}${permissions.canEdit ? '' : ' disabled'}>
                <span><span class="fw-semibold small ${item.done ? 'text-decoration-line-through text-body-secondary' : ''}">${escapeHtml(item.label)}</span>${item.notes ? `<span class="d-block small text-body-secondary">${escapeHtml(item.notes)}</span>` : ''}</span>
              </label>`).join('')}</div>` : '<div class="tt-empty small py-3">No go/no-go checks yet. Edit the release to add checks.</div>'}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-followup-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-followup-title"><i class="bi bi-journal-text" aria-hidden="true"></i>PIRs &amp; improvement actions</h2>
              <p class="tt-card-subtitle">Post-incident reviews and improvement actions linked to this release, its changes or its incidents. Use these for failed or rolled-back deployments.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
              ${vm.permissions?.canLinkPir ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-action="release-create-pir"><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>Create draft PIR</button>' : ''}
              ${vm.permissions?.canLinkImprovement ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-action="release-create-action"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Improvement action</button>' : ''}
            </div>
          </div>
          <div class="tt-card-body pt-1">
            <div class="small fw-semibold text-body-secondary mb-2">Post-incident reviews (${escapeHtml(String(pirs.length))})</div>
            ${pirs.length ? `<div class="tt-list-tight mb-3">${pirs.map((pir) => `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-release-pir="${escapeHtml(pir.id)}"><div><span class="fw-semibold small">${escapeHtml(pir.title)}</span><div class="small text-body-secondary">${pir.ticketNumber ? escapeHtml(pir.ticketNumber) + ' · ' : ''}${renderDecoration(improvementPirStatusBadge(pir.status))}</div></div><a class="btn btn-sm btn-outline-secondary" href="#/reports/improvement">Open improvement workspace</a></div>`).join('')}</div>` : '<div class="tt-empty small py-2 mb-3">No PIRs linked to this release yet.</div>'}
            <div class="small fw-semibold text-body-secondary mb-2">Improvement actions (${escapeHtml(String(actions.length))})</div>
            ${actions.length ? `<div class="tt-list-tight">${actions.map((action) => `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-release-action="${escapeHtml(action.id)}"><div><span class="fw-semibold small">${escapeHtml(action.title)}</span><div class="small text-body-secondary">${escapeHtml(action.status || 'open')}${action.ownerName ? ' · ' + escapeHtml(action.ownerName) : ''}${action.dueDate ? ' · due ' + escapeHtml(action.dueDate) : ''}</div></div></div>`).join('')}</div>` : '<div class="tt-empty small py-2">No improvement actions linked to this release or its changes yet.</div>'}
          </div>
        </section>

        <section class="tt-card" aria-labelledby="release-timeline-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-timeline-title"><i class="bi bi-clock-history" aria-hidden="true"></i>Audit timeline</h2>
              <p class="tt-card-subtitle">Creation, edits, readiness, deployment start, outcome/rollback and cancellation events.</p>
            </div>
          </div>
          <div class="tt-card-body pt-2">${timelineHtml(vm.timeline)}</div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="release-schedule-title">
          <div class="tt-card-head"><h2 class="tt-card-title" id="release-schedule-title"><i class="bi bi-calendar2-range" aria-hidden="true"></i>Deployment schedule</h2></div>
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${infoRow('Planned start (UTC)', escapeHtml(vm.plannedStartLabel))}
              ${infoRow('Planned end (UTC)', escapeHtml(vm.plannedEndLabel))}
              ${infoRow('Owner', escapeHtml(vm.ownerName || 'Unassigned'))}
              ${infoRow('Support group', escapeHtml(vm.supportGroupName || 'None'))}
              ${infoRow('Maintenance window', vm.maintenanceWindow ? `${escapeHtml(vm.maintenanceWindow.name)}<div class="small text-body-secondary">${escapeHtml(vm.maintenanceWindow.start)} → ${escapeHtml(vm.maintenanceWindow.end)} UTC</div>` : 'None')}
              ${infoRow('Actual start (UTC)', escapeHtml(vm.actualStartLabel))}
              ${infoRow('Actual end (UTC)', escapeHtml(vm.actualEndLabel))}
              ${infoRow('Created', escapeHtml(vm.createdLabel))}
              ${infoRow('Last updated', escapeHtml(vm.updatedLabel))}
            </dl>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-warnings-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-warnings-title"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i>Deployment checks</h2>
              <p class="tt-card-subtitle">Collisions across linked changes and freeze windows overlapping the release window.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${collisions.length ? `<div class="alert alert-danger small" role="alert"><strong>${escapeHtml(String(collisions.length))} collision${collisions.length === 1 ? '' : 's'}.</strong> Linked changes overlap other approved/in-progress changes on shared CIs. Deployment is blocked until resolved.</div><div class="tt-list-tight mb-3">${collisions.map((collision) => `<div class="small border-bottom py-1"><a href="#/changes/${encodeURIComponent(collision.changeId)}"><span class="tt-mono">${escapeHtml(collision.reference)}</span> ${escapeHtml(collision.title)}</a><div class="text-body-secondary">${escapeHtml(collision.reason === 'in_progress' ? 'Another change is already in progress on this CI' : (collision.reason === 'overlap' ? 'Planned windows overlap on this CI' : (collision.reason || '')))}</div></div>`).join('')}</div>` : `<div class="alert alert-success small mb-3" role="note"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>No change collisions block this release.</div>`}
            ${freezes.length ? `<div class="alert alert-danger small mb-2" role="alert"><strong>${escapeHtml(String(freezes.length))} freeze conflict${freezes.length === 1 ? '' : 's'}.</strong> Move the release outside the freeze before deploying.</div>${freezes.map((freeze) => `<div class="alert alert-danger small mb-2" role="alert"><i class="bi bi-snow me-1" aria-hidden="true"></i><strong>${escapeHtml(freeze.name)}</strong><div>${escapeHtml(freeze.start)} → ${escapeHtml(freeze.end)} UTC</div>${freeze.description ? `<div class="mt-1">${escapeHtml(freeze.description)}</div>` : ''}</div>`).join('')}` : '<div class="tt-empty small py-2">No change freeze overlaps the release window.</div>'}
            <a class="small" href="#/change-calendar">Open change calendar →</a>
          </div>
        </section>

        <section class="tt-card" aria-labelledby="release-incidents-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="release-incidents-title"><i class="bi bi-link-45deg" aria-hidden="true"></i>Linked incidents</h2>
              <p class="tt-card-subtitle">Post-release incidents linked when recording the deployment outcome.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${incidents.length ? `<div class="tt-list-tight">${incidents.map((incident) => `<a class="d-block border-bottom py-2 text-decoration-none" href="#/tickets/${encodeURIComponent(incident.id)}" data-release-incident="${escapeHtml(incident.id)}"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><span class="tt-ticket-number">${escapeHtml(incident.number)}</span>${renderDecoration(incidentStatusBadge(incident))}</div><div class="small fw-semibold mt-1">${escapeHtml(incident.title)}</div></a>`).join('')}</div>` : '<div class="tt-empty small py-3">No incidents linked.</div>'}
          </div>
        </section>
      </div>
    </div>`;
}

function headerActions(vm) {
  const permissions = vm.permissions || {};
  const parts = ['<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Releases</a>'];
  if (permissions.canEdit) parts.push('<button type="button" class="btn btn-outline-secondary" data-action="edit-release"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit</button>');
  if (permissions.canMarkReady) parts.push('<button type="button" class="btn btn-primary" data-action="ready-release"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>Mark ready</button>');
  if (permissions.canStart) parts.push(`<button type="button" class="btn btn-primary" data-action="start-release"${vm.readiness?.canDeploy ? '' : ' disabled title="Resolve readiness blockers before starting deployment"'}><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>Start deployment</button>`);
  if (permissions.canRecordOutcome) parts.push('<button type="button" class="btn btn-primary" data-action="outcome-release"><i class="bi bi-flag me-1" aria-hidden="true"></i>Record outcome</button>');
  if (permissions.canCancel) parts.push('<button type="button" class="btn btn-outline-danger" data-action="cancel-release"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Cancel</button>');
  return parts.join('');
}

export async function renderReleaseDetailPage(navCtx) {
  const id = navCtx.params.id;
  const shell = renderShell({
    path: '/releases',
    title: 'Release',
    subtitle: 'Loading release…',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Releases</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading release…</div></div>',
  });

  let current = null;

  function renderRelease(release) {
    current = release;
    const vm = toReleaseView(release);
    shell.setHeader({
      title: vm.name,
      subtitle: `${vm.reference}${vm.version ? ' · v' + vm.version : ''} · ${vm.windowLabel} (UTC)`,
      actionsHtml: headerActions(vm),
    });
    shell.contentEl.innerHTML = detailHtml(vm);
  }

  async function refresh({ silent = false } = {}) {
    try {
      const release = await dataSource.getRelease(id);
      if (navCtx.isCurrent()) renderRelease(release);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) {
        toast(error.message || 'Unable to refresh the release.', { type: 'danger' });
      } else {
        shell.setHeader({
          title: 'Release not available',
          subtitle: 'It may not exist or you may not have access to it.',
          actionsHtml: '<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to releases</a>',
        });
        shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to open this release');
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  shell.contentEl.addEventListener('change', async (event) => {
    const control = event.target.closest('[data-go-no-go-item]');
    if (!control || !current) return;
    const permissions = current.permissions || {};
    if (!permissions.canEdit) return;
    const itemId = control.dataset.goNoGoItem;
    const goNoGo = (current.goNoGo || []).map((item) => (item.id === itemId ? { ...item, done: Boolean(control.checked) } : item));
    try {
      const updated = await dataSource.updateRelease(current.id, { goNoGo });
      renderRelease(updated);
      toast('Go/no-go checklist updated.', { type: 'success', title: 'Checklist saved' });
    } catch (error) {
      toast(error.message || 'Unable to update the checklist.', { type: 'danger', title: 'Update failed' });
      await refresh({ silent: true });
    }
  });

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !current) return;
    if (!shell.actionsEl.contains(button) && !shell.contentEl.contains(button)) return;
    const action = button.dataset.action;
    if (!['edit-release', 'ready-release', 'start-release', 'outcome-release', 'cancel-release', 'release-create-pir', 'release-create-action'].includes(action)) return;
    event.preventDefault();
    if (button.disabled) return;

    if (action === 'edit-release') {
      try {
        const updated = await openReleaseEditor(current);
        if (updated) {
          renderRelease(updated);
          toast(`${updated.reference} saved.`, { type: 'success', title: 'Release saved' });
        }
      } catch (error) {
        toast(error.message || 'Unable to save the release.', { type: 'danger', title: 'Save failed' });
      }
      return;
    }

    if (action === 'ready-release') {
      try {
        const updated = await dataSource.markReleaseReady(current.id);
        renderRelease(updated);
        toast(`${updated.reference} is ready for deployment.`, { type: 'success', title: 'Release ready' });
      } catch (error) {
        toast(error.message || 'Unable to mark the release ready.', { type: 'danger', title: 'Readiness check failed' });
        await refresh({ silent: true });
      }
      return;
    }

    if (action === 'start-release') {
      try {
        const updated = await dataSource.startRelease(current.id);
        renderRelease(updated);
        toast(`${updated.reference} deployment started; linked changes are in progress.`, { type: 'success', title: 'Deployment started' });
      } catch (error) {
        toast(error.message || 'Unable to start deployment.', { type: 'danger', title: 'Deployment blocked' });
        await refresh({ silent: true });
      }
      return;
    }

    if (action === 'outcome-release') {
      try {
        const updated = await openFormModal({
          title: `Record outcome for ${current.reference}`,
          formName: 'release_outcome',
          size: 'modal-xl',
          values: {
            outcome: 'deployed',
            verificationResult: 'verified',
            outcomeNotes: '',
            rollbackReason: '',
            incidentIds: Array.isArray(current.incidentIds) ? [...current.incidentIds] : [],
          },
          submitLabel: 'Record outcome',
          busyLabel: 'Recording outcome…',
          onSubmit: async (values) => dataSource.recordReleaseOutcome(current.id, values),
        });
        if (updated) {
          renderRelease(updated);
          toast(`${updated.reference} outcome recorded: ${releaseOutcomeLabel(updated.outcome)}.`, { type: 'success', title: 'Outcome recorded' });
        }
      } catch (error) {
        toast(error.message || 'Unable to record the deployment outcome.', { type: 'danger', title: 'Outcome failed' });
      }
      return;
    }

    if (action === 'cancel-release') {
      try {
        const updated = await openFormModal({
          title: `Cancel ${current.reference}`,
          formName: 'release_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: `<div class="alert alert-warning small"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Cancelling “${escapeHtml(current.name)}” closes the release without deployment. Linked changes are not modified.</div>`,
          submitLabel: 'Cancel release',
          busyLabel: 'Cancelling…',
          onSubmit: async (values) => dataSource.cancelRelease(current.id, { reason: values.reason }),
        });
        if (updated) {
          renderRelease(updated);
          toast(`${updated.reference} cancelled.`, { type: 'success', title: 'Release cancelled' });
        }
      } catch (error) {
        toast(error.message || 'Unable to cancel the release.', { type: 'danger', title: 'Cancellation failed' });
      }
      return;
    }

    if (action === 'release-create-pir') {
      try {
        const resolvedIncident = (current.incidents || []).find((incident) => ['resolved', 'closed'].includes(incident.status));
        const payload = {
          title: `Post-incident review — ${current.name}`.slice(0, 160),
          status: 'draft',
          summary: '',
          timelineNotes: '',
          rootCause: '',
          whatWentWell: '',
          whatWentPoorly: '',
          lessonsLearned: '',
          facilitatorId: current.ownerId || store.state.user?.id || '',
          releaseId: current.id,
          changeId: (current.changeIds || [])[0] || '',
        };
        if (resolvedIncident) payload.ticketId = resolvedIncident.id;
        const saved = await dataSource.createPir(payload);
        toast(`Draft PIR “${saved.title}” created and linked to ${current.reference}.`, { type: 'success', title: 'PIR created' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to create a linked PIR.', { type: 'danger', title: 'PIR not created' });
      }
      return;
    }

    if (action === 'release-create-action') {
      try {
        const today = new Date().toISOString().slice(0, 10);
        const saved = await openFormModal({
          title: `Improvement action for ${current.reference}`,
          formName: 'improvement_action',
          size: 'modal-lg',
          values: {
            title: `Follow up ${current.reference} deployment outcome`,
            description: `Capture lessons learned and follow-up work from release “${current.name}”.`,
            sourceType: 'release_failure',
            sourceId: current.id,
            sourceLabel: `${current.reference}${current.name ? ' — ' + current.name : ''}`.slice(0, 160),
            priority: current.status === 'rolled_back' ? 'high' : 'medium',
            status: 'open',
            ownerId: current.ownerId || '',
            dueDate: today,
            benefit: '',
            progressNotes: '',
          },
          submitLabel: 'Create action',
          busyLabel: 'Creating action…',
          onSubmit: async (values) => dataSource.createImprovementAction(values),
        });
        if (saved) {
          toast(`Improvement action “${saved.title}” created and linked to ${current.reference}.`, { type: 'success', title: 'Action created' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to create the improvement action.', { type: 'danger', title: 'Action not created' });
      }
    }
  });
}
