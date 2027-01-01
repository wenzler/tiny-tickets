import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { t } = await import('../../public/assets/js/i18n/messages.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { setSkywriterDataContext, SKYWRITER_DATA_CALLS } = await import('../../public/assets/js/ui/skywriter-data.js');
const { hasAnyCapability } = await import('../../public/assets/js/core/authorization.js');
const { renderErrorPage, renderPluginLoadError, errorStatus } = await import('../../public/assets/js/ui/page-error.js');
const {
  renderOverview, renderSites, renderSiteDetail, renderSiteCells, renderSiteCellDetail,
  renderHosts, renderHostDetail, renderStorage, renderNetworks, renderVirtualMachines,
  renderGuestImages, renderOperations, renderOperationDetail, renderPlans, renderPlanDetail,
  renderApprovals, renderUsage, renderBackups, renderRecovery, renderUpgrades,
  renderRolloutDetail, renderHealing, renderAlerts, renderAuditLog,
} = await import('../../public/assets/js/ui/skywriter-screens.js');
const { renderSkywriterSettingsScreen } = await import('../../public/assets/js/ui/skywriter-settings-screen.js');
const { renderSkywriterBillingScreen } = await import('../../public/assets/js/ui/skywriter-billing-screen.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));
const siteForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_site.json', import.meta.url), 'utf8'));
const settingsForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_settings.json', import.meta.url), 'utf8'));
const hostForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_host.json', import.meta.url), 'utf8'));

function fieldControl(root, name) {
  return root.querySelector(`select[name="${name}"], [data-autocomplete] input[type="hidden"][name="${name}"]`);
}

function setField(root, name, value) {
  const control = fieldControl(root, name);
  assert.ok(control, `form field ${name} exists`);
  control.value = value;
  control.dispatchEvent(new Event('change', { bubbles: true }));
  return control;
}

function fieldValue(root, name) {
  return fieldControl(root, name)?.value;
}
const secretRefForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_secret_ref.json', import.meta.url), 'utf8'));
const enrollmentForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_enrollment.json', import.meta.url), 'utf8'));
const enrollmentClaimForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_enrollment_claim.json', import.meta.url), 'utf8'));
const identityRotateForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_identity_rotate.json', import.meta.url), 'utf8'));
const consoleKeyForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_console_signing_key.json', import.meta.url), 'utf8'));
const planForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_plan.json', import.meta.url), 'utf8'));
const rateCardForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_rate_card.json', import.meta.url), 'utf8'));
const billingAccountForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_billing_account.json', import.meta.url), 'utf8'));
const invoiceDraftForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_invoice_draft.json', import.meta.url), 'utf8'));
const invoiceExportForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_invoice_export.json', import.meta.url), 'utf8'));
const invoiceVoidForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_invoice_void.json', import.meta.url), 'utf8'));
const approvalDecisionForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_approval_decision.json', import.meta.url), 'utf8'));
const siteCellForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_site_cell.json', import.meta.url), 'utf8'));
const siteSnapshotForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_site_snapshot.json', import.meta.url), 'utf8'));
const skywriterManifest = pluginsJson.apps.find((app) => app.id === 'skywriter');
const cmdbLinkForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_cmdb_link.json', import.meta.url), 'utf8'));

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
    skywriterSites: [{ id: 'sws_1', name: 'Frankfurt DC 1' }],
    skywriterHosts: [{ id: 'swh_1', name: 'KVM host 1' }],
    skywriterPlanTypes: [{ id: 'drain_migrate', label: 'Drain and migrate' }, { id: 'site_recovery', label: 'Site recovery' }, { id: 'custom', label: 'Custom plan' }],
    skywriterPlanStepKinds: [{ id: 'operation', label: 'Operation' }, { id: 'backup_create', label: 'Create backup' }, { id: 'site_failover', label: 'Site failover' }],
    skywriterResourceTypes: [{ id: 'site', label: 'Site' }, { id: 'host', label: 'Host' }],
    skywriterOperationTypes: [{ id: 'operation.sync', label: 'Sync operation' }, { id: 'site.failover', label: 'Fail over site' }],
    skywriterPlanStates: [{ id: 'running', label: 'Running' }, { id: 'paused', label: 'Paused' }],
    skywriterPlanStepStates: [{ id: 'pending', label: 'Pending' }, { id: 'succeeded', label: 'Succeeded' }, { id: 'running', label: 'Running' }, { id: 'compensated', label: 'Compensated' }],
    skywriterSiteCells: [{ id: 'swcell_1', name: 'Primary cell', siteId: 'sws_1' }, { id: 'swcell_2', name: 'Relay cell', siteId: 'sws_1' }],
    skywriterSiteCellRoles: [{ id: 'primary', label: 'Primary' }, { id: 'relay', label: 'Relay' }],
    skywriterSiteCellProtocols: [{ id: 'https_mtls', label: 'HTTPS with mTLS' }, { id: 'local_mock', label: 'Local mock' }],
    skywriterSiteCellAutonomyModes: [{ id: 'full', label: 'Full' }, { id: 'limited', label: 'Limited' }, { id: 'observe', label: 'Observe only' }],
    skywriterSiteCellSharedScopes: [{ id: 'site_metadata', label: 'Site metadata' }, { id: 'hosts', label: 'Hosts' }],
    skywriterSiteCellSnapshotAlgorithms: [{ id: 'mock-sha256', label: 'Deterministic mock SHA-256' }],
    skywriterProviderFeatures: [{ id: 'plans', label: 'Plans' }, { id: 'site_cells', label: 'Site cells' }],
    skywriterSecretRefs: [{ id: 'swsec_1', name: 'Site join ref' }],
    skywriterEnrollmentTargetTypes: [{ id: 'site_cell', label: 'Site cell' }, { id: 'host_agent', label: 'Host agent' }],
    skywriterEnrollmentStatuses: [{ id: 'pending', label: 'Pending' }, { id: 'issued', label: 'Issued' }, { id: 'claimed', label: 'Claimed' }, { id: 'expired', label: 'Expired' }, { id: 'revoked', label: 'Revoked' }],
    skywriterCredentialTargetTypes: [{ id: 'site_cell', label: 'Site cell' }, { id: 'host_agent', label: 'Host agent' }, { id: 'console_gateway', label: 'Console gateway' }],
    skywriterCredentialStatuses: [{ id: 'active', label: 'Active' }, { id: 'rotating', label: 'Rotating' }, { id: 'revoked', label: 'Revoked' }, { id: 'expired', label: 'Expired' }],
    skywriterDeploymentModes: [{ id: 'development', label: 'Development' }, { id: 'production', label: 'Production' }],
    skywriterSiteSnapshots: [],
    skywriterSecretProviders: [{ id: 'openbao', label: 'OpenBao' }, { id: 'vault', label: 'Vault' }, { id: 'docker_secret', label: 'Docker secret' }, { id: 'kubernetes_secret', label: 'Kubernetes secret' }, { id: 'dev_file', label: 'Dev file' }],
    skywriterSecretPurposes: [{ id: 'site_join', label: 'Site join' }, { id: 'mtls_client', label: 'mTLS client' }, { id: 'object_store', label: 'Object store' }, { id: 'console_signing', label: 'Console signing' }, { id: 'provider_api', label: 'Provider API' }, { id: 'registry', label: 'Registry' }, { id: 'backup', label: 'Backup' }],
    skywriterSecretScopes: [{ id: 'platform', label: 'Platform' }, { id: 'site', label: 'Site' }, { id: 'host', label: 'Host' }, { id: 'tenant', label: 'Tenant' }],
    skywriterMetrics: [
      { id: 'compute.vcpu', label: 'vCPU allocation', unit: 'vcpu_hour', billableCandidate: true },
      { id: 'storage.block', label: 'Block storage', unit: 'gib_month', billableCandidate: true },
      { id: 'console.session', label: 'Console session', unit: 'minute', billableCandidate: false },
    ],
    skywriterUsageResourceTypes: [{ id: 'tenant', label: 'Tenant' }, { id: 'project', label: 'Project' }, { id: 'site', label: 'Site' }, { id: 'volume', label: 'Volume' }],
    skywriterUsageSources: [{ id: 'provider', label: 'Provider' }, { id: 'site', label: 'Site' }, { id: 'manual', label: 'Manual' }],
    skywriterBillingRateCardScopes: [{ id: 'tenant', label: 'Tenant' }, { id: 'project', label: 'Project' }, { id: 'site', label: 'Site' }],
    skywriterBillingPricingUnits: [{ id: 'token', label: 'Token' }, { id: 'currency', label: 'Currency' }],
    skywriterBillingCadences: [{ id: 'one_time', label: 'One-time' }, { id: 'monthly', label: 'Monthly' }],
    skywriterBillingResourceClasses: [{ id: 'project', label: 'Project' }, { id: 'virtual_machine', label: 'Virtual machine' }, { id: 'volume', label: 'Volume' }],
    skywriterBillingAccountStatuses: [{ id: 'active', label: 'Active' }, { id: 'suspended', label: 'Suspended' }, { id: 'archived', label: 'Archived' }],
    skywriterBillingStatementCadences: [{ id: 'monthly', label: 'Monthly' }, { id: 'quarterly', label: 'Quarterly' }],
    skywriterBillingRateCardApprovalStates: [{ id: 'pending_approval', label: 'Pending approval' }, { id: 'approved', label: 'Approved' }, { id: 'rejected', label: 'Rejected' }],
    skywriterBillingInvoiceStatuses: [{ id: 'draft', label: 'Draft' }, { id: 'pending_approval', label: 'Pending approval' }, { id: 'approved', label: 'Approved' }, { id: 'exported', label: 'Exported' }, { id: 'void', label: 'Void' }],
    skywriterBillingShowbackGroupings: [{ id: 'metric', label: 'Metric' }, { id: 'resourceClass', label: 'Resource class' }, { id: 'projectId', label: 'Project' }, { id: 'siteId', label: 'Site' }, { id: 'teamId', label: 'Team' }, { id: 'serviceId', label: 'Service' }, { id: 'costCenter', label: 'Cost center' }, { id: 'billingAccountId', label: 'Billing account' }, { id: 'unit', label: 'Unit' }, { id: 'currency', label: 'Currency' }],
    skywriterBillingAccounts: [{ id: 'swba_1', name: 'Northwind Billing Account', currency: 'GBP' }],
    skywriterUsageLimits: { maxStoredRecords: 1000, maxRollups: 2000, maxRecordBytes: 4096, maxMetadataBytes: 2048, maxQuantity: 1000000000, maxPeriodDays: 366 },
    skywriterQuotaWarningPercent: 80,
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

function baseOverview(overrides = {}) {
  return {
    counts: { sites: 2, readySites: 1, operations: 3, activeOperations: 0, failedOperations: 1, observations: 4 },
    provider: {
      mode: 'local', billingMode: 'disabled',
      health: { status: 'ok', provider: 'local', version: 'stage2-local-mock', providerApiVersion: 'v1-2026.12', message: 'Local mock provider is ready.' },
      capabilities: { provider: 'local', apiVersion: 'v1', providerApiVersion: 'v1-2026.12', supportedFeatures: ['plans', 'observability'], features: ['sites', 'operations', 'observed'] },
    },
    sites: [{
      id: 'sws_1', name: 'Frankfurt DC 1', location: 'Frankfurt, Germany', description: 'Primary site',
      status: 'ready', statusLabel: 'Ready', providerStatus: 'succeeded', desiredGeneration: 1, observedGeneration: 1,
      lastObservedAt: '2026-12-25T10:00:00Z',
      access: { read: true, create: true, update: true, delete: true, manage: true },
    }],
    recentOperations: [{
      id: 'swop_1', type: 'site.provision', typeLabel: 'Provision site', status: 'succeeded', statusLabel: 'Succeeded',
      siteId: 'sws_1', siteName: 'Frankfurt DC 1', resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', desiredGeneration: 1, observedGeneration: 1,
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
    siteId: 'sws_1', siteName: 'Frankfurt DC 1', resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', desiredGeneration: 2, observedGeneration: 1,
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

function directSkywriterApi() {
  const objects = {};
  for (const [name, call] of Object.entries(SKYWRITER_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  return {
    methodClient: {
      projection: { apps: { skywriter: { objects } } },
      invoke: async (_appId, _objectId, operation, options = {}) => {
        const call = SKYWRITER_DATA_CALLS[operation];
        const params = Object.values(options.params || {});
        let paramIndex = 0;
        const args = [];
        for (const arg of call.args || []) {
          if (arg === 'params') args.push(options.query || {});
          else if (arg === 'payload') args.push(options.body === undefined ? {} : options.body);
          else args.push(params[paramIndex++]);
        }
        const impl = dataSource[operation];
        if (typeof impl !== 'function') throw new Error('Missing Skywriter test data-source stub: ' + operation);
        return { data: await impl(...args) };
      },
    },
  };
}

async function renderSkywriterPage(ctx = {}) {
  setSkywriterDataContext(directSkywriterApi());
  const path = String(ctx.path || '/skywriter').split('?')[0] || '/skywriter';
  if (!hasAnyCapability(['app:skywriter:view'])) {
    renderErrorPage({ path, kind: 'forbidden', pluginId: 'skywriter', message: t('pages.skywriter.noViewPermission') });
    return null;
  }
  const shell = renderShell({ path, title: 'Skywriter', subtitle: '', contentHtml: '' });
  const navCtx = { ...ctx, path, query: ctx.query || {}, isCurrent: ctx.isCurrent || (() => true) };
  try {
    const siteMatch = /^\/skywriter\/sites\/([^/]+)$/.exec(path);
    const hostMatch = /^\/skywriter\/hosts\/([^/]+)$/.exec(path);
    const operationMatch = /^\/skywriter\/operations\/([^/]+)$/.exec(path);
    const planMatch = /^\/skywriter\/plans\/([^/]+)$/.exec(path);
    const rolloutMatch = /^\/skywriter\/upgrades\/([^/]+)$/.exec(path);
    const siteCellMatch = /^\/skywriter\/site-cells\/([^/]+)$/.exec(path);
    if (siteCellMatch) await renderSiteCellDetail(shell, decodeURIComponent(siteCellMatch[1]));
    else if (siteMatch) await renderSiteDetail(shell, decodeURIComponent(siteMatch[1]));
    else if (hostMatch) await renderHostDetail(shell, decodeURIComponent(hostMatch[1]));
    else if (operationMatch) await renderOperationDetail(shell, decodeURIComponent(operationMatch[1]));
    else if (rolloutMatch) await renderRolloutDetail(shell, decodeURIComponent(rolloutMatch[1]));
    else if (planMatch) await renderPlanDetail(shell, decodeURIComponent(planMatch[1]));
    else if (path === '/skywriter/sites') await renderSites(shell, navCtx);
    else if (path === '/skywriter/site-cells') await renderSiteCells(shell, navCtx);
    else if (path === '/skywriter/hosts') await renderHosts(shell, navCtx);
    else if (path === '/skywriter/storage') await renderStorage(shell);
    else if (path === '/skywriter/networks') await renderNetworks(shell);
    else if (path === '/skywriter/virtual-machines') await renderVirtualMachines(shell);
    else if (path === '/skywriter/images') await renderGuestImages(shell);
    else if (path === '/skywriter/usage') await renderUsage(shell);
    else if (path === '/skywriter/alerts') await renderAlerts(shell);
    else if (path === '/skywriter/backups') await renderBackups(shell);
    else if (path === '/skywriter/recovery') await renderRecovery(shell);
    else if (path === '/skywriter/upgrades') await renderUpgrades(shell);
    else if (path === '/skywriter/healing') await renderHealing(shell);
    else if (path === '/skywriter/approvals') await renderApprovals(shell);
    else if (path === '/skywriter/operations') await renderOperations(shell);
    else if (path === '/skywriter/plans') await renderPlans(shell);
    else if (path === '/skywriter/audit-log') await renderAuditLog(shell);
    else if (path === '/skywriter' || path === '/skywriter/') await renderOverview(shell, navCtx);
    return shell;
  } catch (error) {
    if (errorStatus(error) === 403) {
      renderPluginLoadError(navCtx, error, { path, pluginId: 'skywriter' });
      return shell;
    }
    throw error;
  }
}

async function renderSkywriterSettingsPage() {
  setSkywriterDataContext(directSkywriterApi());
  const shell = renderShell({ path: '/admin/skywriter/settings', title: 'Skywriter settings', subtitle: '', contentHtml: '' });
  await renderSkywriterSettingsScreen(shell);
  return shell;
}

async function renderSkywriterBillingPage(ctx = {}) {
  setSkywriterDataContext(directSkywriterApi());
  const shell = renderShell({ path: ctx.path || '/skywriter/billing', title: 'Billing', subtitle: '', contentHtml: '' });
  await renderSkywriterBillingScreen(shell);
  return shell;
}

test('Skywriter manifest uses the framework AppModel with no legacy module, frontend module or sidebar metadata', () => {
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
  assert.equal(Object.hasOwn(skywriterManifest, 'moduleIds'), false, 'legacy moduleIds metadata removed');
  assert.equal(Object.hasOwn(skywriterManifest, 'frontendModules'), false, 'legacy frontendModules metadata removed');
  assert.equal(skywriterManifest.moduleId, undefined);
  assert.equal(Object.hasOwn(skywriterManifest.manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(skywriterManifest.manifest, 'frontendModules'), false);
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/index.js', import.meta.url)), false, 'legacy frontend module registry deleted');
  assert.ok(skywriterManifest.events.includes('site.created') && skywriterManifest.events.includes('observation.recorded'));
  for (const eventType of ['alert_rule.created', 'alert_rule.updated', 'alert_rule.deleted', 'alert.opened', 'alert.acknowledged', 'alert.suppressed', 'alert.resolved', 'alert.escalated']) assert.ok(skywriterManifest.events.includes(eventType), `manifest declares ${eventType}`);
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/skywriter.js', import.meta.url)), false, 'legacy Skywriter frontend module descriptor deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/skywriter.js', import.meta.url)), false, 'legacy Skywriter page deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/skywriter-settings.js', import.meta.url)), false, 'legacy Skywriter settings page deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/skywriter-billing.js', import.meta.url)), false, 'legacy Skywriter billing page deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/ui/plugin-sidebar.js', import.meta.url)), false, 'legacy plugin sidebar deleted');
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
  assert.match(overview.textContent, /Local mock/);
  assert.match(overview.textContent, /stage2-local-mock/);
  assert.match(overview.textContent, /plans/);
  assert.match(overview.textContent, /observability/);
  assert.match(overview.textContent, /Frankfurt DC 1/);
  assert.ok(overview.querySelector('[data-skywriter-provider-card]'));
  assert.ok(overview.querySelector('[data-skywriter-overview-operations] [data-skywriter-operation-row="swop_1"]'));
  assert.ok(overview.querySelector('[data-skywriter-overview-operations] table')?.closest('.bootstrap-table'), 'overview operations use Bootstrap Table');
  assert.ok(overview.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'overview operations table is searchable');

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
  assert.ok(sitesHost.querySelector('[data-skywriter-site-row="sws_1"]'));
  assert.ok(sitesHost.querySelector('[data-skywriter-site-row="sws_2"]'));
  assert.ok(sitesHost.querySelector('[data-skywriter-sites-table]')?.closest('.bootstrap-table'), 'sites list uses Bootstrap Table');
  assert.ok(sitesHost.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'sites list is searchable');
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
  assert.match(detail.querySelector('[data-skywriter-site-observed]').textContent, /stage2-local-mock|ready|succeeded/);
  assert.ok(detail.querySelector('[data-skywriter-site-operations] [data-skywriter-retry-operation="swop_failed"]'));
  detail.querySelector('[data-skywriter-retry-operation="swop_failed"]').click();
  await waitFor(() => retries.length === 1);
  assert.equal(retries[0], 'swop_failed');

  await renderSkywriterPage({ path: '/skywriter/operations', query: {}, isCurrent: () => true });
  const operations = await waitFor(() => document.querySelector('[data-skywriter-operations]'));
  assert.ok(operations.querySelector('[data-skywriter-operation-row="swop_failed"]'));
  assert.ok(operations.querySelector('[data-skywriter-retry-operation="swop_failed"]'));
  assert.match(operations.querySelector('[data-skywriter-operation-row="swop_failed"]').textContent, /Frankfurt DC 1/);
  assert.match(operations.querySelector('[data-skywriter-operation-row="swop_failed"]').textContent, /Site \/ sws_1|Site/);

  await renderSkywriterPage({ path: '/skywriter/audit-log', query: {}, isCurrent: () => true });
  const audit = await waitFor(() => document.querySelector('[data-skywriter-audit-log]'));
  assert.ok(audit.querySelector('[data-skywriter-audit-row="daud_1"]'));
  assert.match(audit.textContent, /site\.created/);
});

test('Skywriter hosts list, ILO link, host form and lifecycle detail actions use the fleet API', async () => {
  const listCalls = [];
  const created = [];
  const updated = [];
  const deleted = [];
  const enrolled = [];
  const reimaged = [];
  const retired = [];
  const transitioned = [];
  const iloUrl = 'https://ilo-kvm-01.example/';
  let host = {
    id: 'swh_1', name: 'Frankfurt KVM 01', hostname: 'kvm-01.example', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    clusterId: 'swc_1', clusterName: 'Cluster 1', cpuCores: 16, memoryGiB: 64, description: 'Primary KVM host.',
    state: 'quarantined', stateLabel: 'Quarantined', observedState: 'discovered', observedStateLabel: 'Discovered',
    providerStatus: 'discovered', desiredGeneration: 1, observedGeneration: 0, lastObservedAt: null, lastError: null,
    iloUrl, availableTransitions: ['enrolled', 'retired'], hasDrift: true,
    access: { read: true, update: true, delete: true, manage: true, enroll: true, retire: true },
    permissions: {},
    operations: [{
      id: 'swop_h1', type: 'host.discover', typeLabel: 'Discover host', status: 'succeeded', statusLabel: 'Succeeded',
      siteId: 'sws_1', resourceType: 'host', resourceId: 'swh_1', desiredGeneration: 1, observedGeneration: 1,
      createdAt: '2026-12-25T10:00:00Z', access: { read: true, retry: false, cancel: false },
    }],
    observations: [],
    latestObservation: { id: 'swobs_h1', state: 'quarantined', observedGeneration: 1, providerStatus: 'discovered', observedAt: '2026-12-25T10:00:00Z', observed: { libvirtVersion: '9.0' }, lastError: null, access: { read: true } },
  };
  const redactedHost = {
    id: 'swh_2', name: 'Redacted KVM 02', hostname: 'kvm-02.example', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    state: 'available', stateLabel: 'Available', observedState: 'available', observedStateLabel: 'Available',
    desiredGeneration: 2, observedGeneration: 2, hasDrift: false, redactedFields: ['iloUrl', 'observed', 'createdBy', 'updatedBy'],
    access: { read: true, update: false, delete: false, manage: false },
  };
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1', label: 'Frankfurt DC 1' }];
  store.state.meta.skywriterClusters = [{ id: 'swc_1', name: 'Cluster 1', siteId: 'sws_1', status: 'active' }];
  store.state.meta.skywriterHosts = [{ id: 'swh_1', name: 'Frankfurt KVM 01', siteId: 'sws_1' }];
  store.state.meta.skywriterHostImages = [];
  store.state.meta.skywriterHostStates = [{ id: 'quarantined', label: 'Quarantined' }, { id: 'enrolled', label: 'Enrolled' }];

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_host' ? hostForm : siteForm),
    listSkywriterHosts: async (params) => { listCalls.push(params); return { items: [host, redactedHost], total: 2, permissions: { canManageHosts: true } }; },
    getSkywriterHost: async () => host,
    createSkywriterHost: async (payload) => { created.push(payload); return { id: 'swh_new', ...payload, state: 'quarantined', observedState: 'discovered' }; },
    updateSkywriterHost: async (id, payload) => { updated.push({ id, payload }); host = { ...host, ...payload }; return host; },
    deleteSkywriterHost: async (id) => { deleted.push(id); return { id, deleted: true }; },
    enrollSkywriterHost: async (id) => { enrolled.push(id); return { ...host, state: 'enrolled' }; },
    reimageSkywriterHost: async (id) => { reimaged.push(id); return { ...host, state: 'ready' }; },
    retireSkywriterHost: async (id) => { retired.push(id); return { ...host, state: 'retired' }; },
    transitionSkywriterHost: async (id, payload) => { transitioned.push({ id, payload }); return { ...host, state: payload.state }; },
    listSkywriterClusters: async () => ({ items: [{ id: 'swc_1', name: 'Cluster 1', siteName: 'Frankfurt DC 1', siteId: 'sws_1', status: 'active', statusLabel: 'Active', hostCount: 1 }], total: 1, permissions: { canManageHosts: true } }),
    listSkywriterHostImages: async () => ({ items: [], total: 0, permissions: { canManageHosts: true } }),
    listSkywriterHostConfigs: async () => ({ items: [], total: 0, permissions: { canManageHosts: true } }),
  });

  await renderSkywriterPage({ path: '/skywriter/hosts', query: {}, isCurrent: () => true });
  const hostPage = await waitFor(() => document.querySelector('[data-skywriter-hosts-page]'));
  assert.ok(hostPage.querySelector('[data-skywriter-host-row="swh_1"]'));
  assert.ok(hostPage.querySelector('[data-skywriter-cluster-row="swc_1"]'));
  assert.ok(hostPage.querySelector('[data-skywriter-hosts-table]')?.closest('.bootstrap-table'), 'hosts list uses Bootstrap Table');
  assert.ok(hostPage.querySelector('[data-skywriter-clusters-table]')?.closest('.bootstrap-table'), 'clusters list uses Bootstrap Table');
  assert.ok(hostPage.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'host tables are searchable');
  const iloLink = hostPage.querySelector('[data-skywriter-host-row="swh_1"] [data-skywriter-ilo-link="https://ilo-kvm-01.example/"]');
  assert.ok(iloLink, 'host list renders ILO management link');
  assert.equal(iloLink.getAttribute('href'), iloUrl);
  assert.equal(iloLink.getAttribute('target'), '_blank');
  assert.equal(iloLink.getAttribute('rel'), 'noopener noreferrer');
  assert.match(iloLink.textContent, /Manage server \(ILO\)/);
  assert.match(hostPage.querySelector('[data-skywriter-host-row="swh_2"] [data-skywriter-host-ilo-cell]').textContent, /Hidden for your role/);
  assert.match(hostPage.querySelector('[data-skywriter-host-row="swh_1"]').textContent, /Quarantined/);
  assert.match(hostPage.querySelector('[data-skywriter-host-row="swh_1"]').textContent, /Drift/);

  // Host list filter submits search to the API.
  hostPage.querySelector('#skywriter-host-search').value = 'KVM';
  hostPage.querySelector('[data-skywriter-host-filter-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => listCalls.length === 2);
  assert.equal(listCalls[1].search, 'KVM');
  assert.equal(listCalls[1].ilo, undefined);

  // Add host modal stores the first-class ILO URL.
  document.querySelector('[data-skywriter-add-host]').click();
  const addModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => addModal.querySelector('input[name="name"]'));
  assert.ok(addModal.querySelector('[data-autocomplete] input[name="siteId"]'), 'host site selector uses autocomplete');
  assert.ok(addModal.querySelector('[data-autocomplete] input[name="clusterId"]'), 'host cluster selector uses autocomplete');
  addModal.querySelector('input[name="name"]').value = 'Leeds KVM 01';
  addModal.querySelector('input[name="hostname"]').value = 'kvm-01.leeds.example';
  setField(addModal, 'siteId', 'sws_1');
  addModal.querySelector('input[name="iloUrl"]').value = 'https://ilo-leeds.example/';
  addModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Leeds KVM 01');
  assert.equal(created[0].siteId, 'sws_1');
  assert.equal(created[0].iloUrl, 'https://ilo-leeds.example/');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Edit host modal preserves the ILO URL and updates the host.
  const hostPage2 = await waitFor(() => document.querySelector('[data-skywriter-host-row="swh_1"]'));
  hostPage2.querySelector('[data-skywriter-edit-host="swh_1"]').click();
  const editModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => editModal.querySelector('input[name="name"]'));
  assert.equal(editModal.querySelector('input[name="iloUrl"]').value, iloUrl);
  editModal.querySelector('input[name="name"]').value = 'Frankfurt KVM 01b';
  editModal.querySelector('input[name="iloUrl"]').value = 'https://ilo-kvm-01b.example/';
  editModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'swh_1');
  assert.equal(updated[0].payload.name, 'Frankfurt KVM 01b');
  assert.equal(updated[0].payload.iloUrl, 'https://ilo-kvm-01b.example/');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete host from list.
  document.querySelector('[data-skywriter-delete-host="swh_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => deleted.length === 1);
  assert.equal(deleted[0], 'swh_1');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Host detail shows desired vs observed, ILO link and lifecycle actions.
  await renderSkywriterPage({ path: '/skywriter/hosts/swh_1', query: {}, isCurrent: () => true });
  let detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));
  assert.match(detail.querySelector('[data-skywriter-host-desired]').textContent, /Desired state/);
  assert.match(detail.querySelector('[data-skywriter-host-desired]').textContent, /Frankfurt KVM 01/);
  assert.match(detail.querySelector('[data-skywriter-host-observed]').textContent, /Observed state/);
  assert.match(detail.querySelector('[data-skywriter-host-observed]').textContent, /Discovered|Quarantined/);
  const detailIloLink = detail.querySelector('[data-skywriter-host-ilo] [data-skywriter-ilo-link="https://ilo-kvm-01b.example/"]');
  assert.ok(detailIloLink, 'host detail shows the updated ILO management link');
  assert.equal(detailIloLink.getAttribute('href'), 'https://ilo-kvm-01b.example/');
  assert.ok(detail.querySelector('[data-skywriter-host-operations] [data-skywriter-operation-row="swop_h1"]'));
  detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));
  assert.ok(detail.querySelector('[data-skywriter-transition-host][data-skywriter-transition-state="retired"]'));

  document.querySelector('[data-skywriter-enroll-host="swh_1"]').click();
  await waitFor(() => enrolled.length === 1);
  assert.equal(enrolled[0], 'swh_1');
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));

  document.querySelector('[data-skywriter-retire-host="swh_1"]').click();
  await waitFor(() => retired.length === 1);
  assert.equal(retired[0], 'swh_1');
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));

  document.querySelector('[data-skywriter-transition-host][data-skywriter-transition-state="retired"]').click();
  await waitFor(() => transitioned.length === 1);
  assert.deepEqual(transitioned[0], { id: 'swh_1', payload: { state: 'retired' } });
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));

  // Reimage action appears when the host is available.
  host = { ...host, state: 'available', stateLabel: 'Available', availableTransitions: ['ready', 'maintenance', 'retired'] };
  await renderSkywriterPage({ path: '/skywriter/hosts/swh_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-reimage-host="swh_1"]'));
  document.querySelector('[data-skywriter-reimage-host="swh_1"]').click();
  await waitFor(() => reimaged.length === 1);
  assert.equal(reimaged[0], 'swh_1');
});

