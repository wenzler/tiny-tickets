/**
 * Sale Sail presentation builders, template helpers and modal workflows.
 */
import { dataSource } from '../data/index.js';
import { renderDecoration } from '../ui/decoration.js';
import { renderLinkStatCard, renderEmptyState, renderLoadingCard, renderAlert, renderChip } from '../ui/components.js';
import { formatMoneyCode } from '../ui/formatters.js';
import {
  SALE_SAIL_STAGE_IDS, saleSailCompanyStatusBadge, saleSailContractStatusBadge,
  saleSailFollowUpBadge, saleSailLeadRatingBadge, saleSailLeadStatusBadge,
  saleSailMailStatusBadge, saleSailOfferMailBadge, saleSailOfferStatusBadge,
  saleSailStageBadge,
} from '../ui/decorators/sales.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog, browserTimeZone, toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso } from '../core/dom.js';
import { renderSaleSailSidebar } from '../ui/plugin-sidebar.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';
import { metaLabel } from '../ui/meta.js';
import { tOptional } from '../i18n/messages.js';
import { FormRenderer } from '../ui/form-renderer.js';

export const SOURCE_LABELS = { outbound_call: 'Outbound cold call', inbound_email: 'Inbound email', referral: 'Referral', web: 'Website', event: 'Event', manual: 'Manual / other', existing_customer: 'Existing TT customer' };
export const ACTIVITY_ICONS = { call: 'bi-telephone', email: 'bi-envelope', info_email: 'bi-envelope-paper', offering: 'bi-file-earmark-text', follow_up: 'bi-arrow-repeat', meeting: 'bi-people', note: 'bi-journal-text', task: 'bi-check2-square' };
export const ACTION_TYPES = [['call', 'Call'], ['email', 'Email'], ['info_package', 'Send info package'], ['offering', 'Send offering'], ['follow_up', 'Follow-up'], ['recap', 'Recap email'], ['transfer', 'Transfer lead'], ['meeting', 'Meeting']];
export const pendingPrepState = { leadId: '' };
export const SAMPLE_COLD_CALL_TABLE = [
  { companyName: 'Northwind Manufacturing', contactName: 'Elena Fischer', email: 'elena.fischer@northwind-mfg.example', phone: '+44 20 7946 0301', jobTitle: 'Head of IT', interest: 'Slow ticket triage across two sites', callReason: 'Show how a shared service desk cuts response time', currentSolution: 'Shared mailbox and spreadsheets', stakeholders: 'CFO and Site Manager', bestCallTime: 'Tue-Thu 09:00-11:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Blue Harbour Clinics', contactName: 'Marcus Webb', email: 'marcus.webb@blueharbour.example', phone: '+44 20 7946 0302', jobTitle: 'Operations Manager', interest: 'Needs after-hours support cover', callReason: 'Discuss out-of-hours service desk cover', currentSolution: 'In-house IT generalist', stakeholders: 'Practice Manager', bestCallTime: 'Mon-Wed 14:00-16:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Kestrel Freight', contactName: 'Aisha Rahman', email: 'aisha.rahman@kestrel.example', phone: '+44 20 7946 0303', jobTitle: 'IT Manager', interest: 'Wants to compare managed service providers', callReason: 'Offer a quick comparison for their current support', currentSolution: 'Regional MSP contract due for renewal', stakeholders: 'Procurement and Finance', bestCallTime: 'Thu-Fri 10:00-12:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Orchard & Vale Legal', contactName: 'Tom Bennett', email: 'tom.bennett@orchardvale.example', phone: '+44 20 7946 0304', jobTitle: 'Practice Director', interest: 'Concerned about document and email security', callReason: 'Talk through secure managed IT for legal teams', currentSolution: 'Break-fix IT provider', stakeholders: 'Managing Partner', bestCallTime: 'Tue 08:30-10:00', notes: 'Sample test contact for cold-call practice.' },
  { companyName: 'Cedar Retail Group', contactName: 'Sofia Martins', email: 'sofia.martins@cedarretail.example', phone: '+44 20 7946 0305', jobTitle: 'Finance Director', interest: 'Budget planning for next year IT support', callReason: 'Share predictable per-user support pricing', currentSolution: 'Ad-hoc support invoices', stakeholders: 'CEO and Store Ops', bestCallTime: 'Wed 11:00-13:00', notes: 'Sample test contact for cold-call practice.' },
];

