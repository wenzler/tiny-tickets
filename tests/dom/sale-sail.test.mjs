import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderSaleSailPage } = await import('../../public/assets/js/pages/sale-sail.js');
const { renderSaleSailMailSettingsPage } = await import('../../public/assets/js/pages/sale-sail-mail-settings.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { renderSaleSailSidebar, hydratePluginSidebar } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const saleSailModule = (await import('../../public/assets/js/modules/sale-sail.js')).default;
const { activePluginForPath } = await import('../../public/assets/js/modules/index.js');
const { offersCardHtml, mailThreadsHtml } = await import('../../public/assets/js/ui/sale-sail-widgets.js');

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));
const formNames = ['sale_sail_lead', 'sale_sail_opportunity', 'sale_sail_offer', 'sale_sail_company', 'sale_sail_contact', 'sale_sail_activity', 'sale_sail_transfer', 'sale_sail_reason', 'sale_sail_campaign', 'sale_sail_referral'];
const forms = Object.fromEntries(formNames.map((name) => [name, JSON.parse(fs.readFileSync(new URL(`../../config/forms/${name}.json`, import.meta.url), 'utf8'))]));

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
        sale_sail: { id: 'sale_sail', label: 'Sale Sail', brand: 'Sale Sail', enabled: true, railIcon: 'bi-briefcase-fill', railShortLabel: 'SS', entryRoute: '/sale-sail', sidebarNote: 'CRM pipeline and cold-call assistant' },
      },
      enabled: ['tiny_tickets', 'sale_sail'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    saleSailOwners: [{ id: 'usr_rep', label: 'Dana Rep' }],
    saleSailCurrencies: [{ id: 'GBP', label: 'British pound (GBP)' }, { id: 'EUR', label: 'Euro (EUR)' }, { id: 'USD', label: 'US dollar (USD)' }],
    saleSailOfferTypes: [
      { id: 'preliminary', label: 'Preliminary offer', requiresPdf: false },
      { id: 'formal', label: 'Formal offer', requiresPdf: true },
    ],
    saleSailDefaultOfferType: 'formal',
    saleSailCompanies: [{ id: 'ssc_1', label: 'Harbour Logistics' }],
    saleSailContacts: [{ id: 'ssp_1', label: 'Priya Nair' }],
    saleSailLeads: [{ id: 'ssl_1', label: 'Harbour Logistics - Priya Nair' }],
    saleSailOpportunities: [{ id: 'sso_1', label: 'Harbour managed service' }],
    saleSailActivities: [],
  };
}

function baseOverview(overrides = {}) {
  return {
    counts: { openLeads: 2, openOpportunities: 1, companies: 2, activities: 2 },
    pipeline: {
      currencies: [{ currency: 'GBP', openValue: 24000, weightedValue: 12000, wonValue: 0 }],
      stages: [
        { stage: 'proposal', count: 1, values: [{ currency: 'GBP', value: 24000 }] },
        { stage: 'won', count: 0, values: [] },
      ],
    },
    checklist: { items: 10, percent: 50 },
    recentLeads: [{
      id: 'ssl_1', companyName: 'Harbour Logistics', contactName: 'Priya Nair', email: 'priya@harbour.example',
      source: 'outbound_call', status: 'working', checklistDone: 5, checklistTotal: 10,
    }],
    recentActivities: [{
      id: 'ssa_1', leadId: 'ssl_1', type: 'call', direction: 'outbound', subject: 'Discovery call',
      done: true, createdAt: '2026-12-19T09:00:00Z', source: 'manual', leadLabel: 'Harbour Logistics',
    }],
    permissions: { canManage: true, canTransfer: true, canViewReports: true },
    ...overrides,
  };
}

function makeLead(complete = false) {
  return {
    id: 'ssl_1', companyName: 'Harbour Logistics', contactName: 'Priya Nair', email: 'priya@harbour.example',
    phone: '+44 7700 900110', jobTitle: 'Operations Director', source: 'outbound_call',
    status: complete ? 'qualified' : 'working', rating: 'warm', ownerId: 'usr_rep',
    estimatedValue: 24000, currency: 'GBP', nextStep: 'Book discovery call', notes: 'Shared inbox pain.',
    checklistDone: complete ? 2 : 1, checklistTotal: 2, checklistPercent: complete ? 100 : 50, checklistComplete: complete,
    transferReady: complete,
    checklistState: {
      done: complete ? 2 : 1, total: 2, percent: complete ? 100 : 50, complete,
      missing: complete ? [] : ['agree_next_step'], next: complete ? null : 'agree_next_step',
      items: [
        { id: 'research_company', phase: 'Prepare', label: 'Research the company', hint: 'Know their sites and systems.', done: true },
        { id: 'agree_next_step', phase: 'Advance', label: 'Agree the next step', hint: 'Book the next conversation.', done: complete },
      ],
    },
    assistantPrompt: complete ? 'Checklist complete - ready to convert.' : '1 of 2 steps done. Next: Agree the next step.',
    activities: [{
      id: 'ssa_1', leadId: 'ssl_1', type: 'call', direction: 'outbound', subject: 'Discovery call',
      body: 'Discussed triage pain.', done: false, createdAt: '2026-12-19T09:00:00Z',
    }],
    opportunities: [{ id: 'sso_1', name: 'Harbour managed service', stage: 'proposal', amount: 24000, currency: 'GBP', probability: 60, weightedAmount: 14400 }],
    converted: false, convertedOrganisationId: null, convertedContactId: null, convertedContractId: null, convertedAt: null,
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
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['app:sale_sail:sales_manager'], roleLabel: 'Sales Manager', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Sale Sail is a manifest plugin app with its own module, sidebar tree and overview', async () => {
  const manifest = pluginsJson.apps.find((app) => app.id === 'sale_sail');
  assert.ok(manifest, 'sale_sail manifest app exists');
  assert.equal(manifest.kind, 'app');
  assert.equal(manifest.entryRoute, '/sale-sail');
  assert.deepEqual(manifest.moduleIds, ['sale_sail']);
  assert.deepEqual(manifest.frontendModules, ['sale-sail']);
  assert.deepEqual(manifest.apiPrefixes, ['/api/sale-sail']);
  assert.deepEqual(manifest.manifest.exposedScopes, ['leads:read', 'leads:write', 'opportunities:read', 'opportunities:write']);
  assert.ok(Array.isArray(manifest.adminSections) && manifest.adminSections.some((section) => section.id === 'sale_sail_mail' && section.href === '/admin/sale-sail/mail'), 'Sale Sail contributes its mail admin section');
  assert.deepEqual(manifest.manifest.requestedGrants, [{ app: 'tiny_tickets', scopes: ['customers:read', 'customers:write', 'contracts:read', 'contracts:write'] }]);
  const tinyTickets = pluginsJson.apps.find((app) => app.id === 'tiny_tickets');
  assert.ok(tinyTickets.manifest.exposedScopes.includes('customers:read'));
  assert.ok(tinyTickets.manifest.exposedScopes.includes('contracts:write'));
  assert.equal(saleSailModule.id, 'sale_sail');
  assert.equal(saleSailModule.plugin, 'sale_sail');
  assert.ok(saleSailModule.routes.some((route) => route.path === '/sale-sail'));
  assert.ok(saleSailModule.routes.some((route) => route.path === '/sale-sail/leads/:id'));
  assert.ok(saleSailModule.routes.some((route) => route.path === '/sale-sail/mail'));
  assert.ok(saleSailModule.routes.some((route) => route.path === '/admin/sale-sail/mail' && route.app === 'sale_sail'));
  assert.ok(saleSailModule.routes.some((route) => route.path === '/sale-sail/approvals'));
  assert.equal(activePluginForPath('/sale-sail/leads/ssl_1', baseMeta()), 'sale_sail');

  const shell = renderShell({ path: '/sale-sail', title: 'Sale Sail', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Sale Sail');
  renderSaleSailSidebar(shell, 'overview');
  assert.ok(shell.sidebarBodyEl.querySelector('[data-sale-sail-sidebar]'));
  assert.ok(shell.sidebarBodyEl.querySelector('[data-sale-sail-nav="overview"].active'));
  assert.ok(hydratePluginSidebar(shell, '/sale-sail/leads/ssl_1', 'sale_sail'));
  assert.ok(shell.sidebarBodyEl.querySelector('[data-sale-sail-nav="leads"].active'));
  assert.match(shell.sidebarBodyEl.textContent, /Current lead[\s\S]*Harbour Logistics - Priya Nair/);
  assert.ok(shell.sidebarBodyEl.querySelector('[data-sale-sail-current-lead] a[href="#/sale-sail/leads/ssl_1"]'));
  assert.ok(!shell.sidebarBodyEl.textContent.includes('ssl_1'), 'sidebar shows a label, not the raw lead id');

  const created = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailOverview: async () => baseOverview(),
    createSaleSailLead: async (payload) => {
      created.push(payload);
      return { id: 'ssl_new', companyName: payload.companyName, contactName: payload.contactName };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail', query: {}, params: {} });
  const overviewEl = await waitFor(() => document.querySelector('[data-sale-sail-overview]'));
  assert.match(overviewEl.querySelector('[data-sale-sail-stat="open-leads"]').textContent, /2/);
  assert.match(overviewEl.querySelector('[data-sale-sail-pipeline-table]').textContent, /Proposal[\s\S]*24,000\.00/);
  assert.match(overviewEl.querySelector('[data-sale-sail-recent-lead="ssl_1"]').textContent, /Harbour Logistics/);
  assert.match(overviewEl.textContent, /Average checklist completion is 50%/);
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="overview"].active'));

  document.querySelector('[data-sale-sail-new-lead]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New lead/);
  await waitFor(() => modal.querySelector('select[name="ownerId"]'));
  const ownerValues = Array.from(modal.querySelectorAll('select[name="ownerId"] option')).map((o) => o.value);
  assert.ok(ownerValues.includes('usr_rep'));
  modal.querySelector('input[name="companyName"]').value = 'Harbour Logistics';
  modal.querySelector('input[name="contactName"]').value = 'Priya Nair';
  modal.querySelector('input[name="email"]').value = 'priya@harbour.example';
  modal.querySelector('input[name="estimatedValue"]').value = '18000';
  modal.querySelector('select[name="ownerId"]').value = 'usr_rep';
  modal.querySelector('input[name="nextStep"]').value = 'Book discovery call';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].companyName, 'Harbour Logistics');
  assert.equal(created[0].email, 'priya@harbour.example');
  assert.equal(created[0].ownerId, 'usr_rep');
  assert.equal(created[0].estimatedValue, 18000);
  await waitFor(() => window.location.hash === '#/sale-sail/leads/ssl_new');
});

test('Sale Sail leads list filters and lead detail toggles checklist, completes activity and transfers to Tiny Tickets', async () => {
  const listCalls = [];
  const leads = [
    makeLead(false),
    { ...makeLead(true), id: 'ssl_2', companyName: 'Acme Manufacturing', contactName: 'Sam Lee', email: 'sam@acme.example', status: 'qualified' },
  ];
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailLeads: async (params) => {
      listCalls.push(params);
      const items = leads.filter((lead) => (!params.status || lead.status === params.status)
        && (!params.search || `${lead.companyName} ${lead.contactName} ${lead.email}`.toLowerCase().includes(String(params.search).toLowerCase())));
      return { items, counts: { new: 0, working: 1, qualified: 1, converted: 0, disqualified: 0 } };
    },
    updateSaleSailLeadChecklist: async (id, itemId, done) => { listCalls.push({ checklist: { id, itemId, done } }); return {}; },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads', query: {}, params: {} });
  const card = await waitFor(() => document.querySelector('[data-sale-sail-lead="ssl_1"]'));
  assert.match(card.textContent, /Harbour Logistics - Priya Nair/);
  assert.match(card.closest('tr').textContent, /Checklist 1\/2/);
  assert.ok(document.querySelector('#sale-sail-leads-table'));
  assert.ok(document.querySelector('#sale-sail-leads-table').closest('.tt-card.tt-table-card'));
  assert.ok(document.querySelector('#sale-sail-leads-table').closest('.tt-card-body-flush'));
  assert.ok(document.querySelector('[data-sale-sail-new-lead]'));
  document.querySelector('[data-sale-sail-status-filter="qualified"]').click();
  await waitFor(() => listCalls.some((call) => call.status === 'qualified'));
  await waitFor(() => document.querySelector('[data-sale-sail-lead="ssl_1"]') === null);
  assert.ok(document.querySelector('[data-sale-sail-lead="ssl_2"]'));

  let lead = makeLead(false);
  const checklistCalls = [];
  const activityCompletions = [];
  const transfers = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    updateSaleSailLeadChecklist: async (id, itemId, done, fields) => {
      checklistCalls.push({ id, itemId, done, fields });
      lead = makeLead(true);
    },
    completeSaleSailActivity: async (id) => {
      activityCompletions.push(id);
      lead = { ...lead, activities: lead.activities.map((activity) => (activity.id === id ? { ...activity, done: true } : activity)) };
      return lead.activities[0];
    },
    transferSaleSailLead: async (id, payload) => {
      transfers.push({ id, payload });
      lead = {
        ...lead, status: 'converted', converted: true, transferReady: false,
        convertedOrganisationId: 'org_new', convertedContactId: 'ctc_new', convertedContractId: 'ctr_new', convertedAt: '2026-12-19T11:00:00Z',
      };
      return { transferred: true, lead };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"]'));
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="leads"].active'));
  assert.equal(document.querySelector('[data-sale-sail-transfer-lead]'), null, 'lead detail no longer offers direct customer conversion');
  assert.match(document.querySelector('[data-sale-sail-assistant]').textContent, /1\/2/);

  document.querySelector('[data-sale-sail-complete-activity="ssa_1"]').click();
  await waitFor(() => activityCompletions.length === 1);
  assert.equal(activityCompletions[0], 'ssa_1');
  await waitFor(() => !document.querySelector('[data-sale-sail-complete-activity="ssa_1"]'));

  const stepButton = await waitFor(() => document.querySelector('[data-sale-sail-checklist-item="agree_next_step"]'));
  stepButton.click();
  const stepModal = await waitFor(() => document.querySelector('.modal.show'));
  stepModal.querySelector('[data-sale-sail-checklist-modal-save]').click();
  await waitFor(() => checklistCalls.length === 1);
  assert.equal(checklistCalls[0].id, 'ssl_1');
  assert.equal(checklistCalls[0].itemId, 'agree_next_step');
  assert.equal(checklistCalls[0].done, undefined);
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Sale Sail companies and contacts prefill new leads with company profile and contact details', async () => {
  const companies = [{
    id: 'ssc_pref', name: 'Northstar Office Supply', status: 'prospect', website: 'https://northstar.example.test',
    industry: 'Office Supplies', phone: '+1-202-555-0100', city: 'Denver', country: 'United States',
    description: 'Regional office supply wholesaler', source: 'web', converted: false, contactCount: 1,
  }];
  const contacts = [{
    id: 'ssp_pref', companyId: 'ssc_pref', companyName: 'Northstar Office Supply', name: 'Jordan Reed',
    email: 'jordan.reed@northstar.example.test', phone: '+1-202-555-0101', jobTitle: 'Operations Manager',
    notes: 'Prefers a morning call', source: 'web', converted: false,
  }];
  const createdLeads = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailCompanies: async () => ({ items: companies, total: 1 }),
    listSaleSailContacts: async () => ({ items: contacts, total: 1 }),
    createSaleSailLead: async (payload) => {
      createdLeads.push(payload);
      return { id: `ssl_from_dir_${createdLeads.length}`, ...payload };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/companies', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-contact-lead="ssp_pref"]'));
  const contactActions = document.querySelector('[data-sale-sail-contact-lead="ssp_pref"]').parentElement;
  assert.ok(contactActions.classList.contains('flex-nowrap'), 'contact actions stay on one line');
  assert.ok(contactActions.querySelector('[data-sale-sail-edit-contact]') && contactActions.querySelector('[data-sale-sail-delete-contact]'));
  document.querySelector('[data-sale-sail-contact-lead="ssp_pref"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="companyName"]'));
  assert.equal(modal.querySelector('input[name="companyName"]').value, 'Northstar Office Supply');
  assert.equal(modal.querySelector('input[name="contactName"]').value, 'Jordan Reed');
  assert.equal(modal.querySelector('input[name="email"]').value, 'jordan.reed@northstar.example.test');
  assert.equal(modal.querySelector('input[name="phone"]').value, '+1-202-555-0101');
  assert.equal(modal.querySelector('input[name="jobTitle"]').value, 'Operations Manager');
  assert.equal(modal.querySelector('input[name="industry"]').value, 'Office Supplies');
  assert.equal(modal.querySelector('input[name="website"]').value, 'https://northstar.example.test');
  assert.equal(modal.querySelector('input[name="city"]').value, 'Denver');
  assert.equal(modal.querySelector('input[name="country"]').value, 'United States');
  assert.equal(modal.querySelector('textarea[name="companyDescription"]').value, 'Regional office supply wholesaler');
  assert.equal(modal.querySelector('textarea[name="contactNotes"]').value, 'Prefers a morning call');
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdLeads.length === 1);
  assert.equal(createdLeads[0].companyName, 'Northstar Office Supply');
  assert.equal(createdLeads[0].industry, 'Office Supplies');
  assert.equal(createdLeads[0].city, 'Denver');
  assert.equal(createdLeads[0].companyDescription, 'Regional office supply wholesaler');
  await waitFor(() => window.location.hash === '#/sale-sail/leads/ssl_from_dir_1');

  await renderSaleSailPage({ path: '/sale-sail/companies', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-company-lead="ssc_pref"]'));
  document.querySelector('[data-sale-sail-company-lead="ssc_pref"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="companyName"]'));
  assert.equal(modal.querySelector('input[name="companyName"]').value, 'Northstar Office Supply');
  assert.equal(modal.querySelector('input[name="industry"]').value, 'Office Supplies');
  assert.equal(modal.querySelector('input[name="contactName"]').value, '');
});

