import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { Router } = await import('../../public/assets/js/core/router.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerSaleSailSlots } = await import('../../public/assets/js/ui/sale-sail-slots.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { hydratePluginSidebar } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const { activePluginForPath } = await import('../../public/assets/js/modules/index.js');
const { offersCardHtml, mailThreadsHtml } = await import('../../public/assets/js/ui/sale-sail-widgets.js');

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));
const forms = {
  sale_sail_lead: JSON.parse(fs.readFileSync(new URL('../../config/forms/sale_sail_lead.json', import.meta.url), 'utf8')),
  sale_sail_offer: JSON.parse(fs.readFileSync(new URL('../../config/forms/sale_sail_offer.json', import.meta.url), 'utf8')),
  sale_sail_company: JSON.parse(fs.readFileSync(new URL('../../config/forms/sale_sail_company.json', import.meta.url), 'utf8')),
  sale_sail_contact: JSON.parse(fs.readFileSync(new URL('../../config/forms/sale_sail_contact.json', import.meta.url), 'utf8')),
};

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}

function makeLead(overrides = {}) {
  return {
    id: 'ssl_1', companyName: 'Harbour Logistics', contactName: 'Priya Nair', email: 'priya@harbour.example',
    phone: '+44 7700 900110', source: 'outbound_call', status: 'working', rating: 'warm',
    ownerId: 'usr_rep', ownerName: 'Dana Rep', ownerTeamId: 'grp_na', teamName: 'North America',
    estimatedValue: 24000, currency: 'GBP', notes: 'Shared inbox pain.', nextStep: 'Book discovery call',
    checklistState: { done: 1, total: 2, percent: 50, complete: false, next: 'agree_next_step', missing: ['agree_next_step'], items: [
      { id: 'research_company', phase: 'Prepare', label: 'Research the company', hint: 'Know their needs.', done: true },
      { id: 'agree_next_step', phase: 'Advance', label: 'Agree the next step', hint: 'Book a call.', done: false },
    ] },
    activities: [], offers: [], opportunities: [], onboarding: { items: [], done: 0, total: 0, percent: 0 },
    permissions: { canManage: true, canClaim: false, canTransfer: false }, access: { read: true, update: true, manage: true, claim: false, transfer: false },
    ownership: { state: 'yours' },
    ...overrides,
  };
}

function makeOverview() {
  return {
    counts: { openLeads: 2, openOpportunities: 1, companies: 2, activities: 2, unassignedLeads: 1, pendingOfferApprovals: 1 },
    pipeline: {
      currencies: [{ currency: 'GBP', openValue: 24000, weightedValue: 12000, wonValue: 0 }],
      stages: [{ stage: 'proposal', count: 1, values: [{ currency: 'GBP', value: 24000 }] }],
    },
    checklist: { items: 10, percent: 50 },
    recentLeads: [makeLead()],
    recentActivities: [{ id: 'ssa_1', leadId: 'ssl_1', type: 'call', subject: 'Discovery call', done: true, createdAt: '2026-12-19T09:00:00Z', source: 'manual', leadLabel: 'Harbour Logistics' }],
    permissions: { canManage: true, canTransfer: true, canViewReports: true, canApproveOffers: true },
    access: { read: true, manage: true, transfer: true },
  };
}

function fieldContract(fields) {
  const map = {};
  for (const name of fields) map[name] = field(name, { metadata: { label: name.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/^./, (c) => c.toUpperCase()) } });
  return { fields: map, readableFields: fields, writableFields: fields.filter((f) => !['id', 'status'].includes(f)), redactedFields: [], deniedWriteFields: [], projectedFields: fields };
}

