/** Doc Drawer home: drawer (space) portfolio and creation actions. */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { renderDecoration } from '../ui/decoration.js';
import { drawerConnectorTypeBadge } from '../ui/decorators/drawer.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import {
  openNewDrawerModal, openNewDocumentModal,
} from '../ui/drawer-common.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';
import { openModal } from '../ui/modal.js';
import { confirmDialog } from '../core/dom.js';
import { renderAlert, renderChip, renderLinkChip, renderFilterBar } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';

function drawerIdentityHtml(drawer) {
  const counts = drawer.counts || {};
  return `<div class="tt-drawer-card" data-drawer-card>
    <div class="min-w-0">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <span class="tt-ticket-number">${escapeHtml(drawer.key)}</span>
        ${badge(drawer.visibility === 'restricted' ? t('pages.drawer.restricted') : t('pages.drawer.tenantWideRead'), drawer.visibility === 'restricted' ? 'warning' : 'info', drawer.visibility === 'restricted' ? 'bi-lock' : 'bi-people')}
        ${drawer.storageStage === 'stage1' ? badge(t('pages.drawer.nearLineBadge'), 'dark', 'bi-archive') : (drawer.archived ? badge(t('pages.tickets.archived'), 'secondary', 'bi-archive') : '')}
      </div>
      <h2 class="h5 fw-bold mb-1">${drawer.storageStage === 'stage1' ? escapeHtml(drawer.name) : `<a class="text-reset text-decoration-none" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}">${escapeHtml(drawer.name)}</a>`}</h2>
      ${drawer.description ? `<p class="text-body-secondary small mb-0">${escapeHtml(drawer.description)}</p>` : ''}
      <div class="d-flex flex-wrap gap-2 small text-body-secondary mt-2">
        ${renderChip({ contentHtml: `<i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.pageCount', { count: String(counts.pages || 0) }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.folderCount', { count: String(counts.folders || 0) }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.fileCount', { count: String(counts.files || 0) }))}` })}
      </div>
    </div>
  </div>`;
}

function drawerRecentHtml(drawer) {
  const recent = Array.isArray(drawer.recentPages) ? drawer.recentPages : [];
  if (!recent.length) return `<span class="small text-body-secondary">${escapeHtml(t('pages.drawerSpace.noDocuments'))}</span>`;
  return `<div class="d-flex flex-wrap gap-2">${recent.slice(0, 5).map((page) => renderLinkChip({ href: `#/drawer/pages/${encodeURIComponent(page.id)}`, contentHtml: `<i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(page.title)}` })).join('')}</div>`;
}

function drawerActionsHtml(drawer) {
  return `<div class="d-flex flex-wrap gap-2 justify-content-end">
    ${drawer.storageStage === 'stage1'
      ? (canOperation('drawer', 'manage', drawer, { capabilityFallback: ['app:doc_drawer:drawer.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-action="restore-archive" data-drawer-id="${escapeHtml(drawer.id)}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.stage1Action'))}</button>` : '')
      : `<a class="btn btn-sm btn-primary" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.openDrawer'))}</a>`}
    ${drawer.archived && drawer.storageStage !== 'stage1' && canOperation('drawer', 'manage', drawer, { capabilityFallback: ['app:doc_drawer:drawer.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-action="restore-drawer" data-drawer-id="${escapeHtml(drawer.id)}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.restoreArchivedAction'))}</button>` : ''}
    ${drawer.storageStage !== 'stage1' && !drawer.archived && canOperation('drawer', 'edit', drawer, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-new-doc-in="${escapeHtml(drawer.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newDocument'))}</button>` : ''}
  </div>`;
}

export async function renderDrawerHomePage(navCtx) {
  const shell = renderShell({
    path: '/drawer',
    title: t('pages.drawer.title'),
    subtitle: t('pages.drawer.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.drawer.loadingDrawers'))}</div></div>`,
  });
  let data;
  try {
    data = await dataSource.listDrawers();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawer.unableLoad'), notFoundLabel: t('pages.notFound.entity') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const drawers = data.drawers || [];
  renderDrawerSidebar(shell, { drawers, view: 'home' });
  const canManage = canOperation('drawer', 'manage_drawers', data, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
  const canEditAny = canOperation('drawer', 'edit_any', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] })
    || drawers.some((drawer) => canOperation('drawer', 'edit', drawer, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] }) && !drawer.archived && drawer.storageStage !== 'stage1');
  shell.setHeader({
    title: t('pages.drawer.title'),
    subtitle: t('pages.drawer.subtitle'),
    actionsHtml: `${canEditAny && drawers.length ? `<button type="button" class="btn btn-primary" data-action="new-document"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newDocument'))}</button>` : ''}${canManage ? ` <button type="button" class="btn btn-outline-secondary" data-action="manage-connectors"><i class="bi bi-plug me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.connectorsAction'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="manage-templates"><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.templatesAction'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="new-drawer"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newDrawer'))}</button>` : ''}`,
  });
  if (drawers.length) {
    shell.contentEl.innerHTML = `<section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.drawer.libraryTitle'))}">
      <div class="tt-card-body">
        ${renderFilterBar({
          ariaLabel: t('pages.drawer.libraryFilterAria'),
          filtersHtml: `<div class="tt-filter"><label for="drawer-library-visibility">${escapeHtml(t('pages.drawer.filterVisibility'))}</label><select class="form-select" id="drawer-library-visibility" data-drawer-filter="visibility"><option value="">${escapeHtml(t('pages.drawer.allVisibilities'))}</option><option value="tenant">${escapeHtml(t('pages.drawer.tenantWideRead'))}</option><option value="restricted">${escapeHtml(t('pages.drawer.restricted'))}</option></select></div>
            <div class="tt-filter"><label for="drawer-library-status">${escapeHtml(t('pages.drawer.filterStatus'))}</label><select class="form-select" id="drawer-library-status" data-drawer-filter="status"><option value="">${escapeHtml(t('pages.drawer.allStatuses'))}</option><option value="active">${escapeHtml(t('pages.drawer.statusActive'))}</option><option value="archived">${escapeHtml(t('pages.drawer.statusArchived'))}</option><option value="stage1">${escapeHtml(t('pages.drawer.statusNearLine'))}</option></select></div>`,
        })}
        <div class="tt-table-wrap"><table id="drawer-library-table" aria-label="${escapeHtml(t('pages.drawer.libraryTitle'))}"></table></div>
      </div>
    </section>`;
  } else {
    shell.contentEl.innerHTML = `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-journals', t('pages.drawer.emptyTitle'), canManage ? t('pages.drawer.emptyMessageCreate') : t('pages.drawer.emptyMessageAdmin'))}</div></div>`;
  }

  const filteredDrawers = () => {
    const visibility = shell.contentEl.querySelector('[data-drawer-filter="visibility"]')?.value || '';
    const status = shell.contentEl.querySelector('[data-drawer-filter="status"]')?.value || '';
    return drawers.filter((drawer) => {
      if (visibility && String(drawer.visibility || 'tenant') !== visibility) return false;
      if (status === 'active' && (drawer.archived || drawer.storageStage === 'stage1')) return false;
      if (status === 'archived' && !drawer.archived) return false;
      if (status === 'stage1' && drawer.storageStage !== 'stage1') return false;
      return true;
    });
  };
  const drawLibrary = () => {
    if (!drawers.length) return;
    const rows = filteredDrawers();
    initDataTable('#drawer-library-table', {
      columns: [
        { field: 'name', title: t('pages.drawer.libraryDrawerColumn'), sortable: true, formatter: (value, row) => drawerIdentityHtml(row) },
        { field: 'recentPages', title: t('pages.drawer.recentlyUpdated'), formatter: (value, row) => drawerRecentHtml(row) },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => drawerActionsHtml(row) },
      ],
      data: rows,
      pagination: rows.length > 10,
      search: true,
      searchPlaceholder: t('pages.drawer.searchPlaceholder'),
      entityLabel: t('pages.drawer.entity'),
      rowAttributes: (row) => ({ 'data-drawer-id': row.id }),
    });
  };
  drawLibrary();

  const openNewDoc = async (drawerId = '') => {
    const created = await openNewDocumentModal(drawers, { defaultDrawerId: drawerId });
    if (created) {
      // Modal helper navigates to the editor after creation.
    }
  };

  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.matches('[data-drawer-filter]')) drawLibrary();
  });

  if ((navCtx.query?.new === '1' || navCtx.query?.new === 1) && navCtx.isCurrent()) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/drawer`);
    if (canManage) {
      openNewDrawerModal();
    } else {
      toast(t('pages.drawer.noCreatePermissionToast'), { type: 'warning' });
    }
  }
  if (navCtx.query?.new === 'document' && navCtx.isCurrent()) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/drawer`);
    if (canEditAny && drawers.length) await openNewDoc();
    else toast(t('pages.drawer.noCreatePermissionToast'), { type: 'warning' });
  }

  shell.app.addEventListener('click', async (event) => {
    const sidebarNewDoc = event.target.closest('[data-drawer-nav="new-document"]');
    if (sidebarNewDoc) {
      event.preventDefault();
      if (canEditAny && drawers.length) await openNewDoc();
      return;
    }
    const newDocIn = event.target.closest('[data-new-doc-in]');
    if (newDocIn) {
      await openNewDoc(newDocIn.dataset.newDocIn);
      return;
    }
    const action = event.target.closest('[data-action]');
    if (!action) return;
    if (action.dataset.action === 'restore-archive' || action.dataset.action === 'restore-drawer') {
      const drawerId = action.dataset.drawerId || '';
      const target = drawers.find((entry) => entry.id === drawerId);
      const isStage1 = action.dataset.action === 'restore-archive';
      const confirmed = await confirmDialog({
        title: t(isStage1 ? 'pages.governance.restoreConfirmTitle' : 'pages.drawerSpace.restoreDrawerConfirmTitle'),
        message: isStage1
          ? t('pages.governance.restoreConfirmMessage', { drawer: target ? `${target.key} - ${target.name}` : drawerId })
          : t('pages.drawerSpace.restoreDrawerConfirmMessage', { name: target?.name || drawerId }),
        confirmLabel: t(isStage1 ? 'pages.drawer.stage1Action' : 'pages.drawer.restoreArchivedAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      action.disabled = true;
      try {
        await dataSource.restoreDrawer(drawerId);
        toast(t(isStage1 ? 'pages.drawerSpace.restoreArchiveToast' : 'pages.drawerSpace.drawerRestoredToast'), { type: 'success' });
        location.reload();
      } catch (error) {
        action.disabled = false;
        toast(error?.message || t('pages.drawerSpace.restoreFailed'), { type: 'danger' });
      }
      return;
    }
    if (action.dataset.action === 'new-drawer') {
      await openNewDrawerModal();
    } else if (action.dataset.action === 'new-document') {
      await openNewDoc();
    } else if (action.dataset.action === 'manage-templates') {
      openTemplateManager();
    } else if (action.dataset.action === 'manage-connectors') {
      openConnectorManager();
    }
  });
}

function openConnectorManager() {
  const modal = openModal({
    title: t('pages.drawer.connectorModalTitle'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `<div data-connector-manager><div class="small text-body-secondary">${escapeHtml(t('pages.drawer.loadingConnectors'))}</div></div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>`,
  });
  const host = modal.el.querySelector('[data-connector-manager]');
  let payload = { connectors: [], permissions: { canManage: false }, security: {}, audit: [] };
  let editingId = null;
  let testResult = null;
  let busy = false;

  const typeBadge = (type) => renderDecoration(drawerConnectorTypeBadge(type));

  const formHtml = (connector = null) => {
    const defaultOperations = `[
  {
    "id": "items",
    "label": ${JSON.stringify(t('pages.drawer.defaultOperationLabel'))},
    "method": "GET",
    "path": "/api/items",
    "query": {"q": "{{q}}", "limit": "{{limit}}"},
    "dataPath": "items",
    "columns": [{"key": "id", "label": "ID"}, {"key": "name", "label": ${JSON.stringify(t('pages.drawer.defaultColumnName'))}}],
    "requiredParams": []
  }
]`;
    const operations = connector?.operations?.length ? JSON.stringify(connector.operations, null, 2) : (connector?.type === 'jira' ? '' : defaultOperations);
    const headers = connector?.headers && Object.keys(connector.headers).length ? JSON.stringify(connector.headers, null, 2) : '';
    return `<form class="row g-3 connector-form-section" data-connector-form>
      <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2"><h3 class="h6 fw-bold mb-0">${connector ? escapeHtml(t('pages.drawer.editConnectorTitle', { name: connector.name || t('pages.drawer.connectorFallback') })) : escapeHtml(t('pages.drawer.newExternalConnector'))}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newConnector'))}</button></div>
      <div class="col-md-5"><label class="form-label fw-semibold small" for="connector-name">${escapeHtml(t('pages.drawer.nameLabel'))}</label><input class="form-control" id="connector-name" name="name" maxlength="100" required value="${escapeHtml(connector?.name || '')}"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-type">${escapeHtml(t('catalogue.fields.fieldType'))}</label><select class="form-select" id="connector-type" name="type">${[['jira', t('domain.drawer.connector.jira')], ['http_json', t('pages.drawer.connectorTypeHttpJson')], ['html', t('pages.drawer.connectorTypeHtml')]].map(([value, label]) => `<option value="${value}"${(connector?.type || 'http_json') === value ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('')}</select></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-base-url">${escapeHtml(t('pages.drawer.baseUrlLabel'))}</label><input class="form-control" id="connector-base-url" name="baseUrl" type="url" maxlength="2048" placeholder="https://jira.example.com" required value="${escapeHtml(connector?.baseUrl || '')}"><div class="form-text">${escapeHtml(t('pages.drawer.baseUrlHelp'))}</div></div>
      <div class="col-12"><label class="form-label fw-semibold small" for="connector-description">${escapeHtml(t('pages.drawer.descriptionLabel'))}</label><input class="form-control" id="connector-description" name="description" maxlength="500" value="${escapeHtml(connector?.description || '')}"></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-auth-mode">${escapeHtml(t('pages.drawer.authModeLabel'))}</label><select class="form-select" id="connector-auth-mode" name="authMode">${[['none', t('pages.drawer.authNone')], ['bearer', t('pages.drawer.authBearer')], ['basic', t('pages.drawer.authBasic')], ['api_key', t('pages.drawer.authApiKey')]].map(([value, label]) => `<option value="${value}"${(connector?.authMode || 'none') === value ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('')}</select></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-api-key-header">${escapeHtml(t('pages.drawer.apiKeyHeaderLabel'))}</label><input class="form-control" id="connector-api-key-header" name="apiKeyHeader" maxlength="60" placeholder="X-API-Key" value="${escapeHtml(connector?.apiKeyHeader || '')}"></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-rate-limit">${escapeHtml(t('pages.drawer.rateLimitLabel'))}</label><input class="form-control" id="connector-rate-limit" name="rateLimitPerMinute" type="number" min="1" max="600" value="${escapeHtml(String(connector?.rateLimitPerMinute || payload.security?.rateLimitPerMinute || 30))}"></div>
      <div class="col-12">${renderAlert({ tone: "secondary", icon: null, className: "mb-0", contentHtml: escapeHtml(connector?.hasCredentials ? t('pages.drawer.credentialsExisting') : t('pages.drawer.credentialsNew')) })}</div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-token">${escapeHtml(t('pages.drawer.authBearer'))}</label><input class="form-control" id="connector-cred-token" name="credential_token" type="password" autocomplete="new-password" placeholder="${escapeHtml(t('pages.drawer.leaveBlankPlaceholder'))}"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-username">${escapeHtml(t('pages.drawer.basicUsernameLabel'))}</label><input class="form-control" id="connector-cred-username" name="credential_username" autocomplete="off" placeholder="${escapeHtml(t('pages.drawer.leaveBlankPlaceholder'))}"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-password">${escapeHtml(t('pages.drawer.basicPasswordLabel'))}</label><input class="form-control" id="connector-cred-password" name="credential_password" type="password" autocomplete="new-password" placeholder="${escapeHtml(t('pages.drawer.leaveBlankPlaceholder'))}"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-api-key">${escapeHtml(t('pages.drawer.apiKeyLabel'))}</label><input class="form-control" id="connector-cred-api-key" name="credential_apiKey" type="password" autocomplete="new-password" placeholder="${escapeHtml(t('pages.drawer.leaveBlankPlaceholder'))}"></div>
      <div class="col-md-6"><label class="form-label fw-semibold small" for="connector-headers">${escapeHtml(t('pages.drawer.additionalHeadersLabel'))}</label><textarea class="form-control font-monospace" id="connector-headers" name="headers" rows="3" placeholder='{"X-API-Version":"2"}'>${escapeHtml(headers)}</textarea></div>
      <div class="col-md-6"><label class="form-label fw-semibold small" for="connector-active">${escapeHtml(t('pages.groups.colStatus'))}</label><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="connector-active" name="active"${(connector?.active ?? true) ? ' checked' : ''}><label class="form-check-label" for="connector-active">${escapeHtml(t('pages.drawer.activeCheckbox'))}</label></div><div class="form-text">${escapeHtml(t('pages.drawer.allowedHeadersHelp', { headers: (payload.security?.allowedRequestHeaders || ['Accept']).join(', '), keys: (payload.security?.allowedApiKeyHeaders || []).join(', ') }))}</div></div>
      <div class="col-12"><label class="form-label fw-semibold small" for="connector-operations">${escapeHtml(t('pages.drawer.operationsLabel'))}</label><textarea class="form-control font-monospace" id="connector-operations" name="operations" rows="7">${escapeHtml(operations)}</textarea><div class="form-text">${escapeHtml(t('pages.drawer.operationsHelp'))}</div></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-test-operation">${escapeHtml(t('pages.drawer.testOperationLabel'))}</label><input class="form-control" id="connector-test-operation" name="testOperation" maxlength="60" placeholder="${escapeHtml(t('pages.drawer.testOperationPlaceholder'))}"></div>
      <div class="col-md-8"><label class="form-label fw-semibold small" for="connector-test-params">${escapeHtml(t('pages.drawer.testParamsLabel'))}</label><input class="form-control font-monospace" id="connector-test-params" name="testParams" placeholder='{"jql":"project = OPS"}'></div>
      <div class="col-12"><div class="alert alert-info small d-none mb-0" data-connector-test-result></div></div>
      <div class="col-12 d-flex flex-wrap justify-content-end gap-2"><button type="button" class="btn btn-outline-secondary" data-connector-test ${connector ? '' : 'disabled'}><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.testConnection'))}</button><button type="button" class="btn btn-primary" data-connector-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(connector ? t('pages.drawer.saveConnector') : t('pages.drawer.createConnector'))}</button></div>
    </form>`;
  };

  const renderManager = () => {
    const connectors = payload.connectors || [];
    const audit = payload.audit || [];
    const editing = editingId ? connectors.find((c) => c.id === editingId) : null;
    const rows = connectors.map((c) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start border-bottom py-2" data-connector-id="${escapeHtml(c.id)}">
      <div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2"><strong>${escapeHtml(c.name)}</strong>${typeBadge(c.type)}${c.authMode && c.authMode !== 'none' ? badge(t('pages.drawer.authBadge', { mode: c.authMode }), c.hasCredentials ? 'info' : 'warning', 'bi-key') : badge(t('pages.drawer.noAuth'), 'secondary', 'bi-unlock')}${c.active ? badge(t('domain.drawer.manifest.active'), 'success', 'bi-check2') : badge(t('pages.groups.inactive'), 'secondary', 'bi-pause-circle')}${c.lastTest ? (c.lastTest.ok ? badge(t('pages.drawer.lastTestOk'), 'success', 'bi-check2-circle') : badge(t('pages.drawer.lastTestFailed'), 'danger', 'bi-x-circle')) : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(c.baseUrl || '')}${c.description ? ` - ${escapeHtml(c.description)}` : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(t('pages.drawer.operationsLine', { operations: (c.operations || []).map((op) => op.id).join(', ') || t('pages.drawer.noneValue'), rate: String(c.rateLimitPerMinute || 30) }))}${c.lastTest?.message ? ` - ${escapeHtml(c.lastTest.message)}` : ''}</div></div>
      <div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-test-row="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.drawer.testWithFirstOperation'))}" aria-label="${escapeHtml(t('pages.drawer.testConnectorAria', { name: c.name }))}"><i class="bi bi-lightning-charge" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-edit="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.drawer.editConnector'))}" aria-label="${escapeHtml(t('pages.drawer.editConnectorAria', { name: c.name }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger" data-connector-delete="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.drawer.deleteConnector'))}" aria-label="${escapeHtml(t('pages.drawer.deleteConnectorAria', { name: c.name }))}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    </div>`).join('');
    const auditRows = audit.slice(0, 15).map((a) => `<tr><td class="small">${escapeHtml(String(a.at || '').slice(0, 16).replace('T', ' '))}</td><td class="small">${escapeHtml(a.action || '')}</td><td class="small">${escapeHtml(a.connectorName || a.connectorId || '')}</td><td class="small">${escapeHtml(a.summary || '')}</td><td class="small">${escapeHtml(a.byName || '')}</td><td class="small">${a.ok === false ? badge(t('domain.saleSail.mailStatus.failed'), 'danger', 'bi-x-circle') : badge(t('pages.drawer.auditOk'), 'success', 'bi-check2')}</td></tr>`).join('');
    host.innerHTML = `${renderAlert({ tone: "secondary", icon: null, contentHtml: escapeHtml(t('pages.drawer.connectorIntro')) })}
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div class="small text-body-secondary">${escapeHtml(t('pages.drawer.configuredCount', { count: String(connectors.length) }))}</div><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newConnector'))}</button></div>
      <div class="mb-3" data-connector-list>${rows || `<div class="small text-body-secondary">${escapeHtml(t('pages.drawer.noConnectors'))}</div>`}</div>
      ${formHtml(editing)}
      <div class="mt-3"><h3 class="h6 fw-bold">${escapeHtml(t('pages.drawer.recentAuditTitle'))}</h3><div class="table-responsive"><table class="table table-sm table-striped mb-0" data-connector-audit-table><thead><tr><th>${escapeHtml(t('pages.drawer.auditWhen'))}</th><th>${escapeHtml(t('pages.drawer.auditAction'))}</th><th>${escapeHtml(t('pages.drawer.auditConnector'))}</th><th>${escapeHtml(t('pages.drawer.auditSummary'))}</th><th>${escapeHtml(t('pages.drawer.auditActor'))}</th><th>${escapeHtml(t('pages.drawer.auditResult'))}</th></tr></thead><tbody>${auditRows || `<tr><td colspan="6" class="small text-body-secondary">${escapeHtml(t('pages.drawer.noAuditEntries'))}</td></tr>`}</tbody></table></div></div>`;
    if (testResult) {
      const resultEl = host.querySelector('[data-connector-test-result]');
      if (resultEl) {
        resultEl.classList.remove('d-none');
        resultEl.textContent = testResult;
      }
    }
  };

  const load = async () => {
    try {
      const [list, audit] = await Promise.all([
        dataSource.listDrawerConnectors(),
        dataSource.listDrawerConnectorAudit({ limit: 25 }),
      ]);
      payload = { ...list, audit: Array.isArray(audit?.items) ? audit.items : [] };
      renderManager();
    } catch (error) {
      host.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(Object.values(error?.fields || {})[0] || error?.message || t('pages.drawer.loadConnectorsFailed'))}` });
    }
  };

  const readForm = (form) => {
    const value = (name) => form.querySelector(`[name="${name}"]`)?.value ?? '';
    const checked = (name) => Boolean(form.querySelector(`[name="${name}"]`)?.checked);
    let headers = {};
    const rawHeaders = value('headers').trim();
    if (rawHeaders !== '') {
      try { headers = JSON.parse(rawHeaders); } catch (error) { throw new Error(t('pages.drawer.headersInvalidJson')); }
      if (!headers || typeof headers !== 'object' || Array.isArray(headers)) throw new Error(t('pages.drawer.headersNotObject'));
    }
    let operations = [];
    const rawOperations = value('operations').trim();
    if (rawOperations !== '') {
      try { operations = JSON.parse(rawOperations); } catch (error) { throw new Error(t('pages.drawer.operationsInvalidJson')); }
      if (!Array.isArray(operations)) throw new Error(t('pages.drawer.operationsNotArray'));
    }
    const credentials = {};
    [['token', 'credential_token'], ['username', 'credential_username'], ['password', 'credential_password'], ['apiKey', 'credential_apiKey']].forEach(([key, field]) => {
      const raw = value(field);
      if (raw !== '') credentials[key] = raw;
    });
    const body = {
      name: value('name').trim(),
      type: value('type'),
      description: value('description').trim(),
      baseUrl: value('baseUrl').trim(),
      authMode: value('authMode'),
      apiKeyHeader: value('apiKeyHeader').trim(),
      headers,
      operations,
      rateLimitPerMinute: Number(value('rateLimitPerMinute') || 30),
      active: checked('active'),
    };
    if (Object.keys(credentials).length) body.credentials = credentials;
    return body;
  };

  const runTest = async (connectorId, form = null) => {
    if (!connectorId || busy) return;
    let testPayload = {};
    if (form) {
      const op = form.querySelector('[name="testOperation"]')?.value.trim() || '';
      const rawParams = form.querySelector('[name="testParams"]')?.value.trim() || '';
      if (op) testPayload.operation = op;
      if (rawParams) {
        try {
          const parsed = JSON.parse(rawParams);
          if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error(t('pages.drawer.testParamsInvalid'));
          testPayload.params = parsed;
        } catch (error) {
          testResult = error.message || t('pages.drawer.testParamsInvalid');
          renderManager();
          return;
        }
      }
    }
    busy = true;
    try {
      const result = await dataSource.testDrawerConnector(connectorId, testPayload);
      const p = result?.payload || {};
      if (p.kind === 'html') {
        testResult = t('pages.drawer.testSucceededHtml', { count: String(p.html || '').length });
      } else {
        testResult = t('pages.drawer.testSucceededTable', {
          rows: Array.isArray(p.rows) ? p.rows.length : 0,
          cols: Array.isArray(p.columns) ? p.columns.length : 0,
          truncated: p.truncated ? t('pages.drawer.truncatedSuffix') : '',
        });
      }
      toast(testResult, { type: 'success', title: t('pages.drawer.connectorTestTitle') });
      await load();
    } catch (error) {
      testResult = Object.values(error?.fields || {})[0] || error?.message || t('pages.drawer.connectorTestFailed');
      toast(testResult, { type: 'danger', title: t('pages.drawer.connectorTestTitle') });
      await load();
    } finally {
      busy = false;
    }
  };

  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-connector-new]')) {
      editingId = null;
      testResult = null;
      renderManager();
      return;
    }
    const edit = event.target.closest('[data-connector-edit]');
    if (edit) {
      editingId = edit.dataset.connectorEdit;
      testResult = null;
      renderManager();
      return;
    }
    const del = event.target.closest('[data-connector-delete]');
    if (del) {
      const connector = (payload.connectors || []).find((c) => c.id === del.dataset.connectorDelete);
      if (!connector) return;
      const ok = await confirmDialog({ title: t('pages.drawer.deleteConfirmTitle', { name: connector.name }), message: t('pages.drawer.deleteConfirmMessage'), confirmLabel: t('pages.drawer.deleteConnector'), variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deleteDrawerConnector(connector.id);
        toast(t('pages.drawer.deletedToast', { name: connector.name }), { type: 'success' });
        if (editingId === connector.id) editingId = null;
        await load();
      } catch (error) { toast(Object.values(error?.fields || {})[0] || error?.message || t('pages.drawer.deleteFailed'), { type: 'danger' }); }
      return;
    }
    const testRow = event.target.closest('[data-connector-test-row]');
    if (testRow) {
      editingId = testRow.dataset.connectorTestRow;
      renderManager();
      await runTest(editingId, null);
      return;
    }
    const testBtn = event.target.closest('[data-connector-test]');
    if (testBtn) {
      const form = host.querySelector('[data-connector-form]');
      if (editingId && form) await runTest(editingId, form);
      else toast(t('pages.drawer.saveBeforeTestToast'), { type: 'warning' });
      return;
    }
    const save = event.target.closest('[data-connector-save]');
    if (save) {
      const form = host.querySelector('[data-connector-form]');
      if (!form) return;
      let body;
      try { body = readForm(form); } catch (error) { toast(error.message, { type: 'danger', title: t('pages.drawer.connectorToastTitle') }); return; }
      save.disabled = true;
      try {
        if (editingId) await dataSource.updateDrawerConnector(editingId, body);
        else await dataSource.createDrawerConnector(body);
        toast(t('pages.drawer.connectorSavedToast'), { type: 'success', title: t('pages.drawer.connectorsAction') });
        editingId = null;
        testResult = null;
        await load();
      } catch (error) {
        save.disabled = false;
        toast(Object.values(error?.fields || {})[0] || error?.message || t('pages.drawer.saveConnectorFailed'), { type: 'danger', title: t('pages.drawer.connectorToastTitle') });
      }
    }
  });

  modal.show();
  load();
}

function openTemplateManager() {
  const modal = openModal({
    title: t('pages.drawer.templatesModalTitle'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `<div data-template-manager><div class="small text-body-secondary">${escapeHtml(t('pages.drawer.loadingTemplates'))}</div></div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>`,
  });
  const host = modal.el.querySelector('[data-template-manager]');
  let payload = { templates: [], permissions: { canManage: false } };
  let editingId = null;
  let loaded = false;

  const formHtml = (template = null) => `<form class="row g-3" data-template-form>
    <div class="col-12 d-flex justify-content-between align-items-center"><h3 class="h6 fw-bold mb-0">${template ? escapeHtml(t('pages.drawer.editTemplateTitle', { name: template.label || '' })) : escapeHtml(t('pages.drawer.newCustomTemplate'))}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-template-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.newTemplate'))}</button></div>
    <div class="col-md-6"><label class="form-label fw-semibold small">${escapeHtml(t('catalogue.fields.fieldLabel'))}</label><input class="form-control" name="label" maxlength="100" required value="${escapeHtml(template?.label || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">${escapeHtml(t('pages.drawer.titlePrefixLabel'))}</label><input class="form-control" name="titlePrefix" maxlength="100" value="${escapeHtml(template?.titlePrefix || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">${escapeHtml(t('pages.drawer.bootstrapIconLabel'))}</label><input class="form-control" name="icon" maxlength="60" value="${escapeHtml(template?.icon || 'bi-file-earmark-text')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">${escapeHtml(t('pages.drawer.descriptionLabel'))}</label><input class="form-control" name="description" maxlength="500" value="${escapeHtml(template?.description || '')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">${escapeHtml(t('pages.drawer.headingsLabel'))}</label><textarea class="form-control" name="headings" rows="2">${escapeHtml((template?.headings || []).join('\n'))}</textarea></div>
    <div class="col-12"><label class="form-label fw-semibold small">${escapeHtml(t('pages.drawer.markdownScaffoldLabel'))}</label><textarea class="form-control font-monospace" name="markdown" rows="8" required>${escapeHtml(template?.markdown || t('pages.drawer.defaultMarkdown'))}</textarea><div class="form-text">${escapeHtml(t('pages.drawer.markdownHelp'))}</div></div>
    <div class="col-12 d-flex justify-content-end gap-2"><button type="button" class="btn btn-primary" data-template-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(template ? t('pages.drawer.saveTemplate') : t('pages.drawer.createTemplate'))}</button></div>
  </form>`;

  const renderManager = () => {
    const templates = payload.templates || [];
    const canManage = canOperation('drawer', 'template_manage', payload, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
    const rows = templates.map((tpl) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start border-bottom py-2" data-template-id="${escapeHtml(tpl.id)}">
      <div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2"><i class="bi ${escapeHtml(tpl.icon || 'bi-file-earmark-text')}" aria-hidden="true"></i><strong>${escapeHtml(tpl.label || tpl.id)}</strong>${tpl.builtIn ? badge(t('pages.drawer.builtInBadge'), 'secondary', 'bi-gear') : badge(t('pages.drawer.customBadge'), 'info', 'bi-person')}${tpl.active === false ? badge(t('pages.groups.inactive'), 'warning', 'bi-pause-circle') : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(tpl.description || '')}</div>${(tpl.headings || []).length ? `<div class="small text-body-secondary">${escapeHtml(t('pages.drawer.headingsLine', { headings: (tpl.headings || []).join(', ') }))}</div>` : ''}</div>
      ${canManage && !tpl.builtIn ? `<div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-template-edit="${escapeHtml(tpl.id)}" title="${escapeHtml(t('pages.drawer.editTemplate'))}" aria-label="${escapeHtml(t('pages.drawer.editTemplateAria', { name: tpl.label }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-template-delete="${escapeHtml(tpl.id)}" title="${escapeHtml(t('pages.drawer.deleteTemplate'))}" aria-label="${escapeHtml(t('pages.drawer.deleteTemplateAria', { name: tpl.label }))}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>` : ''}
    </div>`).join('');
    const editing = editingId ? templates.find((tpl) => tpl.id === editingId) : null;
    host.innerHTML = `<div class="small text-body-secondary mb-2">${escapeHtml(t('pages.drawer.templatesIntro'))}</div>
      <div class="mb-3" data-template-list>${rows || `<div class="small text-body-secondary">${escapeHtml(t('pages.drawer.noTemplates'))}</div>`}</div>
      ${canManage ? formHtml(editing) : renderAlert({ tone: "secondary", icon: null, contentHtml: escapeHtml(t('pages.drawer.templateManagePermission')) })}`;
  };

  const load = async () => {
    try {
      payload = await dataSource.listDrawerTemplates();
      if (typeof payload?.permissions?.canManage !== 'boolean') payload.permissions = { canManage: canOperation('drawer', 'manage_drawers', store.state.meta || {}, { capabilityFallback: ['app:doc_drawer:drawer.manage'] }) };
      loaded = true;
      renderManager();
    } catch (error) {
      host.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || t('pages.drawer.loadTemplatesFailed'))}` });
    }
  };

  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-template-new]')) {
      editingId = null;
      renderManager();
      return;
    }
    const edit = event.target.closest('[data-template-edit]');
    if (edit) {
      editingId = edit.dataset.templateEdit;
      renderManager();
      return;
    }
    const del = event.target.closest('[data-template-delete]');
    if (del) {
      const template = (payload.templates || []).find((tpl) => tpl.id === del.dataset.templateDelete);
      if (!template) return;
      const ok = await confirmDialog({ title: t('pages.drawer.deleteTemplateConfirmTitle', { name: template.label }), message: t('pages.drawer.deleteTemplateConfirmMessage'), confirmLabel: t('pages.drawer.deleteTemplate'), variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deleteDrawerTemplate(template.id);
        toast(t('pages.drawer.deletedToast', { name: template.label }), { type: 'success' });
        if (editingId === template.id) editingId = null;
        await load();
      } catch (error) { toast(error.message || t('pages.drawer.deleteTemplateFailed'), { type: 'danger' }); }
      return;
    }
    const save = event.target.closest('[data-template-save]');
    if (save) {
      const form = host.querySelector('[data-template-form]');
      const inputValue = (name) => form.querySelector(`[name="${name}"]`)?.value ?? '';
      const body = {
        label: inputValue('label').trim(),
        titlePrefix: inputValue('titlePrefix').trim(),
        icon: inputValue('icon').trim() || 'bi-file-earmark-text',
        description: inputValue('description').trim(),
        headings: inputValue('headings').split(/\r?\n/).map((line) => line.trim()).filter(Boolean),
        markdown: inputValue('markdown'),
      };
      save.disabled = true;
      try {
        if (editingId) await dataSource.updateDrawerTemplate(editingId, body);
        else await dataSource.createDrawerTemplate(body);
        toast(t('pages.drawer.templateSavedToast', { name: body.label }), { type: 'success' });
        editingId = null;
        await load();
      } catch (error) {
        save.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.drawer.saveTemplateFailed'), { type: 'danger' });
      }
    }
  });

  modal.show();
  load();
}
