import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderSkywriterPage } = await import('../../public/assets/js/pages/skywriter.js');
const { renderSkywriterSettingsPage } = await import('../../public/assets/js/pages/skywriter-settings.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { skywriterSidebarBodyHtml, hydratePluginSidebar } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const skywriterModule = (await import('../../public/assets/js/modules/skywriter.js')).default;
const { activePluginForPath, moduleEnabled } = await import('../../public/assets/js/modules/index.js');

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));
const siteForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_site.json', import.meta.url), 'utf8'));
const settingsForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_settings.json', import.meta.url), 'utf8'));
const skywriterManifest = pluginsJson.apps.find((app) => app.id === 'skywriter');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.12.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        skywriter: {
          id: 'skywriter', label: 'Skywriter', brand: 'Skywriter', enabled: true,
          railIcon: 'bi-hdd-rack-fill', railShortLabel: 'SW', entryRoute: '/skywriter',
          sidebarNote: 'Declarative infrastructure control plane',
          primaryAction: { id: 'add-site', label: 'Add site', labelKey: 'pages.skywriter.addSite', icon: 'bi-plus-lg', href: '/skywriter/sites?new=1', permission: 'app:skywriter:site.manage' },
        },
      },
      enabled: ['tiny_tickets', 'skywriter'], canManage: true,
    },
    platform: {
      canAccessSetup: true,
      adminSections: [{ id: 'skywriter_settings', app: 'skywriter', group: 'Infrastructure', label: 'Skywriter settings', href: '/admin/skywriter/settings', icon: 'bi-hdd-rack', description: 'Skywriter provider settings', permissions: ['app:skywriter:settings.manage'] }],
      mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    },
    skywriter: { permissions: { accessMap: { read: true, operate: true, manage_sites: true, manage_settings: true } } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

function baseOverview(overrides = {}) {
  return {
    counts: { sites: 2, readySites: 1, operations: 3, activeOperations: 0, failedOperations: 1, observations: 4 },
    provider: {
      mode: 'local', billingMode: 'disabled',
      health: { status: 'ok', provider: 'local', version: 'stage1-local-mock', message: 'Local mock provider is ready.' },
      capabilities: { provider: 'local', apiVersion: 'v1', features: ['sites', 'operations', 'observed'] },
    },
    sites: [{
      id: 'sws_1', name: 'Frankfurt DC 1', location: 'Frankfurt, Germany', description: 'Primary site',
      status: 'ready', statusLabel: 'Ready', providerStatus: 'succeeded', desiredGeneration: 1, observedGeneration: 1,
      lastObservedAt: '2026-12-25T10:00:00Z',
      access: { read: true, create: true, update: true, delete: true, manage: true },
    }],
    recentOperations: [{
      id: 'swop_1', type: 'site.provision', typeLabel: 'Provision site', status: 'succeeded', statusLabel: 'Succeeded',
      siteId: 'sws_1', resourceType: 'site', resourceId: 'sws_1', desiredGeneration: 1, observedGeneration: 1,
      createdAt: '2026-12-25T10:00:00Z', access: { read: true, retry: false, cancel: false },
    }],
    recentObservations: [],
    permissions: { canView: true, canManageSites: true, canOperate: true, canManageSettings: true, canViewAudit: true },
    ...overrides,
  };
}

function baseSite(overrides = {}) {
  return {
    id: 'sws_1', name: 'Frankfurt DC 1', location: 'Frankfurt, Germany', description: 'Primary site',
    status: 'ready', statusLabel: 'Ready', providerStatus: 'succeeded', desiredGeneration: 1, observedGeneration: 1,
    lastObservedAt: '2026-12-25T10:00:00Z',
    access: { read: true, create: true, update: true, delete: true, manage: true },
    ...overrides,
  };
}

function failedOperation(overrides = {}) {
  return {
    id: 'swop_failed', type: 'site.sync', typeLabel: 'Sync site', status: 'failed', statusLabel: 'Failed',
    siteId: 'sws_1', resourceType: 'site', resourceId: 'sws_1', desiredGeneration: 2, observedGeneration: 1,
    error: 'Simulated provider failure.', createdAt: '2026-12-25T10:05:00Z', updatedAt: '2026-12-25T10:05:00Z',
    input: { simulate: 'fail' }, result: {},
    access: { read: true, retry: true, cancel: false },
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
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:master_administrator'], roleLabel: 'Master Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Skywriter manifest, module routes and Microsoft-style sentence-case navigation are registered', () => {
  assert.ok(skywriterManifest, 'skywriter manifest present in config/plugins.json');
  assert.equal(skywriterManifest.kind, 'app');
  assert.equal(skywriterManifest.builtIn, true);
  assert.equal(skywriterManifest.alwaysEnabled, false);
  assert.equal(skywriterManifest.label, 'Skywriter');
  assert.equal(skywriterManifest.entryRoute, '/skywriter');
  assert.equal(skywriterManifest.storage.namespace, 'skywriter');
  assert.deepEqual(skywriterManifest.apiPrefixes, ['/api/skywriter']);
  assert.equal(skywriterManifest.primaryAction.label, 'Add site');
  assert.equal(skywriterManifest.primaryAction.labelKey, 'pages.skywriter.addSite');
  const adminSection = skywriterManifest.adminSections.find((section) => section.label === 'Skywriter settings');
  assert.ok(adminSection, 'Skywriter settings admin section is contributed');
  assert.equal(adminSection.group, 'Infrastructure');
  assert.equal(adminSection.href, '/admin/skywriter/settings');
  assert.match(skywriterManifest.runtimeProvider, /SkywriterAppProvider$/);
  assert.ok(skywriterManifest.events.includes('site.created') && skywriterManifest.events.includes('observation.recorded'));

  assert.equal(skywriterModule.id, 'skywriter');
  assert.equal(skywriterModule.plugin, 'skywriter');
  assert.equal(skywriterModule.app, 'skywriter');
  const paths = skywriterModule.routes.map((route) => route.path);
  for (const expected of ['/skywriter', '/skywriter/sites', '/skywriter/sites/:id', '/skywriter/hosts', '/skywriter/virtual-machines', '/skywriter/storage', '/skywriter/networks', '/skywriter/templates', '/skywriter/images', '/skywriter/operations', '/skywriter/operations/:id', '/skywriter/approvals', '/skywriter/audit-log', '/admin/skywriter/settings']) {
    assert.ok(paths.includes(expected), `module registers route ${expected}`);
  }
  assert.equal(activePluginForPath('/skywriter', baseMeta()), 'skywriter');
  assert.equal(activePluginForPath('/skywriter/sites', baseMeta()), 'skywriter');
  assert.equal(activePluginForPath('/admin/skywriter/settings', baseMeta()), 'skywriter');
  assert.equal(moduleEnabled(skywriterModule, baseMeta()), true);
  const disabledMeta = baseMeta();
  disabledMeta.workspacePlugins.available.skywriter.enabled = false;
  disabledMeta.workspacePlugins.enabled = ['tiny_tickets'];
  assert.equal(moduleEnabled(skywriterModule, disabledMeta), false);

  const sidebar = document.createElement('nav');
  sidebar.innerHTML = skywriterSidebarBodyHtml({ active: 'overview' });
  const labels = Array.from(sidebar.querySelectorAll('.tt-tree-link')).map((link) => link.textContent.trim());
  assert.deepEqual(labels, ['Overview', 'Sites', 'Hosts', 'Virtual machines', 'Storage', 'Networks', 'Templates', 'Images', 'Operations', 'Approvals', 'Audit log']);
  assert.ok(sidebar.querySelector('[data-skywriter-nav="overview"].active'));
  assert.equal(sidebar.querySelector('[data-skywriter-nav-group="fleet"]').querySelector('.tt-tree-label').textContent.trim(), 'Fleet');
  assert.equal(sidebar.querySelector('[data-skywriter-nav-group="resources"]').querySelector('.tt-tree-label').textContent.trim(), 'Resources');
  assert.ok(!labels.includes('Virtual Machines'), 'navigation uses sentence-style capitalization');
  assert.ok(!labels.includes('Audit Log'), 'navigation uses sentence-style capitalization');
});

test('Skywriter overview, sites CRUD modal, operation retry and audit log render and call the API', async () => {
  const created = [];
  const updated = [];
  const deleted = [];
  const retries = [];
  const listCalls = [];
  let site = baseSite();

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_site' ? siteForm : settingsForm),
    getSkywriterOverview: async () => baseOverview(),
    listSkywriterSites: async (params) => { listCalls.push(params); return { items: [site, baseSite({ id: 'sws_2', name: 'Leeds DC 2', location: 'Leeds', status: 'ready', statusLabel: 'Ready' })], total: 2, permissions: { canManageSites: true } }; },
    createSkywriterSite: async (payload) => { created.push(payload); return { id: 'sws_new', ...payload, status: 'ready', desiredGeneration: 1, observedGeneration: 1 }; },
    updateSkywriterSite: async (id, payload) => { updated.push({ id, payload }); site = { ...site, ...payload }; return site; },
    deleteSkywriterSite: async (id) => { deleted.push(id); return { id, deleted: true }; },
    listSkywriterOperations: async () => ({ items: [baseOverview().recentOperations[0], failedOperation()], total: 2, permissions: { canCreate: true } }),
    getSkywriterSite: async () => ({ ...site, operations: [failedOperation()], observations: [], latestObservation: { id: 'swobs_1', state: 'ready', observedGeneration: 1, providerStatus: 'succeeded', observedAt: '2026-12-25T10:00:00Z', observed: { provider: 'local' }, lastError: null, access: { read: true } } }),
    retrySkywriterOperation: async (id) => { retries.push(id); return { id: 'swop_retry', status: 'succeeded' }; },
    getSkywriterAuditLog: async (filters) => ({ items: [{ id: 'daud_1', at: '2026-12-25T10:00:00Z', action: 'site.created', actorName: 'Dana Demo', targetType: 'skywriter_site', targetId: 'sws_1', summary: 'site.created Frankfurt', outcome: 'success' }], total: 1, filters, permissions: { canView: true } }),
  });

  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const overview = await waitFor(() => document.querySelector('[data-skywriter-overview]'));
  assert.equal(document.querySelector('.tt-sidebar [data-skywriter-nav="overview"].active') !== null, true);
  assert.match(overview.textContent, /Local mock/);
  assert.match(overview.textContent, /stage1-local-mock/);
  assert.match(overview.textContent, /Frankfurt DC 1/);
  assert.ok(overview.querySelector('[data-skywriter-provider-card]'));
  assert.ok(overview.querySelector('[data-skywriter-overview-operations] [data-skywriter-operation-row="swop_1"]'));

  document.querySelector('[data-skywriter-add-site]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Leeds DC';
  modal.querySelector('input[name="location"]').value = 'Leeds, UK';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Leeds DC');
  assert.equal(created[0].location, 'Leeds, UK');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderSkywriterPage({ path: '/skywriter/sites', query: {}, isCurrent: () => true });
  const sitesHost = await waitFor(() => document.querySelector('[data-skywriter-sites]'));
  assert.equal(document.querySelector('.tt-sidebar [data-skywriter-nav="sites"].active') !== null, true);
  assert.ok(sitesHost.querySelector('[data-skywriter-site-row="sws_1"]'));
  assert.ok(sitesHost.querySelector('[data-skywriter-site-row="sws_2"]'));
  sitesHost.querySelector('[data-skywriter-edit-site="sws_1"]').click();
  const editModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => editModal.querySelector('input[name="name"]'));
  assert.equal(editModal.querySelector('input[name="name"]').value, 'Frankfurt DC 1');
  editModal.querySelector('input[name="location"]').value = 'Frankfurt DC 2';
  editModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'sws_1');
  assert.equal(updated[0].payload.location, 'Frankfurt DC 2');
  await waitFor(() => !document.querySelector('.modal.show'));

  sitesHost.querySelector('[data-skywriter-delete-site="sws_2"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => deleted.length === 1);
  assert.equal(deleted[0], 'sws_2');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderSkywriterPage({ path: '/skywriter/sites/sws_1', query: {}, isCurrent: () => true });
  const detail = await waitFor(() => document.querySelector('[data-skywriter-site-detail="sws_1"]'));
  assert.match(detail.querySelector('[data-skywriter-site-desired]').textContent, /Desired state/);
  assert.match(detail.querySelector('[data-skywriter-site-observed]').textContent, /Observed state/);
  assert.match(detail.querySelector('[data-skywriter-site-observed]').textContent, /stage1-local-mock|ready|succeeded/);
  assert.ok(detail.querySelector('[data-skywriter-site-operations] [data-skywriter-retry-operation="swop_failed"]'));
  detail.querySelector('[data-skywriter-retry-operation="swop_failed"]').click();
  await waitFor(() => retries.length === 1);
  assert.equal(retries[0], 'swop_failed');

  await renderSkywriterPage({ path: '/skywriter/operations', query: {}, isCurrent: () => true });
  const operations = await waitFor(() => document.querySelector('[data-skywriter-operations]'));
  assert.ok(operations.querySelector('[data-skywriter-operation-row="swop_failed"]'));
  assert.ok(operations.querySelector('[data-skywriter-retry-operation="swop_failed"]'));

  await renderSkywriterPage({ path: '/skywriter/audit-log', query: {}, isCurrent: () => true });
  const audit = await waitFor(() => document.querySelector('[data-skywriter-audit-log]'));
  assert.equal(document.querySelector('.tt-sidebar [data-skywriter-nav="audit-log"].active') !== null, true);
  assert.ok(audit.querySelector('[data-skywriter-audit-row="daud_1"]'));
  assert.match(audit.textContent, /site\.created/);
});

