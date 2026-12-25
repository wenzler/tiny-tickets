import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { FormRenderer } = await import('../../public/assets/js/ui/form-renderer.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');

function baseAdminMeta(overrides = {}) {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
      },
      enabled: ['tiny_tickets'],
      canManage: false,
    },
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [] },
      adminSections: [],
    },
    roles: [
      { id: 'core:delegated_admin', label: 'Delegated Administrator' },
      { id: 'app:tiny_tickets:service_requester', label: 'Service Requester' },
    ],
    delegatedAdminAreas: [
      { id: 'users', label: 'Users & roles', permission: 'core:delegated.users' },
      { id: 'groups', label: 'Teams & groups', permission: 'core:delegated.groups' },
      { id: 'mail', label: 'Mail accounts', permission: 'core:delegated.mail' },
      { id: 'audit', label: 'Audit logs', permission: 'core:delegated.audit' },
    ],
    groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseAdminMeta();
  store.state.permissions = ['core:delegated.users'];
  store.state.user = { id: 'usr_delegate', name: 'Dana Delegate', email: 'delegate@example.test', roles: ['core:delegated_admin'], roleLabel: 'Delegated Administrator', assignments: [] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
});

afterEach(() => {
  dom.window.close();
});

test('FormRenderer renders delegated administration area scopes and submits admin_area assignments', () => {
  const renderer = new FormRenderer({
    form: {
      id: 'user_delegate_test',
      fields: [
        { name: 'assignments', label: 'Scoped role assignments', type: 'role-assignments', col: 12 },
      ],
    },
    meta: store.state.meta,
    permissions: ['core:admin.users', 'core:delegated.users'],
    values: {
      assignments: [
        { role: 'core:delegated_admin', scopeType: 'admin_area', scopeId: 'audit' },
      ],
    },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);

  const wrapper = host.querySelector('[data-field="assignments"]');
  const rows = wrapper.querySelectorAll('[data-assignment-row]');
  assert.equal(rows.length, 1);
  const scopeType = rows[0].querySelector('[data-assignment-field="scopeType"]');
  const scopeId = rows[0].querySelector('[data-assignment-field="scopeId"]');
  assert.equal(scopeType.value, 'admin_area');
  assert.match(scopeType.textContent, /Admin area/);
  assert.equal(scopeId.value, 'audit');
  assert.deepEqual(Array.from(scopeId.options).map((option) => option.value), ['', 'users', 'groups', 'mail', 'audit']);
  assert.match(scopeId.options[4].textContent, /Audit logs/);

  // Adding another assignment and switching its scope type to admin_area resolves the shared area options.
  wrapper.querySelector('[data-assignment-add]').click();
  const nextRows = wrapper.querySelectorAll('[data-assignment-row]');
  assert.equal(nextRows.length, 2);
  nextRows[1].querySelector('[data-assignment-field="role"]').value = 'core:delegated_admin';
  const secondScopeType = nextRows[1].querySelector('[data-assignment-field="scopeType"]');
  secondScopeType.value = 'admin_area';
  secondScopeType.dispatchEvent(new Event('change', { bubbles: true }));
  const secondScopeId = wrapper.querySelectorAll('[data-assignment-row]')[1].querySelector('[data-assignment-field="scopeId"]');
  assert.deepEqual(Array.from(secondScopeId.options).map((option) => option.value), ['', 'users', 'groups', 'mail', 'audit']);
  secondScopeId.value = 'mail';
  secondScopeId.dispatchEvent(new Event('change', { bubbles: true }));

  const values = renderer.getValues();
  assert.deepEqual(values.assignments, [
    { role: 'core:delegated_admin', scopeType: 'admin_area', scopeId: 'audit' },
    { role: 'core:delegated_admin', scopeType: 'admin_area', scopeId: 'mail' },
  ]);
});

test('FormRenderer renders active team scope options and submits a team-scoped assignment', () => {
  store.state.meta = baseAdminMeta({
    roles: [
      { id: 'app:tiny_tickets:support_agent', label: 'Support Agent' },
      { id: 'app:tiny_tickets:incident_manager', label: 'Incident Manager' },
    ],
    groups: [
      { id: 'grp_active', name: 'Region North', code: 'RN', active: true },
      { id: 'grp_inactive', name: 'Dormant Team', code: 'DOR', active: false },
    ],
  });
  const renderer = new FormRenderer({
    form: {
      id: 'user_team_test',
      fields: [{ name: 'assignments', label: 'Scoped role assignments', type: 'role-assignments', col: 12 }],
    },
    meta: store.state.meta,
    permissions: ['core:admin.users'],
    values: { assignments: [{ role: 'app:tiny_tickets:support_agent', scopeType: 'team', scopeId: 'grp_active' }] },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  const wrapper = host.querySelector('[data-field="assignments"]');
  const row = wrapper.querySelector('[data-assignment-row]');
  assert.ok(row);
  const scopeType = row.querySelector('[data-assignment-field="scopeType"]');
  assert.equal(scopeType.value, 'team');
  assert.match(scopeType.textContent, /Team/);
  const scopeId = row.querySelector('[data-assignment-field="scopeId"]');
  assert.equal(scopeId.value, 'grp_active');
  assert.deepEqual(Array.from(scopeId.options).map((option) => option.value), ['', 'grp_active']);
  scopeId.value = 'grp_active';
  scopeId.dispatchEvent(new Event('change', { bubbles: true }));
  assert.deepEqual(renderer.getValues().assignments, [
    { role: 'app:tiny_tickets:support_agent', scopeType: 'team', scopeId: 'grp_active' },
  ]);
});

test('Administration navigation exposes only delegated areas granted to the actor', () => {
  store.state.permissions = ['core:delegated.users'];
  renderShell({ path: '/admin/users', title: 'Users & roles', subtitle: '', contentHtml: '' });
  let sidebar = document.querySelector('.tt-sidebar');
  assert.ok(sidebar.querySelector('a[href="#/admin/users"]'), 'users delegate sees Users & roles');
  assert.equal(sidebar.querySelector('a[href="#/admin/mail"]'), null, 'users delegate does not see Mail accounts');
  assert.equal(sidebar.querySelector('a[href="#/admin/auth"]'), null, 'users delegate does not see Authentication');
  assert.equal(sidebar.querySelector('a[href="#/admin/apps"]'), null, 'users delegate does not see Apps & plugins');

  store.state.permissions = ['core:delegated.audit'];
  renderShell({ path: '/admin/auth', title: 'Authentication', subtitle: '', contentHtml: '' });
  sidebar = document.querySelector('.tt-sidebar');
  assert.ok(sidebar.querySelector('a[href="#/admin/auth"]'), 'audit delegate sees Authentication');
  assert.equal(sidebar.querySelector('a[href="#/admin/users"]'), null, 'audit delegate does not see Users & roles');
  assert.equal(sidebar.querySelector('a[href="#/admin/mail"]'), null, 'audit delegate does not see Mail accounts');

  store.state.permissions = ['core:delegated.mail'];
  renderShell({ path: '/admin/mail', title: 'Mail accounts', subtitle: '', contentHtml: '' });
  sidebar = document.querySelector('.tt-sidebar');
  assert.ok(sidebar.querySelector('a[href="#/admin/mail"]'), 'mail delegate sees Mail accounts');
  assert.equal(sidebar.querySelector('a[href="#/admin/users"]'), null, 'mail delegate does not see Users & roles');
  assert.equal(sidebar.querySelector('a[href="#/admin/auth"]'), null, 'mail delegate does not see Authentication');
});