test('Skywriter storage page renders clusters, pools, volumes, snapshots and quotas and calls storage APIs', async () => {
  const forms = {
    skywriter_storage_pool: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_storage_pool.json', import.meta.url), 'utf8')),
    skywriter_volume: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_volume.json', import.meta.url), 'utf8')),
    skywriter_volume_clone: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_volume_clone.json', import.meta.url), 'utf8')),
    skywriter_snapshot: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_snapshot.json', import.meta.url), 'utf8')),
    skywriter_quota: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_quota.json', import.meta.url), 'utf8')),
    skywriter_quota_evaluate: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_quota_evaluate.json', import.meta.url), 'utf8')),
  };
  const createdPools = [];
  const createdVolumes = [];
  const createdSnapshots = [];
  const clonedVolumes = [];
  const evaluated = [];
  const deletedSnapshots = [];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  store.state.meta.skywriterStorageClusters = [{ id: 'swstc_1', name: 'Ceph Primary', siteId: 'sws_1' }];
  store.state.meta.skywriterStoragePools = [{ id: 'swsp_1', name: 'ceph-fast', storageClusterId: 'swstc_1', siteName: 'Frankfurt DC 1', status: 'active', label: 'ceph-fast' }];
  store.state.meta.skywriterStorageBackends = [{ id: 'ceph', label: 'Ceph' }];
  store.state.meta.skywriterStorageStatuses = [{ id: 'active', label: 'Active' }];
  store.state.meta.skywriterStorageDeviceClasses = [{ id: 'nvme', label: 'NVMe' }, { id: 'ssd', label: 'SSD' }];
  store.state.meta.skywriterVolumeStatuses = [{ id: 'available', label: 'Available' }];
  store.state.meta.skywriterSnapshotStatuses = [{ id: 'available', label: 'Available' }];
  store.state.meta.skywriterQuotaResourceTypes = [{ id: 'storage_gib', label: 'Volume storage (GiB)' }];
  store.state.meta.skywriterQuotaStatuses = [{ id: 'active', label: 'Active' }];

  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    listSkywriterStorageClusters: async () => ({ items: [{ id: 'swstc_1', name: 'Ceph Primary', siteName: 'Frankfurt DC 1', siteId: 'sws_1', backend: 'ceph', backendLabel: 'Ceph', status: 'active', statusLabel: 'Active', poolCount: 1, desiredGeneration: 1, observedGeneration: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageStorage: true } }),
    listSkywriterStoragePools: async () => ({ items: [{ id: 'swsp_1', name: 'ceph-fast', storageClusterId: 'swstc_1', storageClusterName: 'Ceph Primary', siteName: 'Frankfurt DC 1', deviceClass: 'nvme', deviceClassLabel: 'NVMe', replication: 3, capacityGiB: 2048, status: 'active', statusLabel: 'Active', desiredGeneration: 1, observedGeneration: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageStorage: true } }),
    listSkywriterVolumes: async () => ({ items: [{ id: 'swvol_1', name: 'Root Volume', storagePoolId: 'swsp_1', storagePoolName: 'ceph-fast', siteName: 'Frankfurt DC 1', sizeGiB: 30, iops: 3000, encrypted: true, status: 'available', statusLabel: 'Available', desiredGeneration: 2, observedGeneration: 2, access: { update: true, delete: true } }], total: 1, permissions: { canManageStorage: true } }),
    listSkywriterSnapshots: async () => ({ items: [{ id: 'swsnap_1', name: 'Root Snap', volumeId: 'swvol_1', volumeName: 'Root Volume', storagePoolId: 'swsp_1', sizeGiB: 30, status: 'available', statusLabel: 'Available', access: { delete: true } }], total: 1, permissions: { canManageStorage: true } }),
    listSkywriterQuotas: async () => ({ items: [{ id: 'swquo_1', name: 'Storage Quota', resourceType: 'storage_gib', resourceTypeLabel: 'Volume storage (GiB)', unit: 'gib_month', limitValue: 50, currentUsage: 60, remaining: 0, exceeded: true, status: 'active', statusLabel: 'Active', access: { update: true, delete: true } }], total: 1, permissions: { canManageStorage: true } }),
    createSkywriterStoragePool: async (payload) => { createdPools.push(payload); return { id: 'swsp_new', ...payload, status: 'active' }; },
    createSkywriterVolume: async (payload) => { createdVolumes.push(payload); return { id: 'swvol_new', ...payload, status: 'available' }; },
    createSkywriterSnapshot: async (payload) => { createdSnapshots.push(payload); return { id: 'swsnap_new', ...payload, status: 'available' }; },
    cloneSkywriterVolume: async (id, payload) => { clonedVolumes.push({ id, payload }); return { id: 'swvol_clone', ...payload, status: 'available' }; },
    evaluateSkywriterQuota: async (id, payload) => { evaluated.push({ id, payload }); return { admitted: false, currentUsage: 60, requested: Number(payload.amount || 0), projected: 60 + Number(payload.amount || 0), limit: 50 }; },
    deleteSkywriterSnapshot: async (id) => { deletedSnapshots.push(id); return { id, deleted: true }; },
  });

  await renderSkywriterPage({ path: '/skywriter/storage', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-storage-page]'));
  assert.ok(page.querySelector('[data-skywriter-storage-cluster-row="swstc_1"]'));
  assert.ok(page.querySelector('[data-skywriter-storage-pool-row="swsp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-volume-row="swvol_1"]'));
  assert.ok(page.querySelector('[data-skywriter-snapshot-row="swsnap_1"]'));
  const quotaRow = page.querySelector('[data-skywriter-quota-row="swquo_1"]');
  assert.ok(quotaRow);
  assert.match(quotaRow.textContent, /Exceeded/);
  assert.ok(quotaRow.textContent.includes('60'));

  // Create pool modal.
  document.querySelector('[data-skywriter-create-pool]').click();
  const poolModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => poolModal.querySelector('input[name="name"]'));
  poolModal.querySelector('input[name="name"]').value = 'ceph-new';
  setField(poolModal, 'storageClusterId', 'swstc_1');
  poolModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdPools.length === 1);
  assert.equal(createdPools[0].name, 'ceph-new');
  assert.equal(createdPools[0].storageClusterId, 'swstc_1');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Create volume modal.
  document.querySelector('[data-skywriter-create-volume]').click();
  const volumeModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => volumeModal.querySelector('input[name="name"]'));
  volumeModal.querySelector('input[name="name"]').value = 'Data Volume';
  setField(volumeModal, 'storagePoolId', 'swsp_1');
  volumeModal.querySelector('input[name="sizeGiB"]').value = '20';
  volumeModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdVolumes.length === 1);
  assert.equal(createdVolumes[0].name, 'Data Volume');
  assert.equal(createdVolumes[0].storagePoolId, 'swsp_1');
  assert.equal(createdVolumes[0].sizeGiB, 20);
  assert.equal(createdVolumes[0].encrypted, true);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Snapshot action from a volume pre-fills volumeId.
  document.querySelector('[data-skywriter-snapshot-volume="swvol_1"]').click();
  const snapshotModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => snapshotModal.querySelector('input[name="name"]'));
  assert.equal(fieldValue(snapshotModal, 'volumeId'), 'swvol_1');
  snapshotModal.querySelector('input[name="name"]').value = 'Before patch';
  snapshotModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdSnapshots.length === 1);
  assert.equal(createdSnapshots[0].volumeId, 'swvol_1');
  assert.equal(createdSnapshots[0].name, 'Before patch');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Clone volume modal.
  document.querySelector('[data-skywriter-clone-volume="swvol_1"]').click();
  const cloneModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => cloneModal.querySelector('input[name="name"]'));
  cloneModal.querySelector('input[name="name"]').value = 'Root Volume Clone';
  cloneModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => clonedVolumes.length === 1);
  assert.equal(clonedVolumes[0].id, 'swvol_1');
  assert.equal(clonedVolumes[0].payload.name, 'Root Volume Clone');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Quota evaluation and snapshot delete confirmation.
  document.querySelector('[data-skywriter-evaluate-quota="swquo_1"]').click();
  const evalModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => evalModal.querySelector('input[name="amount"]'));
  evalModal.querySelector('input[name="amount"]').value = '5';
  evalModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => evaluated.length === 1);
  assert.equal(evaluated[0].id, 'swquo_1');
  assert.equal(evaluated[0].payload.amount, 5);
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-skywriter-delete-snapshot="swsnap_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => deletedSnapshots.length === 1);
  assert.equal(deletedSnapshots[0], 'swsnap_1');
});

test('Skywriter networks page renders fabric profiles, networks, subnets, IP allocations and ACLs and calls network APIs', async () => {
  const forms = {
    skywriter_network: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_network.json', import.meta.url), 'utf8')),
    skywriter_subnet: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_subnet.json', import.meta.url), 'utf8')),
    skywriter_ip_allocation: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_ip_allocation.json', import.meta.url), 'utf8')),
    skywriter_network_acl: JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_network_acl.json', import.meta.url), 'utf8')),
  };
  const createdNetworks = [];
  const createdSubnets = [];
  const allocated = [];
  const released = [];
  const createdAcls = [];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Leeds DC' }];
  store.state.meta.skywriterFabricProfiles = [{ id: 'swfp_1', name: 'OVN Primary', provider: 'ovn' }];
  store.state.meta.skywriterNetworks = [{ id: 'swnet_1', name: 'Tenant Transport', siteId: 'sws_1' }];
  store.state.meta.skywriterSubnets = [{ id: 'swsub_1', name: 'Transport Subnet', networkId: 'swnet_1', cidr: '10.10.0.0/24', label: 'Transport Subnet (10.10.0.0/24)' }];
  store.state.meta.skywriterNetworkStatuses = [{ id: 'active', label: 'Active' }];
  store.state.meta.skywriterFabricProviders = [{ id: 'ovn', label: 'OVN' }];
  store.state.meta.skywriterAclDirections = [{ id: 'ingress', label: 'Ingress' }];
  store.state.meta.skywriterAclActions = [{ id: 'allow', label: 'Allow' }];
  store.state.meta.skywriterAclProtocols = [{ id: 'tcp', label: 'TCP' }, { id: 'any', label: 'Any' }];
  store.state.meta.skywriterIpAllocationStatuses = [{ id: 'allocated', label: 'Allocated' }];

  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    listSkywriterFabricProfiles: async () => ({ items: [{ id: 'swfp_1', name: 'OVN Primary', provider: 'ovn', providerLabel: 'OVN', status: 'active', statusLabel: 'Active', networkCount: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageNetworks: true } }),
    listSkywriterNetworks: async () => ({ items: [{ id: 'swnet_1', name: 'Tenant Transport', siteId: 'sws_1', siteName: 'Leeds DC', fabricProfileId: 'swfp_1', fabricProfileName: 'OVN Primary', vlan: 120, mtu: 1500, status: 'active', statusLabel: 'Active', subnetCount: 1, desiredGeneration: 1, observedGeneration: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageNetworks: true } }),
    listSkywriterSubnets: async () => ({ items: [{ id: 'swsub_1', name: 'Transport Subnet', networkId: 'swnet_1', networkName: 'Tenant Transport', siteName: 'Leeds DC', cidr: '10.10.0.0/24', gateway: '10.10.0.1', dnsServers: ['1.1.1.1'], allocationStart: '10.10.0.10', allocationEnd: '10.10.0.20', dhcpEnabled: true, status: 'active', statusLabel: 'Active', allocationCount: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageNetworks: true } }),
    listSkywriterIpAllocations: async () => ({ items: [{ id: 'swip_1', address: '10.10.0.10', subnetId: 'swsub_1', subnetName: 'Transport Subnet', networkId: 'swnet_1', networkName: 'Tenant Transport', resourceType: 'virtual_machine', resourceId: 'vm-1', label: 'Web VM', status: 'allocated', statusLabel: 'Allocated', access: { delete: true } }], total: 1, permissions: { canManageNetworks: true } }),
    listSkywriterNetworkAcls: async () => ({ items: [{ id: 'swacl_1', name: 'Web Ingress', networkId: 'swnet_1', networkName: 'Tenant Transport', direction: 'ingress', directionLabel: 'Ingress', action: 'allow', actionLabel: 'Allow', protocol: 'tcp', protocolLabel: 'TCP', cidr: '10.10.0.0/24', portMin: 80, portMax: 443, priority: 100, enabled: true, access: { update: true, delete: true } }], total: 1, permissions: { canManageNetworks: true } }),
    createSkywriterNetwork: async (payload) => { createdNetworks.push(payload); return { id: 'swnet_new', ...payload, status: 'active' }; },
    createSkywriterSubnet: async (payload) => { createdSubnets.push(payload); return { id: 'swsub_new', ...payload, status: 'active' }; },
    allocateSkywriterIp: async (payload) => { allocated.push(payload); return { id: 'swip_new', ...payload, address: payload.address || '10.10.0.11', status: 'allocated' }; },
    releaseSkywriterIp: async (id) => { released.push(id); return { id, status: 'released' }; },
    createSkywriterNetworkAcl: async (payload) => { createdAcls.push(payload); return { id: 'swacl_new', ...payload }; },
  });

  await renderSkywriterPage({ path: '/skywriter/networks', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-networks-page]'));
  assert.ok(page.querySelector('[data-skywriter-fabric-profile-row="swfp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-network-row="swnet_1"]'));
  assert.ok(page.querySelector('[data-skywriter-subnet-row="swsub_1"]'));
  assert.ok(page.querySelector('[data-skywriter-ip-allocation-row="swip_1"]'));
  assert.ok(page.querySelector('[data-skywriter-network-acl-row="swacl_1"]'));

  document.querySelector('[data-skywriter-create-network]').click();
  const netModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => netModal.querySelector('input[name="name"]'));
  netModal.querySelector('input[name="name"]').value = 'Isolated Net';
  setField(netModal, 'siteId', 'sws_1');
  setField(netModal, 'fabricProfileId', 'swfp_1');
  netModal.querySelector('input[name="vlan"]').value = '130';
  netModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdNetworks.length === 1);
  assert.equal(createdNetworks[0].name, 'Isolated Net');
  assert.equal(createdNetworks[0].fabricProfileId, 'swfp_1');
  assert.equal(createdNetworks[0].vlan, 130);
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-skywriter-create-subnet]').click();
  const subnetModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => subnetModal.querySelector('input[name="name"]'));
  subnetModal.querySelector('input[name="name"]').value = 'New Subnet';
  setField(subnetModal, 'networkId', 'swnet_1');
  subnetModal.querySelector('input[name="cidr"]').value = '10.20.0.0/24';
  subnetModal.querySelector('input[name="gateway"]').value = '10.20.0.1';
  subnetModal.querySelector('textarea[name="dnsServers"]').value = '1.1.1.1\n8.8.8.8';
  subnetModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdSubnets.length === 1);
  assert.equal(createdSubnets[0].networkId, 'swnet_1');
  assert.equal(createdSubnets[0].cidr, '10.20.0.0/24');
  assert.deepEqual(createdSubnets[0].dnsServers, ['1.1.1.1', '8.8.8.8']);
  assert.equal(createdSubnets[0].dhcpEnabled, true);
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-skywriter-allocate-ip]').click();
  const ipModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(ipModal, 'subnetId'));
  setField(ipModal, 'subnetId', 'swsub_1');
  ipModal.querySelector('input[name="address"]').value = '10.10.0.12';
  ipModal.querySelector('input[name="resourceType"]').value = 'virtual_machine';
  ipModal.querySelector('input[name="label"]').value = 'API VM';
  ipModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => allocated.length === 1);
  assert.equal(allocated[0].subnetId, 'swsub_1');
  assert.equal(allocated[0].address, '10.10.0.12');
  assert.equal(allocated[0].label, 'API VM');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-skywriter-release-ip="swip_1"]').click();
  await waitFor(() => released.length === 1);
  assert.equal(released[0], 'swip_1');

  document.querySelector('[data-skywriter-create-network-acl]').click();
  const aclModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => aclModal.querySelector('input[name="name"]'));
  aclModal.querySelector('input[name="name"]').value = 'Web Deny';
  setField(aclModal, 'networkId', 'swnet_1');
  aclModal.querySelector('select[name="protocol"]').value = 'tcp';
  aclModal.querySelector('input[name="cidr"]').value = '10.10.0.0/24';
  aclModal.querySelector('input[name="portMin"]').value = '80';
  aclModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdAcls.length === 1);
  assert.equal(createdAcls[0].name, 'Web Deny');
  assert.equal(createdAcls[0].networkId, 'swnet_1');
  assert.equal(createdAcls[0].protocol, 'tcp');
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Skywriter virtual machines page renders VM actions, templates, pools, ISO media and audited console hand-off', async () => {
  const formNames = ['skywriter_vm', 'skywriter_vm_snapshot', 'skywriter_vm_clone', 'skywriter_template_from_vm', 'skywriter_template_clone', 'skywriter_template', 'skywriter_iso', 'skywriter_vm_pool', 'skywriter_vm_spec'];
  const forms = Object.fromEntries(formNames.map((name) => [name, JSON.parse(fs.readFileSync(new URL(`../../config/forms/${name}.json`, import.meta.url), 'utf8'))]));
  const started = [];
  const stopped = [];
  const restarted = [];
  const deleted = [];
  const created = [];
  const snapshotCalls = [];
  const consoleCalls = [];
  const ended = [];
  const cloneTemplateCalls = [];
  let vms = [
    {
      id: 'swvm_1', name: 'Web 01', siteId: 'sws_1', siteName: 'Frankfurt DC 1', vmPoolId: 'swvmpool_1', vmPoolName: 'General', cpuCores: 2, memoryGiB: 4,
      firmware: 'uefi', numaEnabled: true, tpmEnabled: true, bootOrder: ['disk', 'network'], disks: [{ sizeGiB: 20, storagePoolId: 'swsp_1', bus: 'virtio' }], nics: [],
      state: 'defined', stateLabel: 'Defined', observedState: 'defined', observedStateLabel: 'Defined', desiredGeneration: 1, observedGeneration: 1,
      hasDrift: false, access: { update: true, delete: true, start: true, snapshot: true, clone: true, console: true },
    },
    {
      id: 'swvm_2', name: 'App 02', siteId: 'sws_1', siteName: 'Frankfurt DC 1', cpuCores: 4, memoryGiB: 8,
      disks: [{ sizeGiB: 30, storagePoolId: 'swsp_1', bus: 'virtio' }], nics: [],
      state: 'running', stateLabel: 'Running', observedState: 'running', observedStateLabel: 'Running', desiredGeneration: 2, observedGeneration: 2,
      hasDrift: false, canOpenConsole: true, access: { update: true, delete: true, stop: true, restart: true, snapshot: true, clone: true, console: true },
    },
  ];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  store.state.meta.skywriterClusters = [{ id: 'swc_1', name: 'Cluster 1', siteId: 'sws_1' }];
  store.state.meta.skywriterHosts = [{ id: 'swh_1', name: 'Host 1', siteId: 'sws_1', clusterId: 'swc_1' }];
  store.state.meta.skywriterVmPools = [{ id: 'swvmpool_1', name: 'General', siteId: 'sws_1' }];
  store.state.meta.skywriterStoragePools = [{ id: 'swsp_1', name: 'ceph-fast', siteId: 'sws_1' }];
  store.state.meta.skywriterNetworks = [{ id: 'swnet_1', name: 'Tenant Transport', siteId: 'sws_1' }];
  store.state.meta.skywriterSubnets = [{ id: 'swsub_1', name: 'Transport Subnet', networkId: 'swnet_1' }];
  store.state.meta.skywriterVmFirmware = [{ id: 'uefi', label: 'UEFI' }, { id: 'bios', label: 'BIOS' }];
  store.state.meta.skywriterVmDiskBuses = [{ id: 'virtio', label: 'VirtIO' }];
  store.state.meta.skywriterVmNicModels = [{ id: 'virtio', label: 'VirtIO' }];
  store.state.meta.skywriterVmBootDevices = [{ id: 'disk', label: 'Disk' }, { id: 'network', label: 'Network' }];
  store.state.meta.skywriterVmPoolStatuses = [{ id: 'active', label: 'Active' }];
  store.state.meta.skywriterTemplateStatuses = [{ id: 'active', label: 'Active' }];

  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    listSkywriterVms: async () => ({ items: vms, total: vms.length, permissions: { canManageVms: true, canUseConsole: true } }),
    listSkywriterVmPools: async () => ({ items: [{ id: 'swvmpool_1', name: 'General', siteId: 'sws_1', siteName: 'Frankfurt DC 1', status: 'active', statusLabel: 'Active', vmCount: 1, access: { update: true, delete: true } }], total: 1, permissions: { canManageVms: true } }),
    listSkywriterVmSpecs: async () => ({ items: [{ id: 'swspec_1', name: 'Base Spec', siteId: 'sws_1', cpuCores: 2, memoryGiB: 4, access: { update: true, delete: true } }], total: 1, permissions: { canManageVms: true } }),
    listSkywriterTemplates: async () => ({ items: [{ id: 'swtmpl_1', name: 'Base Template', siteId: 'sws_1', status: 'active', statusLabel: 'Active', config: { siteId: 'sws_1', cpuCores: 2, memoryGiB: 4, firmware: 'uefi', disks: [{ sizeGiB: 10, storagePoolId: 'swsp_1', bus: 'virtio' }], nics: [] }, access: { update: true, delete: true, clone: true } }], total: 1, permissions: { canManageVms: true } }),
    listSkywriterIsos: async () => ({ items: [{ id: 'swiso_1', name: 'Ubuntu ISO', version: '24.04', active: true, access: { update: true, delete: true } }], total: 1, permissions: { canManageVms: true } }),
    listSkywriterConsoleSessions: async () => ({ items: [{ id: 'swcon_1', vmId: 'swvm_2', vmName: 'App 02', protocol: 'vnc', status: 'active', statusLabel: 'Active', expiresAt: '2026-12-26T10:05:00Z', access: { end: true } }], total: 1, permissions: { canUseConsole: true } }),
    createSkywriterVm: async (payload) => { created.push(payload); return { id: 'swvm_new', ...payload, state: 'defined', observedState: 'defined' }; },
    startSkywriterVm: async (id) => { started.push(id); return { ...vms[0], state: 'running', observedState: 'running' }; },
    stopSkywriterVm: async (id) => { stopped.push(id); return { ...vms[1], state: 'stopped', observedState: 'stopped' }; },
    restartSkywriterVm: async (id) => { restarted.push(id); return { ...vms[1], state: 'running', observedState: 'running' }; },
    deleteSkywriterVm: async (id) => { deleted.push(id); return { id, deleted: true }; },
    snapshotSkywriterVm: async (id, payload) => { snapshotCalls.push({ id, payload }); return { id, operation: { status: 'succeeded' } }; },
    requestSkywriterConsole: async (id, payload) => { consoleCalls.push({ id, payload }); return { session: { id: 'swcon_new', vmId: id, protocol: 'vnc', gatewayUrl: 'wss://skywriter-console-gateway.internal/session', status: 'requested', expiresAt: '2026-12-26T10:05:00Z' }, token: 'console-token-once', gateway: { url: 'wss://skywriter-console-gateway.internal/session', protocol: 'vnc', expiresAt: '2026-12-26T10:05:00Z' }, operation: { status: 'succeeded' } }; },
    endSkywriterConsoleSession: async (id) => { ended.push(id); return { id, status: 'ended' }; },
    cloneSkywriterVmFromTemplate: async (id, payload) => { cloneTemplateCalls.push({ id, payload }); return { id: 'swvm_clone', ...payload, state: 'defined' }; },
  });

  await renderSkywriterPage({ path: '/skywriter/virtual-machines', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  assert.ok(page.querySelector('[data-skywriter-vm-row="swvm_1"]'));
  assert.ok(page.querySelector('[data-skywriter-vm-row="swvm_2"]'));
  assert.ok(page.querySelector('[data-skywriter-vm-pool-row="swvmpool_1"]'));
  assert.ok(page.querySelector('[data-skywriter-vm-spec-row="swspec_1"]'));
  assert.ok(page.querySelector('[data-skywriter-template-row="swtmpl_1"]'));
  assert.ok(page.querySelector('[data-skywriter-iso-row="swiso_1"]'));
  assert.ok(page.querySelector('[data-skywriter-console-session-row="swcon_1"]'));

  // Create virtual machine modal submits normalized lists.
  document.querySelector('[data-skywriter-create-vm]').click();
  const vmModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => vmModal.querySelector('input[name="name"]'));
  vmModal.querySelector('input[name="name"]').value = 'New VM';
  setField(vmModal, 'siteId', 'sws_1');
  vmModal.querySelector('input[name="cpuCores"]').value = '2';
  vmModal.querySelector('input[name="memoryGiB"]').value = '4';
  const disksWrapper = vmModal.querySelector('[data-field="disks"]');
  disksWrapper.querySelector('[data-list-add]').click();
  await waitFor(() => disksWrapper.querySelector('[data-list-field="sizeGiB"]'));
  disksWrapper.querySelector('[data-list-field="sizeGiB"]').value = '20';
  disksWrapper.querySelector('[data-list-field="storagePoolId"]').value = 'swsp_1';
  disksWrapper.querySelector('[data-list-field="bus"]').value = 'virtio';
  vmModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'New VM');
  assert.equal(created[0].siteId, 'sws_1');
  assert.equal(created[0].disks.length, 1);
  assert.equal(created[0].disks[0].storagePoolId, 'swsp_1');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Lifecycle actions.
  document.querySelector('[data-skywriter-vm-start="swvm_1"]').click();
  await waitFor(() => started.length === 1);
  assert.equal(started[0], 'swvm_1');
  await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  document.querySelector('[data-skywriter-vm-stop="swvm_2"]').click();
  await waitFor(() => stopped.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  document.querySelector('[data-skywriter-vm-restart="swvm_2"]').click();
  await waitFor(() => restarted.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));

  // Open console shows one-time token and gateway, and ends session.
  document.querySelector('[data-skywriter-vm-console="swvm_2"]').click();
  const consoleModal = await waitFor(() => document.querySelector('[data-skywriter-console-modal="swcon_new"]'));
  assert.equal(consoleCalls.length, 1);
  assert.equal(consoleCalls[0].id, 'swvm_2');
  assert.equal(consoleModal.querySelector('[data-skywriter-console-token]').textContent, 'console-token-once');
  assert.match(consoleModal.textContent, /skywriter-console-gateway\.internal/);
  consoleModal.closest('.modal').querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('[data-skywriter-console-modal]'));
  document.querySelector('[data-skywriter-end-console="swcon_1"]').click();
  await waitFor(() => ended.length === 1);
  assert.equal(ended[0], 'swcon_1');
  await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));

  // Snapshot modal.
  document.querySelector('[data-skywriter-vm-snapshot="swvm_2"]').click();
  const snapModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => snapModal.querySelector('input[name="name"]'));
  snapModal.querySelector('input[name="name"]').value = 'Before upgrade';
  snapModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => snapshotCalls.length === 1);
  assert.equal(snapshotCalls[0].id, 'swvm_2');
  assert.equal(snapshotCalls[0].payload.name, 'Before upgrade');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Clone template modal.
  document.querySelector('[data-skywriter-clone-template="swtmpl_1"]').click();
  const cloneModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => cloneModal.querySelector('input[name="name"]'));
  cloneModal.querySelector('input[name="name"]').value = 'Cloned VM';
  cloneModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => cloneTemplateCalls.length === 1);
  assert.equal(cloneTemplateCalls[0].id, 'swtmpl_1');
  assert.equal(cloneTemplateCalls[0].payload.name, 'Cloned VM');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete VM confirmation.
  document.querySelector('[data-skywriter-delete-vm="swvm_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => deleted.length === 1);
  assert.equal(deleted[0], 'swvm_1');
});

test('Skywriter approvals and leases page decides approvals and releases leases', async () => {
  const decisionForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_approval_decision.json', import.meta.url), 'utf8'));
  const decisions = [];
  const releases = [];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_approval_decision' ? decisionForm : siteForm),
    listSkywriterOperations: async () => ({ items: [{ id: 'swop_req1', type: 'virtual_machine.delete', typeLabel: 'Delete virtual machine', status: 'requested', statusLabel: 'Requested', approvalId: 'apr_1', approvalTitle: 'Delete virtual machine approval', approvalStatus: 'pending', resourceType: 'virtual_machine', resourceTypeLabel: 'Virtual machine', resourceId: 'swvm_1', resourceName: 'App VM', siteId: 'sws_1', siteName: 'Frankfurt DC 1', access: { read: true } }], total: 1, permissions: { canCreate: true } }),
    listSkywriterLeases: async () => ({ items: [{ id: 'swlease_1', operationId: 'swop_req1', operationType: 'virtual_machine.delete', operationTypeLabel: 'Delete virtual machine', siteId: 'sws_1', siteName: 'Frankfurt DC 1', resourceType: 'virtual_machine', resourceTypeLabel: 'Virtual machine', resourceId: 'swvm_1', resourceName: 'App VM', epoch: 2, holder: 'control-worker', status: 'active', expiresAt: '2026-12-26T10:05:00Z', access: { read: true, manage: true } }], total: 1, permissions: { canManageLeases: true } }),
    decideSkywriterOperationApproval: async (id, payload) => { decisions.push({ id, payload }); return { operation: { id, status: 'approved' }, approval: { id: 'apr_1', status: 'approved' } }; },
    releaseSkywriterLease: async (id, payload) => { releases.push(id); return { id, status: 'released' }; },
  });
  await renderSkywriterPage({ path: '/skywriter/approvals', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-approvals-page]'));
  const approvalRow = page.querySelector('[data-skywriter-approval-row="swop_req1"]');
  const leaseRow = page.querySelector('[data-skywriter-lease-row="swlease_1"]');
  assert.ok(approvalRow);
  assert.ok(leaseRow);
  assert.match(page.textContent, /Requested/);
  assert.match(approvalRow.textContent, /Delete virtual machine approval/);
  assert.match(approvalRow.textContent, /App VM/);
  assert.match(approvalRow.textContent, /Frankfurt DC 1|Virtual machine/);
  assert.match(leaseRow.textContent, /App VM/);
  assert.match(leaseRow.textContent, /Delete virtual machine/);
  assert.match(leaseRow.textContent, /Frankfurt DC 1/);
  document.querySelector('[data-skywriter-approval-decide="swop_req1"][data-skywriter-approval-action="approve"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="action"]'));
  assert.equal(modal.querySelector('select[name="action"]').value, 'approve');
  modal.querySelector('textarea[name="note"]').value = 'Approved in DOM test';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => decisions.length === 1);
  assert.equal(decisions[0].id, 'swop_req1');
  assert.equal(decisions[0].payload.action, 'approve');
  assert.equal(decisions[0].payload.note, 'Approved in DOM test');
  await waitFor(() => !document.querySelector('.modal.show'));
  document.querySelector('[data-skywriter-release-lease="swlease_1"]').click();
  await waitFor(() => releases.length === 1);
  assert.equal(releases[0], 'swlease_1');
});

test('Skywriter placeholder sections, operation detail and error/plugin-disabled states are clear', async () => {
  stubDataSource({
    getSkywriterOperation: async () => ({ ...failedOperation(), observation: { id: 'swobs_1', state: 'failed', observedGeneration: 1, observedAt: '2026-12-25T10:05:00Z', observed: { provider: 'local' }, access: { read: true } } }),
    getSkywriterOverview: async () => { const error = new Error('Skywriter is disabled for this tenant.'); error.status = 403; error.code = 'plugin_disabled'; throw error; },
  });
  await renderSkywriterPage({ path: '/skywriter/operations/swop_failed', query: {}, isCurrent: () => true });
  const opDetail = await waitFor(() => document.querySelector('[data-skywriter-operation-detail="swop_failed"]'));
  assert.match(opDetail.querySelector('[data-skywriter-operation-desired]').textContent, /Sync site/);
  assert.match(opDetail.querySelector('[data-skywriter-operation-desired]').textContent, /Frankfurt DC 1/);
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

});