function makeProjection() {
  const leadFields = fieldContract(['id', 'companyName', 'contactName', 'status', 'email', 'ownerId', 'ownerTeamId']);
  const listQuery = {
    filters: { status: { field: 'status', operators: ['eq', 'in'] } },
    search: ['companyName', 'contactName'], sorts: ['updatedAt', 'companyName'], defaultSort: 'updatedAt', defaultOrder: 'desc',
    defaultLimit: 25, maxLimit: 100, scopeKinds: ['tenant', 'team'], scopeValues: { tenant: ['ten_1'] }, expands: [],
  };
  const screens = {
    'app:sale_sail:screen.overview': { id: 'app:sale_sail:screen.overview', object: 'app:sale_sail:overview', kind: 'custom', title: 'Sale Sail', subtitle: '', form: null, template: null, slots: [{ id: 'overview_dashboard', region: 'main', component: 'sale-sail-overview', kind: 'custom', label: 'Overview', metadata: {} }], metadata: { route: '/sale-sail' }, route: '/sale-sail', operation: 'summary', allowed: true, reason: 'allowed', navigation: { group: 'workspace', key: 'overview', label: 'Overview', icon: 'bi-speedometer2', order: 10 } },
    'app:sale_sail:screen.leads': { id: 'app:sale_sail:screen.leads', object: 'app:sale_sail:lead', kind: 'list', title: 'Leads', subtitle: '', form: 'sale_sail_lead', template: null, slots: [], metadata: { route: '/sale-sail/leads' }, route: '/sale-sail/leads', operation: 'list', allowed: true, reason: 'allowed', navigation: { group: 'workspace', key: 'leads', label: 'Leads', icon: 'bi-person-lines-fill', order: 20 } },
    'app:sale_sail:screen.lead_detail': { id: 'app:sale_sail:screen.lead_detail', object: 'app:sale_sail:lead', kind: 'detail', title: 'Lead', subtitle: '', form: 'sale_sail_lead', template: null, slots: [{ id: 'lead_workspace', region: 'main', component: 'sale-sail-lead-workspace', kind: 'custom', label: 'Lead workspace', metadata: {} }], metadata: { route: '/sale-sail/leads/:id' }, route: '/sale-sail/leads/:id', operation: 'read', allowed: true, reason: 'allowed', navigation: null },
    'app:sale_sail:screen.lead_create': { id: 'app:sale_sail:screen.lead_create', object: 'app:sale_sail:lead', kind: 'create', title: 'New lead', subtitle: '', form: 'sale_sail_lead', template: null, slots: [], metadata: { route: '/sale-sail/leads/new' }, route: '/sale-sail/leads/new', operation: 'create', allowed: true, reason: 'allowed', navigation: null },
    'app:sale_sail:screen.mail_settings': { id: 'app:sale_sail:screen.mail_settings', object: 'app:sale_sail:mail_settings', kind: 'custom', title: 'Sale Sail mail settings', subtitle: '', form: null, template: null, slots: [{ id: 'mail_settings_form', region: 'main', component: 'sale-sail-mail-settings', kind: 'custom', label: 'Settings', metadata: {} }], metadata: { route: '/admin/sale-sail/mail' }, route: '/admin/sale-sail/mail', operation: 'read', allowed: true, reason: 'allowed', navigation: null },
  };
  const leadMethods = {
    list: { id: 'lead:list', operation: 'list', httpMethod: 'GET', path: '/api/sale-sail/leads', classification: 'method', allowed: true, reason: 'allowed', query: listQuery, fields: leadFields, obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {} },
    read: { id: 'lead:read', operation: 'read', httpMethod: 'GET', path: '/api/sale-sail/leads/{id}', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: leadFields, obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {} },
    create: { id: 'lead:create', operation: 'create', httpMethod: 'POST', path: '/api/sale-sail/leads', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: leadFields, obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: { placement: 'global', label: 'New lead' }, ui: {} },
    update: { id: 'lead:update', operation: 'update', httpMethod: 'PATCH', path: '/api/sale-sail/leads/{id}', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: leadFields, obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: { placement: 'detail', label: 'Edit lead' }, ui: {} },
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-sail', etag: 'etag-sail',
    actor: { id: 'usr_rep', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: ['grp_na'], memberTeamIds: ['grp_na'], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: ['grp_na'], activeTeamId: null },
    context: { app: 'sale_sail', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-sail' },
    cache: { key: 'cache-sail', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      sale_sail: {
        id: 'sale_sail', label: 'Sale Sail', brand: 'Sale Sail', icon: 'bi-briefcase-fill', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:sale_sail:screen.overview', route: '/sale-sail' },
        tree: [
          { id: 'app:sale_sail:overview', label: 'Sale Sail overview', icon: 'bi-speedometer2', scope: 'tenant', children: [] },
          { id: 'app:sale_sail:lead', label: 'Lead', icon: 'bi-person-lines-fill', scope: 'tenant', children: [] },
        ],
        navigation: [{ id: 'workspace', label: 'CRM workspace', labelKey: '', icon: 'bi-briefcase', links: [
          { screen: 'app:sale_sail:screen.overview', key: 'overview', route: '/sale-sail', href: '#/sale-sail', label: 'Overview', labelKey: '', icon: 'bi-speedometer2' },
          { screen: 'app:sale_sail:screen.leads', key: 'leads', route: '/sale-sail/leads', href: '#/sale-sail/leads', label: 'Leads', labelKey: '', icon: 'bi-person-lines-fill' },
        ] }],
        objects: {
          'app:sale_sail:overview': { id: 'app:sale_sail:overview', label: 'Sale Sail overview', fields: { id: field('id') }, access: { summary: true }, methods: { summary: { operation: 'summary', path: '/api/sale-sail/overview', httpMethod: 'GET', allowed: true, reason: 'allowed' } }, actions: [] },
          'app:sale_sail:lead': {
            id: 'app:sale_sail:lead', label: 'Lead', description: '', icon: 'bi-person-lines-fill', scope: 'tenant', parent: null, children: [],
            fields: { id: field('id'), companyName: field('companyName', { writable: true }), contactName: field('contactName', { writable: true }), status: field('status', { writable: true, metadata: { enum: ['new', 'working'] } }), email: field('email', { writable: true }), ownerId: field('ownerId'), ownerTeamId: field('ownerTeamId') },
            access: { list: true, read: true, create: true, update: true, summary: true },
            methods: leadMethods,
            actions: [{ operation: 'create', placement: 'global', allowed: true, reason: 'allowed', action: { placement: 'global', label: 'New lead' } }],
          },
          'app:sale_sail:mail_settings': { id: 'app:sale_sail:mail_settings', label: 'Sale Sail mail settings', fields: { id: field('id') }, access: { read: true }, methods: { read: { operation: 'read', path: '/api/sale-sail/mail/settings', httpMethod: 'GET', allowed: true, reason: 'allowed' } }, actions: [] },
        },
        screens,
      },
    },
    routes: {},
  };
}

let router = null;
let runtime = null;
let state = null;
const originals = {};

function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originals)) originals[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: { available: { sale_sail: { id: 'sale_sail', label: 'Sale Sail', brand: 'Sale Sail', enabled: true, railIcon: 'bi-briefcase-fill', railShortLabel: 'SS', entryRoute: '/sale-sail' } }, enabled: ['sale_sail'], canManage: true },
    roles: [], groups: [], saleSailOwners: [{ id: 'usr_rep', label: 'Dana Rep' }], saleSailTeams: [{ id: 'grp_na', label: 'North America' }],
    saleSailCompanies: [], saleSailContacts: [], saleSailLeads: [], saleSailOpportunities: [], saleSailActivities: [],
    saleSailCurrencies: [{ id: 'GBP', label: 'British pound' }], saleSailOfferTypes: [{ id: 'formal', label: 'Formal offer', requiresPdf: true }], saleSailDefaultOfferType: 'formal',
  };
}