export function saleSailLeadLabel(leadId, fallback = 'Lead') {
  if (!leadId) return fallback;
  return metaLabel('saleSailLeads', leadId, fallback);
}

export function saleSailOpportunityLabel(opportunityId, fallback = 'Opportunity') {
  if (!opportunityId) return fallback;
  return metaLabel('saleSailOpportunities', opportunityId, fallback);
}

export function saleSailOfferTypeLabel(offerType) {
  const key = String(offerType || 'formal');
  return metaLabel('saleSailOfferTypes', key, titleCase(key));
}

export function saleSailOwnerOptionsHtml(selected = '', { unassigned = true, all = false } = {}) {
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

export function titleCase(value) {
  return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

export function normaliseMultiline(value) {
  return String(value || '').replace(/\\r\\n|\\n|\\r/g, '\n').replace(/\r\n?/g, '\n');
}

export function sourceLabel(value) {
  const translated = value ? tOptional(`domain.saleSail.source.${value}`) : null;
  return translated ?? SOURCE_LABELS[value] ?? titleCase(value || 'Unknown');
}

export function money(amount, currency = '') {
  return escapeHtml(formatMoneyCode(amount, currency, { precision: 2 }));
}

export function safeDate(value, withTime = false) {
  if (!value) return '—';
  const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(String(value));
  const timezone = dateOnly ? 'UTC' : browserTimeZone();
  return escapeHtml(withTime && !dateOnly ? formatDateTime(value, timezone) : formatDate(value, timezone));
}

/** Build a CTI-friendly tel: URI (keeps a leading + and digits only). */
export function telHref(phone) {
  const normalized = String(phone || '').trim().replace(/[^\d+]/g, '');
  return normalized ? `tel:${normalized}` : '';
}

export function telLink(phone, extraClass = '') {
  const raw = String(phone || '').trim();
  if (!raw) return '<span class="text-body-secondary">—</span>';
  const href = telHref(raw);
  if (!href) return escapeHtml(raw);
  return `<a class="${escapeHtml(extraClass)}" href="${escapeHtml(href)}" data-cti-tel-link>${escapeHtml(raw)}</a>`;
}

export function errorMessage(error) {
  const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields) : [];
  return fields.find(Boolean) || error?.message || 'Something went wrong. Please try again.';
}

export function showError(error, title = 'Action failed') {
  toast(errorMessage(error), { type: 'danger', title });
}

export function progressBar(percent, complete = false) {
  const value = Math.max(0, Math.min(100, Number(percent) || 0));
  return `<div class="progress tt-sale-progress" role="progressbar" aria-valuenow="${value}" aria-valuemin="0" aria-valuemax="100">
    <div class="progress-bar${complete ? ' bg-success' : ''}" style="width:${value}%"></div>
  </div>`;
}

export function resolveRoute(ctx) {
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

export async function openLeadModal(lead, onSaved, presets = {}) {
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
      if (!lead && saved.id) pendingPrepState.leadId = saved.id;
      toast(lead ? 'Lead updated.' : 'Lead created.', { type: 'success', title: 'Sale Sail' });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, 'Lead not saved');
  }
}

export function rememberSaleSailOpportunity(opportunity) {
  if (!opportunity?.id || !store.state.meta) return;
  const existing = Array.isArray(store.state.meta.saleSailOpportunities) ? store.state.meta.saleSailOpportunities : [];
  if (existing.some((row) => String(row.id) === String(opportunity.id))) return;
  store.state.meta = {
    ...store.state.meta,
    saleSailOpportunities: [...existing, { id: opportunity.id, name: opportunity.name || '', label: opportunity.name || String(opportunity.id) }],
  };
}

