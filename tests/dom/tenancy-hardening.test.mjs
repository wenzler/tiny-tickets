import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderPlatformPage } = await import('../../public/assets/js/ui/core/platform.js');
const { createAttachmentsPanel } = await import('../../public/assets/js/ui/attachments.js');
const quotaForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/tenant_quotas.json', import.meta.url), 'utf8'));
const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = { app: { name: 'Tiny Tickets', version: '1.0.0' }, roles: [], groups: [], timezones: ['UTC'] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind', slug: 'northwind', timezone: 'UTC' };
  store.state.user = { id: 'usr_1', name: 'Admin', email: 'admin@example.test', roles: ['core:tenant_administrator'] };
});
afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Administration overview shows tenant quota usage and saves quota overrides through the data-driven form', async () => {
  let saved = null;
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind', slug: 'northwind' },
    apps: [], enabledApps: [], mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [] },
    storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
    auth: { handler: 'local', session: 'cookie', apiTokens: 'bearer', availableHandlers: [{ id: 'local', label: 'Local' }], directory: null, canManageDirectory: true, canViewDirectoryDetails: true },
    permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
    access: { overview: true, setup_access: true, manage_plugins: true, manage_directory: true, manage_grants: true, manage_credentials: true, main_app: true },
  };
  const quotaConfig = {
    limits: { maxUsers: 500, maxTickets: 100000, maxAttachments: 5000, maxAttachmentBytes: 5368709120, maxStorageBytes: 10737418240, apiRequestsPerMinute: 1200, scimRequestsPerMinute: 300 },
    defaults: { maxUsers: 500, maxTickets: 100000, maxAttachments: 5000, maxAttachmentBytes: 5368709120, maxStorageBytes: 10737418240, apiRequestsPerMinute: 1200, scimRequestsPerMinute: 300 },
    overrides: { maxUsers: 40 },
    usage: { users: 4, tickets: 12, attachments: 2, attachmentBytes: 2048, storageBytes: 4096 },
    keys: ['maxUsers', 'maxTickets', 'maxAttachments', 'maxAttachmentBytes', 'maxStorageBytes', 'apiRequestsPerMinute', 'scimRequestsPerMinute'],
  };
  stubDataSource({
    getPlatformOverview: async () => overview,
    getTenantQuotas: async (id) => { assert.equal(id, 'ten_1'); return quotaConfig; },
    saveTenantQuotas: async (id, payload) => { assert.equal(id, 'ten_1'); saved = payload; return { ...quotaConfig, limits: { ...quotaConfig.limits, ...payload.limits } }; },
    getForm: async (name) => { assert.equal(name, 'tenant_quotas'); return quotaForm; },
    getContext: async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: ['*'], meta: store.state.meta }),
  });
  await renderPlatformPage({ path: '/admin/overview', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-tenant-quotas-summary]'));
  assert.match(body.querySelector('[data-tenant-quotas-summary]').textContent, /Tenant users/);
  assert.match(body.querySelector('[data-tenant-quotas-summary]').textContent, /40/);
  assert.equal(body.querySelector('[data-tenant-quotas-summary] .tt-card-body-flush'), null, 'tenant quotas table keeps card body padding');
  assert.ok(body.querySelector('[data-tenant-quotas-summary] table')?.classList.contains('tt-table'), 'tenant quotas table uses the standard tt-table class');
  body.querySelector('[data-platform-action="configure-quotas"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="maxUsers"]'));
  modal.querySelector('input[name="maxUsers"]').value = '25';
  modal.querySelector('input[name="scimRequestsPerMinute"]').value = '60';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => saved !== null);
  assert.equal(saved.limits.maxUsers, 25);
  assert.equal(saved.limits.scimRequestsPerMinute, 60);
  assert.equal(saved.limits.apiRequestsPerMinute, 1200);
});

test('attachment panel renders scanner status metadata and audit dataSource is exposed', async () => {
  stubDataSource({
    listAttachments: async () => ({ items: [{
      id: 'att_1', filename: 'report.txt', extension: 'txt', mime: 'text/plain', sizeBytes: 12,
      uploadedByName: 'Dana', uploadedAt: '2026-12-24T10:00:00Z', scanStatus: 'clean', access: { delete: false },
    }], limits: { maxBytes: 10485760, maxPerEntity: 20 }, canUpload: false }),
    listAttachmentAudit: async (params) => ({ items: [{ id: 'attaud_1', action: 'uploaded', at: '2026-12-24T10:00:00Z', details: { filename: params?.action || 'report.txt' } }], total: 1 }),
  });
  const panel = createAttachmentsPanel({ entityType: 'ticket', entityId: 'tkt_1', canUpload: false });
  document.body.appendChild(panel);
  const statusEl = await waitFor(() => panel.querySelector('[data-att-scan-status="clean"]'));
  assert.match(statusEl.textContent, /scan clean/);
  const audit = await dataSource.listAttachmentAudit({ action: 'uploaded' });
  assert.equal(audit.total, 1);
  assert.equal(audit.items[0].details.filename, 'uploaded');
});
