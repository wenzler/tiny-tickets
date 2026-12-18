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
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading customers…</div></div>',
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
    return data.organisations.find((o) => o.id === id)?.name || '—';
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

  function organisationsHtml() {
    const rows = data.organisations;
    if (!rows.length) return '<div class="tt-empty text-center py-5"><i class="bi bi-buildings fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No customer organisations yet</div><div class="small text-body-secondary">Add an organisation, or it is created automatically when a directory user signs in / is selected by an agent.</div></div>';
    return `<div class="table-responsive"><table class="table align-middle mb-0" aria-label="Customer organisations"><thead><tr><th>Organisation</th><th>Account manager</th><th>Contacts</th><th>Sites</th><th>Contracts</th><th>Status</th><th></th></tr></thead><tbody>${rows.map((o) => `
      <tr data-customer-org-id="${escapeHtml(o.id)}">
        <td><div class="fw-semibold">${escapeHtml(o.name)} ${o.source === 'ldap' ? badge('LDAP scope', 'info', 'bi-diagram-2') : ''}</div><div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(o.code || '—')}</span>${o.directoryScope ? ` · scope ${escapeHtml(o.directoryScope)}` : ''}</div>${o.description ? `<div class="small text-body-secondary mt-1">${escapeHtml(o.description)}</div>` : ''}</td>
        <td>${o.accountManagerName ? escapeHtml(o.accountManagerName) : '<span class="text-body-secondary">Unassigned</span>'}</td>
        <td>${escapeHtml(String(o.contactCount ?? 0))}</td>
        <td>${escapeHtml(String(o.siteCount ?? 0))}</td>
        <td>${escapeHtml(String(o.contractCount ?? 0))}</td>
        <td>${statusBadge(o.status)}</td>
        <td class="text-end">${canManageCustomers ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-organisation" data-id="${escapeHtml(o.id)}" aria-label="Edit ${escapeHtml(o.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`;
  }

  function contactsHtml() {
    const rows = data.contacts;
    if (!rows.length) return '<div class="tt-empty text-center py-5"><i class="bi bi-person-rolodex fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No customer contacts yet</div><div class="small text-body-secondary">Directory users are added only when they log in or an agent selects/logs a request for them.</div></div>';
    return `<div class="table-responsive"><table class="table align-middle mb-0" aria-label="Customer contacts"><thead><tr><th>Contact</th><th>Organisation</th><th>Role / contact</th><th>Tenant user</th><th>Status</th><th></th></tr></thead><tbody>${rows.map((c) => `
      <tr data-customer-contact-id="${escapeHtml(c.id)}">
        <td><div class="fw-semibold">${escapeHtml(c.name)} ${c.vip ? badge('VIP', 'warning', 'bi-star-fill') : ''} ${c.source === 'ldap' ? badge('LDAP', 'info', 'bi-diagram-2') : ''}</div><div class="tt-cell-sub">${escapeHtml(c.email)}</div></td>
        <td>${escapeHtml(c.organisationName || orgName(c.organisationId))}</td>
        <td><div class="small">${escapeHtml(c.jobTitle || '—')}</div><div class="small text-body-secondary">${escapeHtml([c.phone, c.location].filter(Boolean).join(' · ') || '')}</div></td>
        <td>${c.userName ? escapeHtml(c.userName) : '<span class="text-body-secondary small">Not linked</span>'}</td>
        <td>${c.active ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-pause-circle')}</td>
        <td class="text-end">${canManageCustomers ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contact" data-id="${escapeHtml(c.id)}" aria-label="Edit ${escapeHtml(c.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`;
  }

  function sitesHtml() {
    const rows = data.sites;
    if (!rows.length) return '<div class="tt-empty text-center py-5"><i class="bi bi-geo-alt fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No customer sites yet</div><div class="small text-body-secondary">Record offices and data centre locations for customer contacts and CIs.</div></div>';
    return `<div class="table-responsive"><table class="table align-middle mb-0" aria-label="Customer sites"><thead><tr><th>Site</th><th>Organisation</th><th>Location</th><th>Timezone / hours</th><th>Status</th><th></th></tr></thead><tbody>${rows.map((s) => `
      <tr data-customer-site-id="${escapeHtml(s.id)}">
        <td><div class="fw-semibold">${escapeHtml(s.name)}</div>${s.address ? `<div class="small text-body-secondary">${escapeHtml(s.address)}</div>` : ''}</td>
        <td>${escapeHtml(s.organisationName || orgName(s.organisationId))}</td>
        <td><span class="small">${escapeHtml([s.location, s.country].filter(Boolean).join(', ') || '—')}</span></td>
        <td><div class="small">${escapeHtml(s.timezone || 'Inherit tenant')}</div><div class="small text-body-secondary">${escapeHtml(s.serviceHours || '')}</div></td>
        <td>${s.active ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-pause-circle')}</td>
        <td class="text-end">${canManageCustomers ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-site" data-id="${escapeHtml(s.id)}" aria-label="Edit ${escapeHtml(s.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`;
  }

  function contractsHtml() {
    const rows = data.contracts;
    if (!rows.length) return '<div class="tt-empty text-center py-5"><i class="bi bi-file-earmark-text fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No customer contracts yet</div><div class="small text-body-secondary">Define support hours, availability targets and incident SLA overrides per customer organisation.</div></div>';
    return `<div class="table-responsive"><table class="table align-middle mb-0" aria-label="Customer contracts"><thead><tr><th>Contract</th><th>Organisation</th><th>Term</th><th>Entitlement</th><th>Status</th><th></th></tr></thead><tbody>${rows.map((c) => `
      <tr data-customer-contract-id="${escapeHtml(c.id)}">
        <td><div class="fw-semibold">${escapeHtml(c.name)}</div><div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(c.reference)}</span></div></td>
        <td>${escapeHtml(c.organisationName || orgName(c.organisationId))}</td>
        <td class="small">${c.startDate || c.endDate ? `${escapeHtml(c.startDate || '—')} → ${escapeHtml(c.endDate || 'open')}` : '<span class="text-body-secondary">No dates</span>'}</td>
        <td class="small">${c.incidentResponseMinutes || c.incidentResolutionMinutes ? `<div>Response: ${escapeHtml(String(c.incidentResponseMinutes ?? '—'))} min · Resolution: ${escapeHtml(String(c.incidentResolutionMinutes ?? '—'))} min</div>` : ''}${c.serviceHours ? `<div>${escapeHtml(c.serviceHours)}</div>` : ''}${c.availabilityTarget ? `<div>${escapeHtml(c.availabilityTarget)}</div>` : ''}${c.coveredAssetCount ? `<div class="text-body-secondary">${escapeHtml(String(c.coveredAssetCount))} covered CI${c.coveredAssetCount === 1 ? '' : 's'}</div>` : '<div class="text-body-secondary">Covers all CIs</div>'}</td>
        <td>${statusBadge(c.status)}</td>
        <td class="text-end">${canManageContracts ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-contract" data-id="${escapeHtml(c.id)}" aria-label="Edit ${escapeHtml(c.name)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`;
  }

  function render() {
    const counts = { organisations: data.organisations.length, contacts: data.contacts.length, sites: data.sites.length, contracts: data.contracts.length };
    const tabs = TABS.map((t) => `<button type="button" class="tt-change-tab${activeTab === t.id ? ' active' : ''}" data-customer-tab="${t.id}" role="tab" aria-selected="${activeTab === t.id ? 'true' : 'false'}"><i class="bi ${t.icon}" aria-hidden="true"></i>${escapeHtml(t.label)} <span class="tt-change-tab-count">${escapeHtml(String(counts[t.id]))}</span></button>`).join('');
    const body = activeTab === 'organisations' ? organisationsHtml() : activeTab === 'contacts' ? contactsHtml() : activeTab === 'sites' ? sitesHtml() : contractsHtml();
    shell.contentEl.innerHTML = `<div class="tt-change-tabs" role="tablist" aria-label="Customer sections">${tabs}</div>${renderToolbar()}<section class="tt-card"><div class="tt-card-body p-0">${body}</div></section>`;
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
        else { toast(`Organisation “${saved.name}” saved.`, { type: 'success', title: 'Organisation saved' }); await refreshContext(); await load(); }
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
        else { toast(`Contact “${saved.name}” saved.`, { type: 'success', title: 'Contact saved' }); await refreshContext(); await load(); }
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
        else { toast(`Site “${saved.name}” saved.`, { type: 'success', title: 'Site saved' }); await refreshContext(); await load(); }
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
        else { toast(`Contract “${saved.name}” saved.`, { type: 'success', title: 'Contract saved' }); await refreshContext(); await load(); }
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