test('Skywriter settings page renders provider/billing status, validates permission and saves typed settings', async () => {
  const saved = [];
  let current = {
    settings: {
      providerMode: 'http', baseUrl: 'https://skywriter.example', allowedHosts: ['skywriter.example'], allowPrivateHosts: true,
      verifyTls: true, mtlsCertPath: '/run/secrets/skywriter-client.crt', mtlsKeyPath: '/run/secrets/skywriter-client.key', caCertPath: '/run/secrets/skywriter-ca.crt', timeoutSeconds: 5, maxResponseBytes: 4096, retryCount: 1,
      haMode: 'leader_standby', failoverEndpoints: ['https://skywriter-standby.example'], readReplicaMaxLagSeconds: 90, billingMode: 'disabled',
      updatedAt: '2026-12-25T10:00:00Z', updatedByName: 'Dana Demo',
    },
    access: { read: true, manage: true },
    permissions: { canManage: true },
    providerModes: [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }],
    haModes: [{ id: 'single', label: 'Single control node' }, { id: 'leader_standby', label: 'Leader with standby' }],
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
  assert.match(host.textContent, /Billing mode is disabled/);
  assert.match(host.textContent, /control-1\.0/);
  assert.ok(host.querySelector('[data-skywriter-settings-metrics]'));
  assert.equal(host.querySelector('[data-skywriter-settings-mode]').value, 'http');
  assert.equal(host.querySelector('[data-skywriter-settings-base-url]').value, 'https://skywriter.example');
  assert.equal(host.querySelector('[data-skywriter-settings-allowed-hosts]').value, 'skywriter.example');
  assert.equal(host.querySelector('[data-skywriter-settings-timeout]').value, '5');
  assert.equal(host.querySelector('[data-skywriter-settings-retries]').value, '1');
  assert.equal(host.querySelector('[data-skywriter-settings-ha-mode]').value, 'leader_standby');
  assert.equal(host.querySelector('[data-skywriter-settings-failover-endpoints]').value, 'https://skywriter-standby.example');
  assert.equal(host.querySelector('[data-skywriter-settings-replica-lag]').value, '90');
  assert.equal(host.querySelector('[data-skywriter-settings-mtls-cert]').value, '/run/secrets/skywriter-client.crt');
  assert.equal(host.querySelector('[data-skywriter-settings-mtls-key]').value, '/run/secrets/skywriter-client.key');
  assert.equal(host.querySelector('[data-skywriter-settings-ca-cert]').value, '/run/secrets/skywriter-ca.crt');
  host.querySelector('[data-skywriter-settings-mode]').value = 'local';
  host.querySelector('[data-skywriter-settings-base-url]').value = '';
  host.querySelector('[data-skywriter-settings-allowed-hosts]').value = 'skywriter.example\n*.internal.example';
  host.querySelector('[data-skywriter-settings-allow-private]').checked = true;
  host.querySelector('[data-skywriter-settings-verify-tls]').checked = false;
  host.querySelector('[data-skywriter-settings-mtls-cert]').value = '/run/secrets/new-client.crt';
  host.querySelector('[data-skywriter-settings-mtls-key]').value = '/run/secrets/new-client.key';
  host.querySelector('[data-skywriter-settings-ca-cert]').value = '';
  host.querySelector('[data-skywriter-settings-timeout]').value = '12';
  host.querySelector('[data-skywriter-settings-max-response]').value = '8192';
  host.querySelector('[data-skywriter-settings-retries]').value = '3';
  assert.equal(host.querySelector('[data-skywriter-settings-billing-mode]').value, 'disabled');
  host.querySelector('[data-skywriter-settings-billing-mode]').value = 'showback';
  host.querySelector('[data-skywriter-settings-billing-ack]').checked = true;
  host.querySelector('[data-skywriter-settings-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => saved.length === 1);
  assert.deepEqual(saved[0], {
    providerMode: 'local', baseUrl: '', allowedHosts: ['skywriter.example', '*.internal.example'], allowPrivateHosts: true,
    verifyTls: false, mtlsCertPath: '/run/secrets/new-client.crt', mtlsKeyPath: '/run/secrets/new-client.key', caCertPath: '', timeoutSeconds: 12, maxResponseBytes: 8192, retryCount: 3,
    haMode: 'leader_standby', failoverEndpoints: ['https://skywriter-standby.example'], readReplicaMaxLagSeconds: 90,
    deploymentMode: 'development', productionAckAuthHardening: false, productionAckProviderHardening: false,
    billingMode: 'showback', billingAckFinanceReview: true,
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

test('Skywriter settings secret references list metadata, redact locators and manage locator-only references', async () => {
  const created = [];
  const updated = [];
  const deactivated = [];
  let canManageSecrets = true;
  let refs = [{
    id: 'swsec_1', tenantId: 'ten_1', name: 'Tenant object store', description: 'External locator',
    provider: 'openbao', purpose: 'object_store', scope: 'tenant',
    path: 'skywriter/tenants/obj', key: 'access_locator', version: '2',
    rotationPolicyDays: 90, expiresAt: null, lastResolvedAt: '2026-12-25T10:00:00Z', lastRotatedAt: null,
    active: true, metadata: {}, hasValue: false, valueStored: false, resolutionStatus: 'resolved', redactedFields: [],
  }];
  const settingsData = () => ({
    settings: {
      providerMode: 'local', baseUrl: '', allowedHosts: [], verifyTls: true,
      timeoutSeconds: 10, maxResponseBytes: 1048576, retryCount: 2, billingMode: 'disabled', updatedAt: null,
    },
    access: { read: true, manage: true },
    permissions: { canManage: true },
    providerModes: [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }],
    billing: { mode: 'disabled', enabled: false, metrics: [] },
    provider: { mode: 'local', health: { status: 'ok', provider: 'local', version: 'stage2-local-mock', message: 'Local mock provider is ready.' } },
  });
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_secret_ref' ? secretRefForm : settingsForm),
    getSkywriterSettings: async () => settingsData(),
    listSkywriterSecretRefs: async () => ({ items: refs, total: refs.length, permissions: { canManageSecrets } }),
    createSkywriterSecretRef: async (payload) => {
      created.push(payload);
      const row = {
        id: 'swsec_2', ...payload,
        hasValue: false, valueStored: false, redactedFields: [],
        resolutionStatus: payload.active === false ? 'disabled' : 'unresolved',
      };
      refs = [...refs, row];
      return row;
    },
    updateSkywriterSecretRef: async (id, payload) => {
      updated.push({ id, payload });
      refs = refs.map((row) => (row.id === id ? { ...row, ...payload } : row));
      return refs.find((row) => row.id === id);
    },
    deactivateSkywriterSecretRef: async (id) => {
      deactivated.push(id);
      refs = refs.map((row) => (row.id === id ? { ...row, active: false, resolutionStatus: 'disabled' } : row));
      return refs.find((row) => row.id === id);
    },
  });

  await renderSkywriterSettingsPage();
  const host = await waitFor(() => document.querySelector('[data-skywriter-secret-refs]'));
  assert.match(host.textContent, /Secret references/);
  assert.match(host.textContent, /Never paste secret values/);
  const row = host.querySelector('[data-skywriter-secret-ref-row="swsec_1"]');
  assert.ok(row, 'secret reference row renders');
  assert.ok(host.querySelector('[data-skywriter-secret-refs-table]')?.closest('.bootstrap-table'), 'secret references use Bootstrap Table');
  assert.match(row.textContent, /openbao:\/\/skywriter\/tenants\/obj#access_locator/);
  assert.match(row.textContent, /no value stored/);
  assert.ok(row.querySelector('[data-skywriter-edit-secret-ref="swsec_1"]'));

  host.querySelector('[data-skywriter-add-secret-ref]').click();
  const addModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => addModal.querySelector('input[name="name"]'));
  addModal.querySelector('input[name="name"]').value = 'Platform Provider API';
  addModal.querySelector('input[name="path"]').value = 'skywriter/platform/provider';
  addModal.querySelector('input[name="key"]').value = 'admin_password';
  addModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Platform Provider API');
  assert.equal(created[0].path, 'skywriter/platform/provider');
  assert.equal(created[0].key, 'admin_password');
  assert.equal(created[0].active, true);
  assert.equal('secretValue' in created[0], false);
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-secret-ref-row="swsec_2"]'));

  document.querySelector('[data-skywriter-edit-secret-ref="swsec_1"]').click();
  const editModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => editModal.querySelector('input[name="path"]'));
  assert.equal(editModal.querySelector('input[name="path"]').value, 'skywriter/tenants/obj');
  editModal.querySelector('input[name="path"]').value = 'skywriter/tenants/obj-v2';
  editModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'swsec_1');
  assert.equal(updated[0].payload.path, 'skywriter/tenants/obj-v2');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-secret-ref-row="swsec_1"]')?.textContent.includes('obj-v2'));

  document.querySelector('[data-skywriter-deactivate-secret-ref="swsec_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deactivated.length === 1);
  assert.equal(deactivated[0], 'swsec_1');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-secret-ref-row="swsec_1"]')?.textContent.includes('disabled'));

  canManageSecrets = false;
  refs = refs.map((entry) => (entry.id === 'swsec_1'
    ? { ...entry, path: undefined, key: undefined, version: undefined, metadata: undefined, redactedFields: ['path', 'key', 'version', 'metadata', 'createdBy', 'updatedBy'] }
    : entry));
  await renderSkywriterSettingsPage();
  const viewerHost = await waitFor(() => document.querySelector('[data-skywriter-secret-refs]'));
  assert.equal(viewerHost.querySelector('[data-skywriter-add-secret-ref]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-edit-secret-ref]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-deactivate-secret-ref]'), null);
  assert.match(viewerHost.textContent, /Hidden for your role/);
  assert.ok(!viewerHost.textContent.includes('skywriter/tenants/obj-v2'), 'redacted locator path is not rendered');
  assert.ok(!viewerHost.textContent.includes('access_locator'), 'redacted locator key is not rendered');
});

test('Skywriter usage page renders rollups, quotas, filters, CSV export and empty/error states', async () => {
  assert.equal(typeof dataSource.listSkywriterUsage, 'undefined', 'legacy dataSource Skywriter method removed');
  const usageCalls = [];
  let currentItems = [{
    id: 'swroll_1', tenantId: 'ten_1', projectId: 'prj_1', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    resourceType: 'virtual_machine', resourceTypeLabel: 'Virtual machine', resourceId: 'swvm_1', resourceName: 'App VM', metric: 'compute.vcpu',
    metricLabel: 'vCPU allocation', unit: 'vcpu_hour', periodStart: '2026-12-01T00:00:00.000Z', periodEnd: '2026-12-02T00:00:00.000Z',
    quantity: 12.5, recordCount: 3, billableCandidate: true, sources: ['provider', 'site'],
  }];
  let totals = [{ metric: 'compute.vcpu', metricLabel: 'vCPU allocation', unit: 'vcpu_hour', quantity: 12.5, recordCount: 3, billableCandidate: true }];
  let quotaRows = [{
    id: 'swquo_1', name: 'Storage quota', resourceType: 'storage_gib', resourceTypeLabel: 'Volume storage (GiB)',
    unit: 'gib_month', limitValue: 50, currentUsage: 40, remaining: 10, exceeded: false, nearLimit: true, usagePercent: 80,
    status: 'active', statusLabel: 'Active', siteName: 'Frankfurt DC 1',
  }];
  let failUsage = false;
  stubDataSource({
    listSkywriterUsage: async (params) => {
      usageCalls.push({ ...params });
      if (failUsage) throw new Error('Usage service unavailable');
      return {
        items: currentItems, total: currentItems.length, totals, limit: 100, offset: 0, hasMore: false,
        filters: params, billing: { mode: 'disabled', enabled: false, chargingDisabled: true, metrics: baseMeta().skywriterMetrics },
        usageResourceTypes: baseMeta().skywriterUsageResourceTypes, usageSources: baseMeta().skywriterUsageSources,
        permissions: { canView: true, canIngest: false },
      };
    },
    listSkywriterQuotas: async () => ({ items: quotaRows, total: quotaRows.length, permissions: { canManageStorage: false } }),
  });
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];

  let downloadedBlob = null;
  let downloadedFilename = null;
  const originalCreate = window.URL.createObjectURL;
  const originalRevoke = window.URL.revokeObjectURL;
  window.URL.createObjectURL = (blob) => { downloadedBlob = blob; return 'blob:skywriter-usage'; };
  window.URL.revokeObjectURL = () => {};
  const anchorClick = dom.window.HTMLAnchorElement.prototype.click;
  dom.window.HTMLAnchorElement.prototype.click = function stubAnchorClick() { downloadedFilename = this.download; };

  try {
    await renderSkywriterPage({ path: '/skywriter/usage', query: {}, isCurrent: () => true });
    const host = await waitFor(() => document.querySelector('[data-skywriter-usage]'));
    assert.match(host.textContent, /Billing mode is disabled/);
    assert.match(host.textContent, /Usage rollups/);
    const row = host.querySelector('[data-skywriter-usage-row="swroll_1"]');
    assert.ok(row, 'usage rollup row renders');
    assert.match(row.textContent, /vCPU allocation/);
    assert.match(row.textContent, /12\.5/);
    assert.match(row.textContent, /vcpu_hour/);
    assert.match(row.textContent, /App VM/);
    assert.match(row.textContent, /Virtual machine/);
    assert.match(row.textContent, /Billable candidate/);
    assert.match(row.textContent, /provider, site/);
    assert.match(host.querySelector('[data-skywriter-usage-total="compute.vcpu"]').textContent, /12\.5/);
    const quotaRow = host.querySelector('[data-skywriter-usage-quota="swquo_1"]');
    assert.ok(quotaRow, 'quota projection row renders');
    assert.match(quotaRow.textContent, /Storage quota/);
    assert.match(quotaRow.textContent, /80%/);
    assert.match(quotaRow.textContent, /Near limit/);
    assert.equal(host.querySelector('[data-skywriter-add-quota]'), null, 'usage page is read-only');
    assert.equal(host.querySelector('[data-skywriter-edit-quota]'), null, 'usage page does not expose mutation controls');

    host.querySelector('[name="metric"]').value = 'storage.block';
    host.querySelector('[name="resourceType"]').value = 'volume';
    host.querySelector('[name="siteId"]').value = 'sws_1';
    host.querySelector('[name="projectId"]').value = 'prj_1';
    host.querySelector('[name="periodStart"]').value = '2026-12-01';
    host.querySelector('[name="periodEnd"]').value = '2026-12-31';
    host.querySelector('[data-skywriter-usage-filters]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => usageCalls.length === 2);
    assert.deepEqual(usageCalls[1], {
      metric: 'storage.block', resourceType: 'volume', siteId: 'sws_1', projectId: 'prj_1',
      periodStart: '2026-12-01', periodEnd: '2026-12-31',
    });

    document.querySelector('[data-page-actions] [data-skywriter-refresh]').click();
    await waitFor(() => usageCalls.length === 3);
    await waitFor(() => document.querySelector('[data-skywriter-export-usage]'));
    document.querySelector('[data-page-actions] [data-skywriter-export-usage]').click();
    await waitFor(() => downloadedFilename === 'skywriter-usage.csv');
    assert.ok(downloadedBlob);
    const downloadedText = await new Promise((resolve, reject) => {
      const reader = new dom.window.FileReader();
      reader.onload = () => resolve(String(reader.result || ''));
      reader.onerror = () => reject(reader.error || new Error('Unable to read usage CSV'));
      reader.readAsText(downloadedBlob);
    });
    assert.match(downloadedText, /^metric,metricLabel,resourceType/);
    assert.match(downloadedText, /compute\.vcpu/);
    assert.match(downloadedText, /12\.5/);
    assert.match(downloadedText, /provider;site/);
    assert.doesNotMatch(downloadedText, /apiToken|secret|metadata/);

    // Empty state.
    currentItems = [];
    totals = [];
    quotaRows = [];
    document.querySelector('[data-page-actions] [data-skywriter-refresh]').click();
    await waitFor(() => document.querySelector('[data-skywriter-usage]'));
    await waitFor(() => document.querySelector('[data-skywriter-usage]').textContent.includes('No usage summaries yet'));
    assert.equal(document.querySelector('[data-skywriter-usage-row]'), null);

    // Error state.
    failUsage = true;
    await renderSkywriterPage({ path: '/skywriter/usage', query: {}, isCurrent: () => true });
    const errorHost = await waitFor(() => document.querySelector('.tt-card-body'));
    assert.match(document.body.textContent, /Usage summaries could not be loaded/);
    assert.match(document.body.textContent, /Usage service unavailable/);
    assert.ok(errorHost);
  } finally {
    window.URL.createObjectURL = originalCreate;
    window.URL.revokeObjectURL = originalRevoke;
    dom.window.HTMLAnchorElement.prototype.click = anchorClick;
  }
});

test('Skywriter billing page respects disabled-by-default state and hides mutations without permission', async () => {
  const showbackCalls = [];
  let enabled = false;
  const responses = () => ({
    billing: { mode: enabled ? 'showback' : 'disabled', enabled, financeAck: enabled, chargingDisabled: true },
    permissions: { canCreate: true, canManage: true, canApprove: true, canDelete: true, canExport: true, canVoid: true },
    options: {
      metrics: baseMeta().skywriterMetrics,
      resourceClasses: baseMeta().skywriterBillingResourceClasses,
      showbackGroupings: baseMeta().skywriterBillingShowbackGroupings,
    },
  });
  stubDataSource({
    listSkywriterRateCards: async () => ({
      ...responses(),
      items: [{
        id: 'swrc_1', name: 'Northwind Demo vCPU Card', scope: 'tenant', scopeLabel: 'Tenant',
        resourceClass: 'virtual_machine', resourceClassLabel: 'Virtual machine', metric: 'compute.vcpu', metricLabel: 'vCPU allocation',
        pricing: [{ unit: 'currency', currency: 'GBP', amount: '0.500000', cadence: 'monthly', includedQuantity: '0.000000', tiers: [] }],
        active: true, approvalState: 'pending_approval', approvalStateLabel: 'Pending approval',
        permissions: { canManage: true, canDelete: true, canApprove: true }, access: { manage: true, delete: true, approve: true },
      }],
      total: 1,
    }),
    listSkywriterBillingAccounts: async () => ({
      ...responses(),
      items: [{
        id: 'swba_1', name: 'Northwind Billing Account', description: 'Metadata only', currency: 'GBP',
        statementCadence: 'monthly', statementCadenceLabel: 'Monthly', status: 'active', statusLabel: 'Active',
        projectName: 'Billing Project', costCenter: 'CC-100', billingContactRef: 'finance@northwind.example',
        permissions: { canManage: true, canDelete: true }, access: { manage: true, delete: true },
      }],
      total: 1,
    }),
    listSkywriterInvoiceDrafts: async () => ({
      ...responses(),
      items: [{
        id: 'swinv_1', billingAccountId: 'swba_1', billingAccountName: 'Northwind Billing Account',
        currency: 'GBP', periodStart: '2026-12-01', periodEnd: '2026-12-31', status: 'pending_approval', statusLabel: 'Pending approval',
        lines: [{ metric: 'compute.vcpu' }], sourceRollupIds: ['swroll_1'], totals: [{ unit: 'currency', currency: 'GBP', amount: '3.000000' }],
        permissions: { canApprove: true, canExport: false, canVoid: true }, access: { approve: true, export: true, void: true },
      }],
      total: 1,
    }),
    getSkywriterBillingShowback: async (params) => {
      showbackCalls.push({ ...params });
      return { items: [], total: 0, totals: [], filters: params, permissions: { canRead: true, canExport: true } };
    },
  });
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  store.state.meta.skywriterBillingAccounts = [{ id: 'swba_1', name: 'Northwind Billing Account', currency: 'GBP' }];

  await renderSkywriterBillingPage({ path: '/skywriter/billing' });
  const host = await waitFor(() => document.querySelector('[data-skywriter-billing]'));
  assert.match(host.textContent, /billing is disabled by default/i);
  assert.match(host.querySelector('[data-skywriter-rate-cards]').textContent, /Northwind Demo vCPU Card/);
  assert.match(host.querySelector('[data-skywriter-rate-cards]').textContent, /0\.5 GBP\/monthly/);
  assert.match(host.querySelector('[data-skywriter-billing-accounts]').textContent, /Northwind Billing Account/);
  assert.match(host.querySelector('[data-skywriter-billing-accounts]').textContent, /CC-100/);
  assert.match(host.querySelector('[data-skywriter-invoice-drafts]').textContent, /3 GBP/);
  assert.match(host.querySelector('[data-skywriter-billing-showback]').textContent, /Showback reports require billing mode/);
  assert.equal(host.querySelector('[data-skywriter-create-rate-card]'), null);
  assert.equal(host.querySelector('[data-skywriter-create-billing-account]'), null);
  assert.equal(host.querySelector('[data-skywriter-create-invoice-draft]'), null);
  assert.equal(host.querySelector('[data-skywriter-approve-rate-card]'), null);
  assert.equal(host.querySelector('[data-skywriter-approve-invoice]'), null);
  assert.equal(showbackCalls.length, 0, 'disabled billing does not call showback API');

  // Enabled viewer with no mutation permissions sees records but no write controls.
  enabled = true;
  stubDataSource({
    listSkywriterRateCards: async () => ({
      ...responses(),
      items: [{
        id: 'swrc_view', name: 'Approved viewer card', scope: 'tenant', scopeLabel: 'Tenant',
        resourceClass: 'project', resourceClassLabel: 'Project', metric: 'compute.vcpu', metricLabel: 'vCPU allocation',
        pricing: [{ unit: 'token', amount: '1.000000', cadence: 'monthly' }], active: true,
        approvalState: 'approved', approvalStateLabel: 'Approved',
        permissions: { canManage: false, canDelete: false, canApprove: false }, access: { read: true },
      }],
      total: 1,
      permissions: { canCreate: false, canManage: false, canApprove: false, canDelete: false },
    }),
    listSkywriterBillingAccounts: async () => ({
      ...responses(),
      items: [{
        id: 'swba_view', name: 'Viewer account', currency: 'GBP', statementCadence: 'monthly', statementCadenceLabel: 'Monthly',
        status: 'active', statusLabel: 'Active', permissions: { canManage: false, canDelete: false }, access: { read: true },
      }],
      total: 1,
      permissions: { canCreate: false, canManage: false, canDelete: false },
    }),
    listSkywriterInvoiceDrafts: async () => ({
      ...responses(),
      items: [{
        id: 'swinv_view', billingAccountId: 'swba_view', billingAccountName: 'Viewer account', currency: 'GBP',
        periodStart: '2026-12-01', periodEnd: '2026-12-31', status: 'pending_approval', statusLabel: 'Pending approval',
        lines: [], sourceRollupIds: [], totals: [], permissions: { canApprove: false, canExport: false, canVoid: false }, access: { read: true },
      }],
      total: 1,
      permissions: { canCreate: false, canManage: false, canApprove: false, canExport: false, canVoid: false },
    }),
    getSkywriterBillingShowback: async (params) => {
      showbackCalls.push({ ...params });
      return {
        items: [{ metric: 'compute.vcpu', metricLabel: 'vCPU allocation', resourceClass: 'project', resourceClassLabel: 'Project', projectId: 'prj_1', siteId: 'sws_1', costCenter: 'CC-100', quantity: '2.000000', unit: 'token', currency: '', amount: '2.000000', rollupCount: 1, unratedCount: 0, sourceRollupIds: ['swroll_1'] }],
        total: 1, totals: [{ unit: 'token', currency: null, amount: '2.000000' }], filters: params, permissions: { canRead: true, canExport: false },
      };
    },
  });
  await renderSkywriterBillingPage({ path: '/skywriter/billing' });
  const viewerHost = await waitFor(() => document.querySelector('[data-skywriter-billing]'));
  assert.match(viewerHost.textContent, /Billing mode is showback/);
  assert.match(viewerHost.textContent, /Approved viewer card/);
  await waitFor(() => viewerHost.querySelector('[data-skywriter-showback-row]'));
  assert.match(viewerHost.querySelector('[data-skywriter-showback-row]').textContent, /vCPU allocation/);
  assert.ok(viewerHost.querySelector('[data-skywriter-showback-table]')?.closest('.bootstrap-table'), 'showback results use Bootstrap Table');
  assert.equal(viewerHost.querySelector('[data-skywriter-create-rate-card]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-create-billing-account]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-create-invoice-draft]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-edit-rate-card]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-delete-rate-card]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-edit-billing-account]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-approve-invoice]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-export-invoice]'), null);
  assert.equal(viewerHost.querySelector('[data-skywriter-void-invoice]'), null);
  assert.equal(showbackCalls.length, 1);
});

