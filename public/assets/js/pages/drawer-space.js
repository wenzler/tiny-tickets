/** Drawer space page: tree of folders/pages/files and document actions. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';
import {
  loadDrawerNavigation, openNewFolderModal, openUploadFileModal, openDrawerModal, parentOptionsHtml,
  openNodeAccessModal, effectiveAccessPreviewHtml, accessEventsHtml,
} from '../ui/drawer-common.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

function nodeAccessButton(node) {
  if (!['folder', 'page'].includes(node.type)) return '';
  return `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn ms-1" data-action="node-access" data-node-id="${escapeHtml(node.id)}" title="${escapeHtml(t('pages.drawerSpace.nodeAccessTitle'))}" aria-label="${escapeHtml(t('pages.drawerSpace.accessSettingsAria', { title: node.title || t('pages.drawerSpace.documentFallback') }))}"><i class="bi bi-shield-lock" aria-hidden="true"></i></button>`;
}

function nodeArchiveButton(node, canEdit = false) {
  if (!canEdit) return '';
  return `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn ms-1" data-action="archive-node" data-node-id="${escapeHtml(node.id)}" title="${escapeHtml(t('pages.drawerSpace.archiveNodeTitle'))}" aria-label="${escapeHtml(t('pages.drawerSpace.archiveNodeAria', { title: node.title || '' }))}"><i class="bi bi-archive" aria-hidden="true"></i></button>`;
}

function treeHtml(nodes, canManage = false, canEdit = false) {
  if (!nodes?.length) return '';
  return nodes.map((node) => {
    const id = encodeURIComponent(node.id);
    const overrideChip = node.hasAccessOverride ? ` ${renderChip({ title: t('pages.drawerSpace.nodeAccessTitle'), contentHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.restrictedSubtree'))}` })}` : '';
    const nodeCanManage = node.accessMap ? Boolean(node.accessMap.manage) : canManage;
    const nodeCanEdit = node.accessMap ? Boolean(node.accessMap.edit) : canEdit;
    if (node.type === 'folder') {
      return `<li class="tt-drawer-tree-folder" data-tree-node="${escapeHtml(node.id)}"><details open><summary><i class="bi bi-folder2" aria-hidden="true"></i><strong>${escapeHtml(node.title)}</strong>${node.restricted ? ` ${renderChip({ contentHtml: `<i class="bi bi-lock" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.restricted'))}` })}` : ''}${overrideChip}${nodeCanManage ? nodeAccessButton(node) : ''}${nodeArchiveButton(node, nodeCanEdit)}</summary><ul>${treeHtml(node.children || [], canManage, canEdit) || `<li class="small text-body-secondary">${escapeHtml(t('pages.drawerSpace.emptyFolder'))}</li>`}</ul></details></li>`;
    }
    const href = node.type === 'page' ? `#/drawer/pages/${id}` : `#/drawer/files/${id}`;
    const icon = node.type === 'page' ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down';
    return `<li data-tree-node="${escapeHtml(node.id)}"><a href="${href}" class="tt-drawer-tree-link"><i class="bi ${icon}" aria-hidden="true"></i>${escapeHtml(node.title)}</a>${node.restricted ? ` ${renderChip({ contentHtml: `<i class="bi bi-lock" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.restricted'))}` })}` : ''}${overrideChip}${nodeCanManage ? nodeAccessButton(node) : ''}${nodeArchiveButton(node, nodeCanEdit)}${(node.children || []).length ? `<ul>${treeHtml(node.children, canManage, canEdit)}</ul>` : ''}</li>`;
  }).join('');
}

function archivedNodesHtml(nodes, canEdit = false) {
  if (!nodes?.length) return '';
  const iconFor = (type) => type === 'folder' ? 'bi-folder2' : (type === 'page' ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down');
  return `<section class="tt-card mt-4" aria-labelledby="drawer-archived-items-title" data-archived-items>
    ${renderCardHead({ titleHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.archivedNodesTitle'))} ${renderChip({ label: String(nodes.length) })}`, subtitleHtml: escapeHtml(t('pages.drawerSpace.archivedNodesSubtitle')), headingId: 'drawer-archived-items-title' })}
    <div class="tt-card-body">
      <ul class="list-unstyled mb-0">
        ${nodes.map((node) => `<li class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-1 border-bottom" data-archived-node="${escapeHtml(node.id)}">
          <span><i class="bi ${iconFor(node.type)} me-1" aria-hidden="true"></i>${escapeHtml(node.title || '')} <span class="small text-body-secondary">(${escapeHtml(node.type || '')})</span></span>
          ${canEdit ? `<button type="button" class="btn btn-sm btn-outline-primary" data-action="restore-node" data-node-id="${escapeHtml(node.id)}" title="${escapeHtml(t('pages.drawerSpace.restoreNodeTitle'))}" aria-label="${escapeHtml(t('pages.drawerSpace.restoreNodeAria', { title: node.title || '' }))}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.restoreNodeAction'))}</button>` : ''}
        </li>`).join('')}
      </ul>
    </div>
  </section>`;
}

function openNewPageInDrawer(drawerId, nodes) {
  const templates = Array.isArray(store.state.meta?.drawerTemplates) ? store.state.meta.drawerTemplates : [];
  return openDrawerModal({
    title: t('pages.drawerSpace.newDocumentTitle'),
    submitLabel: t('pages.drawerSpace.createDraftSubmit'),
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-page-template">${escapeHtml(t('pages.drawerSpace.templateLabel'))}</label><select class="form-select" id="drawer-page-template" name="templateId"><option value="">${escapeHtml(t('pages.drawerSpace.blankPageOption'))}</option>${templates.map((tpl) => `<option value="${escapeHtml(tpl.id)}" data-title-prefix="${escapeHtml(tpl.titlePrefix || '')}">${escapeHtml(tpl.label || tpl.id)}${tpl.builtIn === false ? escapeHtml(t('pages.drawerSpace.customSuffix')) : ''}</option>`).join('')}</select></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-page-title">${escapeHtml(t('pages.drawerSpace.documentTitleLabel'))}</label><input class="form-control" id="drawer-page-title" name="title" maxlength="200" required></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-page-parent">${escapeHtml(t('pages.drawerSpace.parentLabel'))}</label><select class="form-select" id="drawer-page-parent" name="parentId">${parentOptionsHtml(nodes)}</select></div>`,
    onReady: (form) => {
      const select = form.querySelector('[name="templateId"]');
      const title = form.querySelector('[name="title"]');
      let previousPrefix = '';
      if (select && title) {
        select.addEventListener('change', () => {
          const nextPrefix = select.selectedOptions?.[0]?.dataset?.titlePrefix || '';
          if (title.value.trim() === '' || title.value === previousPrefix) title.value = nextPrefix;
          previousPrefix = nextPrefix;
        });
      }
    },
    onSubmit: async (form) => {
      const templateId = form.querySelector('[name="templateId"]')?.value || '';
      const detail = await dataSource.createDrawerNode(drawerId, {
        type: 'page', title: form.querySelector('[name="title"]').value.trim(), parentId: form.querySelector('[name="parentId"]').value,
        ...(templateId ? { templateId } : {}),
      });
      const nodeId = detail.node?.id;
      toast(t('pages.drawerSpace.draftCreatedToast'), { type: 'success' });
      window.location.hash = nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}/edit` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}


function openAccessModal(drawer, onSaved = null) {
  const meta = store.state.meta || {};
  const users = Array.isArray(meta.drawerUsers) && meta.drawerUsers.length ? meta.drawerUsers : (meta.assignableUsers || []);
  const groups = Array.isArray(meta.drawerGroups) && meta.drawerGroups.length ? meta.drawerGroups : (meta.groups || []);
  const roles = Array.isArray(meta.drawerRoles) ? meta.drawerRoles : [];
  const roleOptions = (selected = '') => roles.map((role) => `<option value="${escapeHtml(role.id)}"${role.id === selected ? ' selected' : ''}>${escapeHtml(role.label || (role.labelKey ? t(role.labelKey) : '') || role.id)}</option>`).join('');
  const principalOptions = (type, selected = '') => {
    if (type === 'user') {
      return `<option value="">${escapeHtml(t('pages.drawerSpace.selectUser'))}</option>${users.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === selected ? ' selected' : ''}>${escapeHtml(u.name || u.label || u.id)}${u.email ? ` (${escapeHtml(u.email)})` : ''}</option>`).join('')}`;
    }
    if (type === 'group') {
      return `<option value="">${escapeHtml(t('pages.drawerSpace.selectTeamGroup'))}</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === selected ? ' selected' : ''}>${escapeHtml(g.name || g.label || g.id)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('')}`;
    }
    return '';
  };
  const rowHtml = (entry = {}) => {
    const type = ['user', 'group', 'directory_group'].includes(entry.principalType) ? entry.principalType : 'user';
    return `<div class="tt-access-row" data-access-row>
      <select class="form-select form-select-sm" data-access-type aria-label="${escapeHtml(t('pages.drawerSpace.principalTypeAria'))}">
        <option value="user"${type === 'user' ? ' selected' : ''}>${escapeHtml(t('pages.drawerSpace.userOption'))}</option>
        <option value="group"${type === 'group' ? ' selected' : ''}>${escapeHtml(t('pages.groups.colName'))}</option>
        <option value="directory_group"${type === 'directory_group' ? ' selected' : ''}>${escapeHtml(t('pages.drawerSpace.directoryGroupOption'))}</option>
      </select>
      <select class="form-select form-select-sm" data-access-principal aria-label="${escapeHtml(t('pages.drawerSpace.principalAria'))}"${type === 'directory_group' ? ' hidden' : ''}>${principalOptions(type, entry.principalId || '')}</select>
      <input class="form-control form-control-sm" data-access-directory placeholder="${escapeHtml(t('pages.drawerSpace.directoryPlaceholder'))}" value="${escapeHtml(type === 'directory_group' ? (entry.principalId || '') : '')}" aria-label="${escapeHtml(t('pages.drawerSpace.directoryGroupAria'))}"${type === 'user' || type === 'group' ? ' hidden' : ''}>
      <select class="form-select form-select-sm" data-access-role aria-label="${escapeHtml(t('pages.drawerSpace.drawerRoleAria'))}"><option value="">${escapeHtml(t('pages.drawerSpace.selectRole'))}</option>${roleOptions(entry.role || '')}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-access aria-label="${escapeHtml(t('pages.drawerSpace.removeAccessAria'))}" title="${escapeHtml(t('pages.drawerSpace.removeTitle'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  };
  const modal = openModal({
    title: t('pages.drawerSpace.accessModalTitle', { key: drawer.key, name: drawer.name }),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `
      ${renderAlert({ tone: "info", icon: "bi-people", contentHtml: `<div>
          ${escapeHtml(t('pages.drawerSpace.accessIntroLead'))} <strong>${escapeHtml(t('pages.drawerSpace.tenantWideRead'))}</strong>${escapeHtml(t('pages.drawerSpace.accessIntroMid'))}<strong>${escapeHtml(t('pages.drawerSpace.restrictedLower'))}</strong>${escapeHtml(t('pages.drawerSpace.accessIntroAfter'))}
          <ul class="mb-0 mt-1 ps-3">
            <li><strong>${escapeHtml(t('pages.drawerSpace.roleReader'))}</strong>: ${escapeHtml(t('pages.drawerSpace.roleReaderDesc'))}</li>
            <li><strong>${escapeHtml(t('pages.drawerSpace.roleAuthor'))}</strong>: ${escapeHtml(t('pages.drawerSpace.roleAuthorDesc'))}</li>
            <li><strong>${escapeHtml(t('pages.drawerSpace.roleReviewer'))}</strong>: ${escapeHtml(t('pages.drawerSpace.roleReviewerDesc'))}</li>
            <li><strong>${escapeHtml(t('pages.drawerSpace.rolePublisher'))}</strong>: ${escapeHtml(t('pages.drawerSpace.rolePublisherDesc'))}</li>
            <li><strong>${escapeHtml(t('pages.drawerSpace.roleAdmin'))}</strong>: ${escapeHtml(t('pages.drawerSpace.roleAdminDesc'))}</li>
          </ul>
        </div>` })}
      <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.drawerSpace.directoryHelp'))}</div>
      ${(drawer.warnings || []).length ? `${renderAlert({ tone: "warning", icon: null, dataAttrs: {"data-drawer-access-warning": ""}, contentHtml: `<strong>${escapeHtml(t('pages.drawerSpace.accessCoverage'))}</strong><ul class="mb-0 mt-1">${drawer.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul>` })}` : ''}
      <div class="alert alert-danger small d-none" data-access-error role="alert"></div>
      <div data-access-rows>${(drawer.access || []).map((entry) => rowHtml(entry)).join('') || rowHtml({})}</div>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-add-access><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.addAccessEntry'))}</button>
      <hr>
      <h3 class="h6 fw-bold">${escapeHtml(t('pages.drawerSpace.effectiveAccessTitle'))}</h3>
      <p class="small text-body-secondary">${escapeHtml(t('pages.drawerSpace.effectiveAccessHelp'))}</p>
      <div data-drawer-effective-access>${effectiveAccessPreviewHtml(drawer.effectiveAccess || [])}</div>
      <h3 class="h6 fw-bold mt-3">${escapeHtml(t('pages.drawerSpace.accessAuditTitle'))}</h3>
      <div data-drawer-access-events>${accessEventsHtml(drawer.accessEvents || [])}</div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-access><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.saveAccess'))}</button>`,
  });
  const errorEl = modal.el.querySelector('[data-access-error]');
  modal.el.addEventListener('change', (event) => {
    if (!event.target.matches('[data-access-type]')) return;
    const row = event.target.closest('[data-access-row]');
    const type = event.target.value;
    const select = row.querySelector('[data-access-principal]');
    const input = row.querySelector('[data-access-directory]');
    select.innerHTML = principalOptions(type, '');
    select.hidden = type === 'directory_group';
    input.hidden = type !== 'directory_group';
    input.value = type === 'directory_group' ? input.value : '';
  });
  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-add-access]')) {
      modal.el.querySelector('[data-access-rows]').insertAdjacentHTML('beforeend', rowHtml({}));
      return;
    }
    const remove = event.target.closest('[data-remove-access]');
    if (remove) {
      remove.closest('[data-access-row]')?.remove();
      return;
    }
    const save = event.target.closest('[data-save-access]');
    if (!save) return;
    const rows = Array.from(modal.el.querySelectorAll('[data-access-row]')).map((row) => {
      const type = row.querySelector('[data-access-type]').value;
      const principalId = type === 'directory_group' ? row.querySelector('[data-access-directory]').value.trim() : row.querySelector('[data-access-principal]').value;
      return { principalType: type, principalId, role: row.querySelector('[data-access-role]').value };
    }).filter((row) => row.principalId && row.role);
    errorEl.classList.add('d-none');
    save.disabled = true;
    try {
      await dataSource.updateDrawerAccess(drawer.id, { access: rows });
      toast(t('pages.drawerSpace.accessSavedToast'), { type: 'success', title: t('pages.drawerSpace.accessSavedTitle') });
      modal.hide();
      if (typeof onSaved === 'function') {
        await onSaved();
      }
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('pages.drawerSpace.accessSaveFailed');
      errorEl.classList.remove('d-none');
      save.disabled = false;
    }
  });
  modal.show();
}

export async function renderDrawerSpacePage(navCtx) {
  const reloadPage = async () => {
    const query = Object.fromEntries(Object.entries(navCtx.query || {}).filter(([key]) => key !== 'new'));
    await renderDrawerSpacePage({ ...navCtx, query });
  };
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawer(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawerSpace.unableLoad'), notFoundLabel: t('pages.drawerSpace.notFoundEntity'), backHref: '#/drawer', backLabel: t('pages.drawerSpace.backToDrawers') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const canEdit = canOperation('drawer', 'edit', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] }) && !data.archived;
  const canManage = canOperation('drawer', 'manage', data, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
  const actions = [];
  if (canEdit) {
    actions.push(`<button type="button" class="btn btn-primary" data-action="new-page"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.newDocumentTitle'))}</button>`);
    actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="new-folder"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.newFolder'))}</button>`);
    actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="upload-file"><i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.uploadFile'))}</button>`);
  }
  if (canManage) {
    actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="access-drawer"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.accessAction'))}</button>`);
    actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="edit-drawer"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.settingsAction'))}</button>`);
    actions.push(data.archived
      ? `<button type="button" class="btn btn-outline-primary" data-action="restore-drawer"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.restoreDrawerAction'))}</button>`
      : `<button type="button" class="btn btn-outline-danger" data-action="archive-drawer"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.archiveDrawerAction'))}</button>`);
  }

  const shell = renderShell({
    path: `/drawer/drawers/${encodeURIComponent(id)}`,
    title: `${data.key} - ${data.name}`,
    subtitle: data.description || t('pages.drawerSpace.subtitleFallback'),
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.id, view: 'space' });
  if (!navCtx.isCurrent()) return;

  const counts = data.counts || {};
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.drawersBreadcrumb'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(data.key)}</span></div>
    ${data.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.drawerSpace.archivedAlert')) }) : ''}
    <div class="d-flex flex-wrap gap-2 mb-4">
      ${renderChip({ contentHtml: `<i class="bi bi-journal-richtext" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.pageCount', { count: String(counts.pages || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.folderCount', { count: String(counts.folders || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.fileCount', { count: String(counts.files || 0) }))}` })}
      ${badge(data.visibility === 'restricted' ? t('pages.drawerSpace.restricted') : t('pages.drawerSpace.tenantWideRead'), data.visibility === 'restricted' ? 'warning' : 'info', data.visibility === 'restricted' ? 'bi-lock' : 'bi-people')}
      ${data.teamName ? renderChip({ contentHtml: `<i class="bi bi-people-fill" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.teamOwnership', { team: data.teamName }))}` }) : ''}
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card" aria-labelledby="drawer-tree-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.pagesAndFilesTitle'))}`, subtitleHtml: escapeHtml(t('pages.drawerSpace.treeSubtitle')), headingId: "drawer-tree-title" })}
          <div class="tt-card-body">
            ${(data.tree || []).length ? `<ul class="tt-drawer-tree">${treeHtml(data.tree, canManage, canEdit)}</ul>` : emptyBlock('bi-journal-plus', t('pages.drawerSpace.emptyTitle'), canEdit ? t('pages.drawerSpace.emptyMessageEdit') : t('pages.drawerSpace.emptyMessageRead'))}
          </div>
        </section>
        ${archivedNodesHtml(data.archivedNodes || [], canEdit)}
      </div>
      <div class="col-xl-4">
        <section class="tt-card" aria-labelledby="drawer-recent-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.recentlyUpdated'))}`, headingId: "drawer-recent-title" })}
          <div class="tt-card-body">
            ${(data.recentPages || []).length ? data.recentPages.map((page) => `<div class="py-2 border-bottom"><a class="fw-semibold" href="#/drawer/pages/${encodeURIComponent(page.id)}">${escapeHtml(page.title)}</a><div class="small text-body-secondary">${escapeHtml(String(page.updatedAt || '').slice(0, 16).replace('T', ' '))} UTC</div></div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.drawerSpace.noDocuments'))}</span>`}
          </div>
        </section>
      </div>
    </div>`;

  if (navCtx.query?.new === 'document' && canEdit && navCtx.isCurrent()) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/drawer/drawers/${encodeURIComponent(id)}`);
    await openNewPageInDrawer(data.id, data.nodes || []);
  }

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'archive-drawer') {
      const confirmed = await confirmDialog({
        title: t('pages.drawerSpace.archiveDrawerConfirmTitle'),
        message: t('pages.drawerSpace.archiveDrawerConfirmMessage', { name: data.name || data.key }),
        confirmLabel: t('pages.drawerSpace.archiveDrawerAction'),
        variant: 'danger',
      });
      if (!confirmed) return;
      try {
        await dataSource.archiveDrawer(data.id);
        toast(t('pages.drawerSpace.drawerArchivedToast'), { type: 'success' });
        await reloadPage();
      } catch (error) { toast(error?.message || t('pages.drawerSpace.archiveFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'restore-drawer') {
      const confirmed = await confirmDialog({
        title: t('pages.drawerSpace.restoreDrawerConfirmTitle'),
        message: t('pages.drawerSpace.restoreDrawerConfirmMessage', { name: data.name || data.key }),
        confirmLabel: t('pages.drawerSpace.restoreDrawerAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        await dataSource.restoreDrawer(data.id);
        toast(t('pages.drawerSpace.drawerRestoredToast'), { type: 'success' });
        await reloadPage();
      } catch (error) { toast(error?.message || t('pages.drawerSpace.restoreFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'archive-node' || action === 'restore-node') {
      event.preventDefault();
      const nodeId = button.dataset.nodeId || '';
      const node = [...(data.nodes || []), ...(data.archivedNodes || [])].find((row) => row.id === nodeId);
      const archiving = action === 'archive-node';
      const confirmed = await confirmDialog({
        title: t(archiving ? 'pages.drawerSpace.archiveNodeConfirmTitle' : 'pages.drawerSpace.restoreNodeConfirmTitle'),
        message: t(archiving ? 'pages.drawerSpace.archiveNodeConfirmMessage' : 'pages.drawerSpace.restoreNodeConfirmMessage', { title: node?.title || nodeId }),
        confirmLabel: t(archiving ? 'pages.drawerSpace.archiveNodeAction' : 'pages.drawerSpace.restoreNodeAction'),
        variant: archiving ? 'danger' : 'primary',
      });
      if (!confirmed) return;
      try {
        if (archiving) await dataSource.archiveDrawerNode(nodeId);
        else await dataSource.restoreDrawerNode(nodeId);
        toast(t(archiving ? 'pages.drawerSpace.nodeArchivedToast' : 'pages.drawerSpace.nodeRestoredToast'), { type: 'success' });
        await reloadPage();
      } catch (error) { toast(error?.message || t(archiving ? 'pages.drawerSpace.archiveFailed' : 'pages.drawerSpace.restoreFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'new-page') await openNewPageInDrawer(data.id, data.nodes || []);
    else if (action === 'new-folder') {
      await openNewFolderModal(data.id, data.nodes || []);
      await reloadPage();
    }
    else if (action === 'upload-file') await openUploadFileModal(data.id, data.nodes || []);
    else if (action === 'node-access') {
      await openNodeAccessModal(button.dataset.nodeId || '', { onSaved: reloadPage });
    } else if (action === 'access-drawer') {
      openAccessModal(data, reloadPage);
    } else if (action === 'edit-drawer') {
      try {
        const updated = await openFormModal({
          title: t('pages.drawerSpace.settingsTitle', { key: data.key }),
          formName: 'drawer',
          values: { key: data.key, name: data.name, description: data.description || '', visibility: data.visibility, restricted: data.visibility === 'restricted', teamId: data.teamId || '' },
          submitLabel: t('pages.drawerSpace.saveDrawer'),
          onSubmit: (values) => dataSource.updateDrawer(data.id, values),
        });
        if (updated) {
          toast(t('pages.drawerSpace.drawerUpdatedToast'), { type: 'success' });
          await reloadPage();
        }
      } catch (error) { toast(error.message || t('pages.drawerSpace.updateFailed'), { type: 'danger' }); }
    }
  });
}
