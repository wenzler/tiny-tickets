/**
 * Shared tasks/checklists and approval-chain panel embedded on parent detail
 * pages (incidents, changes, problems, service requests and PIRs). The panel is
 * rendered from the server access maps and refreshes in place after actions.
 */
import { serviceDeskDataSource as dataSource } from './tiny-tickets/data.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { t } from '../i18n/messages.js';
import { openModal, openFormModal } from './modal.js';
import { metaLabel } from './meta.js';

function taskStatusBadge(status) {
  const map = {
    todo: [t('ui.workflowPanel.statusTodo'), 'secondary', 'bi-circle'],
    in_progress: [t('domain.workItem.status.in_progress'), 'warning', 'bi-play-circle'],
    blocked: [t('ui.workflowPanel.statusBlocked'), 'danger', 'bi-slash-circle'],
    done: [t('domain.workItem.status.done'), 'success', 'bi-check2-circle'],
    cancelled: [t('domain.change.status.cancelled'), 'secondary', 'bi-x-circle'],
  };
  const [label, color, icon] = map[status] || [String(status || 'todo').replace(/_/g, ' '), 'secondary', 'bi-circle'];
  return badge(label, color, icon);
}

function approvalStatusBadge(status) {
  const map = {
    pending: [t('ui.workflowPanel.statusPending'), 'warning', 'bi-hourglass-split'],
    approved: [t('domain.drawer.workflow.approved'), 'success', 'bi-check2-circle'],
    rejected: [t('domain.change.status.rejected'), 'danger', 'bi-x-circle'],
    cancelled: [t('domain.change.status.cancelled'), 'secondary', 'bi-slash-circle'],
    expired: [t('domain.saleSail.contractStatus.expired'), 'dark', 'bi-clock-history'],
  };
  const [label, color, icon] = map[status] || [String(status || 'pending'), 'secondary', 'bi-circle'];
  return badge(label, color, icon);
}

function stepStatusBadge(status) {
  const map = {
    pending: [t('ui.workflowPanel.statusPending'), 'warning'],
    approved: [t('domain.drawer.workflow.approved'), 'success'],
    rejected: [t('domain.change.status.rejected'), 'danger'],
    skipped: [t('ui.workflowPanel.statusSkipped'), 'secondary'],
    expired: [t('domain.saleSail.contractStatus.expired'), 'dark'],
  };
  const [label, color] = map[status] || [String(status || 'pending'), 'secondary'];
  return badge(label, color, 'bi-circle');
}

function approvalModesLabel(mode) {
  return {
    single: t('ui.workflowPanel.modeSingle'),
    all: t('ui.workflowPanel.modeAll'),
    any: t('ui.workflowPanel.modeAny'),
    ordered: t('ui.workflowPanel.modeOrdered'),
  }[mode] || String(mode || '');
}

function usersList() {
  const drawerUsers = store.list('drawerUsers');
  if (drawerUsers.length) return drawerUsers;
  const assignable = store.list('assignableUsers');
  if (assignable.length) return assignable;
  return store.list('assetOwners');
}

function groupsList() {
  const drawerGroups = store.list('drawerGroups');
  return drawerGroups.length ? drawerGroups : store.list('groups');
}

function rolesList() {
  return store.list('roles').filter((r) => r && r.id && !['core:master_administrator', 'core:platform_administrator'].includes(r.id));
}

function principalOptions(type) {
  if (type === 'user') {
    return `<option value="">${escapeHtml(t('ui.workflowPanel.selectUser'))}</option>${usersList().map((u) => `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name || u.label || u.id)}${u.email ? ` (${escapeHtml(u.email)})` : ''}</option>`).join('')}`;
  }
  if (type === 'group') {
    return `<option value="">${escapeHtml(t('ui.workflowPanel.selectTeamGroup'))}</option>${groupsList().map((g) => `<option value="${escapeHtml(g.id)}">${escapeHtml(g.name || g.label || g.id)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('')}`;
  }
  return `<option value="">${escapeHtml(t('ui.workflowPanel.selectRole'))}</option>${rolesList().map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(r.label || r.id)}</option>`).join('')}`;
}

