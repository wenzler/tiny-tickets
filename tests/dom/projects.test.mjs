import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderProjectsPage } = await import('../../public/assets/js/pages/projects.js');
const { renderProjectOverviewPage } = await import('../../public/assets/js/pages/project-overview.js');
const { renderProjectBacklogPage } = await import('../../public/assets/js/pages/project-backlog.js');
const { renderProjectBoardPage } = await import('../../public/assets/js/pages/project-board.js');
const { renderProjectPlanningPage } = await import('../../public/assets/js/pages/project-planning.js');
const { renderProjectStandupPage } = await import('../../public/assets/js/pages/project-standup.js');
const { renderSprintReviewPage } = await import('../../public/assets/js/pages/sprint-review.js');
const { renderRoadmapPage, renderPortfolioRoadmapPage } = await import('../../public/assets/js/pages/roadmap.js');
const { renderPortfolioReportPage } = await import('../../public/assets/js/pages/portfolio-report.js');
const { renderWorkItemDetailPage } = await import('../../public/assets/js/pages/work-item-detail.js');
const { renderProjectCeremoniesPage } = await import('../../public/assets/js/pages/project-ceremonies.js');
const { renderProjectCeremonyRecordsPage } = await import('../../public/assets/js/pages/project-ceremony-records.js');
const { renderProjectPrince2Page } = await import('../../public/assets/js/pages/project-prince2.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { brandForPath } = await import('../../public/assets/js/modules/index.js');
const projectsModule = (await import('../../public/assets/js/modules/projects.js')).default;
const { openProjectAccessModal } = await import('../../public/assets/js/ui/project-access-modal.js');

const readForm = (name) => JSON.parse(fs.readFileSync(new URL(`../../config/forms/${name}.json`, import.meta.url), 'utf8'));
const projectsConfig = JSON.parse(fs.readFileSync(new URL('../../config/itsm/projects.json', import.meta.url), 'utf8'));
const forms = {
  project: readForm('project'),
  work_item: readForm('work_item'),
  sprint: readForm('sprint'),
  standup: readForm('standup'),
};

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
    workspacePlugins: { available: { scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects', sidebarNote: 'Project delivery workspace', primaryAction: { id: 'new-project', label: 'New project', icon: 'bi-plus-lg', href: '/projects?new=1', permission: 'app:scope_crepe:projects.manage' } } }, enabled: ['scope_crepe'], canManage: true },
    roles: [],
    groups: [],
    assignableUsers: [],
    assets: [],
    ownedAssets: [],
    timezones: ['UTC'],
    assetTypes: [],
    categories: [],
    complianceStatuses: [],
    ceremonyDefinitions: projectsConfig.ceremonyDefinitions,
    projectTypes: [
      { id: 'scrum', label: 'Scrum', color: 'primary', icon: 'bi-arrow-repeat' },
      { id: 'kanban', label: 'Kanban', color: 'info', icon: 'bi-columns-gap' },
      { id: 'waterfall', label: 'Waterfall', color: 'warning', icon: 'bi-water' },
    ],
    projectCurrencies: [
      { value: 'GBP', code: 'GBP', label: 'British pound (GBP)' },
      { value: 'EUR', code: 'EUR', label: 'Euro (EUR)' },
      { value: 'USD', code: 'USD', label: 'US dollar (USD)' },
      { value: 'CNY', code: 'CNY', label: 'Chinese yuan (CNY / RMB)' },
      { value: 'JPY', code: 'JPY', label: 'Japanese yen (JPY)' },
    ],
    projectDefaultCurrency: 'GBP',
    projectStatuses: [
      { id: 'active', label: 'Active', color: 'success', icon: 'bi-play-circle' },
      { id: 'on_hold', label: 'On hold', color: 'warning', icon: 'bi-pause-circle' },
      { id: 'completed', label: 'Completed', color: 'info', icon: 'bi-check2-circle' },
      { id: 'archived', label: 'Archived', color: 'secondary', icon: 'bi-archive' },
    ],
    workItemTypes: [
      { id: 'epic', label: 'Epic', color: 'purple', icon: 'bi-lightning-charge' },
      { id: 'story', label: 'User story', color: 'success', icon: 'bi-bookmark-star' },
      { id: 'task', label: 'Task', color: 'info', icon: 'bi-check2-square' },
      { id: 'bug', label: 'Bug', color: 'danger', icon: 'bi-bug' },
      { id: 'subtask', label: 'Sub-task', color: 'secondary', icon: 'bi-list-nested' },
    ],
    workItemStatuses: [
      { id: 'backlog', label: 'Backlog', category: 'todo', column: false, color: 'secondary', icon: 'bi-inbox' },
      { id: 'ready', label: 'Ready', category: 'todo', column: true, color: 'info', icon: 'bi-check-circle' },
      { id: 'in_progress', label: 'In progress', category: 'doing', column: true, color: 'primary', icon: 'bi-play-circle' },
      { id: 'review', label: 'In review', category: 'doing', column: true, color: 'warning', icon: 'bi-eye' },
      { id: 'done', label: 'Done', category: 'done', column: true, color: 'success', icon: 'bi-check2-all' },
    ],
    priorities: [
      { id: 'low', label: 'Low', shortLabel: 'Low', color: 'secondary', icon: 'bi-flag', rank: 3 },
      { id: 'medium', label: 'Medium', shortLabel: 'Medium', color: 'info', icon: 'bi-flag', rank: 2 },
      { id: 'high', label: 'High', shortLabel: 'High', color: 'danger', icon: 'bi-flag-fill', rank: 1 },
    ],
    waterfallPhases: [
      { id: 'requirements', label: 'Requirements', order: 1, description: 'Capture requirements.' },
      { id: 'design', label: 'Design', order: 2, description: 'Detailed design.' },
      { id: 'build', label: 'Build', order: 3, description: 'Implement.' },
    ],
    projectUsers: [
      { id: 'usr_demo', name: 'Dana Demo', label: 'Dana Demo', active: true },
      { id: 'usr_milo', name: 'Milo Member', label: 'Milo Member', active: true },
    ],
    projectEpics: [{ id: 'wi_epic', label: 'ATL-1 - Portal epic', projectId: 'prj_1', active: true }],
    parentItems: [{ id: 'wi_1', label: 'ATL-2 - Story', projectId: 'prj_1', active: true }],
    projectSprints: [{ id: 'spr_1', label: 'ATL - Sprint 1 (active)', projectId: 'prj_1', active: true }],
    projectWorkItems: [
      { id: 'wi_epic', label: 'ATL-1 - Portal epic', projectId: 'prj_1', projectName: 'Atlas Replatform', active: true },
      { id: 'wi_1', label: 'ATL-2 - Customer sees request status', projectId: 'prj_1', projectName: 'Atlas Replatform', active: true },
      { id: 'wi_dep_beta', label: 'OPS-4 - Beta dependency', projectId: 'prj_2', projectName: 'Operations Flow', active: true },
    ],
  };
}

function projectHeader(overrides = {}) {
  return {
    id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', typeLabel: 'Scrum', typeIcon: 'bi-arrow-repeat', typeColor: 'primary',
    status: 'active', statusLabel: 'Active', statusColor: 'success', statusIcon: 'bi-play-circle',
    archived: false, capabilities: { sprints: true, wipLimits: false, phases: false, roadmap: true }, ...overrides,
  };
}

function workRow(overrides = {}) {
  return {
    id: 'wi_1', projectId: 'prj_1', projectKey: 'ATL', projectName: 'Atlas Replatform', reference: 'ATL-2', title: 'Customer sees request status',
    type: 'story', typeLabel: 'User story', typeIcon: 'bi-bookmark-star', typeColor: 'success',
    status: 'in_progress', statusLabel: 'In progress', statusIcon: 'bi-play-circle', statusColor: 'primary', statusCategory: 'doing', isDone: false,
    priority: 'high', priorityLabel: 'High', priorityShortLabel: 'High', priorityColor: 'danger', priorityIcon: 'bi-flag-fill',
    assigneeId: 'usr_milo', assigneeName: 'Milo Member', reporterId: 'usr_demo', reporterName: 'Dana Demo',
    epicId: 'wi_epic', epicReference: 'ATL-1', epicTitle: 'Portal epic', parentId: null, sprintId: 'spr_1', sprintName: 'Sprint 1',
    storyPoints: 5, estimateHours: 16, remainingHours: 8, startDate: '2026-02-01', dueDate: '2026-02-12',
    labels: ['portal', 'customer'], acceptanceCriteria: 'Status is visible on mobile.', description: 'Show the latest request state.',
    phase: null, phaseLabel: null, rank: 1, completedAt: null, commentCount: 1, archived: false,
    access: { read: true, update: true, delete: true, comment: true, move: true, create: true },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('projects module routes load their exported page functions and nav entries', async () => {
  assert.equal(projectsModule.id, 'projects');
  assert.equal(projectsModule.routes.length, 14);
  assert.equal(projectsModule.plugin, 'scope_crepe');
  assert.equal(projectsModule.brand, 'Scope Crepe');
  for (const route of projectsModule.routes) {
    const mod = await route.load();
    assert.equal(typeof mod[route.exportName], 'function', `${route.path} must export ${route.exportName}`);
    assert.deepEqual(route.permissions, ['app:scope_crepe:projects.view']);
  }
  assert.ok(projectsModule.routes.some((r) => r.path === '/projects/:id/ceremonies'));
  assert.ok(projectsModule.routes.some((r) => r.path === '/projects/:id/ceremonies/records'));
  assert.ok(projectsModule.routes.some((r) => r.path === '/projects/:id/prince2'));
  assert.ok(projectsModule.routes.some((r) => r.path === '/portfolio/roadmap'));
  assert.ok(projectsModule.routes.some((r) => r.path === '/portfolio/report'));
  assert.ok(projectsModule.nav.some((n) => n.item.route === '/projects' && n.item.anyPermission.includes('app:scope_crepe:projects.view')));
  assert.equal(projectsModule.nav.some((n) => n.item.route === '/roadmap'), false, 'roadmap lives in the project-local tree');
  for (const method of ['listProjects', 'getProject', 'createProject', 'updateProject', 'archiveProject', 'restoreProject', 'getProjectForecast', 'getProjectBoard', 'getProjectBacklog', 'createWorkItem', 'getWorkItem', 'updateWorkItem', 'moveWorkItem', 'addWorkItemComment', 'deleteWorkItem', 'listProjectSprints', 'getPlanning', 'createSprint', 'updateSprint', 'startSprint', 'completeSprint', 'getSprintReview', 'deleteSprint', 'getStandupBoard', 'saveStandup', 'setStandupOrder', 'standupSession', 'getCeremonies', 'ceremonyAction', 'getCeremonyRecords', 'getCeremonyRecord', 'getRoadmap', 'getPortfolioReport']) {
    assert.equal(typeof dataSource[method], 'function', `dataSource.${method} must exist`);
  }
});

test('projects portfolio renders cards, filters through the hash router and creates a Scrum project in the modal', async () => {
  const projects = [
    {
      ...projectHeader(), id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', leadName: 'Dana Demo', targetDate: '2026-06-30',
      description: 'Replatform the customer portal.', members: [{ id: 'usr_demo', name: 'Dana Demo' }],
      stats: { total: 4, done: 1, inProgress: 1, todo: 2, progress: 25, pointsTotal: 13, pointsDone: 3, activeSprint: { name: 'Sprint 1', doneCount: 1, itemCount: 3 } },
      forecast: { forecastCost: 2550, currency: 'GBP' },
    },
    {
      ...projectHeader({ type: 'kanban', typeLabel: 'Kanban', status: 'on_hold', statusLabel: 'On hold' }), id: 'prj_2', key: 'OPS', name: 'Operations Flow',
      stats: { total: 2, done: 0, inProgress: 1, todo: 1, progress: 0, pointsTotal: 0, pointsDone: 0 }, forecast: { forecastCost: 0, currency: 'GBP' },
      members: [],
    },
    {
      ...projectHeader({ type: 'waterfall', typeLabel: 'Waterfall', status: 'archived', statusLabel: 'Archived', archived: true }),
      id: 'prj_3', key: 'ERP', name: 'ERP Migration', currentPhaseLabel: 'Design', stats: {}, forecast: {}, members: [],
    },
  ];
  const listCalls = [];
  let createdPayload = null;
  stubDataSource({
    getForm: async (name) => forms[name],
    listProjects: async (params) => { listCalls.push(params); return { projects, total: projects.length, counts: { scrum: 1, kanban: 1, waterfall: 1 } }; },
    createProject: async (payload) => { createdPayload = payload; return { id: 'prj_new', key: payload.key, name: payload.name }; },
  });
  await renderProjectsPage({ query: {}, params: {}, isCurrent: () => true });
  const cards = await waitFor(() => document.querySelectorAll('.tt-project-card'));
  assert.equal(cards.length, 3);
  assert.ok(document.querySelector('#projects-table')?.closest('.bootstrap-table'), 'projects portfolio uses Bootstrap Table');
  assert.ok(document.querySelector('a[href="#/portfolio/roadmap"]'), 'projects page links to the portfolio roadmap');
  assert.ok(document.querySelector('a[href="#/portfolio/report"]'), 'projects page links to the delivery report');
  assert.match(document.querySelector('.tt-project-list').textContent, /Atlas Replatform/);
  assert.match(document.querySelector('.tt-project-list').textContent, /Forecast \u00A32,550/);
  assert.match(document.querySelector('.tt-project-list').textContent, /Sprint 1 - 1\/3 done/);
  assert.match(document.querySelector('.tt-project-list').textContent, /Operations Flow/);
  const archivedCard = document.querySelector('[data-project-id="prj_3"]');
  assert.match(archivedCard.textContent, /Archived/);
  assert.ok(!archivedCard.querySelector('a[href="#/projects/prj_3/board"]'), 'archived project hides working views');
  assert.ok(document.querySelector('[data-project-id="prj_1"] a[href="#/projects/prj_1/planning"]'));
  assert.equal(Array.from(document.querySelectorAll('.tt-project-card a')).some((a) => a.textContent.trim() === 'Overview'), false, 'no duplicate Overview button per project card');
  assert.ok(document.querySelector('.tt-project-card h2 a[href="#/projects/prj_1"]'), 'project name links to overview');

  const typeSelect = document.querySelector('#projects-type');
  typeSelect.value = 'kanban';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/projects?type=kanban');

  document.querySelector('[data-action="new-project"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="name"]').value, '');
  assert.equal(modal.querySelector('select[name="type"]').value, 'scrum');
  assert.equal(modal.querySelector('select[name="status"]').value, 'active');
  assert.ok(modal.querySelector('input[name="hourlyRate"]'), 'project creation includes hourly rate');
  assert.match(modal.querySelector('[data-field="hourlyRate"] .input-group-text').textContent, /GBP per hour/, 'hourly rate shows its currency unit');
  modal.querySelector('input[name="name"]').value = 'Orbit Delivery';
  modal.querySelector('input[name="key"]').value = 'ORBIT';
  modal.querySelector('input[name="hourlyRate"]').value = '125';
  const currencySelect = modal.querySelector('select[name="currency"]');
  assert.ok(currencySelect, 'project form includes a currency selector');
  assert.ok(Array.from(currencySelect.options).some((o) => o.value === 'EUR' && /Euro/.test(o.textContent)));
  assert.ok(Array.from(currencySelect.options).some((o) => o.value === 'CNY' && /RMB/.test(o.textContent)));
  currencySelect.value = 'EUR';
  currencySelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.match(modal.querySelector('[data-field="hourlyRate"] .input-group-text').textContent, /EUR per hour/, 'hourly rate unit follows the selected project currency');
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null);
  assert.equal(createdPayload.name, 'Orbit Delivery');
  assert.equal(createdPayload.key, 'ORBIT');
  assert.equal(createdPayload.type, 'scrum');
  assert.equal(createdPayload.hourlyRate, 125);
  assert.equal(createdPayload.currency, 'EUR');
  await waitFor(() => window.location.hash === '#/projects/prj_new');
  assert.equal(listCalls.length, 1);
});

test('Kanban project form uses a known-status select for WIP limits and submits numeric limits', async () => {
  let createdPayload = null;
  stubDataSource({
    getForm: async (name) => forms[name],
    listProjects: async () => ({ projects: [], total: 0, counts: {} }),
    createProject: async (payload) => { createdPayload = payload; return { id: 'prj_k', key: payload.key, name: payload.name }; },
  });
  await renderProjectsPage({ query: {}, params: {}, isCurrent: () => true });
  document.querySelector('[data-action="new-project"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const typeSelect = modal.querySelector('select[name="type"]');
  typeSelect.value = 'kanban';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));

  const field = modal.querySelector('[data-field="wipLimits"]');
  assert.ok(field);
  assert.equal(field.hidden, false, 'WIP limits field visible for Kanban');
  field.querySelector('[data-kv-add]').click();
  const row = field.querySelector('[data-kv-row]');
  const keySelect = row.querySelector('select[data-kv-key]');
  assert.ok(keySelect, 'WIP limit key is a status select');
  assert.equal(row.querySelector('input[data-kv-key]'), null, 'no free-text status key');
  assert.match(keySelect.textContent, /In progress/);
  assert.match(keySelect.textContent, /In review/);
  assert.doesNotMatch(keySelect.textContent, /Not a status/);
  keySelect.value = 'in_progress';
  keySelect.dispatchEvent(new Event('change', { bubbles: true }));
  const valueInput = row.querySelector('input[data-kv-value]');
  assert.equal(valueInput.type, 'number');
  valueInput.value = '2';
  valueInput.dispatchEvent(new Event('input', { bubbles: true }));

  modal.querySelector('input[name="name"]').value = 'Kanban New';
  modal.querySelector('input[name="key"]').value = 'KAN';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null);
  assert.equal(createdPayload.type, 'kanban');
  assert.deepEqual(createdPayload.wipLimits, { in_progress: 2 });
});

