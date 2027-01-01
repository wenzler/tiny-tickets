import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderLoginPage } = await import('../../public/assets/js/pages/login.js');
const { renderForgotPasswordPage, renderResetPasswordPage } = await import('../../public/assets/js/pages/password-reset.js');
const { renderAccountSecurityPage } = await import('../../public/assets/js/ui/core/account-security.js');
const { renderPlatformPage } = await import('../../public/assets/js/ui/core/platform.js');
const authSecurityForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/auth_security.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function contextFixture(overrides = {}) {
  return {
    user: { id: 'usr_1', name: 'Dana Demo', email: 'dana@example.test', roles: ['core:tenant_administrator'] },
    tenant: { id: 'ten_1', name: 'Northwind', slug: 'northwind', timezone: 'UTC' },
    permissions: ['*'], meta: { app: { name: 'Tiny Tickets', version: '1.0.0' }, roles: [], groups: [], timezones: ['UTC'] },
    csrfToken: 'csrf-new', serverTime: '2026-12-24T10:00:00Z',
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.authenticated = false;
  store.state.loginContext = {
    companyName: 'Northwind Technology Group',
    modules: [],
    tenant: { slug: 'northwind', name: 'Northwind', oidc: { enabled: true, displayName: 'Mock SSO' } },
    tenants: [],
  };
  dataSource.setupStatus = async () => ({ initialized: true });
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('login page supports SSO start, forgot link and MFA challenge verification', async () => {
  const calls = [];
  const oidcCalls = [];
  stubDataSource({
    login: async (email, password, tenant) => {
      calls.push({ email, password, tenant });
      const error = new Error('Enter your authenticator code to continue.');
      error.code = 'mfa_required';
      error.details = { challengeId: 'mfc_test' };
      throw error;
    },
    verifyMfa: async (challengeId, code) => {
      calls.push({ challengeId, code });
      return contextFixture();
    },
    oidcStart: async (tenant, returnTo) => {
      oidcCalls.push({ tenant, returnTo });
      return { authorizeUrl: '#/login', state: 'abc' };
    },
  });
  renderLoginPage();
  assert.ok(document.querySelector('[data-login-forgot]'));
  const sso = document.querySelector('#login-oidc');
  assert.ok(sso);
  assert.match(sso.textContent, /Mock SSO/);
  document.querySelector('#login-email').value = 'dana@example.test';
  document.querySelector('#login-password').value = 'Str0ngPassword!123';
  document.querySelector('#login-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => !document.querySelector('#login-mfa-form').classList.contains('d-none'));
  assert.equal(calls[0].email, 'dana@example.test');
  document.querySelector('#login-mfa-code').value = '123456';
  document.querySelector('#login-mfa-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 2);
  assert.equal(calls[1].challengeId, 'mfc_test');
  assert.equal(calls[1].code, '123456');
  assert.equal(store.state.authenticated, true);
  // SSO start call is exercised separately because the page has navigated after login.
  store.clearAuth();
  renderLoginPage();
  document.querySelector('#login-oidc').click();
  await waitFor(() => oidcCalls.length === 1);
  assert.equal(oidcCalls[0].tenant, 'northwind');
});

test('forgot and reset/invite pages submit tokenised password flows', async () => {
  const forgotCalls = [];
  const resetCalls = [];
  stubDataSource({
    forgotPassword: async (payload) => { forgotCalls.push(payload); return { sent: true, message: 'Queued.' }; },
    acceptInvite: async (payload) => { resetCalls.push(payload); return { reset: true }; },
  });
  renderForgotPasswordPage();
  document.querySelector('#forgot-email').value = 'dana@example.test';
  document.querySelector('#forgot-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => forgotCalls.length === 1);
  assert.deepEqual(forgotCalls[0], { email: 'dana@example.test', tenant: 'northwind' });
  await waitFor(() => !document.querySelector('#forgot-success').classList.contains('d-none'));

  window.location.hash = '#/reset-password?token=tok_123&tenant=northwind&kind=invite';
  renderResetPasswordPage();
  document.querySelector('#reset-password').value = 'InvitedPass!123';
  document.querySelector('#reset-confirm').value = 'InvitedPass!123';
  document.querySelector('#reset-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => resetCalls.length === 1);
  assert.equal(resetCalls[0].token, 'tok_123');
  assert.equal(resetCalls[0].tenant, 'northwind');
  assert.equal(resetCalls[0].password, 'InvitedPass!123');
  await waitFor(() => !document.querySelector('#reset-success').classList.contains('d-none'));
});

test('account security page enrolls MFA, shows recovery codes and revokes sessions', async () => {
  let mfaEnabled = false;
  const revoked = [];
  stubDataSource({
    getMfaStatus: async () => ({ enabled: mfaEnabled, required: true, recoveryCodesRemaining: mfaEnabled ? 8 : 0 }),
    listAuthSessions: async () => ({ items: [
      { id: 'ses_1', provider: 'password', ip: '10.0.0.1', userAgent: 'Test', createdAt: '2026-12-24T09:00:00Z', lastSeenAt: '2026-12-24T09:30:00Z', current: true },
      { id: 'ses_2', provider: 'password', ip: '10.0.0.2', userAgent: 'Other', createdAt: '2026-12-23T09:00:00Z', lastSeenAt: '2026-12-23T09:30:00Z', current: false },
    ], total: 2 }),
    beginMfa: async () => ({ secret: 'JBSWY3DPEHPK3PXP', otpauthUrl: 'otpauth://totp/TinyTickets:dana?secret=JBSWY3DPEHPK3PXP' }),
    confirmMfa: async (code) => { assert.equal(code, '123456'); mfaEnabled = true; return { enabled: true, recoveryCodes: ['AAAA-BBBB', 'CCCC-DDDD'] }; },
    revokeAuthSession: async (id) => { revoked.push(id); return { revoked: true, id, current: false }; },
  });
  await renderAccountSecurityPage({ path: '/account/security', query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-action="mfa-begin"]'));
  assert.match(body.textContent, /MFA not enabled/);
  assert.match(body.textContent, /Enroll now/);
  body.querySelector('[data-action="mfa-begin"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-mfa-secret]'));
  assert.match(modal.querySelector('[data-mfa-secret]').textContent, /JBSWY3DPEHPK3PXP/);
  modal.querySelector('#mfa-confirm-code').value = '123456';
  modal.querySelector('[data-mfa-confirm]').click();
  const recoveryModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-recovery-codes]')));
  assert.match(recoveryModal.textContent, /AAAA-BBBB/);
  await waitFor(() => body.querySelector('[data-action="mfa-disable"]'));
  body.querySelector('[data-action="session-revoke"]').click();
  await waitFor(() => revoked.length === 1);
  assert.deepEqual(revoked, ['ses_2']);
});

test('platform auth page renders OIDC/session/MFA summary, audit events and saves config through the data-driven form', async () => {
  let savedPayload = null;
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind', slug: 'northwind' },
    apps: [], enabledApps: [], mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [] },
    storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
    auth: {
      handler: 'local', session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer tokens',
      availableHandlers: [{ id: 'local', label: 'Local accounts' }], directory: null,
      canManageDirectory: true, canViewDirectoryDetails: true,
    },
    permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
    access: { overview: true, setup_access: true, manage_plugins: true, manage_directory: true, manage_grants: true, manage_credentials: true, main_app: true },
  };
  stubDataSource({
    getPlatformOverview: async () => overview,
    getTenantAuthConfig: async () => ({
      oidc: { enabled: false, displayName: 'Mock SSO', issuer: 'https://idp.test', clientId: 'tiny-tickets', hasClientSecret: true, scopes: 'openid email profile', allowedDomains: ['example.test'], groupClaim: 'groups', defaultRole: 'app:tiny_tickets:service_requester', autoProvision: true, roleMappings: { SsoOps: 'app:tiny_tickets:support_agent' } },
      session: { idleTimeoutMinutes: 30, absoluteTimeoutMinutes: 720 },
      mfa: { required: false, requireForPrivileged: true },
    }),
    listAuthEvents: async () => ({ items: [{ id: 'authev_1', at: '2026-12-24T10:00:00Z', event: 'login', outcome: 'success', email: 'dana@example.test' }], total: 1 }),
    getForm: async (name) => { assert.equal(name, 'auth_security'); return authSecurityForm; },
    saveTenantAuthConfig: async (tenantId, payload) => { assert.equal(tenantId, 'ten_1'); savedPayload = payload; return { oidc: { enabled: payload.oidc.enabled } }; },
    getContext: async () => contextFixture(),
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-platform-action="configure-auth-security"]'));
  assert.match(body.querySelector('[data-auth-security-summary]').textContent, /https:\/\/idp\.test/);
  assert.match(body.querySelector('[data-auth-events]').textContent, /login/);
  const authEventsTable = body.querySelector('[data-auth-events] table');
  assert.ok(authEventsTable?.classList.contains('tt-table'), 'auth events table uses tt-table');
  assert.ok(!authEventsTable.closest('.tt-card-body')?.classList.contains('tt-card-body-flush'), 'auth events table keeps card body padding');
  body.querySelector('[data-platform-action="configure-auth-security"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="oidcIssuer"]'));
  modal.querySelector('input[name="oidcEnabled"]').checked = true;
  modal.querySelector('input[name="oidcClientSecret"]').value = 'NewSecret!123';
  modal.querySelector('textarea[name="oidcRoleMappings"]').value = 'SsoOps=app:tiny_tickets:support_agent\nSsoManagers=app:tiny_tickets:incident_manager';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => savedPayload !== null);
  assert.equal(savedPayload.oidc.enabled, true);
  assert.equal(savedPayload.oidc.clientSecret, 'NewSecret!123');
  assert.deepEqual(savedPayload.oidc.roleMappings, { SsoOps: 'app:tiny_tickets:support_agent', SsoManagers: 'app:tiny_tickets:incident_manager' });
  assert.equal(savedPayload.session.idleTimeoutMinutes, 30);
  assert.equal(savedPayload.mfa.requireForPrivileged, true);
});