test('Skywriter placeholder sections, operation detail and error/plugin-disabled states are clear', async () => {
  stubDataSource({
    getSkywriterOperation: async () => ({ ...failedOperation(), observation: { id: 'swobs_1', state: 'failed', observedGeneration: 1, observedAt: '2026-12-25T10:05:00Z', observed: { provider: 'local' }, access: { read: true } } }),
    getSkywriterOverview: async () => { const error = new Error('Skywriter is disabled for this tenant.'); error.status = 403; error.code = 'plugin_disabled'; throw error; },
  });
  await renderSkywriterPage({ path: '/skywriter/hosts', query: {}, isCurrent: () => true });
  const placeholder = await waitFor(() => document.querySelector('[data-skywriter-placeholder="hosts"]'));
  assert.match(placeholder.textContent, /Hosts/);
  assert.match(placeholder.textContent, /KVM hosts/);
  assert.match(placeholder.textContent, /Available in a later stage|later Milestone 10 slice/);
  assert.equal(document.querySelector('.tt-sidebar [data-skywriter-nav="hosts"].active') !== null, true);

  await renderSkywriterPage({ path: '/skywriter/virtual-machines', query: {}, isCurrent: () => true });
  const vmPlaceholder = await waitFor(() => document.querySelector('[data-skywriter-placeholder="virtual-machines"]'));
  assert.match(vmPlaceholder.textContent, /Virtual machines/);
  assert.match(vmPlaceholder.textContent, /Virtual machine shells/);

  await renderSkywriterPage({ path: '/skywriter/operations/swop_failed', query: {}, isCurrent: () => true });
  const opDetail = await waitFor(() => document.querySelector('[data-skywriter-operation-detail="swop_failed"]'));
  assert.match(opDetail.querySelector('[data-skywriter-operation-desired]').textContent, /Sync site/);
  assert.match(opDetail.querySelector('[data-skywriter-operation-observed]').textContent, /failed/);
  assert.match(opDetail.querySelector('[data-skywriter-operation-input]').textContent, /simulate/);
  assert.ok(opDetail.querySelector('[data-skywriter-operation-result]'));

  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const errorPage = await waitFor(() => document.querySelector('[data-error-page]'));
  assert.match(errorPage.textContent, /Skywriter is disabled for this tenant/);

  // Missing view capability renders the forbidden page without calling the API.
  store.state.permissions = [];
  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const forbidden = await waitFor(() => document.querySelector('[data-error-page]'));
  assert.match(forbidden.textContent, /You do not have permission to view Skywriter/);

  // Plugin sidebar disabled state when app is disabled in metadata.
  const disabledMeta = baseMeta();
  disabledMeta.workspacePlugins.available.skywriter.enabled = false;
  disabledMeta.workspacePlugins.enabled = ['tiny_tickets'];
  store.state.meta = disabledMeta;
  store.state.permissions = ['*'];
  const shell = renderShell({ path: '/skywriter', title: 'Skywriter', contentHtml: '', pluginId: 'skywriter' });
  hydratePluginSidebar(shell, '/skywriter', 'skywriter');
  assert.ok(shell.sidebarBodyEl, 'forced plugin shell exposes the sidebar body');
  assert.match(shell.sidebarBodyEl.textContent, /disabled for the current tenant/);
});