test('Skywriter billing page manages rate cards, accounts, invoice drafts, approvals, showback filters and exports', async () => {
  const calls = {
    createRateCard: [], updateRateCard: [], deleteRateCard: [], decideRateCard: [],
    createAccount: [], updateAccount: [], deleteAccount: [],
    createInvoice: [], decideInvoice: [], exportInvoice: [], voidInvoice: [],
    showback: [],
  };
  const billing = { mode: 'showback', enabled: true, financeAck: true, chargingDisabled: true };
  let rateCards = [{
    id: 'swrc_pending', name: 'Legacy VM Card', description: 'Old pending card', scope: 'tenant', scopeLabel: 'Tenant',
    resourceClass: 'virtual_machine', resourceClassLabel: 'Virtual machine', metric: 'compute.vcpu', metricLabel: 'vCPU allocation',
    pricing: [{ unit: 'currency', currency: 'GBP', amount: '0.500000', cadence: 'monthly', includedQuantity: '0.000000', tiers: [] }],
    active: true, approvalState: 'pending_approval', approvalStateLabel: 'Pending approval', approvalTitle: 'Rate card approval: Legacy VM Card',
    permissions: { canManage: true, canDelete: true, canApprove: true }, access: { manage: true, delete: true, approve: true },
  }, {
    id: 'swrc_approved', name: 'Storage Card', description: 'Approved token card', scope: 'tenant', scopeLabel: 'Tenant',
    resourceClass: 'volume', resourceClassLabel: 'Volume', metric: 'storage.block', metricLabel: 'Block storage',
    pricing: [{ unit: 'token', amount: '1.000000', cadence: 'monthly', includedQuantity: '0.000000', tiers: [] }],
    active: true, approvalState: 'approved', approvalStateLabel: 'Approved',
    permissions: { canManage: true, canDelete: true, canApprove: false }, access: { manage: true, delete: true, approve: false },
  }];
  let accounts = [{
    id: 'swba_1', name: 'Northwind Billing Account', description: 'Metadata only', currency: 'GBP',
    statementCadence: 'monthly', statementCadenceLabel: 'Monthly', status: 'active', statusLabel: 'Active',
    customerOrganisationName: 'Northwind Customer', contractName: 'Support Contract', projectName: 'Billing Project',
    costCenter: 'CC-100', billingContactRef: 'finance@northwind.example',
    permissions: { canManage: true, canDelete: true }, access: { manage: true, delete: true },
  }];
  let invoices = [{
    id: 'swinv_pending', billingAccountId: 'swba_1', billingAccountName: 'Northwind Billing Account', currency: 'GBP',
    periodStart: '2026-12-01', periodEnd: '2026-12-31', status: 'pending_approval', statusLabel: 'Pending approval',
    lines: [{ metric: 'compute.vcpu', metricLabel: 'vCPU allocation', quantity: '6.000000', unit: 'currency', currency: 'GBP', amount: '3.000000' }],
    sourceRollupIds: ['swroll_1'], totals: [{ unit: 'currency', currency: 'GBP', amount: '3.000000' }],
    permissions: { canApprove: true, canExport: false, canVoid: true }, access: { approve: true, export: true, void: true },
  }];
  const options = {
    metrics: baseMeta().skywriterMetrics,
    resourceClasses: baseMeta().skywriterBillingResourceClasses,
    showbackGroupings: baseMeta().skywriterBillingShowbackGroupings,
  };
  const resultBase = (permissions) => ({
    billing, options, permissions: permissions || { canCreate: true, canManage: true, canApprove: true, canDelete: true, canExport: true, canVoid: true },
  });
  stubDataSource({
    getForm: async (name) => ({
      skywriter_rate_card: rateCardForm, skywriter_billing_account: billingAccountForm, skywriter_invoice_draft: invoiceDraftForm,
      skywriter_invoice_export: invoiceExportForm, skywriter_invoice_void: invoiceVoidForm, skywriter_approval_decision: approvalDecisionForm,
    }[name] || siteForm),
    listSkywriterRateCards: async (params) => ({ ...resultBase(), items: rateCards, total: rateCards.length, filters: params }),
    createSkywriterRateCard: async (payload) => {
      calls.createRateCard.push(payload);
      const row = {
        id: 'swrc_new', ...payload, scopeLabel: 'Tenant', resourceClassLabel: 'Project', metricLabel: 'vCPU allocation',
        approvalState: 'pending_approval', approvalStateLabel: 'Pending approval', approvalTitle: 'Rate card approval: New VM Card',
        permissions: { canManage: true, canDelete: true, canApprove: true }, access: { manage: true, delete: true, approve: true },
      };
      rateCards = [...rateCards, row];
      return row;
    },
    updateSkywriterRateCard: async (id, payload) => { calls.updateRateCard.push({ id, payload }); return rateCards.find((row) => row.id === id); },
    deleteSkywriterRateCard: async (id) => { calls.deleteRateCard.push(id); rateCards = rateCards.filter((row) => row.id !== id); return { id, deleted: true }; },
    decideSkywriterRateCardApproval: async (id, payload) => {
      calls.decideRateCard.push({ id, payload });
      const nextState = payload.action === 'reject' ? 'rejected' : 'approved';
      rateCards = rateCards.map((row) => (row.id === id ? {
        ...row, approvalState: nextState, approvalStateLabel: nextState === 'rejected' ? 'Rejected' : 'Approved',
        permissions: { ...row.permissions, canApprove: false }, access: { ...row.access, approve: false },
      } : row));
      return { rateCard: rateCards.find((row) => row.id === id), approval: { id: 'apr_1', status: nextState } };
    },
    listSkywriterBillingAccounts: async (params) => ({ ...resultBase(), items: accounts, total: accounts.length, filters: params }),
    createSkywriterBillingAccount: async (payload) => {
      calls.createAccount.push(payload);
      const row = {
        id: 'swba_new', ...payload, statementCadenceLabel: 'Monthly', statusLabel: 'Active', projectName: payload.projectId === 'prj_1' ? 'Billing Project' : '',
        permissions: { canManage: true, canDelete: true }, access: { manage: true, delete: true },
      };
      accounts = [...accounts, row];
      return row;
    },
    updateSkywriterBillingAccount: async (id, payload) => { calls.updateAccount.push({ id, payload }); return accounts.find((row) => row.id === id); },
    deleteSkywriterBillingAccount: async (id) => { calls.deleteAccount.push(id); accounts = accounts.filter((row) => row.id !== id); return { id, deleted: true }; },
    listSkywriterInvoiceDrafts: async (params) => ({ ...resultBase(), items: invoices, total: invoices.length, filters: params }),
    createSkywriterInvoiceDraft: async (payload) => {
      calls.createInvoice.push(payload);
      const row = {
        id: 'swinv_new', billingAccountId: payload.billingAccountId, billingAccountName: 'Northwind Billing Account', currency: 'GBP',
        periodStart: payload.periodStart, periodEnd: payload.periodEnd, status: 'pending_approval', statusLabel: 'Pending approval',
        lines: [{ metric: 'compute.vcpu', metricLabel: 'vCPU allocation', quantity: '6.000000', unit: 'currency', currency: 'GBP', amount: '3.000000' }],
        sourceRollupIds: ['swroll_1'], totals: [{ unit: 'currency', currency: 'GBP', amount: '3.000000' }],
        permissions: { canApprove: true, canExport: false, canVoid: true }, access: { approve: true, export: true, void: true },
      };
      invoices = [...invoices, row];
      return row;
    },
    decideSkywriterInvoiceDraftApproval: async (id, payload) => {
      calls.decideInvoice.push({ id, payload });
      const nextState = payload.action === 'reject' ? 'void' : 'approved';
      invoices = invoices.map((row) => (row.id === id ? {
        ...row, status: nextState, statusLabel: nextState === 'approved' ? 'Approved' : 'Void',
        permissions: { canApprove: false, canExport: nextState === 'approved', canVoid: nextState !== 'void' },
        access: { approve: false, export: true, void: true },
      } : row));
      return { invoice: invoices.find((row) => row.id === id), approval: { id: 'apr_2', status: nextState } };
    },
    exportSkywriterInvoiceDraft: async (id, payload) => {
      calls.exportInvoice.push({ id, payload });
      invoices = invoices.map((row) => (row.id === id ? {
        ...row, status: 'exported', statusLabel: 'Exported', externalRef: payload.externalRef || 'ERP-' + id.toUpperCase(),
        permissions: { canApprove: false, canExport: false, canVoid: true },
      } : row));
      return {
        invoice: invoices.find((row) => row.id === id),
        export: { format: 'json', filename: `skywriter-invoice-${id}.json`, mime: 'application/json', content: `{"invoiceDraftId":"${id}","paymentProcessing":false}` },
      };
    },
    voidSkywriterInvoiceDraft: async (id, payload) => {
      calls.voidInvoice.push({ id, payload });
      invoices = invoices.map((row) => (row.id === id ? {
        ...row, status: 'void', statusLabel: 'Void', voidReason: payload.reason,
        permissions: { canApprove: false, canExport: false, canVoid: false },
      } : row));
      return invoices.find((row) => row.id === id);
    },
    getSkywriterBillingShowback: async (params) => {
      calls.showback.push({ ...params });
      if (params.format === 'csv') {
        return { format: 'csv', filename: 'skywriter-showback.csv', mime: 'text/csv;charset=utf-8', content: 'metric,resourceClass,unit,currency,quantity,amount\ncompute.vcpu,project,currency,GBP,6.000000,1.500000\n', total: 1 };
      }
      const report = {
        items: [{
          metric: 'compute.vcpu', metricLabel: 'vCPU allocation', resourceClass: 'project', resourceClassLabel: 'Project',
          projectId: 'prj_1', siteId: 'sws_1', costCenter: 'CC-100', quantity: '6.000000',
          unit: 'currency', currency: 'GBP', amount: '1.500000', rollupCount: 2, unratedCount: 0,
          sourceRollupIds: ['swroll_1', 'swroll_2'],
        }],
        total: 1, totals: [{ unit: 'currency', currency: 'GBP', amount: '1.500000' }], rollupCount: 2, unratedCount: 0,
        filters: params, billing, options, permissions: { canRead: true, canExport: true },
      };
      return params.format === 'json' ? { ...report, format: 'json' } : report;
    },
  });
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  store.state.meta.skywriterBillingAccounts = [{ id: 'swba_1', name: 'Northwind Billing Account', currency: 'GBP' }];
  store.state.meta.projects = [{ id: 'prj_1', key: 'BIL', name: 'Billing Project', label: 'BIL - Billing Project' }];
  store.state.meta.customerOrganisations = [{ id: 'org_1', name: 'Northwind Customer' }];
  store.state.meta.contracts = [{ id: 'con_1', name: 'Support Contract' }];

  let downloadedBlob = null;
  let downloadedFilename = null;
  const originalCreate = window.URL.createObjectURL;
  const originalRevoke = window.URL.revokeObjectURL;
  window.URL.createObjectURL = (blob) => { downloadedBlob = blob; return 'blob:skywriter-billing'; };
  window.URL.revokeObjectURL = () => {};
  const anchorClick = dom.window.HTMLAnchorElement.prototype.click;
  dom.window.HTMLAnchorElement.prototype.click = function stubAnchorClick() { downloadedFilename = this.download; };
  const readBlob = () => new Promise((resolve, reject) => {
    const reader = new dom.window.FileReader();
    reader.onload = () => resolve(String(reader.result || ''));
    reader.onerror = () => reject(reader.error || new Error('Unable to read downloaded blob'));
    reader.readAsText(downloadedBlob);
  });

  try {
    await renderSkywriterBillingPage({ path: '/skywriter/billing' });
    const host = await waitFor(() => document.querySelector('[data-skywriter-billing]'));
    assert.match(host.textContent, /Billing mode is showback/);
    assert.match(host.querySelector('[data-skywriter-rate-card-row="swrc_pending"]').textContent, /Legacy VM Card/);
    assert.match(host.querySelector('[data-skywriter-invoice-draft-row="swinv_pending"]').textContent, /3 GBP/);
    await waitFor(() => host.querySelector('[data-skywriter-showback-row]'));
    assert.match(host.querySelector('[data-skywriter-showback-row]').textContent, /vCPU allocation/);
    assert.match(host.querySelector('[data-skywriter-showback-row]').textContent, /1\.5/);
    assert.match(host.querySelector('[data-skywriter-showback-row]').textContent, /2/);

    // Create rate card from form list row.
    host.querySelector('[data-skywriter-create-rate-card]').click();
    const cardModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => cardModal.querySelector('input[name="name"]'));
    cardModal.querySelector('input[name="name"]').value = 'New VM Card';
    cardModal.querySelector('textarea[name="description"]').value = 'Created in DOM test';
    const pricingRow = cardModal.querySelector('[data-field="pricing"] [data-list-row]');
    pricingRow.querySelector('[data-list-field="unit"]').value = 'token';
    pricingRow.querySelector('[data-list-field="amount"]').value = '1.50';
    pricingRow.querySelector('[data-list-field="cadence"]').value = 'monthly';
    cardModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.createRateCard.length === 1);
    assert.equal(calls.createRateCard[0].name, 'New VM Card');
    assert.equal(calls.createRateCard[0].scope, 'tenant');
    assert.equal(calls.createRateCard[0].pricing.length, 1);
    assert.equal(calls.createRateCard[0].pricing[0].unit, 'token');
    assert.equal(calls.createRateCard[0].pricing[0].amount, '1.50');
    assert.equal('token' in calls.createRateCard[0], false, 'rate card payload stores no secret token values');
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-rate-card-row="swrc_new"]'));

    // Approve new card, reject legacy card.
    document.querySelector('[data-skywriter-approve-rate-card="swrc_new"]').click();
    const approveCardModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => approveCardModal.querySelector('select[name="action"]'));
    assert.equal(approveCardModal.querySelector('select[name="action"]').value, 'approve');
    approveCardModal.querySelector('textarea[name="note"]').value = 'Finance approved';
    approveCardModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.decideRateCard.length === 1);
    assert.deepEqual(calls.decideRateCard[0], { id: 'swrc_new', payload: { action: 'approve', note: 'Finance approved' } });
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-rate-card-row="swrc_new"]')?.textContent.includes('Approved'));

    document.querySelector('[data-skywriter-reject-rate-card="swrc_pending"]').click();
    const rejectCardModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => rejectCardModal.querySelector('select[name="action"]'));
    assert.equal(rejectCardModal.querySelector('select[name="action"]').value, 'reject', 'reject action preset is sent to decision form');
    rejectCardModal.querySelector('textarea[name="note"]').value = 'Superseded';
    rejectCardModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.decideRateCard.length === 2);
    assert.equal(calls.decideRateCard[1].payload.action, 'reject');
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-rate-card-row="swrc_pending"]')?.textContent.includes('Rejected'));

    // Create billing account, then delete it.
    document.querySelector('[data-skywriter-create-billing-account]').click();
    const accountModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => accountModal.querySelector('input[name="name"]'));
    accountModal.querySelector('input[name="name"]').value = 'Test Billing Account';
    accountModal.querySelector('input[name="currency"]').value = 'GBP';
    setField(accountModal, 'projectId', 'prj_1');
    setField(accountModal, 'customerOrganisationId', 'org_1');
    setField(accountModal, 'contractId', 'con_1');
    accountModal.querySelector('input[name="costCenter"]').value = 'CC-200';
    accountModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.createAccount.length === 1);
    assert.equal(calls.createAccount[0].name, 'Test Billing Account');
    assert.equal(calls.createAccount[0].currency, 'GBP');
    assert.equal(calls.createAccount[0].projectId, 'prj_1');
    assert.equal(calls.createAccount[0].customerOrganisationId, 'org_1');
    assert.equal(calls.createAccount[0].costCenter, 'CC-200');
    assert.equal('cardNumber' in calls.createAccount[0], false);
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-billing-account-row="swba_new"]'));

    document.querySelector('[data-skywriter-delete-billing-account="swba_new"]').click();
    const deleteAccountConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
    deleteAccountConfirm.click();
    await waitFor(() => calls.deleteAccount.length === 1);
    assert.equal(calls.deleteAccount[0], 'swba_new');
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => !document.querySelector('[data-skywriter-billing-account-row="swba_new"]'));

    // Close a period and create an invoice draft.
    document.querySelector('[data-skywriter-create-invoice-draft]').click();
    const invoiceModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => fieldControl(invoiceModal, 'billingAccountId'));
    setField(invoiceModal, 'billingAccountId', 'swba_1');
    invoiceModal.querySelector('input[name="periodStart"]').value = '2026-12-01';
    invoiceModal.querySelector('input[name="periodEnd"]').value = '2026-12-31';
    invoiceModal.querySelector('textarea[name="taxNotes"]').value = 'External tax engine only.';
    invoiceModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.createInvoice.length === 1);
    assert.equal(calls.createInvoice[0].billingAccountId, 'swba_1');
    assert.equal(calls.createInvoice[0].periodStart, '2026-12-01');
    assert.equal(calls.createInvoice[0].periodEnd, '2026-12-31');
    assert.equal(calls.createInvoice[0].taxNotes, 'External tax engine only.');
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-invoice-draft-row="swinv_new"]'));

    // Approve, export and void the new invoice draft.
    document.querySelector('[data-skywriter-approve-invoice="swinv_new"]').click();
    const approveInvoiceModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => approveInvoiceModal.querySelector('select[name="action"]'));
    assert.equal(approveInvoiceModal.querySelector('select[name="action"]').value, 'approve');
    approveInvoiceModal.querySelector('textarea[name="note"]').value = 'Approved by finance';
    approveInvoiceModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.decideInvoice.length === 1);
    assert.deepEqual(calls.decideInvoice[0], { id: 'swinv_new', payload: { action: 'approve', note: 'Approved by finance' } });
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-export-invoice="swinv_new"]'));

    document.querySelector('[data-skywriter-export-invoice="swinv_new"]').click();
    const exportModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => exportModal.querySelector('select[name="format"]'));
    exportModal.querySelector('select[name="format"]').value = 'json';
    exportModal.querySelector('input[name="externalRef"]').value = 'ERP-42';
    exportModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.exportInvoice.length === 1);
    assert.deepEqual(calls.exportInvoice[0], { id: 'swinv_new', payload: { format: 'json', externalRef: 'ERP-42' } });
    const exportResult = await waitFor(() => document.querySelector('[data-skywriter-invoice-export="swinv_new"]'));
    assert.match(exportResult.textContent, /skywriter-invoice-swinv_new\.json/);
    assert.match(exportResult.textContent, /Core does not transmit it, charge money or calculate tax/);
    assert.match(exportResult.querySelector('[data-skywriter-invoice-export-content]').textContent, /"paymentProcessing":false/);
    exportResult.closest('.modal').querySelector('[data-bs-dismiss="modal"]').click();
    await waitFor(() => !document.querySelector('.modal.show'));

    document.querySelector('[data-skywriter-void-invoice="swinv_new"]').click();
    const voidModal = await waitFor(() => document.querySelector('.modal.show'));
    await waitFor(() => voidModal.querySelector('textarea[name="reason"]'));
    voidModal.querySelector('textarea[name="reason"]').value = 'Incorrect period';
    voidModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.voidInvoice.length === 1);
    assert.deepEqual(calls.voidInvoice[0], { id: 'swinv_new', payload: { reason: 'Incorrect period' } });
    await waitFor(() => !document.querySelector('.modal.show'));
    await waitFor(() => document.querySelector('[data-skywriter-invoice-draft-row="swinv_new"]')?.textContent.includes('Void'));

    // Showback filters and exports.
    const showbackHost = document.querySelector('[data-skywriter-billing-showback]');
    showbackHost.querySelector('[name="periodStart"]').value = '2026-12-01';
    showbackHost.querySelector('[name="periodEnd"]').value = '2026-12-31';
    showbackHost.querySelector('[name="metric"]').value = 'compute.vcpu';
    showbackHost.querySelector('[name="resourceClass"]').value = 'project';
    showbackHost.querySelector('[name="siteId"]').value = 'sws_1';
    showbackHost.querySelector('[name="projectId"]').value = 'prj_1';
    showbackHost.querySelector('[name="costCenter"]').value = 'CC-100';
    showbackHost.querySelector('[name="ciId"]').value = 'ast_1';
    showbackHost.querySelector('[name="serviceId"]').value = 'svc_1';
    showbackHost.querySelector('[name="teamId"]').value = 'team_1';
    showbackHost.querySelector('[name="billingAccountId"]').value = 'swba_1';
    showbackHost.querySelector('[name="currency"]').value = 'GBP';
    const groupSelect = showbackHost.querySelector('[name="groupBy"]');
    for (const option of groupSelect.options) option.selected = ['resourceClass', 'projectId'].includes(option.value);
    const beforeFilterCalls = calls.showback.length;
    showbackHost.querySelector('[data-skywriter-showback-filters]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await waitFor(() => calls.showback.length > beforeFilterCalls);
    const filteredCall = calls.showback[calls.showback.length - 1];
    assert.equal(filteredCall.periodStart, '2026-12-01');
    assert.equal(filteredCall.periodEnd, '2026-12-31');
    assert.equal(filteredCall.metric, 'compute.vcpu');
    assert.equal(filteredCall.resourceClass, 'project');
    assert.equal(filteredCall.siteId, 'sws_1');
    assert.equal(filteredCall.projectId, 'prj_1');
    assert.equal(filteredCall.costCenter, 'CC-100');
    assert.equal(filteredCall.ciId, 'ast_1');
    assert.equal(filteredCall.serviceId, 'svc_1');
    assert.equal(filteredCall.teamId, 'team_1');
    assert.equal(filteredCall.billingAccountId, 'swba_1');
    assert.equal(filteredCall.currency, 'GBP');
    assert.equal(filteredCall.groupBy, 'resourceClass,projectId');

    document.querySelector('[data-skywriter-export-showback-csv]').click();
    await waitFor(() => downloadedFilename === 'skywriter-showback.csv');
    const csvText = await readBlob();
    assert.match(csvText, /^metric,resourceClass,unit,currency,quantity,amount/);
    assert.match(csvText, /compute\.vcpu/);
    assert.equal(calls.showback[calls.showback.length - 1].format, 'csv');
    assert.equal(calls.showback[calls.showback.length - 1].projectId, 'prj_1');

    downloadedFilename = null;
    document.querySelector('[data-skywriter-export-showback-json]').click();
    await waitFor(() => downloadedFilename === 'skywriter-showback.json');
    const jsonText = await readBlob();
    assert.match(jsonText, /"total": 1/);
    assert.match(jsonText, /"projectId": "prj_1"/);
    assert.equal(calls.showback[calls.showback.length - 1].format, 'json');
  } finally {
    window.URL.createObjectURL = originalCreate;
    window.URL.revokeObjectURL = originalRevoke;
    dom.window.HTMLAnchorElement.prototype.click = anchorClick;
  }
});

test('Skywriter plans page previews, creates, renders timeline and calls plan lifecycle actions', async () => {
  const decisionForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_approval_decision.json', import.meta.url), 'utf8'));
  const created = [];
  const previews = [];
  const actions = [];
  let currentPlan = {
    id: 'swplan_1', tenantId: 'ten_1', type: 'drain_migrate', typeLabel: 'Drain and migrate', status: 'running', statusLabel: 'Running',
    siteId: 'sws_1', siteName: 'Frankfurt DC 1', resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', desiredGeneration: 4, approvalId: '', leaseId: 'swlease_1', epoch: 2,
    rollbackOnFailure: true, error: '', result: { desiredState: 'applying' }, createdAt: '2026-12-27T10:00:00Z',
    progress: { totalSteps: 3, forwardSteps: 2, completedSteps: 1, forwardCompletedSteps: 1, percent: 33, runningSteps: 1, failedSteps: 0 },
    permissions: { canManage: true, canApprove: false }, access: { read: true, create: true, manage: true, cancel: true, retry: true, rollback: true, pause: true, resume: true, approve: false },
    steps: [
      { id: 'swstep_1', key: 'prepare', type: 'operation', typeLabel: 'Operation', sequence: 1, status: 'succeeded', statusLabel: 'Succeeded', dependsOn: [], resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', siteName: 'Frankfurt DC 1', operationId: 'swop_1', operationType: 'operation.sync', operationTypeLabel: 'Sync operation', operationStatus: 'succeeded', attempts: 1, maxAttempts: 1, startedAt: '2026-12-27T10:00:02Z' },
      { id: 'swstep_2', key: 'apply', type: 'operation', typeLabel: 'Operation', sequence: 2, status: 'running', statusLabel: 'Running', dependsOn: ['prepare'], resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', siteName: 'Frankfurt DC 1', operationId: 'swop_2', operationType: 'operation.sync', operationTypeLabel: 'Sync operation', operationStatus: 'running', attempts: 1, maxAttempts: 2, startedAt: '2026-12-27T10:00:03Z' },
      { id: 'swstep_3', key: 'undo', type: 'operation', typeLabel: 'Operation', sequence: 3, status: 'pending', statusLabel: 'Pending', dependsOn: [], compensationForStepId: 'swstep_1', compensationForKey: 'prepare', resourceType: 'site', resourceTypeLabel: 'Site', resourceId: 'sws_1', resourceName: 'Frankfurt DC 1', siteName: 'Frankfurt DC 1', attempts: 0, maxAttempts: 1 },
    ],
  };
  const summaryPlan = { ...currentPlan, steps: undefined, progress: { totalSteps: 3, completedSteps: 1, percent: 33 } };
  const listed = [summaryPlan];

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_plan' ? planForm : (name === 'skywriter_approval_decision' ? decisionForm : siteForm)),
    listSkywriterPlans: async () => ({ items: listed, total: listed.length, filters: {}, permissions: { canCreate: true } }),
    createSkywriterPlan: async (payload) => { created.push(payload); return { id: 'swplan_new', status: 'running', ...payload }; },
    previewSkywriterPlan: async (payload) => {
      previews.push(payload);
      return {
        dryRun: true, valid: true, type: payload.type, typeLabel: 'Drain and migrate', requiresApproval: true,
        orderedStepKeys: payload.steps.map((step) => step.key),
        steps: payload.steps.map((step) => ({ key: step.key, type: step.type, typeLabel: 'Operation', dependsOn: step.dependsOn || [], compensationForStepId: step.compensationForKey ? 'swstep_1' : '' })),
        risks: [
          { code: 'mutates_resources', severity: 'warning', message: '1 provider operation step would mutate infrastructure.' },
          { code: 'dry_run_no_side_effects', severity: 'info', message: 'Preview only.' },
        ],
        sideEffects: payload.steps.map((step) => ({ stepKey: step.key, operationType: 'operation.sync', resourceType: 'site', resourceId: 'sws_1' })),
      };
    },
    getSkywriterPlan: async () => currentPlan,
    pauseSkywriterPlan: async (id) => { actions.push({ action: 'pause', id }); currentPlan = { ...currentPlan, status: 'paused', statusLabel: 'Paused', permissions: { ...currentPlan.permissions } }; return currentPlan; },
    resumeSkywriterPlan: async (id) => { actions.push({ action: 'resume', id }); currentPlan = { ...currentPlan, status: 'running', statusLabel: 'Running' }; return currentPlan; },
    cancelSkywriterPlan: async (id) => { actions.push({ action: 'cancel', id }); currentPlan = { ...currentPlan, status: 'cancelled', statusLabel: 'Cancelled', permissions: { ...currentPlan.permissions, canCancel: false } }; return currentPlan; },
    rollbackSkywriterPlan: async (id, payload) => { actions.push({ action: 'rollback', id, payload }); currentPlan = { ...currentPlan, status: 'rolled_back', statusLabel: 'Rolled back' }; return currentPlan; },
    retrySkywriterPlan: async (id, payload) => { actions.push({ action: 'retry', id, payload }); currentPlan = { ...currentPlan, status: 'running', statusLabel: 'Running' }; return currentPlan; },
    decideSkywriterPlanApproval: async (id, payload) => { actions.push({ action: 'approval', id, payload }); return { plan: { ...currentPlan, status: 'succeeded' }, approval: { id: 'apr_1', status: 'approved' } }; },
  });

  await renderSkywriterPage({ path: '/skywriter/plans', query: {}, isCurrent: () => true });
  const listHost = await waitFor(() => document.querySelector('[data-skywriter-plans]'));
  const row = listHost.querySelector('[data-skywriter-plan-row="swplan_1"]');
  assert.ok(row);
  assert.match(row.textContent, /Drain and migrate/);
  assert.match(row.textContent, /Running/);
  assert.match(row.textContent, /33%/);
  assert.match(row.textContent, /Frankfurt DC 1/);

  // Create modal maps form rows to dependency arrays and typed payload values.
  document.querySelector('[data-page-actions] [data-skywriter-create-plan]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="type"]'));
  assert.equal(modal.querySelector('select[name="type"]').value, 'drain_migrate');
  setField(modal, 'siteId', 'sws_1');
  modal.querySelector('select[name="resourceType"]').value = 'site';
  const firstRow = modal.querySelector('[data-list-row]');
  firstRow.querySelector('[data-list-field="key"]').value = 'prepare';
  firstRow.querySelector('[data-list-field="type"]').value = 'operation';
  firstRow.querySelector('[data-list-field="input"]').value = '{"reason":"prepare"}';
  firstRow.querySelector('[data-list-field="maxAttempts"]').value = '2';
  modal.querySelector('[data-list-add]').click();
  const rows = modal.querySelectorAll('[data-list-row]');
  assert.equal(rows.length, 2);
  rows[1].querySelector('[data-list-field="key"]').value = 'apply';
  rows[1].querySelector('[data-list-field="type"]').value = 'backup_create';
  rows[1].querySelector('[data-list-field="dependsOn"]').value = 'prepare';
  rows[1].querySelector('[data-list-field="retryable"]').value = 'true';
  modal.querySelector('[name="rollbackOnFailure"]').checked = true;
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].type, 'drain_migrate');
  assert.equal(created[0].siteId, 'sws_1');
  assert.equal(created[0].steps.length, 2);
  assert.equal(created[0].steps[0].key, 'prepare');
  assert.deepEqual(created[0].steps[0].input, { reason: 'prepare' });
  assert.equal(created[0].steps[0].maxAttempts, 2);
  assert.equal(created[0].steps[1].dependsOn[0], 'prepare');
  assert.equal(created[0].steps[1].retryable, true);
  assert.equal(created[0].rollbackOnFailure, true);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Dry-run preview opens a side-effect-free preview modal with ordered steps, risks and effects.
  await renderSkywriterPage({ path: '/skywriter/plans', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-plans]'));
  document.querySelector('[data-page-actions] [data-skywriter-create-plan]').click();
  const previewModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => previewModal.querySelector('select[name="type"]'));
  setField(previewModal, 'siteId', 'sws_1');
  const previewRow = previewModal.querySelector('[data-list-row]');
  previewRow.querySelector('[data-list-field="key"]').value = 'only';
  previewRow.querySelector('[data-list-field="type"]').value = 'operation';
  previewModal.querySelector('[name="dryRun"]').checked = true;
  previewModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => previews.length === 1);
  assert.equal(previews[0].dryRun, true);
  assert.equal(previews[0].steps[0].key, 'only');
  const previewHost = await waitFor(() => document.querySelector('[data-skywriter-plan-preview]'));
  assert.match(previewHost.textContent, /Preview only/);
  assert.match(previewHost.textContent, /Ordered steps/);
  assert.match(previewHost.textContent, /mutates_resources|mutate infrastructure/);
  assert.ok(previewHost.querySelector('[data-skywriter-preview-step="only"]'));
  assert.ok(previewHost.querySelector('[data-skywriter-preview-risk="dry_run_no_side_effects"]'));
  document.querySelectorAll('.modal.show [data-bs-dismiss="modal"]').forEach((button) => button.click());

  // Detail timeline, progress, pause/resume/cancel/rollback/retry and approval actions.
  await renderSkywriterPage({ path: '/skywriter/plans/swplan_1', query: {}, isCurrent: () => true });
  const detail = await waitFor(() => document.querySelector('[data-skywriter-plan-detail="swplan_1"]'));
  assert.ok(detail.querySelector('[data-skywriter-plan-step="prepare"]'));
  assert.ok(detail.querySelector('[data-skywriter-plan-step="apply"]'));
  assert.ok(detail.querySelector('[data-skywriter-plan-compensation] [data-skywriter-plan-step="undo"]'));
  assert.match(detail.querySelector('[data-skywriter-plan-summary]').textContent, /swlease_1/);
  assert.match(detail.querySelector('[data-skywriter-plan-summary]').textContent, /Frankfurt DC 1/);
  assert.match(detail.querySelector('[data-skywriter-plan-result]').textContent, /applying/);
  const applyStepLink = detail.querySelector('a[href="#/skywriter/operations/swop_2"]');
  assert.ok(applyStepLink);
  assert.match(detail.querySelector('[data-skywriter-plan-step="apply"]').textContent, /Sync operation/);

  document.querySelector('[data-page-actions] [data-skywriter-plan-pause="swplan_1"]').click();
  await waitFor(() => actions.some((entry) => entry.action === 'pause'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-plan-resume="swplan_1"]'));
  document.querySelector('[data-page-actions] [data-skywriter-plan-resume="swplan_1"]').click();
  await waitFor(() => actions.some((entry) => entry.action === 'resume'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-plan-rollback="swplan_1"]'));
  document.querySelector('[data-page-actions] [data-skywriter-plan-rollback="swplan_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => actions.some((entry) => entry.action === 'rollback'));
  assert.match(actions.find((entry) => entry.action === 'rollback').payload.reason, /UI/);

  currentPlan = { ...currentPlan, status: 'failed', statusLabel: 'Failed', permissions: { canManage: true, canApprove: false } };
  await renderSkywriterPage({ path: '/skywriter/plans/swplan_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-plan-retry="swplan_1"]'));
  document.querySelector('[data-page-actions] [data-skywriter-plan-retry="swplan_1"]').click();
  await waitFor(() => actions.some((entry) => entry.action === 'retry'));

  currentPlan = { ...currentPlan, status: 'awaiting_approval', statusLabel: 'Awaiting approval', approvalId: 'apr_1', permissions: { canManage: true, canApprove: true } };
  await renderSkywriterPage({ path: '/skywriter/plans/swplan_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-plan-approve="swplan_1"]'));
  document.querySelector('[data-page-actions] [data-skywriter-plan-approve="swplan_1"]').click();
  const approvalModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => approvalModal.querySelector('select[name="action"]'));
  assert.equal(approvalModal.querySelector('select[name="action"]').value, 'approve');
  approvalModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => actions.some((entry) => entry.action === 'approval'));
  assert.equal(actions.find((entry) => entry.action === 'approval').payload.action, 'approve');

  // Read-only viewer projection hides mutation buttons.
  currentPlan = { ...currentPlan, status: 'running', statusLabel: 'Running', approvalId: '', permissions: { canManage: false, canApprove: false }, access: { read: true, manage: false, approve: false } };
  await renderSkywriterPage({ path: '/skywriter/plans/swplan_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-plan-detail="swplan_1"]'));
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-plan-pause]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-plan-cancel]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-plan-rollback]'), null);
});

test('Skywriter site cells page lists, creates, shows autonomy/relay state and performs lifecycle and snapshot actions', async () => {
  const createdCells = [];
  const cellActions = [];
  const snapshotCreates = [];
  const snapshotVerifies = [];
  let currentCell = {
    id: 'swcell_1', siteId: 'sws_1', siteName: 'Frankfurt DC 1', name: 'Primary cell', role: 'primary', roleLabel: 'Primary',
    status: 'pending', statusLabel: 'Pending', protocol: 'https_mtls', protocolLabel: 'HTTPS with mTLS', agentVersion: 'site-cell-2.1',
    apiVersion: 'v1', apiContractVersion: 'v1-2026.12', autonomyMode: 'full', autonomyModeLabel: 'Full', maxOfflineSeconds: 120,
    upstreamCellId: '', snapshotTargets: ['swcell_2'], allowedSharedScopes: ['site_metadata'], scopeLabels: ['Site metadata'],
    capabilities: ['plans', 'site_cells'], capabilityLabels: ['Plans', 'Site cells'], secretRefIds: ['swsec_1'],
    rotationSerial: 1, rotatedAt: '2026-12-27T10:00:00Z', lastHeartbeatAt: '2026-12-27T10:01:00Z',
    lastSnapshotId: '', lastSnapshotGeneration: 0, lastSnapshotDigest: '', lastSnapshot: null,
    lastLocalReconcileAt: '2026-12-27T10:00:50Z', bufferedEvents: 0, lastRelayStatus: 'clear', relayLagSeconds: 0,
    lastRelaySnapshotId: '', lastRelayGeneration: 0, lastRelayAcknowledgedAt: null, lastError: null,
    relayPath: ['swcell_1'], relayHops: 0, downstreamCellIds: ['swcell_2'],
    autonomy: { offlineSeconds: 20, heartbeatStale: false, autonomyActive: false, autonomyBlockedReason: 'not_enrolled', snapshotExpired: false, snapshotState: 'missing', canReconcileLocally: false },
    permissions: { canManage: true }, access: { read: true, manage: true },
    createdAt: '2026-12-27T10:00:00Z', updatedAt: '2026-12-27T10:01:00Z',
  };
  let snapshots = [{
    id: 'swssnap_1', siteId: 'sws_1', siteName: 'Frankfurt DC 1', generation: 1, digest: 'a'.repeat(64),
    status: 'active', statusLabel: 'Active', expired: false, issuedAt: '2026-12-27T10:00:00Z', validUntil: '2026-12-28T10:00:00Z',
    signingKeyId: 'mock-key-1', signingAlgorithm: 'mock-sha256', resourceCounts: { hosts: 1 },
  }];

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_site_cell' ? siteCellForm : (name === 'skywriter_site_snapshot' ? siteSnapshotForm : siteForm)),
    getSkywriterSite: async () => ({ ...baseSite(), operations: [], latestObservation: null }),
    listSkywriterSiteCells: async () => ({ items: [currentCell], total: 1, filters: {}, permissions: { canManageSiteCells: true } }),
    createSkywriterSiteCell: async (payload) => { createdCells.push(payload); return { id: 'swcell_new', ...payload, status: 'pending', role: 'primary' }; },
    getSkywriterSiteCell: async () => currentCell,
    updateSkywriterSiteCell: async (id, payload) => { cellActions.push({ action: 'update', id, payload }); currentCell = { ...currentCell, ...payload }; return currentCell; },
    enrollSkywriterSiteCell: async (id) => { cellActions.push({ action: 'enroll', id }); currentCell = { ...currentCell, status: 'enrolled', statusLabel: 'Enrolled', autonomy: { ...currentCell.autonomy, autonomyBlockedReason: 'online_no_autonomy' } }; return currentCell; },
    rotateSkywriterSiteCell: async (id) => { cellActions.push({ action: 'rotate', id }); currentCell = { ...currentCell, rotationSerial: 2, rotatedAt: '2026-12-27T10:05:00Z' }; return currentCell; },
    refreshSkywriterSiteCell: async (id) => { cellActions.push({ action: 'refresh', id }); currentCell = { ...currentCell, status: 'online', statusLabel: 'Online', lastHeartbeatAt: '2026-12-27T10:06:00Z', autonomy: { ...currentCell.autonomy, autonomyActive: false, autonomyBlockedReason: 'online_no_autonomy' } }; return currentCell; },
    syncSkywriterSiteCell: async (id, payload) => { cellActions.push({ action: 'sync', id, payload }); currentCell = { ...currentCell, lastSnapshotId: 'swssnap_1', lastSnapshotGeneration: 1, lastSnapshotDigest: 'a'.repeat(64), lastSnapshot: snapshots[0], autonomy: { ...currentCell.autonomy, autonomyBlockedReason: 'online_no_autonomy' } }; return currentCell; },
    heartbeatSkywriterSiteCell: async (id, payload) => {
      cellActions.push({ action: 'heartbeat', id, payload });
      currentCell = { ...currentCell, status: payload.status, statusLabel: payload.status === 'offline' ? 'Offline' : 'Online', lastHeartbeatAt: payload.observedAt, bufferedEvents: payload.bufferedEvents ?? 0, lastRelayStatus: payload.lastRelayStatus || '', autonomy: { ...currentCell.autonomy, autonomyActive: payload.status === 'offline', autonomyBlockedReason: payload.status === 'offline' ? '' : 'online_no_autonomy' } };
      return currentCell;
    },
    revokeSkywriterSiteCell: async (id) => { cellActions.push({ action: 'revoke', id }); currentCell = { ...currentCell, status: 'revoked', statusLabel: 'Revoked' }; return currentCell; },
    listSkywriterSiteSnapshots: async () => ({ items: snapshots, total: snapshots.length, siteId: 'sws_1', permissions: { canManage: true } }),
    createSkywriterSiteSnapshot: async (siteId, payload) => { snapshotCreates.push({ siteId, payload }); return { id: 'swssnap_2', siteId, generation: 2, digest: 'b'.repeat(64), status: 'active', validUntil: '2026-12-28T10:00:00Z', expired: false }; },
    verifySkywriterSiteSnapshot: async (siteId, snapshotId, payload) => { snapshotVerifies.push({ siteId, snapshotId, payload }); return { verified: true, snapshotId }; },
  });

  await renderSkywriterPage({ path: '/skywriter/site-cells', query: {}, isCurrent: () => true });
  const list = await waitFor(() => document.querySelector('[data-skywriter-site-cells]'));
  const row = list.querySelector('[data-skywriter-site-cell-row="swcell_1"]');
  assert.ok(row);
  assert.match(row.textContent, /Primary cell/);
  assert.match(row.textContent, /Pending/);
  assert.match(row.textContent, /Not enrolled/);

  // Create site-cell modal maps checkbox groups, numeric fields and topology fields to the API payload.
  document.querySelector('[data-page-actions] [data-skywriter-add-site-cell]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Leeds Site Cell';
  setField(modal, 'siteId', 'sws_1');
  modal.querySelector('select[name="role"]').value = 'relay';
  modal.querySelector('input[name="maxOfflineSeconds"]').value = '300';
  setField(modal, 'upstreamCellId', 'swcell_1');
  modal.querySelector('input[name="capabilities"][value="site_cells"]').checked = true;
  modal.querySelector('input[name="allowedSharedScopes"][value="hosts"]').checked = true;
  modal.querySelector('input[name="secretRefIds"][value="swsec_1"]').checked = true;
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdCells.length === 1);
  assert.equal(createdCells[0].name, 'Leeds Site Cell');
  assert.equal(createdCells[0].role, 'relay');
  assert.equal(createdCells[0].maxOfflineSeconds, 300);
  assert.equal(createdCells[0].upstreamCellId, 'swcell_1');
  assert.deepEqual(createdCells[0].capabilities, ['site_cells']);
  assert.deepEqual(createdCells[0].allowedSharedScopes, ['hosts']);
  assert.deepEqual(createdCells[0].secretRefIds, ['swsec_1']);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Detail page: enroll, rotate, refresh, sync, simulate offline/recovery and revoke.
  await renderSkywriterPage({ path: '/skywriter/site-cells/swcell_1', query: {}, isCurrent: () => true });
  let detail = await waitFor(() => document.querySelector('[data-skywriter-site-cell-detail="swcell_1"]'));
  assert.match(detail.querySelector('[data-skywriter-site-cell-summary]').textContent, /Primary cell/);
  assert.match(detail.querySelector('[data-skywriter-site-cell-summary]').textContent, /swsec_1/);
  assert.ok(detail.querySelector('[data-skywriter-site-cell-autonomy]'));
  assert.ok(detail.querySelector('[data-skywriter-site-cell-relay]'));
  assert.match(detail.querySelector('[data-skywriter-site-cell-snapshots]').textContent, /1/);
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="enroll"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'enroll'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="rotate"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="rotate"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'rotate'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="refresh"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="refresh"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'refresh'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="sync"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="sync"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'sync'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="heartbeat-offline"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="heartbeat-offline"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'heartbeat' && entry.payload.status === 'offline'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="heartbeat-online"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="heartbeat-online"]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'heartbeat' && entry.payload.status === 'online'));
  await waitFor(() => document.querySelector('[data-skywriter-verify-site-snapshot="swssnap_1"]'));
  document.querySelector('[data-skywriter-verify-site-snapshot="swssnap_1"]').click();
  await waitFor(() => snapshotVerifies.length === 1);
  assert.equal(snapshotVerifies[0].snapshotId, 'swssnap_1');
  await waitFor(() => document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="revoke"]'));
  document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="revoke"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => cellActions.some((entry) => entry.action === 'revoke'));

  // Site detail shows site-cell and snapshot sections and generates/verifies snapshots.
  await renderSkywriterPage({ path: '/skywriter/sites/sws_1', query: {}, isCurrent: () => true });
  const siteDetail = await waitFor(() => document.querySelector('[data-skywriter-site-detail="sws_1"]'));
  assert.ok(siteDetail.querySelector('[data-skywriter-site-cells-card] [data-skywriter-site-cell-row="swcell_1"]'));
  assert.ok(siteDetail.querySelector('[data-skywriter-site-snapshots-card] [data-skywriter-site-snapshot-row="swssnap_1"]'));
  siteDetail.querySelector('[data-skywriter-generate-site-snapshot="sws_1"]').click();
  const snapshotModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => snapshotModal.querySelector('input[name="validForSeconds"]'));
  snapshotModal.querySelector('input[name="generation"]').value = '2';
  snapshotModal.querySelector('input[name="validForSeconds"]').value = '3600';
  snapshotModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => snapshotCreates.length === 1);
  assert.equal(snapshotCreates[0].siteId, 'sws_1');
  assert.equal(snapshotCreates[0].payload.generation, 2);
  assert.equal(snapshotCreates[0].payload.validForSeconds, 3600);
  assert.equal(snapshotCreates[0].payload.signingAlgorithm, 'mock-sha256');

  // Viewer projection hides mutation actions.
  currentCell = { ...currentCell, permissions: { canManage: false }, access: { read: true, manage: false } };
  await renderSkywriterPage({ path: '/skywriter/site-cells/swcell_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-site-cell-detail="swcell_1"]'));
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="enroll"]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="rotate"]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-skywriter-site-cell-action="revoke"]'), null);
});

