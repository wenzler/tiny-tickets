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
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog, browserTimeZone, toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso } from '../core/dom.js';
import { renderSaleSailSidebar } from '../ui/plugin-sidebar.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';

const LEAD_STATUS_TONES = { new: 'info', working: 'primary', qualified: 'success', converted: 'dark', disqualified: 'secondary' };
const LEAD_RATING_TONES = { hot: 'danger', warm: 'warning', cold: 'info' };
const STAGE_TONES = { prospecting: 'info', qualification: 'primary', proposal: 'warning', negotiation: 'primary', won: 'success', lost: 'secondary' };
const OFFER_STATUS_TONES = { draft: 'secondary', pending_approval: 'warning', changes_requested: 'danger', prepared: 'info', sent: 'primary', accepted: 'success', declined: 'danger', superseded: 'secondary' };
const SOURCE_LABELS = { outbound_call: 'Outbound cold call', inbound_email: 'Inbound email', referral: 'Referral', web: 'Website', event: 'Event', manual: 'Manual / other', existing_customer: 'Existing TT customer' };
const ACTIVITY_ICONS = { call: 'bi-telephone', email: 'bi-envelope', info_email: 'bi-envelope-paper', offering: 'bi-file-earmark-text', follow_up: 'bi-arrow-repeat', meeting: 'bi-people', note: 'bi-journal-text', task: 'bi-check2-square' };
const ACTION_TYPES = [['call', 'Call'], ['email', 'Email'], ['info_package', 'Send info package'], ['offering', 'Send offering'], ['follow_up', 'Follow-up'], ['recap', 'Recap email'], ['transfer', 'Transfer lead'], ['meeting', 'Meeting']];
let pendingPrepLeadId = '';
const SAMPLE_COLD_CALL_TABLE = [
  { companyName: 'Northwind Manufacturing', contactName: 'Elena Fischer', email: 'elena.fischer@northwind-mfg.example', phone: '+44 20 7946 0301', jobTitle: 'Head of IT', interest: 'Slow ticket triage across two sites', callReason: 'Show how a shared service desk cuts response time', currentSolution: 'Shared mailbox and spreadsheets', stakeholders: 'CFO and Site Manager', bestCallTime: 'Tue-Thu 09:00-11:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Blue Harbour Clinics', contactName: 'Marcus Webb', email: 'marcus.webb@blueharbour.example', phone: '+44 20 7946 0302', jobTitle: 'Operations Manager', interest: 'Needs after-hours support cover', callReason: 'Discuss out-of-hours service desk cover', currentSolution: 'In-house IT generalist', stakeholders: 'Practice Manager', bestCallTime: 'Mon-Wed 14:00-16:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Kestrel Freight', contactName: 'Aisha Rahman', email: 'aisha.rahman@kestrel.example', phone: '+44 20 7946 0303', jobTitle: 'IT Manager', interest: 'Wants to compare managed service providers', callReason: 'Offer a quick comparison for their current support', currentSolution: 'Regional MSP contract due for renewal', stakeholders: 'Procurement and Finance', bestCallTime: 'Thu-Fri 10:00-12:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Orchard & Vale Legal', contactName: 'Tom Bennett', email: 'tom.bennett@orchardvale.example', phone: '+44 20 7946 0304', jobTitle: 'Practice Director', interest: 'Concerned about document and email security', callReason: 'Talk through secure managed IT for legal teams', currentSolution: 'Break-fix IT provider', stakeholders: 'Managing Partner', bestCallTime: 'Tue 08:30-10:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Cedar Retail Group', contactName: 'Sofia Martins', email: 'sofia.martins@cedarretail.example', phone: '+44 20 7946 0305', jobTitle: 'Finance Director', interest: 'Budget planning for next year IT support', callReason: 'Share predictable per-user support pricing', currentSolution: 'Ad-hoc support invoices', stakeholders: 'CEO and Store Ops', bestCallTime: 'Wed 11:00-13:00', notes: 'Sample test contact for cold-call practice.' },
];

function saleSailOwnerOptionsHtml(selected = '', { unassigned = true, all = false } = {}) {
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const parts = [];
  if (unassigned) parts.push(`<option value=""${selected === '' ? ' selected' : ''}>Unassigned</option>`);
  if (all) parts.push(`<option value="all"${selected === 'all' ? ' selected' : ''}>All owners</option>`);
  parts.push(`<option value="me"${selected === 'me' ? ' selected' : ''}>My records</option>`);
  parts.push(`<option value="unassigned"${selected === 'unassigned' ? ' selected' : ''}>Unassigned</option>`);
  for (const owner of owners) {
    const id = String(owner.id ?? owner.value ?? '');
    if (!id || id === 'me' || id === 'unassigned') continue;
    parts.push(`<option value="${escapeHtml(id)}"${selected === id ? ' selected' : ''}>${escapeHtml(owner.label || owner.name || id)}</option>`);
  }
  return parts.join('');
}

function titleCase(value) {
  return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

function normaliseMultiline(value) {
  return String(value || '').replace(/\\r\\n|\\n|\\r/g, '\n').replace(/\r\n?/g, '\n');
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
  const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(String(value));
  const timezone = dateOnly ? 'UTC' : browserTimeZone();
  return escapeHtml(withTime && !dateOnly ? formatDateTime(value, timezone) : formatDate(value, timezone));
}

/** Build a CTI-friendly tel: URI (keeps a leading + and digits only). */
function telHref(phone) {
  const normalized = String(phone || '').trim().replace(/[^\d+]/g, '');
  return normalized ? `tel:${normalized}` : '';
}

function telLink(phone, extraClass = '') {
  const raw = String(phone || '').trim();
  if (!raw) return '<span class="text-body-secondary">—</span>';
  const href = telHref(raw);
  if (!href) return escapeHtml(raw);
  return `<a class="${escapeHtml(extraClass)}" href="${escapeHtml(href)}" data-cti-tel-link>${escapeHtml(raw)}</a>`;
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
  if (path === '/sale-sail/campaigns') return { section: 'campaigns' };
  if (path === '/sale-sail/cold-calling') return { section: 'cold-calling' };
  if (path === '/sale-sail/follow-ups') return { section: 'follow-ups' };
  if (path === '/sale-sail/leads') return { section: 'leads' };
  if (path === '/sale-sail/pipeline') return { section: 'pipeline' };
  if (path === '/sale-sail/companies') return { section: 'companies' };
  if (path === '/sale-sail/activities') return { section: 'activities' };
  if (path === '/sale-sail/mail') return { section: 'mail' };
  if (path === '/sale-sail/approvals') return { section: 'approvals' };
  if (path === '/sale-sail/customers') return { section: 'customers' };
  if (path === '/sale-sail/reports') return { section: 'reports' };
  return { section: 'overview' };
}

// --- Modals & actions -------------------------------------------------------

async function openLeadModal(lead, onSaved, presets = {}) {
  const values = lead ? {
    companyName: lead.companyName, contactName: lead.contactName, email: lead.email, phone: lead.phone,
    jobTitle: lead.jobTitle, source: lead.source, status: lead.status === 'converted' ? 'qualified' : lead.status,
    rating: lead.rating, ownerId: lead.ownerId || '', estimatedValue: lead.estimatedValue, currency: lead.currency,
    nextStep: lead.nextStep, nextActionType: lead.nextActionType || 'call',
    nextActionAt: toInputDateTime(lead.nextActionAt), notes: lead.notes, interest: lead.interest || '',
    bestCallTime: lead.bestCallTime || '', callAttempts: lead.callAttempts ?? 0, doNotCall: Boolean(lead.doNotCall),
    currentSolution: lead.currentSolution || '', stakeholders: lead.stakeholders || '',
    campaignId: lead.campaignId || '', companyNotes: lead.companyNotes || '', contactNotes: lead.contactNotes || '',
    callScriptOverride: lead.callScriptOverride || '', employees: lead.employees || '', annualTurnover: lead.annualTurnover || '',
    profitTrend: lead.profitTrend || '', keyPeople: lead.keyPeople || '', referrerName: lead.referrerName || '',
    referrerEmail: lead.referrerEmail || '', referrerPhone: lead.referrerPhone || '',
    industry: lead.industry || lead.company?.industry || '', website: lead.website || lead.company?.website || '',
    city: lead.city || lead.company?.city || '', country: lead.country || lead.company?.country || '',
    companyDescription: lead.companyDescription || lead.company?.description || '',
  } : { currency: 'EUR', source: 'outbound_call', status: 'new', rating: 'warm', nextActionType: 'call', doNotCall: false, callAttempts: 0, campaignId: '', industry: '', website: '', city: '', country: '', companyDescription: '', ...presets };
  try {
    const saved = await openFormModal({
      title: lead ? `Edit lead — ${lead.companyName}` : 'New lead',
      formName: 'sale_sail_lead',
      values,
      localDateTime: true,
      onChange: null,
      onSubmit: async (payload) => (lead
        ? dataSource.updateSaleSailLead(lead.id, payload)
        : dataSource.createSaleSailLead(payload)),
    });
    if (saved) {
      if (!lead && saved.id) pendingPrepLeadId = saved.id;
      toast(lead ? 'Lead updated.' : 'Lead created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Lead not saved');
  }
}

function rememberSaleSailOpportunity(opportunity) {
  if (!opportunity?.id || !store.state.meta) return;
  const existing = Array.isArray(store.state.meta.saleSailOpportunities) ? store.state.meta.saleSailOpportunities : [];
  if (existing.some((row) => String(row.id) === String(opportunity.id))) return;
  store.state.meta = {
    ...store.state.meta,
    saleSailOpportunities: [...existing, { id: opportunity.id, name: opportunity.name || '', label: opportunity.name || String(opportunity.id) }],
  };
}

async function openOpportunityModal(opportunity, onSaved, presets = {}) {
  const values = opportunity ? {
    name: opportunity.name, leadId: opportunity.leadId || '', companyName: opportunity.companyName,
    contactName: opportunity.contactName, email: opportunity.email, stage: opportunity.stage,
    amount: opportunity.amount, currency: opportunity.currency, probability: opportunity.probability,
    expectedCloseDate: opportunity.expectedCloseDate || '', ownerId: opportunity.ownerId || '',
    nextStep: opportunity.nextStep, lostReason: opportunity.lostReason, winReason: opportunity.winReason || '', notes: opportunity.notes,
  } : { stage: 'prospecting', currency: 'EUR', ...presets };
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
      if (!opportunity) rememberSaleSailOpportunity(saved);
      toast(opportunity ? 'Opportunity updated.' : 'Opportunity created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Opportunity not saved');
  }
}

function opportunityPresetsFromLead(lead) {
  return {
    leadId: lead.id || '',
    name: `${lead.companyName || 'Prospect'} — ${lead.contactName || 'Contact'}`,
    companyName: lead.companyName || '',
    contactName: lead.contactName || '',
    email: lead.email || lead.contact?.email || '',
    amount: lead.estimatedValue,
    currency: lead.currency || 'EUR',
    ownerId: lead.ownerId || '',
    nextStep: lead.nextStep || '',
    notes: lead.notes || '',
    stage: 'qualification',
  };
}

function leadOpportunityChoices(lead) {
  return Array.isArray(lead?.opportunities) ? lead.opportunities : [];
}

function defaultLeadOpportunity(lead) {
  const choices = leadOpportunityChoices(lead);
  return choices.find((opportunity) => !['won', 'lost'].includes(String(opportunity.stage || ''))) || choices[0] || null;
}

function offerPresetsFromLead(lead, opportunity = null) {
  return {
    opportunityId: opportunity?.id || '',
    title: `${lead.companyName || 'Prospect'} — offer`,
    amount: opportunity?.amount ?? lead.estimatedValue,
    currency: opportunity?.currency || lead.currency || 'EUR',
    offerType: store.state.meta?.saleSailDefaultOfferType || 'formal',
    bodyText: offeringTemplateBody(lead),
  };
}

function offerTypeRequiresPdf(type) {
  const options = Array.isArray(store.state.meta?.saleSailOfferTypes) ? store.state.meta.saleSailOfferTypes : [];
  const match = options.find((option) => String(option.id || option.value || '') === String(type));
  return match ? match.requiresPdf !== false : true;
}

async function openOfferModal(offer, onSaved, presets = {}, { opportunityIds = null } = {}) {
  const values = offer ? {
    title: offer.title || '', offerType: offer.offerType || 'formal', amount: offer.amount,
    currency: offer.currency || 'EUR', opportunityId: offer.opportunityId || '',
    bodyText: offer.bodyText || '', notes: offer.notes || '',
  } : {
    currency: 'EUR',
    offerType: store.state.meta?.saleSailDefaultOfferType || 'formal',
    bodyText: '',
    ...presets,
  };
  const existingAttachments = offer && Array.isArray(offer.attachments) ? offer.attachments : [];
  let selectedPdf = null;
  let savedOfferId = offer?.id || '';
  try {
    const saved = await openFormModal({
      title: offer ? `Edit offer — ${offer.title}` : 'New offer',
      formName: 'sale_sail_offer',
      values,
      context: Array.isArray(opportunityIds) && opportunityIds.length ? { opportunityIds } : {},
      onRenderer: (renderer) => {
        const wrap = document.createElement('div');
        wrap.className = 'row g-2 mt-1';
        const existingHtml = existingAttachments.length
          ? `<div class="small text-body-secondary mt-1" data-sale-sail-offer-existing-files>Current attachments: ${existingAttachments.map((attachment) => escapeHtml(attachment.filename || 'attachment')).join(', ')}</div>`
          : '';
        wrap.innerHTML = `<div class="col-12">
          <label class="form-label tt-label" for="sale-sail-offer-pdf">Offer PDF <span class="text-body-secondary fw-normal" data-sale-sail-offer-pdf-optional>${existingAttachments.length ? '(replaces the current PDF on save)' : ''}</span></label>
          <input class="form-control form-control-sm" type="file" id="sale-sail-offer-pdf" accept="application/pdf,.pdf" data-sale-sail-offer-pdf>
          ${existingHtml}
          <div class="form-text" data-sale-sail-offer-pdf-hint></div>
        </div>`;
        renderer.formEl.appendChild(wrap);
        const input = wrap.querySelector('[data-sale-sail-offer-pdf]');
        const typeSelect = renderer.formEl.querySelector('select[name="offerType"]');
        const hint = wrap.querySelector('[data-sale-sail-offer-pdf-hint]');
        const optionalLabel = wrap.querySelector('[data-sale-sail-offer-pdf-optional]');
        const syncPdfHint = () => {
          const requiresPdf = offerTypeRequiresPdf(typeSelect?.value || 'formal');
          if (hint) {
            hint.textContent = requiresPdf
              ? 'PDF only, checked for type and integrity. Required before submitting this offer type to a sales manager for approval.'
              : 'PDF only, checked for type and integrity. Optional for preliminary offers; attach it when available.';
          }
          if (optionalLabel) {
            optionalLabel.textContent = existingAttachments.length
              ? '(replaces the current PDF on save)'
              : (requiresPdf ? '(required before approval)' : '(optional)');
          }
        };
        typeSelect?.addEventListener('change', syncPdfHint);
        syncPdfHint();
        input?.addEventListener('change', () => {
          const file = input.files?.[0] || null;
          if (file && !/\.pdf$/i.test(file.name || '')) {
            toast('Choose a PDF file for the offer.', { type: 'warning', title: 'Sale Sail offers' });
            input.value = '';
            selectedPdf = null;
            return;
          }
          selectedPdf = file;
        });
      },
      onSubmit: async (payload) => {
        const savedOffer = savedOfferId
          ? await dataSource.updateSaleSailOffer(savedOfferId, payload)
          : await dataSource.createSaleSailOffer(payload);
        savedOfferId = savedOffer?.id || savedOfferId;
        if (selectedPdf && savedOfferId) {
          await dataSource.uploadAttachment('sale_sail_offer', savedOfferId, selectedPdf);
          selectedPdf = null;
          for (const existing of existingAttachments) {
            const isPdf = String(existing.extension || '').toLowerCase() === 'pdf'
              || String(existing.mime || '').toLowerCase() === 'application/pdf';
            if (isPdf && existing.id) {
              try {
                await dataSource.deleteAttachment(existing.id);
              } catch {
                // The new PDF is already attached; keep the offer saved if an old PDF could not be removed.
              }
            }
          }
        }
        return savedOffer;
      },
    });
    if (saved) {
      toast(offer ? 'Offer updated.' : 'Offer saved.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Offer not saved');
  }
}

function openApprovalDecisionModal({ title, intro = '', noteLabel = 'Note', requireNote = false, submitLabel = 'Approve', onSubmit }) {
  const controller = openModal({
    title,
    bodyHtml: `<div data-sale-sail-decision-modal>
      ${intro ? `<p class="small text-body-secondary">${escapeHtml(intro)}</p>` : ''}
      <label class="form-label small" for="sale-sail-decision-note">${escapeHtml(noteLabel)}${requireNote ? ' <span class="text-danger" aria-hidden="true">*</span>' : ' <span class="text-body-secondary fw-normal">(optional)</span>'}</label>
      <textarea class="form-control" id="sale-sail-decision-note" rows="3" maxlength="1000" data-sale-sail-decision-note placeholder="${requireNote ? 'Explain what needs to change…' : 'Optional note for the owner…'}"></textarea>
      <div class="small text-danger mt-1 d-none" data-sale-sail-decision-error role="alert"></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-sale-sail-decision-submit>${escapeHtml(submitLabel)}</button>`,
  });
  const noteEl = controller.el.querySelector('[data-sale-sail-decision-note]');
  const errorEl = controller.el.querySelector('[data-sale-sail-decision-error]');
  const button = controller.el.querySelector('[data-sale-sail-decision-submit]');
  button?.addEventListener('click', async () => {
    const note = noteEl?.value?.trim() || '';
    if (requireNote && !note) {
      if (errorEl) { errorEl.textContent = 'Enter a note explaining the decision.'; errorEl.classList.remove('d-none'); }
      noteEl?.focus();
      return;
    }
    if (button) button.disabled = true;
    try {
      await onSubmit(note);
      controller.hide();
    } catch (error) {
      if (button) button.disabled = false;
      if (errorEl) { errorEl.textContent = errorMessage(error); errorEl.classList.remove('d-none'); }
    }
  });
  controller.show();
}

async function openCampaignModal(campaign, onSaved) {
  const materialText = (materials) => (Array.isArray(materials) ? materials : []).map((m) => `${m.label || ''}${m.url ? ` | ${m.url}` : ''}`).join('\n');
  const values = campaign ? {
    name: campaign.name || '', product: campaign.product || '', context: campaign.context || '',
    keyMessages: campaign.keyMessages || '', objectionHandling: campaign.objectionHandling || '',
    callScript: campaign.callScript || '', materials: materialText(campaign.materials),
    infoPackageSubject: campaign.infoPackageSubject || '', infoPackageBody: campaign.infoPackageBody || '',
  } : {};
  try {
    const saved = await openFormModal({
      title: campaign ? `Edit campaign — ${campaign.name}` : 'New campaign',
      formName: 'sale_sail_campaign',
      values,
      onSubmit: async (payload) => (campaign
        ? dataSource.updateSaleSailCampaign(campaign.id, payload)
        : dataSource.createSaleSailCampaign(payload)),
    });
    if (saved) {
      toast(campaign ? 'Campaign updated.' : 'Campaign created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Campaign not saved');
  }
}

async function renderCampaigns(shell) {
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailCampaigns();
    const campaigns = Array.isArray(data.items) ? data.items : [];
    shell.setHeader({
      title: 'Campaigns',
      subtitle: 'Campaign briefs and product context that power the call script for a set of leads',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-campaign><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New campaign</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-campaigns>
      <div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Set the product/portfolio, owned call script, info materials and email template here. Leads pick a campaign and may override the script per lead.</div>
      ${campaigns.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-campaigns-table" aria-label="Campaigns"></table></div></div></div>' : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No campaigns yet. Create one before adding campaign leads.</div></div>'}
    </div>`;
    if (campaigns.length) {
      initDataTable('#sale-sail-campaigns-table', {
        data: campaigns,
        tableClass: 'tt-table-stack',
        entityLabel: 'campaigns',
        searchPlaceholder: 'Search campaigns…',
        pagination: campaigns.length > 10,
        columns: [
          {
            field: 'name', title: 'Campaign', sortable: true,
            formatter: (value, campaign) => `<div data-sale-sail-campaign="${escapeHtml(campaign.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><span class="fw-semibold">${escapeHtml(campaign.name)}</span>${campaign.product ? badge(campaign.product, 'primary', 'bi-box') : ''}</div>${badge(`${Number(campaign.openLeadCount ?? 0)} open / ${Number(campaign.leadCount ?? 0)} leads`, 'light')}<div class="small text-body-secondary mt-1">${campaign.context ? escapeHtml(campaign.context) : 'No campaign context captured yet.'}</div></div>`,
          },
          {
            field: 'keyMessages', title: 'Key messages / objections', sortable: false,
            formatter: (value, campaign) => `<div class="small">${campaign.keyMessages ? `<div><strong>Key:</strong> ${escapeHtml(campaign.keyMessages)}</div>` : ''}${campaign.objectionHandling ? `<div class="text-body-secondary"><strong>Objections:</strong> ${escapeHtml(campaign.objectionHandling)}</div>` : ''}</div>`,
          },
          {
            field: 'callScript', title: 'Call script & materials', sortable: false,
            formatter: (value, campaign) => `<div class="small">${campaign.callScript ? `<details><summary class="fw-semibold" style="cursor:pointer">Call script</summary><div class="mt-1" style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(campaign.callScript))}</div></details>` : '<span class="text-body-secondary">No base script yet</span>'}${Array.isArray(campaign.materials) && campaign.materials.length ? `<div class="mt-1"><strong>Materials:</strong> ${campaign.materials.map((m) => m.url ? `<a class="me-2" href="${escapeHtml(m.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(m.label || m.url)}</a>` : `<span class="me-2">${escapeHtml(m.label || '')}</span>`).join('')}</div>` : ''}</div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 96, formatter: (value, campaign) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-campaign="${escapeHtml(campaign.id)}" title="Edit campaign"><i class="bi bi-pencil" aria-hidden="true"></i></button> <button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-campaign="${escapeHtml(campaign.id)}" title="Delete campaign"><i class="bi bi-trash3" aria-hidden="true"></i></button>` }] : []),
        ],
      });
    }
    const byId = new Map(campaigns.map((campaign) => [campaign.id, campaign]));
    shell.actionsEl.querySelector('[data-sale-sail-new-campaign]')?.addEventListener('click', () => openCampaignModal(null, draw));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-campaign]').forEach((btn) => btn.addEventListener('click', () => openCampaignModal(byId.get(btn.getAttribute('data-sale-sail-edit-campaign')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-campaign]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-delete-campaign');
      confirmAndDelete({ title: 'Delete campaign', message: 'Delete this campaign? Reassign its leads first.', action: () => dataSource.deleteSaleSailCampaign(id), done: draw });
    }));
  };
  await draw();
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

function actionTypeLabel(value) {
  const match = ACTION_TYPES.find(([key]) => key === value);
  return match ? match[1] : titleCase(value || 'Next action');
}

function checklistFieldHtml(item, field, readonly, prefix) {
  const safePrefix = String(prefix || 'x').replace(/[^a-z0-9_-]/gi, '');
  const safeKey = String(field.key || '').replace(/[^a-z0-9_-]/gi, '-');
  const id = `sale-field-${safePrefix}-${safeKey}`;
  const type = String(field.type || 'text');
  const value = field.value ?? '';
  const disabled = readonly ? 'disabled' : '';
  const max = Number(field.maxLength || 0) > 0 ? `maxlength="${Number(field.maxLength)}"` : '';
  const required = field.required ? '<span class="text-danger" aria-hidden="true">*</span>' : '';
  const label = `<label class="form-label small mb-1" for="${escapeHtml(id)}">${escapeHtml(field.label || field.key)} ${required}</label>`;
  const common = `id="${escapeHtml(id)}" data-sale-sail-checklist-field="${escapeHtml(field.key)}" ${disabled}`;
  let control;
  if (type === 'textarea') {
    control = `<textarea class="form-control form-control-sm" rows="2" ${common} ${max} placeholder="${escapeHtml(field.placeholder || '')}">${escapeHtml(String(value))}</textarea>`;
  } else if (type === 'select') {
    const options = Array.isArray(field.options) ? field.options : [];
    const hasCurrent = options.some((option) => String(typeof option === 'object' ? option.value : option) === String(value));
    const optionHtml = `${!field.required && !hasCurrent ? '<option value="">—</option>' : (!hasCurrent ? '<option value="">Select…</option>' : '')}${options.map((option) => {
      const optValue = typeof option === 'object' ? option.value : option;
      const optLabel = typeof option === 'object' ? (option.label || option.value) : option;
      return `<option value="${escapeHtml(String(optValue))}" ${String(optValue) === String(value) ? 'selected' : ''}>${escapeHtml(titleCase(String(optLabel)))}</option>`;
    }).join('')}`;
    control = `<select class="form-select form-select-sm" ${common}>${optionHtml}</select>`;
  } else {
    const inputType = ['number', 'url', 'tel', 'datetime-local'].includes(type) ? type : 'text';
    const shownValue = inputType === 'datetime-local' ? toInputDateTime(value) : String(value);
    const extra = inputType === 'number' ? 'min="0" step="0.01"' : '';
    control = `<input class="form-control form-control-sm" type="${inputType}" ${common} ${extra} ${max} value="${escapeHtml(shownValue)}" placeholder="${escapeHtml(field.placeholder || '')}">`;
  }
  return `<div class="col-md-6 ${type === 'textarea' || type === 'url' ? 'col-12' : ''}"><div>${label}${control}</div></div>`;
}

