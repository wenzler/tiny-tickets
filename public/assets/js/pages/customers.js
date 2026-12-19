/**
 * Customer organisations, contacts, sites and contracts/entitlements.
 * Directory-backed contacts appear here lazily after they sign in or are
 * selected/logged by an agent (never by bulk directory import).
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';

const TABS = [
  { id: 'organisations', label: 'Organisations', icon: 'bi-buildings' },
  { id: 'contacts', label: 'Contacts', icon: 'bi-person-rolodex' },
  { id: 'sites', label: 'Sites', icon: 'bi-geo-alt' },
  { id: 'contracts', label: 'Contracts', icon: 'bi-file-earmark-text' },
];

function statusBadge(status) {
  const tone = status === 'active' ? 'success' : status === 'draft' ? 'info' : status === 'expired' ? 'warning' : 'secondary';
  return badge(status, tone, status === 'active' ? 'bi-check-circle' : 'bi-dash-circle');
}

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
  const canManageCustomers = store.can('app:tiny_tickets:customers.manage');
  const canManageContracts = store.can('app:tiny_tickets:contracts.manage');
  const shell = renderShell({
    path: '/customers',
    title: 'Customers',
    subtitle: 'Client organisations, contacts, sites and contracts. Directory users become contacts on demand when they log in or an agent logs a request for them.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/admin/users"><i class="bi bi-people me-1" aria-hidden="true"></i>Tenant users</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading customers...</div></div>',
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
      organisations: canManageCustomers ? '<button type="button" class="btn btn-primary btn-sm" data-action="new-organisation"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New organisation</button>' : '',
      contacts: canManageCustomers ? '<button type="button" class="btn btn-primary btn-sm" data-action="new-contact"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New contact</button>' : '',
      sites: canManageCustomers ? '<button type="button" class="btn btn-primary btn-sm" data-action="new-site"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New site</button>' : '',
      contracts: canManageContracts ? '<button type="button" class="btn btn-primary btn-sm" data-action="new-contract"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New contract</button>' : '',
    };
    return `<div class="d-flex justify-content-end mb-3">${actions[activeTab] || ''}</div>`;
  }

  function organisationColumns() {
    const columns = [
      {
        field: 'name', title: 'Organisation', sortable: true, class: 'tt-col-org',
        formatter: (value, o) => `<div data-customer-org-card="${escapeHtml(o.id)}">
          <div class="fw-semibold">${escapeHtml(o.name)} ${o.source === 'ldap' ? badge('LDAP scope', 'info', 'bi-diagram-2') : ''}</div>
          <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(o.code || '-')}</span>${o.directoryScope ? ` &middot; scope ${escapeHtml(o.directoryScope)}` : ''}</div>
          ${o.description ? `<div class="small text-body-secondary mt-1">${escapeHtml(o.description)}</div>` : ''}
        </div>`,
      },
      {
        field: 'accountManagerName', title: 'Account manager', sortable: true, class: 'tt-col-manager',
        formatter: (value, o) => o.accountManagerName ? escapeHtml(o.accountManagerName) : '<span class="text-body-secondary">Unassigned</span>',
      },
      {
        field: 'contactCount', title: 'Relationships', sortable: false, class: 'tt-col-counts',
        formatter: (value, o) => `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-person-rolodex" aria-hidden="true"></i>Contacts: ${escapeHtml(String(o.contactCount ?? 0))}</span>
          <span><i class="bi bi-geo-alt" aria-hidden="true"></i>Sites: ${escapeHtml(String(o.siteCount ?? 0))}</span>
          <span><i class="bi bi-file-earmark-text" aria-hidden="true"></i>Contracts: ${escapeHtml(String(o.contractCount ?? 0))}</span>
        </div>`,
      },
      {
        field: 'status', title: 'Status', sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, o) => statusBadge(o.status),
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, o) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-organisation" data-id="${escapeHtml(o.id)}" aria-label="Edit ${escapeHtml(o.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>`,
      });
    }
    return columns;
  }

  function contactColumns() {
    const columns = [
      {
        field: 'name', title: 'Contact', sortable: true, class: 'tt-col-contact',
        formatter: (value, c) => `<div data-customer-contact-card="${escapeHtml(c.id)}">
          <div class="fw-semibold">${escapeHtml(c.name)} ${c.vip ? badge('VIP', 'warning', 'bi-star-fill') : ''} ${c.source === 'ldap' ? badge('LDAP', 'info', 'bi-diagram-2') : ''}</div>
          <div class="tt-cell-sub">${escapeHtml(c.email)}</div>
        </div>`,
      },
      {
        field: 'organisationName', title: 'Organisation', sortable: true, class: 'tt-col-org',
        formatter: (value, c) => escapeHtml(c.organisationName || orgName(c.organisationId)),
      },
      {
        field: 'jobTitle', title: 'Role / contact', sortable: true, class: 'tt-col-role',
        formatter: (value, c) => `<div class="small">${escapeHtml(c.jobTitle || '-')}</div>
          <div class="small text-body-secondary">${escapeHtml([c.phone, c.location].filter(Boolean).join(' - ') || '')}</div>`,
      },
      {
        field: 'userName', title: 'Tenant user', sortable: true, class: 'tt-col-user',
        formatter: (value, c) => c.userName ? escapeHtml(c.userName) : '<span class="text-body-secondary small">Not linked</span>',
      },
      {
        field: 'active', title: 'Status', sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, c) => c.active ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-pause-circle'),
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, c) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contact" data-id="${escapeHtml(c.id)}" aria-label="Edit ${escapeHtml(c.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>`,
      });
    }
    return columns;
  }

  function siteColumns() {
    const columns = [
      {
        field: 'name', title: 'Site', sortable: true, class: 'tt-col-site',
        formatter: (value, s) => `<div data-customer-site-card="${escapeHtml(s.id)}">
          <div class="fw-semibold">${escapeHtml(s.name)}</div>
          ${s.address ? `<div class="small text-body-secondary">${escapeHtml(s.address)}</div>` : ''}
        </div>`,
      },
      {
        field: 'organisationName', title: 'Organisation', sortable: true, class: 'tt-col-org',
        formatter: (value, s) => escapeHtml(s.organisationName || orgName(s.organisationId)),
      },
      {
        field: 'location', title: 'Location', sortable: true, class: 'tt-col-location',
        formatter: (value, s) => `<span class="small">${escapeHtml([s.location, s.country].filter(Boolean).join(', ') || '-')}</span>`,
      },
      {
        field: 'timezone', title: 'Timezone / hours', sortable: true, class: 'tt-col-hours',
        formatter: (value, s) => `<div class="small">${escapeHtml(s.timezone || 'Inherit tenant')}</div><div class="small text-body-secondary">${escapeHtml(s.serviceHours || '')}</div>`,
      },
      {
        field: 'active', title: 'Status', sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, s) => s.active ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-pause-circle'),
      },
    ];
    if (canManageCustomers) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, s) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-site" data-id="${escapeHtml(s.id)}" aria-label="Edit ${escapeHtml(s.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>`,
      });
    }
    return columns;
  }

  function contractColumns() {
    const columns = [
      {
        field: 'name', title: 'Contract', sortable: true, class: 'tt-col-contract',
        formatter: (value, c) => `<div data-customer-contract-card="${escapeHtml(c.id)}">
          <div class="fw-semibold">${escapeHtml(c.name)}</div>
          <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(c.reference)}</span></div>
        </div>`,
      },
      {
        field: 'organisationName', title: 'Organisation', sortable: true, class: 'tt-col-org',
        formatter: (value, c) => escapeHtml(c.organisationName || orgName(c.organisationId)),
      },
      {
        field: 'startDate', title: 'Term', sortable: true, class: 'tt-col-term',
        formatter: (value, c) => c.startDate || c.endDate ? `<span class="small">${escapeHtml(c.startDate || '-')} -> ${escapeHtml(c.endDate || 'open')}</span>` : '<span class="text-body-secondary">No dates</span>',
      },
      {
        field: 'serviceHours', title: 'Entitlement', sortable: false, class: 'tt-col-entitlement',
        formatter: (value, c) => `<div class="small">
          ${c.incidentResponseMinutes || c.incidentResolutionMinutes ? `<div>Response: ${escapeHtml(String(c.incidentResponseMinutes ?? '-'))} min &middot; Resolution: ${escapeHtml(String(c.incidentResolutionMinutes ?? '-'))} min</div>` : ''}
          ${c.serviceHours ? `<div>${escapeHtml(c.serviceHours)}</div>` : ''}
          ${c.availabilityTarget ? `<div>${escapeHtml(c.availabilityTarget)}</div>` : ''}
          ${c.coveredAssetCount ? `<div class="text-body-secondary">${escapeHtml(String(c.coveredAssetCount))} covered CI${c.coveredAssetCount === 1 ? '' : 's'}</div>` : '<div class="text-body-secondary">Covers all CIs</div>'}
        </div>`,
      },
      {
        field: 'status', title: 'Status', sortable: true, class: 'tt-col-status', width: 120,
        formatter: (value, c) => statusBadge(c.status),
      },
    ];
    if (canManageContracts) {
      columns.push({
        field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
        formatter: (value, c) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contract" data-id="${escapeHtml(c.id)}" aria-label="Edit ${escapeHtml(c.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>`,
      });
    }
    return columns;
  }

  const emptyState = (icon, title, text) => `<div class="tt-empty text-center py-5"><i class="bi ${icon} fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">${title}</div><div class="small text-body-secondary">${text}</div></div>`;

  function render() {
    const counts = { organisations: data.organisations.length, contacts: data.contacts.length, sites: data.sites.length, contracts: data.contracts.length };
    const tabs = TABS.map((t) => `<button type="button" class="tt-change-tab${activeTab === t.id ? ' active' : ''}" data-customer-tab="${t.id}" role="tab" aria-selected="${activeTab === t.id ? 'true' : 'false'}"><i class="bi ${t.icon}" aria-hidden="true"></i>${escapeHtml(t.label)} <span class="tt-change-tab-count">${escapeHtml(String(counts[t.id]))}</span></button>`).join('');
    const rows = data[activeTab] || [];
    const configs = {
      organisations: {
        icon: 'bi-buildings', entity: 'organisations', search: 'Search organisations...', columns: organisationColumns,
        emptyTitle: 'No customer organisations yet', emptyText: 'Add an organisation, or it is created automatically when a directory user signs in / is selected by an agent.',
        rowAttributes: (o) => ({ 'data-customer-org-id': o.id }),
      },
      contacts: {
        icon: 'bi-person-rolodex', entity: 'contacts', search: 'Search contacts...', columns: contactColumns,
        emptyTitle: 'No customer contacts yet', emptyText: 'Directory users are added only when they log in or an agent selects/logs a request for them.',
        rowAttributes: (c) => ({ 'data-customer-contact-id': c.id }),
      },
      sites: {
        icon: 'bi-geo-alt', entity: 'sites', search: 'Search sites...', columns: siteColumns,
        emptyTitle: 'No customer sites yet', emptyText: 'Record offices and data centre locations for customer contacts and CIs.',
        rowAttributes: (s) => ({ 'data-customer-site-id': s.id }),
      },
      contracts: {
        icon: 'bi-file-earmark-text', entity: 'contracts', search: 'Search contracts...', columns: contractColumns,
        emptyTitle: 'No customer contracts yet', emptyText: 'Define support hours, availability targets and incident SLA overrides per customer organisation.',
        rowAttributes: (c) => ({ 'data-customer-contract-id': c.id }),
      },
    };
    const cfg = configs[activeTab];
    const tableId = `customers-${activeTab}-table`;
    const body = rows.length ? `<table id="${tableId}" aria-label="Customer ${activeTab}"></table>` : emptyState(cfg.icon, cfg.emptyTitle, cfg.emptyText);
    shell.contentEl.innerHTML = `<div class="tt-change-tabs" role="tablist" aria-label="Customer sections">${tabs}</div>${renderToolbar()}<section class="tt-card${rows.length ? ' tt-table-card' : ''}"><div class="${rows.length ? 'tt-card-body tt-card-body-flush' : 'tt-card-body p-0'}">${body}</div></section>`;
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
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load customers');
    }
  }

  async function openOrganisation(org = null) {
    try {
      const saved = await openFormModal({
        title: org ? `Edit ${org.name}` : 'New customer organisation', formName: 'customer_organisation',
        values: orgValues(org), submitLabel: org ? 'Save organisation' : 'Create organisation',
        onSubmit: async (values) => (org ? dataSource.updateCustomerOrganisation(org.id, values) : dataSource.createCustomerOrganisation(values)),
      });
      if (saved) {
        if (saved.pending) { toast('Organisation change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Organisation "${saved.name}" saved.`, { type: 'success', title: 'Organisation saved' }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || 'Unable to save the organisation.', { type: 'danger', title: 'Save failed' }); }
  }

  async function openContact(contact = null) {
    if (!data.organisations.length) {
      toast('Create a customer organisation first.', { type: 'info', title: 'Organisation required' });
      return;
    }
    try {
      const saved = await openFormModal({
        title: contact ? `Edit ${contact.name}` : 'New customer contact', formName: 'customer_contact', size: 'modal-lg',
        values: contactValues(contact), submitLabel: contact ? 'Save contact' : 'Create contact',
        onSubmit: async (values) => (contact ? dataSource.updateCustomerContact(contact.id, values) : dataSource.createCustomerContact(values)),
      });
      if (saved) {
        if (saved.pending) { toast('Contact change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Contact "${saved.name}" saved.`, { type: 'success', title: 'Contact saved' }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || 'Unable to save the contact.', { type: 'danger', title: 'Save failed' }); }
  }

  async function openSite(site = null) {
    if (!data.organisations.length) {
      toast('Create a customer organisation first.', { type: 'info', title: 'Organisation required' });
      return;
    }
    try {
      const saved = await openFormModal({
        title: site ? `Edit ${site.name}` : 'New customer site', formName: 'customer_site', size: 'modal-lg',
        values: siteValues(site), submitLabel: site ? 'Save site' : 'Create site',
        onSubmit: async (values) => (site ? dataSource.updateCustomerSite(site.id, values) : dataSource.createCustomerSite(values)),
      });
      if (saved) {
        if (saved.pending) { toast('Site change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Site "${saved.name}" saved.`, { type: 'success', title: 'Site saved' }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || 'Unable to save the site.', { type: 'danger', title: 'Save failed' }); }
  }

  async function openContract(contract = null) {
    if (!data.organisations.length) {
      toast('Create a customer organisation first.', { type: 'info', title: 'Organisation required' });
      return;
    }
    try {
      const saved = await openFormModal({
        title: contract ? `Edit ${contract.name}` : 'New customer contract', formName: 'customer_contract', size: 'modal-xl',
        values: contractValues(contract), submitLabel: contract ? 'Save contract' : 'Create contract',
        onSubmit: async (values) => (contract ? dataSource.updateContract(contract.id, values) : dataSource.createContract(values)),
      });
      if (saved) {
        if (saved.pending) { toast('Contract change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Contract "${saved.name}" saved.`, { type: 'success', title: 'Contract saved' }); await refreshContext(); await load(); }
      }
    } catch (error) { toast(error.message || 'Unable to save the contract.', { type: 'danger', title: 'Save failed' }); }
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
