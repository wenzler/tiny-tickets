import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { appendWorkflowPanel } = await import('../../public/assets/js/ui/workflow-panel.js');
const { HttpDataSource } = await import('../../public/assets/js/data/data-source.js');
const { tinyTicketsDataSource } = await import('../../public/assets/js/ui/tiny-tickets/data.js');

const taskForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/task.json', import.meta.url), 'utf8'));
const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function taskPayload(overrides = {}) {
  return {
    id: 'tsk_1', parentType: 'ticket', parentId: 'tkt_1', title: 'Verify onboarding checklist',
    description: 'Checklist for verification', status: 'todo', assigneeId: 'usr_demo', assigneeName: 'Dana Demo',
    groupId: null, groupName: null, dueAt: '2026-12-31', completedAt: null, completedById: null, completedByName: null,
    checklist: [
      { id: 'chk_1', label: 'Collect details', done: true },
      { id: 'chk_2', label: 'Confirm access', done: false },
    ],
    checklistTotal: 2, checklistDone: 1,
    events: [{ id: 'evt_1', type: 'task_created', message: 'Task created.' }],
    permissions: { canManage: true, canComplete: true },
    access: { read: true, manage: true, update: true, complete: true },
    ...overrides,
  };
}

function approvalPayload(overrides = {}) {
  return {
    id: 'apr_1', parentType: 'ticket', parentId: 'tkt_1', chainName: 'Incident approval chain', mode: 'single',
    status: 'pending', title: 'INC-000001 - Incident approval chain', requestedById: 'usr_requester',
    requestedByName: 'Rita Requester', requestedAt: '2026-02-10T10:00:00Z', dueAt: '2026-12-31',
    preventSelfApproval: true, allowSelfApproval: false,
    steps: [{
      id: 'ast_1', name: 'Manager approval', order: 1, approverType: 'role', approverId: 'app:tiny_tickets:incident_manager',
      approverLabel: 'Incident Manager', status: 'pending', canDecide: true, statusLabel: 'Pending', access: { read: true, decide: true },
      decidedById: null, decidedByName: null, decidedAt: null, decisionNote: '',
    }],
    events: [], permissions: { canDecide: true, canCancel: true, isRequester: false },
    access: { read: true, request: true, cancel: true, decide: true },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = {
    taskPermissions: { view: true, manage: true },
    approvalPermissions: { view: true, request: true, decide: true, manage: true },
    taskStatuses: [{ id: 'todo', label: 'To do' }, { id: 'in_progress', label: 'In progress' }, { id: 'blocked', label: 'Blocked' }, { id: 'done', label: 'Done' }, { id: 'cancelled', label: 'Cancelled' }],
    approvalModes: [{ id: 'single', label: 'Single' }, { id: 'all', label: 'All' }, { id: 'any', label: 'Any' }, { id: 'ordered', label: 'Ordered' }],
    assignableUsers: [{ id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test' }, { id: 'usr_maya', name: 'Maya Chen', email: 'maya@example.test' }],
    drawerUsers: [{ id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test' }, { id: 'usr_maya', name: 'Maya Chen', email: 'maya@example.test' }],
    groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK' }],
    drawerGroups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK' }],
    roles: [{ id: 'app:tiny_tickets:incident_manager', label: 'Incident Manager' }, { id: 'app:tiny_tickets:change_manager', label: 'Change Manager' }],
  };
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('workflow panel renders tasks/checklists and completes a task with an audited update', async () => {
  let tasks = [taskPayload()];
  const updates = [];
  stubDataSource({
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_1', reference: 'INC-000001', title: 'Test' }, tasks, total: tasks.length, permissions: { canManage: true } }),
    completeTask: async (id) => {
      updates.push({ id });
      tasks = [taskPayload({ status: 'done', checklistDone: 2, completedAt: '2026-02-10T11:00:00Z', completedByName: 'Dana Demo', permissions: { canManage: true, canComplete: true } })];
      return { task: tasks[0] };
    },
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_1' }, approvals: [], total: 0, permissions: { canRequest: true, canManage: true } }),
  });
  const shell = { contentEl: document.createElement('div') };
  document.body.appendChild(shell.contentEl);
  appendWorkflowPanel(shell, { parentType: 'ticket', parentId: 'tkt_1' });
  const panel = await waitFor(() => shell.contentEl.querySelector('[data-workflow-panel]'));
  await waitFor(() => panel.querySelector('[data-wf-task-id]'));
  assert.match(panel.textContent, /Verify onboarding checklist/);
  assert.match(panel.textContent, /Checklist 1\/2/);
  assert.equal(panel.querySelectorAll('[data-wf-check]').length, 2);
  const complete = panel.querySelector('[data-wf-action="complete-task"]');
  assert.ok(complete);
  complete.click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { id: 'tsk_1' });
  await waitFor(() => panel.querySelector('[data-wf-task-status="done"]'));
  assert.match(panel.textContent, /Completed by Dana Demo/);
});

test('workflow panel opens task creation modal and submits parent context', async () => {
  const created = [];
  stubDataSource({
    getForm: async (name) => {
      assert.equal(name, 'task');
      return taskForm;
    },
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_1' }, tasks: [], total: 0, permissions: { canManage: true } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_1' }, approvals: [], total: 0, permissions: { canRequest: true } }),
    createTask: async (payload) => { created.push(payload); return { task: taskPayload({ title: payload.title }) }; },
  });
  const shell = { contentEl: document.createElement('div') };
  document.body.appendChild(shell.contentEl);
  appendWorkflowPanel(shell, { parentType: 'ticket', parentId: 'tkt_1' });
  const panel = await waitFor(() => shell.contentEl.querySelector('[data-workflow-panel]'));
  await waitFor(() => panel.querySelector('[data-wf-action="add-task"]'));
  panel.querySelector('[data-wf-action="add-task"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const titleInput = modal.querySelector('input[name="title"]');
  assert.ok(titleInput, 'task form title input');
  titleInput.value = 'New verification task';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].title, 'New verification task');
  assert.equal(created[0].parentType, 'ticket');
  assert.equal(created[0].parentId, 'tkt_1');
});

test('workflow panel approval modal approves a pending step and requests approval with steps', async () => {
  const decisions = [];
  const requests = [];
  let approvals = [approvalPayload()];
  stubDataSource({
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_1' }, tasks: [], total: 0, permissions: { canManage: true } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_1' }, approvals, total: approvals.length, permissions: { canRequest: true, canManage: true } }),
    decideApproval: async (id, payload) => {
      decisions.push({ id, payload });
      approvals = [approvalPayload({ status: 'approved', steps: [{ ...approvalPayload().steps[0], status: 'approved', canDecide: false, decidedByName: 'Dana Demo', decisionNote: payload.note, selfApproved: true }] })];
      return { approval: approvals[0] };
    },
    createApproval: async (payload) => { requests.push(payload); return { approval: approvalPayload({ chainName: payload.chainName }) }; },
  });
  const shell = { contentEl: document.createElement('div') };
  document.body.appendChild(shell.contentEl);
  appendWorkflowPanel(shell, { parentType: 'ticket', parentId: 'tkt_1' });
  const panel = await waitFor(() => shell.contentEl.querySelector('[data-workflow-panel]'));
  await waitFor(() => panel.querySelector('[data-wf-approval-id]'));
  assert.match(panel.textContent, /Incident approval chain/);
  assert.match(panel.textContent, /Four-eyes policy/);
  panel.querySelector('[data-wf-action="decide"][data-wf-decision="approve"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Approve revision|Approve step/);
  modal.querySelector('#wf-decision-note').value = 'Approved in test';
  modal.querySelector('[data-wf-confirm-decision]').click();
  await waitFor(() => decisions.length === 1);
  assert.deepEqual(decisions[0], { id: 'apr_1', payload: { action: 'approve', note: 'Approved in test' } });
  await waitFor(() => panel.querySelector('[data-wf-approval-status="approved"]'));
  assert.match(panel.textContent, /self-approved - sole approver/);

  // Request approval modal collects step principal and mode.
  panel.querySelector('[data-wf-action="request-approval"]').click();
  const requestModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(requestModal.textContent, /Approval steps/);
  const mode = requestModal.querySelector('#wf-approval-mode');
  mode.value = 'ordered';
  const type = requestModal.querySelector('[data-wf-step-type]');
  assert.ok(type);
  // Add second step and select a user principal on the first step.
  requestModal.querySelector('[data-wf-add-step]').click();
  const rows = requestModal.querySelectorAll('[data-wf-step-row]');
  assert.equal(rows.length, 2);
  rows[0].querySelector('[data-wf-step-approver]').value = 'usr_maya';
  rows[1].querySelector('[data-wf-step-approver]').value = 'usr_demo';
  requestModal.querySelector('#wf-approval-chain').value = 'Ordered verification chain';
  requestModal.querySelector('[data-wf-create-approval]').click();
  await waitFor(() => requests.length === 1);
  assert.equal(requests[0].parentType, 'ticket');
  assert.equal(requests[0].parentId, 'tkt_1');
  assert.equal(requests[0].chainName, 'Ordered verification chain');
  assert.equal(requests[0].mode, 'ordered');
  assert.equal('allowSelfApproval' in requests[0], false, 'requesters cannot opt out of the approval policy');
  assert.deepEqual(requests[0].steps, [
    { approverType: 'user', approverId: 'usr_maya' },
    { approverType: 'user', approverId: 'usr_demo' },
  ]);
});


test('task and approval list queries pass parent filters as top-level query parameters', async () => {
  const calls = [];
  const original = dataSource.callAppMethod;
  dataSource.callAppMethod = async (options = {}) => { calls.push([options.path, options.query]); return { data: {} }; };
  try {
    await tinyTicketsDataSource.listTasks({ parentType: 'ticket', parentId: 'tkt_7fb941f6d69e828a' });
    await tinyTicketsDataSource.listApprovals({ parentType: 'ticket', parentId: 'tkt_7fb941f6d69e828a' });
  } finally {
    dataSource.callAppMethod = original;
  }
  assert.deepEqual(calls, [
    ['/api/tasks', { parentType: 'ticket', parentId: 'tkt_7fb941f6d69e828a' }],
    ['/api/approvals', { parentType: 'ticket', parentId: 'tkt_7fb941f6d69e828a' }],
  ]);
});
