/**
 * Tenant administration. Master administrators manage every tenant and switch
 * the active workspace; tenant administrators can edit only their own
 * organisation settings (branding, timezone and service desk contact email).
 */
import { coreDataSource as dataSource } from './data.js';
import { renderTableSkeleton, renderAlert, renderChip, renderCardHead } from '../components.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { openFormModal, openModal } from '../modal.js';
import { toTenantRow } from '../../transformers/view-models.js';
import { escapeHtml, badge, toast, setButtonLoading, confirmDialog } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { t } from '../../i18n/messages.js';

function approvalPolicyControlHtml(strict) {
  const enabled = Boolean(strict);
  return `<button type="button" class="btn ${enabled ? 'btn-primary' : 'btn-outline-secondary'}" data-action="toggle-strict-four-eyes" data-strict="${enabled ? '1' : '0'}" aria-pressed="${enabled ? 'true' : 'false'}"><i class="bi ${enabled ? 'bi-shield-check' : 'bi-shield-slash'} me-1" aria-hidden="true"></i>${escapeHtml(t(enabled ? 'pages.tenants.strictFourEyesOn' : 'pages.tenants.strictFourEyesOff'))}</button>`;
}

export async function renderTenantsPage(navCtx) {
  const isPlatform = store.isPlatformAdmin();
  const isMaster = store.isMasterAdmin();
  const currentTenant = store.state.tenant || {};
  const currentLabel = currentTenant.name
    ? `${currentTenant.name}${currentTenant.slug ? ` (${currentTenant.slug})` : ''}`
    : '';
  const shell = renderShell({
    path: '/admin/tenants',
    title: isPlatform ? t('pages.tenants.title') : t('shell.workspaceSettings'),
    subtitle: isPlatform
      ? `${currentLabel ? `${t('pages.tenants.currentWorkspace', { label: currentLabel })}` : ''}${t('pages.tenants.subtitleMaster')}`
      : t('pages.tenants.subtitleTenant'),
    actionsHtml: isPlatform ? `<button type="button" class="btn btn-outline-secondary" data-action="clone-bundle"><i class="bi bi-copy me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.cloneFromBundle'))}</button> ${isMaster ? `<button type="button" class="btn btn-outline-secondary" data-action="add-demo-tenant"><i class="bi bi-stars me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.addDemoTenant'))}</button> ` : ''}<button type="button" class="btn btn-primary" data-action="add-tenant"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.addTenant'))}</button>` : '',
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-buildings", contentHtml: `<div>${isPlatform
          ? `${escapeHtml(t('pages.tenants.introMasterBefore'))}<strong>${escapeHtml(t('pages.tenants.introMasterStrong'))}</strong>${escapeHtml(t('pages.tenants.introMasterAfter'))}`
          : escapeHtml(t('pages.tenants.introTenant'))}</div>` })}
      <section class="tt-card mb-4" aria-labelledby="workspace-plugins-title" id="workspace-plugins-card" hidden>
        ${renderCardHead({ titleHtml: `<i class="bi bi-puzzle" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.workspacePluginsTitle'))}`, subtitleHtml: escapeHtml(t('pages.tenants.workspacePluginsSubtitle')), headingId: "workspace-plugins-title" })}
        <div class="tt-card-body" id="workspace-plugins-host"></div>
      </section>
      <section class="tt-card mb-4" aria-labelledby="workspace-approval-policy-title" id="workspace-approval-policy-card">
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.approvalPolicyTitle'))}`, subtitleHtml: escapeHtml(t('pages.tenants.approvalPolicySubtitle')), headingId: "workspace-approval-policy-title" })}
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div class="small text-body-secondary tt-max-w-62rem">
              <strong class="text-body">${escapeHtml(t('pages.tenants.strictFourEyesTitle'))}</strong><br>
              ${escapeHtml(t('pages.tenants.strictFourEyesHelpBefore'))}<em>${escapeHtml(t('pages.tenants.strictFourEyesSelfApproved'))}</em>${escapeHtml(t('pages.tenants.strictFourEyesHelpAfter'))}
            </div>
            <div id="workspace-approval-policy-control">${approvalPolicyControlHtml(currentTenant.strictFourEyes)}</div>
          </div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="tenants-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-buildings" aria-hidden="true"></i>${escapeHtml(t(isPlatform ? 'pages.tenants.workspacesTitle' : 'pages.tenants.yourWorkspaceTitle'))}`, subtitleHtml: escapeHtml(t('pages.tenants.tableCardSubtitle')), headingId: "tenants-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="tenants-table-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  let rows = [];

  function renderTable() {
    const host = shell.app.querySelector('#tenants-table-host');
    if (!host) return;
    host.innerHTML = `<table id="tenants-table" aria-label="${escapeHtml(t('shell.tenants'))}"></table>`;
    const columns = [
      {
        field: 'name',
        title: t('pages.tenants.colTenant'),
        sortable: true,
        formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} ${row.isCurrent ? renderChip({ className: "ms-1", contentHtml: `<i class="bi bi-check2-circle" aria-hidden="true"></i>${escapeHtml(t('pages.changes.tabCurrent'))}` }) : ''}${/demo/i.test(row.name) || /demo/i.test(row.slug) ? `${renderChip({ className: "ms-1", contentHtml: `${badge(t('pages.tenants.demoBadge'), 'warning', 'bi-stars')}` })}` : ''}</span><span class="tt-cell-sub"><span class="tt-mono">${escapeHtml(row.slug)}</span></span>`,
      },
      {
        field: 'supportEmail',
        title: t('pages.tenants.colSupportEmail'),
        sortable: false,
        formatter: (value) => value ? `<span class="fw-normal">${escapeHtml(value)}</span>` : `<span class="text-body-secondary">${escapeHtml(t('pages.tenants.notSet'))}</span>`,
      },
      {
        field: 'timezoneLabel',
        title: t('pages.tenants.colTimezone'),
        sortable: false,
        cell: { renderer: 'chip', icon: 'bi-globe2' },
      },
      {
        field: 'brandColor',
        title: t('pages.tenants.colBrandColor'),
        sortable: false,
        formatter: (value) => `<span class="d-inline-flex align-items-center gap-2"><span class="tt-color-swatch" style="background:${escapeHtml(value)};"></span><span class="tt-mono">${escapeHtml(value)}</span></span>`,
      },
      {
        field: 'createdLabel',
        title: t('pages.tenants.colCreated'),
        sortable: false,
        cell: { renderer: 'muted' },
      },
      {
        field: 'id',
        title: '',
        align: 'right',
        sortable: false,
        formatter: (value, row) => `<span class="tt-row-actions">
          ${isMaster && !row.isCurrent ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="switch-tenant" data-tenant-id="${escapeHtml(row.id)}" title="${escapeHtml(t('pages.tenants.switchTitle'))}"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.useWorkspace'))}</button>` : ''}
          <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="export-tenant" data-mode="blueprint" data-tenant-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.tenants.exportLayoutAria', { name: row.name }))}" title="${escapeHtml(t('pages.tenants.exportBlueprintTitle'))}"><i class="bi bi-box-arrow-up" aria-hidden="true"></i></button>
          ${isMaster ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="export-tenant" data-mode="full" data-tenant-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.tenants.exportFullAria', { name: row.name }))}" title="${escapeHtml(t('pages.tenants.exportFullTitle'))}"><i class="bi bi-database-down" aria-hidden="true"></i></button>` : ''}
          ${isPlatform ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="import-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.tenants.importIntoAria', { name: row.name }))}" title="${escapeHtml(t('pages.tenants.importTitle'))}"><i class="bi bi-upload" aria-hidden="true"></i></button>` : ''}
          <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: row.name }))}" title="${escapeHtml(t('pages.tenants.editTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
          ${isPlatform && !row.isCurrent ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-tenant" data-tenant-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.routing.deleteAria', { name: row.name }))}" title="${escapeHtml(t('pages.tenants.deleteTitle'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}
        </span>`,
      },
    ];
    initDataTable('#tenants-table', {
      entityLabel: t('pages.tenants.entity'),
      data: rows,
      pageSize: 10,
      pagination: rows.length > 10,
      search: rows.length > 6,
      searchPlaceholder: t('pages.tenants.searchPlaceholder'),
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
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.tenants.unableLoad'));
    }
  }

  const findTenant = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: t('pages.tenants.addTenant'),
        formName: 'tenant',
        values: { supportEmail: '', timezone: 'UTC', brandColor: '#4f8cff', strictFourEyes: false, domains: '', logoUrl: '', loginMessage: '', adminName: '', adminEmail: '', adminPassword: '' },
        context: { isCreate: true },
        submitLabel: t('pages.tenants.createTenant'),
        busyLabel: t('pages.tenants.creatingTenant'),
        onSubmit: async (values) => dataSource.createTenant(values),
      });
      if (created) {
        toast(t('pages.tenants.createdToast', { name: created.name }), { type: 'success', title: t('pages.tenants.createdTitle'), delay: 6000 });
        await refreshContext();
        await loadTenants();
      }
    } catch (error) {
      toast(error.message || t('pages.tenants.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') });
    }
  }

  async function openEdit(tenant) {
    try {
      const updated = await openFormModal({
        title: t('pages.routing.editAria', { name: tenant.name }),
        formName: 'tenant',
        values: {
          name: tenant.name,
          slug: tenant.slug,
          supportEmail: tenant.supportEmail || '',
          timezone: tenant.timezone,
          brandColor: tenant.brandColor || '#4f8cff',
          strictFourEyes: Boolean(tenant.strictFourEyes),
          domains: Array.isArray(tenant.domains) ? tenant.domains.join('\n') : '',
          logoUrl: tenant.logoUrl || '',
          loginMessage: tenant.loginMessage || '',
        },
        context: { isCreate: false },
        submitLabel: t('pages.tenants.saveTenant'),
        busyLabel: t('pages.tenants.savingTenant'),
        onSubmit: async (values) => dataSource.updateTenant(tenant.id, values),
      });
      if (updated) {
        toast(t('pages.tenants.updatedToast', { name: updated.name }), { type: 'success', title: t('pages.tenants.savedTitle') });
        await refreshContext();
        if (updated.id === store.state.tenant.id) {
          await renderTenantsPage(navCtx);
        } else {
          await loadTenants();
        }
      }
    } catch (error) {
      toast(error.message || t('pages.tenants.saveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function openCreateDemo() {
    const confirmed = await confirmDialog({
      title: t('pages.tenants.createDemoConfirmTitle'),
      message: t('pages.tenants.createDemoConfirmMessage'),
      confirmLabel: t('pages.tenants.createDemoConfirmLabel'),
      variant: 'primary',
      iconName: 'bi-stars',
    });
    if (!confirmed) return;
    const button = shell.actionsEl.querySelector('[data-action="add-demo-tenant"]');
    setButtonLoading(button, true, t('pages.tenants.seedingDemo'));
    try {
      const result = await dataSource.createDemoTenant();
      const demo = result.demo || {};
      const login = demo.login || { email: 'demo@northwind.example', password: 'demo' };
      toast(t('pages.tenants.demoCreatedToast', { email: login.email, password: login.password }), { type: 'success', title: t('pages.tenants.demoReadyTitle'), delay: 8000 });
      await refreshContext();
      await loadTenants();
    } catch (error) {
      toast(error.message || t('pages.tenants.demoCreateFailed'), { type: 'danger', title: t('pages.tenants.demoFailedTitle'), delay: 6500 });
    } finally {
      if (button) setButtonLoading(button, false);
    }
  }

  async function deleteTenant(tenant) {
    const confirmed = await confirmDialog({
      title: t('pages.tenants.deleteConfirmTitle', { name: tenant.name }),
      message: t('pages.tenants.deleteConfirmMessage', { slug: tenant.slug }),
      confirmLabel: t('pages.tenants.deleteConfirmLabel'),
      variant: 'danger',
      iconName: 'bi-trash',
    });
    if (!confirmed) return;
    try {
      await dataSource.deleteTenant(tenant.id, { confirmSlug: tenant.slug });
      toast(t('pages.tenants.deletedToast', { name: tenant.name }), { type: 'success', title: t('pages.tenants.deletedTitle') });
      await refreshContext();
      await loadTenants();
    } catch (error) {
      toast(error.message || t('pages.tenants.deleteFailedMessage'), { type: 'danger', title: t('pages.routing.deleteFailedTitle') });
    }
  }

  async function openRoleMappings(tenant) {
    let current = null;
    try {
      current = await dataSource.getTenantDirectory(tenant.id);
    } catch (error) {
      toast(error.message || t('pages.tenants.directoryLoadFailed'), { type: 'danger', title: t('pages.tenants.directoryUnavailableTitle') });
      return;
    }
    if (!current) {
      toast(t('pages.tenants.directoryNotConfiguredMessage'), { type: 'info', title: t('pages.tenants.directoryNotConfiguredTitle'), delay: 6000 });
      return;
    }
    const roles = (store.state.meta.roles || []).filter((r) => !['core:master_administrator', 'core:platform_administrator', 'core:tenant_administrator'].includes(r.id));
    const roleOptions = roles.map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(r.label || r.id)}</option>`).join('');
    const rowHtml = (mapping = {}) => `<div class="d-flex flex-wrap gap-2 align-items-center mb-2" data-mapping-row>
      <input class="form-control form-control-sm flex-grow-1 tt-min-w-220"  data-map-group placeholder="${escapeHtml(t('pages.tenants.adGroupPlaceholder'))}" value="${escapeHtml(mapping.group || '')}">
      <select class="form-select form-select-sm tt-max-w-260"  data-map-role><option value="">${escapeHtml(t('pages.tenants.selectRole'))}</option>${roleOptions}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-mapping aria-label="${escapeHtml(t('pages.tenants.removeMappingAria'))}" title="${escapeHtml(t('pages.tenants.removeMappingTitle'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
    const modal = openModal({
      title: t('pages.tenants.roleMappingsTitle', { tenant: tenant.name }),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        ${renderAlert({ tone: "info", icon: "bi-diagram-2", contentHtml: `<div>${escapeHtml(t('pages.tenants.roleMappingsInfoBefore'))}<code>${escapeHtml(current.groupAttribute || 'memberOf')}</code>${escapeHtml(t('pages.tenants.roleMappingsInfoAfter'))}</div>` })}
        <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.tenants.directoryScopeLabel'))}<span class="tt-mono">${escapeHtml(current.baseDn || '-')}</span>${escapeHtml(t('pages.tenants.directoryDefaultRoleLabel'))}<strong>${escapeHtml(current.defaultRole || 'app:tiny_tickets:service_requester')}</strong></div>
        <div data-mapping-rows>${(current.roleMappings || []).map(rowHtml).join('') || rowHtml({})}</div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-mapping><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.addMapping'))}</button>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-mappings><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.saveMappings'))}</button>`,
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
        const savedBody = rows.length === 1
          ? t('pages.tenants.roleMappingsSavedOne', { count: rows.length, tenant: tenant.name })
          : t('pages.tenants.roleMappingsSavedMany', { count: rows.length, tenant: tenant.name });
        toast(savedBody, { type: 'success', title: t('pages.tenants.roleMappingsSavedTitle') });
        modal.hide();
      } catch (error) {
        toast(error.message || t('pages.tenants.roleMappingsSaveFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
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
        title: t('pages.tenants.directoryModalTitle', { tenant: tenant.name }),
        formName: 'directory',
        size: 'modal-xl',
        values,
        context: { isCreate: !current },
        submitLabel: t('pages.tenants.saveDirectory'),
        busyLabel: t('pages.tenants.savingDirectory'),
        onSubmit: async (payload) => dataSource.saveTenantDirectory(tenant.id, payload),
      });
      if (saved) {
        toast(t('pages.tenants.directorySavedToast', { tenant: tenant.name }), { type: 'success', title: t('pages.tenants.directorySavedTitle') });
      }
    } catch (error) {
      toast(error.message || t('pages.tenants.directorySaveFailed'), { type: 'danger', title: t('pages.tenants.directoryFailedTitle') });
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
    const counts = Object.entries(result.counts || {}).filter(([, value]) => Number(value) > 0).map(([key, value]) => `${renderChip({ className: "me-1 mb-1", contentHtml: `${escapeHtml(key)}: ${escapeHtml(String(value))}` })}`).join('');
    return `
      <div class="alert ${result.dryRun ? 'alert-info' : 'alert-success'} small mb-2">
        <strong>${escapeHtml(t(result.dryRun ? 'pages.tenants.dryRunPassed' : 'pages.tenants.importCompleted'))}</strong>
        ${result.tenant ? `<div class="mt-1">${escapeHtml(t('pages.tenants.targetLabel'))}<strong>${escapeHtml(result.tenant.name || '')}</strong>${result.tenant.slug ? ` (<span class="tt-mono">${escapeHtml(result.tenant.slug)}</span>)` : ''}</div>` : ''}
        <div class="mt-2">${counts || `<span class="text-body-secondary">${escapeHtml(t('pages.tenants.noRecordsToTransfer'))}</span>`}</div>
        ${result.warnings && result.warnings.length ? `<ul class="mb-0 mt-2 ps-3">${result.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul>` : ''}
      </div>`;
  }

  function openTransferModal(kind, tenant = null) {
    const isClone = kind === 'clone';
    const title = isClone ? t('pages.tenants.cloneModalTitle') : t('pages.tenants.importModalTitle', { tenant: tenant.name });
    const modal = openModal({
      title,
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `
        ${renderAlert({ tone: "warning", icon: "bi-shield-lock", contentHtml: `<div>${escapeHtml(t('pages.tenants.transferWarningPrefix'))} ${escapeHtml(t(isClone ? 'pages.tenants.transferWarningClone' : 'pages.tenants.transferWarningImport'))}</div>` })}
        ${isClone ? `<div class="row g-3 mb-3">
          <div class="col-md-6"><label class="form-label tt-label" for="transfer-name">${escapeHtml(t('pages.tenants.newTenantName'))}</label><input class="form-control" id="transfer-name" placeholder="${escapeHtml(t('pages.tenants.newTenantNamePlaceholder'))}"></div>
          <div class="col-md-6"><label class="form-label tt-label" for="transfer-slug">${escapeHtml(t('pages.tenants.slugOptional'))}</label><input class="form-control" id="transfer-slug" placeholder="${escapeHtml(t('pages.tenants.slugPlaceholder'))}"><div class="form-text">${escapeHtml(t('pages.tenants.slugHelp'))}</div></div>
        </div>` : ''}
        <div class="mb-3">
          <label class="form-label tt-label" for="transfer-file">${escapeHtml(t('pages.tenants.bundleFile'))}</label>
          <input class="form-control" type="file" id="transfer-file" accept="application/json,.json">
          <div class="form-text">${escapeHtml(t('pages.tenants.pasteJsonHelp'))}</div>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="transfer-json">${escapeHtml(t('pages.tenants.bundleJson'))}</label>
          <textarea class="form-control tt-mono" id="transfer-json" rows="7" placeholder="${escapeHtml(t('pages.tenants.bundleJsonPlaceholder'))}"></textarea>
        </div>
        <div class="row g-3 mb-3">
          <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="transfer-users" checked><label class="form-check-label" for="transfer-users">${escapeHtml(t('pages.tenants.includeUsers'))}</label></div></div>
          <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="transfer-transactions" checked><label class="form-check-label" for="transfer-transactions">${escapeHtml(t('pages.tenants.includeTransactions'))}</label></div></div>
        </div>
        <div data-transfer-result></div>
        <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>
          <button type="button" class="btn btn-outline-primary" data-transfer-action="validate"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tenants.validateDryRun'))}</button>
          <button type="button" class="btn btn-primary" data-transfer-action="run"><i class="bi ${isClone ? 'bi-copy' : 'bi-upload'} me-1" aria-hidden="true"></i>${escapeHtml(t(isClone ? 'pages.tenants.cloneTenant' : 'pages.tenants.runImport'))}</button>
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
        toast(t('pages.tenants.fileReadFailed'), { type: 'danger' });
      }
    });
    const parseAndRead = () => {
      if (!jsonInput.value.trim()) {
        resultHost.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: escapeHtml(t('pages.tenants.chooseBundleFirst')) });
        return null;
      }
      try {
        return JSON.parse(jsonInput.value);
      } catch (error) {
        resultHost.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: escapeHtml(t('pages.tenants.invalidBundleJson')) });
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
      resultHost.innerHTML = `<div class="small text-body-secondary py-2"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.tenants.readingBundle'))}</div>`;
      try {
        if (!dryRun) {
          const confirmed = await confirmDialog({
            title: isClone ? t('pages.tenants.cloneConfirmTitle') : t('pages.tenants.importConfirmTitle', { tenant: tenant.name }),
            message: isClone
              ? t('pages.tenants.cloneConfirmMessage')
              : t('pages.tenants.importConfirmMessage'),
            confirmLabel: t(isClone ? 'pages.tenants.cloneTenant' : 'pages.tenants.runImport'),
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
            ? t('pages.tenants.cloneToast', { name: result.tenant?.name || t('catalogue.fields.copySuffix') })
            : t('pages.tenants.importToast', { name: result.tenant?.name || tenant.name }), { type: 'success', title: isClone ? t('pages.tenants.clonedTitle') : t('pages.tenants.importCompleteTitle'), delay: 7000 });
          await refreshContext();
          await loadTenants();
        }
      } catch (error) {
        resultHost.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `<strong>${escapeHtml(t('pages.tenants.transferFailedTitle'))}</strong><div class="mt-1">${escapeHtml(error.message || t('pages.tenants.transferFailedMessage'))}</div>` });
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
      toast(t(mode === 'full' ? 'pages.tenants.exportFullToast' : 'pages.tenants.exportBlueprintToast', { name: tenant.name }), { type: 'success', title: t('pages.tenants.exportReadyTitle'), delay: 6000 });
    } catch (error) {
      toast(error.message || t('pages.tenants.exportFailedMessage'), { type: 'danger', title: t('pages.tenants.exportFailedTitle') });
      setButtonLoading(button, false);
    }
  }

  async function switchTenant(tenant, button) {
    setButtonLoading(button, true, t('pages.tenants.switching'));
    try {
      const context = await dataSource.switchTenant(tenant.id);
      store.applyContext(context);
      dataSource.clearFormCache();
      toast(t('pages.tenants.switchedToast', { tenant: context.tenant.name }), { type: 'success', title: t('pages.tenants.switchedTitle') });
      await renderTenantsPage(navCtx);
    } catch (error) {
      setButtonLoading(button, false);
      toast(error.message || t('pages.tenants.switchFailedMessage'), { type: 'danger', title: t('pages.tenants.switchFailedTitle') });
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
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong>${escapeHtml(plugin.brand || plugin.label || plugin.id)}</strong>${plugin.enabled ? badge(t('pages.tenants.pluginEnabled'), 'success', 'bi-check2-circle') : badge(t('pages.tenants.pluginDisabled'), 'secondary', 'bi-slash-circle')}</div>
            <p class="small text-body-secondary mb-0">${escapeHtml(plugin.description || '')}</p>
          </div>
          <button type="button" class="btn btn-sm ${plugin.enabled ? 'btn-outline-danger' : 'btn-primary'}" data-action="toggle-plugin" data-plugin-id="${escapeHtml(plugin.id)}" data-enabled="${plugin.enabled ? '1' : '0'}"><i class="bi ${plugin.enabled ? 'bi-slash-circle' : 'bi-check2-circle'} me-1" aria-hidden="true"></i>${escapeHtml(t(plugin.enabled ? 'pages.tenants.disable' : 'pages.tenants.enable'))}</button>
        </div>
      </div>`).join('')}</div>` : `<span class="small text-body-secondary">${escapeHtml(t('pages.tenants.noPlugins'))}</span>`;
    } catch (error) {
      card.hidden = true;
    }
  }

  async function togglePlugin(button) {
    const pluginId = button.dataset.pluginId;
    const enable = button.dataset.enabled !== '1';
    setButtonLoading(button, true, t(enable ? 'pages.tenants.enabling' : 'pages.tenants.disabling'));
    try {
      await dataSource.updateWorkspacePlugin(pluginId, enable);
      await refreshContext();
      toast(t(enable ? 'pages.tenants.pluginEnabledToast' : 'pages.tenants.pluginDisabledToast', { plugin: pluginId === 'scope_crepe' ? 'Scope Crepe' : pluginId }), { type: 'success', title: t('pages.tenants.pluginUpdatedTitle') });
      await loadPlugins();
    } catch (error) {
      toast(error.message || t('pages.tenants.pluginUpdateFailed'), { type: 'danger', title: t('pages.tenants.pluginUpdateFailedTitle') });
      setButtonLoading(button, false);
    }
  }

  async function toggleStrictFourEyes(button) {
    const tenantId = button.dataset.tenantId || store.state.tenant?.id || currentTenant.id || '';
    if (!tenantId) return;
    const enable = button.dataset.strict !== '1';
    setButtonLoading(button, true, t(enable ? 'pages.tenants.enabling' : 'pages.tenants.disabling'));
    try {
      const updated = await dataSource.updateTenant(tenantId, { strictFourEyes: enable });
      const control = shell.app.querySelector('#workspace-approval-policy-control');
      if (control) control.innerHTML = approvalPolicyControlHtml(Boolean(updated?.strictFourEyes ?? enable));
      await refreshContext();
      toast(t(enable ? 'pages.tenants.strictFourEyesEnabledToast' : 'pages.tenants.strictFourEyesDisabledToast'), { type: 'success', title: t('pages.tenants.approvalPolicyUpdatedTitle') });
    } catch (error) {
      toast(error.message || t('pages.tenants.approvalPolicyUpdateFailed'), { type: 'danger', title: t('pages.tenants.approvalPolicyFailedTitle') });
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
