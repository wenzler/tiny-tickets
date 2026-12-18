/**
 * Shared kernel teams / groups administration: identity, membership unit and
 * application ACL/scope principal. Tiny Tickets support-queue behaviour lives
 * in the Tiny Tickets app (Support queues).
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal } from '../ui/modal.js';
import { toGroupRow } from '../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderGroupsPage(navCtx) {
  const shell = renderShell({
    path: '/data/groups',
    title: 'Teams & groups',
    subtitle: 'Shared team/group identity used for membership, scoped permissions and application ACLs.',
    actionsHtml: '<button type="button" class="btn btn-primary" data-action="add-group"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add team</button>',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
        <div>Teams/groups are shared identity records used for membership, scoped role assignments and application ACLs (for example Doc Drawer group access). Add people on <a href="#/admin/users" class="fw-semibold">Users &amp; roles</a>. Tiny Tickets routing strategies, support-queue mail bindings and inbound policy are configured inside the Tiny Tickets app under <a href="#/data/support-queues" class="fw-semibold">Support queues</a> when it is enabled.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="groups-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="groups-title"><i class="bi bi-diagram-3" aria-hidden="true"></i>Teams &amp; groups in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Deactivating a team keeps historical records and ACL references intact, but it cannot be chosen for new scopes, ACLs or support queues.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="groups-table-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton mb-2" style="width:88%"></div><div class="tt-skeleton" style="width:72%"></div></div></div>
        </div>
      </section>`,
  });

  let rows = [];

  async function refreshContext() {
    try {
      const context = await dataSource.getContext();
      store.applyContext(context);
    } catch (error) {
      /* keep the current table usable */
    }
  }

  function renderTable() {
    const host = shell.app.querySelector('#groups-table-host');
    if (!host) return;
    host.innerHTML = '<table id="groups-table" aria-label="Teams and groups"></table>';
    initDataTable('#groups-table', {
      entityLabel: 'teams and groups',
      data: rows,
      pageSize: 10,
      searchPlaceholder: 'Search groups…',
      columns: [
        {
          field: 'name',
          title: 'Team / group',
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} <span class="tt-code-pill ms-1">${escapeHtml(row.code)}</span></span><span class="tt-cell-sub">${escapeHtml(row.description || 'No description')}</span>`,
        },
        {
          field: 'memberSummary',
          title: 'Members',
          sortable: false,
          formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(row.memberNames || 'No members assigned')}</span>`,
        },
        {
          field: 'active',
          title: 'Status',
          sortable: true,
          formatter: (value) => value ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-slash-circle'),
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => `<span class="tt-row-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-group" data-group-id="${escapeHtml(row.id)}" aria-label="Edit ${escapeHtml(row.name)}" title="Edit group"><i class="bi bi-pencil" aria-hidden="true"></i></button>
            ${row.active
              ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="deactivate-group" data-group-id="${escapeHtml(row.id)}" aria-label="Deactivate ${escapeHtml(row.name)}" title="Deactivate group"><i class="bi bi-slash-circle" aria-hidden="true"></i></button>`
              : `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="activate-group" data-group-id="${escapeHtml(row.id)}" aria-label="Activate ${escapeHtml(row.name)}" title="Activate group"><i class="bi bi-check-circle" aria-hidden="true"></i></button>`}
          </span>`,
        },
      ],
    });
  }

  async function loadGroups() {
    try {
      const result = await dataSource.listGroups();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toGroupRow);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load teams and groups');
    }
  }

  const findGroup = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add team / group',
        formName: 'team',
        values: { active: true },
        context: { isCreate: true },
        submitLabel: 'Create team',
        busyLabel: 'Creating team…',
        onSubmit: async (values) => {
          const payload = { ...values };
          if (payload.active === undefined) payload.active = true;
          return dataSource.createGroup(payload);
        },
      });
      if (created) {
        if (created.pending) { toast('Team change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Team “${created.name}” was created with code ${created.code}.`, { type: 'success', title: 'Team created' }); await refreshContext(); await loadGroups(); }
      }
    } catch (error) {
      toast(error.message || 'Unable to create the team.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(group) {
    try {
      const updated = await openFormModal({
        title: `Edit ${group.name}`,
        formName: 'team',
        values: {
          name: group.name,
          code: group.code,
          description: group.description || '',
          active: Boolean(group.active),
        },
        context: { isCreate: false },
        submitLabel: 'Save team',
        busyLabel: 'Saving team…',
        onSubmit: async (values) => dataSource.updateGroup(group.id, values),
      });
      if (updated) {
        if (updated.pending) { toast('Team change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Team “${updated.name}” was updated.`, { type: 'success', title: 'Team saved' }); await refreshContext(); await loadGroups(); }
      }
    } catch (error) {
      toast(error.message || 'Unable to update the team.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function toggleGroup(group, activate) {
    if (!activate) {
      const confirmed = await confirmDialog({
        title: `Deactivate ${group.name}?`,
        message: 'Routing rules targeting this group will be skipped and it can no longer be selected for new assignments. Existing incidents keep their group and timeline.',
        confirmLabel: 'Deactivate group',
        variant: 'danger',
        iconName: 'bi-slash-circle',
      });
      if (!confirmed) return;
    }
    try {
      const result = activate ? await dataSource.updateGroup(group.id, { active: true }) : await dataSource.deactivateGroup(group.id);
      if (result?.pending) { toast('Team status change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); return; }
      toast(activate ? `“${group.name}” is active again.` : `“${group.name}” was deactivated.`, { type: 'success', title: activate ? 'Group activated' : 'Group deactivated' });
      await refreshContext();
      await loadGroups();
    } catch (error) {
      toast(error.message || 'Unable to change the group.', { type: 'danger', title: 'Action failed' });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-group') {
      openCreate();
    } else if (action === 'edit-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) openEdit(group);
    } else if (action === 'deactivate-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) toggleGroup(group, false);
    } else if (action === 'activate-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) toggleGroup(group, true);
    }
  });

  await loadGroups();
}