async function navigate(path) {
  window.location.hash = `#${path}`;
  await router.resolve();
  await waitFor(() => document.querySelector('[data-framework-shell]'));
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_rep', name: 'Dana Rep', email: 'rep@example.test', roles: ['app:sale_sail:sales_rep'], assignments: [] };
  clearFrameworkSlots();
  registerSaleSailSlots();
  state = { projection: makeProjection(), calls: [], leads: [makeLead()], lead: makeLead(), overview: makeOverview(), settings: {
    accounts: [{ id: 'acc_1', name: 'Sales', email: 'sales@northwind.example', enabled: true, outboundEnabled: true, inboundEnabled: true }],
    outboundAccounts: [{ id: 'acc_1', name: 'Sales', email: 'sales@northwind.example', enabled: true, outboundEnabled: true, inboundEnabled: true }],
    defaultAccountId: 'acc_1', allowedDomains: ['partner.example'], unknownSenderPolicy: 'create_lead', sharingMode: 'team_shared',
    knownDomains: [{ domain: 'harbour.example', companies: [{ id: 'ssc_1', name: 'Harbour Logistics' }] }], agents: { items: [] },
    permissions: { canManage: false, canSend: true }, access: { read: true, manage: false, send: true },
  } };
  stubDataSource({
    getEffectiveAccess: async () => state.projection,
    callAppMethod: async (args) => {
      state.calls.push(args);
      const { httpMethod, path } = args;
      if (httpMethod === 'GET' && path === '/api/sale-sail/leads') return { rows: state.leads, total: state.leads.length, limit: 25, offset: 0 };
      if (httpMethod === 'GET' && path === '/api/sale-sail/leads/ssl_1') return { data: state.lead };
      if (httpMethod === 'POST' && path === '/api/sale-sail/leads') return { data: { id: 'ssl_new', ...(args.body || {}) } };
      if (httpMethod === 'GET' && path === '/api/sale-sail/overview') return { data: state.overview };
      return { data: { ok: true } };
    },
    getForm: async (name) => forms[name] || { fields: [] },
    getSaleSailOverview: async () => state.overview,
    getSaleSailLead: async () => state.lead,
    listSaleSailMailThreads: async () => ({ items: [], settings: { outboundAccounts: [], canSend: true, access: { send: true } } }),
    getSaleSailMailSettings: async () => state.settings,
  });
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originals)) {
    dataSource[name] = impl;
    delete originals[name];
  }
  clearFrameworkSlots();
});