function checklistHtml(state, { readonly = false, attrs = '', label = 'Prep assistant' } = {}) {
  const items = Array.isArray(state?.items) ? state.items : [];
  const done = Number(state?.done ?? 0);
  const total = Number(state?.total ?? items.length);
  const complete = Boolean(state?.complete);
  const listHtml = items.map((item) => {
    const id = `sale-step-${String(attrs || 'x').replace(/[^a-z0-9_-]/gi, '')}-${item.id}`;
    return `<button type="button" class="btn btn-sm text-start d-flex align-items-center gap-2 ${item.done ? 'btn-success' : 'btn-outline-secondary'}" id="${escapeHtml(id)}" data-sale-sail-checklist-edit="${escapeHtml(item.id)}" data-sale-sail-checklist-step="${escapeHtml(item.id)}" data-sale-sail-checklist-item="${escapeHtml(item.id)}" aria-pressed="${item.done ? 'true' : 'false'}" title="${escapeHtml(item.hint || item.label || '')}" ${readonly ? 'disabled' : ''}>
      <i class="bi ${item.done ? 'bi-check-circle-fill' : 'bi-circle'}" aria-hidden="true"></i>
      <span class="flex-grow-1 text-truncate">${escapeHtml(item.label)}</span>
      ${item.id === state.next && !complete ? '<span class="badge text-bg-primary">Next</span>' : ''}
    </button>`;
  }).join('');
  return `<section class="tt-card mb-3" data-sale-sail-assistant>
    <div class="tt-card-body py-2">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>${escapeHtml(label)}</h2>
        ${badge(complete ? 'Done' : `${done}/${total}`, complete ? 'success' : 'primary', complete ? 'bi-check-circle' : 'bi-list-check')}
      </div>
      <div class="d-grid gap-1" data-sale-sail-checklist>${listHtml || '<div class="text-body-secondary small">No checklist steps configured.</div>'}</div>
    </div>
  </section>`;
}

function openChecklistStepModal({ item, attrs = '', onSave, onReopen = null }) {
  const fields = Array.isArray(item.fields) ? item.fields : [];
  const controller = openModal({
    title: item.label || 'Preparation step',
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-checklist-modal>
      ${item.hint ? `<p class="small text-body-secondary">${escapeHtml(item.hint)}</p>` : ''}
      ${fields.length ? `<div class="row g-2">${fields.map((field) => checklistFieldHtml(item, field, false, `modal-${attrs}-${item.id}`)).join('')}</div>` : '<p class="small text-body-secondary">No extra details to fill for this step.</p>'}
      <div class="form-text mt-2">Saving updates the lead/company/contact and marks the step complete when its required fields are filled.</div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      ${item.done && typeof onReopen === 'function' ? '<button type="button" class="btn btn-outline-warning" data-sale-sail-checklist-modal-reopen><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reopen step</button>' : ''}
      <button type="button" class="btn btn-primary" data-sale-sail-checklist-modal-save><i class="bi bi-save me-1" aria-hidden="true"></i>Save step</button>`,
  });
  const saveBtn = controller.el.querySelector('[data-sale-sail-checklist-modal-save]');
  saveBtn?.addEventListener('click', async () => {
    const payload = {};
    controller.el.querySelectorAll('[data-sale-sail-checklist-field]').forEach((input) => {
      payload[input.getAttribute('data-sale-sail-checklist-field')] = input.type === 'datetime-local' ? localInputToIso(input.value) : input.value;
    });
    saveBtn.disabled = true;
    try {
      await onSave(payload);
      controller.hide();
    } catch (error) {
      saveBtn.disabled = false;
      showError(error, 'Checklist step not saved');
    }
  });
  controller.el.querySelector('[data-sale-sail-checklist-modal-reopen]')?.addEventListener('click', async (event) => {
    const btn = event.currentTarget;
    btn.disabled = true;
    try {
      await onReopen();
      controller.hide();
    } catch (error) {
      btn.disabled = false;
      showError(error, 'Checklist step not reopened');
    }
  });
  controller.show();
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
          ${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body" style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}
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

function offerPermissions(offer, canManage = false) {
  if (offer && offer.permissions && typeof offer.permissions === 'object') return offer.permissions;
  const status = String(offer?.status || 'draft');
  const editable = canManage && ['draft', 'changes_requested'].includes(status);
  return {
    canEdit: editable,
    canDelete: canManage && status !== 'pending_approval' && ['draft', 'changes_requested'].includes(status),
    canSubmit: editable,
    canApprove: false,
    canRequestChanges: false,
    canSendOffer: canManage && status === 'prepared',
    canMarkAccepted: canManage && status === 'sent',
    canMarkDeclined: canManage && ['prepared', 'sent'].includes(status),
    canSupersede: canManage && ['prepared', 'sent', 'accepted', 'declined'].includes(status),
  };
}

function offersCardHtml(offers, { canManage = false, canApprove = false, leadId = '', opportunityId = '', heading = 'Offers & price history', showNew = true } = {}) {
  const items = Array.isArray(offers) ? offers : [];
  const latest = items[0] || null;
  const list = items.map((offer) => {
    const perms = offerPermissions(offer, canManage);
    const status = String(offer.status || 'draft');
    const actions = [];
    if (perms.canSubmit) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-submit-offer="${escapeHtml(offer.id)}" title="Submit for manager approval"><i class="bi bi-send-check me-1" aria-hidden="true"></i>Submit for approval</button>`);
    if (perms.canApprove) actions.push(`<button type="button" class="btn btn-success btn-sm" data-sale-sail-approve-offer="${escapeHtml(offer.id)}" title="Approve offer"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Approve</button>`);
    if (perms.canRequestChanges) actions.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-request-changes-offer="${escapeHtml(offer.id)}" title="Request changes"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Request changes</button>`);
    if (perms.canSendOffer) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-send-offer="${escapeHtml(offer.id)}" title="Email this approved offer to the customer"><i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>Send offer</button>`);
    if (perms.canMarkAccepted) actions.push(`<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-offer-status="accepted" data-sale-sail-offer-id="${escapeHtml(offer.id)}">Mark accepted</button>`);
    if (perms.canMarkDeclined) actions.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-offer-status="declined" data-sale-sail-offer-id="${escapeHtml(offer.id)}">Mark declined</button>`);
    if (perms.canSupersede) actions.push(`<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-offer-status="superseded" data-sale-sail-offer-id="${escapeHtml(offer.id)}">Supersede</button>`);
    if (perms.canEdit) actions.push(`<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-offer="${escapeHtml(offer.id)}" title="Edit offer" aria-label="Edit offer ${escapeHtml(offer.title || '')}"><i class="bi bi-pencil" aria-hidden="true"></i></button>`);
    if (perms.canDelete) actions.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-offer="${escapeHtml(offer.id)}" title="Delete offer" aria-label="Delete offer ${escapeHtml(offer.title || '')}"><i class="bi bi-trash3" aria-hidden="true"></i></button>`);
    const approvalBits = [];
    if (offer.submittedByName) approvalBits.push(`Submitted by ${escapeHtml(offer.submittedByName)}${offer.submittedAt ? ` · ${safeDate(offer.submittedAt, true)}` : ''}`);
    if (offer.decidedByName) approvalBits.push(`${status === 'changes_requested' ? 'Changes requested' : 'Decided'} by ${escapeHtml(offer.decidedByName)}${offer.decidedAt ? ` · ${safeDate(offer.decidedAt, true)}` : ''}`);
    if (offer.sentAt) approvalBits.push(`Emailed${offer.recipientEmail ? ` to ${escapeHtml(offer.recipientEmail)}` : ''}${offer.sentByName ? ` by ${escapeHtml(offer.sentByName)}` : ''} · ${safeDate(offer.sentAt, true)}`);
    if (offer.selfApproved) approvalBits.push('Self-approved — sole eligible approver');
    if (status === 'pending_approval' && offer.permissions?.selfApprovalSole) approvalBits.push('You are the sole eligible approver; approving your own offer will be recorded as self-approved');
    if (status === 'pending_approval' && offer.permissions?.selfApprovalBlocked) approvalBits.push('Another eligible approver must review this offer');
    return `<article class="list-group-item tt-sale-activity px-0" data-sale-sail-offer="${escapeHtml(offer.id)}" data-offer-status="${escapeHtml(status)}">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="fw-semibold">${escapeHtml(offer.title || 'Offer')}</span>
          ${badge(offer.offerTypeLabel || titleCase(offer.offerType || 'formal'), offer.offerType === 'preliminary' ? 'info' : 'secondary', 'bi-tag')}
          ${badge(titleCase(status || 'draft'), OFFER_STATUS_TONES[status] || 'secondary', 'bi-file-earmark-text')}
          ${offer.mailStatus ? badge(offer.mailStatus === 'sent' ? 'Email sent' : (offer.mailStatus === 'failed' ? 'Email failed' : 'Email queued'), offer.mailStatus === 'sent' ? 'success' : (offer.mailStatus === 'failed' ? 'danger' : 'warning'), 'bi-envelope-check') : ''}
          ${offer.opportunityName ? `<span class="small text-body-secondary">${escapeHtml(offer.opportunityName)}</span>` : ''}
        </div>
        <div class="fs-5 fw-semibold">${money(offer.amount, offer.currency)}</div>
        ${offer.bodyText ? `<div class="small mt-1" data-sale-sail-offer-wording><span class="text-body-secondary">Wording:</span> <span style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(offer.bodyText))}</span></div>` : ''}
        ${Array.isArray(offer.attachments) && offer.attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-offer-attachments>${offer.attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-offer-attachment="${escapeHtml(attachment.id || '')}" title="Download ${escapeHtml(attachment.filename || 'attachment')}"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || 'attachment')}</button>`).join('')}</div>` : ''}
        ${offer.notes ? `<div class="small text-body-secondary mt-1" style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(offer.notes))}</div>` : ''}
        ${offer.mailError ? `<div class="alert alert-danger py-1 px-2 small mt-1 mb-0" role="alert" data-sale-sail-offer-mail-error>Email delivery failed: ${escapeHtml(offer.mailError)}</div>` : ''}
        ${approvalBits.length ? `<div class="small text-body-secondary mt-1" data-sale-sail-offer-delivery>${approvalBits.join(' · ')}</div>` : ''}
        ${offer.decisionNote ? `<div class="small mt-1 p-2 rounded ${status === 'changes_requested' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-body-tertiary'}" data-sale-sail-offer-decision-note><strong>Review note:</strong> ${escapeHtml(normaliseMultiline(offer.decisionNote))}</div>` : ''}
        <div class="small text-body-secondary mt-1">Recorded ${safeDate(offer.createdAt, true)}${offer.updatedAt && offer.updatedAt !== offer.createdAt ? ` · Updated ${safeDate(offer.updatedAt, true)}` : ''}${offer.ownerId === null ? ' · Unassigned' : (offer.ownerName ? ` · Owner ${escapeHtml(offer.ownerName)}` : '')}${offer.leadLabel && !leadId ? ` · ${escapeHtml(offer.leadLabel)}` : ''}</div>
      </div>
      ${actions.length ? `<div class="d-flex flex-wrap gap-1 align-items-start justify-content-end">${actions.join('')}</div>` : ''}
    </div>
  </article>`;
  }).join('');
  return `<div class="tt-card mb-3" data-sale-sail-offers>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-tags me-1" aria-hidden="true"></i>${escapeHtml(heading)}${latest ? ` <span class="tt-chip">Latest ${money(latest.amount, latest.currency)}</span>` : ''}</h2>
        ${canManage && showNew ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-offer data-lead-id="${escapeHtml(leadId)}" data-opportunity-id="${escapeHtml(opportunityId)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New offer</button>` : ''}
      </div>
      <p class="small text-body-secondary mb-2">Priced offers with wording and the offer PDF for this lead${opportunityId ? ' and opportunity' : ''}. Reps prepare drafts and submit them to a sales manager; approved offers stay visible as negotiation and audit history.</p>
      ${items.length ? `<div class="list-group list-group-flush" data-sale-sail-offer-list>${list}</div>` : '<div class="tt-empty text-center py-4 text-body-secondary" data-sale-sail-offers-empty>No priced offers yet. Record an offer to track its monetary value and approval history.</div>'}
    </div>
  </div>`;
}

function bindOfferControls(shell, offers, { redraw, canManage = false, createPresets = {}, opportunityIds = null } = {}) {
  const byId = new Map((Array.isArray(offers) ? offers : []).map((offer) => [offer.id, offer]));
  shell.contentEl.querySelector('[data-sale-sail-new-offer]')?.addEventListener('click', () => openOfferModal(null, redraw, createPresets, { opportunityIds }));
  shell.contentEl.querySelectorAll('[data-sale-sail-edit-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-edit-offer'));
    if (offer) void openOfferModal(offer, redraw, {}, { opportunityIds });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-delete-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-delete-offer'));
    if (!offer) return;
    confirmAndDelete({
      title: 'Delete offer',
      message: `Delete “${offer.title || 'price offer'}” (${offer.currency || ''} ${Number(offer.amount ?? 0).toFixed(2)}) from this price history?`,
      action: () => dataSource.deleteSaleSailOffer(offer.id),
      done: redraw,
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-submit-offer]').forEach((btn) => btn.addEventListener('click', async () => {
    const id = btn.getAttribute('data-sale-sail-submit-offer');
    btn.disabled = true;
    try {
      await dataSource.submitSaleSailOffer(id);
      toast('Offer submitted to a sales manager for approval.', { type: 'success', title: 'Sale Sail offers' });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, 'Offer not submitted');
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-approve-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-approve-offer'));
    if (!offer) return;
    const recipientNote = offer.recipientEmail
      ? ` Once approved, the owner can send this offer email with its wording and PDF attachment to ${offer.recipientEmail}.`
      : ' No contact email is set on the lead/opportunity yet — add one before sending the offer email.';
    openApprovalDecisionModal({
      title: `Approve offer — ${offer.title || 'Price offer'}`,
      intro: `Approve ${money(offer.amount, offer.currency)} for ${offer.opportunityName || offer.leadLabel || 'this lead'}?${recipientNote}`,
      noteLabel: 'Approval note',
      requireNote: false,
      submitLabel: 'Approve offer',
      onSubmit: async (note) => {
        await dataSource.approveSaleSailOffer(offer.id, { decisionNote: note });
        toast('Offer approved.', { type: 'success', title: 'Sale Sail offers' });
        await redraw();
      },
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-request-changes-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-request-changes-offer'));
    if (!offer) return;
    openApprovalDecisionModal({
      title: `Request changes — ${offer.title || 'Price offer'}`,
      intro: 'Return this offer to the owner with a clear change request. It becomes editable again and can be resubmitted.',
      noteLabel: 'What needs to change?',
      requireNote: true,
      submitLabel: 'Request changes',
      onSubmit: async (note) => {
        await dataSource.requestChangesSaleSailOffer(offer.id, { decisionNote: note });
        toast('Changes requested from the offer owner.', { type: 'info', title: 'Sale Sail offers' });
        await redraw();
      },
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-offer-attachment]').forEach((button) => button.addEventListener('click', async () => {
    button.disabled = true;
    try {
      const { blob, filename } = await dataSource.downloadAttachment(button.getAttribute('data-sale-sail-offer-attachment'));
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename || 'attachment';
      link.rel = 'noopener';
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
    } catch (error) {
      showError(error, 'Download failed');
    } finally {
      button.disabled = false;
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-send-offer]').forEach((btn) => btn.addEventListener('click', async () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-send-offer'));
    if (!offer) return;
    btn.disabled = true;
    try {
      await dataSource.sendSaleSailOffer(offer.id);
      toast(`Offer email queued for delivery${offer.recipientEmail ? ` to ${offer.recipientEmail}` : ''}.`, { type: 'success', title: 'Sale Sail offers' });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, 'Offer not sent');
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-offer-status]').forEach((btn) => btn.addEventListener('click', async () => {
    const id = btn.getAttribute('data-sale-sail-offer-id');
    const status = btn.getAttribute('data-sale-sail-offer-status') || '';
    if (!id || !status) return;
    btn.disabled = true;
    try {
      await dataSource.updateSaleSailOffer(id, { status });
      toast(`Offer marked ${titleCase(status)}.`, { type: 'success', title: 'Sale Sail offers' });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, 'Offer status not changed');
    }
  }));
}

// --- Sale Sail mail ---------------------------------------------------------

function mailStatusBadge(status) {
  const tones = { draft: 'secondary', queued: 'warning', leased: 'info', sent: 'success', failed: 'danger', received: 'primary' };
  const icons = { draft: 'bi-pencil', queued: 'bi-hourglass-split', leased: 'bi-send', sent: 'bi-check2-circle', failed: 'bi-exclamation-octagon', received: 'bi-inbox' };
  return badge(titleCase(status || 'draft'), tones[status] || 'secondary', icons[status] || 'bi-envelope');
}

function splitMailAddresses(value) {
  return String(value || '').split(/[,;\s]+/).map((part) => part.trim()).filter(Boolean);
}

function mailMessagePermissions(message, canSend = false) {
  if (message && message.permissions && typeof message.permissions === 'object') return message.permissions;
  const status = String(message?.status || 'draft');
  return {
    canEdit: false,
    canSend: canSend && status === 'draft',
    canRetry: canSend && status === 'failed',
  };
}

function mailMessageHtml(message, { canSend = false } = {}) {
  const attachments = Array.isArray(message.attachments) ? message.attachments : [];
  const direction = message.direction === 'inbound' ? 'inbound' : 'outbound';
  const sender = message.fromName ? `${message.fromName} <${message.fromEmail}>` : (message.fromEmail || '');
  const recipients = [ ...(Array.isArray(message.toEmails) ? message.toEmails : []), ...(Array.isArray(message.ccEmails) ? message.ccEmails : []) ].filter(Boolean).join(', ');
  const perms = mailMessagePermissions(message, canSend);
  const status = String(message.status || 'draft');
  const actions = [];
  if (perms.canEdit) actions.push(`<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-edit-draft="${escapeHtml(message.id || '')}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit draft</button>`);
  if (perms.canSend) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-mail-send="${escapeHtml(message.id || '')}"><i class="bi bi-send me-1" aria-hidden="true"></i>Send email</button>`);
  if (perms.canRetry || (canSend && message.status === 'failed' && direction === 'outbound')) actions.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-mail-retry="${escapeHtml(message.id || '')}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Retry delivery</button>`);
  return `<article class="border rounded p-2 mb-2${direction === 'inbound' ? ' bg-body-tertiary' : ''}" data-sale-sail-mail-message="${escapeHtml(message.id || '')}" data-mail-direction="${escapeHtml(direction)}" data-mail-status="${escapeHtml(status)}">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
      <div class="small"><span class="fw-semibold">${direction === 'inbound' ? 'Received' : titleCase(status === 'draft' ? 'draft' : (status === 'queued' || status === 'leased' ? 'queued' : (status === 'failed' ? 'failed' : 'sent')))}</span> · ${escapeHtml(sender)}${recipients ? ` → ${escapeHtml(recipients)}` : ''}</div>
      <div class="d-flex flex-wrap align-items-center gap-1">${mailStatusBadge(status)}<span class="small text-body-secondary">${safeDate(message.createdAt || message.receivedAt || message.sentAt, true)}</span></div>
    </div>
    ${message.subject ? `<div class="small fw-semibold mb-1">${escapeHtml(message.subject)}</div>` : ''}
    <div class="small mb-1" style="white-space:pre-wrap" data-sale-sail-mail-body>${escapeHtml(normaliseMultiline(message.bodyText || ''))}</div>
    ${message.error ? `<div class="alert alert-danger py-1 px-2 small mb-2" role="alert">${escapeHtml(message.error)}</div>` : ''}
    ${attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-mail-attachments>${attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-mail-attachment="${escapeHtml(attachment.id || '')}" title="Download ${escapeHtml(attachment.filename || 'attachment')}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || 'attachment')}</button>`).join('')}</div>` : ''}
    ${actions.length ? `<div class="d-flex flex-wrap gap-1 mt-2">${actions.join('')}</div>` : ''}
  </article>`;
}

function mailThreadsHtml(threads, { canSend = false, showLinks = false } = {}) {
  const list = Array.isArray(threads) ? threads : [];
  if (!list.length) return '<div class="tt-empty text-center py-4 text-body-secondary" data-sale-sail-mail-empty>No mail yet. Compose a plain-text email to start a thread.</div>';
  return `<div class="d-grid gap-3" data-sale-sail-mail-thread-list>${list.map((thread) => {
    const messages = Array.isArray(thread.messages) ? thread.messages : [];
    const canCompose = thread.permissions ? Boolean(thread.permissions.canCompose) : canSend;
    return `<section class="border rounded p-2" data-sale-sail-mail-thread="${escapeHtml(thread.id || '')}">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
        <div>
          <div class="fw-semibold">${escapeHtml(thread.subject || '(no subject)')}</div>
          <div class="small text-body-secondary">${escapeHtml(String(messages.length))} message${messages.length === 1 ? '' : 's'}${thread.lastMessageAt ? ` · last ${safeDate(thread.lastMessageAt, true)}` : ''}${thread.ownerName ? ` · ${escapeHtml(thread.ownerName)}` : (thread.ownerId === null ? ' · Unassigned' : '')}</div>
        </div>
        ${canCompose ? `<div class="d-flex flex-wrap gap-1"><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-reply="${escapeHtml(thread.id || '')}" data-sale-sail-mail-compose-thread><i class="bi bi-reply me-1" aria-hidden="true"></i>Reply</button><button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-mail-forward="${escapeHtml(thread.id || '')}" data-sale-sail-mail-compose-thread><i class="bi bi-forward me-1" aria-hidden="true"></i>Forward</button></div>` : ''}
      </div>
      ${messages.map((message) => mailMessageHtml(message, { canSend })).join('') || '<div class="small text-body-secondary">No messages in this thread.</div>'}
    </section>`;
  }).join('')}</div>`;
}

function mailComposeHtml({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '' } = {}) {
  const accounts = Array.isArray(settings.outboundAccounts) ? settings.outboundAccounts : [];
  const defaultAccount = draft?.accountId || settings.defaultAccountId || (accounts[0]?.id || '');
  const toDefault = draft ? (Array.isArray(draft.toEmails) ? draft.toEmails.join(', ') : '') : (mode === 'new' ? (lead?.email || lead?.contact?.email || '') : (replyMessage?.direction === 'inbound' ? (replyMessage.fromEmail || '') : (lead?.email || '')));
  const ccDefault = draft && Array.isArray(draft.ccEmails) ? draft.ccEmails.join(', ') : '';
  const subjectSource = thread?.subject || replyMessage?.subject || '';
  const subject = draft ? (draft.subject || '') : (prefillSubject !== '' ? prefillSubject : (mode === 'reply' ? `Re: ${subjectSource.replace(/^(re:\s*)+/i, '')}` : (mode === 'forward' ? `Fwd: ${subjectSource}` : '')));
  const bodyDefault = draft ? (draft.bodyText || '') : (prefillBody !== '' ? prefillBody : (mode === 'forward' && replyMessage ? `\n\n---------- Forwarded message ----------\nFrom: ${replyMessage.fromName ? `${replyMessage.fromName} <${replyMessage.fromEmail}>` : replyMessage.fromEmail}\nSubject: ${replyMessage.subject || ''}\n\n${normaliseMultiline(replyMessage.bodyText || '')}` : (mode === 'reply' && replyMessage ? `\n\nOn ${formatDateTime(replyMessage.createdAt || replyMessage.receivedAt || '', browserTimeZone())}, ${replyMessage.fromEmail || ''} wrote:\n${normaliseMultiline(replyMessage.bodyText || '').split('\n').map((line) => `> ${line}`).join('\n')}` : '')));
  const existingAttachments = draft && Array.isArray(draft.attachments) ? draft.attachments : [];
  const meEmail = String(store.state.user?.email || '').trim();
  return `<div data-sale-sail-mail-compose>
    <p class="small text-body-secondary mb-2"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Sale Sail mail is plain text only. HTML bodies are not created or stored; attachments are protected and checked. Sending queues the message through your shared mail account and external mail agent.</p>
    ${accounts.length ? '' : '<div class="alert alert-warning small" role="alert">No enabled outbound mail account is configured. Add one under <a href="#/admin/mail">Administration → Mail accounts</a> or set the default under <a href="#/admin/sale-sail/mail">Sale Sail mail</a>.</div>'}
    <form data-sale-sail-mail-compose-form novalidate>
      <div class="row g-2">
        <div class="col-12 col-md-5"><label class="form-label small" for="sale-sail-mail-account">From account</label><select class="form-select" id="sale-sail-mail-account" data-sale-sail-mail-account><option value="">First outbound account</option>${accounts.map((account) => `<option value="${escapeHtml(account.id || '')}"${account.id === defaultAccount ? ' selected' : ''}>${escapeHtml(account.name || account.email || '')} · ${escapeHtml(account.email || '')}</option>`).join('')}</select></div>
        <div class="col-12 col-md-7"><label class="form-label small" for="sale-sail-mail-to">To</label><input class="form-control" id="sale-sail-mail-to" data-sale-sail-mail-to value="${escapeHtml(toDefault)}" placeholder="name@example.com" required></div>
        <div class="col-12 col-md-5"><label class="form-label small" for="sale-sail-mail-cc">Cc <span class="text-body-secondary fw-normal">(optional)</span></label>
          <div class="input-group"><input class="form-control" id="sale-sail-mail-cc" data-sale-sail-mail-cc value="${escapeHtml(ccDefault)}" placeholder="colleague@example.com">${meEmail ? `<button type="button" class="btn btn-outline-secondary" data-sale-sail-mail-cc-me data-cc-me-email="${escapeHtml(meEmail)}" title="Add ${escapeHtml(meEmail)} to Cc" aria-pressed="false"><i class="bi bi-person-check me-1" aria-hidden="true"></i>CC me</button>` : ''}</div></div>
        <div class="col-12 col-md-7"><label class="form-label small" for="sale-sail-mail-subject">Subject</label><input class="form-control" id="sale-sail-mail-subject" data-sale-sail-mail-subject value="${escapeHtml(subject)}" maxlength="200"></div>
        <div class="col-12"><label class="form-label small" for="sale-sail-mail-body">Message (plain text)</label><textarea class="form-control font-monospace" id="sale-sail-mail-body" data-sale-sail-mail-body rows="9" maxlength="100000">${escapeHtml(normaliseMultiline(bodyDefault).replace(/^\n+/, ''))}</textarea></div>
        <div class="col-12"><label class="form-label small" for="sale-sail-mail-files">Attachments <span class="text-body-secondary fw-normal">(optional)</span></label><input class="form-control form-control-sm" type="file" id="sale-sail-mail-files" data-sale-sail-mail-files multiple>${existingAttachments.length ? `<div class="small text-body-secondary mt-1">Existing attachments: ${existingAttachments.map((a) => escapeHtml(a.filename || 'attachment')).join(', ')}</div>` : ''}<div class="form-text">Allowed: PDF, images, text/CSV/JSON, Office documents and ZIP. Files are checked for type and integrity.</div></div>
      </div>
      <div class="small text-danger mt-2 d-none" data-sale-sail-mail-compose-error role="alert"></div>
    </form>
  </div>`;
}

