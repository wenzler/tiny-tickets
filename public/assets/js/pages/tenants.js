/**
 * Tenant administration. Master administrators manage every tenant and switch
 * the active workspace; tenant administrators can edit only their own
 * organisation settings (branding, timezone and service desk contact email).
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { toTenantRow } from '../transformers/view-models.js';
import { escapeHtml, badge, toast, setButtonLoading, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

function approvalPolicyControlHtml(strict) {
  const enabled = Boolean(strict);
  return `<button type="button" class="btn ${enabled ? 'btn-primary' : 'btn-outline-secondary'}" data-action="toggle-strict-four-eyes" data-strict="${enabled ? '1' : '0'}" aria-pressed="${enabled ? 'true' : 'false'}"><i class="bi ${enabled ? 'bi-shield-check' : 'bi-shield-slash'} me-1" aria-hidden="true"></i>Strict four-eyes: ${enabled ? 'On' : 'Off'}</button>`;
}

export async function renderTenantsPage(navCtx) {
  const isMaster = store.isMasterAdmin();
  const currentTenant = store.state.tenant || {};
  const currentLabel = currentTenant.name
    ? `${currentTenant.name}${currentTenant.slug ? ` (${currentTenant.slug})` : ''}`
    : '';
  const shell = renderShell({
    path: '/admin/tenants',
    title: isMaster ? 'Tenants & workspaces' : 'Workspace settings',
    subtitle: isMaster
      ? `${currentLabel ? `Current workspace: ${currentLabel}. ` : ''}Installation tenant management: create, clone, import/export or delete isolated workspaces, and open a tenant for administration.`
      : 'Branding, timezone and service desk contact details for your workspace.',
    actionsHtml: isMaster ? '<button type="button" class="btn btn-outline-secondary" data-action="clone-bundle"><i class="bi bi-copy me-1" aria-hidden="true"></i>Clone from bundle</button> <button type="button" class="btn btn-outline-secondary" data-action="add-demo-tenant"><i class="bi bi-stars me-1" aria-hidden="true"></i>Add demo tenant</button> <button type="button" class="btn btn-primary" data-action="add-tenant"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add tenant</button>' : '',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-buildings mt-1" aria-hidden="true"></i>
        <div>${isMaster
          ? 'A new tenant starts empty apart from its settings. Use the Administration tenant switcher to manage it, then configure its workspace settings, users and apps. Tenant data never crosses tenant boundaries in the API. The Demo tenant (if created) is a normal isolated workspace with sample data and a demo@northwind.example / demo login; it can be removed permanently with all its records. <strong>Export / import / clone</strong> transfers tenant layouts as integrity-checked JSON bundles without passwords, API tokens or LDAP bind secrets; imported local users must have a password set before signing in.'
          : 'Changes apply to your workspace immediately. Your role cannot create tenants or switch workspaces. You can export your own organisation layout (no passwords or tokens) as a JSON bundle.'}</div>
      </div>
      <section class="tt-card mb-4" aria-labelledby="workspace-plugins-title" id="workspace-plugins-card" hidden>
        <div class="tt-card-head"><div><h2 class="tt-card-title" id="workspace-plugins-title"><i class="bi bi-puzzle" aria-hidden="true"></i>Workspace plugins</h2><p class="tt-card-subtitle">Optional Tiny Tickets workspace apps for the current workspace. Disabled plugins hide their navigation, routes and metadata.</p></div></div>
        <div class="tt-card-body" id="workspace-plugins-host"></div>
      </section>
      <section class="tt-card mb-4" aria-labelledby="workspace-approval-policy-title" id="workspace-approval-policy-card">
        <div class="tt-card-head"><div><h2 class="tt-card-title" id="workspace-approval-policy-title"><i class="bi bi-shield-lock" aria-hidden="true"></i>Approval policy</h2><p class="tt-card-subtitle">Control whether a sole eligible approver may approve their own submission.</p></div></div>
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div class="small text-body-secondary" style="max-width:62rem">
              <strong class="text-body">Strict four-eyes approvals</strong><br>
              When off (default), self-approval is blocked whenever another active human approver is eligible for the same record and scope. If you are the only eligible approver, self-approval is allowed and recorded as <em>self-approved — sole approver</em> in the audit trail. When on, self-approval is always blocked — even when only one eligible approver exists — so another change manager, sales manager/approver, drawer admin/publisher or approval-chain approver must review it. Applies to Sale Sail offers, Tiny Tickets changes and service requests/approval chains, and Doc Drawer revisions.
            </div>
            <div id="workspace-approval-policy-control">${approvalPolicyControlHtml(currentTenant.strictFourEyes)}</div>
          </div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="tenants-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="tenants-title"><i class="bi bi-buildings" aria-hidden="true"></i>${isMaster ? 'Workspaces' : 'Your workspace'}</h2>
            <p class="tt-card-subtitle">The service desk email is shown as the privacy contact. Authentication and directory configuration are managed under Administration → Authentication.</p>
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
        formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} ${row.isCurrent ? '<span class="tt-chip ms-1"><i class="bi bi-check2-circle" aria-hidden="true"></i>Current</span>' : ''}${/demo/i.test(row.name) || /demo/i.test(row.slug) ? `<span class="tt-chip ms-1">${badge('Demo', 'warning', 'bi-stars')}</span>` : ''}</span><span class="tt-cell-sub"><span class="tt-mono">${escapeHtml(row.slug)}</span></span>`,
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
          <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="export-tenant" data-mode="blueprint" data-tenant-id="${escapeHtml(row.id)}" aria-label="Export ${escapeHtml(row.name)} layout" title="Export configuration blueprint (no secrets)"><i class="bi bi-box-arrow-up" aria-hidden="true"></i></button>
          ${isMaster ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="export-tenant" data-mode="full" data-tenant-id="${escapeHtml(row.id)}" aria-label="Export ${escapeHtml(row.name)} full data" title="Export full bundle including transactions and attachments"><i class="bi bi-database-down" aria-hidden="true"></i></button>` : ''}
          ${isMaster ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="import-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="Import bundle into ${escapeHtml(row.name)}" title="Import a tenant bundle into this tenant"><i class="bi bi-upload" aria-hidden="true"></i></button>` : ''}
          <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="Edit ${escapeHtml(row.name)}" title="Edit tenant"><i class="bi bi-pencil" aria-hidden="true"></i></button>
          ${isMaster && !row.isCurrent ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="Delete ${escapeHtml(row.name)}" title="Delete tenant and all its data"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}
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
        values: { supportEmail: '', timezone: 'UTC', brandColor: '#4f8cff', strictFourEyes: false },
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
          strictFourEyes: Boolean(tenant.strictFourEyes),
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

  async function openCreateDemo() {
    const confirmed = await confirmDialog({
      title: 'Create demo tenant?',
      message: 'This creates a separate “Northwind Technology Group (Demo)” workspace with ~100 servers, incidents, changes, problems, service requests, knowledge articles and a demo@northwind.example / demo login. Seeding takes a few seconds. You can delete it later from this page.',
      confirmLabel: 'Create demo tenant',
      variant: 'primary',
      iconName: 'bi-stars',
    });
    if (!confirmed) return;
    const button = shell.actionsEl.querySelector('[data-action="add-demo-tenant"]');
    setButtonLoading(button, true, 'Seeding demo tenant…');
    try {
      const result = await dataSource.createDemoTenant();
      const demo = result.demo || {};
      const login = demo.login || { email: 'demo@northwind.example', password: 'demo' };
      toast(`Demo workspace created. Login: ${login.email} / ${login.password}. Switch to it with “Use workspace”.`, { type: 'success', title: 'Demo tenant ready', delay: 8000 });
      await refreshContext();
      await loadTenants();
    } catch (error) {
      toast(error.message || 'Unable to create the demo tenant.', { type: 'danger', title: 'Demo tenant failed', delay: 6500 });
    } finally {
      if (button) setButtonLoading(button, false);
    }
  }

  async function deleteTenant(tenant) {
    const confirmed = await confirmDialog({
      title: `Delete “${tenant.name}”?`,
      message: `This permanently deletes the workspace “${tenant.slug}” and every record inside it: users, support groups, CIs, incidents, changes, problems, service requests, knowledge articles, attachments, categories, lists, SLA levels, mail queues and counters. This cannot be undone.`,
      confirmLabel: 'Delete tenant permanently',
      variant: 'danger',
      iconName: 'bi-trash',
    });
    if (!confirmed) return;
    try {
      await dataSource.deleteTenant(tenant.id, { confirmSlug: tenant.slug });
      toast(`Tenant “${tenant.name}” and all its data were deleted.`, { type: 'success', title: 'Tenant deleted' });
      await refreshContext();
      await loadTenants();
    } catch (error) {
      toast(error.message || 'Unable to delete the tenant.', { type: 'danger', title: 'Delete failed' });
    }
  }

  async function openRoleMappings(tenant) {
    let current = null;
    try {
      current = await dataSource.getTenantDirectory(tenant.id);
    } catch (error) {
      toast(error.message || 'Unable to load directory settings.', { type: 'danger', title: 'Directory unavailable' });
      return;
    }
    if (!current) {
      toast('Configure the LDAP / Active Directory connection for this tenant first (master administrator).', { type: 'info', title: 'Directory not configured', delay: 6000 });
      return;
    }
    const roles = (store.state.meta.roles || []).filter((r) => !['core:master_administrator', 'core:tenant_administrator'].includes(r.id));
    const roleOptions = roles.map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(r.label || r.id)}</option>`).join('');
    const rowHtml = (mapping = {}) => `<div class="d-flex flex-wrap gap-2 align-items-center mb-2" data-mapping-row>
      <input class="form-control form-control-sm flex-grow-1" style="min-width:220px" data-map-group placeholder="AD group name or DN (e.g. TinyTickets-Agents)" value="${escapeHtml(mapping.group || '')}">
      <select class="form-select form-select-sm" style="max-width:260px" data-map-role><option value="">Select role…</option>${roleOptions}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-mapping aria-label="Remove mapping" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
    const modal = openModal({
      title: `AD group → role mappings — ${tenant.name}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
          <i class="bi bi-diagram-2 mt-1" aria-hidden="true"></i>
          <div>When a directory user signs in or is selected by an agent, their <code>${escapeHtml(current.groupAttribute || 'memberOf')}</code> groups are matched against these entries and the mapped tenant roles are applied automatically. Mappings match a full group DN or the group CN/name (case-insensitive). Manual role assignments are preserved. Directory users are never bulk-imported; only users who sign in or are added through an agent action are created. Privileged roles (master/tenant administrator) cannot be mapped here.</div>
        </div>
        <div class="small text-body-secondary mb-2">Directory scope: <span class="tt-mono">${escapeHtml(current.baseDn || '—')}</span> · default role when no mapping matches: <strong>${escapeHtml(current.defaultRole || 'app:tiny_tickets:service_requester')}</strong></div>
        <div data-mapping-rows>${(current.roleMappings || []).map(rowHtml).join('') || rowHtml({})}</div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-mapping><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add mapping</button>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-mappings><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save mappings</button>`,
    });
    Array.from(modal.el.querySelectorAll('[data-map-role]')).forEach((select, index) => {
      const mapping = (current.roleMappings || [])[index];
      if (mapping && mapping.role) select.value = mapping.role;
    });
    modal.el.addEventListener('click', async (event) => {
      if (event.target.closest('[data-add-mapping]')) {
        modal.el.querySelector('[data-mapping-rows]').insertAdjacentHTML('beforeend', rowHtml({}));
        return;
      }
      const remove = event.target.closest('[data-remove-mapping]');
      if (remove) {
        remove.closest('[data-mapping-row]')?.remove();
        return;
      }
      const save = event.target.closest('[data-save-mappings]');
      if (!save) return;
      const rows = Array.from(modal.el.querySelectorAll('[data-mapping-row]')).map((row) => ({
        group: row.querySelector('[data-map-group]').value.trim(),
        role: row.querySelector('[data-map-role]').value,
      })).filter((row) => row.group !== '' && row.role !== '');
      save.disabled = true;
      try {
        await dataSource.saveTenantDirectoryRoleMappings(tenant.id, rows);
        toast(`Saved ${rows.length} AD role mapping${rows.length === 1 ? '' : 's'} for ${tenant.name}.`, { type: 'success', title: 'Role mappings saved' });
        modal.hide();
      } catch (error) {
        toast(error.message || 'Unable to save role mappings.', { type: 'danger', title: 'Save failed' });
        save.disabled = false;
      }
    });
    modal.show();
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
        titleAttribute: current.titleAttribute || 'title',
        phoneAttribute: current.phoneAttribute || 'telephoneNumber',
        locationAttribute: current.locationAttribute || 'physicalDeliveryOfficeName',
        autoProvision: current.autoProvision !== false,
        defaultRole: current.defaultRole || 'app:tiny_tickets:service_requester',
        organisationName: current.organisationName || '',
        organisationAttribute: current.organisationAttribute ?? 'company',
        groupAttribute: current.groupAttribute || 'memberOf',
      } : {
        enabled: true, host: '', port: 389, encryption: 'starttls', tlsVerify: true, baseDn: '', bindDn: '', bindPassword: '',
        userFilter: '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
        nameAttribute: 'displayName', emailAttribute: 'mail', idAttribute: 'entryUUID',
        titleAttribute: 'title', phoneAttribute: 'telephoneNumber', locationAttribute: 'physicalDeliveryOfficeName',
        autoProvision: true, defaultRole: 'app:tiny_tickets:service_requester', organisationName: '', organisationAttribute: 'company', groupAttribute: 'memberOf',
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

  function downloadJson(filename, data) {
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => window.URL.revokeObjectURL(url), 1000);
  }

  function transferSummaryHtml(result) {
    const counts = Object.entries(result.counts || {}).filter(([, value]) => Number(value) > 0).map(([key, value]) => `<span class="tt-chip me-1 mb-1">${escapeHtml(key)}: ${escapeHtml(String(value))}</span>`).join('');
    return `
      <div class="alert ${result.dryRun ? 'alert-info' : 'alert-success'} small mb-2">
        <strong>${result.dryRun ? 'Validation passed (dry run — nothing was written).' : 'Import completed.'}</strong>
        ${result.tenant ? `<div class="mt-1">Target: <strong>${escapeHtml(result.tenant.name || '')}</strong>${result.tenant.slug ? ` (<span class="tt-mono">${escapeHtml(result.tenant.slug)}</span>)` : ''}</div>` : ''}
        <div class="mt-2">${counts || '<span class="text-body-secondary">No records to transfer.</span>'}</div>
        ${result.warnings && result.warnings.length ? `<ul class="mb-0 mt-2 ps-3">${result.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul>` : ''}
      </div>`;
  }

  function openTransferModal(kind, tenant = null) {
    const isClone = kind === 'clone';
    const title = isClone ? 'Clone tenant from bundle' : `Import bundle into ${tenant.name}`;
    const modal = openModal({
      title,
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `
        <div class="alert alert-warning small d-flex gap-2 align-items-start" role="note">
          <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
          <div>Bundles are integrity-checked JSON exports. They never contain password hashes, API tokens or LDAP bind secrets. Imported local users receive unguessable passwords and must have a password set by an administrator before signing in. Imported records are re-keyed and references remapped; master roles are stripped. ${isClone ? 'Cloning creates a brand-new tenant; if you cancel or an error occurs the new tenant is rolled back.' : 'Importing merges/upserts into this existing tenant; dry-run first to preview counts and warnings.'}</div>
        </div>
        ${isClone ? `<div class="row g-3 mb-3">
          <div class="col-md-6"><label class="form-label tt-label" for="transfer-name">New tenant name</label><input class="form-control" id="transfer-name" placeholder="e.g. Northwind (staging)"></div>
          <div class="col-md-6"><label class="form-label tt-label" for="transfer-slug">Slug (optional)</label><input class="form-control" id="transfer-slug" placeholder="northwind-staging"><div class="form-text">Lowercase letters, numbers and hyphens; leave blank to derive automatically.</div></div>
        </div>` : ''}
        <div class="mb-3">
          <label class="form-label tt-label" for="transfer-file">Bundle file</label>
          <input class="form-control" type="file" id="transfer-file" accept="application/json,.json">
          <div class="form-text">Or paste the export JSON below.</div>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="transfer-json">Bundle JSON</label>
          <textarea class="form-control tt-mono" id="transfer-json" rows="7" placeholder='{"format":"tiny-tickets-tenant","schemaVersion":1,...}'></textarea>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="transfer-users" checked><label class="form-check-label" for="transfer-users">Include users (unmatched by email)</label></div></div>
          <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="transfer-transactions" checked><label class="form-check-label" for="transfer-transactions">Include transactional records if bundle is full</label></div></div>
        </div>
        <div data-transfer-result></div>
        <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
          <button type="button" class="btn btn-outline-primary" data-transfer-action="validate"><i class="bi bi-search me-1" aria-hidden="true"></i>Validate (dry run)</button>
          <button type="button" class="btn btn-primary" data-transfer-action="run"><i class="bi ${isClone ? 'bi-copy' : 'bi-upload'} me-1" aria-hidden="true"></i>${isClone ? 'Clone tenant' : 'Run import'}</button>
        </div>`,
    });
    const fileInput = modal.el.querySelector('#transfer-file');
    const jsonInput = modal.el.querySelector('#transfer-json');
    const resultHost = modal.el.querySelector('[data-transfer-result]');
    fileInput.addEventListener('change', async () => {
      const file = fileInput.files && fileInput.files[0];
      if (!file) return;
      try {
        jsonInput.value = await file.text();
      } catch (error) {
        toast('Unable to read the selected file.', { type: 'danger' });
      }
    });
    const parseAndRead = () => {
      if (!jsonInput.value.trim()) {
        resultHost.innerHTML = '<div class="alert alert-danger small mb-0">Choose a bundle file or paste the export JSON first.</div>';
        return null;
      }
      try {
        return JSON.parse(jsonInput.value);
      } catch (error) {
        resultHost.innerHTML = '<div class="alert alert-danger small mb-0">The bundle is not valid JSON. Check that the whole export file was selected.</div>';
        return null;
      }
    };
    const runTransfer = async (dryRun) => {
      const bundle = parseAndRead();
      if (!bundle) return;
      const payload = {
        bundle,
        dryRun,
        includeUsers: modal.el.querySelector('#transfer-users').checked,
        includeTransactions: modal.el.querySelector('#transfer-transactions').checked,
      };
      if (isClone) {
        payload.name = modal.el.querySelector('#transfer-name').value.trim();
        payload.slug = modal.el.querySelector('#transfer-slug').value.trim();
      }
      const buttons = modal.el.querySelectorAll('[data-transfer-action]');
      buttons.forEach((b) => { b.disabled = true; });
      resultHost.innerHTML = '<div class="small text-body-secondary py-2"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Reading bundle…</div>';
      try {
        if (!dryRun) {
          const confirmed = await confirmDialog({
            title: isClone ? 'Clone tenant from this bundle?' : `Import bundle into ${tenant.name}?`,
            message: isClone
              ? 'A new isolated tenant and its records will be created. If importing fails partway, the new tenant and all partial data are purged automatically.'
              : 'Records will be merged into this tenant with new identifiers. Existing users are matched by email; groups by code; CIs by CI number. This changes data in the selected tenant.',
            confirmLabel: isClone ? 'Clone tenant' : 'Run import',
            variant: 'primary',
            iconName: isClone ? 'bi-copy' : 'bi-upload',
          });
          if (!confirmed) {
            buttons.forEach((b) => { b.disabled = false; });
            resultHost.innerHTML = '';
            return;
          }
        }
        const result = isClone
          ? await dataSource.cloneTenant(payload)
          : await dataSource.importTenant(tenant.id, payload);
        resultHost.innerHTML = transferSummaryHtml(result);
        if (!dryRun) {
          toast(isClone
            ? `Tenant “${result.tenant?.name || 'copy'}” created from bundle.`
            : `Bundle merged into “${result.tenant?.name || tenant.name}”.`, { type: 'success', title: isClone ? 'Tenant cloned' : 'Import complete', delay: 7000 });
          await refreshContext();
          await loadTenants();
        }
      } catch (error) {
        resultHost.innerHTML = `<div class="alert alert-danger small mb-0"><strong>Transfer failed.</strong><div class="mt-1">${escapeHtml(error.message || 'The bundle could not be processed.')}</div></div>`;
      } finally {
        buttons.forEach((b) => { b.disabled = false; });
      }
    };
    modal.el.addEventListener('click', (event) => {
      const button = event.target.closest('[data-transfer-action]');
      if (!button) return;
      runTransfer(button.dataset.transferAction === 'validate');
    });
    modal.show();
  }

  async function exportTenant(tenant, mode, button) {
    setButtonLoading(button, true, '');
    try {
      const bundle = await dataSource.exportTenant(tenant.id, { mode, attachments: '1' });
      const stamp = new Date().toISOString().slice(0, 10);
      downloadJson(`${tenant.slug}-${mode}-${stamp}.json`, bundle);
      toast(`${mode === 'full' ? 'Full data' : 'Configuration blueprint'} for “${tenant.name}” exported. Secrets were excluded.`, { type: 'success', title: 'Export ready', delay: 6000 });
    } catch (error) {
      toast(error.message || 'Unable to export the tenant.', { type: 'danger', title: 'Export failed' });
      setButtonLoading(button, false);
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

  async function loadPlugins() {
    const card = shell.app.querySelector('#workspace-plugins-card');
    const host = shell.app.querySelector('#workspace-plugins-host');
    if (!card || !host) return;
    try {
      const result = await dataSource.listWorkspacePlugins();
      if (!result?.canManage) { card.hidden = true; return; }
      card.hidden = false;
      const plugins = result.plugins || [];
      host.innerHTML = plugins.length ? `<div class="tt-plugin-grid">${plugins.map((plugin) => `<div class="tt-plugin-card" data-plugin-id="${escapeHtml(plugin.id)}">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
          <div class="min-w-0">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong>${escapeHtml(plugin.brand || plugin.label || plugin.id)}</strong>${plugin.enabled ? badge('Enabled', 'success', 'bi-check2-circle') : badge('Disabled', 'secondary', 'bi-slash-circle')}</div>
            <p class="small text-body-secondary mb-0">${escapeHtml(plugin.description || '')}</p>
          </div>
          <button type="button" class="btn btn-sm ${plugin.enabled ? 'btn-outline-danger' : 'btn-primary'}" data-action="toggle-plugin" data-plugin-id="${escapeHtml(plugin.id)}" data-enabled="${plugin.enabled ? '1' : '0'}"><i class="bi ${plugin.enabled ? 'bi-slash-circle' : 'bi-check2-circle'} me-1" aria-hidden="true"></i>${plugin.enabled ? 'Disable' : 'Enable'}</button>
        </div>
      </div>`).join('')}</div>` : '<span class="small text-body-secondary">No workspace plugins are available.</span>';
    } catch (error) {
      card.hidden = true;
    }
  }

  async function togglePlugin(button) {
    const pluginId = button.dataset.pluginId;
    const enable = button.dataset.enabled !== '1';
    setButtonLoading(button, true, enable ? 'Enabling…' : 'Disabling…');
    try {
      await dataSource.updateWorkspacePlugin(pluginId, enable);
      await refreshContext();
      toast(`${pluginId === 'scope_crepe' ? 'Scope Crepe' : pluginId} ${enable ? 'enabled' : 'disabled'} for this workspace.`, { type: 'success', title: 'Workspace plugin updated' });
      await loadPlugins();
    } catch (error) {
      toast(error.message || 'Unable to update workspace plugin.', { type: 'danger', title: 'Plugin update failed' });
      setButtonLoading(button, false);
    }
  }

  async function toggleStrictFourEyes(button) {
    const tenantId = button.dataset.tenantId || store.state.tenant?.id || currentTenant.id || '';
    if (!tenantId) return;
    const enable = button.dataset.strict !== '1';
    setButtonLoading(button, true, enable ? 'Enabling…' : 'Disabling…');
    try {
      const updated = await dataSource.updateTenant(tenantId, { strictFourEyes: enable });
      const control = shell.app.querySelector('#workspace-approval-policy-control');
      if (control) control.innerHTML = approvalPolicyControlHtml(Boolean(updated?.strictFourEyes ?? enable));
      await refreshContext();
      toast(`Strict four-eyes approvals ${enable ? 'enabled' : 'disabled'} for this workspace.`, { type: 'success', title: 'Approval policy updated' });
    } catch (error) {
      toast(error.message || 'Unable to update the approval policy.', { type: 'danger', title: 'Approval policy failed' });
      setButtonLoading(button, false);
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'toggle-plugin') { togglePlugin(button); return; }
    if (action === 'toggle-strict-four-eyes') { toggleStrictFourEyes(button); return; }
    if (action === 'add-tenant') openCreate();
    else if (action === 'add-demo-tenant') openCreateDemo();
    else if (action === 'clone-bundle') openTransferModal('clone');
    else if (action === 'export-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) exportTenant(tenant, button.dataset.mode || 'blueprint', button);
    } else if (action === 'import-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) openTransferModal('import', tenant);
    } else if (action === 'delete-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) deleteTenant(tenant);
    }
    else if (action === 'edit-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) openEdit(tenant);
    } else if (action === 'switch-tenant') {
      const tenant = findTenant(button.dataset.tenantId);
      if (tenant) switchTenant(tenant, button);
    }
  });

  await loadTenants();
  await loadPlugins();
}
