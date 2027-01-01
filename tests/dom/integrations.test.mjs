import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { renderIntegrationsPage } = await import('../../public/assets/js/ui/core/integrations.js');
const webhookForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/webhook_subscription.json', import.meta.url), 'utf8'));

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
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    roles: [],
    groups: [],
    webhookEvents: [
      { id: '*', label: 'All events (*)' },
      { id: 'ticket.created', label: 'ticket.created' },
      { id: 'ticket.updated', label: 'ticket.updated' },
    ],
    platform: { canAccessSetup: true, adminSections: [], mainApp: { options: [] } },
    workspacePlugins: { available: { tiny_tickets: { enabled: true, label: 'Tiny Tickets', brand: 'Tiny Tickets' } }, enabled: ['tiny_tickets'] },
  };
  store.state.permissions = ['core:admin.integrations'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

function overviewFixture(subscriptions, deliveries) {
  return {
    subscriptions,
    events: [{ id: 'ticket.created', category: 'tickets' }, { id: 'ticket.updated', category: 'tickets' }],
    deliveries,
    deliveryTotal: deliveries.length,
    protocol: { signatureHeader: 'X-TinyTickets-Signature', replayWindowSeconds: 300 },
  };
}

test('Integrations admin page lists subscriptions/delivery log, queues test pings/retries and masks secrets', async () => {
  const subscriptions = [{
    id: 'whk_1', name: 'Chat bridge', url: 'https://hooks.example.test/chat', eventTypes: ['ticket.created'], active: true,
    headers: {}, description: 'Notify chat', hasSecret: true, secretMasked: '********',
    lastDelivery: { status: 'delivered', eventType: 'ticket.created', at: '2026-12-24T10:00:00.000Z' },
    createdAt: '2026-12-24T09:00:00.000Z', updatedAt: '2026-12-24T09:00:00.000Z',
  }];
  const deliveries = [
    { id: 'wdl_1', subscriptionId: 'whk_1', eventId: 'evt_1', eventType: 'ticket.created', url: 'https://hooks.example.test/chat', status: 'delivered', attempts: 1, lastStatusCode: 200, lastError: null, createdAt: '2026-12-24T10:00:00.000Z', updatedAt: '2026-12-24T10:00:00.000Z' },
    { id: 'wdl_2', subscriptionId: 'whk_1', eventId: 'evt_2', eventType: 'ticket.updated', url: 'https://hooks.example.test/chat', status: 'dead_letter', attempts: 5, lastStatusCode: 500, lastError: 'Webhook endpoint returned HTTP 500.', createdAt: '2026-12-24T10:05:00.000Z', updatedAt: '2026-12-24T10:06:00.000Z' },
  ];
  let overviewCalls = 0;
  const tested = [];
  const retried = [];
  stubDataSource({
    getWebhooksOverview: async () => { overviewCalls++; return overviewFixture(subscriptions, deliveries); },
    testWebhookSubscription: async (id) => { tested.push(id); return { delivery: { id: 'wdl_test', status: 'queued' }, eventId: 'evt_test' }; },
    retryWebhookDelivery: async (id) => { retried.push(id); return { id, status: 'queued' }; },
  });

  await renderIntegrationsPage({ isCurrent: () => true });
  const row = await waitFor(() => document.querySelector('[data-subscription-id="whk_1"]'));
  assert.match(row.textContent, /Chat bridge/);
  assert.match(row.textContent, /Configured/);
  const subscriptionsSection = document.querySelector('[aria-labelledby="integrations-subscriptions-title"]');
  assert.ok(subscriptionsSection.classList.contains('tt-table-card'));
  assert.equal(subscriptionsSection.querySelector('.tt-card-body-flush'), null, 'integrations tables keep card body padding');
  assert.ok(subscriptionsSection.querySelector('table')?.classList.contains('tt-table'), 'integrations tables use tt-table');
  assert.ok(document.querySelector('[aria-labelledby="integrations-deliveries-title"] table')?.classList.contains('tt-table'));
  assert.doesNotMatch(document.querySelector('[data-page-body]').textContent, /secretKey|secretEncrypted/);
  assert.ok(document.querySelector('[data-delivery-id="wdl_2"]'));
  assert.match(document.querySelector('[data-delivery-id="wdl_2"]').textContent, /Dead letter/);
  assert.match(document.querySelector('[data-delivery-id="wdl_2"]').textContent, /HTTP 500/);
  assert.equal(overviewCalls, 1);

  document.querySelector('[data-action="test-integration"]').click();
  await waitFor(() => tested.length === 1 && overviewCalls === 2);
  assert.deepEqual(tested, ['whk_1']);

  document.querySelector('[data-action="retry-delivery"]').click();
  await waitFor(() => retried.length === 1 && overviewCalls >= 3);
  assert.deepEqual(retried, ['wdl_2']);

  // Admin sidebar exposes the page link for integration administrators.
  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  assert.ok(document.querySelector('.tt-sidebar a[href="#/admin/integrations"]'));
});

test('Integrations page creates, edits and deletes webhook subscriptions through data-driven forms', async () => {
  const subscriptions = [];
  let createdPayload = null;
  let updatedPayload = null;
  const deleted = [];
  stubDataSource({
    getForm: async (name) => {
      if (name !== 'webhook_subscription') throw new Error('unexpected form ' + name);
      return webhookForm;
    },
    getWebhooksOverview: async () => overviewFixture(subscriptions, []),
    createWebhookSubscription: async (payload) => {
      createdPayload = payload;
      const created = {
        id: 'whk_new', name: payload.name, url: payload.url, eventTypes: payload.eventTypes, active: payload.active,
        headers: {}, description: payload.description || '', hasSecret: true, secretMasked: '********',
        lastDelivery: null, createdAt: '2026-12-24T11:00:00.000Z', updatedAt: '2026-12-24T11:00:00.000Z',
      };
      subscriptions.push(created);
      return created;
    },
    updateWebhookSubscription: async (id, payload) => {
      updatedPayload = { id, payload };
      const existing = subscriptions.find((row) => row.id === id);
      Object.assign(existing, { name: payload.name, url: payload.url, eventTypes: payload.eventTypes, active: payload.active, description: payload.description || '' });
      return existing;
    },
    deleteWebhookSubscription: async (id) => {
      deleted.push(id);
      const index = subscriptions.findIndex((row) => row.id === id);
      if (index >= 0) subscriptions.splice(index, 1);
      return { deleted: true, id };
    },
  });

  await renderIntegrationsPage({ isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="add-integration"]'));
  assert.equal(document.querySelectorAll('[data-subscription-id]').length, 0);

  document.querySelector('[data-action="add-integration"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Status page';
  modal.querySelector('input[name="url"]').value = 'https://hooks.example.test/status';
  modal.querySelector('input[name="secret"]').value = 'super-secret-signing-key-1234';
  modal.querySelector('input[name="eventTypes"][value="ticket.created"]').checked = true;
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null && !document.querySelector('.modal.show'));
  assert.equal(createdPayload.name, 'Status page');
  assert.equal(createdPayload.url, 'https://hooks.example.test/status');
  assert.equal(createdPayload.secret, 'super-secret-signing-key-1234');
  assert.deepEqual(createdPayload.eventTypes, ['ticket.created']);
  await waitFor(() => document.querySelector('[data-subscription-id="whk_new"]'));

  // Editing leaves the secret blank by default so the existing secret remains unchanged.
  document.querySelector('[data-action="edit-integration"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Status page');
  assert.equal(modal.querySelector('input[name="secret"]').value, '');
  modal.querySelector('input[name="name"]').value = 'Status page v2';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updatedPayload !== null && !document.querySelector('.modal.show'));
  assert.equal(updatedPayload.id, 'whk_new');
  assert.equal(updatedPayload.payload.name, 'Status page v2');
  assert.equal(Object.prototype.hasOwnProperty.call(updatedPayload.payload, 'secret'), false);
  await waitFor(() => document.querySelector('[data-subscription-id="whk_new"]').textContent.includes('Status page v2'));

  document.querySelector('[data-action="delete-integration"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deleted.length === 1 && !document.querySelector('[data-subscription-id="whk_new"]'));
  assert.deepEqual(deleted, ['whk_new']);
});