function openMailComposeModal({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '', opportunityId = '', onSent = null } = {}) {
  const title = draft ? 'Edit email draft' : (mode === 'reply' ? 'Reply (plain text)' : (mode === 'forward' ? 'Forward (plain text)' : 'Compose email'));
  const primary = '<button type="button" class="btn btn-primary" data-sale-sail-mail-send><i class="bi bi-send me-1" aria-hidden="true"></i>Send email</button>';
  const controller = openModal({
    title,
    size: 'modal-lg',
    scrollable: true,
    bodyHtml: mailComposeHtml({ lead, thread, replyMessage, mode, settings, draft, prefillSubject, prefillBody }),
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-outline-primary" data-sale-sail-mail-save-draft><i class="bi bi-save me-1" aria-hidden="true"></i>Save draft</button>${primary}`,
  });
  const errorEl = controller.el.querySelector('[data-sale-sail-mail-compose-error]');
  const ccInput = controller.el.querySelector('[data-sale-sail-mail-cc]');
  const ccMeButton = controller.el.querySelector('[data-sale-sail-mail-cc-me]');
  const meEmail = String(store.state.user?.email || '').trim();
  const syncCcMeButton = () => {
    if (!ccMeButton || !ccInput || !meEmail) return;
    const active = splitMailAddresses(ccInput.value).some((email) => email.toLowerCase() === meEmail.toLowerCase());
    ccMeButton.classList.toggle('btn-primary', active);
    ccMeButton.classList.toggle('btn-outline-secondary', !active);
    ccMeButton.setAttribute('aria-pressed', active ? 'true' : 'false');
  };
  ccInput?.addEventListener('input', syncCcMeButton);
  ccMeButton?.addEventListener('click', () => {
    if (!ccInput || !meEmail) return;
    const entries = splitMailAddresses(ccInput.value);
    const index = entries.findIndex((email) => email.toLowerCase() === meEmail.toLowerCase());
    if (index >= 0) entries.splice(index, 1); else entries.push(meEmail);
    ccInput.value = entries.join(', ');
    syncCcMeButton();
    ccInput.focus();
  });
  syncCcMeButton();
  const showError = (message) => {
    if (errorEl) { errorEl.textContent = message; errorEl.classList.remove('d-none'); }
  };
  const gather = () => ({
    accountId: controller.el.querySelector('[data-sale-sail-mail-account]')?.value || '',
    toEmails: splitMailAddresses(controller.el.querySelector('[data-sale-sail-mail-to]')?.value || ''),
    ccEmails: splitMailAddresses(controller.el.querySelector('[data-sale-sail-mail-cc]')?.value || ''),
    subject: controller.el.querySelector('[data-sale-sail-mail-subject]')?.value || '',
    bodyText: controller.el.querySelector('[data-sale-sail-mail-body]')?.value || '',
    files: Array.from(controller.el.querySelector('[data-sale-sail-mail-files]')?.files || []),
  });
  const run = async (action, button) => {
    const payload = gather();
    if (action !== 'draft' && !payload.toEmails.length) { showError('Enter at least one recipient email address.'); return; }
    if (action !== 'draft' && !payload.bodyText.trim()) { showError('Enter the plain-text message body.'); return; }
    const original = button.innerHTML;
    if (button) { button.disabled = true; button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Working…'; }
    try {
      const fields = {
        accountId: payload.accountId,
        toEmails: payload.toEmails,
        ccEmails: payload.ccEmails,
        subject: payload.subject,
        bodyText: payload.bodyText,
      };
      const saved = draft
        ? await dataSource.updateSaleSailMailDraft(draft.id, fields)
        : await dataSource.createSaleSailMailDraft({
            ...fields,
            threadId: thread?.id || '',
            leadId: lead?.id || thread?.leadId || '',
            opportunityId: opportunityId || lead?.opportunities?.[0]?.id || thread?.opportunityId || '',
            companyId: lead?.companyId || thread?.companyId || '',
            contactId: lead?.contactId || thread?.contactId || '',
          });
      for (const file of payload.files) {
        await dataSource.uploadAttachment('sale_sail_mail_message', saved.id, file);
      }
      if (action === 'send') {
        await dataSource.sendSaleSailMailMessage(saved.id);
        toast('Email queued for delivery.', { type: 'success', title: 'Sale Sail mail' });
      } else {
        toast('Draft saved.', { type: 'success', title: 'Sale Sail mail' });
      }
      controller.hide();
      if (typeof onSent === 'function') await onSent();
    } catch (error) {
      if (button) { button.disabled = false; button.innerHTML = original; }
      showError(errorMessage(error));
    }
  };
  controller.el.querySelector('[data-sale-sail-mail-save-draft]')?.addEventListener('click', (event) => { void run('draft', event.currentTarget); });
  controller.el.querySelector('[data-sale-sail-mail-send]')?.addEventListener('click', (event) => { void run('send', event.currentTarget); });
  controller.show();
}

async function composeSaleSailMailFromLead({ lead = null, subject = '', bodyText = '', opportunityId = '', onSent = null } = {}) {
  const email = lead?.email || lead?.contact?.email || '';
  if (!email) {
    toast('This lead has no contact email address.', { type: 'warning', title: 'Sale Sail mail' });
    return;
  }
  if (!store.can('app:sale_sail:mail.use') && !store.can('app:sale_sail:manage') && !store.can('app:sale_sail:mail.manage')) {
    toast('Your role cannot compose Sale Sail mail.', { type: 'warning', title: 'Sale Sail mail' });
    return;
  }
  try {
    const data = await dataSource.listSaleSailMailThreads({ leadId: lead?.id || '' });
    const settings = data?.settings || {};
    if (settings.canSend === false) {
      toast('Mail sending is disabled for your role.', { type: 'warning', title: 'Sale Sail mail' });
      return;
    }
    openMailComposeModal({
      lead,
      settings,
      mode: 'new',
      prefillSubject: subject,
      prefillBody: bodyText,
      opportunityId,
      onSent,
    });
  } catch (error) {
    showError(error, 'Sale Sail mail composer unavailable');
  }
}

function bindMailThreadControls(root, { threads = [], settings = {}, lead = null, onChanged = null } = {}) {
  const byId = new Map((Array.isArray(threads) ? threads : []).map((thread) => [thread.id, thread]));
  const messageById = new Map();
  for (const thread of (Array.isArray(threads) ? threads : [])) {
    for (const message of (Array.isArray(thread?.messages) ? thread.messages : [])) {
      if (message?.id) messageById.set(message.id, { message, thread });
    }
  }
  const messageAction = async (button, action, success) => {
    button.disabled = true;
    try {
      await action();
      toast(success, { type: 'success', title: 'Sale Sail mail' });
      if (typeof onChanged === 'function') await onChanged();
    } catch (error) {
      button.disabled = false;
      showError(error, 'Mail action failed');
    }
  };
  root.querySelectorAll('[data-sale-sail-mail-compose]').forEach((button) => button.addEventListener('click', () => {
    openMailComposeModal({ lead, settings, mode: 'new', onSent: onChanged });
  }));
  root.querySelectorAll('[data-sale-sail-mail-compose-global]').forEach((button) => button.addEventListener('click', () => {
    openMailComposeModal({ lead, settings, mode: 'new', onSent: onChanged });
  }));
  root.querySelectorAll('[data-sale-sail-mail-reply]').forEach((button) => button.addEventListener('click', () => {
    const thread = byId.get(button.getAttribute('data-sale-sail-mail-reply'));
    const messages = Array.isArray(thread?.messages) ? thread.messages : [];
    const lastInbound = [...messages].reverse().find((message) => message.direction === 'inbound') || messages[messages.length - 1] || null;
    openMailComposeModal({ lead, thread, replyMessage: lastInbound, settings, mode: 'reply', onSent: onChanged });
  }));
  root.querySelectorAll('[data-sale-sail-mail-forward]').forEach((button) => button.addEventListener('click', () => {
    const thread = byId.get(button.getAttribute('data-sale-sail-mail-forward'));
    const messages = Array.isArray(thread?.messages) ? thread.messages : [];
    openMailComposeModal({ lead, thread, replyMessage: messages[messages.length - 1] || null, settings, mode: 'forward', onSent: onChanged });
  }));
  root.querySelectorAll('[data-sale-sail-mail-edit-draft]').forEach((button) => button.addEventListener('click', () => {
    const entry = messageById.get(button.getAttribute('data-sale-sail-mail-edit-draft'));
    if (!entry) return;
    openMailComposeModal({ lead, thread: entry.thread, settings, draft: entry.message, mode: 'draft', onSent: onChanged });
  }));
  root.querySelectorAll('[data-sale-sail-mail-send]').forEach((button) => button.addEventListener('click', () => {
    const id = button.getAttribute('data-sale-sail-mail-send');
    void messageAction(button, () => dataSource.sendSaleSailMailMessage(id), 'Email queued for delivery.');
  }));
  root.querySelectorAll('[data-sale-sail-mail-retry]').forEach((button) => button.addEventListener('click', () => {
    const id = button.getAttribute('data-sale-sail-mail-retry');
    void messageAction(button, () => dataSource.retrySaleSailMailMessage(id), 'Email queued for delivery.');
  }));
  root.querySelectorAll('[data-sale-sail-mail-attachment]').forEach((button) => button.addEventListener('click', async () => {
    button.disabled = true;
    try {
      const { blob, filename } = await dataSource.downloadAttachment(button.getAttribute('data-sale-sail-mail-attachment'));
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename || 'attachment';
      link.rel = 'noopener';
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
    } catch (error) {
      showError(error, 'Download failed');
    } finally {
      button.disabled = false;
    }
  }));
}

async function hydrateLeadMailCard(shell, lead, canSend) {
  const host = shell.contentEl.querySelector('[data-sale-sail-mail-card] .tt-card-body');
  if (!host) return;
  try {
    const data = await dataSource.listSaleSailMailThreads({ leadId: lead.id });
    if (!host.isConnected) return;
    const threads = Array.isArray(data?.items) ? data.items : [];
    const settings = data?.settings || {};
    const canCompose = canSend && settings.canSend !== false;
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Email threads</h2>
        ${canCompose ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-compose><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Compose email</button>' : ''}
      </div>
      <div class="small text-body-secondary mb-2">Plain-text messages, protected attachments and delivery status are stored in Sale Sail; delivery runs through the external mail agent.</div>
      ${mailThreadsHtml(threads, { canSend: canCompose })}`;
    bindMailThreadControls(host, { threads, settings, lead, onChanged: () => hydrateLeadMailCard(shell, lead, canSend) });
  } catch (error) {
    if (!host.isConnected) return;
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h2 class="tt-card-title mb-0"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Email threads</h2></div><div class="alert alert-warning small mb-0" role="alert">Sale Sail mail is unavailable: ${escapeHtml(errorMessage(error))}</div>`;
  }
}

async function renderMailbox(shell, state = { status: '', ownerId: '' }) {
  const canManage = store.can('app:sale_sail:manage');
  const canApproveOffers = store.can('app:sale_sail:offers.approve');
  const canUse = store.can('app:sale_sail:mail.use') || canManage || store.can('app:sale_sail:mail.manage');
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const draw = async () => {
    shell.setHeader({
      title: 'Mail',
      subtitle: 'Plain-text CRM email threads, delivery status and protected attachments',
      actionsHtml: canUse ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-compose-global><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Compose email</button>' : '',
    });
    let data;
    try {
      data = await dataSource.listSaleSailMailThreads({ status: state.status || '', ownerId: state.ownerId || '' });
    } catch (error) {
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Sale Sail mail unavailable');
      return;
    }
    const threads = Array.isArray(data?.items) ? data.items : [];
    const settings = data?.settings || {};
    const statusOptions = [['', 'All statuses'], ['draft', 'Drafts'], ['queued', 'Queued'], ['sent', 'Sent'], ['failed', 'Failed'], ['received', 'Received']];
    shell.contentEl.innerHTML = `<div data-sale-sail-mailbox>
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-paper mt-1" aria-hidden="true"></i>
        <div><strong>Plain-text CRM mail.</strong> Incoming HTML mail is converted to text on import. Messages from known prospect domains are matched to the existing company and thread, and protected attachments are stored privately. Reps send their own drafts directly; offers use the separate approvals queue. ${canApproveOffers ? '<a href="#/sale-sail/approvals">Open offer approvals</a>.' : ''} Admin settings live under <a href="#/admin/sale-sail/mail">Administration → Sale Sail mail</a>.</div>
      </div>
      <div class="tt-card mb-3"><div class="tt-card-body py-2"><div class="d-flex flex-wrap gap-2 align-items-center">
        <label class="small text-body-secondary" for="sale-sail-mail-status-filter">Status</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-status-filter" data-sale-sail-mail-status-filter style="max-width:200px">${statusOptions.map(([value, label]) => `<option value="${value}"${state.status === value ? ' selected' : ''}>${label}</option>`).join('')}</select>
        <label class="small text-body-secondary" for="sale-sail-mail-owner-filter">Owner</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-owner-filter" data-sale-sail-mail-owner-filter style="max-width:220px"><option value="">All visible mail</option><option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My mail</option><option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned</option>${owners.map((owner) => `<option value="${escapeHtml(owner.id)}"${state.ownerId === owner.id ? ' selected' : ''}>${escapeHtml(owner.label || owner.name || owner.id)}</option>`).join('')}</select>
      </div></div></div>
      <div class="tt-card"><div class="tt-card-body">
        ${mailThreadsHtml(threads, { canSend: canUse && settings.canSend !== false, showLinks: true })}
      </div></div>
    </div>`;
    const onChanged = () => draw();
    bindMailThreadControls(shell.contentEl, { threads, settings, lead: null, onChanged });
    shell.contentEl.querySelector('[data-sale-sail-mail-status-filter]')?.addEventListener('change', (event) => { state.status = event.target.value || ''; void draw(); });
    shell.contentEl.querySelector('[data-sale-sail-mail-owner-filter]')?.addEventListener('change', (event) => { state.ownerId = event.target.value || ''; void draw(); });
    shell.actionsEl.querySelector('[data-sale-sail-mail-compose-global]')?.addEventListener('click', () => {
      openMailComposeModal({ lead: null, settings, mode: 'new', onSent: onChanged });
    });
  };
  await draw();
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
    actionsHtml: canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>Import vCard</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>' : '',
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
  const reminders = overview.reminders || {};
  const attentionLeads = Array.isArray(overview.attentionLeads) ? overview.attentionLeads : [];
  const attentionHtml = (Number(reminders.overdue || 0) + Number(reminders.stale || 0) > 0)
    ? `<div class="tt-card mb-3" data-sale-sail-attention>
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <h2 class="tt-card-title mb-0"><i class="bi bi-bell me-1" aria-hidden="true"></i>Needs attention</h2>
            <div class="d-flex flex-wrap gap-2">
              <a class="btn btn-outline-warning btn-sm" href="#/sale-sail/leads"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(String(reminders.overdue || 0))} overdue next action${Number(reminders.overdue || 0) === 1 ? '' : 's'}</a>
              <a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/leads"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>${escapeHtml(String(reminders.stale || 0))} stale lead${Number(reminders.stale || 0) === 1 ? '' : 's'}</a>
              <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/follow-ups"><i class="bi bi-calendar-week me-1" aria-hidden="true"></i>7-day follow-ups</a>
            </div>
          </div>
          ${attentionLeads.length ? `<div class="list-group list-group-flush">${attentionLeads.map((lead) => `<a class="list-group-item list-group-item-action px-0 py-2" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}" data-sale-sail-attention-lead="${escapeHtml(lead.id)}">
            <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
              <span><strong>${escapeHtml(lead.companyName)}</strong> · ${escapeHtml(lead.contactName)}</span>
              <span class="d-flex flex-wrap gap-1">${lead.nextActionOverdue ? badge('Overdue next action', 'warning', 'bi-alarm') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}</span>
            </div>
            <div class="small text-body-secondary">${lead.nextActionAt ? `Next action: ${escapeHtml(actionTypeLabel(lead.nextActionType || 'call'))} · ${safeDate(lead.nextActionAt, true)}` : 'No next action scheduled'}${lead.lastContactAt ? ` · Last contact ${safeDate(lead.lastContactAt, true)}` : ' · Never contacted'}</div>
          </a>`).join('')}</div>` : ''}
        </div>
      </div>`
    : '';
  const recentLeads = (overview.recentLeads || []).map((lead) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}" data-sale-sail-recent-lead="${escapeHtml(lead.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div><div class="fw-semibold">${escapeHtml(lead.companyName)} · ${escapeHtml(lead.contactName)}</div>
      <div class="small text-body-secondary">${escapeHtml(lead.email)} · ${escapeHtml(sourceLabel(lead.source))}</div></div>
      <div class="text-end">${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')}
      <div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(lead.checklistDone ?? 0))}/${escapeHtml(String(lead.checklistTotal ?? 0))}</div></div>
    </div>
  </a>`).join('') || '<div class="tt-empty text-center py-4 text-body-secondary">No leads yet. Create the first lead to start calling.</div>';
  const unassignedLeads = Number(counts.unassignedLeads || 0);
  const pendingOfferApprovals = Number(counts.pendingOfferApprovals || 0);
  const canApproveOffers = Boolean(overview.permissions?.canApproveOffers ?? store.can('app:sale_sail:offers.approve'));
  const workflowNotice = (unassignedLeads > 0 || pendingOfferApprovals > 0)
    ? `<div class="tt-card mb-3" data-sale-sail-workflow-notice><div class="tt-card-body py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <span class="fw-semibold"><i class="bi bi-inboxes me-1" aria-hidden="true"></i>Team workflow</span>
          ${unassignedLeads > 0 ? `<a class="btn btn-outline-warning btn-sm" href="#/sale-sail/leads?ownerId=unassigned"><i class="bi bi-person-exclamation me-1" aria-hidden="true"></i>${unassignedLeads} unassigned lead${unassignedLeads === 1 ? '' : 's'}</a>` : ''}
          ${canApproveOffers && pendingOfferApprovals > 0 ? `<a class="btn btn-outline-primary btn-sm" href="#/sale-sail/approvals"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${pendingOfferApprovals} pending offer approval${pendingOfferApprovals === 1 ? '' : 's'}</a>` : ''}
        </div>
        <a class="small" href="#/sale-sail/leads?ownerId=unassigned">Review unassigned pool</a>
      </div></div>`
    : '';
  shell.contentEl.innerHTML = `<div data-sale-sail-overview>
    <div class="row g-3 mb-3">
      ${statCard('Open leads', counts.openLeads ?? 0, 'bi-person-lines-fill', '#/sale-sail/leads', 'primary')}
      ${statCard('Open opportunities', counts.openOpportunities ?? 0, 'bi-briefcase', '#/sale-sail/pipeline', 'warning')}
      ${statCard('Prospect companies', counts.companies ?? 0, 'bi-building', '#/sale-sail/companies', 'info')}
      ${statCard('Activities', counts.activities ?? 0, 'bi-activity', '#/sale-sail/activities', 'success')}
    </div>
    ${workflowNotice}
    ${attentionHtml}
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
        <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="tt-card-title mb-0">Recent activities</h2><a class="small" href="#/sale-sail/activities">View all</a></div>
        ${activitiesHtml(overview.recentActivities || [])}
      </div></div></div>
      <div class="col-lg-5"><div class="tt-card"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2">Recent leads</h2>
        <div class="list-group list-group-flush">${recentLeads}</div>
      </div></div></div>
    </div>
  </div>`;
  bindActivityButtons(shell, () => renderOverview(shell, ctx));
  shell.actionsEl.querySelector('[data-sale-sail-new-lead]')?.addEventListener('click', () => openLeadModal(null, async (lead) => {
    if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
  }));
  shell.actionsEl.querySelector('[data-sale-sail-import-vcard]')?.addEventListener('click', () => openSaleSailImportModal(() => renderOverview(shell, ctx), { vcardOnly: true }));
  if (String(ctx?.query?.new || '') === '1' && canManage) {
    openLeadModal(null, async (lead) => {
      if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
    });
  }
}

// --- Leads list & detail ----------------------------------------------------

async function renderLeads(shell, ctx = {}) {
  const state = { status: '', search: '', reminder: '', ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || '') };
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailLeads(state);
    const counts = data.counts || {};
    const reminderCounts = data.reminderCounts || {};
    const leads = Array.isArray(data.items) ? data.items : [];
    const tabs = [['', 'All'], ['new', 'New'], ['working', 'Working'], ['qualified', 'Qualified'], ['converted', 'Converted'], ['disqualified', 'Disqualified']];
    shell.setHeader({
      title: 'Leads',
      subtitle: 'Isolated prospects until they become Won opportunities and are converted into Tiny Tickets customers',
      actionsHtml: canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>Import vCard</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-leads>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
          <div class="btn-group flex-wrap" role="tablist" aria-label="Filter leads by status">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.status === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-status-filter="${value}">${label} <span class="badge text-bg-light ms-1">${value === '' ? Object.values(counts).reduce((a, b) => a + Number(b || 0), 0) : Number(counts[value] || 0)}</span></button>`).join('')}
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <label class="small text-body-secondary" for="sale-sail-leads-owner">Owner</label>
            <select class="form-select form-select-sm" id="sale-sail-leads-owner" data-sale-sail-leads-owner-filter style="max-width:220px">
              <option value=""${state.ownerId === '' ? ' selected' : ''}>All visible leads</option>
              <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My leads</option>
              <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned leads</option>
              ${(store.state.meta?.saleSailOwners || []).filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
            </select>
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center mt-2" data-sale-sail-reminder-filters>
          <span class="small text-body-secondary">Needs attention:</span>
          <button type="button" class="btn btn-sm ${state.reminder === 'overdue' ? 'btn-warning' : 'btn-outline-warning'}" data-sale-sail-reminder-filter="overdue"><i class="bi bi-alarm me-1" aria-hidden="true"></i>Overdue next action <span class="badge text-bg-light ms-1">${Number(reminderCounts.overdue || 0)}</span></button>
          <button type="button" class="btn btn-sm ${state.reminder === 'stale' ? 'btn-secondary' : 'btn-outline-secondary'}" data-sale-sail-reminder-filter="stale"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Stale leads <span class="badge text-bg-light ms-1">${Number(reminderCounts.stale || 0)}</span></button>
        </div>
      </div></div>
      ${leads.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-leads-table" aria-label="Leads"></table></div></div></div>' : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No leads match your filters.</div></div>'}
    </div>`;
    if (leads.length) {
      initDataTable('#sale-sail-leads-table', {
        data: leads,
        tableClass: 'tt-table-stack',
        entityLabel: 'leads',
        searchPlaceholder: 'Search leads (company, contact, email, campaign…)…',
        pagination: leads.length > 10,
        rowHref: (lead) => `#/sale-sail/leads/${encodeURIComponent(lead.id)}`,
        columns: [
          {
            field: 'companyName', title: 'Lead', sortable: true,
            formatter: (value, lead) => `<div data-sale-sail-lead="${escapeHtml(lead.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><a class="fw-semibold" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}">${escapeHtml(lead.companyName)} · ${escapeHtml(lead.contactName)}</a>${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')}${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary')}${lead.campaignName ? badge(lead.campaignName, 'primary', 'bi-megaphone') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}</div><div class="small text-body-secondary">${escapeHtml(lead.email)}${lead.phone ? ` · ${escapeHtml(lead.phone)}` : ''}${lead.jobTitle ? ` · ${escapeHtml(lead.jobTitle)}` : ''}</div><div class="small text-body-secondary">Source: ${escapeHtml(sourceLabel(lead.source))} · Value: <strong>${money(lead.estimatedValue, lead.currency)}</strong>${lead.ownerId === null ? ' · <span class="text-warning">Unassigned</span>' : (lead.ownerName ? ` · Owner ${escapeHtml(lead.ownerName)}` : '')}</div></div>`,
          },
          {
            field: 'nextActionAt', title: 'Next action', sortable: false,
            formatter: (value, lead) => `<div class="small">${lead.nextActionAt ? `<div class="${lead.nextActionOverdue ? 'text-danger fw-semibold' : ''}"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(actionTypeLabel(lead.nextActionType || 'call'))} · ${safeDate(lead.nextActionAt, true)}${lead.nextActionOverdue ? ' · overdue' : ''}</div>` : '<div class="text-body-secondary">Not scheduled</div>'}${lead.nextStep ? `<div class="text-body-secondary">Next: ${escapeHtml(lead.nextStep)}</div>` : ''}<div class="mt-1 d-flex flex-wrap gap-1">${lead.doNotCall ? badge('Do not call', 'danger', 'bi-slash-circle') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(`${lead.callAttempts} attempt${Number(lead.callAttempts) === 1 ? '' : 's'}`, 'light', 'bi-telephone') : ''}</div></div>`,
          },
          {
            field: 'checklistPercent', title: 'Checklist', sortable: false, width: 190,
            formatter: (value, lead) => `<div>${progressBar(lead.checklistPercent ?? 0, Boolean(lead.checklistComplete))}<div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(lead.checklistDone ?? 0))}/${escapeHtml(String(lead.checklistTotal ?? 0))}${lead.status === 'converted' ? ' · Transferred' : ''}</div></div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 150, formatter: (value, lead) => `<span class="tt-row-actions">${lead.permissions?.canClaim || (lead.ownerId === null && canManage) ? `<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-claim-lead="${escapeHtml(lead.id)}" title="Claim this unassigned lead"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Claim</button>` : ''}${(lead.permissions ? lead.permissions.canManage : canManage) && lead.status !== 'converted' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead="${escapeHtml(lead.id)}" title="Delete lead"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}</span>` }] : []),
        ],
      });
    }
    shell.actionsEl.querySelector('[data-sale-sail-new-lead]')?.addEventListener('click', () => openLeadModal(null, draw));
    shell.actionsEl.querySelector('[data-sale-sail-import-vcard]')?.addEventListener('click', () => openSaleSailImportModal(draw, { vcardOnly: true }));
    shell.contentEl.querySelectorAll('[data-sale-sail-status-filter]').forEach((btn) => btn.addEventListener('click', async () => { state.status = btn.getAttribute('data-sale-sail-status-filter') || ''; await draw(); }));
    shell.contentEl.querySelectorAll('[data-sale-sail-reminder-filter]').forEach((btn) => btn.addEventListener('click', async () => {
      const value = btn.getAttribute('data-sale-sail-reminder-filter') || '';
      state.reminder = state.reminder === value ? '' : value;
      await draw();
    }));
    shell.contentEl.querySelector('[data-sale-sail-leads-owner-filter]')?.addEventListener('change', async (event) => {
      state.ownerId = event.target.value || '';
      await draw();
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-claim-lead]').forEach((btn) => btn.addEventListener('click', async () => {
      const id = btn.getAttribute('data-sale-sail-claim-lead');
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailLead(id);
        toast('Lead claimed and assigned to you.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, 'Lead not claimed');
      }
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-lead]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-delete-lead');
      confirmAndDelete({ title: 'Delete lead', message: 'Delete this lead and its activities? This does not affect Tiny Tickets.', action: () => dataSource.deleteSaleSailLead(id), done: draw });
    }));
  };
  await draw();
}

async function renderLeadDetail(shell, id) {
  if (!id) { window.location.hash = '#/sale-sail/leads'; return; }
  const canManageGlobal = store.can('app:sale_sail:manage');
  const draw = async () => {
    const lead = await dataSource.getSaleSailLead(id);
    const canManage = Boolean(lead.permissions?.canManage ?? canManageGlobal);
    const canClaim = Boolean(lead.permissions?.canClaim ?? (canManageGlobal && lead.ownerId === null));
    const canAssignLead = Boolean(lead.permissions?.canAssign ?? store.can('app:sale_sail:assign'));
    renderSaleSailSidebar(shell, 'leads', lead.id || id, `${lead.companyName || ''} · ${lead.contactName || ''}`.replace(/^ · | · $/g, ''));
    const converted = lead.status === 'converted';
    shell.setHeader({
      title: `${lead.companyName} · ${lead.contactName}`,
      subtitle: 'Lead workspace: preparation checklist, next action, activities and offer follow-up',
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/leads"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>All leads</a>
        ${canClaim ? `<button type="button" class="btn btn-warning btn-sm" data-sale-sail-claim-lead-detail><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Claim lead</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-lead><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit lead</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Delete</button>` : ''}`,
    });
    const statusBadges = `${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary', 'bi-person')} ${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary', 'bi-fire')} ${lead.source ? badge(sourceLabel(lead.source), 'secondary', 'bi-signpost') : ''}${lead.doNotCall ? badge('Do not call', 'danger', 'bi-slash-circle') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(`${lead.callAttempts} attempt${Number(lead.callAttempts) === 1 ? '' : 's'}`, 'light', 'bi-telephone') : ''}`;
    const convertedLinks = converted ? `<div class="alert alert-success" role="status" data-sale-sail-converted>
      <div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Transferred into Tiny Tickets${lead.convertedAt ? ` on ${safeDate(lead.convertedAt, true)}` : ''}</div>
      <div class="small">Tiny Tickets organisation <span class="tt-mono">${escapeHtml(lead.convertedOrganisationId || '—')}</span> · contact <span class="tt-mono">${escapeHtml(lead.convertedContactId || '—')}</span>${lead.convertedContractId ? ` · draft contract <span class="tt-mono">${escapeHtml(lead.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">View Tiny Tickets customers</a></div>
    </div>` : '';
    const opportunities = (lead.opportunities || []).map((opp) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}" data-sale-sail-lead-opportunity="${escapeHtml(opp.id)}">
      <div class="d-flex justify-content-between gap-2"><span class="fw-semibold">${escapeHtml(opp.name)}</span>${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary')}</div>
      <div class="small text-body-secondary">${money(opp.amount, opp.currency)} · ${escapeHtml(String(opp.probability))}% · weighted ${money(opp.weightedAmount ?? 0, opp.currency)}${opp.converted ? ' · Customer created' : ''}</div>
    </a>`).join('');
    const opportunitiesCard = `<div class="tt-card mb-3" data-sale-sail-lead-opportunities>
      <div class="tt-card-body">
        <h2 class="tt-card-title mb-1"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>Opportunities</h2>
        <p class="small text-body-secondary mb-2">Opportunities are the deal workspace before Tiny Tickets. Use <strong>Opportunity</strong> above to create one prefilled from this lead; when the offer is accepted, mark it <strong>Won</strong> to convert it into a customer.</p>
        ${opportunities ? `<div class="list-group list-group-flush">${opportunities}</div>` : '<div class="text-body-secondary small">No opportunity yet — use Opportunity above to create one from this lead.</div>'}
      </div>
    </div>`;
    const canApproveOffers = Boolean(lead.permissions?.canApproveOffers ?? store.can('app:sale_sail:offers.approve'));
    const offersCard = offersCardHtml(lead.offers || [], { canManage: canManage && !converted, canApprove: canApproveOffers, leadId: lead.id, showNew: false });
    const nextAction = nextActionCardHtml(lead, { canManage, converted });
    const onboarding = onboardingCardHtml(lead.onboarding);
    const callScript = callScriptHtml(lead, null, lead.callScript || [], canManage && !converted);
    const clockHint = localClockHint();
    const campaignName = lead.campaign?.name || lead.campaignName || 'No campaign';
    const watchlist = watchlistCardHtml(lead);
    shell.contentEl.innerHTML = `<div data-sale-sail-lead-detail="${escapeHtml(lead.id)}">
      <div class="row g-3">
        <div class="col-lg-8">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${statusBadges}</div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">Contact:</span> <strong>${escapeHtml(lead.contactName)}</strong>${lead.jobTitle ? `, ${escapeHtml(lead.jobTitle)}` : ''}</div>
              <div class="col-md-6"><span class="text-body-secondary">Email:</span> <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(lead.email)}">${escapeHtml(lead.email)}</a></div>
              <div class="col-md-6"><span class="text-body-secondary">Phone:</span> ${lead.phone ? telLink(lead.phone) : '—'}</div>
              <div class="col-md-6"><span class="text-body-secondary">Estimated value:</span> <strong>${money(lead.estimatedValue, lead.currency)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${lead.ownerId === null ? badge('Unassigned', 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(lead.ownerId, lead.ownerName || ''))}${canAssignLead ? `<div class="d-flex flex-wrap gap-1 align-items-center mt-1" data-sale-sail-assign-lead-wrap><select class="form-select form-select-sm" style="max-width:220px" data-sale-sail-assign-lead aria-label="Assign lead owner"><option value=""${!lead.ownerId ? ' selected' : ''}>Unassigned</option>${(store.state.meta?.saleSailOwners || []).map((o) => `<option value="${escapeHtml(o.id)}"${lead.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}</select><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-assign-lead-save>Assign</button></div>` : ''}</div>
              <div class="col-md-6"><span class="text-body-secondary">Last contact:</span> ${safeDate(lead.lastContactAt, true)}</div>
              <div class="col-md-6"><span class="text-body-secondary">Best time to call:</span> ${escapeHtml(lead.bestCallTime || 'Not set')} <span class="text-body-tertiary">· now ${escapeHtml(clockHint)}</span></div>
              <div class="col-md-6"><span class="text-body-secondary">Call attempts:</span> ${escapeHtml(String(lead.callAttempts ?? 0))}</div>
              <div class="col-12"><span class="text-body-secondary">Next step:</span> ${escapeHtml(lead.nextStep || 'Not set')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Industry:</span> ${escapeHtml(lead.company?.industry || lead.industry || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Website:</span> ${(lead.company?.website || lead.website) ? `<a href="${escapeHtml(lead.company?.website || lead.website)}" target="_blank" rel="noopener noreferrer">${escapeHtml(lead.company?.website || lead.website)}</a>` : '—'}</div>
              <div class="col-md-6"><span class="text-body-secondary">Location:</span> ${escapeHtml([lead.company?.city || lead.city, lead.company?.country || lead.country].filter(Boolean).join(', ') || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Company description:</span> ${escapeHtml(lead.company?.description || lead.companyDescription || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Current solution / incumbent:</span> ${escapeHtml(lead.currentSolution || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Other stakeholders:</span> ${escapeHtml(lead.stakeholders || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Employees / size:</span> ${escapeHtml(lead.employees || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Annual turnover:</span> ${escapeHtml(lead.annualTurnover || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Profit trend:</span> ${escapeHtml(lead.profitTrend || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Key people / decision makers:</span> ${escapeHtml(lead.keyPeople || 'Not captured')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Campaign:</span> ${escapeHtml(campaignName)}</div>
              <div class="col-md-6"><span class="text-body-secondary">Call notes:</span> ${escapeHtml(lead.notes || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Company notes:</span> ${escapeHtml(lead.companyNotes || '—')}</div>
              <div class="col-md-6"><span class="text-body-secondary">Contact notes:</span> ${escapeHtml(lead.contactNotes || '—')}</div>
              ${lead.referrerName ? `<div class="col-12"><span class="text-body-secondary">Referred by:</span> ${escapeHtml(lead.referrerName)}${lead.referrerEmail ? ` · <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(lead.referrerEmail)}">${escapeHtml(lead.referrerEmail)}</a>` : ''}${lead.referrerPhone ? ` · ${telLink(lead.referrerPhone)}` : ''}</div>` : ''}
            </div>
          </div></div>
          ${lead.doNotCall ? '<div class="alert alert-danger" role="alert" data-sale-sail-lead-dnc><strong>Do not call.</strong> This lead is flagged do not call and is excluded from the calling queue. Edit the lead to remove the flag.</div>' : ''}
          ${convertedLinks}
          ${nextAction}
          <div class="tt-card mb-3" data-sale-sail-mail-card><div class="tt-card-body"><div class="d-flex align-items-center gap-2 text-body-secondary small"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span>Loading mail threads…</div></div></div>
          ${callScript}
          <div class="tt-card mb-3"><div class="tt-card-body">
            <h2 class="tt-card-title mb-2"><i class="bi bi-activity me-1" aria-hidden="true"></i>Activity log</h2>
            ${activitiesHtml(lead.activities || [], { showLinks: false })}
          </div></div>
          ${opportunitiesCard}
          ${offersCard}
        </div>
        <div class="col-lg-4">
          ${watchlist}
          ${checklistHtml(lead.checklistState || {}, { readonly: converted || !canManage, attrs: lead.id, label: 'Prep assistant' })}
          ${onboarding}
        </div>
      </div>
    </div>`;
    bindActivityButtons(shell, draw);
    const leadOpportunities = leadOpportunityChoices(lead);
    bindOfferControls(shell, lead.offers || [], {
      redraw: draw,
      canManage: canManage && !converted,
      createPresets: offerPresetsFromLead(lead, defaultLeadOpportunity(lead)),
      opportunityIds: leadOpportunities.map((opportunity) => opportunity.id).filter(Boolean),
    });
    void hydrateLeadMailCard(shell, lead, canManage && (store.can('app:sale_sail:mail.use') || store.can('app:sale_sail:mail.manage')));
    bindChecklistControls(shell, {
      update: (itemId, done, fields) => dataSource.updateSaleSailLeadChecklist(lead.id, itemId, done, fields),
      redraw: draw,
      items: lead.checklistState?.items || [],
      attrs: lead.id,
    });
    const nextActionForm = shell.contentEl.querySelector('[data-sale-sail-next-action-form]');
    nextActionForm?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const button = nextActionForm.querySelector('[data-sale-sail-next-action-save]');
      if (button) button.disabled = true;
      try {
        const type = nextActionForm.querySelector('[data-sale-sail-next-action-type]')?.value || 'call';
        const atValue = nextActionForm.querySelector('[data-sale-sail-next-action-at]')?.value || '';
        await dataSource.updateSaleSailLead(lead.id, { nextActionType: type, nextActionAt: atValue ? localInputToIso(atValue) : '' });
        toast('Next action saved.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        if (button) button.disabled = false;
        showError(error, 'Next action not saved');
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-suggest-next-action]')?.addEventListener('click', () => {
      const suggestion = suggestNextAction('called');
      const typeEl = shell.contentEl.querySelector('[data-sale-sail-next-action-type]');
      const atEl = shell.contentEl.querySelector('[data-sale-sail-next-action-at]');
      if (typeEl) typeEl.value = suggestion.type;
      if (atEl) atEl.value = suggestion.at;
      toast('Suggested follow-up for tomorrow 09:00 local time.', { type: 'info', title: 'Next action' });
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-quick-activity]').forEach((btn) => btn.addEventListener('click', () => {
      const type = btn.getAttribute('data-sale-sail-quick-activity') || 'call';
      if (type === 'opportunity') {
        void openOpportunityModal(null, draw, opportunityPresetsFromLead(lead));
        return;
      }
      if (type === 'offering') {
        const opportunities = leadOpportunityChoices(lead);
        const opportunity = defaultLeadOpportunity(lead);
        if (!opportunity) {
          void openOpportunityModal(null, async (savedOpportunity) => {
            await draw();
            if (savedOpportunity?.id) {
              await openOfferModal(
                null,
                draw,
                offerPresetsFromLead(lead, savedOpportunity),
                { opportunityIds: [savedOpportunity.id] },
              );
            }
          }, opportunityPresetsFromLead(lead));
          return;
        }
        void openOfferModal(
          null,
          draw,
          offerPresetsFromLead(lead, opportunity),
          { opportunityIds: opportunities.map((row) => row.id).filter(Boolean) },
        );
        return;
      }
      if (type === 'recap') {
        const preset = recapTemplatePreset(lead);
        void composeSaleSailMailFromLead({
          lead,
          subject: preset.subject,
          bodyText: preset.bodyText,
          opportunityId: lead.opportunities?.[0]?.id || '',
          onSent: draw,
        });
        return;
      }
      openActivityModal(quickActivityDefaults(lead, type, lead.opportunities?.[0]?.id || ''), draw);
    }));
    shell.contentEl.querySelector('[data-sale-sail-edit-script]')?.addEventListener('click', () => openCallScriptEditor(lead, draw));
    shell.contentEl.querySelector('[data-sale-sail-template-open]')?.addEventListener('click', () => openTemplateModal(lead, draw));
    shell.contentEl.querySelector('[data-sale-sail-info-package-compose]')?.addEventListener('click', (event) => {
      const button = event.currentTarget;
      void composeSaleSailMailFromLead({
        lead,
        subject: button.getAttribute('data-sale-sail-compose-subject') || '',
        bodyText: button.getAttribute('data-sale-sail-compose-body') || '',
        opportunityId: lead.opportunities?.[0]?.id || '',
        onSent: draw,
      });
    });
    shell.actionsEl.querySelector('[data-sale-sail-edit-lead]')?.addEventListener('click', () => openLeadModal(lead, draw));
    shell.actionsEl.querySelector('[data-sale-sail-delete-lead]')?.addEventListener('click', () => {
      confirmAndDelete({ title: 'Delete lead', message: 'Delete this lead and its activities?', action: () => dataSource.deleteSaleSailLead(lead.id), done: async () => { window.location.hash = '#/sale-sail/leads'; } });
    });
    shell.actionsEl.querySelector('[data-sale-sail-claim-lead-detail]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailLead(lead.id);
        toast('Lead claimed and assigned to you.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, 'Lead not claimed');
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-assign-lead-save]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      const ownerId = shell.contentEl.querySelector('[data-sale-sail-assign-lead]')?.value || '';
      btn.disabled = true;
      try {
        await dataSource.assignSaleSailLead(lead.id, { ownerId });
        toast(ownerId ? 'Lead reassigned.' : 'Lead returned to the unassigned pool.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, 'Lead not reassigned');
      }
    });
    if (pendingPrepLeadId === lead.id) {
      pendingPrepLeadId = '';
      if (canManage && !converted) {
        const nextItem = (lead.checklistState?.items || []).find((item) => !item.done && Array.isArray(item.fields) && item.fields.length);
        if (nextItem) {
          openChecklistStepModal({
            item: nextItem,
            attrs: `kick-${lead.id}`,
            onSave: async (fields) => {
              await dataSource.updateSaleSailLeadChecklist(lead.id, nextItem.id, undefined, fields);
              toast('Prep assistant started — first step saved.', { type: 'success', title: 'Sale Sail' });
              await draw();
            },
          });
        }
      }
    }
  };
  await draw();
}

// --- Pipeline ---------------------------------------------------------------

async function renderPipelineList(shell, ctx = {}) {
  const state = { stage: '', search: '', ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || '') };
  const canManage = store.can('app:sale_sail:manage');
  const draw = async () => {
    const data = await dataSource.listSaleSailOpportunities(state);
    const counts = data.counts || {};
    const opportunities = Array.isArray(data.items) ? data.items : [];
    const tabs = [['', 'All'], ...Object.keys(STAGE_TONES).map((stage) => [stage, titleCase(stage)])];
    shell.setHeader({
      title: 'Pipeline',
      subtitle: 'Opportunities by stage, probability-weighted value and expected close date',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-opportunity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New opportunity</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-pipeline>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
          <div class="btn-group flex-wrap" role="tablist" aria-label="Filter opportunities by stage">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.stage === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-stage-filter="${value}">${label || 'All'}${value !== '' ? ` <span class="badge text-bg-light ms-1">${Number(counts[value] || 0)}</span>` : ''}</button>`).join('')}
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <label class="small text-body-secondary" for="sale-sail-pipeline-owner">Owner</label>
            <select class="form-select form-select-sm" id="sale-sail-pipeline-owner" data-sale-sail-pipeline-owner-filter style="max-width:220px">
              <option value=""${state.ownerId === '' ? ' selected' : ''}>All visible opportunities</option>
              <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My opportunities</option>
              <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned opportunities</option>
              ${(store.state.meta?.saleSailOwners || []).filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
            </select>
          </div>
        </div>
      </div></div>
      ${opportunities.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-opportunities-table" aria-label="Opportunities"></table></div></div></div>' : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No opportunities yet.</div></div>'}
    </div>`;
    if (opportunities.length) {
      initDataTable('#sale-sail-opportunities-table', {
        data: opportunities,
        tableClass: 'tt-table-stack',
        entityLabel: 'opportunities',
        searchPlaceholder: 'Search opportunities, company or contact…',
        pagination: opportunities.length > 10,
        rowHref: (opp) => `#/sale-sail/opportunities/${encodeURIComponent(opp.id)}`,
        columns: [
          {
            field: 'name', title: 'Opportunity', sortable: true,
            formatter: (value, opp) => `<div data-sale-sail-opportunity="${escapeHtml(opp.id)}"><div class="d-flex flex-wrap gap-2 align-items-center mb-1"><a class="fw-semibold" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}">${escapeHtml(opp.name)}</a>${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary')}${opp.converted ? badge('Customer created', 'dark', 'bi-check-circle') : (opp.conversionReady ? badge('Ready to convert', 'success', 'bi-trophy') : '')}</div><div class="small text-body-secondary">${escapeHtml(opp.companyName)}${opp.contactName ? ` · ${escapeHtml(opp.contactName)}` : ''}${opp.email ? ` · ${escapeHtml(opp.email)}` : ''}</div><div class="small text-body-secondary">${escapeHtml(opp.userName || '')}</div></div>`,
          },
          {
            field: 'amount', title: 'Commercial', sortable: true,
            formatter: (value, opp) => `<div class="small">Amount <strong>${money(opp.amount, opp.currency)}</strong><div>Probability <strong>${escapeHtml(String(opp.probability))}%</strong></div><div>Weighted <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong></div></div>`,
          },
          {
            field: 'expectedCloseDate', title: 'Close / owner', sortable: true,
            formatter: (value, opp) => `<div class="small">${opp.expectedCloseDate ? safeDate(opp.expectedCloseDate) : '<span class="text-body-secondary">No close date</span>'}<div class="text-body-secondary">${opp.ownerId === null ? badge('Unassigned', 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(opp.ownerId, opp.ownerName || ''))}</div>${opp.nextStep ? `<div class="text-body-secondary">${escapeHtml(opp.nextStep)}</div>` : ''}</div>`,
          },
          {
            field: 'checklistPercent', title: 'Checklist', sortable: false, width: 170,
            formatter: (value, opp) => `<div>${progressBar(opp.checklistPercent ?? 0, Boolean(opp.checklistComplete))}<div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(opp.checklistDone ?? 0))}/${escapeHtml(String(opp.checklistTotal ?? 0))}</div></div>`,
          },
        ],
      });
    }
    shell.actionsEl.querySelector('[data-sale-sail-new-opportunity]')?.addEventListener('click', () => openOpportunityModal(null, async (opp) => {
      if (opp?.id) window.location.hash = `#/sale-sail/opportunities/${encodeURIComponent(opp.id)}`;
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-stage-filter]').forEach((btn) => btn.addEventListener('click', async () => { state.stage = btn.getAttribute('data-sale-sail-stage-filter') || ''; await draw(); }));
    shell.contentEl.querySelector('[data-sale-sail-pipeline-owner-filter]')?.addEventListener('change', async (event) => { state.ownerId = event.target.value || ''; await draw(); });
  };
  await draw();
}

async function openOpportunityReasonModal(opp, outcome, onSaved) {
  const won = outcome === 'won';
  try {
    const result = await openFormModal({
      title: `${won ? 'Mark won' : 'Mark lost'} — ${opp.name}`,
      formName: 'sale_sail_reason',
      submitLabel: won ? 'Mark Won' : 'Mark Lost',
      values: { reason: won ? (opp.winReason || '') : (opp.lostReason || '') },
      intro: `<p class="text-body-secondary small mb-3">${won ? 'Record why the offer was accepted. The opportunity becomes ready to convert into a Tiny Tickets customer and onboarding plan.' : 'Record why the opportunity was lost so win/loss reporting stays useful.'}</p>`,
      onSubmit: async (payload) => dataSource.updateSaleSailOpportunity(opp.id, won
        ? { stage: 'won', winReason: payload.reason || '' }
        : { stage: 'lost', lostReason: payload.reason || '' }),
    });
    if (result) {
      toast(won ? 'Opportunity marked Won (offer accepted).' : 'Opportunity marked Lost.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(result);
    }
  } catch (error) {
    showError(error, 'Opportunity not updated');
  }
}

async function renderOpportunityDetail(shell, id) {
  const canManageGlobal = store.can('app:sale_sail:manage');
  const draw = async () => {
    const opp = await dataSource.getSaleSailOpportunity(id);
    const canManage = Boolean(opp.permissions?.canManage ?? canManageGlobal);
    const canClaim = Boolean(opp.permissions?.canClaim ?? (canManageGlobal && opp.ownerId === null));
    const canAssignOpp = Boolean(opp.permissions?.canAssign ?? store.can('app:sale_sail:assign'));
    const converted = Boolean(opp.converted || opp.convertedOrganisationId);
    const won = opp.stage === 'won';
    const checklistComplete = Boolean(opp.checklistState?.complete ?? opp.checklistComplete);
    const canConvert = (opp.permissions?.canTransfer ?? store.can('app:sale_sail:transfer')) && won && !converted && checklistComplete;
    shell.setHeader({
      title: opp.name,
      subtitle: 'Opportunity workspace: offer progression, preparation checklist, activities and customer conversion',
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/pipeline"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Pipeline</a>
        ${canClaim ? '<button type="button" class="btn btn-warning btn-sm" data-sale-sail-claim-opportunity-detail><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Claim opportunity</button>' : ''}
        ${canManage && !converted ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-opportunity><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-opportunity><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Delete</button>' : ''}`,
    });
    const convertedPanel = converted ? `<div class="alert alert-success" role="status" data-sale-sail-opportunity-converted>
      <div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Customer created in Tiny Tickets${opp.convertedAt ? ` on ${safeDate(opp.convertedAt, true)}` : ''}</div>
      <div class="small">Tiny Tickets organisation <span class="tt-mono">${escapeHtml(opp.convertedOrganisationId || '—')}</span> · contact <span class="tt-mono">${escapeHtml(opp.convertedContactId || '—')}</span>${opp.convertedContractId ? ` · draft contract <span class="tt-mono">${escapeHtml(opp.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">View Tiny Tickets customers</a></div>
    </div>` : '';
    const conversionPanel = !converted ? (won
      ? `<div class="alert ${canConvert ? 'alert-success' : 'alert-warning'} d-flex flex-wrap justify-content-between align-items-center gap-2" role="status" data-sale-sail-convert-opportunity-panel>
          <div><i class="bi bi-trophy me-1" aria-hidden="true"></i><strong>Offer accepted (Won).</strong> ${canConvert ? 'Convert this opportunity to create the Tiny Tickets customer and start onboarding.' : 'Complete the preparation checklist and required fields, and make sure your role can transfer customers.'}</div>
          <button type="button" class="btn btn-primary btn-sm" data-sale-sail-transfer-opportunity ${canConvert ? '' : 'disabled'} title="${escapeHtml(canConvert ? 'Create Tiny Tickets customer records and onboarding tasks' : 'Complete the checklist; transfer permission is also required')}"><i class="bi bi-send me-1" aria-hidden="true"></i>Convert to customer &amp; onboard</button>
        </div>`
      : `<div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2" role="note" data-sale-sail-opportunity-stage-hint>
          <div><i class="bi bi-info-circle me-1" aria-hidden="true"></i><strong>Final step:</strong> when the prospect accepts the offer, move this opportunity to <strong>Won</strong>. That unlocks conversion into a Tiny Tickets customer and the onboarding checklist.</div>
          ${canManage ? `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-mark-opportunity-won><i class="bi bi-trophy me-1" aria-hidden="true"></i>Mark Won (offer accepted)</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-mark-opportunity-lost><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Mark Lost</button></div>` : ''}
        </div>`) : '';
    const onboarding = onboardingCardHtml(opp.onboarding);
    const canApproveOffers = Boolean(opp.permissions?.canApproveOffers ?? store.can('app:sale_sail:offers.approve'));
    const offersCard = offersCardHtml(opp.offers || [], { canManage: canManage && !converted, canApprove: canApproveOffers, leadId: opp.leadId || '', opportunityId: opp.id });
    const quickLead = { id: opp.leadId || '', companyName: opp.companyName, contactName: opp.contactName, email: opp.email, interest: opp.notes, estimatedValue: opp.amount, currency: opp.currency };
    shell.contentEl.innerHTML = `<div data-sale-sail-opportunity-detail="${escapeHtml(opp.id)}">
      <div class="row g-3">
        <div class="col-lg-8">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
              ${badge(titleCase(opp.stage), STAGE_TONES[opp.stage] || 'secondary', 'bi-briefcase')}
              ${opp.leadId ? `<a class="small" href="#/sale-sail/leads/${encodeURIComponent(opp.leadId)}">View source lead</a>` : ''}
              ${badge(opp.checklistComplete ? 'Prep ready' : 'Prep in progress', opp.checklistComplete ? 'success' : 'warning')}
              ${converted ? badge('Customer created', 'dark', 'bi-check-circle') : ''}
            </div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">Company:</span> <strong>${escapeHtml(opp.companyName)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Contact:</span> ${escapeHtml(opp.contactName || '—')}${opp.email ? ` · <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(opp.email)}">${escapeHtml(opp.email)}</a>` : ''}</div>
              <div class="col-md-4"><span class="text-body-secondary">Amount:</span> <strong>${money(opp.amount, opp.currency)}</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">Probability:</span> <strong>${escapeHtml(String(opp.probability))}%</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">Weighted:</span> <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">Expected close:</span> ${safeDate(opp.expectedCloseDate)}</div>
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${opp.ownerId === null ? badge('Unassigned', 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(opp.ownerId, opp.ownerName || ''))}${canAssignOpp ? `<div class="d-flex flex-wrap gap-1 align-items-center mt-1" data-sale-sail-assign-opportunity-wrap><select class="form-select form-select-sm" style="max-width:220px" data-sale-sail-assign-opportunity aria-label="Assign opportunity owner"><option value=""${!opp.ownerId ? ' selected' : ''}>Unassigned</option>${(store.state.meta?.saleSailOwners || []).map((o) => `<option value="${escapeHtml(o.id)}"${opp.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}</select><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-assign-opportunity-save>Assign</button></div>` : ''}</div>
              ${opp.closedAt ? `<div class="col-md-6"><span class="text-body-secondary">Closed:</span> ${safeDate(opp.closedAt, true)}</div>` : ''}
              ${opp.winReason ? `<div class="col-12"><span class="text-body-secondary">Win reason:</span> ${escapeHtml(opp.winReason)}</div>` : ''}
              ${opp.lostReason ? `<div class="col-12"><span class="text-body-secondary">Lost reason:</span> ${escapeHtml(opp.lostReason)}</div>` : ''}
              <div class="col-12"><span class="text-body-secondary">Next step:</span> ${escapeHtml(opp.nextStep || 'Not set')}</div>
              <div class="col-12"><span class="text-body-secondary">Notes:</span> ${escapeHtml(opp.notes || '—')}</div>
            </div>
          </div></div>
          ${convertedPanel}
          ${conversionPanel}
          ${offersCard}
          <div class="tt-card"><div class="tt-card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
              <h2 class="tt-card-title mb-0"><i class="bi bi-activity me-1" aria-hidden="true"></i>Activity log</h2>
              ${canManage && !converted ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Log activity</button>' : ''}
            </div>
            ${canManage && !converted ? `<div class="d-flex flex-wrap gap-2 mb-2" data-sale-sail-quick-actions>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="info_email"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Info email</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="follow_up"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Follow-up</button>
            </div>` : ''}
            ${activitiesHtml(opp.activities || [], { showLinks: false })}
          </div></div>
        </div>
        <div class="col-lg-4">
          ${onboarding}
        </div>
      </div>
    </div>`;
    bindActivityButtons(shell, draw);
    bindOfferControls(shell, opp.offers || [], {
      redraw: draw,
      canManage: canManage && !converted,
      createPresets: {
        opportunityId: opp.id,
        title: `${opp.name} — offer`,
        amount: opp.amount,
        currency: opp.currency || 'EUR',
        offerType: store.state.meta?.saleSailDefaultOfferType || 'formal',
        bodyText: offeringTemplateBody(quickLead),
      },
      opportunityIds: [opp.id],
    });
    bindChecklistControls(shell, {
      update: (itemId, done, fields) => dataSource.updateSaleSailOpportunityChecklist(opp.id, itemId, done, fields),
      redraw: draw,
      items: opp.checklistState?.items || [],
      attrs: `opp-${opp.id}`,
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-quick-activity]').forEach((btn) => btn.addEventListener('click', () => {
      const type = btn.getAttribute('data-sale-sail-quick-activity') || 'call';
      openActivityModal(quickActivityDefaults(quickLead, type, opp.id), draw);
    }));
    shell.contentEl.querySelector('[data-sale-sail-mark-opportunity-won]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.disabled = true;
      await openOpportunityReasonModal(opp, 'won', draw);
      button.disabled = false;
    });
    shell.contentEl.querySelector('[data-sale-sail-mark-opportunity-lost]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.disabled = true;
      await openOpportunityReasonModal(opp, 'lost', draw);
      button.disabled = false;
    });
    shell.contentEl.querySelector('[data-sale-sail-log-activity]')?.addEventListener('click', () => openActivityModal({ leadId: opp.leadId || '', opportunityId: opp.id, type: 'call', subject: '' }, draw));
    shell.contentEl.querySelector('[data-sale-sail-transfer-opportunity]')?.addEventListener('click', async () => {
      if (!canConvert) return;
      try {
        const result = await openFormModal({
          title: `Convert opportunity ${opp.name} — offer accepted`,
          formName: 'sale_sail_transfer',
          submitLabel: 'Convert and onboard',
          values: {
            opportunityName: opp.name,
            stage: 'won',
            amount: opp.amount,
            probability: opp.probability,
            expectedCloseDate: opp.expectedCloseDate || '',
            nextStep: opp.nextStep,
            createContract: false,
          },
          intro: '<p class="text-body-secondary small mb-3">This creates a Tiny Tickets customer organisation and contact, marks the opportunity Won and starts the onboarding task checklist. Choose whether to also create a draft contract.</p>',
          onSubmit: async (payload) => dataSource.transferSaleSailOpportunity(opp.id, payload),
        });
        if (result?.transferred || result?.converted) {
          toast('Customer created in Tiny Tickets with onboarding tasks.', { type: 'success', title: 'Conversion complete' });
          await draw();
        }
      } catch (error) {
        showError(error, 'Conversion failed');
      }
    });
    shell.actionsEl.querySelector('[data-sale-sail-claim-opportunity-detail]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailOpportunity(opp.id);
        toast('Opportunity claimed and assigned to you.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, 'Opportunity not claimed');
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-assign-opportunity-save]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      const ownerId = shell.contentEl.querySelector('[data-sale-sail-assign-opportunity]')?.value || '';
      btn.disabled = true;
      try {
        await dataSource.assignSaleSailOpportunity(opp.id, { ownerId });
        toast(ownerId ? 'Opportunity reassigned.' : 'Opportunity returned to the unassigned pool.', { type: 'success', title: 'Sale Sail' });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, 'Opportunity not reassigned');
      }
    });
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
    const companyRows = Array.isArray(companyData.items) ? companyData.items : [];
    const contactRows = Array.isArray(contactData.items) ? contactData.items : [];
    shell.setHeader({
      title: 'Prospect companies & contacts',
      subtitle: 'Isolated pre-contract records owned by Sale Sail. They only enter Tiny Tickets when a qualified lead is transferred.',
      actionsHtml: canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>Import vCard</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-contact><i class="bi bi-person-plus me-1" aria-hidden="true"></i>New contact</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-company><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New company</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-companies>
      <div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Prospect companies and contacts are optional directory/dedupe records; leads carry their own company/contact snapshot and profile.</div>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <h2 class="tt-card-title mb-0"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Companies <span class="badge text-bg-light">${escapeHtml(String(companyData.total ?? companyRows.length))}</span></h2>
        </div>
        ${companyRows.length ? '<div class="table-responsive"><table id="sale-sail-companies-table" aria-label="Prospect companies"></table></div>' : '<div class="tt-empty text-center py-4 text-body-secondary">No prospect companies yet.</div>'}
      </div></div>
      <div class="tt-card"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <h2 class="tt-card-title mb-0"><i class="bi bi-people me-1" aria-hidden="true"></i>Contacts <span class="badge text-bg-light">${escapeHtml(String(contactData.total ?? contactRows.length))}</span></h2>
        </div>
        ${contactRows.length ? '<div class="table-responsive"><table id="sale-sail-contacts-table" aria-label="Prospect contacts"></table></div>' : '<div class="tt-empty text-center py-4 text-body-secondary">No prospect contacts yet.</div>'}
      </div></div>
    </div>`;
    if (companyRows.length) {
      initDataTable('#sale-sail-companies-table', {
        data: companyRows,
        tableClass: 'tt-table-stack',
        entityLabel: 'prospect companies',
        searchPlaceholder: 'Search prospect companies…',
        pagination: companyRows.length > 10,
        columns: [
          {
            field: 'name', title: 'Company', sortable: true,
            formatter: (value, c) => `<div data-sale-sail-company="${escapeHtml(c.id)}"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold">${escapeHtml(c.name)}</span>${badge(titleCase(c.status), c.status === 'active' ? 'success' : (c.status === 'prospect' ? 'info' : 'secondary'))}${c.converted ? badge('In Tiny Tickets', 'dark', 'bi-check-circle') : badge('Isolated in Sale Sail', 'light', 'bi-shield-lock')}</div><div class="small text-body-secondary">${escapeHtml(c.industry || 'Industry not set')}${c.city ? ` · ${escapeHtml(c.city)}` : ''}${c.country ? `, ${escapeHtml(c.country)}` : ''}${c.website ? ` · <a href="${escapeHtml(c.website)}" target="_blank" rel="noopener noreferrer">Website</a>` : ''}${c.phone ? ` · ${escapeHtml(c.phone)}` : ''}</div>${c.description ? `<div class="small text-body-secondary">${escapeHtml(c.description)}</div>` : ''}</div>`,
          },
          { field: 'contactCount', title: 'Contacts', sortable: true, width: 110, formatter: (value, c) => `${escapeHtml(String(c.contactCount ?? 0))}` },
          { field: 'source', title: 'Source', sortable: true, formatter: (value, c) => escapeHtml(sourceLabel(c.source)) },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 230, class: 'text-nowrap', formatter: (value, c) => (!c.converted ? `<div class="d-inline-flex flex-nowrap align-items-center justify-content-end gap-1"><button type="button" class="btn btn-primary btn-sm text-nowrap" data-sale-sail-company-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-company="${escapeHtml(c.id)}" title="Edit company"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-company="${escapeHtml(c.id)}" title="Delete company"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : '') }] : []),
        ],
      });
    }
    if (contactRows.length) {
      initDataTable('#sale-sail-contacts-table', {
        data: contactRows,
        tableClass: 'tt-table-stack',
        entityLabel: 'prospect contacts',
        searchPlaceholder: 'Search prospect contacts…',
        pagination: contactRows.length > 10,
        columns: [
          {
            field: 'name', title: 'Contact', sortable: true,
            formatter: (value, c) => `<div data-sale-sail-contact="${escapeHtml(c.id)}"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold">${escapeHtml(c.name)}</span>${c.converted ? badge('In Tiny Tickets', 'dark', 'bi-check-circle') : ''}</div><div class="small text-body-secondary">${escapeHtml(c.jobTitle || 'Role not set')}${c.companyName ? ` · ${escapeHtml(c.companyName)}` : ' · Independent contact'}</div><div class="small text-body-secondary">${c.email ? `<a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : 'No email'}${c.phone ? ` · ${escapeHtml(c.phone)}` : ''}${c.notes ? ` · ${escapeHtml(c.notes)}` : ''}</div></div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 230, class: 'text-nowrap', formatter: (value, c) => (!c.converted ? `<div class="d-inline-flex flex-nowrap align-items-center justify-content-end gap-1"><button type="button" class="btn btn-primary btn-sm text-nowrap" data-sale-sail-contact-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-contact="${escapeHtml(c.id)}" title="Edit contact"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-contact="${escapeHtml(c.id)}" title="Delete contact"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : '') }] : []),
        ],
      });
    }
    const companyById = new Map(companyRows.map((c) => [c.id, c]));
    const contactById = new Map(contactRows.map((c) => [c.id, c]));
    shell.actionsEl.querySelector('[data-sale-sail-new-company]')?.addEventListener('click', () => openCompanyModal(null, draw));
    shell.actionsEl.querySelector('[data-sale-sail-new-contact]')?.addEventListener('click', () => openContactModal(null, draw));
    shell.actionsEl.querySelector('[data-sale-sail-import-vcard]')?.addEventListener('click', () => openSaleSailImportModal(draw, { vcardOnly: true }));
    const openLeadFromDirectory = (presets) => openLeadModal(null, async (lead) => {
      if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
      else await draw();
    }, presets);
    shell.contentEl.querySelectorAll('[data-sale-sail-company-lead]').forEach((btn) => btn.addEventListener('click', () => {
      const company = companyById.get(btn.getAttribute('data-sale-sail-company-lead'));
      if (!company) return;
      openLeadFromDirectory({
        companyName: company.name || '', industry: company.industry || '', website: company.website || '',
        city: company.city || '', country: company.country || '', companyDescription: company.description || '',
        source: company.source || 'outbound_call',
      });
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-contact-lead]').forEach((btn) => btn.addEventListener('click', () => {
      const contact = contactById.get(btn.getAttribute('data-sale-sail-contact-lead'));
      if (!contact) return;
      const company = companyById.get(contact.companyId) || null;
      openLeadFromDirectory({
        companyName: company?.name || contact.companyName || '', contactName: contact.name || '',
        email: contact.email || '', phone: contact.phone || '', jobTitle: contact.jobTitle || '',
        contactNotes: contact.notes || '',
        industry: company?.industry || '', website: company?.website || '', city: company?.city || '',
        country: company?.country || '', companyDescription: company?.description || '',
        source: company?.source || contact.source || 'outbound_call',
      });
    }));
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

function bindChecklistControls(shell, { update, redraw, items = [], attrs = '' }) {
  const byId = new Map((Array.isArray(items) ? items : []).map((item) => [item.id, item]));
  shell.contentEl.querySelectorAll('[data-sale-sail-checklist-edit]').forEach((button) => button.addEventListener('click', () => {
    const itemId = button.getAttribute('data-sale-sail-checklist-edit');
    const item = byId.get(itemId);
    if (!item) return;
    openChecklistStepModal({
      item, attrs,
      onSave: async (fields) => {
        await update(itemId, undefined, fields);
        toast('Checklist step saved.', { type: 'success', title: 'Sale Sail' });
        await redraw();
      },
      onReopen: item.done ? async () => {
        await update(itemId, false, null);
        toast('Checklist step reopened.', { type: 'success', title: 'Sale Sail' });
        await redraw();
      } : null,
    });
  }));
}

function quickActivityDefaults(lead, type, opportunityId = '') {
  const company = lead.companyName || lead.company?.name || 'Company';
  const contact = lead.contactName || lead.contact?.name || 'contact';
  const interest = lead.interest || 'their needs';
  const subjects = {
    info_email: `Information email — ${company}`,
    info_package: `Information package — ${company}`,
    offering: `Offering — ${company}`,
    follow_up: `Follow-up — ${contact}`,
    recap: `Recap — ${company}`,
    transfer: `Transfer lead — ${company}`,
    call: `Call — ${contact}`,
  };
  const bodies = {
    info_email: `Send an information pack to ${contact} (${lead.email || lead.contact?.email || ''}) about ${interest}.`,
    info_package: `Send the campaign information package to ${contact} (${lead.email || lead.contact?.email || ''}) about ${interest}.`,
    offering: `Prepare and send an offering for ${company} based on ${interest}.`,
    follow_up: `Follow up with ${contact} at the agreed time.`,
    recap: `Send a recap email to ${contact} covering what was discussed and the agreed next action.`,
    transfer: `Transfer this lead to a coworker / queue because it is out of scope or better owned elsewhere.`,
    call: '',
  };
  const campaignTemplateBody = type === 'info_package' && lead.campaign?.infoPackageBody ? lead.campaign.infoPackageBody : '';
  const campaignTemplateSubject = type === 'info_package' && lead.campaign?.infoPackageSubject ? lead.campaign.infoPackageSubject : '';
  const template = saleSailTemplates().find((tpl) => tpl.type === type || (type === 'info_package' && tpl.id === 'info_package'));
  const body = campaignTemplateBody ? mergeTemplate(campaignTemplateBody, lead) : (template?.body ? mergeTemplate(template.body, lead) : (bodies[type] || ''));
  const subject = campaignTemplateSubject ? mergeTemplate(campaignTemplateSubject, lead) : (subjects[type] || `Activity — ${company}`);
  return {
    leadId: lead.id || '', opportunityId: opportunityId || '',
    type: type === 'follow_up' ? 'follow_up' : type,
    direction: 'outbound',
    subject,
    body,
  };
}

function offeringTemplateBody(lead) {
  const template = saleSailTemplates().find((tpl) => tpl.id === 'offering' || tpl.type === 'offering');
  return template?.body ? mergeTemplate(template.body, lead) : '';
}

function recapTemplatePreset(lead) {
  const template = saleSailTemplates().find((tpl) => tpl.id === 'recap');
  return {
    subject: template?.subject ? mergeTemplate(template.subject, lead) : `Recap — ${lead.companyName || 'call'}`,
    bodyText: template?.body ? mergeTemplate(template.body, lead) : '',
  };
}

const DEFAULT_SALE_SAIL_TEMPLATES = [
  { id: 'info_package', type: 'info_package', label: 'Info package', subject: 'Information for {{company}}', body: 'Hi {{firstName}},\n\nThanks for your time on the call. As discussed, here is a short overview of how we help teams like {{company}} with {{interest}}.\n\nWould it be worth a 20-minute follow-up to walk through the fit?\n\nBest regards,\n{{rep}}' },
  { id: 'offering', type: 'offering', label: 'Offering', subject: 'Offering for {{company}}', body: 'Hi {{firstName}},\n\nBased on your priorities around {{interest}}, here is the proposed offering for {{company}}.\n\nNext step: {{nextStep}}\n\nLet me know if anything needs adjusting before we confirm.\n\nBest regards,\n{{rep}}' },
  { id: 'follow_up', type: 'follow_up', label: 'Follow-up', subject: 'Following up — {{company}}', body: 'Hi {{firstName}},\n\nJust following up on our conversation about {{interest}}. Is there anything you need from my side to help move this forward?\n\nBest regards,\n{{rep}}' },
  { id: 'recap', type: 'email', label: 'Call recap', subject: 'Recap — {{company}} call', body: 'Hi {{firstName}},\n\nThanks for the call. A quick recap:\n\n- Priority: {{interest}}\n- Current solution: {{currentSolution}}\n- Agreed next step: {{nextStep}}\n\nBest regards,\n{{rep}}' },
];

function saleSailTemplates() {
  const configured = store.state.meta?.saleSail?.templates;
  return Array.isArray(configured) && configured.length ? configured : DEFAULT_SALE_SAIL_TEMPLATES;
}

function mergeTemplate(text, lead) {
  const contactName = String(lead.contactName || lead.contact?.name || '').trim();
  const firstName = contactName.split(/\s+/)[0] || 'there';
  const campaign = lead.campaign || {};
  const map = {
    company: lead.companyName || lead.company?.name || 'your company',
    contact: contactName || 'there',
    firstName: firstName || 'there',
    email: lead.email || lead.contact?.email || '',
    interest: lead.interest || lead.notes || 'their current challenges',
    nextStep: lead.nextStep || 'agree the next step',
    currentSolution: lead.currentSolution || 'their current provider',
    stakeholders: lead.stakeholders || 'key stakeholders',
    keyPeople: lead.keyPeople || lead.stakeholders || 'the key decision makers',
    callReason: lead.callReason || '',
    product: campaign.product || '',
    context: campaign.context || '',
    budget: lead.budget || 'to confirm',
    timeline: lead.timeline || 'to confirm',
    employees: lead.employees || '',
    annualTurnover: lead.annualTurnover || '',
    profitTrend: lead.profitTrend || '',
    rep: store.state.user?.name || 'Sales',
  };
  return normaliseMultiline(text).replace(/\{\{\s*(\w+)\s*\}\}/g, (_, key) => map[key] ?? '');
}

function suggestNextAction(kind = 'called') {
  const now = new Date(store.nowMs ? store.nowMs() : Date.now());
  if (kind === 'no_answer') {
    return { type: 'call', at: toInputDateTime(new Date(now.getTime() + 4 * 3600000)) };
  }
  if (kind === 'callback') {
    return { type: 'call', at: toInputDateTime(new Date(now.getTime() + 3600000)) };
  }
  const next = new Date(now.getTime());
  next.setDate(next.getDate() + 1);
  next.setHours(9, 0, 0, 0);
  return { type: 'follow_up', at: toInputDateTime(next) };
}

function localClockHint() {
  const date = new Date(store.nowMs ? store.nowMs() : Date.now());
  const local = date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  return `${local} local · ${date.toISOString().slice(11, 16)} UTC`;
}

function ownerLabel(ownerId, ownerName = '') {
  if (!ownerId) return 'Unassigned';
  if (ownerName) return ownerName;
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const found = owners.find((owner) => String(owner.id ?? owner.value ?? '') === String(ownerId));
  if (found) return found.label || found.name || String(ownerId);
  if (String(ownerId) === String(store.state.user?.id || '')) return store.state.user?.name || String(ownerId);
  return String(ownerId);
}

function bestTimeNextDayIso(bestCallTime) {
  const now = new Date(store.nowMs ? store.nowMs() : Date.now());
  const next = new Date(now.getTime());
  next.setDate(next.getDate() + 1);
  const match = String(bestCallTime || '').match(/(\d{1,2})[:.](\d{2})/);
  let hours = 9;
  let minutes = 0;
  if (match) {
    hours = Math.min(23, Math.max(0, Number(match[1])));
    minutes = Math.min(59, Math.max(0, Number(match[2])));
  }
  next.setHours(hours, minutes, 0, 0);
  return next.toISOString();
}

function buildCallScriptSections(lead, campaign = null, serverScript = null) {
  const customScript = String(lead.callScriptOverride || '').trim();
  const campaignScript = String(campaign?.callScript || '').trim();
  const scriptText = customScript || campaignScript;
  if (!scriptText && Array.isArray(serverScript) && serverScript.length) return serverScript;
  const sections = [];
  if (scriptText) {
    sections.push({ label: customScript ? 'Custom call script' : 'Campaign call script', text: mergeTemplate(scriptText, lead) });
  } else {
    const contactName = String(lead.contactName || lead.contact?.name || '').trim();
    const firstName = contactName.split(/\s+/)[0] || 'there';
    const company = lead.companyName || lead.company?.name || 'your company';
    const product = campaign?.product || '';
    let opener = `Hi ${firstName}, `;
    if (product) opener += `I am reaching out about ${product} for ${company}.`;
    else if (lead.callReason) opener += lead.callReason;
    else opener += `I would like to ask a quick question about ${company}.`;
    sections.push({ label: 'Opener', text: opener });
    const why = [campaign?.context, lead.callReason].filter(Boolean).join('\n').trim();
    if (why) sections.push({ label: 'Why we are calling', text: why });
  }
  const companyBits = [];
  const industry = lead.company?.industry || lead.companyIndustry || '';
  if (industry) companyBits.push(`Industry: ${industry}`);
  if (lead.employees) companyBits.push(`Employees / size: ${lead.employees}`);
  if (lead.annualTurnover) companyBits.push(`Annual turnover: ${lead.annualTurnover}`);
  if (lead.profitTrend) companyBits.push(`Profit trend: ${lead.profitTrend}`);
  const location = [lead.company?.city || lead.companyCity, lead.company?.country || lead.companyCountry].filter(Boolean).join(', ');
  if (location) companyBits.push(`Location: ${location}`);
  const description = lead.company?.description || lead.companyDescription || '';
  if (description) companyBits.push(description);
  if (lead.companyNotes) companyBits.push(`Company notes: ${lead.companyNotes}`);
  if (lead.currentSolution) companyBits.push(`Current solution / competitor: ${lead.currentSolution}`);
  if (lead.keyPeople) companyBits.push(`Key people: ${lead.keyPeople}`);
  if (lead.stakeholders) companyBits.push(`Other stakeholders: ${lead.stakeholders}`);
  if (companyBits.length) sections.push({ label: 'Company profile', text: companyBits.join('\n') });
  const personBits = [];
  const jobTitle = lead.jobTitle || lead.contact?.jobTitle || '';
  const notes = lead.contactNotes || lead.contactRecordNotes || lead.contact?.notes || '';
  if (jobTitle) personBits.push(`Role: ${jobTitle}`);
  if (notes) personBits.push(`Contact notes: ${notes}`);
  if (lead.interest) personBits.push(`Pain / interest: ${lead.interest}`);
  if (lead.timeline) personBits.push(`Urgency / impact: ${lead.timeline}`);
  if (lead.budget) personBits.push(`Budget: ${lead.budget}`);
  if (lead.bestCallTime) personBits.push(`Best time to call: ${lead.bestCallTime}`);
  if (lead.referrerName) personBits.push(`Referred by: ${lead.referrerName}${lead.referrerEmail ? ` (${lead.referrerEmail})` : ''}`);
  if (personBits.length) sections.push({ label: 'Person context', text: personBits.join('\n') });
  if (campaign?.keyMessages) sections.push({ label: 'Key messages', text: campaign.keyMessages });
  if (campaign?.objectionHandling) sections.push({ label: 'Objection handling', text: campaign.objectionHandling });
  if (lead.nextStep) sections.push({ label: 'Suggested next step', text: lead.nextStep });
  return sections;
}

function callScriptHtml(lead, campaignOverride = null, serverScript = null, editable = false) {
  const campaign = campaignOverride || lead.campaign || null;
  const sections = buildCallScriptSections(lead, campaign, serverScript);
  const hasActivity = Array.isArray(lead.activities) && lead.activities.length > 0;
  const title = campaign?.name ? `Call script — ${campaign.name}` : (lead.callScriptOverride ? 'Call script — custom override' : 'Call script');
  const email = lead.email || lead.contact?.email || '';
  const infoSubject = campaign?.infoPackageSubject || 'Information pack for {{company}}';
  const infoBody = campaign?.infoPackageBody || 'Hi {{firstName}},\n\nAs discussed, please find the information pack for {{company}} attached / linked below.\n\nBest regards';
  const infoSubjectValue = mergeTemplate(infoSubject, lead);
  const infoBodyValue = mergeTemplate(infoBody, lead);
  const materials = Array.isArray(campaign?.materials) ? campaign.materials : [];
  const sectionBoxes = sections.map((section) => `<div class="col-md-6"><div class="border rounded p-2 h-100"><div class="text-uppercase text-body-secondary small mb-1">${escapeHtml(section.label || '')}</div><div style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(section.text || ''))}</div></div></div>`).join('');
  const materialsBox = materials.length
    ? `<div class="col-md-6"><div class="border rounded p-2 h-100" data-sale-sail-call-materials><div class="text-uppercase text-body-secondary small mb-1">Campaign info materials</div><div class="d-flex flex-wrap gap-2">${materials.map((m) => m.url ? `<a href="${escapeHtml(m.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(m.label || m.url)}</a>` : `<span>${escapeHtml(m.label || '')}</span>`).join('')}</div></div></div>`
    : '';
  return `<details class="tt-card mb-3" data-sale-sail-call-script ${hasActivity ? '' : 'open'}>
    <summary class="tt-card-body py-2 fw-semibold" style="cursor:pointer">
      <i class="bi bi-chat-square-quote me-1" aria-hidden="true"></i>${escapeHtml(title)}
      ${campaign?.product ? `<span class="ms-1">${badge(campaign.product, 'primary', 'bi-box')}</span>` : ''}
      ${lead.callScriptOverride ? `<span class="ms-1">${badge('Override', 'info', 'bi-pencil')}</span>` : ''}
      <span class="small fw-normal text-body-secondary ms-1">${hasActivity ? 'collapsed — click to open' : 'no activity yet'}</span>
    </summary>
    <div class="tt-card-body pt-0">
      ${(sections.length || materials.length) ? `<div class="row g-2 small">${sectionBoxes}${materialsBox}</div>` : '<div class="small text-body-secondary">Pick a campaign or edit the script to add call guidance.</div>'}
      <div class="d-flex flex-wrap gap-2 mt-2">
        ${editable ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-edit-script><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit call script</button>' : ''}
        ${email ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-info-package-compose data-sale-sail-compose-subject="${escapeHtml(infoSubjectValue)}" data-sale-sail-compose-body="${escapeHtml(infoBodyValue)}" title="Compose the info package email in Sale Sail"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Compose in Sale Sail</button>` : ''}
      </div>
    </div>
  </details>`;
}

function openCallScriptEditor(lead, onSaved) {
  const campaign = lead.campaign || null;
  const current = lead.callScriptOverride || campaign?.callScript || '';
  const controller = openModal({
    title: `Edit call script — ${lead.companyName || 'lead'}`,
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-script-editor>
      <p class="small text-body-secondary">${campaign?.name ? `Campaign: ${escapeHtml(campaign.name)}. ` : 'No campaign selected. '}This override is stored on this lead and replaces the campaign script. Clear it to fall back to the campaign script. Placeholders like {{company}}, {{contact}}, {{firstName}}, {{interest}}, {{keyPeople}} are replaced automatically.</p>
      <textarea class="form-control" rows="10" data-sale-sail-script-override maxlength="5000">${escapeHtml(current)}</textarea>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      <button type="button" class="btn btn-outline-warning" data-sale-sail-script-clear>Use campaign script</button>
      <button type="button" class="btn btn-primary" data-sale-sail-script-save><i class="bi bi-save me-1" aria-hidden="true"></i>Save script</button>`,
  });
  const textarea = controller.el.querySelector('[data-sale-sail-script-override]');
  const save = async (value) => {
    try {
      const updated = await dataSource.updateSaleSailLead(lead.id, { callScriptOverride: value });
      toast(value ? 'Call script override saved.' : 'Call script reset to campaign script.', { type: 'success', title: 'Sale Sail' });
      controller.hide();
      if (typeof onSaved === 'function') await onSaved(updated);
    } catch (error) {
      showError(error, 'Call script not saved');
    }
  };
  controller.el.querySelector('[data-sale-sail-script-save]')?.addEventListener('click', async (event) => {
    event.currentTarget.disabled = true;
    await save(textarea?.value || '');
  });
  controller.el.querySelector('[data-sale-sail-script-clear]')?.addEventListener('click', async (event) => {
    event.currentTarget.disabled = true;
    await save('');
  });
  controller.show();
}

function watchlistCardHtml(lead) {
  const items = [
    ['Budget', lead.budget || 'Not captured'],
    ['Urgency / impact of pain', lead.timeline || 'Not captured'],
    ['Decision makers / key people', [lead.keyPeople, lead.stakeholders].filter(Boolean).join(' · ') || 'Not captured'],
    ['Current solution / competitor', lead.currentSolution || 'Not captured'],
  ];
  return `<div class="tt-card mb-3" data-sale-sail-watchlist>
    <div class="tt-card-body py-2">
      <h2 class="tt-card-title mb-2"><i class="bi bi-binoculars me-1" aria-hidden="true"></i>Keep in view</h2>
      <div class="d-grid gap-1 small">
        ${items.map(([label, value]) => `<div class="border rounded p-2"><div class="text-uppercase text-body-secondary" style="font-size:.7rem">${escapeHtml(label)}</div><div>${escapeHtml(value)}</div></div>`).join('')}
      </div>
    </div>
  </div>`;
}

function openTemplateModal(lead, onLogged) {
  const templates = saleSailTemplates();
  const first = templates[0] || DEFAULT_SALE_SAIL_TEMPLATES[0];
  const controller = openModal({
    title: `Templates — ${lead.companyName || lead.company?.name || 'lead'}`,
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-template-modal>
      <div class="mb-2">
        <label class="form-label small fw-semibold" for="sale-sail-template-select">Template</label>
        <select class="form-select" id="sale-sail-template-select" data-sale-sail-template-select>
          ${templates.map((t) => `<option value="${escapeHtml(t.id)}">${escapeHtml(t.label || t.id)}</option>`).join('')}
        </select>
        <div class="form-text">Merge fields: {{company}}, {{contact}}, {{firstName}}, {{email}}, {{interest}}, {{nextStep}}, {{currentSolution}}, {{stakeholders}}, {{callReason}}, {{rep}}.</div>
      </div>
      <div class="mb-2"><label class="form-label small" for="sale-sail-template-subject">Subject</label><input class="form-control" id="sale-sail-template-subject" data-sale-sail-template-subject readonly></div>
      <div class="mb-2"><label class="form-label small" for="sale-sail-template-body">Message</label><textarea class="form-control" id="sale-sail-template-body" data-sale-sail-template-body rows="8" readonly></textarea></div>
      <div class="small text-body-secondary" data-sale-sail-template-status></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      <button type="button" class="btn btn-outline-primary" data-sale-sail-template-copy><i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy</button>
      <button type="button" class="btn btn-outline-primary" data-sale-sail-template-compose title="Compose this template in Sale Sail"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Compose in Sale Sail</button>
      <button type="button" class="btn btn-primary" data-sale-sail-template-log><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>Log as activity</button>`,
  });
  const select = controller.el.querySelector('[data-sale-sail-template-select]');
  const subjectEl = controller.el.querySelector('[data-sale-sail-template-subject]');
  const bodyEl = controller.el.querySelector('[data-sale-sail-template-body]');
  const statusEl = controller.el.querySelector('[data-sale-sail-template-status]');
  const current = () => templates.find((t) => t.id === select.value) || first;
  const render = () => {
    const tpl = current();
    const subject = mergeTemplate(tpl.subject, lead);
    const body = mergeTemplate(tpl.body, lead);
    subjectEl.value = subject;
    bodyEl.value = body;
    const email = lead.email || lead.contact?.email || '';
    statusEl.textContent = email ? `Email: ${email}` : 'No contact email on this lead.';
  };
  select?.addEventListener('change', render);
  render();
  controller.el.querySelector('[data-sale-sail-template-compose]')?.addEventListener('click', async () => {
    const subject = subjectEl.value || '';
    const body = bodyEl.value || '';
    controller.hide();
    await composeSaleSailMailFromLead({
      lead,
      subject,
      bodyText: body,
      opportunityId: lead.opportunities?.[0]?.id || '',
      onSent: typeof onLogged === 'function' ? onLogged : null,
    });
  });
  controller.el.querySelector('[data-sale-sail-template-copy]')?.addEventListener('click', async () => {
    const text = `${subjectEl.value}\n\n${bodyEl.value}`;
    try {
      await navigator.clipboard?.writeText(text);
      toast('Template copied to the clipboard.', { type: 'success', title: 'Templates' });
    } catch {
      subjectEl.focus();
      toast('Select and copy the template text.', { type: 'info', title: 'Templates' });
    }
  });
  controller.el.querySelector('[data-sale-sail-template-log]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      const tpl = current();
      await dataSource.createSaleSailActivity({
        leadId: lead.id || '',
        opportunityId: lead.opportunities?.[0]?.id || '',
        type: tpl.type || 'email',
        direction: 'outbound',
        subject: subjectEl.value,
        body: bodyEl.value,
      });
      toast('Template logged as an activity.', { type: 'success', title: 'Templates' });
      controller.hide();
      if (typeof onLogged === 'function') await onLogged();
    } catch (error) {
      button.disabled = false;
      showError(error, 'Template not logged');
    }
  });
  controller.show();
}

function nextActionCardHtml(lead, { canManage = false, converted = false } = {}) {
  const type = lead.nextActionType || 'call';
  const at = toInputDateTime(lead.nextActionAt);
  const summary = lead.nextActionAt
    ? `${actionTypeLabel(type)} · ${formatDateTime(lead.nextActionAt, browserTimeZone())}`
    : 'Not scheduled yet — pick the next call, email or offering to keep this moving.';
  const typeOptions = ACTION_TYPES.map(([value, label]) => `<option value="${value}" ${type === value ? 'selected' : ''}>${escapeHtml(label)}</option>`).join('');
  const editable = canManage && !converted;
  return `<div class="tt-card mb-3" data-sale-sail-next-action-card>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-alarm me-1" aria-hidden="true"></i>Next action</h2>
        ${lead.nextActionAt ? badge(actionTypeLabel(type), 'primary', 'bi-clock') : badge('Not scheduled', 'secondary')}
      </div>
      <div class="small ${lead.nextActionOverdue ? 'text-danger fw-semibold' : 'text-body-secondary'} mt-1 mb-2" data-sale-sail-next-action-summary>${escapeHtml(summary)}${lead.nextActionOverdue ? ' · overdue' : ''}</div>
      ${editable ? `<form class="row g-2 align-items-end" data-sale-sail-next-action-form>
        <div class="col-6 col-md-4"><label class="form-label small" for="sale-sail-next-action-type">Type</label><select class="form-select form-select-sm" id="sale-sail-next-action-type" data-sale-sail-next-action-type>${typeOptions}</select></div>
        <div class="col-6 col-md-4"><label class="form-label small" for="sale-sail-next-action-at">Time</label><input class="form-control form-control-sm" id="sale-sail-next-action-at" type="datetime-local" data-sale-sail-next-action-at value="${escapeHtml(at)}"></div>
        <div class="col-12 col-md-4"><button type="submit" class="btn btn-outline-primary btn-sm w-100" data-sale-sail-next-action-save><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>Save next action</button></div>
      </form>
      <div class="d-flex flex-wrap gap-2 mt-2" data-sale-sail-quick-actions>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-suggest-next-action><i class="bi bi-magic me-1" aria-hidden="true"></i>Suggest next action</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="info_package"><i class="bi bi-box-seam me-1" aria-hidden="true"></i>Info package</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="opportunity"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>Opportunity</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="offering"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Offering</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="follow_up"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Follow-up</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="recap"><i class="bi bi-envelope-check me-1" aria-hidden="true"></i>Recap email</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="transfer"><i class="bi bi-person-up me-1" aria-hidden="true"></i>Transfer lead</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="call"><i class="bi bi-telephone me-1" aria-hidden="true"></i>Log call</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-template-open><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Templates</button>
      </div>` : ''}
    </div>
  </div>`;
}

function onboardingCardHtml(onboarding) {
  const items = Array.isArray(onboarding?.items) ? onboarding.items : [];
  if (!items.length) return '';
  const done = Number(onboarding?.done ?? 0);
  const total = Number(onboarding?.total ?? items.length);
  return `<div class="tt-card mb-3" data-sale-sail-onboarding>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>Customer onboarding</h2>
        ${badge(`${done}/${total} done`, done === total ? 'success' : 'primary', 'bi-list-check')}
      </div>
      ${progressBar(total > 0 ? Math.round((done * 100) / total) : 0, total > 0 && done === total)}
      <div class="mt-2">${activitiesHtml(items, { showLinks: false })}</div>
    </div>
  </div>`;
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
    const activities = Array.isArray(data.items) ? data.items : [];
    shell.setHeader({
      title: 'Activities',
      subtitle: 'Calls, info packages, emails, offerings, follow-ups, recaps, transfers, meetings, notes and tasks',
      actionsHtml: canManage ? '<button type="button" class="btn btn-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Log activity</button>' : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-activity-list>
      ${activities.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-activities-table" aria-label="Activities"></table></div></div></div>' : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No activities logged yet.</div></div>'}
    </div>`;
    if (activities.length) {
      const icons = ACTIVITY_ICONS;
      initDataTable('#sale-sail-activities-table', {
        data: activities,
        tableClass: 'tt-table-stack',
        entityLabel: 'activities',
        searchPlaceholder: 'Search activities, subject, body or lead…',
        pagination: activities.length > 10,
        columns: [
          {
            field: 'subject', title: 'Activity', sortable: true,
            formatter: (value, activity) => `<div data-sale-sail-activity="${escapeHtml(activity.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><span class="tt-chip"><i class="bi ${icons[activity.type] || 'bi-journal-text'} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}</span>${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}${activity.done ? badge('Done', 'success', 'bi-check2') : badge('Open', 'warning', 'bi-hourglass')}${activity.source === 'inbound_email' ? badge('Inbound email', 'info', 'bi-envelope-arrow-down') : ''}</div><div class="fw-semibold">${escapeHtml(activity.subject)}</div>${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body" style="white-space:pre-wrap">${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}</div>`,
          },
          {
            field: 'leadId', title: 'Linked to', sortable: false,
            formatter: (value, activity) => {
              const linked = [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(activity.leadLabel || 'Lead')}</a>` : '', activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(activity.opportunityLabel || 'Opportunity')}</a>` : ''].filter(Boolean).join('<br>');
              return linked || '<span class="text-body-secondary">—</span>';
            },
          },
          {
            field: 'createdAt', title: 'When', sortable: true,
            formatter: (value, activity) => `<div class="small">${safeDate(activity.createdAt, true)}${activity.dueAt ? `<div>Due ${safeDate(activity.dueAt)}</div>` : ''}${activity.completedAt ? `<div>Completed ${safeDate(activity.completedAt, true)}</div>` : ''}</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right', width: 96,
            formatter: (value, activity) => `<div class="d-flex justify-content-end gap-1">${!activity.done ? `<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-complete-activity="${escapeHtml(activity.id)}" title="Mark complete"><i class="bi bi-check2" aria-hidden="true"></i></button>` : ''}${store.can('app:sale_sail:manage') ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-activity="${escapeHtml(activity.id)}" title="Delete activity"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}</div>`,
          },
        ],
      });
    }
    bindActivityButtons(shell, draw);
    shell.actionsEl.querySelector('[data-sale-sail-log-activity]')?.addEventListener('click', () => openActivityModal({ subject: '' }, draw));
  };
  await draw();
}

// --- Cold calling focus queue -----------------------------------------------

function openSaleSailImportModal(onImported, { vcardOnly = false } = {}) {
  const title = vcardOnly ? 'Import contacts from vCard' : 'Import cold-calling contacts';
  const intro = vcardOnly
    ? 'Upload vCard (<code>.vcf</code> / <code>.vcard</code>) contacts. Valid cards create or update Sale Sail leads owned by you and add their companies and contacts.'
    : 'Upload CSV, JSON or vCard (<code>.vcf</code>) contacts. Valid rows become Sale Sail leads owned by you and enter your cold-calling queue. Existing non-converted leads with the same email are updated instead of duplicated.';
  const accept = vcardOnly ? '.vcf,.vcard,text/vcard' : '.csv,.json,.vcf,.vcard,text/csv,application/json,text/vcard';
  const details = vcardOnly ? '' : `<details class="small text-body-secondary">
        <summary class="fw-semibold">Supported CSV / JSON fields</summary>
        <p class="mt-2 mb-1"><code>Company, Contact, Email, Phone, Title, Website, Industry, City, Country, Interest, Notes, Next step, Source, Rating, Status, Currency, Estimated value, Owner email, Callback at</code>. JSON accepts an array, <code>{ "leads": [...] }</code> or objects with nested <code>company</code>, <code>contact</code> and <code>lead</code> blocks. vCard maps <code>FN</code>/<code>N</code>, <code>ORG</code>, <code>TITLE</code>, <code>TEL</code>, <code>EMAIL</code>, <code>URL</code>, <code>ADR</code>, <code>NOTE</code> and <code>CATEGORIES</code>.</p>
      </details>`;
  const submitLabel = vcardOnly ? '<i class="bi bi-upload me-1" aria-hidden="true"></i>Import vCard' : '<i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts';
  const controller = openModal({
    title,
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-import>
      <p class="small text-body-secondary">${intro}</p>
      <div class="mb-3">
        <label class="form-label fw-semibold" for="sale-sail-import-file">${vcardOnly ? 'vCard file' : 'Contacts file'}</label>
        <input class="form-control" id="sale-sail-import-file" type="file" accept="${accept}" data-sale-sail-import-file>
        <div class="form-text">Maximum 5 MB / 5000 rows.${vcardOnly ? ' Supports folded lines and QUOTED-PRINTABLE values.' : ' CSV supports comma, semicolon or tab separation.'}</div>
      </div>
      ${details}
      ${vcardOnly ? '<p class="small text-body-secondary mb-0">vCard maps <code>FN</code>/<code>N</code>, <code>ORG</code>, <code>TITLE</code>, <code>TEL</code>, <code>EMAIL</code>, <code>URL</code>, <code>ADR</code>, <code>NOTE</code> and <code>CATEGORIES</code>.</p>' : ''}
      <div class="mt-3 d-none" data-sale-sail-import-result></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      <button type="button" class="btn btn-primary" data-sale-sail-import-submit>${submitLabel}</button>`,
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
      if (!result.skipped) window.setTimeout(() => { if (controller.el?.isConnected) controller.hide(); }, 700);
    } catch (error) {
      showResult(escapeHtml(errorMessage(error)), 'danger');
    } finally {
      submitBtn.disabled = false;
      submitBtn.innerHTML = submitLabel;
    }
  });
  controller.show();
}

async function renderColdCalling(shell) {
  let queue = null;
  let index = 0;
  let waitTimer = null;
  let searchQuery = '';
  let overrideLead = null;
  let outcomeBusy = false;
  let contactSearchIndex = [];
  let campaigns = [];
  let campaignsLoaded = false;
  let campaignFilter = '';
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
  const scrollToTop = () => {
    try {
      window.scrollTo(0, 0);
    } catch {
      // Non-browser DOM test environments may not implement scrolling.
    }
  };
  const captureDraft = (leadId) => {
    const card = shell.contentEl.querySelector('[data-sale-sail-cold-calling]');
    if (!card) return;
    drafts.set(leadId, {
      interest: card.querySelector('[data-sale-sail-cold-interest]')?.value ?? '',
      notes: card.querySelector('[data-sale-sail-cold-notes]')?.value ?? '',
      nextStep: card.querySelector('[data-sale-sail-cold-next-step]')?.value ?? '',
      nextActionType: card.querySelector('[data-sale-sail-cold-next-action-type]')?.value ?? 'call',
      nextActionAt: card.querySelector('[data-sale-sail-cold-next-action-at]')?.value ?? '',
      rating: card.querySelector('[data-sale-sail-cold-rating]')?.value ?? 'warm',
    });
  };
  const load = async (preferredIndex = null) => {
    queue = await dataSource.getSaleSailColdCallingQueue();
    contactSearchIndex = Array.isArray(queue.contacts) ? queue.contacts : [];
    if (!campaignsLoaded) {
      campaignsLoaded = true;
      try {
        const campaignData = await dataSource.listSaleSailCampaigns?.();
        campaigns = Array.isArray(campaignData?.items) ? campaignData.items : [];
      } catch {
        campaigns = [];
      }
    }
    const count = (queue.items || []).length;
    index = preferredIndex !== null ? preferredIndex : Math.min(index, Math.max(0, count - 1));
    index = Math.max(0, Math.min(index, Math.max(0, count - 1)));
    draw();
    scheduleWaitRefresh();
  };
  const applyOutcome = async (outcome, callbackAt = '') => {
    if (outcomeBusy) return;
    const lead = overrideLead || queue?.items?.[index];
    if (!lead) return;
    captureDraft(lead.id);
    const draft = drafts.get(lead.id) || { interest: lead.interest || '', notes: lead.notes || '', nextStep: lead.nextStep || '', nextActionType: lead.nextActionType || 'call', nextActionAt: toInputDateTime(lead.nextActionAt), rating: lead.rating || 'warm' };
    if (outcome === 'callback' && !callbackAt) {
      showError(new Error('Choose or click a callback time first.'), 'Callback time needed');
      return;
    }
    const wasOverride = Boolean(overrideLead);
    const payload = { outcome, ...draft };
    payload.nextActionAt = draft.nextActionAt ? localInputToIso(draft.nextActionAt) : '';
    if (outcome === 'callback') payload.callbackAt = callbackAt;
    outcomeBusy = true;
    try {
      const result = await dataSource.postSaleSailColdCallingOutcome(lead.id, payload);
      drafts.delete(lead.id);
      overrideLead = null;
      const messages = {
        called: 'Call logged. Moving to the next contact.',
        no_answer: 'No answer logged. Moving to the next contact.',
        callback: 'Callback queued. It will reappear in your queue at the scheduled time.',
        not_interested: 'Lead marked not interested. Moving to the next contact.',
      };
      toast(messages[outcome] || 'Call outcome saved.', { type: 'success', title: 'Cold calling' });
      if (result?.queue) {
        queue = result.queue;
        contactSearchIndex = Array.isArray(queue.contacts) ? queue.contacts : contactSearchIndex;
        const count = (queue.items || []).length;
        index = wasOverride ? 0 : Math.max(0, Math.min(index, Math.max(0, count - 1)));
        draw();
        scrollToTop();
        scheduleWaitRefresh();
      } else {
        await load(wasOverride ? 0 : null);
        scrollToTop();
      }
    } catch (error) {
      showError(error, 'Call not saved');
    } finally {
      outcomeBusy = false;
    }
  };

  const searchBarHtml = () => `<div class="tt-card mb-3" data-sale-sail-cold-search-card>
    <div class="tt-card-body py-2">
      <form class="d-flex flex-wrap align-items-center gap-2" data-sale-sail-cold-search role="search" onsubmit="return false">
        <label class="visually-hidden" for="sale-sail-cold-search">Search my contacts by phone digits, last name, company or email</label>
        <div class="input-group flex-nowrap">
          <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
          <input class="form-control" id="sale-sail-cold-search" type="search" name="q" autocomplete="off" spellcheck="false"
            placeholder="Incoming call? Search last 4 digits, last name, company or email"
            value="${escapeHtml(searchQuery)}" data-sale-sail-cold-search-input>
          <button type="button" class="btn btn-outline-secondary" data-sale-sail-cold-search-clear title="Clear search" aria-label="Clear search"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <label class="visually-hidden" for="sale-sail-cold-campaign">Campaign</label>
        <select class="form-select form-select-sm" id="sale-sail-cold-campaign" style="max-width:240px" data-sale-sail-cold-campaign>
          <option value="">All campaigns</option>
          ${campaigns.map((c) => `<option value="${escapeHtml(c.id)}" ${campaignFilter === c.id ? 'selected' : ''}>${escapeHtml(c.name)}${c.product ? ` · ${escapeHtml(c.product)}` : ''}</option>`).join('')}
        </select>
        <span class="small text-body-secondary d-none d-xl-inline">Press <kbd>/</kbd></span>
      </form>
      <div class="mt-2 d-none" data-sale-sail-cold-search-results></div>
    </div>
  </div>`;

  const performSearch = () => {
    const resultsEl = shell.contentEl.querySelector('[data-sale-sail-cold-search-results]');
    if (!resultsEl) return;
    const q = searchQuery.trim();
    if (q === '') {
      resultsEl.className = 'mt-2 d-none';
      resultsEl.innerHTML = '';
      return;
    }
    const terms = q.toLowerCase().split(/\s+/).filter(Boolean);
    const matches = contactSearchIndex.filter((contact) => !campaignFilter || contact.campaignId === campaignFilter).filter((contact) => {
      const haystack = `${contact.contactName || ''} ${contact.companyName || ''} ${contact.email || ''} ${contact.jobTitle || ''}`.toLowerCase();
      const digits = String(contact.phone || '').replace(/\D+/g, '');
      return terms.every((term) => {
        if (/^[\d\s()+\-]+$/.test(term)) {
          const digitsTerm = term.replace(/\D+/g, '');
          return digitsTerm !== '' && digits.includes(digitsTerm);
        }
        return haystack.includes(term);
      });
    }).slice(0, 12);
    resultsEl.className = 'mt-2';
    if (!matches.length) {
      resultsEl.innerHTML = '<div class="small text-body-secondary" data-sale-sail-cold-search-empty>No matching contacts in your queue.</div>';
      return;
    }
    resultsEl.innerHTML = `<div class="list-group list-group-flush border rounded" data-sale-sail-cold-search-results-list>${matches.map((contact) => {
      const currentId = overrideLead?.id || queue?.items?.[index]?.id || '';
      const stateBits = [];
      if (contact.id === currentId) stateBits.push('current');
      if (contact.doNotCall) stateBits.push('do not call');
      if (contact.callbackDue) stateBits.push('callback due');
      else if (contact.callbackAt) stateBits.push(`callback ${formatDateTime(contact.callbackAt, browserTimeZone())}`);
      if (contact.nextActionOverdue) stateBits.push('next action overdue');
      else if (contact.stale) stateBits.push(`stale ${contact.staleDays}d`);
      if (!contact.callbackAt && !contact.lastContactAt) stateBits.push('first call');
      return `<button type="button" class="list-group-item list-group-item-action py-2${contact.id === currentId ? ' active' : ''}" data-sale-sail-cold-search-select="${escapeHtml(contact.id)}">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="min-w-0"><strong>${escapeHtml(contact.contactName || 'Contact')}</strong>${contact.companyName ? ` · ${escapeHtml(contact.companyName)}` : ''}${contact.jobTitle ? ` <span class="text-body-secondary small">${escapeHtml(contact.jobTitle)}</span>` : ''}</span>
          <span class="small${contact.id === currentId ? ' text-white-50' : ' text-body-secondary'}">${escapeHtml(contact.phone || contact.email || '')}${stateBits.length ? ` · ${escapeHtml(stateBits.join(' · '))}` : ''}</span>
        </div>
      </button>`;
    }).join('')}</div>`;
    resultsEl.querySelectorAll('[data-sale-sail-cold-search-select]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-cold-search-select');
      if (id) void focusContact(id);
    }));
  };

  const focusContact = async (id, focusReschedule = false) => {
    if (!id) return;
    const items = Array.isArray(queue?.items) ? queue.items : [];
    const queueIndex = items.findIndex((item) => item.id === id);
    searchQuery = '';
    const focusCallback = () => {
      if (!focusReschedule) return;
      const input = shell.contentEl.querySelector('[data-sale-sail-cold-callback-at]');
      if (input) input.focus();
    };
    if (queueIndex >= 0) {
      overrideLead = null;
      index = queueIndex;
      draw();
      focusCallback();
      return;
    }
    try {
      const lead = await dataSource.getSaleSailColdCallingLead(id);
      overrideLead = lead;
      draw();
      focusCallback();
    } catch (error) {
      showError(error, 'Contact not found');
    }
  };

  const upcomingItems = () => {
    const nowMs = Date.parse(queue?.serverNow || new Date(store.nowMs ? store.nowMs() : Date.now()).toISOString());
    const endMs = nowMs + 7 * 86400000;
    const items = [];
    for (const contact of contactSearchIndex) {
      if (!contact || !contact.id) continue;
      if (campaignFilter && contact.campaignId !== campaignFilter) continue;
      const add = (kind, at) => {
        const time = Date.parse(at || '');
        if (Number.isFinite(time) && time >= nowMs && time <= endMs) items.push({ contact, kind, at });
      };
      if (contact.callbackAt) add('callback', contact.callbackAt);
      if (contact.nextActionAt && contact.nextActionAt !== contact.callbackAt) add('next_action', contact.nextActionAt);
    }
    return items.sort((a, b) => String(a.at).localeCompare(String(b.at)));
  };

  const upcomingCardHtml = () => {
    const items = upcomingItems();
    if (!items.length) return '';
    return `<div class="tt-card mb-3" data-sale-sail-cold-upcoming>
      <div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <h2 class="tt-card-title mb-0"><i class="bi bi-calendar-week me-1" aria-hidden="true"></i>Next 7 days</h2>
          <a class="small" href="#/sale-sail/follow-ups">Full follow-up calendar</a>
        </div>
        <div class="list-group list-group-flush" data-sale-sail-cold-upcoming-list>
          ${items.map((item) => {
            const kindLabel = item.kind === 'callback' ? 'Callback' : actionTypeLabel(item.contact.nextActionType || 'call');
            return `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2" data-sale-sail-cold-upcoming-item="${escapeHtml(item.contact.id)}">
              <div class="min-w-0">
                <strong>${escapeHtml(item.contact.companyName || 'Company')}</strong> · ${escapeHtml(item.contact.contactName || 'Contact')}
                <div class="small text-body-secondary">${escapeHtml(kindLabel)} · ${safeDate(item.at, true)}${item.contact.doNotCall ? ' · do not call' : ''}</div>
              </div>
              <button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-cold-open-contact="${escapeHtml(item.contact.id)}" data-sale-sail-cold-reschedule="${escapeHtml(item.contact.id)}"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Open / reschedule</button>
            </div>`;
          }).join('')}
        </div>
      </div>
    </div>`;
  };

  const bindUpcoming = () => {
    shell.contentEl.querySelectorAll('[data-sale-sail-cold-open-contact]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-cold-open-contact');
      if (id) void focusContact(id, true);
    }));
  };

  const bindSearchBar = () => {
    const input = shell.contentEl.querySelector('[data-sale-sail-cold-search-input]');
    const clearBtn = shell.contentEl.querySelector('[data-sale-sail-cold-search-clear]');
    input?.addEventListener('input', () => {
      searchQuery = input.value;
      performSearch();
    });
    input?.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
        const first = shell.contentEl.querySelector('[data-sale-sail-cold-search-select]');
        if (first) first.click();
      } else if (event.key === 'Escape') {
        event.preventDefault();
        input.value = '';
        searchQuery = '';
        performSearch();
      }
    });
    clearBtn?.addEventListener('click', () => {
      if (input) {
        input.value = '';
        searchQuery = '';
        performSearch();
        input.focus();
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-campaign]')?.addEventListener('change', (event) => {
      campaignFilter = event.target.value || '';
      index = 0;
      draw();
    });
    performSearch();
  };

  const loadSampleColdCalls = async () => {
    const ok = await confirmDialog({
      title: 'Load test cold-call table',
      message: 'Add 5 sample test contacts to your cold-calling queue?',
      confirmLabel: 'Load test calls',
    });
    if (!ok) return;
    try {
      for (const sample of SAMPLE_COLD_CALL_TABLE) {
        const payload = { ...sample, ownerId: 'me', source: 'outbound_call', status: 'new', rating: 'warm', currency: 'EUR', estimatedValue: 12000 };
        if (campaignFilter) payload.campaignId = campaignFilter;
        await dataSource.createSaleSailLead(payload);
      }
      toast('Sample cold-call test table loaded into your queue.', { type: 'success', title: 'Cold calling' });
      await load(0);
    } catch (error) {
      showError(error, 'Test cold-call table not loaded');
    }
  };

  const draw = () => {
    const allItems = Array.isArray(queue?.items) ? queue.items : [];
    const items = campaignFilter ? allItems.filter((item) => item.campaignId === campaignFilter) : allItems;
    if (index > Math.max(0, items.length - 1)) index = Math.max(0, items.length - 1);
    const lead = overrideLead || items[index] || null;
    const isOverride = Boolean(overrideLead);
    const total = items.length;
    const headerActions = `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Refresh</button>
      ${canManage ? '<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-cold-sample title="Add 5 sample test contacts to your cold-calling queue"><i class="bi bi-table me-1" aria-hidden="true"></i>Test calls</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-cold-import><i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts</button>' : ''}`;
    shell.setHeader({
      title: 'Cold calling',
      subtitle: 'One contact at a time: call, capture interest, schedule callbacks and keep moving.',
      actionsHtml: headerActions,
    });

    if (!lead) {
      if (campaignFilter && allItems.length > 0) {
        const selectedCampaign = campaigns.find((c) => c.id === campaignFilter);
        shell.contentEl.innerHTML = searchBarHtml() + `<div class="tt-card" data-sale-sail-cold-empty data-sale-sail-cold-campaign-empty>
          <div class="tt-card-body text-center py-5">
            <i class="bi bi-megaphone display-5 text-primary" aria-hidden="true"></i>
            <h2 class="h4 mt-3 mb-2">No due contacts in ${escapeHtml(selectedCampaign?.name || 'this campaign')}</h2>
            <p class="text-body-secondary mb-3">Switch the campaign dropdown to see other due contacts.</p>
          </div>
        </div>` + upcomingCardHtml();
        bindSearchBar();
        bindUpcoming();
        shell.actionsEl.querySelector('[data-sale-sail-cold-refresh]')?.addEventListener('click', () => load());
        shell.contentEl.querySelectorAll('[data-sale-sail-cold-import]').forEach((btn) => btn.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); })));
        shell.actionsEl.querySelector('[data-sale-sail-cold-import]')?.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); }));
        shell.actionsEl.querySelector('[data-sale-sail-cold-sample]')?.addEventListener('click', () => void loadSampleColdCalls());
        return;
      }
      const waitUntil = queue?.waitUntil || null;
      const waitLabel = waitUntil ? safeDate(waitUntil, true) : '';
      if (waitUntil) {
        shell.contentEl.innerHTML = searchBarHtml() + `<div class="tt-card" data-sale-sail-cold-empty data-sale-sail-cold-wait="${escapeHtml(waitUntil)}">
          <div class="tt-card-body text-center py-5">
            <i class="bi bi-clock-history display-5 text-warning" aria-hidden="true"></i>
            <h2 class="h4 mt-3 mb-2">You are out of contacts to call right now</h2>
            <p class="text-body-secondary mb-1">Wait until <strong data-sale-sail-cold-wait-time>${escapeHtml(waitLabel)}</strong> — your next scheduled callback is due then and will reappear in your queue.</p>
            <p class="small text-body-secondary mb-3">${escapeHtml(String(queue?.scheduledCount ?? 0))} callback${Number(queue?.scheduledCount) === 1 ? '' : 's'} scheduled · ${escapeHtml(String(queue?.completedCount ?? 0))} contacted with no callback scheduled. Imminent callbacks refresh automatically; use Refresh after the listed time.</p>
          </div>
        </div>` + upcomingCardHtml();
      } else {
        shell.contentEl.innerHTML = searchBarHtml() + `<div class="tt-card" data-sale-sail-cold-empty>
          <div class="tt-card-body text-center py-5">
            <i class="bi bi-telephone-outbound display-5 text-primary" aria-hidden="true"></i>
            <h2 class="h4 mt-3 mb-2">No contacts to call</h2>
            <p class="text-body-secondary mb-3">${canManage ? 'Import CSV, JSON or vCard contacts to prepare your queue. Imported leads are assigned to you automatically.' : 'No due contacts are assigned to you.'}</p>
            ${canManage ? '<button type="button" class="btn btn-primary" data-sale-sail-cold-import><i class="bi bi-upload me-1" aria-hidden="true"></i>Import contacts</button>' : ''}
          </div>
        </div>` + upcomingCardHtml();
      }
      bindSearchBar();
      bindUpcoming();
      shell.actionsEl.querySelector('[data-sale-sail-cold-refresh]')?.addEventListener('click', () => load());
      shell.contentEl.querySelectorAll('[data-sale-sail-cold-import]').forEach((btn) => btn.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); })));
      shell.actionsEl.querySelector('[data-sale-sail-cold-import]')?.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); }));
      shell.actionsEl.querySelector('[data-sale-sail-cold-sample]')?.addEventListener('click', () => void loadSampleColdCalls());
      return;
    }

    const draft = drafts.get(lead.id) || {
      interest: lead.interest || '',
      notes: lead.notes || '',
      nextStep: lead.nextStep || '',
      nextActionType: lead.nextActionType || 'call',
      nextActionAt: toInputDateTime(lead.nextActionAt),
      rating: lead.rating || 'warm',
    };
    const phone = lead.contact?.phone || lead.phone || '';
    const email = lead.contact?.email || lead.email || '';
    const company = lead.company || null;
    const contact = lead.contact || null;
    const latestActivities = (Array.isArray(lead.activities) ? lead.activities : []).slice(0, 5).map((a) => `<div class="small py-1 border-bottom"><strong>${escapeHtml(titleCase(a.type))}</strong> · ${escapeHtml(a.subject || '')} <span class="text-body-secondary">${safeDate(a.createdAt, true)}</span></div>`).join('');
    const nextActionSummary = lead.nextActionAt
      ? `${actionTypeLabel(lead.nextActionType || 'call')} · ${formatDateTime(lead.nextActionAt, browserTimeZone())}`
      : (lead.nextActionType ? actionTypeLabel(lead.nextActionType) : 'Not scheduled');
    const blocked = Boolean(lead.doNotCall);
    const scriptCampaign = lead.campaign || (campaignFilter ? campaigns.find((c) => c.id === campaignFilter) : null) || null;
    const callScript = callScriptHtml(lead, scriptCampaign, lead.callScript || [], canManage);
    const clockHint = localClockHint();
    shell.contentEl.innerHTML = searchBarHtml() + `<div data-sale-sail-cold-calling data-sale-sail-cold-lead="${escapeHtml(lead.id)}">
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div class="d-flex flex-wrap align-items-center gap-2">
            ${isOverride
              ? '<span class="badge text-bg-info" data-sale-sail-cold-override><i class="bi bi-search me-1" aria-hidden="true"></i>From search</span>'
              : `<span class="badge text-bg-light" data-sale-sail-cold-position>Contact ${escapeHtml(String(index + 1))} of ${escapeHtml(String(total))} due</span>`}
            ${lead.callbackDue ? badge('Callback due', 'warning', 'bi-clock') : (lead.lastContactAt ? badge('Contacted', 'secondary', 'bi-clock-history') : badge('First call', 'info', 'bi-telephone'))}
            ${Number(queue?.scheduledCount ?? 0) > 0 ? badge(`${escapeHtml(String(queue.scheduledCount))} scheduled later`, 'secondary', 'bi-calendar-event') : ''}
          </div>
          <div class="d-flex flex-wrap gap-2">
            ${isOverride && total > 0 ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-back><i class="bi bi-arrow-return-left me-1" aria-hidden="true"></i>Back to queue</button>' : ''}
            <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-prev ${(isOverride || index <= 0) ? 'disabled' : ''}><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Previous</button>
            <button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-cold-next ${(isOverride || index >= total - 1) ? 'disabled' : ''}>Next<i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button>
          </div>
        </div>
      </div></div>
      <div class="tt-card mb-3" data-sale-sail-cold-card="${escapeHtml(lead.id)}">
            <div class="tt-card-body">
              <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <div>
                  <h2 class="h4 mb-1">${escapeHtml(lead.contactName || contact?.name || 'Contact')}</h2>
                  <div class="text-body-secondary">${escapeHtml(lead.jobTitle || contact?.jobTitle || 'Role not set')} · <strong>${escapeHtml(lead.companyName || company?.name || 'Company')}</strong></div>
                </div>
                <div class="d-flex flex-wrap gap-1">${badge(titleCase(lead.status), LEAD_STATUS_TONES[lead.status] || 'secondary')} ${badge(titleCase(lead.rating), LEAD_RATING_TONES[lead.rating] || 'secondary')}${lead.campaign ? badge(lead.campaign.name, 'primary', 'bi-megaphone') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(`${lead.callAttempts} attempt${Number(lead.callAttempts) === 1 ? '' : 's'}`, 'light', 'bi-telephone') : ''}</div>
              </div>
              ${blocked ? '<div class="alert alert-danger py-2 mb-2" role="alert" data-sale-sail-cold-dnc><strong>Do not call.</strong> This lead is flagged do not call and cannot be called from the queue. <a href="#/sale-sail/leads/' + encodeURIComponent(lead.id) + '">Open lead to remove the flag</a>.</div>' : ''}
              <div class="row g-3 small">
                <div class="col-md-6">
                  <div class="row g-2 mb-2">
                    <div class="col-12"><div class="small text-body-secondary">Phone <span class="text-body-tertiary">(click to dial / CTI)</span></div>${phone ? telLink(phone, 'fs-5 fw-semibold text-decoration-none') : '<span class="text-body-secondary">No phone</span>'}</div>
                    <div class="col-12"><div class="small text-body-secondary">Email</div>${email ? `<a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(email)}">${escapeHtml(email)}</a>` : '<span class="text-body-secondary">No email</span>'}</div>
                  </div>
                  <div><span class="text-body-secondary">Industry:</span> ${escapeHtml(company?.industry || lead.companyIndustry || '—')}</div>
                  <div><span class="text-body-secondary">Location:</span> ${escapeHtml([company?.city || lead.companyCity, company?.country || lead.companyCountry].filter(Boolean).join(', ') || '—')}</div>
                  <div><span class="text-body-secondary">Website:</span> ${(company?.website || lead.companyWebsite) ? `<a href="${escapeHtml(company?.website || lead.companyWebsite)}" target="_blank" rel="noopener noreferrer">${escapeHtml(company?.website || lead.companyWebsite)}</a>` : '—'}</div>
                  <div><span class="text-body-secondary">Company phone:</span> ${company?.phone ? telLink(company.phone) : '—'}</div>
                  <div><span class="text-body-secondary">Source:</span> ${escapeHtml(sourceLabel(lead.source))} · <span class="text-body-secondary">Value:</span> ${money(lead.estimatedValue, lead.currency)}</div>
                  <div class="mt-2"><label class="form-label small mb-1" for="sale-sail-cold-lead-campaign">Campaign / call script</label><select class="form-select form-select-sm" id="sale-sail-cold-lead-campaign" data-sale-sail-cold-lead-campaign ${canManage ? '' : 'disabled'}><option value="">No campaign</option>${campaigns.map((c) => `<option value="${escapeHtml(c.id)}" ${(lead.campaignId || lead.campaign?.id || '') === c.id ? 'selected' : ''}>${escapeHtml(c.name)}${c.product ? ` · ${escapeHtml(c.product)}` : ''}</option>`).join('')}</select></div>
                  ${(company?.description || lead.companyDescription || lead.companyNotes) ? `<div class="mt-2"><span class="text-body-secondary">Company notes:</span> ${escapeHtml(lead.companyNotes || company?.description || lead.companyDescription)}</div>` : ''}
                </div>
                <div class="col-md-6">
                  <div class="d-grid gap-2">
                    <div><span class="text-body-secondary">Best time to call:</span> ${escapeHtml(lead.bestCallTime || 'Not set')} <span class="text-body-tertiary">· now ${escapeHtml(clockHint)}</span></div>
                    <div><span class="text-body-secondary">Current solution / incumbent:</span> ${escapeHtml(lead.currentSolution || lead.companyDescription || '—')}</div>
                    <div><span class="text-body-secondary">Stakeholders:</span> ${escapeHtml(lead.stakeholders || '—')}</div>
                    <div><span class="text-body-secondary">Interest:</span> ${lead.interest ? `<strong>${escapeHtml(lead.interest)}</strong>` : '<span class="text-body-secondary">—</span>'}</div>
                    <div><span class="text-body-secondary">Contact notes:</span> ${escapeHtml(lead.contactNotes || lead.contactRecordNotes || '—')}</div>
                    <div><span class="text-body-secondary">Notes:</span> ${escapeHtml(lead.notes || '—')}</div>
                    <div><span class="text-body-secondary">Next action:</span> ${escapeHtml(nextActionSummary)}</div>
                    ${lead.nextStep ? `<div><span class="text-body-secondary">Next step:</span> ${escapeHtml(lead.nextStep)}</div>` : ''}
                    ${lead.lastContactAt ? `<div><span class="text-body-secondary">Last contact:</span> ${escapeHtml(formatDateTime(lead.lastContactAt, browserTimeZone()))}</div>` : ''}
                    ${lead.callbackAt ? `<div><span class="text-body-secondary">Callback:</span> ${escapeHtml(formatDateTime(lead.callbackAt, browserTimeZone()))}</div>` : ''}
                  </div>
                </div>
              </div>
              ${latestActivities ? `<div class="mt-3"><div class="small text-uppercase text-body-secondary mb-1">Recent activity</div>${latestActivities}</div>` : ''}
            </div>
      </div>
      <div class="tt-card mb-3" data-sale-sail-cold-outcome>
            <div class="tt-card-body">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <h2 class="tt-card-title mb-0"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Call outcome</h2>
                <div class="d-flex flex-wrap gap-2">
                  <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-suggest-next-action ${canManage && !blocked ? '' : 'disabled'}><i class="bi bi-magic me-1" aria-hidden="true"></i>Suggest next action</button>
                  <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-edit-contact ${canManage ? '' : 'disabled'}><i class="bi bi-person-gear me-1" aria-hidden="true"></i>Edit contact</button>
                  <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-templates><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Templates</button>
                </div>
              </div>
              <div class="mb-3">
                <label class="form-label small" for="sale-sail-cold-interest">Interest / needs</label>
                <textarea class="form-control" id="sale-sail-cold-interest" rows="2" data-sale-sail-cold-interest ${canManage ? '' : 'disabled'} maxlength="1000">${escapeHtml(draft.interest)}</textarea>
              </div>
              <div class="row g-3 align-items-stretch">
                <div class="col-lg-7 d-flex flex-column">
                  <label class="form-label small mb-1" for="sale-sail-cold-notes">Call notes</label>
                  <textarea class="form-control flex-grow-1" id="sale-sail-cold-notes" rows="12" style="min-height:320px" data-sale-sail-cold-notes ${canManage ? '' : 'disabled'} maxlength="5000">${escapeHtml(draft.notes)}</textarea>
                </div>
                <div class="col-lg-5 d-flex flex-column">
                  <div class="row g-2 mb-2">
                    <div class="col-8"><label class="form-label small mb-1" for="sale-sail-cold-next-step">Next step</label><input class="form-control" id="sale-sail-cold-next-step" data-sale-sail-cold-next-step value="${escapeHtml(draft.nextStep)}" maxlength="300" ${canManage ? '' : 'disabled'}></div>
                    <div class="col-4"><label class="form-label small mb-1" for="sale-sail-cold-rating">Rating</label><select class="form-select" id="sale-sail-cold-rating" data-sale-sail-cold-rating ${canManage ? '' : 'disabled'}>${['hot', 'warm', 'cold'].map((r) => `<option value="${r}" ${draft.rating === r ? 'selected' : ''}>${titleCase(r)}</option>`).join('')}</select></div>
                  </div>
                  <div class="row g-2 mb-3">
                    <div class="col-6"><label class="form-label small mb-1" for="sale-sail-cold-next-action-type">Next action</label><select class="form-select" id="sale-sail-cold-next-action-type" data-sale-sail-cold-next-action-type ${canManage ? '' : 'disabled'}>${ACTION_TYPES.map(([value, label]) => `<option value="${value}" ${(draft.nextActionType || 'call') === value ? 'selected' : ''}>${escapeHtml(label)}</option>`).join('')}</select></div>
                    <div class="col-6"><label class="form-label small mb-1" for="sale-sail-cold-next-action-at">Next action time</label><input type="datetime-local" class="form-control" id="sale-sail-cold-next-action-at" data-sale-sail-cold-next-action-at value="${escapeHtml(toInputDateTime(draft.nextActionAt))}" ${canManage ? '' : 'disabled'}></div>
                  </div>
                  <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary btn-sm" data-sale-sail-cold-called ${canManage && !blocked ? '' : 'disabled'}><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Log call &amp; next</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-cold-no-answer ${canManage && !blocked ? '' : 'disabled'}>No answer &amp; next</button>
                    <button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-cold-disqualify ${canManage && !blocked ? '' : 'disabled'}>Not interested</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-cold-refer ${canManage ? '' : 'disabled'}><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Referred to someone else</button>
                  </div>
                  <hr class="my-3">
                  <div data-sale-sail-cold-deferred>
                    <label class="form-label small mb-1" for="sale-sail-cold-callback-at">Callback time</label>
                    <input type="datetime-local" class="form-control form-control-sm" id="sale-sail-cold-callback-at" data-sale-sail-cold-callback-at ${canManage && !blocked ? '' : 'disabled'}>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                      <button type="button" class="btn btn-warning btn-sm" data-sale-sail-cold-callback-submit ${canManage && !blocked ? '' : 'disabled'}><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Schedule callback &amp; next</button>
                      <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="60" ${canManage && !blocked ? '' : 'disabled'}>+1 hour</button>
                      <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="240" ${canManage && !blocked ? '' : 'disabled'}>+4 hours</button>
                      <button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-preset="1440" ${canManage && !blocked ? '' : 'disabled'}>+1 day</button>
                      ${lead.bestCallTime ? `<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-callback-best-time="${escapeHtml(bestTimeNextDayIso(lead.bestCallTime))}" title="Schedule callback for tomorrow at ${escapeHtml(lead.bestCallTime)}" ${canManage && !blocked ? '' : 'disabled'}>+1 day best time</button>` : ''}
                    </div>
                  </div>
                </div>
              </div>
            </div>
      </div>
      ${callScript}
      <div data-sale-sail-cold-upcoming-slot></div>
    </div>`.replace('<div data-sale-sail-cold-upcoming-slot></div>', upcomingCardHtml());

    bindSearchBar();
    bindUpcoming();
    shell.actionsEl.querySelector('[data-sale-sail-cold-refresh]')?.addEventListener('click', () => load());
    shell.actionsEl.querySelector('[data-sale-sail-cold-import]')?.addEventListener('click', () => openSaleSailImportModal(async () => { await load(0); }));
    shell.actionsEl.querySelector('[data-sale-sail-cold-sample]')?.addEventListener('click', () => void loadSampleColdCalls());
    shell.contentEl.querySelector('[data-sale-sail-cold-back]')?.addEventListener('click', () => {
      overrideLead = null;
      draw();
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-prev]')?.addEventListener('click', () => {
      if (isOverride) return;
      captureDraft(lead.id);
      if (index > 0) {
        index--;
        draw();
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-next]')?.addEventListener('click', () => {
      if (isOverride) return;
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
    shell.contentEl.querySelector('[data-sale-sail-callback-best-time]')?.addEventListener('click', (event) => {
      applyOutcome('callback', event.currentTarget.getAttribute('data-sale-sail-callback-best-time') || '');
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-suggest-next-action]')?.addEventListener('click', () => {
      const suggestion = suggestNextAction('called');
      const typeEl = shell.contentEl.querySelector('[data-sale-sail-cold-next-action-type]');
      const atEl = shell.contentEl.querySelector('[data-sale-sail-cold-next-action-at]');
      if (typeEl) typeEl.value = suggestion.type;
      if (atEl) atEl.value = suggestion.at;
      toast('Suggested follow-up for tomorrow 09:00 local time.', { type: 'info', title: 'Next action' });
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-templates]')?.addEventListener('click', () => openTemplateModal(lead, () => load()));
    shell.contentEl.querySelector('[data-sale-sail-info-package-compose]')?.addEventListener('click', (event) => {
      const button = event.currentTarget;
      void composeSaleSailMailFromLead({
        lead,
        subject: button.getAttribute('data-sale-sail-compose-subject') || '',
        bodyText: button.getAttribute('data-sale-sail-compose-body') || '',
        opportunityId: lead.opportunities?.[0]?.id || '',
        onSent: () => load(index),
      });
    });
    shell.contentEl.querySelector('[data-sale-sail-edit-script]')?.addEventListener('click', () => openCallScriptEditor(lead, async (saved) => {
      if (overrideLead) {
        try {
          overrideLead = await dataSource.getSaleSailColdCallingLead(lead.id);
        } catch {
          overrideLead = saved?.id ? saved : { ...lead, callScriptOverride: saved?.callScriptOverride ?? lead.callScriptOverride };
        }
        draw();
      } else {
        await load(index);
      }
    }));
    shell.contentEl.querySelector('[data-sale-sail-cold-edit-contact]')?.addEventListener('click', () => openLeadModal(lead, async (saved) => {
      if (overrideLead) {
        try {
          overrideLead = await dataSource.getSaleSailColdCallingLead(lead.id);
        } catch {
          overrideLead = saved?.id ? saved : overrideLead;
        }
        draw();
      } else {
        await load(index);
      }
    }));
    shell.contentEl.querySelector('[data-sale-sail-cold-refer]')?.addEventListener('click', async () => {
      try {
        const result = await openFormModal({
          title: `Refer ${lead.contactName || 'contact'} to someone else`,
          formName: 'sale_sail_referral',
          submitLabel: 'Create referred lead',
          values: {},
          intro: `<p class="text-body-secondary small mb-3">Creates a new lead for the referred person under <strong>${escapeHtml(lead.companyName || 'this company')}</strong> with the same campaign and notes, and keeps <strong>${escapeHtml(lead.contactName || 'the current contact')}</strong> as the referrer.</p>`,
          onSubmit: async (payload) => dataSource.referSaleSailColdCallingLead(lead.id, payload),
        });
        if (result?.lead) {
          toast('Referred lead created.', { type: 'success', title: 'Cold calling' });
          if (result.queue) {
            queue = result.queue;
            contactSearchIndex = Array.isArray(queue.contacts) ? queue.contacts : contactSearchIndex;
          } else {
            queue = await dataSource.getSaleSailColdCallingQueue();
            contactSearchIndex = Array.isArray(queue.contacts) ? queue.contacts : contactSearchIndex;
          }
          overrideLead = null;
          const newIndex = (queue.items || []).findIndex((item) => item.id === result.lead.id);
          index = newIndex >= 0 ? newIndex : 0;
          draw();
          scheduleWaitRefresh();
        }
      } catch (error) {
        showError(error, 'Referral not created');
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-cold-lead-campaign]')?.addEventListener('change', async (event) => {
      const select = event.currentTarget;
      select.disabled = true;
      try {
        const updated = await dataSource.updateSaleSailLead(lead.id, { campaignId: select.value || '' });
        toast(select.value ? 'Campaign updated for this lead.' : 'Campaign removed from this lead.', { type: 'success', title: 'Cold calling' });
        if (overrideLead) {
          overrideLead = updated && updated.id ? updated : { ...lead, campaignId: select.value || null, campaign: campaigns.find((c) => c.id === select.value) || null };
          draw();
        } else {
          await load(index);
        }
      } catch (error) {
        select.disabled = false;
        showError(error, 'Campaign not updated');
      }
    });
  };

  shell.contentEl.addEventListener('keydown', (event) => {
    const target = event.target;
    const typing = target && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName || '') || target.isContentEditable);
    if (event.key === '/' && !typing) {
      event.preventDefault();
      shell.contentEl.querySelector('[data-sale-sail-cold-search-input]')?.focus();
    }
  });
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
  const canManage = store.can('app:sale_sail:manage');
  shell.setHeader({
    title: 'Tiny Tickets customers',
    subtitle: 'Read-only Tiny Tickets customers, contacts and contracts — start a new lead/deal for an existing customer',
  });
  if (data.available === false && data.reason === 'tiny_tickets_disabled') {
    shell.contentEl.innerHTML = `<div class="alert alert-info" role="status" data-sale-sail-customers-disabled><strong>Tiny Tickets is disabled for this tenant.</strong> Sale Sail runs as a CRM without Tiny Tickets customer views or conversion. Enable the Tiny Tickets app in <a href="#/admin/apps">Administration → Apps &amp; plugins</a> when you want to transfer or convert records into Tiny Tickets customers.</div>`;
    return;
  }
  const organisations = Array.isArray(data.organisations) ? data.organisations : [];
  const contacts = Array.isArray(data.contacts) ? data.contacts : [];
  const contracts = Array.isArray(data.contracts) ? data.contracts : [];
  shell.contentEl.innerHTML = `<div data-sale-sail-customers>
    <div class="alert alert-info d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-shield-check mt-1" aria-hidden="true"></i>
      <div class="small"><strong>Source: Tiny Tickets.</strong> These records are read-only and owned by Tiny Tickets. Use <strong>New lead</strong> on an organisation or contact to open a Sale Sail lead/deal for an existing customer; converting a Won opportunity creates/updates the customer records there.</div>
    </div>
    <div class="row g-3 mb-3">
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.organisations ?? organisations.length))}</div><div class="small text-body-secondary">Organisations</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contacts ?? contacts.length))}</div><div class="small text-body-secondary">Contacts</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contracts ?? contracts.length))}</div><div class="small text-body-secondary">Contracts</div></div></div></div>
    </div>
    <div class="tt-card mb-3"><div class="tt-card-body">
      <h2 class="tt-card-title mb-2"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Customer organisations</h2>
      ${organisations.length ? '<div class="table-responsive"><table id="sale-sail-tt-orgs-table" data-sale-sail-tt-organisations aria-label="Tiny Tickets customer organisations"></table></div>' : '<div class="tt-empty text-center py-4 text-body-secondary">No Tiny Tickets organisations are visible to your role.</div>'}
    </div></div>
    <div class="row g-3">
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>Customer contacts</h2>
        ${contacts.length ? '<div class="table-responsive"><table id="sale-sail-tt-contacts-table" data-sale-sail-tt-contacts aria-label="Tiny Tickets customer contacts"></table></div>' : '<div class="tt-empty text-center py-4 text-body-secondary">No Tiny Tickets contacts are visible to your role.</div>'}
      </div></div></div>
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Customer contracts</h2>
        ${contracts.length ? '<div class="table-responsive"><table id="sale-sail-tt-contracts-table" data-sale-sail-tt-contracts aria-label="Tiny Tickets customer contracts"></table></div>' : '<div class="tt-empty text-center py-4 text-body-secondary">No Tiny Tickets contracts are visible to your role.</div>'}
      </div></div></div>
    </div>
  </div>`;
  if (organisations.length) {
    initDataTable('#sale-sail-tt-orgs-table', {
      data: organisations,
      tableClass: 'tt-table-stack',
      entityLabel: 'customer organisations',
      searchPlaceholder: 'Search customer organisations…',
      pagination: organisations.length > 10,
      columns: [
        { field: 'name', title: 'Organisation', sortable: true, formatter: (value, o) => `<div data-sale-sail-tt-organisation="${escapeHtml(o.id)}"><span class="fw-semibold">${escapeHtml(o.name || '')}</span>${o.code ? ` <span class="tt-mono small text-body-secondary">${escapeHtml(o.code)}</span>` : ''}</div>` },
        { field: 'status', title: 'Status', sortable: true, formatter: (value, o) => escapeHtml(o.status || '') },
        { field: 'accountManagerName', title: 'Account manager', sortable: true, formatter: (value, o) => escapeHtml(o.accountManagerName || o.accountManagerId || '—') },
        { field: 'primaryContactName', title: 'Primary contact', sortable: true, formatter: (value, o) => escapeHtml(o.primaryContactName || '—') },
        ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 120, formatter: (value, o) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-tt-org-lead="${escapeHtml(o.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>` }] : []),
      ],
    });
  }
  if (contacts.length) {
    initDataTable('#sale-sail-tt-contacts-table', {
      data: contacts,
      tableClass: 'tt-table-stack',
      entityLabel: 'customer contacts',
      searchPlaceholder: 'Search customer contacts…',
      pagination: contacts.length > 10,
      columns: [
        { field: 'name', title: 'Name', sortable: true, formatter: (value, c) => `<div data-sale-sail-tt-contact="${escapeHtml(c.id)}"><span class="fw-semibold">${escapeHtml(c.name || '')}</span>${c.jobTitle ? `<div class="small text-body-secondary">${escapeHtml(c.jobTitle)}</div>` : ''}</div>` },
        { field: 'email', title: 'Email', sortable: true, formatter: (value, c) => escapeHtml(c.email || '') },
        { field: 'phone', title: 'Phone', sortable: true, formatter: (value, c) => c.phone ? escapeHtml(c.phone) : '—' },
        { field: 'organisationName', title: 'Organisation', sortable: true, formatter: (value, c) => escapeHtml(c.organisationName || '—') },
        ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 120, formatter: (value, c) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-tt-contact-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New lead</button>` }] : []),
      ],
    });
  }
  if (contracts.length) {
    initDataTable('#sale-sail-tt-contracts-table', {
      data: contracts,
      tableClass: 'tt-table-stack',
      entityLabel: 'customer contracts',
      searchPlaceholder: 'Search customer contracts…',
      pagination: contracts.length > 10,
      columns: [
        { field: 'name', title: 'Contract', sortable: true, formatter: (value, c) => `<div data-sale-sail-tt-contract="${escapeHtml(c.id)}"><span class="fw-semibold">${escapeHtml(c.name || '')}</span> <span class="tt-mono small text-body-secondary">${escapeHtml(c.reference || '')}</span></div>` },
        { field: 'organisationName', title: 'Organisation', sortable: true, formatter: (value, c) => escapeHtml(c.organisationName || '—') },
        { field: 'status', title: 'Status', sortable: true, formatter: (value, c) => badge(titleCase(c.status || 'draft'), c.status === 'active' ? 'success' : (c.status === 'draft' ? 'info' : 'secondary')) },
        { field: 'endDate', title: 'Ends', sortable: true, formatter: (value, c) => safeDate(c.endDate) },
      ],
    });
  }
  const orgById = new Map((data.organisations || []).map((o) => [o.id, o]));
  const contactById = new Map((data.contacts || []).map((c) => [c.id, c]));
  const openFromCustomer = (presets) => openLeadModal(null, async (lead) => {
    if (lead?.id) window.location.hash = `#/sale-sail/leads/${encodeURIComponent(lead.id)}`;
  }, presets);
  shell.contentEl.querySelectorAll('[data-sale-sail-tt-org-lead]').forEach((btn) => btn.addEventListener('click', () => {
    const org = orgById.get(btn.getAttribute('data-sale-sail-tt-org-lead'));
    if (!org) return;
    openFromCustomer({
      companyName: org.name || '',
      source: 'existing_customer',
      notes: `Existing Tiny Tickets customer organisation${org.code ? ' (' + org.code + ')' : ''}.`,
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-tt-contact-lead]').forEach((btn) => btn.addEventListener('click', () => {
    const contact = contactById.get(btn.getAttribute('data-sale-sail-tt-contact-lead'));
    if (!contact) return;
    openFromCustomer({
      companyName: contact.organisationName || '',
      contactName: contact.name || '',
      email: contact.email || '',
      phone: contact.phone || '',
      jobTitle: contact.jobTitle || '',
      source: 'existing_customer',
      notes: `Existing Tiny Tickets contact${contact.organisationName ? ' at ' + contact.organisationName : ''}.`,
    });
  }));
}

function formatFollowUpDay(date) {
  const raw = String(date || '');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw;
  const parsed = new Date(`${raw}T00:00:00Z`);
  if (Number.isNaN(parsed.getTime())) return raw;
  return new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).format(parsed).replace(',', '');
}

async function renderFollowUps(shell) {
  shell.setHeader({
    title: 'Follow-ups',
    subtitle: 'Your next 7 days of next actions, callbacks and expected closes',
    actionsHtml: '<a class="btn btn-outline-primary btn-sm" href="#/sale-sail/cold-calling"><i class="bi bi-telephone-outbound me-1" aria-hidden="true"></i>Cold calling</a>',
  });
  let data;
  try {
    data = await dataSource.getSaleSailFollowUps({ days: 7 });
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load follow-ups');
    return;
  }
  const itemHtml = (item) => {
    const isOpp = item.kind === 'opportunity_close' || item.opportunityId;
    const kindLabel = item.kind === 'callback' ? 'Callback' : (item.kind === 'opportunity_close' ? 'Expected close' : actionTypeLabel(item.actionType || 'follow_up'));
    const tone = item.overdue ? 'warning' : (item.kind === 'callback' ? 'warning' : (item.kind === 'opportunity_close' ? 'info' : 'primary'));
    const href = isOpp ? `#/sale-sail/opportunities/${encodeURIComponent(item.opportunityId)}` : `#/sale-sail/leads/${encodeURIComponent(item.leadId)}`;
    return `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2" data-sale-sail-follow-up="${escapeHtml(item.leadId || item.opportunityId || '')}">
      <div class="min-w-0">
        <a class="fw-semibold" href="${href}">${escapeHtml(item.companyName || 'Company')}${item.contactName ? ` · ${escapeHtml(item.contactName)}` : ''}</a>
        <div class="small text-body-secondary">${escapeHtml(item.name || kindLabel)}${item.kind === 'opportunity_close' ? ` · ${escapeHtml(titleCase(item.stage || ''))}` : ''}${item.overdue ? ' · overdue' : ''}</div>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2">
        ${badge(item.overdue ? `${kindLabel} overdue` : kindLabel, tone, 'bi-clock')}
        <span class="small text-body-secondary">${item.kind === 'opportunity_close' ? safeDate(item.at) : safeDate(item.at, true)}</span>
      </div>
    </div>`;
  };
  const overdueItems = (Array.isArray(data.overdue) ? data.overdue : []);
  const overdueHtml = overdueItems.length
    ? `<div class="tt-card mb-3" data-sale-sail-followups-overdue>
        <div class="tt-card-body">
          <h2 class="tt-card-title mb-2"><i class="bi bi-exclamation-triangle me-1 text-warning" aria-hidden="true"></i>Overdue (${overdueItems.length})</h2>
          <div class="list-group list-group-flush">${overdueItems.map(itemHtml).join('')}</div>
        </div>
      </div>`
    : '';
  const daysHtml = (Array.isArray(data.days) ? data.days : []).map((day) => {
    const items = Array.isArray(day.items) ? day.items : [];
    return `<div class="col-md-6 col-xl-4" data-sale-sail-followup-day="${escapeHtml(day.date || '')}">
      <div class="tt-card h-100"><div class="tt-card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h2 class="tt-card-title mb-0">${escapeHtml(formatFollowUpDay(day.date))}</h2>
          <span class="badge text-bg-light">${items.length}</span>
        </div>
        ${items.length ? `<div class="list-group list-group-flush">${items.map(itemHtml).join('')}</div>` : '<div class="small text-body-secondary">Nothing scheduled.</div>'}
      </div></div>
    </div>`;
  }).join('');
  shell.contentEl.innerHTML = `<div data-sale-sail-follow-ups>
    ${overdueHtml}
    <div class="row g-3">${daysHtml || '<div class="col-12"><div class="tt-card"><div class="tt-card-body tt-empty text-center py-5 text-body-secondary">No follow-ups found.</div></div></div>'}</div>
  </div>`;
}

async function renderReports(shell, ctx = {}) {
  const state = { ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || '') };
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const draw = async () => {
    shell.setHeader({ title: 'Reports', subtitle: 'Conversion, pipeline, forecast and owner/team performance', actionsHtml: '' });
    let reports;
    try {
      reports = await dataSource.getSaleSailReports({ ownerId: state.ownerId });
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
    const forecastRows = (reports.forecast || []).map((row) => `<tr>
      <td>${row.month === 'unscheduled' ? '<span class="text-body-secondary">Unscheduled</span>' : escapeHtml(row.month)}</td>
      <td class="text-end">${escapeHtml(String(row.count ?? 0))}</td>
      <td class="text-end">${reportValueList(row.byCurrency, 'value')}</td>
      <td class="text-end">${reportValueList(row.byCurrency, 'weighted')}</td>
    </tr>`).join('') || '<tr><td colspan="4" class="text-body-secondary">No open pipeline forecast yet.</td></tr>';
    const ownerRows = (reports.byOwner || []).map((row) => `<tr>
      <td>${row.ownerId === null ? '<span class="text-warning">Unassigned</span>' : escapeHtml(row.ownerName || row.ownerId || '')}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.total ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.converted ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.conversionRate ?? 0))}%</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.open ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.won ?? 0))}/${escapeHtml(String(row.opportunities?.lost ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.winRate ?? 0))}%</td>
      <td class="text-end">${reportValueList(row.opportunities?.byCurrency, 'value')}<div class="text-body-secondary">${reportValueList(row.opportunities?.byCurrency, 'weighted')}</div></td>
      <td class="text-end">${escapeHtml(String(row.activities?.total ?? 0))}<div class="small text-body-secondary">${escapeHtml(String(row.activities?.calls ?? 0))} calls · ${escapeHtml(String(row.activities?.emails ?? 0))} emails · ${escapeHtml(String(row.activities?.offers ?? 0))} offers</div></td>
    </tr>`).join('') || '<tr><td colspan="9" class="text-body-secondary">No owner activity in this scope.</td></tr>';
    const reasonRows = (rows) => (Array.isArray(rows) ? rows : []).map((row) => `<tr><td>${escapeHtml(row.reason || '')}</td><td class="text-end">${escapeHtml(String(row.count ?? 0))}</td></tr>`).join('');
    const winReasons = reasonRows(reports.opportunities?.winReasons) || '<tr><td colspan="2" class="text-body-secondary">No win reasons recorded yet.</td></tr>';
    const lossReasons = reasonRows(reports.opportunities?.lossReasons) || '<tr><td colspan="2" class="text-body-secondary">No loss reasons recorded yet.</td></tr>';
    shell.contentEl.innerHTML = `<div data-sale-sail-reports>
      <div class="tt-card mb-3"><div class="tt-card-body py-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <label class="small text-body-secondary" for="sale-sail-report-owner">Owner / team view</label>
          <select class="form-select form-select-sm" id="sale-sail-report-owner" data-sale-sail-report-owner-filter style="max-width:260px">
            <option value=""${state.ownerId === '' ? ' selected' : ''}>All visible owners</option>
            <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My records</option>
            <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned</option>
            ${owners.filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
          </select>
          <span class="small text-body-secondary">Filter conversion, forecast and owner performance by who owns the record.</span>
        </div>
      </div></div>
      <div class="row g-3 mb-3">
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.total ?? 0))}</div><div class="small text-body-secondary">Leads</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.conversionRate ?? 0))}%</div><div class="small text-body-secondary">Lead conversion</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.opportunities?.winRate ?? 0))}%</div><div class="small text-body-secondary">Opportunity win rate</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.checklist?.percent ?? 0))}%</div><div class="small text-body-secondary">Checklist completion</div></div></div></div>
      </div>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>Forecast by expected close month</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-forecast><thead><tr><th scope="col">Month</th><th scope="col" class="text-end">Open opps</th><th scope="col" class="text-end">Open value</th><th scope="col" class="text-end">Weighted</th></tr></thead><tbody>${forecastRows}</tbody></table></div>
      </div></div>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>Performance by owner</h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-owners><thead><tr><th scope="col">Owner</th><th scope="col" class="text-end">Leads</th><th scope="col" class="text-end">Converted</th><th scope="col" class="text-end">Conv.</th><th scope="col" class="text-end">Open opps</th><th scope="col" class="text-end">Won/Lost</th><th scope="col" class="text-end">Win rate</th><th scope="col" class="text-end">Pipeline value / weighted</th><th scope="col" class="text-end">Activities</th></tr></thead><tbody>${ownerRows}</tbody></table></div>
      </div></div>
      <div class="row g-3">
        <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">Lead conversion by source</h2>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-sources><thead><tr><th scope="col">Source</th><th scope="col" class="text-end">Leads</th><th scope="col" class="text-end">Converted</th><th scope="col" class="text-end">Rate</th></tr></thead><tbody>${sources}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">Pipeline by stage</h2>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-pipeline><thead><tr><th scope="col">Stage</th><th scope="col" class="text-end">Count</th><th scope="col" class="text-end">Value</th><th scope="col" class="text-end">Weighted</th></tr></thead><tbody>${stages}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">Win reasons</h2>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-win-reasons><thead><tr><th scope="col">Reason</th><th scope="col" class="text-end">Won</th></tr></thead><tbody>${winReasons}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">Loss reasons</h2>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-sale-sail-report-loss-reasons><thead><tr><th scope="col">Reason</th><th scope="col" class="text-end">Lost</th></tr></thead><tbody>${lossReasons}</tbody></table></div>
        </div></div></div>
      </div>
    </div>`;
    shell.contentEl.querySelector('[data-sale-sail-report-owner-filter]')?.addEventListener('change', async (event) => {
      state.ownerId = event.target.value || '';
      await draw();
    });
  };
  await draw();
}

async function renderApprovals(shell) {
  const canApproveOffers = store.can('app:sale_sail:offers.approve');
  shell.setHeader({
    title: 'Approvals',
    subtitle: 'Rep-prepared offers waiting for a sales manager to review the pricing, wording and PDF',
    actionsHtml: '',
  });
  let offerData = { items: [] };
  try {
    offerData = canApproveOffers
      ? await dataSource.listSaleSailOffers({ status: 'pending_approval' })
      : { items: [] };
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Approvals unavailable');
    return;
  }
  const offers = Array.isArray(offerData?.items) ? offerData.items : [];
  shell.contentEl.innerHTML = `<div data-sale-sail-approvals>
    <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-shield-check mt-1" aria-hidden="true"></i>
      <div><strong>Offer approval queue.</strong> Offers prepared by sales reps wait here until a sales manager reviews the pricing, wording and attached PDF, then approves the offer or requests changes. Approvers cannot approve an offer they submitted themselves unless they are the only eligible approver (audited self-approval); strict four-eyes workspaces always require another approver. Sales mail is sent directly from the mailbox and is not queued for approval.</div>
    </div>
    <div data-sale-sail-approvals-offers>
      ${canApproveOffers ? offersCardHtml(offers, { canManage: false, canApprove: true, heading: 'Pending offer approvals', showNew: false }) : '<div class="tt-card"><div class="tt-card-body tt-empty text-center py-4 text-body-secondary">Your role cannot review offer approvals.</div></div>'}
    </div>
  </div>`;
  const redraw = () => renderApprovals(shell);
  bindOfferControls(shell, offers, { redraw, canManage: false });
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
    else if (route.section === 'campaigns') await renderCampaigns(shell);
    else if (route.section === 'cold-calling') await renderColdCalling(shell);
    else if (route.section === 'follow-ups') await renderFollowUps(shell);
    else if (route.section === 'leads') await renderLeads(shell, ctx);
    else if (route.section === 'pipeline') await renderPipelineList(shell, ctx);
    else if (route.section === 'companies') await renderCompanies(shell);
    else if (route.section === 'activities') await renderActivities(shell);
    else if (route.section === 'mail') await renderMailbox(shell);
    else if (route.section === 'approvals') await renderApprovals(shell);
    else if (route.section === 'customers') await renderCustomers(shell);
    else if (route.section === 'reports') await renderReports(shell, ctx);
    else await renderOverview(shell, ctx);
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load Sale Sail');
  }
}