function stepRowHtml() {
  return `<div class="row g-2 align-items-end mb-2" data-wf-step-row>
    <div class="col-md-3"><label class="form-label small fw-semibold">${escapeHtml(t('ui.workflowPanel.approverType'))}</label>
      <select class="form-select form-select-sm" data-wf-step-type><option value="user">${escapeHtml(t('ui.workflowPanel.optionUser'))}</option><option value="role">${escapeHtml(t('ui.workflowPanel.optionRole'))}</option><option value="group">${escapeHtml(t('pages.groups.colName'))}</option></select>
    </div>
    <div class="col-md-7"><label class="form-label small fw-semibold">${escapeHtml(t('ui.workflowPanel.approver'))}</label><select class="form-select form-select-sm" data-wf-step-approver>${principalOptions('user')}</select></div>
    <div class="col-md-2"><button type="button" class="btn btn-sm btn-outline-danger w-100" data-wf-remove-step aria-label="${escapeHtml(t('ui.workflowPanel.removeStep'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
  </div>`;
}

function openRequestApprovalModal(parentType, parentId, onDone) {
  const modal = openModal({
    title: t('ui.workflowPanel.requestApproval'),
    size: 'modal-lg',
    scrollable: true,
    bodyHtml: `
      <div class="alert alert-danger small d-none" data-wf-modal-error role="alert"></div>
      <div class="row g-3 mb-3">
        <div class="col-md-6"><label class="form-label fw-semibold" for="wf-approval-chain">${escapeHtml(t('ui.workflowPanel.chainName'))}</label><input class="form-control" id="wf-approval-chain" maxlength="120" value="${escapeHtml(t('ui.workflowPanel.approvalChain'))}"></div>
        <div class="col-md-3"><label class="form-label fw-semibold" for="wf-approval-mode">${escapeHtml(t('ui.workflowPanel.mode'))}</label><select class="form-select" id="wf-approval-mode"><option value="single">${escapeHtml(t('ui.workflowPanel.modeSingle'))}</option><option value="all" selected>${escapeHtml(t('ui.workflowPanel.modeAll'))}</option><option value="any">${escapeHtml(t('ui.workflowPanel.modeAny'))}</option><option value="ordered">${escapeHtml(t('ui.workflowPanel.modeOrdered'))}</option></select></div>
        <div class="col-md-3"><label class="form-label fw-semibold" for="wf-approval-due">${escapeHtml(t('ui.workflowPanel.dueOptional'))}</label><input class="form-control" id="wf-approval-due" placeholder="YYYY-MM-DD"></div>
      </div>
      <div class="d-flex justify-content-between align-items-center mb-2"><span class="form-label fw-semibold mb-0">${escapeHtml(t('ui.workflowPanel.approvalSteps'))}</span><button type="button" class="btn btn-sm btn-outline-secondary" data-wf-add-step><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.workflowPanel.addStep'))}</button></div>
      <div data-wf-steps>${stepRowHtml()}</div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.problemDetail.actionCancel'))}</button><button type="button" class="btn btn-primary" data-wf-create-approval>${escapeHtml(t('ui.workflowPanel.requestApproval'))}</button>`,
  });
  const errorEl = modal.el.querySelector('[data-wf-modal-error]');
  modal.el.addEventListener('change', (event) => {
    if (!event.target.matches('[data-wf-step-type]')) return;
    const row = event.target.closest('[data-wf-step-row]');
    row.querySelector('[data-wf-step-approver]').innerHTML = principalOptions(event.target.value);
  });
  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-wf-add-step]')) {
      modal.el.querySelector('[data-wf-steps]').insertAdjacentHTML('beforeend', stepRowHtml());
      return;
    }
    const remove = event.target.closest('[data-wf-remove-step]');
    if (remove) {
      const rows = modal.el.querySelectorAll('[data-wf-step-row]');
      if (rows.length > 1) remove.closest('[data-wf-step-row]').remove();
      return;
    }
    const create = event.target.closest('[data-wf-create-approval]');
    if (!create) return;
    const steps = Array.from(modal.el.querySelectorAll('[data-wf-step-row]')).map((row) => ({
      approverType: row.querySelector('[data-wf-step-type]').value,
      approverId: row.querySelector('[data-wf-step-approver]').value,
    })).filter((s) => s.approverId);
    errorEl.classList.add('d-none');
    create.disabled = true;
    try {
      await dataSource.createApproval({
        parentType, parentId,
        chainName: modal.el.querySelector('#wf-approval-chain').value.trim(),
        mode: modal.el.querySelector('#wf-approval-mode').value,
        dueAt: modal.el.querySelector('#wf-approval-due').value.trim(),
        steps,
      });
      modal.hide();
      toast(t('ui.workflowPanel.approvalRequested'), { type: 'success', title: t('ui.workflowPanel.approvals') });
      await onDone();
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('ui.workflowPanel.unableRequestApproval');
      errorEl.classList.remove('d-none');
      create.disabled = false;
    }
  });
  modal.show();
}

