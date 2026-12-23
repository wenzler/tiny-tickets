/** Governance app: records and data lifecycle policies, archive stages, legal holds and audit ledger. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { openFormModal } from '../ui/modal.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderGovernanceSidebar } from '../ui/plugin-sidebar.js';
import { t } from '../i18n/messages.js';

const OBJECT_LABEL_KEYS = {
  tickets: 'pages.governance.objectTickets',
  changes: 'pages.governance.objectChanges',
  problems: 'pages.governance.objectProblems',
  service_requests: 'pages.governance.objectServiceRequests',
  drawers: 'pages.governance.objectDrawers',
  projects: 'pages.governance.objectProjects',
  sale_sail_leads: 'pages.governance.objectSaleSailLeads',
  sale_sail_opportunities: 'pages.governance.objectSaleSailOpportunities',
  sale_sail_offers: 'pages.governance.objectSaleSailOffers',
  work_plaza_products: 'pages.governance.objectWorkPlazaProducts',
  customers: 'pages.governance.objectCustomers',
  contracts: 'pages.governance.objectContracts',
};

function objectLabel(objectType) {
  if (objectType === 'all') return t('pages.governance.objectAll');
  const key = OBJECT_LABEL_KEYS[objectType];
  return key ? t(key) : objectType;
}

function objectDescription(objectType) {
  const key = `pages.governance.description.${objectType}`;
  const value = t(key);
  return value === key ? '' : value;
}

function stage1NextLabel(value) {
  return {
    stage2: t('pages.governance.stage1NextStage2'),
    expire: t('pages.governance.stage1NextExpire'),
    retain: t('pages.governance.stage1NextRetain'),
    review: t('pages.governance.stage1NextReview'),
    anonymize: t('pages.governance.stage1NextAnonymize'),
  }[value] || String(value || '');
}

function stage2NextLabel(value) {
  return {
    retain: t('pages.governance.stage2NextRetain'),
    expire: t('pages.governance.stage2NextExpire'),
    review: t('pages.governance.stage2NextReview'),
    anonymize: t('pages.governance.stage2NextAnonymize'),
  }[value] || String(value || '');
}

function expireModeLabel(value) {
  return {
    purge: t('pages.governance.expireModePurge'),
    tombstone: t('pages.governance.expireModeTombstone'),
    anonymize: t('pages.governance.expireModeAnonymize'),
  }[value] || String(value || '');
}

function destructionStatusMeta(status) {
  return {
    retained: { tone: 'secondary', icon: 'bi-bookmark' },
    anonymised: { tone: 'info', icon: 'bi-incognito' },
    scheduled_destruction: { tone: 'warning', icon: 'bi-hourglass' },
    pending_destruction: { tone: 'warning', icon: 'bi-hourglass-split' },
    blocked: { tone: 'danger', icon: 'bi-shield-lock' },
    pending_approval: { tone: 'info', icon: 'bi-person-check' },
    scheduled_review: { tone: 'secondary', icon: 'bi-search' },
    review_pending: { tone: 'warning', icon: 'bi-search' },
    scheduled_anonymisation: { tone: 'info', icon: 'bi-incognito' },
    anonymisation_pending: { tone: 'warning', icon: 'bi-incognito' },
  }[status] || { tone: 'secondary', icon: 'bi-circle' };
}

function destructionStatusBadge(entry) {
  const status = entry.destructionStatus || 'retained';
  const meta = destructionStatusMeta(status);
  return badge(t(`pages.governance.destructionStatus.${status}`), meta.tone, meta.icon);
}

function approvalStatusMeta(status) {
  return {
    pending: { tone: 'info', icon: 'bi-hourglass-split' },
    approved: { tone: 'success', icon: 'bi-check2-circle' },
    rejected: { tone: 'danger', icon: 'bi-x-circle' },
  }[status] || { tone: 'secondary', icon: 'bi-circle' };
}

export async function renderGovernancePage(navCtx) {
  const canGovernance = canOperation('governance_lifecycle', 'read', null, { capabilityFallback: ['core:governance.view', 'core:governance.manage', 'core:governance.audit'] });
  if (!canGovernance && hasCapability('core:governance.privacy.manage')) {
    window.location.hash = '#/governance/privacy';
    return;
  }
  const shell = renderShell({
    path: '/governance',
    title: t('pages.governance.title'),
    subtitle: t('pages.governance.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governance.loading'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'lifecycle');
  let data;
  try {
    data = await dataSource.getGovernanceLifecycle();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/governance', title: t('pages.governance.unableLoad') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const host = shell.contentEl;
  let runResult = null;
  let busy = false;

  const render = () => {
    const canManage = canOperation('governance_lifecycle', 'manage', data, { capabilityFallback: ['core:governance.manage'] });
    const policies = Array.isArray(data.policies) ? data.policies : [];
    const ledger = Array.isArray(data.ledger) ? data.ledger : [];
    const drawerArchives = Array.isArray(data.drawerArchives) ? data.drawerArchives : [];
    const stage1Entries = Array.isArray(data.stage1Entries) ? data.stage1Entries.filter((entry) => (entry.objectType || '') !== 'drawers') : [];
    const stage2Entries = Array.isArray(data.stage2Entries) ? data.stage2Entries : [];
    const pendingDestruction = Array.isArray(data.pendingDestruction) ? data.pendingDestruction : [];
    const reviews = Array.isArray(data.reviews) ? data.reviews : [];
    const approvals = Array.isArray(data.approvals) ? data.approvals : [];
    const canApprove = canOperation('governance_lifecycle', 'approve', data, { capabilityFallback: ['core:governance.manage', 'core:governance.approve'] });
    const rowAllows = (row, type, operation, fallback) => (row && (row.access || row.accessMap)
      ? canOperation(type, operation, row)
      : fallback);
    const currentUserId = String(store.state.user?.id || '');
    const holds = Array.isArray(data.holds) ? data.holds : [];
    const tombstones = Array.isArray(data.tombstones) ? data.tombstones : [];
    const active = data.counts?.active || {};
    const archived = data.counts?.archived || {};

    shell.setHeader({
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-secondary" data-governance-action="create-hold"${busy ? ' disabled' : ''}><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.createHoldAction'))}</button> <button type="button" class="btn btn-outline-secondary" data-governance-action="dry-run"${busy ? ' disabled' : ''}><i class="bi bi-eye me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.previewAction'))}</button> <button type="button" class="btn btn-primary" data-governance-action="run"${busy ? ' disabled' : ''}><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.runAction'))}</button>` : '',
    });

    const statChips = `<div class="d-flex flex-wrap gap-2 mb-3">
      ${renderChip({ contentHtml: `<i class="bi bi-inboxes" aria-hidden="true"></i>${escapeHtml(t('pages.governance.activeChip', { count: String(Object.values(active).reduce((sum, value) => sum + Number(value || 0), 0)) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.governance.archiveChip', { count: String(Object.values(archived).reduce((sum, value) => sum + Number(value || 0), 0)) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('pages.governance.holdsChip', { count: String(holds.length) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.governance.ledgerChip', { count: String(ledger.length) }))}` })}
    </div>`;

    const knownMoved = new Set(['tickets', 'changes', 'problems', 'service_requests', 'drawers']);
    const extraMoved = runResult ? Object.entries(runResult.moved || {})
      .filter(([type, count]) => !knownMoved.has(type) && Number(count || 0) > 0)
      .map(([type, count]) => `${objectLabel(type)}: ${Number(count)}`) : [];
    const extraMovedHtml = extraMoved.length ? `<div class="small mt-1">${escapeHtml(extraMoved.join(' - '))}</div>` : '';
    const resultHtml = runResult ? renderAlert({
      tone: runResult.errors?.length ? 'warning' : 'success',
      icon: runResult.errors?.length ? 'bi-exclamation-triangle' : 'bi-check2-circle',
      contentHtml: `<div><strong>${escapeHtml(t(runResult.dryRun ? 'pages.governance.previewResultTitle' : 'pages.governance.runResultTitle'))}</strong>
        <div class="small mt-1">${escapeHtml(t('pages.governance.movedSummary', {
          tickets: String(runResult.moved?.tickets ?? 0),
          changes: String(runResult.moved?.changes ?? 0),
          problems: String(runResult.moved?.problems ?? 0),
          requests: String(runResult.moved?.service_requests ?? 0),
          drawers: String(runResult.moved?.drawers ?? 0),
        }))}</div>
        <div class="small mt-1">${escapeHtml(t('pages.governance.stageSummary', {
          stage2: String(runResult.stage2 ?? 0),
          expired: String(runResult.expired ?? 0),
          held: String(runResult.skippedHeld ?? 0),
        }))}</div>
        <div class="small mt-1">${escapeHtml(t('pages.governance.policyModeSummary', {
          anonymized: String(runResult.anonymized ?? 0),
          reviews: String(runResult.reviewRequired ?? 0),
        }))}</div>
        ${extraMovedHtml}
        ${(runResult.errors || []).length ? `<ul class="small mb-0 mt-1">${runResult.errors.map((error) => `<li>${escapeHtml(error)}</li>`).join('')}</ul>` : ''}
      </div>`,
    }) : '';

    const policyRows = policies.map((policy) => {
      const row = policy;
      const enabled = row.enabled !== false;
      const canEditPolicy = rowAllows(row, 'governance_lifecycle_policy', 'update', canManage);
      const edit = canEditPolicy ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-action="edit-policy" data-object-type="${escapeHtml(row.objectType)}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governance.editPolicyAria', { object: objectLabel(row.objectType) }))}</span></button>` : '';
      const stage1Days = row.stage1RetainDays ?? 365;
      const stage2Days = row.stage2RetainDays ?? 1825;
      return `<tr data-lifecycle-policy="${escapeHtml(row.objectType)}">
        <td><strong>${escapeHtml(objectLabel(row.objectType))}</strong><div class="small text-body-secondary">${escapeHtml(objectDescription(row.objectType) || row.description || '')}</div></td>
        <td>${enabled ? badge(t('pages.governance.policyEnabled'), 'success', 'bi-check2-circle') : badge(t('pages.governance.policyDisabled'), 'secondary', 'bi-pause-circle')}</td>
        <td class="small">${escapeHtml(t('pages.governance.daysValue', { days: String(row.ageDays ?? 90) }))}
          <div class="text-body-secondary">${escapeHtml(t('pages.governance.stage1Summary', { days: String(stage1Days), action: stage1NextLabel(row.stage1Next ?? 'stage2') }))}</div>
          <div class="text-body-secondary">${escapeHtml(t('pages.governance.stage2Summary', { days: String(stage2Days), action: stage2NextLabel(row.stage2Next ?? 'retain'), mode: expireModeLabel(row.expireMode ?? 'purge') }))}</div>
        </td>
        <td class="small">${escapeHtml(String(archived[row.objectType] ?? 0))}</td>
        <td class="text-end">${edit}</td>
      </tr>`;
    }).join('');

    const archiveRows = drawerArchives.length ? drawerArchives.map((entry) => `<tr data-governance-drawer-archive="${escapeHtml(entry.drawerId || entry.id || '')}">
        <td><strong>${escapeHtml(entry.key || '')}</strong> ${escapeHtml(entry.name || '')}<div class="small text-body-secondary tt-mono">${escapeHtml(entry.checksum || '')}</div></td>
        <td class="small">${escapeHtml(t('pages.governance.drawerCounts', {
          pages: String(entry.counts?.pages ?? 0),
          files: String(entry.counts?.files ?? 0),
          blobs: String(entry.counts?.blobs ?? 0),
        }))}</td>
        <td class="small">${escapeHtml(formatDateTime(entry.archivedAt, store.timezone()))}</td>
        <td class="small">${escapeHtml(String(entry.archiveYear || ''))}</td>
        <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-action="request-early-action" data-stage="stage1" data-object-type="drawers" data-entry-id="${escapeHtml(entry.drawerId || entry.id || '')}" data-object-id="${escapeHtml(entry.drawerId || entry.id || '')}"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.requestEarlyAction'))}</button>` : ''}${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-action="restore-drawer" data-drawer-id="${escapeHtml(entry.drawerId || entry.id || '')}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.restoreDrawerAction'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noDrawerArchives'))}</td></tr>`;

    const stage1Rows = stage1Entries.length ? stage1Entries.map((entry) => `<tr data-governance-stage1-entry="${escapeHtml(entry.objectType || '')}:${escapeHtml(entry.id || '')}">
        <td><strong>${escapeHtml(objectLabel(entry.objectType || ''))}</strong><div class="small text-body-secondary">${escapeHtml(entry.label || entry.objectId || entry.id || '')}</div><div class="small text-body-secondary tt-mono">${escapeHtml(entry.checksum || '')}</div></td>
        <td class="small">${escapeHtml(entry.provider || '')}</td>
        <td class="small">${escapeHtml(formatDateTime(entry.archivedAt || entry.stage1EnteredAt, store.timezone()))}</td>
        <td class="small">${escapeHtml(String(entry.archiveYear || ''))}</td>
        <td class="text-end text-nowrap">${rowAllows(entry, 'governance_lifecycle_stage1', 'restore', canManage) ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-action="request-early-action" data-stage="stage1" data-object-type="${escapeHtml(entry.objectType || '')}" data-entry-id="${escapeHtml(entry.id || '')}" data-object-id="${escapeHtml(entry.objectId || '')}"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.requestEarlyAction'))}</button>` : ''}${rowAllows(entry, 'governance_lifecycle_stage1', 'restore', canManage) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-action="restore-stage1" data-object-type="${escapeHtml(entry.objectType || '')}" data-entry-id="${escapeHtml(entry.id || '')}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.restoreStage1Action'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noStage1Entries'))}</td></tr>`;

    const stage2Rows = stage2Entries.length ? stage2Entries.map((entry) => `<tr data-governance-stage2-entry="${escapeHtml(entry.id || '')}">
        <td><strong>${escapeHtml(objectLabel(entry.objectType || ''))}</strong><div class="small text-body-secondary">${escapeHtml(entry.label || entry.objectId || '')}</div></td>
        <td class="small"><div>${escapeHtml(entry.provider || '')}</div><div class="tt-mono text-body-secondary">${escapeHtml(entry.storageKey || '')}</div></td>
        <td class="small">${destructionStatusBadge(entry)}</td>
        <td class="small tt-mono">${escapeHtml(entry.checksum || '')}</td>
        <td class="small">${escapeHtml(formatDateTime(entry.stage2EnteredAt, store.timezone()))}</td>
        <td class="text-end text-nowrap">${rowAllows(entry, 'governance_lifecycle_stage2', 'restore', canManage) ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-action="request-early-action" data-stage="stage2" data-object-type="${escapeHtml(entry.objectType || '')}" data-entry-id="${escapeHtml(entry.id || '')}" data-object-id="${escapeHtml(entry.objectId || '')}"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.requestEarlyAction'))}</button>` : ''}${rowAllows(entry, 'governance_lifecycle_stage2', 'restore', canManage) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-action="restore-stage2" data-entry-id="${escapeHtml(entry.id || '')}"><i class="bi bi-arrow-up-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.restoreStage2Action'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noStage2Entries'))}</td></tr>`;

    const pendingRows = pendingDestruction.length ? pendingDestruction.map((entry) => `<tr data-governance-pending-destruction="${escapeHtml(entry.id || '')}">
        <td><strong>${escapeHtml(objectLabel(entry.objectType || ''))}</strong><div class="small text-body-secondary">${escapeHtml(entry.label || entry.objectId || '')}</div></td>
        <td>${destructionStatusBadge(entry)}${Array.isArray(entry.blockedByHolds) && entry.blockedByHolds.length ? `<div class="small text-body-secondary mt-1">${escapeHtml(entry.blockedByHolds.join(' - '))}</div>` : ''}</td>
        <td class="small">${escapeHtml(formatDateTime(entry.stage2EnteredAt, store.timezone()))}</td>
        <td class="text-end">${rowAllows(entry, 'governance_lifecycle_stage2', 'restore', canManage) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-action="request-early-action" data-stage="stage2" data-object-type="${escapeHtml(entry.objectType || '')}" data-entry-id="${escapeHtml(entry.id || '')}" data-object-id="${escapeHtml(entry.objectId || '')}"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.requestEarlyAction'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="4" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noPendingDestruction'))}</td></tr>`;

    const reviewRows = reviews.length ? reviews.map((review) => {
      const status = review.status || 'pending';
      const tone = status === 'pending' ? 'warning' : 'success';
      const statusLabel = status === 'pending' ? t('pages.governance.actionReviewRequired') : t('pages.governance.actionReviewResolved');
      return `<tr data-governance-review="${escapeHtml(review.id || '')}">
        <td><strong>${escapeHtml(objectLabel(review.objectType || ''))}</strong><div class="small text-body-secondary">${escapeHtml(review.label || review.objectId || '')}</div></td>
        <td class="small">${escapeHtml(String(review.stage || ''))}</td>
        <td>${badge(statusLabel, tone, status === 'pending' ? 'bi-search' : 'bi-check2-circle')}</td>
        <td class="small">${escapeHtml(formatDateTime(review.requestedAt, store.timezone()))}<div class="text-body-secondary">${escapeHtml(review.requestedByName || review.requestedBy || '')}</div></td>
      </tr>`;
    }).join('') : `<tr><td colspan="4" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noReviews'))}</td></tr>`;

    const approvalRows = approvals.length ? approvals.map((approval) => {
      const status = approval.status || 'pending';
      const meta = approvalStatusMeta(status);
      const target = `${objectLabel(approval.objectType || 'all')} - ${approval.label || approval.objectId || approval.entryId || ''}`;
      const selfPending = status === 'pending' && String(approval.requestedBy || '') === currentUserId;
      const canDecideRow = rowAllows(approval, 'governance_lifecycle_approval', 'decide', canApprove);
      let actions = '';
      if (status === 'pending') {
        if (selfPending) {
          actions = badge(t('pages.governance.approvalSelfWaiting'), 'secondary', 'bi-hourglass-split');
        } else if (canDecideRow) {
          actions = `<button type="button" class="btn btn-sm btn-outline-success me-1" data-governance-action="approve-approval" data-approval-id="${escapeHtml(approval.id || '')}"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.approveAction'))}</button><button type="button" class="btn btn-sm btn-outline-danger" data-governance-action="reject-approval" data-approval-id="${escapeHtml(approval.id || '')}"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.rejectAction'))}</button>`;
        }
      } else if (approval.approvedAt || approval.rejectedAt) {
        actions = `<span class="small text-body-secondary">${escapeHtml(formatDateTime(approval.approvedAt || approval.rejectedAt, store.timezone()))}</span>`;
      }
      return `<tr data-governance-approval="${escapeHtml(approval.id || '')}">
        <td><strong>${escapeHtml(objectLabel(approval.objectType || 'all'))}</strong><div class="small text-body-secondary">${escapeHtml(approval.label || approval.objectId || '')}</div></td>
        <td class="small">${escapeHtml(String(approval.action || ''))}<div class="text-body-secondary">${escapeHtml(String(approval.stage || ''))}${approval.mode ? ` - ${escapeHtml(String(approval.mode))}` : ''}${approval.overrideHold ? ` - ${escapeHtml(t('pages.governance.overrideHoldBadge'))}` : ''}</div></td>
        <td>${badge(t(`pages.governance.approvalStatus.${status}`), meta.tone, meta.icon)}</td>
        <td class="small">${escapeHtml(approval.reason || '')}</td>
        <td class="small">${escapeHtml(formatDateTime(approval.requestedAt, store.timezone()))}<div class="text-body-secondary">${escapeHtml(approval.requestedByName || '')}</div></td>
        <td class="text-end text-nowrap">${actions}</td>
      </tr>`;
    }).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noApprovals'))}</td></tr>`;

    const holdRows = holds.length ? holds.map((hold) => `<tr data-governance-hold="${escapeHtml(hold.id || '')}">
        <td><strong>${escapeHtml(objectLabel(hold.objectType || 'all'))}</strong>${hold.objectId ? `<div class="small text-body-secondary tt-mono">${escapeHtml(hold.objectId)}</div>` : ''}</td>
        <td class="small">${escapeHtml([hold.subjectName, hold.subjectEmail].filter(Boolean).join(' - '))}</td>
        <td class="small">${escapeHtml(hold.reason || '')}${hold.reference ? `<div class="text-body-secondary">${escapeHtml(hold.reference)}</div>` : ''}</td>
        <td class="small">${escapeHtml(formatDateTime(hold.createdAt, store.timezone()))}<div class="text-body-secondary">${escapeHtml(hold.createdByName || '')}</div></td>
        <td class="text-end text-nowrap">${rowAllows(hold, 'governance_lifecycle_hold', 'release', canManage) ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-action="request-hold-release" data-hold-id="${escapeHtml(hold.id || '')}"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.requestEarlyAction'))}</button><button type="button" class="btn btn-sm btn-outline-secondary" data-governance-action="release-hold" data-hold-id="${escapeHtml(hold.id || '')}"><i class="bi bi-unlock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.releaseHoldAction'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noHolds'))}</td></tr>`;

    const tombstoneNote = tombstones.length
      ? `<div class="small text-body-secondary mt-2">${escapeHtml(t('pages.governance.tombstonesNote', { count: String(tombstones.length) }))}</div>`
      : '';

    const ledgerRows = ledger.length ? ledger.slice(0, 50).map((entry) => {
      const details = entry.details || {};
      const detailParts = [];
      if (details.ageDays !== undefined) detailParts.push(t('pages.governance.detailAgeDays', { days: String(details.ageDays) }));
      if (details.moved !== undefined) detailParts.push(t('pages.governance.detailMoved', { count: String(details.moved) }));
      if (details.enabled !== undefined) detailParts.push(details.enabled ? t('pages.governance.policyEnabled') : t('pages.governance.policyDisabled'));
      if (details.stage) detailParts.push(String(details.stage));
      if (details.mode) detailParts.push(String(details.mode));
      if (details.checksum) detailParts.push(String(details.checksum).slice(0, 12));
      if (details.key) detailParts.push(`${details.key}${details.name ? ` - ${details.name}` : ''}`);
      if (details.label) detailParts.push(String(details.label));
      if (details.drawerId && !details.key) detailParts.push(String(details.drawerId));
      if (details.reference) detailParts.push(String(details.reference));
      const actionBadge = {
        preview: badge(t('pages.governance.actionPreview'), 'info', 'bi-eye'),
        archive: badge(t('pages.governance.actionArchive'), 'primary', 'bi-archive'),
        restore: badge(t('pages.governance.actionRestore'), 'success', 'bi-arrow-counterclockwise'),
        policy_updated: badge(t('pages.governance.actionPolicy'), 'secondary', 'bi-sliders'),
        stage2: badge(t('pages.governance.actionStage2'), 'dark', 'bi-safe'),
        expire: badge(t('pages.governance.actionExpire'), 'warning', 'bi-hourglass-split'),
        hold_created: badge(t('pages.governance.actionHoldCreated'), 'danger', 'bi-shield-lock'),
        hold_released: badge(t('pages.governance.actionHoldReleased'), 'success', 'bi-unlock'),
        anonymize: badge(t('pages.governance.actionAnonymize'), 'info', 'bi-incognito'),
        review_required: badge(t('pages.governance.actionReviewRequired'), 'warning', 'bi-search'),
        review_resolved: badge(t('pages.governance.actionReviewResolved'), 'success', 'bi-check2-search'),
        approval_requested: badge(t('pages.governance.actionApprovalRequested'), 'info', 'bi-person-check'),
        approval_approved: badge(t('pages.governance.actionApprovalApproved'), 'success', 'bi-check2-circle'),
        approval_rejected: badge(t('pages.governance.actionApprovalRejected'), 'danger', 'bi-x-circle'),
      }[entry.action] || badge(String(entry.action || ''), 'secondary');
      return `<tr data-governance-ledger-entry="${escapeHtml(entry.id || '')}">
        <td class="small text-nowrap">${escapeHtml(formatDateTime(entry.at, store.timezone()))}</td>
        <td class="small">${escapeHtml(entry.actorName || '')}</td>
        <td>${actionBadge}</td>
        <td class="small">${escapeHtml(objectLabel(entry.objectType))}</td>
        <td class="small">${escapeHtml(detailParts.join(' - '))}</td>
      </tr>`;
    }).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noLedger'))}</td></tr>`;

    host.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.governance.intro')) })}
      ${statChips}
      ${resultHtml}
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-policies-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-sliders" aria-hidden="true"></i>${escapeHtml(t('pages.governance.policiesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.policiesSubtitle')), headingId: 'governance-policies-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.policiesTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colAge'))}</th><th>${escapeHtml(t('pages.governance.colArchived'))}</th><th></th></tr></thead>
          <tbody>${policyRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-stage1-entries-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.governance.stage1EntriesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.stage1EntriesSubtitle')), headingId: 'governance-stage1-entries-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.stage1EntriesTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colEntry'))}</th><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colArchivedAt'))}</th><th>${escapeHtml(t('pages.governance.colYear'))}</th><th></th></tr></thead>
          <tbody>${stage1Rows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-drawer-archives-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-journal-richtext" aria-hidden="true"></i>${escapeHtml(t('pages.governance.drawerArchivesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.drawerArchivesSubtitle')), headingId: 'governance-drawer-archives-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.drawerArchivesTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colDrawer'))}</th><th>${escapeHtml(t('pages.governance.colContents'))}</th><th>${escapeHtml(t('pages.governance.colArchivedAt'))}</th><th>${escapeHtml(t('pages.governance.colYear'))}</th><th></th></tr></thead>
          <tbody>${archiveRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-pending-destruction-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-hourglass-split" aria-hidden="true"></i>${escapeHtml(t('pages.governance.pendingDestructionTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.pendingDestructionSubtitle')), headingId: 'governance-pending-destruction-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.pendingDestructionTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colStoredAt'))}</th><th></th></tr></thead>
          <tbody>${pendingRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-stage2-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-safe" aria-hidden="true"></i>${escapeHtml(t('pages.governance.stage2Title'))}`, subtitleHtml: escapeHtml(t('pages.governance.stage2Subtitle', { provider: data.storageProvider?.label || data.storageProvider?.id || '' })), headingId: 'governance-stage2-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.stage2Title'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colStorage'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colChecksum'))}</th><th>${escapeHtml(t('pages.governance.colStoredAt'))}</th><th></th></tr></thead>
          <tbody>${stage2Rows}</tbody>
        </table></div>${tombstoneNote ? `<div class="p-2">${tombstoneNote}</div>` : ''}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-reviews-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-search" aria-hidden="true"></i>${escapeHtml(t('pages.governance.reviewsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.reviewsSubtitle')), headingId: 'governance-reviews-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.reviewsTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colEntry'))}</th><th>${escapeHtml(t('pages.governance.colStage'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colRequestedAt'))}</th></tr></thead>
          <tbody>${reviewRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-approvals-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(t('pages.governance.approvalsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.approvalsSubtitle')), headingId: 'governance-approvals-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.approvalsTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colTarget'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colReason'))}</th><th>${escapeHtml(t('pages.governance.colRequestedBy'))}</th><th></th></tr></thead>
          <tbody>${approvalRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-holds-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('pages.governance.holdsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.holdsSubtitle')), headingId: 'governance-holds-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.holdsTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colSubject'))}</th><th>${escapeHtml(t('pages.governance.colReason'))}</th><th>${escapeHtml(t('pages.governance.colCreatedAt'))}</th><th></th></tr></thead>
          <tbody>${holdRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="governance-ledger-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.governance.ledgerTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.ledgerSubtitle')), headingId: 'governance-ledger-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.ledgerTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colWhen'))}</th><th>${escapeHtml(t('pages.governance.colActor'))}</th><th>${escapeHtml(t('pages.governance.colAction'))}</th><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colDetails'))}</th></tr></thead>
          <tbody>${ledgerRows}</tbody>
        </table></div></div>
      </section>`;
  };

  const reload = async () => {
    data = await dataSource.getGovernanceLifecycle();
    if (navCtx.isCurrent()) render();
  };

  const runLifecycle = async (dryRun) => {
    if (!dryRun) {
      const confirmed = await confirmDialog({
        title: t('pages.governance.runConfirmTitle'),
        message: t('pages.governance.runConfirmMessage'),
        confirmLabel: t('pages.governance.runAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
    }
    busy = true;
    render();
    try {
      runResult = await dataSource.runGovernanceLifecycle({ dryRun });
      toast(t(dryRun ? 'pages.governance.previewToast' : 'pages.governance.runToast'), { type: 'success', title: t('pages.governance.resultTitle') });
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('pages.governance.runFailed'), { type: 'danger' });
      runResult = null;
    } finally {
      busy = false;
      try { await reload(); } catch { render(); }
    }
  };

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-governance-action]');
    if (!button || button.disabled) return;
    const action = button.dataset.governanceAction;
    if (action === 'dry-run') {
      await runLifecycle(true);
    } else if (action === 'run') {
      await runLifecycle(false);
    } else if (action === 'create-hold') {
      try {
        const created = await openFormModal({
          title: t('pages.governance.createHoldTitle'),
          formName: 'governance_archive_hold',
          values: { objectType: 'all' },
          submitLabel: t('pages.governance.createHoldAction'),
          onSubmit: (values) => dataSource.createGovernanceHold({
            objectType: values.objectType || 'all',
            objectId: values.objectId || '',
            subjectEmail: values.subjectEmail || '',
            subjectName: values.subjectName || '',
            reason: values.reason || '',
            reference: values.reference || '',
          }),
        });
        if (created) {
          toast(t('pages.governance.holdCreatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.holdSaveFailed'), { type: 'danger' });
      }
    } else if (action === 'edit-policy') {
      const objectType = button.dataset.objectType || '';
      const policy = (data.policies || []).find((row) => row.objectType === objectType);
      if (!policy) return;
      try {
        const updated = await openFormModal({
          title: t('pages.governance.editPolicyTitle', { object: objectLabel(objectType) }),
          formName: 'governance_lifecycle_policy',
          values: {
            enabled: policy.enabled !== false,
            ageDays: policy.ageDays ?? 90,
            stage1RetainDays: policy.stage1RetainDays ?? 365,
            stage1Next: policy.stage1Next ?? 'stage2',
            stage2RetainDays: policy.stage2RetainDays ?? 1825,
            stage2Next: policy.stage2Next ?? 'retain',
            expireMode: policy.expireMode ?? 'purge',
          },
          submitLabel: t('pages.governance.savePolicy'),
          onSubmit: (values) => dataSource.updateGovernanceLifecyclePolicy(objectType, {
            enabled: Boolean(values.enabled),
            ageDays: Number(values.ageDays),
            stage1RetainDays: Number(values.stage1RetainDays ?? policy.stage1RetainDays ?? 365),
            stage1Next: values.stage1Next || policy.stage1Next || 'stage2',
            stage2RetainDays: Number(values.stage2RetainDays ?? policy.stage2RetainDays ?? 1825),
            stage2Next: values.stage2Next || policy.stage2Next || 'retain',
            expireMode: values.expireMode || policy.expireMode || 'purge',
          }),
        });
        if (updated) {
          toast(t('pages.governance.policySavedToast', { object: objectLabel(objectType) }), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.policySaveFailed'), { type: 'danger' });
      }
    } else if (action === 'restore-stage1') {
      const objectType = button.dataset.objectType || '';
      const entryId = button.dataset.entryId || '';
      const entry = (data.stage1Entries || []).find((row) => (row.objectType || '') === objectType && (row.id || '') === entryId);
      const confirmed = await confirmDialog({
        title: t('pages.governance.restoreStage1ConfirmTitle'),
        message: t('pages.governance.restoreStage1ConfirmMessage', { item: entry ? `${objectLabel(objectType)} - ${entry.label || entry.objectId || entryId}` : entryId }),
        confirmLabel: t('pages.governance.restoreStage1Action'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const result = await dataSource.restoreGovernanceStage1(objectType, entryId);
        toast(t('pages.governance.restoreStage1Toast', { item: result?.label || entryId }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governance.restoreStage1Failed'), { type: 'danger' });
      }
    } else if (action === 'request-early-action') {
      const objectType = button.dataset.objectType || '';
      const entryId = button.dataset.entryId || '';
      const objectId = button.dataset.objectId || '';
      const stage = button.dataset.stage || 'stage2';
      const policy = (data.policies || []).find((row) => row.objectType === objectType);
      const target = `${objectLabel(objectType)} - ${entryId}`;
      try {
        const requested = await openFormModal({
          title: t('pages.governance.requestEarlyActionTitle', { item: target }),
          formName: 'governance_lifecycle_approval',
          values: { action: 'early_expire', mode: policy?.expireMode || 'purge', overrideHold: false, reason: '' },
          submitLabel: t('pages.governance.requestEarlyAction'),
          onSubmit: (values) => dataSource.requestGovernanceLifecycleApproval({
            action: values.action || 'early_expire',
            mode: values.action === 'early_anonymise' ? 'anonymize' : (values.mode || 'purge'),
            overrideHold: Boolean(values.overrideHold),
            reason: values.reason || '',
            objectType,
            entryId,
            objectId,
            stage,
          }),
        });
        if (requested) {
          toast(t('pages.governance.approvalRequestedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.approvalRequestFailed'), { type: 'danger' });
      }
    } else if (action === 'request-hold-release') {
      const holdId = button.dataset.holdId || '';
      const hold = (data.holds || []).find((row) => row.id === holdId);
      try {
        const requested = await openFormModal({
          title: t('pages.governance.requestEarlyActionTitle', { item: hold?.reference || hold?.reason || holdId }),
          formName: 'governance_hold_release',
          values: {},
          submitLabel: t('pages.governance.requestEarlyAction'),
          onSubmit: (values) => dataSource.requestGovernanceLifecycleApproval({ action: 'hold_release', holdId, reason: values.reason || '' }),
        });
        if (requested) {
          toast(t('pages.governance.approvalRequestedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.approvalRequestFailed'), { type: 'danger' });
      }
    } else if (action === 'approve-approval' || action === 'reject-approval') {
      const approvalId = button.dataset.approvalId || '';
      const decision = action === 'approve-approval' ? 'approve' : 'reject';
      try {
        const decided = await openFormModal({
          title: t(decision === 'approve' ? 'pages.governance.approvalApproveTitle' : 'pages.governance.approvalRejectTitle'),
          formName: 'governance_lifecycle_decision',
          values: {},
          submitLabel: t(decision === 'approve' ? 'pages.governance.approveAction' : 'pages.governance.rejectAction'),
          onSubmit: (values) => dataSource.decideGovernanceLifecycleApproval(approvalId, { decision, note: values.note || '' }),
        });
        if (decided) {
          toast(t('pages.governance.approvalDecidedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.approvalDecisionFailed'), { type: 'danger' });
      }
    } else if (action === 'restore-drawer') {
      const drawerId = button.dataset.drawerId || '';
      const entry = (data.drawerArchives || []).find((row) => (row.drawerId || row.id) === drawerId);
      const confirmed = await confirmDialog({
        title: t('pages.governance.restoreConfirmTitle'),
        message: t('pages.governance.restoreConfirmMessage', { drawer: entry ? `${entry.key} - ${entry.name}` : drawerId }),
        confirmLabel: t('pages.governance.restoreDrawerAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const result = await dataSource.restoreGovernanceDrawer(drawerId);
        toast(t('pages.governance.restoreToast', { drawer: result?.key ? `${result.key} - ${result.name || ''}` : drawerId }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governance.restoreFailed'), { type: 'danger' });
      }
    } else if (action === 'restore-stage2') {
      const entryId = button.dataset.entryId || '';
      const entry = (data.stage2Entries || []).find((row) => row.id === entryId);
      const confirmed = await confirmDialog({
        title: t('pages.governance.restoreStage2ConfirmTitle'),
        message: t('pages.governance.restoreStage2ConfirmMessage', { item: entry ? `${objectLabel(entry.objectType)} - ${entry.label || entry.objectId}` : entryId }),
        confirmLabel: t('pages.governance.restoreStage2Action'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const result = await dataSource.restoreGovernanceStage2(entryId);
        toast(t('pages.governance.restoreStage2Toast', { item: result?.label || entryId }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governance.restoreStage2Failed'), { type: 'danger' });
      }
    } else if (action === 'release-hold') {
      const holdId = button.dataset.holdId || '';
      try {
        const released = await openFormModal({
          title: t('pages.governance.releaseHoldTitle'),
          formName: 'governance_hold_release',
          values: {},
          submitLabel: t('pages.governance.releaseHoldAction'),
          onSubmit: (values) => dataSource.releaseGovernanceHold(holdId, { reason: values.reason || '' }),
        });
        if (released) {
          toast(t('pages.governance.holdReleasedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governance.holdReleaseFailed'), { type: 'danger' });
      }
    }
  });

  render();
}
