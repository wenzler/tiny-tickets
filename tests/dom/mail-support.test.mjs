import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderMailPage } = await import('../../public/assets/js/ui/core/mail.js');
const { renderGroupsPage } = await import('../../public/assets/js/ui/core/groups.js');
const { renderSupportQueuesPage } = await import('../../public/assets/js/ui/tiny-tickets/support-queues.js');
const { renderNotificationSettingsPage } = await import('../../public/assets/js/ui/core/notification-settings.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', enabled: false, entryRoute: '/projects', railIcon: 'bi-kanban-fill', railShortLabel: 'SC' },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', enabled: false, entryRoute: '/drawer', railIcon: 'bi-journal-richtext', railShortLabel: 'DD' },
      },
      enabled: ['tiny_tickets'], canManage: true,
    },
    platform: { mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [{ id: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', kind: 'app' }] } },
    routingStrategies: [
      { id: 'round_robin', label: 'Round robin', description: 'Rotate assignments.' },
      { id: 'least_load', label: 'Least busy', description: 'Pick fewest open incidents.' },
      { id: 'queue', label: 'Group queue', description: 'Leave unassigned in queue.' },
    ],
    roles: [], groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK' }], assignableUsers: [], assets: [], ownedAssets: [],
  };
}

const accountRows = [
  { id: 'mq_1', name: 'Northwind notifications', email: 'no-reply@northwind.example', enabled: true, isDefault: true, outboundEnabled: true, inboundEnabled: false, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z' },
  { id: 'mq_2', name: 'Network Team mailbox', email: 'network@northwind.example', enabled: true, isDefault: false, outboundEnabled: true, inboundEnabled: true, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z' },
];

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test', timezone: 'UTC' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Mail delivery page uses account/agent terminology, capabilities and default badges', async () => {
  stubDataSource({
    listMailQueues: async () => ({ total: accountRows.length, rows: accountRows }),
    listMailAgents: async () => ({ total: 1, rows: [{ id: 'ag_1', agentName: 'agent-net', version: '1.0', accounts: ['network@northwind.example'], lastSeenAt: '2026-02-10T10:00:00Z', lastError: null }] }),
  });
  await renderMailPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#mail-queues-table'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Mail accounts & delivery/);
  const text = body.textContent;
  assert.match(text, /Mail accounts are central sender\/mailbox identities/);
  assert.match(text, /Delivery agents/);
  assert.match(text, /From \/ mailbox address/);
  assert.match(text, /Inbound capable/);
  assert.match(text, /Default/);
  const addButton = document.querySelector('[data-action="add-queue"]');
  assert.ok(addButton && addButton.textContent.includes('Add mail account'));
  assert.ok(document.querySelector('[data-action="import-queues"]'), 'bulk import button exists');
  assert.ok(document.querySelector('[data-action="export-queues"]'), 'bulk CSV export button exists');
  assert.ok(document.querySelector('[data-action="export-queues-json"]'), 'bulk JSON export button exists');
  assert.ok(document.querySelector('[data-action="agent-config"]'), 'mail agent config generator button exists');
});

test('Mail accounts page exports CSV and bulk imports accounts with summary and row errors', async () => {
  let listCalls = 0;
  let exportedFormat = null;
  let importedFile = null;
  const rows = [...accountRows];
  stubDataSource({
    listMailQueues: async () => { listCalls++; return { total: rows.length, rows: [...rows] }; },
    listMailAgents: async () => ({ total: 0, rows: [] }),
    exportMailAccounts: async (format) => {
      exportedFormat = format;
      return format === 'json'
        ? { blob: new Blob([JSON.stringify({ format: 'tiny-tickets-mail-accounts', accounts: [] })], { type: 'application/json' }), filename: 'mail-accounts-2026-12-20.json' }
        : { blob: new Blob(['name,email\nNorthwind notifications,no-reply@northwind.example\n'], { type: 'text/csv' }), filename: 'mail-accounts-2026-12-20.csv' };
    },
    importMailAccounts: async (file) => {
      importedFile = file;
      rows.push({ id: 'mq_imported', name: 'Imported Sales', email: 'sales@northwind.example', enabled: true, isDefault: false, outboundEnabled: true, inboundEnabled: true });
      return {
        format: 'csv', total: 3, created: 1, updated: 1, skipped: 1,
        errors: [{ row: 4, fields: { email: 'Enter a valid mailbox email address.' }, message: 'Enter a valid mailbox email address.' }],
        errorCount: 1, dryRun: false,
      };
    },
  });
  const originalCreate = window.URL.createObjectURL;
  const originalRevoke = window.URL.revokeObjectURL;
  window.URL.createObjectURL = () => 'blob:mail-export';
  window.URL.revokeObjectURL = () => {};
  const anchorClick = dom.window.HTMLAnchorElement.prototype.click;
  let clickedDownload = null;
  dom.window.HTMLAnchorElement.prototype.click = function stubAnchorClick() { clickedDownload = this.download; };
  try {
    await renderMailPage({ query: {}, params: {}, isCurrent: () => true });
    await waitFor(() => document.querySelector('#mail-queues-table'));
    assert.equal(listCalls, 1);

    document.querySelector('[data-action="export-queues"]').click();
    await waitFor(() => exportedFormat === 'csv');
    await waitFor(() => clickedDownload === 'mail-accounts-2026-12-20.csv');
    document.querySelector('[data-action="export-queues-json"]').click();
    await waitFor(() => exportedFormat === 'json');
    await waitFor(() => clickedDownload === 'mail-accounts-2026-12-20.json');

    document.querySelector('[data-action="import-queues"]').click();
    const modal = await waitFor(() => document.querySelector('.modal.show'));
    assert.match(modal.textContent, /Upload a CSV or JSON file of mail accounts/);
    assert.match(modal.textContent, /name, email, enabled, isDefault, outboundEnabled, inboundEnabled/);
    const file = new File(['name,email\nImported Sales,sales@northwind.example\n'], 'accounts.csv', { type: 'text/csv' });
    Object.defineProperty(modal.querySelector('[data-mail-import-file]'), 'files', { value: [file], configurable: true });
    modal.querySelector('[data-mail-import-submit]').click();
    await waitFor(() => importedFile === file);
    const resultEl = await waitFor(() => {
      const el = modal.querySelector('[data-mail-import-result]');
      return el && /Processed 3 rows/.test(el.textContent) ? el : null;
    });
    assert.match(resultEl.textContent, /1 created, 1 updated, 1 skipped/);
    assert.match(resultEl.textContent, /Row 4: Enter a valid mailbox email address/);
    await waitFor(() => listCalls >= 2);
    await waitFor(() => document.querySelector('#mail-queues-table')?.textContent.includes('Imported Sales'));
  } finally {
    window.URL.createObjectURL = originalCreate;
    window.URL.revokeObjectURL = originalRevoke;
    dom.window.HTMLAnchorElement.prototype.click = anchorClick;
  }
});

test('Mail accounts page generates a mail-agent config with gateway token, mailboxes and password placeholders', async () => {
  const profiles = [
    { id: 'core', label: 'Tiny Tickets notifications', description: 'Core notifications profile', tokenType: 'mail_gateway', tokenTypeLabel: 'Mail gateway', requiredRole: 'core:message_gateway', requiredRoleLabel: 'Messaging Gateway', mailProfile: null, apiEndpoint: '/api/agent/mail' },
    { id: 'sale_sail', label: 'Sale Sail CRM mail', description: 'Sale Sail CRM profile', tokenType: 'sale_sail_mail_gateway', tokenTypeLabel: 'Sale Sail mail gateway', requiredRole: 'app:sale_sail:mail_agent', requiredRoleLabel: 'Sales Inbound Mail Agent', mailProfile: 'sale_sail', apiEndpoint: '/api/sale-sail/agent/mail' },
  ];
  const defaults = {
    pollInterval: 30, leaseBatch: 20, leaseSeconds: 300, maxAttempts: 3, retryDelaySeconds: 3,
    stateFile: '/var/lib/tiny-tickets-mail-agent/state.json', logFile: '/var/log/tiny-tickets-mail-agent.log',
    includeImap: true, smtpHost: 'smtp.northwind.example', smtpPort: 587, smtpEncryption: 'tls', smtpTlsVerify: true,
    smtpUsername: '', smtpTimeout: 10, imapHost: 'imap.northwind.example', imapPort: 993, imapEncryption: 'ssl',
    imapTlsVerify: true, imapFolder: 'INBOX', imapUsername: '', imapTimeout: 10,
  };
  const setupFor = (profile) => ({
    profile,
    profiles,
    apiUrl: 'https://tickets.northwind.example/api',
    agentName: profile === 'sale_sail' ? 'sale-sail-mail-agent-northwind-test' : 'mail-agent-northwind-test',
    tokenName: profile === 'sale_sail' ? 'sale-sail-mail-agent-northwind-test' : 'mail-agent-northwind-test',
    accounts: accountRows.map((account) => ({ id: account.id, name: account.name, email: account.email, isDefault: account.isDefault, inboundEnabled: account.inboundEnabled })),
    serviceAccounts: profile === 'sale_sail'
      ? [{ id: 'svc_sail', name: 'Sale Sail Gateway', email: 'sail.gateway@northwind.example', roles: ['app:sale_sail:mail_agent'] }]
      : [{ id: 'svc_core', name: 'Core Gateway', email: 'core.gateway@northwind.example', roles: ['core:message_gateway'] }],
    canManageUsers: true,
    defaults,
  });
  const setupCalls = [];
  const tokenCalls = [];
  let downloadedBlob = null;
  let downloadedFilename = null;
  stubDataSource({
    listMailQueues: async () => ({ total: accountRows.length, rows: accountRows }),
    listMailAgents: async () => ({ total: 0, rows: [] }),
    getMailAgentSetup: async (profile) => {
      setupCalls.push(profile);
      return setupFor(profile);
    },
    createUserToken: async (userId, payload) => {
      tokenCalls.push({ userId, payload });
      return { token: payload.type === 'sale_sail_mail_gateway' ? 'tt_sale_sail_token' : 'tt_core_token', apiToken: { id: 'tok_1', ...payload } };
    },
  });
  const originalCreate = window.URL.createObjectURL;
  const originalRevoke = window.URL.revokeObjectURL;
  window.URL.createObjectURL = (blob) => { downloadedBlob = blob; return 'blob:agent-config'; };
  window.URL.revokeObjectURL = () => {};
  const anchorClick = dom.window.HTMLAnchorElement.prototype.click;
  dom.window.HTMLAnchorElement.prototype.click = function stubAnchorClick() { downloadedFilename = this.download; };
  try {
    await renderMailPage({ query: {}, params: {}, isCurrent: () => true });
    await waitFor(() => document.querySelector('[data-action="agent-config"]'));
    document.querySelector('[data-action="agent-config"]').click();
    let modal = await waitFor(() => {
      const open = document.querySelector('.modal.show');
      return open && open.querySelector('[data-mail-agent-setup]') ? open : null;
    });
    assert.match(modal.querySelector('.modal-title').textContent, /Mail agent config/);
    assert.deepEqual(setupCalls, ['core']);
    assert.equal(modal.querySelector('[data-mail-agent-profile]').value, 'core');
    assert.equal(modal.querySelector('[data-mail-agent-service-account]').value, 'svc_core');
    assert.equal(modal.querySelectorAll('[data-mail-agent-account]:checked').length, 2);
    assert.ok(modal.querySelector('[data-mail-agent-token-created]').classList.contains('d-none'), 'token-created notice is hidden initially');

    const previewJson = () => JSON.parse(modal.querySelector('[data-mail-agent-preview]').textContent);
    let config = previewJson();
    assert.equal(config.apiUrl, 'https://tickets.northwind.example/api');
    assert.equal(config.token, '<FILL_API_TOKEN>');
    assert.equal(config.mailProfile, undefined);
    assert.equal(config.accounts.length, 2);
    assert.equal(config.accounts[0].email, 'no-reply@northwind.example');
    assert.equal(config.accounts[0].fromName, 'Northwind notifications');
    assert.equal(config.accounts[0].smtp.host, 'smtp.northwind.example');
    assert.equal(config.accounts[0].smtp.port, 587);
    assert.equal(config.accounts[0].smtp.username, 'no-reply@northwind.example');
    assert.equal(config.accounts[0].smtp.password, '<FILL_SMTP_PASSWORD>');
    assert.equal(config.accounts[0].imap.host, 'imap.northwind.example');
    assert.equal(config.accounts[0].imap.password, '<FILL_IMAP_PASSWORD>');
    assert.equal(config.stateFile, '/var/lib/tiny-tickets-mail-agent/state.json');

    const secondAccount = modal.querySelector('[data-mail-agent-account="mq_2"]');
    secondAccount.checked = false;
    secondAccount.dispatchEvent(new Event('change', { bubbles: true }));
    await waitFor(() => previewJson().accounts.length === 1);
    config = previewJson();
    assert.equal(config.accounts[0].email, 'no-reply@northwind.example');

    modal.querySelector('[data-mail-agent-create-token]').click();
    await waitFor(() => tokenCalls.length === 1);
    assert.equal(tokenCalls[0].userId, 'svc_core');
    assert.equal(tokenCalls[0].payload.type, 'mail_gateway');
    assert.equal(tokenCalls[0].payload.name, 'mail-agent-northwind-test');
    await waitFor(() => previewJson().token === 'tt_core_token');
    assert.match(modal.querySelector('[data-mail-agent-token-created]').textContent, /tt_core_token/);
    assert.equal(modal.querySelector('[data-mail-agent-token]').value, 'tt_core_token');

    const includeImap = modal.querySelector('[data-mail-agent-include-imap]');
    includeImap.checked = false;
    includeImap.dispatchEvent(new Event('change', { bubbles: true }));
    await waitFor(() => previewJson().accounts[0].imap === undefined);
    assert.ok(modal.querySelector('[data-mail-agent-imap-fields]').classList.contains('d-none'));
    includeImap.checked = true;
    includeImap.dispatchEvent(new Event('change', { bubbles: true }));
    await waitFor(() => previewJson().accounts[0].imap?.host === 'imap.northwind.example');

    modal.querySelector('[data-mail-agent-download]').click();
    await waitFor(() => downloadedFilename === 'mail-agent-core.json');
    assert.ok(downloadedBlob);
    const downloadedText = await new Promise((resolve, reject) => {
      const reader = new dom.window.FileReader();
      reader.onload = () => resolve(String(reader.result || ''));
      reader.onerror = () => reject(reader.error || new Error('Unable to read downloaded blob'));
      reader.readAsText(downloadedBlob);
    });
    const downloadedConfig = JSON.parse(downloadedText);
    assert.equal(downloadedConfig.token, 'tt_core_token');
    assert.equal(downloadedConfig.accounts.length, 1);
    assert.equal(downloadedConfig.accounts[0].smtp.password, '<FILL_SMTP_PASSWORD>');

    const profileSelect = modal.querySelector('[data-mail-agent-profile]');
    profileSelect.value = 'sale_sail';
    profileSelect.dispatchEvent(new Event('change', { bubbles: true }));
    await waitFor(() => setupCalls.includes('sale_sail'));
    modal = await waitFor(() => {
      const open = document.querySelector('.modal.show');
      return open && open.querySelector('[data-mail-agent-setup][data-profile="sale_sail"]') ? open : null;
    });
    assert.equal(modal.querySelector('[data-mail-agent-service-account]').value, 'svc_sail');
    config = previewJson();
    assert.equal(config.token, '<FILL_API_TOKEN>', 'profile change clears the one-time core token');
    assert.equal(config.mailProfile, 'sale_sail');
    assert.equal(config.agentName, 'sale-sail-mail-agent-northwind-test');
    assert.equal(config.accounts.length, 2);

    modal.querySelector('[data-mail-agent-create-token]').click();
    await waitFor(() => tokenCalls.length === 2);
    assert.equal(tokenCalls[1].userId, 'svc_sail');
    assert.equal(tokenCalls[1].payload.type, 'sale_sail_mail_gateway');
    await waitFor(() => previewJson().token === 'tt_sale_sail_token');
  } finally {
    window.URL.createObjectURL = originalCreate;
    window.URL.revokeObjectURL = originalRevoke;
    dom.window.HTMLAnchorElement.prototype.click = anchorClick;
  }
});

test('Teams & groups page edits shared identity via team form without routing strategy/mail fields', async () => {
  const teamForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/team.json', import.meta.url), 'utf8'));
  const updatedPayloads = [];
  stubDataSource({
    listGroups: async () => ({ total: 1, rows: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', description: 'Shared team', active: true, memberCount: 2, memberNames: 'A, B', routingStrategy: 'round_robin', routingStrategyLabel: 'Round robin', email: 'old@example.test', routingStrategyDescription: '' }] }),
    getForm: async (name) => { assert.equal(name, 'team'); return teamForm; },
    updateGroup: async (id, payload) => { updatedPayloads.push({ id, payload }); return { id, ...payload }; },
    getContext: async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: ['*'], meta: store.state.meta }),
  });
  await renderGroupsPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#groups-table'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Teams & groups/);
  assert.match(body.textContent, /shared identity records/i);
  assert.doesNotMatch(body.textContent, /Default strategy/);
  assert.doesNotMatch(body.textContent, /Shared mailbox/);
  body.querySelector('[data-action="edit-group"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.ok(modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('select[name="routingStrategy"]'), null, 'no TT routing strategy in kernel team form');
  assert.equal(modal.querySelector('input[name="email"]'), null, 'no dead group email field in kernel team form');
  modal.querySelector('input[name="name"]').value = 'Service Desk Updated';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updatedPayloads.length === 1);
  assert.equal(updatedPayloads[0].id, 'grp_1');
  assert.equal(updatedPayloads[0].payload.name, 'Service Desk Updated');
  assert.equal(updatedPayloads[0].payload.routingStrategy, undefined);
});

test('Support queues page configures routing strategy and linked inbound mail account', async () => {
  const updates = [];
  let queue = { id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', description: 'Shared team', active: true, routingStrategy: 'round_robin', routingStrategyLabel: 'Round robin', routingStrategyDescription: '', memberCount: 2, mailAccountId: null, mailAccountLabel: null, inboundEnabled: false };
  stubDataSource({
    listSupportQueues: async () => ({
      queues: [queue], mailAccounts: accountRows,
      routingStrategies: baseMeta().routingStrategies, permissions: { canManage: true },
    }),
    updateSupportQueue: async (id, payload) => {
      updates.push({ id, payload });
      queue = { ...queue, routingStrategy: payload.routingStrategy, routingStrategyLabel: payload.routingStrategy, mailAccountId: payload.mailAccountId || null, mailAccountLabel: payload.mailAccountId ? 'Network Team mailbox - network@northwind.example' : null, inboundEnabled: payload.inboundEnabled };
      return { queue };
    },
  });
  await renderSupportQueuesPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#support-queues-table'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Support queues/);
  assert.match(body.textContent, /Support queues/);
  body.querySelector('[data-action="edit-queue"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Support queue - Service Desk/);
  const strategy = modal.querySelector('#sq-strategy');
  strategy.value = 'least_load';
  const account = modal.querySelector('#sq-account');
  assert.equal(modal.querySelector('#sq-inbound').disabled, true, 'inbound disabled without inbound-capable account');
  account.value = 'mq_2';
  account.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(modal.querySelector('#sq-inbound').disabled, false);
  modal.querySelector('#sq-inbound').checked = true;
  modal.querySelector('[data-save-queue]').click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { id: 'grp_1', payload: { routingStrategy: 'least_load', mailAccountId: 'mq_2', inboundEnabled: true } });
  await waitFor(() => body.textContent.includes('Network Team mailbox'));
});

test('Notification settings page saves Tiny Tickets default account and support queue binding', async () => {
  const saves = [];
  let overview = {
    settings: { defaultMailAccountId: null, groupAccounts: {} },
    mailAccounts: accountRows,
    groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }, { id: 'grp_2', name: 'Network Team', code: 'NETWORK', active: true }],
    permissions: { canManage: true },
  };
  stubDataSource({
    getNotificationSettings: async () => overview,
    updateNotificationSettings: async (payload) => {
      saves.push(payload);
      overview = { ...overview, settings: { defaultMailAccountId: payload.defaultMailAccountId, groupAccounts: payload.groupAccounts || {} } };
      return overview;
    },
  });
  await renderNotificationSettingsPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#ns-default-account'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Notification settings/);
  assert.match(body.textContent, /Tiny Tickets default notification account/);
  assert.match(body.textContent, /Support queue bindings/);
  assert.equal(body.querySelector('[aria-labelledby="ns-queues-title"] .tt-card-body-flush'), null, 'support queue bindings keep card body padding around the table');
  assert.ok(body.querySelector('[aria-labelledby="ns-queues-title"] table')?.classList.contains('tt-table'), 'support queue bindings table uses tt-table');
  const defaultSelect = body.querySelector('#ns-default-account');
  defaultSelect.value = 'mq_1';
  const row = body.querySelector('[data-ns-group="grp_2"]');
  const accountSelect = row.querySelector('[data-ns-account]');
  accountSelect.value = 'mq_2';
  accountSelect.dispatchEvent(new Event('change', { bubbles: true }));
  const inbound = row.querySelector('[data-ns-inbound]');
  assert.equal(inbound.disabled, false);
  inbound.checked = true;
  body.querySelector('[data-action="save-notification-settings"]').click();
  await waitFor(() => saves.length === 1);
  assert.deepEqual(saves[0], {
    defaultMailAccountId: 'mq_1',
    groupAccounts: { grp_2: { mailAccountId: 'mq_2', inboundEnabled: true } },
  });
  await waitFor(() => body.querySelector('#ns-default-account')?.value === 'mq_1');
});

test('Notification settings page honours access manage=false over legacy permissions', async () => {
  stubDataSource({
    getNotificationSettings: async () => ({
      settings: { defaultMailAccountId: null, groupAccounts: {} },
      mailAccounts: accountRows,
      groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }],
      permissions: { canManage: true },
      access: { read: true, manage: false },
    }),
  });
  await renderNotificationSettingsPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('#ns-default-account'));
  assert.equal(body.querySelector('[data-action="save-notification-settings"]'), null, 'access manage=false hides save button');
  assert.equal(body.querySelector('#ns-default-account').disabled, true, 'access manage=false disables notification binding controls');
});
