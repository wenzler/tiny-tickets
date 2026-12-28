import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { routeDecision } = await import('../../public/assets/js/core/authorization.js');
const {
  appLandingRoute,
  appNavigation,
  canSeeView,
  gateForPath,
  getGatekeepingProjection,
  getRoleDefinition,
  getSharedRoleDefinitions,
} = await import('../../public/assets/js/core/gatekeeping.js');
const { skywriterSidebarBodyHtml, hydratePluginSidebar } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const { renderSkywriterPage } = await import('../../public/assets/js/pages/skywriter.js');


function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        skywriter: { id: 'skywriter', label: 'Skywriter', brand: 'Skywriter', enabled: true, railIcon: 'bi-hdd-rack-fill', railShortLabel: 'SW', entryRoute: '/skywriter', sidebarNote: 'Declarative infrastructure control plane' },
      },
      enabled: ['tiny_tickets', 'skywriter'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

function baseProjection(overrides = {}) {
  const allowed = (route, patterns, labelKey, key, icon, allowedFlag = true, reason = 'allowed') => ({
    id: `skywriter.${key}`,
    app: 'skywriter',
    route,
    routePatterns: patterns,
    allowed: allowedFlag,
    reason: allowedFlag ? 'allowed' : reason,
    requirements: { allOf: [{ object: 'skywriter_site', operation: 'read', scope: 'platform' }], anyOf: [] },
    nav: { key, group: 'fleet', label: key, labelKey, icon, order: 10 },
  });
  const views = {
    'skywriter.overview': allowed('/skywriter', ['/skywriter'], 'pages.skywriter.nav.overview', 'overview', 'bi-speedometer2'),
    'skywriter.sites': allowed('/skywriter/sites', ['/skywriter/sites', '/skywriter/sites/:id'], 'pages.skywriter.nav.sites', 'sites', 'bi-geo-alt'),
    'skywriter.hosts': allowed('/skywriter/hosts', ['/skywriter/hosts', '/skywriter/hosts/:id'], 'pages.skywriter.nav.hosts', 'hosts', 'bi-hdd-rack', false, 'denied_domain_constraint'),
    'skywriter.virtual-machines': allowed('/skywriter/virtual-machines', ['/skywriter/virtual-machines'], 'pages.skywriter.nav.virtualMachines', 'virtual-machines', 'bi-pc-display'),
    'skywriter.settings': {
      id: 'skywriter.settings', app: 'skywriter', route: '/admin/skywriter/settings', routePatterns: ['/admin/skywriter/settings'],
      allowed: true, reason: 'allowed', requirements: { allOf: [], anyOf: [{ object: 'skywriter_settings', operation: 'read', scope: 'tenant' }] },
      nav: { key: 'settings', group: 'administration', label: 'Skywriter settings', labelKey: 'pages.skywriterSettings.title', icon: 'bi-gear', order: 10 },
    },
  };
  const navigation = [
    { id: 'fleet', label: 'Fleet', labelKey: 'pages.skywriter.nav.fleet', icon: 'bi-hdd-rack', links: [
      views['skywriter.overview'], views['skywriter.sites'], views['skywriter.virtual-machines'],
    ].filter((view) => view.allowed).map((view) => ({
      view: view.id, key: view.nav.key, href: `#${view.route}`, match: view.route,
      label: view.nav.label, labelKey: view.nav.labelKey, icon: view.nav.icon,
    })) },
    { id: 'administration', label: 'Administration', labelKey: 'shell.administration', icon: 'bi-gear', links: [{
      view: 'skywriter.settings', key: 'settings', href: '#/admin/skywriter/settings', match: '/admin/skywriter/settings',
      label: 'Skywriter settings', labelKey: 'pages.skywriterSettings.title', icon: 'bi-gear',
    }] },
  ];
  const routes = Object.values(views).flatMap((view) => view.routePatterns.map((pattern) => ({
    pattern, route: view.route, app: 'skywriter', view: view.id, allowed: view.allowed, reason: view.reason,
  })));
  return {
    schema: 'tiny-tickets-ui-gate-v1',
    schemaVersion: 1,
    actor: {
      roles: ['app:skywriter:tenant_operator'],
      roleDefinitions: {
        'app:skywriter:tenant_operator': { id: 'app:skywriter:tenant_operator', label: 'Skywriter tenant operator', rank: 28, landingRoutes: { skywriter: '/skywriter/virtual-machines' } },
      },
      teamIds: [],
    },
    apps: {
      skywriter: {
        id: 'skywriter', enabled: true, defaultRoute: '/skywriter/virtual-machines',
        navigation, views,
      },
    },
    routes,
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['app:skywriter:view'];
  store.state.user = { id: 'usr_tenant_op', name: 'Tess Operator', email: 'tess@example.test', roles: ['app:skywriter:tenant_operator'], assignments: [] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
  store.state.access = {
    schema: 'tiny-tickets-security-catalog-v1',
    schemaVersion: 1,
    actor: { id: 'usr_tenant_op', roles: ['app:skywriter:tenant_operator'], permissions: ['app:skywriter:view', 'app:skywriter:operation.manage'], capabilities: {} },
    roles: {
      'app:skywriter:tenant_operator': {
        id: 'app:skywriter:tenant_operator', label: 'Skywriter tenant operator', description: 'Tenant infrastructure operator',
        rank: 28, color: 'primary', platformScoped: false, landingRoutes: { skywriter: '/skywriter/virtual-machines' },
        permissions: ['app:skywriter:view', 'app:skywriter:operation.manage'],
      },
    },
    ui: baseProjection(),
  };
});

afterEach(() => {
  store.state.access = null;
});

test('gatekeeping projection derives view decisions and role landing from the shared role definition', () => {
  assert.equal(getGatekeepingProjection().schema, 'tiny-tickets-ui-gate-v1');
  assert.equal(getSharedRoleDefinitions()['app:skywriter:tenant_operator'].label, 'Skywriter tenant operator');
  assert.equal(getRoleDefinition('app:skywriter:tenant_operator').landingRoutes.skywriter, '/skywriter/virtual-machines');
  assert.equal(canSeeView('skywriter.virtual-machines', 'skywriter'), true);
  assert.equal(canSeeView('skywriter.hosts', 'skywriter'), false);
  assert.equal(appLandingRoute('skywriter'), '/skywriter/virtual-machines');
  assert.equal(appNavigation('skywriter')[0].links.some((link) => link.key === 'hosts'), false);
  assert.equal(gateForPath('/skywriter/sites/sws_1', 'skywriter').id, 'skywriter.sites');
  assert.equal(gateForPath('/skywriter/hosts/swh_1', 'skywriter').allowed, false);
  assert.equal(gateForPath('/admin/skywriter/settings', 'skywriter').id, 'skywriter.settings');
});

test('route guard consumes projected view decisions before legacy capability checks', () => {
  const allowed = routeDecision({ app: 'skywriter', view: 'skywriter.virtual-machines', permissions: ['app:skywriter:view'] });
  assert.equal(allowed.allowed, true);
  const denied = routeDecision({ app: 'skywriter', view: 'skywriter.hosts', permissions: ['*'] });
  assert.equal(denied.allowed, false);
  assert.equal(denied.reason, 'denied_domain_constraint');
  assert.equal(denied.viewId, 'skywriter.hosts');
  const byPath = routeDecision({ app: 'skywriter', permissions: ['*'] }, { path: '/skywriter/hosts/swh_1' });
  assert.equal(byPath.allowed, false, 'path-based gate denies dynamic detail route');
  const noProjection = { ...store.state.access, ui: null };
  store.state.access = noProjection;
  assert.equal(routeDecision({ app: 'skywriter', permissions: ['app:skywriter:view'] }).allowed, true, 'legacy capability fallback remains when no projection exists');
});

test('Skywriter sidebar renders only projected views and exposes the settings link', () => {
  const sidebar = document.createElement('nav');
  sidebar.innerHTML = skywriterSidebarBodyHtml({ path: '/skywriter/virtual-machines' });
  const links = Array.from(sidebar.querySelectorAll('.tt-tree-link')).map((link) => link.getAttribute('data-skywriter-nav'));
  assert.deepEqual(links, ['overview', 'sites', 'virtual-machines', 'settings']);
  assert.equal(sidebar.querySelector('[data-skywriter-nav="hosts"]'), null, 'denied Hosts link is omitted');
  assert.ok(sidebar.querySelector('[data-skywriter-nav="virtual-machines"].active'), 'active route comes from projected navigation');
  assert.equal(sidebar.querySelector('[data-skywriter-nav-group="administration"] .tt-tree-label').textContent.trim(), 'Administration');
  assert.ok(sidebar.querySelector('[data-skywriter-nav="settings"]').getAttribute('href') === '#/admin/skywriter/settings');

  const shell = { sidebarBodyEl: document.createElement('div') };
  hydratePluginSidebar(shell, '/skywriter/hosts', 'skywriter');
  assert.equal(shell.sidebarBodyEl.querySelector('[data-skywriter-nav="hosts"]'), null, 'hydrated sidebar also consumes projection');
  assert.equal(shell.sidebarBodyEl.querySelectorAll('.tt-tree-link').length, 4);
});

test('Skywriter page honours the projected view gate before fetching data', async () => {
  let fetched = false;
  const { dataSource } = await import('../../public/assets/js/data/index.js');
  const original = dataSource.getSkywriterOverview;
  dataSource.getSkywriterOverview = async () => { fetched = true; return {}; };
  try {
    await renderSkywriterPage({ path: '/skywriter/hosts', query: {}, isCurrent: () => true });
    await waitFor(() => document.querySelector('[data-error-page]'));
    assert.equal(fetched, false, 'forbidden view does not call the API');
  } finally {
    dataSource.getSkywriterOverview = original;
  }
});