test('Sale Sail companies, contacts and activities support isolated CRUD and completion actions', async () => {
  const companies = [{
    id: 'ssc_1', name: 'Harbour Logistics', status: 'prospect', website: 'https://harbour.example', industry: 'Transport',
    phone: '+44 20 7946 0110', city: 'Bristol', country: 'United Kingdom', description: 'Regional haulier',
    source: 'manual', converted: false, contactCount: 1,
  }];
  const contacts = [{
    id: 'ssp_1', companyId: 'ssc_1', companyName: 'Harbour Logistics', name: 'Priya Nair', email: 'priya@harbour.example',
    phone: '+44 7700 900110', jobTitle: 'Operations Director', notes: 'Decision maker', converted: false,
  }];
  const activities = [{
    id: 'ssa_1', leadId: 'ssl_1', leadLabel: 'Harbour Logistics - Priya Nair', type: 'call', direction: 'outbound',
    subject: 'Cold call - first contact', body: 'Spoke to operations director.', done: false, createdAt: '2026-12-19T09:00:00Z',
  }, {
    id: 'ssa_2', leadId: 'ssl_2', leadLabel: 'Acme', type: 'email', direction: 'inbound',
    subject: 'Re: Pricing request', body: 'They asked about managed service pricing.', done: true, source: 'inbound_email', createdAt: '2026-12-19T10:00:00Z',
  }];
  const createdCompanies = [];
  const updatedCompanies = [];
  const deletedContacts = [];
  const createdContacts = [];
  const completedActivities = [];
  const createdActivities = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailCompanies: async () => ({ items: companies, total: companies.length }),
    listSaleSailContacts: async () => ({ items: contacts, total: contacts.length }),
    createSaleSailCompany: async (payload) => {
      createdCompanies.push(payload);
      const company = { id: 'ssc_new', source: 'manual', converted: false, contactCount: 0, ...payload };
      companies.push(company);
      return company;
    },
    updateSaleSailCompany: async (id, payload) => {
      updatedCompanies.push({ id, payload });
      const index = companies.findIndex((company) => company.id === id);
      companies[index] = { ...companies[index], ...payload };
      return companies[index];
    },
    deleteSaleSailContact: async (id) => {
      deletedContacts.push(id);
      const index = contacts.findIndex((contact) => contact.id === id);
      if (index >= 0) contacts.splice(index, 1);
      return { deleted: true, id };
    },
    createSaleSailContact: async (payload) => {
      createdContacts.push(payload);
      const contact = { id: 'ssp_new', converted: false, companyName: 'Harbour Logistics', ...payload };
      contacts.push(contact);
      return contact;
    },
    listSaleSailActivities: async () => ({ items: activities, total: activities.length }),
    completeSaleSailActivity: async (id) => {
      completedActivities.push(id);
      const index = activities.findIndex((activity) => activity.id === id);
      activities[index] = { ...activities[index], done: true, completedAt: '2026-12-19T11:00:00Z' };
      return activities[index];
    },
    createSaleSailActivity: async (payload) => {
      createdActivities.push(payload);
      const activity = { id: 'ssa_new', done: false, createdAt: '2026-12-19T12:00:00Z', ...payload };
      activities.push(activity);
      return activity;
    },
  });

  await renderSaleSailPage({ path: '/sale-sail/companies', query: {}, params: {} });
  const companyCard = await waitFor(() => document.querySelector('[data-sale-sail-company="ssc_1"]'));
  assert.ok(document.querySelector('#sale-sail-companies-table'));
  assert.ok(document.querySelector('#sale-sail-contacts-table'));
  for (const id of ['#sale-sail-companies-table', '#sale-sail-contacts-table']) {
    const table = document.querySelector(id);
    assert.ok(table.closest('.tt-card.tt-table-card'), `${id} uses a table card`);
    assert.ok(table.closest('.tt-card-body-flush'), `${id} uses a flush Bootstrap Table body`);
    assert.equal(table.closest('.table-responsive'), null, `${id} is not wrapped in table-responsive`);
  }
  assert.match(companyCard.textContent, /Harbour Logistics/);
  assert.match(companyCard.textContent, /Isolated in Sale Sail/);
  assert.match(companyCard.closest('tr').textContent, /1/);
  const contactCard = document.querySelector('[data-sale-sail-contact="ssp_1"]');
  assert.match(contactCard.textContent, /Priya Nair/);
  assert.match(contactCard.textContent, /Harbour Logistics/);

  document.querySelector('[data-sale-sail-new-company]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New prospect company/);
  modal.querySelector('input[name="name"]').value = 'Severn Retail';
  modal.querySelector('input[name="industry"]').value = 'Retail';
  modal.querySelector('input[name="city"]').value = 'Cardiff';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdCompanies.length === 1);
  assert.equal(createdCompanies[0].name, 'Severn Retail');
  assert.equal(createdCompanies[0].industry, 'Retail');
  await waitFor(() => document.querySelector('[data-sale-sail-company="ssc_new"]'));

  document.querySelector('[data-sale-sail-edit-company="ssc_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Edit Harbour Logistics/);
  await waitFor(() => modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Harbour Logistics');
  modal.querySelector('input[name="name"]').value = 'Harbour Logistics Ltd';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updatedCompanies.length === 1);
  assert.equal(updatedCompanies[0].id, 'ssc_1');
  assert.equal(updatedCompanies[0].payload.name, 'Harbour Logistics Ltd');
  await waitFor(() => document.querySelector('[data-sale-sail-company="ssc_1"]').textContent.includes('Harbour Logistics Ltd'));

  document.querySelector('[data-sale-sail-new-contact]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('select[name="companyId"]').value = 'ssc_1';
  modal.querySelector('input[name="name"]').value = 'Tom Reed';
  modal.querySelector('input[name="email"]').value = 'tom.reed@harbour.example';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdContacts.length === 1);
  assert.equal(createdContacts[0].companyId, 'ssc_1');
  assert.equal(createdContacts[0].name, 'Tom Reed');
  await waitFor(() => document.querySelector('[data-sale-sail-contact="ssp_new"]'));

  const deleteButton = await waitFor(() => document.querySelector('[data-sale-sail-delete-contact="ssp_1"]'));
  deleteButton.click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deletedContacts.length === 1);
  assert.equal(deletedContacts[0], 'ssp_1');
  await waitFor(() => !document.querySelector('[data-sale-sail-contact="ssp_1"]'));

  await renderSaleSailPage({ path: '/sale-sail/activities', query: {}, params: {} });
  const activityCard = await waitFor(() => document.querySelector('[data-sale-sail-activity="ssa_1"]'));
  assert.match(activityCard.textContent, /Cold call - first contact/);
  assert.match(document.querySelector('[data-sale-sail-activity="ssa_2"]').textContent, /Inbound email/);
  document.querySelector('[data-sale-sail-complete-activity="ssa_1"]').click();
  await waitFor(() => completedActivities.length === 1);
  assert.equal(completedActivities[0], 'ssa_1');
  await waitFor(() => !document.querySelector('[data-sale-sail-complete-activity="ssa_1"]'));

  document.querySelector('[data-sale-sail-log-activity]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="subject"]'));
  modal.querySelector('input[name="subject"]').value = 'Follow-up call booked';
  modal.querySelector('textarea[name="body"]').value = 'Booked a technical discovery session for Friday.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdActivities.length === 1);
  assert.equal(createdActivities[0].subject, 'Follow-up call booked');
  assert.equal(createdActivities[0].type, 'call');
  assert.equal(createdActivities[0].body, 'Booked a technical discovery session for Friday.');
});

