import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderDrawerHomePage } = await import('../../public/assets/js/pages/drawer.js');
const { renderDrawerSpacePage } = await import('../../public/assets/js/pages/drawer-space.js');
const { renderDrawerPagePage } = await import('../../public/assets/js/pages/drawer-page.js');
const { renderDrawerEditorPage } = await import('../../public/assets/js/pages/drawer-editor.js');
const { renderDrawerHistoryPage } = await import('../../public/assets/js/pages/drawer-history.js');
const { renderDrawerFilePage } = await import('../../public/assets/js/pages/drawer-file.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const drawerModule = (await import('../../public/assets/js/modules/doc-drawer.js')).default;

const drawerForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/drawer.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.6.0' },
    workspacePlugins: {
      available: {
        doc_drawer: {
          id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: true,
          railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer', sidebarNote: 'Documentation workspace',
          primaryAction: { id: 'new-document', label: 'New document', icon: 'bi-plus-lg', href: '/drawer?new=1', permission: 'drawer.edit' },
        },
      },
      enabled: ['doc_drawer'], canManage: true,
    },
    drawerPermissions: { canManage: true, canEdit: true },
    drawerVisibilities: [{ id: 'tenant', label: 'Tenant-wide read' }, { id: 'restricted', label: 'Restricted' }],
    drawers: [{ id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', label: 'OPS · Service Docs' }],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

const drawerSummary = {
  id: 'drw_1', key: 'OPS', name: 'Service Docs', description: 'Operational documentation.', visibility: 'tenant', archived: false,
  counts: { pages: 2, folders: 1, files: 1 },
  permissions: { canEdit: true, canManage: true, canViewRestricted: true },
  tree: [{
    id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z',
    children: [{
      id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', children: [],
    }],
  }],
  nodes: [
    { id: 'drn_folder', drawerId: 'drw_1', parentId: null, type: 'folder', title: 'Runbooks', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z' },
    { id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z' },
  ],
  recentPages: [{ id: 'drn_page', type: 'page', title: 'VPN maintenance summary', updatedAt: '2026-02-10T10:00:00Z' }],
};

function pageDetail(overrides = {}) {
  return {
    node: {
      id: 'drn_page', drawerId: 'drw_1', parentId: 'drn_folder', type: 'page', title: 'VPN maintenance summary',
      position: 1, restricted: false, currentRevisionId: 'drev_2',
      breadcrumbs: [{ id: 'drn_folder', type: 'folder', title: 'Runbooks' }],
      children: [{ id: 'drn_child', drawerId: 'drw_1', parentId: 'drn_page', type: 'page', title: 'Child runbook', position: 1 }],
      updatedAt: '2026-02-10T10:00:00Z',
    },
    drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'tenant', archived: false },
    permissions: { canEdit: true, canManage: true },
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
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('doc drawer module routes load their page functions and dataSource methods exist', async () => {
  assert.equal(drawerModule.id, 'drawer');
  assert.equal(drawerModule.plugin, 'doc_drawer');
  assert.equal(drawerModule.brand, 'Doc Drawer');
  assert.equal(drawerModule.routes.length, 6);
  for (const route of drawerModule.routes) {
    const mod = await route.load();
    assert.equal(typeof mod[route.exportName], 'function', `${route.path} must export ${route.exportName}`);
  }
  for (const method of ['listDrawers', 'getDrawer', 'createDrawer', 'updateDrawer', 'createDrawerNode', 'getDrawerNode', 'updateDrawerNode', 'deleteDrawerNode', 'saveDrawerPage', 'listDrawerRevisions', 'getDrawerRevision', 'uploadDrawerImage', 'uploadDrawerFile', 'uploadDrawerFileVersion', 'downloadDrawerFile']) {
    assert.equal(typeof dataSource[method], 'function', `dataSource.${method} must exist`);
  }
});

test('Doc Drawer home shows app rail, New document action, drawer cards and sidebar tree; new document modal creates a draft', async () => {
  const createdNodes = [];
  stubDataSource({
    listDrawers: async () => ({ drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true }, limits: { effectiveMaxBytes: 1048576 } }),
    createDrawerNode: async (drawerId, payload) => { createdNodes.push({ drawerId, payload }); return { node: { id: 'drn_new' }, drawer: { id: drawerId } }; },
  });
  await renderDrawerHomePage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('.tt-drawer-card'));
  assert.match(body.textContent, /Service Docs/);
  assert.match(body.textContent, /Operational documentation/);
  assert.match(body.textContent, /2 pages/);
  assert.ok(document.querySelector('.tt-app-rail .tt-app-rail-link.active[href="#/drawer"]'));
  const newDoc = document.querySelector('#tt-sidebar [data-plugin-primary-action="new-document"]');
  assert.ok(newDoc);
  assert.equal(newDoc.getAttribute('href'), '#/drawer?new=1');
  assert.match(newDoc.textContent, /New document/);
  await waitFor(() => document.querySelector('#tt-sidebar .tt-drawer-tree a[href="#/drawer/drawers/drw_1"]'));
  assert.match(document.querySelector('.tt-topbar-context').textContent, /Doc Drawer/);

  await renderDrawerHomePage({ query: { new: '1' }, params: {}, isCurrent: () => true });
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="drawerId"]').value, 'drw_1');
  modal.querySelector('input[name="title"]').value = 'New runbook';
  modal.querySelector('[data-drawer-modal-submit]').click();
  await waitFor(() => createdNodes.length === 1);
  assert.deepEqual(createdNodes[0], { drawerId: 'drw_1', payload: { type: 'page', title: 'New runbook' } });
  await waitFor(() => window.location.hash === '#/drawer/pages/drn_new/edit');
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
  assert.match(document.querySelector('[data-page-title]').textContent, /OPS · Service Docs/);
  assert.match(body.textContent, /Runbooks/);
  assert.match(body.textContent, /VPN maintenance summary/);
  assert.ok(body.querySelector('a[href="#/drawer/pages/drn_page"]'));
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
