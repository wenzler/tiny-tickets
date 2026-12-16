/**
 * Tenant administration. Master administrators manage every tenant and switch
 * the active workspace; tenant administrators can edit only their own
 * organisation settings (branding, timezone and service desk contact email).
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal } from '../ui/modal.js';
import { toTenantRow } from '../transformers/view-models.js';
import { escapeHtml, badge, toast, setButtonLoading } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderTenantsPage(navCtx) {
  const isMaster = store.isMasterAdmin();
  const shell = renderShell({
    path: '/admin/tenants',
    title: isMaster ? 'Tenants' : 'Organisation',
    subtitle: isMaster
      ? 'Every tenant is an isolated workspace with its own incidents, users, support groups, routing rules and branding.'
      : 'Branding, timezone and service desk contact details for your organisation.',
    actionsHtml: isMaster ? '<button type="button" class="btn btn-primary" data-action="add-tenant"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add tenant</button>' : '',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-buildings mt-1" aria-hidden="true"></i>
        <div>${isMaster
          ? 'A new tenant starts empty apart from its settings. Switch to it from the tenant menu, then create its first support group and users. Tenant data never crosses tenant boundaries in the API.'
          : 'Changes apply to your workspace immediately. Your role cannot create tenants or switch workspaces.'}</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="tenants-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="tenants-title"><i class="bi bi-buildings" aria-hidden="true"></i>${isMaster ? 'Workspaces' : 'Your workspace'}</h2>
            <p class="tt-card-subtitle">The service desk email is shown as the privacy contact. Notification mail is sent no-reply from tenant mail queues and delivered by mail agents.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="tenants-table-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton mb-2" style="width:88%"></div><div class="tt-skeleton" style="width:72%"></div></div></div>
        </div>
      </section>`,
  });

  let rows = [];

  function renderTable() {
    const host = shell.app.querySelector('#tenants-table-host');
    if (!host) return;
    host.innerHTML = '<table id="tenants-table" aria-label="Tenants"></table>';
    const columns = [
      {
        field: 'name',
        title: 'Tenant',
        sortable: true,
        formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} ${row.isCurrent ? '<span class="tt-chip ms-1"><i class="bi bi-check2-circle" aria-hidden="true"></i>Current</span>' : ''}</span><span class="tt-cell-sub"><span class="tt-mono">${escapeHtml(row.slug)}</span></span>`,
      },
      {
        field: 'supportEmail',
        title: 'Service desk / privacy contact',
        sortable: false,
        formatter: (value) => value ? `<span class="fw-normal">${escapeHtml(value)}</span>` : '<span class="text-body-secondary">Not set</span>',
      },
      {
        field: 'timezoneLabel',
        title: 'Timezone',
        sortable: false,
        formatter: (value) => `<span class="tt-chip"><i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(value)}</span>`,
      },
      {
        field: 'brandColor',
        title: 'Accent colour',
        sortable: false,
        formatter: (value) => `<span class="d-inline-flex align-items-center gap-2"><span class="d-inline-block rounded-circle" style="width:16px;height:16px;background:${escapeHtml(value)};border:1px solid var(--tt-border-strong);"></span><span class="tt-mono">${escapeHtml(value)}</span></span>`,
      },
      {
        field: 'createdLabel',
        title: 'Created',
        sortable: false,
        formatter: (value) => `<span class="text-body-secondary">${escapeHtml(value)}</span>`,
      },
      {
        field: 'id',
        title: '',
        align: 'right',
        sortable: false,
        formatter: (value, row) => `<span class="tt-row-actions">
          ${isMaster && !row.isCurrent ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="switch-tenant" data-tenant-id="${escapeHtml(row.id)}" title="Switch to this workspace"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Use workspace</button>` : ''}
          ${isMaster ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-directory" data-tenant-id="${escapeHtml(row.id)}" aria-label="Directory settings for ${escapeHtml(row.name)}" title="LDAP / AD directory"><i class="bi bi-shield-lock" aria-hidden="true"></i></button>` : ''}
          <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="Edit ${escapeHtml(row.name)}" title="Edit tenant"><i class="bi bi-pencil" aria-hidden="true"></i></button>
        </span>`,
      },
    ];
    initDataTable('#tenants-table', {
      entityLabel: 'tenants',
      data: rows,
      pageSize: 10,
      pagination: rows.length > 10,
      search: rows.length > 6,
      searchPlaceholder: 'Search tenants…',
      columns,
    });
  }

  async function refreshContext() {
    const context = await dataSource.getContext();
    store.applyContext(context);
  }

  async function loadTenants() {
    try {
      const result = await dataSource.listTenants();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toTenantRow);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load tenants');
    }
  }

  const findTenant = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add tenant',
        formName: 'tenant',
        values: { supportEmail: '', timezone: 'UTC', brandColor: '#4f8cff' },
        context: { isCreate: true },
        submitLabel: 'Create tenant',
        busyLabel: 'Creating tenant…',
        onSubmit: async (values) => dataSource.createTenant(values),
      });
      if (created) {
        toast(`Tenant “${created.name}” was created. Switch to it to add its first support group and users.`, { type: 'success', title: 'Tenant created', delay: 6000 });
        await refreshContext();
        await loadTenants();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the tenant.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(tenant) {
    try {
      const updated = await openFormModal({
        title: `Edit ${tenant.name}`,
        formName: 'tenant',
        values: {
          name: tenant.name,
          slug: tenant.slug,
          supportEmail: tenant.supportEmail || '',
          timezone: tenant.timezone,
          brandColor: tenant.brandColor || '#4f8cff',
        },
        context: { isCreate: false },
        submitLabel: 'Save tenant',
        busyLabel: 'Saving tenant…',
        onSubmit: async (values) => dataSource.updateTenant(tenant.id, values),
      });
      if (updated) {
        toast(`Tenant “${updated.name}” was updated.`, { type: 'success', title: 'Tenant saved' });
        await refreshContext();
        if (updated.id === store.state.tenant.id) {
          await renderTenantsPage(navCtx);
        } else {
          await loadTenants();
        }
      }
    } catch (error) {
      toast(error.message || 'Unable to save the tenant.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function openDirectory(tenant) {
    try {
      const current = await dataSource.getTenantDirectory(tenant.id);
      const values = current ? {
        enabled: Boolean(current.enabled),
        host: current.host || '',
        port: current.port || 389,
        encryption: current.encryption || 'starttls',
        tlsVerify: current.tlsVerify !== false,
        baseDn: current.baseDn || '',
        bindDn: current.bindDn || '',
        bindPassword: '',
        userFilter: current.userFilter || '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
        nameAttribute: current.nameAttribute || 'displayName',
        emailAttribute: current.emailAttribute || 'mail',
        idAttribute: current.idAttribute || 'entryUUID',
      } : {
        enabled: true, host: '', port: 389, encryption: 'starttls', tlsVerify: true, baseDn: '', bindDn: '', bindPassword: '',
        userFilter: '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
        nameAttribute: 'displayName', emailAttribute: 'mail', idAttribute: 'entryUUID',
      };
      const saved = await openFormModal({
        title: `LDAP / Active Directory — ${tenant.name}`,
        formName: 'directory',
        size: 'modal-xl',
        values,
        context: { isCreate: !current },
        submitLabel: 'Save directory connection',
        busyLabel: 'Saving directory…',
        onSubmit: async (payload) => dataSource.saveTenantDirectory(tenant.id, payload),
      });
      if (saved) {
        toast(`Directory settings for ${tenant.name} were saved.`, { type: 'success', title: 'Directory saved' });
      }
    } catch (error) {
      toast(error.message || 'Unable to save directory settings.', { type: 'danger', title: 'Directory failed' });
    }
  }

  async function switchTenant(tenant, button) {
    setButtonLoading(button, true, 'Switching…');
    try {
      const context = await dataSource.switchTenant(tenant.id);
      store.applyContext(context);
      dataSource.clearFormCache();
      toast(`You are now working in ${context.tenant.name}.`, { type: 'success', title: 'Workspace switched' });
      await renderTenantsPage(navCtx);
    } catch (error) {
      setButtonLoading(button, false);
      toast(error.message || 'Unable to switch workspace.', { type: 'danger', title: 'Switch failed' });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-tenant') openCreate();
    else if (action === 'edit-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) openEdit(tenant);
    } else if (action === 'edit-directory') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) openDirectory(tenant);
    } else if (action === 'switch-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) switchTenant(tenant, button);
    }
  });

  await loadTenants();
}