test('Sale Sail is an AppModel app without legacy module, page or sidebar metadata and registers framework custom slots', () => {
  const manifest = pluginsJson.apps.find((app) => app.id === 'sale_sail');
  assert.ok(manifest, 'sale_sail manifest app exists');
  assert.equal(manifest.kind, 'app');
  assert.equal(manifest.entryRoute, '/sale-sail');
  assert.deepEqual(manifest.moduleIds, []);
  assert.deepEqual(manifest.frontendModules, []);
  assert.equal(manifest.moduleId, undefined);
  assert.equal(manifest.manifest.moduleIds.length, 0);
  assert.equal(manifest.manifest.frontendModules, undefined);
  assert.deepEqual(manifest.apiPrefixes, ['/api/sale-sail']);
  assert.ok(Array.isArray(manifest.adminSections) && manifest.adminSections.some((section) => section.id === 'sale_sail_mail' && section.href === '/admin/sale-sail/mail'));
  assert.equal(activePluginForPath('/sale-sail/leads/ssl_1', baseMeta()), null, 'Sale Sail path metadata is not provided by a legacy frontend module');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/sale-sail.js', import.meta.url)), false, 'legacy frontend module descriptor deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/sale-sail.js', import.meta.url)), false, 'legacy page shell deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/sale-sail-mail-settings.js', import.meta.url)), false, 'legacy mail settings page shell deleted');
  const shell = renderShell({ path: '/sale-sail', title: 'Sale Sail', subtitle: '', contentHtml: '' });
  assert.equal(hydratePluginSidebar(shell, '/sale-sail/leads/ssl_1', 'sale_sail'), false, 'legacy Sale Sail sidebar branch removed');
  assert.equal(document.querySelector('[data-sale-sail-sidebar]'), null);
  for (const id of ['sale-sail-overview', 'sale-sail-lead-workspace', 'sale-sail-opportunity-workspace', 'sale-sail-approvals', 'sale-sail-mailbox', 'sale-sail-mail-settings', 'sale-sail-cold-calling', 'sale-sail-follow-ups', 'sale-sail-customers', 'sale-sail-reports']) {
    assert.equal(hasFrameworkSlot(id), true, `Sale Sail custom slot registered: ${id}`);
  }
});

test('Sale Sail overview renders through generic framework shell and restricted custom slot', async () => {
  await runtime.bootstrap(router);
  await navigate('/sale-sail');
  const overview = await waitFor(() => document.querySelector('[data-sale-sail-overview]'));
  assert.match(overview.querySelector('[data-sale-sail-stat="open-leads"]').textContent, /2/);
  assert.match(overview.querySelector('[data-sale-sail-pipeline-table]').textContent, /Proposal[\s\S]*24,000\.00/);
  assert.ok(document.querySelector('[data-framework-app="sale_sail"]'), 'framework app rail rendered');
  assert.ok(document.querySelector('[data-framework-nav="overview"]'), 'navigation projected from AppModel screens');
  assert.ok(document.querySelector('[data-framework-tree-node="app:sale_sail:lead"]'), 'object tree projected from AppModel objects');
  assert.equal(document.querySelector('[data-sale-sail-sidebar]'), null, 'no legacy Sale Sail sidebar shell');
  const slot = document.querySelector('[data-framework-slot="overview_dashboard"]');
  assert.ok(slot && slot.getAttribute('data-framework-slot-mounted') === 'true');
  assert.equal(state.calls.filter((c) => c.path === '/api/sale-sail/leads').length, 0, 'overview does not call the leads endpoint');
});

