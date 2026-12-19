/**
 * Sale Sail — CRM workspace app.
 * Pipeline overview, leads with the checklist-driven cold-call-to-sale
 * assistant, opportunities, isolated prospect companies/contacts, activities,
 * read-only Tiny Tickets customer views (via cross-app grants) and reports.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog } from '../core/dom.js';
import { renderSaleSailSidebar } from '../ui/plugin-sidebar.js';
import { pageErrorHtml } from '../ui/page-error.js';

const LEAD_STATUS_TONES = { new: 'info', working: 'primary', qualified: 'success', converted: 'dark', disqualified: 'secondary' };
const LEAD_RATING_TONES = { hot: 'danger', warm: 'warning', cold: 'info' };
const STAGE_TONES = { prospecting: 'info', qualification: 'primary', proposal: 'warning', negotiation: 'primary', won: 'success', lost: 'secondary' };
const SOURCE_LABELS = { outbound_call: 'Outbound cold call', inbound_email: 'Inbound email', referral: 'Referral', web: 'Website', event: 'Event', manual: 'Manual / other' };
const ACTIVITY_ICONS = { call: 'bi-telephone', email: 'bi-envelope', meeting: 'bi-people', note: 'bi-journal-text', task: 'bi-check2-square' };

function titleCase(value) {
  return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

function sourceLabel(value) {
  return SOURCE_LABELS[value] || titleCase(value || 'Unknown');
}

function money(amount, currency = '') {
  const number = Number(amount);
  if (!Number.isFinite(number)) return `${escapeHtml(currency)} ${escapeHtml(String(amount ?? 0))}`.trim();
  return `${escapeHtml(currency || '')} ${number.toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
}

function safeDate(value, withTime = false) {
  if (!value) return '—';
  return escapeHtml(withTime ? formatDateTime(value, store.timezone()) : formatDate(value, store.timezone()));
}

function errorMessage(error) {
  const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields) : [];
  return fields.find(Boolean) || error?.message || 'Something went wrong. Please try again.';
}

function showError(error, title = 'Action failed') {
  toast(errorMessage(error), { type: 'danger', title });
}

function progressBar(percent, complete = false) {
  const value = Math.max(0, Math.min(100, Number(percent) || 0));
  return `<div class="progress tt-sale-progress" role="progressbar" aria-valuenow="${value}" aria-valuemin="0" aria-valuemax="100" style="height:8px">
    <div class="progress-bar${complete ? ' bg-success' : ''}" style="width:${value}%"></div>
  </div>`;
}

function resolveRoute(ctx) {
  const path = String(ctx?.path || '/sale-sail');
  let m;
  if (/^\/sale-sail\/leads\/([^/]+)$/.test(path)) {
    m = /^\/sale-sail\/leads\/([^/]+)$/.exec(path);
    return { section: 'leads', id: decodeURIComponent(m[1]), leadDetail: true };
  }
  if (/^\/sale-sail\/opportunities\/([^/]+)$/.test(path)) {
    m = /^\/sale-sail\/opportunities\/([^/]+)$/.exec(path);
    return { section: 'pipeline', id: decodeURIComponent(m[1]), opportunityDetail: true };
  }
  if (path === '/sale-sail/cold-calling') return { section: 'cold-calling' };
  if (path === '/sale-sail/leads') return { section: 'leads' };
  if (path === '/sale-sail/pipeline') return { section: 'pipeline' };
  if (path === '/sale-sail/companies') return { section: 'companies' };
  if (path === '/sale-sail/activities') return { section: 'activities' };
  if (path === '/sale-sail/customers') return { section: 'customers' };
  if (path === '/sale-sail/reports') return { section: 'reports' };
  return { section: 'overview' };
}

// --- Modals & actions -------------------------------------------------------

async function openLeadModal(lead, onSaved) {
  const values = lead ? {
    companyName: lead.companyName, contactName: lead.contactName, email: lead.email, phone: lead.phone,
    jobTitle: lead.jobTitle, source: lead.source, status: lead.status === 'converted' ? 'qualified' : lead.status,
    rating: lead.rating, ownerId: lead.ownerId || '', estimatedValue: lead.estimatedValue, currency: lead.currency,
    nextStep: lead.nextStep, notes: lead.notes, interest: lead.interest || '',
  } : { currency: 'EUR', source: 'outbound_call', status: 'new', rating: 'warm' };
  try {
    const saved = await openFormModal({
      title: lead ? `Edit lead — ${lead.companyName}` : 'New lead',
      formName: 'sale_sail_lead',
      values,
      onChange: null,
      onSubmit: async (payload) => (lead
        ? dataSource.updateSaleSailLead(lead.id, payload)
        : dataSource.createSaleSailLead(payload)),
    });
    if (saved) {
      toast(lead ? 'Lead updated.' : 'Lead created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Lead not saved');
  }
}

async function openOpportunityModal(opportunity, onSaved) {
  const values = opportunity ? {
    name: opportunity.name, leadId: opportunity.leadId || '', companyName: opportunity.companyName,
    contactName: opportunity.contactName, email: opportunity.email, stage: opportunity.stage,
    amount: opportunity.amount, currency: opportunity.currency, probability: opportunity.probability,
    expectedCloseDate: opportunity.expectedCloseDate || '', ownerId: opportunity.ownerId || '',
    nextStep: opportunity.nextStep, lostReason: opportunity.lostReason, notes: opportunity.notes,
  } : { stage: 'prospecting', currency: 'EUR' };
  try {
    const saved = await openFormModal({
      title: opportunity ? `Edit opportunity — ${opportunity.name}` : 'New opportunity',
      formName: 'sale_sail_opportunity',
      values,
      onSubmit: async (payload) => (opportunity
        ? dataSource.updateSaleSailOpportunity(opportunity.id, payload)
        : dataSource.createSaleSailOpportunity(payload)),
    });
    if (saved) {
      toast(opportunity ? 'Opportunity updated.' : 'Opportunity created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Opportunity not saved');
  }
}

async function openActivityModal(defaults, onSaved) {
  try {
    const saved = await openFormModal({
      title: 'Log activity',
      formName: 'sale_sail_activity',
      values: { type: 'call', direction: 'outbound', ...(defaults || {}) },
      onSubmit: async (payload) => dataSource.createSaleSailActivity(payload),
    });
    if (saved) {
      toast('Activity logged.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Activity not logged');
  }
}

async function openCompanyModal(company, onSaved) {
  try {
    const saved = await openFormModal({
      title: company ? `Edit ${company.name}` : 'New prospect company',
      formName: 'sale_sail_company',
      values: company ? {
        name: company.name, status: company.status, website: company.website, industry: company.industry,
        phone: company.phone, city: company.city, country: company.country, description: company.description,
      } : { status: 'prospect' },
      onSubmit: async (payload) => (company ? dataSource.updateSaleSailCompany(company.id, payload) : dataSource.createSaleSailCompany(payload)),
    });
    if (saved) {
      toast(company ? 'Company updated.' : 'Company created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Company not saved');
  }
}

async function openContactModal(contact, onSaved) {
  try {
    const saved = await openFormModal({
      title: contact ? `Edit ${contact.name}` : 'New prospect contact',
      formName: 'sale_sail_contact',
      values: contact ? {
        companyId: contact.companyId || '', name: contact.name, email: contact.email,
        phone: contact.phone, jobTitle: contact.jobTitle, notes: contact.notes,
      } : {},
      onSubmit: async (payload) => (contact ? dataSource.updateSaleSailContact(contact.id, payload) : dataSource.createSaleSailContact(payload)),
    });
    if (saved) {
      toast(contact ? 'Contact updated.' : 'Contact created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Contact not saved');
  }
}

async function confirmAndDelete({ title, message, action, done }) {
  const ok = await confirmDialog({ title, message, confirmLabel: 'Delete', variant: 'danger' });
  if (!ok) return;
  try {
    await action();
    toast('Deleted.', { type: 'success', title: 'Sale Sail' });
    if (typeof done === 'function') await done();
  } catch (error) {
    showError(error, 'Delete failed');
  }
}

// --- Shared HTML fragments --------------------------------------------------

function checklistHtml(state, { readonly = false, attrs = '' } = {}) {
  const items = Array.isArray(state?.items) ? state.items : [];
  const phases = [];
  for (const item of items) {
    const phase = item.phase || 'Process';
    let group = phases.find((p) => p.phase === phase);
    if (!group) { group = { phase, items: [] }; phases.push(group); }
    group.items.push(item);
  }
  const percent = Number(state?.percent ?? 0);
  const done = Number(state?.done ?? 0);
  const total = Number(state?.total ?? items.length);
  const complete = Boolean(state?.complete);
  const phaseHtml = phases.map((group) => `<div class="mb-2">
    <div class="tt-tree-label small text-uppercase text-body-secondary mb-1">${escapeHtml(group.phase)}</div>
    ${group.items.map((item) => {
      const id = `sale-step-${String(attrs || 'x').replace(/[^a-z0-9_-]/gi, '')}-${item.id}`;
      return `<div class="form-check tt-sale-step${item.done ? ' is-done' : ''}">
        <input class="form-check-input" type="checkbox" id="${escapeHtml(id)}" data-sale-sail-checklist-item="${escapeHtml(item.id)}" ${item.done ? 'checked' : ''} ${readonly ? 'disabled' : ''}>
        <label class="form-check-label" for="${escapeHtml(id)}">
          <span class="fw-semibold">${escapeHtml(item.label)}</span>
          ${item.id === state.next && !complete ? '<span class="badge text-bg-primary ms-1">Next</span>' : ''}
          <span class="d-block small text-body-secondary">${escapeHtml(item.hint || '')}</span>
        </label>
      </div>`;
    }).join('')}
  </div>`).join('');
  return `<section class="tt-card mb-3" data-sale-sail-assistant>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
        <div>
          <h2 class="tt-card-title mb-1"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>Cold-call-to-sale assistant</h2>
          <p class="tt-card-subtitle mb-1">Work the steps in order. The lead can only be transferred into Tiny Tickets once every step is complete.</p>
        </div>
        ${badge(complete ? 'Checklist complete' : `${done}/${total} done`, complete ? 'success' : 'primary', complete ? 'bi-check-circle' : 'bi-list-check')}
      </div>
      ${progressBar(percent, complete)}
      <div class="small text-body-secondary mt-1 mb-3" data-sale-sail-checklist-progress>${done} of ${total} steps complete (${percent}%)</div>
      <div data-sale-sail-checklist>${phaseHtml || '<div class="text-body-secondary">No checklist steps configured.</div>'}</div>
    </div>
  </section>`;
}

function activitiesHtml(activities, { showLinks = true } = {}) {
  if (!Array.isArray(activities) || !activities.length) {
    return '<div class="tt-empty text-center py-4 text-body-secondary" data-sale-sail-activities-empty>No activities logged yet.</div>';
  }
  return `<div class="list-group list-group-flush" data-sale-sail-activities>${activities.map((activity) => {
    const icon = ACTIVITY_ICONS[activity.type] || 'bi-journal-text';
    const linked = showLinks
      ? [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(activity.leadLabel || 'Lead')}</a>` : '',
        activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(activity.opportunityLabel || 'Opportunity')}</a>` : ''].filter(Boolean).join(' · ')
      : '';
    return `<article class="list-group-item tt-sale-activity px-0" data-sale-sail-activity="${escapeHtml(activity.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-chip"><i class="bi ${icon} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}</span>
            ${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}
            ${activity.done ? badge('Done', 'success', 'bi-check2') : badge('Open', 'warning', 'bi-hourglass')}
            ${activity.source === 'inbound_email' ? badge('Inbound email', 'info', 'bi-envelope-arrow-down') : ''}
          </div>
          <div class="fw-semibold">${escapeHtml(activity.subject)}</div>
          ${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body">${escapeHtml(activity.body)}</div>` : ''}
          <div class="small text-body-secondary mt-1">${safeDate(activity.createdAt, true)}${linked ? ` · ${linked}` : ''}${activity.dueAt ? ` · Due ${safeDate(activity.dueAt)}` : ''}${activity.completedAt ? ` · Completed ${safeDate(activity.completedAt, true)}` : ''}</div>
        </div>
        <div class="d-flex flex-wrap gap-1 align-items-start">
          ${!activity.done ? `<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-complete-activity="${escapeHtml(activity.id)}" title="Mark complete"><i class="bi bi-check2" aria-hidden="true"></i></button>` : ''}
          ${store.can('app:sale_sail:manage') ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-activity="${escapeHtml(activity.id)}" title="Delete activity"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}
        </div>
      </div>
    </article>`;
  }).join('')}</div>`;
}

// --- Overview ---------------------------------------------------------------

async function renderOverview(shell, ctx) {
  if (!store.can('app:sale_sail:manage') && !store.can('app:sale_sail:view')) {
    shell.contentEl.innerHTML = pageErrorHtml({ message: 'Your role does not include permission to view Sale Sail.' }, 'Sale Sail unavailable');
    return;
  }
  const overview = await dataSource.getSaleSailOverview();
  const counts = overview.counts || {};
  const pipeline = overview.pipeline || {};
  const canManage = Boolean(overview.permissions?.canManage ?? store.can('app:sale_sail:manage'));
  shell.setHeader({
    title: 'Sale Sail',
    subtitle: 'CRM pipeline and cold-call-to-sale assistant',
    actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>' : '',
  });
  const statCard = (label, value, icon, href, tone = 'primary') => `<div class="col-6 col-xl-3">
    <a class="tt-card h-100 d-block text-decoration-none text-reset" href="${href}" data-sale-sail-stat="${escapeHtml(label.toLowerCase().replace(/\s+/g, '-'))}">
      <div class="tt-card-body d-flex align-items-center gap-3">
        <span class="tt-stat-icon" style="--stat-color: var(--bs-${tone});" aria-hidden="true"><i class="bi ${icon}"></i></span>
        <div><div class="fs-4 fw-bold">${escapeHtml(String(value))}</div><div class="small text-body-secondary">${escapeHtml(label)}</div></div>
      </div>
    </a></div>`;
  const currencyTotals = Array.isArray(pipeline.currencies) ? pipeline.currencies : [];
  const pipelineSummary = currencyTotals.length
    ? currencyTotals.map((row) => `${escapeHtml(row.currency || '')} ${money(row.openValue || 0)} open · ${money(row.weightedValue || 0)} weighted · ${money(row.wonValue || 0)} won`).join(' | ')
    : 'No pipeline value yet.';
  const valueList = (rows, key = 'value') => {
    const list = Array.isArray(rows) ? rows : [];
    return list.length ? list.map((row) => money(row[key] ?? 0, row.currency || '')).join(' · ') : '—';
  };
  const stageRows = (pipeline.stages || []).map((row) => `<tr>
    <td>${badge(titleCase(row.stage), STAGE_TONES[row.stage] || 'secondary')}</td>
    <td class="text-end">${escapeHtml(String(row.count))}</td>
    <td class="text-end">${valueList(row.values)}</td>
  </tr>`).join('');
  const recentLeads = (overview.recentLeads || []).map((lead) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}" data-sale-sail-recent-lead="${escapeHtml(lead.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div><div class="fw-semibold">${escapeHtml(lead.companyName)} · ${escapeHtml(lead.contactName)}</div>
      <div class="small text-body-secondary">${escapeHtml(lead.email)} · ${escapeHtml(sourceLabel(lead.source))}</div></div>
      <div class="text-end">${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')}
      <div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(lead.checklistDone ?? 0))}/${escapeHtml(String(lead.checklistTotal ?? 0))}</div></div>
    </div>
  </a>`).join('') || '<div class="tt-empty text-center py-4 text-body-secondary">No leads yet. Create the first lead to start calling.</div>';
  shell.contentEl.innerHTML = `<div data-sale-sail-overview>
    <div class="row g-3 mb-3">
      ${statCard('Open leads', counts.openLeads ?? 0, 'bi-person-lines-fill', '#/sale-sail/leads', 'primary')}
      ${statCard('Open opportunities', counts.openOpportunities ?? 0, 'bi-briefcase', '#/sale-sail/pipeline', 'warning')}
      ${statCard('Prospect companies', counts.companies ?? 0, 'bi-building', '#/sale-sail/companies', 'info')}
      ${statCard('Activities', counts.activities ?? 0, 'bi-activity', '#/sale-sail/activities', 'success')}
    </div>
    <div class="row g-3 mb-3">
      <div class="col-lg-7">
        <div class="tt-card h-100"><div class="tt-card-body">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="tt-card-title mb-0"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>Pipeline</h2>
            <a class="small" href="#/sale-sail/pipeline">View opportunities</a>
          </div>
          <div class="small text-body-secondary mb-2" data-sale-sail-pipeline-summary>${pipelineSummary}</div>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-pipeline-table>
            <thead><tr><th scope="col">Stage</th><th scope="col" class="text-end">Count</th><th scope="col" class="text-end">Value</th></tr></thead>
            <tbody>${stageRows}</tbody>
          </table></div>
        </div></div>
      </div>
      <div class="col-lg-5">
        <div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-1"><i class="bi bi-lightbulb me-1" aria-hidden="true"></i>Cold-call assistant</h2>
          <p class="small text-body-secondary">${escapeHtml(String((overview.checklist?.items) || 0))} steps across Prepare, Open, Discover, Qualify and Advance. Average checklist completion is <strong>${escapeHtml(String(overview.checklist?.percent ?? 0))}%</strong>.</p>
          ${progressBar(overview.checklist?.percent ?? 0, overview.checklist?.percent === 100)}
          <div class="mt-3 d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/leads">Open leads</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/companies">Prospect companies</a>
          </div>
        </div></div>
      </div>
    </div>
    <div class="row g-3">
      <div class="col-lg-7"><div class="tt-card"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2">Recent leads</h2>
        <div class="list-group list-group-flush">${recentLeads}</div>
      </div></div></div>
      <div class="col-lg-5"><div class="tt-card"><div class="tt-card-body">
        <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="tt-card-title mb-0">Recent activities</h2><a class="small" href="#/sale-sail/activities">View all</a></div>
        ${activitiesHtml(overview.recentActivities || [])}
      </div></div></div>
    </div>
  </div>`;
  bindActivityButtons(shell, () => renderOverview(shell, ctx));
  shell.actionsEl.querySelector('[data-sale-sail-new-lead]')?.addEventListener('click', () => openLeadModal(null, async (lead) => {
    if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
  }));
  if (String(ctx?.query?.new || '') === '1' && canManage) {
    openLeadModal(null, async (lead) => {
      if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
    });
  }
}

// --- Leads list & detail ----------------------------------------------------

async function renderLeads(shell) {
  const state = { status: '', search: '' };
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailLeads(state);
    const counts = data.counts || {};
    const tabs = [['', 'All'], ['new', 'New'], ['working', 'Working'], ['qualified', 'Qualified'], ['converted', 'Converted'], ['disqualified', 'Disqualified']];
    shell.setHeader({
      title: 'Leads',
      subtitle: 'Isolated prospects owned by Sale Sail until you transfer a qualified lead into Tiny Tickets',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>' : '',
    });
    const rows = (data.items || []).map((lead) => `<article class="tt-card mb-2" data-sale-sail-lead="${escapeHtml(lead.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start">
          <div class="min-w-0">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              <a class="fw-semibold" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}">${escapeHtml(lead.companyName)} · ${escapeHtml(lead.contactName)}</a>
              ${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')}
              ${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary')}
            </div>
            <div class="small text-body-secondary">${escapeHtml(lead.email)}${lead.phone ? ` · ${escapeHtml(lead.phone)}` : ''}${lead.jobTitle ? ` · ${escapeHtml(lead.jobTitle)}` : ''}</div>
            <div class="small text-body-secondary mt-1">Source: ${escapeHtml(sourceLabel(lead.source))} · Estimated value: <strong>${money(lead.estimatedValue, lead.currency)}</strong>${lead.nextStep ? ` · Next: ${escapeHtml(lead.nextStep)}` : ''}</div>
            <div class="mt-2" style="max-width:320px">${progressBar(lead.checklistPercent ?? 0, Boolean(lead.checklistComplete))}
              <div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(lead.checklistDone ?? 0))}/${escapeHtml(String(lead.checklistTotal ?? 0))}${lead.status === 'converted' ? ' · Transferred to Tiny Tickets' : ''}</div>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}"><i class="bi bi-list-check me-1" aria-hidden="true"></i>Open assistant</a>
            ${canManage && lead.status !== 'converted' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead="${escapeHtml(lead.id)}" title="Delete lead"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}
          </div>
        </div>
      </div>
    </article>`).join('');
    shell.contentEl.innerHTML = `<div data-sale-sail-leads>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
          <div class="btn-group flex-wrap" role="tablist" aria-label="Filter leads by status">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.status === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-status-filter="${value}">${label} <span class="badge text-bg-light ms-1">${value === '' ? Object.values(counts).reduce((a, b) => a + Number(b || 0), 0) : Number(counts[value] || 0)}</span></button>`).join('')}
          </div>
          <form class="d-flex gap-2" data-sale-sail-lead-search>
            <label class="visually-hidden" for="sale-sail-lead-search">Search leads</label>
            <input class="form-control form-control-sm" id="sale-sail-lead-search" type="search" name="search" value="${escapeHtml(state.search)}" placeholder="Search company, contact, email or source">
            <button class="btn btn-outline-primary btn-sm" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
          </form>
        </div>
      </div></div>
      <div data-sale-sail-lead-list>${rows || '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No leads match your filters.</div></div>'}</div>
    </div>`;
    shell.actionsEl.querySelector('[data-sale-sail-new-lead]')?.addEventListener('click', () => openLeadModal(null, draw));
    shell.contentEl.querySelectorAll('[data-sale-sail-status-filter]').forEach((btn) => btn.addEventListener('click', async () => { state.status = btn.getAttribute('data-sale-sail-status-filter') || ''; await draw(); }));
    const form = shell.contentEl.querySelector('[data-sale-sail-lead-search]');
    form?.addEventListener('submit', async (event) => {
      event.preventDefault();
      state.search = String(new FormData(form).get('search') || '');
      await draw();
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-lead]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-delete-lead');
      confirmAndDelete({ title: 'Delete lead', message: 'Delete this lead and its activities? This does not affect Tiny Tickets.', action: () => dataSource.deleteSaleSailLead(id), done: draw });
    }));
  };
  await draw();
}

async function renderLeadDetail(shell, id) {
  if (!id) { window.location.hash = '#/sale-sail/leads'; return; }
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const lead = await dataSource.getSaleSailLead(id);
    const converted = lead.status === 'converted';
    const canTransfer = (lead.transferReady ?? lead.checklistComplete) && store.can('app:sale_sail:transfer') && !converted && lead.status !== 'disqualified';
    shell.setHeader({
      title: `${lead.companyName} · ${lead.contactName}`,
      subtitle: 'Lead workspace: work the cold-call checklist, log activity and transfer to Tiny Tickets when ready',
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/leads"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>All leads</a>
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-lead><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit lead</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Delete</button>` : ''}`,
    });
    const statusBadges = `${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary', 'bi-person')} ${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary', 'bi-fire')} ${lead.source ? badge(sourceLabel(lead.source), 'secondary', 'bi-signpost') : ''}`;
    const convertedLinks = converted ? `<div class="alert alert-success" role="status" data-sale-sail-converted>
      <div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Transferred into Tiny Tickets${lead.convertedAt ? ` on ${safeDate(lead.convertedAt, true)}` : ''}</div>
      <div class="small">Tiny Tickets organisation <span class="tt-mono">${escapeHtml(lead.convertedOrganisationId || '—')}</span> · contact <span class="tt-mono">${escapeHtml(lead.convertedContactId || '—')}</span>${lead.convertedContractId ? ` · draft contract <span class="tt-mono">${escapeHtml(lead.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">View Tiny Tickets customers</a></div>
    </div>` : '';
    const opportunities = (lead.opportunities || []).map((opp) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}" data-sale-sail-lead-opportunity="${escapeHtml(opp.id)}">
      <div class="d-flex justify-content-between gap-2"><span class="fw-semibold">${escapeHtml(opp.name)}</span>${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary')}</div>
      <div class="small text-body-secondary">${money(opp.amount, opp.currency)} · ${escapeHtml(String(opp.probability))}% · weighted ${money(opp.weightedAmount ?? 0, opp.currency)}</div>
    </a>`).join('');
    shell.contentEl.innerHTML = `<div data-sale-sail-lead-detail="${escapeHtml(lead.id)}">
      <div class="row g-3">
        <div class="col-lg-7">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${statusBadges}</div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">Contact:</span> <strong>${escapeHtml(lead.contactName)}</strong>${lead.jobTitle ? `, ${escapeHtml(lead.jobTitle)}` : ''}</div>
              <div class="col-md-6"><span class="text-body-secondary">Email:</span> <a href="mailto:${escapeHtml(lead.email)}">${escapeHtml(lead.email)}</a></div>
              <div class="col-md-6"><span class="text-body-secondary">Phone:</span> ${escapeHtml(lead.phone || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Estimated value:</span> <strong>${money(lead.estimatedValue, lead.currency)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${escapeHtml(lead.ownerId || 'Unassigned')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Last contact:</span> ${safeDate(lead.lastContactAt, true)}</div>
              <div class="col-12"><span class="text-body-secondary">Next step:</span> ${escapeHtml(lead.nextStep || 'Not set')}</div>
              <div class="col-12"><span class="text-body-secondary">Notes:</span> ${escapeHtml(lead.notes || '—')}</div>
            </div>
          </div></div>
          ${convertedLinks}
          <div class="alert ${lead.transferReady ? 'alert-success' : 'alert-info'} d-flex flex-wrap justify-content-between align-items-center gap-2" role="status" data-sale-sail-assistant-prompt>
            <div><i class="bi bi-stars me-1" aria-hidden="true"></i><strong>Assistant:</strong> ${escapeHtml(lead.assistantPrompt || '')}</div>
            ${!converted ? `<button type="button" class="btn btn-primary btn-sm" data-sale-sail-transfer-lead ${canTransfer ? '' : 'disabled'} title="${escapeHtml(canTransfer ? 'Convert lead and create Tiny Tickets records' : 'Complete the checklist and ensure your role can transfer leads')}"><i class="bi bi-send me-1" aria-hidden="true"></i>Convert &amp; transfer</button>` : ''}
          </div>
          ${checklistHtml(lead.checklistState || {}, { readonly: converted || !canManage, attrs: lead.id })}
          ${opportunities ? `<div class="tt-card mb-3"><div class="tt-card-body"><h2 class="tt-card-title mb-2">Opportunities from this lead</h2><div class="list-group list-group-flush">${opportunities}</div></div></div>` : ''}
        </div>
        <div class="col-lg-5">
          <div class="tt-card"><div class="tt-card-body">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <h2 class="tt-card-title mb-0"><i class="bi bi-activity me-1" aria-hidden="true"></i>Activities</h2>
              ${canManage && !converted ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Log activity</button>' : ''}
            </div>
            ${activitiesHtml(lead.activities || [], { showLinks: false })}
          </div></div>
        </div>
      </div>
    </div>`;
    bindActivityButtons(shell, draw);
    shell.contentEl.querySelectorAll('[data-sale-sail-checklist-item]').forEach((input) => input.addEventListener('change', async () => {
      input.disabled = true;
      try {
        await dataSource.updateSaleSailLeadChecklist(lead.id, input.getAttribute('data-sale-sail-checklist-item'), input.checked);
        toast(input.checked ? 'Checklist step completed.' : 'Checklist step reopened.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        input.checked = !input.checked;
        input.disabled = false;
        showError(error, 'Checklist not updated');
      }
    }));
    shell.contentEl.querySelector('[data-sale-sail-log-activity]')?.addEventListener('click', () => openActivityModal({ leadId: lead.id, opportunityId: lead.opportunities?.[0]?.id || '', subject: '', type: 'call' }, draw));
    shell.actionsEl.querySelector('[data-sale-sail-edit-lead]')?.addEventListener('click', () => openLeadModal(lead, draw));
    shell.actionsEl.querySelector('[data-sale-sail-delete-lead]')?.addEventListener('click', () => {
      confirmAndDelete({ title: 'Delete lead', message: 'Delete this lead and its activities?', action: () => dataSource.deleteSaleSailLead(lead.id), done: async () => { window.location.hash = '#/sale-sail/leads'; } });
    });
    shell.contentEl.querySelector('[data-sale-sail-transfer-lead]')?.addEventListener('click', async () => {
      if (!canTransfer) return;
      try {
        const result = await openFormModal({
          title: `Convert & transfer ${lead.companyName} to Tiny Tickets`,
          formName: 'sale_sail_transfer',
          submitLabel: 'Convert and transfer',
          values: {
            opportunityName: `${lead.companyName} — ${lead.contactName}`,
            stage: 'qualification',
            amount: lead.estimatedValue,
            probability: '',
            nextStep: lead.nextStep,
            createContract: false,
          },
          intro: '<p class="text-body-secondary small mb-3">This creates a Tiny Tickets customer organisation and contact, marks this lead converted, and opens an opportunity. Choose whether to also create a draft contract.</p>',
          onSubmit: async (payload) => dataSource.transferSaleSailLead(lead.id, payload),
        });
        if (result?.transferred) {
          toast('Lead converted. Tiny Tickets customer records were created.', { type: 'success', title: 'Transfer complete' });
          await draw();
        }
      } catch (error) {
        showError(error, 'Transfer failed');
      }
    });
  };
  await draw();
}

// --- Pipeline ---------------------------------------------------------------

async function renderPipelineList(shell) {
  const state = { stage: '', search: '' };
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailOpportunities(state);
    const counts = data.counts || {};
    const tabs = [['', 'All'], ...Object.keys(STAGE_TONES).map((stage) => [stage, titleCase(stage)])];
    shell.setHeader({
      title: 'Pipeline',
      subtitle: 'Opportunities by stage, probability-weighted value and expected close date',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-opportunity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New opportunity</button>' : '',
    });
    const cards = (data.items || []).map((opp) => `<article class="tt-card mb-2" data-sale-sail-opportunity="${escapeHtml(opp.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start">
          <div class="min-w-0">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
              <a class="fw-semibold" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}">${escapeHtml(opp.name)}</a>
              ${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary')}
            </div>
            <div class="small text-body-secondary">${escapeHtml(opp.companyName)}${opp.contactName ? ` · ${escapeHtml(opp.contactName)}` : ''}${opp.email ? ` · ${escapeHtml(opp.email)}` : ''}</div>
            <div class="small text-body-secondary mt-1">Amount <strong>${money(opp.amount, opp.currency)}</strong> · Probability <strong>${escapeHtml(String(opp.probability))}%</strong> · Weighted <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong>${opp.expectedCloseDate ? ` · Expected close ${safeDate(opp.expectedCloseDate)}` : ''}</div>
            <div class="mt-2" style="max-width:320px">${progressBar(opp.checklistPercent ?? 0, Boolean(opp.checklistComplete))}
              <div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(opp.checklistDone ?? 0))}/${escapeHtml(String(opp.checklistTotal ?? 0))}</div></div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}">Open</a>
          </div>
        </div>
      </div>
    </article>`).join('');
    shell.contentEl.innerHTML = `<div data-sale-sail-pipeline>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
          <div class="btn-group flex-wrap" role="tablist" aria-label="Filter opportunities by stage">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.stage === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-stage-filter="${value}">${label || 'All'}${value !== '' ? ` <span class="badge text-bg-light ms-1">${Number(counts[value] || 0)}</span>` : ''}</button>`).join('')}
          </div>
          <form class="d-flex gap-2" data-sale-sail-opportunity-search>
            <label class="visually-hidden" for="sale-sail-opportunity-search">Search opportunities</label>
            <input class="form-control form-control-sm" id="sale-sail-opportunity-search" type="search" name="search" value="${escapeHtml(state.search)}" placeholder="Search opportunity, company or contact">
            <button class="btn btn-outline-primary btn-sm" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
          </form>
        </div>
      </div></div>
      ${cards || '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No opportunities yet.</div></div>'}
    </div>`;
    shell.actionsEl.querySelector('[data-sale-sail-new-opportunity]')?.addEventListener('click', () => openOpportunityModal(null, async (opp) => {
      if (opp?.id) window.location.hash = `#/sale-sail/opportunities/${encodeURIComponent(opp.id)}`;
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-stage-filter]').forEach((btn) => btn.addEventListener('click', async () => { state.stage = btn.getAttribute('data-sale-sail-stage-filter') || ''; await draw(); }));
    const form = shell.contentEl.querySelector('[data-sale-sail-opportunity-search]');
    form?.addEventListener('submit', async (event) => { event.preventDefault(); state.search = String(new FormData(form).get('search') || ''); await draw(); });
  };
  await draw();
}

async function renderOpportunityDetail(shell, id) {
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const opp = await dataSource.getSaleSailOpportunity(id);
    shell.setHeader({
      title: opp.name,
      subtitle: 'Opportunity workspace: stage, weighted value and shared cold-call checklist',
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/pipeline"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Pipeline</a>
        ${canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-opportunity><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-opportunity><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Delete</button>' : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-opportunity-detail="${escapeHtml(opp.id)}">
      <div class="row g-3">
        <div class="col-lg-7">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
              ${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary', 'bi-briefcase')}
              ${opp.leadId ? `<a class="small" href="#/sale-sail/leads/${encodeURIComponent(opp.leadId)}">View source lead</a>` : ''}
              ${badge(opp.checklistComplete ? 'Checklist complete' : 'Checklist in progress', opp.checklistComplete ? 'success' : 'warning')}
            </div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">Company:</span> <strong>${escapeHtml(opp.companyName)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Contact:</span> ${escapeHtml(opp.contactName || '—')}${opp.email ? ` · <a href="mailto:${escapeHtml(opp.email)}">${escapeHtml(opp.email)}</a>` : ''}</div>
              <div class="col-md-4"><span class="text-body-secondary">Amount:</span> <strong>${money(opp.amount, opp.currency)}</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">Probability:</span> <strong>${escapeHtml(String(opp.probability))}%</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">Weighted:</span> <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Expected close:</span> ${safeDate(opp.expectedCloseDate)}</div>
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${escapeHtml(opp.ownerId || 'Unassigned')}</div>
              ${opp.closedAt ? `<div class="col-md-6"><span class="text-body-secondary">Closed:</span> ${safeDate(opp.closedAt, true)}</div>` : ''}
              ${opp.lostReason ? `<div class="col-12"><span class="text-body-secondary">Lost reason:</span> ${escapeHtml(opp.lostReason)}</div>` : ''}
              <div class="col-12"><span class="text-body-secondary">Next step:</span> ${escapeHtml(opp.nextStep || 'Not set')}</div>
              <div class="col-12"><span class="text-body-secondary">Notes:</span> ${escapeHtml(opp.notes || '—')}</div>
            </div>
          </div></div>
          ${checklistHtml(opp.checklistState || {}, { readonly: !canManage, attrs: opp.id })}
        </div>
        <div class="col-lg-5">
          <div class="tt-card"><div class="tt-card-body">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <h2 class="tt-card-title mb-0"><i class="bi bi-activity me-1" aria-hidden="true"></i>Activities</h2>
              ${canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Log activity</button>' : ''}
            </div>
            ${activitiesHtml(opp.activities || [], { showLinks: false })}
          </div></div>
        </div>
      </div>
    </div>`;
    bindActivityButtons(shell, draw);
    shell.contentEl.querySelectorAll('[data-sale-sail-checklist-item]').forEach((input) => input.addEventListener('change', async () => {
      input.disabled = true;
      try {
        await dataSource.updateSaleSailOpportunityChecklist(opp.id, input.getAttribute('data-sale-sail-checklist-item'), input.checked);
        toast(input.checked ? 'Checklist step completed.' : 'Checklist step reopened.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        input.checked = !input.checked;
        input.disabled = false;
        showError(error, 'Checklist not updated');
      }
    }));
    shell.contentEl.querySelector('[data-sale-sail-log-activity]')?.addEventListener('click', () => openActivityModal({ leadId: opp.leadId || '', opportunityId: opp.id, type: 'call', subject: '' }, draw));
    shell.actionsEl.querySelector('[data-sale-sail-edit-opportunity]')?.addEventListener('click', () => openOpportunityModal(opp, draw));
    shell.actionsEl.querySelector('[data-sale-sail-delete-opportunity]')?.addEventListener('click', () => {
      confirmAndDelete({ title: 'Delete opportunity', message: 'Delete this opportunity and its activities?', action: () => dataSource.deleteSaleSailOpportunity(opp.id), done: async () => { window.location.hash = '#/sale-sail/pipeline'; } });
    });
  };
  await draw();
}

// --- Companies, contacts & activities ---------------------------------------

async function renderCompanies(shell) {
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const [companyData, contactData] = await Promise.all([dataSource.listSaleSailCompanies(), dataSource.listSaleSailContacts()]);
    shell.setHeader({
      title: 'Prospect companies & contacts',
      subtitle: 'Isolated pre-contract records owned by Sale Sail. They only enter Tiny Tickets when a qualified lead is transferred.',
      actionsHtml: canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-contact><i class="bi bi-person-plus me-1" aria-hidden="true"></i>New contact</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-company><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New company</button>' : '',
    });
    const companies = (companyData.items || []).map((c) => `<article class="tt-card mb-2" data-sale-sail-company="${escapeHtml(c.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2">
          <div class="min-w-0">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
              <span class="fw-semibold">${escapeHtml(c.name)}</span>
              ${badge(titleCase(c.status), c.status === 'active' ? 'success' : (c.status === 'prospect' ? 'info' : 'secondary'))}
              ${c.converted ? badge('In Tiny Tickets', 'dark', 'bi-check-circle') : badge('Isolated in Sale Sail', 'light', 'bi-shield-lock')}
            </div>
            <div class="small text-body-secondary">${escapeHtml(c.industry || 'Industry not set')}${c.city ? ` · ${escapeHtml(c.city)}` : ''}${c.country ? `, ${escapeHtml(c.country)}` : ''}${c.website ? ` · <a href="${escapeHtml(c.website)}" target="_blank" rel="noopener noreferrer">Website</a>` : ''}${c.phone ? ` · ${escapeHtml(c.phone)}` : ''}</div>
            <div class="small text-body-secondary mt-1">${escapeHtml(String(c.contactCount ?? 0))} contact${Number(c.contactCount) === 1 ? '' : 's'} · Source: ${escapeHtml(sourceLabel(c.source))}${c.description ? ` · ${escapeHtml(c.description)}` : ''}</div>
          </div>
          ${canManage && !c.converted ? `<div class="d-flex gap-1 align-items-start"><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-company="${escapeHtml(c.id)}" title="Edit company"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-company="${escapeHtml(c.id)}" title="Delete company"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : ''}
        </div>
      </div>
    </article>`).join('');
    const contacts = (contactData.items || []).map((c) => `<article class="tt-card mb-2" data-sale-sail-contact="${escapeHtml(c.id)}">
      <div class="tt-card-body d-flex flex-wrap justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
            <span class="fw-semibold">${escapeHtml(c.name)}</span>
            ${c.converted ? badge('In Tiny Tickets', 'dark', 'bi-check-circle') : ''}
          </div>
          <div class="small text-body-secondary">${escapeHtml(c.jobTitle || 'Role not set')}${c.companyName ? ` · ${escapeHtml(c.companyName)}` : ' · Independent contact'}</div>
          <div class="small text-body-secondary">${c.email ? `<a href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : 'No email'}${c.phone ? ` · ${escapeHtml(c.phone)}` : ''}${c.notes ? ` · ${escapeHtml(c.notes)}` : ''}</div>
        </div>
        ${canManage && !c.converted ? `<div class="d-flex gap-1 align-items-start"><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-contact="${escapeHtml(c.id)}" title="Edit contact"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-contact="${escapeHtml(c.id)}" title="Delete contact"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : ''}
      </div>
    </article>`).join('');
    shell.contentEl.innerHTML = `<div data-sale-sail-companies>
      <div class="row g-3">
        <div class="col-xl-6"><div class="tt-card"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Companies <span class="badge text-bg-light">${escapeHtml(String(companyData.total ?? 0))}</span></h2>
          ${companies || '<div class="tt-empty text-center py-4 text-body-secondary">No prospect companies yet.</div>'}
        </div></div></div>
        <div class="col-xl-6"><div class="tt-card"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>Contacts <span class="badge text-bg-light">${escapeHtml(String(contactData.total ?? 0))}</span></h2>
          ${contacts || '<div class="tt-empty text-center py-4 text-body-secondary">No prospect contacts yet.</div>'}
        </div></div></div>
      </div>
    </div>`;
    const companyById = new Map((companyData.items || []).map((c) => [c.id, c]));
    const contactById = new Map((contactData.items || []).map((c) => [c.id, c]));
    shell.actionsEl.querySelector('[data-sale-sail-new-company]')?.addEventListener('click', () => openCompanyModal(null, draw));
    shell.actionsEl.querySelector('[data-sale-sail-new-contact]')?.addEventListener('click', () => openContactModal(null, draw));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-company]').forEach((btn) => btn.addEventListener('click', () => openCompanyModal(companyById.get(btn.getAttribute('data-sale-sail-edit-company')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-contact]').forEach((btn) => btn.addEventListener('click', () => openContactModal(contactById.get(btn.getAttribute('data-sale-sail-edit-contact')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-company]').forEach((btn) => btn.addEventListener('click', () => {
      const company = companyById.get(btn.getAttribute('data-sale-sail-delete-company'));
      confirmAndDelete({ title: 'Delete company', message: `Delete ${company?.name || 'this company'}? Remove or reassign its contacts first.`, action: () => dataSource.deleteSaleSailCompany(company?.id), done: draw });
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-contact]').forEach((btn) => btn.addEventListener('click', () => {
      const contact = contactById.get(btn.getAttribute('data-sale-sail-delete-contact'));
      confirmAndDelete({ title: 'Delete contact', message: `Delete ${contact?.name || 'this contact'}?`, action: () => dataSource.deleteSaleSailContact(contact?.id), done: draw });
    }));
  };
  await draw();
}

function bindActivityButtons(shell, redraw) {
  shell.contentEl.querySelectorAll('[data-sale-sail-complete-activity]').forEach((btn) => btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      await dataSource.completeSaleSailActivity(btn.getAttribute('data-sale-sail-complete-activity'));
      toast('Activity completed.', { type: 'success', title: 'Sale Sail' });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, 'Activity not completed');
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-delete-activity]').forEach((btn) => btn.addEventListener('click', () => {
    const id = btn.getAttribute('data-sale-sail-delete-activity');
    confirmAndDelete({ title: 'Delete activity', message: 'Delete this activity from the timeline?', action: () => dataSource.deleteSaleSailActivity(id), done: redraw });
  }));
}

async function renderActivities(shell) {
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailActivities();
    shell.setHeader({
      title: 'Activities',
      subtitle: 'Calls, emails, meetings, notes and tasks logged against leads and opportunities',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Log activity</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-activity-list>
      <div class="tt-card"><div class="tt-card-body">
        ${activitiesHtml(data.items || [])}
      </div></div>
    </div>`;
    bindActivityButtons(shell, draw);
    shell.actionsEl.querySelector('[data-sale-sail-log-activity]')?.addEventListener('click', () => openActivityModal({ subject: '' }, draw));
  };
  await draw();
}

// --- Cold calling focus queue -----------------------------------------------

function localInputToIso(value) {
  const raw = String(value || '').trim();
  if (!raw) return '';
  if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(raw)) return `${raw}:00.000Z`;
  return raw;
}

function openSaleSailImportModal(onImported) {
  const controller = openModal({
    title: 'Import cold-calling contacts',
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-import>
      <p class="small text-body-secondary">Upload CSV, JSON or vCard (<code>.vcf</code>) contacts. Valid rows become Sale Sail leads owned by you and enter your cold-calling queue. Existing non-converted leads with the same email are updated instead of duplicated.</p>
      <div class="mb-3">
        <label class="form-label fw-semibold" for="sale-sail-import-file">Contacts file</label>
        <input class="form-control" id="sale-sail-import-file" type="file" accept=".csv,.json,.vcf,.vcard,text/csv,application/json,text/vcard" data-sale-sail-import-file>
        <div class="form-text">Maximum 5 MB / 5000 rows. CSV supports comma, semicolon or tab separation.</div>
      </div>
      <details class="small text-body-secondary">
        <summary class="fw-semibold">Supported CSV / JSON fields</summary>
        <p class="mt-2 mb-1"><code>Company, Contact, Email, Phone, Title, Website, Industry, City, Country, Interest, Notes, Next step, Source, Rating, Status, Currency, Estimated value, Owner email, Callback at</code>. JSON accepts an array, <code>{ "leads": [...] }</code> or objects with nested <code>company</code>, <code>contact</code> and <code>lead</code> blocks. vCard maps <code>FN</code>/<code>N</code>, <code>ORG</code>, <code>TITLE</code>, <code>TEL</code>, <code>EMAIL</code>, <code>URL</code>, <code>ADR</code>, <code>NOTE</code> and <code>CATEGORIES</code>.</p>
      </details>
      <div class="mt-3 d-none" data-sale-sail-import-result></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      <button type="button" class="btn btn-primary" data-sale-sail-import-submit><i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts</button>`,
  });
  const resultEl = controller.el.querySelector('[data-sale-sail-import-result]');
  const submitBtn = controller.el.querySelector('[data-sale-sail-import-submit]');
  const fileInput = controller.el.querySelector('[data-sale-sail-import-file]');
  const showResult = (html, tone = 'info') => {
    resultEl.className = `mt-3 alert alert-${tone}`;
    resultEl.innerHTML = html;
  };
  submitBtn.addEventListener('click', async () => {
    const file = fileInput.files?.[0];
    if (!file) {
      showResult('Choose a CSV, JSON or vCard file first.', 'warning');
      fileInput.focus();
      return;
    }
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Importing…';
    try {
      const result = await dataSource.importSaleSailContacts(file);
      const summary = `Imported ${Number(result.imported || 0)} new and updated ${Number(result.updated || 0)} existing ${Number(result.imported || 0) + Number(result.updated || 0) === 1 ? 'lead' : 'leads'}${result.skipped ? `; ${result.skipped} skipped` : ''}.`;
      const messages = Array.isArray(result.errors) ? result.errors : [];
      const errorHtml = messages.length
        ? `<ul class="small mb-0 mt-2">${messages.slice(0, 8).map((e) => `<li>Row ${escapeHtml(String(e.row ?? '?'))}: ${escapeHtml(String(e.message || 'Invalid contact'))}</li>`).join('')}</ul>${Number(result.errorCount || messages.length) > messages.length ? `<div class="small mt-1">Showing first ${messages.length} of ${escapeHtml(String(result.errorCount || messages.length))} errors.</div>` : ''}`
        : '';
      showResult(`<strong>${escapeHtml(summary)}</strong>${errorHtml}`, result.skipped ? 'warning' : 'success');
      toast(summary, { type: result.skipped ? 'warning' : 'success', title: 'Import complete' });
      if (typeof onImported === 'function') await onImported(result);
      if (!result.skipped) setTimeout(() => controller.hide(), 700);
    } catch (error) {
      showResult(escapeHtml(errorMessage(error)), 'danger');
    } finally {
      submitBtn.disabled = false;
      submitBtn.innerHTML = '<i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts';
    }
  });
  controller.show();
}

async function renderColdCalling(shell) {
  let queue = null;
  let index = 0;
  let waitTimer = null;
  const drafts = new Map();
  const canManage = store.can('app:sale_sail:manage');

  const clearWaitTimer = () => {
    if (waitTimer) {
      window.clearTimeout(waitTimer);
      waitTimer = null;
    }
  };
  const scheduleWaitRefresh = () => {
    clearWaitTimer();
    if (!queue || (queue.items || []).length > 0 || !queue.waitUntil) return;
    const waitMs = new Date(queue.waitUntil).getTime() - new Date(queue.serverNow || Date.now()).getTime();
    // Auto-refresh only for imminent callbacks (within 15 minutes); longer waits
    // stay on the wait card with the header Refresh button so pages do not keep
    // multi-hour timers alive.
    if (!Number.isFinite(waitMs) || waitMs < 0 || waitMs > 15 * 60 * 1000) return;
    waitTimer = window.setTimeout(() => { void load(); }, Math.max(1000, waitMs + 800));
  };
  const captureDraft = (leadId) => {
    const card = shell.contentEl.querySelector('[data-sale-sail-cold-calling]');
    if (!card) return;
    drafts.set(leadId, {
      interest: card.querySelector('[data-sale-sail-cold-interest]')?.value ?? '',
      notes: card.querySelector('[data-sale-sail-cold-notes]')?.value ?? '',
      nextStep: card.querySelector('[data-sale-sail-cold-next-step]')?.value ?? '',
      rating: card.querySelector('[data-sale-sail-cold-rating]')?.value ?? 'warm',
    });
  };
  const load = async (preferredIndex = null) => {
    queue = await dataSource.getSaleSailColdCallingQueue();
    const count = (queue.items || []).length;
    index = preferredIndex !== null ? preferredIndex : Math.min(index, Math.max(0, count - 1));
    index = Math.max(0, Math.min(index, Math.max(0, count - 1)));
    draw();
    scheduleWaitRefresh();
  };
  const applyOutcome = async (outcome, callbackAt = '') => {
    const lead = queue?.items?.[index];
    if (!lead) return;
    captureDraft(lead.id);
    const draft = drafts.get(lead.id) || { interest: lead.interest || '', notes: lead.notes || '', nextStep: lead.nextStep || '', rating: lead.rating || 'warm' };
    if (outcome === 'callback' && !callbackAt) {
      showError(new Error('Choose or click a callback time first.'), 'Callback time needed');
      return;
    }
    const payload = { outcome, ...draft };
    if (outcome === 'callback') payload.callbackAt = callbackAt;
    try {
      const result = await dataSource.postSaleSailColdCallingOutcome(lead.id, payload);
      drafts.delete(lead.id);
      const messages = {
        called: 'Call logged. Moving to the next contact.',
        no_answer: 'No answer logged. Moving to the next contact.',
        callback: 'Callback queued. It will reappear in your queue at the scheduled time.',
        not_interested: 'Lead marked not interested. Moving to the next contact.',
      };
      toast(messages[outcome] || 'Call outcome saved.', { type: 'success', title: 'Cold calling' });
      if (result?.queue) {
        queue = result.queue;
        const count = (queue.items || []).length;
        index = Math.max(0, Math.min(index, Math.max(0, count - 1)));
        draw();
        scheduleWaitRefresh();
      } else {
        await load();
      }
    } catch (error) {
      showError(error, 'Call not saved');
    }
  };

  const draw = () => {
    const items = Array.isArray(queue?.items) ? queue.items : [];
    const lead = items[index] || null;
    const total = items.length;
    const headerActions = `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Refresh</button>
      ${canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-cold-import><i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts</button>' : ''}`;
    shell.setHeader({
      title: 'Cold calling',
      subtitle: 'One contact at a time: call, capture interest, schedule callbacks and keep moving.',
      actionsHtml: headerActions,
    });

    if (!lead) {
      const waitUntil = queue?.waitUntil || null;
      const waitLabel = waitUntil ? safeDate(waitUntil, true) : '';
      if (waitUntil) {
        shell.contentEl.innerHTML = `<div class="tt-card" data-sale-sail-cold-empty data-sale-sail-cold-wait="${escapeHtml(waitUntil)}">
          <div class="tt-card-body text-center py-5">
            <i class="bi bi-clock-history display-5 text-warning" aria-hidden="true"></i>
            <h2 class="h4 mt-3 mb-2">You are out of contacts to call right now</h2>
            <p class="text-body-secondary mb-1">Wait until <strong data-sale-sail-cold-wait-time>${escapeHtml(waitLabel)}</strong> — your next scheduled callback is due then and will reappear in your queue.</p>
            <p class="small text-body-secondary mb-3">${escapeHtml(String(queue?.scheduledCount ?? 0))} callback${Number(queue?.scheduledCount) === 1 ? '' : 's'} scheduled · ${escapeHtml(String(queue?.completedCount ?? 0))} contacted with no callback scheduled. Imminent callbacks refresh automatically; use Refresh after the listed time.</p>
          </div>
        </div>`;
      } else {
        shell.contentEl.innerHTML = `<div class="tt-card" data-sale-sail-cold-empty>
          <div class="tt-card-body text-center py-5">
            <i class="bi bi-telephone-outbound display-5 text-primary" aria-hidden="true"></i>
            <h2 class="h4 mt-3 mb-2">No contacts to call</h2>
            <p class="text-body-secondary mb-3">${canManage ? 'Import CSV, JSON or vCard contacts to prepare your queue. Imported leads are assigned to you automatically.' : 'No due contacts are assigned to you.'}</p>
            ${canManage ? '<button type="button" class="btn btn-primary" data-sale-sail-cold-import><i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts</button>' : ''}
          </div>
        </div>`;
      }
      shell.actionsEl.querySelector('[data-sale-sail-cold-refresh]')?.addEventListener('click', () => load());
      shell.contentEl.querySelectorAll('[data-sale-sail-cold-import]').forEach((btn) => btn.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); })));
      shell.actionsEl.querySelector('[data-sale-sail-cold-import]')?.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); }));
      return;
    }

    const draft = drafts.get(lead.id) || {
      interest: lead.interest || '',
      notes: lead.notes || '',
      nextStep: lead.nextStep || '',
      rating: lead.rating || 'warm',
    };
    const phone = lead.contact?.phone || lead.phone || '';
    const email = lead.contact?.email || lead.email || '';
    const company = lead.company || null;
    const contact = lead.contact || null;
    const latestActivities = (Array.isArray(lead.activities) ? lead.activities : []).slice(0, 3).map((a) => `<div class="small py-1 border-bottom"><strong>${escapeHtml(titleCase(a.type))}</strong> · ${escapeHtml(a.subject || '')} <span class="text-body-secondary">${safeDate(a.createdAt, true)}</span></div>`).join('');
    shell.contentEl.innerHTML = `<div data-sale-sail-cold-calling data-sale-sail-cold-lead="${escapeHtml(lead.id)}">
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge text-bg-light" data-sale-sail-cold-position>Contact ${escapeHtml(String(index + 1))} of ${escapeHtml(String(total))} due</span>
            ${lead.callbackDue ? badge('Callback due', 'warning', 'bi-clock') : badge('First call', 'info', 'bi-telephone')}
            ${Number(queue?.scheduledCount ?? 0) > 0 ? badge(`${escapeHtml(String(queue.scheduledCount))} scheduled later`, 'secondary', 'bi-calendar-event') : ''}
          </div>
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-prev ${index <= 0 ? 'disabled' : ''}><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Previous</button>
            <button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-cold-next ${index >= total - 1 ? 'disabled' : ''}>Next<i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button>
          </div>
        </div>
      </div></div>
      <div class="row g-3">
        <div class="col-lg-7">
          <div class="tt-card mb-3" data-sale-sail-cold-card="${escapeHtml(lead.id)}">
            <div class="tt-card-body">
              <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                  <h2 class="h4 mb-1">${escapeHtml(lead.contactName || contact?.name || 'Contact')}</h2>
                  <div class="text-body-secondary">${escapeHtml(lead.jobTitle || contact?.jobTitle || 'Role not set')} · <strong>${escapeHtml(lead.companyName || company?.name || 'Company')}</strong></div>
                </div>
                <div class="d-flex flex-wrap gap-1">${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')} ${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary')}</div>
              </div>
              <div class="row g-2 mb-3">
                <div class="col-md-6"><div class="small text-body-secondary">Phone</div>${phone ? `<a class="fs-5 fw-semibold text-decoration-none" href="tel:${escapeHtml(phone)}">${escapeHtml(phone)}</a>` : '<span class="text-body-secondary">No phone</span>'}</div>
                <div class="col-md-6"><div class="small text-body-secondary">Email</div>${email ? `<a href="mailto:${escapeHtml(email)}">${escapeHtml(email)}</a>` : '<span class="text-body-secondary">No email</span>'}</div>
              </div>
              <div class="row g-2 small">
                <div class="col-md-6"><span class="text-body-secondary">Industry:</span> ${escapeHtml(company?.industry || lead.companyIndustry || '—')}</div>
                <div class="col-md-6"><span class="text-body-secondary">Location:</span> ${escapeHtml([company?.city || lead.companyCity, company?.country || lead.companyCountry].filter(Boolean).join(', ') || '—')}</div>
                <div class="col-md-6"><span class="text-body-secondary">Website:</span> ${(company?.website || lead.companyWebsite) ? `<a href="${escapeHtml(company?.website || lead.companyWebsite)}" target="_blank" rel="noopener noreferrer">${escapeHtml(company?.website || lead.companyWebsite)}</a>` : '—'}</div>
                <div class="col-md-6"><span class="text-body-secondary">Source:</span> ${escapeHtml(sourceLabel(lead.source))} · <span class="text-body-secondary">Value:</span> ${money(lead.estimatedValue, lead.currency)}</div>
                ${(company?.description || lead.companyDescription) ? `<div class="col-12"><span class="text-body-secondary">Company notes:</span> ${escapeHtml(company?.description || lead.companyDescription)}</div>` : ''}
                <div class="col-12"><span class="text-body-secondary">Interest:</span> ${lead.interest ? `<strong>${escapeHtml(lead.interest)}</strong>` : '<span class="text-body-secondary">Not captured yet</span>'}</div>
                ${lead.notes ? `<div class="col-12"><span class="text-body-secondary">Notes:</span> ${escapeHtml(lead.notes)}</div>` : ''}
                ${lead.nextStep ? `<div class="col-12"><span class="text-body-secondary">Next step:</span> ${escapeHtml(lead.nextStep)}</div>` : ''}
                ${lead.lastContactAt ? `<div class="col-md-6"><span class="text-body-secondary">Last contact:</span> ${escapeHtml(formatDateTime(lead.lastContactAt, store.timezone()))}</div>` : ''}
                ${lead.callbackAt ? `<div class="col-md-6"><span class="text-body-secondary">Callback:</span> ${escapeHtml(formatDateTime(lead.callbackAt, store.timezone()))}</div>` : ''}
              </div>
              ${latestActivities ? `<div class="mt-3"><div class="small text-uppercase text-body-secondary mb-1">Recent activity</div>${latestActivities}</div>` : ''}
            </div>
          </div>
        </div>
        <div class="col-lg-5">
          <div class="tt-card">
            <div class="tt-card-body">
              <h2 class="tt-card-title mb-2"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Call outcome</h2>
              <div class="mb-2">
                <label class="form-label small" for="sale-sail-cold-interest">Interest / needs</label>
                <textarea class="form-control" id="sale-sail-cold-interest" rows="2" data-sale-sail-cold-interest ${canManage ? '' : 'disabled'} maxlength="1000">${escapeHtml(draft.interest)}</textarea>
              </div>
              <div class="mb-2">
                <label class="form-label small" for="sale-sail-cold-notes">Call notes</label>
                <textarea class="form-control" id="sale-sail-cold-notes" rows="3" data-sale-sail-cold-notes ${canManage ? '' : 'disabled'} maxlength="5000">${escapeHtml(draft.notes)}</textarea>
              </div>
              <div class="row g-2 mb-3">
                <div class="col-8"><label class="form-label small" for="sale-sail-cold-next-step">Next step</label><input class="form-control" id="sale-sail-cold-next-step" data-sale-sail-cold-next-step value="${escapeHtml(draft.nextStep)}" maxlength="300" ${canManage ? '' : 'disabled'}></div>
                <div class="col-4"><label class="form-label small" for="sale-sail-cold-rating">Rating</label><select class="form-select" id="sale-sail-cold-rating" data-sale-sail-cold-rating ${canManage ? '' : 'disabled'}>${['hot', 'warm', 'cold'].map((r) => `<option value="${r}" ${draft.rating === r ? 'selected' : ''}>${titleCase(r)}</option>`).join('')}</select></div>
              </div>
              <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-primary" data-sale-sail-cold-called ${canManage ? '' : 'disabled'}><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Log call &amp; next</button>
                <button type="button" class="btn btn-outline-secondary" data-sale-sail-cold-no-answer ${canManage ? '' : 'disabled'}>No answer &amp; next</button>
                <button type="button" class="btn btn-outline-danger" data-sale-sail-cold-disqualify ${canManage ? '' : 'disabled'}>Not interested</button>
              </div>
              <div class="border-top pt-3">
                <div class="fw-semibold mb-1">Deferred — call back later</div>
                <div class="small text-body-secondary mb-2">Schedules this lead for your queue; it disappears now and reappears at the callback time.</div>
                <div class="row g-2 align-items-end">
                  <div class="col-12"><label class="form-label small" for="sale-sail-cold-callback-at">Callback time (UTC)</label><input type="datetime-local" class="form-control" id="sale-sail-cold-callback-at" data-sale-sail-cold-callback-at ${canManage ? '' : 'disabled'}></div>
                  <div class="col-12 d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-warning btn-sm" data-sale-sail-cold-callback-submit ${canManage ? '' : 'disabled'}><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Queue callback &amp; next</button>
                    <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="60" ${canManage ? '' : 'disabled'}>+1 hour</button>
                    <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="240" ${canManage ? '' : 'disabled'}>+4 hours</button>
                    <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="1440" ${canManage ? '' : 'disabled'}>+1 day</button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>`;

    shell.actionsEl.querySelector('[data-sale-sail-cold-refresh]')?.addEventListener('click', () => load());
    shell.actionsEl.querySelector('[data-sale-sail-cold-import]')?.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); }));
    shell.contentEl.querySelector('[data-sale-sail-cold-prev]')?.addEventListener('click', () => {
      captureDraft(lead.id);
      if (index > 0) {
        index--;
        draw();
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-next]')?.addEventListener('click', () => {
      captureDraft(lead.id);
      if (index < total - 1) {
        index++;
        draw();
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-called]')?.addEventListener('click', () => applyOutcome('called'));
    shell.contentEl.querySelector('[data-sale-sail-cold-no-answer]')?.addEventListener('click', () => applyOutcome('no_answer'));
    shell.contentEl.querySelector('[data-sale-sail-cold-disqualify]')?.addEventListener('click', () => applyOutcome('not_interested'));
    shell.contentEl.querySelector('[data-sale-sail-cold-callback-submit]')?.addEventListener('click', () => {
      const callbackAt = localInputToIso(shell.contentEl.querySelector('[data-sale-sail-cold-callback-at]')?.value || '');
      applyOutcome('callback', callbackAt);
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-callback-preset]').forEach((btn) => btn.addEventListener('click', () => {
      const minutes = Number(btn.getAttribute('data-sale-sail-callback-preset') || 60);
      const callbackAt = new Date(store.nowMs() + minutes * 60000).toISOString();
      applyOutcome('callback', callbackAt);
    }));
  };

  try {
    await load(0);
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load cold calling');
  }
}

// --- Tiny Tickets customers view & reports ----------------------------------

async function renderCustomers(shell) {
  let data;
  try {
    data = await dataSource.getSaleSailCustomers();
  } catch (error) {
    shell.setHeader({ title: 'Tiny Tickets customers', subtitle: 'Current customers, contacts and contracts from Tiny Tickets' });
    shell.contentEl.innerHTML = `<div class="alert alert-warning" role="alert" data-sale-sail-customers-error><strong>Tiny Tickets customer data is unavailable.</strong> ${escapeHtml(errorMessage(error))}</div>`;
    return;
  }
  shell.setHeader({
    title: 'Tiny Tickets customers',
    subtitle: 'Read-only current Tiny Tickets customers, contacts and contracts shared with Sale Sail through cross-app grants',
  });
  const organisations = (data.organisations || []).map((o) => `<tr data-sale-sail-tt-organisation="${escapeHtml(o.id)}"><td><span class="fw-semibold">${escapeHtml(o.name || '')}</span>${o.code ? ` <span class="tt-mono small text-body-secondary">${escapeHtml(o.code)}</span>` : ''}</td><td>${escapeHtml(o.status || '')}</td><td>${escapeHtml(o.accountManagerName || o.accountManagerId || '—')}</td><td>${escapeHtml(o.primaryContactName || '—')}</td></tr>`).join('') || '<tr><td colspan="4" class="text-body-secondary">No Tiny Tickets organisations are visible to your role.</td></tr>';
  const contacts = (data.contacts || []).map((c) => `<tr data-sale-sail-tt-contact="${escapeHtml(c.id)}"><td>${escapeHtml(c.name || '')}</td><td>${escapeHtml(c.email || '')}</td><td>${escapeHtml(c.organisationName || '—')}</td></tr>`).join('') || '<tr><td colspan="3" class="text-body-secondary">No Tiny Tickets contacts are visible to your role.</td></tr>';
  const contracts = (data.contracts || []).map((c) => `<tr data-sale-sail-tt-contract="${escapeHtml(c.id)}"><td><span class="fw-semibold">${escapeHtml(c.name || '')}</span> <span class="tt-mono small text-body-secondary">${escapeHtml(c.reference || '')}</span></td><td>${escapeHtml(c.organisationName || '—')}</td><td>${badge(titleCase(c.status || 'draft'), c.status === 'active' ? 'success' : (c.status === 'draft' ? 'info' : 'secondary'))}</td><td>${safeDate(c.endDate)}</td></tr>`).join('') || '<tr><td colspan="4" class="text-body-secondary">No Tiny Tickets contracts are visible to your role.</td></tr>';
  shell.contentEl.innerHTML = `<div data-sale-sail-customers>
    <div class="alert alert-info d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-shield-check mt-1" aria-hidden="true"></i>
      <div class="small"><strong>Source: Tiny Tickets.</strong> These records are read through Sale Sail's cross-app grant and are owned by Tiny Tickets. Transferring a qualified lead creates new customer records there.</div>
    </div>
    <div class="row g-3 mb-3">
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.organisations ?? 0))}</div><div class="small text-body-secondary">Organisations</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contacts ?? 0))}</div><div class="small text-body-secondary">Contacts</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contracts ?? 0))}</div><div class="small text-body-secondary">Contracts</div></div></div></div>
    </div>
    <div class="tt-card mb-3"><div class="tt-card-body">
      <h2 class="tt-card-title mb-2"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Customer organisations</h2>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-tt-organisations><thead><tr><th scope="col">Organisation</th><th scope="col">Status</th><th scope="col">Account manager</th><th scope="col">Primary contact</th></tr></thead><tbody>${organisations}</tbody></table></div>
    </div></div>
    <div class="row g-3">
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>Customer contacts</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-tt-contacts><thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Organisation</th></tr></thead><tbody>${contacts}</tbody></table></div>
      </div></div></div>
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Customer contracts</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-tt-contracts><thead><tr><th scope="col">Contract</th><th scope="col">Organisation</th><th scope="col">Status</th><th scope="col">Ends</th></tr></thead><tbody>${contracts}</tbody></table></div>
      </div></div></div>
    </div>
  </div>`;
}

async function renderReports(shell) {
  shell.setHeader({ title: 'Reports', subtitle: 'Lead conversion by source, pipeline by stage and checklist completion', actionsHtml: '' });
  let reports;
  try {
    reports = await dataSource.getSaleSailReports();
  } catch (error) {
    shell.contentEl.innerHTML = `<div class="alert alert-warning" role="alert" data-sale-sail-reports-error><strong>Sale Sail reports are unavailable.</strong> ${escapeHtml(errorMessage(error))}</div>`;
    return;
  }
  const sources = (reports.leads?.bySource || []).map((row) => `<tr>
    <td>${escapeHtml(sourceLabel(row.source))}</td><td class="text-end">${escapeHtml(String(row.total))}</td><td class="text-end">${escapeHtml(String(row.converted))}</td><td class="text-end">${Number(row.total) > 0 ? Math.round((Number(row.converted) * 100) / Number(row.total)) : 0}%</td>
  </tr>`).join('') || '<tr><td colspan="4" class="text-body-secondary">No leads recorded yet.</td></tr>';
  const reportValueList = (rows, key) => {
    const list = Array.isArray(rows) ? rows : [];
    return list.length ? list.map((row) => money(row[key] ?? 0, row.currency || '')).join(' · ') : '—';
  };
  const stages = (reports.pipeline || []).map((row) => `<tr>
    <td>${badge(titleCase(row.stage), STAGE_TONES[row.stage] || 'secondary')}</td><td class="text-end">${escapeHtml(String(row.count))}</td><td class="text-end">${reportValueList(row.byCurrency, 'value')}</td><td class="text-end">${reportValueList(row.byCurrency, 'weighted')}</td>
  </tr>`).join('');
  shell.contentEl.innerHTML = `<div data-sale-sail-reports>
    <div class="row g-3 mb-3">
      <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.total ?? 0))}</div><div class="small text-body-secondary">Leads</div></div></div></div>
      <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.conversionRate ?? 0))}%</div><div class="small text-body-secondary">Lead conversion</div></div></div></div>
      <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.opportunities?.winRate ?? 0))}%</div><div class="small text-body-secondary">Opportunity win rate</div></div></div></div>
      <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.checklist?.percent ?? 0))}%</div><div class="small text-body-secondary">Checklist completion</div></div></div></div>
    </div>
    <div class="row g-3">
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2">Lead conversion by source</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-sources><thead><tr><th scope="col">Source</th><th scope="col" class="text-end">Leads</th><th scope="col" class="text-end">Converted</th><th scope="col" class="text-end">Rate</th></tr></thead><tbody>${sources}</tbody></table></div>
      </div></div></div>
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2">Pipeline by stage</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-pipeline><thead><tr><th scope="col">Stage</th><th scope="col" class="text-end">Count</th><th scope="col" class="text-end">Value</th><th scope="col" class="text-end">Weighted</th></tr></thead><tbody>${stages}</tbody></table></div>
      </div></div></div>
    </div>
  </div>`;
}

/** Single page entry used by every Sale Sail route. */
export async function renderSaleSailPage(ctx = {}) {
  const route = resolveRoute(ctx);
  const shell = renderShell({
    path: ctx.path || '/sale-sail',
    title: 'Sale Sail',
    subtitle: 'CRM pipeline and cold-call-to-sale assistant',
    contentHtml: '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading Sale Sail…</div></div>',
  });
  renderSaleSailSidebar(shell, route.section, route.id || '');
  if (!store.can('app:sale_sail:view')) {
    shell.contentEl.innerHTML = pageErrorHtml({ message: 'Your role does not include permission to view Sale Sail.' }, 'Sale Sail unavailable');
    return;
  }
  try {
    if (route.leadDetail) await renderLeadDetail(shell, route.id);
    else if (route.opportunityDetail) await renderOpportunityDetail(shell, route.id);
    else if (route.section === 'cold-calling') await renderColdCalling(shell);
    else if (route.section === 'leads') await renderLeads(shell);
    else if (route.section === 'pipeline') await renderPipelineList(shell);
    else if (route.section === 'companies') await renderCompanies(shell);
    else if (route.section === 'activities') await renderActivities(shell);
    else if (route.section === 'customers') await renderCustomers(shell);
    else if (route.section === 'reports') await renderReports(shell);
    else await renderOverview(shell, ctx);
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load Sale Sail');
  }
}