test('Skywriter control-plane HA status renders in overview/settings and settings actions refresh/failover through API', async () => {
  const refreshCalls = [];
  const failoverCalls = [];
  let controlPlane = {
    clusterId: 'skywriter-control', haMode: 'leader_standby', haModeLabel: 'Leader with standby',
    leaderNodeId: 'control-1', leaderEpoch: 3, fencingToken: 'swf_epoch_3',
    leaderState: 'leader', leaderStateLabel: 'Leader', quorumStatus: 'healthy',
    quorumSize: 2, healthyNodes: 2, readiness: 'ready', readinessLabel: 'Ready',
    fencingState: 'unfenced', fencingStateLabel: 'Unfenced', fenced: false,
    lastFailoverAt: '2026-12-27T10:00:00Z', lastHeartbeatAt: '2026-12-27T10:05:00Z',
    replicationLagSeconds: 5, readReplica: { replicationLagSeconds: 5, maxLagSeconds: 60, stale: false },
    writeBlocked: false, writeBlockReason: '',
    permissions: { canManage: true, canRefresh: true, canFailover: true, canFence: true, canUnfence: true },
  };

  stubDataSource({
    getSkywriterOverview: async () => baseOverview({ controlPlane }),
  });
  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const overview = await waitFor(() => document.querySelector('[data-skywriter-overview]'));
  const cpCard = overview.querySelector('[data-skywriter-control-plane-card]');
  assert.ok(cpCard, 'overview control-plane HA card renders');
  assert.match(cpCard.textContent, /Control-plane HA and fencing/);
  assert.match(cpCard.textContent, /Ready/);
  assert.match(cpCard.textContent, /Leader with standby/);
  assert.match(cpCard.textContent, /control-1/);
  assert.match(cpCard.textContent, /3/);
  assert.match(cpCard.textContent, /2 \/ 2/);
  assert.match(cpCard.textContent, /Unfenced/);

  stubDataSource({
    getSkywriterOverview: async () => baseOverview({
      controlPlane: {
        ...controlPlane, readiness: 'quorum_loss', readinessLabel: 'Quorum loss', quorumStatus: 'quorum_loss',
        writeBlocked: true, writeBlockReason: 'quorum_loss', readReplica: { replicationLagSeconds: 180, maxLagSeconds: 60, stale: true },
      },
    }),
  });
  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const degradedOverview = await waitFor(() => document.querySelector('[data-skywriter-overview]'));
  const degradedCard = degradedOverview.querySelector('[data-skywriter-control-plane-card]');
  assert.match(degradedCard.textContent, /Quorum loss/);
  assert.match(degradedCard.textContent, /Read replica stale/);
  assert.match(degradedCard.textContent, /Writes, leases and callbacks are blocked/);

  stubDataSource({
    getSkywriterSettings: async () => ({
      settings: {
        providerMode: 'local', baseUrl: '', allowedHosts: [], allowPrivateHosts: false, verifyTls: true,
        mtlsCertPath: '', mtlsKeyPath: '', caCertPath: '', timeoutSeconds: 10, maxResponseBytes: 1048576, retryCount: 2,
        haMode: 'leader_standby', failoverEndpoints: ['https://skywriter-standby.example'], readReplicaMaxLagSeconds: 60,
        billingMode: 'disabled', updatedAt: '2026-12-27T10:00:00Z', updatedByName: 'Dana Demo',
      },
      access: { read: true, manage: true }, permissions: { canManage: true },
      providerModes: [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }],
      haModes: [{ id: 'single', label: 'Single control node' }, { id: 'leader_standby', label: 'Leader with standby' }],
      billing: { mode: 'disabled', enabled: false, metrics: [] },
      provider: { mode: 'local', health: { status: 'ok', provider: 'local', version: 'stage2-local-mock', message: 'Local mock provider is ready.' } },
      controlPlane,
    }),
    listSkywriterSecretRefs: async () => ({ items: [], total: 0, permissions: { canManageSecrets: true } }),
    refreshSkywriterControlPlane: async (payload) => {
      refreshCalls.push(payload);
      controlPlane = { ...controlPlane, readiness: 'degraded', readinessLabel: 'Degraded', replicationLagSeconds: 120, readReplica: { replicationLagSeconds: 120, maxLagSeconds: 60, stale: true } };
      return controlPlane;
    },
    failoverSkywriterControlPlane: async (payload) => {
      failoverCalls.push(payload);
      controlPlane = { ...controlPlane, readiness: 'ready', readinessLabel: 'Ready', leaderEpoch: 4, leaderNodeId: 'control-2', fencingToken: 'swf_epoch_4', lastFailoverAt: '2026-12-27T10:10:00Z', readReplica: { replicationLagSeconds: 0, maxLagSeconds: 60, stale: false } };
      return controlPlane;
    },
  });
  await renderSkywriterSettingsPage();
  const settingsHost = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  const settingsCp = settingsHost.querySelector('[data-skywriter-settings-control-plane]');
  assert.ok(settingsCp, 'settings control-plane card renders');
  assert.match(settingsCp.textContent, /Control-plane readiness/);
  assert.match(settingsCp.textContent, /control-1/);
  assert.match(settingsCp.textContent, /Unfenced/);
  settingsCp.querySelector('[data-skywriter-control-plane-refresh]').click();
  await waitFor(() => refreshCalls.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-settings-control-plane]').textContent.includes('Degraded'));
  document.querySelector('[data-skywriter-settings-control-plane] [data-skywriter-control-plane-failover]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => failoverCalls.length === 1);
  const refreshed = await waitFor(() => document.querySelector('[data-skywriter-settings-control-plane]'));
  assert.match(refreshed.textContent, /control-2/);
  assert.match(refreshed.textContent, /4/);
});

test('Skywriter host maintenance, VM migration and cluster rebalance UI submit validated API payloads', async () => {
  const forms = Object.fromEntries(['skywriter_host_maintenance', 'skywriter_host_replace', 'skywriter_vm_migrate', 'skywriter_cluster_rebalance'].map((name) => [
    name, JSON.parse(fs.readFileSync(new URL(`../../config/forms/${name}.json`, import.meta.url), 'utf8')),
  ]));
  const calls = { drain: [], evacuate: [], resume: [], replace: [], rebalance: [], migrateVm: [], evacuateVm: [] };
  let host = {
    id: 'swh_1', name: 'Frankfurt KVM 01', hostname: 'kvm-01.example', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    clusterId: 'swc_1', clusterName: 'Cluster 1', cpuCores: 16, memoryGiB: 64,
    state: 'available', stateLabel: 'Available', observedState: 'available', observedStateLabel: 'Available',
    providerStatus: 'available', desiredGeneration: 2, observedGeneration: 2, lastObservedAt: '2026-12-27T10:00:00Z', lastError: null,
    drainState: 'none', drainStateLabel: 'None', maintenanceReason: '', maintenanceReasonLabel: '',
    maintenanceWindow: { mode: 'immediate', timezone: 'UTC' }, hostEpoch: 3, ciId: 'ast_host_1',
    fenced: false, availableTransitions: ['maintenance', 'retired'], hasDrift: false,
    permissions: { canDrain: true, canEvacuate: true, canResume: true, canReplace: true },
    access: { read: true, update: true, delete: true, manage: true, drain: true, evacuate: true, resume: true, replace: true },
    operations: [], observations: [],
  };
  const vm = {
    id: 'swvm_1', name: 'Web 01', siteId: 'sws_1', siteName: 'Frankfurt DC 1', clusterId: 'swc_1', hostId: 'swh_1', hostName: 'Frankfurt KVM 01',
    cpuCores: 2, memoryGiB: 4, disks: [{ sizeGiB: 20, storagePoolId: 'swsp_1', bus: 'virtio' }], nics: [],
    state: 'running', stateLabel: 'Running', observedState: 'running', observedStateLabel: 'Running',
    desiredGeneration: 2, observedGeneration: 2, hasDrift: false, migrationState: 'idle', migrationStateLabel: 'Idle',
    access: { update: true, delete: true, stop: true, restart: true, migrate: true, evacuate: true },
  };
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1', label: 'Frankfurt DC 1' }];
  store.state.meta.skywriterClusters = [{ id: 'swc_1', name: 'Cluster 1', siteId: 'sws_1', status: 'active' }];
  store.state.meta.skywriterHosts = [
    { id: 'swh_1', name: 'Frankfurt KVM 01', siteId: 'sws_1' },
    { id: 'swh_2', name: 'Frankfurt KVM 02', siteId: 'sws_1' },
  ];
  store.state.meta.skywriterHostImages = [];
  store.state.meta.skywriterHostConfigs = [];
  store.state.meta.skywriterDrainPolicies = [{ id: 'migrate_live', label: 'Live migrate' }, { id: 'migrate_cold', label: 'Cold migrate' }, { id: 'stop', label: 'Stop workloads' }, { id: 'leave', label: 'Leave running' }];
  store.state.meta.skywriterMaintenanceReasons = [{ id: 'maintenance', label: 'Maintenance' }, { id: 'replacement', label: 'Replacement' }, { id: 'rebalance', label: 'Rebalance' }];
  store.state.meta.skywriterMaintenanceWindowModes = [{ id: 'immediate', label: 'Immediate' }, { id: 'scheduled', label: 'Scheduled' }, { id: 'blackout', label: 'Blackout' }];
  store.state.meta.skywriterMigrationModes = [{ id: 'live', label: 'Live migration' }, { id: 'cold', label: 'Cold migration' }];
  store.state.meta.skywriterVmPools = [];
  store.state.meta.skywriterVmSpecs = [];
  store.state.meta.skywriterTemplates = [];
  store.state.meta.skywriterIsos = [];
  store.state.meta.skywriterConsoleSessions = [];

  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    getSkywriterHost: async () => host,
    listSkywriterHosts: async () => ({ items: [host], total: 1, permissions: { canManageHosts: true } }),
    listSkywriterClusters: async () => ({ items: [{ id: 'swc_1', name: 'Cluster 1', siteName: 'Frankfurt DC 1', siteId: 'sws_1', status: 'active', statusLabel: 'Active', hostCount: 2, access: { read: true, update: true, delete: true, manage: true, rebalance: true } }], total: 1, permissions: { canManageHosts: true } }),
    listSkywriterHostImages: async () => ({ items: [], total: 0 }),
    listSkywriterHostConfigs: async () => ({ items: [], total: 0 }),
    drainSkywriterHost: async (id, payload) => { calls.drain.push({ id, payload }); host = { ...host, state: 'maintenance', stateLabel: 'Maintenance', drainState: 'drained', drainStateLabel: 'Drained' }; return host; },
    evacuateSkywriterHost: async (id, payload) => { calls.evacuate.push({ id, payload }); host = { ...host, state: 'maintenance', stateLabel: 'Maintenance', drainState: 'evacuated', drainStateLabel: 'Evacuated' }; return host; },
    resumeSkywriterHost: async (id, payload) => { calls.resume.push({ id, payload }); host = { ...host, state: 'available', stateLabel: 'Available', drainState: 'none', drainStateLabel: 'None' }; return host; },
    replaceSkywriterHost: async (id, payload) => { calls.replace.push({ id, payload }); return { ...host, replacedByHostId: 'swh_2' }; },
    rebalanceSkywriterCluster: async (id, payload) => { calls.rebalance.push({ id, payload }); return { id, plan: { status: 'succeeded' } }; },
    listSkywriterVms: async () => ({ items: [vm], total: 1, permissions: { canManageVms: true, canUseConsole: true } }),
    listSkywriterVmPools: async () => ({ items: [], total: 0 }),
    listSkywriterVmSpecs: async () => ({ items: [], total: 0 }),
    listSkywriterTemplates: async () => ({ items: [], total: 0 }),
    listSkywriterIsos: async () => ({ items: [], total: 0 }),
    listSkywriterConsoleSessions: async () => ({ items: [], total: 0 }),
    migrateSkywriterVm: async (id, payload) => { calls.migrateVm.push({ id, payload }); vm.hostId = payload.targetHostId; vm.migrationState = 'migrated'; return { ...vm }; },
    evacuateSkywriterVm: async (id, payload) => { calls.evacuateVm.push({ id, payload }); vm.migrationState = 'migrated'; return { ...vm }; },
  });

  // Host detail renders maintenance/CMDB metadata and submits drain, evacuate, resume and replacement actions.
  await renderSkywriterPage({ path: '/skywriter/hosts/swh_1', query: {}, isCurrent: () => true });
  const detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"]'));
  const maintenance = detail.querySelector('[data-skywriter-host-maintenance]');
  assert.ok(maintenance, 'host maintenance card renders');
  assert.match(maintenance.textContent, /Maintenance, migration and replacement/);
  assert.match(maintenance.textContent, /ast_host_1/);
  assert.match(maintenance.textContent, /3/);
  assert.ok(maintenance.querySelector('[data-skywriter-drain-host="swh_1"]'));
  assert.ok(maintenance.querySelector('[data-skywriter-evacuate-host="swh_1"]'));
  assert.ok(maintenance.querySelector('[data-skywriter-replace-host="swh_1"]'));

  maintenance.querySelector('[data-skywriter-drain-host="swh_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="drainPolicy"]'));
  modal.querySelector('select[name="drainPolicy"]').value = 'migrate_live';
  modal.querySelector('select[name="reason"]').value = 'maintenance';
  modal.querySelector('select[name="windowMode"]').value = 'immediate';
  modal.querySelector('input[name="drainTimeoutSeconds"]').value = '420';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.drain.length === 1);
  assert.equal(calls.drain[0].id, 'swh_1');
  assert.equal(calls.drain[0].payload.drainPolicy, 'migrate_live');
  assert.equal(calls.drain[0].payload.reason, 'maintenance');
  assert.equal(calls.drain[0].payload.drainTimeoutSeconds, 420);
  assert.equal(calls.drain[0].payload.maintenanceWindow.mode, 'immediate');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Resume action appears in maintenance/drain state and calls the resume API.
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-resume-host="swh_1"]'));
  document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-resume-host="swh_1"]').click();
  await waitFor(() => calls.resume.length === 1);
  assert.equal(calls.resume[0].id, 'swh_1');
  assert.equal(calls.resume[0].payload.state, 'available');
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-drain-host="swh_1"]'));

  document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-evacuate-host="swh_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="drainPolicy"]'));
  modal.querySelector('select[name="drainPolicy"]').value = 'migrate_cold';
  modal.querySelector('select[name="reason"]').value = 'maintenance';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.evacuate.length === 1);
  assert.equal(calls.evacuate[0].id, 'swh_1');
  assert.equal(calls.evacuate[0].payload.drainPolicy, 'migrate_cold');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderSkywriterPage({ path: '/skywriter/hosts/swh_1', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-replace-host="swh_1"]'));
  document.querySelector('[data-skywriter-host-detail="swh_1"] [data-skywriter-replace-host="swh_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(modal, 'replacementHostId'));
  setField(modal, 'replacementHostId', 'swh_2');
  modal.querySelector('select[name="mode"]').value = 'cold';
  modal.querySelector('select[name="reason"]').value = 'replacement';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.replace.length === 1);
  assert.equal(calls.replace[0].id, 'swh_1');
  assert.equal(calls.replace[0].payload.replacementHostId, 'swh_2');
  assert.equal(calls.replace[0].payload.mode, 'cold');
  assert.equal(calls.replace[0].payload.reason, 'replacement');
  assert.equal(calls.replace[0].payload.maintenanceWindow.mode, 'immediate');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Cluster card rebalance opens the maintenance-style form and calls the rebalance API.
  await renderSkywriterPage({ path: '/skywriter/hosts', query: {}, isCurrent: () => true });
  const rebalanceButton = await waitFor(() => document.querySelector('[data-skywriter-rebalance-cluster="swc_1"]'));
  rebalanceButton.click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="mode"]'));
  modal.querySelector('select[name="mode"]').value = 'live';
  modal.querySelector('select[name="reason"]').value = 'rebalance';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.rebalance.length === 1);
  assert.equal(calls.rebalance[0].id, 'swc_1');
  assert.equal(calls.rebalance[0].payload.mode, 'live');
  assert.equal(calls.rebalance[0].payload.reason, 'rebalance');
  assert.equal(calls.rebalance[0].payload.maintenanceWindow.mode, 'immediate');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Virtual machines list renders placement/migration actions and submits migrate/evacuate payloads.
  await renderSkywriterPage({ path: '/skywriter/virtual-machines', query: {}, isCurrent: () => true });
  const vmPage = await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  assert.ok(vmPage.querySelector('[data-skywriter-vm-row="swvm_1"] [data-skywriter-vm-placement]'));
  vmPage.querySelector('[data-skywriter-vm-migrate="swvm_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(modal, 'targetHostId'));
  setField(modal, 'targetHostId', 'swh_2');
  modal.querySelector('select[name="mode"]').value = 'live';
  modal.querySelector('select[name="reason"]').value = 'maintenance';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.migrateVm.length === 1);
  assert.equal(calls.migrateVm[0].id, 'swvm_1');
  assert.equal(calls.migrateVm[0].payload.targetHostId, 'swh_2');
  assert.equal(calls.migrateVm[0].payload.mode, 'live');
  assert.equal(calls.migrateVm[0].payload.maintenanceWindow.mode, 'immediate');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-vm-evacuate="swvm_1"]'));
  document.querySelector('[data-skywriter-vm-evacuate="swvm_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="mode"]'));
  modal.querySelector('select[name="mode"]').value = 'cold';
  modal.querySelector('select[name="reason"]').value = 'maintenance';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.evacuateVm.length === 1);
  assert.equal(calls.evacuateVm[0].id, 'swvm_1');
  assert.equal(calls.evacuateVm[0].payload.mode, 'cold');
  assert.equal(calls.evacuateVm[0].payload.targetHostId, undefined);
});

test('Skywriter healing page renders policies/actions, kill switch, evaluate, policy modal and lifecycle actions', async () => {
  const form = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_healing_policy.json', import.meta.url), 'utf8'));
  const calls = { create: [], update: [], pause: [], resume: [], delete: [], evaluate: [], killSwitch: [], actions: [] };
  let policy = {
    id: 'swhp_1', name: 'Tenant VM healing', description: 'Restart crashed VMs.', scope: 'tenant', scopeLabel: 'Tenant', scopeId: '',
    mode: 'automatic', modeLabel: 'Automatic', enabled: true, paused: false, platformScoped: false,
    targetResourceTypes: ['virtual_machine'], targetResourceTypeLabels: ['Virtual machine'],
    rules: [{ trigger: 'vm_crashed', action: 'auto_restart', triggerLabel: 'VM crashed', actionLabel: 'Auto-restart VM' }],
    maxAttempts: 3, cooldownSeconds: 300, maxActionsPerWindow: 5, windowSeconds: 3600, maxResourcesPerAction: 5,
    maintenanceWindow: { mode: 'immediate', timezone: 'UTC' }, shadowMode: false, dryRun: false,
    escalationTargetType: '', escalationTargetId: '', createIncident: false,
  };
  let killSwitch = { enabled: false, reason: '', updatedAt: '' };
  store.state.meta.skywriterHealingScopes = [{ id: 'tenant', label: 'Tenant' }, { id: 'platform', label: 'Platform' }, { id: 'site', label: 'Site' }];
  store.state.meta.skywriterHealingResourceTypes = [{ id: 'virtual_machine', label: 'Virtual machine' }, { id: 'host', label: 'KVM host' }];
  store.state.meta.skywriterHealingTriggers = [{ id: 'vm_crashed', label: 'VM crashed' }, { id: 'host_offline', label: 'Host offline' }];
  store.state.meta.skywriterHealingActions = [{ id: 'auto_restart', label: 'Auto-restart VM' }, { id: 'notify', label: 'Notify' }];
  store.state.meta.skywriterHealingActionStatuses = [{ id: 'executed', label: 'Executed' }, { id: 'suppressed', label: 'Suppressed' }];
  store.state.meta.skywriterHealingEscalationTargets = [{ id: 'user', label: 'User' }];
  store.state.meta.skywriterSelfHealingModes = [{ id: 'observe', label: 'Observe' }, { id: 'automatic', label: 'Automatic' }, { id: 'shadow', label: 'Shadow' }];
  store.state.meta.skywriterMaintenanceWindowModes = [{ id: 'immediate', label: 'Immediate' }, { id: 'scheduled', label: 'Scheduled' }, { id: 'blackout', label: 'Blackout' }];

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_healing_policy' ? form : siteForm),
    listSkywriterHealingPolicies: async () => ({
      items: [policy], total: 1, killSwitch,
      permissions: { canManage: true, canEvaluate: true, canSetKillSwitch: true },
      options: { scopes: store.state.meta.skywriterHealingScopes, modes: store.state.meta.skywriterSelfHealingModes },
    }),
    listSkywriterHealingActions: async (params) => {
      calls.actions.push(params);
      return {
        items: [{
          id: 'swhealact_1', policyId: 'swhp_1', policyName: 'Tenant VM healing', resourceType: 'virtual_machine', resourceId: 'swvm_1', resourceName: 'Web 01',
          trigger: 'vm_crashed', triggerLabel: 'VM crashed', action: 'auto_restart', actionLabel: 'Auto-restart VM',
          status: 'executed', statusLabel: 'Executed', reason: 'action_executed', operationId: 'swop_1', createdAt: '2026-12-27T10:00:00Z',
        }], total: 1, killSwitch,
      };
    },
    evaluateSkywriterHealing: async (payload) => { calls.evaluate.push(payload); return { summary: { executed: 1, suppressed: 0, escalated: 0 }, actions: [] }; },
    createSkywriterHealingPolicy: async (payload) => { calls.create.push(payload); return { id: 'swhp_new', ...payload }; },
    updateSkywriterHealingPolicy: async (id, payload) => { calls.update.push({ id, payload }); policy = { ...policy, ...payload }; return policy; },
    pauseSkywriterHealingPolicy: async (id, payload) => { calls.pause.push({ id, payload }); policy = { ...policy, paused: true }; return policy; },
    resumeSkywriterHealingPolicy: async (id) => { calls.resume.push(id); policy = { ...policy, paused: false }; return policy; },
    deleteSkywriterHealingPolicy: async (id) => { calls.delete.push(id); return { id, deleted: true }; },
    setSkywriterHealingKillSwitch: async (payload) => { calls.killSwitch.push(payload); killSwitch = { enabled: payload.enabled, reason: payload.reason, updatedAt: '2026-12-27T10:05:00Z' }; return { killSwitch }; },
  });

  await renderSkywriterPage({ path: '/skywriter/healing', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-healing-page]'));
  assert.ok(page.querySelector('[data-skywriter-healing-policy-row="swhp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-healing-action-row="swhealact_1"]'));
  assert.match(page.querySelector('[data-skywriter-healing-kill-switch]').textContent, /Kill switch disabled/);
  assert.match(page.querySelector('[data-skywriter-healing-action-row="swhealact_1"]').textContent, /Executed/);

  document.querySelector('[data-skywriter-evaluate-healing]').click();
  await waitFor(() => calls.evaluate.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-healing-page]'));
  document.querySelector('[data-skywriter-healing-evaluate-policy="swhp_1"]').click();
  await waitFor(() => calls.evaluate.length === 2);

  // Create policy modal maps form fields to API payload.
  document.querySelector('[data-skywriter-create-healing-policy]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'New VM policy';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  modal.querySelector('select[name="mode"]').value = 'automatic';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].name, 'New VM policy');
  assert.equal(calls.create[0].scope, 'tenant');
  assert.equal(calls.create[0].mode, 'automatic');
  assert.deepEqual(calls.create[0].targetResourceTypes, ['virtual_machine']);
  assert.deepEqual(calls.create[0].rules, [{ trigger: 'vm_crashed', action: 'auto_restart' }]);
  assert.deepEqual(calls.create[0].maintenanceWindow, []);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Pause/resume/delete and kill switch controls.
  await waitFor(() => document.querySelector('[data-skywriter-pause-healing-policy="swhp_1"]'));
  document.querySelector('[data-skywriter-pause-healing-policy="swhp_1"]').click();
  await waitFor(() => calls.pause.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-resume-healing-policy="swhp_1"]'));
  document.querySelector('[data-skywriter-resume-healing-policy="swhp_1"]').click();
  await waitFor(() => calls.resume.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-pause-healing-policy="swhp_1"]'));

  document.querySelector('[data-skywriter-healing-kill-switch-toggle]').click();
  let confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.killSwitch.length === 1);
  assert.equal(calls.killSwitch[0].enabled, true);
  await waitFor(() => document.querySelector('[data-skywriter-healing-page]').textContent.includes('Kill switch enabled'));

  document.querySelector('[data-skywriter-healing-action-status-filter]').value = 'suppressed';
  document.querySelector('[data-skywriter-healing-action-status-filter]').dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => calls.actions.some((row) => row.status === 'suppressed'));

  document.querySelector('[data-skywriter-delete-healing-policy="swhp_1"]').click();
  confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.delete.length === 1);
  assert.equal(calls.delete[0], 'swhp_1');
});