function approverDisplayName(step) {
  if (step?.approverName) return step.approverName;
  if (step?.approverType === 'role') return metaLabel('roles', step.approverId, step.approverId || '');
  if (step?.approverType === 'group') return metaLabel('groups', step.approverId, step.approverId || '');
  return step?.approverId || '';
}

function openDecisionModal(approvalId, step, action, onDone) {
  const isDelegate = action === 'delegate';
  const isReject = action === 'reject';
  const title = action === 'approve'
    ? t('ui.workflowPanel.approveStep')
    : (isReject ? t('ui.workflowPanel.rejectApproval') : t('ui.workflowPanel.delegateStep'));
  const body = isDelegate
    ? `<label class="form-label fw-semibold" for="wf-decision-user">${escapeHtml(t('ui.workflowPanel.delegateTo'))}</label><select class="form-select mb-3" id="wf-decision-user"><option value="">${escapeHtml(t('ui.workflowPanel.selectUser'))}</option>${usersList().map((u) => `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name || u.label || u.id)}</option>`).join('')}</select><label class="form-label fw-semibold" for="wf-decision-note">${escapeHtml(t('ui.workflowPanel.noteOptional'))}</label><textarea class="form-control" id="wf-decision-note" rows="2" maxlength="1000"></textarea>`
    : `<p class="small text-body-secondary">${escapeHtml(t('ui.workflowPanel.stepPrefix'))} <strong>${escapeHtml(step.name || t('ui.workflowPanel.approvalFallback'))}</strong> - ${escapeHtml(approverDisplayName(step))}</p><label class="form-label fw-semibold" for="wf-decision-note">${escapeHtml(isReject ? t('ui.workflowPanel.reasonForRejection') : t('ui.workflowPanel.approvalNoteOptional'))}</label><textarea class="form-control" id="wf-decision-note" rows="3" maxlength="1000"${isReject ? ' required' : ''}></textarea>`;
  const modal = openModal({
    title,
    bodyHtml: `<div class="alert alert-danger small d-none" data-wf-modal-error role="alert"></div>${body}`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.problemDetail.actionCancel'))}</button><button type="button" class="btn ${isReject ? 'btn-danger' : 'btn-primary'}" data-wf-confirm-decision>${escapeHtml(title)}</button>`,
  });
  const errorEl = modal.el.querySelector('[data-wf-modal-error]');
  modal.el.querySelector('[data-wf-confirm-decision]').addEventListener('click', async () => {
    const note = modal.el.querySelector('#wf-decision-note').value.trim();
    if (isReject && note.length < 3) {
      errorEl.textContent = t('ui.workflowPanel.rejectReasonRequired');
      errorEl.classList.remove('d-none');
      return;
    }
    const payload = { action, note };
    if (isDelegate) {
      payload.userId = modal.el.querySelector('#wf-decision-user').value;
      if (!payload.userId) {
        errorEl.textContent = t('ui.workflowPanel.delegateUserRequired');
        errorEl.classList.remove('d-none');
        return;
      }
    }
    errorEl.classList.add('d-none');
    try {
      await dataSource.decideApproval(approvalId, payload);
      modal.hide();
      toast(t('ui.workflowPanel.decisionCompleted', { action: title }), { type: 'success', title: t('ui.workflowPanel.approvals') });
      await onDone();
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('ui.workflowPanel.unableRecordDecision');
      errorEl.classList.remove('d-none');
    }
  });
  modal.show();
}