test('Skywriter settings page renders provider/billing status, validates permission and saves typed settings', async () => {
  const saved = [];
  let current = {
    settings: {
      providerMode: 'http', baseUrl: 'https://skywriter.example', allowedHosts: ['skywriter.example'],
      verifyTls: true, mtlsCertPath: '/run/secrets/skywriter-client.crt', mtlsKeyPath: '/run/secrets/skywriter-client.key', caCertPath: '/run/secrets/skywriter-ca.crt', timeoutSeconds: 5, maxResponseBytes: 4096, retryCount: 1, billingMode: 'disabled',
      updatedAt: '2026-12-25T10:00:00Z', updatedByName: 'Dana Demo',
    },
    access: { read: true, manage: true },
    permissions: { canManage: true },
    providerModes: [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }],
    billing: { mode: 'disabled', enabled: false, metrics: [
      { id: 'compute.vcpu', label: 'vCPU allocation', unit: 'vcpu_hour', billableCandidate: true },
      { id: 'console.session', label: 'Console session', unit: 'minute', billableCandidate: false },
    ] },
    provider: { mode: 'http', health: { status: 'ok', provider: 'http', version: 'control-1.0', message: 'Remote provider ready.' } },
  };
  stubDataSource({
    getSkywriterSettings: async () => current,
    saveSkywriterSettings: async (payload) => {
      saved.push(payload);
      current = { ...current, settings: { ...current.settings, ...payload } };
      return current;
    },
  });
  await renderSkywriterSettingsPage();
  const host = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  assert.match(document.title !== undefined ? host.textContent : '', /Provider connection/);
  assert.match(host.textContent, /Secrets never belong in Tiny Tickets settings/);
  assert.match(host.textContent, /Billing mode is disabled in stage 1/);
  assert.match(host.textContent, /control-1\.0/);
  assert.ok(host.querySelector('[data-skywriter-settings-metrics]'));
  assert.equal(host.querySelector('[data-skywriter-settings-mode]').value, 'http');
  assert.equal(host.querySelector('[data-skywriter-settings-base-url]').value, 'https://skywriter.example');
  assert.equal(host.querySelector('[data-skywriter-settings-allowed-hosts]').value, 'skywriter.example');
  assert.equal(host.querySelector('[data-skywriter-settings-timeout]').value, '5');
  assert.equal(host.querySelector('[data-skywriter-settings-retries]').value, '1');
  assert.equal(host.querySelector('[data-skywriter-settings-mtls-cert]').value, '/run/secrets/skywriter-client.crt');
  assert.equal(host.querySelector('[data-skywriter-settings-mtls-key]').value, '/run/secrets/skywriter-client.key');
  assert.equal(host.querySelector('[data-skywriter-settings-ca-cert]').value, '/run/secrets/skywriter-ca.crt');
  host.querySelector('[data-skywriter-settings-mode]').value = 'local';
  host.querySelector('[data-skywriter-settings-base-url]').value = '';
  host.querySelector('[data-skywriter-settings-allowed-hosts]').value = 'skywriter.example\n*.internal.example';
  host.querySelector('[data-skywriter-settings-verify-tls]').checked = false;
  host.querySelector('[data-skywriter-settings-mtls-cert]').value = '/run/secrets/new-client.crt';
  host.querySelector('[data-skywriter-settings-mtls-key]').value = '/run/secrets/new-client.key';
  host.querySelector('[data-skywriter-settings-ca-cert]').value = '';
  host.querySelector('[data-skywriter-settings-timeout]').value = '12';
  host.querySelector('[data-skywriter-settings-max-response]').value = '8192';
  host.querySelector('[data-skywriter-settings-retries]').value = '3';
  host.querySelector('[data-skywriter-settings-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => saved.length === 1);
  assert.deepEqual(saved[0], {
    providerMode: 'local', baseUrl: '', allowedHosts: ['skywriter.example', '*.internal.example'],
    verifyTls: false, mtlsCertPath: '/run/secrets/new-client.crt', mtlsKeyPath: '/run/secrets/new-client.key', caCertPath: '', timeoutSeconds: 12, maxResponseBytes: 8192, retryCount: 3,
  });

  // Read-only settings hide save and disable controls.
  current = { ...current, access: { read: true, manage: false }, permissions: { canManage: false } };
  await renderSkywriterSettingsPage();
  const readOnlyHost = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  assert.equal(readOnlyHost.querySelector('[data-skywriter-settings-save]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-settings-mode]').disabled, true);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-settings-base-url]').disabled, true);
  assert.match(readOnlyHost.textContent, /Read only|Can manage|Provider connection/);
});