test('Skywriter upgrades page lists rollouts, previews and creates image rollouts with form payload mapping', async () => {
  const imageForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_image_rollout.json', import.meta.url), 'utf8'));
  const calls = { list: [], preview: [], create: [], approve: [], pause: [], resume: [], abort: [], rollback: [], delete: [] };
  let rollout = {
    id: 'swro_1', name: 'Fleet image 2.0', sourceType: 'host_image', sourceId: 'swi_1', sourceName: 'Ubuntu host image',
    targetImageId: 'swi_1', targetImageName: 'Ubuntu host image', strategy: 'canary', strategyLabel: 'Canary',
    ordering: 'name', orderingLabel: 'Host name', drainPolicy: 'migrate_live', drainPolicyLabel: 'Live migrate',
    status: 'paused', pausedReason: 'batch_approval', scope: 'hosts', hostIds: ['swh_1', 'swh_2'], batchSize: 1, canaryCount: 1,
    maxConcurrent: 1, maxUnavailable: 1, currentBatch: 1, totalBatches: 2, successCount: 1, failedCount: 0, rolledBackCount: 0,
    hosts: [
      { hostId: 'swh_1', hostName: 'KVM host 1', batch: 0, status: 'healthy', attempts: 1, operationId: 'swop_1', error: '' },
      { hostId: 'swh_2', hostName: 'KVM host 2', batch: 1, status: 'pending', attempts: 0, operationId: '', error: '' },
    ],
    batches: [
      { index: 0, hostIds: ['swh_1'], status: 'succeeded', planId: 'swplan_1' },
      { index: 1, hostIds: ['swh_2'], status: 'pending', planId: '' },
    ],
    preflight: [
      { check: 'image', status: 'ok', message: 'Target image is active.' },
      { check: 'host_agent:swh_1', status: 'failed', message: 'Host agent too old.' },
    ],
    planId: 'swplan_1', createdAt: '2026-12-27T10:00:00Z', updatedAt: '2026-12-27T10:05:00Z',
    access: { read: true, create: true, update: true, pause: true, resume: true, abort: true, rollback: true, approve: true, delete: true },
    permissions: { canManage: true, canApprove: true },
  };
  store.state.meta.skywriterHostImages = [{ id: 'swi_1', name: 'Ubuntu host image' }];
  store.state.meta.skywriterHostConfigs = [{ id: 'swhc_1', name: 'Default host config' }];
  store.state.meta.skywriterRolloutScopes = [{ id: 'site', label: 'Site' }, { id: 'cluster', label: 'Cluster' }, { id: 'hosts', label: 'Selected hosts' }];
  store.state.meta.skywriterRolloutOrderings = [{ id: 'name', label: 'Host name' }, { id: 'least_used', label: 'Least loaded' }];
  store.state.meta.skywriterRolloutStatuses = [{ id: 'paused', label: 'Paused' }, { id: 'succeeded', label: 'Succeeded' }];
  store.state.meta.skywriterUpgradeStrategies = [{ id: 'rolling', label: 'Rolling' }, { id: 'canary', label: 'Canary' }, { id: 'manual_batches', label: 'Manual batches' }];
  store.state.meta.skywriterDrainPolicies = [{ id: 'migrate_live', label: 'Live migrate' }, { id: 'migrate_cold', label: 'Cold migrate' }];
  store.state.meta.skywriterMigrationModes = [{ id: 'live', label: 'Live migration' }, { id: 'cold', label: 'Cold migration' }];
  store.state.meta.skywriterMaintenanceWindowModes = [{ id: 'immediate', label: 'Immediate' }, { id: 'scheduled', label: 'Scheduled' }];
  store.state.meta.skywriterHostImageFormats = [{ id: 'qcow2', label: 'qcow2' }, { id: 'iso', label: 'ISO' }];

  stubDataSource({
    getForm: async (name) => (name === 'skywriter_image_rollout' ? imageForm : siteForm),
    listSkywriterRollouts: async (params) => {
      calls.list.push(params);
      return { items: [rollout], total: 1, filters: params, permissions: { canManage: true, canPause: true, canRollback: true, canApprove: true }, options: { strategies: store.state.meta.skywriterUpgradeStrategies } };
    },
    getSkywriterRollout: async (id) => ({ ...rollout, id }),
    previewSkywriterImageRollout: async (id, payload) => {
      calls.preview.push({ id, payload });
      return {
        preview: true, id: '', name: payload.name, sourceId: id, strategy: payload.strategy, status: 'planned',
        hostIds: ['swh_1', 'swh_2'], batches: [{ index: 0 }, { index: 1 }], requiresApproval: false,
        preflight: [{ check: 'image', status: 'ok', message: 'Target image is active.' }, { check: 'drain_capacity:swh_1', status: 'ok', message: 'Drain plan is feasible.' }],
      };
    },
    createSkywriterImageRollout: async (id, payload) => {
      calls.create.push({ id, payload });
      rollout = { ...rollout, ...payload, id: 'swro_2', sourceId: id, status: 'succeeded', pausedReason: '', currentBatch: 2, successCount: 2 };
      return rollout;
    },
    approveSkywriterRollout: async (id, payload) => { calls.approve.push({ id, payload }); rollout = { ...rollout, status: 'succeeded', pausedReason: '', currentBatch: 2, successCount: 2 }; return rollout; },
    pauseSkywriterRollout: async (id, payload) => { calls.pause.push({ id, payload }); rollout = { ...rollout, status: 'paused', pausedReason: payload.reason || 'paused_by_operator' }; return rollout; },
    resumeSkywriterRollout: async (id, payload) => { calls.resume.push({ id, payload }); rollout = { ...rollout, status: 'succeeded', pausedReason: '' }; return rollout; },
    abortSkywriterRollout: async (id, payload) => { calls.abort.push({ id, payload }); rollout = { ...rollout, status: 'aborted', error: payload.reason || 'Aborted' }; return rollout; },
    rollbackSkywriterRollout: async (id, payload) => { calls.rollback.push({ id, payload }); rollout = { ...rollout, status: 'rolled_back', rolledBackCount: 2 }; return rollout; },
    deleteSkywriterRollout: async (id) => { calls.delete.push(id); return { id, deleted: true }; },
  });

  await renderSkywriterPage({ path: '/skywriter/upgrades', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-upgrades-page]'));
  const row = page.querySelector('[data-skywriter-rollout-row="swro_1"]');
  assert.ok(row);
  assert.match(row.textContent, /Fleet image 2.0/);
  assert.match(row.textContent, /Awaiting batch approval/);
  assert.ok(row.querySelector('[data-skywriter-rollout-approve="swro_1"]'));

  // Preview inside create modal validates and maps fields without saving.
  document.querySelector('[data-skywriter-create-image-rollout]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(modal, 'imageId'));
  setField(modal, 'imageId', 'swi_1');
  modal.querySelector('input[name="name"]').value = 'Rolling image test';
  modal.querySelector('select[name="strategy"]').value = 'rolling';
  modal.querySelector('select[name="scope"]').value = 'hosts';
  modal.querySelector('select[name="windowMode"]').value = 'scheduled';
  const startAt = modal.querySelector('input[name="startAt"]');
  const endAt = modal.querySelector('input[name="endAt"]');
  startAt.value = '2030-01-01T00:00:00Z';
  endAt.value = '2030-01-01T01:00:00Z';
  modal.querySelector('button[data-skywriter-preview-rollout]').click();
  await waitFor(() => calls.preview.length === 1);
  assert.equal(calls.preview[0].id, 'swi_1');
  assert.equal(calls.preview[0].payload.name, 'Rolling image test');
  assert.equal(calls.preview[0].payload.scope, 'hosts');
  assert.equal(calls.preview[0].payload.maintenanceWindow.mode, 'scheduled');
  assert.equal(calls.preview[0].payload.maintenanceWindow.startAt, '2030-01-01T00:00:00Z');
  await waitFor(() => modal.querySelector('[data-skywriter-rollout-preview]'));
  assert.match(modal.querySelector('[data-skywriter-rollout-preview]').textContent, /2 target host/);
  assert.equal(calls.create.length, 0, 'preview does not create');

  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].id, 'swi_1');
  assert.equal(calls.create[0].payload.name, 'Rolling image test');
  assert.equal(calls.create[0].payload.batchSize, 1);
  assert.equal(calls.create[0].payload.drain, false);
  assert.deepEqual(calls.create[0].payload.maintenanceWindow, { mode: 'scheduled', startAt: '2030-01-01T00:00:00Z', endAt: '2030-01-01T01:00:00Z', timezone: 'UTC' });
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Skywriter rollout detail shows preflight, batches, hosts and binds approve/pause/resume/rollback/abort actions', async () => {
  const calls = { approve: [], pause: [], resume: [], rollback: [], abort: [] };
  let rollout = {
    id: 'swro_detail', name: 'Detail rollout', sourceType: 'host_config', sourceId: 'swhc_1', sourceName: 'Default host config',
    targetImageId: 'swi_1', targetImageName: 'Ubuntu host image', targetHostConfigId: 'swhc_1', targetHostConfigName: 'Default host config',
    strategy: 'rolling', strategyLabel: 'Rolling', ordering: 'least_used', orderingLabel: 'Least loaded',
    drain: true, drainPolicy: 'migrate_cold', drainPolicyLabel: 'Cold migrate', drainMode: 'cold',
    status: 'paused', pausedReason: 'batch_approval', scope: 'site', siteId: 'sws_1', siteName: 'Frankfurt DC 1', hostIds: ['swh_1', 'swh_2'],
    batchSize: 1, canaryCount: 1, maxConcurrent: 1, maxUnavailable: 1, failureThresholdCount: 1, failureThresholdPercent: 25, healthCheckGraceSeconds: 45,
    requireApproval: true, batchApproval: true, rollbackOnFailure: true, currentBatch: 1, totalBatches: 2, successCount: 1, failedCount: 0, rolledBackCount: 0,
    planId: 'swplan_9', currentPlanStatus: 'succeeded', currentPlanTypeLabel: 'Drain and migrate',
    hosts: [
      { hostId: 'swh_1', hostName: 'KVM host 1', batch: 0, status: 'healthy', attempts: 1, operationId: 'swop_1', operationType: 'host.upgrade', operationTypeLabel: 'Upgrade host', error: '' },
      { hostId: 'swh_2', hostName: 'KVM host 2', batch: 1, status: 'pending', attempts: 0, operationId: '', error: '' },
    ],
    batches: [{ index: 0, hostIds: ['swh_1'], hostNames: ['KVM host 1'], status: 'succeeded', planId: 'swplan_9', planTypeLabel: 'Drain and migrate' }, { index: 1, hostIds: ['swh_2'], hostNames: ['KVM host 2'], status: 'pending', planId: '' }],
    preflight: [
      { check: 'image', status: 'ok', message: 'Image qcow2 is active.' },
      { check: 'drain_capacity:swh_1', status: 'failed', message: 'No migration target for host 1.' },
    ],
    createdAt: '2026-12-27T10:00:00Z', startedAt: '2026-12-27T10:01:00Z', updatedAt: '2026-12-27T10:05:00Z', requestedByName: 'Dana Demo',
    access: { read: true, create: true, update: true, pause: true, resume: true, abort: true, rollback: true, approve: true, delete: true },
  };
  stubDataSource({
    getSkywriterRollout: async (id) => ({ ...rollout, id }),
    approveSkywriterRollout: async (id, payload) => { calls.approve.push({ id, payload }); rollout = { ...rollout, status: 'succeeded', pausedReason: '', currentBatch: 2, successCount: 2 }; return rollout; },
    pauseSkywriterRollout: async (id, payload) => { calls.pause.push({ id, payload }); rollout = { ...rollout, status: 'paused', pausedReason: payload.reason || 'paused_by_operator' }; return rollout; },
    resumeSkywriterRollout: async (id, payload) => { calls.resume.push({ id, payload }); rollout = { ...rollout, status: 'succeeded', pausedReason: '' }; return rollout; },
    rollbackSkywriterRollout: async (id, payload) => { calls.rollback.push({ id, payload }); rollout = { ...rollout, status: 'rolled_back', rolledBackCount: 2 }; return rollout; },
    abortSkywriterRollout: async (id, payload) => { calls.abort.push({ id, payload }); rollout = { ...rollout, status: 'aborted', error: payload.reason || 'Aborted' }; return rollout; },
  });

  await renderSkywriterPage({ path: '/skywriter/upgrades/swro_detail', query: {}, isCurrent: () => true });
  const detail = await waitFor(() => document.querySelector('[data-skywriter-rollout-detail="swro_detail"]'));
  assert.match(detail.querySelector('[data-skywriter-rollout-summary]').textContent, /Default host config/);
  assert.match(detail.querySelector('[data-skywriter-rollout-summary]').textContent, /Cold migrate \/ Cold migration/);
  assert.match(detail.querySelector('[data-skywriter-rollout-progress]').textContent, /Batch 1 of 2/);
  assert.match(detail.querySelector('[data-skywriter-rollout-preflight]').textContent, /No migration target for host 1/);
  assert.ok(detail.querySelector('[data-skywriter-rollout-preflight-check="drain_capacity:swh_1"]'));
  assert.ok(detail.querySelector('[data-skywriter-rollout-batch-row="1"]'));
  assert.match(detail.querySelector('[data-skywriter-rollout-batch-row="1"]').textContent, /KVM host 2/);
  assert.match(detail.querySelector('[data-skywriter-rollout-batch-row="0"]').textContent, /Drain and migrate/);
  assert.ok(detail.querySelector('[data-skywriter-rollout-host-row="swh_2"]'));
  assert.ok(detail.querySelector('[data-skywriter-rollout-host-row="swh_1"] a[href="#/skywriter/operations/swop_1"]'));
  assert.match(detail.querySelector('[data-skywriter-rollout-host-row="swh_1"]').textContent, /Upgrade host/);
  assert.match(detail.querySelector('[data-skywriter-rollout-summary]').textContent, /Frankfurt DC 1/);

  // Approve batch gate.
  document.querySelector('[data-skywriter-rollout-approve="swro_detail"]').click();
  await waitFor(() => calls.approve.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-rollout-summary]').textContent.includes('Succeeded'));

  // Rollback with confirmation, then handle succeeded/failed status and abort after pause.
  await waitFor(() => document.querySelector('[data-skywriter-rollout-rollback="swro_detail"]'));
  document.querySelector('[data-skywriter-rollout-rollback="swro_detail"]').click();
  let confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.rollback.length === 1);
  assert.equal(calls.rollback[0].id, 'swro_detail');
  await waitFor(() => document.querySelector('[data-skywriter-rollout-summary]').textContent.includes('Rolled back'));

  // Simulate a running rollout for pause + abort flow on the same detail route.
  rollout = { ...rollout, status: 'running', pausedReason: '', currentBatch: 0, successCount: 0 };
  await renderSkywriterPage({ path: '/skywriter/upgrades/swro_detail', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-rollout-pause="swro_detail"]'));
  document.querySelector('[data-skywriter-rollout-pause="swro_detail"]').click();
  await waitFor(() => calls.pause.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-rollout-resume="swro_detail"]'));
  document.querySelector('[data-skywriter-rollout-abort="swro_detail"]').click();
  confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.abort.length === 1);
  assert.equal(calls.abort[0].id, 'swro_detail');
});

test('Skywriter backups page renders policies, replication, restore points and handles run/sync/verify/create/delete actions', async () => {
  const backupForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_backup_policy.json', import.meta.url), 'utf8'));
  const calls = { create: [], update: [], remove: [], run: [], sync: [], verify: [], deleteReplication: [], deletePoint: [] };
  let backupPolicy = {
    id: 'swbp_1', name: 'Daily tenant backup', scope: 'tenant', scopeLabel: 'Tenant', scopeId: '', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    resourceTypes: ['virtual_machines', 'volumes'], resourceTypeLabels: ['Virtual machines', 'Volumes'], schedule: 'daily', scheduleLabel: 'Daily', retentionDays: 14,
    destinationProvider: 'local_mock', destinationProviderLabel: 'Local mock', destinationRef: 'bucket/demo', secretRefId: 'swsec_1', encryptionKeyRef: 'key-ref',
    immutable: true, offsite: true, active: true, lastRunAt: '2026-12-27T09:00:00Z', lastRunStatus: 'succeeded', lastRestorePointId: 'swrp_1',
    access: { read: true, create: true, update: true, delete: true, backup: true },
  };
  let replicationPolicy = {
    id: 'swrpl_1', name: 'Primary to secondary', scope: 'tenant', scopeLabel: 'Tenant', scopeId: '', sourceSiteId: 'sws_1', sourceSiteName: 'Frankfurt DC 1',
    targetSiteIds: ['sws_2'], targetSiteNames: ['Leeds DC 2'], resourceTypes: ['virtual_machines'], mode: 'async', modeLabel: 'Asynchronous',
    direction: 'one_way', directionLabel: 'One way', rpoSeconds: 900, batchSize: 10, maxConcurrent: 2, active: true,
    status: 'in_sync', statusLabel: 'In sync', lastSyncAt: '2026-12-27T09:05:00Z', lastLagSeconds: 0, lastRunStatus: 'succeeded',
    access: { read: true, create: true, update: true, delete: true, sync: true },
  };
  let restorePoint = {
    id: 'swrp_1', backupPolicyId: 'swbp_1', backupPolicyName: 'Daily tenant backup', scope: 'tenant', scopeId: '', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    provider: 'local', externalId: 'swrp_provider_1', manifestChecksum: 'a'.repeat(64), sizeBytes: 2048, manifest: { siteId: 'sws_1' },
    status: 'succeeded', statusLabel: 'Succeeded', verificationStatus: 'unverified', verificationStatusLabel: 'Unverified', verifiedAt: '',
    generatedAt: '2026-12-27T09:00:00Z', expiresAt: '2027-01-10T09:00:00Z', immutable: true, offsite: true, secretRefId: 'swsec_1', operationId: 'swop_1', error: '',
    expired: false, access: { read: true, verify: true, delete: true },
  };
  store.state.meta.skywriterBackupPolicyScopes = [{ id: 'platform', label: 'Platform' }, { id: 'site', label: 'Site' }, { id: 'tenant', label: 'Tenant' }, { id: 'project', label: 'Project' }];
  store.state.meta.skywriterBackupSchedules = [{ id: 'hourly', label: 'Hourly' }, { id: 'daily', label: 'Daily' }, { id: 'weekly', label: 'Weekly' }];
  store.state.meta.skywriterBackupDestinations = [{ id: 'local_mock', label: 'Local mock' }, { id: 'object_store', label: 'Object store' }];
  store.state.meta.skywriterBackupResourceTypes = [{ id: 'virtual_machines', label: 'Virtual machines' }, { id: 'volumes', label: 'Volumes' }];
  store.state.meta.skywriterReplicationModes = [{ id: 'async', label: 'Asynchronous' }, { id: 'snapshot', label: 'Snapshot replication' }];
  store.state.meta.skywriterReplicationDirections = [{ id: 'one_way', label: 'One way' }];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }, { id: 'sws_2', name: 'Leeds DC 2' }];
  store.state.meta.skywriterSecretRefs = [{ id: 'swsec_1', name: 'Backup key' }];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_backup_policy' ? backupForm : siteForm),
    listSkywriterBackupPolicies: async () => ({ items: [backupPolicy], total: 1, permissions: { canCreate: true, canManage: true, canBackup: true }, options: {} }),
    listSkywriterReplicationPolicies: async () => ({ items: [replicationPolicy], total: 1, permissions: { canCreate: true, canManage: true, canSync: true }, options: {} }),
    listSkywriterRestorePoints: async () => ({ items: [restorePoint], total: 1, permissions: { canVerify: true }, options: {} }),
    createSkywriterBackupPolicy: async (payload) => { calls.create.push(payload); backupPolicy = { ...backupPolicy, ...payload, id: 'swbp_2' }; return backupPolicy; },
    updateSkywriterBackupPolicy: async (id, payload) => { calls.update.push({ id, payload }); backupPolicy = { ...backupPolicy, ...payload }; return backupPolicy; },
    deleteSkywriterBackupPolicy: async (id) => { calls.remove.push(id); return { id, deleted: true }; },
    runSkywriterBackupPolicy: async (id, payload) => {
      calls.run.push({ id, payload });
      restorePoint = { ...restorePoint, id: 'swrp_2', verificationStatus: 'unverified', verificationStatusLabel: 'Unverified' };
      return { policy: { ...backupPolicy, lastRunStatus: 'succeeded', lastRestorePointId: 'swrp_2' }, run: { id: 'swrr_1', kind: 'backup', status: 'succeeded' }, restorePoint };
    },
    syncSkywriterReplicationPolicy: async (id, payload) => { calls.sync.push({ id, payload }); replicationPolicy = { ...replicationPolicy, status: 'in_sync', lastLagSeconds: 0 }; return { policy: replicationPolicy, run: { id: 'swrr_2', kind: 'replication', status: 'succeeded' } }; },
    verifySkywriterRestorePoint: async (id, payload) => { calls.verify.push({ id, payload }); restorePoint = { ...restorePoint, verificationStatus: 'verified', verificationStatusLabel: 'Verified', verifiedAt: '2026-12-27T10:00:00Z' }; return { restorePoint, run: { id: 'swrr_3', kind: 'verify', status: 'succeeded' } }; },
    deleteSkywriterReplicationPolicy: async (id) => { calls.deleteReplication.push(id); return { id, deleted: true }; },
    deleteSkywriterRestorePoint: async (id) => { calls.deletePoint.push(id); return { id, deleted: true }; },
  });

  await renderSkywriterPage({ path: '/skywriter/backups', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-backups-page]'));
  assert.ok(page.querySelector('[data-skywriter-backup-policy-row="swbp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-replication-policy-row="swrpl_1"]'));
  assert.ok(page.querySelector('[data-skywriter-restore-point-row="swrp_1"]'));
  assert.match(page.querySelector('[data-skywriter-backup-policy-row="swbp_1"]').textContent, /Daily tenant backup/);
  assert.match(page.querySelector('[data-skywriter-restore-point-row="swrp_1"]').textContent, /Unverified/);

  // Create backup policy modal.
  document.querySelector('[data-skywriter-create-backup-policy]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Weekly backup';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  setField(modal, 'siteId', 'sws_1');
  modal.querySelector('select[name="schedule"]').value = 'weekly';
  modal.querySelector('input[name="retentionDays"]').value = '30';
  modal.querySelector('select[name="destinationProvider"]').value = 'local_mock';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].name, 'Weekly backup');
  assert.equal(calls.create[0].scope, 'tenant');
  assert.equal(calls.create[0].siteId, 'sws_1');
  assert.equal(calls.create[0].schedule, 'weekly');
  assert.equal(calls.create[0].retentionDays, 30);
  assert.deepEqual(calls.create[0].resourceTypes, ['virtual_machines', 'volumes']);
  assert.equal(calls.create[0].immutable, true);
  assert.equal(calls.create[0].offsite, false);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Run backup, verify restore point, sync replication.
  await waitFor(() => document.querySelector('[data-skywriter-run-backup-policy="swbp_2"]'));
  document.querySelector('[data-skywriter-run-backup-policy="swbp_2"]').click();
  await waitFor(() => calls.run.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-sync-replication-policy="swrpl_1"]'));
  document.querySelector('[data-skywriter-sync-replication-policy="swrpl_1"]').click();
  await waitFor(() => calls.sync.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-verify-restore-point="swrp_2"]'));
  document.querySelector('[data-skywriter-verify-restore-point="swrp_2"]').click();
  await waitFor(() => calls.verify.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-restore-point-row="swrp_2"]').textContent.includes('Verified'));

  // Delete backup policy with confirm.
  document.querySelector('[data-skywriter-delete-backup-policy="swbp_2"]').click();
  let confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.remove.length === 1);
  assert.equal(calls.remove[0], 'swbp_2');
});

test('Skywriter recovery page renders plans/runs, creates plans and binds drill/approve/failover/failback/execute actions', async () => {
  const planForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_recovery_plan.json', import.meta.url), 'utf8'));
  const calls = { create: [], update: [], remove: [], drill: [], approve: [], failover: [], failback: [], execute: [] };
  let plan = {
    id: 'swrcp_1', name: 'Site failover plan', scope: 'site', scopeLabel: 'Site', scopeId: 'sws_1', planType: 'site_failover', planTypeLabel: 'Site failover',
    sourceSiteId: 'sws_1', sourceSiteName: 'Frankfurt DC 1', targetSiteId: 'sws_2', targetSiteName: 'Leeds DC 2',
    restorePointId: 'swrp_1', backupPolicyId: 'swbp_1', backupPolicyName: 'Daily tenant backup', replicationPolicyId: '',
    objectiveRpoSeconds: 900, objectiveRtoSeconds: 3600, preconditions: ['Verified restore point'], checks: [],
    status: 'ready', statusLabel: 'Ready', lastDrillRunId: 'swrr_3', lastDrillAt: '2026-12-27T10:00:00Z', lastDrillStatus: 'succeeded',
    lastRunId: '', lastRunAt: '', lastRunStatus: '', currentRunId: '', planId: '', approvalId: '',
    restorePoint: { id: 'swrp_1', status: 'succeeded', verificationStatus: 'verified', verificationStatusLabel: 'Verified', backupPolicyName: 'Daily tenant backup', generatedAt: '2026-12-27T09:00:00Z', expiresAt: '2027-01-10T09:00:00Z', manifestChecksum: 'a'.repeat(64) },
    access: { read: true, create: true, update: true, delete: true, manage: true, drill: true, failover: true, failback: true, execute: true, approve: false },
  };
  let systemPlan = {
    ...plan, id: 'swrcp_2', name: 'Tenant restore plan', scope: 'tenant', scopeLabel: 'Tenant', scopeId: '', planType: 'system_restore', planTypeLabel: 'Restore tenant resources',
    targetSiteId: '', targetSiteName: '', status: 'planned', statusLabel: 'Planned', lastDrillStatus: '',
  };
  store.state.meta.skywriterBackupPolicyScopes = [{ id: 'platform', label: 'Platform' }, { id: 'site', label: 'Site' }, { id: 'tenant', label: 'Tenant' }, { id: 'project', label: 'Project' }];
  store.state.meta.skywriterRecoveryPlanTypes = [{ id: 'site_failover', label: 'Site failover' }, { id: 'site_failback', label: 'Site failback' }, { id: 'system_restore', label: 'Restore tenant resources' }];
  store.state.meta.skywriterRecoveryRunStates = [{ id: 'succeeded', label: 'Succeeded' }, { id: 'failed', label: 'Failed' }, { id: 'awaiting_approval', label: 'Awaiting approval' }];
  store.state.meta.skywriterRecoveryRunKinds = [{ id: 'drill', label: 'Recovery drill' }, { id: 'failover', label: 'Site failover' }];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }, { id: 'sws_2', name: 'Leeds DC 2' }];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_recovery_plan' ? planForm : siteForm),
    listSkywriterRecoveryPlans: async () => {
      const items = [plan, systemPlan].map((row) => ({ ...row }));
      if (plan.lastRunStatus === 'awaiting_approval') items[0].access = { ...items[0].access, approve: true };
      return { items, total: items.length, permissions: { canCreate: true, canManage: true, canDrill: true, canFailover: true, canFailback: true, canExecute: true, canApprove: plan.lastRunStatus === 'awaiting_approval' }, options: {} };
    },
    listSkywriterRecoveryRuns: async () => ({
      items: [{ id: 'swrr_3', recoveryPlanId: 'swrcp_1', recoveryPlanName: 'Site failover plan', restorePointId: 'swrp_1', restorePointName: 'Daily tenant backup · 2026-12-27T09:00:00Z', kind: 'drill', kindLabel: 'Recovery drill', status: 'succeeded', statusLabel: 'Succeeded', objectiveRpoSeconds: 900, objectiveRtoSeconds: 3600, observedRpoSeconds: 0, observedRtoSeconds: 30, checks: ['checksum', 'manifest'], summary: 'Drill completed', planId: 'swplan_1', createdAt: '2026-12-27T10:00:00Z' }],
      total: 1, options: {},
    }),
    createSkywriterRecoveryPlan: async (payload) => { calls.create.push(payload); const created = { ...systemPlan, ...payload, id: 'swrcp_new', preconditions: payload.preconditions, checks: payload.checks }; return created; },
    deleteSkywriterRecoveryPlan: async (id) => { calls.remove.push(id); return { id, deleted: true }; },
    drillSkywriterRecoveryPlan: async (id, payload) => { calls.drill.push({ id, payload }); return { plan, run: { id: 'swrr_4', kind: 'drill', status: 'succeeded' } }; },
    failoverSkywriterRecoveryPlan: async (id, payload) => {
      calls.failover.push({ id, payload });
      plan = { ...plan, lastRunStatus: 'awaiting_approval', lastRunId: 'swrr_5', status: 'ready' };
      return { plan, run: { id: 'swrr_5', kind: 'failover', status: 'awaiting_approval' } };
    },
    approveSkywriterRecoveryPlan: async (id, payload) => {
      calls.approve.push({ id, payload });
      plan = { ...plan, status: 'failed_over', statusLabel: 'Failed over', lastRunStatus: 'succeeded', lastRunId: 'swrr_5' };
      return { plan, run: { id: 'swrr_5', kind: 'failover', status: 'succeeded' } };
    },
    failbackSkywriterRecoveryPlan: async (id, payload) => {
      calls.failback.push({ id, payload });
      plan = { ...plan, status: 'ready', statusLabel: 'Ready', lastRunStatus: 'succeeded', lastRunId: 'swrr_6' };
      return { plan, run: { id: 'swrr_6', kind: 'failback', status: 'succeeded' } };
    },
    executeSkywriterRecoveryPlan: async (id, payload) => { calls.execute.push({ id, payload }); systemPlan = { ...systemPlan, lastRunStatus: 'awaiting_approval' }; return { plan: systemPlan, run: { id: 'swrr_7', kind: 'restore', status: 'awaiting_approval' } }; },
  });

  await renderSkywriterPage({ path: '/skywriter/recovery', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-recovery-page]'));
  assert.ok(page.querySelector('[data-skywriter-recovery-plan-row="swrcp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-recovery-plan-row="swrcp_2"]'));
  assert.ok(page.querySelector('[data-skywriter-recovery-run-row="swrr_3"]'));
  assert.match(page.querySelector('[data-skywriter-recovery-plan-row="swrcp_1"]').textContent, /Site failover/);
  assert.match(page.querySelector('[data-skywriter-recovery-plan-row="swrcp_1"]').textContent, /Daily tenant backup/);
  assert.match(page.querySelector('[data-skywriter-recovery-run-row="swrr_3"]').textContent, /Drill completed/);
  assert.match(page.querySelector('[data-skywriter-recovery-run-row="swrr_3"]').textContent, /Daily tenant backup/);

  // Create recovery plan modal maps preconditions/checks lines.
  document.querySelector('[data-skywriter-create-recovery-plan]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'New restore plan';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  modal.querySelector('select[name="planType"]').value = 'system_restore';
  modal.querySelector('input[name="restorePointId"]').value = 'swrp_1';
  modal.querySelector('textarea[name="preconditions"]').value = 'Verified restore point\nQuiesced workload';
  modal.querySelector('textarea[name="checks"]').value = 'Checksum\nManifest';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].name, 'New restore plan');
  assert.equal(calls.create[0].planType, 'system_restore');
  assert.deepEqual(calls.create[0].preconditions, ['Verified restore point', 'Quiesced workload']);
  assert.deepEqual(calls.create[0].checks, ['Checksum', 'Manifest']);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Drill, failover (awaiting approval), approve, failback, execute restore.
  await waitFor(() => document.querySelector('[data-skywriter-drill-recovery-plan="swrcp_1"]'));
  document.querySelector('[data-skywriter-drill-recovery-plan="swrcp_1"]').click();
  await waitFor(() => calls.drill.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-failover-recovery-plan="swrcp_1"]'));
  document.querySelector('[data-skywriter-failover-recovery-plan="swrcp_1"]').click();
  let confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.failover.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-approve-recovery-plan="swrcp_1"]'));
  document.querySelector('[data-skywriter-approve-recovery-plan="swrcp_1"]').click();
  await waitFor(() => calls.approve.length === 1);
  assert.equal(calls.approve[0].payload.action, 'approve');
  await waitFor(() => document.querySelector('[data-skywriter-failback-recovery-plan="swrcp_1"]'));
  document.querySelector('[data-skywriter-failback-recovery-plan="swrcp_1"]').click();
  confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.failback.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-delete-recovery-plan="swrcp_2"]'));
  document.querySelector('[data-skywriter-delete-recovery-plan="swrcp_2"]').click();
  confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.remove.length === 1);
  assert.equal(calls.remove[0], 'swrcp_2');
  await waitFor(() => document.querySelector('[data-skywriter-execute-recovery-plan="swrcp_2"]'));
  document.querySelector('[data-skywriter-execute-recovery-plan="swrcp_2"]').click();
  confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.execute.length === 1);
});

