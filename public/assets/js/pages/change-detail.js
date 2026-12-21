/**
 * Change detail page.
 *
 * Change roles get the full record: plans, approvals, collisions, audit
 * timeline and workflow actions (edit, submit, approve/reject, start, record
 * outcome, cancel). CI owners get a read-only basic view limited to their own
 * CIs and no plans/approvals/audit data.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { toChangeView } from '../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../core/dom.js';
import { timelineHtml } from '../ui/ticket-widgets.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { contactButton } from '../ui/contacts.js';
import { renderDecoration } from '../ui/decoration.js';
import { infoRow } from '../ui/components.js';
import { changeRiskBadge, changeStatusBadge, changeTypeBadge } from '../ui/decorators/changes.js';
import { assetLifecycleBadge } from '../ui/decorators/assets.js';
import { slaStateBadge } from '../ui/decorators/sla.js';
import { metaLabel, metaIcon } from '../ui/meta.js';


function assetCardsHtml(vm, linkable) {
  const assets = Array.isArray(vm.assets) ? vm.assets : [];
  if (!assets.length) return '<div class="tt-empty small">No configuration items listed.</div>';
  return `<div class="tt-list-tight">${assets.map((asset) => {
    const inner = `
      <span class="tt-asset-linked-icon"><i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')}" aria-hidden="true"></i></span>
      <span class="tt-asset-linked-main">
        <span class="tt-asset-linked-name d-block">${escapeHtml(asset.name)}</span>
        <span class="tt-cell-sub mt-1"><span class="tt-mono">${escapeHtml(asset.ciNumber)}</span> · ${escapeHtml(metaLabel('assetTypes', asset.type, asset.type))}</span>
        <span class="tt-asset-linked-meta">${renderDecoration(assetLifecycleBadge(asset))}</span>
      </span>
      ${linkable ? '<i class="bi bi-chevron-right text-body-secondary mt-2" aria-hidden="true"></i>' : ''}`;
    return linkable
      ? `<a class="tt-asset-linked" href="#/configuration?view=${encodeURIComponent(asset.id)}" title="View configuration item">${inner}</a>`
      : `<div class="tt-asset-linked">${inner}</div>`;
  }).join('')}</div>`;
}

function collisionsHtml(vm) {
  if (vm.scope === 'full' && vm.isPast) {
    return '<div class="tt-empty small py-3">Collision checks apply to draft, submitted, approved and in-progress changes.</div>';
  }
  const collisions = Array.isArray(vm.collisions) ? vm.collisions : [];
  if (!collisions.length) {
    return `<div class="alert alert-success small d-flex gap-2 align-items-start mb-0" role="note">
      <i class="bi bi-shield-check mt-1" aria-hidden="true"></i>
      <div><strong>No collisions.</strong> No other approved or in-progress change overlaps on the affected CIs.</div>
    </div>`;
  }
  return `
    <div class="alert alert-danger small d-flex gap-2 align-items-start mb-3" role="alert">
      <i class="bi bi-exclamation-octagon-fill mt-1" aria-hidden="true"></i>
      <div><strong>${escapeHtml(String(collisions.length))} collision${collisions.length === 1 ? '' : 's'} detected.</strong> Approval and start are blocked until the schedule or affected CIs no longer conflict with the changes below.</div>
    </div>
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
        <div class="tt-prose tt-prose-sm">${escapeHtml(text || '—')}</div>
      </div>
    </div>`;
}

function changeSlaHtml(sla) {
  if (!sla) return '';
  const sourceLabels = { change_policy: 'Change policy', contract: 'Contract entitlement', service_ci_matrix: 'Service / CI SLA matrix', priority_sla: 'Priority SLA' };
  return `
    <section class="tt-card mb-4" aria-labelledby="change-sla-title" data-change-sla>
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title" id="change-sla-title"><i class="bi bi-hourglass-split" aria-hidden="true"></i>Implementation SLA clock</h2>
          <p class="tt-card-subtitle">${escapeHtml(sourceLabels[sla.policySource] || sla.policySource || 'Change policy')} · Calendar: ${escapeHtml(sla.calendarName || '24/7 fallback')} (${escapeHtml(sla.calendarTimezone || 'UTC')})</p>
        </div>
        ${renderDecoration(slaStateBadge(sla.resolutionState, { icon: 'bi-stopwatch' }))}
      </div>
      <div class="tt-card-body pt-1">
        <div class="d-flex flex-wrap gap-2 mb-2">
          ${badge(`Implementation target ${sla.resolutionTargetMinutes} min`, 'secondary', 'bi-clock')}
          ${sla.paused ? badge(`Paused ${Math.round((sla.pausedMs || 0) / 60000)} min`, 'warning', 'bi-pause-circle') : ''}
          ${sla.nearBreach ? badge('Near breach', 'warning', 'bi-hourglass-split') : ''}
          ${sla.resolutionBreached ? badge('Breached', 'danger', 'bi-exclamation-octagon') : ''}
        </div>
        <div class="small text-body-secondary">Implementation due ${escapeHtml(String(sla.resolutionDueAt || '—').slice(0, 16).replace('T', ' '))} UTC${sla.resolvedAt ? ` · outcome recorded ${escapeHtml(String(sla.resolvedAt).slice(0, 16).replace('T', ' '))} UTC` : ''}</div>
        ${Array.isArray(sla.pauseHistory) && sla.pauseHistory.length ? `<div class="small text-body-secondary mt-1"><strong>Pause history:</strong> ${sla.pauseHistory.map((entry) => `${escapeHtml(String(entry.status || '').replace(/_/g, ' '))} at ${escapeHtml(String(entry.pausedAt || '').slice(0, 16).replace('T', ' '))}${entry.resumedAt ? ' → ' + escapeHtml(String(entry.resumedAt).slice(0, 16).replace('T', ' ')) : ' (ongoing)'}`).join(' · ')}</div>` : ''}
      </div>
    </section>`;
}

function fullDetailHtml(vm) {
  const currentUserId = store.state.user.id;
  const isOwn = vm.createdById === currentUserId;
  const permissions = vm.permissions || {};
  const canViewAssets = store.can('app:tiny_tickets:assets.view');

  let statusAlert = '';
  if (vm.status === 'draft') {
    statusAlert = `<div class="alert alert-info small d-flex gap-2 align-items-start" role="note"><i class="bi bi-pencil-square mt-1" aria-hidden="true"></i><div><strong>Draft.</strong> Review the plan, then submit the change for approval by a change manager.${vm.hasFreezeConflict ? ' The planned window currently overlaps a change freeze and cannot be submitted until moved.' : ''}</div></div>`;
  } else if (vm.status === 'submitted') {
    statusAlert = `<div class="alert ${vm.hasCollisions ? 'alert-danger' : 'alert-warning'} small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-hourglass-split mt-1" aria-hidden="true"></i>
      <div><strong>Awaiting change manager approval.</strong>${isOwn ? ' You created this change, so another change manager must approve or reject it.' : ''}${vm.hasCollisions ? ' Approval is currently blocked by the collision(s) below.' : ''}${vm.hasFreezeConflict ? ' Approval is currently blocked by a change freeze.' : ''}</div>
    </div>`;
  } else if (vm.status === 'approved') {
    statusAlert = `<div class="alert ${vm.hasCollisions ? 'alert-danger' : 'alert-success'} small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-check-circle mt-1" aria-hidden="true"></i>
      <div><strong>Approved${vm.decidedByName ? ' by ' + escapeHtml(vm.decidedByName) : ''}.</strong> Implementation can start when ready.${vm.hasCollisions ? ' Starting is currently blocked by the collision(s) below.' : ''}${vm.hasFreezeConflict ? ' Starting is currently blocked by a change freeze.' : ''}</div>
    </div>`;
  } else if (vm.status === 'rejected') {
    statusAlert = `<div class="alert alert-danger small d-flex gap-2 align-items-start" role="alert"><i class="bi bi-x-circle mt-1" aria-hidden="true"></i><div><strong>Rejected${vm.decidedByName ? ' by ' + escapeHtml(vm.decidedByName) : ''}.</strong> ${escapeHtml(vm.decisionNote || 'No reason was recorded.')}<div class="mt-1">Edit the change to return it to draft, then resubmit it for approval.</div></div></div>`;
  } else if (vm.status === 'in_progress') {
    statusAlert = `<div class="alert alert-warning small d-flex gap-2 align-items-start" role="note"><i class="bi bi-lightning-charge-fill mt-1" aria-hidden="true"></i><div><strong>Implementation in progress</strong>${vm.startedByName ? ' — started by ' + escapeHtml(vm.startedByName) + ' ' + escapeHtml(vm.startedLabel) : ''}. Record the outcome when finished.</div></div>`;
  } else if (vm.status === 'completed') {
    statusAlert = `<div class="alert alert-success small d-flex gap-2 align-items-start" role="note"><i class="bi bi-check2-all mt-1" aria-hidden="true"></i><div><strong>Implementation completed</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.implementationNotes ? ' ' + escapeHtml(vm.implementationNotes) : ''}</div></div>`;
  } else if (vm.status === 'failed') {
    statusAlert = `<div class="alert alert-danger small d-flex gap-2 align-items-start" role="alert"><i class="bi bi-exclamation-octagon-fill mt-1" aria-hidden="true"></i><div><strong>Implementation failed or was rolled back</strong> ${escapeHtml(vm.actualEndLabel)}.${vm.implementationNotes ? ' ' + escapeHtml(vm.implementationNotes) : ''}</div></div>`;
  } else if (vm.status === 'cancelled') {
    statusAlert = `<div class="alert alert-secondary small d-flex gap-2 align-items-start" role="note"><i class="bi bi-slash-circle mt-1" aria-hidden="true"></i><div><strong>Cancelled</strong>${vm.cancelledByName ? ' by ' + escapeHtml(vm.cancelledByName) : ''} ${escapeHtml(vm.cancelledLabel)}. ${escapeHtml(vm.cancelReason || '')}</div></div>`;
  }

  const approvalRows = [
    vm.templateName ? infoRow('Template', `${escapeHtml(vm.templateName)} <span class="tt-chip">v${escapeHtml(String(vm.templateVersion || 1))}</span>${vm.preApproved ? ' ' + badge('Pre-approved standard change', 'success', 'bi-shield-check') : ''}`) : '',
    infoRow('Created', `${escapeHtml(vm.createdLabel)}${vm.createdByName ? ' by ' + contactButton(vm.createdById, vm.createdByName) : ''}`),
    vm.submittedAt ? infoRow('Submitted for approval', `${escapeHtml(vm.submittedLabel)}${vm.submittedByName ? ' by ' + contactButton(vm.submittedById, vm.submittedByName) : ''}`) : '',
    vm.decidedAt ? infoRow(vm.status === 'rejected' ? 'Rejected' : 'Approved', `${escapeHtml(vm.decidedLabel)}${vm.decidedByName ? ' by ' + contactButton(vm.decidedById, vm.decidedByName) : ''}${vm.selfApproved ? ' ' + badge('Self-approved — sole approver', 'warning', 'bi-person-check') : ''}`) : '',
    vm.decidedAt && vm.decisionNote ? infoRow(vm.status === 'rejected' ? 'Rejection reason' : 'Approval note', escapeHtml(vm.decisionNote)) : '',
    vm.startedAt ? infoRow('Implementation started', `${escapeHtml(vm.startedLabel)}${vm.startedByName ? ' by ' + contactButton(vm.startedById, vm.startedByName) : ''}`) : '',
    vm.actualEndAt ? infoRow(vm.status === 'failed' ? 'Failed / rolled back' : 'Completed', escapeHtml(vm.actualEndLabel)) : '',
    vm.cancelledAt ? infoRow('Cancelled', `${escapeHtml(vm.cancelledLabel)}${vm.cancelledByName ? ' by ' + contactButton(vm.cancelledById, vm.cancelledByName) : ''}`) : '',
  ].filter(Boolean).join('');

  return `
    <div class="tt-breadcrumb"><a href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Changes</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="change-summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(changeStatusBadge(vm))}
              ${renderDecoration(changeTypeBadge(vm))}
              ${renderDecoration(changeRiskBadge(vm))}
              ${badge(`Impact: ${metaLabel('changeImpacts', vm.impact, vm.impact, { short: true })}`, 'secondary', 'bi-speedometer2')}
              ${badge(metaLabel('changeCategories', vm.category, vm.category), 'secondary', 'bi-tags')}
              ${vm.hasCollisions ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.hasFreezeConflict ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow') : ''}
              ${vm.templateName ? badge(`Template: ${vm.templateName} v${vm.templateVersion || 1}`, 'info', 'bi-file-earmark-text') : ''}
              ${vm.preApproved ? badge('Pre-approved standard', 'success', 'bi-shield-check') : ''}
            </div>
            <div class="tt-detail-meta mb-3">
              <span><span class="tt-mono">${escapeHtml(vm.reference)}</span></span>
              <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
            </div>
            <h2 class="tt-card-title mb-2" id="change-summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>What is changing</h2>
            <div class="tt-prose mb-3">${escapeHtml(vm.description || '')}</div>
            <h3 class="h6 fw-bold mb-2"><i class="bi bi-question-circle me-1 text-primary" aria-hidden="true"></i>Reason for change</h3>
            <div class="tt-prose">${escapeHtml(vm.reason || '')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-plans-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="change-plans-title"><i class="bi bi-list-check" aria-hidden="true"></i>Plans</h2>
              <p class="tt-card-subtitle">Implementation, back-out and verification plans. Visible to change roles only.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            <div class="row g-3">
              ${planCard('Implementation plan', 'bi-tools', vm.implementationPlan)}
              ${planCard('Rollback / back-out plan', 'bi-arrow-counterclockwise', vm.rollbackPlan)}
              ${planCard('Test / verification plan', 'bi-clipboard-check', vm.testPlan)}
            </div>
          </div>
        </section>

        ${changeSlaHtml(vm.sla)}

        <section class="tt-card mb-4" aria-labelledby="change-approval-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="change-approval-title"><i class="bi bi-patch-check" aria-hidden="true"></i>Approval &amp; implementation</h2>
              <p class="tt-card-subtitle">Four-eyes approval by a change manager. Another eligible change manager must review your change; a sole eligible change manager may self-approve with an audit flag, unless strict four-eyes is enabled for the workspace.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${statusAlert}
            <dl class="tt-info-list mb-0">${approvalRows}</dl>
          </div>
        </section>

        <section class="tt-card" aria-labelledby="change-timeline-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="change-timeline-title"><i class="bi bi-clock-history" aria-hidden="true"></i>Audit timeline</h2>
              <p class="tt-card-subtitle">Every submission, decision and implementation event, in chronological order.</p>
            </div>
          </div>
          <div class="tt-card-body pt-2">
            ${timelineHtml(vm.timeline)}
          </div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="change-schedule-title">
          <div class="tt-card-head">
            <h2 class="tt-card-title" id="change-schedule-title"><i class="bi bi-calendar2-range" aria-hidden="true"></i>Schedule &amp; affected CIs</h2>
          </div>
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-3">
              ${infoRow('Planned start (UTC)', escapeHtml(vm.plannedStartLabel))}
              ${infoRow('Planned end (UTC)', escapeHtml(vm.plannedEndLabel))}
              ${infoRow('Created', escapeHtml(vm.createdLabel))}
              ${infoRow('Last updated', `<span title="${escapeHtml(vm.updatedFull)}">${escapeHtml(vm.updatedLabel)}</span>`)}
            </dl>
            <div class="small text-body-secondary mb-2">Affected configuration items (${escapeHtml(String(vm.assetCount))})</div>
            ${assetCardsHtml(vm, canViewAssets)}
            <div class="tt-sla-note mt-3"><i class="bi bi-people me-1" aria-hidden="true"></i>Detailed CI information is available to CI owners in My CIs and to staff with asset access.</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-collisions-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="change-collisions-title"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i>Collisions</h2>
              <p class="tt-card-subtitle">Overlap check against other approved or in-progress changes on the same CIs.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${collisionsHtml(vm)}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="change-freezes-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="change-freezes-title"><i class="bi bi-snow" aria-hidden="true"></i>Change freezes</h2>
              <p class="tt-card-subtitle">Global or CI-specific freeze windows that overlap this change.</p>
            </div>
          </div>
          <div class="tt-card-body pt-1">
            ${Array.isArray(vm.freezeConflicts) && vm.freezeConflicts.length ? vm.freezeConflicts.map((f) => `<div class="alert alert-danger small mb-2" role="alert"><i class="bi bi-snow me-1" aria-hidden="true"></i><strong>${escapeHtml(f.name)}</strong><div>${escapeHtml(f.start)} → ${escapeHtml(f.end)} UTC</div><div>${f.appliesToAll ? 'Applies to every CI' : 'Applies to: ' + (f.assets || []).map((a) => escapeHtml(`${a.ciNumber} ${a.name}`)).join(', ')}</div>${f.description ? `<div class="mt-1">${escapeHtml(f.description)}</div>` : ''}</div>`).join('') : '<div class="tt-empty small py-3">No change freeze overlaps the planned window.</div>'}
            <a class="small" href="#/change-calendar">Open change calendar →</a>
          </div>
        </section>
      </div>
    </div>`;
}

function basicDetailHtml(vm) {
  return `
    <div class="tt-breadcrumb"><a href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>My CI changes</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.reference)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${renderDecoration(changeStatusBadge(vm))}
              ${renderDecoration(changeTypeBadge(vm))}
              ${renderDecoration(changeRiskBadge(vm))}
              ${badge(`Impact: ${metaLabel('changeImpacts', vm.impact, vm.impact, { short: true })}`, 'secondary', 'bi-speedometer2')}
            </div>
            <p class="tt-prose mb-3">${escapeHtml(vm.description || '')}</p>
            <h2 class="h6 fw-bold mb-2"><i class="bi bi-question-circle me-1 text-primary" aria-hidden="true"></i>Reason for change</h2>
            <p class="tt-prose mb-0">${escapeHtml(vm.reason || '')}</p>
          </div>
        </section>
        <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
          <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
          <div>You are seeing basic information because you own a configuration item affected by this change. Implementation, rollback and test plans, approvals, collisions and audit events are only visible to change management roles (<strong>app:tiny_tickets:change_coordinator</strong>, <strong>app:tiny_tickets:change_manager</strong>) and master administrators.</div>
        </div>
      </div>
      <div class="col-xl-4">
        <section class="tt-card">
          <div class="tt-card-head">
            <h2 class="tt-card-title"><i class="bi bi-calendar2-range" aria-hidden="true"></i>Schedule &amp; your CIs</h2>
          </div>
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-3">
              ${infoRow('Planned start (UTC)', escapeHtml(vm.plannedStartLabel))}
              ${infoRow('Planned end (UTC)', escapeHtml(vm.plannedEndLabel))}
              ${infoRow('Reference', `<span class="tt-mono">${escapeHtml(vm.reference)}</span>`)}
            </dl>
            <div class="small text-body-secondary mb-2">Your affected configuration items</div>
            ${assetCardsHtml(vm, false)}
          </div>
        </section>
      </div>
    </div>`;
}

function headerActions(vm) {
  if (vm.scope === 'basic') {
    return '<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>My CI changes</a>';
  }
  const permissions = vm.permissions || {};
  const parts = [];
  if (permissions.canEdit) {
    parts.push('<button type="button" class="btn btn-outline-secondary" data-action="edit-change"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit</button>');
  }
  if (permissions.canSubmit) {
    parts.push('<button type="button" class="btn btn-primary" data-action="submit-change"><i class="bi bi-send me-1" aria-hidden="true"></i>Submit for approval</button>');
  }
  if (permissions.canApprove) {
    parts.push(`<button type="button" class="btn btn-success" data-action="approve-change"${vm.hasCollisions || vm.hasFreezeConflict ? ' disabled title="Resolve collisions or change freezes before approving"' : ''}><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Approve</button>`);
  }
  if (permissions.canReject) {
    parts.push('<button type="button" class="btn btn-outline-danger" data-action="reject-change"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Reject</button>');
  }
  if (permissions.canStart) {
    parts.push(`<button type="button" class="btn btn-primary" data-action="start-change"${vm.hasCollisions || vm.hasFreezeConflict ? ' disabled title="Resolve collisions or change freezes before starting"' : ''}><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>Start implementation</button>`);
  }
  if (permissions.canComplete) {
    parts.push('<button type="button" class="btn btn-primary" data-action="complete-change"><i class="bi bi-flag me-1" aria-hidden="true"></i>Record outcome</button>');
  }
  if (permissions.canCancel) {
    parts.push('<button type="button" class="btn btn-outline-danger" data-action="cancel-change"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Cancel</button>');
  }
  parts.push('<a class="btn btn-outline-secondary" href="#/changes" aria-label="Back to changes"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>');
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
  if (reason === 'in_progress') return 'Another change is already in progress on this CI';
  if (reason === 'overlap') return 'Planned windows overlap on this CI';
  return String(reason || '');
}

export async function renderChangeDetailPage(navCtx) {
  const id = navCtx.params.id;
  const shell = renderShell({
    path: '/changes',
    title: 'Change',
    subtitle: 'Loading change…',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Changes</a>',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading change…</div></div>`,
  });

  let current = null;

  function renderChange(data) {
    current = data;
    const vm = toChangeView(data);
    shell.setHeader({
      title: vm.title,
      subtitle: vm.scope === 'basic'
        ? `${vm.reference} · basic information for CI owners`
        : `${vm.reference} · ${vm.windowLabel} (UTC)`,
      actionsHtml: headerActions(vm),
    });
    shell.contentEl.innerHTML = vm.scope === 'basic' ? basicDetailHtml(vm) : fullDetailHtml(vm);
    shell.contentEl.appendChild(createAttachmentsPanel({
      entityType: 'change',
      entityId: data.id,
      canUpload: store.can('app:tiny_tickets:changes.manage'),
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
        toast(error.message || 'Unable to refresh the change.', { type: 'danger' });
      } else {
        shell.setHeader({
          title: 'Change not available',
          subtitle: 'It may not exist or you may not have access to it.',
          actionsHtml: '<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to changes</a>',
        });
        shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to open this change');
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  const onMutationError = async (error, title) => {
    toast(error && error.message ? error.message : 'The action could not be completed.', { type: 'danger', title });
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
          title: `Edit ${change.reference}`,
          formName: 'change',
          size: 'modal-xl',
          values: editValues(change),
          intro: rejected
            ? `<div class="alert alert-info small">This change was rejected. Saving your edits returns it to <strong>draft</strong> so it can be resubmitted for approval.</div>`
            : null,
          submitLabel: 'Save change',
          busyLabel: 'Saving change…',
          onSubmit: async (values) => dataSource.updateChange(change.id, values),
        });
        if (updated) {
          renderChange(updated);
          toast(updated.status === 'draft' && rejected ? `${updated.reference} was returned to draft. Submit it for approval again when ready.` : `${updated.reference} was updated.`, { type: 'success', title: 'Change saved' });
        }
      } catch (error) {
        toast(error.message || 'Unable to save the change.', { type: 'danger', title: 'Save failed' });
      }
      return;
    }

    if (action === 'submit-change') {
      const change = current;
      const confirmed = await confirmDialog({
        title: `Submit ${change.reference} for approval?`,
        message: 'A change manager — not the creator — will review the plan, schedule, affected CIs and any collisions before approving. You can still edit the change while it is awaiting approval.',
        confirmLabel: 'Submit for approval',
        variant: 'primary',
        iconName: 'bi-send',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.submitChange(change.id);
        renderChange(updated);
        toast(`${updated.reference} is awaiting change manager approval.`, { type: 'success', title: 'Submitted for approval' });
      } catch (error) {
        await onMutationError(error, 'Submit failed');
      }
      return;
    }

    if (action === 'approve-change') {
      const change = current;
      const view = toChangeView(change);
      const confirmed = await confirmDialog({
        title: `Approve ${view.reference}?`,
        message: `Approving authorises “${view.title}” for the planned window ${view.windowLabel} (UTC). Collisions with other approved or in-progress changes would block this action.`,
        confirmLabel: 'Approve change',
        variant: 'success',
        iconName: 'bi-check-circle',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.approveChange(change.id, {});
        renderChange(updated);
        toast(`${updated.reference} was approved. The change team can now start implementation.`, { type: 'success', title: 'Change approved' });
      } catch (error) {
        await onMutationError(error, 'Approval failed');
      }
      return;
    }

    if (action === 'reject-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: `Reject ${change.reference}`,
          formName: 'change_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: `<div class="alert alert-warning small"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Rejecting “${escapeHtml(change.title)}” returns it to the change team with your reason. They can edit it (which returns it to draft) and resubmit.</div>`,
          submitLabel: 'Reject change',
          busyLabel: 'Rejecting…',
          onSubmit: async (values) => dataSource.rejectChange(change.id, { reason: values.reason }),
        });
        if (updated) {
          renderChange(updated);
          toast(`${updated.reference} was rejected.`, { type: 'success', title: 'Change rejected' });
        }
      } catch (error) {
        toast(error.message || 'Unable to reject the change.', { type: 'danger', title: 'Rejection failed' });
      }
      return;
    }

    if (action === 'start-change') {
      const change = current;
      const confirmed = await confirmDialog({
        title: `Start implementation of ${change.reference}?`,
        message: 'The change moves to Current. This is blocked if another approved or in-progress change collides on an affected CI.',
        confirmLabel: 'Start implementation',
        variant: 'primary',
        iconName: 'bi-lightning-charge',
      });
      if (!confirmed) return;
      try {
        const updated = await dataSource.startChange(change.id);
        renderChange(updated);
        toast(`${updated.reference} is now in progress.`, { type: 'success', title: 'Implementation started' });
      } catch (error) {
        await onMutationError(error, 'Start failed');
      }
      return;
    }

    if (action === 'complete-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: `Record outcome for ${change.reference}`,
          formName: 'change_complete',
          size: 'modal-lg',
          values: { outcome: 'completed', implementationNotes: '' },
          submitLabel: 'Record outcome',
          busyLabel: 'Recording outcome…',
          onSubmit: async (values) => dataSource.completeChange(change.id, values),
        });
        if (updated) {
          renderChange(updated);
          toast(updated.status === 'failed' ? `${updated.reference} was recorded as failed / rolled back.` : `${updated.reference} was marked completed.`, { type: 'success', title: 'Outcome recorded' });
        }
      } catch (error) {
        toast(error.message || 'Unable to record the outcome.', { type: 'danger', title: 'Outcome failed' });
      }
      return;
    }

    if (action === 'cancel-change') {
      const change = current;
      try {
        const updated = await openFormModal({
          title: `Cancel ${change.reference}`,
          formName: 'change_reason',
          size: 'modal-lg',
          values: { reason: '' },
          intro: `<div class="alert alert-warning small"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Cancelling “${escapeHtml(change.title)}” closes the change without implementation. It moves to Past and cannot be reopened.</div>`,
          submitLabel: 'Cancel change',
          busyLabel: 'Cancelling…',
          onSubmit: async (values) => dataSource.cancelChange(change.id, { reason: values.reason }),
        });
        if (updated) {
          renderChange(updated);
          toast(`${updated.reference} was cancelled.`, { type: 'success', title: 'Change cancelled' });
        }
      } catch (error) {
        toast(error.message || 'Unable to cancel the change.', { type: 'danger', title: 'Cancellation failed' });
      }
    }
  });
}