test('Sale Sail pipeline lists/filters opportunities, creates them and manages checklist, edits and deletes in detail', async () => {
  const listCalls = [];
  const created = [];
  const baseOpp = {
    id: 'sso_1', leadId: 'ssl_1', name: 'Harbour managed service', companyName: 'Harbour Logistics',
    contactName: 'Priya Nair', email: 'priya@harbour.example', stage: 'proposal', amount: 24000, currency: 'GBP',
    probability: 60, weightedAmount: 14400, expectedCloseDate: '2030-06-30', ownerId: 'usr_rep',
    nextStep: 'Send proposal', notes: 'Pilot first', lostReason: '', closedAt: null,
    checklistDone: 1, checklistTotal: 2, checklistPercent: 50, checklistComplete: false,
    checklistState: {
      done: 1, total: 2, percent: 50, complete: false, next: 'agree_next_step', missing: ['agree_next_step'],
      items: [
        { id: 'confirm_impact', phase: 'Qualify', label: 'Confirm business impact', hint: 'Tie pain to outcomes.', done: true },
        { id: 'agree_next_step', phase: 'Advance', label: 'Agree the next step', hint: 'Secure a dated next action.', done: false },
      ],
    },
    activities: [], converted: false,
  };
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailOpportunities: async (params) => {
      listCalls.push(params);
      const items = [baseOpp].filter((opp) => (!params.stage || opp.stage === params.stage)
        && (!params.search || `${opp.name} ${opp.companyName}`.toLowerCase().includes(String(params.search).toLowerCase())));
      return { items, counts: { prospecting: 0, qualification: 0, proposal: 1, negotiation: 0, won: 0, lost: 0 } };
    },
    createSaleSailOpportunity: async (payload) => {
      created.push(payload);
      return { id: 'sso_new', ...payload };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/pipeline', query: {}, params: {} });
  const card = await waitFor(() => document.querySelector('[data-sale-sail-opportunity="sso_1"]'));
  assert.ok(document.querySelector('#sale-sail-opportunities-table'));
  assert.match(card.textContent, /Harbour managed service/);
  assert.match(card.closest('tr').textContent, /Probability\s*60%/);
  assert.match(card.closest('tr').textContent, /Checklist 1\/2/);
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="pipeline"].active'));
  document.querySelector('[data-sale-sail-stage-filter="proposal"]').click();
  await waitFor(() => listCalls.some((call) => call.stage === 'proposal'));

  document.querySelector('[data-sale-sail-new-opportunity]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New opportunity/);
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Severn Retail managed service';
  modal.querySelector('input[name="companyName"]').value = 'Severn Retail';
  modal.querySelector('input[name="amount"]').value = '36000';
  modal.querySelector('select[name="stage"]').value = 'qualification';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Severn Retail managed service');
  assert.equal(created[0].companyName, 'Severn Retail');
  assert.equal(created[0].amount, 36000);
  assert.equal(created[0].stage, 'qualification');
  await waitFor(() => window.location.hash === '#/sale-sail/opportunities/sso_new');

  let opp = { ...baseOpp };
  const checklistCalls = [];
  const updates = [];
  const deleted = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailOpportunity: async () => opp,
    updateSaleSailOpportunityChecklist: async (id, itemId, done, fields) => {
      checklistCalls.push({ id, itemId, done, fields });
      opp = {
        ...opp, checklistDone: 2, checklistPercent: 100, checklistComplete: true,
        checklistState: { ...opp.checklistState, done: 2, percent: 100, complete: true, next: null, missing: [],
          items: opp.checklistState.items.map((item) => (item.id === itemId ? { ...item, done } : item)) },
      };
      return opp;
    },
    updateSaleSailOpportunity: async (id, payload) => {
      updates.push({ id, payload });
      opp = { ...opp, ...payload };
      return opp;
    },
    deleteSaleSailOpportunity: async (id) => {
      deleted.push(id);
      return { deleted: true, id };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/opportunities/sso_1', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-opportunity-detail="sso_1"]'));
  assert.equal(document.querySelector('[data-page-title]').textContent, 'Harbour managed service');
  assert.match(document.querySelector('[data-sale-sail-opportunity-detail="sso_1"]').textContent, /Harbour Logistics/);
  assert.match(document.querySelector('[data-sale-sail-opportunity-detail="sso_1"]').textContent, /GBP 24,000\.00/);
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="pipeline"].active'));

  assert.equal(document.querySelector('[data-sale-sail-opportunity-detail="sso_1"] [data-sale-sail-assistant]'), null, 'opportunity detail has no prep assistant');

  document.querySelector('[data-sale-sail-edit-opportunity]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Edit opportunity/);
  await waitFor(() => modal.querySelector('input[name="name"]'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Harbour managed service');
  modal.querySelector('select[name="stage"]').value = 'negotiation';
  modal.querySelector('input[name="nextStep"]').value = 'Agree contract terms';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'sso_1');
  assert.equal(updates[0].payload.stage, 'negotiation');
  assert.equal(updates[0].payload.nextStep, 'Agree contract terms');
  await waitFor(() => document.querySelector('[data-sale-sail-opportunity-detail="sso_1"]').textContent.includes('Negotiation'));

  document.querySelector('[data-sale-sail-delete-opportunity]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deleted.length === 1);
  assert.equal(deleted[0], 'sso_1');
  await waitFor(() => window.location.hash === '#/sale-sail/pipeline');
});

test('Sale Sail price offers show monetary history and approval workflow on lead and opportunity workspaces', async () => {
  const offerBase = { leadId: 'ssl_1', opportunityId: 'sso_1', currency: 'GBP', notes: 'Scope', bodyText: 'Offer wording for Harbour Logistics.', offerType: 'formal', offerTypeLabel: 'Formal offer', offerTypeRequiresPdf: true, createdAt: '2026-12-20T10:00:00Z', updatedAt: '2026-12-20T10:00:00Z', opportunityName: 'Harbour managed service', leadLabel: 'Harbour Logistics - Priya Nair' };
  let lead = {
    ...makeLead(false),
    permissions: { canManage: true, canAssign: true, canClaim: false, canApproveOffers: true, canTransfer: true },
    offers: [
      { ...offerBase, id: 'ssf_2', title: 'Revised managed desk offer', amount: 24500.5, status: 'pending_approval', notes: 'Adds out-of-hours cover.', attachments: [{ id: 'att_pdf_2', filename: 'revised-offer.pdf', mime: 'application/pdf', extension: 'pdf' }], submittedByName: 'Dana Rep', submittedAt: '2026-12-20T08:00:00Z', permissions: { canEdit: false, canDelete: false, canSubmit: false, canApprove: true, canRequestChanges: true }, access: { read: true, update: false, delete: false, submit: false, approve: true, request_changes: true, send: false, mark_accepted: false, mark_declined: false, supersede: false } },
      { ...offerBase, id: 'ssf_1', title: 'Initial managed desk offer', amount: 22000, status: 'draft', notes: 'Earlier scope.', permissions: { canEdit: true, canDelete: true, canSubmit: true, canApprove: false, canRequestChanges: false }, access: { read: true, update: true, delete: true, submit: true, approve: false, request_changes: false, send: false, mark_accepted: false, mark_declined: false, supersede: false } },
    ],
  };
  const createdOffers = [];
  const updatedOffers = [];
  const deletedOffers = [];
  const submittedOffers = [];
  const approvedOffers = [];
  const changeRequests = [];
  const offerUploads = [];
  const deletedAttachments = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    uploadAttachment: async (entityType, entityId, file) => { offerUploads.push({ entityType, entityId, file }); return { id: 'att_new', filename: file.name }; },
    deleteAttachment: async (id) => { deletedAttachments.push(id); return { deleted: true, id }; },
    createSaleSailOffer: async (payload) => {
      createdOffers.push(payload);
      const offer = { ...offerBase, id: 'ssf_new', status: 'draft', ...payload, amount: Number(payload.amount), permissions: { canEdit: true, canDelete: true, canSubmit: true }, access: { read: true, update: true, delete: true, submit: true, approve: false, request_changes: false, send: false, mark_accepted: false, mark_declined: false, supersede: false } };
      lead = { ...lead, offers: [offer, ...lead.offers] };
      return offer;
    },
    submitSaleSailOffer: async (id) => {
      submittedOffers.push(id);
      lead = { ...lead, offers: lead.offers.map((offer) => offer.id === id ? { ...offer, status: 'pending_approval', submittedByName: 'Dana Rep', permissions: { canEdit: false, canDelete: false, canApprove: true, canRequestChanges: true }, access: { ...offer.access, update: false, delete: false, submit: false, approve: true, request_changes: true } } : offer) };
      return lead.offers.find((offer) => offer.id === id);
    },
    approveSaleSailOffer: async (id, payload) => {
      approvedOffers.push({ id, payload });
      lead = { ...lead, offers: lead.offers.map((offer) => offer.id === id ? { ...offer, status: 'prepared', decisionNote: payload.decisionNote || '', decidedByName: 'Morgan Manager', selfApproved: true, permissions: { canSendOffer: true, canSupersede: true, canEdit: false, canDelete: false }, access: { ...offer.access, approve: false, request_changes: false, send: true, supersede: true } } : offer) };
      return lead.offers.find((offer) => offer.id === id);
    },
    requestChangesSaleSailOffer: async (id, payload) => {
      changeRequests.push({ id, payload });
      lead = { ...lead, offers: lead.offers.map((offer) => offer.id === id ? { ...offer, status: 'changes_requested', decisionNote: payload.decisionNote, permissions: { canEdit: true, canDelete: true, canSubmit: true }, access: { ...offer.access, update: true, delete: true, submit: true, approve: false, request_changes: false } } : offer) };
      return lead.offers.find((offer) => offer.id === id);
    },
    updateSaleSailOffer: async (id, payload) => {
      updatedOffers.push({ id, payload });
      lead = { ...lead, offers: lead.offers.map((offer) => offer.id === id ? { ...offer, ...payload, amount: payload.amount === undefined ? offer.amount : Number(payload.amount) } : offer) };
      return lead.offers.find((offer) => offer.id === id);
    },
    deleteSaleSailOffer: async (id) => {
      deletedOffers.push(id);
      lead = { ...lead, offers: lead.offers.filter((offer) => offer.id !== id) };
      return { deleted: true, id };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  let leadOffers = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"] [data-sale-sail-offers]'));
  assert.match(leadOffers.textContent, /Offers & price history/);
  assert.match(leadOffers.textContent, /Latest GBP 24,500\.50/);
  const pendingOffer = leadOffers.querySelector('[data-sale-sail-offer="ssf_2"]');
  assert.match(pendingOffer.textContent, /Formal offer/);
  assert.match(pendingOffer.textContent, /Pending Approval/);
  assert.match(pendingOffer.textContent, /Submitted by Dana Rep/);
  assert.match(pendingOffer.querySelector('[data-sale-sail-offer-wording]').textContent, /Offer wording for Harbour Logistics\./);
  assert.ok(pendingOffer.querySelector('[data-sale-sail-offer-attachment="att_pdf_2"]'), 'offer card exposes the offer PDF download');
  assert.ok(pendingOffer.querySelector('[data-sale-sail-approve-offer="ssf_2"]'));
  assert.ok(pendingOffer.querySelector('[data-sale-sail-request-changes-offer="ssf_2"]'));
  const draftOffer = leadOffers.querySelector('[data-sale-sail-offer="ssf_1"]');
  assert.match(draftOffer.textContent, /Initial managed desk offer[\s\S]*Draft[\s\S]*GBP 22,000\.00/);
  assert.ok(draftOffer.querySelector('[data-sale-sail-submit-offer="ssf_1"]'));

  document.querySelector('[data-sale-sail-quick-activity="offering"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New offer/);
  await waitFor(() => modal.querySelector('input[name="title"]'));
  assert.equal(modal.querySelector('input[name="title"]').value, 'Harbour Logistics - offer');
  assert.equal(modal.querySelector('select[name="currency"]').value, 'GBP');
  assert.equal(modal.querySelector('select[name="offerType"]').value, 'formal');
  assert.equal(modal.querySelector('select[name="status"]'), null, 'offer form relies on the approval workflow instead of a free status field');
  const wordingInput = modal.querySelector('textarea[name="bodyText"]');
  assert.ok(wordingInput, 'offer modal includes the wording field');
  assert.match(wordingInput.value, /Harbour Logistics/, 'offering wording is prefilled from the offering template');
  modal.querySelector('input[name="title"]').value = 'Final managed desk offer';
  modal.querySelector('input[name="amount"]').value = '25250';
  wordingInput.value = 'Final offer wording for Priya.';
  modal.querySelector('textarea[name="notes"]').value = 'Final scope for signature.';
  const newPdfInput = modal.querySelector('[data-sale-sail-offer-pdf]');
  assert.ok(newPdfInput, 'offer modal includes the PDF attachment input');
  const newPdf = new File(['%PDF-1.4 final offer'], 'final-offer.pdf', { type: 'application/pdf' });
  Object.defineProperty(newPdfInput, 'files', { value: [newPdf], configurable: true });
  newPdfInput.dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdOffers.length === 1);
  assert.equal(createdOffers[0].leadId, undefined, 'offer payload is opportunity-backed; lead is derived server-side');
  assert.equal(createdOffers[0].opportunityId, 'sso_1');
  assert.equal(createdOffers[0].offerType, 'formal');
  assert.equal(createdOffers[0].title, 'Final managed desk offer');
  assert.equal(createdOffers[0].amount, 25250);
  assert.equal(createdOffers[0].currency, 'GBP');
  assert.equal(createdOffers[0].bodyText, 'Final offer wording for Priya.');
  assert.equal(createdOffers[0].status, undefined);
  await waitFor(() => offerUploads.length === 1);
  assert.equal(offerUploads[0].entityType, 'sale_sail_offer');
  assert.equal(offerUploads[0].entityId, 'ssf_new');
  assert.equal(offerUploads[0].file.name, 'final-offer.pdf');
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_new"]'));

  document.querySelector('[data-sale-sail-submit-offer="ssf_1"]').click();
  await waitFor(() => submittedOffers.includes('ssf_1'));
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_1"]').textContent.includes('Pending Approval'));

  document.querySelector('[data-sale-sail-approve-offer="ssf_2"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Approve offer/);
  modal.querySelector('[data-sale-sail-decision-note]').value = 'Good negotiated price';
  modal.querySelector('[data-sale-sail-decision-submit]').click();
  await waitFor(() => approvedOffers.length === 1);
  assert.equal(approvedOffers[0].id, 'ssf_2');
  assert.equal(approvedOffers[0].payload.decisionNote, 'Good negotiated price');
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_2"]').textContent.includes('Prepared'));
  assert.match(document.querySelector('[data-sale-sail-offer="ssf_2"]').textContent, /Self-approved - sole eligible approver/);

  document.querySelector('[data-sale-sail-request-changes-offer="ssf_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Request changes/);
  modal.querySelector('[data-sale-sail-decision-submit]').click();
  await waitFor(() => !modal.querySelector('[data-sale-sail-decision-error]').classList.contains('d-none'));
  assert.equal(changeRequests.length, 0, 'change requests require a note');
  modal.querySelector('[data-sale-sail-decision-note]').value = 'Update discount justification';
  modal.querySelector('[data-sale-sail-decision-submit]').click();
  await waitFor(() => changeRequests.length === 1);
  assert.equal(changeRequests[0].payload.decisionNote, 'Update discount justification');
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_1"]').textContent.includes('Changes Requested'));

  // Opportunity detail shows its own price history: edit draft, mark prepared offer sent and delete a draft.
  let opp = {
    id: 'sso_1', leadId: 'ssl_1', name: 'Harbour managed service', companyName: 'Harbour Logistics',
    contactName: 'Priya Nair', email: 'priya@harbour.example', stage: 'proposal', amount: 24000, currency: 'GBP',
    probability: 60, weightedAmount: 14400, expectedCloseDate: '2030-06-30', ownerId: 'usr_rep',
    nextStep: 'Send proposal', notes: 'Pilot first', lostReason: '', closedAt: null,
    checklistDone: 1, checklistTotal: 2, checklistPercent: 50, checklistComplete: false,
    checklistState: { done: 1, total: 2, percent: 50, complete: false, next: 'agree_next_step', missing: ['agree_next_step'], items: [] },
    activities: [], converted: false,
    permissions: { canManage: true, canAssign: true, canClaim: false, canApproveOffers: true, canTransfer: true },
    offers: [
      { ...offerBase, id: 'ssf_prepared', title: 'Approved managed desk offer', amount: 25250, status: 'prepared', notes: 'Approved scope.', permissions: { canSendOffer: true, canSupersede: true, canEdit: false, canDelete: false }, access: { read: true, update: false, delete: false, submit: false, approve: false, request_changes: false, send: true, mark_accepted: false, mark_declined: false, supersede: true } },
      { ...offerBase, id: 'ssf_draft', title: 'Draft managed desk offer', amount: 22000, status: 'draft', notes: 'Draft scope.', attachments: [{ id: 'att_draft_old', filename: 'draft-offer.pdf', mime: 'application/pdf', extension: 'pdf' }], permissions: { canEdit: true, canDelete: true, canSubmit: true }, access: { read: true, update: true, delete: true, submit: true, approve: false, request_changes: false, send: false, mark_accepted: false, mark_declined: false, supersede: false } },
    ],
  };
  const oppOfferUploads = [];
  const oppSentOffers = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailOpportunity: async () => opp,
    uploadAttachment: async (entityType, entityId, file) => { oppOfferUploads.push({ entityType, entityId, file }); return { id: 'att_new', filename: file.name }; },
    sendSaleSailOffer: async (id) => {
      oppSentOffers.push(id);
      opp = { ...opp, offers: opp.offers.map((offer) => (offer.id === id ? { ...offer, status: 'sent', sentAt: '2026-12-20T11:00:00Z', sentByName: 'Dana Rep', recipientEmail: 'priya@harbour.example', mailStatus: 'queued', permissions: { canMarkAccepted: true, canMarkDeclined: true, canSupersede: true }, access: { ...offer.access, send: false, mark_accepted: true, mark_declined: true, supersede: true } } : offer)) };
      return opp.offers.find((offer) => offer.id === id);
    },
    updateSaleSailOffer: async (id, payload) => {
      updatedOffers.push({ id, payload });
      opp = { ...opp, offers: opp.offers.map((offer) => (offer.id === id ? { ...offer, ...payload, amount: payload.amount === undefined ? offer.amount : Number(payload.amount) } : offer)) };
      return opp.offers.find((offer) => offer.id === id);
    },
    deleteSaleSailOffer: async (id) => {
      deletedOffers.push(id);
      opp = { ...opp, offers: opp.offers.filter((offer) => offer.id !== id) };
      return { deleted: true, id };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/opportunities/sso_1', query: {}, params: {} });
  let oppOffers = await waitFor(() => document.querySelector('[data-sale-sail-opportunity-detail="sso_1"] [data-sale-sail-offers]'));
  assert.match(oppOffers.textContent, /Latest GBP 25,250\.00/);
  assert.match(oppOffers.textContent, /GBP 25,250\.00[\s\S]*GBP 22,000\.00/);
  assert.ok(oppOffers.querySelector('[data-sale-sail-new-offer]'), 'opportunity offers card keeps the single New offer action');
  assert.equal(document.querySelector('[data-sale-sail-opportunity-detail="sso_1"] [data-sale-sail-quick-activity="offering"]'), null, 'opportunity page has no duplicate Offering quick action');
  oppOffers.querySelector('[data-sale-sail-edit-offer="ssf_draft"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Edit offer - Draft managed desk offer/);
  await waitFor(() => modal.querySelector('input[name="amount"]'));
  assert.equal(modal.querySelector('input[name="amount"]').value, '22000');
  assert.equal(modal.querySelector('textarea[name="bodyText"]').value, 'Offer wording for Harbour Logistics.');
  assert.equal(modal.querySelector('select[name="opportunityId"]').value, 'sso_1');
  modal.querySelector('input[name="amount"]').value = '21500';
  modal.querySelector('textarea[name="bodyText"]').value = 'Updated offer wording.';
  const replacePdfInput = modal.querySelector('[data-sale-sail-offer-pdf]');
  const replacementPdf = new File(['%PDF-1.4 replacement offer'], 'updated-offer.pdf', { type: 'application/pdf' });
  Object.defineProperty(replacePdfInput, 'files', { value: [replacementPdf], configurable: true });
  replacePdfInput.dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updatedOffers.some((row) => row.id === 'ssf_draft' && row.payload.amount === 21500));
  assert.equal(updatedOffers.find((row) => row.id === 'ssf_draft').payload.bodyText, 'Updated offer wording.');
  await waitFor(() => oppOfferUploads.length === 1);
  assert.equal(oppOfferUploads[0].entityType, 'sale_sail_offer');
  assert.equal(oppOfferUploads[0].entityId, 'ssf_draft');
  await waitFor(() => deletedAttachments.includes('att_draft_old'));
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_draft"]').textContent.includes('GBP 21,500\.00'));

  assert.equal(document.querySelector('[data-sale-sail-offer-status="sent"]'), null, 'approved offers do not show a fake Mark sent button');
  const sendOfferButton = await waitFor(() => document.querySelector('[data-sale-sail-send-offer="ssf_prepared"]'));
  assert.match(sendOfferButton.textContent, /Send offer/);
  sendOfferButton.click();
  await waitFor(() => oppSentOffers.includes('ssf_prepared'));
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_prepared"]').textContent.includes('Sent'));
  assert.match(document.querySelector('[data-sale-sail-offer="ssf_prepared"]').textContent, /Email queued/);
  assert.match(document.querySelector('[data-sale-sail-offer="ssf_prepared"] [data-sale-sail-offer-delivery]').textContent, /Emailed to priya@harbour\.example by Dana Rep/);

  document.querySelector('[data-sale-sail-delete-offer="ssf_draft"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deletedOffers.includes('ssf_draft'));
  await waitFor(() => document.querySelector('[data-sale-sail-offer="ssf_draft"]') === null);
});

test('Sale Sail ownership scopes lists and detail, exposes unassigned claim/assign controls and owner filters', async () => {
  const leadUnassigned = {
    ...makeLead(false), id: 'ssl_unassigned', companyName: 'Unassigned Co', contactName: 'Uma Unclaimed',
    ownerId: null, ownerName: '',
    permissions: { canManage: false, canAssign: true, canClaim: true, canApproveOffers: false, canTransfer: false },
    access: { read: true, manage: false, update: false, claim: true, assign: true, transfer: false },
    offers: [], opportunities: [],
  };
  const claimed = [];
  const assigned = [];
  const listCalls = [];
  const opportunityCalls = [];
  let currentLead = leadUnassigned;
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailLeads: async (params) => {
      listCalls.push(params);
      return { items: [{ ...currentLead, permissions: currentLead.permissions, access: currentLead.access }], total: 1, counts: { new: 1 }, reminderCounts: { overdue: 0, stale: 0 }, ownerFilter: params.ownerId || '' };
    },
    claimSaleSailLead: async (id) => {
      claimed.push(id);
      currentLead = { ...currentLead, ownerId: 'usr_demo', ownerName: 'Dana Demo', permissions: { canManage: true, canAssign: true, canClaim: false }, access: { read: true, manage: true, update: true, claim: false, assign: true, transfer: true } };
      return currentLead;
    },
    assignSaleSailLead: async (id, payload) => {
      assigned.push({ id, payload });
      currentLead = { ...currentLead, ownerId: payload.ownerId || null, ownerName: payload.ownerId ? 'Dana Rep' : '' };
      return currentLead;
    },
    getSaleSailLead: async () => currentLead,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: { outboundAccounts: [], canSend: false } }),
    listSaleSailOpportunities: async (params) => {
      opportunityCalls.push(params);
      return { items: [], counts: {}, ownerFilter: params.ownerId || '' };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads', query: { ownerId: 'unassigned' }, params: {} });
  const table = await waitFor(() => document.querySelector('#sale-sail-leads-table'));
  assert.equal(listCalls[0].ownerId, 'unassigned', 'lead list passes the owner filter from the route query');
  assert.ok(table.textContent.includes('Unassigned') || document.querySelector('[data-sale-sail-leads]').textContent.includes('Unassigned'));
  const ownerFilter = document.querySelector('[data-sale-sail-leads-owner-filter]');
  assert.ok(ownerFilter);
  ownerFilter.value = 'me';
  ownerFilter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => listCalls.some((call) => call.ownerId === 'me'));
  const claimButton = await waitFor(() => document.querySelector('[data-sale-sail-claim-lead="ssl_unassigned"]'));
  claimButton.click();
  await waitFor(() => claimed.includes('ssl_unassigned'));

  currentLead = leadUnassigned;
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_unassigned', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_unassigned"]'));
  assert.ok(document.querySelector('[data-sale-sail-claim-lead-detail]'), 'unassigned lead detail offers Claim lead');
  assert.equal(document.querySelector('[data-sale-sail-edit-lead]'), null, 'unassigned lead hides edit until claimed');
  const assignSelect = document.querySelector('[data-sale-sail-assign-lead]');
  assert.ok(assignSelect, 'manager sees owner assignment control on lead detail');
  assignSelect.value = '';
  document.querySelector('[data-sale-sail-assign-lead-save]').click();
  await waitFor(() => assigned.length === 1);

  await renderSaleSailPage({ path: '/sale-sail/pipeline', query: { ownerId: 'me' }, params: {} });
  await waitFor(() => opportunityCalls.length === 1);
  assert.equal(opportunityCalls[0].ownerId, 'me', 'pipeline list passes the owner filter');
  const pipelineOwner = document.querySelector('[data-sale-sail-pipeline-owner-filter]');
  assert.ok(pipelineOwner);
  pipelineOwner.value = 'unassigned';
  pipelineOwner.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => opportunityCalls.some((call) => call.ownerId === 'unassigned'));
});

test('Sale Sail lead and opportunity details show the owner once and keep a non-sales current owner selectable', async () => {
  const legacyLead = {
    ...makeLead(false),
    ownerId: 'usr_legacy', ownerName: 'Legacy Owner',
    permissions: { canManage: true, canAssign: true, canClaim: false, canApproveOffers: false, canTransfer: false },
    offers: [], opportunities: [],
  };
  const legacyOpp = {
    id: 'sso_legacy', leadId: 'ssl_1', name: 'Legacy opportunity', companyName: 'Harbour Logistics',
    contactName: 'Priya Nair', email: 'priya@harbour.example', stage: 'proposal', amount: 24000, currency: 'GBP',
    probability: 60, weightedAmount: 14400, expectedCloseDate: '2030-06-30', ownerId: 'usr_legacy', ownerName: 'Legacy Owner',
    nextStep: 'Send proposal', notes: '', lostReason: '', closedAt: null, checklistComplete: false,
    checklistState: { done: 0, total: 1, percent: 0, complete: false, next: 'confirm', missing: ['confirm'], items: [] },
    activities: [], offers: [], converted: false,
    permissions: { canManage: true, canAssign: true, canClaim: false },
  };
  let activeLead = legacyLead;
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => activeLead,
    getSaleSailOpportunity: async () => legacyOpp,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: { outboundAccounts: [], canSend: false } }),
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  let detail = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"]'));
  let ownerSelect = detail.querySelector('[data-sale-sail-assign-lead]');
  assert.equal(ownerSelect.value, 'usr_legacy');
  assert.match(ownerSelect.querySelector('option:checked').textContent, /Legacy Owner/);
  assert.equal((detail.textContent.match(/Legacy Owner/g) || []).length, 1, 'legacy owner is shown once in the lead owner field');
  assert.equal(detail.querySelectorAll('[data-sale-sail-assign-lead]').length, 1);

  activeLead = makeLead(false);
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  detail = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"]'));
  ownerSelect = detail.querySelector('[data-sale-sail-assign-lead]');
  assert.equal(ownerSelect.value, 'usr_rep');
  assert.equal((detail.textContent.match(/Dana Rep/g) || []).length, 1, 'active owner is not duplicated before the assign select');
  assert.doesNotMatch(detail.textContent, /Dana Rep[\s\S]*Dana Rep/);

  await renderSaleSailPage({ path: '/sale-sail/opportunities/sso_legacy', query: {}, params: {} });
  const oppDetail = await waitFor(() => document.querySelector('[data-sale-sail-opportunity-detail="sso_legacy"]'));
  const oppOwner = oppDetail.querySelector('[data-sale-sail-assign-opportunity]');
  assert.equal(oppOwner.value, 'usr_legacy');
  assert.match(oppOwner.querySelector('option:checked').textContent, /Legacy Owner/);
  assert.equal((oppDetail.textContent.match(/Legacy Owner/g) || []).length, 1);
});