function renderPanelHtml(parentType, parentId, taskData, approvalData) {
  const tasks = taskData?.tasks || [];
  const approvals = approvalData?.approvals || [];
  const canManageTasks = canOperation('task', 'manage', taskData, { capabilityFallback: 'app:tiny_tickets:tasks.manage' });
  const canRequest = canOperation('approval', 'request', approvalData, { capabilityFallback: 'app:tiny_tickets:approvals.request' });
  const taskRows = tasks.map((task) => {
    const checklist = Array.isArray(task.checklist) ? task.checklist : [];
    const completed = task.checklistDone || 0;
    const total = task.checklistTotal || checklist.length;
    const canCompleteTask = canOperation('task', 'complete', task);
    return `<div class="border-bottom py-3" data-wf-task-id="${escapeHtml(task.id)}" data-wf-task-status="${escapeHtml(task.status)}">
      <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <div>
          <div class="d-flex flex-wrap align-items-center gap-2">${taskStatusBadge(task.status)}<strong>${escapeHtml(task.title)}</strong></div>
          <div class="small text-body-secondary mt-1">${task.assigneeName ? escapeHtml(t('ui.workflowPanel.assigneeLine', { name: task.assigneeName })) : escapeHtml(t('pages.tickets.unassigned'))}${task.groupName ? ` - ${escapeHtml(t('ui.workflowPanel.groupLine', { name: task.groupName }))}` : ''}${task.dueAt ? ` - ${escapeHtml(t('ui.workflowPanel.dueLine', { date: task.dueAt }))}` : ''}${total ? ` - ${escapeHtml(t('ui.workflowPanel.checklistProgress', { completed: String(completed), total: String(total) }))}` : ''}</div>
          ${task.completedByName ? `<div class="small text-success mt-1"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('ui.workflowPanel.completedBy', { name: task.completedByName }))}${task.completedAt ? ` - ${escapeHtml(String(task.completedAt).slice(0, 16).replace('T', ' '))} UTC` : ''}</div>` : ''}
        </div>
        <div class="d-flex flex-wrap gap-1">
          ${canCompleteTask && task.status !== 'done' ? `<button type="button" class="btn btn-sm btn-outline-success" data-wf-action="complete-task" data-wf-task="${escapeHtml(task.id)}">${escapeHtml(t('ui.workflowPanel.complete'))}</button>` : ''}
          ${canManageTasks ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-wf-action="delete-task" data-wf-task="${escapeHtml(task.id)}" title="${escapeHtml(t('ui.workflowPanel.deleteTask'))}" aria-label="${escapeHtml(t('ui.workflowPanel.deleteTask'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}
        </div>
      </div>
      ${task.description ? `<div class="small mt-2">${escapeHtml(task.description)}</div>` : ''}
      ${checklist.length ? `<div class="mt-2">${checklist.map((item) => `<label class="form-check small d-flex align-items-start gap-2"><input class="form-check-input mt-1" type="checkbox" data-wf-check="1" data-wf-task="${escapeHtml(task.id)}" data-wf-check-id="${escapeHtml(item.id)}"${item.done ? ' checked' : ''}${canCompleteTask ? '' : ' disabled'}><span class="${item.done ? 'text-body-secondary text-decoration-line-through' : ''}">${escapeHtml(item.label)}</span></label>`).join('')}</div>` : ''}
    </div>`;
  }).join('');

  const approvalCards = approvals.map((approval) => {
    const canCancelApproval = canOperation('approval', 'cancel', approval);
    const steps = (approval.steps || []).map((step) => {
      const canDecideStep = canOperation('approval', 'decide', step);
      return `<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 py-2 border-bottom" data-wf-approval-step="${escapeHtml(step.id)}">
      <div>
        <div class="d-flex flex-wrap align-items-center gap-2"><span class="tt-chip">${escapeHtml(String(step.order))}</span><strong>${escapeHtml(step.name)}</strong>${stepStatusBadge(step.status)}</div>
        <div class="small text-body-secondary mt-1">${escapeHtml(t('ui.workflowPanel.approverLine', { name: approverDisplayName(step) }))} (${escapeHtml(step.approverType)})${step.decidedByName ? ` - ${escapeHtml(t('ui.workflowPanel.decidedBy', { name: step.decidedByName }))}` : ''}${step.selfApproved ? ` ${escapeHtml(t('ui.workflowPanel.selfApproved'))}` : ''}${step.decidedAt ? ` - ${escapeHtml(String(step.decidedAt).slice(0, 16).replace('T', ' '))} UTC` : ''}${step.decisionNote ? ` - ${escapeHtml(step.decisionNote)}` : ''}</div>
      </div>
      ${canDecideStep ? `<div class="d-flex flex-wrap gap-1">
        <button type="button" class="btn btn-sm btn-success" data-wf-action="decide" data-wf-decision="approve" data-wf-approval="${escapeHtml(approval.id)}" data-wf-step="${escapeHtml(step.id)}">${escapeHtml(t('ui.workflowPanel.approve'))}</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-wf-action="decide" data-wf-decision="reject" data-wf-approval="${escapeHtml(approval.id)}" data-wf-step="${escapeHtml(step.id)}">${escapeHtml(t('ui.workflowPanel.reject'))}</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-wf-action="decide" data-wf-decision="delegate" data-wf-approval="${escapeHtml(approval.id)}" data-wf-step="${escapeHtml(step.id)}">${escapeHtml(t('ui.workflowPanel.delegate'))}</button>
      </div>` : ''}
    </div>`;
    }).join('');
    return `<div class="border-bottom py-3" data-wf-approval-id="${escapeHtml(approval.id)}" data-wf-approval-status="${escapeHtml(approval.status)}">
      <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <div>
          <div class="d-flex flex-wrap align-items-center gap-2">${approvalStatusBadge(approval.status)}<strong>${escapeHtml(approval.chainName)}</strong><span class="tt-chip">${escapeHtml(approvalModesLabel(approval.mode))}</span></div>
          <div class="small text-body-secondary mt-1">${escapeHtml(t('ui.workflowPanel.requestedBy', { name: approval.requestedByName || t('pages.problemDetail.unknown') }))} - ${escapeHtml(String(approval.requestedAt || '').slice(0, 16).replace('T', ' '))} UTC${approval.dueAt ? ` - ${escapeHtml(t('ui.workflowPanel.dueDate', { date: approval.dueAt }))}` : ''} - ${escapeHtml(t('ui.workflowPanel.fourEyesPolicy'))}</div>
        </div>
        ${canCancelApproval ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-wf-action="cancel-approval" data-wf-approval="${escapeHtml(approval.id)}">${escapeHtml(t('ui.workflowPanel.cancelRequest'))}</button>` : ''}
      </div>
      <div class="mt-2">${steps}</div>
    </div>`;
  }).join('');

  return `<div class="tt-card-head">
      <div>
        <h2 class="tt-card-title"><i class="bi bi-check2-square" aria-hidden="true"></i>${escapeHtml(t('ui.workflowPanel.title'))}</h2>
        <p class="tt-card-subtitle">${escapeHtml(t('ui.workflowPanel.subtitle'))}</p>
      </div>
      <div class="d-flex flex-wrap gap-2">
        ${canManageTasks ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-wf-action="add-task"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.workflowPanel.addTask'))}</button>` : ''}
        ${canRequest ? `<button type="button" class="btn btn-sm btn-primary" data-wf-action="request-approval"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('ui.workflowPanel.requestApproval'))}</button>` : ''}
      </div>
    </div>
    <div class="tt-card-body pt-1">
      <h3 class="h6 fw-bold mb-2">${escapeHtml(t('ui.workflowPanel.tasks'))} <span class="tt-chip">${escapeHtml(String(tasks.length))}</span></h3>
      <div data-wf-tasks>${taskRows || `<div class="small text-body-secondary py-2">${escapeHtml(t('ui.workflowPanel.noTasks'))}</div>`}</div>
      <h3 class="h6 fw-bold mt-4 mb-2">${escapeHtml(t('ui.workflowPanel.approvals'))} <span class="tt-chip">${escapeHtml(String(approvals.length))}</span></h3>
      <div data-wf-approvals>${approvalCards || `<div class="small text-body-secondary py-2">${escapeHtml(t('ui.workflowPanel.noApprovals'))}</div>`}</div>
    </div>`;
}

/**
 * Append the shared workflow panel to a detail page content element.
 * Returns a reload function (or null when the user has no workflow permissions).
 */
export function appendWorkflowPanel(shell, { parentType, parentId, container = null }) {
  const meta = store.state.meta || {};
  const canViewTasks = meta.taskPermissions?.view ?? (hasCapability('app:tiny_tickets:tasks.view') || hasCapability('app:tiny_tickets:tasks.manage'));
  const canViewApprovals = meta.approvalPermissions?.view ?? (hasCapability('app:tiny_tickets:approvals.view') || hasCapability('app:tiny_tickets:approvals.request') || hasCapability('app:tiny_tickets:approvals.decide'));
  if (!parentType || !parentId || (!canViewTasks && !canViewApprovals)) return null;
  const section = document.createElement('section');
  section.className = 'tt-card mt-4 mb-4';
  section.setAttribute('data-workflow-panel', `${parentType}:${parentId}`);
  (container || shell.contentEl).appendChild(section);

  const reload = async () => {
    try {
      const [taskData, approvalData] = await Promise.all([
        canViewTasks ? dataSource.listTasks({ parentType, parentId }) : Promise.resolve(null),
        canViewApprovals ? dataSource.listApprovals({ parentType, parentId }) : Promise.resolve(null),
      ]);
      section.innerHTML = renderPanelHtml(parentType, parentId, taskData, approvalData);
    } catch (error) {
      section.innerHTML = `<div class="tt-card-body small text-body-secondary">${escapeHtml(t('ui.workflowPanel.unavailable'))}</div>`;
    }
  };

  section.addEventListener('change', async (event) => {
    const checkbox = event.target.closest('[data-wf-check]');
    if (!checkbox) return;
    const taskEl = checkbox.closest('[data-wf-task-id]');
    const taskId = checkbox.dataset.wfTask;
    const checkId = checkbox.dataset.wfCheckId;
    try {
      const esc = (value) => (window.CSS && typeof window.CSS.escape === 'function') ? window.CSS.escape(String(value)) : String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
      const list = section.querySelectorAll(`[data-wf-check][data-wf-task="${esc(taskId)}"]`);
      const checklist = Array.from(list).map((el) => ({
        id: el.dataset.wfCheckId,
        label: el.closest('label')?.textContent.trim() || '',
        done: el.checked,
      }));
      const data = await dataSource.listTasks({ parentType, parentId });
      const current = (data.tasks || []).find((t) => t.id === taskId);
      await dataSource.updateTask(taskId, {
        checklist: (current?.checklist || []).map((item) => ({
          id: item.id, label: item.label, done: item.id === checkId ? checkbox.checked : Boolean(item.done),
        })),
      });
      await reload();
    } catch (error) {
      checkbox.checked = !checkbox.checked;
      toast(error?.message || t('ui.workflowPanel.unableUpdateChecklist'), { type: 'danger' });
    }
  });

  section.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-wf-action]');
    if (!button) return;
    const action = button.dataset.wfAction;
    if (action === 'add-task') {
      try {
        await openFormModal({
          title: t('ui.workflowPanel.addTask'),
          formName: 'task',
          values: { status: 'todo' },
          submitLabel: t('ui.workflowPanel.addTask'),
          onSubmit: (values) => dataSource.createTask({ ...values, parentType, parentId }),
        });
        toast(t('ui.workflowPanel.taskAdded'), { type: 'success' });
        await reload();
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('ui.workflowPanel.unableAddTask'), { type: 'danger' });
      }
      return;
    }
    if (action === 'complete-task') {
      try {
        await dataSource.completeTask(button.dataset.wfTask);
        toast(t('ui.workflowPanel.taskCompleted'), { type: 'success' });
        await reload();
      } catch (error) { toast(error?.message || t('ui.workflowPanel.unableCompleteTask'), { type: 'danger' }); }
      return;
    }
    if (action === 'delete-task') {
      if (!window.confirm(t('ui.workflowPanel.deleteTaskConfirm'))) return;
      try {
        await dataSource.deleteTask(button.dataset.wfTask);
        toast(t('ui.workflowPanel.taskDeleted'), { type: 'success' });
        await reload();
      } catch (error) { toast(error?.message || t('ui.workflowPanel.unableDeleteTask'), { type: 'danger' }); }
      return;
    }
    if (action === 'request-approval') {
      openRequestApprovalModal(parentType, parentId, reload);
      return;
    }
    if (action === 'cancel-approval') {
      if (!window.confirm(t('ui.workflowPanel.cancelApprovalConfirm'))) return;
      try {
        await dataSource.cancelApproval(button.dataset.wfApproval, {});
        toast(t('ui.workflowPanel.approvalCancelled'), { type: 'success' });
        await reload();
      } catch (error) { toast(error?.message || t('ui.workflowPanel.unableCancelApproval'), { type: 'danger' }); }
      return;
    }
    if (action === 'decide') {
      const approvalEl = button.closest('[data-wf-approval-id]');
      const stepId = button.dataset.wfStep;
      const approvalId = button.dataset.wfApproval;
            try {
        const data = await dataSource.listApprovals({ parentType, parentId });
        const approval = (data.approvals || []).find((a) => a.id === approvalId);
        const step = (approval?.steps || []).find((s) => s.id === stepId) || { id: stepId, name: t('ui.workflowPanel.approvalFallback') };
        openDecisionModal(approvalId, step, button.dataset.wfDecision, reload);
      } catch (error) { toast(error?.message || t('ui.workflowPanel.unableOpenDecision'), { type: 'danger' }); }
    }
  });

  reload();
  return reload;
}
