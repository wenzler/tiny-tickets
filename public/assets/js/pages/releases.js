/**
 * Releases & deployment management list. Change roles see releases in their
 * scoped CI/queue perimeter, create planned releases and open detail pages for
 * go/no-go checks, deployment start, outcome/rollback and linked PIRs/actions.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { toReleaseView } from '../transformers/view-models.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { openReleaseEditor } from '../ui/release-editor.js';

function statCard(tone, iconName, label, value, hint) {
  return `
    <div class="col-6 col-xl-3">
      <div class="tt-card tt-stat-card tt-stat-${tone}">
        <div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(label)}</span><span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span></div>
        <div class="tt-stat-value">${escapeHtml(String(value))}</div>
        <div class="tt-stat-hint">${escapeHtml(hint)}</div>
      </div>
    </div>`;
}

function releaseCard(vm, canManage) {
  const href = `#/releases/${encodeURIComponent(vm.id)}`;
  return `
    <div class="tt-change-card" data-release-card="${escapeHtml(vm.id)}">
      <div class="tt-change-card-top">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <a class="tt-ticket-number" href="${href}">${escapeHtml(vm.reference)}</a>
          ${badge(vm.statusLabel, vm.statusColor, vm.statusIcon)}
          ${vm.version ? badge(`v${vm.version}`, 'secondary', 'bi-tag') : ''}
          ${vm.hasFreezeConflict ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow') : ''}
          ${vm.hasCollisions ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill') : ''}
          ${vm.outcomeLabel ? badge(vm.outcomeLabel, vm.status === 'deployed' ? 'success' : 'danger', vm.status === 'deployed' ? 'bi-check2-circle' : 'bi-arrow-counterclockwise') : ''}
        </div>
        <div class="d-flex align-items-center gap-2">
          ${canManage && ['planned', 'ready'].includes(vm.status) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-release-edit="${escapeHtml(vm.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>` : ''}
          <a class="btn btn-sm btn-outline-primary" href="${href}" aria-label="Open release ${escapeHtml(vm.reference)}"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        </div>
      </div>
      <a class="text-decoration-none text-reset d-block" href="${href}">
        <div class="tt-change-card-title">${escapeHtml(vm.name)}</div>
        <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
        <div class="tt-change-meta">
          <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
          <span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.ownerName || 'Unassigned owner')}</span>
          <span><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(vm.supportGroupName || 'No support group')}</span>
          <span><i class="bi bi-diagram-2" aria-hidden="true"></i>${escapeHtml(String(vm.changeCount || 0))} change${(vm.changeCount || 0) === 1 ? '' : 's'}</span>
          <span><i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(String(vm.goNoGoCompleted || 0))}/${escapeHtml(String(vm.goNoGoTotal || 0))} go/no-go</span>
        </div>
      </a>
    </div>`;
}

export async function renderReleasesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:changes.manage');
  const shell = renderShell({
    path: '/releases',
    title: 'Releases',
    subtitle: 'Group approved changes into releases, plan UTC deployment windows, run go/no-go checks and record deployment outcomes and rollbacks.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Calendar</a> ${canManage ? '<button type="button" class="btn btn-primary" data-action="new-release"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New release</button>' : ''}`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading releases…</div></div>',
  });

  let data;
  try {
    data = await dataSource.listReleases();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load releases');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const rawItems = Array.isArray(data.items) ? data.items : [];
  const items = rawItems.map(toReleaseView);
  const counts = data.counts || {};
  let activeTab = ['all', 'active', 'past'].includes(navCtx.query?.tab) ? navCtx.query.tab : 'all';

  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      ${statCard('primary', 'bi-rocket-takeoff', 'Active releases', counts.active ?? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)), `${counts.planned || 0} planned · ${counts.ready || 0} ready · ${counts.deploying || 0} deploying`)}
      ${statCard('success', 'bi-check2-circle', 'Deployed', counts.deployed || 0, 'Completed deployment outcomes')}
      ${statCard((counts.rolledBack || 0) > 0 ? 'danger' : 'warning', 'bi-arrow-counterclockwise', 'Rolled back / failed', counts.rolledBack || 0, `${counts.failed || 0} failed outcome${(counts.failed || 0) === 1 ? '' : 's'}`)}
      ${statCard('secondary', 'bi-slash-circle', 'Cancelled', counts.cancelled || 0, 'Planned or ready releases cancelled')}
    </div>
    <div class="tt-change-tabs" role="tablist" aria-label="Release filters">
      ${[['all', 'All', 'bi-collection'], ['active', 'Active', 'bi-rocket-takeoff'], ['past', 'Past', 'bi-clock-history']].map(([key, label, icon]) => `<button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-release-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}"><i class="bi ${icon}" aria-hidden="true"></i>${label} <span class="tt-change-tab-count">${key === 'all' ? (counts.total || 0) : key === 'active' ? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)) : ((counts.deployed || 0) + (counts.rolledBack || 0) + (counts.cancelled || 0))}</span></button>`).join('')}
    </div>
    <div class="tt-change-list" data-release-list></div>`;

  const list = shell.app.querySelector('[data-release-list]');
  const renderList = () => {
    const filtered = items.filter((vm) => {
      if (activeTab === 'active') return ['planned', 'ready', 'deploying'].includes(vm.status);
      if (activeTab === 'past') return ['deployed', 'rolled_back', 'cancelled'].includes(vm.status);
      return true;
    });
    list.innerHTML = filtered.length
      ? filtered.map((vm) => releaseCard(vm, canManage)).join('')
      : `<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5"><i class="bi bi-rocket-takeoff fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold text-body mb-1">No releases in this view</div><div class="small">Create a release to group approved changes, run go/no-go checks and record deployment outcomes.</div></div></div>`;
  };
  renderList();

  shell.contentEl.addEventListener('click', async (event) => {
    const tab = event.target.closest('[data-release-tab]');
    if (tab) {
      activeTab = tab.dataset.releaseTab;
      shell.contentEl.querySelectorAll('[data-release-tab]').forEach((button) => {
        const selected = button.dataset.releaseTab === activeTab;
        button.classList.toggle('active', selected);
        button.setAttribute('aria-selected', selected ? 'true' : 'false');
      });
      renderList();
      return;
    }
    const editButton = event.target.closest('[data-release-edit]');
    if (editButton) {
      event.preventDefault();
      try {
        const release = await dataSource.getRelease(editButton.dataset.releaseEdit);
        const saved = await openReleaseEditor(release);
        if (saved) {
          toast(`Release “${saved.name}” saved.`, { type: 'success', title: 'Release saved' });
          await renderReleasesPage(navCtx);
        }
      } catch (error) {
        toast(error.message || 'Unable to save the release.', { type: 'danger', title: 'Save failed' });
      }
    }
  });

  shell.actionsEl?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="new-release"]');
    if (!button) return;
    try {
      const created = await openReleaseEditor(null);
      if (created) {
        toast(`${created.reference} created as planned.`, { type: 'success', title: 'Release created' });
        window.location.hash = `#/releases/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || 'Unable to create the release.', { type: 'danger', title: 'Create failed' });
    }
  });
}
