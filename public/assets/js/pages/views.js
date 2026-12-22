/**
 * Saved cross-entity views ("search profiles"): watch unassigned incidents in
 * several support queues, changes awaiting approval, new requests and more in
 * one grouped page. Shared/private views; tenant shared default and per-user
 * default selection.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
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
import { renderEmptyState, renderAlert, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

const ENTITY_OPTIONS = [
  ['tickets', 'Incidents'], ['changes', 'Changes'], ['problems', 'Problems'],
  ['service_requests', 'Service requests'], ['knowledge', 'Knowledge'], ['assets', 'Configuration items'],
];
const PRESETS = {
  tickets: [['', 'pages.views.presetAnyStatus'], ['open', 'pages.views.presetOpen'], ['unassigned', 'pages.views.presetOpenUnassigned'], ['new', 'pages.views.presetNew'], ['assigned', 'pages.views.presetAssigned'], ['in_progress', 'pages.views.presetInProgress'], ['on_hold', 'pages.views.presetOnHold'], ['resolved', 'pages.views.presetResolved'], ['closed', 'pages.views.presetClosed']],
  changes: [['', 'pages.views.presetAnyStatus'], ['awaiting_approval', 'pages.views.presetAwaitingApproval'], ['open', 'pages.views.presetOpenNotPast'], ['upcoming', 'pages.views.presetUpcoming'], ['in_progress', 'pages.views.presetInProgress'], ['past', 'pages.views.presetPast'], ['draft', 'pages.views.presetDraft']],
  problems: [['', 'pages.views.presetAnyStatus'], ['open', 'pages.views.presetOpen'], ['known_error', 'pages.views.presetKnownError'], ['past', 'pages.views.presetPast'], ['identified', 'pages.views.presetIdentified'], ['investigating', 'pages.views.presetInvestigating']],
  service_requests: [['', 'pages.views.presetAnyStatus'], ['awaiting_approval', 'pages.views.presetAwaitingApproval'], ['open', 'pages.views.presetOpen'], ['in_progress', 'pages.views.presetInProgress'], ['past', 'pages.views.presetFulfilledRejectedCancelled'], ['fulfilled', 'pages.views.presetFulfilled']],
  knowledge: [['', 'pages.views.presetAnyStatus'], ['open', 'pages.views.presetDraftInReview'], ['published', 'pages.views.presetPublished'], ['draft', 'pages.views.presetDraft']],
  assets: [['', 'pages.views.presetAny'], ['active', 'pages.views.presetActive'], ['server', 'pages.views.presetServers'], ['switch', 'pages.views.presetSwitches'], ['service', 'pages.views.presetServices'], ['software', 'pages.views.presetSoftware'], ['database', 'pages.views.presetDatabases']],
};
function presetOptions(entity, selected = '') {
  return (PRESETS[entity] || [['', 'pages.views.presetAny']]).map(([value, labelKey]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(t(labelKey))}</option>`).join('');
}

function rowMetaText(row) {
  if (row.entity === 'tickets') return [row.category ? metaLabel('categories', row.category, row.category) : '', row.requesterName].filter(Boolean).join(' - ');
  if (row.entity === 'changes') return metaLabel('changeTypes', row.type, row.type || '');
  if (row.entity === 'problems') return row.category ? metaLabel('problemCategories', row.category, row.category) : '';
  if (row.entity === 'service_requests') return [row.catalogueItemName || (row.catalogItem ? metaLabel('serviceCatalog', row.catalogItem, row.catalogItem) : ''), row.requesterName].filter(Boolean).join(' - ');
  if (row.entity === 'knowledge') return row.summary || '';
  if (row.entity === 'assets') return [row.type ? metaLabel('assetTypes', row.type, row.type) : '', row.environment ? metaLabel('environments', row.environment, row.environment) : ''].filter(Boolean).join(' - ');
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
  const canManage = canOperation('saved_view', 'create', null, { capabilityFallback: ['app:tiny_tickets:views.manage'] });
  const shell = renderShell({
    path: '/views', title: t('pages.views.title'), subtitle: t('pages.views.subtitle'),
    actionsHtml: '', contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2"></span>${escapeHtml(t('pages.views.loading'))}</div></div>`,
  });
  let overview = { views: [], defaultViewId: null, sharedDefaultViewId: null };
  let activeId = navCtx.query?.view || '';
  let results = null;

  function filterSummary(section) {
    const f = section.filters || {};
    const parts = [];
    if (f.preset) {
      const presetEntry = (PRESETS[section.entity] || []).find(([v]) => v === f.preset);
      parts.push(presetEntry ? t(presetEntry[1]) : f.preset);
    }
    if (f.search) parts.push(`"${f.search}"`);
    if (f.unassigned) parts.push(t('pages.views.filterUnassigned'));
    if (f.assignedToMe) parts.push(t('pages.views.filterAssignedToMe'));
    if (f.openedByMe) parts.push(section.entity === 'knowledge' ? t('pages.views.filterAuthoredByMe') : t('pages.views.filterOpenedByMe'));
    if (Array.isArray(f.groupIds) && f.groupIds.length) {
      const names = f.groupIds.map((id) => (store.state.meta?.groups || []).find((g) => g.id === id)?.name || id);
      parts.push(t('pages.views.filterGroups', { names: names.join(', ') }));
    }
    return parts.join(' - ') || t('pages.views.noExtraFilters');
  }

  function render() {
    const views = overview.views || [];
    if (activeId && !views.some((v) => v.id === activeId)) activeId = '';
    if (!activeId) activeId = overview.defaultViewId || views[0]?.id || '';
    const sidebar = views.length ? views.map((v) => `
      <button type="button" class="tt-view-item${v.id === activeId ? ' active' : ''}" data-view-id="${escapeHtml(v.id)}">
        <span class="tt-view-item-top"><i class="bi ${escapeHtml(v.icon || 'bi-collection')}" aria-hidden="true"></i><span class="fw-semibold">${escapeHtml(v.name)}</span></span>
        <span class="tt-view-item-meta">${v.visibility === 'shared' ? badge(t('pages.views.visibilityShared'), 'info', 'bi-people') : badge(t('pages.views.visibilityPrivate'), 'secondary', 'bi-lock')}${v.isEffectiveDefault ? ' ' + badge(t('pages.views.badgeDefault'), 'success', 'bi-pin-angle-fill') : ''}</span>
      </button>`).join('') : `<div class="small text-body-secondary p-2">${escapeHtml(t('pages.views.noViews'))}</div>`;
    let main = '';
    if (!views.length) {
      main = renderEmptyState({ icon: "bi-collection", contentHtml: `<div class="fw-semibold mb-1">${escapeHtml(t('pages.views.noSavedViewsTitle'))}</div><div class="small text-body-secondary mb-3">${escapeHtml(t('pages.views.noSavedViewsMessage'))}</div>${canManage ? `<button type="button" class="btn btn-primary" data-action="new-view"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.views.newView'))}</button>` : ''}`, className: 'py-2' });
    } else {
      const active = views.find((v) => v.id === activeId);
      const sectionHtml = results?.sections?.length ? results.sections.map((s) => `
        <section class="tt-card mb-3" data-view-section="${escapeHtml(s.entity)}">
          ${renderCardHead({ titleHtml: `${escapeHtml(s.label || (ENTITY_OPTIONS.find(([value]) => value === s.entity) || [s.entity, s.entity])[1])} ${badge(String(s.total), 'secondary')}`, subtitleHtml: `${escapeHtml(filterSummary(s))}` })}
          <div class="tt-card-body pt-1">
            ${s.error ? renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(s.error)}` }) : s.rows.length ? `<div class="tt-report-list">${s.rows.map((r) => `<a class="tt-report-item" href="${escapeHtml(r.url)}"><span class="tt-report-item-main"><strong>${escapeHtml(r.reference || '')}</strong> - ${escapeHtml(r.title || '')} <span class="text-body-secondary">${escapeHtml(rowMetaText(r))}</span></span><span class="d-flex gap-1">${rowBadgesHtml(r)}</span></a>`).join('')}</div>${s.total > s.rows.length ? `<div class="small text-body-secondary mt-2">${escapeHtml(t('pages.views.showingFirst', { shown: s.rows.length, total: s.total }))}</div>` : ''}` : `<div class="small text-body-secondary">${escapeHtml(t('pages.views.sectionEmpty'))}</div>`}
          </div>
        </section>`).join('') : `<div class="tt-card"><div class="tt-card-body py-4 text-center text-body-secondary">${escapeHtml(t('pages.views.loadingView'))}</div></div>`;
      main = `
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
          <div><h2 class="h5 fw-bold mb-1">${escapeHtml(active.name)} ${active.isSharedDefault ? badge(t('pages.views.sharedDefaultBadge'), 'success', 'bi-pin-angle-fill') : ''}</h2><div class="small text-body-secondary">${escapeHtml(active.description || '')}</div></div>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-sm ${active.isPersonalDefault ? 'btn-success' : 'btn-outline-secondary'}" data-action="set-default" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-pin-angle me-1"></i>${escapeHtml(active.isPersonalDefault ? t('pages.views.myDefault') : t('pages.views.setAsMyDefault'))}</button>
            ${canOperation('saved_view', 'update', active, { capabilityFallback: ['app:tiny_tickets:views.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-view" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-pencil me-1"></i>${escapeHtml(t('pages.views.editButton'))}</button>` : ''}
            ${canOperation('saved_view', 'delete', active, { capabilityFallback: ['app:tiny_tickets:views.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-view" data-view-id="${escapeHtml(active.id)}"><i class="bi bi-trash"></i></button>` : ''}
          </div>
        </div>
        ${sectionHtml}`;
    }
    shell.actionsEl.innerHTML = canManage ? `<button type="button" class="btn btn-primary" data-action="new-view"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.views.newView'))}</button>` : '';
    shell.contentEl.innerHTML = `<div class="tt-views-layout"><aside class="tt-card tt-views-sidebar">${renderCardHead({ titleHtml: `<i class="bi bi-collection"></i>${escapeHtml(t('pages.views.savedViewsTitle'))}` })}<div class="tt-card-body pt-1 d-flex flex-column gap-2">${sidebar}</div></aside><div class="tt-views-main">${main}</div></div>`;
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
    } catch (error) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.views.unableLoad')); }
  }

  function sectionRowHtml(section = { entity: 'tickets', filters: {} }) {
    const entity = section.entity || 'tickets';
    const f = section.filters || {};
    const groups = store.state.meta?.groups || [];
    return `<div class="tt-card mb-2" data-view-section-row>
      <div class="tt-card-body">
        <div class="row g-2 align-items-end">
          <div class="col-md-3"><label class="form-label tt-label">${escapeHtml(t('pages.views.fieldArtifactType'))}</label><select class="form-select form-select-sm" data-vs-entity>${ENTITY_OPTIONS.map(([v, l]) => `<option value="${v}"${v === entity ? ' selected' : ''}>${l}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label tt-label">${escapeHtml(t('pages.views.fieldStatusPreset'))}</label><select class="form-select form-select-sm" data-vs-preset>${presetOptions(entity, f.preset || '')}</select></div>
          <div class="col-md-3"><label class="form-label tt-label">${escapeHtml(t('pages.views.fieldKeyword'))}</label><input class="form-control form-control-sm" data-vs-search placeholder="${escapeHtml(t('pages.views.keywordPlaceholder'))}" value="${escapeHtml(f.search || '')}"></div>
          <div class="col-md-2"><label class="form-label tt-label">${escapeHtml(t('pages.views.fieldSectionLabel'))}</label><input class="form-control form-control-sm" data-vs-label value="${escapeHtml(section.label || '')}"></div>
          <div class="col-md-1 d-grid"><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-vs-remove title="${escapeHtml(t('pages.views.removeSectionTitle'))}"><i class="bi bi-x-lg"></i></button></div>
        </div>
        <div class="d-flex flex-wrap gap-3 align-items-center mt-2 small">
          <span class="text-body-secondary">${escapeHtml(t('pages.views.supportGroupsHelp'))}</span>
          ${groups.map((g) => `<label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-group value="${escapeHtml(g.id)}"${(f.groupIds || []).includes(g.id) ? ' checked' : ''}>${escapeHtml(g.name)}</label>`).join('') || `<span class="text-body-secondary">${escapeHtml(t('pages.views.noGroups'))}</span>`}
        </div>
        <div class="d-flex flex-wrap gap-3 mt-2 small">
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="unassigned"${f.unassigned ? ' checked' : ''}>${escapeHtml(t('pages.views.flagUnassignedOnly'))}</label>
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="assignedToMe"${f.assignedToMe ? ' checked' : ''}>${escapeHtml(t('pages.views.filterAssignedToMe'))}</label>
          <label class="form-check-inline mb-0"><input class="form-check-input me-1" type="checkbox" data-vs-flag="openedByMe"${f.openedByMe ? ' checked' : ''}>${escapeHtml(t('pages.views.flagOpenedByMe'))}</label>
        </div>
      </div>
    </div>`;
  }

  function openEditor(view = null) {
    const isEdit = Boolean(view);
    const canShared = canManage;
    const modal = openModal({
      title: isEdit ? t('pages.views.editViewTitle', { name: view.name }) : t('pages.views.newView'), size: 'modal-xl', scrollable: true,
      bodyHtml: `
        <div class="row g-3 mb-3">
          <div class="col-md-6"><label class="form-label tt-label" for="view-name">${escapeHtml(t('pages.views.fieldName'))}</label><input class="form-control" id="view-name" value="${escapeHtml(view?.name || '')}" placeholder="${escapeHtml(t('pages.views.namePlaceholder'))}"></div>
          <div class="col-md-3"><label class="form-label tt-label" for="view-visibility">${escapeHtml(t('pages.views.fieldVisibility'))}</label><select class="form-select" id="view-visibility"><option value="shared"${view?.visibility !== 'private' ? ' selected' : ''}>${escapeHtml(t('pages.views.visibilitySharedOption'))}</option><option value="private"${view?.visibility === 'private' ? ' selected' : ''}>${escapeHtml(t('pages.views.visibilityPrivateOption'))}</option></select></div>
          <div class="col-md-3"><label class="form-label tt-label" for="view-icon">${escapeHtml(t('pages.views.fieldIcon'))}</label><input class="form-control" id="view-icon" value="${escapeHtml(view?.icon || 'bi-collection')}"></div>
          <div class="col-12"><label class="form-label tt-label" for="view-description">${escapeHtml(t('pages.views.fieldDescription'))}</label><input class="form-control" id="view-description" value="${escapeHtml(view?.description || '')}" placeholder="${escapeHtml(t('pages.views.descriptionPlaceholder'))}"></div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="view-shared-default"${view?.isDefault && view?.visibility !== 'private' ? ' checked' : ''}><label class="form-check-label" for="view-shared-default">${escapeHtml(t('pages.views.sharedDefaultLabel'))}</label></div></div>
        </div>
        <div class="d-flex align-items-center justify-content-between mb-2"><h3 class="h6 fw-bold mb-0">${escapeHtml(t('pages.views.sectionsHeading'))}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-add-section><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.views.addSection'))}</button></div>
        <div data-sections>${(view?.sections?.length ? view.sections : [{ entity: 'tickets', filters: { preset: 'open' } }]).map(sectionRowHtml).join('')}</div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.views.cancel'))}</button><button type="button" class="btn btn-primary" data-save-view><i class="bi bi-check2 me-1"></i>${escapeHtml(t('pages.views.saveView'))}</button>`,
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
        toast(t('pages.views.savedToast', { name: saved.name }), { type: 'success', title: t('pages.views.savedTitle') });
        await load(saved.id || '');
      } catch (error) {
        toast(error.message || t('pages.views.saveFailedMessage'), { type: 'danger', title: t('pages.views.saveFailedTitle') });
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
      const ok = await confirmDialog({ title: t('pages.views.deleteConfirmTitle', { name: view.name }), message: t('pages.views.deleteConfirmMessage'), confirmLabel: t('pages.views.deleteConfirmLabel'), variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try { await dataSource.deleteView(view.id); toast(t('pages.views.deletedToast', { name: view.name }), { type: 'success' }); await load(''); } catch (error) { toast(error.message || t('pages.views.deleteFailedMessage'), { type: 'danger' }); }
      return;
    }
    if (action === 'set-default') {
      try { await dataSource.setDefaultView(view.id, !view.isPersonalDefault); toast(view.isPersonalDefault ? t('pages.views.personalDefaultCleared') : t('pages.views.defaultSetToast', { name: view.name }), { type: 'success' }); await load(view.id); } catch (error) { toast(error.message || t('pages.views.defaultFailedMessage'), { type: 'danger' }); }
    }
  });

  await load();
}