test('Sale Sail manager approvals queue lists only offers and reports owner/team filters render and act', async () => {
  const approvedOffers = [];
  const reportCalls = [];
  const pendingOffer = {
    id: 'ssf_pending', leadId: 'ssl_1', opportunityId: 'sso_1', title: 'Pending offer', amount: 25000, currency: 'GBP',
    offerType: 'formal', offerTypeLabel: 'Formal offer', offerTypeRequiresPdf: true,
    bodyText: 'Offer wording the manager must review.', status: 'pending_approval', notes: 'Waiting',
    createdAt: '2026-12-20T10:00:00Z', updatedAt: '2026-12-20T10:00:00Z', submittedByName: 'Dana Rep', submittedAt: '2026-12-20T09:00:00Z',
    attachments: [{ id: 'att_pending', filename: 'pending-offer.pdf', mime: 'application/pdf', extension: 'pdf' }],
    permissions: { canEdit: false, canDelete: false, canSubmit: false, canApprove: true, canRequestChanges: true },
    access: { read: true, update: false, delete: false, submit: false, approve: true, request_changes: true, send: false, mark_accepted: false, mark_declined: false, supersede: false },
  };
  const reportsPayload = {
    leads: { total: 4, converted: 2, conversionRate: 50, bySource: [{ source: 'outbound_call', total: 4, converted: 2 }] },
    opportunities: { total: 2, won: 1, lost: 0, winRate: 100, winReasons: [{ reason: 'Best fit', count: 1 }], lossReasons: [] },
    pipeline: [{ stage: 'proposal', count: 1, byCurrency: [{ currency: 'GBP', value: 24000, weighted: 12000 }] }],
    checklist: { percent: 75 },
    forecast: [{ month: '2030-06', count: 1, byCurrency: [{ currency: 'GBP', value: 24000, weighted: 12000 }] }],
    byOwner: [{
      ownerId: 'usr_rep', ownerName: 'Dana Rep',
      leads: { total: 3, converted: 2, conversionRate: 67 },
      opportunities: { total: 2, open: 1, won: 1, lost: 0, winRate: 100, byCurrency: [{ currency: 'GBP', value: 24000, weighted: 12000 }] },
      activities: { total: 6, calls: 3, emails: 2, offers: 1 },
    }],
    ownerFilter: '',
  };
  stubDataSource({
    listSaleSailOffers: async (params) => ({ items: params.status === 'pending_approval' ? [pendingOffer] : [], total: 1 }),
    listSaleSailMailThreads: async () => { throw new Error('The offer approvals queue must not load mail.'); },
    approveSaleSailOffer: async (id, payload) => {
      approvedOffers.push({ id, payload });
      pendingOffer.status = 'prepared';
      pendingOffer.permissions = { canSendOffer: true };
      pendingOffer.access = { ...pendingOffer.access, approve: false, request_changes: false, send: true };
      return pendingOffer;
    },
    requestChangesSaleSailOffer: async () => pendingOffer,
    submitSaleSailOffer: async () => pendingOffer,
    deleteSaleSailOffer: async () => ({ deleted: true }),
    updateSaleSailOffer: async () => pendingOffer,
    getSaleSailReports: async (params) => {
      reportCalls.push(params);
      return { ...reportsPayload, ownerFilter: params.ownerId || '' };
    },
  });

  await renderSaleSailPage({ path: '/sale-sail/approvals', query: {}, params: {} });
  const approvals = await waitFor(() => document.querySelector('[data-sale-sail-approvals]'));
  const offerCard = approvals.querySelector('[data-sale-sail-offer="ssf_pending"]');
  assert.ok(offerCard);
  assert.match(offerCard.querySelector('[data-sale-sail-offer-wording]').textContent, /Offer wording the manager must review\./);
  assert.ok(offerCard.querySelector('[data-sale-sail-offer-attachment="att_pending"]'), 'approver can download the offer PDF');
  assert.ok(approvals.querySelector('[data-sale-sail-approve-offer="ssf_pending"]'));
  assert.equal(approvals.querySelector('[data-sale-sail-approvals-mail]'), null, 'approvals queue has no mail section');
  assert.equal(approvals.querySelector('[data-sale-sail-mail-approve]'), null, 'mail is not approved from the offers queue');
  approvals.querySelector('[data-sale-sail-approve-offer="ssf_pending"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('[data-sale-sail-decision-note]').value = 'Looks good';
  modal.querySelector('[data-sale-sail-decision-submit]').click();
  await waitFor(() => approvedOffers.length === 1);
  assert.equal(approvedOffers[0].id, 'ssf_pending');
  assert.equal(approvedOffers[0].payload.decisionNote, 'Looks good');

  await renderSaleSailPage({ path: '/sale-sail/reports', query: {}, params: {} });
  const reports = await waitFor(() => document.querySelector('[data-sale-sail-reports]'));
  assert.match(reports.querySelector('[data-sale-sail-report-forecast]').textContent, /2030-06[\s\S]*GBP 24,000\.00[\s\S]*GBP 12,000\.00/);
  assert.match(reports.querySelector('[data-sale-sail-report-owners]').textContent, /Dana Rep[\s\S]*67%[\s\S]*3 calls - 2 emails - 1 offers/);
  for (const selector of ['[data-sale-sail-report-forecast]', '[data-sale-sail-report-owners]', '[data-sale-sail-report-sources]', '[data-sale-sail-report-pipeline]', '[data-sale-sail-report-win-reasons]', '[data-sale-sail-report-loss-reasons]']) {
    const table = reports.querySelector(selector);
    assert.ok(table.classList.contains('tt-table'), `Sale Sail report plain table ${selector} uses tt-table`);
    assert.ok(table.closest('.tt-card-body') && !table.closest('.tt-card-body').classList.contains('tt-card-body-flush'), 'Sale Sail report tables stay in padded card bodies');
  }
  const reportOwner = reports.querySelector('[data-sale-sail-report-owner-filter]');
  assert.ok(reportOwner);
  reportOwner.value = 'usr_rep';
  reportOwner.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => reportCalls.some((call) => call.ownerId === 'usr_rep'));
});

test('Sale Sail renders granted Tiny Tickets customers and reports, with clear permission and grant errors', async () => {
  let customersPayload = {
    source: 'tiny_tickets',
    organisations: [{ id: 'org_1', name: 'Harbour Logistics', code: 'HARB', status: 'active', accountManagerName: 'Alex Morgan', primaryContactName: 'Priya Nair' }],
    contacts: [{ id: 'ctc_1', name: 'Priya Nair', email: 'priya@harbour.example', organisationName: 'Harbour Logistics' }],
    contracts: [{ id: 'ctr_1', name: 'Managed service desk agreement', reference: 'CTR-2026-014', organisationName: 'Harbour Logistics', status: 'draft', endDate: null }],
    counts: { organisations: 1, contacts: 1, contracts: 1 },
  };
  const reportsPayload = {
    leads: { total: 4, converted: 1, conversionRate: 25, bySource: [{ source: 'outbound_call', total: 3, converted: 1 }, { source: 'inbound_email', total: 1, converted: 0 }] },
    opportunities: { total: 2, open: 1, won: 1, lost: 0, winRate: 50, openValue: 24000, weightedValue: 12000, wonValue: 6000 },
    pipeline: [
      { stage: 'prospecting', count: 0, byCurrency: [] },
      { stage: 'proposal', count: 1, byCurrency: [{ currency: 'GBP', value: 24000, weighted: 12000 }] },
      { stage: 'won', count: 1, byCurrency: [{ currency: 'GBP', value: 6000, weighted: 6000 }] },
    ],
    checklist: { percent: 60, leadsComplete: 1, opportunitiesComplete: 1, total: 2 },
  };
  stubDataSource({
    getSaleSailCustomers: async () => customersPayload,
    getSaleSailReports: async () => reportsPayload,
  });

  await renderSaleSailPage({ path: '/sale-sail/customers', query: {}, params: {} });
  const customersEl = await waitFor(() => document.querySelector('[data-sale-sail-customers]'));
  assert.ok(customersEl.querySelector('[data-sale-sail-tt-organisation="org_1"]'));
  assert.match(customersEl.querySelector('[data-sale-sail-tt-organisation="org_1"]').textContent, /Harbour Logistics/);
  assert.match(customersEl.querySelector('[data-sale-sail-tt-contact="ctc_1"]').textContent, /Priya Nair/);
  assert.match(customersEl.querySelector('[data-sale-sail-tt-contract="ctr_1"]').textContent, /CTR-2026-014/);
  assert.match(customersEl.textContent, /Source: Tiny Tickets/);
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="customers"].active'));

  stubDataSource({
    getSaleSailCustomers: async () => { throw new Error('Missing cross-app grant scope contracts:read.'); },
  });
  await renderSaleSailPage({ path: '/sale-sail/customers', query: {}, params: {} });
  const customerError = await waitFor(() => document.querySelector('[data-sale-sail-customers-error]'));
  assert.match(customerError.textContent, /Missing cross-app grant scope contracts:read/);

  await renderSaleSailPage({ path: '/sale-sail/reports', query: {}, params: {} });
  const reportsEl = await waitFor(() => document.querySelector('[data-sale-sail-reports]'));
  assert.match(reportsEl.textContent, /Lead conversion by source/);
  assert.match(reportsEl.querySelector('[data-sale-sail-report-sources]').textContent, /Outbound cold call[\s\S]*33%/);
  assert.match(reportsEl.querySelector('[data-sale-sail-report-pipeline]').textContent, /Proposal[\s\S]*24,000\.00/);
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="reports"].active'));

  stubDataSource({
    getSaleSailReports: async () => { throw new Error('You do not have permission to view Sale Sail reports.'); },
  });
  await renderSaleSailPage({ path: '/sale-sail/reports', query: {}, params: {} });
  const reportsError = await waitFor(() => document.querySelector('[data-sale-sail-reports-error]'));
  assert.match(reportsError.textContent, /Sale Sail reports are unavailable[\s\S]*do not have permission/);

  store.state.permissions = ['app:sale_sail:manage'];
  await renderSaleSailPage({ path: '/sale-sail', query: {}, params: {} });
  await waitFor(() => document.querySelector('#app').textContent.includes('does not include permission to view Sale Sail'));
  assert.equal(document.querySelector('.tt-sidebar'), null, 'access-denied page hides the Sale Sail sidebar');
  assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.equal(document.querySelector('[data-error-page]')?.dataset.errorCode, '403');
  assert.ok(saleSailModule.routes.filter((route) => route.path.startsWith('/sale-sail')).every((route) => route.permissions.includes('app:sale_sail:view')));
});

