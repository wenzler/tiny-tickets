/**
 * Saved cross-entity views ("search profiles"): watch unassigned incidents in
 * several support queues, changes awaiting approval, new requests and more in
 * one grouped page. Shared/private views; tenant shared default and per-user
 * default selection.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { metaLabel } from '../ui/meta.js';
import { renderDecoration } from '../ui/decoration.js';
import { incidentStatusBadge, incidentPriorityBadge } from '../ui/decorators/incidents.js';
import { changeStatusBadge, changeRiskBadge } from '../ui/decorators/changes.js';
import { problemStatusBadge } from '../ui/decorators/problems.js';
import { serviceRequestStatusBadge } from '../ui/decorators/service-requests.js';
import { knowledgeStatusBadge } from '../ui/decorators/knowledge.js';
import { assetLifecycleBadge, assetCriticalityBadge } from '../ui/decorators/assets.js';
import { renderEmptyState, renderAlert } from '../ui/components.js';

const ENTITY_OPTIONS = [
  ['tickets', 'Incidents'], ['changes', 'Changes'], ['problems', 'Problems'],
  ['service_requests', 'Service requests'], ['knowledge', 'Knowledge'], ['assets', 'Configuration items'],
];
const PRESETS = {
  tickets: [['', 'Any status'], ['open', 'Open'], ['unassigned', 'Open & unassigned'], ['new', 'New'], ['assigned', 'Assigned'], ['in_progress', 'In progress'], ['on_hold', 'On hold'], ['resolved', 'Resolved'], ['closed', 'Closed']],
  changes: [['', 'Any status'], ['awaiting_approval', 'Awaiting approval'], ['open', 'Open / not past'], ['upcoming', 'Upcoming'], ['in_progress', 'In progress'], ['past', 'Past'], ['draft', 'Draft']],
  problems: [['', 'Any status'], ['open', 'Open'], ['known_error', 'Known error'], ['past', 'Past'], ['identified', 'Identified'], ['investigating', 'Investigating']],
  service_requests: [['', 'Any status'], ['awaiting_approval', 'Awaiting approval'], ['open', 'Open'], ['in_progress', 'In progress'], ['past', 'Fulfilled / rejected / cancelled'], ['fulfilled', 'Fulfilled']],
  knowledge: [['', 'Any status'], ['open', 'Draft / in review'], ['published', 'Published'], ['draft', 'Draft']],
  assets: [['', 'Any'], ['active', 'Active'], ['server', 'Servers'], ['switch', 'Switches'], ['service', 'Services'], ['software', 'Software'], ['database', 'Databases']],
};
function presetOptions(entity, selected = '') {
  return (PRESETS[entity] || [['', 'Any']]).map(([value, label]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('');
}

function rowMetaText(row) {
  if (row.entity === 'tickets') return [row.category ? metaLabel('categories', row.category, row.category) : '', row.requesterName].filter(Boolean).join(' · ');
  if (row.entity === 'changes') return metaLabel('changeTypes', row.type, row.type || '');
  if (row.entity === 'problems') return row.category ? metaLabel('problemCategories', row.category, row.category) : '';
  if (row.entity === 'service_requests') return [row.catalogueItemName || (row.catalogItem ? metaLabel('serviceCatalog', row.catalogItem, row.catalogItem) : ''), row.requesterName].filter(Boolean).join(' · ');
  if (row.entity === 'knowledge') return row.summary || '';
  if (row.entity === 'assets') return [row.type ? metaLabel('assetTypes', row.type, row.type) : '', row.environment ? metaLabel('environments', row.environment, row.environment) : ''].filter(Boolean).join(' · ');
  return '';
}

function rowBadgesHtml(row) {
  const entity = row.entity;
  const status = entity === 'tickets' ? incidentStatusBadge(row)
    : entity === 'changes' ? changeStatusBadge(row)
      : entity === 'problems' ? problemStatusBadge(row)
        : entity === 'service_requests' ? serviceRequestStatusBadge(row.status)
          : entity === 'knowledge' ? knowledgeStatusBadge(row.status)
            : entity === 'assets' ? assetLifecycleBadge(row)
              : null;
  const priority = entity === 'tickets' ? incidentPriorityBadge(row)
    : entity === 'changes' ? changeRiskBadge(row)
      : entity === 'problems' ? incidentPriorityBadge(row)
        : entity === 'service_requests' ? incidentPriorityBadge(row)
          : entity === 'assets' ? assetCriticalityBadge(row)
            : null;
  return `${status ? renderDecoration(status) : ''}${priority ? renderDecoration(priority) : ''}`;
}

export async function renderViewsPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:views.manage') || store.isMasterAdmin();
  const shell = renderShell({
    path: '/views', title: 'Views', subtitle: 'Saved cross-entity search profiles: combine incidents, changes, requests, problems, knowledge and CIs across support groups.',
    actionsHtml: '', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2"></span>Loading views…</div></div>',
  });
  let overview = { views: [], defaultViewId: null, sharedDefaultViewId: null };
  let activeId = navCtx.query?.view || '';
  let results = null;

  function filterSummary(section) {
    const f = section.filters || {};
    const parts = [];
    if (f.preset) parts.push((PRESETS[section.entity] || []).find(([v]) => v === f.preset)?.[1] || f.preset);
    if (f.search) parts.push(`“${f.search}”`);
    if (f.unassigned) parts.push('Unassigned');
    if (f.assignedToMe) parts.push('Assigned to me');
    if (f.openedByMe) parts.push(section.entity === 'knowledge' ? 'Authored by me' : 'Opened by me');
    if (Array.isArray(f.groupIds) && f.groupIds.length) {
      const names = f.groupIds.map((id) => (store.state.meta?.groups || []).find((g) => g.id === id)?.name || id);
      parts.push(`Groups: ${names.join(', ')}`);
    }
    return parts.join(' · ') || 'No extra filters';
  }

  function render() {
    const views = overview.views || [];
    if (activeId && !views.some((v) => v.id === activeId)) activeId = '';
    if (!activeId) activeId = overview.defaultViewId || views[0]?.id || '';
    const sidebar = views.length ? views.map((v) => `
      <button type="button" class="tt-view-item${v.id === activeId ? ' active' : ''}" data-view-id="${escapeHtml(v.id)}">
        <span class="tt-view-item-top"><i class="bi ${escapeHtml(v.icon || 'bi-collection')}" aria-hidden="true"></i><span class="fw-semibold">${escapeHtml(v.name)}</span></span>
        <span class="tt-view-item-meta">${v.visibility === 'shared' ? badge('Shared', 'info', 'bi-people') : badge('Private', 'secondary', 'bi-lock')}${v.isEffectiveDefault ? ' ' + badge('Default', 'success', 'bi-pin-angle-fill') : ''}</span>
      </button>`).join('') : '<div class="small text-body-secondary p-2">No views yet.</div>';
    let main = '';
    if (!views.length) {
      main = renderEmptyState({ icon: "bi-collection", contentHtml: "<div class=\"fw-semibold mb-1\">No saved views</div><div class=\"small text-body-secondary mb-3\">Create a view that combines unassigned incidents across support groups, changes awaiting approval and more.</div>${canManage ? '<button type=\"button\" class=\"btn btn-primary\" data-action=\"new-view\"><i class=\"bi bi-plus-lg me-1\"></i>New view</button>' : ''}", className: 'py-2' });
    } else {
      const active = views.find((v) => v.id === activeId);
      const sectionHtml = results?.sections?.length ? results.sections.map((s) => `
        <section class="tt-card mb-3" data-view-section="${escapeHtml(s.entity)}">
          <div class="tt-card-head"><div><h2 class="tt-card-title">${escapeHtml(s.label || (ENTITY_OPTIONS.find(([value]) => value === s.entity) || [s.entity, s.entity])[1])} ${badge(String(s.total), 'secondary')}</h2><p class="tt-card-subtitle">${escapeHtml(filterSummary(s))}</p></div></div>
          <div class="tt-card-body pt-1">
            ${s.error ? renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(s.error)}` }) : s.rows.length ? `<div class="tt-report-list">${s.rows.map((r) => `<a class="tt-report-item" href="${escapeHtml(r.url)}"><span class="tt-report-item-main"><strong>${escapeHtml(r.reference || '')}</strong> · ${escapeHtml(r.title || '')} <span class="text-body-secondary">${escapeHtml(rowMetaText(r))}</span></span><span class="d-flex gap-1">${rowBadgesHtml(r)}</span></a>`).join('')}</div>${s.total > s.rows.length ? `<div class="small text-body-secondary mt-2">Showing first ${s.rows.length} of ${s.total}.</div>` : ''}` : '<div class="small text-body-secondary">Nothing matches this section right now.</div>'}
          </div>
        </section>`).join('') : '<div class="tt-card"><div class="tt-card-body py-4 text-center text-body-secondary">Loading view…</div></div>';
      main = `
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
          <div><h2 class="h5 fw-bold mb-1">${escapeHtml(active.name)} ${active.isSharedDefault ? badge('Shared default', 'success', 'bi-pin-angle-fill') : ''}</h2><div class="small text-body-secondary">${escapeHtml(active.description || '')}</div></div>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-sm ${active.isPersonalDefault ? 'btn-success' : 'btn-outline-secondary'}" data-action="set-default" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-pin-angle me-1"></i>${active.isPersonalDefault ? 'My default' : 'Set as my default'}</button>
            ${active.canEdit ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-view" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
            ${active.canDelete ? `<button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-view" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-trash"></i></button>` : ''}
          </div>
        </div>
        ${sectionHtml}`;
    }
    shell.actionsEl.innerHTML = canManage ? '<button type="button" class="btn btn-primary" data-action="new-view"><i class="bi bi-plus-lg me-1"></i>New view</button>' : '';
    shell.contentEl.innerHTML = `<div class="tt-views-layout"><aside class="tt-card tt-views-sidebar"><div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-collection"></i>Saved views</h2></div><div class="tt-card-body pt-1 d-flex flex-column gap-2">${sidebar}</div></aside><div class="tt-views-main">${main}</div></div>`;
  }

  async function load(selectId = '') {
    try {
      overview = await dataSource.listViews();
      if (selectId) activeId = selectId;
      if (!activeId) activeId = overview.defaultViewId || overview.views?.[0]?.id || '';
      if (activeId) {
        try { results = await dataSource.getViewResults(activeId); } catch (error) { results = null; }
      } else results = null;
      if (navCtx.isCurrent()) render();
    } catch (error) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load views'); }
  }

  function sectionRowHtml(section = { entity: 'tickets', filters: {} }) {
    const entity = section.entity || 'tickets';
    const f = section.filters || {};
    const groups = store.state.meta?.groups || [];
    return `<div class="tt-card mb-2" data-view-section-row>
      <div class="tt-card-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-3"><label class="form-label tt-label">Artifact type</label><select class="form-select form-select-sm" data-vs-entity>${ENTITY_OPTIONS.map(([v, l]) => `<option value="${v}"${v === entity ? ' selected' : ''}>${l}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label tt-label">Status preset</label><select class="form-select form-select-sm" data-vs-preset>${presetOptions(entity, f.preset || '')}</select></div>
          <div class="col-md-3"><label class="form-label tt-label">Keyword</label><input class="form-control form-control-sm" data-vs-search placeholder="Title / description contains…" value="${escapeHtml(f.search || '')}"></div>
          <div class="col-md-2"><label class="form-label tt-label">Section label</label><input class="form-control form-control-sm" data-vs-label value="${escapeHtml(section.label || '')}"></div>
          <div class="col-md-1 d-grid"><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-vs-remove title="Remove section"><i class="bi bi-x-lg"></i></button></div>
        </div>
        <div class="d-flex flex-wrap gap-3 align-items-center mt-2 small">
          <span class="text-body-secondary">Support groups (any selected; none = all):</span>
          ${groups.map((g) => `<label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-group value="${escapeHtml(g.id)}"${(f.groupIds || []).includes(g.id) ? ' checked' : ''}>${escapeHtml(g.name)}</label>`).join('') || '<span class="text-body-secondary">No groups</span>'}
        </div>
        <div class="d-flex flex-wrap gap-3 mt-2 small">
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="unassigned"${f.unassigned ? ' checked' : ''}>Unassigned only</label>
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="assignedToMe"${f.assignedToMe ? ' checked' : ''}>Assigned to me</label>
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="openedByMe"${f.openedByMe ? ' checked' : ''}>Opened / owned by me</label>
        </div>
      </div>
    </div>`;
  }

  function openEditor(view = null) {
    const isEdit = Boolean(view);
    const canShared = canManage;
    const modal = openModal({
      title: isEdit ? `Edit ${view.name}` : 'New view', size: 'modal-xl', scrollable: true,
      bodyHtml: `
        <div class="row g-3 mb-3">
          <div class="col-md-6"><label class="form-label tt-label" for="view-name">Name</label><input class="form-control" id="view-name" value="${escapeHtml(view?.name || '')}" placeholder="e.g. Service Desk watchlist"></div>
          <div class="col-md-3"><label class="form-label tt-label" for="view-visibility">Visibility</label><select class="form-select" id="view-visibility"><option value="shared"${view?.visibility !== 'private' ? ' selected' : ''}>Shared with everyone</option><option value="private"${view?.visibility === 'private' ? ' selected' : ''}>Private to me</option></select></div>
          <div class="col-md-3"><label class="form-label tt-label" for="view-icon">Icon (bootstrap-icons)</label><input class="form-control" id="view-icon" value="${escapeHtml(view?.icon || 'bi-collection')}"></div>
          <div class="col-12"><label class="form-label tt-label" for="view-description">Description</label><input class="form-control" id="view-description" value="${escapeHtml(view?.description || '')}" placeholder="What does this view watch?"></div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="view-shared-default"${view?.isDefault && view?.visibility !== 'private' ? ' checked' : ''}><label class="form-check-label" for="view-shared-default">Make this the shared default view for the tenant</label></div></div>
        </div>
        <div class="d-flex align-items-center justify-content-between mb-2"><h3 class="h6 fw-bold mb-0">Sections</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-add-section><i class="bi bi-plus-lg me-1"></i>Add section</button></div>
        <div data-sections>${(view?.sections?.length ? view.sections : [{ entity: 'tickets', filters: { preset: 'open' } }]).map(sectionRowHtml).join('')}</div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-view><i class="bi bi-check2 me-1"></i>Save view</button>',
    });
    modal.el.addEventListener('change', (event) => {
      const entitySel = event.target.closest('[data-vs-entity]');
      if (entitySel) {
        const row = entitySel.closest('[data-view-section-row]');
        row.querySelector('[data-vs-preset]').innerHTML = presetOptions(entitySel.value);
      }
    });
    modal.el.addEventListener('click', async (event) => {
      if (event.target.closest('[data-add-section]')) {
        modal.el.querySelector('[data-sections]').insertAdjacentHTML('beforeend', sectionRowHtml({ entity: 'tickets', filters: {} }));
        return;
      }
      const remove = event.target.closest('[data-vs-remove]');
      if (remove) { remove.closest('[data-view-section-row]')?.remove(); return; }
      const save = event.target.closest('[data-save-view]');
      if (!save) return;
      const sections = Array.from(modal.el.querySelectorAll('[data-view-section-row]')).map((row) => {
        const filters = {};
        const preset = row.querySelector('[data-vs-preset]').value;
        if (preset) filters.preset = preset;
        const search = row.querySelector('[data-vs-search]').value.trim();
        if (search) filters.search = search;
        const groupIds = Array.from(row.querySelectorAll('[data-vs-group]:checked')).map((c) => c.value);
        if (groupIds.length) filters.groupIds = groupIds;
        row.querySelectorAll('[data-vs-flag]:checked').forEach((c) => { filters[c.dataset.vsFlag] = true; });
        return { entity: row.querySelector('[data-vs-entity]').value, label: row.querySelector('[data-vs-label]').value.trim(), filters };
      });
      const visibility = modal.el.querySelector('#view-visibility').value;
      const payload = {
        name: modal.el.querySelector('#view-name').value.trim(),
        description: modal.el.querySelector('#view-description').value.trim(),
        icon: modal.el.querySelector('#view-icon').value.trim() || 'bi-collection',
        visibility,
        isDefault: visibility === 'shared' && modal.el.querySelector('#view-shared-default').checked,
        sections,
      };
      save.disabled = true;
      try {
        const saved = isEdit ? await dataSource.updateView(view.id, payload) : await dataSource.createView(payload);
        modal.hide();
        toast(`View “${saved.name}” saved.`, { type: 'success', title: 'View saved' });
        await load(saved.id || '');
      } catch (error) {
        toast(error.message || 'Unable to save view.', { type: 'danger', title: 'Save failed' });
        save.disabled = false;
      }
    });
    modal.show();
  }

  shell.app.addEventListener('click', async (event) => {
    const viewBtn = event.target.closest('[data-view-id]');
    if (viewBtn && !viewBtn.closest('.tt-views-main')) {
      activeId = viewBtn.dataset.viewId;
      results = null; render();
      try { results = await dataSource.getViewResults(activeId); } catch (error) { results = null; }
      if (navCtx.isCurrent()) render();
      return;
    }
    const actionBtn = event.target.closest('[data-action]');
    if (!actionBtn) return;
    const action = actionBtn.dataset.action;
    if (action === 'new-view') { openEditor(null); return; }
    const view = (overview.views || []).find((v) => v.id === (actionBtn.dataset.viewId || activeId));
    if (!view) return;
    if (action === 'edit-view') { openEditor(view); return; }
    if (action === 'delete-view') {
      const ok = await confirmDialog({ title: `Delete “${view.name}”?`, message: 'This removes the saved view for everyone who can see it. Records are not changed.', confirmLabel: 'Delete view', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try { await dataSource.deleteView(view.id); toast(`View “${view.name}” deleted.`, { type: 'success' }); await load(''); } catch (error) { toast(error.message || 'Unable to delete view.', { type: 'danger' }); }
      return;
    }
    if (action === 'set-default') {
      try { await dataSource.setDefaultView(view.id, !view.isPersonalDefault); toast(view.isPersonalDefault ? 'Personal default cleared.' : `“${view.name}” is now your default view.`, { type: 'success' }); await load(view.id); } catch (error) { toast(error.message || 'Unable to update default view.', { type: 'danger' }); }
    }
  });

  await load();
}
