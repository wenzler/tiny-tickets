import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

// Import application modules after globals exist because data/index.js reads
// the base-path meta tag at module evaluation time.
const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { FormRenderer } = await import('../../public/assets/js/ui/form-renderer.js');
const { openModal, openFormModal } = await import('../../public/assets/js/ui/modal.js');
const { createAttachmentsPanel } = await import('../../public/assets/js/ui/attachments.js');
const { attachRequesterAutocomplete } = await import('../../public/assets/js/ui/requester-autocomplete.js');
const { initContactLinks } = await import('../../public/assets/js/ui/contacts.js');
const { renderKnowledgePage } = await import('../../public/assets/js/ui/tiny-tickets/knowledge.js');
const { renderServiceRequestsPage } = await import('../../public/assets/js/ui/tiny-tickets/service-requests.js');
const { renderDcimPage } = await import('../../public/assets/js/ui/tiny-tickets/dcim.js');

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
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('FormRenderer handles conditional fields, selects, validation, key-value and list rows', async () => {
  const template = {
    id: 'asset_test',
    fields: [
      { name: 'title', label: 'Title', type: 'text', required: true, col: 6 },
      { name: 'type', label: 'Type', type: 'select', optionsSource: 'assetTypes', default: 'service', col: 6 },
      { name: 'room', label: 'Room', type: 'text', visibleIf: { field: 'type', equals: 'room' }, col: 6 },
      { name: 'server', label: 'Hostname', type: 'text', visibleIf: { field: 'type', equals: 'server' }, col: 6 },
      { name: 'location', label: 'Location', type: 'select', optionsSource: 'locations', emptyOption: 'Not set', col: 6 },
      { name: 'customFields', label: 'Custom fields', type: 'key-value', col: 12 },
      { name: 'interfaces', label: 'Interfaces', type: 'list', col: 12, itemFields: [
        { name: 'name', label: 'Interface', type: 'text', col: 6 },
        { name: 'connectedSwitchId', label: 'Switch', type: 'select', optionsSource: 'switches', emptyOption: 'Not connected', col: 6 },
      ] },
    ],
  };
  let submitted = null;
  const renderer = new FormRenderer({
    form: template,
    meta: {
      assetTypes: [{ id: 'service', label: 'Service' }, { id: 'server', label: 'Server' }, { id: 'room', label: 'Room' }],
      locations: [{ id: 'London DC1', label: 'London DC1' }],
      switches: [{ id: 'sw_1', label: 'sw-1' }],
    },
    permissions: [],
    values: { location: 'Legacy site', customFields: { costCentre: 'CC1' }, interfaces: [{ name: 'eth0', connectedSwitchId: 'sw_1' }] },
    onSubmit: async (values) => { submitted = values; },
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);

  const fieldWrap = (name) => host.querySelector(`[data-field="${name}"]`);
  assert.equal(fieldWrap('room').hidden, true);
  assert.equal(fieldWrap('server').hidden, true);
  const locationSelect = fieldWrap('location').querySelector('select');
  assert.equal(locationSelect.value, 'Legacy site');
  assert.match(locationSelect.textContent, /Legacy site \(existing value\)/);

  const typeSelect = fieldWrap('type').querySelector('select');
  typeSelect.value = 'room';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(fieldWrap('room').hidden, false);
  assert.equal(fieldWrap('server').hidden, true);
  typeSelect.value = 'server';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(fieldWrap('room').hidden, true);
  assert.equal(fieldWrap('server').hidden, false);

  assert.equal(fieldWrap('customFields').querySelectorAll('[data-kv-row]').length, 1);
  fieldWrap('customFields').querySelector('[data-kv-add]').click();
  const kvRows = fieldWrap('customFields').querySelectorAll('[data-kv-row]');
  assert.equal(kvRows.length, 2);
  kvRows[1].querySelector('[data-kv-key]').value = 'assetCustodian';
  kvRows[1].querySelector('[data-kv-value]').value = 'Finance team';

  assert.equal(fieldWrap('interfaces').querySelectorAll('[data-list-row]').length, 1);
  fieldWrap('interfaces').querySelector('[data-list-add]').click();
  const listRows = fieldWrap('interfaces').querySelectorAll('[data-list-row]');
  assert.equal(listRows.length, 2);
  listRows[1].querySelector('[data-list-field="name"]').value = 'eth1';
  listRows[1].querySelector('[data-list-field="connectedSwitchId"]').value = 'sw_1';

  fieldWrap('title').querySelector('input').value = '';
  assert.equal(renderer.validate(), false);
  assert.match(fieldWrap('title').querySelector('[data-error]').textContent, /required/i);

  fieldWrap('title').querySelector('input').value = 'Payroll Server';
  assert.equal(renderer.validate(), true);
  const values = renderer.getValues();
  assert.equal(values.title, 'Payroll Server');
  assert.equal(values.room, undefined);
  assert.equal(values.server, '');
  assert.deepEqual(values.customFields, { costCentre: 'CC1', assetCustodian: 'Finance team' });
  assert.deepEqual(values.interfaces, [
    { name: 'eth0', connectedSwitchId: 'sw_1' },
    { name: 'eth1', connectedSwitchId: 'sw_1' },
  ]);
});

test('FormRenderer autocomplete fields search options, select canonical IDs, filter dependents and validate selection', async () => {
  const renderer = new FormRenderer({
    form: {
      id: 'autocomplete_test',
      fields: [
        { name: 'subjectType', label: 'Subject type', type: 'select', options: [{ value: 'service', label: 'Service' }, { value: 'asset', label: 'Asset' }], default: 'service', col: 6 },
        { name: 'subject', label: 'Subject', type: 'autocomplete', optionsSource: 'subjectOptions', filterByField: 'subjectType', parentField: 'subjectType', required: true, placeholder: 'Search subjects', col: 6 },
        { name: 'owner', label: 'Owner', type: 'autocomplete', optionsSource: 'users', col: 6 },
        { name: 'free', label: 'Free entry', type: 'autocomplete', optionsSource: 'users', allowCustom: true, col: 6 },
      ],
    },
    meta: {
      subjectOptions: [
        { id: 'svc_1', label: 'CI-001 - Payments', subjectType: 'service', ownerId: 'usr_1' },
        { id: 'svc_2', label: 'CI-002 - Portal', subjectType: 'service', ownerId: 'usr_2' },
        { id: 'ast_1', label: 'SRV-1 - Host', subjectType: 'asset' },
      ],
      users: [
        { id: 'usr_1', name: 'Alice Admin', email: 'alice@example.test' },
        { id: 'usr_2', name: 'Bob Owner', email: 'bob@example.test' },
      ],
    },
    permissions: [],
    values: { owner: 'usr_2' },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  const wrap = (name) => host.querySelector(`[data-field="${name}"]`);
  const subject = wrap('subject');
  const subjectInput = subject.querySelector('[data-autocomplete-input]');
  const subjectHidden = subject.querySelector('[data-autocomplete-value]');
  const owner = wrap('owner');
  assert.equal(owner.querySelector('[data-autocomplete-input]').value, 'Bob Owner', 'existing id resolves to label');
  assert.equal(owner.querySelector('[data-autocomplete-value]').value, 'usr_2');

  subjectInput.focus();
  assert.ok(subject.querySelector('[data-autocomplete-option-value="svc_1"]'));
  assert.ok(subject.querySelector('[data-autocomplete-option-value="svc_2"]'));
  assert.equal(subject.querySelector('[data-autocomplete-option-value="ast_1"]'), null, 'dependent filter hides other subject types');
  subjectInput.value = 'portal';
  subjectInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(subject.querySelector('[data-autocomplete-option-value="svc_1"]'), null, 'typing filters autocomplete options');
  subject.querySelector('[data-autocomplete-option-value="svc_2"]').click();
  assert.equal(subjectHidden.value, 'svc_2');
  assert.equal(subjectInput.value, 'CI-002 - Portal');
  assert.equal(subject.querySelector('[data-autocomplete-menu]').hidden, true);

  const kindSelect = wrap('subjectType').querySelector('select');
  kindSelect.value = 'asset';
  kindSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(subjectHidden.value, '', 'changing parent field clears an incompatible selected value');
  subjectInput.click();
  assert.ok(subject.querySelector('[data-autocomplete-option-value="ast_1"]'));
  assert.equal(subject.querySelector('[data-autocomplete-option-value="svc_2"]'), null);
  subject.querySelector('[data-autocomplete-option-value="ast_1"]').click();
  assert.equal(subjectHidden.value, 'ast_1');

  const ownerInput = owner.querySelector('[data-autocomplete-input]');
  ownerInput.focus();
  ownerInput.value = 'alice@example.test';
  ownerInput.dispatchEvent(new Event('input', { bubbles: true }));
  owner.querySelector('[data-autocomplete-option-value="usr_1"]').click();
  assert.equal(owner.querySelector('[data-autocomplete-value]').value, 'usr_1');
  assert.equal(ownerInput.value, 'Alice Admin');

  const free = wrap('free');
  const freeInput = free.querySelector('[data-autocomplete-input]');
  freeInput.value = 'custom person';
  freeInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(free.querySelector('[data-autocomplete-value]').value, 'custom person');

  assert.equal(renderer.validate(), true);
  assert.deepEqual(renderer.getValues(), { subjectType: 'asset', subject: 'ast_1', owner: 'usr_1', free: 'custom person' });
  renderer.setValues({ subject: 'svc_1' });
  assert.equal(subjectHidden.value, '', 'setValues rejects an option incompatible with the filter');
  kindSelect.value = 'service';
  kindSelect.dispatchEvent(new Event('change', { bubbles: true }));
  renderer.setValues({ subject: 'svc_2' });
  assert.equal(renderer.getValues().subject, 'svc_2', 'setValues resolves a valid option id');

  ownerInput.focus();
  ownerInput.value = 'not a real user';
  ownerInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(owner.querySelector('[data-autocomplete-value]').value, '');
  assert.equal(renderer.validate(), false);
  assert.match(owner.querySelector('[data-error]').textContent, /Select an option from the list/);
});

test('FormRenderer auto-switches long selects to searchable autocomplete and large multi-selects to Bootstrap Table pickers', async () => {
  const longOptions = Array.from({ length: 31 }, (_, index) => ({ id: `opt_${index + 1}`, label: `Option ${index + 1}` }));
  const manyAssets = Array.from({ length: 14 }, (_, index) => ({
    id: `ast_${index + 1}`, ciNumber: `CI-${String(index + 1).padStart(3, '0')}`, name: `Service ${index + 1}`, label: `CI-${String(index + 1).padStart(3, '0')} - Service ${index + 1}`,
  }));
  const renderer = new FormRenderer({
    form: {
      id: 'adaptive_widgets',
      fields: [
        { name: 'small', label: 'Small list', type: 'select', options: [{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }], col: 6 },
        { name: 'large', label: 'Large list', type: 'select', optionsSource: 'longOptions', col: 6, required: true },
        { name: 'assets', label: 'Affected CIs / services', type: 'checkbox-group', optionsSource: 'assets', col: 12 },
        { name: 'changes', label: 'Linked changes', type: 'multiselect-table', optionsSource: 'changeOptions', col: 12 },
      ],
    },
    meta: {
      longOptions,
      assets: manyAssets,
      changeOptions: [{ id: 'chg_1', label: 'CHG-1 - First' }, { id: 'chg_2', label: 'CHG-2 - Second' }],
    },
    permissions: [],
    values: { large: 'opt_30', assets: ['ast_1'], changes: ['chg_1'] },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  const field = (name) => host.querySelector(`[data-field="${name}"]`);
  assert.ok(field('small').querySelector('select'), 'small selects stay native selects');
  assert.equal(field('large').querySelector('select'), null, '31-option select switches to autocomplete');
  const largeInput = field('large').querySelector('[data-autocomplete-input]');
  assert.equal(largeInput.value, 'Option 30');
  largeInput.focus();
  largeInput.value = 'Option 31';
  largeInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.ok(field('large').querySelector('[data-autocomplete-option-value="opt_31"]'));
  field('large').querySelector('[data-autocomplete-option-value="opt_31"]').click();
  assert.equal(field('large').querySelector('[data-autocomplete-value]').value, 'opt_31');

  assert.ok(field('assets').querySelector('[data-multiselect-table]'), 'large checkbox-group switches to Bootstrap Table picker');
  assert.equal(field('assets').querySelector('.tt-check-grid'), null);
  const assetRoot = field('assets');
  assert.ok(assetRoot.querySelector('.bootstrap-table'));
  const asset2 = await waitFor(() => assetRoot.querySelector('tr[data-multiselect-value="ast_2"] input[type="checkbox"]'));
  asset2.click();
  assert.deepEqual(renderer.getValues().assets, ['ast_1', 'ast_2']);
  const search = assetRoot.querySelector('.fixed-table-toolbar input');
  assert.ok(search, 'table picker is searchable');
  search.value = 'Service 12';
  search.dispatchEvent(new Event('keyup', { bubbles: true }));
  await waitFor(() => assetRoot.querySelectorAll('tbody tr').length === 1, { timeout: 2000 });
  assert.ok(assetRoot.querySelector('tr[data-multiselect-value="ast_12"]'));
  assetRoot.querySelector('tr[data-multiselect-value="ast_12"] input[type="checkbox"]').click();
  assert.deepEqual(renderer.getValues().assets, ['ast_1', 'ast_2', 'ast_12'], 'filtering the picker keeps hidden selections');

  const changeRoot = field('changes');
  assert.ok(changeRoot.querySelector('tr[data-multiselect-value="chg_1"] input[type="checkbox"]').checked);
  assert.deepEqual(renderer.getValues().changes, ['chg_1']);
});

test('FormRenderer normalizes uppercase fields while typing, on setValues and on submit', () => {
  const renderer = new FormRenderer({
    form: {
      id: 'uppercase_test',
      fields: [{ name: 'key', label: 'Project key', type: 'text', uppercase: true, required: true, pattern: '[A-Z][A-Z0-9]{1,9}', col: 12 }],
    },
    meta: {},
    permissions: [],
    values: { key: 'crepe' },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  const input = host.querySelector('input[name="key"]');
  assert.equal(input.value, 'CREPE', 'initial value is uppercased');
  assert.equal(input.getAttribute('autocapitalize'), 'characters');
  input.value = 'ops2';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(input.value, 'OPS2', 'typed lowercase is converted without pressing Shift');
  assert.equal(renderer.validate(), true, 'uppercase pattern validates after auto-conversion');
  assert.equal(renderer.getValues().key, 'OPS2');
  renderer.setValues({ key: 'new-proj' });
  assert.equal(host.querySelector('input[name="key"]').value, 'NEW-PROJ');
  assert.equal(renderer.getValues().key, 'NEW-PROJ');
});

test('FormRenderer key-value supports option-backed keys, numeric values and duplicate validation', async () => {
  const template = {
    id: 'limits_test',
    fields: [{
      name: 'limits', label: 'WIP limits', type: 'key-value', col: 12,
      keyOptionsSource: 'workItemStatuses', keyEmptyOption: 'Select status',
      valueType: 'number', valueMin: 0, valueMax: 999,
      valueError: 'Enter a whole-number limit between 0 and 999.',
    }],
  };
  const renderer = new FormRenderer({
    form: template,
    meta: {
      workItemStatuses: [
        { id: 'in_progress', label: 'In progress' },
        { id: 'review', label: 'In review' },
      ],
    },
    permissions: [],
    values: { limits: { in_progress: 2 } },
    onSubmit: async () => {},
  });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  const wrap = host.querySelector('[data-field="limits"]');
  const rows = wrap.querySelectorAll('[data-kv-row]');
  assert.equal(rows.length, 1);
  const keySelect = rows[0].querySelector('select[data-kv-key]');
  assert.ok(keySelect, 'key is a select when keyOptionsSource is configured');
  assert.equal(rows[0].querySelector('input[data-kv-key]'), null, 'no free-text key input');
  assert.equal(keySelect.value, 'in_progress');
  assert.match(keySelect.textContent, /In progress/);
  assert.match(keySelect.textContent, /In review/);
  const valueInput = rows[0].querySelector('input[data-kv-value]');
  assert.equal(valueInput.type, 'number');
  assert.equal(valueInput.value, '2');

  wrap.querySelector('[data-kv-add]').click();
  const rows2 = wrap.querySelectorAll('[data-kv-row]');
  rows2[1].querySelector('select[data-kv-key]').value = 'review';
  rows2[1].querySelector('input[data-kv-value]').value = 'abc';
  assert.equal(renderer.validate(), false);
  assert.match(wrap.querySelector('[data-error]').textContent, /whole-number/);
  rows2[1].querySelector('input[data-kv-value]').value = '3';
  assert.equal(renderer.validate(), true);
  assert.deepEqual(renderer.getValues().limits, { in_progress: 2, review: 3 });

  rows2[1].querySelector('select[data-kv-key]').value = 'in_progress';
  assert.equal(renderer.validate(), false);
  assert.match(wrap.querySelector('[data-error]').textContent, /once/);
});

test('form modal submits and closes, and a link inside a modal closes before navigation', async () => {
  stubDataSource({
    getForm: async () => ({ id: 'simple', fields: [{ name: 'title', label: 'Title', type: 'text', required: true, col: 12 }] }),
  });
  let submitted = null;
  const promise = openFormModal({
    title: 'Simple form',
    formName: 'simple',
    values: {},
    onSubmit: async (values) => { submitted = values; return { ok: true }; },
  });
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const input = modal.querySelector('input[name="title"]');
  input.value = 'Hello';
  input.dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('[data-modal-submit]').click();
  const result = await promise;
  assert.deepEqual(result, { ok: true });
  assert.deepEqual(submitted, { title: 'Hello' });
  await waitFor(() => !document.querySelector('.modal.show'));

  const linkModal = openModal({ title: 'Linked details', bodyHtml: '<a class="inside-link" href="#/tickets/tkt_123">Open incident</a>' });
  linkModal.show();
  await waitFor(() => document.querySelector('.modal.show .inside-link'));
  document.querySelector('.modal.show .inside-link').click();
  await waitFor(() => dom.window.location.hash === '#/tickets/tkt_123');
  await waitFor(() => !document.querySelector('.modal.show'));
  assert.equal(dom.window.location.hash, '#/tickets/tkt_123');
});

test('knowledge cards open the article modal with attachments (regression)', async () => {
  const article = {
    id: 'kb_1', reference: 'KB-000001', title: 'VPN troubleshooting', summary: 'How to reconnect', body: 'Detailed article body',
    status: 'published', category: 'troubleshooting', audience: 'end_user', assetIds: [], assets: [], tags: [],
  };
  let listed = 0;
  stubDataSource({
    listKnowledge: async () => ({ items: [article], counts: { total: 1, published: 1 } }),
    getKnowledge: async () => article,
    actionKnowledge: async () => article,
    updateKnowledge: async () => article,
    createKnowledge: async () => article,
    listAttachments: async () => { listed++; return { items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }; },
    deleteAttachment: async () => ({}),
  });
  await renderKnowledgePage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-action="open-kb"]'));
  assert.ok(document.querySelector('#knowledge-table')?.closest('.bootstrap-table'), 'knowledge list uses Bootstrap Table');
  assert.ok(document.querySelector('#kb-audience'), 'knowledge list exposes audience filter');
  assert.match(card.textContent, /End user/, 'knowledge card shows end-user audience badge');
  card.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /KB-000001/);
  assert.match(modal.querySelector('.modal-body').textContent, /VPN troubleshooting|Detailed article body/);
  assert.match(modal.querySelector('.modal-body').textContent, /End user/, 'knowledge article modal shows audience');
  const attachmentPanel = modal.querySelector('[data-attachments-panel]');
  assert.ok(attachmentPanel);
  assert.ok(attachmentPanel.classList.contains('mt-4') && attachmentPanel.classList.contains('mb-4'), 'attachments panel separates itself from content above and below');
  await waitFor(() => listed > 0);
  assert.ok(listed > 0, 'attachments panel requested the knowledge attachments');
});

test('service request cards open the detail dialog (regression)', async () => {
  const sr = {
    id: 'srv_1', reference: 'SR-000001', title: 'New starter', description: 'Provision accounts and laptop', status: 'new',
    priority: 'medium', priorityLabel: 'P3 - Medium', catalogItem: 'new-starter', catalogItemLabel: 'New starter onboarding',
    category: 'other', requesterName: 'Rita', requesterEmail: 'rita@example.com', requestedById: 'usr_rita', assetIds: [], assets: [],
  };
  stubDataSource({
    listServiceRequests: async () => ({ items: [sr], counts: { total: 1 } }),
    getServiceRequest: async () => sr,
    actionServiceRequest: async () => sr,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    deleteAttachment: async () => ({}),
  });
  await renderServiceRequestsPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-action="open-sr"]'));
  assert.ok(document.querySelector('#service-requests-table').closest('.bootstrap-table'));
  assert.ok(document.querySelector('#service-requests-table').classList.contains('tt-table-stack'));
  assert.equal(card.tagName, 'A');
  assert.equal(card.getAttribute('href'), '#/service-requests?open=srv_1');
  assert.equal(document.querySelector('[aria-label="Open service request SR-000001"]'), null);
  assert.equal(document.querySelector('.tt-change-card[role="button"]'), null);
  const row = document.querySelector('[data-sr-row="srv_1"]');
  assert.ok(row.classList.contains('tt-row-clickable'));
  row.querySelector('td.tt-col-schedule').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /SR-000001/);
  assert.ok(modal.querySelector('[data-attachments-panel]'));
});

test('attachments panel lists escaped names, uploads files and refreshes', async () => {
  let items = [{ id: 'att_1', filename: '<img src=x onerror=alert(1)>.txt', mime: 'text/plain', extension: 'txt', sizeBytes: 12, description: '<b>note</b>', uploadedByName: 'Dana', uploadedAt: new Date().toISOString(), canDelete: true }];
  const uploads = [];
  stubDataSource({
    listAttachments: async () => ({ items, limits: { maxBytes: 1024 * 1024, maxPerEntity: 5 } }),
    uploadAttachment: async (type, id, file, description) => { uploads.push({ type, id, name: file.name, description }); items = [...items, { id: 'att_2', filename: file.name, mime: 'text/plain', extension: 'txt', sizeBytes: 5, description, uploadedByName: 'Dana', uploadedAt: new Date().toISOString(), canDelete: true }]; return items[1]; },
    deleteAttachment: async () => ({}),
    downloadAttachment: async () => ({ blob: new Blob(['hello']), filename: 'note.txt' }),
  });
  const panel = createAttachmentsPanel({ entityType: 'ticket', entityId: 'tkt_1', canUpload: true });
  document.body.appendChild(panel);
  await waitFor(() => panel.querySelectorAll('[data-attachment-id]').length === 1);
  const nameEl = panel.querySelector('.tt-attachment-name');
  assert.equal(nameEl.textContent, '<img src=x onerror=alert(1)>.txt');
  assert.equal(panel.querySelector('.tt-attachment-name img'), null, 'filename is rendered as text, not HTML');
  assert.equal(panel.querySelector('.tt-attachment-desc').textContent, '<b>note</b>');
  assert.equal(panel.querySelector('[data-att-hint]').textContent.includes('Max 1 MB per file'), true);

  const fileInput = panel.querySelector('input[type="file"]');
  const file = new dom.window.File(['hello'], 'note.txt', { type: 'text/plain' });
  Object.defineProperty(fileInput, 'files', { value: [file], configurable: true });
  panel.querySelector('input[name="description"]').value = 'UI upload';
  panel.querySelector('[data-att-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => uploads.length === 1);
  assert.deepEqual(uploads[0], { type: 'ticket', id: 'tkt_1', name: 'note.txt', description: 'UI upload' });
  await waitFor(() => panel.querySelectorAll('[data-attachment-id]').length === 2);
  // jsdom does not clear a manually defined files property on form.reset(); clear it explicitly.
  Object.defineProperty(fileInput, 'files', { value: [], configurable: true });
  panel.querySelector('[data-att-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => panel.querySelector('[data-att-error]') && !panel.querySelector('[data-att-error]').classList.contains('d-none'));
  assert.equal(uploads.length, 1);
});

test('requester autocomplete queries the tenant directory and fills contact fields', async () => {
  const form = {
    id: 'ticket_test',
    fields: [
      { name: 'requesterName', type: 'text', label: 'Requester name', col: 6 },
      { name: 'requesterEmail', type: 'email', label: 'Requester email', col: 6 },
      { name: 'requesterJobTitle', type: 'text', label: 'Job title', col: 4 },
      { name: 'requesterPhone', type: 'text', label: 'Phone', col: 4 },
      { name: 'requesterLocation', type: 'text', label: 'Location', col: 4 },
    ],
  };
  const queries = [];
  stubDataSource({
    lookupContacts: async (query) => {
      queries.push(query);
      return { rows: [{ id: 'usr_1', name: 'Alex Morgan', email: 'alex@example.com', title: 'Incident Manager', phone: '+44 1234', location: 'London' }] };
    },
  });
  const renderer = new FormRenderer({ form, meta: {}, permissions: [], values: {}, onSubmit: async () => {} });
  const host = document.createElement('div');
  document.body.appendChild(host);
  renderer.mount(host);
  attachRequesterAutocomplete(renderer);
  const nameField = host.querySelector('.tt-field[data-field="requesterName"]');
  const emailField = host.querySelector('.tt-field[data-field="requesterEmail"]');
  assert.ok(nameField.querySelector('[data-autocomplete]'), 'requester name uses the shared autocomplete widget');
  assert.ok(emailField.querySelector('[data-autocomplete]'), 'requester email uses the shared autocomplete widget');
  const nameInput = host.querySelector('[name="requesterName"]');
  nameInput.value = 'Alex';
  nameInput.dispatchEvent(new Event('input', { bubbles: true }));
  const option = await waitFor(() => nameField.querySelector('[data-autocomplete-menu] [data-autocomplete-option]'), { timeout: 2000 });
  assert.equal(queries.at(-1), 'Alex');
  assert.match(nameField.querySelector('.tt-autocomplete-option-meta').textContent, /alex@example.com/);
  option.click();
  assert.equal(host.querySelector('[name="requesterName"]').value, 'Alex Morgan');
  assert.equal(host.querySelector('[name="requesterEmail"]').value, 'alex@example.com');
  assert.equal(host.querySelector('[name="requesterJobTitle"]').value, 'Incident Manager');
  assert.equal(host.querySelector('[name="requesterPhone"]').value, '+44 1234');
  assert.equal(host.querySelector('[name="requesterLocation"]').value, 'London');
  assert.equal(nameField.querySelector('[data-autocomplete-menu]').hidden, true);
  assert.equal(renderer.getValues().requesterEmail, 'alex@example.com', 'selected requester fills submitted values');
});

test('clicking a user contact link opens the contact card modal', async () => {
  store.state.meta = { ...store.state.meta, roles: [{ id: 'app:tiny_tickets:incident_coordinator', label: 'Incident Coordinator', color: 'info' }] };
  stubDataSource({
    getContact: async (id) => ({ id, name: 'Tessa Owner', email: 'tessa@example.com', title: 'Finance Systems Owner', phone: '+44 20 0000', location: 'London HQ', active: true, authSource: 'ldap', roles: ['app:tiny_tickets:incident_coordinator'], groups: [{ id: 'grp_1', name: 'Service Desk' }] }),
  });
  initContactLinks();
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.dataset.contactId = 'usr_tessa';
  btn.textContent = 'Tessa Owner';
  document.body.appendChild(btn);
  btn.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('.modal-title').textContent, 'Tessa Owner');
  assert.match(modal.textContent, /Finance Systems Owner/);
  assert.match(modal.textContent, /\+44 20 0000/);
  assert.match(modal.textContent, /London HQ/);
  assert.match(modal.textContent, /LDAP \/ Active Directory/);
  assert.ok(modal.querySelector('a[href="mailto:tessa@example.com"]'));
  assert.ok(modal.querySelector('a[href^="tel:"]'));
});

test('DCIM cascades country -> location -> room, renders racks and confirms a drag/drop move', async () => {
  const assets = [
    { id: 'room_1', ciNumber: 'CI-1', name: 'London DC1', type: 'room', country: 'United Kingdom', location: 'London DC1', isDecommissioned: false },
    { id: 'rack_1', ciNumber: 'CI-2', name: 'LDN-A01', type: 'rack', roomId: 'room_1', rackCapacityU: 10, isDecommissioned: false },
    { id: 'rack_2', ciNumber: 'CI-3', name: 'LDN-A02', type: 'rack', roomId: 'room_1', rackCapacityU: 10, isDecommissioned: false },
    { id: 'sw_1', ciNumber: 'CI-4', name: 'sw-a01', type: 'switch', rackId: 'rack_1', rackPositionU: 10, heightU: 1, isDecommissioned: false },
    { id: 'srv_1', ciNumber: 'CI-5', name: 'app-01', type: 'server', rackId: 'rack_1', rackPositionU: 1, heightU: 1, hostname: 'app-01.example', isDecommissioned: false },
  ];
  const moves = [];
  stubDataSource({
    listAssets: async () => ({ rows: assets.map((a) => ({ ...a })) }),
    updateAsset: async (id, payload) => {
      moves.push({ id, payload });
      const target = assets.find((a) => a.id === id);
      if (target) Object.assign(target, payload);
      return { ...target };
    },
  });
  await renderDcimPage({ query: {}, params: {}, isCurrent: () => true });
  assert.match(document.querySelector('[data-dcim-summary]').textContent, /Select a country, location and room/);
  assert.equal(document.querySelectorAll('[data-dcim-rack]').length, 0);

  const country = document.querySelector('#dcim-country');
  country.value = 'United Kingdom';
  country.dispatchEvent(new Event('change', { bubbles: true }));
  const location = document.querySelector('#dcim-location');
  assert.equal(location.disabled, false);
  location.value = 'London DC1';
  location.dispatchEvent(new Event('change', { bubbles: true }));
  const room = document.querySelector('#dcim-room');
  assert.equal(room.disabled, false);
  room.value = 'room_1';
  room.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => document.querySelectorAll('[data-dcim-rack]').length === 2);
  assert.equal(document.querySelectorAll('.tt-rack-node').length, 2);
  const switchNode = document.querySelector('.tt-rack-node.switch');
  assert.equal(switchNode.style.gridRow, '1 / span 1');

  const node = document.querySelector('.tt-rack-node[data-asset-id="srv_1"]');
  const targetRack = [...document.querySelectorAll('[data-dcim-rack]')].find((r) => r.dataset.dcimRack === 'rack_2');
  const slot = [...targetRack.querySelectorAll('.tt-rack-slot')].find((s) => s.dataset.dropU === '5');
  const dataTransfer = { data: {}, setData(k, v) { this.data[k] = v; }, getData(k) { return this.data[k] || ''; }, effectAllowed: '', dropEffect: '' };
  const fireDrag = (el, type) => {
    const ev = new Event(type, { bubbles: true, cancelable: true });
    Object.defineProperty(ev, 'dataTransfer', { value: dataTransfer });
    el.dispatchEvent(ev);
  };
  fireDrag(node, 'dragstart');
  assert.ok(node.classList.contains('tt-dragging'));
  fireDrag(slot, 'dragover');
  assert.ok(slot.classList.contains('tt-rack-slot-hover'));
  fireDrag(slot, 'drop');
  const confirmModal = await waitFor(() => document.querySelector('.modal.show'));
  await new Promise((resolve) => setTimeout(resolve, 30)); // wait for Bootstrap show transition to finish
  assert.match(confirmModal.querySelector('.modal-title').textContent, /Move CI-5/);
  assert.match(confirmModal.querySelector('.modal-body').textContent, /LDN-A01 U1.*LDN-A02 at U5/s);
  assert.equal(moves.length, 0, 'no move is sent before confirmation');
  confirmModal.querySelector('[data-confirm]').click();
  await waitFor(() => moves.length === 1);
  assert.deepEqual(moves[0], { id: 'srv_1', payload: { rackId: 'rack_2', rackPositionU: 5 } });
  await waitFor(() => document.querySelector('[data-dcim-rack="rack_2"] .tt-rack-node[data-asset-id="srv_1"]'));
  const moved = document.querySelector('[data-dcim-rack="rack_2"] .tt-rack-node[data-asset-id="srv_1"]');
  assert.equal(moved.style.gridRow, '6 / span 1');
  assert.ok(moved.classList.contains('tt-rack-node-moved'));
});
