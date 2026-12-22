import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const governanceModule = (await import('../../public/assets/js/modules/governance.js')).default;
const { renderGovernancePage } = await import('../../public/assets/js/pages/governance.js');
const { renderForbiddenPage } = await import('../../public/assets/js/pages/not-found.js');
const policyForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_lifecycle_policy.json', import.meta.url), 'utf8'));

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
        governance: {
          id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true,
          railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance', sidebarNote: 'Records and data lifecycle governance',
        },
      },
      enabled: ['governance'], canManage: true,
    },
    governance: { permissions: { canView: true, canManage: true } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    governanceStage1NextActions: [
      { id: 'stage2', label: 'Move to long-term stage 2' },
      { id: 'expire', label: 'Expire after stage-1 retention' },
      { id: 'retain', label: 'Retain indefinitely in stage 1' },
    ],
    governanceStage2NextActions: [
      { id: 'retain', label: 'Retain in long-term storage' },
      { id: 'expire', label: 'Expire after stage-2 retention' },
    ],
    governanceHoldObjectTypes: [
      { id: 'all', label: 'All record types' },
      { id: 'tickets', label: 'Incidents' },
      { id: 'drawers', label: 'Doc Drawer spaces' },
    ],
    governanceExpireModes: [
      { id: 'purge', label: 'Purge package and leave ledger entry' },
      { id: 'tombstone', label: 'Tombstone (purge payload, keep minimal audit record)' },
    ],
  };
}