test('Sale Sail lead preparation checklist fields, next action and quick activities save from the lead workspace', async () => {
  let lead = {
    ...makeLead(false),
    opportunities: [],
    nextActionAt: null,
    nextActionType: 'call',
    checklistState: {
      done: 0, total: 1, percent: 0, complete: false, next: 'research_company', missing: ['research_company'],
      items: [{
        id: 'research_company', phase: 'Prepare', label: 'Research the company and its likely needs',
        hint: 'Check the website, size and industry before dialling.', done: false,
        fields: [
          { key: 'company.industry', label: 'Industry', type: 'text', required: true, maxLength: 80, value: '' },
          { key: 'company.city', label: 'City', type: 'text', required: true, maxLength: 80, value: '' },
        ],
      }],
    },
  };
  const checklistCalls = [];
  const leadUpdates = [];
  const createdActivities = [];
  const createdOpportunities = [];
  const mailSettings = {
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', isDefault: true }],
    defaultAccountId: 'mq_sales', canSend: true,
  };
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: mailSettings }),
    createSaleSailOpportunity: async (payload) => {
      createdOpportunities.push(payload);
      const createdOpportunity = { id: 'sso_new', ...payload };
      lead = { ...lead, opportunities: [createdOpportunity] };
      return createdOpportunity;
    },
    updateSaleSailLeadChecklist: async (id, itemId, done, fields) => {
      checklistCalls.push({ id, itemId, done, fields });
      const item = lead.checklistState.items[0];
      const updatedItem = {
        ...item, done: true,
        fields: item.fields.map((field) => ({ ...field, value: fields?.[field.key] ?? field.value })),
      };
      lead = {
        ...lead, companyIndustry: fields?.['company.industry'] || lead.companyIndustry,
        checklistState: {
          ...lead.checklistState, done: 1, percent: 100, complete: true, next: null, missing: [],
          items: [updatedItem],
        },
      };
      return lead;
    },
    updateSaleSailLead: async (id, payload) => {
      leadUpdates.push({ id, payload });
      lead = { ...lead, ...payload };
      return lead;
    },
    createSaleSailActivity: async (payload) => {
      createdActivities.push(payload);
      return { id: 'ssa_quick', createdAt: '2026-12-20T09:00:00Z', ...payload };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-checklist-edit="research_company"]'));
  assert.ok(document.querySelector('[data-sale-sail-next-action-card]'));
  assert.match(document.querySelector('[data-sale-sail-checklist-step="research_company"]').textContent, /Research the company/);
  assert.ok(document.querySelector('[data-sale-sail-checklist]').classList.contains('tt-sale-checklist'), 'checklist grid constrains long labels to the sidebar');
  assert.equal(document.querySelector('[data-sale-sail-checklist-item="research_company"] .text-truncate'), null, 'checklist labels wrap instead of clipping');
  document.querySelector('[data-sale-sail-checklist-edit="research_company"]').click();
  const stepModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => stepModal.querySelector('[data-sale-sail-checklist-field="company.industry"]'));
  stepModal.querySelector('[data-sale-sail-checklist-field="company.industry"]').value = 'Software';
  stepModal.querySelector('[data-sale-sail-checklist-field="company.city"]').value = 'Berlin';
  stepModal.querySelector('[data-sale-sail-checklist-modal-save]').click();
  await waitFor(() => checklistCalls.length === 1);
  assert.equal(checklistCalls[0].id, 'ssl_1');
  assert.equal(checklistCalls[0].itemId, 'research_company');
  assert.equal(checklistCalls[0].done, undefined);
  assert.deepEqual(checklistCalls[0].fields, { 'company.industry': 'Software', 'company.city': 'Berlin' });
  await waitFor(() => document.querySelector('[data-sale-sail-checklist-item="research_company"]').classList.contains('btn-success'));
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-next-action-type]').value = 'offering';
  document.querySelector('[data-sale-sail-next-action-at]').value = '2030-05-01T09:30';
  document.querySelector('[data-sale-sail-next-action-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => leadUpdates.length === 1);
  assert.equal(leadUpdates[0].payload.nextActionType, 'offering');
  assert.equal(leadUpdates[0].payload.nextActionAt, new Date('2030-05-01T09:30').toISOString(), 'local datetime input is stored as UTC');
  await waitFor(() => document.querySelector('[data-sale-sail-next-action-summary]').textContent.includes('Send offering'));
  assert.equal(document.querySelector('[data-sale-sail-next-action-at]').value, '2030-05-01T09:30', 'stored UTC timestamp is shown in browser local time');

  document.querySelector('[data-sale-sail-quick-activity="info_package"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="subject"]'));
  assert.equal(modal.querySelector('select[name="type"]').value, 'info_package');
  assert.match(modal.querySelector('input[name="subject"]').value, /Information package - Harbour Logistics/);
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdActivities.length === 1);
  assert.equal(createdActivities[0].leadId, 'ssl_1');
  assert.equal(createdActivities[0].type, 'info_package');
  assert.equal(createdActivities[0].direction, 'outbound');
  await waitFor(() => !document.querySelector('.modal.show'));

  const quickRow = document.querySelector('[data-sale-sail-quick-actions]');
  const quickKeys = Array.from(quickRow.querySelectorAll('[data-sale-sail-quick-activity]')).map((button) => button.getAttribute('data-sale-sail-quick-activity'));
  assert.ok(quickKeys.indexOf('opportunity') >= 0, 'lead page has a quick Opportunity button');
  assert.equal(quickKeys.indexOf('opportunity'), quickKeys.indexOf('offering') - 1, 'Opportunity button sits left of Offering');
  assert.equal(document.querySelector('[data-sale-sail-create-opportunity-from-lead]'), null, 'lead opportunities card has no duplicate New opportunity button');
  assert.equal(document.querySelector('[data-sale-sail-new-offer]'), null, 'lead offers card has no duplicate New offer button');
  quickRow.querySelector('[data-sale-sail-quick-activity="opportunity"]').click();
  const opportunityModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(opportunityModal.querySelector('.modal-title').textContent, /New opportunity/);
  await waitFor(() => opportunityModal.querySelector('input[name="name"]'));
  assert.equal(opportunityModal.querySelector('input[name="name"]').value, 'Harbour Logistics - Priya Nair');
  assert.equal(opportunityModal.querySelector('select[name="leadId"]').value, 'ssl_1');
  assert.equal(opportunityModal.querySelector('input[name="companyName"]').value, 'Harbour Logistics');
  assert.equal(opportunityModal.querySelector('input[name="contactName"]').value, 'Priya Nair');
  assert.equal(opportunityModal.querySelector('input[name="email"]').value, 'priya@harbour.example');
  assert.equal(opportunityModal.querySelector('input[name="amount"]').value, '24000');
  assert.equal(opportunityModal.querySelector('input[name="currency"]').value, 'GBP');
  assert.equal(opportunityModal.querySelector('select[name="ownerId"]').value, 'usr_rep');
  assert.equal(opportunityModal.querySelector('select[name="stage"]').value, 'qualification');
  assert.equal(opportunityModal.querySelector('input[name="nextStep"]').value, 'Book discovery call');
  opportunityModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdOpportunities.length === 1);
  assert.equal(createdOpportunities[0].leadId, 'ssl_1');
  assert.equal(createdOpportunities[0].companyName, 'Harbour Logistics');
  assert.equal(createdOpportunities[0].contactName, 'Priya Nair');
  assert.equal(createdOpportunities[0].email, 'priya@harbour.example');
  assert.equal(createdOpportunities[0].amount, 24000);
  assert.equal(createdOpportunities[0].currency, 'GBP');
  assert.equal(createdOpportunities[0].ownerId, 'usr_rep');
  assert.equal(createdOpportunities[0].stage, 'qualification');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-quick-activity="offering"]').click();
  const offeringModal = await waitFor(() => {
    const open = document.querySelector('.modal.show');
    return open && open.querySelector('textarea[name="bodyText"]') ? open : null;
  });
  assert.match(offeringModal.querySelector('.modal-title').textContent, /New offer/, 'Offering opens the offer form with wording and PDF');
  assert.equal(offeringModal.querySelector('select[name="opportunityId"]').value, 'sso_new');
  assert.equal(offeringModal.querySelector('select[name="offerType"]').value, 'formal');
  assert.equal(Array.from(offeringModal.querySelectorAll('select[name="opportunityId"] option')).some((option) => option.value === ''), false, 'opportunity is required in the offer form');
  assert.match(offeringModal.querySelector('textarea[name="bodyText"]').value, /Harbour Logistics/);
  assert.ok(offeringModal.querySelector('[data-sale-sail-offer-pdf]'));
  assert.match(offeringModal.querySelector('[data-sale-sail-offer-pdf-hint]').textContent, /Required before submitting/);
  const offeringTypeSelect = offeringModal.querySelector('select[name="offerType"]');
  offeringTypeSelect.value = 'preliminary';
  offeringTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.match(offeringModal.querySelector('[data-sale-sail-offer-pdf-hint]').textContent, /Optional for preliminary offers/);
  offeringModal.querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-quick-activity="recap"]').click();
  const recapModal = await waitFor(() => {
    const open = document.querySelector('.modal.show');
    return open && open.querySelector('[data-sale-sail-mail-compose]') ? open : null;
  });
  assert.match(recapModal.querySelector('.modal-title').textContent, /Compose email/);
  assert.equal(recapModal.querySelector('[data-sale-sail-mail-to]').value, 'priya@harbour.example');
  assert.equal(recapModal.querySelector('[data-sale-sail-mail-subject]').value, 'Recap - Harbour Logistics call');
  assert.match(recapModal.querySelector('[data-sale-sail-mail-body]').value, /Priority: Shared inbox pain\./);
  assert.match(recapModal.querySelector('[data-sale-sail-mail-body]').value, /Agreed next step: Book discovery call/);
  recapModal.querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Sale Sail lead workspace shows campaign call script, templates and next-action suggestions, and flags do-not-call', async () => {
  let lead = {
    ...makeLead(false),
    callReason: 'Reduce triage time with a managed service desk', interest: 'Shared inbox pain and slow triage',
    currentSolution: 'Shared mailbox and spreadsheets', stakeholders: 'CFO and Head of IT',
    timeline: 'Before the Q3 renewal', budget: '20-25k EUR', bestCallTime: 'Tue-Thu 09:00-11:00', callAttempts: 2,
    doNotCall: false, nextActionAt: null, nextActionType: 'call', opportunities: [],
    companyNotes: 'Two depots with a shared mailbox', contactNotes: 'Priya owns service operations',
    campaign: {
      id: 'ssm_1', name: 'Managed Service Desk - Q3 outbound', product: 'Managed Service Desk',
      context: 'Lead with slow triage and predictable per-user support.',
      keyMessages: 'One service desk for every site; UK-based support.',
      objectionHandling: 'We already have a provider: ask what would trigger a review before renewal.',
      callScript: 'Hi {{firstName}}, this is a campaign-owned script for {{company}} about {{product}}.',
      materials: [{ label: 'Managed desk one-pager', url: 'https://example.test/one-pager' }],
      infoPackageSubject: 'Information pack for {{company}}',
      infoPackageBody: 'Hi {{firstName}}, here is the pack for {{company}}.',
    },
  };
  const createdActivities = [];
  const leadUpdates = [];
  const mailSettings = {
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', isDefault: true }],
    defaultAccountId: 'mq_sales', canSend: true,
  };
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: mailSettings }),
    updateSaleSailLead: async (id, payload) => {
      leadUpdates.push({ id, payload });
      lead = { ...lead, ...payload };
      return lead;
    },
    createSaleSailActivity: async (payload) => {
      createdActivities.push(payload);
      return { id: 'ssa_tpl', createdAt: '2026-12-20T09:00:00Z', ...payload };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-call-script]'));
  const script = document.querySelector('[data-sale-sail-call-script]');
  assert.equal(script.open, false, 'call script is collapsed when the lead already has activity');
  assert.match(script.textContent, /Call script - Managed Service Desk - Q3 outbound/);
  assert.match(script.textContent, /campaign-owned script for Harbour Logistics about Managed Service Desk/);
  assert.match(script.textContent, /Shared inbox pain and slow triage/);
  assert.match(script.textContent, /Shared mailbox and spreadsheets/);
  assert.match(script.textContent, /Two depots with a shared mailbox/);
  assert.match(script.textContent, /Priya owns service operations/);
  assert.match(script.textContent, /Managed desk one-pager/);
  const materialsBox = script.querySelector('[data-sale-sail-call-materials]');
  assert.ok(materialsBox, 'campaign info materials render in a call-script box');
  assert.ok(materialsBox.classList.contains('border') && materialsBox.classList.contains('rounded') && materialsBox.classList.contains('h-100'));
  assert.match(materialsBox.textContent, /Campaign info materials/);
  assert.equal(materialsBox.querySelector('a').getAttribute('href'), 'https://example.test/one-pager');
  assert.ok(script.querySelector('[data-sale-sail-info-package-compose]'), 'info package composes in Sale Sail instead of mailto');
  assert.equal(script.querySelector('[href^="mailto:"]'), null, 'call script has no mailto action');
  const detailText = document.querySelector('[data-sale-sail-lead-detail]').textContent;
  assert.match(detailText, /Best time to call[\s\S]*Tue-Thu 09:00-11:00/);
  assert.match(detailText, /2 attempts/);
  assert.match(detailText, /Company notes:[\s\S]*Two depots with a shared mailbox/);
  assert.match(detailText, /Contact notes:[\s\S]*Priya owns service operations/);
  assert.match(detailText, /Owner:\s*Dana Rep/);
  assert.equal(document.querySelector('[data-sale-sail-lead-detail] a[href^="mailto:"]').getAttribute('target'), '_blank', 'plain contact email remains an external-mail fallback');

  script.querySelector('[data-sale-sail-info-package-compose]').click();
  let composeModal = await waitFor(() => document.querySelector('.modal.show [data-sale-sail-mail-compose]'));
  const composeRoot = composeModal.closest('.modal.show');
  assert.equal(composeRoot.querySelector('[data-sale-sail-mail-to]').value, 'priya@harbour.example');
  assert.equal(composeRoot.querySelector('[data-sale-sail-mail-subject]').value, 'Information pack for Harbour Logistics');
  assert.match(composeRoot.querySelector('[data-sale-sail-mail-body]').value, /Hi Priya, here is the pack for Harbour Logistics\./);
  composeRoot.querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-edit-script]').click();
  const scriptModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => scriptModal.querySelector('[data-sale-sail-script-override]'));
  scriptModal.querySelector('[data-sale-sail-script-override]').value = 'Custom script for {{company}} and {{firstName}}.';
  scriptModal.querySelector('[data-sale-sail-script-save]').click();
  await waitFor(() => leadUpdates.length === 1);
  assert.equal(leadUpdates[0].payload.callScriptOverride, 'Custom script for {{company}} and {{firstName}}.');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-sale-sail-call-script]').textContent.includes('Custom call script'));
  assert.match(document.querySelector('[data-sale-sail-call-script]').textContent, /Custom script for Harbour Logistics and Priya/);

  document.querySelector('[data-sale-sail-suggest-next-action]').click();
  assert.equal(document.querySelector('[data-sale-sail-next-action-type]').value, 'follow_up');
  assert.match(document.querySelector('[data-sale-sail-next-action-at]').value, /T09:00$/);

  document.querySelector('[data-sale-sail-template-open]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-sale-sail-template-select]'));
  modal.querySelector('[data-sale-sail-template-select]').value = 'offering';
  modal.querySelector('[data-sale-sail-template-select]').dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(modal.querySelector('[data-sale-sail-template-subject]').value, 'Offering for Harbour Logistics');
  assert.match(modal.querySelector('[data-sale-sail-template-body]').value, /Shared inbox pain and slow triage/);
  modal.querySelector('[data-sale-sail-template-log]').click();
  await waitFor(() => createdActivities.length === 1);
  assert.equal(createdActivities[0].leadId, 'ssl_1');
  assert.equal(createdActivities[0].type, 'offering');
  assert.equal(createdActivities[0].subject, 'Offering for Harbour Logistics');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-template-open]').click();
  const templateComposeModal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => templateComposeModal.querySelector('[data-sale-sail-template-compose]'));
  assert.equal(templateComposeModal.querySelector('[data-sale-sail-template-mailto]'), null, 'template modal no longer opens mailto');
  templateComposeModal.querySelector('[data-sale-sail-template-select]').value = 'offering';
  templateComposeModal.querySelector('[data-sale-sail-template-select]').dispatchEvent(new Event('change', { bubbles: true }));
  templateComposeModal.querySelector('[data-sale-sail-template-compose]').click();
  composeModal = await waitFor(() => document.querySelector('.modal.show [data-sale-sail-mail-compose]'));
  const templateComposeRoot = composeModal.closest('.modal.show');
  assert.equal(templateComposeRoot.querySelector('[data-sale-sail-mail-to]').value, 'priya@harbour.example');
  assert.equal(templateComposeRoot.querySelector('[data-sale-sail-mail-subject]').value, 'Offering for Harbour Logistics');
  assert.match(templateComposeRoot.querySelector('[data-sale-sail-mail-body]').value, /Shared inbox pain and slow triage/);
  templateComposeRoot.querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('.modal.show'));

  lead = { ...lead, doNotCall: true };
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  const dnc = await waitFor(() => document.querySelector('[data-sale-sail-lead-dnc]'));
  assert.match(dnc.textContent, /Do not call/);
});

test('Sale Sail reminders, attention leads, 7-day follow-up calendar and cold-calling upcoming list render', async () => {
  const listCalls = [];
  stubDataSource({
    getSaleSailOverview: async () => baseOverview({
      reminders: { overdue: 2, stale: 1, doNotCall: 0 },
      attentionLeads: [{
        ...makeLead(false), nextActionOverdue: true, stale: true, staleDays: 21,
        nextActionAt: '2026-12-18T09:00:00Z', nextActionType: 'call', lastContactAt: null, callAttempts: 2,
      }],
    }),
    listSaleSailLeads: async (params) => {
      listCalls.push(params);
      return {
        items: [{ ...makeLead(false), nextActionOverdue: true, stale: true, staleDays: 21, callAttempts: 2 }],
        counts: { new: 0, working: 1, qualified: 0, converted: 0, disqualified: 0 },
        reminderCounts: { overdue: 2, stale: 1 },
      };
    },
    getSaleSailFollowUps: async () => ({
      startDate: '2026-12-19', endDate: '2026-12-25',
      overdue: [{ kind: 'next_action', leadId: 'ssl_1', companyName: 'Harbour Logistics', contactName: 'Priya Nair', at: '2026-12-18T09:00:00Z', actionType: 'call', overdue: true }],
      days: [
        { date: '2026-12-19', label: 'Sat 19 Dec', items: [
          { kind: 'callback', leadId: 'ssl_2', companyName: 'Acme Manufacturing', contactName: 'Sam Lee', at: '2026-12-19T10:00:00Z' },
          { kind: 'opportunity_close', opportunityId: 'sso_1', companyName: 'Harbour Logistics', name: 'Harbour managed service', stage: 'proposal', at: '2026-12-19' },
        ] },
        { date: '2026-12-20', label: 'Sun 20 Dec', items: [] },
      ],
    }),
  });
  await renderSaleSailPage({ path: '/sale-sail', query: {}, params: {} });
  const attention = await waitFor(() => document.querySelector('[data-sale-sail-attention]'));
  assert.match(attention.textContent, /Needs attention/);
  assert.match(attention.textContent, /2 overdue next actions/);
  assert.match(attention.querySelector('[data-sale-sail-attention-lead="ssl_1"]').textContent, /Stale 21d/);

  await renderSaleSailPage({ path: '/sale-sail/leads', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-reminder-filter="overdue"]'));
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="leads"].active'));
  assert.match(document.querySelector('[data-sale-sail-lead="ssl_1"]').closest('tr').textContent, /Next action overdue/);
  document.querySelector('[data-sale-sail-reminder-filter="overdue"]').click();
  await waitFor(() => listCalls.some((call) => call.reminder === 'overdue'));

  await renderSaleSailPage({ path: '/sale-sail/follow-ups', query: {}, params: {} });
  const calendar = await waitFor(() => document.querySelector('[data-sale-sail-follow-ups]'));
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="follow-ups"].active'));
  assert.match(calendar.querySelector('[data-sale-sail-followups-overdue]').textContent, /Call overdue/);
  const day = calendar.querySelector('[data-sale-sail-followup-day="2026-12-19"]');
  assert.match(day.textContent, /Acme Manufacturing/);
  assert.ok(day.querySelector('a[href="#/sale-sail/opportunities/sso_1"]'));
  assert.match(calendar.querySelector('[data-sale-sail-followup-day="2026-12-20"]').textContent, /Nothing scheduled/);
});

test('Sale Sail won opportunities convert into Tiny Tickets customers with onboarding tasks', async () => {
  let opp = {
    id: 'sso_1', leadId: 'ssl_1', name: 'Harbour managed service', companyName: 'Harbour Logistics',
    contactName: 'Priya Nair', email: 'priya@harbour.example', stage: 'negotiation', amount: 24000, currency: 'EUR',
    probability: 75, weightedAmount: 18000, expectedCloseDate: '2030-06-30', ownerId: 'usr_rep',
    nextStep: 'Confirm start date', notes: 'Pilot first', lostReason: '', closedAt: null,
    checklistDone: 2, checklistTotal: 2, checklistPercent: 100, checklistComplete: true,
    checklistState: {
      done: 2, total: 2, percent: 100, complete: true, next: null, missing: [],
      items: [
        { id: 'confirm_impact', phase: 'Discover', label: 'Confirm impact', hint: 'Tie pain to outcomes.', done: true, fields: [] },
        { id: 'agree_next_step', phase: 'Qualify', label: 'Agree next step', hint: 'Book follow-up.', done: true, fields: [] },
      ],
    },
    activities: [], converted: false, conversionReady: false,
  };
  const updates = [];
  const conversions = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailOpportunity: async () => opp,
    updateSaleSailOpportunity: async (id, payload) => {
      updates.push({ id, payload });
      opp = { ...opp, ...payload, conversionReady: payload.stage === 'won' };
      return opp;
    },
    transferSaleSailOpportunity: async (id, payload) => {
      conversions.push({ id, payload });
      opp = {
        ...opp, converted: true, stage: 'won', convertedOrganisationId: 'org_9', convertedContactId: 'ctc_9',
        convertedContractId: 'ctr_9', convertedAt: '2026-12-20T10:00:00Z', conversionReady: false,
        onboarding: {
          done: 0, total: 1, percent: 0,
          items: [{ id: 'ssa_ob1', leadId: 'ssl_1', opportunityId: 'sso_1', type: 'task', source: 'onboarding', subject: 'Onboarding: Send welcome email', done: false, createdAt: '2026-12-20T10:00:00Z' }],
        },
      };
      return { transferred: true, converted: true, opportunity: opp };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/opportunities/sso_1', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-opportunity-stage-hint]'));
  document.querySelector('[data-sale-sail-mark-opportunity-won]').click();
  const reasonModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(reasonModal.querySelector('.modal-title').textContent, /Mark won/);
  await waitFor(() => reasonModal.querySelector('textarea[name="reason"]'));
  reasonModal.querySelector('textarea[name="reason"]').value = 'Best fit on service';
  reasonModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'sso_1');
  assert.equal(updates[0].payload.stage, 'won');
  assert.equal(updates[0].payload.winReason, 'Best fit on service');
  await waitFor(() => !document.querySelector('.modal.show'));
  const convertPanel = await waitFor(() => document.querySelector('[data-sale-sail-convert-opportunity-panel]'));
  assert.match(convertPanel.textContent, /Offer accepted \(Won\)/);
  const convertButton = convertPanel.querySelector('[data-sale-sail-transfer-opportunity]');
  assert.ok(convertButton && !convertButton.disabled);
  convertButton.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Convert opportunity Harbour managed service - offer accepted/);
  assert.match(modal.textContent, /creates a Tiny Tickets customer organisation and contact/i);
  await waitFor(() => modal.querySelector('input[name="contractName"]'));
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => conversions.length === 1);
  assert.equal(conversions[0].id, 'sso_1');
  assert.equal(conversions[0].payload.stage, 'won');
  const converted = await waitFor(() => document.querySelector('[data-sale-sail-opportunity-converted]'));
  assert.match(converted.textContent, /Customer created in Tiny Tickets/);
  assert.match(converted.textContent, /org_9/);
  assert.match(document.querySelector('[data-sale-sail-onboarding]').textContent, /Onboarding: Send welcome email/);
});