export async function openOpportunityModal(opportunity, onSaved, presets = {}) {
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

export function opportunityPresetsFromLead(lead) {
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

export function leadOpportunityChoices(lead) {
  return Array.isArray(lead?.opportunities) ? lead.opportunities : [];
}

export function defaultLeadOpportunity(lead) {
  const choices = leadOpportunityChoices(lead);
  return choices.find((opportunity) => !['won', 'lost'].includes(String(opportunity.stage || ''))) || choices[0] || null;
}

export function offerPresetsFromLead(lead, opportunity = null) {
  return {
    opportunityId: opportunity?.id || '',
    title: `${lead.companyName || 'Prospect'} — offer`,
    amount: opportunity?.amount ?? lead.estimatedValue,
    currency: opportunity?.currency || lead.currency || 'EUR',
    offerType: store.state.meta?.saleSailDefaultOfferType || 'formal',
    bodyText: offeringTemplateBody(lead),
  };
}

export function offerTypeRequiresPdf(type) {
  const options = Array.isArray(store.state.meta?.saleSailOfferTypes) ? store.state.meta.saleSailOfferTypes : [];
  const match = options.find((option) => String(option.id || option.value || '') === String(type));
  return match ? match.requiresPdf !== false : true;
}

export async function openOfferModal(offer, onSaved, presets = {}, { opportunityIds = null } = {}) {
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

export function openApprovalDecisionModal({ title, intro = '', noteLabel = 'Note', requireNote = false, submitLabel = 'Approve', onSubmit }) {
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

export async function openCampaignModal(campaign, onSaved) {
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

export async function renderCampaigns(shell) {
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
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: `Set the product/portfolio, owned call script, info materials and email template here. Leads pick a campaign and may override the script per lead.` })}
      ${campaigns.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-campaigns-table" aria-label="Campaigns"></table></div></div></div>' : renderEmptyState({ title: 'No campaigns yet. Create one before adding campaign leads.' })}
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
            formatter: (value, campaign) => `<div class="small">${campaign.callScript ? `<details><summary class="fw-semibold tt-cursor-pointer" >Call script</summary><div class="mt-1 tt-pre-wrap" >${escapeHtml(normaliseMultiline(campaign.callScript))}</div></details>` : '<span class="text-body-secondary">No base script yet</span>'}${Array.isArray(campaign.materials) && campaign.materials.length ? `<div class="mt-1"><strong>Materials:</strong> ${campaign.materials.map((m) => m.url ? `<a class="me-2" href="${escapeHtml(m.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(m.label || m.url)}</a>` : `<span class="me-2">${escapeHtml(m.label || '')}</span>`).join('')}</div>` : ''}</div>`,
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

export async function openActivityModal(defaults, onSaved) {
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

export async function openCompanyModal(company, onSaved) {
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

export async function openContactModal(contact, onSaved) {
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

export async function confirmAndDelete({ title, message, action, done }) {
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

export function actionTypeLabel(value) {
  const match = ACTION_TYPES.find(([key]) => key === value);
  const translated = value ? tOptional(`domain.saleSail.action.${value}`) : null;
  return translated ?? (match ? match[1] : titleCase(value || 'Next action'));
}

export function checklistFieldHtml(item, field, readonly, prefix) {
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

export function checklistHtml(state, { readonly = false, attrs = '', label = 'Prep assistant' } = {}) {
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

export function openChecklistStepModal({ item, attrs = '', onSave, onReopen = null }) {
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

export function activitiesHtml(activities, { showLinks = true } = {}) {
  if (!Array.isArray(activities) || !activities.length) {
    return renderEmptyState({ icon: "bi-inbox", contentHtml: "No activities logged yet." });
  }
  return `<div class="list-group list-group-flush" data-sale-sail-activities>${activities.map((activity) => {
    const icon = ACTIVITY_ICONS[activity.type] || 'bi-journal-text';
    const linked = showLinks
      ? [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(saleSailLeadLabel(activity.leadId))}</a>` : '',
        activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(saleSailOpportunityLabel(activity.opportunityId))}</a>` : ''].filter(Boolean).join(' · ')
      : '';
    return `<article class="list-group-item tt-sale-activity px-0" data-sale-sail-activity="${escapeHtml(activity.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            ${renderChip({ contentHtml: `<i class="bi ${icon} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}` })}
            ${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}
            ${activity.done ? badge('Done', 'success', 'bi-check2') : badge('Open', 'warning', 'bi-hourglass')}
            ${activity.source === 'inbound_email' ? badge('Inbound email', 'info', 'bi-envelope-arrow-down') : ''}
          </div>
          <div class="fw-semibold">${escapeHtml(activity.subject)}</div>
          ${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body tt-pre-wrap" >${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}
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

export function offerPermissions(offer, canManage = false) {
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

export function offersCardHtml(offers, { canManage = false, canApprove = false, leadId = '', opportunityId = '', heading = 'Offers & price history', showNew = true } = {}) {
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
          ${badge(saleSailOfferTypeLabel(offer.offerType), offer.offerType === 'preliminary' ? 'info' : 'secondary', 'bi-tag')}
          ${renderDecoration(saleSailOfferStatusBadge({ status }))}
          ${offer.mailStatus ? renderDecoration(saleSailOfferMailBadge(offer.mailStatus)) : ''}
          ${offer.opportunityName ? `<span class="small text-body-secondary">${escapeHtml(offer.opportunityName)}</span>` : ''}
        </div>
        <div class="fs-5 fw-semibold">${money(offer.amount, offer.currency)}</div>
        ${offer.bodyText ? `<div class="small mt-1" data-sale-sail-offer-wording><span class="text-body-secondary">Wording:</span> <span class="tt-pre-wrap">${escapeHtml(normaliseMultiline(offer.bodyText))}</span></div>` : ''}
        ${Array.isArray(offer.attachments) && offer.attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-offer-attachments>${offer.attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-offer-attachment="${escapeHtml(attachment.id || '')}" title="Download ${escapeHtml(attachment.filename || 'attachment')}"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || 'attachment')}</button>`).join('')}</div>` : ''}
        ${offer.notes ? `<div class="small text-body-secondary mt-1 tt-pre-wrap" >${escapeHtml(normaliseMultiline(offer.notes))}</div>` : ''}
        ${offer.mailError ? renderAlert({ tone: "danger", icon: null, role: "alert", className: "py-1 px-2 mt-1 mb-0", dataAttrs: { "data-sale-sail-offer-mail-error": "" }, contentHtml: `Email delivery failed: ${escapeHtml(offer.mailError)}` }) : ''}
        ${approvalBits.length ? `<div class="small text-body-secondary mt-1" data-sale-sail-offer-delivery>${approvalBits.join(' · ')}</div>` : ''}
        ${offer.decisionNote ? `<div class="small mt-1 p-2 rounded ${status === 'changes_requested' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-body-tertiary'}" data-sale-sail-offer-decision-note><strong>Review note:</strong> ${escapeHtml(normaliseMultiline(offer.decisionNote))}</div>` : ''}
        <div class="small text-body-secondary mt-1">Recorded ${safeDate(offer.createdAt, true)}${offer.updatedAt && offer.updatedAt !== offer.createdAt ? ` · Updated ${safeDate(offer.updatedAt, true)}` : ''}${offer.ownerId === null ? ' · Unassigned' : (offer.ownerName ? ` · Owner ${escapeHtml(offer.ownerName)}` : '')}${offer.leadId && !leadId ? ` · ${escapeHtml(saleSailLeadLabel(offer.leadId, ''))}` : ''}</div>
      </div>
      ${actions.length ? `<div class="d-flex flex-wrap gap-1 align-items-start justify-content-end">${actions.join('')}</div>` : ''}
    </div>
  </article>`;
  }).join('');
  return `<div class="tt-card mb-3" data-sale-sail-offers>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-tags me-1" aria-hidden="true"></i>${escapeHtml(heading)}${latest ? ` ${renderChip({ contentHtml: `Latest ${money(latest.amount, latest.currency)}` })}` : ''}</h2>
        ${canManage && showNew ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-offer data-lead-id="${escapeHtml(leadId)}" data-opportunity-id="${escapeHtml(opportunityId)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New offer</button>` : ''}
      </div>
      <p class="small text-body-secondary mb-2">Priced offers with wording and the offer PDF for this lead${opportunityId ? ' and opportunity' : ''}. Reps prepare drafts and submit them to a sales manager; approved offers stay visible as negotiation and audit history.</p>
      ${items.length ? `<div class="list-group list-group-flush" data-sale-sail-offer-list>${list}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: "No priced offers yet. Record an offer to track its monetary value and approval history." })}
    </div>
  </div>`;
}

export function bindOfferControls(shell, offers, { redraw, canManage = false, createPresets = {}, opportunityIds = null } = {}) {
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
      intro: `Approve ${money(offer.amount, offer.currency)} for ${offer.opportunityName || saleSailLeadLabel(offer.leadId, 'this lead')}?${recipientNote}`,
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

export function splitMailAddresses(value) {
  return String(value || '').split(/[,;\s]+/).map((part) => part.trim()).filter(Boolean);
}

export function mailMessagePermissions(message, canSend = false) {
  if (message && message.permissions && typeof message.permissions === 'object') return message.permissions;
  const status = String(message?.status || 'draft');
  return {
    canEdit: false,
    canSend: canSend && status === 'draft',
    canRetry: canSend && status === 'failed',
  };
}

export function mailMessageHtml(message, { canSend = false } = {}) {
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
      <div class="d-flex flex-wrap align-items-center gap-1">${renderDecoration(saleSailMailStatusBadge(status))}<span class="small text-body-secondary">${safeDate(message.createdAt || message.receivedAt || message.sentAt, true)}</span></div>
    </div>
    ${message.subject ? `<div class="small fw-semibold mb-1">${escapeHtml(message.subject)}</div>` : ''}
    <div class="small mb-1 tt-pre-wrap"  data-sale-sail-mail-body>${escapeHtml(normaliseMultiline(message.bodyText || ''))}</div>
    ${message.error ? renderAlert({ tone: "danger", icon: null, role: "alert", className: "py-1 px-2 mb-2", contentHtml: `${escapeHtml(message.error)}` }) : ''}
    ${attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-mail-attachments>${attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-mail-attachment="${escapeHtml(attachment.id || '')}" title="Download ${escapeHtml(attachment.filename || 'attachment')}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || 'attachment')}</button>`).join('')}</div>` : ''}
    ${actions.length ? `<div class="d-flex flex-wrap gap-1 mt-2">${actions.join('')}</div>` : ''}
  </article>`;
}

export function mailThreadsHtml(threads, { canSend = false, showLinks = false } = {}) {
  const list = Array.isArray(threads) ? threads : [];
  if (!list.length) return renderEmptyState({ icon: "bi-inbox", contentHtml: "No mail yet. Compose a plain-text email to start a thread." });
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

export function mailComposeHtml({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '' } = {}) {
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
    ${accounts.length ? '' : renderAlert({ tone: "warning", icon: null, role: "alert", contentHtml: "No enabled outbound mail account is configured. Add one under <a href=\"#/admin/mail\">Administration \u2192 Mail accounts</a> or set the default under <a href=\"#/admin/sale-sail/mail\">Sale Sail mail</a>." })}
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

export function openMailComposeModal({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '', opportunityId = '', onSent = null } = {}) {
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

export async function composeSaleSailMailFromLead({ lead = null, subject = '', bodyText = '', opportunityId = '', onSent = null } = {}) {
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

export function bindMailThreadControls(root, { threads = [], settings = {}, lead = null, onChanged = null } = {}) {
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

export async function hydrateLeadMailCard(shell, lead, canSend) {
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
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h2 class="tt-card-title mb-0"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Email threads</h2></div>${renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: `Sale Sail mail is unavailable: ${escapeHtml(errorMessage(error))}` })}`;
  }
}

export async function renderMailbox(shell, state = { status: '', ownerId: '' }) {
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
      ${renderAlert({ tone: "info", icon: "bi-envelope-paper", contentHtml: `<div><strong>Plain-text CRM mail.</strong> Incoming HTML mail is converted to text on import. Messages from known prospect domains are matched to the existing company and thread, and protected attachments are stored privately. Reps send their own drafts directly; offers use the separate approvals queue. ${canApproveOffers ? '<a href="#/sale-sail/approvals">Open offer approvals</a>.' : ''} Admin settings live under <a href="#/admin/sale-sail/mail">Administration → Sale Sail mail</a>.</div>` })}
      <div class="tt-card mb-3"><div class="tt-card-body py-2"><div class="d-flex flex-wrap gap-2 align-items-center">
        <label class="small text-body-secondary" for="sale-sail-mail-status-filter">Status</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-status-filter" data-sale-sail-mail-status-filter class="form-select form-select-sm tt-max-w-200">${statusOptions.map(([value, label]) => `<option value="${value}"${state.status === value ? ' selected' : ''}>${label}</option>`).join('')}</select>
        <label class="small text-body-secondary" for="sale-sail-mail-owner-filter">Owner</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-owner-filter" data-sale-sail-mail-owner-filter class="tt-max-w-220"><option value="">All visible mail</option><option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My mail</option><option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned</option>${owners.map((owner) => `<option value="${escapeHtml(owner.id)}"${state.ownerId === owner.id ? ' selected' : ''}>${escapeHtml(owner.label || owner.name || owner.id)}</option>`).join('')}</select>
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

export function quickActivityDefaults(lead, type, opportunityId = '') {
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

export function offeringTemplateBody(lead) {
  const template = saleSailTemplates().find((tpl) => tpl.id === 'offering' || tpl.type === 'offering');
  return template?.body ? mergeTemplate(template.body, lead) : '';
}

export function recapTemplatePreset(lead) {
  const template = saleSailTemplates().find((tpl) => tpl.id === 'recap');
  return {
    subject: template?.subject ? mergeTemplate(template.subject, lead) : `Recap — ${lead.companyName || 'call'}`,
    bodyText: template?.body ? mergeTemplate(template.body, lead) : '',
  };
}

export const DEFAULT_SALE_SAIL_TEMPLATES = [
  { id: 'info_package', type: 'info_package', label: 'Info package', subject: 'Information for {{company}}', body: 'Hi {{firstName}},\n\nThanks for your time on the call. As discussed, here is a short overview of how we help teams like {{company}} with {{interest}}.\n\nWould it be worth a 20-minute follow-up to walk through the fit?\n\nBest regards,\n{{rep}}' },
  { id: 'offering', type: 'offering', label: 'Offering', subject: 'Offering for {{company}}', body: 'Hi {{firstName}},\n\nBased on your priorities around {{interest}}, here is the proposed offering for {{company}}.\n\nNext step: {{nextStep}}\n\nLet me know if anything needs adjusting before we confirm.\n\nBest regards,\n{{rep}}' },
  { id: 'follow_up', type: 'follow_up', label: 'Follow-up', subject: 'Following up — {{company}}', body: 'Hi {{firstName}},\n\nJust following up on our conversation about {{interest}}. Is there anything you need from my side to help move this forward?\n\nBest regards,\n{{rep}}' },
  { id: 'recap', type: 'email', label: 'Call recap', subject: 'Recap — {{company}} call', body: 'Hi {{firstName}},\n\nThanks for the call. A quick recap:\n\n- Priority: {{interest}}\n- Current solution: {{currentSolution}}\n- Agreed next step: {{nextStep}}\n\nBest regards,\n{{rep}}' },
];

export function saleSailTemplates() {
  const configured = store.state.meta?.saleSail?.templates;
  return Array.isArray(configured) && configured.length ? configured : DEFAULT_SALE_SAIL_TEMPLATES;
}

export function mergeTemplate(text, lead) {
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
