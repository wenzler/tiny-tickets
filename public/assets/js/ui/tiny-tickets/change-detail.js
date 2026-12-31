/**
 * Change detail page.
 *
 * Change roles get the full record: plans, approvals, collisions, audit
 * timeline and workflow actions (edit, submit, approve/reject, start, record
 * outcome, cancel). CI owners get a read-only basic view limited to their own
 * CIs and no plans/approvals/audit data.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { createDetailScreen } from '../../ui/detail-screen.js';
import { openFormModal } from '../../ui/modal.js';
import { toChangeView } from '../../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../../core/dom.js';
import { timelineHtml } from '../../ui/ticket-widgets.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { createAttachmentsPanel } from '../../ui/attachments.js';
import { appendWorkflowPanel } from '../../ui/workflow-panel.js';
import { contactButton } from '../../ui/contacts.js';
import { renderDecoration } from '../../ui/decoration.js';
import { infoRow, renderAlert, renderChip, renderCardHead } from '../../ui/components.js';
import { changeRiskBadge, changeStatusBadge, changeTypeBadge } from '../../ui/decorators/changes.js';
import { assetLifecycleBadge } from '../../ui/decorators/assets.js';
import { slaStateBadge } from '../../ui/decorators/sla.js';
import { metaLabel, metaIcon } from '../../ui/meta.js';
import { renderEmptyState } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';


function assetCardsHtml(vm, linkable) {
  const assets = Array.isArray(vm.assets) ? vm.assets : [];
  if (!assets.length) return renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.changeDetail.noCis')) });
  return `<div class="tt-list-tight">${assets.map((asset) => {
    const inner = `
      <span class="tt-asset-linked-icon"><i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')}" aria-hidden="true"></i></span>
      <span class="tt-asset-linked-main">
        <span class="tt-asset-linked-name d-block">${escapeHtml(asset.name)}</span>
        <span class="tt-cell-sub mt-1"><span class="tt-mono">${escapeHtml(asset.ciNumber)}</span> - ${escapeHtml(metaLabel('assetTypes', asset.type, asset.type))}</span>
        <span class="tt-asset-linked-meta">${renderDecoration(assetLifecycleBadge(asset))}</span>
      </span>
      ${linkable ? '<i class="bi bi-chevron-right text-body-secondary mt-2" aria-hidden="true"></i>' : ''}`;
    return linkable
      ? `<a class="tt-asset-linked" href="#/configuration?view=${encodeURIComponent(asset.id)}" title="${escapeHtml(t('pages.changeDetail.viewCi'))}">${inner}</a>`
      : `<div class="tt-asset-linked">${inner}</div>`;
  }).join('')}</div>`;
}

function collisionsHtml(vm) {
  if (vm.scope === 'full' && vm.isPast) {
    return renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.changeDetail.collisionChecksScope')) });
  }
  const collisions = Array.isArray(vm.collisions) ? vm.collisions : [];
  if (!collisions.length) {
    return renderAlert({ tone: "success", icon: "bi-shield-check", className: "mb-0", contentHtml: `<div><strong>${escapeHtml(t('pages.changeDetail.noCollisionsTitle'))}</strong> ${escapeHtml(t('pages.changeDetail.noCollisionsMessage'))}</div>` });
  }
  return `
    ${renderAlert({ tone: "danger", icon: "bi-exclamation-octagon-fill", role: "alert", className: "mb-3", contentHtml: `<div><strong>${escapeHtml(t(collisions.length === 1 ? 'pages.changeDetail.collisionDetectedOne' : 'pages.changeDetail.collisionDetectedMany', { count: collisions.length }))}</strong> ${escapeHtml(t('pages.changeDetail.collisionBlockedMessage'))}</div>` })}
    <div class="tt-list-tight">
      ${collisions.map((collision) => `
        <a class="tt-collision-item" href="#/changes/${encodeURIComponent(collision.changeId)}">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="tt-ticket-number">${escapeHtml(collision.reference)}</span>
            ${renderDecoration(changeStatusBadge(collision))}
          </div>
          <div class="fw-semibold small mt-1">${escapeHtml(collision.title)}</div>
          <div class="small text-body-secondary mt-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(collisionReasonLabel(collision.reason))}</div>
          <div class="small text-body-secondary mt-1"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${collision.sharedAssets.map((a) => escapeHtml(`${a.ciNumber} ${a.name}`)).join(', ')}</div>
        </a>`).join('')}
    </div>`;
}

function planCard(title, iconName, text) {
  return `
    <div class="col-lg-4">
      <div class="tt-rule-test-result h-100">
        <h3 class="h6 fw-bold mb-2"><i class="bi ${iconName} me-1 text-primary" aria-hidden="true"></i>${escapeHtml(title)}</h3>
        <div class="tt-prose tt-prose-sm">${escapeHtml(text || '-')}</div>
      </div>
    </div>`;
}

function changeSlaHtml(sla) {
  if (!sla) return '';
  const sourceLabels = {
    change_policy: 'pages.changeDetail.slaSourceChangePolicy',
    contract: 'pages.changeDetail.slaSourceContract',
    service_ci_matrix: 'pages.changeDetail.slaSourceServiceCiMatrix',
    priority_sla: 'pages.changeDetail.slaSourcePrioritySla',
  };
  const sourceLabel = sourceLabels[sla.policySource]
    ? t(sourceLabels[sla.policySource])
    : (sla.policySource || t('pages.changeDetail.slaSourceChangePolicy'));
  const due = String(sla.resolutionDueAt || '-').slice(0, 16).replace('T', ' ');
  const resumeSuffix = (entry) => (entry.resumedAt
    ? t('pages.changeDetail.pauseResumed', { resumedAt: String(entry.resumedAt).slice(0, 16).replace('T', ' ') })
    : ` ${t('pages.changeDetail.pauseOngoing')}`);
  return `
    <section class="tt-card mb-4" aria-labelledby="change-sla-title" data-change-sla>
      ${renderCardHead({ titleHtml: `<i class="bi bi-hourglass-split" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.slaTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.slaSubtitle', {
        source: sourceLabel,
        calendar: sla.calendarName || t('pages.changeDetail.slaCalendarFallback'),
        timezone: sla.calendarTimezone || 'UTC',
      })), actionsHtml: `${renderDecoration(slaStateBadge(sla.resolutionState, { icon: 'bi-stopwatch' }))}`, headingId: "change-sla-title" })}
      <div class="tt-card-body pt-1">
        <div class="d-flex flex-wrap gap-2 mb-2">
          ${badge(t('pages.changeDetail.slaTarget', { minutes: sla.resolutionTargetMinutes }), 'secondary', 'bi-clock')}
          ${sla.paused ? badge(t('pages.changeDetail.slaPaused', { minutes: Math.round((sla.pausedMs || 0) / 60000) }), 'warning', 'bi-pause-circle') : ''}
          ${sla.nearBreach ? badge(t('pages.changeDetail.slaNearBreach'), 'warning', 'bi-hourglass-split') : ''}
          ${sla.resolutionBreached ? badge(t('pages.changeDetail.slaBreached'), 'danger', 'bi-exclamation-octagon') : ''}
        </div>
        <div class="small text-body-secondary">${escapeHtml(t('pages.changeDetail.slaDue', { due }))}${sla.resolvedAt ? ` - ${escapeHtml(t('pages.changeDetail.slaOutcomeRecorded', { at: String(sla.resolvedAt).slice(0, 16).replace('T', ' ') }))}` : ''}</div>
        ${Array.isArray(sla.pauseHistory) && sla.pauseHistory.length ? `<div class="small text-body-secondary mt-1"><strong>${escapeHtml(t('pages.changeDetail.pauseHistoryLabel'))}</strong> ${sla.pauseHistory.map((entry) => escapeHtml(t('pages.changeDetail.pauseEntry', {
          status: String(entry.status || '').replace(/_/g, ' '),
          pausedAt: String(entry.pausedAt || '').slice(0, 16).replace('T', ' '),
          resume: resumeSuffix(entry),
        }))).join(' - ')}</div>` : ''}
      </div>
    </section>`;
}

function fullDetailHtml(vm) {
  const currentUserId = store.state.user.id;
  const isOwn = vm.createdById === currentUserId;
  const canViewAssets = hasCapability('app:tiny_tickets:assets.view');

  let statusAlert = '';
  if (vm.status === 'draft') {
    statusAlert = renderAlert({ tone: "info", icon: "bi-pencil-square", contentHtml: `<div><strong>${escapeHtml(t('pages.changeDetail.draftTitle'))}</strong> ${escapeHtml(t('pages.changeDetail.draftMessage'))}${vm.hasFreezeConflict ? ' ' + escapeHtml(t('pages.changeDetail.draftFreezeWarning')) : ''}</div>` });
  } else if (vm.status === 'submitted') {
    statusAlert = `<div class="alert ${vm.hasCollisions ? 'alert-danger' : 'alert-warning'} small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-hourglass-split mt-1" aria-hidden="true"></i>
      <div><strong>${escapeHtml(t('pages.changeDetail.submittedTitle'))}</strong>${isOwn ? ' ' + escapeHtml(t('pages.changeDetail.submittedOwn')) : ''}${vm.hasCollisions ? ' ' + escapeHtml(t('pages.changeDetail.submittedCollision')) : ''}${vm.hasFreezeConflict ? ' ' + escapeHtml(t('pages.changeDetail.submittedFreeze')) : ''}</div>
    </div>`;
  } else if (vm.status === 'approved') {
    statusAlert = `<div class="alert ${vm.hasCollisions ? 'alert-danger' : 'alert-success'} small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-check-circle mt-1" aria-hidden="true"></i>
      <div><strong>${escapeHtml(vm.decidedByName ? t('pages.changeDetail.approvedBy', { name: vm.decidedByName }) : t('pages.changeDetail.approvedTitle'))}</strong> ${escapeHtml(t('pages.changeDetail.approvedMessage'))}${vm.hasCollisions ? ' ' + escapeHtml(t('pages.changeDetail.approvedCollision')) : ''}${vm.hasFreezeConflict ? ' ' + escapeHtml(t('pages.changeDetail.approvedFreeze')) : ''}</div>
    </div>`;
  } else if (vm.status === 'rejected') {
    statusAlert = renderAlert({ tone: "danger", icon: "bi-x-circle", role: "alert", contentHtml: `<div><strong>${escapeHtml(vm.decidedByName ? t('pages.changeDetail.rejectedBy', { name: vm.decidedByName }) : t('pages.changeDetail.rejectedTitle'))}</strong> ${escapeHtml(vm.decisionNote || t('pages.changeDetail.rejectedNoReason'))}<div class="mt-1">${escapeHtml(t('pages.changeDetail.rejectedEditHint'))}</div></div>` });
  } else if (vm.status === 'in_progress') {
    statusAlert = renderAlert({ tone: "warning", icon: "bi-lightning-charge-fill", contentHtml: `<div><strong>${escapeHtml(t('pages.changeDetail.inProgressTitle'))}</strong>${vm.startedByName ? ' ' + escapeHtml(t('pages.changeDetail.inProgressStartedBy', { name: vm.startedByName, time: vm.startedLabel })) : ''}. ${escapeHtml(t('pages.changeDetail.inProgressMessage'))}</div>` });
  } else if (vm.status === 'completed') {
    statusAlert = renderAlert({ tone: "success", icon: "bi-check2-all", contentHtml: `<div><strong>${escapeHtml(t('events.change_completed'))}</strong> ${escapeHtml(t('pages.changeDetail.timeSuffix', { time: vm.actualEndLabel }))}${vm.implementationNotes ? ' ' + escapeHtml(vm.implementationNotes) : ''}</div>` });
  } else if (vm.status === 'failed') {
    statusAlert = renderAlert({ tone: "danger", icon: "bi-exclamation-octagon-fill", role: "alert", contentHtml: `<div><strong>${escapeHtml(t('pages.changeDetail.failedTitle'))}</strong> ${escapeHtml(t('pages.changeDetail.timeSuffix', { time: vm.actualEndLabel }))}${vm.implementationNotes ? ' ' + escapeHtml(vm.implementationNotes) : ''}</div>` });
  } else if (vm.status === 'cancelled') {
    statusAlert = renderAlert({ tone: "secondary", icon: "bi-slash-circle", contentHtml: `<div><strong>${escapeHtml(t('domain.change.status.cancelled'))}</strong>${vm.cancelledByName ? ' ' + escapeHtml(t('pages.changeDetail.cancelledBySuffix', { name: vm.cancelledByName })) : ''} ${escapeHtml(vm.cancelledLabel)}. ${escapeHtml(vm.cancelReason || '')}</div>` });
  }

  const byActor = (actorHtml) => t('pages.changeDetail.byActor', { actor: actorHtml });
  const approvalRows = [
    vm.templateName ? infoRow(t('pages.changeDetail.rowTemplate'), `${escapeHtml(vm.templateName)} ${renderChip({ contentHtml: `v${escapeHtml(String(vm.templateVersion || 1))}` })}${vm.preApproved ? ' ' + badge(t('pages.changeDetail.preApprovedStandardChange'), 'success', 'bi-shield-check') : ''}`) : '',
    infoRow(t('pages.changeDetail.rowCreated'), `${escapeHtml(vm.createdLabel)}${vm.createdByName ? ' ' + byActor(contactButton(vm.createdById, vm.createdByName)) : ''}`),
    vm.submittedAt ? infoRow(t('domain.change.status.submitted'), `${escapeHtml(vm.submittedLabel)}${vm.submittedByName ? ' ' + byActor(contactButton(vm.submittedById, vm.submittedByName)) : ''}`) : '',
    vm.decidedAt ? infoRow(vm.status === 'rejected' ? t('domain.change.status.rejected') : t('domain.change.status.approved'), `${escapeHtml(vm.decidedLabel)}${vm.decidedByName ? ' ' + byActor(contactButton(vm.decidedById, vm.decidedByName)) : ''}${vm.selfApproved ? ' ' + badge(t('pages.changeDetail.selfApproved'), 'warning', 'bi-person-check') : ''}`) : '',
    vm.decidedAt && vm.decisionNote ? infoRow(vm.status === 'rejected' ? t('pages.changeDetail.rowRejectionReason') : t('pages.changeDetail.rowApprovalNote'), escapeHtml(vm.decisionNote)) : '',
    vm.startedAt ? infoRow(t('events.change_started'), `${escapeHtml(vm.startedLabel)}${vm.startedByName ? ' ' + byActor(contactButton(vm.startedById, vm.startedByName)) : ''}`) : '',
    vm.actualEndAt ? infoRow(vm.status === 'failed' ? t('domain.change.status.failed') : t('domain.change.status.completed'), escapeHtml(vm.actualEndLabel)) : '',
    vm.cancelledAt ? infoRow(t('domain.change.status.cancelled'), `${escapeHtml(vm.cancelledLabel)}${vm.cancelledByName ? ' ' + byActor(contactButton(vm.cancelledById, vm.cancelledByName)) : ''}`) : '',
  ].filter(Boolean).join('');

  return `
    <div class="tt-breadcrumb"><a href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.changes'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="change-summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(changeStatusBadge(vm))}
              ${renderDecoration(changeTypeBadge(vm))}
              ${renderDecoration(changeRiskBadge(vm))}
              ${badge(t('pages.changeDetail.impactBadge', { impact: metaLabel('changeImpacts', vm.impact, vm.impact, { short: true }) }), 'secondary', 'bi-speedometer2')}
              ${badge(metaLabel('changeCategories', vm.category, vm.category), 'secondary', 'bi-tags')}
              ${vm.hasCollisions ? badge(t(vm.collisionCount === 1 ? 'pages.changes.collisionOne' : 'pages.changes.collisionMany', { count: vm.collisionCount }), 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.hasFreezeConflict ? badge(t(vm.freezeCount === 1 ? 'pages.changes.freezeConflictOne' : 'pages.changes.freezeConflictMany', { count: vm.freezeCount }), 'danger', 'bi-snow') : ''}
              ${vm.templateName ? badge(t('pages.changeDetail.templateBadge', { name: vm.templateName, version: vm.templateVersion || 1 }), 'info', 'bi-file-earmark-text') : ''}
              ${vm.preApproved ? badge(t('pages.changeDetail.preApprovedStandard'), 'success', 'bi-shield-check') : ''}
            </div>
            <div class="tt-detail-meta mb-3">
              <span><span class="tt-mono">${escapeHtml(vm.reference)}</span></span>
              <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
            </div>
            <h2 class="tt-card-title mb-2" id="change-summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.whatIsChanging'))}</h2>
            <div class="tt-prose mb-3">${escapeHtml(vm.description || '')}</div>
            <h3 class="h6 fw-bold mb-2"><i class="bi bi-question-circle me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.reasonForChange'))}</h3>
            <div class="tt-prose">${escapeHtml(vm.reason || '')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-plans-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-list-check" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.plansTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.plansSubtitle')), headingId: "change-plans-title" })}
          <div class="tt-card-body pt-1">
            <div class="row g-3">
              ${planCard(t('pages.changeDetail.implementationPlan'), 'bi-tools', vm.implementationPlan)}
              ${planCard(t('pages.changeDetail.rollbackPlan'), 'bi-arrow-counterclockwise', vm.rollbackPlan)}
              ${planCard(t('pages.changeDetail.testPlan'), 'bi-clipboard-check', vm.testPlan)}
            </div>
          </div>
        </section>

        ${changeSlaHtml(vm.sla)}

        <section class="tt-card mb-4" aria-labelledby="change-approval-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-patch-check" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.approvalTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.approvalSubtitle')), headingId: "change-approval-title" })}
          <div class="tt-card-body pt-1">
            ${statusAlert}
            <dl class="tt-info-list mb-0">${approvalRows}</dl>
          </div>
        </section>

        <section class="tt-card" aria-labelledby="change-timeline-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.timelineTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.timelineSubtitle')), headingId: "change-timeline-title" })}
          <div class="tt-card-body pt-2">
            ${timelineHtml(vm.timeline)}
          </div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="change-schedule-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.scheduleTitle'))}`, headingId: "change-schedule-title" })}
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-3">
              ${infoRow(t('pages.changeDetail.plannedStart'), escapeHtml(vm.plannedStartLabel))}
              ${infoRow(t('pages.changeDetail.plannedEnd'), escapeHtml(vm.plannedEndLabel))}
              ${infoRow(t('pages.changeDetail.rowCreated'), escapeHtml(vm.createdLabel))}
              ${infoRow(t('pages.changeDetail.rowLastUpdated'), `<span title="${escapeHtml(vm.updatedFull)}">${escapeHtml(vm.updatedLabel)}</span>`)}
            </dl>
            <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.changeDetail.affectedCisCount', { count: vm.assetCount }))}</div>
            ${assetCardsHtml(vm, canViewAssets)}
            <div class="tt-sla-note mt-3"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.ciInfoNote'))}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-collisions-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.changes.statCollisions'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.collisionsSubtitle')), headingId: "change-collisions-title" })}
          <div class="tt-card-body pt-1">
            ${collisionsHtml(vm)}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-freezes-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-snow" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.freezesTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeDetail.freezesSubtitle')), headingId: "change-freezes-title" })}
          <div class="tt-card-body pt-1">
            ${Array.isArray(vm.freezeConflicts) && vm.freezeConflicts.length ? vm.freezeConflicts.map((f) => `${renderAlert({ tone: "danger", icon: "bi-snow", role: "alert", className: "mb-2", contentHtml: `<strong>${escapeHtml(f.name)}</strong><div>${escapeHtml(f.start)} -> ${escapeHtml(f.end)} UTC</div><div>${f.appliesToAll ? escapeHtml(t('pages.changeCalendar.appliesEveryCi')) : escapeHtml(t('pages.changeCalendar.appliesTo', { assets: (f.assets || []).map((a) => `${a.ciNumber} ${a.name}`).join(', ') }))}</div>${f.description ? `<div class="mt-1">${escapeHtml(f.description)}</div>` : ''}` })}`).join('') : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.changeDetail.noFreezeOverlap')) })}
            <a class="small" href="#/change-calendar">${escapeHtml(t('pages.changeDetail.openCalendar'))}</a>
          </div>
        </section>
      </div>
    </div>`;
}

function basicDetailHtml(vm) {
  return `
    <div class="tt-breadcrumb"><a href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.titleMine'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(changeStatusBadge(vm))}
              ${renderDecoration(changeTypeBadge(vm))}
              ${renderDecoration(changeRiskBadge(vm))}
              ${badge(t('pages.changeDetail.impactBadge', { impact: metaLabel('changeImpacts', vm.impact, vm.impact, { short: true }) }), 'secondary', 'bi-speedometer2')}
            </div>
            <p class="tt-prose mb-3">${escapeHtml(vm.description || '')}</p>
            <h2 class="h6 fw-bold mb-2"><i class="bi bi-question-circle me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.reasonForChange'))}</h2>
            <p class="tt-prose mb-0">${escapeHtml(vm.reason || '')}</p>
          </div>
        </section>
        ${renderAlert({ tone: "info", icon: "bi-shield-lock", contentHtml: `<div>${t('pages.changeDetail.basicInfoAlert', {
          coordinatorRole: `<strong>${escapeHtml('app:tiny_tickets:change_coordinator')}</strong>`,
          managerRole: `<strong>${escapeHtml('app:tiny_tickets:change_manager')}</strong>`,
        })}</div>` })}
      </div>
      <div class="col-xl-4">
        <section class="tt-card">
          ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.scheduleYourCisTitle'))}` })}
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-3">
              ${infoRow(t('pages.changeDetail.plannedStart'), escapeHtml(vm.plannedStartLabel))}
              ${infoRow(t('pages.changeDetail.plannedEnd'), escapeHtml(vm.plannedEndLabel))}
              ${infoRow(t('pages.changeDetail.rowReference'), `<span class="tt-mono">${escapeHtml(vm.reference)}</span>`)}
            </dl>
            <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.changeDetail.yourAffectedCis'))}</div>
            ${assetCardsHtml(vm, false)}
          </div>
        </section>
      </div>
    </div>`;
}

function headerActions(vm) {
  if (vm.scope === 'basic') {
    return `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.titleMine'))}</a>`;
  }
  const parts = [];
  if (canOperation('change', 'update', vm)) {
    parts.push(`<button type="button" class="btn btn-outline-secondary" data-action="edit-change"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionEdit'))}</button>`);
  }
  if (canOperation('change', 'submit', vm)) {
    parts.push(`<button type="button" class="btn btn-primary" data-action="submit-change"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.actionSubmitForApproval'))}</button>`);
  }
  if (canOperation('change', 'approve', vm)) {
    parts.push(`<button type="button" class="btn btn-success" data-action="approve-change"${vm.hasCollisions || vm.hasFreezeConflict ? ` disabled title="${escapeHtml(t('pages.changeDetail.approveDisabledTitle'))}"` : ''}><i class="bi bi-check-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.actionApprove'))}</button>`);
  }
  if (canOperation('change', 'reject', vm)) {
    parts.push(`<button type="button" class="btn btn-outline-danger" data-action="reject-change"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.actionReject'))}</button>`);
  }
  if (canOperation('change', 'start', vm)) {
    parts.push(`<button type="button" class="btn btn-primary" data-action="start-change"${vm.hasCollisions || vm.hasFreezeConflict ? ` disabled title="${escapeHtml(t('pages.changeDetail.startDisabledTitle'))}"` : ''}><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.actionStartImplementation'))}</button>`);
  }
  if (canOperation('change', 'complete', vm)) {
    parts.push(`<button type="button" class="btn btn-primary" data-action="complete-change"><i class="bi bi-flag me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.actionRecordOutcome'))}</button>`);
  }
  if (canOperation('change', 'cancel', vm)) {
    parts.push(`<button type="button" class="btn btn-outline-danger" data-action="cancel-change"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionCancel'))}</button>`);
  }
  parts.push(`<a class="btn btn-outline-secondary" href="#/changes" aria-label="${escapeHtml(t('pages.changeDetail.backToChanges'))}"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>`);
  return parts.join('');
}

function editValues(change) {
  return {
    title: change.title,
    type: change.type,
    risk: change.risk,
    impact: change.impact,
    category: change.category,
    description: change.description,
    reason: change.reason,
    plannedStart: change.plannedStart,
    plannedEnd: change.plannedEnd,
    assetIds: Array.isArray(change.assetIds) ? [...change.assetIds] : [],
    implementationPlan: change.implementationPlan || '',
    rollbackPlan: change.rollbackPlan || '',
    testPlan: change.testPlan || '',
    customerOrganisationId: change.customerOrganisationId || '',
    contractId: change.contractId || '',
  };
}

function collisionReasonLabel(reason) {
  if (reason === 'in_progress') return t('pages.changeDetail.reasonInProgress');
  if (reason === 'overlap') return t('pages.changeDetail.reasonOverlap');
  return String(reason || '');
}

export async function renderChangeDetailPage(navCtx) {
  const id = navCtx.params.id;
  const screen = createDetailScreen({
    path: '/changes',
    title: t('pages.changes.colChange'),
    subtitle: t('pages.changeDetail.loading'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.changes'))}</a>`,
  });
  const shell = screen.shell;

  let current = null;

  function renderChange(data) {
    current = data;
    const vm = toChangeView(data);
    shell.setHeader({
      title: vm.title,
      subtitle: vm.scope === 'basic'
        ? t('pages.changeDetail.basicSubtitle', { reference: vm.reference })
        : `${vm.reference} - ${vm.windowLabel} (UTC)`,
      actionsHtml: headerActions(vm),
    });
    screen.setContent(vm.scope === 'basic' ? basicDetailHtml(vm) : fullDetailHtml(vm));
    shell.contentEl.appendChild(createAttachmentsPanel({
      entityType: 'change',
      entityId: data.id,
      canUpload: hasCapability('app:tiny_tickets:changes.manage'),
    }));
    if (vm.scope !== 'basic') appendWorkflowPanel(shell, { parentType: 'change', parentId: data.id });
  }

  async function refresh({ silent = false } = {}) {
    try {
      const data = await dataSource.getChange(id);
      if (navCtx.isCurrent()) renderChange(data);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) {
        toast(error.message || t('pages.changeDetail.refreshFailed'), { type: 'danger' });
      } else {
        shell.setHeader({
          title: t('pages.changeDetail.notAvailableTitle'),
          subtitle: t('pages.changeDetail.notAvailableSubtitle'),
          actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeDetail.backToChanges'))}</a>`,
        });
        screen.showError(error, t('pages.changeDetail.unableOpen'));
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  const onMutationError = async (error, title) => {
    toast(error && error.message ? error.message : t('pages.changeDetail.actionFailedMessage'), { type: 'danger', title });
    if (error && (error.code === 'change_collision' || error.status === 409 || error.status === 403)) {
      await refresh({ silent: true });
    }
  };

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !current) return;
    if (!shell.actionsEl.contains(button) && !shell.contentEl.contains(button)) return;
    const action = button.dataset.action;
    if (!['edit-change', 'submit-change', 'approve-change', 'reject-change', 'start-change', 'complete-change', 'cancel-change'].includes(action)) return;
    event.preventDefault();
    if (button.disabled) return;

    if (action === 'edit-change') {
      const change = current;
      const rejected = change.status === 'rejected';
      try {
        const updated = await openFormModal({
          title: t('pages.routing.editAria', { name: change.reference }),
          formName: 'change',
          size: 'modal-xl',
          values: editValues(change),
          intro: rejected
            ? renderAlert({ tone: "info", icon: null, contentHtml: t('pages.changeDetail.editRejectedIntro', { state: `<strong>${escapeHtml(t('pages.changeDetail.draftWord'))}</strong>` }) })
            : null,
          submitLabel: t('pages.changeDetail.saveChangeSubmit'),
          busyLabel: t('pages.changeDetail.saveChangeBusy'),
          onSubmit: async (values) => dataSource.updateChange(change.id, values),
        });
        if (updated) {
          renderChange(updated);
          toast(updated.status === 'draft' && rejected
            ? t('pages.changeDetail.updatedReturnedToDraftToast', { reference: updated.reference })
            : t('pages.changeDetail.updatedToast', { reference: updated.reference }), { type: 'success', title: t('pages.changeDetail.savedTitle') });
        }
      } catch (error) {
        toast(error.message || t('pages.changeDetail.saveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
      }
      return;
    }

    if (action === 'submit-change') {
      const change = current;
      const confirmed = await confirmDialog({
        title: t('pages.changeDetail.submitConfirmTitle', { reference: change.reference }),
        message: t('pages.changeDetail.submitConfirmMessage'),
        confirmLabel: t('pages.changeDetail.actionSubmitForApproval'),
        variant: 'primary',
        iconName: 'bi-send',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.submitChange(change.id);
        renderChange(updated);
        toast(t('pages.changeDetail.submittedToast', { reference: updated.reference }), { type: 'success', title: t('domain.change.status.submitted') });
      } catch (error) {
        await onMutationError(error, t('pages.changeDetail.submitFailedTitle'));
      }
      return;
    }

    if (action === 'approve-change') {
      const change = current;
      const view = toChangeView(change);
      const confirmed = await confirmDialog({
        title: t('pages.changeDetail.approveConfirmTitle', { reference: view.reference }),
        message: t('pages.changeDetail.approveConfirmMessage', { title: view.title, window: view.windowLabel }),
        confirmLabel: t('pages.changeDetail.approveConfirmLabel'),
        variant: 'success',
        iconName: 'bi-check-circle',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.approveChange(change.id, {});
        renderChange(updated);
        toast(t('pages.changeDetail.approvedToast', { reference: updated.reference }), { type: 'success', title: t('events.change_approved') });
      } catch (error) {
        await onMutationError(error, t('pages.changeDetail.approvalFailedTitle'));
      }
      return;
    }

    if (action === 'reject-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: t('pages.changeDetail.rejectModalTitle', { reference: change.reference }),
          formName: 'change_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: renderAlert({ tone: "warning", icon: "bi-x-circle", role: "alert", contentHtml: escapeHtml(t('pages.changeDetail.rejectIntro', { title: change.title })) }),
          submitLabel: t('pages.changeDetail.rejectSubmit'),
          busyLabel: t('pages.changeDetail.rejectingBusy'),
          onSubmit: async (values) => dataSource.rejectChange(change.id, { reason: values.reason }),
        });
        if (updated) {
          renderChange(updated);
          toast(t('pages.changeDetail.rejectedToast', { reference: updated.reference }), { type: 'success', title: t('events.change_rejected') });
        }
      } catch (error) {
        toast(error.message || t('pages.changeDetail.rejectFailedMessage'), { type: 'danger', title: t('pages.changeDetail.rejectionFailedTitle') });
      }
      return;
    }

    if (action === 'start-change') {
      const change = current;
      const confirmed = await confirmDialog({
        title: t('pages.changeDetail.startConfirmTitle', { reference: change.reference }),
        message: t('pages.changeDetail.startConfirmMessage'),
        confirmLabel: t('pages.changeDetail.actionStartImplementation'),
        variant: 'primary',
        iconName: 'bi-lightning-charge',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.startChange(change.id);
        renderChange(updated);
        toast(t('pages.changeDetail.startedToast', { reference: updated.reference }), { type: 'success', title: t('events.change_started') });
      } catch (error) {
        await onMutationError(error, t('pages.changeDetail.startFailedTitle'));
      }
      return;
    }

    if (action === 'complete-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: t('pages.changeDetail.completeModalTitle', { reference: change.reference }),
          formName: 'change_complete',
          size: 'modal-lg',
          values: { outcome: 'completed', implementationNotes: '' },
          submitLabel: t('pages.changeDetail.actionRecordOutcome'),
          busyLabel: t('pages.changeDetail.recordingOutcomeBusy'),
          onSubmit: async (values) => dataSource.completeChange(change.id, values),
        });
        if (updated) {
          renderChange(updated);
          toast(updated.status === 'failed'
            ? t('pages.changeDetail.outcomeFailedToast', { reference: updated.reference })
            : t('pages.changeDetail.outcomeCompletedToast', { reference: updated.reference }), { type: 'success', title: t('pages.changeDetail.outcomeRecordedTitle') });
        }
      } catch (error) {
        toast(error.message || t('pages.changeDetail.outcomeFailedMessage'), { type: 'danger', title: t('pages.changeDetail.outcomeFailedTitle') });
      }
      return;
    }

    if (action === 'cancel-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: t('pages.changeDetail.cancelModalTitle', { reference: change.reference }),
          formName: 'change_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: renderAlert({ tone: "warning", icon: "bi-slash-circle", role: "alert", contentHtml: escapeHtml(t('pages.changeDetail.cancelIntro', { title: change.title })) }),
          submitLabel: t('pages.changeDetail.cancelSubmit'),
          busyLabel: t('pages.changeDetail.cancellingBusy'),
          onSubmit: async (values) => dataSource.cancelChange(change.id, { reason: values.reason }),
        });
        if (updated) {
          renderChange(updated);
          toast(t('pages.changeDetail.cancelledToast', { reference: updated.reference }), { type: 'success', title: t('events.change_cancelled') });
        }
      } catch (error) {
        toast(error.message || t('pages.changeDetail.cancelFailedMessage'), { type: 'danger', title: t('pages.changeDetail.cancellationFailedTitle') });
      }
    }
  });
}