test('project overview renders stats, forecast, ceremonies and creates a work item from the header action', async () => {
  const project = {
    ...projectHeader(), description: 'Replatform the customer portal.', leadId: 'usr_demo', leadName: 'Dana Demo',
    startDate: '2026-01-05', targetDate: '2026-06-30', sprintLengthDays: 10,
    memberIds: ['usr_demo', 'usr_milo'], members: [{ id: 'usr_demo', name: 'Dana Demo' }, { id: 'usr_milo', name: 'Milo Member' }],
    stats: { total: 5, done: 1, inProgress: 2, todo: 2, progress: 20, pointsTotal: 13, pointsDone: 3, activeSprint: { id: 'spr_1', name: 'Sprint 1', goal: 'Ship portal status.', startDate: '2026-02-01', endDate: '2026-02-10', capacityPoints: 20, committedPoints: 8, itemCount: 3, doneCount: 1 } },
    forecast: { totalHours: 34, completedHours: 6, remainingHours: 28, forecastCost: 2550, completedCost: 450, remainingCost: 2100, hourlyRate: 75, currency: 'GBP', pointsToHours: 4, unestimatedItems: 1, note: 'Planning estimate only.' },
    ceremonies: ['standup', 'sprint_planning', 'sprint_review', 'retrospective'],
    methodology: {
      planningTechniques: [{ id: 'hands_of_five', label: 'Hands of Five', description: 'Finger vote' }],
      definitionOfDone: ['Tested and reviewed'],
    },
    allowedStatuses: ['backlog', 'ready', 'in_progress', 'review', 'done'], phases: [],
    permissions: { canManage: true, canWork: true, canCeremonies: true },
  };
  let created = null;
  stubDataSource({
    getForm: async (name) => forms[name],
    getProject: async (id) => { assert.equal(id, 'prj_1'); return project; },
    createWorkItem: async (projectId, payload) => { created = { projectId, payload }; return { id: 'wi_new', reference: 'ATL-7', title: payload.title }; },
  });
  await renderProjectOverviewPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]').textContent.length > 100 && document.querySelector('[data-page-body]'));
  assert.match(body.textContent, /Atlas Replatform/);
  assert.match(body.textContent, /Forecast cost/);
  assert.match(body.textContent, /\u00A32,550/);
  assert.match(body.textContent, /Forecast = \(explicit estimate hours or story points x hours per point\) x blended hourly rate\./);
  assert.doesNotMatch(body.textContent, /Planning estimate only/, 'forecast note comes from local i18n copy, not API prose');
  assert.match(body.textContent, /Hands of Five/);
  assert.match(body.textContent, /Tested and reviewed/);
  assert.match(body.textContent, /Ship portal status/);
  assert.match(body.textContent, /Sprint 1/);
  assert.match(body.textContent, /Milo Member/);
  assert.ok(body.querySelector('a[href="#/projects/prj_1/planning"]'));
  assert.ok(body.querySelector('a[href="#/roadmap?projectId=prj_1"]'));

  document.querySelector('[data-action="new-item"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="type"]').value, 'story');
  assert.equal(modal.querySelector('select[name="status"]').value, 'backlog');
  assert.equal(modal.querySelector('select[name="priority"]').value, 'medium');
  modal.querySelector('input[name="title"]').value = 'Add request audit trail';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => created !== null);
  assert.equal(created.projectId, 'prj_1');
  assert.equal(created.payload.title, 'Add request audit trail');
  await waitFor(() => window.location.hash === '#/work-items/wi_new');
});

test('project backlog renders epics and work items, filters client-side and prefills the edit modal', async () => {
  const epic = workRow({ id: 'wi_epic', reference: 'ATL-1', type: 'epic', typeLabel: 'Epic', title: 'Portal epic', status: 'in_progress', statusLabel: 'In progress', description: 'Epic outcome', storyPoints: 8, dueDate: '2026-04-30' });
  const story = workRow();
  const bug = workRow({ id: 'wi_bug', reference: 'ATL-3', type: 'bug', typeLabel: 'Bug', title: 'Search clears category', status: 'backlog', statusLabel: 'Backlog', statusColor: 'secondary', priority: 'low', priorityLabel: 'Low', storyPoints: 2, estimateHours: null, dueDate: null, labels: [], assigneeName: 'Dana Demo', epicReference: null, epicTitle: null });
  stubDataSource({
    getForm: async (name) => forms[name],
    getProjectBacklog: async (id) => {
      assert.equal(id, 'prj_1');
      return { project: projectHeader(), epics: [epic], items: [story, bug], capabilities: { workItemTypes: ['epic', 'story', 'task', 'bug', 'subtask'] } };
    },
  });
  await renderProjectBacklogPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const list = await waitFor(() => document.querySelector('[data-backlog-items]'));
  assert.match(list.textContent, /Customer sees request status/);
  assert.match(list.textContent, /Search clears category/);
  assert.match(document.querySelector('.tt-pm-epic-grid').textContent, /Portal epic/);
  assert.ok(document.querySelector('.tt-pm-epic-grid a[href="#/work-items/wi_epic"]'));
  assert.equal(document.querySelector('[data-backlog-count]').textContent, '2');

  const typeSelect = document.querySelector('#backlog-type');
  typeSelect.value = 'bug';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(document.querySelector('[data-backlog-count]').textContent, '1');
  assert.match(list.textContent, /Search clears category/);
  assert.doesNotMatch(list.textContent, /Customer sees request status/);
  const search = document.querySelector('#backlog-search');
  search.value = 'nothing-matches';
  search.dispatchEvent(new Event('input', { bubbles: true }));
  assert.match(list.textContent, /No work items match/);
  search.value = '';
  search.dispatchEvent(new Event('input', { bubbles: true }));
  typeSelect.value = '';
  typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(document.querySelector('[data-backlog-count]').textContent, '2');

  document.querySelector('[data-edit-item="wi_1"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="title"]').value, 'Customer sees request status');
  assert.equal(modal.querySelector('select[name="type"]').value, 'story');
  assert.equal(modal.querySelector('select[name="epicId"]').value, 'wi_epic');
  assert.equal(modal.querySelector('input[name="labels"]').value, 'portal, customer');
  assert.equal(modal.querySelector('input[name="storyPoints"]').value, '5');
});

test('Kanban board renders WIP columns, warns over limit and moves items via the status select', async () => {
  const item1 = workRow({ id: 'wi_1', sprintId: null, sprintName: null, status: 'in_progress', statusLabel: 'In progress' });
  const item2 = workRow({ id: 'wi_2', reference: 'ATL-5', title: 'Configure firewall rules', type: 'task', typeLabel: 'Task', status: 'in_progress', statusLabel: 'In progress', priority: 'medium', priorityLabel: 'Medium', storyPoints: null, estimateHours: 4, epicReference: null });
  const moves = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getProjectBoard: async (id) => {
      assert.equal(id, 'prj_2');
      return {
        project: projectHeader({ id: 'prj_2', key: 'OPS', name: 'Operations Flow', type: 'kanban', typeLabel: 'Kanban' }),
        activeSprint: null,
        capabilities: { sprints: false, wipLimits: true },
        total: 2, unboarded: 3, statuses: baseMeta().workItemStatuses,
        columns: [
          { id: 'in_progress', label: 'In progress', description: 'Being worked on now.', color: 'primary', count: 2, wipLimit: 1, overLimit: true, points: 5, items: [item1, item2] },
          { id: 'review', label: 'In review', description: 'Awaiting review.', color: 'warning', count: 0, wipLimit: 2, overLimit: false, points: 0, items: [] },
          { id: 'done', label: 'Done', description: 'Completed.', color: 'success', count: 0, wipLimit: null, overLimit: false, points: 0, items: [] },
        ],
      };
    },
    moveWorkItem: async (itemId, payload) => { moves.push({ itemId, payload }); return { reference: 'ATL-2', statusLabel: 'In review' }; },
  });
  await renderProjectBoardPage({ params: { id: 'prj_2' }, query: {}, isCurrent: () => true });
  const board = await waitFor(() => document.querySelector('[data-board]'));
  assert.equal(board.querySelectorAll('.tt-board-column').length, 3);
  assert.match(board.textContent, /Customer sees request status/);
  assert.match(board.textContent, /Configure firewall rules/);
  assert.match(board.textContent, /Over WIP limit/);
  assert.match(board.textContent, /2 \/ 1/);
  assert.match(document.querySelector('[data-page-body]').textContent, /3 in backlog\/not on board/);
  assert.ok(board.querySelector('.tt-board-column.is-over-limit[data-column="in_progress"]'));
  const tree = document.querySelector('.tt-project-tree');
  assert.ok(tree, 'project-local tree rendered');
  assert.match(tree.textContent, /Project/);
  assert.match(tree.textContent, /Backlog & Epics/);
  assert.match(tree.textContent, /Ceremonies/);
  assert.ok(tree.querySelector('a[href="#/roadmap?projectId=prj_2"]'));
  assert.ok(tree.querySelector('a[href="#/projects/prj_2/standup"]'));
  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'slim app rail rendered when a workspace plugin is enabled');
  assert.ok(rail.querySelector('a[href="#/projects"]'));
  assert.ok(rail.querySelector('a[href="#/dashboard"]'));
  assert.ok(rail.querySelector('.tt-app-rail-link.active[href="#/projects"]'));
  assert.equal(document.querySelector('#tt-sidebar .tt-nav-link'), null, 'Tiny Tickets entries are hidden inside the plugin sidebar');

  const select = board.querySelector('[data-move-item="wi_1"]');
  select.value = 'review';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => moves.length === 1);
  assert.deepEqual(moves[0], { itemId: 'wi_1', payload: { status: 'review' } });

  document.querySelector('[data-action="new-item"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="status"]').value, 'in_progress');
  assert.equal(modal.querySelector('select[name="sprintId"]').value, '');
});

test('sprint planning renders sprints, backlog, techniques and facilitated ceremony link, and pushes backlog work into a sprint', async () => {
  const activeSprint = { id: 'spr_1', projectId: 'prj_1', name: 'Sprint 1', goal: 'Ship portal status.', status: 'active', statusLabel: 'Active', statusColor: 'primary', startDate: '2026-02-01', endDate: '2026-02-10', capacityPoints: 20, committedPoints: 5, completedPoints: 0, itemCount: 1, doneCount: 0, items: [workRow()] };
  const plannedSprint = { id: 'spr_2', projectId: 'prj_1', name: 'Sprint 2', goal: 'Polish filters.', status: 'planned', statusLabel: 'Planned', statusColor: 'secondary', startDate: '2026-02-11', endDate: '2026-02-20', capacityPoints: 16, committedPoints: 0, completedPoints: 0, itemCount: 0, doneCount: 0, items: [] };
  const completedSprint = { id: 'spr_0', projectId: 'prj_1', name: 'Sprint 0', status: 'completed', statusLabel: 'Completed', startDate: '2026-01-20', endDate: '2026-01-30', committedPoints: 8, completedPoints: 8, itemCount: 2, doneCount: 2 };
  const backlogRow = workRow({ id: 'wi_b', reference: 'ATL-8', title: 'Add audit export', status: 'backlog', statusLabel: 'Backlog', statusColor: 'secondary', sprintId: null, sprintName: null, assigneeName: null });
  const updates = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getPlanning: async (id) => {
      assert.equal(id, 'prj_1');
      return {
        project: projectHeader(), activeSprint, plannedSprints: [plannedSprint], completedSprints: [completedSprint], backlog: [backlogRow],
        planningTechniques: [
          { id: 'hands_of_five', label: 'Hands of Five', bestFor: 'Quick confidence checks', description: 'Vote with fingers.', steps: ['Ask the question', 'Vote 0-5'] },
          { id: 'planning_poker', label: 'Planning Poker', bestFor: 'Relative sizing', description: 'Compare estimates.', steps: ['Reveal cards'] },
        ],
        definitionOfDone: ['Acceptance criteria met', { label: 'Reviewed by a peer' }], sprintLengthDays: 10, totalBacklog: 1,
      };
    },
    updateWorkItem: async (id, payload) => { updates.push({ id, payload }); return { reference: 'ATL-8', sprintName: 'Sprint 2' }; },
  });
  await renderProjectPlanningPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Sprint 2 -') || body.textContent.includes('Sprint 2'));
  assert.match(body.textContent, /Sprint 1/);
  assert.match(body.textContent, /Ship portal status/);
  assert.match(body.textContent, /Sprint 2/);
  assert.match(body.textContent, /Polish filters/);
  assert.match(body.textContent, /Add audit export/);
  assert.match(body.textContent, /Hands of Five/);
  assert.match(body.textContent, /Planning Poker/);
  assert.match(body.textContent, /Reviewed by a peer/);
  assert.match(body.textContent, /Sprint 0/);
  assert.ok(body.querySelector('a[href="#/sprints/spr_1/review"]'));
  assert.ok(body.querySelector('a[href="#/sprints/spr_0/review"]'));

  assert.equal(body.querySelector('[data-hands-widget] [data-hands-vote]'), null, 'client-local vote widget replaced by persisted ceremony panel');
  assert.match(body.textContent, /Facilitated planning session/);
  assert.ok(body.querySelector('a[href="#/projects/prj_1/ceremonies?ceremonyId=sprint_planning&sprintId=spr_1"]'));

  const push = body.querySelector('[data-push-item="wi_b"]');
  assert.ok(Array.from(push.options).some((o) => o.value === 'spr_1'));
  assert.ok(Array.from(push.options).some((o) => o.value === 'spr_2'));
  push.value = 'spr_2';
  push.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { id: 'wi_b', payload: { sprintId: 'spr_2' } });

  document.querySelector('[data-action="new-sprint"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'Sprint 2');
  assert.ok(modal.querySelector('input[name="startDate"]').value);
  assert.ok(modal.querySelector('input[name="endDate"]').value);
});

