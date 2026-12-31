/**
 * Release detail page: linked changes, UTC deployment window, go/no-go
 * checklist, deployment start, outcome/rollback recording, linked incidents,
 * PIRs and improvement actions.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { createDetailScreen } from '../../ui/detail-screen.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { toReleaseView } from '../../transformers/view-models.js';
import { timelineHtml } from '../../ui/ticket-widgets.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { openReleaseEditor } from '../../ui/release-editor.js';
import { infoRow, renderAlert, renderCardHead } from '../../ui/components.js';
import { incidentStatusBadge } from '../../ui/decorators/incidents.js';
import { renderDecoration } from '../../ui/decoration.js';
import { changeStatusBadge, releaseOutcomeBadge, releaseOutcomeLabel, releaseStatusBadge, releaseVerificationBadge, releaseVerificationLabel } from '../../ui/decorators/changes.js';
import { improvementPirStatusBadge } from '../../ui/decorators/improvement.js';
import { renderEmptyState } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';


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
  if (!readiness.hasChanges) blockers.push(t('pages.releaseDetail.blockerLinkChange'));
  if ((readiness.unapprovedChangeCount || 0) > 0) blockers.push(t(readiness.unapprovedChangeCount === 1 ? 'pages.releaseDetail.blockerUnapprovedChangeOne' : 'pages.releaseDetail.blockerUnapprovedChanges', { count: readiness.unapprovedChangeCount }));
  if (!readiness.goNoGoComplete) blockers.push(t(readiness.goNoGoRemaining === 1 ? 'pages.releaseDetail.blockerGoNoGoOne' : 'pages.releaseDetail.blockerGoNoGoMany', { count: readiness.goNoGoRemaining }));
  if ((readiness.collisionCount || 0) > 0) blockers.push(t(readiness.collisionCount === 1 ? 'pages.releaseDetail.blockerCollisionOne' : 'pages.releaseDetail.blockerCollisionMany', { count: readiness.collisionCount }));
  if ((readiness.freezeConflictCount || 0) > 0) blockers.push(t(readiness.freezeConflictCount === 1 ? 'pages.releases.freezeConflictOne' : 'pages.releases.freezeConflictMany', { count: readiness.freezeConflictCount }));
  const blockerText = blockers.length ? ` ${t('pages.releaseDetail.beforeDeployment', { blockers: blockers.join('; ') })}` : '';

  if (vm.status === 'planned') {
    return `<div class="alert ${blockers.length ? 'alert-info' : 'alert-success'} small d-flex gap-2 align-items-start" role="note"><i class="bi bi-calendar2-plus mt-1" aria-hidden="true"></i><div><strong>${escapeHtml(t('pages.releaseDetail.alertPlannedTitle'))}</strong> ${escapeHtml(t('pages.releaseDetail.alertPlannedText'))}${escapeHtml(blockerText)}</div></div>`;
  }
  if (vm.status === 'ready') {
    return `<div class="alert ${vm.readiness?.canDeploy ? 'alert-success' : 'alert-warning'} small d-flex gap-2 align-items-start" role="note"><i class="bi bi-clipboard-check mt-1" aria-hidden="true"></i><div><strong>${escapeHtml(t('pages.releaseDetail.alertReadyTitle'))}</strong>${vm.readiness?.canDeploy ? ` ${escapeHtml(t('pages.releaseDetail.readyCanDeployText'))}` : escapeHtml(blockerText || ` ${t('pages.releaseDetail.resolveReadiness')}`)}</div></div>`;
  }
  if (vm.status === 'deploying') {
    return renderAlert({ tone: "warning", icon: "bi-rocket-takeoff", contentHtml: `<div><strong>${escapeHtml(t('pages.releaseDetail.alertDeployingTitle'))}</strong> ${escapeHtml(t('pages.releaseDetail.alertDeployingText'))}</div>` });
  }
  if (vm.status === 'deployed') {
    return renderAlert({ tone: "success", icon: "bi-check2-circle", contentHtml: `<div><strong>${escapeHtml(t('pages.releaseDetail.alertDeployedTitle'))}</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.verificationResult ? ` ${escapeHtml(t('pages.releaseDetail.verificationText', { result: releaseVerificationLabel(vm.verificationResult) }))}` : ''}${vm.outcomeNotes ? ` ${escapeHtml(vm.outcomeNotes)}` : ''}</div>` });
  }
  if (vm.status === 'rolled_back') {
    return renderAlert({ tone: "danger", icon: "bi-arrow-counterclockwise", role: "alert", contentHtml: `<div><strong>${escapeHtml(releaseOutcomeLabel(vm.outcome) || t('pages.releaseDetail.rolledBackFallback'))}</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.verificationResult ? ` ${escapeHtml(t('pages.releaseDetail.verificationText', { result: releaseVerificationLabel(vm.verificationResult) }))}` : ''}${vm.rollbackReason ? ` ${escapeHtml(t('pages.releaseDetail.reasonText', { reason: vm.rollbackReason }))}` : ''}${vm.outcomeNotes ? ` ${escapeHtml(vm.outcomeNotes)}` : ''}</div>` });
  }
  if (vm.status === 'cancelled') {
    return renderAlert({ tone: "secondary", icon: "bi-slash-circle", contentHtml: `<div><strong>${escapeHtml(t('pages.releaseDetail.alertCancelledTitle'))}</strong> ${escapeHtml(vm.cancelReason || '')}</div>` });
  }
  return '';
}

function detailHtml(vm) {
  const canEditRelease = canOperation('release', 'update', vm);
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
    <div class="tt-breadcrumb"><a href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.title'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="release-summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(releaseStatusBadge(vm))}
              ${vm.version ? badge(`v${vm.version}`, 'secondary', 'bi-tag') : ''}
              ${vm.outcome ? renderDecoration(releaseOutcomeBadge(vm)) : ''}
              ${vm.verificationResult ? renderDecoration(releaseVerificationBadge(vm)) : ''}
              ${vm.hasCollisions ? badge(t(vm.collisionCount === 1 ? 'pages.releases.collisionOne' : 'pages.releases.collisionMany', { count: vm.collisionCount }), 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.hasFreezeConflict ? badge(t(vm.freezeCount === 1 ? 'pages.releases.freezeConflictOne' : 'pages.releases.freezeConflictMany', { count: vm.freezeCount }), 'danger', 'bi-snow') : ''}
            </div>
            <div class="tt-detail-meta mb-3">
              <span><span class="tt-mono">${escapeHtml(vm.reference)}</span></span>
              <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
            </div>
            ${statusAlertHtml(vm)}
            <h2 class="tt-card-title mb-2" id="release-summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.releaseScopeTitle'))}</h2>
            <div class="tt-prose mb-0">${escapeHtml(vm.description || '')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-changes-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-2" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.linkedChangesTitle', { count: changes.length }))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.linkedChangesSubtitle')), headingId: "release-changes-title" })}
          <div class="tt-card-body pt-1">
            ${changes.length ? `<div class="tt-list-tight">${changes.map(changeLinkCard).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.linkedChangesEmpty')) })}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-gonogo-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.goNoGoTitle'))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.goNoGoSubtitle', { done: doneCount, total: goNoGo.length })), actionsHtml: `<div>${goNoGo.length && doneCount === goNoGo.length ? badge(t('pages.releaseDetail.allChecksComplete'), 'success', 'bi-check2-circle') : badge(t('pages.releaseDetail.remainingChecks', { count: goNoGo.length - doneCount }), 'warning', 'bi-hourglass-split')}</div>`, headingId: "release-gonogo-title" })}
          <div class="tt-card-body pt-1" data-release-gonogo>
            ${goNoGo.length ? `<div class="tt-list-tight">${goNoGo.map((item) => `
              <label class="d-flex align-items-start gap-2 border-bottom py-2 mb-0" for="gng_${escapeHtml(item.id)}">
                <input class="form-check-input mt-1" type="checkbox" id="gng_${escapeHtml(item.id)}" data-go-no-go-item="${escapeHtml(item.id)}"${item.done ? ' checked' : ''}${canEditRelease ? '' : ' disabled'}>
                <span><span class="fw-semibold small ${item.done ? 'text-decoration-line-through text-body-secondary' : ''}">${escapeHtml(item.label)}</span>${item.notes ? `<span class="d-block small text-body-secondary">${escapeHtml(item.notes)}</span>` : ''}</span>
              </label>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.goNoGoEmpty')) })}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-followup-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.followupTitle'))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.followupSubtitle')), actionsHtml: `<div class="d-flex flex-wrap gap-2">
              ${canOperation('release', 'link_pir', vm) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="release-create-pir"><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.createDraftPir'))}</button>` : ''}
              ${canOperation('release', 'link_improvement', vm) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="release-create-action"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.improvementActionButton'))}</button>` : ''}
            </div>`, headingId: "release-followup-title" })}
          <div class="tt-card-body pt-1">
            <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.releaseDetail.pirsHeading', { count: pirs.length }))}</div>
            ${pirs.length ? `<div class="tt-list-tight mb-3">${pirs.map((pir) => `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-release-pir="${escapeHtml(pir.id)}"><div><span class="fw-semibold small">${escapeHtml(pir.title)}</span><div class="small text-body-secondary">${pir.ticketNumber ? escapeHtml(pir.ticketNumber) + ' - ' : ''}${renderDecoration(improvementPirStatusBadge(pir.status))}</div></div><a class="btn btn-sm btn-outline-secondary" href="#/reports/improvement">${escapeHtml(t('pages.releaseDetail.openImprovementWorkspace'))}</a></div>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.pirsEmpty')) })}
            <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.releaseDetail.actionsHeading', { count: actions.length }))}</div>
            ${actions.length ? `<div class="tt-list-tight">${actions.map((action) => `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-release-action="${escapeHtml(action.id)}"><div><span class="fw-semibold small">${escapeHtml(action.title)}</span><div class="small text-body-secondary">${escapeHtml(action.status || 'open')}${action.ownerName ? ' - ' + escapeHtml(action.ownerName) : ''}${action.dueDate ? ` - ${escapeHtml(t('pages.releaseDetail.actionDue', { date: action.dueDate }))}` : ''}</div></div></div>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.actionsEmpty')) })}
          </div>
        </section>

        <section class="tt-card" aria-labelledby="release-timeline-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.timelineTitle'))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.timelineSubtitle')), headingId: "release-timeline-title" })}
          <div class="tt-card-body pt-2">${timelineHtml(vm.timeline)}</div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="release-schedule-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.scheduleTitle'))}`, headingId: "release-schedule-title" })}
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${infoRow(t('pages.releaseDetail.rowPlannedStart'), escapeHtml(vm.plannedStartLabel))}
              ${infoRow(t('pages.releaseDetail.rowPlannedEnd'), escapeHtml(vm.plannedEndLabel))}
              ${infoRow(t('pages.releaseDetail.rowOwner'), escapeHtml(vm.ownerName || t('pages.releaseDetail.unassigned')))}
              ${infoRow(t('pages.releaseDetail.rowSupportGroup'), escapeHtml(vm.supportGroupName || t('pages.releaseDetail.none')))}
              ${infoRow(t('pages.releaseDetail.rowMaintenanceWindow'), vm.maintenanceWindow ? `${escapeHtml(vm.maintenanceWindow.name)}<div class="small text-body-secondary">${escapeHtml(vm.maintenanceWindow.start)} -> ${escapeHtml(vm.maintenanceWindow.end)} UTC</div>` : escapeHtml(t('pages.releaseDetail.none')))}
              ${infoRow(t('pages.releaseDetail.rowActualStart'), escapeHtml(vm.actualStartLabel))}
              ${infoRow(t('pages.releaseDetail.rowActualEnd'), escapeHtml(vm.actualEndLabel))}
              ${infoRow(t('pages.releaseDetail.rowCreated'), escapeHtml(vm.createdLabel))}
              ${infoRow(t('pages.releaseDetail.rowLastUpdated'), escapeHtml(vm.updatedLabel))}
            </dl>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="release-warnings-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.checksTitle'))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.checksSubtitle')), headingId: "release-warnings-title" })}
          <div class="tt-card-body pt-1">
            ${collisions.length ? `${renderAlert({ tone: "danger", icon: null, role: "alert", contentHtml: `<strong>${escapeHtml(t(collisions.length === 1 ? 'pages.releases.collisionOne' : 'pages.releases.collisionMany', { count: collisions.length }))}.</strong> ${escapeHtml(t('pages.releaseDetail.collisionBlockedMessage'))}` })}<div class="tt-list-tight mb-3">${collisions.map((collision) => `<div class="small border-bottom py-1"><a href="#/changes/${encodeURIComponent(collision.changeId)}"><span class="tt-mono">${escapeHtml(collision.reference)}</span> ${escapeHtml(collision.title)}</a><div class="text-body-secondary">${escapeHtml(collision.reason === 'in_progress' ? t('pages.releaseDetail.collisionReasonInProgress') : (collision.reason === 'overlap' ? t('pages.releaseDetail.collisionReasonOverlap') : (collision.reason || '')))}</div></div>`).join('')}</div>` : renderAlert({ tone: "success", icon: "bi-shield-check", className: "mb-3", contentHtml: escapeHtml(t('pages.releaseDetail.noCollisionBlockers')) })}
            ${freezes.length ? `${renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-2", contentHtml: `<strong>${escapeHtml(t(freezes.length === 1 ? 'pages.releases.freezeConflictOne' : 'pages.releases.freezeConflictMany', { count: freezes.length }))}.</strong> ${escapeHtml(t('pages.releaseDetail.freezeBlockedMessage'))}` })}${freezes.map((freeze) => `${renderAlert({ tone: "danger", icon: "bi-snow", role: "alert", className: "mb-2", contentHtml: `<strong>${escapeHtml(freeze.name)}</strong><div>${escapeHtml(freeze.start)} -> ${escapeHtml(freeze.end)} UTC</div>${freeze.description ? `<div class="mt-1">${escapeHtml(freeze.description)}</div>` : ''}` })}`).join('')}` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.noFreezeOverlap')) })}
            <a class="small" href="#/change-calendar">${escapeHtml(t('pages.releaseDetail.openChangeCalendar'))}</a>
          </div>
        </section>

        <section class="tt-card" aria-labelledby="release-incidents-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-link-45deg" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.incidentsTitle'))}`, subtitleHtml: escapeHtml(t('pages.releaseDetail.incidentsSubtitle')), headingId: "release-incidents-title" })}
          <div class="tt-card-body pt-1">
            ${incidents.length ? `<div class="tt-list-tight">${incidents.map((incident) => `<a class="d-block border-bottom py-2 text-decoration-none" href="#/tickets/${encodeURIComponent(incident.id)}" data-release-incident="${escapeHtml(incident.id)}"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><span class="tt-ticket-number">${escapeHtml(incident.number)}</span>${renderDecoration(incidentStatusBadge(incident))}</div><div class="small fw-semibold mt-1">${escapeHtml(incident.title)}</div></a>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.releaseDetail.noIncidents')) })}
          </div>
        </section>
      </div>
    </div>`;
}

function headerActions(vm) {
  const parts = [`<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.title'))}</a>`];
  if (canOperation('release', 'update', vm)) parts.push(`<button type="button" class="btn btn-outline-secondary" data-action="edit-release"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.edit'))}</button>`);
  if (canOperation('release', 'mark_ready', vm)) parts.push(`<button type="button" class="btn btn-primary" data-action="ready-release"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.markReady'))}</button>`);
  if (canOperation('release', 'start', vm)) parts.push(`<button type="button" class="btn btn-primary" data-action="start-release"${vm.readiness?.canDeploy ? '' : ` disabled title="${escapeHtml(t('pages.releaseDetail.startDeploymentDisabledTitle'))}"`}><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.startDeployment'))}</button>`);
  if (canOperation('release', 'record_outcome', vm)) parts.push(`<button type="button" class="btn btn-primary" data-action="outcome-release"><i class="bi bi-flag me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.recordOutcome'))}</button>`);
  if (canOperation('release', 'cancel', vm)) parts.push(`<button type="button" class="btn btn-outline-danger" data-action="cancel-release"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.cancel'))}</button>`);
  return parts.join('');
}

export async function renderReleaseDetailPage(navCtx) {
  const id = navCtx.params.id;
  const screen = createDetailScreen({
    path: '/releases',
    title: t('pages.releaseDetail.title'),
    subtitle: t('pages.releaseDetail.loadingSubtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.title'))}</a>`,
  });
  const shell = screen.shell;

  let current = null;

  function renderRelease(release) {
    current = release;
    const vm = toReleaseView(release);
    shell.setHeader({
      title: vm.name,
      subtitle: `${vm.reference}${vm.version ? ' - v' + vm.version : ''} - ${vm.windowLabel} (UTC)`,
      actionsHtml: headerActions(vm),
    });
    screen.setContent(detailHtml(vm));
  }

  async function refresh({ silent = false } = {}) {
    try {
      const release = await dataSource.getRelease(id);
      if (navCtx.isCurrent()) renderRelease(release);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) {
        toast(error.message || t('pages.releaseDetail.refreshFailed'), { type: 'danger' });
      } else {
        shell.setHeader({
          title: t('pages.releaseDetail.unavailableTitle'),
          subtitle: t('pages.releaseDetail.unavailableSubtitle'),
          actionsHtml: `<a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releaseDetail.backToReleases'))}</a>`,
        });
        screen.showError(error, t('pages.releaseDetail.openFailed'));
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  shell.contentEl.addEventListener('change', async (event) => {
    const control = event.target.closest('[data-go-no-go-item]');
    if (!control || !current) return;
    if (!canOperation('release', 'update', current)) return;
    const itemId = control.dataset.goNoGoItem;
    const goNoGo = (current.goNoGo || []).map((item) => (item.id === itemId ? { ...item, done: Boolean(control.checked) } : item));
    try {
      const updated = await dataSource.updateRelease(current.id, { goNoGo });
      renderRelease(updated);
      toast(t('pages.releaseDetail.checklistUpdatedToast'), { type: 'success', title: t('pages.releaseDetail.checklistSavedTitle') });
    } catch (error) {
      toast(error.message || t('pages.releaseDetail.checklistUpdateFailed'), { type: 'danger', title: t('pages.releaseDetail.updateFailedTitle') });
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
          toast(t('pages.releaseDetail.releaseSavedToast', { reference: updated.reference }), { type: 'success', title: t('pages.releases.savedTitle') });
        }
      } catch (error) {
        toast(error.message || t('pages.releases.saveFailedMessage'), { type: 'danger', title: t('pages.releases.saveFailedTitle') });
      }
      return;
    }

    if (action === 'ready-release') {
      try {
        const updated = await dataSource.markReleaseReady(current.id);
        renderRelease(updated);
        toast(t('pages.releaseDetail.readyToast', { reference: updated.reference }), { type: 'success', title: t('pages.releaseDetail.readyTitle') });
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.markReadyFailed'), { type: 'danger', title: t('pages.releaseDetail.readinessCheckFailedTitle') });
        await refresh({ silent: true });
      }
      return;
    }

    if (action === 'start-release') {
      try {
        const updated = await dataSource.startRelease(current.id);
        renderRelease(updated);
        toast(t('pages.releaseDetail.startedToast', { reference: updated.reference }), { type: 'success', title: t('pages.releaseDetail.startedTitle') });
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.startFailed'), { type: 'danger', title: t('pages.releaseDetail.deploymentBlockedTitle') });
        await refresh({ silent: true });
      }
      return;
    }

    if (action === 'outcome-release') {
      try {
        const updated = await openFormModal({
          title: t('pages.releaseDetail.outcomeModalTitle', { reference: current.reference }),
          formName: 'release_outcome',
          size: 'modal-xl',
          values: {
            outcome: 'deployed',
            verificationResult: 'verified',
            outcomeNotes: '',
            rollbackReason: '',
            incidentIds: Array.isArray(current.incidentIds) ? [...current.incidentIds] : [],
          },
          submitLabel: t('pages.releaseDetail.recordOutcome'),
          busyLabel: t('pages.releaseDetail.outcomeBusy'),
          onSubmit: async (values) => dataSource.recordReleaseOutcome(current.id, values),
        });
        if (updated) {
          renderRelease(updated);
          toast(t('pages.releaseDetail.outcomeRecordedToast', { reference: updated.reference, outcome: releaseOutcomeLabel(updated.outcome) }), { type: 'success', title: t('pages.releaseDetail.outcomeRecordedTitle') });
        }
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.outcomeFailedMessage'), { type: 'danger', title: t('pages.releaseDetail.outcomeFailedTitle') });
      }
      return;
    }

    if (action === 'cancel-release') {
      try {
        const updated = await openFormModal({
          title: t('pages.releaseDetail.cancelModalTitle', { reference: current.reference }),
          formName: 'release_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: renderAlert({ tone: "warning", icon: "bi-slash-circle", role: "alert", contentHtml: escapeHtml(t('pages.releaseDetail.cancelIntro', { name: current.name })) }),
          submitLabel: t('pages.releaseDetail.cancelReleaseSubmit'),
          busyLabel: t('pages.releaseDetail.cancelBusy'),
          onSubmit: async (values) => dataSource.cancelRelease(current.id, { reason: values.reason }),
        });
        if (updated) {
          renderRelease(updated);
          toast(t('pages.releaseDetail.cancelledToast', { reference: updated.reference }), { type: 'success', title: t('pages.releaseDetail.releaseCancelledTitle') });
        }
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.cancelFailedMessage'), { type: 'danger', title: t('pages.releaseDetail.cancellationFailedTitle') });
      }
      return;
    }

    if (action === 'release-create-pir') {
      try {
        const resolvedIncident = (current.incidents || []).find((incident) => ['resolved', 'closed'].includes(incident.status));
        const payload = {
          title: t('pages.releaseDetail.pirDraftTitle', { name: current.name }).slice(0, 160),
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
        toast(t('pages.releaseDetail.pirCreatedToast', { title: saved.title, reference: current.reference }), { type: 'success', title: t('pages.releaseDetail.pirCreatedTitle') });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.pirCreateFailed'), { type: 'danger', title: t('pages.releaseDetail.pirNotCreatedTitle') });
      }
      return;
    }

    if (action === 'release-create-action') {
      try {
        const today = new Date().toISOString().slice(0, 10);
        const saved = await openFormModal({
          title: t('pages.releaseDetail.actionModalTitle', { reference: current.reference }),
          formName: 'improvement_action',
          size: 'modal-lg',
          values: {
            title: t('pages.releaseDetail.actionDefaultTitle', { reference: current.reference }),
            description: t('pages.releaseDetail.actionDefaultDescription', { name: current.name }),
            sourceType: 'release_failure',
            sourceId: current.id,
            sourceLabel: `${current.reference}${current.name ? ' - ' + current.name : ''}`.slice(0, 160),
            priority: current.status === 'rolled_back' ? 'high' : 'medium',
            status: 'open',
            ownerId: current.ownerId || '',
            dueDate: today,
            benefit: '',
            progressNotes: '',
          },
          submitLabel: t('pages.releaseDetail.createActionSubmit'),
          busyLabel: t('pages.releaseDetail.createActionBusy'),
          onSubmit: async (values) => dataSource.createImprovementAction(values),
        });
        if (saved) {
          toast(t('pages.releaseDetail.actionCreatedToast', { title: saved.title, reference: current.reference }), { type: 'success', title: t('pages.releaseDetail.actionCreatedTitle') });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.releaseDetail.actionCreateFailed'), { type: 'danger', title: t('pages.releaseDetail.actionNotCreatedTitle') });
      }
    }
  });
}