test('Skywriter alerts page renders capacity health, filters and alert lifecycle, and creates/edits/deletes rules', async () => {
  const alertForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_alert_rule.json', import.meta.url), 'utf8'));
  const calls = { rules: [], alerts: [], create: [], update: [], remove: [], ack: [], suppress: [], resolve: [], evaluate: 0, scan: 0 };
  let rule = {
    id: 'swar_1', name: 'Host not ready', description: 'Critical host health', scope: 'platform', scopeLabel: 'Platform', scopeId: '', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    metric: 'host_not_ready', metricLabel: 'Host not ready', comparator: 'gte', comparatorLabel: 'Greater than or equal', threshold: 1, durationSeconds: 0,
    severity: 'critical', severityLabel: 'Critical', enabled: true, suppressDuringMaintenance: true, createIncident: true, createTask: false,
    notificationRoles: ['app:skywriter:tenant_operator'], access: { read: true, update: true, delete: true },
  };
  let alert = {
    id: 'swal_1', ruleId: 'swar_1', ruleName: 'Host not ready', scope: 'platform', scopeLabel: 'Platform', severity: 'critical', severityLabel: 'Critical',
    status: 'open', statusLabel: 'Open', metric: 'host_not_ready', metricLabel: 'Host not ready', comparator: 'gte', comparatorLabel: 'Greater than or equal',
    threshold: 1, value: 1, summary: 'KVM host 1: Host not ready 1 >= 1', resourceType: 'host', resourceId: 'swh_1', resourceName: 'KVM host 1',
    siteId: 'sws_1', siteName: 'Frankfurt DC 1', ciId: 'ci_host_1', serviceId: 'svc_compute', incidentId: 'tkt_alert_1', taskId: '', planId: '',
    firstSeen: '2026-12-27T10:00:00Z', lastSeen: '2026-12-27T10:05:00Z', access: { read: true, acknowledge: true, resolve: true, suppress: true },
  };
  const resolvedAlert = {
    ...alert, id: 'swal_2', status: 'resolved', statusLabel: 'Resolved', severity: 'warning', severityLabel: 'Warning', ruleName: 'Quota high',
    summary: 'Quota warning', resolutionReason: 'condition_cleared', access: { read: true, acknowledge: false, resolve: false, suppress: false }, incidentId: '',
  };
  store.state.meta.skywriterAlertScopes = [{ id: 'platform', label: 'Platform' }, { id: 'tenant', label: 'Tenant' }];
  store.state.meta.skywriterAlertComparators = [{ id: 'gte', label: 'Greater than or equal' }, { id: 'gt', label: 'Greater than' }];
  store.state.meta.skywriterAlertMetrics = [{ id: 'host_not_ready', label: 'Host not ready' }, { id: 'quota_usage_percent', label: 'Quota usage percent' }];
  store.state.meta.skywriterAlertStatuses = [{ id: 'open', label: 'Open' }, { id: 'acknowledged', label: 'Acknowledged' }, { id: 'resolved', label: 'Resolved' }];
  store.state.meta.skywriterAlertSeverities = [{ id: 'critical', label: 'Critical' }, { id: 'warning', label: 'Warning' }];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_alert_rule' ? alertForm : siteForm),
    listSkywriterAlertRules: async (params) => {
      calls.rules.push(params);
      return { items: [rule], total: 1, permissions: { canCreate: true, canManage: true, canEvaluate: true, canScan: true }, options: {} };
    },
    listSkywriterAlerts: async (params) => {
      calls.alerts.push(params);
      return { items: [alert, resolvedAlert], total: 2, permissions: { canAcknowledge: true, canResolve: true, canSuppress: true }, options: {} };
    },
    getSkywriterHealth: async () => ({
      status: 'warning',
      summary: { openCriticalAlerts: 1, warningsCount: 2 },
      alerts: { open: 1, acknowledged: 0, suppressed: 0, criticalOpen: 1 },
      warnings: ['Quota vCPU quota is exceeded.', 'Storage pool Pool A is near capacity.'],
      quotas: [{ id: 'swq_1', name: 'vCPU quota', resourceType: 'vcpu', currentUsage: 3, limitValue: 1, usagePercent: 300, nearLimit: false, exceeded: true }],
      storagePools: [{ id: 'swp_1', name: 'Pool A', capacityGiB: 10, allocatedGiB: 9, usagePercent: 90, nearLimit: true, exceeded: false }],
      hosts: [{ id: 'swh_1', name: 'KVM host 1', state: 'ready', cpuPercent: 25, memoryPercent: 50 }],
    }),
    createSkywriterAlertRule: async (payload) => {
      calls.create.push(payload);
      rule = { ...rule, ...payload, id: 'swar_2' };
      return rule;
    },
    updateSkywriterAlertRule: async (id, payload) => {
      calls.update.push({ id, payload });
      rule = { ...rule, ...payload, id };
      return rule;
    },
    deleteSkywriterAlertRule: async (id) => { calls.remove.push(id); return { id, deleted: true }; },
    acknowledgeSkywriterAlert: async (id, payload) => {
      calls.ack.push({ id, payload });
      alert = { ...alert, status: 'acknowledged', statusLabel: 'Acknowledged' };
      return alert;
    },
    suppressSkywriterAlert: async (id, payload) => {
      calls.suppress.push({ id, payload });
      alert = { ...alert, status: 'suppressed', statusLabel: 'Suppressed' };
      return alert;
    },
    resolveSkywriterAlert: async (id, payload) => {
      calls.resolve.push({ id, payload });
      alert = { ...alert, status: 'resolved', statusLabel: 'Resolved' };
      return alert;
    },
    evaluateSkywriterHealth: async (payload) => { calls.evaluate++; assert.deepEqual(payload, {}); return { opened: 1, updated: 2, resolved: 0 }; },
    scanSkywriterHealth: async (payload) => { calls.scan++; assert.deepEqual(payload, {}); return { queued: true, job: { id: 'job_1', type: 'skywriter_health_scan', status: 'queued' } }; },
  });

  await renderSkywriterPage({ path: '/skywriter/alerts', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-alerts-page]'));
  const health = page.querySelector('[data-skywriter-capacity-health]');
  assert.ok(health);
  assert.match(health.textContent, /Quota vCPU quota is exceeded/);
  assert.ok(health.querySelector('[data-skywriter-health-quota-row="swq_1"]'));
  assert.ok(health.querySelector('[data-skywriter-health-pool-row="swp_1"]'));
  assert.ok(health.querySelector('[data-skywriter-health-host-row="swh_1"]'));
  const alertRow = page.querySelector('[data-skywriter-alert-row="swal_1"]');
  assert.ok(alertRow);
  assert.match(alertRow.textContent, /Host not ready/);
  assert.match(alertRow.textContent, /tkt_alert_1/);
  assert.match(alertRow.textContent, /svc_compute/);
  assert.ok(alertRow.querySelector('[data-skywriter-ack-alert="swal_1"]'));
  assert.ok(alertRow.querySelector('[data-skywriter-suppress-alert="swal_1"]'));
  assert.ok(alertRow.querySelector('[data-skywriter-resolve-alert="swal_1"]'));
  const resolvedRow = page.querySelector('[data-skywriter-alert-row="swal_2"]');
  assert.ok(resolvedRow);
  assert.equal(resolvedRow.querySelector('[data-skywriter-resolve-alert]'), null, 'resolved alert hides lifecycle actions');
  const ruleRow = page.querySelector('[data-skywriter-alert-rule-row="swar_1"]');
  assert.ok(ruleRow);
  assert.match(ruleRow.textContent, /Critical/);
  assert.match(ruleRow.textContent, /app:skywriter:tenant_operator/);

  // Alert lifecycle actions reload and update rows.
  alertRow.querySelector('[data-skywriter-ack-alert="swal_1"]').click();
  await waitFor(() => calls.ack.length === 1);
  assert.equal(calls.ack[0].id, 'swal_1');
  await waitFor(() => !document.querySelector('[data-skywriter-alert-row="swal_1"] [data-skywriter-ack-alert]'));
  document.querySelector('[data-skywriter-alert-row="swal_1"] [data-skywriter-suppress-alert="swal_1"]').click();
  await waitFor(() => calls.suppress.length === 1);
  assert.equal(calls.suppress[0].payload.durationSeconds, 3600);
  await waitFor(() => document.querySelector('[data-skywriter-alert-row="swal_1"]').textContent.includes('Suppressed'));
  document.querySelector('[data-skywriter-alert-row="swal_1"] [data-skywriter-resolve-alert="swal_1"]').click();
  await waitFor(() => calls.resolve.length === 1);
  assert.equal(calls.resolve[0].payload.reason, 'Resolved from Alerts page');
  await waitFor(() => document.querySelector('[data-skywriter-alert-row="swal_1"]').textContent.includes('Resolved'));

  // Filters pass server-side params and clear resets them.
  const searchInput = document.querySelector('#skywriter-alert-search');
  const statusSelect = document.querySelector('#skywriter-alert-status-filter');
  const severitySelect = document.querySelector('#skywriter-alert-severity-filter');
  searchInput.value = 'host';
  statusSelect.value = 'open';
  severitySelect.value = 'critical';
  document.querySelector('[data-skywriter-alert-filter-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.alerts.some((params) => params.search === 'host' && params.status === 'open' && params.severity === 'critical'));
  document.querySelector('[data-skywriter-clear-alert-filters]').click();
  await waitFor(() => calls.alerts.some((params) => params.search === '' && params.status === '' && params.severity === ''));

  // Evaluate and queue scan actions.
  document.querySelector('[data-skywriter-evaluate-health]').click();
  await waitFor(() => calls.evaluate === 1);
  await waitFor(() => document.querySelector('[data-skywriter-evaluate-health]') && !document.querySelector('[data-skywriter-evaluate-health]').disabled);
  document.querySelector('[data-skywriter-scan-health]').click();
  await waitFor(() => calls.scan === 1);

  // Create rule modal maps fields and roles.
  document.querySelector('[data-skywriter-create-alert-rule]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Tenant quota alert';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  modal.querySelector('select[name="metric"]').value = 'quota_usage_percent';
  modal.querySelector('select[name="severity"]').value = 'warning';
  modal.querySelector('select[name="comparator"]').value = 'gte';
  modal.querySelector('input[name="threshold"]').value = '90';
  modal.querySelector('input[name="durationSeconds"]').value = '120';
  modal.querySelector('input[name="notificationRoles"]').value = 'app:skywriter:tenant_operator, app:skywriter:platform_admin';
  const createIncident = modal.querySelector('input[name="createIncident"]');
  if (createIncident) createIncident.checked = true;
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].name, 'Tenant quota alert');
  assert.equal(calls.create[0].scope, 'tenant');
  assert.equal(calls.create[0].metric, 'quota_usage_percent');
  assert.equal(calls.create[0].comparator, 'gte');
  assert.equal(calls.create[0].threshold, 90);
  assert.equal(calls.create[0].durationSeconds, 120);
  assert.deepEqual(calls.create[0].notificationRoles, ['app:skywriter:tenant_operator', 'app:skywriter:platform_admin']);
  assert.equal(calls.create[0].createIncident, true);
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-alert-rule-row="swar_2"]'));

  // Edit rule modal pre-fills and submits update.
  document.querySelector('[data-skywriter-edit-alert-rule="swar_2"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Tenant quota alert');
  modal.querySelector('input[name="threshold"]').value = '95';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.update.length === 1);
  assert.equal(calls.update[0].id, 'swar_2');
  assert.equal(calls.update[0].payload.threshold, 95);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete rule with confirmation.
  document.querySelector('[data-skywriter-delete-alert-rule="swar_2"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.remove.length === 1);
  assert.equal(calls.remove[0], 'swar_2');
});

test('Skywriter alerts page hides mutation controls for read-only viewers', async () => {
  stubDataSource({
    getForm: async () => siteForm,
    listSkywriterAlertRules: async () => ({
      items: [{
        id: 'swar_ro', name: 'Provider unhealthy', scope: 'tenant', scopeLabel: 'Tenant', metric: 'provider_unhealthy', metricLabel: 'Provider unhealthy',
        comparator: 'gte', comparatorLabel: 'Greater than or equal', threshold: 1, durationSeconds: 0, severity: 'warning', severityLabel: 'Warning',
        enabled: true, access: { read: true, update: false, delete: false },
      }],
      total: 1, permissions: { canCreate: false, canManage: false, canEvaluate: false, canScan: false }, options: {},
    }),
    listSkywriterAlerts: async () => ({
      items: [{
        id: 'swal_ro', ruleName: 'Provider unhealthy', status: 'open', statusLabel: 'Open', severity: 'warning', severityLabel: 'Warning',
        metric: 'provider_unhealthy', metricLabel: 'Provider unhealthy', summary: 'Provider unhealthy 1 >= 1',
        resourceType: 'provider', resourceId: 'provider', resourceName: 'Skywriter provider', value: 1, comparatorLabel: '>=', threshold: 1,
        firstSeen: '2026-12-27T10:00:00Z', lastSeen: '2026-12-27T10:00:00Z', access: { read: true, acknowledge: false, resolve: false, suppress: false },
      }],
      total: 1, permissions: { canAcknowledge: false, canResolve: false, canSuppress: false }, options: {},
    }),
    getSkywriterHealth: async () => ({ status: 'ok', summary: {}, alerts: { open: 1 }, warnings: [], quotas: [], storagePools: [], hosts: [] }),
  });

  await renderSkywriterPage({ path: '/skywriter/alerts', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-alerts-page]'));
  assert.ok(page.querySelector('[data-skywriter-alert-row="swal_ro"]'));
  assert.ok(page.querySelector('[data-skywriter-alert-rule-row="swar_ro"]'));
  assert.equal(page.querySelector('[data-skywriter-create-alert-rule]'), null);
  assert.equal(page.querySelector('[data-skywriter-evaluate-health]'), null);
  assert.equal(page.querySelector('[data-skywriter-scan-health]'), null);
  assert.equal(page.querySelector('[data-skywriter-edit-alert-rule]'), null);
  assert.equal(page.querySelector('[data-skywriter-delete-alert-rule]'), null);
  assert.equal(page.querySelector('[data-skywriter-ack-alert]'), null);
  assert.equal(page.querySelector('[data-skywriter-suppress-alert]'), null);
  assert.equal(page.querySelector('[data-skywriter-resolve-alert]'), null);
});

test('Skywriter alerts page shows capacity health, rules and alert lifecycle, and overview projects health summary', async () => {
  const ruleForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/skywriter_alert_rule.json', import.meta.url), 'utf8'));
  const calls = { create: [], update: [], remove: [], ack: [], resolve: [], suppress: [], evaluate: [], scan: [] };
  let rule = {
    id: 'swar_1', name: 'Host not ready', description: 'Critical host health', scope: 'platform', scopeLabel: 'Platform', scopeId: '', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    metric: 'host_not_ready', metricLabel: 'Host not ready', comparator: 'gte', comparatorLabel: 'Greater than or equal', threshold: 1, durationSeconds: 0,
    severity: 'critical', severityLabel: 'Critical', enabled: true, suppressDuringMaintenance: true, createIncident: true, createTask: true,
    notificationRoles: ['app:skywriter:tenant_operator'],
    access: { read: true, create: true, update: true, delete: true, manage: true },
  };
  let alert = {
    id: 'swal_1', ruleId: 'swar_1', ruleName: 'Host not ready', scope: 'platform', scopeLabel: 'Platform', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    resourceType: 'host', resourceId: 'swh_1', resourceName: 'KVM host 1', metric: 'host_not_ready', metricLabel: 'Host not ready',
    value: 1, threshold: 1, comparator: 'gte', comparatorLabel: 'Greater than or equal', severity: 'critical', severityLabel: 'Critical',
    status: 'open', statusLabel: 'Open', summary: 'KVM host 1: Host not ready 1 >= 1', details: {}, firstSeen: '2026-12-27T10:00:00Z', lastSeen: '2026-12-27T10:05:00Z',
    openedAt: '2026-12-27T10:00:00Z', acknowledgedAt: '', acknowledgedBy: '', resolvedAt: '', resolutionReason: '', suppressedUntil: '', suppressionReason: '',
    incidentId: 'tkt_inc_1', taskId: 'tsk_1', planId: 'swplan_1', ciId: 'ast_ci_1', serviceId: 'svc_demo', access: { read: true, acknowledge: true, resolve: true, suppress: true },
  };
  let secondAlert = {
    ...alert, id: 'swal_2', ruleId: 'swar_2', ruleName: 'VM failed', resourceType: 'virtual_machine', resourceId: 'swvm_1', resourceName: 'Web 01',
    severity: 'warning', severityLabel: 'Warning', status: 'acknowledged', statusLabel: 'Acknowledged', summary: 'Web 01: VM failed 1 >= 1', incidentId: '', taskId: '', planId: '',
    access: { read: true, acknowledge: false, resolve: true, suppress: true },
  };
  const health = {
    status: 'critical',
    summary: { alerts: { open: 1, acknowledged: 1, suppressed: 0, pending: 0, resolved: 0, criticalOpen: 1, total: 2 }, warningsCount: 2, openCriticalAlerts: 1, failedBackups: 0, replicationBreaches: 1, expiringRestorePoints: 1, expiredRestorePoints: 0 },
    alerts: { open: 1, acknowledged: 1, suppressed: 0, pending: 0, resolved: 0, criticalOpen: 1, total: 2 },
    warnings: ['Quota Obs vCPU Quota is exceeded.', 'Replication policy Obs replication exceeds its RPO.'],
    quotas: [{ id: 'swquo_1', name: 'Obs vCPU Quota', resourceType: 'vcpu', limitValue: 1, currentUsage: 2, remaining: 0, usagePercent: 200, nearLimit: false, exceeded: true, siteId: 'sws_1' }],
    storagePools: [{ id: 'swsp_1', name: 'Obs Pool', capacityGiB: 10, allocatedGiB: 9, usagePercent: 90, nearLimit: true, exceeded: false, status: 'active' }],
    hosts: [{ id: 'swh_1', name: 'KVM host 1', siteId: 'sws_1', state: 'available', cpuCores: 4, memoryGiB: 16, allocatedVcpus: 4, allocatedMemoryGiB: 12, cpuPercent: 100, memoryPercent: 75, nearLimit: true }],
    replication: [{ id: 'swrpl_1', name: 'Obs replication', status: 'lagging', rpoSeconds: 600, lastLagSeconds: 1200, rpoBreached: true, lastSyncAt: '' }],
    permissions: { canEvaluate: true, canScan: true, canCreate: true, canManage: true, canAcknowledge: true, canResolve: true, canSuppress: true },
  };
  store.state.meta.skywriterAlertScopes = [{ id: 'platform', label: 'Platform' }, { id: 'site', label: 'Site' }, { id: 'tenant', label: 'Tenant' }, { id: 'project', label: 'Project' }];
  store.state.meta.skywriterAlertComparators = [{ id: 'gt', label: 'Greater than' }, { id: 'gte', label: 'Greater than or equal' }, { id: 'lt', label: 'Less than' }];
  store.state.meta.skywriterAlertMetrics = [{ id: 'host_not_ready', label: 'Host not ready' }, { id: 'vm_failed', label: 'Virtual machine failed' }];
  store.state.meta.skywriterAlertStatuses = [{ id: 'open', label: 'Open' }, { id: 'acknowledged', label: 'Acknowledged' }, { id: 'resolved', label: 'Resolved' }, { id: 'suppressed', label: 'Suppressed' }];
  store.state.meta.skywriterAlertSeverities = [{ id: 'info', label: 'Info' }, { id: 'warning', label: 'Warning' }, { id: 'critical', label: 'Critical' }];
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_alert_rule' ? ruleForm : siteForm),
    listSkywriterAlertRules: async () => ({ items: [rule], total: 1, permissions: { canCreate: true, canManage: true, canEvaluate: true, canScan: true }, options: {} }),
    listSkywriterAlerts: async (params) => {
      calls.filter = params;
      const items = [alert, secondAlert].map((row) => ({ ...row }));
      const filtered = items.filter((row) => (!params?.status || row.status === params.status) && (!params?.severity || row.severity === params.severity));
      return { items: filtered, total: filtered.length, permissions: { canAcknowledge: true, canResolve: true, canSuppress: true }, options: {} };
    },
    getSkywriterHealth: async () => health,
    evaluateSkywriterHealth: async (payload) => { calls.evaluate.push(payload); return { opened: 1, updated: 2, resolved: 0, health }; },
    scanSkywriterHealth: async (payload) => { calls.scan.push(payload); return { queued: true, job: { id: 'job_1', type: 'skywriter_health_scan', status: 'queued' } }; },
    createSkywriterAlertRule: async (payload) => { calls.create.push(payload); rule = { ...rule, ...payload, id: 'swar_new' }; return rule; },
    updateSkywriterAlertRule: async (id, payload) => { calls.update.push({ id, payload }); rule = { ...rule, ...payload }; return rule; },
    deleteSkywriterAlertRule: async (id) => { calls.remove.push(id); return { id, deleted: true }; },
    acknowledgeSkywriterAlert: async (id, payload) => { calls.ack.push({ id, payload }); alert = { ...alert, status: 'acknowledged', statusLabel: 'Acknowledged' }; return alert; },
    resolveSkywriterAlert: async (id, payload) => { calls.resolve.push({ id, payload }); alert = { ...alert, status: 'resolved', statusLabel: 'Resolved', resolutionReason: payload.reason }; return alert; },
    suppressSkywriterAlert: async (id, payload) => { calls.suppress.push({ id, payload }); alert = { ...alert, status: 'suppressed', statusLabel: 'Suppressed', suppressedUntil: '2026-12-27T12:00:00Z' }; return alert; },
    getSkywriterOverview: async () => baseOverview({ observability: { status: 'critical', summary: { warningsCount: 1 }, alerts: { open: 2, acknowledged: 1, suppressed: 0, criticalOpen: 1 }, warnings: ['Quota Obs vCPU Quota is exceeded.'] } }),
  });

  await renderSkywriterPage({ path: '/skywriter/alerts', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-alerts-page]'));
  assert.ok(page.querySelector('[data-skywriter-capacity-health]'));
  assert.match(page.querySelector('[data-skywriter-capacity-health]').textContent, /Quota Obs vCPU Quota is exceeded/);
  assert.ok(page.querySelector('[data-skywriter-health-quota-row="swquo_1"]'));
  assert.ok(page.querySelector('[data-skywriter-health-pool-row="swsp_1"]'));
  assert.ok(page.querySelector('[data-skywriter-health-host-row="swh_1"]'));
  assert.ok(page.querySelector('[data-skywriter-alert-row="swal_1"]'));
  assert.match(page.querySelector('[data-skywriter-alert-row="swal_1"]').textContent, /Incident tkt_inc_1/);
  assert.match(page.querySelector('[data-skywriter-alert-row="swal_1"]').textContent, /CI ast_ci_1/);
  assert.ok(page.querySelector('[data-skywriter-alert-rule-row="swar_1"]'));

  // Alert lifecycle actions.
  document.querySelector('[data-skywriter-ack-alert="swal_1"]').click();
  await waitFor(() => calls.ack.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-alert-row="swal_1"]').dataset.skywriterAlertStatus === 'acknowledged');
  await waitFor(() => document.querySelector('[data-skywriter-suppress-alert="swal_1"]'));
  document.querySelector('[data-skywriter-suppress-alert="swal_1"]').click();
  await waitFor(() => calls.suppress.length === 1);
  assert.equal(calls.suppress[0].payload.durationSeconds, 3600);
  await waitFor(() => document.querySelector('[data-skywriter-alert-row="swal_1"]').dataset.skywriterAlertStatus === 'suppressed');
  await waitFor(() => document.querySelector('[data-skywriter-resolve-alert="swal_1"]'));
  document.querySelector('[data-skywriter-resolve-alert="swal_1"]').click();
  await waitFor(() => calls.resolve.length === 1);
  assert.equal(calls.resolve[0].payload.reason, 'Resolved from Alerts page');

  // Evaluate, scan and filters.
  document.querySelector('[data-skywriter-evaluate-health]').click();
  await waitFor(() => calls.evaluate.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-scan-health]'));
  document.querySelector('[data-skywriter-scan-health]').click();
  await waitFor(() => calls.scan.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-alert-filter-form]'));
  const filterForm = document.querySelector('[data-skywriter-alert-filter-form]');
  filterForm.querySelector('select[name="status"]').value = 'acknowledged';
  filterForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.filter?.status === 'acknowledged');

  // Create alert rule modal maps payload.
  document.querySelector('[data-skywriter-create-alert-rule]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'VM failed rule';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  modal.querySelector('select[name="metric"]').value = 'vm_failed';
  modal.querySelector('select[name="severity"]').value = 'warning';
  modal.querySelector('select[name="comparator"]').value = 'gte';
  modal.querySelector('input[name="threshold"]').value = '1';
  modal.querySelector('input[name="durationSeconds"]').value = '30';
  modal.querySelector('input[name="notificationRoles"]').value = 'app:skywriter:tenant_operator, app:skywriter:viewer';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].name, 'VM failed rule');
  assert.equal(calls.create[0].metric, 'vm_failed');
  assert.equal(calls.create[0].threshold, 1);
  assert.equal(calls.create[0].durationSeconds, 30);
  assert.deepEqual(calls.create[0].notificationRoles, ['app:skywriter:tenant_operator', 'app:skywriter:viewer']);
  assert.equal(calls.create[0].suppressDuringMaintenance, true);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete rule with confirm.
  await waitFor(() => document.querySelector('[data-skywriter-delete-alert-rule="swar_new"]'));
  document.querySelector('[data-skywriter-delete-alert-rule="swar_new"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show'));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.remove.length === 1);
  assert.equal(calls.remove[0], 'swar_new');

  // Overview health/alert card uses overview observability summary.
  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const overview = await waitFor(() => document.querySelector('[data-skywriter-overview]'));
  assert.ok(overview.querySelector('[data-skywriter-overview-observability]'));
  assert.match(overview.querySelector('[data-skywriter-overview-observability]').textContent, /Quota Obs vCPU Quota is exceeded/);
});


test('Skywriter production security UI manages enrollments, identity credentials, console signing key and readiness/deployment gates', async () => {
  const calls = { create: [], claim: [], rotateEnrollment: [], revokeEnrollment: [], deleteEnrollment: [], rotateCell: [], revokeHost: [], rotateConsole: [], revokeConsole: [], save: [] };
  let canManage = true;
  let enrollments = [{
    id: 'swenr_1', siteId: 'sws_1', siteName: 'Frankfurt DC 1', targetType: 'site_cell', targetTypeLabel: 'Site cell',
    targetId: 'swcell_1', targetName: 'Primary cell', status: 'issued', statusLabel: 'Issued', tokenPrefix: 'swjoin_',
    expiresAt: '2026-12-27T12:00:00Z', uses: 0, maxUses: 1, access: { read: true },
  }];
  let credentials = [{
    id: 'swcred_cell', targetType: 'site_cell', targetTypeLabel: 'Site cell', targetId: 'swcell_1', targetName: 'Primary cell', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    status: 'active', statusLabel: 'Active', certificateSerial: '01ABCDEF0123', fingerprintSha256: 'a'.repeat(64), rotationSerial: 2,
    lastRotatedAt: '2026-12-26T10:00:00Z', secretRefId: 'swsec_1', keyRef: 'cell-key', keyId: '', keyVersion: 0,
  }, {
    id: 'swcred_host', targetType: 'host_agent', targetTypeLabel: 'Host agent', targetId: 'swh_1', targetName: 'KVM host 1', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    status: 'active', statusLabel: 'Active', certificateSerial: '01HOST', fingerprintSha256: 'b'.repeat(64), rotationSerial: 1,
    lastRotatedAt: '2026-12-26T10:00:00Z', secretRefId: 'swsec_1', keyRef: 'host-key', keyId: '', keyVersion: 0,
  }];
  let consoleKey = {
    active: true, credential: {
      id: 'swcred_console', targetType: 'console_gateway', targetTypeLabel: 'Console gateway', targetId: 'console_gateway', status: 'active', statusLabel: 'Active',
      fingerprintSha256: 'c'.repeat(64), secretRefId: 'swsec_1', keyRef: 'console-key', keyId: 'csk_console_1', keyVersion: 2,
      rotationSerial: 2, lastRotatedAt: '2026-12-26T10:00:00Z', expiresAt: '2027-01-25T10:00:00Z',
    },
    permissions: { canRotate: true, canRevoke: true },
  };
  let settingsData = () => ({
    settings: {
      providerMode: 'http', baseUrl: 'https://skywriter.example', allowedHosts: ['skywriter.example'], verifyTls: true,
      mtlsCertPath: '/run/secrets/skywriter-client.crt', mtlsKeyPath: '/run/secrets/skywriter-client.key', timeoutSeconds: 10,
      maxResponseBytes: 1048576, retryCount: 2, haMode: 'single', failoverEndpoints: [], readReplicaMaxLagSeconds: 60,
      billingMode: 'disabled', deploymentMode: 'development', productionAckAuthHardening: false, productionAckProviderHardening: false, updatedAt: null,
    },
    access: { read: true, manage: canManage }, permissions: { canManage },
    providerModes: [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }],
    haModes: [{ id: 'single', label: 'Single control node' }],
    deploymentModes: [{ id: 'development', label: 'Development' }, { id: 'production', label: 'Production' }],
    billing: { mode: 'disabled', enabled: false, metrics: [] },
    provider: { mode: 'http', health: { status: 'ok', provider: 'http', version: 'control-1.0', message: 'Remote provider ready.' } },
  });
  const forms = {
    skywriter_settings: settingsForm, skywriter_secret_ref: secretRefForm,
    skywriter_enrollment: enrollmentForm, skywriter_enrollment_claim: enrollmentClaimForm,
    skywriter_identity_rotate: identityRotateForm, skywriter_console_signing_key: consoleKeyForm,
  };
  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    getSkywriterSettings: async () => settingsData(),
    saveSkywriterSettings: async (payload) => { calls.save.push(payload); const prev = settingsData(); settingsData = () => ({ ...prev, access: { read: true, manage: canManage }, permissions: { canManage }, settings: { ...prev.settings, ...payload } }); return settingsData(); },
    listSkywriterSecretRefs: async () => ({ items: [{ id: 'swsec_1', name: 'Console signing ref', provider: 'openbao', purpose: 'console_signing', scope: 'platform', active: true, resolutionStatus: 'resolved', redactedFields: [], path: 'skywriter/platform/console', key: 'locator' }], total: 1, permissions: { canManageSecrets: canManage } }),
    listSkywriterEnrollments: async () => ({ items: enrollments, total: enrollments.length, permissions: { canIssue: canManage, canClaim: canManage, canRotate: canManage, canRevoke: canManage, canDelete: canManage } }),
    createSkywriterEnrollment: async (payload) => {
      calls.create.push(payload);
      const row = { id: 'swenr_new', siteId: payload.siteId, siteName: 'Frankfurt DC 1', targetType: payload.targetType, targetTypeLabel: 'Site cell', targetId: payload.targetId, targetName: 'Primary cell', status: 'issued', statusLabel: 'Issued', tokenPrefix: 'swjoin_', expiresAt: '2026-12-27T12:00:00Z', uses: 0, maxUses: 1 };
      enrollments = [...enrollments, row];
      return { enrollment: row, token: 'swjoin_created_secret', tokenReturnedOnce: true };
    },
    claimSkywriterEnrollment: async (payload) => { calls.claim.push(payload); enrollments = enrollments.map((row) => row.id === 'swenr_1' ? { ...row, status: 'claimed', statusLabel: 'Claimed', uses: 1 } : row); return { enrollment: { ...enrollments[0] } }; },
    rotateSkywriterEnrollment: async (id, payload) => { calls.rotateEnrollment.push({ id, payload }); return { enrollment: { ...enrollments[0], status: 'issued', statusLabel: 'Issued' }, token: 'swjoin_rotated_secret', tokenReturnedOnce: true }; },
    revokeSkywriterEnrollment: async (id, payload) => { calls.revokeEnrollment.push({ id, payload }); enrollments = enrollments.map((row) => row.id === id ? { ...row, status: 'revoked', statusLabel: 'Revoked' } : row); return { id, status: 'revoked' }; },
    deleteSkywriterEnrollment: async (id) => { calls.deleteEnrollment.push(id); enrollments = enrollments.filter((row) => row.id !== id); return { id, deleted: true }; },
    listSkywriterIdentityCredentials: async () => ({ items: credentials, total: credentials.length, permissions: { canRotate: canManage, canRevoke: canManage } }),
    rotateSkywriterSiteCellCredential: async (id, payload) => { calls.rotateCell.push({ id, payload }); return { credential: { ...credentials[0] } }; },
    revokeSkywriterHostCredential: async (id, payload) => { calls.revokeHost.push({ id, payload }); return { host: { id, fenced: true } }; },
    getSkywriterConsoleSigningKey: async () => ({ ...consoleKey, permissions: { canRotate: canManage, canRevoke: canManage } }),
    rotateSkywriterConsoleSigningKey: async (payload) => { calls.rotateConsole.push(payload); consoleKey = { ...consoleKey, credential: { ...consoleKey.credential, keyId: 'csk_console_2', keyVersion: 3, rotationSerial: 3 } }; return consoleKey; },
    revokeSkywriterConsoleSigningKey: async (payload) => { calls.revokeConsole.push(payload); return { active: false, credential: { ...consoleKey.credential, status: 'revoked', statusLabel: 'Revoked' } }; },
    getSkywriterProductionReadiness: async () => ({
      mode: 'development', production: false, enforced: false, ready: false,
      checks: [
        { id: 'provider_mode', label: 'Provider mode is remote HTTP', ok: true, status: 'ok', message: 'Provider mode is remote HTTP.' },
        { id: 'operator_acknowledgement', label: 'Auth hardening #13 and provider hardening #69 acknowledgements are set', ok: false, status: 'failed', message: 'Set both production acknowledgement flags.' },
      ],
      failed: ['operator_acknowledgement'], boundary: 'Metadata checks only.',
    }),
  });

  await renderSkywriterSettingsPage();
  const host = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  assert.ok(host.querySelector('[data-skywriter-production-readiness]'));
  assert.ok(host.querySelector('[data-skywriter-readiness-check="provider_mode"]').dataset.ready === 'true');
  assert.ok(host.querySelector('[data-skywriter-readiness-check="operator_acknowledgement"]').dataset.ready === 'false');
  assert.equal(host.querySelector('[data-skywriter-settings-deployment-mode]').value, 'development');
  assert.equal(host.querySelector('[data-skywriter-settings-ack-auth]').checked, false);

  // Enrollment token issuance shows raw token once and never stores it in page markup.
  const enrollmentRow = host.querySelector('[data-skywriter-enrollment-row="swenr_1"]');
  assert.ok(enrollmentRow);
  assert.equal(enrollmentRow.dataset.skywriterEnrollmentStatus, 'issued');
  host.querySelector('[data-skywriter-add-enrollment]').click();
  const enrollmentModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(enrollmentModal, 'siteId'));
  setField(enrollmentModal, 'siteId', 'sws_1');
  enrollmentModal.querySelector('select[name="targetType"]').value = 'site_cell';
  enrollmentModal.querySelector('input[name="targetId"]').value = 'swcell_1';
  enrollmentModal.querySelector('input[name="ttlSeconds"]').value = '600';
  enrollmentModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.create.length === 1);
  assert.equal(calls.create[0].siteId, 'sws_1');
  assert.equal(calls.create[0].targetId, 'swcell_1');
  assert.equal(calls.create[0].ttlSeconds, 600);
  const tokenModal = await waitFor(() => document.querySelector('[data-skywriter-enrollment-token-modal="swenr_new"]'));
  assert.equal(tokenModal.querySelector('[data-skywriter-enrollment-token]').textContent, 'swjoin_created_secret');
  tokenModal.closest('.modal').querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('[data-skywriter-enrollment-token-modal]'));
  await waitFor(() => !document.querySelector('.modal.show'));

  // Claim, rotate and revoke enrollment token flows.
  await waitFor(() => document.querySelector('[data-skywriter-claim-enrollment="swenr_1"]'));
  document.querySelector('[data-skywriter-claim-enrollment="swenr_1"]').click();
  await waitFor(() => document.querySelector('.modal.show [data-form-host] input[name="token"]'));
  const claimModal = document.querySelector('.modal.show');
  claimModal.querySelector('input[name="token"]').value = 'swjoin_claim_secret';
  claimModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.claim.length === 1);
  assert.equal(calls.claim[0].token, 'swjoin_claim_secret');
  await waitFor(() => !document.querySelector('.modal.show'));

  await waitFor(() => document.querySelector('[data-skywriter-rotate-enrollment="swenr_1"]'));
  document.querySelector('[data-skywriter-rotate-enrollment="swenr_1"]').click();
  const rotateConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  rotateConfirm.click();
  await waitFor(() => calls.rotateEnrollment.length === 1);
  const rotatedTokenModal = await waitFor(() => document.querySelector('[data-skywriter-enrollment-token-modal="swenr_1"]'));
  assert.equal(rotatedTokenModal.querySelector('[data-skywriter-enrollment-token]').textContent, 'swjoin_rotated_secret');
  rotatedTokenModal.closest('.modal').querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('[data-skywriter-enrollment-token-modal]'));
  await waitFor(() => !document.querySelector('.modal.show'));

  await waitFor(() => document.querySelector('[data-skywriter-revoke-enrollment="swenr_1"]'));
  document.querySelector('[data-skywriter-revoke-enrollment="swenr_1"]').click();
  const revokeConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  revokeConfirm.click();
  await waitFor(() => calls.revokeEnrollment.length === 1);
  await waitFor(() => document.querySelector('[data-skywriter-enrollment-row="swenr_1"]').dataset.skywriterEnrollmentStatus === 'revoked');
  await waitFor(() => document.querySelector('[data-skywriter-delete-enrollment="swenr_1"]'));
  document.querySelector('[data-skywriter-delete-enrollment="swenr_1"]').click();
  const deleteConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  deleteConfirm.click();
  await waitFor(() => calls.deleteEnrollment.length === 1);
  assert.equal(calls.deleteEnrollment[0], 'swenr_1');

  // Identity credential rotation/revocation and console signing key rotation/revocation.
  await waitFor(() => document.querySelector('[data-skywriter-identity-credential-row="swcred_cell"]'));
  document.querySelector('[data-skywriter-rotate-identity-credential="swcred_cell"]').click();
  const rotateIdentityModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => rotateIdentityModal.querySelector('input[name="keyRef"]'));
  rotateIdentityModal.querySelector('input[name="keyRef"]').value = 'cell-key-new';
  rotateIdentityModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.rotateCell.length === 1);
  assert.equal(calls.rotateCell[0].id, 'swcell_1');
  assert.equal(calls.rotateCell[0].payload.keyRef, 'cell-key-new');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-skywriter-revoke-identity-credential="swcred_host"]').click();
  const revokeHostConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  revokeHostConfirm.click();
  await waitFor(() => calls.revokeHost.length === 1);
  assert.equal(calls.revokeHost[0].id, 'swh_1');

  await waitFor(() => document.querySelector('[data-skywriter-console-signing-key]'));
  assert.match(document.querySelector('[data-skywriter-console-signing-key]').textContent, /csk_console_1/);
  document.querySelector('[data-skywriter-rotate-console-signing-key]').click();
  const consoleModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(consoleModal, 'secretRefId'));
  setField(consoleModal, 'secretRefId', 'swsec_1');
  consoleModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.rotateConsole.length === 1);
  assert.equal(calls.rotateConsole[0].secretRefId, 'swsec_1');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-console-signing-key]').textContent.includes('csk_console_2'));

  document.querySelector('[data-skywriter-revoke-console-signing-key]').click();
  const revokeConsoleConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  revokeConsoleConfirm.click();
  await waitFor(() => calls.revokeConsole.length === 1);
  assert.equal(calls.revokeConsole[0].reason, 'operator_revoked');

  // Deployment mode and acknowledgements are saved with typed settings.
  const saveHost = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  saveHost.querySelector('[data-skywriter-settings-deployment-mode]').value = 'production';
  saveHost.querySelector('[data-skywriter-settings-ack-auth]').checked = true;
  saveHost.querySelector('[data-skywriter-settings-ack-provider]').checked = true;
  saveHost.querySelector('[data-skywriter-settings-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.save.length === 1);
  assert.equal(calls.save[0].deploymentMode, 'production');
  assert.equal(calls.save[0].productionAckAuthHardening, true);
  assert.equal(calls.save[0].productionAckProviderHardening, true);

  // Read-only hides mutation controls and disables deployment mode input.
  canManage = false;
  await renderSkywriterSettingsPage();
  const readOnlyHost = await waitFor(() => document.querySelector('[data-skywriter-settings]'));
  assert.equal(readOnlyHost.querySelector('[data-skywriter-settings-save]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-settings-deployment-mode]').disabled, true);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-add-enrollment]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-rotate-identity-credential]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-revoke-identity-credential]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-rotate-console-signing-key]'), null);
  assert.equal(readOnlyHost.querySelector('[data-skywriter-revoke-console-signing-key]'), null);
});

