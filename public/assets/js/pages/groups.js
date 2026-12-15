/**
 * Support group administration: routing targets and the unit of agent
 * visibility. Group membership itself is edited on the Users page.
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
    path: '/admin/groups',
    title: 'Support groups',
    subtitle: 'Routing targets and the teams that work incidents. Agents can see unassigned incidents routed to their groups.',
    actionsHtml: '<button type="button" class="btn btn-primary" data-action="add-group"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add group</button>',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
        <div>A rule routes incidents to a group, then the rule's assignment strategy picks an agent: round robin, least busy, or group queue. Add people to a group from <a href="#/admin/users" class="fw-semibold">Users &amp; roles</a>.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="groups-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="groups-title"><i class="bi bi-diagram-3" aria-hidden="true"></i>Groups in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Deactivating a group keeps historical incidents intact, but routing skips it and it cannot be chosen for new assignments.</p>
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
    host.innerHTML = '<table id="groups-table" aria-label="Support groups"></table>';
    initDataTable('#groups-table', {
      entityLabel: 'support groups',
      data: rows,
      pageSize: 10,
      searchPlaceholder: 'Search groups…',
      columns: [
        {
          field: 'name',
          title: 'Group',
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} <span class="tt-code-pill ms-1">${escapeHtml(row.code)}</span></span><span class="tt-cell-sub">${escapeHtml(row.description || 'No description')}</span>`,
        },
        {
          field: 'routingStrategyLabel',
          title: 'Default strategy',
          sortable: true,
          formatter: (value) => `<span class="tt-chip"><i class="bi bi-shuffle" aria-hidden="true"></i>${escapeHtml(value)}</span>`,
        },
        {
          field: 'memberSummary',
          title: 'Members',
          sortable: false,
          formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(row.memberNames || 'No members assigned')}</span>`,
        },
        {
          field: 'email',
          title: 'Shared mailbox',
          sortable: false,
          formatter: (value) => value ? `<span class="fw-normal">${escapeHtml(value)}</span>` : '<span class="text-body-secondary">—</span>',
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
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load support groups');
    }
  }

  const findGroup = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add support group',
        formName: 'group',
        values: { routingStrategy: 'round_robin', active: true },
        context: { isCreate: true },
        submitLabel: 'Create group',
        busyLabel: 'Creating group…',
        onSubmit: async (values) => {
          const payload = { ...values };
          if (payload.active === undefined) payload.active = true;
          return dataSource.createGroup(payload);
        },
      });
      if (created) {
        toast(`Support group “${created.name}” was created with code ${created.code}.`, { type: 'success', title: 'Group created' });
        await refreshContext();
        await loadGroups();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the group.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(group) {
    try {
      const updated = await openFormModal({
        title: `Edit ${group.name}`,
        formName: 'group',
        values: {
          name: group.name,
          code: group.code,
          routingStrategy: group.routingStrategy,
          email: group.email || '',
          description: group.description || '',
          active: Boolean(group.active),
        },
        context: { isCreate: false },
        submitLabel: 'Save group',
        busyLabel: 'Saving group…',
        onSubmit: async (values) => dataSource.updateGroup(group.id, values),
      });
      if (updated) {
        toast(`Support group “${updated.name}” was updated.`, { type: 'success', title: 'Group saved' });
        await refreshContext();
        await loadGroups();
      }
    } catch (error) {
      toast(error.message || 'Unable to update the group.', { type: 'danger', title: 'Save failed' });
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
      if (activate) await dataSource.updateGroup(group.id, { active: true });
      else await dataSource.deactivateGroup(group.id);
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
