/**
 * Customer organisations, contacts, sites and contracts/entitlements.
 * Directory-backed contacts appear here lazily after they sign in or are
 * selected/logged by an agent (never by bulk directory import).
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { initDataTable } from '../../ui/table.js';
import { renderEmptyState } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';

const TABS = [
  { id: 'organisations', labelKey: 'pages.customers.tabOrganisations', icon: 'bi-buildings' },
  { id: 'contacts', labelKey: 'pages.customers.tabContacts', icon: 'bi-person-rolodex' },
  { id: 'sites', labelKey: 'pages.customers.tabSites', icon: 'bi-geo-alt' },
  { id: 'contracts', labelKey: 'pages.customers.tabContracts', icon: 'bi-file-earmark-text' },
];

function orgValues(org) {
  return {
    name: org?.name || '', code: org?.code || '', status: org?.status || 'active',
    accountManagerId: org?.accountManagerId || '', description: org?.description || '',
  };
}
function contactValues(contact) {
  return {
    organisationId: contact?.organisationId || '',
    userId: contact?.userId || '',
    name: contact?.name || '', email: contact?.email || '',
    jobTitle: contact?.jobTitle || '', phone: contact?.phone || '', location: contact?.location || '',
    preferredContactMethod: contact?.preferredContactMethod || 'email',
    vip: Boolean(contact?.vip), active: contact ? contact.active !== false : true, notes: contact?.notes || '',
  };
}
function siteValues(site) {
  return {
    organisationId: site?.organisationId || '', name: site?.name || '', country: site?.country || '',
    location: site?.location || '', timezone: site?.timezone || '', address: site?.address || '',
    serviceHours: site?.serviceHours || '', active: site ? site.active !== false : true,
  };
}
function contractValues(contract) {
  return {
    organisationId: contract?.organisationId || '', name: contract?.name || '', reference: contract?.reference || '',
    status: contract?.status || 'active', ownerId: contract?.ownerId || '',
    startDate: contract?.startDate || '', endDate: contract?.endDate || '',
    serviceHours: contract?.serviceHours || '', availabilityTarget: contract?.availabilityTarget || '',
    incidentResponseMinutes: contract?.incidentResponseMinutes ?? '',
    incidentResolutionMinutes: contract?.incidentResolutionMinutes ?? '',
    coveredAssetIds: Array.isArray(contract?.coveredAssetIds) ? [...contract.coveredAssetIds] : [],
    notes: contract?.notes || '',
  };
}

export async function renderCustomersPage(navCtx) {
  const customerManageFallback = ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:customers.manage'];
  const contractManageFallback = ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:contracts.manage'];
  const canManageCustomers = canOperation('customer_organisation', 'create', null, { capabilityFallback: customerManageFallback });
  const canManageContracts = canOperation('contract', 'create', null, { capabilityFallback: contractManageFallback });
  const shell = renderShell({
    path: '/customers',
    title: t('nav.customers'),
    subtitle: t('pages.customers.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/admin/users"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.customers.tenantUsers'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.customers.loading'))}</div></div>`,
  });

  let activeTab = 'organisations';
  let data = { organisations: [], contacts: [], sites: [], contracts: [] };

  async function refreshContext() {
    try {
      const context = await dataSource.getContext();
      store.applyContext(context);
      dataSource.clearFormCache();
    } catch (error) {
      /* context refresh is best-effort */
    }
  }

  function orgName(id) {
    return data.organisations.find((o) => o.id === id)?.name || '-';
  }

  function renderToolbar() {
    const actions = {
      organisations: canManageCustomers ? `<button type="button" class="btn btn-primary btn-sm" data-action="new-organisation"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.customers.newOrganisation'))}</button>` : '',
      contacts: canManageCustomers ? `<button type="button" class="btn btn-primary btn-sm" data-action="new-contact"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.customers.newContact'))}</button>` : '',
      sites: canManageCustomers ? `<button type="button" class="btn btn-primary btn-sm" data-action="new-site"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.customers.newSite'))}</button>` : '',
      contracts: canManageContracts ? `<button type="button" class="btn btn-primary btn-sm" data-action="new-contract"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.customers.newContract'))}</button>` : '',
    };
    return `<div class="d-flex justify-content-end mb-3">${actions[activeTab] || ''}</div>`;
  }

  function organisationColumns() {
    const columns = [
      {
        field: 'name', title: t('pages.customers.colOrganisation'), sortable: true, class: 'tt-col-org',
        formatter: (value, o) => `<div data-customer-org-card="${escapeHtml(o.id)}">
          <div class="fw-semibold">${escapeHtml(o.name)} ${o.source === 'ldap' ? badge(t('pages.customers.ldapScope'), 'info', 'bi-diagram-2') : ''}</div>
          <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(o.code || '-')}</span>${o.directoryScope ? ` - ${escapeHtml(t('pages.customers.directoryScope', { scope: o.directoryScope }))}` : ''}</div>
          ${o.description ? `<div class="small text-body-secondary mt-1">${escapeHtml(o.description)}</div>` : ''}
        </div>`,
      },
      {
        field: 'accountManagerName', title: t('pages.customers.colAccountManager'), sortable: true, class: 'tt-col-manager',
        formatter: (value, o) => o.accountManagerName ? escapeHtml(o.accountManagerName) : `<span class="text-body-secondary">${escapeHtml(t('pages.problemDetail.unassigned'))}</span>`,
      },
      {
        field: 'contactCount', title: t('pages.customers.colRelationships'), sortable: false, class: 'tt-col-counts',
        formatter: (value, o) => `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-person-rolodex" aria-hidden="true"></i>${escapeHtml(t('pages.customers.contactsCount', { count: o.contactCount ?? 0 }))}</span>
          <span><i class="bi bi-geo-alt" aria-hidden="true"></i>${escapeHtml(t('pages.customers.sitesCount', { count: o.siteCount ?? 0 }))}</span>
          <span><i class="bi bi-file-earmark-text" aria-hidden="true"></i>${escapeHtml(t('pages.customers.contractsCount', { count: o.contractCount ?? 0 }))}</span>
        </div>`,
      },
      {
        field: 'status', title: t('pages.problems.colStatus'), sortable: true, class: 'tt-col-status', width: 120,
        cell: { renderer: 'customer.status' },
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, o) => (canOperation('customer_organisation', 'update', o, { capabilityFallback: customerManageFallback }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-organisation" data-id="${escapeHtml(o.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: o.name }))}" title="${escapeHtml(t('pages.problemDetail.actionEdit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''),
      });
    }
    return columns;
  }

  function contactColumns() {
    const columns = [
      {
        field: 'name', title: t('pages.customers.colContact'), sortable: true, class: 'tt-col-contact',
        formatter: (value, c) => `<div data-customer-contact-card="${escapeHtml(c.id)}">
          <div class="fw-semibold">${escapeHtml(c.name)} ${c.vip ? badge('VIP', 'warning', 'bi-star-fill') : ''} ${c.source === 'ldap' ? badge('LDAP', 'info', 'bi-diagram-2') : ''}</div>
          <div class="tt-cell-sub">${escapeHtml(c.email)}</div>
        </div>`,
      },
      {
        field: 'organisationName', title: t('pages.customers.colOrganisation'), sortable: true, class: 'tt-col-org',
        formatter: (value, c) => escapeHtml(c.organisationName || orgName(c.organisationId)),
      },
      {
        field: 'jobTitle', title: t('pages.customers.colRole'), sortable: true, class: 'tt-col-role',
        formatter: (value, c) => `<div class="small">${escapeHtml(c.jobTitle || '-')}</div>
          <div class="small text-body-secondary">${escapeHtml([c.phone, c.location].filter(Boolean).join(' - ') || '')}</div>`,
      },
      {
        field: 'userName', title: t('pages.customers.colTenantUser'), sortable: true, class: 'tt-col-user',
        formatter: (value, c) => c.userName ? escapeHtml(c.userName) : `<span class="text-body-secondary small">${escapeHtml(t('pages.customers.notLinked'))}</span>`,
      },
      {
        field: 'active', title: t('pages.problems.colStatus'), sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, c) => c.active ? badge(t('pages.groups.active'), 'success', 'bi-check-circle') : badge(t('pages.groups.inactive'), 'secondary', 'bi-pause-circle'),
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, c) => (canOperation('customer_contact', 'update', c, { capabilityFallback: customerManageFallback }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contact" data-id="${escapeHtml(c.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: c.name }))}" title="${escapeHtml(t('pages.problemDetail.actionEdit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''),
      });
    }
    return columns;
  }

  function siteColumns() {
    const columns = [
      {
        field: 'name', title: t('pages.customers.colSite'), sortable: true, class: 'tt-col-site',
        formatter: (value, s) => `<div data-customer-site-card="${escapeHtml(s.id)}">
          <div class="fw-semibold">${escapeHtml(s.name)}</div>
          ${s.address ? `<div class="small text-body-secondary">${escapeHtml(s.address)}</div>` : ''}
        </div>`,
      },
      {
        field: 'organisationName', title: t('pages.customers.colOrganisation'), sortable: true, class: 'tt-col-org',
        formatter: (value, s) => escapeHtml(s.organisationName || orgName(s.organisationId)),
      },
      {
        field: 'location', title: t('pages.customers.colLocation'), sortable: true, class: 'tt-col-location',
        formatter: (value, s) => `<span class="small">${escapeHtml([s.location, s.country].filter(Boolean).join(', ') || '-')}</span>`,
      },
      {
        field: 'timezone', title: t('pages.customers.colTimezoneHours'), sortable: true, class: 'tt-col-hours',
        formatter: (value, s) => `<div class="small">${escapeHtml(s.timezone || t('pages.customers.inheritTenant'))}</div><div class="small text-body-secondary">${escapeHtml(s.serviceHours || '')}</div>`,
      },
      {
        field: 'active', title: t('pages.problems.colStatus'), sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, s) => s.active ? badge(t('pages.groups.active'), 'success', 'bi-check-circle') : badge(t('pages.groups.inactive'), 'secondary', 'bi-pause-circle'),
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, s) => (canOperation('customer_site', 'update', s, { capabilityFallback: customerManageFallback }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-site" data-id="${escapeHtml(s.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: s.name }))}" title="${escapeHtml(t('pages.problemDetail.actionEdit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''),
      });
    }
    return columns;
  }

  function contractColumns() {
    const columns = [
      {
        field: 'name', title: t('pages.customers.colContract'), sortable: true, class: 'tt-col-contract',
        formatter: (value, c) => `<div data-customer-contract-card="${escapeHtml(c.id)}">
          <div class="fw-semibold">${escapeHtml(c.name)}</div>
          <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(c.reference)}</span></div>
        </div>`,
      },
      {
        field: 'organisationName', title: t('pages.customers.colOrganisation'), sortable: true, class: 'tt-col-org',
        formatter: (value, c) => escapeHtml(c.organisationName || orgName(c.organisationId)),
      },
      {
        field: 'startDate', title: t('pages.customers.colTerm'), sortable: true, class: 'tt-col-term',
        formatter: (value, c) => c.startDate || c.endDate ? `<span class="small">${escapeHtml(c.startDate || '-')} -> ${escapeHtml(c.endDate || t('pages.customers.termOpen'))}</span>` : `<span class="text-body-secondary">${escapeHtml(t('pages.customers.noDates'))}</span>`,
      },
      {
        field: 'serviceHours', title: t('pages.customers.colEntitlement'), sortable: false, class: 'tt-col-entitlement',
        formatter: (value, c) => `<div class="small">
          ${c.incidentResponseMinutes || c.incidentResolutionMinutes ? `<div>${escapeHtml(t('pages.customers.responseResolution', { response: c.incidentResponseMinutes ?? '-', resolution: c.incidentResolutionMinutes ?? '-' }))}</div>` : ''}
          ${c.serviceHours ? `<div>${escapeHtml(c.serviceHours)}</div>` : ''}
          ${c.availabilityTarget ? `<div>${escapeHtml(c.availabilityTarget)}</div>` : ''}
          ${c.coveredAssetCount ? `<div class="text-body-secondary">${escapeHtml(t(c.coveredAssetCount === 1 ? 'pages.customers.coveredCiOne' : 'pages.customers.coveredCiMany', { count: c.coveredAssetCount }))}</div>` : `<div class="text-body-secondary">${escapeHtml(t('pages.customers.coversAllCis'))}</div>`}
        </div>`,
      },
      {
        field: 'status', title: t('pages.problems.colStatus'), sortable: true, class: 'tt-col-status', width: 120,
        cell: { renderer: 'customer.status' },
      },
    ];
    if (canManageContracts) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, c) => (canOperation('contract', 'update', c, { capabilityFallback: contractManageFallback }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contract" data-id="${escapeHtml(c.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: c.name }))}" title="${escapeHtml(t('pages.problemDetail.actionEdit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''),
      });
    }
    return columns;
  }

  const emptyState = (icon, title, text) => renderEmptyState({ icon, contentHtml: `<div class="fw-semibold mb-1">${escapeHtml(title)}</div><div class="small text-body-secondary">${escapeHtml(text)}</div>`, className: 'py-2' });

  function render() {
    const counts = { organisations: data.organisations.length, contacts: data.contacts.length, sites: data.sites.length, contracts: data.contracts.length };
    const tabs = TABS.map((tab) => `<button type="button" class="tt-change-tab${activeTab === tab.id ? ' active' : ''}" data-customer-tab="${tab.id}" role="tab" aria-selected="${activeTab === tab.id ? 'true' : 'false'}"><i class="bi ${tab.icon}" aria-hidden="true"></i>${escapeHtml(t(tab.labelKey))} <span class="tt-change-tab-count">${escapeHtml(String(counts[tab.id]))}</span></button>`).join('');
    const rows = data[activeTab] || [];
    const configs = {
      organisations: {
        icon: 'bi-buildings', entity: t('pages.customers.entityOrganisations'), search: t('pages.customers.searchOrganisations'), tableAria: t('pages.customers.tableAriaOrganisations'), columns: organisationColumns,
        emptyTitle: t('pages.customers.emptyOrganisationsTitle'), emptyText: t('pages.customers.emptyOrganisationsText'),
        rowAttributes: (o) => ({ 'data-customer-org-id': o.id }),
      },
      contacts: {
        icon: 'bi-person-rolodex', entity: t('pages.customers.entityContacts'), search: t('pages.customers.searchContacts'), tableAria: t('pages.customers.tableAriaContacts'), columns: contactColumns,
        emptyTitle: t('pages.customers.emptyContactsTitle'), emptyText: t('pages.customers.emptyContactsText'),
        rowAttributes: (c) => ({ 'data-customer-contact-id': c.id }),
      },
      sites: {
        icon: 'bi-geo-alt', entity: t('pages.customers.entitySites'), search: t('pages.customers.searchSites'), tableAria: t('pages.customers.tableAriaSites'), columns: siteColumns,
        emptyTitle: t('pages.customers.emptySitesTitle'), emptyText: t('pages.customers.emptySitesText'),
        rowAttributes: (s) => ({ 'data-customer-site-id': s.id }),
      },
      contracts: {
        icon: 'bi-file-earmark-text', entity: t('pages.customers.entityContracts'), search: t('pages.customers.searchContracts'), tableAria: t('pages.customers.tableAriaContracts'), columns: contractColumns,
        emptyTitle: t('pages.customers.emptyContractsTitle'), emptyText: t('pages.customers.emptyContractsText'),
        rowAttributes: (c) => ({ 'data-customer-contract-id': c.id }),
      },
    };
    const cfg = configs[activeTab];
    const tableId = `customers-${activeTab}-table`;
    const body = rows.length ? `<table id="${tableId}" aria-label="${escapeHtml(cfg.tableAria)}"></table>` : emptyState(cfg.icon, cfg.emptyTitle, cfg.emptyText);
    shell.contentEl.innerHTML = `<div class="tt-change-tabs" role="tablist" aria-label="${escapeHtml(t('pages.customers.sectionsAria'))}">${tabs}</div>${renderToolbar()}<section class="tt-card tt-table-card"><div class="${rows.length ? 'tt-card-body tt-card-body-flush' : 'tt-card-body'}">${body}</div></section>`;
    if (rows.length) {
      initDataTable(`#${tableId}`, {
        data: rows,
        tableClass: 'tt-table-stack',
        entityLabel: cfg.entity,
        searchPlaceholder: cfg.search,
        pagination: rows.length > 10,
        rowAttributes: cfg.rowAttributes,
        columns: cfg.columns(),
      });
    }
  }

  async function load() {
    try {
      const [organisations, contacts, sites, contracts] = await Promise.all([
        dataSource.listCustomerOrganisations(),
        dataSource.listCustomerContacts(),
        dataSource.listCustomerSites(),
        dataSource.listContracts(),
      ]);
      data = { organisations: organisations || [], contacts: contacts || [], sites: sites || [], contracts: contracts || [] };
      if (navCtx.isCurrent()) render();
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.customers.unableLoad'));
    }
  }

  async function openOrganisation(org = null) {
    try {
      const saved = await openFormModal({
        title: org ? t('pages.routing.editAria', { name: org.name }) : t('pages.customers.newOrganisationTitle'), formName: 'customer_organisation',
        values: orgValues(org), submitLabel: org ? t('pages.customers.saveOrganisation') : t('pages.customers.createOrganisation'),
        onSubmit: async (values) => (org ? dataSource.updateCustomerOrganisation(org.id, values) : dataSource.createCustomerOrganisation(values)),
      });
      if (saved) {
        if (saved.pending) { toast(t('pages.customers.organisationPendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.customers.organisationSavedToast', { name: saved.name }), { type: 'success', title: t('pages.customers.organisationSavedTitle') }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || t('pages.customers.saveOrganisationFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') }); }
  }

  async function openContact(contact = null) {
    if (!data.organisations.length) {
      toast(t('pages.customers.createOrganisationFirst'), { type: 'info', title: t('pages.customers.organisationRequiredTitle') });
      return;
    }
    try {
      const saved = await openFormModal({
        title: contact ? t('pages.routing.editAria', { name: contact.name }) : t('pages.customers.newContactTitle'), formName: 'customer_contact', size: 'modal-lg',
        values: contactValues(contact), submitLabel: contact ? t('pages.customers.saveContact') : t('pages.customers.createContact'),
        onSubmit: async (values) => (contact ? dataSource.updateCustomerContact(contact.id, values) : dataSource.createCustomerContact(values)),
      });
      if (saved) {
        if (saved.pending) { toast(t('pages.customers.contactPendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.customers.contactSavedToast', { name: saved.name }), { type: 'success', title: t('pages.customers.contactSavedTitle') }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || t('pages.customers.saveContactFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') }); }
  }

  async function openSite(site = null) {
    if (!data.organisations.length) {
      toast(t('pages.customers.createOrganisationFirst'), { type: 'info', title: t('pages.customers.organisationRequiredTitle') });
      return;
    }
    try {
      const saved = await openFormModal({
        title: site ? t('pages.routing.editAria', { name: site.name }) : t('pages.customers.newSiteTitle'), formName: 'customer_site', size: 'modal-lg',
        values: siteValues(site), submitLabel: site ? t('pages.customers.saveSite') : t('pages.customers.createSite'),
        onSubmit: async (values) => (site ? dataSource.updateCustomerSite(site.id, values) : dataSource.createCustomerSite(values)),
      });
      if (saved) {
        if (saved.pending) { toast(t('pages.customers.sitePendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.customers.siteSavedToast', { name: saved.name }), { type: 'success', title: t('pages.customers.siteSavedTitle') }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || t('pages.customers.saveSiteFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') }); }
  }

  async function openContract(contract = null) {
    if (!data.organisations.length) {
      toast(t('pages.customers.createOrganisationFirst'), { type: 'info', title: t('pages.customers.organisationRequiredTitle') });
      return;
    }
    try {
      const saved = await openFormModal({
        title: contract ? t('pages.routing.editAria', { name: contract.name }) : t('pages.customers.newContractTitle'), formName: 'customer_contract', size: 'modal-xl',
        values: contractValues(contract), submitLabel: contract ? t('pages.customers.saveContract') : t('pages.customers.createContract'),
        onSubmit: async (values) => (contract ? dataSource.updateContract(contract.id, values) : dataSource.createContract(values)),
      });
      if (saved) {
        if (saved.pending) { toast(t('pages.customers.contractPendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.customers.contractSavedToast', { name: saved.name }), { type: 'success', title: t('pages.customers.contractSavedTitle') }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || t('pages.customers.saveContractFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') }); }
  }

  shell.app.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-customer-tab]');
    if (tab) {
      activeTab = tab.dataset.customerTab;
      render();
      return;
    }
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    const id = button.dataset.id;
    if (action === 'new-organisation') openOrganisation(null);
    else if (action === 'new-contact') openContact(null);
    else if (action === 'new-site') openSite(null);
    else if (action === 'new-contract') openContract(null);
    else if (action === 'edit-organisation') openOrganisation(data.organisations.find((o) => o.id === id) || null);
    else if (action === 'edit-contact') openContact(data.contacts.find((c) => c.id === id) || null);
    else if (action === 'edit-site') openSite(data.sites.find((s) => s.id === id) || null);
    else if (action === 'edit-contract') openContract(data.contracts.find((c) => c.id === id) || null);
  });

  await load();
}
