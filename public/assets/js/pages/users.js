/**
 * User administration. Users, role assignments and support-group memberships
 * are stored in secrets.json by the backend; passwords are never returned.
 * Create/edit dialogs are rendered from config/forms/user.json.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal } from '../ui/modal.js';
import { toUserRow } from '../transformers/view-models.js';
import { escapeHtml, badge, avatar, confirmDialog, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderUsersPage(navCtx) {
  const shell = renderShell({
    path: '/admin/users',
    title: 'Users & roles',
    subtitle: 'Control who can sign in, what they can do and which support groups they belong to.',
    actionsHtml: '<button type="button" class="btn btn-primary" data-action="add-user"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Add user</button>',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
        <div>User records are kept in <code>secrets.json</code> with hashed passwords. A user can hold several roles at once (for example <strong>Support agent</strong> + <strong>Change agent</strong>); permissions are combined and enforced on every API request. Group membership decides which unassigned incidents an agent can see.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="users-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="users-title"><i class="bi bi-people" aria-hidden="true"></i>People in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Only master administrators can grant or revoke the master administrator role. Nobody can change their own role or deactivate themselves.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="users-table-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton mb-2" style="width:88%"></div><div class="tt-skeleton" style="width:72%"></div></div></div>
        </div>
      </section>`,
  });

  let rows = [];

  async function refreshContext() {
    try {
      const context = await dataSource.getContext();
      store.applyContext(context);
    } catch (error) {
      /* A failed context refresh should not block the users table. */
    }
  }

  function renderTable() {
    const host = shell.app.querySelector('#users-table-host');
    if (!host) return;
    host.innerHTML = '<table id="users-table" aria-label="Users"></table>';
    initDataTable('#users-table', {
      entityLabel: 'users',
      data: rows,
      pageSize: 10,
      searchPlaceholder: 'Search users…',
      columns: [
        {
          field: 'name',
          title: 'User',
          sortable: true,
          formatter: (value, row) => `<span class="tt-person">${avatar(row.name, 'accent')}<span class="min-w-0"><span class="tt-cell-main">${escapeHtml(row.name)}${row.id === store.state.user.id ? ' <span class="tt-chip ms-1">You</span>' : ''}</span><span class="tt-cell-sub">${escapeHtml(row.title || 'No job title')}</span></span></span>`,
        },
        {
          field: 'email',
          title: 'Email',
          sortable: true,
          formatter: (value) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span>`,
        },
        {
          field: 'roleLabel',
          title: 'Roles',
          sortable: true,
          formatter: (value, row) => {
            const roles = Array.isArray(row.roles) && row.roles.length ? row.roles : [row.role];
            const labels = Array.isArray(row.roleLabels) && row.roleLabels.length ? row.roleLabels : [row.roleLabel];
            return `<span class="d-inline-flex flex-wrap gap-1">${roles.map((roleId, index) => {
              const metaRole = store.role(roleId);
              return badge(labels[index] || roleId, metaRole?.color || (index === 0 ? row.roleColor : 'secondary'), 'bi-person-badge');
            }).join('')}</span>`;
          },
        },
        {
          field: 'groupNames',
          title: 'Support groups',
          sortable: false,
          formatter: (value, row) => {
            if (!row.groupNames || !row.groupNames.length) return '<span class="text-body-secondary">None</span>';
            const shown = row.groupNames.slice(0, 2).map((name) => `<span class="tt-chip me-1 mb-1">${escapeHtml(name)}</span>`).join('');
            const more = row.groupNames.length > 2 ? `<span class="tt-chip">+${row.groupNames.length - 2}</span>` : '';
            return shown + more;
          },
        },
        {
          field: 'active',
          title: 'Status',
          sortable: true,
          formatter: (value) => value ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-slash-circle'),
        },
        {
          field: 'lastLoginLabel',
          title: 'Last sign-in',
          sortable: false,
          formatter: (value) => `<span class="text-body-secondary">${escapeHtml(value)}</span>`,
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => {
            const self = row.id === store.state.user.id;
            return `<span class="tt-row-actions">
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-user" data-user-id="${escapeHtml(row.id)}" aria-label="Edit ${escapeHtml(row.name)}" title="Edit user"><i class="bi bi-pencil" aria-hidden="true"></i></button>
              ${self ? '' : row.active
                ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="deactivate-user" data-user-id="${escapeHtml(row.id)}" aria-label="Deactivate ${escapeHtml(row.name)}" title="Deactivate user"><i class="bi bi-person-slash" aria-hidden="true"></i></button>`
                : `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="activate-user" data-user-id="${escapeHtml(row.id)}" aria-label="Activate ${escapeHtml(row.name)}" title="Activate user"><i class="bi bi-person-check" aria-hidden="true"></i></button>`}
            </span>`;
          },
        },
      ],
    });
  }

  async function loadUsers() {
    try {
      const result = await dataSource.listUsers();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toUserRow);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load users');
    }
  }

  function findUser(id) {
    return rows.find((row) => row.id === id) || null;
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add user',
        formName: 'user',
        values: { roles: ['agent'], groupIds: [], active: true },
        context: { isCreate: true },
        submitLabel: 'Create user',
        busyLabel: 'Creating user…',
        onSubmit: async (values) => {
          const payload = { ...values, active: values.active === undefined ? true : values.active };
          return dataSource.createUser(payload);
        },
      });
      if (created) {
        toast(`${created.name} can now sign in as ${created.roleLabel}.`, { type: 'success', title: 'User created' });
        await refreshContext();
        await loadUsers();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the user.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(user) {
    try {
      const updated = await openFormModal({
        title: `Edit ${user.name}`,
        formName: 'user',
        values: {
          name: user.name,
          email: user.email,
          title: user.title || '',
          roles: Array.isArray(user.roles) && user.roles.length ? [...user.roles] : [user.role],
          groupIds: user.groupIds || [],
          active: Boolean(user.active),
          password: '',
          passwordConfirm: '',
        },
        context: { isCreate: false },
        submitLabel: 'Save user',
        busyLabel: 'Saving user…',
        onSubmit: async (values) => {
          const payload = { ...values };
          if (!payload.password) {
            delete payload.password;
            delete payload.passwordConfirm;
          } else {
            delete payload.passwordConfirm;
          }
          return dataSource.updateUser(user.id, payload);
        },
      });
      if (updated) {
        toast(`${updated.name} was updated.`, { type: 'success', title: 'User saved' });
        await refreshContext();
        await loadUsers();
      }
    } catch (error) {
      toast(error.message || 'Unable to update the user.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function toggleUser(user, activate) {
    if (!activate) {
      const confirmed = await confirmDialog({
        title: `Deactivate ${user.name}?`,
        message: 'They will no longer be able to sign in and routing will skip them. Their incident history and audit trail are kept.',
        confirmLabel: 'Deactivate user',
        variant: 'danger',
        iconName: 'bi-person-slash',
      });
      if (!confirmed) return;
    }
    try {
      if (activate) await dataSource.updateUser(user.id, { active: true });
      else await dataSource.deactivateUser(user.id);
      toast(activate ? `${user.name} can sign in again.` : `${user.name} was deactivated.`, { type: 'success', title: activate ? 'User activated' : 'User deactivated' });
      await refreshContext();
      await loadUsers();
    } catch (error) {
      toast(error.message || 'Unable to change the user.', { type: 'danger', title: 'Action failed' });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-user') {
      openCreate();
      return;
    }
    if (action === 'edit-user') {
      const user = findUser(button.dataset.userId);
      if (user) openEdit(user);
      return;
    }
    if (action === 'deactivate-user') {
      const user = findUser(button.dataset.userId);
      if (user) toggleUser(user, false);
      return;
    }
    if (action === 'activate-user') {
      const user = findUser(button.dataset.userId);
      if (user) toggleUser(user, true);
    }
  });

  await loadUsers();
}
