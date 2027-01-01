import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { webcrypto } from 'node:crypto';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { DRAWER_DATA_CALLS, setDrawerDataContext, clearDrawerDataContext } = await import('../../public/assets/js/ui/drawer/data.js');
const { clearDrawerSlotContext } = await import('../../public/assets/js/ui/drawer/shell.js');
const { hasFrameworkSlot, clearFrameworkSlots } = await import('../../public/assets/js/framework/slots.js');
const { registerDrawerSlots } = await import('../../public/assets/js/ui/drawer/slots.js');
const { renderDrawerHomePage } = await import('../../public/assets/js/ui/drawer/drawer.js');
const { renderDrawerSpacePage } = await import('../../public/assets/js/ui/drawer/drawer-space.js');
const { renderDrawerPagePage } = await import('../../public/assets/js/ui/drawer/drawer-page.js');
const { renderDrawerEditorPage } = await import('../../public/assets/js/ui/drawer/drawer-editor.js');
const { renderDrawerHistoryPage } = await import('../../public/assets/js/ui/drawer/drawer-history.js');
const { renderDrawerFilePage } = await import('../../public/assets/js/ui/drawer/drawer-file.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const drawerManifest = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8')).apps.find((app) => app.id === 'doc_drawer');

const drawerForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/drawer.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function directDrawerApi() {
  const objects = {};
  for (const [name, call] of Object.entries(DRAWER_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  return {
    methodClient: {
      projection: { apps: { doc_drawer: { objects } } },
      invoke: async (_appId, _objectId, operation, options = {}) => {
        const call = DRAWER_DATA_CALLS[operation];
        if (!call) throw new Error('Unknown Doc Drawer projected method: ' + operation);
        const body = options.body;
        const isForm = typeof FormData !== 'undefined' && body instanceof FormData;
        const args = [];
        for (const arg of call.args || []) {
          if (arg === 'params') args.push(options.query || {});
          else if (arg === 'payload') args.push(body === undefined ? {} : body);
          else if (arg === 'file') {
            args.push(isForm ? body.get('file') : body?.file);
          } else if (arg === 'options') {
            if (isForm) {
              args.push({
                parentId: body.get('parentId') || '',
                title: body.get('title') || '',
                restricted: body.get('restricted') === '1',
              });
            } else {
              args.push(body?.options || {});
            }
          } else if (arg === 'nodeId') {
            args.push(isForm ? (body.get('nodeId') || '') : (body?.nodeId || ''));
          } else {
            args.push(options.params?.[arg] ?? '');
          }
        }
        const impl = dataSource[operation];
        if (typeof impl !== 'function') throw new Error('Missing Doc Drawer test data-source stub: ' + operation);
        return { data: await impl(...args) };
      },
    },
  };
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.6.0' },
    workspacePlugins: {
      available: {
        doc_drawer: {
          id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: true,
          railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer', sidebarNote: 'Documentation workspace',
          primaryAction: { id: 'new-drawer', label: 'New drawer', icon: 'bi-plus-lg', href: '/drawer?new=1', permission: 'app:doc_drawer:drawer.manage' },
        },
      },
      enabled: ['doc_drawer'], canManage: true,
    },
    drawerPermissions: { canManage: true, canEdit: true, accessMap: { manage_drawers: true, edit_any: true } },
    drawerLimits: {
      maxBytes: 10485760, effectiveMaxBytes: 2097152,
      allowed: [
        { id: 'png', label: 'PNG image', extensions: ['png'] },
        { id: 'pdf', label: 'PDF document', extensions: ['pdf'] },
        { id: 'odt', label: 'OpenDocument text', extensions: ['odt'] },
        { id: 'docx', label: 'Word document', extensions: ['docx'] },
        { id: 'drawio', label: 'draw.io diagram', extensions: ['drawio'] },
      ],
    },
    drawerVisibilities: [{ id: 'tenant', label: 'Tenant-wide read' }, { id: 'restricted', label: 'Restricted' }],
    drawerRoles: [
      { id: 'app:doc_drawer:drawer_reader', label: 'Reader' }, { id: 'app:doc_drawer:drawer_author', label: 'Author' },
      { id: 'app:doc_drawer:drawer_reviewer', label: 'Reviewer' }, { id: 'app:doc_drawer:drawer_publisher', label: 'Publisher' },
      { id: 'app:doc_drawer:drawer_admin', label: 'Admin' },
    ],
    drawerUsers: [
      { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test' },
      { id: 'usr_milo', name: 'Milo Member', email: 'milo@example.test' },
    ],
    drawerGroups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK' }],
    drawers: [{ id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', label: 'OPS - Service Docs' }],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

const drawerSummary = {
  id: 'drw_1', key: 'OPS', name: 'Service Docs', description: 'Operational documentation.', visibility: 'tenant', archived: false,
  counts: { pages: 2, folders: 1, files: 1 },
  permissions: { canEdit: true, canManage: true, canViewRestricted: true, canReview: true, canPublish: true },
  accessMap: { view: true, edit: true, review: true, publish: true, manage: true, comment: true, resolve: true, upload: true, download: true, create: true, withdraw: true, approve: true, reject: true, archive: true, restore: true, manage_access: true, template_manage: true, connector_manage: true, connector_invoke: true, manifest_create: true, manifest_sign: true, manifest_revoke: true, manifest_verify: true, manage_drawers: true, edit_any: true },
  access: [{ principalType: 'user', principalId: 'usr_demo', principalLabel: 'Dana Demo', role: 'app:doc_drawer:drawer_admin', roleLabel: 'Admin' }],
  accessEvents: [{ id: 'dae_1', type: 'drawer_access_updated', at: '2026-02-10T09:00:00Z', byName: 'Dana Demo', summary: 'Drawer access updated with 1 entry.' }],
  warnings: ['Only one active drawer admin is mapped. Add a backup drawer admin; tenant administrators retain break-glass access.'],
  adminCoverage: { activeDrawerAdmins: 1, tenantAdminBreakGlass: true, ownerId: 'usr_demo' },
  effectiveAccess: [
    { userId: 'usr_demo', userName: 'Dana Demo', email: 'demo@example.test', roles: ['Admin'], tenantAdminOverride: false, directDrawerAdmin: true, permissions: { view: true, edit: true, review: true, publish: true, manage: true }, drawerPermissions: { view: true, edit: true, review: true, publish: true, manage: true }, blockedByNode: false },
    { userId: 'usr_milo', userName: 'Milo Member', email: 'milo@example.test', roles: [], tenantAdminOverride: false, directDrawerAdmin: false, permissions: { view: false, edit: false, review: false, publish: false, manage: false }, drawerPermissions: { view: false, edit: false, review: false, publish: false, manage: false }, blockedByNode: false },
  ],
  tree: [{
    id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', inheritAccess: true, hasAccessOverride: true,
    children: [{
      id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', children: [], inheritAccess: true, hasAccessOverride: false,
    }],
  }],
  nodes: [
    { id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', inheritAccess: true, hasAccessOverride: true },
    { id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', inheritAccess: true, hasAccessOverride: false },
  ],
  recentPages: [{ id: 'drn_page', type: 'page', title: 'VPN maintenance summary', updatedAt: '2026-02-10T10:00:00Z' }],
};

function pageDetail(overrides = {}) {
  const detail = {
    node: {
      id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary',
      position: 1, restricted: false, currentRevisionId: 'drev_2', publishedRevisionId: null,
      breadcrumbs: [{ id: 'drn_folder', type: 'folder', title: 'Runbooks' }],
      children: [{ id: 'drn_child', drawerId: 'drw_1', parentId: 'drn_page', type: 'page', title: 'Child runbook', position: 1 }],
      updatedAt: '2026-02-10T10:00:00Z',
    },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', archived: false },
    permissions: { canEdit: true, canManage: true, canReview: true, canPublish: true, canSubmit: true, canWithdraw: false, canApprove: false, canReject: false },
    canSave: true,
    workflow: { status: 'draft', canSubmit: true, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    publishedRevision: null,
    limits: { effectiveMaxBytes: 1048576 },
    revision: {
      id: 'drev_2', nodeId: 'drn_page', revisionNumber: 2, hash: 'abcdef1234567890abcdef', parentRevisionId: 'drev_1',
      title: 'VPN maintenance summary', message: 'Added diagram',
      markdown: '# VPN maintenance\n\n## Summary\n\nUpdated notes.\n\nLine one\n<br />\nLine two\n\nInline<br />break\n\n![Diagram](drawer-file://drf_img1)',
      authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', status: 'draft',
      attachments: [{ id: 'drf_img1', filename: 'diagram.png', mime: 'image/png', sizeBytes: 70, sha256: 'abc' }],
    },
    revisions: [
      { id: 'drev_2', revisionNumber: 2, parentRevisionId: 'drev_1', hash: 'abcdef1234567890abcdef', title: 'VPN maintenance summary', message: 'Added diagram', authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', status: 'draft', isCurrent: true },
      { id: 'drev_1', revisionNumber: 1, parentRevisionId: null, hash: '11111111111111111111', title: 'VPN maintenance summary', message: 'Initial draft', authorName: 'Dana Demo', createdAt: '2026-02-10T09:00:00Z', status: 'draft', isCurrent: false },
    ],
    ...overrides,
  };
  if (!Object.prototype.hasOwnProperty.call(overrides, 'accessMap')) {
    const perms = detail.permissions || {};
    detail.accessMap = {
      view: true,
      edit: Boolean(perms.canEdit),
      manage: Boolean(perms.canManage),
      review: Boolean(perms.canReview),
      publish: Boolean(perms.canPublish),
      submit: Boolean(perms.canSubmit),
      withdraw: Boolean(perms.canWithdraw),
      approve: Boolean(perms.canApprove),
      reject: Boolean(perms.canReject),
      comment: Boolean(perms.canComment ?? perms.canEdit),
      resolve: Boolean(perms.canReview || perms.canManage),
      archive: Boolean(perms.canManage),
      manifest_create: Boolean(perms.canCreateManifest),
      manifest_sign: Boolean(perms.canCreateManifest),
      manifest_revoke: Boolean(perms.canCreateManifest),
      manifest_verify: true,
      download: true,
    };
  }
  return detail;
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  clearDrawerSlotContext();
  setDrawerDataContext(directDrawerApi());
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    if (impl === undefined) delete dataSource[name];
    else dataSource[name] = impl;
    delete originalMethods[name];
  }
  clearDrawerDataContext();
  clearDrawerSlotContext();
});

test('Doc Drawer manifest uses the framework AppModel with projected slots and no legacy module, pages or dataSource methods', async () => {
  clearFrameworkSlots();
  registerDrawerSlots();
  for (const id of ['drawer-home', 'drawer-space', 'drawer-page', 'drawer-editor', 'drawer-history', 'drawer-file']) {
    assert.equal(hasFrameworkSlot(id), true, `Doc Drawer slot registered: ${id}`);
  }
  assert.ok(drawerManifest, 'doc_drawer manifest present');
  assert.equal(drawerManifest.kind, 'app');
  assert.equal(drawerManifest.builtIn, true);
  assert.equal(drawerManifest.label, 'Doc Drawer');
  assert.equal(drawerManifest.entryRoute, '/drawer');
  assert.equal(Object.hasOwn(drawerManifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(drawerManifest, 'frontendModules'), false);
  assert.equal(drawerManifest.moduleId, undefined);
  assert.equal(Object.hasOwn(drawerManifest.manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(drawerManifest.manifest, 'frontendModules'), false);
  assert.match(drawerManifest.runtimeProvider, /DocDrawerAppProvider$/);
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/index.js', import.meta.url)), false, 'legacy frontend module registry deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/ui/plugin-sidebar.js', import.meta.url)), false, 'legacy plugin sidebar deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/doc-drawer.js', import.meta.url)), false, 'legacy Doc Drawer frontend module descriptor deleted');
  for (const page of ['drawer', 'drawer-space', 'drawer-page', 'drawer-editor', 'drawer-history', 'drawer-file']) {
    assert.equal(fs.existsSync(new URL(`../../public/assets/js/pages/${page}.js`, import.meta.url)), false, `legacy page shell deleted: ${page}`);
  }
  for (const method of ['listDrawers', 'createDrawer', 'getDrawerNode', 'saveDrawerPage', 'uploadDrawerFile', 'getDrawerDiagram', 'listDrawerConnectors', 'createDrawerManifest', 'verifyDrawerManifest']) {
    assert.equal(typeof dataSource[method], 'undefined', `legacy dataSource.${method} removed`);
    assert.ok(DRAWER_DATA_CALLS[method], `projected data call exists for ${method}`);
  }
});

test('Doc Drawer home shows app rail, New drawer sidebar action, drawer cards and sidebar tree; new document action creates a draft', async () => {
  const createdNodes = [];
  const createdDrawers = [];
  stubDataSource({
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true }, limits: { effectiveMaxBytes: 1048576 } }),
    createDrawerNode: async (drawerId, payload) => { createdNodes.push({ drawerId, payload }); return { node: { id: 'drn_new' }, drawer: { id: drawerId } }; },
    getForm: async (name) => { if (name === 'drawer') return drawerForm; throw new Error('Unexpected form ' + name); },
    createDrawer: async (payload) => { createdDrawers.push(payload); return { id: 'drw_new', key: payload.key, name: payload.name, ...payload }; },
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-card'));
  assert.match(body.textContent, /Service Docs/);
  assert.match(body.textContent, /Operational documentation/);
  assert.match(body.textContent, /2 pages/);
  assert.ok(document.querySelector('.tt-app-rail .tt-app-rail-link.active[href="#/drawer"]'));
  const newDrawer = document.querySelector('#tt-sidebar [data-plugin-primary-action="new-drawer"]');
  assert.ok(newDrawer);
  assert.equal(newDrawer.getAttribute('href'), '#/drawer?new=1');
  assert.match(newDrawer.textContent, /New drawer/);
  await waitFor(() => document.querySelector('#tt-sidebar .tt-drawer-tree a[href="#/drawer/drawers/drw_1"]'));
  assert.match(document.querySelector('.tt-topbar-context').textContent, /Doc Drawer/);

  document.querySelector('[data-page-actions] [data-action="new-document"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="drawerId"]').value, 'drw_1');
  modal.querySelector('input[name="title"]').value = 'New runbook';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => createdNodes.length === 1);
  assert.deepEqual(createdNodes[0], { drawerId: 'drw_1', payload: { type: 'page', title: 'New runbook' } });
  await waitFor(() => window.location.hash === '#/drawer/pages/drn_new/edit');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderDrawerHomePage({ query: { new: '1' }, params: {}, isCurrent: () => true });
  const drawerModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(window.location.hash, '#/drawer', 'query flag is cleared before opening the new drawer modal');
  const keyInput = await waitFor(() => document.querySelector('.modal.show input[name="key"]'));
  keyInput.value = 'OPS';
  assert.equal(drawerModal.querySelector('select[name="teamId"]') !== null, true, 'new drawer form includes optional team ownership');
  drawerModal.querySelector('input[name="name"]').value = 'Operations runbooks';
  drawerModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdDrawers.length === 1);
  assert.equal(createdDrawers[0].key, 'OPS');
  assert.equal(createdDrawers[0].name, 'Operations runbooks');
  await waitFor(() => window.location.hash === '#/drawer/drawers/drw_new');
});

test('Doc Drawer Library sidebar follows portfolio pattern, scopes Drawers to owners/members and filters in a Bootstrap Table', async () => {
  const memberDrawer = { ...drawerSummary, isOwner: true, isMember: true };
  const sharedDrawer = { ...drawerSummary, id: 'drw_shared', key: 'SHR', name: 'Shared runbooks', isOwner: false, isMember: true, tree: [], recentPages: [] };
  const publicOtherDrawer = {
    ...drawerSummary, id: 'drw_restricted', key: 'RES', name: 'Restricted runbooks', visibility: 'restricted',
    description: 'Restricted documentation.', tree: [], recentPages: [], isOwner: false, isMember: false,
  };
  stubDataSource({
    listDrawers: async () => ({ drawers: [memberDrawer, sharedDrawer, publicOtherDrawer], total: 3, permissions: { canManage: true, canEditAny: true }, limits: { effectiveMaxBytes: 1048576 } }),
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-drawer-id="drw_1"]'));
  const sidebar = document.querySelector('#tt-sidebar');
  assert.ok(sidebar.querySelector('[data-drawer-nav="library"].active'));
  assert.ok(sidebar.querySelector('[data-drawer-nav="drawer"][href="#/drawer/drawers/drw_1"]'), 'sidebar lists owned drawer');
  assert.ok(sidebar.querySelector('[data-drawer-nav="drawer"][href="#/drawer/drawers/drw_shared"]'), 'sidebar lists member drawer');
  assert.equal(sidebar.querySelector('[data-drawer-nav="drawer"][href="#/drawer/drawers/drw_restricted"]'), null, 'tenant-visible drawer without membership is not in the sidebar list');
  assert.equal(sidebar.querySelectorAll('[data-drawer-nav="drawer"]').length, 2);
  assert.equal(sidebar.querySelector('[data-drawer-nav="new-document"]'), null, 'Library does not include New document');
  const bookmarks = sidebar.querySelector('[data-drawer-bookmarks-inactive]');
  assert.ok(bookmarks);
  assert.equal(bookmarks.getAttribute('aria-disabled'), 'true');
  assert.equal(bookmarks.querySelector('a, button'), null);
  assert.doesNotMatch(bookmarks.textContent, /backlog|deferred/i);
  assert.doesNotMatch(sidebar.textContent, /Bookmarks are deferred|Backlog/i);
  const table = document.querySelector('#drawer-library-table');
  assert.ok(table.closest('.bootstrap-table'));
  assert.ok(table.closest('.tt-card.tt-table-card'), 'Library table uses a table card');
  assert.ok(table.closest('.tt-card-body-flush'), 'Library Bootstrap Table uses a flush body');
  assert.equal(table.closest('.table-responsive'), null, 'Library Bootstrap Table is not wrapped in table-responsive');
  assert.ok(table.closest('.bootstrap-table').querySelector('.fixed-table-toolbar input'), 'Library table is searchable');
  const visibility = document.querySelector('[data-drawer-filter="visibility"]');
  visibility.value = 'restricted';
  visibility.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => document.querySelector('[data-drawer-id="drw_restricted"]') && !document.querySelector('[data-drawer-id="drw_1"]'));
});

test('Doc Drawer authors without manage permission cannot open New drawer but keep New document discoverable', async () => {
  store.state.meta = { ...baseMeta(), drawerPermissions: { canManage: false, canEdit: false, accessMap: { manage_drawers: false, edit_any: false } } };
  const authorDrawer = {
    ...drawerSummary,
    permissions: { canEdit: true, canManage: false, canViewRestricted: true, canReview: false, canPublish: false },
    accessMap: { ...drawerSummary.accessMap, edit: true, manage: false, review: false, publish: false, archive: false, restore: false, manage_access: false, template_manage: false, connector_manage: false },
  };
  stubDataSource({
    listDrawers: async () => ({ drawers: [authorDrawer], total: 1, permissions: { canManage: false, canEditAny: false }, accessMap: { manage_drawers: false, edit_any: false }, limits: { effectiveMaxBytes: 1048576 } }),
  });
  await renderDrawerHomePage({ query: { new: '1' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-drawer-id="drw_1"]'));
  assert.equal(document.querySelector('.modal.show'), null, 'author does not get the New drawer modal');
  assert.equal(window.location.hash, '#/drawer', 'new=1 query is cleared for unauthorized authors');
  assert.equal(document.querySelector('#tt-sidebar [data-plugin-primary-action="new-drawer"]'), null);
  assert.ok(document.querySelector('[data-page-actions] [data-action="new-document"]'), 'author sees discoverable New document action');
  assert.equal(document.querySelector('#tt-sidebar [data-drawer-nav="new-document"]'), null, 'library sidebar leaves New document to the page and drawer scope');
  assert.ok(document.querySelector('#tt-sidebar [data-drawer-bookmarks-inactive]'));
  const newDocInDrawer = document.querySelector('[data-new-doc-in="drw_1"]');
  assert.ok(newDocInDrawer, 'per-drawer New document action remains discoverable');
  const toast = await waitFor(() => document.querySelector('.toast')?.textContent);
  assert.match(toast, /permission to create drawers/i);
});

test('Doc Drawer page templates select a scaffold in New document and open the tenant template manager', async () => {
  const createdNodes = [];
  const createdTemplates = [];
  const builtin = { id: 'service_overview_runbook', label: 'Service overview & runbook', description: 'Service docs', titlePrefix: 'Service overview - ', icon: 'bi-diagram-3', headings: ['Service summary'], markdown: '# {{title}}\n\n## Service summary\n', active: true, builtIn: true };
  const custom = { id: 'dtpl_1', label: 'Team runbook', description: 'Tenant custom template', titlePrefix: 'Team runbook - ', icon: 'bi-journal-code', headings: ['Checklist'], markdown: '# {{title}}\n\n## Checklist\n', active: true, builtIn: false };
  store.state.meta.drawerTemplates = [builtin, custom];
  stubDataSource({
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true }, limits: { effectiveMaxBytes: 1048576 } }),
    createDrawerNode: async (drawerId, payload) => { createdNodes.push({ drawerId, payload }); return { node: { id: 'drn_tpl' }, drawer: { id: drawerId } }; },
    listDrawerTemplates: async () => ({ templates: [builtin, custom], permissions: { canManage: true }, accessMap: { view: true, template_manage: true } }),
    createDrawerTemplate: async (payload) => { createdTemplates.push(payload); return { template: { id: 'dtpl_2', ...payload, builtIn: false, active: true } }; },
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-actions] [data-action="new-document"]'));
  document.querySelector('[data-page-actions] [data-action="new-document"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const templateSelect = modal.querySelector('select[name="templateId"]');
  assert.ok(templateSelect, 'New document modal offers a template select');
  assert.ok(Array.from(templateSelect.options).some((o) => o.value === 'service_overview_runbook' && /Service overview/.test(o.textContent)));
  assert.ok(Array.from(templateSelect.options).some((o) => o.value === 'dtpl_1' && /custom/.test(o.textContent)));
  templateSelect.value = 'service_overview_runbook';
  templateSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(modal.querySelector('input[name="title"]').value, 'Service overview - ');
  modal.querySelector('input[name="title"]').value = 'Service overview - Payments';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => createdNodes.length === 1);
  assert.deepEqual(createdNodes[0], {
    drawerId: 'drw_1',
    payload: { type: 'page', title: 'Service overview - Payments', templateId: 'service_overview_runbook' },
  });
  await waitFor(() => window.location.hash === '#/drawer/pages/drn_tpl/edit');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const manage = await waitFor(() => document.querySelector('[data-page-actions] [data-action="manage-templates"]'));
  manage.click();
  const managerModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => managerModal.querySelector('[data-template-id="service_overview_runbook"]'));
  assert.match(managerModal.querySelector('[data-template-id="service_overview_runbook"]').textContent, /Built-in/);
  assert.match(managerModal.querySelector('[data-template-id="dtpl_1"]').textContent, /Team runbook/);
  assert.ok(managerModal.querySelector('[data-template-edit="dtpl_1"]'));
  managerModal.querySelector('[data-template-new]').click();
  managerModal.querySelector('[data-template-form] [name="label"]').value = 'New tenant template';
  managerModal.querySelector('[data-template-form] [name="description"]').value = 'Created from the manager modal.';
  managerModal.querySelector('[data-template-form] [name="titlePrefix"]').value = 'New template - ';
  managerModal.querySelector('[data-template-form] [name="headings"]').value = 'Summary\nChecklist';
  managerModal.querySelector('[data-template-form] [name="markdown"]').value = '# {{title}}\n\n## Summary\n';
  managerModal.querySelector('[data-template-save]').click();
  await waitFor(() => createdTemplates.length === 1);
  assert.equal(createdTemplates[0].label, 'New tenant template');
  assert.equal(createdTemplates[0].titlePrefix, 'New template -');
  assert.deepEqual(createdTemplates[0].headings, ['Summary', 'Checklist']);
  assert.equal(createdTemplates[0].markdown, '# {{title}}\n\n## Summary\n');
});

test('Doc Drawer space page renders tree, recent pages and creates a folder through the modal', async () => {
  let folderCreated = null;
  stubDataSource({
    getDrawer: async (id) => { assert.equal(id, 'drw_1'); return drawerSummary; },
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
    createDrawerNode: async (drawerId, payload) => { folderCreated = { drawerId, payload }; return { node: { id: 'drn_newfolder' } }; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  assert.match(document.querySelector('[data-page-title]').textContent, /OPS - Service Docs/);
  assert.match(body.textContent, /Runbooks/);
  assert.match(body.textContent, /VPN maintenance summary/);
  assert.ok(body.querySelector('a[href="#/drawer/pages/drn_page"]'));
  const activeSidebar = document.querySelector('#tt-sidebar');
  assert.equal(activeSidebar.querySelector('[data-drawer-main-page]').getAttribute('href'), '#/drawer/drawers/drw_1');
  assert.ok(activeSidebar.querySelector('[data-drawer-sidebar-new-document]'));
  assert.ok(activeSidebar.querySelector('[data-tree-root-switcher]'), 'drawer scope keeps the drawer switcher');
  assert.ok(activeSidebar.querySelector('.tt-tree-group .tt-tree-label .bi-folder2'), 'drawer scope has a folder-icon Drawer label');
  assert.equal(activeSidebar.querySelector('[data-drawer-nav="library"]'), null, 'portfolio Library group vanishes in drawer scope');
  assert.equal(activeSidebar.querySelector('[data-drawer-bookmarks-inactive]'), null, 'bookmarks vanish in drawer scope');
  assert.ok(document.querySelector('[data-action="upload-file"]'));
  document.querySelector('[data-action="new-folder"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="title"]').value = 'Escalation guides';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => folderCreated !== null);
  assert.deepEqual(folderCreated, { drawerId: 'drw_1', payload: { type: 'folder', title: 'Escalation guides', parentId: '' } });
});

test('Doc Drawer page view renders safe Markdown, heading TOC, child index, image URL and print action', async () => {
  let printed = false;
  let scrolledId = null;
  window.print = () => { printed = true; };
  window.location.hash = '#/drawer/pages/drn_page';
  window.HTMLElement.prototype.scrollIntoView = function scrollIntoView() { scrolledId = this.id; };
  stubDataSource({
    getDrawerNode: async (id) => { assert.equal(id, 'drn_page'); return pageDetail(); },
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-doc-content h1'));
  assert.match(body.querySelector('.tt-drawer-doc-title').textContent, /VPN maintenance summary/);
  assert.match(body.querySelector('.tt-drawer-doc-content').textContent, /Updated notes/);
  assert.match(body.querySelector('.tt-drawer-doc-content').textContent, /Line one/);
  assert.doesNotMatch(body.querySelector('.tt-drawer-doc-content').textContent, /<br\s*\/?>/);
  assert.ok(body.querySelector('.tt-drawer-doc-content br'), 'inline hard break renders as a real br element');
  const img = body.querySelector('.tt-drawer-doc-content img');
  assert.ok(img);
  assert.match(img.getAttribute('src'), /\/api\/drawer\/files\/drf_img1\/content$/);
  const toc = body.querySelector('.tt-drawer-toc');
  assert.ok(toc);
  assert.match(toc.textContent, /Summary/);
  const summaryLink = toc.querySelector('a[href="#summary"]');
  assert.ok(summaryLink);
  assert.ok(body.querySelector('#summary'), 'heading has matching anchor id');
  summaryLink.click();
  assert.equal(scrolledId, 'summary', 'TOC click scrolls to heading instead of navigating hash route');
  assert.equal(window.location.hash, '#/drawer/pages/drn_page', 'hash router route is preserved');
  assert.match(body.querySelector('.tt-drawer-children-index').textContent, /Child runbook/);
  assert.ok(body.querySelector('.tt-drawer-attachments a[href*="/api/drawer/files/drf_img1/content?download=1"]'));
  assert.ok(document.querySelector('a[href="#/drawer/pages/drn_page/edit"]'));
  assert.ok(document.querySelector('a[href="#/drawer/pages/drn_page/history"]'));
  await waitFor(() => document.querySelector('#tt-sidebar .tt-drawer-tree a.active[href="#/drawer/pages/drn_page"]'));
  document.querySelector('[data-action="print-page"]').click();
  assert.equal(printed, true);
});

test('Doc Drawer page comments render threads, inline orphaned anchors, replies and resolve/reopen actions', async () => {
  const base = pageDetail();
  const publishedRevision = { ...base.revision, status: 'published' };
  const page = {
    ...base,
    node: { ...base.node, publishedRevisionId: 'drev_2' },
    revision: publishedRevision,
    publishedRevision,
    workflow: { status: 'published', canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    permissions: { ...base.permissions, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
  };
  const comments = {
    nodeId: 'drn_page',
    drawerId: 'drw_1',
    revisionId: 'drev_2',
    total: 4,
    permissions: { canComment: true, canResolve: true, canSeeDrafts: false },
    comments: [
      { id: 'dcm_root', parentId: null, nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', body: 'Review note on the published page.', authorName: 'Dana Demo', createdAt: '2026-02-10T11:00:00Z', isResolved: false, isInline: false, orphaned: false, anchor: null, events: [] },
      { id: 'dcm_reply', parentId: 'dcm_root', nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', body: 'Reply from a reader.', authorName: 'Milo Member', createdAt: '2026-02-10T11:05:00Z', isResolved: false, isInline: false, orphaned: false, anchor: null, events: [] },
      { id: 'dcm_inline', parentId: null, nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', body: 'Inline clarification.', authorName: 'Dana Demo', createdAt: '2026-02-10T11:10:00Z', isResolved: false, isInline: true, orphaned: true, anchor: { quote: 'VPN maintenance', start: 2, end: 17, revisionId: 'drev_2' }, events: [] },
      { id: 'dcm_resolved', parentId: null, nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', body: 'Resolved review note.', authorName: 'Dana Demo', createdAt: '2026-02-10T11:15:00Z', isResolved: true, isInline: false, orphaned: false, anchor: null, resolvedByName: 'Dana Demo', events: [] },
    ],
  };
  const created = [];
  const resolved = [];
  const reopened = [];
  stubDataSource({
    getDrawerNode: async () => page,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async (nodeId) => { assert.equal(nodeId, 'drn_page'); return comments; },
    createDrawerComment: async (nodeId, payload) => { created.push({ nodeId, payload }); return { comment: { id: 'dcm_new', ...payload } }; },
    resolveDrawerComment: async (commentId) => { resolved.push(commentId); return { comment: { id: commentId, isResolved: true } }; },
    reopenDrawerComment: async (commentId) => { reopened.push(commentId); return { comment: { id: commentId, isResolved: false } }; },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const rootCard = await waitFor(() => document.querySelector('[data-drawer-comment="dcm_root"]'));
  assert.match(rootCard.textContent, /Review note on the published page/);
  assert.match(rootCard.closest('[data-drawer-comments-card]').textContent, /Reply from a reader/);
  const inlineCard = document.querySelector('[data-drawer-comment="dcm_inline"]');
  assert.match(inlineCard.textContent, /Inline clarification/);
  assert.match(inlineCard.textContent, /VPN maintenance/);
  assert.match(inlineCard.textContent, /Anchor orphaned by edit/);
  const resolvedCard = document.querySelector('[data-drawer-comment="dcm_resolved"]');
  assert.equal(resolvedCard.dataset.commentResolved, '1');
  assert.match(resolvedCard.textContent, /Resolved/);
  assert.equal(document.querySelector('[data-drawer-comment-count]').textContent, '4');

  // Resolve and reopen actions call the status endpoints.
  rootCard.querySelector('[data-drawer-comment-resolve="dcm_root"]').click();
  await waitFor(() => resolved.length === 1);
  assert.equal(resolved[0], 'dcm_root');
  resolvedCard.querySelector('[data-drawer-comment-reopen="dcm_resolved"]').click();
  await waitFor(() => reopened.length === 1);
  assert.equal(reopened[0], 'dcm_resolved');

  // Add page comment modal submits a new thread.
  document.querySelector('[data-drawer-comment-new]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /immutable Markdown revisions/);
  modal.querySelector('#drawer-comment-body').value = 'New review comment';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => created.length === 1);
  assert.deepEqual(created[0], { nodeId: 'drn_page', payload: { body: 'New review comment' } });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Reply modal posts with the root parentId.
  document.querySelector('[data-drawer-comment-reply="dcm_root"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('#drawer-comment-body').value = 'New reply from reviewer';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => created.length === 2);
  assert.deepEqual(created[1], { nodeId: 'drn_page', payload: { body: 'New reply from reviewer', parentId: 'dcm_root' } });
});

test('Doc Drawer WYSIWYG editor page saves a page revision', async () => {
  const saved = [];
  stubDataSource({
    getDrawerNode: async () => pageDetail(),
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    saveDrawerPage: async (id, payload) => { saved.push({ id, payload }); return pageDetail(); },
  });
  await renderDrawerEditorPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#drawer-edit-title'));
  assert.match(body.textContent, /immutable Markdown revision/);
  assert.ok(body.querySelector('[data-drawer-editor-host]'));
  let mode = 'wysiwyg';
  try {
    await waitFor(() => {
      const fb = body.querySelector('[data-drawer-editor-fallback]');
      const host = body.querySelector('[data-drawer-editor-host]');
      if (!fb.hidden) { mode = 'fallback'; return true; }
      if (host.querySelector('.milkdown') || host.querySelector('[contenteditable]')) return true;
      return false;
    }, { timeout: 7000 });
  } catch (error) {
    mode = 'fallback';
  }
  if (mode === 'fallback') {
    const fb = body.querySelector('[data-drawer-editor-fallback]');
    fb.hidden = false;
    fb.value = '# VPN maintenance\n\nFallback edit text.';
  }
  body.querySelector('#drawer-edit-title').value = 'VPN maintenance summary v2';
  body.querySelector('#drawer-edit-message').value = 'Saved test message';
  document.querySelector('[data-action="save-page"]').click();
  await waitFor(() => saved.length === 1);
  assert.equal(saved[0].id, 'drn_page');
  assert.equal(saved[0].payload.title, 'VPN maintenance summary v2');
  assert.equal(saved[0].payload.message, 'Saved test message');
  if (mode === 'fallback') assert.match(saved[0].payload.markdown, /Fallback edit text/);
  else assert.match(saved[0].payload.markdown, /VPN maintenance/);
  await waitFor(() => window.location.hash === '#/drawer/pages/drn_page');
});

test('Doc Drawer history page shows revisions and computes a line diff', async () => {
  const revs = {
    drev_1: { id: 'drev_1', revisionNumber: 1, hash: '1111111111', markdown: '# VPN maintenance\n\nOld summary line\nSame line', authorName: 'Dana Demo', createdAt: '2026-02-10T09:00:00Z' },
    drev_2: { id: 'drev_2', revisionNumber: 2, hash: '2222222222', markdown: '# VPN maintenance\n\nNew summary line\nSame line', authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' },
  };
  stubDataSource({
    getDrawerNode: async () => pageDetail(),
    getDrawerRevision: async (nodeId, revId) => revs[revId],
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
  });
  await renderDrawerHistoryPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-diff-lines'));
  assert.equal(body.querySelectorAll('.tt-drawer-revision-item').length, 2);
  assert.match(body.querySelector('.tt-diff-added').textContent, /New summary line/);
  assert.match(body.querySelector('.tt-diff-removed').textContent, /Old summary line/);
  assert.match(body.querySelector('.tt-diff-view').textContent, /\+1 added/);
  assert.match(body.querySelector('.tt-diff-view').textContent, /-1 removed/);
  assert.ok(body.querySelector('#diff-from').value === 'drev_1');
  assert.ok(body.querySelector('#diff-to').value === 'drev_2');
});

test('Doc Drawer file page shows metadata, preview, download and immutable versions', async () => {
  const fileNode = {
    node: { id: 'drn_file', drawerId: 'drw_1', parentId: null, type: 'file', title: 'Maintenance report', restricted: false, currentFileId: 'drf_2', children: [], breadcrumbs: [] },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', archived: false },
    permissions: { canEdit: true, canManage: true },
    file: { id: 'drf_2', filename: 'maintenance-v2.pdf', mime: 'application/pdf', sizeBytes: 2048, sha256: 'abcdef1234567890', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' },
    files: [
      { id: 'drf_2', filename: 'maintenance-v2.pdf', mime: 'application/pdf', sizeBytes: 2048, sha256: 'abcdef1234567890', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' },
      { id: 'drf_1', filename: 'maintenance.pdf', mime: 'application/pdf', sizeBytes: 1024, sha256: '1111111111111111', uploadedByName: 'Dana Demo', createdAt: '2026-02-09T10:00:00Z' },
    ],
    limits: { effectiveMaxBytes: 1048576 },
  };
  stubDataSource({
    getDrawerNode: async () => fileNode,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
  });
  await renderDrawerFilePage({ params: { id: 'drn_file' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-file-frame'));
  assert.match(body.textContent, /maintenance-v2\.pdf/);
  assert.match(body.textContent, /2\.0 KB/);
  assert.match(body.textContent, /abcdef1234567890/);
  assert.equal(body.querySelectorAll('.tt-card .border-bottom.small').length, 2);
  assert.ok(body.querySelector('iframe[src*="/api/drawer/files/drf_2/content"]'));
  assert.ok(body.querySelector('[data-action="download-current"]'));
  assert.ok(document.querySelector('[data-action="upload-version"]'));
});


test('Doc Drawer access modal manages users, support groups and AD directory groups', async () => {
  const savedAccess = [];
  stubDataSource({
    getDrawer: async () => drawerSummary,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
    updateDrawerAccess: async (id, payload) => { savedAccess.push({ id, payload }); return drawerSummary; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  const accessButton = document.querySelector('[data-action="access-drawer"]');
  assert.ok(accessButton, 'Access button visible for drawer managers');
  accessButton.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Drawer access/);
  assert.match(modal.textContent, /Tenant-wide read/);
  assert.match(modal.querySelector('[data-drawer-access-warning]').textContent, /Only one active drawer admin/);
  assert.match(modal.querySelector('[data-drawer-effective-access]').textContent, /Dana Demo/);
  assert.match(modal.querySelector('[data-drawer-effective-access]').textContent, /manage/);
  assert.match(modal.querySelector('[data-drawer-access-events]').textContent, /Drawer access updated with 1 entry/);
  assert.equal(modal.querySelectorAll('[data-access-row]').length, 1);
  assert.equal(modal.querySelector('[data-access-principal]').value, 'usr_demo');
  assert.equal(modal.querySelector('[data-access-role]').value, 'app:doc_drawer:drawer_admin');
  modal.querySelector('[data-add-access]').click();
  const rows = modal.querySelectorAll('[data-access-row]');
  assert.equal(rows.length, 2);
  const newRow = rows[1];
  const typeSelect = newRow.querySelector('[data-access-type]');
  typeSelect.value = 'directory_group';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(newRow.querySelector('[data-access-principal]').hidden, true);
  assert.equal(newRow.querySelector('[data-access-directory]').hidden, false);
  newRow.querySelector('[data-access-directory]').value = 'CN=DocEditors,OU=Groups';
  newRow.querySelector('[data-access-role]').value = 'app:doc_drawer:drawer_author';
  modal.querySelector('[data-save-access]').click();
  await waitFor(() => savedAccess.length === 1);
  assert.equal(savedAccess[0].id, 'drw_1');
  assert.deepEqual(savedAccess[0].payload.access, [
    { principalType: 'user', principalId: 'usr_demo', role: 'app:doc_drawer:drawer_admin' },
    { principalType: 'directory_group', principalId: 'CN=DocEditors,OU=Groups', role: 'app:doc_drawer:drawer_author' },
  ]);
});

test('Doc Drawer node access modal manages restrict-only allowlist, inheritance and effective preview', async () => {
  const savedNodeAccess = [];
  const nodeAccessPayload = {
    node: { id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', restricted: false, inheritAccess: true, accessCount: 1 },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'restricted', archived: false },
    inheritAccess: true,
    access: [{ principalType: 'user', principalId: 'usr_demo', principalLabel: 'Dana Demo', role: 'app:doc_drawer:drawer_admin' }],
    effectiveAccess: [
      { userId: 'usr_demo', userName: 'Dana Demo', email: 'demo@example.test', roles: ['Admin'], directDrawerAdmin: true, tenantAdminOverride: false, permissions: { view: true, edit: true, review: true, publish: true, manage: true }, drawerPermissions: { view: true, edit: true, review: true, publish: true, manage: true }, blockedByNode: false },
      { userId: 'usr_milo', userName: 'Milo Member', email: 'milo@example.test', roles: ['Reader'], directDrawerAdmin: false, tenantAdminOverride: false, permissions: { view: false, edit: false, review: false, publish: false, manage: false }, drawerPermissions: { view: true, edit: false, review: false, publish: false, manage: false }, blockedByNode: true },
    ],
    warnings: ['Only one active drawer admin is mapped. Add a backup drawer admin; tenant administrators retain break-glass access.'],
    adminCoverage: { activeDrawerAdmins: 1, tenantAdminBreakGlass: true, ownerId: 'usr_demo' },
    events: [
      { id: 'dae_2', type: 'node_inheritance_changed', at: '2026-02-10T10:00:00Z', byName: 'Dana Demo', summary: 'Node "Runbooks" access inheritance broken from parent', nodeTitle: 'Runbooks' },
      { id: 'dae_1', type: 'node_access_updated', at: '2026-02-10T09:55:00Z', byName: 'Dana Demo', summary: 'Node "Runbooks" restrict-only allowlist updated with 1 entry.', nodeTitle: 'Runbooks' },
    ],
    permissions: { canManage: true },
  };
  stubDataSource({
    getDrawer: async () => drawerSummary,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
    getDrawerNodeAccess: async (id) => { assert.equal(id, 'drn_folder'); return nodeAccessPayload; },
    updateDrawerNodeAccess: async (id, payload) => { savedNodeAccess.push({ id, payload }); return nodeAccessPayload; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  assert.match(body.querySelector('.tt-drawer-tree').textContent, /Restricted subtree/);
  const nodeBtn = body.querySelector('[data-action="node-access"][data-node-id="drn_folder"]');
  assert.ok(nodeBtn, 'drawer managers can open node access from the tree');
  nodeBtn.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Node access - Runbooks/);
  assert.match(modal.querySelector('[data-node-access-warning]').textContent, /Only one active drawer admin/);
  assert.match(modal.textContent, /restrict-only allowlists/);
  assert.equal(modal.querySelector('[data-node-inherit-access]').checked, true);
  assert.equal(modal.querySelectorAll('[data-node-access-row]').length, 1);
  assert.equal(modal.querySelector('[data-node-access-principal]').value, 'usr_demo');
  assert.equal(modal.querySelector('[data-node-access-role]').value, 'app:doc_drawer:drawer_admin');
  const preview = modal.querySelector('[data-node-effective-access]');
  assert.match(preview.textContent, /Dana Demo/);
  assert.match(preview.querySelector('[data-effective-user="usr_milo"]').textContent, /Blocked by node override/);
  assert.match(preview.querySelector('[data-effective-user="usr_milo"] [data-effective-node-permissions]').textContent, /none/);
  assert.match(modal.querySelector('[data-node-access-events]').textContent, /access inheritance broken from parent/);
  assert.match(modal.querySelector('[data-node-access-events]').textContent, /restrict-only allowlist updated/);

  modal.querySelector('[data-node-inherit-access]').click();
  assert.equal(modal.querySelector('[data-node-inherit-access]').checked, false);
  modal.querySelector('[data-add-node-access]').click();
  const rows = modal.querySelectorAll('[data-node-access-row]');
  assert.equal(rows.length, 2);
  const added = rows[1];
  added.querySelector('[data-node-access-principal]').value = 'usr_milo';
  added.querySelector('[data-node-access-role]').value = 'app:doc_drawer:drawer_reader';
  modal.querySelector('[data-save-node-access]').click();
  await waitFor(() => savedNodeAccess.length === 1);
  assert.equal(savedNodeAccess[0].id, 'drn_folder');
  assert.equal(savedNodeAccess[0].payload.inheritAccess, false);
  assert.deepEqual(savedNodeAccess[0].payload.access, [
    { principalType: 'user', principalId: 'usr_demo', role: 'app:doc_drawer:drawer_admin' },
    { principalType: 'user', principalId: 'usr_milo', role: 'app:doc_drawer:drawer_reader' },
  ]);
});

test('Doc Drawer page shows approval workflow actions, unpublished notice and approval modal', async () => {
  const calls = [];
  const draftDetail = pageDetail({
    permissions: { canEdit: true, canManage: true, canReview: false, canPublish: false, canSubmit: true, canWithdraw: false, canApprove: false, canReject: false },
    workflow: { status: 'draft', canSubmit: true, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
  });
  stubDataSource({
    getDrawerNode: async () => draftDetail,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    drawerWorkflow: async (id, payload) => { calls.push({ id, payload }); return draftDetail; },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  let body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-doc-content h1'));
  assert.match(body.querySelector('[data-workflow-notice]').textContent, /not published yet/i);
  assert.ok(document.querySelector('[data-drawer-workflow="submit"]'));
  assert.equal(document.querySelector('[data-drawer-workflow="publish"]'), null);
  document.querySelector('[data-drawer-workflow="submit"]').click();
  await waitFor(() => calls.length === 1);
  assert.deepEqual(calls[0], { id: 'drn_page', payload: { action: 'submit', revisionId: 'drev_2', note: '' } });

  // In-review page: reviewer/admin sees Approve + Request changes; editor cannot edit.
  const reviewDetail = pageDetail({
    permissions: { canEdit: false, canManage: true, canReview: true, canPublish: true, canSubmit: false, canWithdraw: false, canApprove: true, canReject: true },
    canSave: false,
    workflow: { status: 'in_review', canSubmit: false, canWithdraw: false, canApprove: true, canReject: true, canPublish: false },
    revision: { ...pageDetail().revision, status: 'in_review', revisionNumber: 3, id: 'drev_3' },
    node: { ...pageDetail().node, currentRevisionId: 'drev_3' },
  });
  stubDataSource({ getDrawerNode: async () => reviewDetail });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-doc-content h1'));
  assert.ok(document.querySelector('[data-drawer-workflow="approve"]'));
  assert.ok(document.querySelector('[data-drawer-workflow="reject"]'));
  assert.equal(document.querySelector('a[href="#/drawer/pages/drn_page/edit"]'), null, 'in-review revision is not editable');
  document.querySelector('[data-drawer-workflow="approve"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Approve revision/);
  modal.querySelector('#drawer-workflow-note').value = 'Looks good';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => calls.length === 2);
  assert.deepEqual(calls[1], { id: 'drn_page', payload: { action: 'approve', revisionId: 'drev_3', note: 'Looks good' } });

  // Approved page: publish action available.
  const approvedDetail = pageDetail({
    permissions: { canEdit: true, canManage: true, canReview: true, canPublish: true, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false },
    workflow: { status: 'approved', canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: true },
    revision: { ...pageDetail().revision, status: 'approved', revisionNumber: 4, id: 'drev_4' },
    node: { ...pageDetail().node, currentRevisionId: 'drev_4' },
  });
  stubDataSource({ getDrawerNode: async () => approvedDetail });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-doc-content h1'));
  assert.ok(document.querySelector('[data-drawer-workflow="publish"]'));
  document.querySelector('[data-drawer-workflow="publish"]').click();
  await waitFor(() => calls.length === 3);
  assert.deepEqual(calls[2], { id: 'drn_page', payload: { action: 'publish', revisionId: 'drev_4', note: '' } });

  // Published reader view: no edit/workflow actions and no unpublished notice.
  const publishedDetail = pageDetail({
    permissions: { canEdit: false, canManage: false, canReview: false, canPublish: false, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false },
    canSave: false,
    workflow: { status: 'published' },
    revision: { ...pageDetail().revision, status: 'published', revisionNumber: 5, id: 'drev_5' },
    publishedRevision: { id: 'drev_5', revisionNumber: 5, title: 'VPN maintenance summary', status: 'published' },
    node: { ...pageDetail().node, currentRevisionId: 'drev_5', publishedRevisionId: 'drev_5' },
  });
  stubDataSource({ getDrawerNode: async () => publishedDetail });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-doc-content h1'));
  assert.match(body.querySelector('[data-workflow-status="published"]').textContent, /Published/);
  assert.equal(body.querySelector('[data-workflow-notice]'), null);
  assert.equal(document.querySelector('[data-drawer-workflow]'), null);
  assert.equal(document.querySelector('a[href="#/drawer/pages/drn_page/edit"]'), null);
});

test('Doc Drawer editor blocks in-review revisions and sends restricted flag on save', async () => {
  const inReview = pageDetail({
    revision: { ...pageDetail().revision, status: 'in_review', id: 'drev_3' },
    node: { ...pageDetail().node, currentRevisionId: 'drev_3' },
  });
  stubDataSource({ getDrawerNode: async () => inReview, listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }) });
  await renderDrawerEditorPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  let body = await waitFor(() => document.querySelector('[data-page-body]'));
  assert.match(body.textContent, /in review and cannot be edited/i);
  assert.equal(body.querySelector('[data-drawer-editor-host]'), null);

  const saved = [];
  stubDataSource({
    getDrawerNode: async () => pageDetail(),
    saveDrawerPage: async (id, payload) => { saved.push({ id, payload }); return pageDetail(); },
  });
  await renderDrawerEditorPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#drawer-edit-restricted'));
  body.querySelector('#drawer-edit-restricted').checked = true;
  document.querySelector('[data-action="save-page"]').click();
  await waitFor(() => saved.length === 1);
  assert.equal(saved[0].payload.restricted, true);
});


test('Doc Drawer upload modal lists allowed file types, OpenDocument support and effective size limit', async () => {
  stubDataSource({
    getDrawer: async () => drawerSummary,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  document.querySelector('[data-action="upload-file"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('[data-upload-limits]').textContent, /PNG image \(\.png\)/);
  assert.match(modal.querySelector('[data-upload-limits]').textContent, /OpenDocument text \(\.odt\)/);
  assert.match(modal.querySelector('[data-upload-limits]').textContent, /Word document \(\.docx\)/);
  assert.match(modal.querySelector('[data-upload-limits]').textContent, /draw\.io diagram \(\.drawio\)/);
  assert.match(modal.querySelector('[data-upload-limits]').textContent, /Maximum upload size: 2\.0 MB/);
  const accept = modal.querySelector('#drawer-file-input').getAttribute('accept');
  assert.equal(accept, '.png,.pdf,.odt,.docx,.drawio');
});


test('Doc Drawer signed snapshot manifests render PDF, audit and cryptographic signatures and support verify, create and signing actions', async () => {
  const originalCryptoDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'crypto');
  Object.defineProperty(globalThis, 'crypto', { value: webcrypto, configurable: true, writable: true });
  localStorage.clear();
  const hash = 'a'.repeat(64);
  const pdfSha = 'b'.repeat(64);
  const manifestRow = {
    id: 'dman_1', revisionId: 'drev_1', revisionNodeId: 'drn_page', revisionNumber: 1,
    title: 'VPN maintenance summary', message: 'Initial version', hash, status: 'active', active: true,
    createdAt: '2026-02-10T12:00:00Z', createdByName: 'Dana Demo',
    pdf: { filename: 'vpn-snapshot.pdf', sizeBytes: 1234, sha256: pdfSha },
    signatures: [],
    verification: {
      valid: true, contentValid: true, revisionValid: true, pdfValid: true, signatureValid: true,
      status: 'active', active: true, auditSignatureCount: 1, cryptoSignatureCount: 1, validCryptoSignatureCount: 1, issues: [],
      signatures: [
        { id: 'dsig_a', type: 'audit', action: 'approved', byName: 'Paul Publisher', role: 'Publisher', at: '2026-02-10T11:30:00Z', selfApproved: false, signedHash: hash, valid: true, revoked: false },
        { id: 'dsig_c', type: 'crypto', algorithm: 'ES256', keyLabel: 'Browser key', keyFingerprint: 'c'.repeat(64), byName: 'Paul Publisher', role: 'Publisher', at: '2026-02-10T11:40:00Z', signedHash: hash, valid: true, revoked: false },
      ],
    },
  };
  const base = pageDetail();
  const publishedRevision = { ...base.revision, id: 'drev_2', revisionNumber: 2, hash: 'd'.repeat(64), status: 'published' };
  const page = {
    ...base,
    node: { ...base.node, currentRevisionId: 'drev_2', publishedRevisionId: 'drev_2' },
    revision: publishedRevision,
    publishedRevision,
    permissions: { ...base.permissions, canCreateManifest: true, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    accessMap: { ...base.accessMap, manifest_create: true, manifest_sign: true, manifest_revoke: true, manifest_verify: true, download: true, publish: false },
    workflow: { status: 'published' },
    revisions: [
      { ...base.revisions[0], id: 'drev_2', revisionNumber: 2, hash: 'd'.repeat(64), status: 'published', isCurrent: true },
    ],
    manifests: [],
  };
  const calls = { verify: [], create: [], sign: [], revoke: [], revokeSig: [] };
  stubDataSource({
    getDrawerNode: async () => page,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async () => ({ comments: [], permissions: { canComment: false, canResolve: false }, revisionId: 'drev_2' }),
    listDrawerManifests: async (nodeId) => {
      assert.equal(nodeId, 'drn_page');
      return { nodeId, drawerId: 'drw_1', revisionId: 'drev_2', total: 1, manifests: [manifestRow], permissions: { canCreate: true, canSign: true, canManage: true, canSeeDrafts: true } };
    },
    verifyDrawerManifest: async (id) => { calls.verify.push(id); return { id, hash, status: 'active', verification: { valid: true } }; },
    createDrawerManifest: async (nodeId, payload) => { calls.create.push({ nodeId, payload }); return manifestRow; },
    addDrawerManifestSignature: async (id, payload) => { calls.sign.push({ id, payload }); return manifestRow; },
    revokeDrawerManifest: async (id, payload) => { calls.revoke.push({ id, payload }); return { ...manifestRow, status: 'revoked', active: false }; },
    revokeDrawerManifestSignature: async (id, sigId, payload) => { calls.revokeSig.push({ id, sigId, payload }); return manifestRow; },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-drawer-manifest="dman_1"]'));
  const manifestsCard = card.closest('[data-drawer-manifests-card]');
  assert.match(manifestsCard.textContent, /Signed snapshots/);
  assert.match(card.textContent, /PDF snapshot/);
  assert.match(card.textContent, /Manifest verified/);
  assert.match(card.textContent, /vpn-snapshot\.pdf/);
  assert.match(card.querySelector('[data-manifest-audit-signatures]').textContent, /Approval audit signature/);
  assert.match(card.querySelector('[data-manifest-audit-signatures]').textContent, /Identity audit record only; not a cryptographic signature/);
  assert.match(card.querySelector('[data-manifest-audit-signatures]').textContent, /Paul Publisher \(Publisher\)/);
  assert.match(card.querySelector('[data-manifest-crypto-signatures]').textContent, /Cryptographic signature ES256/);
  assert.match(card.querySelector('[data-manifest-crypto-signatures]').textContent, /Verified/);
  assert.match(card.querySelector('[data-manifest-crypto-signatures]').textContent, /Browser key/);
  assert.equal(card.querySelector('[data-drawer-manifest-pdf="dman_1"]').getAttribute('href'), '/api/drawer/manifests/dman_1/pdf?download=1');
  assert.equal(card.querySelector('[data-drawer-manifest-bundle="dman_1"]').getAttribute('href'), '/api/drawer/manifests/dman_1/bundle');

  // Verify action reloads the manifest with the server result.
  card.querySelector('[data-drawer-manifest-verify="dman_1"]').click();
  await waitFor(() => calls.verify.length === 1);
  assert.equal(calls.verify[0], 'dman_1');

  // Create manifest modal posts the selected revision without a PDF.
  document.querySelector('[data-drawer-manifest-new]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Create snapshot manifest/);
  assert.equal(modal.querySelector('#drawer-manifest-revision').value, 'drev_2');
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => calls.create.length === 1);
  assert.deepEqual(calls.create[0], { nodeId: 'drn_page', payload: { revisionId: 'drev_2' } });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Browser Web Crypto ECDSA P-256 signing posts a detached raw signature and public JWK.
  document.querySelector('[data-drawer-manifest="dman_1"] [data-drawer-manifest-sign="dman_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /browser-generated ECDSA P-256/);
  modal.querySelector('#drawer-manifest-key-label').value = 'Verification browser key';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => calls.sign.length === 1);
  assert.equal(calls.sign[0].id, 'dman_1');
  assert.equal(calls.sign[0].payload.algorithm, 'ES256');
  assert.equal(calls.sign[0].payload.keyLabel, 'Verification browser key');
  assert.equal(Buffer.from(calls.sign[0].payload.signatureBase64, 'base64').length, 64);
  assert.equal(calls.sign[0].payload.publicKeyJwk.kty, 'EC');
  assert.equal(calls.sign[0].payload.publicKeyJwk.crv, 'P-256');
  assert.ok(calls.sign[0].payload.publicKeyJwk.x && calls.sign[0].payload.publicKeyJwk.y);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Revoke signature and manifest modals require and submit reasons.
  document.querySelector('[data-drawer-manifest="dman_1"] [data-drawer-manifest-revoke-signature="dsig_c"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('#drawer-manifest-sig-revoke-reason').value = 'Key rotated';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => calls.revokeSig.length === 1);
  assert.deepEqual(calls.revokeSig[0], { id: 'dman_1', sigId: 'dsig_c', payload: { reason: 'Key rotated' } });
  await waitFor(() => !document.querySelector('.modal.show'));
  document.querySelector('[data-drawer-manifest="dman_1"] [data-drawer-manifest-revoke="dman_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('#drawer-manifest-revoke-reason').value = 'Superseded snapshot';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => calls.revoke.length === 1);
  assert.deepEqual(calls.revoke[0], { id: 'dman_1', payload: { reason: 'Superseded snapshot' } });
  if (originalCryptoDescriptor) {
    Object.defineProperty(globalThis, 'crypto', originalCryptoDescriptor);
  } else {
    delete globalThis.crypto;
  }
});

test('Doc Drawer snapshot manifest without PDF distinguishes audit-only signatures and attaches a PDF snapshot', async () => {
  const originalFileReader = globalThis.FileReader;
  globalThis.FileReader = class {
    readAsDataURL() {
      this.result = 'data:application/pdf;base64,JVBERi0xLjQgdGVzdA==';
      if (typeof this.onload === 'function') this.onload();
    }
  };
  try {
    const hash = 'e'.repeat(64);
    const auditOnly = {
      id: 'dman_2', revisionId: 'drev_2', revisionNumber: 2, title: 'VPN maintenance summary', hash,
      status: 'active', active: true, createdAt: '2026-02-10T13:00:00Z', createdByName: 'Dana Demo', pdf: null, signatures: [],
      verification: {
        valid: true, contentValid: true, revisionValid: true, pdfValid: true, signatureValid: true,
        status: 'active', active: true, auditSignatureCount: 2, cryptoSignatureCount: 0, validCryptoSignatureCount: 0, issues: [],
        signatures: [
          { id: 'dsig_only', type: 'audit', action: 'approved', byName: 'Paul Publisher', role: 'Publisher', at: '2026-02-10T12:30:00Z', selfApproved: false, signedHash: hash, valid: true, revoked: false },
        ],
      },
    };
    const base = pageDetail();
    const approvedRevision = { ...base.revision, id: 'drev_3', revisionNumber: 3, hash: 'f'.repeat(64), status: 'approved' };
    const page = {
      ...base,
      node: { ...base.node, currentRevisionId: 'drev_3', publishedRevisionId: 'drev_2' },
      revision: approvedRevision,
      publishedRevision: { ...base.revision, id: 'drev_2', status: 'published' },
      permissions: { ...base.permissions, canCreateManifest: true, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: true },
      accessMap: { ...base.accessMap, manifest_create: true, manifest_sign: true, manifest_revoke: true, manifest_verify: true, download: true, publish: true },
      workflow: { status: 'approved', canPublish: true },
      revisions: [{ ...base.revisions[0], id: 'drev_3', revisionNumber: 3, hash: 'f'.repeat(64), status: 'approved', isCurrent: true }],
      manifests: [],
    };
    const attachCalls = [];
    stubDataSource({
      getDrawerNode: async () => page,
      listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
      listDrawerComments: async () => ({ comments: [], permissions: { canComment: false, canResolve: false }, revisionId: 'drev_3' }),
      listDrawerManifests: async (nodeId) => ({ nodeId, drawerId: 'drw_1', revisionId: 'drev_3', total: 1, manifests: [auditOnly], permissions: { canCreate: true, canSign: true, canManage: true, canSeeDrafts: true } }),
      attachDrawerManifestPdf: async (id, payload) => { attachCalls.push({ id, payload }); return { ...auditOnly, pdf: { filename: 'printed.pdf', sizeBytes: 13, sha256: '1'.repeat(64) } }; },
    });
    await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
    const card = await waitFor(() => document.querySelector('[data-drawer-manifest="dman_2"]'));
    assert.match(card.textContent, /No PDF attached/);
    assert.match(card.querySelector('[data-manifest-audit-signatures]').textContent, /Approval audit signature/);
    assert.match(card.querySelector('[data-manifest-crypto-signatures]').textContent, /No cryptographic signatures yet/);
    assert.equal(card.querySelector('[data-drawer-manifest-pdf="dman_2"]'), null);
    const attachBtn = card.querySelector('[data-drawer-manifest-attach-pdf="dman_2"]');
    assert.ok(attachBtn);
    attachBtn.click();
    const modal = await waitFor(() => document.querySelector('.modal.show'));
    const input = modal.querySelector('#drawer-manifest-attach-pdf');
    const file = new File(['%PDF-1.4 test'], 'printed.pdf', { type: 'application/pdf' });
    Object.defineProperty(input, 'files', { value: [file], configurable: true });
    modal.querySelector('[data-drawer-modal-submit]').click();
    await waitFor(() => attachCalls.length === 1);
    assert.deepEqual(attachCalls[0], {
      id: 'dman_2',
      payload: { pdfBase64: 'JVBERi0xLjQgdGVzdA==', pdfFilename: 'printed.pdf' },
    });
  } finally {
    globalThis.FileReader = originalFileReader;
  }
});

test('Doc Drawer draw.io embeds render offline SVG in pages and show clear errors without rendering fenced examples', async () => {
  const base = pageDetail();
  const diagramMarkdown = "# Architecture\n\n:::drawio{\"fileId\":\"drf_diagram\",\"caption\":\"Service map\",\"height\":360}\n\n```\n:::drawio{\"fileId\":\"drf_code\"}\n```\n";
  const publishedRevision = { ...base.revision, status: 'published', markdown: diagramMarkdown };
  const basePage = {
    ...base,
    node: { ...base.node, currentRevisionId: 'drev_2', publishedRevisionId: 'drev_2' },
    revision: publishedRevision,
    publishedRevision,
    permissions: { ...base.permissions, canCreateManifest: false, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    workflow: { status: 'published' },
    revisions: [{ ...base.revisions[0], id: 'drev_2', revisionNumber: 2, hash: 'd'.repeat(64), status: 'published', isCurrent: true }],
    manifests: [],
  };
  let currentPage = basePage;
  let diagramCalls = [];
  stubDataSource({
    getDrawerNode: async () => currentPage,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async () => ({ comments: [], permissions: { canComment: false, canResolve: false }, revisionId: 'drev_2' }),
    listDrawerManifests: async (nodeId) => ({ nodeId, drawerId: 'drw_1', revisionId: 'drev_2', total: 0, manifests: [], permissions: { canCreate: false, canSign: false, canManage: false, canSeeDrafts: false } }),
    getDrawerDiagram: async (fileId) => {
      diagramCalls.push(fileId);
      if (fileId === 'drf_diagram') {
        return { fileId, filename: 'architecture.drawio', svg: '<svg xmlns="http://www.w3.org/2000/svg" data-test-drawio="1" width="120" height="50"><rect width="100" height="40" fill="#dae8fc"/></svg>', width: 120, height: 50, title: 'Service map', warnings: [] };
      }
      if (fileId === 'drf_bad') throw new Error('Unable to render draw.io diagram: broken XML');
      throw new Error('The requested resource was not found.');
    },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const figure = await waitFor(() => document.querySelector('[data-drawio-embed][data-drawio-file-id="drf_diagram"]'));
  await waitFor(() => figure.querySelector('[data-drawio-svg="drf_diagram"]'));
  assert.match(figure.textContent, /Service map/);
  assert.match(figure.textContent, /Download \.drawio/);
  assert.equal(figure.querySelector('[data-drawio-download]').getAttribute('href'), '/api/drawer/files/drf_diagram/content?download=1');
  assert.ok(figure.querySelector('.tt-drawio-canvas svg[data-test-drawio="1"]'), 'sanitized SVG rendered offline in page view');
  assert.equal(figure.dataset.drawioLoaded, '1');
  assert.equal(figure.querySelector('svg').style.maxHeight, '360px');
  assert.equal(document.querySelector('[data-drawio-embed][data-drawio-file-id="drf_code"]'), null, 'fenced drawio example remains code');

  // Missing/corrupt diagram and malformed embed blocks show clear errors.
  currentPage = { ...basePage, revision: { ...publishedRevision, markdown: ':::drawio{"fileId":"drf_bad"}\n\n:::drawio{"fileId":"drf_missing"}\n\n:::drawio{bad}' } };
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const badFigure = await waitFor(() => document.querySelector('[data-drawio-embed][data-drawio-file-id="drf_bad"]'));
  const badError = await waitFor(() => badFigure.querySelector('[data-drawio-error="drf_bad"]'));
  assert.match(badError.textContent, /Unable to render draw\.io diagram: broken XML/);
  assert.equal(badFigure.dataset.drawioError, '1');
  const missingFigure = await waitFor(() => document.querySelector('[data-drawio-embed][data-drawio-file-id="drf_missing"]'));
  const missingError = await waitFor(() => missingFigure.querySelector('[data-drawio-error="drf_missing"]'));
  assert.match(missingError.textContent, /The requested resource was not found/);
  const malformed = await waitFor(() => document.querySelector('[data-drawio-embed-error]:not([data-drawio-error])'));
  assert.match(malformed.textContent, /Invalid draw\.io embed/);
  assert.ok(diagramCalls.includes('drf_bad') && diagramCalls.includes('drf_missing'));
});

test('Doc Drawer file page previews draw.io diagrams as rendered SVG and shows a clear error when invalid', async () => {
  const fileNode = {
    node: { id: 'drn_diagram', drawerId: 'drw_1', parentId: null, type: 'file', title: 'Architecture diagram', restricted: false, currentFileId: 'drf_diagram', children: [], breadcrumbs: [] },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', archived: false },
    permissions: { canEdit: true, canManage: true },
    file: { id: 'drf_diagram', filename: 'architecture.drawio', extension: 'drawio', mime: 'application/xml; charset=utf-8', sizeBytes: 512, sha256: 'abc123def456', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' },
    files: [{ id: 'drf_diagram', filename: 'architecture.drawio', extension: 'drawio', mime: 'application/xml; charset=utf-8', sizeBytes: 512, sha256: 'abc123def456', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' }],
    limits: { effectiveMaxBytes: 1048576 },
  };
  let shouldFail = false;
  stubDataSource({
    getDrawerNode: async () => fileNode,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    getDrawerDiagram: async () => {
      if (shouldFail) throw new Error('Unable to render draw.io diagram: invalid XML');
      return { fileId: 'drf_diagram', filename: 'architecture.drawio', svg: '<svg xmlns="http://www.w3.org/2000/svg" data-test-drawio-file="1"><rect width="80" height="30"/></svg>', width: 80, height: 30, title: 'Architecture', warnings: ['This file contains 2 diagram pages; the first page is rendered.'] };
    },
  });
  await renderDrawerFilePage({ params: { id: 'drn_diagram' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-drawio-file-preview] svg[data-test-drawio-file="1"]'));
  assert.match(body.textContent, /architecture\.drawio/);
  assert.match(body.textContent, /This file contains 2 diagram pages/);
  assert.equal(body.querySelector('.tt-drawer-file-frame'), null);
  shouldFail = true;
  await renderDrawerFilePage({ params: { id: 'drn_diagram' }, query: {}, isCurrent: () => true });
  const error = await waitFor(() => document.querySelector('[data-drawio-file-error]'));
  assert.match(error.textContent, /Unable to render draw\.io diagram: invalid XML/);
});

test('Doc Drawer editor inserts a draw.io embed block from an uploaded diagram with caption and height', async () => {
  const saved = [];
  const diagramCalls = [];
  stubDataSource({
    getDrawerNode: async () => pageDetail(),
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerDiagrams: async (drawerId) => {
      diagramCalls.push(drawerId);
      return { drawerId, diagrams: [{ nodeId: 'drn_diagram', fileId: 'drf_diagram', title: 'Architecture diagram', filename: 'architecture.drawio' }], total: 1 };
    },
    saveDrawerPage: async (id, payload) => { saved.push({ id, payload }); return pageDetail(); },
  });
  await renderDrawerEditorPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#drawer-edit-title'));
  let mode = 'wysiwyg';
  try {
    await waitFor(() => {
      const fb = body.querySelector('[data-drawer-editor-fallback]');
      const host = body.querySelector('[data-drawer-editor-host]');
      if (!fb.hidden) { mode = 'fallback'; return true; }
      if (host.querySelector('.milkdown') || host.querySelector('[contenteditable]')) return true;
      return false;
    }, { timeout: 7000 });
  } catch (error) {
    mode = 'fallback';
  }
  if (mode === 'fallback') {
    const fb = body.querySelector('[data-drawer-editor-fallback]');
    fb.hidden = false;
    fb.value = '# VPN maintenance summary\n\nExisting draft text.';
  }
  document.querySelector('[data-action="insert-drawio"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Insert draw\.io diagram/);
  assert.match(modal.textContent, /Architecture diagram \(architecture\.drawio\)/);
  modal.querySelector('#drawer-insert-drawio-file').value = 'drf_diagram';
  modal.querySelector('#drawer-insert-drawio-caption').value = 'Architecture';
  modal.querySelector('#drawer-insert-drawio-height').value = '360';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => !document.querySelector('.modal.show'));
  assert.deepEqual(diagramCalls, ['drw_1']);
  document.querySelector('[data-action="save-page"]').click();
  await waitFor(() => saved.length === 1);
  assert.match(saved[0].payload.markdown, /:::drawio\{"fileId":"drf_diagram","caption":"Architecture","height":360\}/);
});

test('Doc Drawer connector embeds render snapshot data and live proxied tables, HTML iframes and errors', async () => {
  const base = pageDetail();
  const markdown = "# Connector page\n\n:::connector{\"connector\":\"dcon_json\",\"operation\":\"items\",\"params\":{\"q\":\"hello\"},\"mode\":\"snapshot\",\"title\":\"Frozen items\"}\n\n:::connector{\"connector\":\"dcon_json\",\"operation\":\"items\",\"params\":{\"q\":\"hello\"},\"mode\":\"live\",\"title\":\"Live items\"}\n\n:::connector{\"connector\":\"dcon_html\",\"operation\":\"page\",\"mode\":\"live\",\"title\":\"HTML feed\"}\n\n:::connector{\"connector\":\"dcon_bad\",\"operation\":\"items\",\"mode\":\"live\"}\n\n```\n:::connector{\"connector\":\"dcon_code\",\"operation\":\"items\",\"mode\":\"live\"}\n```\n";
  const snapshotEntry = {
    key: 'line:3', connectorId: 'dcon_json', connectorName: 'Mock JSON', type: 'http_json', operation: 'items', title: 'Frozen items', mode: 'snapshot', fetchedAt: '2026-02-10T12:00:00Z', truncated: false,
    payload: { kind: 'table', columns: [{ key: 'id', label: 'ID' }, { key: 'name', label: 'Name' }], rows: [{ id: '1', name: 'Snapshot row' }], total: 1, truncated: false },
  };
  const publishedRevision = { ...base.revision, status: 'published', markdown, connectorSnapshots: [snapshotEntry] };
  const page = {
    ...base,
    node: { ...base.node, currentRevisionId: 'drev_2', publishedRevisionId: 'drev_2' },
    revision: publishedRevision,
    publishedRevision,
    permissions: { ...base.permissions, canCreateManifest: false, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    workflow: { status: 'published' },
    revisions: [{ ...base.revisions[0], id: 'drev_2', revisionNumber: 2, hash: 'd'.repeat(64), status: 'published', isCurrent: true }],
    manifests: [],
  };
  const invokeCalls = [];
  stubDataSource({
    getDrawerNode: async () => page,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async () => ({ comments: [], permissions: { canComment: false, canResolve: false }, revisionId: 'drev_2' }),
    listDrawerManifests: async (nodeId) => ({ nodeId, drawerId: 'drw_1', revisionId: 'drev_2', total: 0, manifests: [], permissions: { canCreate: false, canSign: false, canManage: false, canSeeDrafts: false } }),
    invokeDrawerConnector: async (nodeId, connectorId, payload) => {
      invokeCalls.push({ nodeId, connectorId, payload });
      if (connectorId === 'dcon_json') {
        return { key: null, connectorId, connectorName: 'Mock JSON', type: 'http_json', operation: 'items', title: 'Items', mode: 'live', fetchedAt: '2026-02-10T12:05:00Z', truncated: false, payload: { kind: 'table', columns: [{ key: 'id', label: 'ID' }, { key: 'name', label: 'Name' }], rows: [{ id: '2', name: 'Live row' }], total: 1, truncated: false } };
      }
      if (connectorId === 'dcon_html') {
        return { key: null, connectorId, connectorName: 'Mock HTML', type: 'html', operation: 'page', title: 'External page', mode: 'live', fetchedAt: '2026-02-10T12:06:00Z', payload: { kind: 'html', html: '<h1>Remote</h1><a href="https://example.com/docs" rel="noopener noreferrer" target="_blank">Docs</a>', truncated: false } };
      }
      const error = new Error('The external connector returned HTTP 500.');
      error.status = 502;
      throw error;
    },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const snapshotFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-key="line:3"]'));
  await waitFor(() => snapshotFigure.dataset.connectorLoaded === '1');
  assert.match(snapshotFigure.textContent, /Snapshot/);
  assert.match(snapshotFigure.textContent, /Frozen items/);
  assert.match(snapshotFigure.textContent, /Snapshot row/);
  const liveFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-key="line:5"]'));
  await waitFor(() => liveFigure.dataset.connectorLoaded === '1');
  assert.match(liveFigure.textContent, /Live data/);
  assert.match(liveFigure.textContent, /Live items/);
  assert.match(liveFigure.textContent, /Live row/);
  assert.ok(liveFigure.querySelector('table'), 'JSON data rendered through a table');
  assert.equal(invokeCalls.filter((c) => c.payload.mode === 'snapshot').length, 0, 'snapshot does not call the live proxy');
  const liveCall = invokeCalls.find((c) => c.connectorId === 'dcon_json');
  assert.deepEqual(liveCall, { nodeId: 'drn_page', connectorId: 'dcon_json', payload: { operation: 'items', params: { q: 'hello' }, mode: 'live' } });
  const htmlFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-id="dcon_html"]'));
  const frame = await waitFor(() => htmlFigure.querySelector('iframe[data-connector-html-frame]'));
  await waitFor(() => frame.getAttribute('srcdoc') || frame.srcdoc);
  assert.equal(frame.getAttribute('sandbox'), '');
  assert.match(frame.getAttribute('srcdoc') || frame.srcdoc || '', /<h1>Remote<\/h1>/);
  const badFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-id="dcon_bad"]'));
  const badError = await waitFor(() => badFigure.querySelector('[data-connector-error="dcon_bad"]'));
  assert.match(badError.textContent, /The external connector returned HTTP 500/);
  assert.equal(badFigure.dataset.connectorError, '1');
  assert.equal(document.querySelector('[data-connector-embed][data-connector-id="dcon_code"]'), null, 'fenced connector example remains code');
});

test('Doc Drawer connector manager creates, tests and audits admin-managed connectors with write-only credentials', async () => {
  const created = [];
  const tested = [];
  const connector = {
    id: 'dcon_1', name: 'Mock Jira', type: 'jira', description: 'Jira issues', baseUrl: 'https://jira.example.test', authMode: 'basic', apiKeyHeader: '', headers: {}, operations: [{ id: 'search', label: 'Search JQL', method: 'GET', path: '/rest/api/2/search', event: [] }], rateLimitPerMinute: 30, active: true, hasCredentials: true, lastTest: { at: '2026-02-10T12:00:00Z', ok: true, operation: 'search', rowCount: 2 },
    createdByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', updatedAt: '2026-02-10T10:00:00Z',
  };
  stubDataSource({
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
    listDrawerConnectors: async () => ({ connectors: [connector], total: 1, permissions: { canManage: true }, security: { allowedRequestHeaders: ['Accept', 'X-API-Version'], allowedApiKeyHeaders: ['X-API-Key'], rateLimitPerMinute: 30 } }),
    listDrawerConnectorAudit: async () => ({ items: [{ id: 'dca_1', action: 'connector_created', connectorId: 'dcon_1', connectorName: 'Mock Jira', summary: 'Connector "Mock Jira" created (jira).', byName: 'Dana Demo', ok: true, at: '2026-02-10T10:00:00Z' }], total: 1 }),
    createDrawerConnector: async (payload) => { created.push(payload); return { ...connector, id: 'dcon_2', name: payload.name }; },
    testDrawerConnector: async (id, payload) => {
      tested.push({ id, payload });
      return { key: null, connectorId: id, connectorName: 'Mock Jira', type: 'jira', operation: 'search', title: 'Search JQL', mode: 'test', fetchedAt: '2026-02-10T12:00:00Z', payload: { kind: 'table', columns: [{ key: 'key', label: 'Key' }], rows: [{ key: 'OPS-1' }], total: 1, truncated: false } };
    },
    listDrawerConnectorOptions: async () => ({ connectors: [] }),
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-card'));
  assert.ok(document.querySelector('[data-action="manage-connectors"]'));
  document.querySelector('[data-action="manage-connectors"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const row = await waitFor(() => modal.querySelector('[data-connector-id="dcon_1"]'));
  assert.match(row.textContent, /Mock Jira/);
  assert.match(row.textContent, /Jira/);
  assert.match(row.textContent, /Auth: basic/);
  assert.match(row.textContent, /Last test OK/);
  assert.match(modal.querySelector('[data-connector-audit-table]').textContent, /Connector "Mock Jira" created/);

  // Test existing connector through the proxy test action.
  row.querySelector('[data-connector-test-row="dcon_1"]').click();
  await waitFor(() => tested.length === 1);
  assert.equal(tested[0].id, 'dcon_1');
  await waitFor(() => modal.querySelector('[data-connector-test-result]').textContent.includes('1 row(s)'));

  // Create a new connector with write-only bearer credentials; no existing secret is prefilled.
  modal.querySelector('[data-connector-new]').click();
  const form = await waitFor(() => modal.querySelector('[data-connector-form]'));
  assert.equal(form.querySelector('#connector-cred-token').value, '');
  form.querySelector('#connector-name').value = 'New API feed';
  form.querySelector('#connector-type').value = 'http_json';
  form.querySelector('#connector-base-url').value = 'https://api.example.test';
  form.querySelector('#connector-description').value = 'JSON feed';
  form.querySelector('#connector-auth-mode').value = 'bearer';
  form.querySelector('#connector-cred-token').value = 'tok-new';
  form.querySelector('#connector-headers').value = '{"X-API-Version":"2"}';
  form.querySelector('#connector-operations').value = '[{"id":"items","label":"Items","method":"GET","path":"/items","query":{},"dataPath":"items","columns":[{"key":"id","label":"ID"}],"requiredParams":[]}]';
  modal.querySelector('[data-connector-save]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'New API feed');
  assert.equal(created[0].type, 'http_json');
  assert.equal(created[0].authMode, 'bearer');
  assert.deepEqual(created[0].credentials, { token: 'tok-new' });
  assert.deepEqual(created[0].headers, { 'X-API-Version': '2' });
  assert.equal(created[0].operations[0].id, 'items');
});

test('Doc Drawer editor inserts connector snapshot/live blocks from configured connector options', async () => {
  const saved = [];
  const optionsCalls = [];
  stubDataSource({
    getDrawerNode: async () => pageDetail(),
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerConnectorOptions: async () => {
      optionsCalls.push(true);
      return { connectors: [
        { id: 'dcon_json', name: 'Mock JSON', type: 'http_json', description: 'JSON feed', operations: [{ id: 'items', label: 'List items', requiredParams: ['q'], allowedParams: ['q'] }] },
        { id: 'scope_crepe.project_items', name: 'Scope Crepe project items', type: 'scope_crepe', description: 'Project items', builtin: true, operations: [{ id: 'items', label: 'Project items table', requiredParams: ['projectId'], allowedParams: ['projectId', 'type', 'status'] }] },
      ], total: 2 };
    },
    listDrawerDiagrams: async () => ({ diagrams: [], total: 0 }),
    saveDrawerPage: async (id, payload) => { saved.push({ id, payload }); return pageDetail(); },
  });
  await renderDrawerEditorPage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#drawer-edit-title'));
  let mode = 'wysiwyg';
  try {
    await waitFor(() => {
      const fb = body.querySelector('[data-drawer-editor-fallback]');
      const host = body.querySelector('[data-drawer-editor-host]');
      if (!fb.hidden) { mode = 'fallback'; return true; }
      if (host.querySelector('.milkdown') || host.querySelector('[contenteditable]')) return true;
      return false;
    }, { timeout: 7000 });
  } catch (error) {
    mode = 'fallback';
  }
  if (mode === 'fallback') {
    const fb = body.querySelector('[data-drawer-editor-fallback]');
    fb.hidden = false;
    fb.value = '# Connector draft\n\nIntro text.';
  }
  document.querySelector('[data-action="insert-connector"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Insert connector embed/);
  assert.match(modal.textContent, /Mock JSON \(http_json\)/);
  modal.querySelector('#drawer-insert-connector-id').value = 'dcon_json';
  modal.querySelector('#drawer-insert-connector-id').dispatchEvent(new Event('change'));
  await waitFor(() => modal.querySelector('#drawer-insert-connector-operation').value === 'items');
  modal.querySelector('#drawer-insert-connector-mode').value = 'snapshot';
  modal.querySelector('#drawer-insert-connector-title').value = 'Frozen items';
  modal.querySelector('#drawer-insert-connector-params').value = '{"q":"hello"}';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => !document.querySelector('.modal.show'));
  // Insert a built-in Scope Crepe connector block using top-level project filter fields.
  document.querySelector('[data-action="insert-connector"]').click();
  const builtinModal = await waitFor(() => document.querySelector('.modal.show'));
  builtinModal.querySelector('#drawer-insert-connector-id').value = 'scope_crepe.project_items';
  builtinModal.querySelector('#drawer-insert-connector-id').dispatchEvent(new Event('change'));
  await waitFor(() => builtinModal.querySelector('#drawer-insert-connector-operation').value === 'items');
  builtinModal.querySelector('#drawer-insert-connector-mode').value = 'snapshot';
  builtinModal.querySelector('#drawer-insert-connector-title').value = 'Scoped items';
  builtinModal.querySelector('#drawer-insert-connector-params').value = '{"projectId":"prj_1","type":"story"}';
  builtinModal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => !document.querySelector('.modal.show'));
  assert.equal(optionsCalls.length, 2);
  document.querySelector('[data-action="save-page"]').click();
  await waitFor(() => saved.length === 1);
  assert.match(saved[0].payload.markdown, /:::connector\{"connector":"dcon_json","operation":"items","mode":"snapshot","title":"Frozen items","params":\{"q":"hello"\}\}/);
  assert.match(saved[0].payload.markdown, /:::connector\{"connector":"scope_crepe.project_items","mode":"snapshot","title":"Scoped items","projectId":"prj_1","type":"story"\}/);
});

test('Doc Drawer built-in Scope Crepe connector embeds render scoped project item snapshot and live backlog tables', async () => {
  const base = pageDetail();
  const markdown = "# Scope connector page\n\n:::connector{\"connector\":\"scope_crepe.project_items\",\"projectId\":\"prj_1\",\"mode\":\"snapshot\",\"title\":\"Scoped items\"}\n\n:::connector{\"connector\":\"scope_crepe.backlog\",\"projectId\":\"prj_1\",\"order\":\"reference\",\"direction\":\"desc\",\"mode\":\"live\",\"title\":\"Live backlog\"}\n";
  const snapshotEntry = {
    key: 'line:3', connectorId: 'scope_crepe.project_items', connectorName: 'Scope Crepe project items', type: 'scope_crepe', operation: 'items', title: 'Scoped items', mode: 'snapshot', fetchedAt: '2026-02-10T12:00:00Z', truncated: false,
    payload: { kind: 'table', columns: [{ key: 'reference', label: 'Reference' }, { key: 'title', label: 'Title' }, { key: 'statusLabel', label: 'Status' }], rows: [{ reference: 'SC-0001', title: 'Scoped snapshot story', statusLabel: 'Ready' }], total: 1, truncated: false },
  };
  const publishedRevision = { ...base.revision, status: 'published', markdown, connectorSnapshots: [snapshotEntry] };
  const page = {
    ...base,
    node: { ...base.node, currentRevisionId: 'drev_2', publishedRevisionId: 'drev_2' },
    revision: publishedRevision,
    publishedRevision,
    permissions: { ...base.permissions, canCreateManifest: false, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
    workflow: { status: 'published' },
    revisions: [{ ...base.revisions[0], id: 'drev_2', revisionNumber: 2, hash: 'd'.repeat(64), status: 'published', isCurrent: true }],
    manifests: [],
  };
  const calls = [];
  stubDataSource({
    getDrawerNode: async () => page,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async () => ({ comments: [], permissions: { canComment: false, canResolve: false }, revisionId: 'drev_2' }),
    listDrawerManifests: async (nodeId) => ({ nodeId, drawerId: 'drw_1', revisionId: 'drev_2', total: 0, manifests: [], permissions: { canCreate: false, canSign: false, canManage: false, canSeeDrafts: false } }),
    invokeDrawerConnector: async (nodeId, connectorId, payload) => {
      calls.push({ nodeId, connectorId, payload });
      assert.equal(connectorId, 'scope_crepe.backlog');
      return { key: null, connectorId, connectorName: 'Scope Crepe project backlog', type: 'scope_crepe', operation: 'items', title: 'Live backlog', mode: 'live', fetchedAt: '2026-02-10T12:05:00Z', truncated: false, payload: { kind: 'table', columns: [{ key: 'reference', label: 'Reference' }, { key: 'title', label: 'Title' }], rows: [{ reference: 'SC-0002', title: 'Live backlog story' }], total: 1, truncated: false } };
    },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const snapshotFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-key="line:3"]'));
  await waitFor(() => snapshotFigure.dataset.connectorLoaded === '1');
  assert.match(snapshotFigure.textContent, /Snapshot/);
  assert.match(snapshotFigure.textContent, /Scoped items/);
  assert.match(snapshotFigure.textContent, /Scoped snapshot story/);
  const liveFigure = await waitFor(() => document.querySelector('[data-connector-embed][data-connector-key="line:5"]'));
  await waitFor(() => liveFigure.dataset.connectorLoaded === '1');
  assert.match(liveFigure.textContent, /Live data/);
  assert.match(liveFigure.textContent, /Live backlog/);
  assert.match(liveFigure.textContent, /Live backlog story/);
  assert.equal(calls.length, 1, 'snapshot built-in block does not invoke live proxy');
  assert.deepEqual(calls[0], {
    nodeId: 'drn_page',
    connectorId: 'scope_crepe.backlog',
    payload: { operation: 'items', params: { projectId: 'prj_1', order: 'reference', direction: 'desc' }, mode: 'live' },
  });
});

test('bad drawer and page URLs render 404 pages with hydrated Doc Drawer navigation', async () => {
  stubDataSource({
    getDrawer: async () => { const error = new Error('Drawer not found.'); error.status = 404; throw error; },
    getDrawerNode: async () => { const error = new Error('Page not found.'); error.status = 404; throw error; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_missing' }, path: '/drawer/drawers/drw_missing', query: {}, isCurrent: () => true });
  assert.equal(document.querySelector('[data-page-title]').textContent, 'Drawer not found');
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Doc Drawer');
  let sidebar = document.querySelector('.tt-sidebar');
  assert.equal(sidebar.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.doesNotMatch(sidebar.textContent, /Loading project navigation/);
  assert.ok(sidebar.querySelector('[data-tree-root-switcher]'));
  assert.match(sidebar.textContent, /Service Docs/);
  let card = document.querySelector('[data-error-page]');
  assert.equal(card.dataset.errorCode, '404');
  assert.equal(card.querySelector('[data-error-main-app]').getAttribute('href'), '#/dashboard');
  assert.equal(card.querySelector('[data-error-back]').getAttribute('href'), '#/drawer');

  await renderDrawerPagePage({ params: { id: 'drn_missing' }, path: '/drawer/pages/drn_missing', query: {}, isCurrent: () => true });
  assert.equal(document.querySelector('[data-page-title]').textContent, 'Document not found');
  sidebar = document.querySelector('.tt-sidebar');
  assert.equal(sidebar.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.doesNotMatch(sidebar.textContent, /Loading project navigation/);
  card = document.querySelector('[data-error-page]');
  assert.equal(card.dataset.errorCode, '404');
  assert.equal(document.querySelector('[data-error-back]').getAttribute('href'), '#/drawer');
});

test('Doc Drawer exposes archive and restore actions for drawers and archived nodes', async () => {
  const calls = [];
  const archivedDrawer = {
    ...drawerSummary,
    archived: true,
    permissions: { ...drawerSummary.permissions, canEdit: false, canManage: true },
    archivedNodes: [
      { id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary', updatedAt: '2026-02-10T10:00:00Z' },
      { id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', updatedAt: '2026-02-10T10:00:00Z' },
    ],
  };
  stubDataSource({
    getDrawer: async () => archivedDrawer,
    listDrawers: async () => ({ drawers: [archivedDrawer], total: 1, permissions: { canManage: true, canEditAny: true } }),
    restoreDrawerNode: async (nodeId) => { calls.push({ type: 'restore-node', nodeId }); return { node: { id: nodeId }, affected: 1 }; },
    restoreDrawer: async (drawerId) => { calls.push({ type: 'restore-drawer', drawerId }); return { ...drawerSummary, archived: false }; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#cat-host, [data-page-body]'));
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-archived-node="drn_page"]'));
  assert.match(body.textContent, /This drawer is archived and read-only/);
  assert.ok(document.querySelector('[data-page-actions] [data-action="restore-drawer"]'), 'archived drawer offers restore action');
  const archivedSection = body.querySelector('[data-archived-items]');
  assert.ok(archivedSection, 'archived nodes panel is rendered');
  assert.match(archivedSection.textContent, /Archived items/);
  assert.match(archivedSection.textContent, /VPN maintenance summary/);
  assert.equal(archivedSection.querySelector('[data-action="restore-node"]'), null, 'node restores wait until the drawer is restored');
  document.querySelector('[data-page-actions] [data-action="restore-drawer"]').click();
  const confirmDrawer = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirmDrawer.click();
  await waitFor(() => calls.some((c) => c.type === 'restore-drawer'));
  assert.deepEqual(calls.find((c) => c.type === 'restore-drawer'), { type: 'restore-drawer', drawerId: 'drw_1' });
});

test('Doc Drawer tree exposes archive action for folders/files and drawer archive action', async () => {
  const calls = [];
  const activeDrawer = {
    ...drawerSummary,
    permissions: { ...drawerSummary.permissions, canEdit: true, canManage: true },
    archivedNodes: [{ id: 'drn_old', drawerId: 'drw_1', parentId: null, type: 'file', title: 'Retired evidence.pdf', updatedAt: '2026-02-09T10:00:00Z' }],
  };
  stubDataSource({
    getDrawer: async () => activeDrawer,
    listDrawers: async () => ({ drawers: [activeDrawer], total: 1, permissions: { canManage: true, canEditAny: true } }),
    archiveDrawerNode: async (nodeId) => { calls.push({ type: 'archive-node', nodeId }); return { node: { id: nodeId }, affected: 2 }; },
    restoreDrawerNode: async (nodeId) => { calls.push({ type: 'restore-node', nodeId }); return { node: { id: nodeId }, affected: 1 }; },
    archiveDrawer: async (drawerId) => { calls.push({ type: 'archive-drawer', drawerId }); return { ...activeDrawer, archived: true }; },
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  assert.ok(document.querySelector('[data-page-actions] [data-action="archive-drawer"]'), 'drawer archive action is available');
  assert.ok(body.querySelector('[data-tree-node="drn_folder"] [data-action="archive-node"]'), 'folder archive action is available');
  assert.ok(body.querySelector('[data-tree-node="drn_page"] [data-action="archive-node"]'), 'page/file archive action is available');
  assert.ok(body.querySelector('[data-archived-node="drn_old"] [data-action="restore-node"]'), 'archived file offers restore action on an active drawer');
  body.querySelector('[data-archived-node="drn_old"] [data-action="restore-node"]').click();
  const confirmRestoreNode = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirmRestoreNode.click();
  await waitFor(() => calls.some((c) => c.type === 'restore-node'));
  assert.deepEqual(calls.find((c) => c.type === 'restore-node'), { type: 'restore-node', nodeId: 'drn_old' });
  await waitFor(() => !document.querySelector('.modal.show'));
  body.querySelector('[data-tree-node="drn_folder"] [data-action="archive-node"]').click();
  const confirmNode = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirmNode.click();
  await waitFor(() => calls.some((c) => c.type === 'archive-node'));
  assert.deepEqual(calls.find((c) => c.type === 'archive-node'), { type: 'archive-node', nodeId: 'drn_folder' });
  await waitFor(() => !document.querySelector('.modal.show'));
  document.querySelector('[data-page-actions] [data-action="archive-drawer"]').click();
  const confirmDrawer = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirmDrawer.click();
  await waitFor(() => calls.some((c) => c.type === 'archive-drawer'));
  assert.deepEqual(calls.find((c) => c.type === 'archive-drawer'), { type: 'archive-drawer', drawerId: 'drw_1' });
});

test('Doc Drawer home shows near-line archived drawers with restore from archive action', async () => {
  let restoredId = null;
  const nearLine = {
    ...drawerSummary,
    id: 'drw_old', key: 'OLD', name: 'Near-line old docs', archived: true, storageStage: 'stage1',
    counts: { pages: 3, folders: 1, files: 2 }, tree: [], recentPages: [],
    permissions: { canEdit: false, canManage: true },
  };
  stubDataSource({
    listDrawers: async () => ({ drawers: [drawerSummary, nearLine], total: 2, permissions: { canManage: true, canEditAny: true }, limits: { effectiveMaxBytes: 1048576 } }),
    restoreDrawer: async (id) => { restoredId = id; return { ...nearLine, archived: true, storageStage: undefined }; },
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-drawer-id="drw_old"]'));
  assert.match(card.textContent, /Near-line archived/);
  assert.equal(card.querySelector('a[href="#/drawer/drawers/drw_old"]'), null, 'stage-1 drawer is not opened as active drawer');
  const restore = card.querySelector('[data-action="restore-archive"]');
  assert.ok(restore, 'stage-1 drawer offers restore action');
  assert.match(restore.textContent, /Restore from near-line/);
  restore.click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => restoredId === 'drw_old');
});

test('Doc Drawer controls consume server accessMap over legacy permissions and catalog role metadata', async () => {
  store.state.meta = {
    ...baseMeta(),
    drawerRoles: [{ id: 'app:doc_drawer:drawer_reader', label: 'Catalog reader role' }],
  };
  const strictDrawer = {
    ...drawerSummary,
    permissions: { canEdit: true, canManage: true, canViewRestricted: true, canReview: true, canPublish: true },
    accessMap: { view: true, edit: false, manage: false, review: false, publish: false, comment: false, resolve: false, upload: false, download: true, archive: false, restore: false, manage_access: false },
    tree: [{
      ...drawerSummary.tree[0],
      accessMap: { view: true, edit: false, manage: false, review: false, publish: false, archive: false, restore: false },
    }],
  };
  stubDataSource({
    getDrawer: async () => strictDrawer,
    listDrawers: async () => ({ drawers: [strictDrawer], total: 1, permissions: { canManage: true, canEditAny: true } }),
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-tree'));
  assert.equal(document.querySelector('[data-action="new-page"]'), null, 'drawer edit=false hides new page despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-action="new-folder"]'), null, 'drawer edit=false hides new folder');
  assert.equal(document.querySelector('[data-action="upload-file"]'), null, 'drawer edit=false hides upload file');
  assert.equal(document.querySelector('[data-action="access-drawer"]'), null, 'drawer manage=false hides access settings');
  assert.equal(document.querySelector('[data-action="archive-drawer"]'), null, 'drawer manage=false hides archive');
  assert.equal(document.querySelector('[data-action="node-access"]'), null, 'node manage=false hides node access button');
  assert.equal(document.querySelector('[data-action="archive-node"]'), null, 'node edit=false hides node archive button');

  const hiddenPage = pageDetail({
    permissions: { canEdit: true, canManage: true, canReview: true, canPublish: true, canSubmit: true, canWithdraw: true, canApprove: true, canReject: true, canCreateManifest: true },
    accessMap: { view: true, edit: false, manage: false, review: false, publish: false, submit: false, withdraw: false, approve: false, reject: false, comment: false, resolve: false, archive: false, manifest_create: false, manifest_sign: false, manifest_revoke: false, manifest_verify: true, download: true },
  });
  let commentsLoaded = 0;
  let manifestsLoaded = 0;
  stubDataSource({
    getDrawerNode: async () => hiddenPage,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1 }),
    listDrawerComments: async () => {
      commentsLoaded++;
      return {
        nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', total: 1,
        permissions: { canComment: true, canResolve: true, canSeeDrafts: true },
        accessMap: { view: true, comment: false, resolve: false },
        comments: [{ id: 'dcm_policy', parentId: null, body: 'Policy comment', authorName: 'Dana Demo', createdAt: '2026-02-10T11:00:00Z', isResolved: false, events: [] }],
      };
    },
    listDrawerManifests: async () => {
      manifestsLoaded++;
      return {
        nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_2', manifests: [], total: 0,
        permissions: { canCreate: true, canSign: true, canManage: true, canSeeDrafts: true },
        accessMap: { view: true, manifest_create: false, manifest_sign: false, manifest_revoke: false, manifest_verify: true, download: true },
      };
    },
  });
  await renderDrawerPagePage({ params: { id: 'drn_page' }, query: {}, isCurrent: () => true });
  const pageBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => pageBody.querySelector('.tt-drawer-doc-content h1'));
  await waitFor(() => commentsLoaded === 1 && manifestsLoaded === 1);
  assert.equal(document.querySelector('a[href="#/drawer/pages/drn_page/edit"]'), null, 'node edit=false hides Edit draft despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-drawer-workflow="submit"]'), null, 'node submit=false hides submit');
  assert.equal(document.querySelector('[data-drawer-workflow="publish"]'), null, 'node publish=false hides publish');
  assert.equal(document.querySelector('[data-action="node-access"]'), null, 'node manage=false hides access');
  assert.equal(document.querySelector('[data-action="archive-node"]'), null, 'node edit=false hides archive');
  await waitFor(() => document.querySelector('[data-drawer-comment="dcm_policy"]'));
  assert.equal(document.querySelector('[data-drawer-comment-new]'), null, 'comment accessMap=false hides new comment despite legacy canComment=true');
  assert.equal(document.querySelector('[data-drawer-comment-resolve="dcm_policy"]'), null, 'resolve accessMap=false hides resolve despite legacy canResolve=true');
  assert.equal(document.querySelector('[data-drawer-manifest-new]'), null, 'manifest accessMap=false hides manifest creation despite legacy canCreate=true');

  const hiddenFile = {
    node: { id: 'drn_file', drawerId: 'drw_1', parentId: null, type: 'file', title: 'Restricted file', restricted: false, currentFileId: 'drf_2', children: [], breadcrumbs: [] },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', archived: false },
    permissions: { canEdit: true, canManage: true },
    accessMap: { view: true, edit: false, upload: false, archive: false, download: true },
    file: { id: 'drf_2', filename: 'policy.pdf', mime: 'application/pdf', sizeBytes: 2048, sha256: 'abcdef1234567890', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' },
    files: [{ id: 'drf_2', filename: 'policy.pdf', mime: 'application/pdf', sizeBytes: 2048, sha256: 'abcdef1234567890', uploadedByName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z' }],
    limits: { effectiveMaxBytes: 1048576 },
  };
  stubDataSource({ getDrawerNode: async () => hiddenFile });
  await renderDrawerFilePage({ params: { id: 'drn_file' }, query: {}, isCurrent: () => true });
  const fileBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => fileBody.querySelector('.tt-drawer-file-frame'));
  assert.equal(document.querySelector('[data-action="upload-version"]'), null, 'file edit=false hides upload version despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-action="archive-node"]'), null, 'file edit=false hides archive');

  // Access modal role options come from metadata/catalog, with no local default role list.
  store.state.meta = { ...baseMeta(), drawerRoles: [{ id: 'app:doc_drawer:drawer_reader', label: 'Catalog reader role' }] };
  stubDataSource({
    getDrawer: async () => drawerSummary,
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true } }),
  });
  await renderDrawerSpacePage({ params: { id: 'drw_1' }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="access-drawer"]'));
  document.querySelector('[data-action="access-drawer"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const roleOptions = Array.from(modal.querySelectorAll('[data-access-role] option')).map((option) => [option.value, option.textContent.trim()]);
  assert.deepEqual(roleOptions, [['', 'Select role...'], ['app:doc_drawer:drawer_reader', 'Catalog reader role']]);
});