test('daily standup shows private prep notes, team-decided order, focused current-speaker notes and session controls', async () => {
  const own = { id: 'std_2', userId: 'usr_demo', userName: 'Dana Demo', date: '2026-04-15', yesterday: 'Groomed backlog.', today: 'Reviewing increment.', blockers: '', hasBlockers: false };
  const currentNotes = { id: 'std_1', userId: 'usr_milo', userName: 'Milo Member', date: '2026-04-15', yesterday: 'Finished API.', today: 'Building UI.', blockers: 'Needs copy review.', hasBlockers: true };
  const team = [
    { id: 'usr_demo', name: 'Dana Demo', prepared: true, isMember: true, isCurrent: false, isSpoken: false },
    { id: 'usr_milo', name: 'Milo Member', prepared: true, isMember: true, isCurrent: true, isSpoken: false },
  ];
  const session = {
    id: 'stds_1', projectId: 'prj_1', date: '2026-04-15', currentSpeakerId: 'usr_milo', currentSpeakerName: 'Milo Member',
    speakingOrder: [
      { userId: 'usr_milo', name: 'Milo Member', prepared: true, isCurrent: true, isSpoken: false, position: 1 },
      { userId: 'usr_demo', name: 'Dana Demo', prepared: true, isCurrent: false, isSpoken: false, position: 2 },
    ],
    suggestedOrder: ['usr_demo', 'usr_milo'], spokenUserIds: [], timerSeconds: 90, status: 'active', preparedCount: 2, team,
  };
  const saves = [];
  const orders = [];
  const sessions = [];
  let currentSession = session;
  let currentNotesData = currentNotes;
  stubDataSource({
    getForm: async (name) => forms[name],
    getStandupBoard: async (id, params) => {
      assert.equal(id, 'prj_1');
      assert.deepEqual(params, { date: '2026-04-15' });
      return {
        project: projectHeader(), date: '2026-04-15',
        checklist: [{ id: 'yesterday', label: 'Yesterday', placeholder: 'What did you complete?' }, { id: 'today', label: 'Today', placeholder: 'What will you do?' }],
        own, currentNotes: currentNotesData, session: currentSession, team,
        totalPrepared: 2, recent: [{ ...own, updatedAt: '2026-04-15T09:00:00Z' }],
        permissions: { canPrepare: true, canModerate: true, canSetOrder: true },
      };
    },
    saveStandup: async (id, payload) => { saves.push({ id, payload }); return { id: 'std_2', date: '2026-04-15' }; },
    setStandupOrder: async (id, payload) => { orders.push({ id, payload }); return { date: payload.date }; },
    standupSession: async (id, payload) => { sessions.push({ id, payload }); return { date: payload.date }; },
  });
  await renderProjectStandupPage({ params: { id: 'prj_1' }, query: { date: '2026-04-15' }, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelectorAll('.tt-order-row').length === 2);
  assert.match(body.textContent, /Shared-screen facilitator/);
  assert.match(body.textContent, /Milo Member/);
  assert.match(body.textContent, /Building UI/);
  assert.match(body.textContent, /Needs copy review/);
  assert.match(body.textContent, /My private prep notes/);
  assert.match(body.textContent, /Reviewing increment/);
  assert.match(body.textContent, /Team preparation/);
  assert.match(body.textContent, /Speak order/);
  assert.match(body.textContent, /What did you complete\?/);
  assert.ok(body.querySelector('.tt-order-row.is-current[data-order-user="usr_milo"]'));
  assert.ok(document.querySelector('#tt-sidebar .tt-project-tree'), 'project tree lives in the swapped plugin sidebar');
  assert.match(body.textContent, /01:30/);

  const dateInput = body.querySelector('#standup-date');
  dateInput.value = '2026-04-16';
  dateInput.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/projects/prj_1/standup?date=2026-04-16');

  // Team-decided order reorder
  body.querySelector('[data-order-down="usr_milo"]').click();
  await waitFor(() => orders.length === 1);
  assert.deepEqual(orders[0], { id: 'prj_1', payload: { date: '2026-04-15', speakingOrder: ['usr_demo', 'usr_milo'], timerSeconds: 90 } });

  // Shared-screen session controls
  body.querySelector('[data-session-action="advance"]').click();
  await waitFor(() => sessions.length === 1);
  assert.deepEqual(sessions[0], { id: 'prj_1', payload: { date: '2026-04-15', action: 'advance' } });

  const toggle = body.querySelector('[data-timer-toggle]');
  toggle.click();
  assert.match(toggle.textContent, /Pause timer/);
  body.querySelector('[data-timer-reset]').click();
  assert.match(toggle.textContent, /Start timer/);

  // Private prep notes modal
  document.querySelector('[data-action="prepare-notes"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="date"]').value, '2026-04-15');
  assert.equal(modal.querySelector('textarea[name="today"]').value, 'Reviewing increment.');
  modal.querySelector('textarea[name="today"]').value = 'Reviewing increment and drafting retro.';
  modal.querySelector('textarea[name="blockers"]').value = 'None.';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => saves.length === 1);
  assert.equal(saves[0].id, 'prj_1');
  assert.equal(saves[0].payload.date, '2026-04-15');
  assert.equal(saves[0].payload.today, 'Reviewing increment and drafting retro.');
  assert.equal(saves[0].payload.blockers, 'None.');
  assert.equal(saves[0].payload.yesterday, 'Groomed backlog.');

  // Current speaker notes stay hidden until the facilitator selects their turn.
  currentSession = { ...session, status: 'planned', currentSpeakerId: null, currentSpeakerName: null, speakingOrder: session.speakingOrder.map((r) => ({ ...r, isCurrent: false })) };
  currentNotesData = null;
  await renderProjectStandupPage({ params: { id: 'prj_1' }, query: { date: '2026-04-15' }, isCurrent: () => true });
  const plannedBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => plannedBody.textContent.includes('Waiting to start'));
  assert.doesNotMatch(plannedBody.querySelector('[data-current-notes]').textContent, /Building UI/);
  assert.match(plannedBody.querySelector('[data-current-notes]').textContent, /remain private/);
});

