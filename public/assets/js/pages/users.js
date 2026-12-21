/**
 * User administration. Users, role assignments and support-group memberships
 * are stored in secrets.json by the backend; passwords are never returned.
 * Create/edit dialogs are rendered from config/forms/user.json.
 */
import { dataSource } from '../data/index.js';
import { renderTableSkeleton } from '../ui/components.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { toUserRow } from '../transformers/view-models.js';
import { escapeHtml, badge, avatar, confirmDialog, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { metaLabel, metaColor, API_TOKEN_TYPE_LABELS, apiTokenTypeLabel } from '../ui/meta.js';

function scopeLabel(assignment) {
  const type = assignment?.scopeType || 'tenant';
  const scopeId = assignment?.scopeId ?? '';
  if (type === 'global') return 'Global (above tenants)';
  if (type === 'tenant') return 'Tenant';
  if (type === 'queue') return metaLabel('groups', scopeId, 'Support queue');
  if (type === 'ci') return scopeId || 'Configuration item';
  if (type === 'project') return `Project ${scopeId}`;
  if (type === 'drawer') return `Drawer ${scopeId}`;
  return type;
}

export async function renderUsersPage(navCtx) {
  const isMaster = store.isMasterAdmin();
  const directory = store.state.meta?.tenantDirectory || { configured: false, enabled: false, authSource: 'local' };
  const isLdapTenant = Boolean(directory.configured);
  const localAllowed = !isLdapTenant || isMaster;
  const localButtonLabel = isLdapTenant ? 'Add local master admin' : 'Add local user';
  const actions = [];
  if (localAllowed) actions.push(`<button type="button" class="btn btn-primary" data-action="add-user"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${localButtonLabel}</button>`);
  if (directory.configured) actions.push('<button type="button" class="btn btn-outline-secondary" data-action="add-directory-user"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>Add from directory</button>');
  const shell = renderShell({
    path: '/admin/users',
    title: 'Users & roles',
    subtitle: 'Control who can sign in, service accounts, scoped roles and API access.',
    actionsHtml: actions.join(' '),
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
        <div>${isLdapTenant
          ? 'This tenant uses <strong>LDAP / Active Directory</strong>: all non-master accounts — people and service accounts — must be provisioned from the directory; only <strong>Master Administrators</strong> remain local break-glass accounts. '
          : 'This tenant uses <strong>local accounts</strong> stored in <code>secrets.json</code> with hashed passwords. '}
          Users can hold multiple roles with scopes — <strong>tenant</strong>, <strong>support queue</strong> or <strong>CI</strong>. <strong>Service accounts</strong> are API-key-only principals with no interactive login. Master administrators alone grant Tenant Administrator / Master Administrator roles and configure directories. API tokens are shown once and stored hashed.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="users-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="users-title"><i class="bi bi-people" aria-hidden="true"></i>People in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Only master administrators can grant or revoke the master administrator role. Nobody can change their own role or deactivate themselves.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="users-table-host">${renderTableSkeleton()}</div>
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
          formatter: (value, row) => `<span class="tt-person">${avatar(row.name, 'accent')}<span class="min-w-0"><span class="tt-cell-main">${escapeHtml(row.name)}${row.id === store.state.user.id ? ' <span class="tt-chip ms-1">You</span>' : ''}${row.accountType === 'service' ? ' <span class="tt-chip ms-1"><i class="bi bi-robot" aria-hidden="true"></i>Service</span>' : ''}${row.apiOnly ? ' <span class="tt-chip ms-1"><i class="bi bi-key" aria-hidden="true"></i>API only</span>' : ''}</span><span class="tt-cell-sub">${escapeHtml(row.title || (row.accountType === 'service' ? 'API client · no interactive login' : 'No job title'))}</span></span></span>`,
        },
        {
          field: 'email',
          title: 'Email',
          sortable: true,
          formatter: (value) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span>`,
        },
        {
          field: 'role',
          title: 'Roles',
          sortable: false,
          formatter: (value, row) => {
            const assignments = Array.isArray(row.assignments) ? row.assignments : [];
            const roles = Array.isArray(row.roles) && row.roles.length ? row.roles : [row.role];
            const scoped = assignments.filter((a) => a.scopeType !== 'tenant');
            const badges = roles.map((roleId, index) => {
              const roleLabel = metaLabel('roles', roleId, roleId);
              const roleScopes = scoped.filter((a) => a.role === roleId).map(scopeLabel);
              const title = roleScopes.length ? `Scoped: ${roleScopes.join(', ')}` : 'Tenant-wide';
              return `<span title="${escapeHtml(title)}">${badge(roleLabel, metaColor('roles', roleId, index === 0 ? 'secondary' : 'secondary'), 'bi-person-badge')}</span>`;
            }).join('');
            return `<span class="d-inline-flex flex-wrap gap-1">${badges}</span>${scoped.length ? `<span class="tt-cell-sub">${escapeHtml(scoped.map((a) => `${metaLabel('roles', a.role, a.role)}: ${scopeLabel(a)}`).join(' · '))}</span>` : ''}`;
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
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="user-tokens" data-user-id="${escapeHtml(row.id)}" aria-label="API tokens for ${escapeHtml(row.name)}" title="API tokens"><i class="bi bi-key" aria-hidden="true"></i></button>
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

  function combineAssignments(values) {
    const combined = [];
    const seen = new Set();
    const push = (role, scopeType, scopeId) => {
      if (!role) return;
      const normalized = { role, scopeType: scopeType || 'tenant', scopeId: scopeType === 'tenant' || !scopeId ? null : scopeId };
      const key = `${normalized.role}|${normalized.scopeType}|${normalized.scopeId || ''}`;
      if (!seen.has(key)) {
        seen.add(key);
        combined.push(normalized);
      }
    };
    (Array.isArray(values.roles) ? values.roles : []).forEach((role) => push(role, 'tenant', null));
    (Array.isArray(values.assignments) ? values.assignments : []).forEach((a) => {
      if (a && a.role) push(a.role, a.scopeType || 'tenant', a.scopeId || null);
    });
    return combined;
  }

  function prepareUserPayload(values) {
    const payload = { ...values };
    payload.assignments = combineAssignments(values);
    delete payload.roles;
    delete payload.role;
    if (!payload.password) {
      delete payload.password;
      delete payload.passwordConfirm;
    } else {
      delete payload.passwordConfirm;
    }
    return payload;
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add local user',
        formName: 'user',
        values: { accountType: 'person', apiOnly: false, roles: ['app:tiny_tickets:support_agent'], assignments: [], groupIds: [], active: true },
        context: { isCreate: true },
        submitLabel: 'Create user',
        busyLabel: 'Creating user…',
        onSubmit: async (values) => {
          const payload = prepareUserPayload(values);
          payload.active = values.active === undefined ? true : values.active;
          return dataSource.createUser(payload);
        },
      });
      if (created) {
        if (created.accountType === 'service' || created.apiOnly) {
          toast(`${created.name} was created as an API-key-only account. Create its first API token now.`, { type: 'success', title: 'Service account created', delay: 6000 });
          await refreshContext();
          await loadUsers();
          await openTokens(created);
        } else {
          toast(`${created.name} can now sign in as ${metaLabel('roles', created.role, created.role || '')}.`, { type: 'success', title: 'User created' });
          await refreshContext();
          await loadUsers();
        }
      }
    } catch (error) {
      toast(error.message || 'Unable to create the user.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(user) {
    try {
      const assignments = Array.isArray(user.assignments) ? user.assignments : [];
      const tenantRoles = assignments.filter((a) => a.scopeType === 'tenant').map((a) => a.role);
      const scopedAssignments = assignments.filter((a) => a.scopeType !== 'tenant').map((a) => ({
        role: a.role,
        scopeType: a.scopeType,
        scopeId: a.scopeId,
      }));
      const updated = await openFormModal({
        title: `Edit ${user.name}`,
        formName: 'user',
        values: {
          name: user.name,
          email: user.email,
          title: user.title || '',
          phone: user.phone || '',
          location: user.location || '',
          accountType: user.accountType || 'person',
          apiOnly: Boolean(user.apiOnly),
          roles: tenantRoles.length ? tenantRoles : (assignments.length ? [] : (Array.isArray(user.roles) ? [...user.roles] : [user.role])),
          assignments: scopedAssignments,
          groupIds: user.groupIds || [],
          active: Boolean(user.active),
          password: '',
          passwordConfirm: '',
        },
        context: { isCreate: false },
        submitLabel: 'Save user',
        busyLabel: 'Saving user…',
        onSubmit: async (values) => dataSource.updateUser(user.id, prepareUserPayload(values)),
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

  async function openTokens(user) {
    const typeOptions = Object.entries(API_TOKEN_TYPE_LABELS);
    const modal = openModal({
      title: `API tokens — ${user.name}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        <div class="alert alert-info small">Tokens inherit the user’s roles and are restricted by type. The plaintext token is shown once; only its hash is stored. Revoke unused tokens immediately.</div>
        <div class="alert alert-danger d-none" data-token-error role="alert"></div>
        <div class="alert alert-warning d-none" data-token-created role="status"></div>
        <div class="row g-2 align-items-end mb-3">
          <div class="col-md-5"><label class="form-label small" for="tt-token-name">Token name</label><input class="form-control" id="tt-token-name" maxlength="80" placeholder="e.g. mail-agent-1"></div>
          <div class="col-md-5"><label class="form-label small" for="tt-token-type">Token type</label><select class="form-select" id="tt-token-type">${typeOptions.map(([v, l]) => `<option value="${v}">${escapeHtml(l)}</option>`).join('')}</select></div>
          <div class="col-md-2"><button type="button" class="btn btn-primary w-100" data-action="token-create"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Create</button></div>
        </div>
        <div data-token-list><div class="text-body-secondary small">Loading tokens…</div></div>`,
    });
    const errorEl = modal.el.querySelector('[data-token-error]');
    const createdEl = modal.el.querySelector('[data-token-created]');
    const listEl = modal.el.querySelector('[data-token-list]');
    const showTokenError = (message) => {
      if (!message) { errorEl.classList.add('d-none'); return; }
      errorEl.textContent = message;
      errorEl.classList.remove('d-none');
    };
    async function loadTokens() {
      try {
        const result = await dataSource.listUserTokens(user.id);
        const tokens = result.rows || [];
        listEl.innerHTML = tokens.length ? `<div class="list-group">${tokens.map((t) => `
          <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
            <div><div class="fw-semibold">${escapeHtml(t.name)} <span class="tt-chip ms-1">${escapeHtml(apiTokenTypeLabel(t.type))}</span></div>
              <div class="small text-body-secondary">Created ${escapeHtml(formatDateTime(t.createdAt, store.timezone()))} · Last used ${t.lastUsedAt ? escapeHtml(formatDateTime(t.lastUsedAt, store.timezone())) : 'never'}</div></div>
            <button type="button" class="btn btn-sm btn-outline-danger" data-action="token-revoke" data-token-id="${escapeHtml(t.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>Revoke</button>
          </div>`).join('')}</div>` : '<div class="text-body-secondary small">No API tokens yet.</div>';
      } catch (error) {
        showTokenError(error.message || 'Unable to load tokens.');
      }
    }
    modal.el.addEventListener('click', async (event) => {
      const createBtn = event.target.closest('[data-action="token-create"]');
      if (createBtn) {
        showTokenError('');
        createdEl.classList.add('d-none');
        const name = modal.el.querySelector('#tt-token-name').value.trim();
        const type = modal.el.querySelector('#tt-token-type').value;
        if (!name) { showTokenError('Enter a token name.'); return; }
        createBtn.disabled = true;
        try {
          const result = await dataSource.createUserToken(user.id, { name, type });
          modal.el.querySelector('#tt-token-name').value = '';
          createdEl.innerHTML = `<div class="fw-semibold mb-1">Token created — copy it now, it will not be shown again:</div><code class="d-block text-break user-select-all">${escapeHtml(result.token)}</code>`;
          createdEl.classList.remove('d-none');
          await loadTokens();
          await loadUsers();
        } catch (error) {
          showTokenError(error.message || 'Unable to create token.');
        } finally {
          createBtn.disabled = false;
        }
        return;
      }
      const revokeBtn = event.target.closest('[data-action="token-revoke"]');
      if (revokeBtn) {
        const confirmed = await confirmDialog({ title: 'Revoke API token?', message: 'Requests using this token will immediately fail.', confirmLabel: 'Revoke token', variant: 'danger' });
        if (!confirmed) return;
        try {
          await dataSource.revokeUserToken(user.id, revokeBtn.dataset.tokenId);
          await loadTokens();
          await loadUsers();
        } catch (error) {
          showTokenError(error.message || 'Unable to revoke token.');
        }
      }
    });
    modal.show();
    await loadTokens();
  }

  async function openDirectoryUser() {
    const modal = openModal({
      title: 'Add user from LDAP / Active Directory',
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        <p class="text-body-secondary small">Search the master-configured tenant directory, choose a user, then edit their tenant-wide roles (for example Tenant Administrator) or scoped assignments. Directory users have no local password.</p>
        <div class="alert alert-danger d-none" data-dir-error role="alert"></div>
        <div class="row g-2 mb-3">
          <div class="col-md-6"><label class="form-label small" for="tt-dir-account-type">Account type</label>
            <select class="form-select" id="tt-dir-account-type">
              <option value="person">Person (interactive LDAP account)</option>
              <option value="service">Service account (API-key-only)</option>
            </select></div>
          <div class="col-md-6"><label class="form-label small" for="tt-dir-role">Initial role</label>
            <select class="form-select" id="tt-dir-role">
              ${(store.state.meta?.roles || []).map((role) => `<option value="${escapeHtml(role.id)}"${role.id === 'app:tiny_tickets:service_requester' ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('')}
            </select></div>
        </div>
        <div class="input-group mb-3">
          <input class="form-control" id="tt-dir-query" placeholder="Name, email or username…" autocomplete="off">
          <button class="btn btn-primary" type="button" data-action="dir-search"><i class="bi bi-search me-1" aria-hidden="true"></i>Search</button>
        </div>
        <div data-dir-results></div>`,
    });
    const errorEl = modal.el.querySelector('[data-dir-error]');
    const resultsEl = modal.el.querySelector('[data-dir-results]');
    const queryEl = modal.el.querySelector('#tt-dir-query');
    const showError = (m) => { if (!m) { errorEl.classList.add('d-none'); return; } errorEl.textContent = m; errorEl.classList.remove('d-none'); };
    async function search() {
      showError('');
      const query = queryEl.value.trim();
      if (!query) { showError('Enter a search term.'); return; }
      resultsEl.innerHTML = '<div class="text-body-secondary small">Searching directory…</div>';
      try {
        const result = await dataSource.searchDirectoryUsers(query);
        const rows = result.rows || [];
        resultsEl.innerHTML = rows.length ? `<div class="list-group">${rows.map((row, index) => `
          <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
            <div><div class="fw-semibold">${escapeHtml(row.name || row.email)}</div><div class="small text-body-secondary">${escapeHtml(row.email)} · <span class="tt-mono">${escapeHtml(row.dn)}</span></div></div>
            <button type="button" class="btn btn-sm btn-primary" data-action="dir-add" data-index="${index}">Add user</button>
          </div>`).join('')}</div>` : '<div class="text-body-secondary small">No matching directory users.</div>';
        modal._directoryRows = rows;
      } catch (error) {
        resultsEl.innerHTML = '';
        showError(error.message || 'Directory search failed.');
      }
    }
    modal.el.addEventListener('click', async (event) => {
      if (event.target.closest('[data-action="dir-search"]')) { search(); return; }
      const addBtn = event.target.closest('[data-action="dir-add"]');
      if (addBtn) {
        const row = (modal._directoryRows || [])[Number(addBtn.dataset.index)];
        if (!row) return;
        addBtn.disabled = true;
        try {
          const accountType = modal.el.querySelector('#tt-dir-account-type').value;
          const role = modal.el.querySelector('#tt-dir-role').value || 'app:tiny_tickets:service_requester';
          const created = await dataSource.createUser({
            name: row.name || row.email,
            email: row.email,
            title: row.title || '',
            phone: row.phone || '',
            location: row.location || '',
            accountType,
            apiOnly: accountType === 'service',
            assignments: [{ role, scopeType: 'tenant', scopeId: null }],
            groupIds: [],
            active: true,
            authSource: 'ldap',
            externalId: row.dn,
          });
          modal.hide();
          await refreshContext();
          await loadUsers();
          if (created.accountType === 'service' || created.apiOnly) {
            toast(`${created.name} was provisioned as an API-key-only service account. Create its token now.`, { type: 'success', title: 'Directory service account added', delay: 7000 });
            await openTokens(created);
          } else {
            toast(`${created.name} was provisioned from the directory. Edit the user to grant Tenant Administrator or other roles.`, { type: 'success', title: 'Directory user added', delay: 7000 });
          }
        } catch (error) {
          addBtn.disabled = false;
          showError(error.message || 'Unable to provision directory user.');
        }
      }
    });
    modal.el.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && event.target === queryEl) { event.preventDefault(); search(); }
    });
    modal.show();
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
    if (action === 'user-tokens') {
      const user = findUser(button.dataset.userId);
      if (user) openTokens(user);
      return;
    }
    if (action === 'add-directory-user') {
      openDirectoryUser();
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