test('Sale Sail Tiny Tickets customer contacts can start prefilled leads and create buttons include vCard import', async () => {
  const createdLeads = [];
  const importedFiles = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailOverview: async () => baseOverview(),
    getSaleSailCustomers: async () => ({
      source: 'tiny_tickets',
      organisations: [{ id: 'org_1', name: 'Harbour Logistics', code: 'HARB', status: 'active', accountManagerName: 'Alex Morgan', primaryContactName: 'Priya Nair' }],
      contacts: [{ id: 'ctc_1', name: 'Priya Nair', email: 'priya@harbour.example', phone: '+44 7700 900110', jobTitle: 'Operations Director', organisationName: 'Harbour Logistics' }],
      contracts: [],
      counts: { organisations: 1, contacts: 1, contracts: 0 },
    }),
    createSaleSailLead: async (payload) => {
      createdLeads.push(payload);
      return { id: 'ssl_new', ...payload };
    },
    listSaleSailLeads: async () => ({ items: [], counts: {}, reminderCounts: { overdue: 0, stale: 0 } }),
    listSaleSailCompanies: async () => ({ items: [], total: 0 }),
    listSaleSailContacts: async () => ({ items: [], total: 0 }),
    importSaleSailContacts: async (file) => {
      importedFiles.push(file);
      return { format: 'vcard', total: 1, imported: 1, updated: 0, skipped: 0, errors: [], errorCount: 0 };
    },
  });

  await renderSaleSailPage({ path: '/sale-sail/customers', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-tt-contact-lead="ctc_1"]'));
  assert.ok(document.querySelector('[data-sale-sail-tt-org-lead="org_1"]'));
  assert.match(document.querySelector('[data-sale-sail-tt-contact="ctc_1"]').closest('tr').textContent, /\+44 7700 900110/);
  document.querySelector('[data-sale-sail-tt-contact-lead="ctc_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New lead/);
  await waitFor(() => modal.querySelector('input[name="companyName"]'));
  assert.equal(modal.querySelector('input[name="companyName"]').value, 'Harbour Logistics');
  assert.equal(modal.querySelector('input[name="contactName"]').value, 'Priya Nair');
  assert.equal(modal.querySelector('input[name="email"]').value, 'priya@harbour.example');
  assert.equal(modal.querySelector('input[name="phone"]').value, '+44 7700 900110');
  assert.equal(modal.querySelector('input[name="jobTitle"]').value, 'Operations Director');
  assert.equal(modal.querySelector('select[name="source"]').value, 'existing_customer');
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdLeads.length === 1);
  assert.equal(createdLeads[0].source, 'existing_customer');
  assert.equal(createdLeads[0].companyName, 'Harbour Logistics');
  await waitFor(() => window.location.hash === '#/sale-sail/leads/ssl_new');

  await renderSaleSailPage({ path: '/sale-sail/leads', query: {}, params: {} });
  const leadsImport = await waitFor(() => document.querySelector('[data-sale-sail-import-vcard]'));
  leadsImport.click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Import contacts from vCard/);
  const fileInput = modal.querySelector('[data-sale-sail-import-file]');
  assert.match(fileInput.getAttribute('accept'), /\.vcf/);
  const file = new File(['BEGIN:VCARD\nFN:Test Person\nEND:VCARD\n'], 'contacts.vcf', { type: 'text/vcard' });
  Object.defineProperty(fileInput, 'files', { value: [file], configurable: true });
  modal.querySelector('[data-sale-sail-import-submit]').click();
  await waitFor(() => importedFiles.length === 1);
  assert.equal(importedFiles[0].name, 'contacts.vcf');
  await waitFor(() => modal.querySelector('[data-sale-sail-import-result]').textContent.includes('Imported 1 new'));
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderSaleSailPage({ path: '/sale-sail/companies', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-new-contact]'));
  assert.ok(document.querySelector('[data-sale-sail-new-company]'));
  assert.ok(document.querySelector('[data-sale-sail-import-vcard]'));
  await renderSaleSailPage({ path: '/sale-sail', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-new-lead]'));
  assert.ok(document.querySelector('[data-sale-sail-import-vcard]'));
});

test('Sale Sail campaigns page creates and edits campaign briefs', async () => {
  const campaigns = [{
    id: 'ssm_1', name: 'Managed Service Desk - Q3 outbound', product: 'Managed Service Desk',
    context: 'Call operations leaders about slow shared-inbox triage.',
    keyMessages: 'One service desk; predictable per-user support.',
    objectionHandling: 'We already have a provider: ask what would trigger a review.',
    leadCount: 4, openLeadCount: 3,
  }];
  const created = [];
  const updated = [];
  const deleted = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailCampaigns: async () => ({ items: campaigns, total: campaigns.length }),
    createSaleSailCampaign: async (payload) => {
      created.push(payload);
      const row = { id: 'ssm_new', leadCount: 0, openLeadCount: 0, ...payload };
      campaigns.push(row);
      return row;
    },
    updateSaleSailCampaign: async (id, payload) => {
      updated.push({ id, payload });
      const index = campaigns.findIndex((campaign) => campaign.id === id);
      campaigns[index] = { ...campaigns[index], ...payload };
      return campaigns[index];
    },
    deleteSaleSailCampaign: async (id) => {
      deleted.push(id);
      const index = campaigns.findIndex((campaign) => campaign.id === id);
      if (index >= 0) campaigns.splice(index, 1);
      return { deleted: true, id };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/campaigns', query: {}, params: {} });
  const card = await waitFor(() => document.querySelector('[data-sale-sail-campaign="ssm_1"]'));
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="campaigns"].active'));
  assert.match(card.textContent, /Managed Service Desk/);
  assert.match(card.textContent, /slow shared-inbox triage/);
  assert.match(card.textContent, /4 open ?\/ ?4 leads|3 open \/ 4 leads/);

  document.querySelector('[data-sale-sail-new-campaign]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /New campaign/);
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Cloud Migration outbound';
  modal.querySelector('input[name="product"]').value = 'Cloud Migration';
  modal.querySelector('textarea[name="context"]').value = 'Target IT leads planning a datacentre move.';
  modal.querySelector('textarea[name="keyMessages"]').value = 'Low-risk migration in phases.';
  modal.querySelector('textarea[name="objectionHandling"]').value = 'Already cloud: ask about cost controls.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Cloud Migration outbound');
  assert.equal(created[0].product, 'Cloud Migration');
  await waitFor(() => document.querySelector('[data-sale-sail-campaign="ssm_new"]'));

  document.querySelector('[data-sale-sail-edit-campaign="ssm_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="product"]').value = 'Managed Service Desk Plus';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'ssm_1');
  assert.equal(updated[0].payload.product, 'Managed Service Desk Plus');
  await waitFor(() => document.querySelector('[data-sale-sail-campaign="ssm_1"]').textContent.includes('Managed Service Desk Plus'));

  document.querySelector('[data-sale-sail-delete-campaign="ssm_new"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deleted.length === 1);
  assert.equal(deleted[0], 'ssm_new');
});

test('Sale Sail cold calling can edit contact details, edit a non-campaign script and refer to another person', async () => {
  let lead = {
    id: 'ssl_edit', companyName: 'Northstar Office Supply', contactName: 'Jordan Reed', email: 'jordan@example.test',
    phone: '+1-202-555-0101', jobTitle: 'Operations Manager', source: 'outbound_call', status: 'new', rating: 'warm',
    ownerId: 'usr_demo', estimatedValue: 5000, currency: 'USD', interest: 'Bulk pricing', notes: '', nextStep: '',
    campaignId: null, campaign: null, callbackAt: null, callbackDue: false, lastContactAt: null,
    callScriptOverride: '', callAttempts: 0, doNotCall: false, nextActionAt: null, nextActionType: 'call',
    bestCallTime: 'Tue-Thu 09:00-11:00',
    company: { id: 'ssc_edit', name: 'Northstar Office Supply', website: 'https://northstar.example.test', industry: 'Office Supplies', phone: '', city: 'Denver', country: 'United States', description: 'Local supplier' },
    contact: { id: 'ssp_edit', name: 'Jordan Reed', email: 'jordan@example.test', phone: '+1-202-555-0101', jobTitle: 'Operations Manager', notes: '' },
    activities: [],
  };
  const makeContactIndex = () => [{ id: lead.id, contactName: lead.contactName, companyName: lead.companyName, email: lead.email, phone: lead.phone, jobTitle: lead.jobTitle, campaignId: lead.campaignId, campaignName: '', callbackAt: null, lastContactAt: null, nextActionAt: null, nextActionType: 'call', doNotCall: false, callbackDue: false }];
  let queue = { items: [lead], total: 1, scheduledCount: 0, completedCount: 0, waitUntil: null, serverNow: '2026-12-20T09:00:00.000Z', ownerId: 'usr_demo', contacts: makeContactIndex(), permissions: { canManage: true } };
  const updates = [];
  const referrals = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    listSaleSailCampaigns: async () => ({ items: [] }),
    getSaleSailColdCallingQueue: async () => queue,
    getSaleSailColdCallingLead: async () => lead,
    updateSaleSailLead: async (id, payload) => {
      updates.push({ id, payload });
      lead = { ...lead, ...payload };
      queue = { ...queue, items: [lead], contacts: makeContactIndex() };
      return lead;
    },
    referSaleSailColdCallingLead: async (id, payload) => {
      referrals.push({ id, payload });
      const newLead = {
        ...lead, id: 'ssl_referred', contactName: payload.contactName, email: payload.email, phone: payload.phone, jobTitle: payload.jobTitle,
        referrerName: lead.contactName, referrerEmail: lead.email, referrerPhone: lead.phone, activities: [],
      };
      queue = { ...queue, items: [newLead, { ...lead, lastContactAt: '2026-12-20T09:05:00.000Z' }], contacts: makeContactIndex() };
      return { lead: newLead, queue };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/cold-calling', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_edit"]'));
  const script = document.querySelector('[data-sale-sail-cold-calling] [data-sale-sail-call-script]');
  assert.ok(script, 'non-campaign cold call has a call script card');
  assert.equal(script.open, true, 'call script is open when there is no activity yet');
  const outcomeCard = document.querySelector('[data-sale-sail-cold-outcome]');
  assert.ok(outcomeCard.querySelector('[data-sale-sail-cold-deferred]'), 'deferred callback scheduling is a full-width panel under the outcome fields');
  assert.ok(outcomeCard.querySelector('[data-sale-sail-cold-interest]'));
  assert.ok(outcomeCard.querySelector('[data-sale-sail-cold-notes]'));
  assert.ok(outcomeCard.querySelector('[data-sale-sail-cold-suggest-next-action]'), 'suggest next action is in the outcome header');
  assert.ok(outcomeCard.querySelector('[data-sale-sail-cold-edit-contact]'));
  const bestTimeButton = outcomeCard.querySelector('[data-sale-sail-callback-best-time]');
  assert.ok(bestTimeButton, 'best-time callback preset is shown when best time to call exists');
  assert.match(bestTimeButton.textContent, /\+1 day best time/);
  assert.match(bestTimeButton.getAttribute('title'), /Tue-Thu 09:00-11:00/);

  document.querySelector('[data-sale-sail-edit-script]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-sale-sail-script-override]'));
  modal.querySelector('[data-sale-sail-script-override]').value = 'Ask about their Denver office supplier needs.';
  modal.querySelector('[data-sale-sail-script-save]').click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].payload.callScriptOverride, 'Ask about their Denver office supplier needs.');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-sale-sail-cold-calling] [data-sale-sail-call-script]').textContent.includes('Custom call script'));

  document.querySelector('[data-sale-sail-cold-edit-contact]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Edit lead - Northstar Office Supply/);
  await waitFor(() => modal.querySelector('input[name="jobTitle"]'));
  modal.querySelector('input[name="jobTitle"]').value = 'COO';
  modal.querySelector('input[name="phone"]').value = '+1-202-555-0199';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updates.length === 2);
  assert.equal(updates[1].payload.jobTitle, 'COO');
  assert.equal(updates[1].payload.phone, '+1-202-555-0199');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-cold-refer]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Refer Jordan Reed to someone else/);
  await waitFor(() => modal.querySelector('input[name="contactName"]'));
  modal.querySelector('input[name="contactName"]').value = 'Morgan Referred';
  modal.querySelector('input[name="jobTitle"]').value = 'Head of Operations';
  modal.querySelector('input[name="email"]').value = 'morgan@example.test';
  modal.querySelector('input[name="phone"]').value = '+1-202-555-0188';
  modal.querySelector('textarea[name="notes"]').value = 'Better person for supplier discussions.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => referrals.length === 1);
  assert.equal(referrals[0].id, 'ssl_edit');
  assert.equal(referrals[0].payload.contactName, 'Morgan Referred');
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_referred"]'));
});