test('Skywriter host detail shows the read-only ILO management link without management or legacy refresh actions', async () => {
  const host = {
    id: 'swh_ro', name: 'Readonly KVM', hostname: 'kvm-ro.example', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    state: 'ready', stateLabel: 'Ready', observedState: 'ready', observedStateLabel: 'Ready', desiredGeneration: 2, observedGeneration: 2,
    iloUrl: 'https://ilo-kvm-ro.example/',
    access: { read: true, update: false, delete: false, manage: false }, permissions: {},
    operations: [], observations: [], latestObservation: null,
  };
  stubDataSource({ getSkywriterHost: async () => host });
  await renderSkywriterPage({ path: '/skywriter/hosts/swh_ro', query: {}, isCurrent: () => true });
  const detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_ro"]'));
  const link = detail.querySelector('[data-skywriter-host-ilo] [data-skywriter-ilo-link="https://ilo-kvm-ro.example/"]');
  assert.ok(link);
  assert.equal(link.getAttribute('href'), 'https://ilo-kvm-ro.example/');
  assert.equal(link.getAttribute('target'), '_blank');
  assert.equal(link.getAttribute('rel'), 'noopener noreferrer');
  assert.match(link.textContent, /Manage server \(ILO\)/);
  assert.equal(detail.querySelector('[data-skywriter-edit-host]'), null);
});

test('Skywriter CMDB host card, VM modal and link/reconcile/unlink actions use the CMDB APIs', async () => {
  const forms = { skywriter_cmdb_link: cmdbLinkForm, skywriter_host: hostForm, skywriter_site: siteForm };
  const calls = { linkHost: [], unlinkHost: [], reconcileHost: [], linkVm: [], unlinkVm: [], reconcileVm: [], listVms: 0 };
  const cmdbLink = (ciId, ciNumber, ciName, status = 'synced') => ({
    id: 'swcmdb_1', sourceSystem: 'skywriter', scope: 'tenant', resourceType: 'virtual_machine',
    ciTenantId: 'ten_1', ciId, ciNumber, ciName, ciType: 'server', ciLifecycleStatus: 'active',
    syncMode: 'managed', syncModeLabel: 'Managed CI', status, statusLabel: status === 'conflict' ? 'Conflict' : 'Synced',
    errorCode: status === 'conflict' ? 'cmdb_update_failed' : '', lastSyncedAt: '2026-12-28T09:00:00Z',
    ciDeepLink: `#/configuration?view=${encodeURIComponent(ciId)}`, metadata: {}, access: { read: true, link: true, unlink: true, reconcile: true },
  });
  let host = {
    id: 'swh_cmdb', name: 'CMDB Host', hostname: 'cmdb-host.example', siteId: 'sws_1', siteName: 'Frankfurt DC 1',
    state: 'ready', stateLabel: 'Ready', observedState: 'ready', observedStateLabel: 'Ready', desiredGeneration: 2, observedGeneration: 2,
    drainState: 'none', drainStateLabel: 'None', maintenanceReason: '', maintenanceReasonLabel: '', maintenanceWindow: null,
    hostEpoch: 2, ciId: 'ast_host_1', fenced: false, availableTransitions: [], hasDrift: false,
    permissions: { canManageCmdb: true, canDrain: false, canEvacuate: false, canResume: false, canReplace: false },
    access: { read: true, update: true, delete: true, manage: true }, operations: [], observations: [],
  };
  let vm = {
    id: 'swvm_cmdb', name: 'CMDB VM', siteId: 'sws_1', siteName: 'Frankfurt DC 1', clusterId: 'swc_1', hostId: 'swh_cmdb', hostName: 'CMDB Host',
    cpuCores: 2, memoryGiB: 4, disks: [{ sizeGiB: 10, storagePoolId: 'swsp_1', bus: 'virtio' }], nics: [],
    state: 'running', stateLabel: 'Running', observedState: 'running', observedStateLabel: 'Running',
    desiredGeneration: 2, observedGeneration: 2, hasDrift: false, migrationState: 'idle', migrationStateLabel: 'Idle',
    permissions: { canManageCmdb: true },
    access: { update: true, delete: true, stop: true, restart: true, migrate: true, evacuate: true },
    cmdbLink: cmdbLink('ast_vm_1', 'CI-000021', 'CMDB VM CI'),
  };
  stubDataSource({
    getForm: async (name) => forms[name] || cmdbLinkForm,
    getSkywriterHost: async () => ({ ...host, cmdbLink: host.cmdbLink || undefined }),
    linkSkywriterHostCmdb: async (id, payload) => { calls.linkHost.push({ id, payload }); host.cmdbLink = cmdbLink(payload.ciId, 'CI-000099', 'Linked Host CI'); return { link: host.cmdbLink }; },
    reconcileSkywriterHostCmdb: async (id) => { calls.reconcileHost.push(id); host.cmdbLink = cmdbLink(host.cmdbLink.ciId, host.cmdbLink.ciNumber, host.cmdbLink.ciName, 'synced'); return { link: host.cmdbLink }; },
    unlinkSkywriterHostCmdb: async (id) => { calls.unlinkHost.push(id); host.cmdbLink = null; return { id: 'swcmdb_1', deleted: true }; },
    listSkywriterVms: async () => { calls.listVms++; return { items: [{ ...vm, cmdbLink: vm.cmdbLink || undefined }], total: 1, permissions: { canManageVms: true, canUseConsole: true } }; },
    listSkywriterVmPools: async () => ({ items: [], total: 0 }),
    listSkywriterVmSpecs: async () => ({ items: [], total: 0 }),
    listSkywriterTemplates: async () => ({ items: [], total: 0 }),
    listSkywriterIsos: async () => ({ items: [], total: 0 }),
    listSkywriterConsoleSessions: async () => ({ items: [], total: 0 }),
    linkSkywriterVmCmdb: async (id, payload) => { calls.linkVm.push({ id, payload }); vm.cmdbLink = cmdbLink(payload.ciId, 'CI-000088', 'Linked VM CI'); return { link: vm.cmdbLink }; },
    reconcileSkywriterVmCmdb: async (id) => { calls.reconcileVm.push(id); vm.cmdbLink = cmdbLink(vm.cmdbLink.ciId, vm.cmdbLink.ciNumber, vm.cmdbLink.ciName, 'synced'); return { link: vm.cmdbLink }; },
    unlinkSkywriterVmCmdb: async (id) => { calls.unlinkVm.push(id); vm.cmdbLink = null; return { id: 'swcmdb_1', deleted: true }; },
  });

  // Host detail CMDB card renders CI provenance and actions.
  host.cmdbLink = cmdbLink('ast_host_1', 'CI-000011', 'CMDB Host CI');
  await renderSkywriterPage({ path: '/skywriter/hosts/swh_cmdb', query: {}, isCurrent: () => true });
  let detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_cmdb"]'));
  const card = detail.querySelector('[data-skywriter-host-cmdb]');
  assert.ok(card, 'host detail CMDB card renders');
  assert.match(card.textContent, /CMDB correlation/);
  assert.match(card.textContent, /CI-000011/);
  assert.match(card.textContent, /CMDB Host CI/);
  assert.ok(card.querySelector('[data-skywriter-cmdb-ci-link]'));
  assert.equal(card.querySelector('[data-skywriter-cmdb-ci-link]').getAttribute('href'), '#/configuration?view=ast_host_1');
  card.querySelector('[data-skywriter-host-cmdb-link="swh_cmdb"]').click();
  let formModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => formModal.querySelector('input[name="ciId"]'));
  assert.equal(formModal.querySelector('input[name="ciId"]').value, 'ast_host_1');
  formModal.querySelector('input[name="ciId"]').value = 'ast_host_new';
  formModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.linkHost.length === 1);
  assert.deepEqual(calls.linkHost[0], { id: 'swh_cmdb', payload: { ciId: 'ast_host_new' } });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-host-cmdb]').textContent.includes('CI-000099'));
  document.querySelector('[data-skywriter-host-cmdb-reconcile="swh_cmdb"]').click();
  await waitFor(() => calls.reconcileHost.length === 1);
  assert.equal(calls.reconcileHost[0], 'swh_cmdb');
  await waitFor(() => document.querySelector('[data-skywriter-host-cmdb]'));
  document.querySelector('[data-skywriter-host-cmdb-unlink="swh_cmdb"]').click();
  const unlinkConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  unlinkConfirm.click();
  await waitFor(() => calls.unlinkHost.length === 1);
  assert.equal(calls.unlinkHost[0], 'swh_cmdb');
  await waitFor(() => document.querySelector('[data-skywriter-host-cmdb]').textContent.includes('No configuration item linked'));
  detail = await waitFor(() => document.querySelector('[data-skywriter-host-detail="swh_cmdb"]'));
  assert.ok(detail.querySelector('[data-skywriter-host-cmdb-link="swh_cmdb"]'));

  // VM list shows CMDB provenance and opens link/reconcile/unlink modal actions.
  await renderSkywriterPage({ path: '/skywriter/virtual-machines', query: {}, isCurrent: () => true });
  let vmPage = await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  const cell = vmPage.querySelector('[data-skywriter-vm-row="swvm_cmdb"] [data-skywriter-vm-cmdb-cell]');
  assert.ok(cell && cell.textContent.includes('CI-000021'));
  vmPage.querySelector('[data-skywriter-vm-cmdb="swvm_cmdb"]').click();
  let vmModal = await waitFor(() => document.querySelector('.modal.show [data-skywriter-vm-cmdb-modal="swvm_cmdb"]'));
  assert.match(vmModal.textContent, /CI-000021/);
  vmModal.querySelector('[data-skywriter-vm-cmdb-reconcile="swvm_cmdb"]').click();
  await waitFor(() => calls.reconcileVm.length === 1);
  assert.equal(calls.reconcileVm[0], 'swvm_cmdb');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => calls.listVms >= 2);
  await waitFor(() => document.querySelector('[data-skywriter-vm-row="swvm_cmdb"]'));
  document.querySelector('[data-skywriter-vm-cmdb="swvm_cmdb"]').click();
  vmModal = await waitFor(() => document.querySelector('.modal.show [data-skywriter-vm-cmdb-modal="swvm_cmdb"]'));
  vmModal.querySelector('[data-skywriter-vm-cmdb-unlink="swvm_cmdb"]').click();
  const vmUnlinkConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  vmUnlinkConfirm.click();
  await waitFor(() => calls.unlinkVm.length === 1);
  assert.equal(calls.unlinkVm[0], 'swvm_cmdb');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => calls.listVms >= 3);
  await waitFor(() => document.querySelector('[data-skywriter-vm-row="swvm_cmdb"]'));
  assert.match(document.querySelector('[data-skywriter-vm-row="swvm_cmdb"] [data-skywriter-vm-cmdb-cell]').textContent, /No configuration item linked/);
  document.querySelector('[data-skywriter-vm-cmdb="swvm_cmdb"]').click();
  vmModal = await waitFor(() => document.querySelector('.modal.show [data-skywriter-vm-cmdb-modal="swvm_cmdb"]'));
  vmModal.querySelector('[data-skywriter-vm-cmdb-link="swvm_cmdb"]').click();
  formModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => formModal.querySelector('input[name="ciId"]'));
  assert.equal(formModal.querySelector('input[name="ciId"]').value, '');
  formModal.querySelector('input[name="ciId"]').value = 'ast_vm_new';
  formModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.linkVm.length === 1);
  assert.deepEqual(calls.linkVm[0], { id: 'swvm_cmdb', payload: { ciId: 'ast_vm_new' } });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => calls.listVms >= 4);
  await waitFor(() => document.querySelector('[data-skywriter-vm-row="swvm_cmdb"] [data-skywriter-vm-cmdb-cell]').textContent.includes('CI-000088'));
});

test('Skywriter guest image catalog renders metadata, handles CRUD modals and exposes VM cloud-init provisioning fields', async () => {
  const formNames = ['skywriter_guest_image', 'skywriter_vm', 'skywriter_host', 'skywriter_site'];
  const forms = Object.fromEntries(formNames.map((name) => [name, JSON.parse(fs.readFileSync(new URL(`../../config/forms/${name}.json`, import.meta.url), 'utf8'))]));
  const sha = 'a'.repeat(64);
  let images = [
    {
      id: 'swgimg_1', name: 'Ubuntu 24.04 cloud', description: 'Curated cloud image', scope: 'tenant', scopeLabel: 'Tenant',
      distro: 'ubuntu', distroLabel: 'Ubuntu', version: '24.04', release: 'LTS', architecture: 'x86_64',
      format: 'qcow2', formatLabel: 'qcow2', sizeBytes: 4294967296, sizeGiB: 4, firmwares: ['bios', 'uefi'],
      provisioningModes: ['cloud_init'], cloudInit: true, guestTools: true, checksum: `sha256:${sha}`,
      sourceType: 'path', sourceLocator: '/var/lib/skywriter/images/ubuntu.qcow2', defaultUser: 'ubuntu',
      status: 'active', statusLabel: 'Active', active: true, access: { read: true, update: true, delete: true },
    },
    {
      id: 'swgimg_platform', name: 'Platform Debian', description: 'Shared curated image', scope: 'platform', scopeLabel: 'Platform',
      distro: 'debian', distroLabel: 'Debian', version: '12', release: '', architecture: 'x86_64',
      format: 'qcow2', formatLabel: 'qcow2', sizeBytes: 2147483648, sizeGiB: 2, firmwares: ['bios', 'uefi'],
      provisioningModes: ['cloud_init'], cloudInit: true, guestTools: true, checksum: `sha256:${'b'.repeat(64)}`,
      sourceType: 'url', sourceLocator: 'https://images.example/debian-12.qcow2', defaultUser: 'debian',
      status: 'active', statusLabel: 'Active', active: true, access: { read: true, update: false, delete: false },
    },
  ];
  const calls = { created: [], updated: [], deleted: [], vmCreated: [] };
  const emitted = [];
  stubDataSource({
    getForm: async (name) => forms[name] || siteForm,
    listSkywriterGuestImages: async (params) => ({ items: images.filter((row) => (!params.status || row.status === params.status) && (!params.scope || row.scope === params.scope)), total: images.length, permissions: { canManageVms: true, canManagePlatform: true }, filters: params }),
    createSkywriterGuestImage: async (payload) => {
      calls.created.push(payload);
      const image = { ...images[0], ...payload, id: 'swgimg_new', status: payload.status || 'active', statusLabel: 'Active', active: true, access: { update: true, delete: true } };
      images = [...images, image];
      return image;
    },
    updateSkywriterGuestImage: async (id, payload) => {
      calls.updated.push({ id, payload });
      images = images.map((row) => (row.id === id ? { ...row, ...payload } : row));
      return images.find((row) => row.id === id);
    },
    deleteSkywriterGuestImage: async (id) => {
      calls.deleted.push(id);
      images = images.filter((row) => row.id !== id);
      return { id, deleted: true };
    },
    listSkywriterVms: async () => ({ items: [], total: 0, permissions: { canManageVms: true, canUseConsole: true } }),
    listSkywriterVmPools: async () => ({ items: [], total: 0 }),
    listSkywriterVmSpecs: async () => ({ items: [], total: 0 }),
    listSkywriterTemplates: async () => ({ items: [], total: 0 }),
    listSkywriterIsos: async () => ({ items: [], total: 0 }),
    listSkywriterConsoleSessions: async () => ({ items: [], total: 0 }),
    createSkywriterVm: async (payload) => { calls.vmCreated.push(payload); return { id: 'swvm_guest_new', ...payload, state: 'defined', observedState: 'defined' }; },
  });
  store.state.meta.skywriterSites = [{ id: 'sws_1', name: 'Frankfurt DC 1' }];
  store.state.meta.skywriterClusters = [{ id: 'swc_1', name: 'Cluster 1', siteId: 'sws_1' }];
  store.state.meta.skywriterHosts = [{ id: 'swh_1', name: 'Host 1', siteId: 'sws_1' }];
  store.state.meta.skywriterGuestImageScopes = [{ id: 'tenant', label: 'Tenant' }, { id: 'platform', label: 'Platform' }];
  store.state.meta.skywriterGuestImageStatuses = [{ id: 'active', label: 'Active' }, { id: 'disabled', label: 'Disabled' }];
  store.state.meta.skywriterGuestImageProvisioningModes = [{ id: 'cloud_init', label: 'cloud-init NoCloud' }, { id: 'autoinstall', label: 'Ubuntu autoinstall' }];
  store.state.meta.skywriterVmFirmware = [{ id: 'uefi', label: 'UEFI' }, { id: 'bios', label: 'BIOS' }];
  store.state.meta.skywriterVmDiskBuses = [{ id: 'virtio', label: 'VirtIO' }];
  store.state.meta.skywriterVmNicModels = [{ id: 'virtio', label: 'VirtIO' }];
  store.state.meta.skywriterVmBootDevices = [{ id: 'disk', label: 'Disk' }, { id: 'network', label: 'Network' }];
  store.state.meta.skywriterStoragePools = [{ id: 'swsp_1', name: 'ceph-fast', siteId: 'sws_1' }];
  store.state.meta.skywriterNetworks = [{ id: 'swnet_1', name: 'Tenant Net', siteId: 'sws_1' }];
  store.state.meta.skywriterSubnets = [];

  await renderSkywriterPage({ path: '/skywriter/images', query: {}, isCurrent: () => true });
  const page = await waitFor(() => document.querySelector('[data-skywriter-guest-images-page]'));
  assert.ok(page.querySelector('[data-skywriter-guest-image-row="swgimg_1"]'));
  assert.match(page.querySelector('[data-skywriter-guest-image-row="swgimg_1"]').textContent, /Ubuntu 24.04 cloud/);
  assert.match(page.querySelector('[data-skywriter-guest-image-row="swgimg_1"]').textContent, /cloud-init/);
  assert.match(page.querySelector('[data-skywriter-guest-image-row="swgimg_1"]').textContent, /UEFI/);
  assert.ok(page.querySelector('[data-skywriter-edit-guest-image="swgimg_1"]'));
  assert.ok(page.querySelector('[data-skywriter-delete-guest-image="swgimg_1"]'));
  assert.equal(page.querySelector('[data-skywriter-edit-guest-image="swgimg_platform"]'), null, 'platform image is read-only in tenant view');
  assert.equal(page.querySelector('[data-skywriter-delete-guest-image="swgimg_platform"]'), null);

  // Create through the data-driven guest image form.
  document.querySelector('[data-skywriter-add-guest-image]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Ubuntu 24.04 new';
  modal.querySelector('select[name="scope"]').value = 'tenant';
  modal.querySelector('select[name="status"]').value = 'active';
  modal.querySelector('select[name="distro"]').value = 'ubuntu';
  modal.querySelector('input[name="version"]').value = '24.04';
  modal.querySelector('select[name="architecture"]').value = 'x86_64';
  modal.querySelector('select[name="format"]').value = 'qcow2';
  modal.querySelector('select[name="sourceType"]').value = 'path';
  modal.querySelector('input[name="sourceLocator"]').value = '/var/lib/skywriter/images/new.qcow2';
  modal.querySelector('input[name="checksum"]').value = `sha256:${'c'.repeat(64)}`;
  modal.querySelector('input[name="sizeGiB"]').value = '8';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.created.length === 1);
  assert.equal(calls.created[0].name, 'Ubuntu 24.04 new');
  assert.equal(calls.created[0].sourceLocator, '/var/lib/skywriter/images/new.qcow2');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-skywriter-guest-image-row="swgimg_new"]'));

  // Edit existing tenant image.
  document.querySelector('[data-skywriter-edit-guest-image="swgimg_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Ubuntu 24.04 cloud');
  modal.querySelector('textarea[name="description"]').value = 'Edited description';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.updated.length === 1);
  assert.equal(calls.updated[0].id, 'swgimg_1');
  assert.equal(calls.updated[0].payload.description, 'Edited description');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete confirmation.
  document.querySelector('[data-skywriter-delete-guest-image="swgimg_new"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => calls.deleted.length === 1);
  assert.equal(calls.deleted[0], 'swgimg_new');
  await waitFor(() => !document.querySelector('[data-skywriter-guest-image-row="swgimg_new"]'));

  // VM create modal loads guest image options and cloud-init fields; payload converts SSH keys to a list.
  await renderSkywriterPage({ path: '/skywriter/virtual-machines', query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-skywriter-vms-page]'));
  document.querySelector('[data-skywriter-create-vm]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => fieldControl(modal, 'guestImageId'));
  const guestImageField = fieldControl(modal, 'guestImageId').closest('[data-autocomplete]');
  assert.ok(guestImageField, 'guest image selector uses autocomplete');
  const guestImageInput = guestImageField.querySelector('[data-autocomplete-input]');
  guestImageInput.focus();
  const guestImageOption = await waitFor(() => guestImageField.querySelector('[data-autocomplete-option-value="swgimg_1"]'));
  assert.ok(guestImageOption);
  guestImageOption.click();
  assert.ok(modal.querySelector('textarea[name="sshAuthorizedKeys"]'));
  assert.ok(modal.querySelector('input[name="consolePassword"]'));
  assert.ok(modal.querySelector('select[name="provisioningMode"]'));
  modal.querySelector('input[name="name"]').value = 'Guest VM UI';
  setField(modal, 'siteId', 'sws_1');
  modal.querySelector('input[name="cpuCores"]').value = '2';
  modal.querySelector('input[name="memoryGiB"]').value = '4';
  modal.querySelector('input[name="hostname"]').value = 'guest-ui.example.test';
  modal.querySelector('textarea[name="sshAuthorizedKeys"]').value = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestKeyFirst a@example\nssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestKeySecond b@example';
  modal.querySelector('input[name="consolePassword"]').value = 'ConsolePassword!123';
  const diskWrapper = modal.querySelector('[data-field="disks"]');
  diskWrapper.querySelector('[data-list-add]').click();
  await waitFor(() => diskWrapper.querySelector('[data-list-field="sizeGiB"]'));
  diskWrapper.querySelector('[data-list-field="sizeGiB"]').value = '20';
  diskWrapper.querySelector('[data-list-field="storagePoolId"]').value = 'swsp_1';
  diskWrapper.querySelector('[data-list-field="bus"]').value = 'virtio';
  const nicWrapper = modal.querySelector('[data-field="nics"]');
  nicWrapper.querySelector('[data-list-add]').click();
  await waitFor(() => nicWrapper.querySelector('[data-list-field="networkId"]'));
  nicWrapper.querySelector('[data-list-field="networkId"]').value = 'swnet_1';
  nicWrapper.querySelector('[data-list-field="model"]').value = 'virtio';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.vmCreated.length === 1);
  assert.equal(calls.vmCreated[0].guestImageId, 'swgimg_1');
  assert.equal(calls.vmCreated[0].hostname, 'guest-ui.example.test');
  assert.equal(calls.vmCreated[0].sshAuthorizedKeys.length, 2);
  assert.equal(calls.vmCreated[0].consolePassword, 'ConsolePassword!123');
  assert.equal(calls.vmCreated[0].provisioningMode, 'cloud_init');
  emitted.push('ok');
});


test('Skywriter stage 2 closure overview renders the full implemented provider feature set, observability summary and stage 2 navigation', async () => {
  const stage2Features = [
    'plans', 'site_cells', 'fencing', 'live_migration', 'self_healing', 'rolling_upgrades',
    'backup_dr', 'observability', 'billing_showback', 'cmdb_correlation', 'guest_images',
  ];
  stubDataSource({
    getForm: async (name) => (name === 'skywriter_site' ? siteForm : settingsForm),
    getSkywriterOverview: async () => baseOverview({
      provider: {
        mode: 'local', billingMode: 'showback',
        health: { status: 'ok', provider: 'local', version: 'stage2-local-mock', providerApiVersion: 'v1-2026.12', message: 'Local mock provider is ready.' },
        capabilities: { provider: 'local', apiVersion: 'v1', providerApiVersion: 'v1-2026.12', supportedFeatures: stage2Features, features: ['sites', 'operations', 'observed'] },
      },
      counts: { sites: 1, readySites: 1, operations: 4, activeOperations: 0, failedOperations: 0, observations: 1 },
      observability: {
        status: 'warning',
        alerts: { open: 1, acknowledged: 1, suppressed: 0 },
        warnings: ['Stage 2 demo warning: one alert is open'],
      },
    }),
  });
  const meta = baseMeta();
  meta.skywriterProviderFeatures = stage2Features.map((id) => ({ id, label: id.replaceAll('_', ' ') }));
  store.state.meta = meta;
  await renderSkywriterPage({ path: '/skywriter', query: {}, isCurrent: () => true });
  const overview = await waitFor(() => document.querySelector('[data-skywriter-overview]'));
  const providerText = overview.querySelector('[data-skywriter-provider-card]').textContent;
  for (const feature of ['cmdb_correlation', 'guest_images', 'backup_dr', 'billing_showback', 'self_healing']) {
    assert.match(providerText, new RegExp(feature), `overview displays provider feature ${feature}`);
  }
  const observability = overview.querySelector('[data-skywriter-overview-observability]');
  assert.ok(observability, 'observability summary card renders on overview');
  assert.match(observability.textContent, /Stage 2 demo warning/);
  assert.ok(observability.querySelector('a[href="#/skywriter/alerts"]'), 'observability summary links to Alerts');
});
