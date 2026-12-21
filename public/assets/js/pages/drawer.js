/** Doc Drawer home: drawer (space) portfolio and creation actions. */
import { dataSource } from '../data/index.js';
import { renderDecoration } from '../ui/decoration.js';
import { drawerConnectorTypeBadge } from '../ui/decorators/drawer.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import {
  openNewDrawerModal, openNewDocumentModal, canManageDrawers,
} from '../ui/drawer-common.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';
import { openModal } from '../ui/modal.js';
import { confirmDialog } from '../core/dom.js';
import { renderAlert, renderChip, renderLinkChip } from '../ui/components.js';

function drawerCard(drawer) {
  const counts = drawer.counts || {};
  return `<article class="tt-card tt-drawer-card mb-3" data-drawer-id="${escapeHtml(drawer.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(drawer.key)}</span>
            ${badge(drawer.visibility === 'restricted' ? 'Restricted' : 'Tenant-wide read', drawer.visibility === 'restricted' ? 'warning' : 'info', drawer.visibility === 'restricted' ? 'bi-lock' : 'bi-people')}
            ${drawer.archived ? badge('Archived', 'secondary', 'bi-archive') : ''}
          </div>
          <h2 class="h5 fw-bold mb-1"><a class="text-reset text-decoration-none" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}">${escapeHtml(drawer.name)}</a></h2>
          ${drawer.description ? `<p class="text-body-secondary small mb-2">${escapeHtml(drawer.description)}</p>` : ''}
          <div class="d-flex flex-wrap gap-2 small text-body-secondary">
            ${renderChip({ contentHtml: `<i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(String(counts.pages || 0))} pages` })}
            ${renderChip({ contentHtml: `<i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(String(counts.folders || 0))} folders` })}
            ${renderChip({ contentHtml: `<i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>${escapeHtml(String(counts.files || 0))} files` })}
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-primary" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Open drawer</a>
          ${drawer.permissions?.canEdit ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-new-doc-in="${escapeHtml(drawer.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>` : ''}
        </div>
      </div>
      ${(drawer.recentPages || []).length ? `<div class="mt-3"><div class="small text-body-secondary text-uppercase mb-1">Recently updated</div><div class="d-flex flex-wrap gap-2">${(drawer.recentPages || []).slice(0, 5).map((page) => renderLinkChip({ href: `#/drawer/pages/${encodeURIComponent(page.id)}`, contentHtml: `<i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(page.title)}` })).join('')}</div></div>` : ''}
    </div>
  </article>`;
}

export async function renderDrawerHomePage(navCtx) {
  const shell = renderShell({
    path: '/drawer',
    title: 'Doc Drawer',
    subtitle: 'Documentation drawers, Markdown pages, versioned files and immutable revisions.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading drawers…</div></div>',
  });
  let data;
  try {
    data = await dataSource.listDrawers();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: 'Unable to load documentation drawers', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const drawers = data.drawers || [];
  renderDrawerSidebar(shell, { drawers, view: 'home' });
  const canManage = data.permissions?.canManage ?? canManageDrawers();
  const canEditAny = data.permissions?.canEditAny ?? false;
  shell.setHeader({
    title: 'Doc Drawer',
    subtitle: 'Documentation drawers, Markdown pages, versioned files and immutable revisions.',
    actionsHtml: `${canEditAny && drawers.length ? '<button type="button" class="btn btn-primary" data-action="new-document"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>' : ''}${canManage ? ' <button type="button" class="btn btn-outline-secondary" data-action="manage-connectors"><i class="bi bi-plug me-1" aria-hidden="true"></i>Connectors</button> <button type="button" class="btn btn-outline-secondary" data-action="manage-templates"><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>Templates</button> <button type="button" class="btn btn-outline-secondary" data-action="new-drawer"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>New drawer</button>' : ''}`,
  });
  shell.contentEl.innerHTML = `${drawers.length
    ? `<div class="tt-drawer-list">${drawers.map(drawerCard).join('')}</div>`
    : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-journals', 'No Doc Drawer spaces yet', canManage ? 'Create the first drawer to start documenting.' : 'Ask a tenant administrator to create a documentation drawer.')}</div></div>`}`;

  const openNewDoc = async (drawerId = '') => {
    const created = await openNewDocumentModal(drawers, { defaultDrawerId: drawerId });
    if (created) {
      // Modal helper navigates to the editor after creation.
    }
  };

  if ((navCtx.query?.new === '1' || navCtx.query?.new === 1) && navCtx.isCurrent()) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/drawer`);
    if (drawers.length && canEditAny) {
      openNewDoc();
    } else if (canManage) {
      openNewDrawerModal();
    } else {
      toast('You do not have permission to create documents.', { type: 'warning' });
    }
  }

  shell.app.addEventListener('click', async (event) => {
    const newDocIn = event.target.closest('[data-new-doc-in]');
    if (newDocIn) {
      await openNewDoc(newDocIn.dataset.newDocIn);
      return;
    }
    const action = event.target.closest('[data-action]');
    if (!action) return;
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
    title: 'Doc Drawer external connectors',
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: '<div data-connector-manager><div class="small text-body-secondary">Loading connectors...</div></div>',
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
  });
  const host = modal.el.querySelector('[data-connector-manager]');
  let payload = { connectors: [], permissions: { canManage: false }, security: {}, audit: [] };
  let editingId = null;
  let testResult = null;
  let busy = false;

  const typeBadge = (type) => renderDecoration(drawerConnectorTypeBadge(type));

  const formHtml = (connector = null) => {
    const operations = connector?.operations?.length ? JSON.stringify(connector.operations, null, 2) : (connector?.type === 'jira' ? '' : '[\n  {\n    "id": "items",\n    "label": "List items",\n    "method": "GET",\n    "path": "/api/items",\n    "query": {"q": "{{q}}", "limit": "{{limit}}"},\n    "dataPath": "items",\n    "columns": [{"key": "id", "label": "ID"}, {"key": "name", "label": "Name"}],\n    "requiredParams": []\n  }\n]');
    const headers = connector?.headers && Object.keys(connector.headers).length ? JSON.stringify(connector.headers, null, 2) : '';
    return `<form class="row g-3 connector-form-section" data-connector-form>
      <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2"><h3 class="h6 fw-bold mb-0">${connector ? `Edit ${escapeHtml(connector.name || 'connector')}` : 'New external connector'}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New connector</button></div>
      <div class="col-md-5"><label class="form-label fw-semibold small" for="connector-name">Name</label><input class="form-control" id="connector-name" name="name" maxlength="100" required value="${escapeHtml(connector?.name || '')}"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-type">Type</label><select class="form-select" id="connector-type" name="type">${[['jira', 'Jira'], ['http_json', 'Generic HTTP/JSON'], ['html', 'Generic HTML (sanitized)']].map(([value, label]) => `<option value="${value}"${(connector?.type || 'http_json') === value ? ' selected' : ''}>${label}</option>`).join('')}</select></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-base-url">Base URL</label><input class="form-control" id="connector-base-url" name="baseUrl" type="url" maxlength="2048" placeholder="https://jira.example.com" required value="${escapeHtml(connector?.baseUrl || '')}"><div class="form-text">HTTPS required by default; private/loopback/metadata networks are blocked.</div></div>
      <div class="col-12"><label class="form-label fw-semibold small" for="connector-description">Description</label><input class="form-control" id="connector-description" name="description" maxlength="500" value="${escapeHtml(connector?.description || '')}"></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-auth-mode">Authentication</label><select class="form-select" id="connector-auth-mode" name="authMode">${[['none', 'None'], ['bearer', 'Bearer token'], ['basic', 'Basic username + password/token'], ['api_key', 'API key header']].map(([value, label]) => `<option value="${value}"${(connector?.authMode || 'none') === value ? ' selected' : ''}>${label}</option>`).join('')}</select></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-api-key-header">API key header</label><input class="form-control" id="connector-api-key-header" name="apiKeyHeader" maxlength="60" placeholder="X-API-Key" value="${escapeHtml(connector?.apiKeyHeader || '')}"></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-rate-limit">Rate limit (calls/minute)</label><input class="form-control" id="connector-rate-limit" name="rateLimitPerMinute" type="number" min="1" max="600" value="${escapeHtml(String(connector?.rateLimitPerMinute || payload.security?.rateLimitPerMinute || 30))}"></div>
      <div class="col-12">${renderAlert({ tone: "secondary", icon: null, className: "mb-0", contentHtml: `${connector?.hasCredentials ? 'Credentials are stored encrypted and write-only; leave credential fields blank to keep the existing values.' : 'Credentials are encrypted at rest (AES-256-GCM with the app secret) and never returned by the API.'}` })}</div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-token">Bearer token</label><input class="form-control" id="connector-cred-token" name="credential_token" type="password" autocomplete="new-password" placeholder="Leave blank to keep"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-username">Basic username</label><input class="form-control" id="connector-cred-username" name="credential_username" autocomplete="off" placeholder="Leave blank to keep"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-password">Basic password / API token</label><input class="form-control" id="connector-cred-password" name="credential_password" type="password" autocomplete="new-password" placeholder="Leave blank to keep"></div>
      <div class="col-md-3"><label class="form-label fw-semibold small" for="connector-cred-api-key">API key</label><input class="form-control" id="connector-cred-api-key" name="credential_apiKey" type="password" autocomplete="new-password" placeholder="Leave blank to keep"></div>
      <div class="col-md-6"><label class="form-label fw-semibold small" for="connector-headers">Additional headers (JSON object, allowlisted names only)</label><textarea class="form-control font-monospace" id="connector-headers" name="headers" rows="3" placeholder='{"X-API-Version":"2"}'>${escapeHtml(headers)}</textarea></div>
      <div class="col-md-6"><label class="form-label fw-semibold small" for="connector-active">Status</label><div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="connector-active" name="active"${(connector?.active ?? true) ? ' checked' : ''}><label class="form-check-label" for="connector-active">Active (available to live/snapshot embeds and tests)</label></div><div class="form-text">Allowed request headers: ${escapeHtml((payload.security?.allowedRequestHeaders || ['Accept']).join(', '))}. Allowed API key headers: ${escapeHtml((payload.security?.allowedApiKeyHeaders || []).join(', '))}.</div></div>
      <div class="col-12"><label class="form-label fw-semibold small" for="connector-operations">Operations (JSON array; read-only GET/POST relative paths against Base URL; Jira blank uses built-in JQL/project/issue operations)</label><textarea class="form-control font-monospace" id="connector-operations" name="operations" rows="7">${escapeHtml(operations)}</textarea><div class="form-text">Each operation: id, label, method (GET/POST), path (relative /...), query template map, bodyTemplate (POST), dataPath, columns [{key,label}], requiredParams. Paths/URLs in document content are never accepted.</div></div>
      <div class="col-md-4"><label class="form-label fw-semibold small" for="connector-test-operation">Test operation (optional)</label><input class="form-control" id="connector-test-operation" name="testOperation" maxlength="60" placeholder="First operation"></div>
      <div class="col-md-8"><label class="form-label fw-semibold small" for="connector-test-params">Test params (JSON object)</label><input class="form-control font-monospace" id="connector-test-params" name="testParams" placeholder='{"jql":"project = OPS"}'></div>
      <div class="col-12"><div class="alert alert-info small d-none mb-0" data-connector-test-result></div></div>
      <div class="col-12 d-flex flex-wrap justify-content-end gap-2"><button type="button" class="btn btn-outline-secondary" data-connector-test ${connector ? '' : 'disabled'}><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>Test connection</button><button type="button" class="btn btn-primary" data-connector-save><i class="bi bi-save me-1" aria-hidden="true"></i>${connector ? 'Save connector' : 'Create connector'}</button></div>
    </form>`;
  };

  const renderManager = () => {
    const connectors = payload.connectors || [];
    const audit = payload.audit || [];
    const editing = editingId ? connectors.find((c) => c.id === editingId) : null;
    const rows = connectors.map((c) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start border-bottom py-2" data-connector-id="${escapeHtml(c.id)}">
      <div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2"><strong>${escapeHtml(c.name)}</strong>${typeBadge(c.type)}${c.authMode && c.authMode !== 'none' ? badge(`Auth: ${c.authMode}`, c.hasCredentials ? 'info' : 'warning', 'bi-key') : badge('No auth', 'secondary', 'bi-unlock')}${c.active ? badge('Active', 'success', 'bi-check2') : badge('Inactive', 'secondary', 'bi-pause-circle')}${c.lastTest ? (c.lastTest.ok ? badge('Last test OK', 'success', 'bi-check2-circle') : badge('Last test failed', 'danger', 'bi-x-circle')) : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(c.baseUrl || '')}${c.description ? ` - ${escapeHtml(c.description)}` : ''}</div>
      <div class="small text-body-secondary">Operations: ${escapeHtml((c.operations || []).map((op) => op.id).join(', ') || 'none')} - rate limit ${escapeHtml(String(c.rateLimitPerMinute || 30))}/min${c.lastTest?.message ? ` - ${escapeHtml(c.lastTest.message)}` : ''}</div></div>
      <div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-test-row="${escapeHtml(c.id)}" title="Test with first operation" aria-label="Test ${escapeHtml(c.name)}"><i class="bi bi-lightning-charge" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-edit="${escapeHtml(c.id)}" title="Edit connector" aria-label="Edit ${escapeHtml(c.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger" data-connector-delete="${escapeHtml(c.id)}" title="Delete connector" aria-label="Delete ${escapeHtml(c.name)}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    </div>`).join('');
    const auditRows = audit.slice(0, 15).map((a) => `<tr><td class="small">${escapeHtml(String(a.at || '').slice(0, 16).replace('T', ' '))}</td><td class="small">${escapeHtml(a.action || '')}</td><td class="small">${escapeHtml(a.connectorName || a.connectorId || '')}</td><td class="small">${escapeHtml(a.summary || '')}</td><td class="small">${escapeHtml(a.byName || '')}</td><td class="small">${a.ok === false ? badge('Failed', 'danger', 'bi-x-circle') : badge('OK', 'success', 'bi-check2')}</td></tr>`).join('');
    host.innerHTML = `${renderAlert({ tone: "secondary", icon: null, contentHtml: `External connectors are admin-managed, tenant-scoped definitions. Credentials are encrypted at rest and never returned; document content can only reference a configured connector/operation and params, never an arbitrary URL. Proxy calls enforce HTTPS/SSRF guards, header allowlists, timeouts, response size caps and per-connector rate limits.` })}
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div class="small text-body-secondary">${escapeHtml(String(connectors.length))} configured connector(s)</div><button type="button" class="btn btn-sm btn-outline-secondary" data-connector-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New connector</button></div>
      <div class="mb-3" data-connector-list>${rows || '<div class="small text-body-secondary">No connectors configured yet.</div>'}</div>
      ${formHtml(editing)}
      <div class="mt-3"><h3 class="h6 fw-bold">Recent connector audit</h3><div class="table-responsive"><table class="table table-sm table-striped mb-0" data-connector-audit-table><thead><tr><th>When</th><th>Action</th><th>Connector</th><th>Summary</th><th>Actor</th><th>Result</th></tr></thead><tbody>${auditRows || '<tr><td colspan="6" class="small text-body-secondary">No connector audit entries yet.</td></tr>'}</tbody></table></div></div>`;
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
      host.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(Object.values(error?.fields || {})[0] || error?.message || 'Unable to load connectors.')}` });
    }
  };

  const readForm = (form) => {
    const value = (name) => form.querySelector(`[name="${name}"]`)?.value ?? '';
    const checked = (name) => Boolean(form.querySelector(`[name="${name}"]`)?.checked);
    let headers = {};
    const rawHeaders = value('headers').trim();
    if (rawHeaders !== '') {
      try { headers = JSON.parse(rawHeaders); } catch (error) { throw new Error('Additional headers must be valid JSON object text.'); }
      if (!headers || typeof headers !== 'object' || Array.isArray(headers)) throw new Error('Additional headers must be a JSON object.');
    }
    let operations = [];
    const rawOperations = value('operations').trim();
    if (rawOperations !== '') {
      try { operations = JSON.parse(rawOperations); } catch (error) { throw new Error('Operations must be valid JSON array text.'); }
      if (!Array.isArray(operations)) throw new Error('Operations must be a JSON array.');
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
          if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('Test params must be a JSON object.');
          testPayload.params = parsed;
        } catch (error) {
          testResult = error.message || 'Test params must be a JSON object.';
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
        testResult = `Test succeeded: sanitized HTML response (${String(p.html || '').length} characters).`;
      } else {
        testResult = `Test succeeded: ${Array.isArray(p.rows) ? p.rows.length : 0} row(s) across ${Array.isArray(p.columns) ? p.columns.length : 0} column(s)${p.truncated ? ' (truncated)' : ''}.`;
      }
      toast(testResult, { type: 'success', title: 'Connector test' });
      await load();
    } catch (error) {
      testResult = Object.values(error?.fields || {})[0] || error?.message || 'Connector test failed.';
      toast(testResult, { type: 'danger', title: 'Connector test' });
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
      const ok = await confirmDialog({ title: `Delete ${connector.name}?`, message: 'Pages with live connector blocks will show an error; snapshot blocks keep their frozen revision data. Audit history remains.', confirmLabel: 'Delete connector', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deleteDrawerConnector(connector.id);
        toast(`${connector.name} deleted.`, { type: 'success' });
        if (editingId === connector.id) editingId = null;
        await load();
      } catch (error) { toast(Object.values(error?.fields || {})[0] || error?.message || 'Unable to delete connector.', { type: 'danger' }); }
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
      else toast('Save the connector before testing it.', { type: 'warning' });
      return;
    }
    const save = event.target.closest('[data-connector-save]');
    if (save) {
      const form = host.querySelector('[data-connector-form]');
      if (!form) return;
      let body;
      try { body = readForm(form); } catch (error) { toast(error.message, { type: 'danger', title: 'Connector' }); return; }
      save.disabled = true;
      try {
        if (editingId) await dataSource.updateDrawerConnector(editingId, body);
        else await dataSource.createDrawerConnector(body);
        toast('Connector saved.', { type: 'success', title: 'Connectors' });
        editingId = null;
        testResult = null;
        await load();
      } catch (error) {
        save.disabled = false;
        toast(Object.values(error?.fields || {})[0] || error?.message || 'Unable to save connector.', { type: 'danger', title: 'Connector' });
      }
    }
  });

  modal.show();
  load();
}

function openTemplateManager() {
  const modal = openModal({
    title: 'Doc Drawer page templates',
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: '<div data-template-manager><div class="small text-body-secondary">Loading templates...</div></div>',
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
  });
  const host = modal.el.querySelector('[data-template-manager]');
  let payload = { templates: [], permissions: { canManage: false } };
  let editingId = null;
  let loaded = false;

  const formHtml = (template = null) => `<form class="row g-3" data-template-form>
    <div class="col-12 d-flex justify-content-between align-items-center"><h3 class="h6 fw-bold mb-0">${template ? `Edit ${escapeHtml(template.label || '')}` : 'New custom template'}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-template-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New template</button></div>
    <div class="col-md-6"><label class="form-label fw-semibold small">Label</label><input class="form-control" name="label" maxlength="100" required value="${escapeHtml(template?.label || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">Default title prefix</label><input class="form-control" name="titlePrefix" maxlength="100" value="${escapeHtml(template?.titlePrefix || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">Bootstrap icon</label><input class="form-control" name="icon" maxlength="60" value="${escapeHtml(template?.icon || 'bi-file-earmark-text')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">Description</label><input class="form-control" name="description" maxlength="500" value="${escapeHtml(template?.description || '')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">Optional expected headings (one per line)</label><textarea class="form-control" name="headings" rows="2">${escapeHtml((template?.headings || []).join('\n'))}</textarea></div>
    <div class="col-12"><label class="form-label fw-semibold small">Markdown scaffold</label><textarea class="form-control font-monospace" name="markdown" rows="8" required>${escapeHtml(template?.markdown || '# {{title}}\n\n## Summary\n\n- ') }</textarea><div class="form-text">Supports {{title}} and {{date}} placeholders. No mandatory fields; content remains editable Markdown.</div></div>
    <div class="col-12 d-flex justify-content-end gap-2"><button type="button" class="btn btn-primary" data-template-save><i class="bi bi-save me-1" aria-hidden="true"></i>${template ? 'Save template' : 'Create template'}</button></div>
  </form>`;

  const renderManager = () => {
    const templates = payload.templates || [];
    const canManage = Boolean(payload.permissions?.canManage);
    const rows = templates.map((t) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start border-bottom py-2" data-template-id="${escapeHtml(t.id)}">
      <div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2"><i class="bi ${escapeHtml(t.icon || 'bi-file-earmark-text')}" aria-hidden="true"></i><strong>${escapeHtml(t.label || t.id)}</strong>${t.builtIn ? badge('Built-in', 'secondary', 'bi-gear') : badge('Custom', 'info', 'bi-person')}${t.active === false ? badge('Inactive', 'warning', 'bi-pause-circle') : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(t.description || '')}</div>${(t.headings || []).length ? `<div class="small text-body-secondary">Headings: ${escapeHtml((t.headings || []).join(', '))}</div>` : ''}</div>
      ${canManage && !t.builtIn ? `<div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-template-edit="${escapeHtml(t.id)}" title="Edit template" aria-label="Edit ${escapeHtml(t.label)}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-template-delete="${escapeHtml(t.id)}" title="Delete template" aria-label="Delete ${escapeHtml(t.label)}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>` : ''}
    </div>`).join('');
    const editing = editingId ? templates.find((t) => t.id === editingId) : null;
    host.innerHTML = `<div class="small text-body-secondary mb-2">Built-in templates are configured in config/itsm/drawer.json. Tenant custom templates can be created, edited and disabled here; all templates remain plain Markdown scaffolds.</div>
      <div class="mb-3" data-template-list>${rows || '<div class="small text-body-secondary">No templates configured.</div>'}</div>
      ${canManage ? formHtml(editing) : renderAlert({ tone: "secondary", icon: null, contentHtml: "Template management requires drawer manage permission." })}`;
  };

  const load = async () => {
    try {
      payload = await dataSource.listDrawerTemplates();
      if (typeof payload?.permissions?.canManage !== 'boolean') payload.permissions = { canManage: Boolean(store.state.meta?.drawerPermissions?.canManage || store.state.meta?.drawerPermissions?.canEdit) };
      loaded = true;
      renderManager();
    } catch (error) {
      host.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || 'Unable to load templates.')}` });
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
      const template = (payload.templates || []).find((t) => t.id === del.dataset.templateDelete);
      if (!template) return;
      const ok = await confirmDialog({ title: `Delete ${template.label}?`, message: 'Existing pages created from this template keep their Markdown; only the template is removed.', confirmLabel: 'Delete template', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deleteDrawerTemplate(template.id);
        toast(`${template.label} deleted.`, { type: 'success' });
        if (editingId === template.id) editingId = null;
        await load();
      } catch (error) { toast(error.message || 'Unable to delete template.', { type: 'danger' }); }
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
        toast(`Template ${body.label} saved.`, { type: 'success' });
        editingId = null;
        await load();
      } catch (error) {
        save.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || 'Unable to save template.', { type: 'danger' });
      }
    }
  });

  modal.show();
  load();
}
