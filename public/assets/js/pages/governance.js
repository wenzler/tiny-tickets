/** Governance app: records and data lifecycle policies, archive sweeps and near-line restores. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { openFormModal } from '../ui/modal.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { t } from '../i18n/messages.js';

const OBJECT_LABEL_KEYS = {
  tickets: 'pages.governance.objectTickets',
  changes: 'pages.governance.objectChanges',
  problems: 'pages.governance.objectProblems',
  service_requests: 'pages.governance.objectServiceRequests',
  drawers: 'pages.governance.objectDrawers',
};

function objectLabel(objectType) {
  const key = OBJECT_LABEL_KEYS[objectType];
  return key ? t(key) : objectType;
}

function objectDescription(objectType) {
  const key = `pages.governance.description.${objectType}`;
  const value = t(key);
  return value === key ? '' : value;
}

function governanceSidebarHtml(shell) {
  shell.setSidebarBody(`<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('pages.governance.navigation'))}" data-governance-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.governance.title'))}</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link active" href="#/governance" aria-current="page"><i class="bi bi-archive" aria-hidden="true"></i><span>${escapeHtml(t('pages.governance.tabLifecycle'))}</span></a>
      </div>
    </div>
  </nav>`);
}

export async function renderGovernancePage(navCtx) {
  const shell = renderShell({
    path: '/governance',
    title: t('pages.governance.title'),
    subtitle: t('pages.governance.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governance.loading'))}</div></div>`,
  });
  governanceSidebarHtml(shell);
  let data;
  try {
    data = await dataSource.getGovernanceLifecycle();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.governance.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;
  const host = shell.contentEl;
  let runResult = null;
  let busy = false;

  const render = () => {
    const canManage = Boolean(data.permissions?.canManage || store.can('core:governance.manage'));
    const policies = Array.isArray(data.policies) ? data.policies : [];
    const ledger = Array.isArray(data.ledger) ? data.ledger : [];
    const drawerArchives = Array.isArray(data.drawerArchives) ? data.drawerArchives : [];
    const active = data.counts?.active || {};
    const archived = data.counts?.archived || {};

    shell.setHeader({
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-secondary" data-governance-action="dry-run"${busy ? ' disabled' : ''}><i class="bi bi-eye me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.previewAction'))}</button> <button type="button" class="btn btn-primary" data-governance-action="run"${busy ? ' disabled' : ''}><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.runAction'))}</button>` : '',
    });

    const statChips = `<div class="d-flex flex-wrap gap-2 mb-3">
      ${renderChip({ contentHtml: `<i class="bi bi-inboxes" aria-hidden="true"></i>${escapeHtml(t('pages.governance.activeChip', { count: String(Object.values(active).reduce((sum, value) => sum + Number(value || 0), 0)) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.governance.archiveChip', { count: String(Object.values(archived).reduce((sum, value) => sum + Number(value || 0), 0)) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.governance.ledgerChip', { count: String(ledger.length) }))}` })}
    </div>`;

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
        ${(runResult.errors || []).length ? `<ul class="small mb-0 mt-1">${runResult.errors.map((error) => `<li>${escapeHtml(error)}</li>`).join('')}</ul>` : ''}
      </div>`,
    }) : '';

    const policyRows = policies.map((policy) => {
      const row = policy;
      const enabled = row.enabled !== false;
      const edit = canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-action="edit-policy" data-object-type="${escapeHtml(row.objectType)}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governance.editPolicyAria', { object: objectLabel(row.objectType) }))}</span></button>` : '';
      return `<tr data-lifecycle-policy="${escapeHtml(row.objectType)}">
        <td><strong>${escapeHtml(objectLabel(row.objectType))}</strong><div class="small text-body-secondary">${escapeHtml(objectDescription(row.objectType) || row.description || '')}</div></td>
        <td>${enabled ? badge(t('pages.governance.policyEnabled'), 'success', 'bi-check2-circle') : badge(t('pages.governance.policyDisabled'), 'secondary', 'bi-pause-circle')}</td>
        <td class="small">${escapeHtml(t('pages.governance.daysValue', { days: String(row.ageDays ?? 90) }))}</td>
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
        <td class="text-end">${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-action="restore-drawer" data-drawer-id="${escapeHtml(entry.drawerId || entry.id || '')}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.restoreDrawerAction'))}</button>` : ''}</td>
      </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noDrawerArchives'))}</td></tr>`;

    const ledgerRows = ledger.length ? ledger.slice(0, 50).map((entry) => {
      const details = entry.details || {};
      const detailParts = [];
      if (details.ageDays !== undefined) detailParts.push(t('pages.governance.detailAgeDays', { days: String(details.ageDays) }));
      if (details.moved !== undefined) detailParts.push(t('pages.governance.detailMoved', { count: String(details.moved) }));
      if (details.enabled !== undefined) detailParts.push(details.enabled ? t('pages.governance.policyEnabled') : t('pages.governance.policyDisabled'));
      if (details.key) detailParts.push(`${details.key}${details.name ? ` · ${details.name}` : ''}`);
      if (details.drawerId && !details.key) detailParts.push(String(details.drawerId));
      const actionBadge = {
        preview: badge(t('pages.governance.actionPreview'), 'info', 'bi-eye'),
        archive: badge(t('pages.governance.actionArchive'), 'primary', 'bi-archive'),
        restore: badge(t('pages.governance.actionRestore'), 'success', 'bi-arrow-counterclockwise'),
        policy_updated: badge(t('pages.governance.actionPolicy'), 'secondary', 'bi-sliders'),
      }[entry.action] || badge(String(entry.action || ''), 'secondary');
      return `<tr data-governance-ledger-entry="${escapeHtml(entry.id || '')}">
        <td class="small text-nowrap">${escapeHtml(formatDateTime(entry.at, store.timezone()))}</td>
        <td class="small">${escapeHtml(entry.actorName || '')}</td>
        <td>${actionBadge}</td>
        <td class="small">${escapeHtml(objectLabel(entry.objectType))}</td>
        <td class="small">${escapeHtml(detailParts.join(' · '))}</td>
      </tr>`;
    }).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governance.noLedger'))}</td></tr>`;

    host.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.governance.intro')) })}
      ${statChips}
      ${resultHtml}
      <section class="tt-card mb-3" aria-labelledby="governance-policies-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-sliders" aria-hidden="true"></i>${escapeHtml(t('pages.governance.policiesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.policiesSubtitle')), headingId: 'governance-policies-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.policiesTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colObject'))}</th><th>${escapeHtml(t('pages.governance.colStatus'))}</th><th>${escapeHtml(t('pages.governance.colAge'))}</th><th>${escapeHtml(t('pages.governance.colArchived'))}</th><th></th></tr></thead>
          <tbody>${policyRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card mb-3" aria-labelledby="governance-drawer-archives-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-journal-richtext" aria-hidden="true"></i>${escapeHtml(t('pages.governance.drawerArchivesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governance.drawerArchivesSubtitle')), headingId: 'governance-drawer-archives-title' })}
        <div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="${escapeHtml(t('pages.governance.drawerArchivesTitle'))}">
          <thead><tr><th>${escapeHtml(t('pages.governance.colDrawer'))}</th><th>${escapeHtml(t('pages.governance.colContents'))}</th><th>${escapeHtml(t('pages.governance.colArchivedAt'))}</th><th>${escapeHtml(t('pages.governance.colYear'))}</th><th></th></tr></thead>
          <tbody>${archiveRows}</tbody>
        </table></div></div>
      </section>
      <section class="tt-card" aria-labelledby="governance-ledger-title">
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
    } else if (action === 'edit-policy') {
      const objectType = button.dataset.objectType || '';
      const policy = (data.policies || []).find((row) => row.objectType === objectType);
      if (!policy) return;
      try {
        const updated = await openFormModal({
          title: t('pages.governance.editPolicyTitle', { object: objectLabel(objectType) }),
          formName: 'governance_lifecycle_policy',
          values: { enabled: policy.enabled !== false, ageDays: policy.ageDays ?? 90 },
          submitLabel: t('pages.governance.savePolicy'),
          onSubmit: (values) => dataSource.updateGovernanceLifecyclePolicy(objectType, {
            enabled: Boolean(values.enabled),
            ageDays: Number(values.ageDays),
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
    } else if (action === 'restore-drawer') {
      const drawerId = button.dataset.drawerId || '';
      const entry = (data.drawerArchives || []).find((row) => (row.drawerId || row.id) === drawerId);
      const confirmed = await confirmDialog({
        title: t('pages.governance.restoreConfirmTitle'),
        message: t('pages.governance.restoreConfirmMessage', { drawer: entry ? `${entry.key} · ${entry.name}` : drawerId }),
        confirmLabel: t('pages.governance.restoreDrawerAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const result = await dataSource.restoreGovernanceDrawer(drawerId);
        toast(t('pages.governance.restoreToast', { drawer: result?.key ? `${result.key} · ${result.name || ''}` : drawerId }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governance.restoreFailed'), { type: 'danger' });
      }
    }
  });

  render();
}
