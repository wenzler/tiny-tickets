import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderShell, renderPublicLayout } = await import('../../public/assets/js/ui/shell.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.8.0' },
    roles: [], groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    platform: {
      mainApp: {
        current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets',
        options: [{ id: 'tiny_tickets', label: 'Tiny Tickets', entryRoute: '/dashboard', kind: 'core', railIcon: 'bi-ticket-perforated-fill' }],
      },
    },
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  dom.window.document.documentElement.setAttribute('data-bs-theme', 'dark');
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
  dom.window.document.documentElement.setAttribute('data-bs-theme', 'dark');
});

test('topbar notification inbox shows unread badge, marks read/navigates and keeps theme switch in the user menu', async () => {
  const calls = { read: [], readAll: 0 };
  const items = [
    {
      id: 'ntf_1', appId: 'tiny_tickets', type: 'approval_requested', entityType: 'ticket', entityId: 'tkt_1',
      reference: 'INC-000001', params: { approvalId: 'apr_1', approvalTitle: 'Incident approval' },
      actionHref: '#/tickets/tkt_1', actorId: 'usr_agent', actorName: 'Aaron Agent',
      createdAt: '2026-12-24T10:00:00Z', readAt: null, dedupeKey: 'apr:1',
    },
    {
      id: 'ntf_2', appId: 'work_plaza', type: 'service_request_approved', entityType: 'service_request', entityId: 'srv_1',
      reference: 'SR-000003', params: { status: 'approved' },
      actionHref: '#/plaza/requests', actorId: 'usr_manager', actorName: 'Morgan Manager',
      createdAt: '2026-12-24T09:00:00Z', readAt: '2026-12-24T09:30:00Z', dedupeKey: 'sr:1',
    },
  ];
  stubDataSource({
    listMyNotifications: async (params) => {
      assert.equal(params.limit, 10);
      return { items, total: 14, unreadCount: 12 };
    },
    markMyNotificationRead: async (id) => {
      calls.read.push(id);
      return { notification: { ...items[0], readAt: '2026-12-24T10:05:00Z' }, unreadCount: 11 };
    },
    markAllMyNotificationsRead: async () => {
      calls.readAll++;
      return { updated: 11, unreadCount: 0 };
    },
  });

  renderShell({ path: '/tickets', title: 'Incidents', subtitle: '', contentHtml: '' });
  const badge = await waitFor(() => document.querySelector('[data-notification-badge]:not(.d-none)'));
  assert.equal(badge.textContent, '9+', 'unread badge caps at 9+');
  const toggle = document.querySelector('[data-notification-toggle]');
  assert.ok(toggle.getAttribute('aria-label').includes('12 unread'));
  assert.ok(document.querySelector('.tt-topbar .tt-notification-menu'), 'bell replaces the standalone topbar theme toggle');
  const themeToggle = document.querySelector('.tt-user-menu [data-theme-toggle]');
  assert.ok(themeToggle, 'theme toggle lives inside the user dropdown');
  assert.equal(document.querySelectorAll('.tt-topbar [data-theme-toggle]').length, 1, 'no standalone topbar theme button remains');
  assert.match(document.querySelector('.tt-user-menu').textContent, /Colour mode/);
  themeToggle.click();
  assert.equal(document.documentElement.getAttribute('data-bs-theme'), 'light', 'theme switcher still toggles the theme');
  assert.ok(themeToggle.innerHTML.includes('bi-moon-stars-fill'));
  themeToggle.click();
  assert.equal(document.documentElement.getAttribute('data-bs-theme'), 'dark');

  const list = await waitFor(() => document.querySelector('[data-notification-list] [data-notification-id="ntf_1"]'));
  assert.match(list.textContent, /Approval requested/);
  assert.match(list.textContent, /Aaron Agent requested approval for INC-000001/);
  assert.ok(list.classList.contains('is-unread'));
  const readItem = document.querySelector('[data-notification-id="ntf_2"]');
  assert.ok(readItem);
  assert.ok(!readItem.classList.contains('is-unread'));

  list.click();
  await waitFor(() => calls.read.length === 1);
  assert.deepEqual(calls.read, ['ntf_1']);
  await waitFor(() => window.location.hash === '#/tickets/tkt_1');
  assert.ok(!document.querySelector('[data-notification-id="ntf_1"]').classList.contains('is-unread'));
  await waitFor(() => document.querySelector('[data-notification-badge]').textContent === '9+');

  document.querySelector('[data-notification-read-all]').click();
  await waitFor(() => calls.readAll === 1);
  await waitFor(() => document.querySelector('[data-notification-badge]').classList.contains('d-none'));
  assert.ok(Array.from(document.querySelectorAll('.tt-notification-item')).every((item) => !item.classList.contains('is-unread')));

  // Public layouts keep their own standalone theme toggle because they have no user menu.
  renderPublicLayout({ contentHtml: '<p>Public</p>' });
  assert.ok(document.querySelector('.tt-public [data-theme-toggle]'));
});

test('topbar notification inbox renders empty and error states and retries loading', async () => {
  let mode = 'empty';
  let calls = 0;
  stubDataSource({
    listMyNotifications: async () => {
      calls++;
      if (mode === 'error') throw new Error('Notifications offline');
      if (mode === 'retry') {
        return {
          items: [{
            id: 'ntf_retry', appId: 'tiny_tickets', type: 'task_assigned', entityType: 'task', entityId: 'tsk_1',
            reference: 'Review the change checklist', params: { taskTitle: 'Review the change checklist' },
            actionHref: '#/changes/chg_1', actorId: 'usr_1', actorName: 'Dana Demo',
            createdAt: '2026-12-24T10:00:00Z', readAt: null, dedupeKey: 'tsk:1',
          }],
          total: 1,
          unreadCount: 1,
        };
      }
      return { items: [], total: 0, unreadCount: 0 };
    },
  });

  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  await waitFor(() => document.querySelector('[data-notification-state="empty"]'));
  assert.ok(document.querySelector('[data-notification-badge]').classList.contains('d-none'));
  assert.equal(document.querySelector('[data-notification-read-all]').disabled, true);

  mode = 'error';
  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  await waitFor(() => document.querySelector('[data-notification-state="error"]'));
  assert.match(document.querySelector('[data-notification-state="error"]').textContent, /Unable to load notifications/);

  mode = 'retry';
  document.querySelector('[data-notification-retry]').click();
  await waitFor(() => document.querySelector('[data-notification-id="ntf_retry"]'));
  assert.ok(calls >= 3);
  assert.equal(document.querySelector('[data-notification-badge]').textContent, '1');
  assert.equal(document.querySelector('[data-notification-read-all]').disabled, false);
});