test('Sale Sail cold calling uses a forced one-at-a-time queue with previous/next, callbacks and import', async () => {
  assert.ok(saleSailModule.routes.some((route) => route.path === '/sale-sail/cold-calling'));
  const makeQueueLead = (id, overrides = {}) => ({
    id, companyName: `Company ${id}`, contactName: `Contact ${id}`, email: `${id}@example.test`, phone: '+44 20 7946 0000',
    jobTitle: 'Operations Director', source: 'outbound_call', status: 'working', rating: 'warm', ownerId: 'usr_demo',
    estimatedValue: 12000, currency: 'EUR', interest: 'Wants managed service desk', notes: 'Initial notes', nextStep: 'Send pricing',
    callbackAt: null, callbackDue: false, lastContactAt: null,
    company: { id: `ssc_${id}`, name: `Company ${id}`, website: 'https://example.test', industry: 'Software', city: 'Berlin', country: 'Germany', description: 'Prospect company' },
    contact: { id: `ssp_${id}`, name: `Contact ${id}`, email: `${id}@example.test`, phone: '+44 20 7946 0000', jobTitle: 'Operations Director', notes: '' },
    activities: [{ id: 'ssa_1', type: 'call', subject: 'Discovery call', createdAt: '2026-12-19T09:00:00Z' }],
    ...overrides,
  });
  const searchLead = makeQueueLead('ssl_3', {
    companyName: 'Zeta Corp', contactName: 'Zoe Zimmer', email: 'zoe@zeta.example', phone: '+44 20 7946 2468',
    callbackAt: '2026-12-20T09:00:00Z', lastContactAt: '2026-12-19T08:00:00Z',
    company: { id: 'ssc_ssl_3', name: 'Zeta Corp', website: 'https://zeta.example', industry: 'Finance', city: 'London', country: 'UK', description: 'Scheduled callback prospect' },
    contact: { id: 'ssp_ssl_3', name: 'Zoe Zimmer', email: 'zoe@zeta.example', phone: '+44 20 7946 2468', jobTitle: 'CFO', notes: '' },
  });
  let queue = {
    items: [
      makeQueueLead('ssl_1', { campaignId: 'ssm_1', campaign: { id: 'ssm_1', name: 'Managed Desk Campaign', product: 'Managed Service Desk', context: 'Campaign context from assistant input.', keyMessages: 'Key campaign message.', objectionHandling: 'Objection response.' } }),
      makeQueueLead('ssl_2', { callbackAt: '2026-12-19T08:00:00Z', callbackDue: true, rating: 'hot' }),
    ],
    total: 2,
    scheduledCount: 1,
    completedCount: 0,
    waitUntil: null,
    serverNow: '2026-12-19T09:00:00.000Z',
    ownerId: 'usr_demo',
    contacts: [
      { id: 'ssl_1', contactName: 'Contact ssl_1', companyName: 'Company ssl_1', email: 'ssl_1@example.test', phone: '+44 20 7946 0000', jobTitle: 'Operations Director', status: 'working', rating: 'warm', callbackAt: null, lastContactAt: null, callbackDue: false },
      { id: 'ssl_2', contactName: 'Contact ssl_2', companyName: 'Company ssl_2', email: 'ssl_2@example.test', phone: '+44 20 7946 0000', jobTitle: 'Operations Director', status: 'working', rating: 'hot', callbackAt: '2026-12-19T08:00:00Z', lastContactAt: null, callbackDue: true },
      { id: 'ssl_3', contactName: 'Zoe Zimmer', companyName: 'Zeta Corp', email: 'zoe@zeta.example', phone: '+44 20 7946 2468', jobTitle: 'CFO', status: 'working', rating: 'warm', callbackAt: '2026-12-20T09:00:00Z', lastContactAt: '2026-12-19T08:00:00Z', callbackDue: false },
    ],
    permissions: { canManage: true },
  };
  const outcomes = [];
  const importedFiles = [];
  const createdLeads = [];
  stubDataSource({
    createSaleSailLead: async (payload) => {
      createdLeads.push(payload);
      return { id: `ssl_new_${createdLeads.length}`, ...payload };
    },
    listSaleSailCampaigns: async () => ({ items: [{ id: 'ssm_1', name: 'Managed Desk Campaign', product: 'Managed Service Desk', context: 'Context', keyMessages: 'Key', objectionHandling: 'Objection' }] }),
    getSaleSailColdCallingQueue: async () => queue,
    getSaleSailColdCallingLead: async (id) => (id === 'ssl_3' ? searchLead : queue.items.find((lead) => lead.id === id) || makeQueueLead(id)),
    postSaleSailColdCallingOutcome: async (id, payload) => {
      outcomes.push({ id, payload });
      const remaining = queue.items.filter((lead) => lead.id !== id);
      queue = payload.outcome === 'callback'
        ? { ...queue, items: remaining, total: remaining.length, scheduledCount: queue.scheduledCount + 1, waitUntil: '2030-01-01T10:00:00.000Z' }
        : { ...queue, items: remaining, total: remaining.length, waitUntil: remaining.length ? queue.waitUntil : '2030-01-01T10:00:00.000Z' };
      return { lead: { id, callbackAt: payload.callbackAt || null }, queue };
    },
    importSaleSailContacts: async (file) => {
      importedFiles.push(file);
      return { format: 'csv', total: 1, imported: 1, updated: 0, skipped: 0, errors: [], errorCount: 0 };
    },
  });

  await renderSaleSailPage({ path: '/sale-sail/cold-calling', query: {}, params: {} });
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_1"]'));
  assert.ok(document.querySelector('.tt-sidebar [data-sale-sail-nav="cold-calling"].active'));
  assert.match(document.querySelector('[data-sale-sail-cold-position]').textContent, /Contact 1 of 2 due/);
  assert.match(document.querySelector('[data-sale-sail-cold-card]').textContent, /Contact ssl_1/);
  assert.match(document.querySelector('[data-sale-sail-cold-card]').textContent, /Wants managed service desk/);
  assert.match(document.querySelector('[data-sale-sail-cold-card]').textContent, /Software/);
  const primaryTel = document.querySelector('[data-sale-sail-cold-card] [data-cti-tel-link]');
  assert.ok(primaryTel, 'cold-calling phone is a CTI tel link');
  assert.equal(primaryTel.getAttribute('href'), 'tel:+442079460000');
  const upcoming = document.querySelector('[data-sale-sail-cold-upcoming]');
  assert.ok(upcoming, 'cold calling shows next 7 days upcoming actions');
  assert.match(upcoming.textContent, /Zeta Corp/);
  assert.ok(upcoming.querySelector('[data-sale-sail-cold-reschedule="ssl_3"]'));
  assert.equal(document.querySelector('[data-sale-sail-cold-prev]').disabled, true);
  assert.equal(document.querySelector('[data-sale-sail-cold-next]').disabled, false);
  const campaignSelect = document.querySelector('[data-sale-sail-cold-campaign]');
  assert.ok(campaignSelect, 'cold calling has a campaign selector');
  assert.match(campaignSelect.textContent, /Managed Desk Campaign/);
  const coldScript = document.querySelector('[data-sale-sail-cold-calling] [data-sale-sail-call-script]');
  assert.ok(coldScript, 'cold calling shows the lead campaign call script');
  assert.match(coldScript.textContent, /Campaign context from assistant input/);
  assert.match(coldScript.textContent, /Key campaign message/);
  assert.equal(coldScript.open, false, 'cold-call script is collapsed when activity exists');

  // Search by phone digits switches immediately to a scheduled contact and can return to the due queue.
  const searchInput = document.querySelector('[data-sale-sail-cold-search-input]');
  searchInput.value = '2468';
  searchInput.dispatchEvent(new Event('input', { bubbles: true }));
  const searchHit = await waitFor(() => document.querySelector('[data-sale-sail-cold-search-select="ssl_3"]'));
  assert.match(searchHit.textContent, /Zoe Zimmer/);
  searchHit.click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_3"]'));
  assert.ok(document.querySelector('[data-sale-sail-cold-override]'));
  assert.match(document.querySelector('[data-sale-sail-cold-card]').textContent, /Zeta Corp/);
  assert.equal(document.querySelector('[data-sale-sail-cold-card] [data-cti-tel-link]').getAttribute('href'), 'tel:+442079462468');
  document.querySelector('[data-sale-sail-cold-back]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_1"]'));
  const searchAgain = document.querySelector('[data-sale-sail-cold-search-input]');
  searchAgain.value = 'zimmer';
  searchAgain.dispatchEvent(new Event('input', { bubbles: true }));
  await waitFor(() => document.querySelector('[data-sale-sail-cold-search-select="ssl_3"]'));
  document.querySelector('[data-sale-sail-cold-search-clear]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-search-results]').classList.contains('d-none'));
  const searchCompany = document.querySelector('[data-sale-sail-cold-search-input]');
  searchCompany.value = 'zeta corp';
  searchCompany.dispatchEvent(new Event('input', { bubbles: true }));
  await waitFor(() => document.querySelector('[data-sale-sail-cold-search-select="ssl_3"]'));
  document.querySelector('[data-sale-sail-cold-search-clear]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-search-results]').classList.contains('d-none'));

  document.querySelector('[data-sale-sail-cold-next]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_2"]'));
  assert.match(document.querySelector('[data-sale-sail-cold-position]').textContent, /Contact 2 of 2 due/);
  assert.match(document.querySelector('[data-sale-sail-cold-calling]').textContent, /Callback due/);
  assert.equal(document.querySelector('[data-sale-sail-cold-next]').disabled, true);
  assert.equal(document.querySelector('[data-sale-sail-cold-prev]').disabled, false);

  document.querySelector('[data-sale-sail-cold-prev]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_1"]'));
  document.querySelector('[data-sale-sail-cold-next]').click();
  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_2"]'));
  const scrollCalls = [];
  window.scrollTo = (...args) => scrollCalls.push(args);
  document.querySelector('[data-sale-sail-cold-notes]').value = 'Call back after board meeting';
  document.querySelector('[data-sale-sail-cold-interest]').value = 'Needs pricing approval';
  document.querySelector('[data-sale-sail-callback-preset="60"]').click();
  await waitFor(() => outcomes.length === 1);
  assert.equal(outcomes[0].id, 'ssl_2');
  assert.equal(outcomes[0].payload.outcome, 'callback');
  assert.equal(outcomes[0].payload.notes, 'Call back after board meeting');
  assert.equal(outcomes[0].payload.interest, 'Needs pricing approval');
  assert.equal(outcomes[0].payload.nextActionType, 'call');
  assert.ok(Date.parse(outcomes[0].payload.callbackAt) > Date.now());
  await waitFor(() => scrollCalls.length === 1);
  assert.deepEqual(scrollCalls[0], [0, 0], 'moving to the next cold-call contact scrolls back to the top');

  await waitFor(() => document.querySelector('[data-sale-sail-cold-lead="ssl_1"]'));
  document.querySelector('[data-sale-sail-cold-called]').click();
  await waitFor(() => outcomes.length === 2);
  assert.equal(outcomes[1].id, 'ssl_1');
  assert.equal(outcomes[1].payload.outcome, 'called');
  const waitEl = await waitFor(() => document.querySelector('[data-sale-sail-cold-wait]'));
  assert.match(waitEl.textContent, /You are out of contacts to call right now/);
  assert.match(waitEl.textContent, /Wait until/);
  assert.match(waitEl.getAttribute('data-sale-sail-cold-wait'), /^2030-01-01T10:00:00/);

  // Test cold-call table can be prefilled on demand.
  document.querySelector('[data-sale-sail-cold-sample]').click();
  const sampleConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  sampleConfirm.click();
  await waitFor(() => createdLeads.length === 5);
  assert.equal(createdLeads[0].companyName, 'Northwind Manufacturing');
  assert.equal(createdLeads[0].ownerId, 'me');
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-sale-sail-cold-import]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Import cold-calling contacts/);
  assert.match(modal.textContent, /CSV, JSON or vCard/);
  const fileInput = modal.querySelector('[data-sale-sail-import-file]');
  const file = new File(['Company,Contact,Email\nAcme,Anna,anna@example.test\n'], 'contacts.csv', { type: 'text/csv' });
  Object.defineProperty(fileInput, 'files', { value: [file], configurable: true });
  modal.querySelector('[data-sale-sail-import-submit]').click();
  await waitFor(() => importedFiles.length === 1);
  assert.equal(importedFiles[0].name, 'contacts.csv');
  await waitFor(() => modal.querySelector('[data-sale-sail-import-result]').textContent.includes('Imported 1 new'));
});

test('Sale Sail lead mail threads compose plain-text email with attachments, retry failed messages and render the mailbox', async () => {
  const lead = makeLead(false);
  const thread = {
    id: 'sst_1', subject: 'Discovery follow-up', leadId: 'ssl_1', companyId: 'ssc_1', contactId: 'ssp_1', lastMessageAt: '2026-12-20T09:10:00Z',
    messages: [
      { id: 'sse_in', threadId: 'sst_1', direction: 'inbound', status: 'received', fromEmail: 'priya@harbour.example', fromName: 'Priya Nair', toEmails: ['sales@northwind.example'], ccEmails: [], subject: 'Discovery follow-up', bodyText: 'Please send the information pack.', createdAt: '2026-12-20T09:00:00Z', receivedAt: '2026-12-20T09:00:00Z', attachments: [] },
      { id: 'sse_failed', threadId: 'sst_1', direction: 'outbound', status: 'failed', fromEmail: 'sales@northwind.example', fromName: 'Sales', toEmails: ['priya@harbour.example'], ccEmails: [], subject: 'Re: Discovery follow-up', bodyText: 'Attached is the plain text overview.', createdAt: '2026-12-20T09:10:00Z', sentAt: null, error: '550 mailbox unavailable', attachments: [{ id: 'att_1', filename: 'overview.txt', mime: 'text/plain' }] },
    ],
  };
  const settings = {
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', isDefault: true }],
    defaultAccountId: 'mq_sales', canSend: true,
  };
  const drafts = [];
  const uploads = [];
  const sent = [];
  const retried = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    listSaleSailMailThreads: async () => ({ items: [thread], total: 1, settings }),
    createSaleSailMailDraft: async (payload) => { drafts.push(payload); return { id: 'sse_new', status: 'draft', threadId: 'sst_1' }; },
    uploadAttachment: async (entityType, entityId, file, description = '') => { uploads.push({ entityType, entityId, file, description }); return { id: 'att_new', filename: file.name }; },
    sendSaleSailMailMessage: async (id) => { sent.push(id); return { id, status: 'queued' }; },
    retrySaleSailMailMessage: async (id) => { retried.push(id); return { id, status: 'queued' }; },
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  const card = await waitFor(() => document.querySelector('[data-sale-sail-mail-card] [data-sale-sail-mail-thread="sst_1"]'));
  assert.ok(document.querySelector('[data-sale-sail-mail-card] > .tt-card-body [data-sale-sail-mail-thread="sst_1"]'), 'lead email threads stay inside the padded card body');
  assert.match(card.textContent, /Please send the information pack/);
  assert.match(card.textContent, /overview\.txt/);
  assert.ok(card.querySelector('[data-sale-sail-mail-retry="sse_failed"]'), 'failed outbound mail exposes a retry action');

  card.querySelector('[data-sale-sail-mail-retry="sse_failed"]').click();
  await waitFor(() => retried.includes('sse_failed'));

  const mailHost = await waitFor(() => {
    const compose = document.querySelector('[data-sale-sail-mail-card] [data-sale-sail-mail-compose]');
    return compose ? compose.closest('[data-sale-sail-mail-card]') : null;
  });
  mailHost.querySelector('[data-sale-sail-mail-compose]').click();
  await waitFor(() => document.querySelector('.modal.show [data-sale-sail-mail-compose]'));
  const modal = document.querySelector('.modal.show');
  modal.querySelector('[data-sale-sail-mail-to]').value = 'priya@harbour.example';
  modal.querySelector('[data-sale-sail-mail-subject]').value = 'Plain text offer';
  modal.querySelector('[data-sale-sail-mail-body]').value = 'Hello Priya,\n\nPlain text only.';
  const fileInput = modal.querySelector('[data-sale-sail-mail-files]');
  const file = new File(['Attached note'], 'note.txt', { type: 'text/plain' });
  Object.defineProperty(fileInput, 'files', { value: [file], configurable: true });
  modal.querySelector('[data-sale-sail-mail-send]').click();
  await waitFor(() => sent.includes('sse_new'));
  assert.equal(drafts.length, 1);
  assert.equal(drafts[0].leadId, 'ssl_1');
  assert.deepEqual(drafts[0].toEmails, ['priya@harbour.example']);
  assert.equal(drafts[0].subject, 'Plain text offer');
  assert.match(drafts[0].bodyText, /Plain text only/);
  assert.equal(uploads.length, 1);
  assert.equal(uploads[0].entityType, 'sale_sail_mail_message');
  assert.equal(uploads[0].entityId, 'sse_new');
  assert.equal(uploads[0].file.name, 'note.txt');

  await renderSaleSailPage({ path: '/sale-sail/mail', query: {}, params: {} });
  const mailbox = await waitFor(() => document.querySelector('[data-sale-sail-mailbox]'));
  assert.match(mailbox.textContent, /Discovery follow-up/);
  assert.match(mailbox.textContent, /Plain-text CRM mail/);
});

test('Sale Sail rep mail compose sends drafts directly and keeps the CC me toggle', async () => {
  const lead = { ...makeLead(false), permissions: { canManage: true, canAssign: false, canClaim: false } };
  const settings = {
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', isDefault: true }],
    defaultAccountId: 'mq_sales', canSend: true,
  };
  const drafts = [];
  const sent = [];
  const uploads = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getSaleSailLead: async () => lead,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings }),
    createSaleSailMailDraft: async (payload) => { drafts.push(payload); return { id: 'sse_rep_draft', status: 'draft', threadId: 'sst_rep' }; },
    uploadAttachment: async (entityType, entityId, file) => { uploads.push({ entityType, entityId, file }); return { id: 'att_rep', filename: file.name }; },
    sendSaleSailMailMessage: async (id) => { sent.push(id); return { id, status: 'queued' }; },
  });
  store.state.permissions = ['app:sale_sail:view', 'app:sale_sail:manage', 'app:sale_sail:mail.use'];
  store.state.user = { id: 'usr_rep', name: 'Dana Rep', email: 'rep@example.test', roles: ['app:sale_sail:sales_rep'], roleLabel: 'Sales Representative', assignments: [] };
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  const compose = await waitFor(() => document.querySelector('[data-sale-sail-mail-card] [data-sale-sail-mail-compose]'));
  compose.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.ok(modal.querySelector('[data-sale-sail-mail-send]'), 'rep compose modal sends directly without manager approval');
  assert.equal(modal.querySelector('[data-sale-sail-mail-submit]'), null, 'no submit-for-approval action exists for mail');
  assert.ok(modal.querySelector('[data-sale-sail-mail-save-draft]'));
  modal.querySelector('[data-sale-sail-mail-to]').value = 'priya@harbour.example';
  modal.querySelector('[data-sale-sail-mail-subject]').value = 'Direct rep email';
  modal.querySelector('[data-sale-sail-mail-body]').value = 'Hello Priya, this sends directly from the rep.';
  const ccInput = modal.querySelector('[data-sale-sail-mail-cc]');
  const ccMe = modal.querySelector('[data-sale-sail-mail-cc-me]');
  assert.ok(ccMe, 'CC me button exists in the composer');
  assert.equal(ccMe.getAttribute('aria-pressed'), 'false');
  ccMe.click();
  assert.equal(ccInput.value, 'rep@example.test');
  assert.equal(ccMe.getAttribute('aria-pressed'), 'true');
  ccMe.click();
  assert.equal(ccInput.value, '');
  assert.equal(ccMe.getAttribute('aria-pressed'), 'false');
  ccMe.click();
  assert.equal(ccInput.value, 'rep@example.test');
  const fileInput = modal.querySelector('[data-sale-sail-mail-files]');
  const file = new File(['Draft attachment'], 'draft.txt', { type: 'text/plain' });
  Object.defineProperty(fileInput, 'files', { value: [file], configurable: true });
  modal.querySelector('[data-sale-sail-mail-send]').click();
  await waitFor(() => sent.includes('sse_rep_draft'));
  assert.equal(drafts.length, 1);
  assert.equal(drafts[0].leadId, 'ssl_1');
  assert.deepEqual(drafts[0].ccEmails, ['rep@example.test'], 'CC me is saved into the outgoing Cc recipients');
  assert.equal(uploads.length, 1);
  assert.equal(uploads[0].entityId, 'sse_rep_draft');
});