test('Sale Sail leads use generic list/detail/form screens and the lead workspace custom slot', async () => {
  await runtime.bootstrap(router);
  await navigate('/sale-sail/leads');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  const headers = Array.from(document.querySelectorAll('[data-framework-table] th')).map((th) => th.textContent.trim());
  assert.ok(headers.some((header) => /company\s*name/i.test(header)));
  assert.match(document.querySelector('[data-framework-table] tbody').textContent, /Harbour Logistics/);
  assert.ok(state.calls.some((c) => c.httpMethod === 'GET' && c.path === '/api/sale-sail/leads'), 'generic list called projected AppModel method path');
  assert.ok(document.querySelector('[data-framework-filter="status"]'), 'projected query filter rendered');

  await navigate('/sale-sail/leads/ssl_1');
  const detail = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"]'));
  assert.ok(document.querySelector('[data-framework-record]'), 'generic detail renders projected record fields');
  assert.ok(detail.querySelector('[data-sale-sail-assistant]'), 'lead workspace custom slot renders bespoke checklist widget');
  assert.ok(state.calls.some((c) => c.httpMethod === 'GET' && c.path === '/api/sale-sail/leads/ssl_1'), 'generic read method called');
  assert.equal(document.querySelector('[data-sale-sail-sidebar]'), null);

  await navigate('/sale-sail/leads/new');
  await waitFor(() => document.querySelector('[data-framework-screen][data-screen-kind="create"]'));
  const form = await waitFor(() => document.querySelector('[data-framework-form-host] form'));
  assert.ok(form, 'generic create screen renders data-driven form');
  const companyInput = form.querySelector('[name="companyName"]');
  const contactInput = form.querySelector('[name="contactName"]');
  const emailInput = form.querySelector('[name="email"]');
  companyInput.value = 'New Prospect';
  contactInput.value = 'Nina Buyer';
  emailInput.value = 'nina@prospect.example';
  form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => state.calls.some((c) => c.httpMethod === 'POST' && c.path === '/api/sale-sail/leads'));
  const createCall = state.calls.find((c) => c.httpMethod === 'POST' && c.path === '/api/sale-sail/leads');
  assert.equal(createCall.body.companyName, 'New Prospect');
});

test('Sale Sail mail settings custom slot renders and saves through the projected slot API', async () => {
  await runtime.bootstrap(router);
  await navigate('/admin/sale-sail/mail');
  const host = await waitFor(() => document.querySelector('[data-sale-sail-mail-settings]'));
  assert.match(host.textContent, /harbour\.example|Harbour Logistics/);
  assert.equal(host.querySelector('[data-sale-sail-mail-settings-save]'), null, 'read-only settings hide the save control');
  assert.ok(document.querySelector('[data-framework-slot="mail_settings_form"][data-framework-slot-mounted="true"]'));
});

test('Sale Sail offer and mail widget helpers render shared ownership and approval data', () => {
  const html = offersCardHtml([{ id: 'ssf_1', title: 'Formal offer', amount: 1000, currency: 'GBP', status: 'pending_approval', bodyText: 'Offer wording', attachments: [], access: { approve: true, read: true, manage: false, update: false, delete: false, submit: false, request_changes: true, send: false, mark_accepted: false, mark_declined: false, supersede: false } }], { canManage: false, canApprove: true, showNew: false });
  assert.match(html, /data-sale-sail-offer="ssf_1"/);
  assert.match(html, /data-sale-sail-approve-offer="ssf_1"/);
  const mail = mailThreadsHtml([{ id: 'sst_1', subject: 'Hello', ownerId: 'usr_rep', ownerTeamId: 'grp_na', teamName: 'North America', messages: [], permissions: { canCompose: false } }], { canSend: false, showLinks: true });
  assert.match(mail, /data-sale-sail-mail-thread="sst_1"/);
});
