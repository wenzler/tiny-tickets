/**
 * User administration. Users, role assignments and support-group memberships
 * are stored in secrets.json by the backend; passwords are never returned.
 * Create/edit dialogs are rendered from config/forms/user.json.
 */
import { coreDataSource as dataSource } from './data.js';
import { renderTableSkeleton, renderAlert, renderChip, renderCardHead } from '../components.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { openFormModal, openModal } from '../modal.js';
import { toUserRow } from '../../transformers/view-models.js';
import { escapeHtml, badge, avatar, confirmDialog, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { metaLabel, metaColor, API_TOKEN_TYPE_LABELS, apiTokenTypeLabel } from '../meta.js';
import { t } from '../../i18n/messages.js';

function scopeLabel(assignment) {
  const type = assignment?.scopeType || 'tenant';
  const scopeId = assignment?.scopeId ?? '';
  if (type === 'global') return t('pages.users.scopeGlobal');
  if (type === 'platform') return t('pages.users.scopePlatform');
  if (type === 'all_tenants') return t('pages.users.scopeAllTenants');
  if (type === 'tenant') return t('pages.users.scopeTenant');
  if (type === 'queue') return metaLabel('groups', scopeId, t('pages.users.scopeSupportQueue'));
  if (type === 'ci') return scopeId || t('pages.users.scopeCi');
  if (type === 'project') return t('pages.users.scopeProject', { id: scopeId });
  if (type === 'drawer') return t('pages.users.scopeDrawer', { id: scopeId });
  if (type === 'team') return metaLabel('groups', scopeId, t('pages.users.scopeTeam'));
  if (type === 'admin_area') {
    const area = (store.state.meta?.delegatedAdminAreas || []).find((row) => String(row.id) === String(scopeId));
    return area?.label || scopeId || type;
  }
  return type;
}

export async function renderUsersPage(navCtx) {
  const isMaster = store.isMasterAdmin();
  const canManageUsers = canOperation('core_user', 'manage', null, { capabilityFallback: ['core:admin.users'] });
  const directory = store.state.meta?.tenantDirectory || { configured: false, enabled: false, authSource: 'local' };
  const isLdapTenant = Boolean(directory.configured);
  const localAllowed = !isLdapTenant || isMaster;
  const localButtonLabel = isLdapTenant ? t('pages.users.addLocalMasterAdmin') : t('pages.users.addLocalUser');
  const actions = [];
  if (canManageUsers && localAllowed) actions.push(`<button type="button" class="btn btn-primary" data-action="add-user"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(localButtonLabel)}</button>`);
  if (canManageUsers && directory.configured) actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="add-directory-user"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.users.addFromDirectory'))}</button>`);
  const shell = renderShell({
    path: '/admin/users',
    title: t('shell.usersRoles'),
    subtitle: t('pages.users.subtitle'),
    actionsHtml: actions.join(' '),
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-shield-lock", contentHtml: `<div>${isLdapTenant
          ? `${escapeHtml(t('pages.users.introLdapBefore'))}<strong>${escapeHtml(t('pages.users.introLdapStrong'))}</strong>${escapeHtml(t('pages.users.introLdapAfter'))}<strong>${escapeHtml(t('pages.users.introMasterAdminsStrong'))}</strong>${escapeHtml(t('pages.users.introLdapEnd'))}`
          : `${escapeHtml(t('pages.users.introLocalBefore'))}<strong>${escapeHtml(t('pages.users.introLocalStrong'))}</strong>${escapeHtml(t('pages.users.introLocalMid'))}<code>secrets.json</code>${escapeHtml(t('pages.users.introLocalAfter'))}`}
          ${escapeHtml(t('pages.users.introCommonBefore'))}<strong>${escapeHtml(t('pages.users.introScopeTenant'))}</strong>${escapeHtml(t('pages.users.introCommonComma'))}<strong>${escapeHtml(t('pages.users.introScopeQueue'))}</strong>${escapeHtml(t('pages.users.introCommonOr'))}<strong>${escapeHtml(t('pages.users.introScopeCi'))}</strong>${escapeHtml(t('pages.users.introCommonDot'))}<strong>${escapeHtml(t('pages.users.introServiceAccounts'))}</strong>${escapeHtml(t('pages.users.introCommonAfter'))}</div>` })}
      <section class="tt-card tt-table-card" aria-labelledby="users-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('pages.users.cardTitle', { tenant: store.state.tenant.name }))}`, subtitleHtml: escapeHtml(t('pages.users.cardSubtitle')), headingId: "users-title" })}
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
    host.innerHTML = `<table id="users-table" aria-label="${escapeHtml(t('pages.users.tableAria'))}"></table>`;
    initDataTable('#users-table', {
      entityLabel: t('pages.users.entity'),
      data: rows,
      pageSize: 10,
      searchPlaceholder: t('pages.users.searchPlaceholder'),
      columns: [
        {
          field: 'name',
          title: t('pages.users.colUser'),
          sortable: true,
          formatter: (value, row) => `<span class="tt-person">${avatar(row.name, 'accent')}<span class="min-w-0"><span class="tt-cell-main">${escapeHtml(row.name)}${row.id === store.state.user.id ? ` ${renderChip({ className: "ms-1", contentHtml: escapeHtml(t('pages.users.youChip')) })}` : ''}${row.accountType === 'service' ? ` ${renderChip({ className: "ms-1", contentHtml: `<i class="bi bi-robot" aria-hidden="true"></i>${escapeHtml(t('domain.asset.type.service'))}` })}` : ''}${row.apiOnly ? ` ${renderChip({ className: "ms-1", contentHtml: `<i class="bi bi-key" aria-hidden="true"></i>${escapeHtml(t('pages.users.apiOnlyChip'))}` })}` : ''}</span><span class="tt-cell-sub">${escapeHtml(row.title || (row.accountType === 'service' ? t('pages.users.apiClientSubtitle') : t('pages.users.noJobTitle')))}</span></span></span>`,
        },
        {
          field: 'email',
          title: t('catalogue.fields.type.email'),
          sortable: true,
          cell: { renderer: 'textMain' },
        },
        {
          field: 'role',
          title: t('pages.users.colRoles'),
          sortable: false,
          formatter: (value, row) => {
            const assignments = Array.isArray(row.assignments) ? row.assignments : [];
            const roles = Array.isArray(row.roles) && row.roles.length ? row.roles : [row.role];
            const scoped = assignments.filter((a) => a.scopeType !== 'tenant');
            const badges = roles.map((roleId, index) => {
              const roleLabel = metaLabel('roles', roleId, roleId);
              const roleScopes = scoped.filter((a) => a.role === roleId).map(scopeLabel);
              const title = roleScopes.length ? t('pages.users.scopedTitle', { scopes: roleScopes.join(', ') }) : t('pages.users.tenantWide');
              return `<span title="${escapeHtml(title)}">${badge(roleLabel, metaColor('roles', roleId, index === 0 ? 'secondary' : 'secondary'), 'bi-person-badge')}</span>`;
            }).join('');
            return `<span class="d-inline-flex flex-wrap gap-1">${badges}</span>${scoped.length ? `<span class="tt-cell-sub">${escapeHtml(scoped.map((a) => `${metaLabel('roles', a.role, a.role)}: ${scopeLabel(a)}`).join(' - '))}</span>` : ''}`;
          },
        },
        {
          field: 'groupNames',
          title: t('pages.users.colSupportGroups'),
          sortable: false,
          formatter: (value, row) => {
            if (!row.groupNames || !row.groupNames.length) return `<span class="text-body-secondary">${escapeHtml(t('pages.users.none'))}</span>`;
            const shown = row.groupNames.slice(0, 2).map((name) => `${renderChip({ className: "me-1 mb-1", contentHtml: `${escapeHtml(name)}` })}`).join('');
            const more = row.groupNames.length > 2 ? `${renderChip({ contentHtml: `+${row.groupNames.length - 2}` })}` : '';
            return shown + more;
          },
        },
        {
          field: 'active',
          title: t('pages.routing.colStatus'),
          sortable: true,
          cell: { renderer: 'booleanBadge', trueLabel: t('domain.project.status.active'), falseLabel: t('pages.groups.inactive') },
        },
        {
          field: 'lastLoginLabel',
          title: t('pages.users.colLastLogin'),
          sortable: false,
          cell: { renderer: 'muted' },
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => {
            if (!canManageUsers) return '';
            const self = row.id === store.state.user.id;
            const canInvite = row.active && row.authSource === 'local' && row.accountType !== 'service' && !row.apiOnly;
            return `<span class="tt-row-actions">
              ${canInvite ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="user-invite" data-user-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.users.inviteAria', { name: row.name }))}" title="${escapeHtml(t('pages.users.inviteTitle'))}"><i class="bi bi-envelope-arrow-up" aria-hidden="true"></i></button>` : ''}
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="user-tokens" data-user-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.users.tokensAria', { name: row.name }))}" title="${escapeHtml(t('pages.users.tokensTitle'))}"><i class="bi bi-key" aria-hidden="true"></i></button>
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-user" data-user-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: row.name }))}" title="${escapeHtml(t('pages.users.editTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
              ${self ? '' : row.active
                ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="deactivate-user" data-user-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.groups.deactivateGroupAria', { name: row.name }))}" title="${escapeHtml(t('pages.users.deactivateTitle'))}"><i class="bi bi-person-slash" aria-hidden="true"></i></button>`
                : `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="activate-user" data-user-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.groups.activateGroupAria', { name: row.name }))}" title="${escapeHtml(t('pages.users.activateTitle'))}"><i class="bi bi-person-check" aria-hidden="true"></i></button>`}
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
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.users.unableLoad'));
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
        title: t('pages.users.addLocalUser'),
        formName: 'user',
        values: { accountType: 'person', apiOnly: false, roles: ['app:tiny_tickets:support_agent'], assignments: [], groupIds: [], active: true },
        context: { isCreate: true },
        submitLabel: t('pages.users.createUser'),
        busyLabel: t('pages.users.creatingUser'),
        onSubmit: async (values) => {
          const payload = prepareUserPayload(values);
          payload.active = values.active === undefined ? true : values.active;
          return dataSource.createUser(payload);
        },
      });
      if (created) {
        if (created.accountType === 'service' || created.apiOnly) {
          toast(t('pages.users.serviceAccountCreatedToast', { name: created.name }), { type: 'success', title: t('pages.users.serviceAccountCreatedTitle'), delay: 6000 });
          await refreshContext();
          await loadUsers();
          await openTokens(created);
        } else {
          toast(t('pages.users.userCreatedToast', { name: created.name, role: metaLabel('roles', created.role, created.role || '') }), { type: 'success', title: t('pages.users.userCreatedTitle') });
          await refreshContext();
          await loadUsers();
        }
      }
    } catch (error) {
      toast(error.message || t('pages.users.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') });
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
        title: t('pages.routing.editAria', { name: user.name }),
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
        submitLabel: t('pages.users.saveUser'),
        busyLabel: t('pages.users.savingUser'),
        onSubmit: async (values) => dataSource.updateUser(user.id, prepareUserPayload(values)),
      });
      if (updated) {
        toast(t('pages.users.userUpdatedToast', { name: updated.name }), { type: 'success', title: t('pages.users.userSavedTitle') });
        await refreshContext();
        await loadUsers();
      }
    } catch (error) {
      toast(error.message || t('pages.users.saveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function openTokens(user) {
    const typeOptions = Object.entries(API_TOKEN_TYPE_LABELS);
    const modal = openModal({
      title: t('pages.users.tokensModalTitle', { name: user.name }),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        ${renderAlert({ tone: "info", icon: null, contentHtml: escapeHtml(t('pages.users.tokensInfo')) })}
        <div class="alert alert-danger d-none" data-token-error role="alert"></div>
        <div class="alert alert-warning d-none" data-token-created role="status"></div>
        <div class="row g-2 align-items-end mb-3">
          <div class="col-md-5"><label class="form-label small" for="tt-token-name">${escapeHtml(t('pages.users.tokenNameLabel'))}</label><input class="form-control" id="tt-token-name" maxlength="80" placeholder="${escapeHtml(t('pages.users.tokenNamePlaceholder'))}"></div>
          <div class="col-md-5"><label class="form-label small" for="tt-token-type">${escapeHtml(t('pages.users.tokenTypeLabel'))}</label><select class="form-select" id="tt-token-type">${typeOptions.map(([v, l]) => `<option value="${v}">${escapeHtml(l)}</option>`).join('')}</select></div>
          <div class="col-md-2"><button type="button" class="btn btn-primary w-100" data-action="token-create"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.users.createTokenButton'))}</button></div>
        </div>
        <div data-token-list><div class="text-body-secondary small">${escapeHtml(t('pages.users.loadingTokens'))}</div></div>`,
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
        listEl.innerHTML = tokens.length ? `<div class="list-group">${tokens.map((token) => {
          const lastUsed = token.lastUsedAt
            ? t('pages.users.tokenLastUsed', { date: formatDateTime(token.lastUsedAt, store.timezone()) })
            : t('pages.users.tokenNeverUsed');
          return `
          <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
            <div><div class="fw-semibold">${escapeHtml(token.name)} ${renderChip({ label: apiTokenTypeLabel(token.type), className: 'ms-1' })}</div>
              <div class="small text-body-secondary">${escapeHtml(t('pages.users.tokenCreatedAt', { date: formatDateTime(token.createdAt, store.timezone()) }))} - ${escapeHtml(lastUsed)}</div></div>
            <button type="button" class="btn btn-sm btn-outline-danger" data-action="token-revoke" data-token-id="${escapeHtml(token.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>${escapeHtml(t('pages.users.revoke'))}</button>
          </div>`;
        }).join('')}</div>` : `<div class="text-body-secondary small">${escapeHtml(t('pages.users.noTokens'))}</div>`;
      } catch (error) {
        showTokenError(error.message || t('pages.users.loadTokensFailed'));
      }
    }
    modal.el.addEventListener('click', async (event) => {
      const createBtn = event.target.closest('[data-action="token-create"]');
      if (createBtn) {
        showTokenError('');
        createdEl.classList.add('d-none');
        const name = modal.el.querySelector('#tt-token-name').value.trim();
        const type = modal.el.querySelector('#tt-token-type').value;
        if (!name) { showTokenError(t('pages.users.tokenNameRequired')); return; }
        createBtn.disabled = true;
        try {
          const result = await dataSource.createUserToken(user.id, { name, type });
          modal.el.querySelector('#tt-token-name').value = '';
          createdEl.innerHTML = `<div class="fw-semibold mb-1">${escapeHtml(t('pages.users.tokenCreatedNotice'))}</div><code class="d-block text-break user-select-all">${escapeHtml(result.token)}</code>`;
          createdEl.classList.remove('d-none');
          await loadTokens();
          await loadUsers();
        } catch (error) {
          showTokenError(error.message || t('pages.users.createTokenFailed'));
        } finally {
          createBtn.disabled = false;
        }
        return;
      }
      const revokeBtn = event.target.closest('[data-action="token-revoke"]');
      if (revokeBtn) {
        const confirmed = await confirmDialog({ title: t('pages.users.revokeConfirmTitle'), message: t('pages.users.revokeConfirmMessage'), confirmLabel: t('pages.users.revokeConfirmLabel'), variant: 'danger' });
        if (!confirmed) return;
        try {
          await dataSource.revokeUserToken(user.id, revokeBtn.dataset.tokenId);
          await loadTokens();
          await loadUsers();
        } catch (error) {
          showTokenError(error.message || t('pages.users.revokeTokenFailed'));
        }
      }
    });
    modal.show();
    await loadTokens();
  }

  async function openDirectoryUser() {
    const modal = openModal({
      title: t('pages.users.addDirectoryUserTitle'),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        <p class="text-body-secondary small">${escapeHtml(t('pages.users.directoryIntro'))}</p>
        <div class="alert alert-danger d-none" data-dir-error role="alert"></div>
        <div class="row g-2 mb-3">
          <div class="col-md-6"><label class="form-label small" for="tt-dir-account-type">${escapeHtml(t('pages.users.accountTypeLabel'))}</label>
            <select class="form-select" id="tt-dir-account-type">
              <option value="person">${escapeHtml(t('pages.users.accountTypePerson'))}</option>
              <option value="service">${escapeHtml(t('pages.users.accountTypeService'))}</option>
            </select></div>
          <div class="col-md-6"><label class="form-label small" for="tt-dir-role">${escapeHtml(t('pages.users.initialRole'))}</label>
            <select class="form-select" id="tt-dir-role">
              ${(store.state.meta?.roles || []).map((role) => `<option value="${escapeHtml(role.id)}"${role.id === 'app:tiny_tickets:service_requester' ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('')}
            </select></div>
        </div>
        <div class="input-group mb-3">
          <input class="form-control" id="tt-dir-query" placeholder="${escapeHtml(t('pages.users.directorySearchPlaceholder'))}" autocomplete="off">
          <button class="btn btn-primary" type="button" data-action="dir-search"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.users.searchButton'))}</button>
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
      if (!query) { showError(t('pages.users.searchRequired')); return; }
      resultsEl.innerHTML = `<div class="text-body-secondary small">${escapeHtml(t('pages.users.searchingDirectory'))}</div>`;
      try {
        const result = await dataSource.searchDirectoryUsers(query);
        const rows = result.rows || [];
        resultsEl.innerHTML = rows.length ? `<div class="list-group">${rows.map((row, index) => `
          <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
            <div><div class="fw-semibold">${escapeHtml(row.name || row.email)}</div><div class="small text-body-secondary">${escapeHtml(row.email)} - <span class="tt-mono">${escapeHtml(row.dn)}</span></div></div>
            <button type="button" class="btn btn-sm btn-primary" data-action="dir-add" data-index="${index}">${escapeHtml(t('pages.users.addUserButton'))}</button>
          </div>`).join('')}</div>` : `<div class="text-body-secondary small">${escapeHtml(t('pages.users.noDirectoryUsers'))}</div>`;
        modal._directoryRows = rows;
      } catch (error) {
        resultsEl.innerHTML = '';
        showError(error.message || t('pages.users.directorySearchFailed'));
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
            toast(t('pages.users.directoryServiceAddedToast', { name: created.name }), { type: 'success', title: t('pages.users.directoryServiceAddedTitle'), delay: 7000 });
            await openTokens(created);
          } else {
            toast(t('pages.users.directoryUserAddedToast', { name: created.name }), { type: 'success', title: t('pages.users.directoryUserAddedTitle'), delay: 7000 });
          }
        } catch (error) {
          addBtn.disabled = false;
          showError(error.message || t('pages.users.directoryProvisionFailed'));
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
        title: t('pages.groups.deactivateConfirmTitle', { name: user.name }),
        message: t('pages.users.deactivateConfirmMessage'),
        confirmLabel: t('pages.users.deactivateTitle'),
        variant: 'danger',
        iconName: 'bi-person-slash',
      });
      if (!confirmed) return;
    }
    try {
      if (activate) await dataSource.updateUser(user.id, { active: true });
      else await dataSource.deactivateUser(user.id);
      toast(activate ? t('pages.users.activatedToast', { name: user.name }) : t('pages.users.deactivatedToast', { name: user.name }), { type: 'success', title: activate ? t('pages.users.activatedTitle') : t('pages.users.deactivatedTitle') });
      await refreshContext();
      await loadUsers();
    } catch (error) {
      toast(error.message || t('pages.users.actionFailedMessage'), { type: 'danger', title: t('pages.groups.actionFailedTitle') });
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
    if (action === 'user-invite') {
      const user = findUser(button.dataset.userId);
      if (!user) return;
      button.disabled = true;
      dataSource.inviteUser(user.id).then(() => {
        toast(t('pages.users.inviteSentToast', { email: user.email }), { type: 'success', title: t('pages.users.inviteTitle') });
      }).catch((error) => {
        toast(Object.values(error?.fields || {})[0] || error.message || t('pages.users.inviteFailed'), { type: 'danger', title: t('pages.users.inviteTitle') });
      }).finally(() => { if (button.isConnected) button.disabled = false; });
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