test('sprint review shows metrics, checklist and prompts, completes with editable payload and renders completed read-only view', async () => {
  const review = {
    id: 'spr_1', name: 'Sprint 1', goal: 'Ship portal status.', status: 'active', statusLabel: 'Active', statusColor: 'primary',
    startDate: '2026-02-01', endDate: '2026-02-10', capacityPoints: 20, reviewNotes: '', retrospective: '', startedAt: '2026-02-01T09:00:00Z', completedAt: null,
    metrics: { itemCount: 3, doneCount: 1, committedPoints: 12, completedPoints: 3, completionPercent: 25, capacityPoints: 20 },
    items: [workRow(), workRow({ id: 'wi_done', reference: 'ATL-4', title: 'Portal theme configured', type: 'task', typeLabel: 'Task', status: 'done', statusLabel: 'Done', isDone: true }), workRow({ id: 'wi_3', reference: 'ATL-6', title: 'Prepare release notes', type: 'task', typeLabel: 'Task', status: 'review', statusLabel: 'In review' })],
    checklist: [
      { id: 'increment_demo', label: 'Increment demonstrated', description: 'Show working software.', checked: false, notes: '' },
      { id: 'stakeholder_feedback', label: 'Feedback captured', description: 'Record feedback.', checked: true, notes: 'Positive from support.' },
    ],
    checkedCount: 1, checklistTotal: 2,
    retrospectivePrompts: ['What went well?', 'What slowed us down?'],
    availableCarryoverSprints: [{ id: 'spr_2', name: 'Sprint 2', startDate: '2026-02-11', endDate: '2026-02-20' }],
    project: projectHeader(),
    permissions: { canManage: true },
  };
  const completions = [];
  stubDataSource({
    getSprintReview: async (id) => { assert.equal(id, 'spr_1'); return review; },
    completeSprint: async (id, payload) => { completions.push({ id, payload }); return {}; },
  });
  await renderSprintReviewPage({ params: { id: 'spr_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Sprint review checklist'));
  assert.match(body.textContent, /1 \/ 3/);
  assert.match(body.textContent, /3 \/ 12/);
  assert.match(body.textContent, /25%/);
  assert.match(body.textContent, /Increment demonstrated/);
  assert.match(body.textContent, /Positive from support/);
  assert.match(body.textContent, /What went well\?/);
  assert.match(body.textContent, /What slowed us down\?/);
  assert.match(body.textContent, /Move unfinished items to/);
  assert.ok(body.querySelector('select[data-review-carryover] option[value="spr_2"]'));

  const check = body.querySelector('[data-review-check="increment_demo"]');
  check.checked = true;
  body.querySelector('[data-review-notes="increment_demo"]').value = 'Demo accepted.';
  body.querySelector('[data-review-notes-all]').value = 'Stakeholders accepted the increment.';
  body.querySelector('[data-review-retro]').value = 'Start review prep earlier.';
  body.querySelector('[data-review-carryover]').value = 'spr_2';
  body.querySelector('[data-action="complete-sprint"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => completions.length === 1);
  assert.equal(completions[0].id, 'spr_1');
  assert.deepEqual(completions[0].payload, {
    reviewChecklist: {
      increment_demo: { checked: true, notes: 'Demo accepted.' },
      stakeholder_feedback: { checked: true, notes: 'Positive from support.' },
    },
    reviewNotes: 'Stakeholders accepted the increment.',
    retrospective: 'Start review prep earlier.',
    carryoverSprintId: 'spr_2',
  });

  // Completed sprints are locked and show the captured notes without edit controls.
  const completed = {
    ...review, status: 'completed', statusLabel: 'Completed', statusColor: 'success', completedAt: '2026-02-10T16:30:00Z',
    reviewNotes: 'Stakeholders accepted the increment.', retrospective: 'Start review prep earlier.',
    checklist: [
      { ...review.checklist[0], checked: true, notes: 'Demo accepted.' },
      { ...review.checklist[1], checked: true, notes: 'Positive from support.' },
    ],
    checkedCount: 2, permissions: { canManage: false },
  };
  stubDataSource({ getSprintReview: async () => completed });
  await renderSprintReviewPage({ params: { id: 'spr_1' }, query: {}, isCurrent: () => true });
  const doneBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => doneBody.textContent.includes('Captured review'));
  assert.match(doneBody.textContent, /Stakeholders accepted the increment/);
  assert.match(doneBody.textContent, /Start review prep earlier/);
  assert.match(doneBody.textContent, /Demo accepted/);
  assert.equal(doneBody.querySelector('[data-action="complete-sprint"]'), null);
  assert.equal(doneBody.querySelector('[data-review-check]'), null);
  assert.equal(document.querySelector('[data-action="complete-sprint"]'), null);
});

test('project overview renders delivery insight charts, accessible tables, range controls and insufficient-history state', async () => {
  const project = {
    ...projectHeader(), description: 'Replatform the customer portal.', leadId: 'usr_demo', leadName: 'Dana Demo',
    startDate: '2026-01-05', targetDate: '2026-06-30', sprintLengthDays: 10,
    stats: { total: 3, done: 1, inProgress: 1, todo: 1, progress: 33, pointsTotal: 10, pointsDone: 2, activeSprint: null },
    forecast: { totalHours: 20, completedHours: 4, remainingHours: 16, forecastCost: 2000, completedCost: 400, remainingCost: 1600, hourlyRate: 100, currency: 'GBP', pointsToHours: 4, unestimatedItems: 0, note: 'Planning estimate only.' },
    ceremonies: ['standup', 'sprint_planning', 'sprint_review', 'retrospective'],
    methodology: { planningTechniques: [], definitionOfDone: ['Acceptance criteria met'] },
    members: [{ id: 'usr_demo', name: 'Dana Demo' }], linkedIncidents: [], linkedProblems: [], recentCeremonyRecords: [], ceremonyRecordCount: 0,
    allowedStatuses: ['backlog', 'ready', 'in_progress', 'review', 'done'], phases: [], capabilities: { roadmap: true },
    permissions: { canManage: true, canWork: true, canCeremonies: true },
  };
  const series = [
    { date: '2026-02-01', source: 'snapshot', remainingPoints: 10, completedPoints: 0, totalPoints: 10, remainingHours: 20, completedHours: 0, totalHours: 20, itemCount: 2, completedItemCount: 0, capacityPoints: null, blockedItemCount: 0, scopeAddedPoints: 0, scopeRemovedPoints: 0, scopeChangePoints: 0 },
    { date: '2026-02-02', source: 'snapshot', remainingPoints: 8, completedPoints: 2, totalPoints: 10, remainingHours: 16, completedHours: 4, totalHours: 20, itemCount: 2, completedItemCount: 1, capacityPoints: null, blockedItemCount: 0, scopeAddedPoints: 0, scopeRemovedPoints: 0, scopeChangePoints: 0 },
    { date: '2026-02-03', source: 'snapshot', remainingPoints: 8, completedPoints: 2, totalPoints: 12, remainingHours: 16, completedHours: 4, totalHours: 24, itemCount: 3, completedItemCount: 1, capacityPoints: null, blockedItemCount: 1, scopeAddedPoints: 2, scopeRemovedPoints: 0, scopeChangePoints: 2 },
  ];
  const fullPayload = {
    project: projectHeader(),
    generatedAt: '2026-02-03T12:00:00.000Z',
    range: { from: '2026-02-01', to: '2026-02-03', interval: 'day', days: 3, maxDays: 180 },
    series,
    scopeChanges: [{ id: 'phe_1', date: '2026-02-03', type: 'work_item_updated', workItemId: 'wi_1', sprintId: 'spr_1', fromStatus: 'in_progress', toStatus: 'in_progress', storyPoints: 2, pointsDelta: 2, occurredAt: '2026-02-03T10:00:00.000Z' }],
    velocity: {
      sprints: [
        { sprintId: 'spr_0', name: 'Sprint 0', startDate: '2026-01-05', endDate: '2026-01-14', completedAt: '2026-01-14T16:00:00.000Z', capacityPoints: 6, committedPoints: 3, completedPoints: 3, committedHours: 12, completedHours: 12, variancePoints: 0, completionPercent: 100, itemCount: 1, doneCount: 1, source: 'event' },
        { sprintId: 'spr_1', name: 'Sprint 1', startDate: '2026-01-15', endDate: '2026-01-24', completedAt: '2026-01-24T16:00:00.000Z', capacityPoints: 8, committedPoints: 5, completedPoints: 5, committedHours: 20, completedHours: 20, variancePoints: 0, completionPercent: 100, itemCount: 2, doneCount: 2, source: 'event' },
      ],
      completedSprintCount: 2, averageCompletedPoints: 4, rollingAveragePoints: 4, rollingWindowSprints: 2,
      trend: 'up', trendDelta: 2, trendDescription: 'Completed velocity is trending up.',
      committedVsCompletedVariance: 0, committedVsCompletedVariancePercent: 0, remainingSprints: { expectedSprints: 2 },
    },
    projection: {
      remainingPoints: 8, remainingHours: 16, sprintLengthDays: 10, expectedSprints: 2, optimisticSprints: 2, pessimisticSprints: 3,
      expectedCompletionDate: '2026-02-14', rangeStartDate: '2026-02-10', rangeEndDate: '2026-02-20', confidence: 'medium',
      basis: 'completed_sprint_velocity', insufficientHistory: false, message: 'Projected completion between 2026-02-10 and 2026-02-20 (expected 2026-02-14).',
      target: { targetDate: '2026-02-28', status: 'on_track', expectedCompletionDate: '2026-02-14', rangeStartDate: '2026-02-10', rangeEndDate: '2026-02-20', bufferDays: 14, rangeMeetsTarget: true, message: 'Expected completion 2026-02-14 has 14 day(s) of buffer before the target 2026-02-28.' },
    },
    cost: {
      unit: 'currency', currency: 'GBP', hourlyRate: 100, pointsToHours: 4, completedCost: 400, remainingForecast: 1600, projectedAtCompletion: 2000,
      totalHours: 20, completedHours: 4, remainingHours: 16, unestimatedItems: 0,
      targetComparison: { targetDate: '2026-02-28', projectedCostAtTarget: 2000, status: 'on_track' },
      series: [
        { date: '2026-02-01', kind: 'actual', actualCost: 0, actualHours: 0, actualCompletedPoints: 0, forecastCost: null, forecastCostLow: null, forecastCostHigh: null, forecastHours: null },
        { date: '2026-02-03', kind: 'actual', actualCost: 400, actualHours: 4, actualCompletedPoints: 2, forecastCost: null, forecastCostLow: null, forecastCostHigh: null, forecastHours: null },
        { date: '2026-02-14', kind: 'forecast', actualCost: null, actualHours: null, actualCompletedPoints: null, forecastCost: 2000, forecastCostLow: 1800, forecastCostHigh: 2200, forecastHours: 20 },
      ],
    },
    historyMode: 'snapshots', derivedDays: 0, sufficientHistory: true, insufficientHistory: false,
    fallbackNote: 'Projects without snapshots use a derived fallback.', note: 'Projected completion between 2026-02-10 and 2026-02-20.',
  };
  const insufficientPayload = {
    ...fullPayload,
    series: [],
    scopeChanges: [],
    velocity: { sprints: [], completedSprintCount: 0, averageCompletedPoints: null, rollingAveragePoints: null, trend: 'insufficient_history', trendDescription: 'At least two completed sprints are needed.', remainingSprints: null },
    projection: { remainingPoints: 0, remainingHours: 0, expectedSprints: null, optimisticSprints: null, pessimisticSprints: null, expectedCompletionDate: null, rangeStartDate: null, rangeEndDate: null, confidence: 'insufficient', insufficientHistory: true, message: 'Not enough completed-sprint history to project a completion range.', target: null },
    cost: { ...fullPayload.cost, series: [], completedCost: 0, remainingForecast: 0, projectedAtCompletion: 0, targetComparison: null },
    historyMode: 'derived', derivedDays: 3, sufficientHistory: false, insufficientHistory: true,
  };
  const calls = [];
  let payload = fullPayload;
  stubDataSource({
    getProject: async (id) => { assert.equal(id, 'prj_1'); return project; },
    getProjectForecastSeries: async (id, params) => { calls.push({ id, params }); return payload; },
  });
  await renderProjectOverviewPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-insight-chart="burnup"] .tt-chart-svg'));
  assert.equal(typeof dataSource.getProjectForecastSeries, 'function');
  assert.equal(typeof dataSource.getSprintBurndown, 'function');
  const insights = body.querySelector('[data-insights-body]');
  assert.match(insights.textContent, /Projected completion range/);
  assert.match(insights.textContent, /10 Feb 2026 - 20 Feb 2026/);
  assert.match(insights.textContent, /On track/);
  assert.match(insights.textContent, /Projected cost at completion/);
  assert.equal(body.querySelectorAll('[data-insight-chart="burnup"] .tt-chart-svg').length, 1);
  assert.equal(body.querySelectorAll('[data-insight-chart="velocity"] .tt-chart-svg').length, 1);
  assert.equal(body.querySelectorAll('[data-insight-chart="cost"] .tt-chart-svg').length, 1);
  assert.ok(body.querySelector('[data-insight-chart="burnup"] .tt-chart-marker'), 'scope change marker rendered in SVG');
  assert.equal(body.querySelectorAll('[data-insight-chart="burnup"] details.tt-chart-table tbody tr').length, 3, 'burn-up table fallback has all rows');
  assert.equal(body.querySelectorAll('[data-insight-chart="velocity"] details.tt-chart-table tbody tr').length, 2, 'velocity table fallback has both sprints');
  assert.equal(body.querySelectorAll('[data-insight-chart="cost"] details.tt-chart-table tbody tr').length, 3, 'cost table fallback has actual and forecast rows');
  assert.match(body.querySelector('[data-insight-chart="burnup"] table').textContent, /2026-02-03/);
  assert.equal(body.querySelector('[data-insights-source]').textContent.includes('Persisted daily snapshots'), true);
  assert.equal(calls[0].id, 'prj_1');
  assert.deepEqual(calls[0].params, { from: calls[0].params.from, to: calls[0].params.to, interval: 'day' });

  // Applying a range re-queries the bounded forecast-series API.
  body.querySelector('[data-insights-from]').value = '2026-02-01';
  body.querySelector('[data-insights-to]').value = '2026-02-03';
  body.querySelector('[data-insights-interval]').value = 'week';
  body.querySelector('[data-insights-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 2);
  assert.equal(calls[1].params.from, '2026-02-01');
  assert.equal(calls[1].params.to, '2026-02-03');
  assert.equal(calls[1].params.interval, 'week');

  // Insufficient history shows a clear state and empty chart blocks rather than fabricated projections.
  payload = insufficientPayload;
  body.querySelector('[data-insights-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => body.querySelector('[data-insights-insufficient]'));
  assert.match(body.querySelector('[data-insights-body]').textContent, /Not enough completed-sprint history to project a completion range/);
  assert.match(body.querySelector('[data-insights-body]').textContent, /Insufficient history/);
  assert.ok(body.querySelector('[data-insight-chart="burnup"] .tt-chart-empty'));
  assert.ok(body.querySelector('[data-insight-chart="velocity"] .tt-chart-empty'));
  assert.ok(body.querySelector('[data-insight-chart="cost"] .tt-chart-empty'));
});

test('sprint review renders burndown chart, scope-change markers, table fallback, range updates and empty state', async () => {
  const review = {
    id: 'spr_1', name: 'Sprint 1', goal: 'Ship portal status.', status: 'active', statusLabel: 'Active', statusColor: 'primary',
    startDate: '2026-02-01', endDate: '2026-02-05', capacityPoints: 12, reviewNotes: '', retrospective: '', startedAt: '2026-02-01T09:00:00Z', completedAt: null,
    metrics: { itemCount: 2, doneCount: 1, committedPoints: 10, completedPoints: 2, completionPercent: 20, capacityPoints: 12 },
    items: [workRow(), workRow({ id: 'wi_done', reference: 'ATL-4', title: 'Portal theme configured', type: 'task', typeLabel: 'Task', status: 'done', statusLabel: 'Done', isDone: true })],
    checklist: [{ id: 'increment_demo', label: 'Increment demonstrated', description: 'Show working software.', checked: false, notes: '' }],
    checkedCount: 0, checklistTotal: 1, retrospectivePrompts: ['What went well?'], availableCarryoverSprints: [],
    project: projectHeader(), permissions: { canManage: true },
  };
  const burndownPayload = {
    project: projectHeader(),
    sprint: { id: 'spr_1', name: 'Sprint 1', status: 'active', startDate: '2026-02-01', endDate: '2026-02-05', capacityPoints: 12, committedPoints: 10, completedPoints: 2, itemCount: 2, doneCount: 1 },
    range: { from: '2026-02-01', to: '2026-02-03', interval: 'day', days: 3, maxDays: 366 },
    series: [
      { date: '2026-02-01', source: 'snapshot', remainingPoints: 10, completedPoints: 0, totalPoints: 10, remainingHours: 20, completedHours: 0, totalHours: 20, itemCount: 2, completedItemCount: 0, capacityPoints: 12, blockedItemCount: 0, idealRemainingPoints: 10, capacityRemainingPoints: 12, scopeAddedPoints: 0, scopeRemovedPoints: 0, scopeChangePoints: 0 },
      { date: '2026-02-02', source: 'snapshot', remainingPoints: 8, completedPoints: 2, totalPoints: 10, remainingHours: 16, completedHours: 4, totalHours: 20, itemCount: 2, completedItemCount: 1, capacityPoints: 12, blockedItemCount: 0, idealRemainingPoints: 5, capacityRemainingPoints: 6, scopeAddedPoints: 0, scopeRemovedPoints: 0, scopeChangePoints: 0 },
      { date: '2026-02-03', source: 'snapshot', remainingPoints: 8, completedPoints: 2, totalPoints: 12, remainingHours: 16, completedHours: 4, totalHours: 24, itemCount: 3, completedItemCount: 1, capacityPoints: 12, blockedItemCount: 1, idealRemainingPoints: 0, capacityRemainingPoints: 0, scopeAddedPoints: 2, scopeRemovedPoints: 0, scopeChangePoints: 2 },
    ],
    summary: { remainingPoints: 8, completedPoints: 2, totalPoints: 12, remainingHours: 16, completedHours: 4, totalHours: 24, itemCount: 3, completedItemCount: 1, blockedItemCount: 1, capacityPoints: 12, scopeAddedPoints: 2, scopeRemovedPoints: 0 },
    scopeChanges: [{ date: '2026-02-03', pointsDelta: 2, addedPoints: 2, removedPoints: 0 }],
    events: [{ id: 'phe_2', date: '2026-02-03', type: 'work_item_updated', workItemId: 'wi_3', storyPoints: 2, pointsDelta: 2 }],
    cost: { currency: 'GBP', hourlyRate: 100, completedCost: 400, remainingForecast: 1600, projectedAtCompletion: 2000, unit: 'currency' },
    historyMode: 'snapshots', sufficientHistory: true, insufficientHistory: false, message: '',
    fallbackNote: 'Sprints without snapshots use a derived fallback.',
  };
  const emptyPayload = {
    ...burndownPayload,
    series: [],
    summary: { remainingPoints: 0, completedPoints: 0, totalPoints: 0, remainingHours: 0, completedHours: 0, totalHours: 0, itemCount: 0, completedItemCount: 0, blockedItemCount: 0, capacityPoints: 12, scopeAddedPoints: 0, scopeRemovedPoints: 0 },
    scopeChanges: [], events: [],
    historyMode: 'derived', sufficientHistory: false, insufficientHistory: true,
    message: 'No sprint history yet. Plan work into the sprint or start it to record progress.',
  };
  const calls = [];
  let payload = burndownPayload;
  stubDataSource({
    getSprintReview: async (id) => { assert.equal(id, 'spr_1'); return review; },
    getSprintBurndown: async (id, params) => { calls.push({ id, params }); return payload; },
  });
  await renderSprintReviewPage({ params: { id: 'spr_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-sprint-burndown] .tt-chart-svg'));
  const burndown = body.querySelector('[data-sprint-burndown]');
  assert.ok(burndown.querySelector('[data-series="remaining"] polyline'));
  assert.ok(burndown.querySelector('[data-series="ideal"] polyline'));
  assert.ok(burndown.querySelector('[data-series="capacity"] polyline'));
  assert.ok(burndown.querySelector('.tt-chart-marker'), 'scope-change marker rendered');
  assert.equal(burndown.querySelectorAll('details.tt-chart-table tbody tr').length, 3, 'burndown table fallback rows');
  assert.match(burndown.querySelector('details.tt-chart-table table').textContent, /Ideal remaining/);
  assert.match(burndown.textContent, /Sprint cost/);
  assert.match(burndown.textContent, /\+2 pts/);
  assert.match(burndown.querySelector('[data-burndown-scope-changes]').textContent, /2026-02-03/);
  assert.equal(calls[0].id, 'spr_1');

  // Range change sends explicit bounded parameters.
  burndown.querySelector('[data-burndown-from]').value = '2026-02-01';
  burndown.querySelector('[data-burndown-to]').value = '2026-02-05';
  burndown.querySelector('[data-burndown-interval]').value = 'week';
  burndown.querySelector('[data-burndown-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 2);
  assert.deepEqual(calls[1].params, { from: '2026-02-01', to: '2026-02-05', interval: 'week' });

  // Insufficient history renders an empty state instead of a fabricated line.
  payload = emptyPayload;
  body.querySelector('[data-burndown-form]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => body.querySelector('[data-burndown-insufficient]'));
  assert.match(body.querySelector('[data-sprint-burndown]').textContent, /No sprint burndown history yet/);
  assert.match(body.querySelector('[data-sprint-burndown]').textContent, /No sprint history yet/);
  assert.equal(body.querySelector('[data-sprint-burndown] .tt-chart-svg'), null);
});


test('project overview opens the Access modal, shows coverage/preview and adds/removes ACL entries', async () => {
  const project = {
    ...projectHeader(), description: 'Replatform the customer portal.', leadId: 'usr_demo', leadName: 'Dana Demo',
    startDate: '2026-01-05', targetDate: '2026-06-30', sprintLengthDays: 10,
    stats: { total: 1, done: 0, inProgress: 0, todo: 1, progress: 0, pointsTotal: 0, pointsDone: 0, activeSprint: null },
    forecast: { totalHours: 0, completedHours: 0, remainingHours: 0, forecastCost: 0, completedCost: 0, remainingCost: 0, hourlyRate: 75, currency: 'GBP', pointsToHours: 4, unestimatedItems: 0, note: '' },
    ceremonies: [], methodology: { planningTechniques: [], definitionOfDone: [] }, members: [], linkedIncidents: [], linkedProblems: [],
    recentCeremonyRecords: [], ceremonyRecordCount: 0, allowedStatuses: ['backlog', 'ready', 'in_progress', 'review', 'done'], phases: [],
    capabilities: { roadmap: true }, permissions: { canManage: true, canWork: true, canCeremonies: true },
  };
  let accessPayload = {
    project: { id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', archived: false },
    entries: [{ principalType: 'user', principalId: 'usr_milo', principalLabel: 'Milo Member', role: 'app:scope_crepe:project_member', roleLabel: 'Project member', effective: true }],
    directAssignments: [{ userId: 'usr_demo', userName: 'Dana Demo', active: true, role: 'app:scope_crepe:project_manager', roleLabel: 'Project manager', source: 'users-page' }],
    effectivePreview: [
      { userId: 'usr_demo', userName: 'Dana Demo', email: 'demo@example.test', roles: ['Project manager'], sources: ['users-page'], tenantAdminOverride: true, permissions: { view: true, work: true, ceremony: true, manage: true } },
      { userId: 'usr_milo', userName: 'Milo Member', email: 'milo@example.test', roles: ['Project member'], sources: ['project-acl'], tenantAdminOverride: false, permissions: { view: true, work: true, ceremony: false, manage: false } },
    ],
    roleOptions: [
      { value: 'app:scope_crepe:project_manager', label: 'Project manager' },
      { value: 'app:scope_crepe:project_product_owner', label: 'Project product owner' },
      { value: 'app:scope_crepe:project_coordinator', label: 'Project coordinator' },
      { value: 'app:scope_crepe:project_member', label: 'Project member' },
    ],
    users: [{ id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test' }, { id: 'usr_milo', name: 'Milo Member', email: 'milo@example.test' }],
    groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK' }],
    warnings: ['Only one active project manager is mapped. Add a backup project manager; tenant administrators retain break-glass escalation.'],
    adminCoverage: { activeProjectManagers: 1, tenantAdminBreakGlass: true },
    events: [{ id: 'pace_1', type: 'access_updated', at: '2026-02-01T10:00:00.000Z', byName: 'Dana Demo', summary: 'Project access updated with 1 entry.' }],
    permissions: { canManage: true },
  };
  const calls = [];
  const roleLabel = (role) => ({ 'app:scope_crepe:project_manager': 'Project manager', 'app:scope_crepe:project_product_owner': 'Project product owner', 'app:scope_crepe:project_coordinator': 'Project coordinator', 'app:scope_crepe:project_member': 'Project member' }[role] || role);
  stubDataSource({
    getProject: async (id) => { assert.equal(id, 'prj_1'); return project; },
    getProjectForecastSeries: async () => { throw new Error('not needed'); },
    getProjectAccess: async (id) => { assert.equal(id, 'prj_1'); return accessPayload; },
    updateProjectAccess: async (id, body) => {
      calls.push({ id, body });
      accessPayload = {
        ...accessPayload,
        entries: body.entries.map((e) => ({ ...e, principalLabel: e.principalType === 'group' ? 'Service Desk' : e.principalType === 'user' ? (e.principalId === 'usr_milo' ? 'Milo Member' : 'Dana Demo') : e.principalId, roleLabel: roleLabel(e.role), effective: true })),
        events: [{ id: 'pace_new', type: 'access_updated', at: '2026-02-02T10:00:00.000Z', byName: 'Dana Demo', summary: `Project access updated with ${body.entries.length} entries.` }, ...accessPayload.events],
      };
      return accessPayload;
    },
  });
  await renderProjectOverviewPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  const accessBtn = await waitFor(() => document.querySelector('[data-action="project-access"]'));
  accessBtn.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const host = await waitFor(() => modal.querySelector('[data-project-access-entry="0"]'));
  assert.match(host.textContent, /Milo Member/);
  assert.match(modal.querySelector('[data-project-access-warning]').textContent, /Only one active project manager/);
  assert.match(modal.textContent, /Dana Demo - Project manager/);
  assert.match(modal.querySelector('[data-effective-user="usr_milo"]').textContent, /Project member/);
  assert.match(modal.querySelector('[data-project-access-preview]').textContent, /view work/);
  assert.match(modal.textContent, /Project access updated with 1 entry/);
  const roleOptions = Array.from(modal.querySelectorAll('[data-pa-role] option')).map((o) => o.value);
  assert.ok(roleOptions.includes('app:scope_crepe:project_manager'));
  assert.ok(roleOptions.includes('app:scope_crepe:project_member'));

  // Add a support-group entry.
  modal.querySelector('[data-pa-type]').value = 'group';
  modal.querySelector('[data-pa-type]').dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => Array.from(modal.querySelectorAll('[data-pa-principal] option')).some((o) => o.value === 'grp_1'));
  modal.querySelector('[data-pa-principal]').value = 'grp_1';
  modal.querySelector('[data-pa-role]').value = 'app:scope_crepe:project_coordinator';
  modal.querySelector('[data-project-access-add]').click();
  await waitFor(() => calls.length === 1);
  assert.equal(calls[0].id, 'prj_1');
  assert.deepEqual(calls[0].body.entries, [
    { principalType: 'user', principalId: 'usr_milo', role: 'app:scope_crepe:project_member' },
    { principalType: 'group', principalId: 'grp_1', role: 'app:scope_crepe:project_coordinator' },
  ]);

  // Add an AD/LDAP directory-group entry without a local user or group id.
  await waitFor(() => modal.querySelectorAll('[data-project-access-entry]').length === 2);
  modal.querySelector('[data-pa-type]').value = 'directory_group';
  modal.querySelector('[data-pa-type]').dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('[data-pa-directory]').value = 'CN=ProjectBoard,OU=Groups,DC=example';
  modal.querySelector('[data-pa-role]').value = 'app:scope_crepe:project_product_owner';
  modal.querySelector('[data-project-access-add]').click();
  await waitFor(() => calls.length === 2);
  assert.equal(calls[1].body.entries.length, 3);
  assert.deepEqual(calls[1].body.entries[2], { principalType: 'directory_group', principalId: 'CN=ProjectBoard,OU=Groups,DC=example', role: 'app:scope_crepe:project_product_owner' });

  // Remove the first entry.
  await waitFor(() => modal.querySelectorAll('[data-project-access-entry]').length === 3);
  modal.querySelector('[data-project-access-remove="0"]').click();
  await waitFor(() => calls.length === 3);
  assert.equal(calls[2].body.entries.length, 2);
  assert.equal(calls[2].body.entries[0].principalType, 'group');
});

test('PRINCE2 governance page renders tailoring, roles, tolerances, processes, products, registers and decisions with modal actions', async () => {
  const payload = {
    project: { ...projectHeader({ governanceFramework: 'prince2', typeLabel: 'Scrum' }), governanceFramework: 'prince2', targetDate: '2026-03-31', description: 'PRINCE2 overlay project.', leadName: 'Dana Demo', members: [], statusLabel: 'Active', archived: false },
    framework: 'prince2',
    tailoring: { size: 'small', environment: 'regulated', principles: { tailor_to_suit_environment: false }, notes: 'Tailored with Scrum delivery and concise governance products.' },
    principles: [{ id: 'tailor_to_suit_environment', label: 'Tailor to suit the project environment', tailored: false }],
    roles: [
      { id: 'executive', label: 'Executive (sponsor)', description: 'Owns the business case.', responsibilities: ['Own business case', 'Chair board'], isBoard: true, userId: 'usr_demo', userName: 'Dana Demo', assigned: true },
      { id: 'project_manager', label: 'Project manager', description: 'Runs delivery.', responsibilities: ['Prepare reports'], isBoard: false, userId: null, userName: null, assigned: false },
    ],
    tolerances: [
      { id: 'benefit', label: 'Benefit', unit: 'shortfall %', description: 'Allowed benefit shortfall.', threshold: 10, baseline: null, actual: 30, status: 'exceeded', escalated: true, message: 'Benefit tolerance exceeded by 20 shortfall % - escalate to the project board.' },
      { id: 'cost', label: 'Cost', unit: 'currency', description: 'Allowed overrun.', threshold: 100, baseline: 2000, actual: 0, status: 'within', escalated: false, message: '' },
    ],
    escalations: [{ id: 'benefit', label: 'Benefit', unit: 'shortfall %', threshold: 10, actual: 30, status: 'exceeded', message: 'Benefit tolerance exceeded by 20 shortfall % - escalate to the project board.' }],
    products: [{ id: 'p2prod_1', type: 'pid', typeLabel: 'Project initiation documentation (PID)', title: 'Portal PID', status: 'baselined', statusLabel: 'Baselined', version: 2, ownerId: 'usr_demo', ownerName: 'Dana Demo', stage: 'Initiation', dueDate: '2026-03-01', content: 'Project initiation documentation content.', linkedWorkItemIds: ['wi_1'], linkedSprintIds: ['spr_1'], linkedProductIds: [] }],
    registers: [{ id: 'p2reg_1', registerType: 'risk', registerTypeLabel: 'Risk register', reference: 'P2-RISK-0001', title: 'Delivery risk', description: 'Dependency risk.', status: 'open', priority: 'high', severity: 'high', likelihood: 4, ownerId: 'usr_demo', ownerName: 'Dana Demo', dueDate: '2026-03-05', linkedProductId: 'p2prod_1', linkedWorkItemId: 'wi_1', plannedValue: null, actualValue: null }],
    decisions: [{ id: 'p2dec_1', type: 'exception', title: 'Exception: benefit shortfall', context: 'Benefit actuals exceed tolerance.', stage: 'Delivery', status: 'pending', toleranceStatus: 'exceeded', requestedBy: 'usr_demo', requestedByName: 'Dana Demo', requestedAt: '2026-02-01T09:00:00.000Z', events: [{ id: 'ev1', type: 'proposed', at: '2026-02-01T09:00:00.000Z', summary: 'Decision proposed.' }], snapshot: { tolerances: [] } }],
    events: [{ id: 'ev2', at: '2026-02-01T10:00:00.000Z', byName: 'Dana Demo', summary: 'PRINCE2 governance settings updated.' }],
    processes: [{ id: 'starting_up_a_project', label: 'Starting up a project', description: 'Appoint the board and prepare the project brief.', ceremonyId: 'pr2_starting_up_a_project' }],
    config: {
      principles: [{ id: 'tailor_to_suit_environment', label: 'Tailor to suit the project environment' }],
      tailoringSizes: [{ id: 'small', label: 'Small project' }, { id: 'medium', label: 'Medium project' }],
      environments: [{ id: 'standard', label: 'Standard' }, { id: 'regulated', label: 'Regulated' }],
      roles: [{ id: 'executive', label: 'Executive (sponsor)', board: true, description: 'Owns the business case.' }, { id: 'project_manager', label: 'Project manager', board: false, description: 'Runs delivery.' }],
      productTypes: [{ id: 'pid', label: 'Project initiation documentation (PID)' }, { id: 'highlight_report', label: 'Highlight report' }],
      productStatuses: ['draft', 'in_review', 'approved', 'baselined', 'closed'],
      registerTypes: [{ id: 'risk', label: 'Risk register' }, { id: 'quality', label: 'Quality register' }],
      registerStatuses: ['open', 'in_progress', 'deferred', 'closed', 'realised'],
      priorities: ['low', 'medium', 'high', 'critical'],
      decisionTypes: [{ id: 'exception', label: 'Exception report and plan' }, { id: 'stage_gate', label: 'Stage gate / end-stage review' }],
      tolerances: [{ id: 'benefit', label: 'Benefit', unit: 'shortfall %', default: 10, description: 'Allowed benefit shortfall.' }],
      processes: [{ id: 'starting_up_a_project', label: 'Starting up a project', ceremonyId: 'pr2_starting_up_a_project' }],
      defaultTailoring: {},
    },
    options: {
      users: [{ id: 'usr_demo', name: 'Dana Demo' }],
      workItems: [{ id: 'wi_1', reference: 'ATL-2', title: 'Customer sees request status' }],
      sprints: [{ id: 'spr_1', name: 'Sprint 1', status: 'active' }],
      products: [{ id: 'p2prod_1', title: 'Portal PID', type: 'pid' }],
    },
    summary: { products: 1, productsByStatus: { baselined: 1 }, registers: 1, registersByType: { risk: 1 }, pendingDecisions: 1, exceededTolerances: 1, warningTolerances: 0, highRisks: 1, openIssues: 0 },
    permissions: { canManage: true, canEdit: true, canDecide: true, assignedBoardRoles: ['executive'], isBoardMember: true },
  };
  const calls = { products: [], registers: [], decisions: [] };
  stubDataSource({
    getPrince2Governance: async (id) => { assert.equal(id, 'prj_1'); return payload; },
    createPrince2Product: async (id, body) => { calls.products.push({ id, body }); return { product: { id: 'p2prod_new', ...body } }; },
    createPrince2RegisterEntry: async (id, body) => { calls.registers.push({ id, body }); return { entry: { id: 'p2reg_new', ...body } }; },
    decidePrince2Decision: async (id, decisionId, body) => { calls.decisions.push({ id, decisionId, body }); return { decision: { ...payload.decisions[0], status: 'approved' } }; },
  });
  store.state.permissions = ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage'];
  await renderProjectPrince2Page({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const root = await waitFor(() => document.querySelector('[data-prince2-workspace]'));
  assert.match(root.textContent, /Tailoring and principles/);
  assert.match(root.textContent, /Tailored with Scrum delivery/);
  assert.match(root.querySelector('[data-prince2-principles]').textContent, /not tailored/);
  assert.match(root.querySelector('[data-prince2-role="executive"]').textContent, /Dana Demo/);
  assert.match(root.querySelector('[data-prince2-role="project_manager"]').textContent, /Unassigned/);
  assert.match(root.querySelector('[data-prince2-escalations]').textContent, /Benefit tolerance exceeded/);
  assert.match(root.querySelector('[data-prince2-tolerance="benefit"]').textContent, /exceeded/);
  assert.equal(root.querySelector('[data-prince2-tolerance="benefit"]').dataset.toleranceStatus, 'exceeded');
  assert.match(root.querySelector('[data-prince2-tolerance="cost"]').textContent, /Baseline 2000/);
  assert.ok(root.querySelector('a[href="#/projects/prj_1/ceremonies?ceremonyId=pr2_starting_up_a_project"]'), 'process ceremony link');
  const sidebar = document.querySelector('#tt-sidebar');
  assert.ok(sidebar.querySelector('a[href="#/projects/prj_1/prince2"]'), 'PRINCE2 governance sidebar link');
  assert.ok(root.querySelector('#prince2-products-table').closest('.bootstrap-table'), 'product register uses bootstrap-table');
  assert.ok(root.querySelector('#prince2-registers-table').closest('.bootstrap-table'), 'register list uses bootstrap-table');
  assert.match(root.querySelector('[data-prince2-product="p2prod_1"]').textContent, /Portal PID/);
  assert.match(root.querySelector('[data-prince2-register="p2reg_1"]').textContent, /P2-RISK-0001/);
  assert.match(root.querySelector('[data-prince2-events]').textContent, /governance settings updated/);
  assert.ok(root.querySelector('[data-prince2-decision="p2dec_1"]'));

  // Create product modal submits the payload.
  root.querySelector('[data-action="new-prince2-product"]').click();
  const productModal = await waitFor(() => document.querySelector('.modal.show'));
  productModal.querySelector('[name="title"]').value = 'New highlight report';
  productModal.querySelector('[name="type"]').value = 'highlight_report';
  productModal.querySelector('[name="stage"]').value = 'Stage 2';
  productModal.querySelector('[data-prince2-save]').click();
  await waitFor(() => calls.products.length === 1);
  assert.equal(calls.products[0].body.title, 'New highlight report');
  assert.equal(calls.products[0].body.type, 'highlight_report');
  assert.equal(calls.products[0].body.stage, 'Stage 2');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Create register entry modal submits the payload.
  document.querySelector('[data-action="new-prince2-register"]').click();
  const registerModal = await waitFor(() => document.querySelector('.modal.show'));
  registerModal.querySelector('[name="registerType"]').value = 'risk';
  registerModal.querySelector('[name="title"]').value = 'New register risk';
  registerModal.querySelector('[name="severity"]').value = 'high';
  registerModal.querySelector('[data-prince2-save]').click();
  await waitFor(() => calls.registers.length === 1);
  assert.equal(calls.registers[0].body.title, 'New register risk');
  assert.equal(calls.registers[0].body.registerType, 'risk');
  assert.equal(calls.registers[0].body.severity, 'high');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Board decision modal records rationale and calls the decide endpoint.
  document.querySelector('[data-action="decide-prince2"][data-decision-id="p2dec_1"]').click();
  const decideModal = await waitFor(() => document.querySelector('.modal.show'));
  decideModal.querySelector('#prince2-rationale').value = 'Board approved corrective benefit plan.';
  decideModal.querySelector('[data-prince2-save]').click();
  await waitFor(() => calls.decisions.length === 1);
  assert.equal(calls.decisions[0].decisionId, 'p2dec_1');
  assert.deepEqual(calls.decisions[0].body, { action: 'approve', rationale: 'Board approved corrective benefit plan.' });
});

test('roadmap defaults to a project-local timeline with dependency view and epic creation', async () => {
  const dependencyTarget = {
    id: 'wi_epic2', reference: 'OPS-1', title: 'Undated platform epic', projectId: 'prj_2', projectKey: 'OPS',
    projectName: 'Operations Flow', status: 'ready', statusLabel: 'Ready', isDone: false,
  };
  const epics = [
    {
      ...workRow({ id: 'wi_epic', reference: 'ATL-1', type: 'epic', typeLabel: 'Epic', title: 'Portal epic', status: 'in_progress', statusLabel: 'In progress', typeColor: 'purple' }),
      startDate: '2026-01-05', dueDate: '2026-03-31', projectName: 'Atlas Replatform', progress: 50, childCount: 2, doneChildren: 1, childPoints: 8, donePoints: 3, storyPoints: 13,
      dependsOn: [dependencyTarget], dependsOnIds: ['wi_epic2'], dependencyBlocked: true, dependentCount: 0,
    },
    {
      ...workRow({ id: 'wi_epic2', reference: 'OPS-1', projectId: 'prj_2', projectKey: 'OPS', projectName: 'Operations Flow', type: 'epic', typeLabel: 'Epic', title: 'Undated platform epic', status: 'ready', statusLabel: 'Ready', startDate: null, dueDate: null, assigneeName: null }),
      progress: 0, childCount: 0, doneChildren: 0, childPoints: 0, donePoints: 0, storyPoints: null, dependsOn: [], dependsOnIds: [], dependencyBlocked: false,
    },
  ];
  const dependencies = [{
    from: { id: 'wi_epic', reference: 'ATL-1', title: 'Portal epic', projectId: 'prj_1', projectKey: 'ATL', type: 'epic', status: 'in_progress', statusLabel: 'In progress', isDone: false },
    to: dependencyTarget, crossProject: true, blocked: true,
  }];
  const projects = [
    { id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', status: 'active', permissions: { canWork: true } },
    { id: 'prj_2', key: 'OPS', name: 'Operations Flow', type: 'kanban', status: 'active', permissions: { canWork: true } },
  ];
  const created = [];
  stubDataSource({
    getForm: async (name) => forms[name],
    getRoadmap: async (params) => { assert.deepEqual(params, {}); return { projects, availableProjects: projects, epics, dependencies, range: { from: '2026-01-05', to: '2026-03-31' }, total: 2 }; },
    createWorkItem: async (projectId, payload) => { created.push({ projectId, payload }); return { id: 'wi_new', reference: 'ATL-9', title: payload.title }; },
  });
  await renderRoadmapPage({ params: {}, query: {}, path: '/roadmap', isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelectorAll('.tt-roadmap-row').length === 1);
  assert.match(body.querySelector('.tt-roadmap-list').textContent, /Portal epic/);
  assert.equal(body.querySelector('.tt-roadmap-row[data-epic-id="wi_epic2"]'), null, 'other project epics are not rendered as rows');
  assert.match(body.textContent, /Blocked by 1 dependency/);
  assert.match(body.textContent, /1 \/ 2 children done/);
  assert.match(body.textContent, /50%/);
  assert.match(body.textContent, /5 Jan 2026/);
  assert.match(body.textContent, /31 Mar 2026/);
  assert.ok(body.querySelector('.tt-roadmap-row[data-epic-id="wi_epic"] .tt-roadmap-bar'));
  assert.ok(body.querySelector('[data-epic-dependencies] a[href="#/work-items/wi_epic2"]'));
  assert.ok(body.querySelector('#roadmap-table')?.closest('.bootstrap-table'), 'roadmap epics use Bootstrap Table');
  const depTable = body.querySelector('[data-dependency-table]');
  assert.ok(depTable, 'dependency view table rendered');
  assert.ok(depTable.closest('.bootstrap-table'), 'dependency view uses Bootstrap Table');
  assert.match(depTable.textContent, /OPS-1/);
  assert.match(depTable.textContent, /Cross-project/);
  assert.match(depTable.textContent, /Unresolved blocker/);
  assert.ok(body.querySelector('a[href="#/portfolio/roadmap"]'));
  assert.ok(body.querySelector('a[href="#/roadmap?projectId=prj_1"]'));

  const filter = body.querySelector('#roadmap-project');
  assert.equal(filter.value, 'prj_1');
  assert.ok(Array.from(filter.options).some((o) => o.value === 'prj_2'));
  filter.value = 'prj_2';
  filter.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/roadmap?projectId=prj_2');

  document.querySelector('[data-action="new-epic"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="type"]').value, 'epic');
  assert.equal(modal.querySelector('select[name="status"]').value, 'backlog');
  assert.equal(modal.querySelector('select[name="priority"]').value, 'high');
  modal.querySelector('input[name="title"]').value = 'Launch customer insights';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].projectId, 'prj_1');
  assert.equal(created[0].payload.type, 'epic');
  assert.equal(created[0].payload.title, 'Launch customer insights');
});

test('portfolio roadmap filters methodology, project status and epic status and shows cross-project dependencies', async () => {
  const epics = [
    {
      ...workRow({ id: 'wi_epic', reference: 'ATL-1', type: 'epic', typeLabel: 'Epic', title: 'Portal epic', status: 'in_progress', statusLabel: 'In progress' }),
      startDate: '2026-01-05', dueDate: '2026-03-31', projectName: 'Atlas Replatform', progress: 50, childCount: 2, doneChildren: 1, childPoints: 8, donePoints: 3, storyPoints: 13,
      dependsOn: [{ id: 'wi_epic2', reference: 'OPS-1', title: 'Platform epic', projectId: 'prj_2', projectKey: 'OPS', projectName: 'Operations Flow', status: 'in_progress', statusLabel: 'In progress', isDone: false }],
      dependsOnIds: ['wi_epic2'], dependencyBlocked: true, dependentCount: 1,
    },
    {
      ...workRow({ id: 'wi_epic2', reference: 'OPS-1', projectId: 'prj_2', projectKey: 'OPS', projectName: 'Operations Flow', type: 'epic', typeLabel: 'Epic', title: 'Platform epic', status: 'in_progress', statusLabel: 'In progress' }),
      startDate: '2026-02-01', dueDate: '2026-04-30', progress: 20, childCount: 1, doneChildren: 0, childPoints: 5, donePoints: 0, storyPoints: 5,
      dependsOn: [], dependsOnIds: [], dependencyBlocked: false, dependentCount: 0,
    },
  ];
  const dependencies = [{
    from: { id: 'wi_epic', reference: 'ATL-1', title: 'Portal epic', projectId: 'prj_1', projectKey: 'ATL', type: 'epic', status: 'in_progress', statusLabel: 'In progress', isDone: false },
    to: { id: 'wi_epic2', reference: 'OPS-1', title: 'Platform epic', projectId: 'prj_2', projectKey: 'OPS', type: 'epic', status: 'in_progress', statusLabel: 'In progress', isDone: false },
    crossProject: true, blocked: true,
  }];
  const projects = [
    { id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', status: 'active', permissions: { canWork: true } },
    { id: 'prj_2', key: 'OPS', name: 'Operations Flow', type: 'scrum', status: 'active', permissions: { canWork: true } },
  ];
  stubDataSource({
    getRoadmap: async (params) => {
      assert.deepEqual(params, { type: 'scrum' });
      return { projects, availableProjects: projects, epics, dependencies, range: { from: '2026-01-05', to: '2026-04-30' }, total: 2 };
    },
  });
  await renderPortfolioRoadmapPage({ params: {}, query: { type: 'scrum' }, path: '/portfolio/roadmap', isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelectorAll('.tt-roadmap-row').length === 2);
  assert.match(body.textContent, /Portfolio roadmap/);
  assert.match(body.textContent, /Portal epic/);
  assert.match(body.textContent, /Platform epic/);
  assert.ok(body.querySelector('.tt-roadmap-row[data-epic-id="wi_epic"] [data-epic-dependencies] a[href="#/work-items/wi_epic2"]'));
  const edge = body.querySelector('[data-dependency-table] tr[data-cross-project="true"]');
  assert.ok(edge, 'cross-project dependency row rendered');
  assert.match(edge.textContent, /ATL-1/);
  assert.match(edge.textContent, /OPS-1/);
  assert.match(edge.textContent, /Unresolved blocker/);
  assert.equal(body.querySelector('#roadmap-type').value, 'scrum');
  assert.ok(body.querySelector('#roadmap-project-status'));
  assert.ok(body.querySelector('#roadmap-status'));
  const statusSelect = body.querySelector('#roadmap-project-status');
  statusSelect.value = 'active';
  statusSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/portfolio/roadmap?type=scrum&projectStatus=active');
});

test('portfolio delivery report shows currency-grouped totals, records, risks and print/export actions', async () => {
  const report = {
    generatedAt: '2026-02-05T09:30:00.000Z',
    filters: {},
    availableProjects: [
      { id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', status: 'active' },
      { id: 'prj_2', key: 'OPS', name: 'Operations Flow', type: 'kanban', status: 'active' },
    ],
    projects: [
      {
        project: {
          id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', typeLabel: 'Scrum', typeColor: 'primary', typeIcon: 'bi-arrow-repeat',
          status: 'active', statusLabel: 'Active', statusColor: 'success', statusIcon: 'bi-play-circle',
          archived: false, governanceFramework: 'prince2', currency: 'USD', configuredCurrency: 'USD', hourlyRate: 100, targetDate: '2026-06-30', leadName: 'Dana Demo',
        },
        stats: { total: 4, done: 2, inProgress: 1, todo: 1, progress: 50, pointsTotal: 13, pointsDone: 5, activeSprint: { name: 'Sprint 1', doneCount: 1, itemCount: 3 } },
        forecast: { currency: 'USD', hourlyRate: 100, totalHours: 20, completedHours: 10, remainingHours: 10, forecastCost: 2000, completedCost: 1000, remainingCost: 1000, unestimatedItems: 0 },
        ceremony: { records: 2, decisions: 3, actions: 4, openActions: 2, recent: [{ id: 'rec1', ceremonyLabel: 'Sprint planning', decisions: 2 }] },
        prince2: { enabled: true, products: 4, decisions: 2, pendingDecisions: 1, highRisks: 1, openIssues: 1 },
        linked: {
          incidents: [{ id: 'inc1', number: '101', title: 'Portal outage', status: 'open', priority: 'critical', open: true, blocker: true }],
          problems: [{ id: 'prb1', reference: 'PRB-7', title: 'Repeated outage', status: 'open', priority: 'high', open: true, blocker: true }],
          openRisks: 2, blockers: 2,
        },
        dependencies: { blockedItems: 1 },
      },
      {
        project: {
          id: 'prj_2', key: 'OPS', name: 'Operations Flow', type: 'kanban', typeLabel: 'Kanban', typeColor: 'info', typeIcon: 'bi-columns-gap',
          status: 'active', statusLabel: 'Active', statusColor: 'success', statusIcon: 'bi-play-circle',
          archived: false, governanceFramework: 'standard', currency: 'EUR', configuredCurrency: null, hourlyRate: 50, targetDate: null, leadName: 'Milo Member',
        },
        stats: { total: 4, done: 1, inProgress: 1, todo: 2, progress: 25, pointsTotal: 8, pointsDone: 3, activeSprint: null },
        forecast: { currency: 'EUR', hourlyRate: 50, totalHours: 10, completedHours: 2, remainingHours: 8, forecastCost: 500, completedCost: 100, remainingCost: 400, unestimatedItems: 0 },
        ceremony: { records: 1, decisions: 1, actions: 1, openActions: 0, recent: [] },
        prince2: { enabled: false, products: 0, decisions: 0, pendingDecisions: 0, highRisks: 0, openIssues: 0 },
        linked: { incidents: [], problems: [], openRisks: 0, blockers: 0 },
        dependencies: { blockedItems: 0 },
      },
    ],
    total: 2,
    totals: {
      projects: 2, total: 8, done: 3, inProgress: 2, todo: 3, pointsTotal: 21, pointsDone: 8,
      totalHours: 30, completedHours: 12, remainingHours: 18,
      ceremonyRecords: 3, ceremonyDecisions: 4, ceremonyActions: 5, openCeremonyActions: 2,
      incidents: 1, problems: 1, openRisks: 2, blockers: 2, prince2Decisions: 2, pendingPrince2Decisions: 1, blockedItems: 1,
    },
    currencyTotals: [
      { currency: 'EUR', projects: 1, forecastCost: 500, completedCost: 100, remainingCost: 400, totalHours: 10, completedHours: 2, remainingHours: 8 },
      { currency: 'USD', projects: 1, forecastCost: 2000, completedCost: 1000, remainingCost: 1000, totalHours: 20, completedHours: 10, remainingHours: 10 },
    ],
  };
  let printed = 0;
  const originalPrint = dom.window.print;
  dom.window.print = () => { printed += 1; };
  const originalCreate = URL.createObjectURL;
  const originalRevoke = URL.revokeObjectURL;
  URL.createObjectURL = () => 'blob:report';
  URL.revokeObjectURL = () => {};
  const originalClick = dom.window.HTMLAnchorElement.prototype.click;
  const downloads = [];
  dom.window.HTMLAnchorElement.prototype.click = function click() { downloads.push({ download: this.download, href: this.href }); };
  stubDataSource({
    getPortfolioReport: async (params) => { assert.deepEqual(params, {}); return report; },
  });
  try {
    await renderPortfolioReportPage({ params: {}, query: {}, path: '/portfolio/report', isCurrent: () => true });
    const body = await waitFor(() => document.querySelector('[data-page-body]'));
    await waitFor(() => body.querySelectorAll('[data-report-project]').length === 2);
    assert.match(body.querySelector('[data-report-summary]').textContent, /Forecast \(USD\)/);
    assert.match(body.querySelector('[data-report-summary]').textContent, /Forecast \(EUR\)/);
    assert.match(body.querySelector('[data-report-summary]').textContent, /Delivery progress/);
    const usd = body.querySelector('[data-report-project="prj_1"]');
    assert.equal(usd.dataset.reportCurrency, 'USD');
    assert.match(usd.textContent, /Atlas Replatform/);
    assert.match(usd.textContent, /PRINCE2/);
    assert.match(usd.querySelector('[data-report-ceremony]').textContent, /2 completed record\(s\) - 3 decision\(s\) - 4 action\(s\), 2 open/);
    assert.match(usd.querySelector('[data-report-prince2]').textContent, /4 management product\(s\) - 2 decision\(s\), 1 pending/);
    assert.match(usd.querySelector('[data-report-linked]').textContent, /2 open linked risk\(s\) - 2 blocker\(s\)/);
    assert.match(usd.textContent, /Portal outage/);
    assert.match(usd.textContent, /PRB-7/);
    assert.match(usd.textContent, /1 item\(s\) blocked by unresolved dependencies/);
    const eur = body.querySelector('[data-report-project="prj_2"]');
    assert.equal(eur.dataset.reportCurrency, 'EUR');
    assert.match(eur.querySelector('[data-report-prince2]').textContent, /not enabled/);
    assert.ok(body.querySelector('a[href="#/portfolio/roadmap"]'));

    document.querySelector('[data-action="print-report"]').click();
    assert.equal(printed, 1);
    document.querySelector('[data-action="export-report-json"]').click();
    document.querySelector('[data-action="export-report-csv"]').click();
    assert.equal(downloads.length, 2);
    assert.match(downloads[0].download, /portfolio-delivery-report-2026-02-05\.json/);
    assert.match(downloads[1].download, /portfolio-delivery-report-2026-02-05\.csv/);

    const typeFilter = body.querySelector('#report-type');
    typeFilter.value = 'kanban';
    typeFilter.dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(window.location.hash, '#/portfolio/report?type=kanban');
  } finally {
    dom.window.print = originalPrint;
    URL.createObjectURL = originalCreate;
    URL.revokeObjectURL = originalRevoke;
    dom.window.HTMLAnchorElement.prototype.click = originalClick;
  }
});

test('work item detail renders planning fields, child links, comments and timeline and handles move, comment, edit and delete actions', async () => {
  const item = {
    ...workRow(),
    epic: { id: 'wi_epic', reference: 'ATL-1', title: 'Portal epic', status: 'in_progress' },
    parent: null,
    sprint: { id: 'spr_1', name: 'Sprint 1', status: 'active' },
    project: projectHeader(),
    dependsOnIds: ['wi_dep_beta'],
    dependsOn: [{ id: 'wi_dep_beta', reference: 'OPS-4', title: 'Beta dependency', status: 'in_progress', statusLabel: 'In progress', isDone: false, projectId: 'prj_2', projectKey: 'OPS', projectName: 'Operations Flow' }],
    dependencyBlocked: true,
    dependents: [{ id: 'wi_epic', reference: 'ATL-1', title: 'Portal epic', status: 'in_progress', statusLabel: 'In progress', isDone: false, projectId: 'prj_1', projectKey: 'ATL', projectName: 'Atlas Replatform' }],
    children: [{ id: 'wi_sub', reference: 'ATL-5', title: 'Add empty state illustration', type: 'subtask', status: 'backlog', statusLabel: 'Backlog', statusColor: 'secondary' }],
    comments: [{ id: 'cmt_1', authorId: 'usr_milo', authorName: 'Milo Member', authorRole: 'app:scope_crepe:project_member', body: 'Ready for review.', visibility: 'public', createdAt: '2026-02-04T10:15:00Z' }],
    events: [{ id: 'evt_1', type: 'work_item_moved', at: '2026-02-03T09:00:00Z', actorName: 'Milo Member', message: 'Moved from Ready to In progress.', visibility: 'public' }],
    permissions: { canEdit: true, canDelete: true, canComment: true },
  };
  const project = { ...projectHeader(), allowedStatuses: ['backlog', 'ready', 'in_progress', 'review', 'done'] };
  const calls = { moves: [], comments: [], updates: [], deletes: [] };
  stubDataSource({
    getForm: async (name) => forms[name],
    getWorkItem: async (id) => { assert.equal(id, 'wi_1'); return item; },
    getProject: async (id) => { assert.equal(id, 'prj_1'); return project; },
    moveWorkItem: async (id, payload) => { calls.moves.push({ id, payload }); return { reference: 'ATL-2', statusLabel: 'In review' }; },
    addWorkItemComment: async (id, payload) => { calls.comments.push({ id, payload }); return { id: 'cmt_2' }; },
    updateWorkItem: async (id, payload) => { calls.updates.push({ id, payload }); return { id, reference: 'ATL-2' }; },
    deleteWorkItem: async (id) => { calls.deletes.push(id); return { deleted: 1 }; },
  });
  await renderWorkItemDetailPage({ params: { id: 'wi_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Customer sees request status'));
  assert.match(body.textContent, /Show the latest request state/);
  assert.match(body.textContent, /Status is visible on mobile/);
  assert.match(body.textContent, /Add empty state illustration/);
  assert.match(body.textContent, /Milo Member/);
  assert.match(body.textContent, /Ready for review/);
  assert.match(body.textContent, /Moved from Ready to In progress/);
  assert.match(body.textContent, /Sprint 1/);
  assert.match(body.textContent, /portal/);
  assert.match(body.textContent, /Blocked by dependency/);
  assert.ok(body.querySelector('a[href="#/work-items/wi_dep_beta"]'));
  assert.match(body.textContent, /Beta dependency/);
  assert.match(body.textContent, /Blocks \/ required by/);
  assert.ok(body.querySelector('a[href="#/portfolio/roadmap?projectId=prj_1"]'));
  const breadcrumb = body.querySelector('.tt-breadcrumb').textContent.replace(/\s+/g, ' ');
  assert.match(breadcrumb, /Projects\s*\/\s*ATL - Atlas Replatform\s*\/\s*Sprint 1\s*\/\s*ATL-1 - Portal epic\s*\/\s*ATL-2/);
  assert.ok(body.querySelector('a[href="#/work-items/wi_epic"]'));
  assert.ok(body.querySelector('a[href="#/work-items/wi_sub"]'));
  assert.ok(body.querySelector('a[href="#/sprints/spr_1/review"]'));
  assert.ok(body.querySelector('a[href="#/projects/prj_1/board"]'));

  const statusSelect = body.querySelector('[data-move-status]');
  assert.equal(statusSelect.value, 'in_progress');
  statusSelect.value = 'review';
  statusSelect.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => calls.moves.length === 1);
  assert.deepEqual(calls.moves[0], { id: 'wi_1', payload: { status: 'review' } });

  body.querySelector('#wi-comment').value = 'Looks good on staging.';
  body.querySelector('[data-action="add-comment"]').click();
  await waitFor(() => calls.comments.length === 1);
  assert.deepEqual(calls.comments[0], { id: 'wi_1', payload: { body: 'Looks good on staging.' } });

  document.querySelector('[data-action="edit-item"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="title"]').value, 'Customer sees request status');
  assert.equal(modal.querySelector('select[name="type"]').value, 'story');
  assert.equal(modal.querySelector('select[name="status"]').value, 'in_progress');
  assert.equal(modal.querySelector('select[name="epicId"]').value, 'wi_epic');
  assert.equal(modal.querySelector('select[name="assigneeId"]').value, 'usr_milo');
  assert.equal(modal.querySelector('select[name="sprintId"]').value, 'spr_1');
  assert.equal(modal.querySelector('input[name="storyPoints"]').value, '5');
  assert.equal(modal.querySelector('input[name="labels"]').value, 'portal, customer');
  const depField = modal.querySelector('.tt-field[data-field="dependsOnIds"]');
  assert.ok(depField.querySelector('[data-multiselect-table]'), 'work item dependencies use searchable table picker');
  const depCheckbox = await waitFor(() => depField.querySelector('tr[data-multiselect-value="wi_dep_beta"] input[type="checkbox"]'));
  assert.ok(depCheckbox, 'work item form lists dependency candidates');
  assert.equal(depCheckbox.checked, true, 'existing dependency is selected in the edit form');
  modal.querySelector('input[name="title"]').value = 'Customer tracks request status';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => calls.updates.length === 1);
  assert.equal(calls.updates[0].id, 'wi_1');
  assert.equal(calls.updates[0].payload.title, 'Customer tracks request status');
  assert.deepEqual(calls.updates[0].payload.dependsOnIds, ['wi_dep_beta']);
  await waitFor(() => !document.querySelector('.modal.show'));

  document.querySelector('[data-action="delete-item"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => calls.deletes.length === 1);
  assert.equal(calls.deletes[0], 'wi_1');
  await waitFor(() => window.location.hash === '#/projects/prj_1/backlog');

  // Read-only users see the item and comments/timeline without edit controls.
  const readOnlyItem = { ...item, permissions: { canEdit: false, canDelete: false, canComment: false }, access: { read: true, update: false, delete: false, comment: false, move: false } };
  stubDataSource({ getWorkItem: async () => readOnlyItem });
  await renderWorkItemDetailPage({ params: { id: 'wi_1' }, query: {}, isCurrent: () => true });
  const roBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => roBody.textContent.includes('Customer sees request status'));
  assert.equal(roBody.querySelector('[data-move-status]'), null);
  assert.equal(roBody.querySelector('[data-action="edit-item"]'), null);
  assert.equal(roBody.querySelector('[data-action="delete-item"]'), null);
  assert.equal(roBody.querySelector('[data-action="add-comment"]'), null);
  assert.match(roBody.textContent, /Comments are read-only for your role/);
});


test('topbar Scope Crepe brand resolves only for enabled project plugin routes', async () => {
  const metaOn = { ...baseMeta(), workspacePlugins: { available: { scope_crepe: { id: 'scope_crepe', brand: 'Scope Crepe', enabled: true } }, enabled: ['scope_crepe'], canManage: true } };
  const metaOff = { ...baseMeta(), workspacePlugins: { available: { scope_crepe: { id: 'scope_crepe', brand: 'Scope Crepe', enabled: false } }, enabled: [], canManage: true } };
  assert.equal(brandForPath('/projects/prj_1', metaOn), 'Scope Crepe');
  assert.equal(brandForPath('/projects/prj_1/ceremonies', metaOn), 'Scope Crepe');
  assert.equal(brandForPath('/tickets', metaOn), null);
  assert.equal(brandForPath('/projects/prj_1', metaOff), null);
  assert.equal(brandForPath('/projects/prj_1', baseMeta()), 'Scope Crepe');
});

test('ceremony panel renders methodology steps, saves votes/checklists and refines work items into the session', async () => {
  const item = workRow({ id: 'wi_b', reference: 'ATL-8', title: 'Status one-liner', status: 'backlog', statusLabel: 'Backlog', sprintId: null, sprintName: null, description: 'One-liner', acceptanceCriteria: '', storyPoints: null });
  const baseDefinition = {
    id: 'sprint_planning', label: 'Sprint planning', description: 'Facilitate sprint planning.', defaultMinutes: 90,
    steps: [
      { id: 'goal', label: 'Set the sprint goal', kind: 'discussion', prompt: 'What outcome should this sprint achieve?', notesLabel: 'Sprint goal' },
      { id: 'confidence', label: 'Confidence vote', kind: 'vote', scale: 5, prompt: 'How confident is everyone?', notesLabel: 'Concerns' },
      { id: 'refine', label: 'Refine and estimate items', kind: 'estimate', prompt: 'Refine one-liners into sprint-ready items.' },
      { id: 'commit', label: 'Commit to the sprint', kind: 'checklist', prompt: 'Confirm readiness.', checklistItems: [{ id: 'goal_clear', label: 'Sprint goal is clear' }, { id: 'capacity_checked', label: 'Capacity checked' }] },
    ],
  };
  const makePayload = (overrides = {}) => ({
    project: projectHeader(),
    ceremonyId: 'sprint_planning',
    definition: baseDefinition,
    definitions: [{ id: 'sprint_planning', label: 'Sprint planning', description: '', stepCount: 4, defaultMinutes: 90 }, { id: 'retrospective', label: 'Retrospective', description: '', stepCount: 6, defaultMinutes: 60 }],
    contextId: 'spr_1', sprintId: 'spr_1',
    session: {
      id: 'cer_1', projectId: 'prj_1', ceremonyId: 'sprint_planning', contextId: 'spr_1', status: 'active', currentStepIndex: 2,
      stepStates: { goal: { notes: 'Sprint goal notes' }, confidence: { vote: 4, notes: 'Lowest score 4' }, commit: { checklist: { goal_clear: true } } },
      decisionLog: [{ id: 'dec_1', type: 'decision', text: 'Agree the sprint goal', byName: 'Dana Demo' }],
      actionItems: [{ id: 'act_1', text: 'Book refinement slot', ownerId: 'usr_milo', ownerName: 'Milo Member', dueDate: '2026-02-20', status: 'open', workItemId: null, reference: null }],
      summary: '', timerSeconds: 600,
    },
    items: [item],
    users: [{ id: 'usr_milo', name: 'Milo Member' }, { id: 'usr_demo', name: 'Dana Demo' }],
    sprints: [{ id: 'spr_1', name: 'Sprint 1', goal: 'Goal', status: 'active', startDate: '2026-02-01', endDate: '2026-02-10' }],
    permissions: { canFacilitate: true, canRefineItems: true },
    ...overrides,
  });
  const actions = [];
  let payload = makePayload();
  stubDataSource({
    getCeremonies: async (projectId, params) => { assert.equal(projectId, 'prj_1'); assert.equal(params.ceremonyId, 'sprint_planning'); assert.equal(params.sprintId, 'spr_1'); return payload; },
    ceremonyAction: async (projectId, ceremonyId, actionPayload) => { actions.push({ projectId, ceremonyId, payload: actionPayload }); return payload; },
  });

  // Estimate/refine step
  await renderProjectCeremoniesPage({ params: { id: 'prj_1' }, query: { ceremonyId: 'sprint_planning', sprintId: 'spr_1' }, isCurrent: () => true });
  let body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-ceremony-item="wi_b"]'));
  assert.match(body.textContent, /Shared-screen facilitation/);
  assert.match(body.textContent, /Step 3 of 4/);
  assert.match(body.textContent, /Refine one-liners into sprint-ready items/);
  assert.match(body.textContent, /Sprint 1/);
  assert.ok(document.querySelector('.tt-project-tree a[href="#/projects/prj_1/ceremonies?ceremonyId=retrospective&sprintId=spr_1"]'));
  const refineForm = body.querySelector('[data-ceremony-item="wi_b"]');
  refineForm.querySelector('[name="title"]').value = 'Refined portal status story';
  refineForm.querySelector('[name="storyPoints"]').value = '8';
  refineForm.querySelector('[name="description"]').value = 'Refined one-liner';
  refineForm.querySelector('[name="acceptanceCriteria"]').value = 'Shown on mobile';
  refineForm.querySelector('[data-ceremony-commit-item]').click();
  await waitFor(() => actions.length === 1);
  assert.equal(actions[0].projectId, 'prj_1');
  assert.equal(actions[0].ceremonyId, 'sprint_planning');
  assert.deepEqual(actions[0].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'commitItem', itemId: 'wi_b', stepId: 'refine',
    title: 'Refined portal status story', description: 'Refined one-liner', acceptanceCriteria: 'Shown on mobile', storyPoints: 8,
  });

  // Vote step: vote + notes persisted through saveState
  payload = makePayload({
    session: { ...makePayload().session, currentStepIndex: 1, stepStates: { goal: { notes: 'Sprint goal notes' } } },
  });
  await renderProjectCeremoniesPage({ params: { id: 'prj_1' }, query: { ceremonyId: 'sprint_planning', sprintId: 'spr_1' }, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-ceremony-vote="4"]'));
  body.querySelector('[data-ceremony-vote="4"]').click();
  body.querySelector('[data-ceremony-notes]').value = 'Team comfortable with scope';
  body.querySelector('[data-ceremony-save-step]').click();
  await waitFor(() => actions.length === 2);
  assert.deepEqual(actions[1].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'saveState', stepId: 'confidence', state: { notes: 'Team comfortable with scope', vote: 4 },
  });

  // Checklist step + decision log + next action
  payload = makePayload({
    session: { ...makePayload().session, currentStepIndex: 3, stepStates: { commit: { checklist: { goal_clear: true } } } },
  });
  await renderProjectCeremoniesPage({ params: { id: 'prj_1' }, query: { ceremonyId: 'sprint_planning', sprintId: 'spr_1' }, isCurrent: () => true });
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-ceremony-check="capacity_checked"]'));
  assert.ok(body.querySelector('[data-ceremony-check="goal_clear"]').checked);
  body.querySelector('[data-ceremony-check="capacity_checked"]').checked = true;
  body.querySelector('[data-ceremony-notes]').value = 'Team ready to commit';
  body.querySelector('[data-ceremony-save-step]').click();
  await waitFor(() => actions.length === 3);
  assert.deepEqual(actions[2].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'saveState', stepId: 'commit', state: { notes: 'Team ready to commit', checklist: { goal_clear: true, capacity_checked: true } },
  });
  body.querySelector('[data-ceremony-decision-text]').value = 'Commit story to Sprint 1';
  body.querySelector('[data-ceremony-add-decision]').click();
  await waitFor(() => actions.length === 4);
  assert.deepEqual(actions[3].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'addDecision', text: 'Commit story to Sprint 1',
  });
  body.querySelector('[data-ceremony-action="next"]').click();
  await waitFor(() => actions.length === 5);
  assert.equal(actions[4].payload.action, 'next');

  // Structured action items and promotion to a project work item
  assert.match(body.textContent, /Book refinement slot/);
  assert.ok(body.querySelector('[data-ceremony-promote-action="act_1"]'));
  body.querySelector('[data-ceremony-action-text]').value = 'Schedule stakeholder demo';
  body.querySelector('[data-ceremony-action-owner]').value = 'usr_milo';
  body.querySelector('[data-ceremony-action-due]').value = '2026-02-24';
  body.querySelector('[data-ceremony-add-action]').click();
  await waitFor(() => actions.length === 6);
  assert.deepEqual(actions[5].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'addActionItem', text: 'Schedule stakeholder demo', ownerId: 'usr_milo', dueDate: '2026-02-24',
  });
  body.querySelector('[data-ceremony-promote-action="act_1"]').click();
  await waitFor(() => actions.length === 7);
  assert.deepEqual(actions[6].payload, {
    ceremonyId: 'sprint_planning', contextId: 'spr_1', sprintId: 'spr_1',
    action: 'promoteActionItem', actionItemId: 'act_1',
  });
});


test('Option B sidebar swaps context: TT route shows TT nav, plugin route shows app rail and project sidebar', async () => {
  renderShell({ path: '/tickets', title: 'Incidents', contentHtml: '' });
  let rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'app rail is present when plugins are enabled');
  assert.ok(rail.querySelector('.tt-app-rail-link.active[href="#/dashboard"]'));
  assert.ok(document.querySelector('#tt-sidebar .tt-nav-section'), 'Tiny Tickets sidebar entries are visible on TT routes');
  assert.equal(document.querySelector('#tt-sidebar .tt-project-tree'), null);
  assert.match(document.querySelector('.tt-topbar-context').textContent, /Tiny Tickets/);

  renderShell({ path: '/projects/prj_1/board', title: 'Board', contentHtml: '' });
  rail = document.querySelector('.tt-app-rail');
  assert.ok(rail.querySelector('.tt-app-rail-link.active[href="#/projects"]'));
  assert.equal(document.querySelector('#tt-sidebar .tt-nav-link'), null);
  assert.ok(document.querySelector('#tt-sidebar [data-plugin-sidebar-body]'));
  assert.match(document.querySelector('.tt-topbar-context').textContent, /Scope Crepe/);
  const newProject = document.querySelector('#tt-sidebar [data-plugin-primary-action="new-project"]');
  assert.ok(newProject, 'Scope Crepe sidebar has a primary New project action like Tiny Tickets New incident');
  assert.equal(newProject.getAttribute('href'), '#/projects?new=1');
  assert.match(newProject.textContent, /New project/);

  store.state.meta = { ...baseMeta(), projectPermissions: { canCreate: false, accessMap: { create: false } } };
  renderShell({ path: '/projects', title: 'Projects', contentHtml: '' });
  assert.equal(document.querySelector('#tt-sidebar [data-plugin-primary-action="new-project"]'), null, 'New project hidden when tenant-wide create permission is absent');
  store.state.meta = baseMeta();
});

test('Scope Crepe sidebar New project action opens the project modal via #/projects?new=1', async () => {
  let createdPayload = null;
  stubDataSource({
    getForm: async (name) => forms[name],
    listProjects: async () => ({ projects: [], total: 0, counts: {} }),
    createProject: async (payload) => { createdPayload = payload; return { id: 'prj_side', key: payload.key, name: payload.name }; },
  });
  await renderProjectsPage({ query: { new: '1' }, params: {}, isCurrent: () => true });
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(window.location.hash, '#/projects', 'query flag is cleared before opening the modal');
  assert.equal(modal.querySelector('select[name="type"]').value, 'scrum');
  modal.querySelector('input[name="name"]').value = 'Sidebar Launch';
  modal.querySelector('input[name="key"]').value = 'SIDE';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null);
  assert.equal(createdPayload.name, 'Sidebar Launch');
  assert.equal(createdPayload.key, 'SIDE');
  await waitFor(() => window.location.hash === '#/projects/prj_side');
});

test('ceremony records page renders read-only artifacts, filters, sidebar tree and export controls', async () => {
  const record = {
    id: 'cer_1', projectId: 'prj_1', ceremonyId: 'retrospective',
    ceremonyDescription: 'Reflect and improve.', status: 'completed', contextId: 'spr_1', sprintId: 'spr_1', sprintName: 'Sprint 1',
    facilitatorId: 'usr_demo', facilitatorName: 'Dana Demo', completedAt: '2026-02-10T16:30:00Z',
    summary: 'Agreed to start review prep earlier.',
    steps: [
      { id: 'data', label: 'Review data and items', kind: 'checklist', prompt: 'Review the sprint items.', notes: 'Reviewed items', vote: null, decision: '', checklist: [{ id: 'items_reviewed', label: 'Reviewed sprint items', checked: true, notes: 'All done' }], estimates: [], hasContent: true },
      { id: 'confidence', label: 'Confidence vote', kind: 'vote', prompt: 'How confident?', notes: '', vote: 4, decision: '', checklist: [], estimates: [], hasContent: true },
      { id: 'document', label: 'Document outcomes', kind: 'notes', prompt: 'Document notes', notes: '', vote: null, decision: '', checklist: [], estimates: [], hasContent: false },
    ],
    decisionLog: [
      { id: 'dec_1', type: 'decision', text: 'Prep review earlier', byName: 'Dana Demo' },
      { id: 'dec_2', type: 'item_refined', itemId: 'wi_1', reference: 'ATL-2', title: 'Refined story', storyPoints: 8, byName: 'Dana Demo' },
    ],
    actionItems: [
      { id: 'act_1', text: 'Book retro room', ownerId: 'usr_milo', ownerName: 'Milo Member', dueDate: '2026-02-20', status: 'promoted', workItemId: 'wi_2', reference: 'ATL-9' },
    ],
    refinedItems: [{ itemId: 'wi_1', reference: 'ATL-2', title: 'Refined story', storyPoints: 8 }],
  };
  const otherRecord = { ...record, id: 'cer_2', ceremonyId: 'sprint_planning', summary: 'Planned sprint 2.' };
  let printed = false;
  window.print = () => { printed = true; };
  const filters = [];
  stubDataSource({
    getCeremonyRecords: async (projectId, params) => {
      filters.push({ projectId, params });
      return {
        project: projectHeader(), records: [record, otherRecord], total: 2,
        sprints: [{ id: 'spr_1', name: 'Sprint 1', status: 'active' }],
        permissions: { canFacilitate: true },
      };
    },
  });
  await renderProjectCeremonyRecordsPage({ params: { id: 'prj_1' }, query: { recordId: 'cer_1' }, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-artifact-record="cer_1"]'));
  assert.match(body.textContent, /Retrospective/);
  assert.match(body.textContent, /Recorded artifact/);
  assert.match(body.textContent, /Agreed to start review prep earlier/);
  assert.match(body.textContent, /Reviewed sprint items/);
  assert.match(body.textContent, /All done/);
  assert.match(body.textContent, /Recorded score|Vote|4/);
  assert.match(body.textContent, /Reviewed items/);
  assert.match(body.textContent, /Prep review earlier/);
  assert.match(body.textContent, /Refined story/);
  assert.match(body.textContent, /Book retro room/);
  assert.ok(body.querySelector('a[href="#/work-items/wi_2"]'));
  assert.equal(body.querySelectorAll('.tt-record-item').length, 2);
  assert.ok(body.querySelector('.tt-record-item.active[data-record-id="cer_1"]'));
  assert.equal(body.querySelector('[data-artifact-step="document"]').classList.contains('is-empty'), true);
  const tree = document.querySelector('#tt-sidebar .tt-project-tree');
  assert.ok(tree);
  assert.ok(tree.querySelector('.tt-tree-link.active[href="#/projects/prj_1/ceremonies/records"]'));
  assert.ok(body.querySelector('[data-action="export-record-json"]'));
  assert.ok(body.querySelector('[data-action="export-record-md"]'));
  body.querySelector('[data-action="print-record"]').click();
  assert.equal(printed, true);

  const sprintSelect = body.querySelector('#records-sprint');
  sprintSelect.value = 'spr_1';
  sprintSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/projects/prj_1/ceremonies/records?sprintId=spr_1');
});


test('bad project URL renders a 404 page with hydrated Scope Crepe navigation and a main-app link', async () => {
  stubDataSource({
    getProject: async () => { const error = new Error('Project not found.'); error.status = 404; throw error; },
  });
  await renderProjectOverviewPage({ params: { id: 'prj_7eae2443e84xxxxx' }, path: '/projects/prj_7eae2443e84xxxxx', query: {}, isCurrent: () => true });
  assert.equal(document.querySelector('[data-page-title]').textContent, 'Project not found');
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Scope Crepe');
  const sidebar = document.querySelector('.tt-sidebar');
  assert.equal(sidebar.querySelector('[data-plugin-sidebar-loading]'), null, 'project navigation does not stay in loading limbo');
  assert.doesNotMatch(sidebar.textContent, /Loading project navigation/);
  assert.ok(sidebar.querySelector('a[href="#/projects"]'));
  const card = document.querySelector('[data-error-page]');
  assert.ok(card);
  assert.equal(card.dataset.errorCode, '404');
  assert.equal(card.querySelector('[data-error-main-app]').getAttribute('href'), '#/dashboard');
  assert.equal(card.querySelector('[data-error-back]').getAttribute('href'), '#/projects');
});


test('Scope Crepe pages and project access modal consume server access maps over legacy permissions and catalog role metadata', async () => {
  const strictAccess = { view: true, work: false, ceremony: false, manage: false, create: false, update: false, archive: false, restore: false, access_manage: false, preview: false };
  const strictProject = {
    ...projectHeader(), description: 'Restricted project.', leadName: 'Dana Demo',
    stats: { total: 1, done: 0, inProgress: 0, todo: 1, progress: 0, pointsTotal: 0, pointsDone: 0, activeSprint: null },
    forecast: { totalHours: 0, completedHours: 0, remainingHours: 0, forecastCost: 0, completedCost: 0, remainingCost: 0, hourlyRate: 75, currency: 'GBP', pointsToHours: 4, unestimatedItems: 0 },
    ceremonies: [], methodology: { planningTechniques: [], definitionOfDone: [] }, members: [], linkedIncidents: [], linkedProblems: [],
    recentCeremonyRecords: [], ceremonyRecordCount: 0, allowedStatuses: ['backlog', 'ready', 'in_progress', 'review', 'done'], phases: [],
    capabilities: { roadmap: true, sprints: true },
    permissions: { canManage: true, canWork: true, canCeremonies: true },
    access: strictAccess,
  };
  stubDataSource({
    getProject: async () => strictProject,
    getProjectForecastSeries: async () => { throw new Error('not needed'); },
  });
  await renderProjectOverviewPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const overviewBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => overviewBody.textContent.includes('Restricted project'));
  assert.equal(document.querySelector('[data-action="new-item"]'), null, 'project access work=false hides new work item despite legacy canWork=true');
  assert.equal(document.querySelector('[data-action="project-access"]'), null, 'project access access_manage=false hides access settings');
  assert.equal(document.querySelector('[data-action="edit-project"]'), null, 'project access update=false hides edit');
  assert.equal(document.querySelector('[data-action="archive-project"]'), null, 'project access archive=false hides archive');

  const archivedStrictProject = {
    ...strictProject, archived: true, status: 'archived',
    access: { ...strictAccess, restore: true },
  };
  stubDataSource({ getProject: async () => archivedStrictProject });
  await renderProjectOverviewPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const archivedBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => archivedBody.textContent.includes('Restricted project'));
  assert.ok(document.querySelector('[data-action="restore-project"]'), 'archived project restore access map keeps restore visible despite legacy canManage filtered state');
  assert.equal(document.querySelector('[data-action="edit-project"]'), null);
  assert.equal(document.querySelector('[data-action="new-item"]'), null);

  // Backlog, board and planning hide work controls from the server access map.
  const item = workRow();
  stubDataSource({
    getProjectBacklog: async () => ({ project: strictProject, epics: [], items: [item], permissions: { canWork: true }, access: strictAccess, capabilities: { workItemTypes: ['story'] } }),
  });
  await renderProjectBacklogPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const backlogBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => backlogBody.querySelector('[data-backlog-items]').textContent.includes('Customer sees request status'));
  assert.equal(document.querySelector('[data-action="new-item"]'), null, 'backlog access work=false hides new work item');
  assert.equal(document.querySelector('[data-edit-item]'), null, 'backlog access work=false hides edit buttons');

  stubDataSource({
    getProjectBoard: async () => ({
      project: { ...strictProject, type: 'kanban' }, activeSprint: null, capabilities: { sprints: false },
      total: 1, unboarded: 0, statuses: baseMeta().workItemStatuses, permissions: { canWork: true }, access: strictAccess,
      columns: [{ id: 'in_progress', label: 'In progress', description: '', color: 'primary', count: 1, wipLimit: null, overLimit: false, points: 5, items: [item] }],
    }),
  });
  await renderProjectBoardPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const boardEl = await waitFor(() => document.querySelector('[data-board]'));
  assert.equal(document.querySelector('[data-action="new-item"]'), null, 'board access work=false hides new work item');
  assert.equal(boardEl.querySelector('[data-move-item]'), null, 'board access work=false hides move controls');
  assert.equal(boardEl.querySelector('[data-edit-item-btn]'), null, 'board access work=false hides item edit controls');

  const backlogItem = workRow({ id: 'wi_b', reference: 'ATL-8', title: 'Backlog guarded item', sprintId: null, sprintName: null });
  stubDataSource({
    getPlanning: async () => ({
      project: strictProject, activeSprint: null, plannedSprints: [], completedSprints: [], backlog: [backlogItem],
      planningTechniques: [], definitionOfDone: [], sprintLengthDays: 10, totalBacklog: 1,
      permissions: { canCeremony: true, canWork: true }, access: strictAccess,
    }),
  });
  await renderProjectPlanningPage({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const planningBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => planningBody.textContent.includes('Backlog guarded item'));
  assert.equal(document.querySelector('[data-action="new-sprint"]'), null, 'planning access ceremony=false hides new sprint');
  assert.equal(document.querySelector('[data-push-item="wi_b"]').disabled, true, 'planning access work=false disables sprint assignment');

  // Standup and ceremony controls consume their object access maps.
  stubDataSource({
    getStandupBoard: async () => ({
      project: strictProject, date: '2026-04-15', checklist: [], own: null, currentNotes: null,
      session: { id: null, projectId: 'prj_1', date: '2026-04-15', speakingOrder: [], suggestedOrder: [], spokenUserIds: [], currentSpeakerId: null, timerSeconds: 120, status: 'planned', preparedCount: 0, team: [] },
      team: [], totalPrepared: 0, recent: [], permissions: { canPrepare: true, canModerate: true, canSetOrder: true },
      access: { read: true, prepare: false, moderate: false, set_order: false },
    }),
  });
  await renderProjectStandupPage({ params: { id: 'prj_1' }, query: { date: '2026-04-15' }, isCurrent: () => true });
  const standupBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => standupBody.querySelector('[data-standup-session]'));
  assert.equal(document.querySelector('[data-action="prepare-notes"]'), null, 'standup prepare=false hides prep notes despite legacy canPrepare=true');
  assert.equal(document.querySelector('[data-session-action="start"]'), null, 'standup moderate=false hides session controls');

  stubDataSource({
    getCeremonies: async () => ({
      project: strictProject, ceremonyId: 'sprint_planning',
      definition: { id: 'sprint_planning', label: 'Sprint planning', description: 'Facilitate', defaultMinutes: 90, steps: [{ id: 'goal', label: 'Goal', kind: 'discussion', prompt: 'Prompt', notesLabel: 'Goal' }] },
      definitions: [{ id: 'sprint_planning', label: 'Sprint planning', stepCount: 1, defaultMinutes: 90 }],
      contextId: 'spr_1', sprintId: 'spr_1',
      session: { id: 'cer_1', projectId: 'prj_1', ceremonyId: 'sprint_planning', contextId: 'spr_1', status: 'active', currentStepIndex: 0, stepStates: {}, decisionLog: [], actionItems: [], timerSeconds: 300 },
      items: [], users: [], sprints: [], recordCount: 0,
      permissions: { canFacilitate: true, canEdit: true, canRefineItems: true, canStartNew: true },
      access: { read: true, facilitate: false, edit: false, refine_items: false, start_new: false, manage: false },
    }),
  });
  await renderProjectCeremoniesPage({ params: { id: 'prj_1' }, query: { ceremonyId: 'sprint_planning', sprintId: 'spr_1' }, isCurrent: () => true });
  const ceremonyBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => ceremonyBody.querySelector('[data-ceremony-current-step="goal"]'));
  assert.equal(document.querySelector('[data-ceremony-save-step]'), null, 'ceremony edit=false hides save controls despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-ceremony-add-decision]'), null, 'ceremony edit=false hides decision entry');
  assert.equal(ceremonyBody.querySelector('[data-ceremony-step]').disabled, true, 'ceremony edit=false disables step navigation');

  stubDataSource({
    getSprintReview: async () => ({
      id: 'spr_1', projectId: 'prj_1', name: 'Sprint 1', goal: 'Guard controls', status: 'active', startDate: '2026-02-01', endDate: '2026-02-10', capacityPoints: 10,
      metrics: { itemCount: 0, doneCount: 0, committedPoints: 0, completedPoints: 0, completionPercent: 0, capacityPoints: 10 },
      items: [], checklist: [], checkedCount: 0, checklistTotal: 0, retrospectivePrompts: [], availableCarryoverSprints: [], ceremonyRecords: [],
      project: strictProject, permissions: { canManage: true }, access: { read: true, manage: false, complete: false, update: false },
    }),
    getSprintBurndown: async () => ({ range: {}, summary: {}, cost: {}, series: [], scopeChanges: [], historyMode: 'derived', insufficientHistory: true }),
  });
  await renderSprintReviewPage({ params: { id: 'spr_1' }, query: {}, isCurrent: () => true });
  const reviewBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => reviewBody.textContent.includes('Sprint 1'));
  assert.equal(document.querySelector('[data-action="complete-sprint"]'), null, 'sprint access manage=false hides completion despite legacy canManage=true');

  // PRINCE2 workspace controls consume the governance access map and row maps.
  const princeDecision = { id: 'p2dec_1', type: 'stage_gate', title: 'Policy gate', context: 'Gate', stage: 'Stage 1', status: 'pending', toleranceStatus: 'within', requestedBy: 'usr_demo', requestedByName: 'Dana Demo', requestedAt: '2026-02-01T09:00:00.000Z', events: [], access: { read: true, create: false, decide: false } };
  stubDataSource({
    getPrince2Governance: async () => ({
      project: { ...projectHeader({ governanceFramework: 'prince2' }), governanceFramework: 'prince2' }, framework: 'prince2',
      tailoring: { size: 'small', environment: 'standard', principles: {}, notes: 'Tailored' }, principles: [], roles: [], tolerances: [], escalations: [],
      products: [], registers: [], decisions: [princeDecision], events: [], processes: [],
      config: { principles: [], tailoringSizes: [], environments: [], roles: [], productTypes: [], productStatuses: [], registerTypes: [], registerStatuses: [], priorities: [], decisionTypes: [], tolerances: [], processes: [], defaultTailoring: {} },
      options: { users: [], workItems: [], sprints: [], products: [] },
      summary: { products: 0, productsByStatus: {}, registers: 0, registersByType: {}, pendingDecisions: 1, exceededTolerances: 0, warningTolerances: 0, highRisks: 0, openIssues: 0 },
      permissions: { canManage: true, canEdit: true, canDecide: true, assignedBoardRoles: [], isBoardMember: false },
      access: { read: true, manage: false, edit: false, decide: false },
    }),
  });
  await renderProjectPrince2Page({ params: { id: 'prj_1' }, query: {}, isCurrent: () => true });
  const princeBody = await waitFor(() => document.querySelector('[data-prince2-workspace]'));
  assert.equal(document.querySelector('[data-action="edit-prince2-settings"]'), null, 'PRINCE2 manage=false hides settings');
  assert.equal(document.querySelector('[data-action="new-prince2-product"]'), null, 'PRINCE2 edit=false hides new product');
  assert.equal(document.querySelector('[data-action="new-prince2-register"]'), null, 'PRINCE2 edit=false hides new register entry');
  assert.equal(document.querySelector('[data-action="new-prince2-decision"]'), null, 'PRINCE2 edit=false hides new decision');
  assert.equal(princeBody.querySelector('[data-action="decide-prince2"]'), null, 'PRINCE2 decision access decide=false hides board actions despite legacy canDecide=true');

  // Roadmap hides epic creation when the selected project denies work.
  const roadmapProject = { ...projectHeader(), permissions: { canWork: true }, access: { view: true, work: false } };
  stubDataSource({
    getRoadmap: async () => ({
      projects: [roadmapProject], availableProjects: [roadmapProject], epics: [], dependencies: [], range: { from: null, to: null }, total: 0,
      access: { read: true, create_epic: false },
    }),
  });
  await renderRoadmapPage({ params: {}, query: {}, path: '/roadmap', isCurrent: () => true });
  const roadmapBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => roadmapBody.textContent.includes('Atlas Replatform'));
  assert.equal(document.querySelector('[data-action="new-epic"]'), null, 'roadmap project access work=false hides new epic despite legacy canWork=true');

  // Project access modal honors payload access map and metadata role catalog.
  const modalProject = { id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', archived: false };
  let accessPayload = {
    project: modalProject,
    entries: [{ principalType: 'user', principalId: 'usr_milo', role: 'app:scope_crepe:project_member', effective: true }],
    directAssignments: [], effectivePreview: [], roleOptions: [{ value: 'app:scope_crepe:project_manager', label: 'Legacy label' }],
    users: [{ id: 'usr_milo', name: 'Milo Member', email: 'milo@example.test' }], groups: [],
    warnings: [], adminCoverage: { activeProjectManagers: 1 }, events: [],
    permissions: { canManage: true }, access: { read: true, manage: false },
  };
  stubDataSource({ getProjectAccess: async () => accessPayload });
  await openProjectAccessModal('prj_1');
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-project-access-entry="0"]'));
  assert.equal(modal.querySelector('[data-project-access-add]'), null, 'access preview manage=false hides add form despite legacy canManage=true');
  assert.equal(modal.querySelector('[data-project-access-remove]'), null, 'access preview manage=false hides remove controls');
  modal.querySelector('[data-bs-dismiss="modal"]').click();
  await waitFor(() => !document.querySelector('.modal.show'));
  document.querySelectorAll('.modal-backdrop').forEach((el) => el.remove());

  store.state.meta = { ...baseMeta(), projectRoles: [{ id: 'app:scope_crepe:project_manager', label: 'Catalog project manager', operations: ['manage'] }, { id: 'app:scope_crepe:project_member', label: 'Catalog project member', operations: ['view', 'work'] }] };
  accessPayload = {
    ...accessPayload, roleOptions: [], permissions: { canManage: false }, access: { read: true, manage: true },
  };
  await openProjectAccessModal('prj_1');
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-project-access-add]'));
  assert.ok(modal.querySelector('[data-project-access-remove]'), 'access preview manage=true shows remove controls');
  assert.deepEqual(Array.from(modal.querySelectorAll('[data-pa-role] option')).map((o) => [o.value, o.textContent.trim()]), [
    ['app:scope_crepe:project_manager', 'Catalog project manager'],
    ['app:scope_crepe:project_member', 'Catalog project member'],
  ]);
});
