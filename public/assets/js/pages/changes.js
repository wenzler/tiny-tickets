/**
 * Change overview: current, upcoming and past changes.
 *
 * Change roles (app:tiny_tickets:changes.viewAll) get the full overview and can create changes.
 * Everyone else gets a basic read-only overview limited to approved / past
 * changes affecting configuration items they own.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { toChangeView } from '../transformers/view-models.js';
import { pageErrorHtml } from '../ui/page-error.js';

const TAB_META = {
  current: { label: 'Current', icon: 'bi-lightning-charge-fill', emptyIcon: 'bi-lightning-charge', emptyTitle: 'Nothing is being implemented right now', emptyText: 'Changes appear here while their implementation is in progress.' },
  upcoming: { label: 'Upcoming', icon: 'bi-calendar2-range', emptyIcon: 'bi-calendar2-plus', emptyTitle: 'No upcoming changes', emptyText: 'Draft, submitted and approved changes waiting for their window appear here.' },
  past: { label: 'Past', icon: 'bi-clock-history', emptyIcon: 'bi-archive', emptyTitle: 'No past changes', emptyText: 'Completed, failed, rejected and cancelled changes appear here.' },
};

function changeCard(vm, scope) {
  const full = scope === 'full';
  const href = `#/changes/${encodeURIComponent(vm.id)}`;
  const assets = Array.isArray(vm.assets) ? vm.assets : [];
  const collisionBadge = full && vm.hasCollisions
    ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill')
    : '';
  const freezeBadge = full && vm.hasFreezeConflict
    ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow')
    : '';
  const meta = [
    `<span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)}</span>`,
    full ? `<span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.createdByName || 'Unknown creator')}</span>` : '',
    `<span><i class="bi bi-speedometer2" aria-hidden="true"></i>Impact: ${escapeHtml(vm.impactShortLabel || '—')}</span>`,
  ].filter(Boolean).join('');

  return `
    <a class="tt-change-card" href="${href}">
      <div class="tt-change-card-top">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="tt-ticket-number">${escapeHtml(vm.reference)}</span>
          ${badge(vm.typeLabel, vm.typeColor, vm.typeIcon)}
          ${badge(vm.statusLabel, vm.statusColor, vm.statusIcon)}
          ${full ? badge(`Risk: ${vm.riskLabel}`, vm.riskColor, vm.riskIcon) : ''}
          ${collisionBadge}
          ${freezeBadge}
        </div>
        <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
      </div>
      <div class="tt-change-card-title">${escapeHtml(vm.title)}</div>
      <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
      <div class="tt-change-meta">${meta}</div>
      ${assets.length ? `<div class="tt-asset-chip-list mt-2">${assets.map((asset) => `<span class="tt-chip"><i class="bi ${escapeHtml(asset.typeIcon || 'bi-hdd-stack')}" aria-hidden="true"></i>${escapeHtml(asset.ciNumber)} · ${escapeHtml(asset.name)}</span>`).join('')}</div>` : ''}
      ${!full ? `<div class="tt-change-reason"><strong>Reason:</strong> ${escapeHtml(vm.reason || '—')}</div>` : ''}
    </a>`;
}

function statCard(tone, iconName, label, value, hint) {
  return `
    <div class="col-6 col-xl-3">
      <div class="tt-card tt-stat-card tt-stat-${tone}">
        <div class="tt-stat-top">
          <span class="tt-stat-label">${escapeHtml(label)}</span>
          <span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span>
        </div>
        <div class="tt-stat-value">${escapeHtml(String(value))}</div>
        <div class="tt-stat-hint">${escapeHtml(hint)}</div>
      </div>
    </div>`;
}

export async function renderChangesPage(navCtx) {
  const full = store.can('app:tiny_tickets:changes.viewAll');
  const shell = renderShell({
    path: '/changes',
    title: full ? 'Changes' : 'My CI changes',
    subtitle: full
      ? 'Current implementations, upcoming schedule and past outcomes — with approval and collision handling.'
      : 'Basic information about approved and past changes affecting the configuration items you own.',
    actionsHtml: full
      ? `${store.can('app:tiny_tickets:changes.manage') ? '<a class="btn btn-outline-secondary" href="#/change-templates"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Templates</a> ' : ''}<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Calendar</a> <a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>Releases</a> ${store.can('app:tiny_tickets:changes.manage') ? '<a class="btn btn-primary" href="#/changes/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New change</a>' : ''}`
      : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading changes…</div></div>`,
  });

  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  let data;
  try {
    data = await dataSource.listChanges(openedBy === 'me' ? { openedBy: 'me' } : {});
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load changes');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const scope = data.scope || (full ? 'full' : 'basic');
  const mapBucket = (items) => (items || []).map(toChangeView);
  const buckets = {
    current: mapBucket(data.current),
    upcoming: mapBucket(data.upcoming),
    past: mapBucket(data.past),
  };
  const counts = data.counts || { current: buckets.current.length, upcoming: buckets.upcoming.length, past: buckets.past.length };

  // Header may need the owner links once we know the scope from the server.
  if (scope === 'basic') {
    const actions = [];
    if ((data.ownedCiCount || 0) > 0 && !store.can('app:tiny_tickets:assets.view')) {
      actions.push('<a class="btn btn-outline-secondary" href="#/my-cis"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>My CIs</a>');
    }
    shell.setHeader({ actionsHtml: actions.join('') });
  }

  if (scope === 'basic' && (data.ownedCiCount || 0) === 0) {
    shell.contentEl.innerHTML = `
      <div class="tt-card">
        <div class="tt-card-body tt-error-page">
          <span class="tt-stat-icon mx-auto mb-3" style="--stat-color:#4f8cff;width:56px;height:56px;font-size:1.5rem;"><i class="bi bi-hdd-stack" aria-hidden="true"></i></span>
          <h2 class="h5 fw-bold mb-2">You do not own any configuration items yet</h2>
          <p class="text-body-secondary mb-0">CI owners receive basic information here about approved and past changes that affect their services, software or servers. Ask an asset manager to record you as the owner of a CI.</p>
        </div>
      </div>`;
    return;
  }

  const activeChanges = [...buckets.current, ...buckets.upcoming];
  const collisionCount = scope === 'full' ? activeChanges.filter((vm) => vm.hasCollisions).length : 0;
  let activeTab = counts.current > 0 ? 'current' : counts.upcoming > 0 ? 'upcoming' : counts.past > 0 ? 'past' : 'upcoming';
  if (!buckets[activeTab]) activeTab = 'upcoming';

  const statsHtml = scope === 'full'
    ? `<div class="row g-3 mb-4">
        ${statCard('warning', 'bi-lightning-charge', 'Current', counts.current, 'Being implemented now')}
        ${statCard('primary', 'bi-calendar2-range', 'Upcoming', counts.upcoming, 'Draft, submitted or approved')}
        ${statCard('success', 'bi-clock-history', 'Past', counts.past, 'Completed, failed, rejected, cancelled')}
        ${statCard(collisionCount > 0 ? 'danger' : 'primary', 'bi-exclamation-octagon', 'Collisions', collisionCount, collisionCount > 0 ? 'Active changes sharing CIs in overlapping windows' : 'No collisions in current or upcoming changes')}
      </div>`
    : `<div class="alert alert-info small d-flex gap-2 align-items-start mb-4" role="note">
        <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
        <div>You are seeing <strong>basic information only</strong>: changes that are approved, in progress, completed or failed and affect a CI you own. Implementation plans, risk assessments, approval notes, collisions and audit history are visible to change management roles. Only your own CIs are listed.</div>
      </div>`;

  shell.contentEl.innerHTML = `
    ${full ? `<div class="tt-filter-bar" role="search" aria-label="Filter changes">
      <div class="tt-filter">
        <label for="changes-opened-by">Opened by</label>
        <select class="form-select" id="changes-opened-by">
          <option value="">Anyone</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option>
        </select>
      </div>
    </div>` : ''}
    ${statsHtml}
    <div id="changes-board"></div>`;

  const board = shell.app.querySelector('#changes-board');

  const renderBoard = () => {
    const tabs = ['current', 'upcoming', 'past'].map((key) => `
      <button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-change-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}">
        <i class="bi ${TAB_META[key].icon}" aria-hidden="true"></i>${TAB_META[key].label}
        <span class="tt-change-tab-count">${escapeHtml(String(counts[key] ?? buckets[key].length))}</span>
      </button>`).join('');
    const items = buckets[activeTab] || [];
    const meta = TAB_META[activeTab];
    const emptyTitle = scope === 'basic' && activeTab === 'upcoming'
      ? 'No upcoming changes affect your CIs'
      : scope === 'basic' && activeTab === 'current'
        ? 'No changes are being implemented on your CIs'
        : meta.emptyTitle;
    const emptyText = scope === 'basic'
      ? 'Only approved, in-progress and past changes that affect configuration items you own appear here.'
      : meta.emptyText;
    board.innerHTML = `
      <div class="tt-change-tabs" role="tablist" aria-label="Change overview">${tabs}</div>
      <div class="tt-change-list" role="tabpanel">
        ${items.length
          ? items.map((vm) => changeCard(vm, scope)).join('')
          : `<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5">
               <i class="bi ${meta.emptyIcon} fs-1 d-block mb-2" aria-hidden="true"></i>
               <div class="fw-semibold text-body mb-1">${escapeHtml(emptyTitle)}</div>
               <div class="small">${escapeHtml(emptyText)}</div>
             </div></div>`}
      </div>`;
  };

  renderBoard();

  shell.contentEl.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-change-tab]');
    if (!tab) return;
    activeTab = tab.dataset.changeTab;
    renderBoard();
  });
  const openedEl = shell.app.querySelector('#changes-opened-by');
  if (openedEl) {
    openedEl.addEventListener('change', () => {
      window.location.hash = openedEl.value === 'me' ? '#/changes?openedBy=me' : '#/changes';
    });
  }
}