function lifecyclePayload(overrides = {}) {
  return {
    policyRevision: 3,
    policies: [
      { objectType: 'tickets', label: 'Incidents', description: 'Closed incidents archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'changes', label: 'Changes', description: 'Closed changes archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'problems', label: 'Problems', description: 'Closed problems archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'service_requests', label: 'Service requests', description: 'Closed requests archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'drawers', label: 'Doc Drawer spaces', description: 'Archived drawers package into near-line.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'doc_drawer' },
    ],
    ledger: [
      { id: 'glg_1', at: '2026-02-10T10:00:00Z', action: 'archive', objectType: 'tickets', actorName: 'Greta Governance', details: { ageDays: 90, moved: 2 } },
      { id: 'glg_2', at: '2026-02-10T11:00:00Z', action: 'policy_updated', objectType: 'drawers', actorName: 'Greta Governance', details: { ageDays: 120, enabled: true } },
    ],
    drawerArchives: [
      { id: 'drw_old', drawerId: 'drw_old', key: 'OLD', name: 'Old service docs', archivedAt: '2026-01-15T09:00:00Z', archiveYear: '2026', archiveEntryId: 'darc_1', checksum: 'a'.repeat(64), counts: { pages: 3, files: 2, blobs: 2 } },
    ],
    stage2Entries: [
      { id: 'gle_1', objectType: 'tickets', objectId: 'tkt_1', label: 'INC-1', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_1.json', checksum: 'b'.repeat(64), stage2EnteredAt: '2026-01-20T10:00:00Z' },
    ],
    holds: [
      { id: 'ahl_1', objectType: 'all', subjectEmail: 'hold@example.test', subjectName: 'Hold Subject', reason: 'Litigation hold', reference: 'CASE-7', createdAt: '2026-02-05T10:00:00Z', createdByName: 'Greta Governance' },
    ],
    tombstones: [],
    storageProvider: { id: 'local_cold_directory', label: 'Local cold archive directory' },
    counts: { active: { tickets: 12, changes: 3, problems: 1, service_requests: 4, drawers: 2 }, archived: { tickets: 5, changes: 2, problems: 1, service_requests: 1, drawers: 1, stage2: 1, tombstones: 0 } },
    permissions: { canView: true, canManage: true },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['core:governance.view', 'core:governance.manage'];
  store.state.user = { id: 'usr_gov', name: 'Greta Governance', email: 'gov@example.test', roles: ['core:governance_manager'], roleLabel: 'Governance Manager', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('governance module descriptor and dataSource lifecycle methods exist', async () => {
  assert.equal(governanceModule.id, 'governance');
  assert.equal(governanceModule.plugin, 'governance');
  assert.equal(governanceModule.brand, 'Governance');
  assert.equal(governanceModule.routes.length, 1);
  assert.equal(governanceModule.routes[0].path, '/governance');
  for (const name of ['getGovernanceLifecycle', 'updateGovernanceLifecyclePolicy', 'runGovernanceLifecycle', 'restoreGovernanceDrawer', 'restoreGovernanceStage2', 'createGovernanceHold', 'releaseGovernanceHold']) {
    assert.equal(typeof dataSource[name], 'function', `dataSource.${name} must exist`);
  }
  const mod = await governanceModule.routes[0].load();
  assert.equal(typeof mod[governanceModule.routes[0].exportName], 'function');
});

test('Governance page renders lifecycle policies, near-line drawer archives and ledger', async () => {
  stubDataSource({ getGovernanceLifecycle: async () => lifecyclePayload() });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]'));
  assert.match(document.body.textContent, /Governance/);
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/governance"]'));
  assert.match(body.querySelector('[data-lifecycle-policy="drawers"]').textContent, /Doc Drawer spaces/);
  assert.match(body.querySelector('[data-lifecycle-policy="drawers"]').textContent, /After 90 days/);
  const archiveRow = body.querySelector('[data-governance-drawer-archive="drw_old"]');
  assert.ok(archiveRow);
  assert.match(archiveRow.textContent, /OLD/);
  assert.match(archiveRow.textContent, /Old service docs/);
  assert.match(archiveRow.textContent, /3 pages/);
  assert.ok(archiveRow.querySelector('[data-governance-action="restore-drawer"][data-drawer-id="drw_old"]'));
  assert.ok(body.querySelector('[data-governance-stage2-entry="gle_1"]'));
  assert.ok(body.querySelector('[data-governance-action="restore-stage2"][data-entry-id="gle_1"]'));
  assert.ok(body.querySelector('[data-governance-hold="ahl_1"]'));
  assert.ok(body.querySelector('[data-governance-action="release-hold"][data-hold-id="ahl_1"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="create-hold"]'));
  assert.ok(body.querySelector('[data-governance-ledger-entry="glg_1"]'));
  assert.match(body.querySelector('[data-governance-ledger-entry="glg_1"]').textContent, /Archived/);
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="dry-run"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="run"]'));
});

test('Governance page edits retention policy, previews/runs archive and restores a near-line drawer', async () => {
  const updates = [];
  const runs = [];
  const restores = [];
  let current = lifecyclePayload();
  stubDataSource({
    getGovernanceLifecycle: async () => current,
    getForm: async (name) => { assert.equal(name, 'governance_lifecycle_policy'); return policyForm; },
    updateGovernanceLifecyclePolicy: async (objectType, payload) => {
      updates.push({ objectType, payload });
      current = lifecyclePayload();
      current.policies = current.policies.map((row) => row.objectType === objectType ? { ...row, ...payload } : row);
      return { policy: { objectType, ...payload }, policies: current.policies };
    },
    runGovernanceLifecycle: async (payload) => {
      runs.push(payload);
      return { dryRun: Boolean(payload.dryRun), moved: { tickets: 1, changes: 0, problems: 0, service_requests: 0, drawers: 1 }, archivedYears: ['2026'], drawerEntries: [{ drawerId: 'drw_old', key: 'OLD', name: 'Old service docs', archiveEntryId: 'darc_1', checksum: 'a'.repeat(64) }], errors: [] };
    },
    restoreGovernanceDrawer: async (id) => { restores.push(id); return { drawerId: id, key: 'OLD', name: 'Old service docs' }; },
  });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]'));

  // Edit policy through the data-driven form.
  body.querySelector('[data-governance-action="edit-policy"][data-object-type="drawers"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const ageInput = modal.querySelector('input[name="ageDays"]');
  assert.ok(ageInput);
  ageInput.value = '120';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { objectType: 'drawers', payload: { enabled: true, ageDays: 120, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge' } });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]').textContent.includes('After 120 days'));

  // Preview and real archive sweeps.
  document.querySelector('[data-page-actions] [data-governance-action="dry-run"]').click();
  await waitFor(() => runs.length === 1);
  assert.deepEqual(runs[0], { dryRun: true });
  await waitFor(() => body.textContent.includes('Archive preview'));
  document.querySelector('[data-page-actions] [data-governance-action="run"]').click();
  const runConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  runConfirm.click();
  await waitFor(() => runs.length === 2);
  assert.deepEqual(runs[1], { dryRun: false });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.textContent.includes('Archive run completed'));

  // Restore a near-line drawer.
  body.querySelector('[data-governance-action="restore-drawer"][data-drawer-id="drw_old"]').click();
  const restoreConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  restoreConfirm.click();
  await waitFor(() => restores.length === 1);
  assert.deepEqual(restores, ['drw_old']);
});

test('Governance page restores stage-2 packages, creates and releases legal holds through data-driven forms', async () => {
  const holdFinal = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_archive_hold.json', import.meta.url), 'utf8'));
  const releaseForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_hold_release.json', import.meta.url), 'utf8'));
  const stage2Restores = [];
  const holdCreates = [];
  const holdReleases = [];
  let current = lifecyclePayload();
  stubDataSource({
    getGovernanceLifecycle: async () => current,
    getForm: async (name) => {
      if (name === 'governance_archive_hold') return holdFinal;
      if (name === 'governance_hold_release') return releaseForm;
      return policyForm;
    },
    restoreGovernanceStage2: async (id) => {
      stage2Restores.push(id);
      current = lifecyclePayload({ stage2Entries: [] });
      return { entryId: id, label: 'INC-1', stage: 'stage1' };
    },
    createGovernanceHold: async (payload) => {
      holdCreates.push(payload);
      current = lifecyclePayload();
      current.holds = [...current.holds, { id: 'ahl_2', objectType: payload.objectType, subjectEmail: payload.subjectEmail, reason: payload.reason, reference: payload.reference, createdAt: '2026-02-06T10:00:00Z', createdByName: 'Greta Governance' }];
      return { hold: current.holds.at(-1), holds: current.holds };
    },
    releaseGovernanceHold: async (id, payload) => {
      holdReleases.push({ id, payload });
      current = lifecyclePayload({ holds: [] });
      return { hold: { id, releasedAt: '2026-02-07T10:00:00Z' }, holds: [] };
    },
  });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-stage2-entry="gle_1"]'));

  // Restore stage-2 package to stage 1 with confirmation.
  body.querySelector('[data-governance-action="restore-stage2"][data-entry-id="gle_1"]').click();
  const restoreConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  restoreConfirm.click();
  await waitFor(() => stage2Restores.length === 1);
  assert.deepEqual(stage2Restores, ['gle_1']);

  // Create hold via data-driven form.
  document.querySelector('[data-page-actions] [data-governance-action="create-hold"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  const emailInput = modal.querySelector('input[name="subjectEmail"]');
  assert.ok(emailInput);
  emailInput.value = 'new.hold@example.test';
  modal.querySelector('textarea[name="reason"]').value = 'Pending investigation';
  modal.querySelector('input[name="reference"]').value = 'CASE-8';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => holdCreates.length === 1);
  assert.deepEqual(holdCreates[0], { objectType: 'all', objectId: '', subjectEmail: 'new.hold@example.test', subjectName: '', reason: 'Pending investigation', reference: 'CASE-8' });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.querySelector('[data-governance-hold="ahl_2"]'));

  // Release hold with mandatory reason.
  body.querySelector('[data-governance-action="release-hold"][data-hold-id="ahl_2"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('textarea[name="reason"]').value = 'Investigation closed';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => holdReleases.length === 1);
  assert.deepEqual(holdReleases[0], { id: 'ahl_2', payload: { reason: 'Investigation closed' } });
});

test('403 pages omit plugin sidebars (no leaked names) while other plugin error pages hydrate safely', async () => {
  const pluginDefs = {
    governance: { id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true, railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance', sidebarNote: 'Records and data lifecycle governance' },
    scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects', sidebarNote: 'Project delivery workspace' },
    doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: true, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer', sidebarNote: 'Documentation workspace' },
    work_plaza: { id: 'work_plaza', label: 'Work Plaza', brand: 'Work Plaza', enabled: true, railIcon: 'bi-shop-window', railShortLabel: 'WP', entryRoute: '/plaza', sidebarNote: 'Self-service workspace' },
    sale_sail: { id: 'sale_sail', label: 'Sale Sail', brand: 'Sale Sail', enabled: true, railIcon: 'bi-briefcase-fill', railShortLabel: 'SS', entryRoute: '/sale-sail', sidebarNote: 'CRM pipeline' },
  };
  store.state.meta = {
    ...baseMeta(),
    workspacePlugins: { available: pluginDefs, enabled: Object.keys(pluginDefs), canManage: true },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    projects: [],
    drawers: [],
    saleSailLeads: [],
  };
  store.state.permissions = ['core:governance.view'];

  // Plugin-app 403 pages must not render any sidebar/tree (no project, drawer or lead names leaked).
  for (const [pluginId, path] of Object.entries({ governance: '/governance', scope_crepe: '/projects', doc_drawer: '/drawer', work_plaza: '/plaza', sale_sail: '/sale-sail' })) {
    renderForbiddenPage({ path, pluginId, message: 'Forbidden' });
    assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), pluginDefs[pluginId].brand, `${pluginId} brand`);
    assert.equal(document.querySelector('.tt-sidebar'), null, `${pluginId} 403 renders no sidebar`);
    assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null, `${pluginId} has no loading placeholder`);
    assert.equal(document.querySelector('#tt-sidebar-toggle'), null, `${pluginId} has no sidebar toggle`);
    assert.ok(document.querySelector('.tt-app-rail'), `${pluginId} keeps the app rail`);
    assert.ok(document.querySelector('[data-error-page][data-error-code="403"]'), `${pluginId} 403 card`);
    assert.doesNotMatch(document.querySelector('.tt-main').textContent, /Service Docs|Feature verification|Runbooks|Projects|Drawers/);
  }
  assert.equal(document.querySelector('[data-error-main-app]').getAttribute('href'), '#/dashboard');

  // A server 403 while loading Governance also renders the shared error page with no sidebar.
  stubDataSource({ getGovernanceLifecycle: async () => { const error = new Error('Forbidden'); error.status = 403; throw error; } });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  assert.equal(document.querySelector('.tt-sidebar'), null);
  assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.equal(document.querySelector('[data-error-page]')?.dataset.errorCode, '403');
  assert.match(document.querySelector('[data-error-page]').textContent, /Forbidden/);
});