test('Sale Sail mail admin settings page renders known prospect domains and saves policy/account settings', async () => {
  let saved = null;
  const settings = {
    accounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', enabled: true, outboundEnabled: true, inboundEnabled: true }],
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', enabled: true, outboundEnabled: true, isDefault: true }],
    defaultAccountId: 'mq_sales',
    allowedDomains: ['partner.example'],
    unknownSenderPolicy: 'ignore',
    freeMailDomains: ['gmail.com'],
    knownDomains: [{ domain: 'prospect.example', companies: [{ id: 'ssc_1', name: 'Prospect Ltd' }] }],
    agents: { items: [{ agentName: 'sale-sail-mail-1', version: '1.0.0', accounts: ['sales@northwind.example'], lastSeenAt: '2026-12-20T09:00:00Z' }] },
    permissions: { canManage: true, canSend: true },
  };
  stubDataSource({
    getSaleSailMailSettings: async () => settings,
    saveSaleSailMailSettings: async (payload) => {
      saved = payload;
      settings.defaultAccountId = payload.defaultAccountId;
      settings.allowedDomains = String(payload.allowedDomains || '').split(/\n+/).filter(Boolean);
      settings.unknownSenderPolicy = payload.unknownSenderPolicy;
      return settings;
    },
  });
  await renderSaleSailMailSettingsPage({ path: '/admin/sale-sail/mail', isCurrent: () => true });
  const host = await waitFor(() => document.querySelector('[data-sale-sail-mail-settings]'));
  assert.match(host.textContent, /Sale Sail mail is plain text/);
  assert.match(host.textContent, /prospect\.example/);
  assert.match(host.textContent, /Prospect Ltd/);
  assert.match(host.textContent, /sale-sail-mail-1/);
  const accountRow = host.querySelector('[data-sale-sail-mail-accounts] .list-group-item');
  assert.ok(accountRow.classList.contains('align-items-center'), 'shared account rows vertically centre their badge group');
  assert.ok(accountRow.lastElementChild.classList.contains('align-items-center'), 'shared account badges are not stretched by the row flex layout');
  assert.equal(host.querySelector('[data-sale-sail-mail-default-account]').value, 'mq_sales');
  assert.equal(host.querySelector('[data-sale-sail-mail-unknown-policy]').value, 'ignore');
  host.querySelector('[data-sale-sail-mail-allowed-domains]').value = 'partner.example\nextra.example';
  host.querySelector('[data-sale-sail-mail-unknown-policy]').value = 'create_lead';
  host.querySelector('[data-sale-sail-mail-settings-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => saved !== null);
  assert.equal(saved.defaultAccountId, 'mq_sales');
  assert.equal(saved.unknownSenderPolicy, 'create_lead');
  assert.match(saved.allowedDomains, /extra\.example/);
});


test('Sale Sail overview, detail, offer widgets and mail settings consume server access maps over legacy permissions', async () => {
  stubDataSource({
    getSaleSailOverview: async () => baseOverview({
      counts: { openLeads: 1, openOpportunities: 0, companies: 1, activities: 0, pendingOfferApprovals: 1 },
      permissions: { canManage: true, canTransfer: true, canViewReports: true, canApproveOffers: true, canAssign: true },
      access: { read: true, create: false, manage: false, transfer: false, reports_read: false, view_all: false, assign: false, approve: false },
    }),
  });
  store.state.meta = { ...baseMeta(), saleSailPermissions: { accessMap: { view: true, manage: false, transfer: false, reports_read: false, approve: false } } };
  await renderSaleSailPage({ path: '/sale-sail', query: {}, params: {} });
  const overviewEl = await waitFor(() => document.querySelector('[data-sale-sail-overview]'));
  assert.equal(document.querySelector('[data-sale-sail-new-lead]'), null, 'overview access create/manage=false hides new lead despite legacy canManage=true');
  assert.equal(document.querySelector('[data-sale-sail-import-vcard]'), null, 'overview access manage=false hides import');
  assert.equal(overviewEl.querySelector('a[href="#/sale-sail/approvals"]'), null, 'overview access approve=false hides approvals link despite legacy canApproveOffers=true');

  const lead = {
    ...makeLead(false),
    permissions: { canManage: true, canClaim: true, canAssign: true, canTransfer: true, canApproveOffers: true },
    access: { read: true, create: false, manage: false, update: false, delete: false, claim: false, assign: false, transfer: false, checklist: false, approve: false },
  };
  stubDataSource({
    getSaleSailLead: async () => lead,
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: { outboundAccounts: [], canSend: false } }),
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_1', query: {}, params: {} });
  const detail = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_1"]'));
  assert.ok(detail);
  assert.equal(document.querySelector('[data-sale-sail-claim-lead-detail]'), null, 'lead access claim=false hides claim despite legacy canClaim=true');
  assert.equal(document.querySelector('[data-sale-sail-edit-lead]'), null, 'lead access manage=false hides edit');
  assert.equal(document.querySelector('[data-sale-sail-delete-lead]'), null, 'lead access manage=false hides delete');

  const strictOffer = {
    id: 'ssf_strict', title: 'Strict offer', amount: 1000, currency: 'GBP', status: 'draft', offerType: 'preliminary',
    permissions: { canEdit: true, canDelete: true, canSubmit: true, canApprove: true, canRequestChanges: true, canSendOffer: true, canMarkAccepted: true, canMarkDeclined: true, canSupersede: true },
    access: { read: true, update: false, delete: false, submit: false, approve: false, request_changes: false, send: false, mark_accepted: false, mark_declined: false, supersede: false },
  };
  const offerHtml = offersCardHtml([strictOffer], { canManage: true, canApprove: true, leadId: 'ssl_1' });
  const offerHost = document.createElement('div');
  offerHost.innerHTML = offerHtml;
  for (const selector of ['[data-sale-sail-submit-offer]', '[data-sale-sail-approve-offer]', '[data-sale-sail-request-changes-offer]', '[data-sale-sail-send-offer]', '[data-sale-sail-edit-offer]', '[data-sale-sail-delete-offer]']) {
    assert.equal(offerHost.querySelector(selector), null, `offer access map hides ${selector} despite legacy permissions`);
  }

  const thread = {
    id: 'sst_strict', subject: 'Strict thread', messages: [], permissions: { canCompose: true },
    access: { read: true, compose: false, manage: false },
  };
  const threadsHost = document.createElement('div');
  threadsHost.innerHTML = mailThreadsHtml([thread], { canSend: true });
  assert.equal(threadsHost.querySelector('[data-sale-sail-mail-reply]'), null, 'mail thread access compose=false hides reply despite legacy canCompose=true');

  const strictSettings = {
    accounts: [], outboundAccounts: [], knownDomains: [], allowedDomains: [], unknownSenderPolicy: 'create_lead', agents: { items: [] },
    permissions: { canManage: true, canSend: true },
    access: { read: true, manage: false, send: true },
  };
  stubDataSource({ getSaleSailMailSettings: async () => strictSettings });
  await renderSaleSailMailSettingsPage({ path: '/admin/sale-sail/mail', isCurrent: () => true });
  const settingsHost = await waitFor(() => document.querySelector('[data-sale-sail-mail-settings]'));
  assert.equal(settingsHost.querySelector('[data-sale-sail-mail-settings-save]'), null, 'mail settings access manage=false hides save despite legacy canManage=true');
  assert.equal(settingsHost.querySelector('[data-sale-sail-mail-default-account]').disabled, true, 'mail settings access manage=false disables inputs');
});


test('Sale Sail team filters, ownership badges and collision cues guide shared records', async () => {
  store.state.meta = {
    ...baseMeta(),
    saleSailTeams: [
      { id: 'grp_na', label: 'North America' },
      { id: 'grp_eu', label: 'Europe' },
    ],
  };
  const leadCalls = [];
  const sharedLead = {
    ...makeLead(false),
    id: 'ssl_team', teamId: 'grp_na', teamName: 'North America', ownerId: 'usr_colleague', ownerName: 'Colleague Rep',
    ownership: { state: 'colleague_owned', yours: false, unassigned: false, colleagueOwned: true, otherTeam: false, teamReadable: true },
    collision: { ownedByOther: true, shared: false, message: 'Colleague-owned by Colleague Rep in your team; editing requires ownership or manager authority.' },
    permissions: { canManage: false, canClaim: false, canAssign: false, canTransfer: false },
    access: { read: true, manage: false, update: false, delete: false, claim: false, assign: false, transfer: false, checklist: false },
  };
  const assigned = [];
  stubDataSource({
    listSaleSailLeads: async (params) => {
      leadCalls.push(params);
      return {
        items: [sharedLead], total: 1, counts: { working: 1 }, reminderCounts: { overdue: 0, stale: 0 },
        ownerFilter: params.ownerId || '', teamFilter: params.teamId || '',
      };
    },
    getSaleSailLead: async () => sharedLead,
    assignSaleSailLead: async (id, payload) => { assigned.push({ id, payload }); return sharedLead; },
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: { outboundAccounts: [], canSend: false } }),
  });
  await renderSaleSailPage({ path: '/sale-sail/leads', query: {}, params: {} });
  const leadRow = await waitFor(() => document.querySelector('[data-sale-sail-lead="ssl_team"]'));
  assert.match(leadRow.textContent, /North America/, 'lead row shows the shared team badge');
  assert.match(leadRow.textContent, /Colleague-owned/, 'lead row distinguishes colleague-owned records');
  const teamFilter = document.querySelector('[data-sale-sail-leads-team-filter]');
  assert.ok(teamFilter, 'team filter is rendered when teams are available');
  teamFilter.value = 'grp_eu';
  teamFilter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => leadCalls.some((call) => call.teamId === 'grp_eu'));
  assert.equal(leadCalls.at(-1).teamId, 'grp_eu', 'lead list passes the selected team filter to the API');

  store.state.permissions = ['app:sale_sail:view', 'app:sale_sail:manage', 'app:sale_sail:assign', 'app:sale_sail:transfer'];
  stubDataSource({
    getSaleSailLead: async () => ({
      ...sharedLead,
      permissions: { canManage: true, canClaim: false, canAssign: true, canTransfer: true },
      access: { read: true, manage: true, update: true, delete: false, claim: false, assign: true, transfer: true, checklist: true },
    }),
    assignSaleSailLead: async (id, payload) => { assigned.push({ id, payload }); return sharedLead; },
    listSaleSailMailThreads: async () => ({ items: [], total: 0, settings: { outboundAccounts: [], canSend: false } }),
  });
  await renderSaleSailPage({ path: '/sale-sail/leads/ssl_team', query: {}, params: {} });
  const detail = await waitFor(() => document.querySelector('[data-sale-sail-lead-detail="ssl_team"]'));
  const collision = await waitFor(() => detail.querySelector('[data-sale-sail-collision]'));
  assert.match(collision.textContent, /Colleague-owned by Colleague Rep/);
  const teamSelect = detail.querySelector('[data-sale-sail-assign-lead-team]');
  assert.ok(teamSelect, 'manager can reassign team ownership on lead detail');
  assert.equal(teamSelect.value, 'grp_na');
  teamSelect.value = 'grp_eu';
  detail.querySelector('[data-sale-sail-assign-lead-save]').click();
  await waitFor(() => assigned.length === 1);
  assert.equal(assigned[0].payload.teamId, 'grp_eu', 'team reassignment is sent with owner assignment');
});

test('Sale Sail companies and contacts render team badges, primary owners, collision warnings and team filters', async () => {
  store.state.meta = {
    ...baseMeta(),
    saleSailTeams: [{ id: 'grp_na', label: 'North America' }],
  };
  const companyCalls = [];
  const contactCalls = [];
  stubDataSource({
    listSaleSailCompanies: async (params) => {
      companyCalls.push(params);
      return {
        items: [{
          id: 'ssc_team', name: 'North Prospect', status: 'prospect', industry: 'Retail', source: 'outbound_call',
          teamId: 'grp_na', teamName: 'North America', contactCount: 1, converted: false,
          primaryOwnerId: 'usr_colleague', primaryOwnerName: 'Colleague Rep', ownerCount: 2,
          ownership: { state: 'colleague_owned', colleagueOwned: true },
          collision: { ownedByOther: true, shared: true, message: 'Shared record with multiple owners including Colleague Rep.' },
          access: { read: true, create: false, manage: false, update: false, delete: false },
        }],
        total: 1,
      };
    },
    listSaleSailContacts: async (params) => {
      contactCalls.push(params);
      return {
        items: [{
          id: 'ssp_team', name: 'Nora North', email: 'nora@north.example', jobTitle: 'Buyer', companyName: 'North Prospect',
          teamId: 'grp_na', teamName: 'North America', converted: false,
          primaryOwnerId: 'usr_colleague', primaryOwnerName: 'Colleague Rep', ownerCount: 1,
          ownership: { state: 'colleague_owned', colleagueOwned: true },
          collision: { ownedByOther: true, shared: false, message: 'Colleague-owned by Colleague Rep in your team; editing requires ownership or manager authority.' },
          access: { read: true, create: false, manage: false, update: false, delete: false },
        }],
        total: 1,
      };
    },
  });
  await renderSaleSailPage({ path: '/sale-sail/companies', query: {}, params: {} });
  const companyRow = await waitFor(() => document.querySelector('[data-sale-sail-company="ssc_team"]'));
  assert.match(companyRow.textContent, /North America/);
  assert.match(companyRow.textContent, /Colleague-owned/);
  assert.match(companyRow.textContent, /Primary owner:[\s\S]*Colleague Rep/);
  assert.ok(companyRow.querySelector('[data-sale-sail-collision]'));
  const contactRow = await waitFor(() => document.querySelector('[data-sale-sail-contact="ssp_team"]'));
  assert.match(contactRow.textContent, /North America/);
  assert.match(contactRow.textContent, /Colleague Rep/);
  assert.ok(contactRow.querySelector('[data-sale-sail-collision]'));
  const filter = document.querySelector('[data-sale-sail-companies-team-filter]');
  assert.ok(filter, 'companies workspace renders team filter');
  filter.value = 'grp_na';
  filter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => companyCalls.some((call) => call.teamId === 'grp_na') && contactCalls.some((call) => call.teamId === 'grp_na'));
});

test('Sale Sail mail sharing mode settings and mailbox ownership indicators render and save', async () => {
  let saved = null;
  const settings = {
    accounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', enabled: true, outboundEnabled: true }],
    outboundAccounts: [{ id: 'mq_sales', name: 'Sale Sail', email: 'sales@northwind.example', enabled: true, outboundEnabled: true }],
    defaultAccountId: 'mq_sales', allowedDomains: [], unknownSenderPolicy: 'create_lead', sharingMode: 'team_shared',
    knownDomains: [], agents: { items: [] }, permissions: { canManage: true, canSend: true },
    access: { read: true, manage: true, send: true },
  };
  stubDataSource({
    getSaleSailMailSettings: async () => settings,
    saveSaleSailMailSettings: async (payload) => { saved = payload; return { ...settings, ...payload }; },
  });
  await renderSaleSailMailSettingsPage({ path: '/admin/sale-sail/mail', isCurrent: () => true });
  const host = await waitFor(() => document.querySelector('[data-sale-sail-mail-settings]'));
  const modeSelect = host.querySelector('[data-sale-sail-mail-sharing-mode]');
  assert.ok(modeSelect, 'mail sharing mode control is rendered');
  assert.equal(modeSelect.value, 'team_shared');
  modeSelect.value = 'tenant_view_all';
  host.querySelector('[data-sale-sail-mail-settings-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => saved !== null);
  assert.equal(saved.sharingMode, 'tenant_view_all', 'sharing mode is saved through mail settings API');

  store.state.meta = {
    ...baseMeta(),
    saleSailTeams: [{ id: 'grp_na', label: 'North America' }],
  };
  const threadCalls = [];
  const thread = {
    id: 'sst_team', subject: 'Team follow-up', teamId: 'grp_na', teamName: 'North America',
    ownerId: 'usr_colleague', ownerName: 'Colleague Rep', sharingMode: 'team_shared', lastMessageAt: '2026-12-20T09:10:00Z',
    ownership: { yours: false, unassigned: false, colleagueOwned: true, teamShared: true, teamReadable: true, mode: 'team_shared' },
    messages: [{ id: 'sse_team', direction: 'outbound', status: 'queued', fromEmail: 'sales@northwind.example', toEmails: ['priya@harbour.example'], subject: 'Team follow-up', bodyText: 'Shared body', createdAt: '2026-12-20T09:10:00Z', attachments: [] }],
    permissions: { canCompose: false, canViewAll: false },
    access: { read: true, compose: false, manage: false },
  };
  stubDataSource({
    listSaleSailMailThreads: async (params) => {
      threadCalls.push(params);
      return { items: [thread], total: 1, settings: { outboundAccounts: [], canSend: true, sharingMode: 'team_shared' } };
    },
    getSaleSailMailSettings: async () => settings,
  });
  await renderSaleSailPage({ path: '/sale-sail/mail', query: {}, params: {} });
  const mailbox = await waitFor(() => document.querySelector('[data-sale-sail-mailbox]'));
  assert.match(mailbox.querySelector('[data-sale-sail-mail-sharing-mode]').textContent, /Team shared/);
  const threadEl = mailbox.querySelector('[data-sale-sail-mail-thread="sst_team"]');
  assert.match(threadEl.textContent, /North America/, 'mail thread shows team ownership');
  assert.match(threadEl.textContent, /Colleague-owned/, 'mail thread shows ownership state');
  assert.match(threadEl.textContent, /Team shared/, 'mail thread shows sharing mode');
  const mailTeamFilter = mailbox.querySelector('[data-sale-sail-mail-team-filter]');
  assert.ok(mailTeamFilter, 'mailbox renders team filter');
  mailTeamFilter.value = 'grp_na';
  mailTeamFilter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => threadCalls.some((call) => call.teamId === 'grp_na'));
});
