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
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog, browserTimeZone, toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';
import { metaLabel } from '../ui/meta.js';
import { t, tOptional } from '../i18n/messages.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { catalogSaleSailChecklistItem, catalogSaleSailChecklistItems } from './catalog-labels.js';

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

export function saleSailLeadLabel(leadId, fallback = t('ui.saleSailWidgets.leadFallback')) {
  if (!leadId) return fallback;
  return metaLabel('saleSailLeads', leadId, fallback);
}

export function saleSailOpportunityLabel(opportunityId, fallback = t('ui.saleSailWidgets.opportunityFallback')) {
  if (!opportunityId) return fallback;
  return metaLabel('saleSailOpportunities', opportunityId, fallback);
}

export function saleSailOfferTypeLabel(offerType) {
  const key = String(offerType || 'formal');
  const options = Array.isArray(store.state.meta?.saleSailOfferTypes) ? store.state.meta.saleSailOfferTypes : [];
  const entry = options.find((option) => String(option.id || option.value || '') === key);
  const translated = tOptional(entry?.labelKey || `domain.saleSail.offerType.${key}`);
  return translated ?? metaLabel('saleSailOfferTypes', key, titleCase(key));
}

export function saleSailOwnerOptionsHtml(selected = '', { unassigned = true, all = false } = {}) {
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const parts = [];
  if (unassigned) parts.push(`<option value=""${selected === '' ? ' selected' : ''}>${escapeHtml(t('pages.problemDetail.unassigned'))}</option>`);
  if (all) parts.push(`<option value="all"${selected === 'all' ? ' selected' : ''}>${escapeHtml(t('ui.saleSailWidgets.allOwners'))}</option>`);
  parts.push(`<option value="me"${selected === 'me' ? ' selected' : ''}>${escapeHtml(t('ui.saleSailWidgets.myRecords'))}</option>`);
  parts.push(`<option value="unassigned"${selected === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.problemDetail.unassigned'))}</option>`);
  for (const owner of owners) {
    const id = String(owner.id ?? owner.value ?? '');
    if (!id || id === 'me' || id === 'unassigned') continue;
    parts.push(`<option value="${escapeHtml(id)}"${selected === id ? ' selected' : ''}>${escapeHtml(owner.label || owner.name || id)}</option>`);
  }
  return parts.join('');
}

function defaultSaleSailTeamId() {
  const teams = Array.isArray(store.state.meta?.saleSailTeams) ? store.state.meta.saleSailTeams : [];
  return teams.length === 1 ? String(teams[0].id ?? '') : '';
}

export function saleSailTeamOptionsHtml(selected = '', { all = false, unassigned = false } = {}) {
  const teams = Array.isArray(store.state.meta?.saleSailTeams) ? store.state.meta.saleSailTeams : [];
  const parts = [];
  if (all) parts.push(`<option value=""${selected === '' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.allTeams'))}</option>`);
  if (unassigned) parts.push(`<option value="unassigned"${selected === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.noTeam'))}</option>`);
  for (const team of teams) {
    const id = String(team.id ?? team.value ?? '');
    if (!id) continue;
    parts.push(`<option value="${escapeHtml(id)}"${selected === id ? ' selected' : ''}>${escapeHtml(team.label || team.name || id)}</option>`);
  }
  return parts.join('');
}

export function saleSailTeamBadge(row) {
  const ownerTeamId = String(row?.ownerTeamId || '');
  if (!ownerTeamId) return '';
  const label = row?.teamName || (Array.isArray(store.state.meta?.saleSailTeams) ? (store.state.meta.saleSailTeams.find((team) => String(team.id) === ownerTeamId)?.label || '') : '') || ownerTeamId;
  return badge(label, 'info', 'bi-people');
}

export function saleSailOwnershipBadge(row) {
  const ownership = row?.ownership;
  if (!ownership || typeof ownership !== 'object') {
    if (row?.ownerId === null) return badge(t('pages.saleSail.unassigned'), 'warning', 'bi-person-exclamation');
    return '';
  }
  if (ownership.yours) return badge(t('pages.saleSail.ownershipYours'), 'success', 'bi-person-check');
  if (ownership.unassigned) return badge(t('pages.saleSail.unassigned'), 'warning', 'bi-person-exclamation');
  if (ownership.otherTeam) return badge(t('pages.saleSail.ownershipOtherTeam'), 'secondary', 'bi-diagram-3');
  return badge(t('pages.saleSail.ownershipColleague'), 'light', 'bi-person');
}

export function saleSailCollisionAlert(row) {
  const collision = row?.collision;
  if (!collision || !collision.message) return '';
  return renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", className: "py-2 px-3 mb-2", dataAttrs: { "data-sale-sail-collision": row?.ownership?.state || 'collision' }, contentHtml: `<div class="small">${escapeHtml(collision.message)}</div>` });
}

export function saleSailTeamFilterHtml({ id = 'sale-sail-team-filter', attr = 'data-sale-sail-team-filter', value = '', allLabel = '', unassigned = true } = {}) {
  const teams = Array.isArray(store.state.meta?.saleSailTeams) ? store.state.meta.saleSailTeams : [];
  if (!teams.length) return '';
  return `<label class="small text-body-secondary" for="${escapeHtml(id)}">${escapeHtml(t('pages.saleSail.team'))}</label>
    <select class="form-select form-select-sm" id="${escapeHtml(id)}" ${attr} aria-label="${escapeHtml(t('pages.saleSail.filterByTeamAria'))}">
      <option value=""${value === '' ? ' selected' : ''}>${escapeHtml(allLabel || t('pages.saleSail.allTeams'))}</option>
      ${unassigned ? `<option value="unassigned"${value === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.noTeam'))}</option>` : ''}
      ${teams.map((team) => `<option value="${escapeHtml(team.id)}"${value === team.id ? ' selected' : ''}>${escapeHtml(team.label || team.name || team.id)}</option>`).join('')}
    </select>`;
}

export function saleSailMailSharingModeLabel(mode) {
  const key = String(mode || 'owner_only');
  return tOptional(`domain.saleSail.mailSharingMode.${key}`) ?? (key === 'team_shared' ? 'Team shared' : (key === 'tenant_view_all' ? 'Tenant view all' : 'Owner only'));
}

export function titleCase(value) {
  return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

export function normaliseMultiline(value) {
  return String(value || '').replace(/\\r\\n|\\n|\\r/g, '\n').replace(/\r\n?/g, '\n');
}

export function sourceLabel(value) {
  const translated = value ? tOptional(`domain.saleSail.source.${value}`) : null;
  return translated ?? SOURCE_LABELS[value] ?? (value ? titleCase(value) : t('pages.problemDetail.unknown'));
}

export function money(amount, currency = '') {
  return escapeHtml(formatMoneyCode(amount, currency, { precision: 2 }));
}

export function safeDate(value, withTime = false) {
  if (!value) return '-';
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
  if (!raw) return '<span class="text-body-secondary">-</span>';
  const href = telHref(raw);
  if (!href) return escapeHtml(raw);
  return `<a class="${escapeHtml(extraClass)}" href="${escapeHtml(href)}" data-cti-tel-link>${escapeHtml(raw)}</a>`;
}

export function errorMessage(error) {
  const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields) : [];
  return fields.find(Boolean) || error?.message || t('ui.saleSailWidgets.somethingWentWrong');
}

export function showError(error, title = t('pages.groups.actionFailedTitle')) {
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
    ownerTeamId: lead.ownerTeamId || '',
  } : { currency: 'EUR', source: 'outbound_call', status: 'new', rating: 'warm', nextActionType: 'call', doNotCall: false, callAttempts: 0, campaignId: '', industry: '', website: '', city: '', country: '', companyDescription: '', ownerTeamId: defaultSaleSailTeamId(), ...presets };
  try {
    const saved = await openFormModal({
      title: lead ? t('ui.saleSailWidgets.editLeadTitle', { company: lead.companyName }) : t('ui.saleSailWidgets.newLeadTitle'),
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
      toast(lead ? t('ui.saleSailWidgets.leadUpdatedToast') : t('ui.saleSailWidgets.leadCreatedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.leadNotSavedTitle'));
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
    ownerTeamId: opportunity.ownerTeamId || '',
  } : { stage: 'prospecting', currency: 'EUR', ownerTeamId: defaultSaleSailTeamId(), ...presets };
  try {
    const saved = await openFormModal({
      title: opportunity ? t('ui.saleSailWidgets.editOpportunityTitle', { name: opportunity.name }) : t('ui.saleSailWidgets.newOpportunityTitle'),
      formName: 'sale_sail_opportunity',
      values,
      onSubmit: async (payload) => (opportunity
        ? dataSource.updateSaleSailOpportunity(opportunity.id, payload)
        : dataSource.createSaleSailOpportunity(payload)),
    });
    if (saved) {
      if (!opportunity) rememberSaleSailOpportunity(saved);
      toast(opportunity ? t('ui.saleSailWidgets.opportunityUpdatedToast') : t('ui.saleSailWidgets.opportunityCreatedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.opportunityNotSavedTitle'));
  }
}

export function opportunityPresetsFromLead(lead) {
  return {
    leadId: lead.id || '',
    name: t('ui.saleSailWidgets.opportunityNameFromLead', { company: lead.companyName || t('domain.saleSail.companyStatus.prospect'), contact: lead.contactName || t('ui.saleSailWidgets.contactFallback') }),
    companyName: lead.companyName || '',
    contactName: lead.contactName || '',
    email: lead.email || lead.contact?.email || '',
    amount: lead.estimatedValue,
    currency: lead.currency || 'EUR',
    ownerId: lead.ownerId || '',
    nextStep: lead.nextStep || '',
    notes: lead.notes || '',
    ownerTeamId: lead.ownerTeamId || defaultSaleSailTeamId(),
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
    title: t('ui.saleSailWidgets.offerTitleFromLead', { company: lead.companyName || t('domain.saleSail.companyStatus.prospect') }),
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
      title: offer ? t('ui.saleSailWidgets.editOfferDialogTitle', { title: offer.title }) : t('ui.saleSailWidgets.newOfferTitle'),
      formName: 'sale_sail_offer',
      values,
      context: Array.isArray(opportunityIds) && opportunityIds.length ? { opportunityIds } : {},
      onRenderer: (renderer) => {
        const wrap = document.createElement('div');
        wrap.className = 'row g-2 mt-1';
        const existingHtml = existingAttachments.length
          ? `<div class="small text-body-secondary mt-1" data-sale-sail-offer-existing-files>${escapeHtml(t('ui.saleSailWidgets.currentAttachments', { files: existingAttachments.map((attachment) => attachment.filename || t('ui.saleSailWidgets.attachmentFallback')).join(', ') }))}</div>`
          : '';
        wrap.innerHTML = `<div class="col-12">
          <label class="form-label tt-label" for="sale-sail-offer-pdf">${escapeHtml(t('ui.saleSailWidgets.offerPdfLabel'))} <span class="text-body-secondary fw-normal" data-sale-sail-offer-pdf-optional>${existingAttachments.length ? escapeHtml(t('ui.saleSailWidgets.replacesPdfOnSave')) : ''}</span></label>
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
              ? t('ui.saleSailWidgets.offerPdfHintRequired')
              : t('ui.saleSailWidgets.offerPdfHintOptional');
          }
          if (optionalLabel) {
            optionalLabel.textContent = existingAttachments.length
              ? t('ui.saleSailWidgets.replacesPdfOnSave')
              : (requiresPdf ? t('ui.saleSailWidgets.requiredBeforeApproval') : t('ui.saleSailWidgets.optional'));
          }
        };
        typeSelect?.addEventListener('change', syncPdfHint);
        syncPdfHint();
        input?.addEventListener('change', () => {
          const file = input.files?.[0] || null;
          if (file && !/\.pdf$/i.test(file.name || '')) {
            toast(t('ui.saleSailWidgets.choosePdfToast'), { type: 'warning', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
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
      toast(offer ? t('ui.saleSailWidgets.offerUpdatedToast') : t('ui.saleSailWidgets.offerSavedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.offerNotSavedTitle'));
  }
}

export function openApprovalDecisionModal({ title, intro = '', noteLabel = t('ui.saleSailWidgets.noteLabel'), requireNote = false, submitLabel = t('ui.saleSailWidgets.approveButton'), onSubmit }) {
  const controller = openModal({
    title,
    bodyHtml: `<div data-sale-sail-decision-modal>
      ${intro ? `<p class="small text-body-secondary">${escapeHtml(intro)}</p>` : ''}
      <label class="form-label small" for="sale-sail-decision-note">${escapeHtml(noteLabel)}${requireNote ? ' <span class="text-danger" aria-hidden="true">*</span>' : ` <span class="text-body-secondary fw-normal">${escapeHtml(t('ui.saleSailWidgets.optional'))}</span>`}</label>
      <textarea class="form-control" id="sale-sail-decision-note" rows="3" maxlength="1000" data-sale-sail-decision-note placeholder="${escapeHtml(requireNote ? t('ui.saleSailWidgets.decisionNoteRequiredPlaceholder') : t('ui.saleSailWidgets.decisionNoteOptionalPlaceholder'))}"></textarea>
      <div class="small text-danger mt-1 d-none" data-sale-sail-decision-error role="alert"></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.problemDetail.actionCancel'))}</button><button type="button" class="btn btn-primary" data-sale-sail-decision-submit>${escapeHtml(submitLabel)}</button>`,
  });
  const noteEl = controller.el.querySelector('[data-sale-sail-decision-note]');
  const errorEl = controller.el.querySelector('[data-sale-sail-decision-error]');
  const button = controller.el.querySelector('[data-sale-sail-decision-submit]');
  button?.addEventListener('click', async () => {
    const note = noteEl?.value?.trim() || '';
    if (requireNote && !note) {
      if (errorEl) { errorEl.textContent = t('ui.saleSailWidgets.decisionNoteRequiredMessage'); errorEl.classList.remove('d-none'); }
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
      title: campaign ? t('ui.saleSailWidgets.editCampaignDialogTitle', { name: campaign.name }) : t('ui.saleSailWidgets.newCampaignTitle'),
      formName: 'sale_sail_campaign',
      values,
      onSubmit: async (payload) => (campaign
        ? dataSource.updateSaleSailCampaign(campaign.id, payload)
        : dataSource.createSaleSailCampaign(payload)),
    });
    if (saved) {
      toast(campaign ? t('ui.saleSailWidgets.campaignUpdatedToast') : t('ui.saleSailWidgets.campaignCreatedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.campaignNotSavedTitle'));
  }
}

export async function renderCampaigns(shell) {
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const data = await dataSource.listSaleSailCampaigns();
    const campaigns = Array.isArray(data.items) ? data.items : [];
    shell.setHeader({
      title: t('ui.saleSailWidgets.campaignsTitle'),
      subtitle: t('ui.saleSailWidgets.campaignsSubtitle'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-campaign><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.newCampaignButton'))}</button>` : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-campaigns>
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: t('ui.saleSailWidgets.campaignsIntro') })}
      ${campaigns.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="sale-sail-campaigns-table" aria-label="${escapeHtml(t('ui.saleSailWidgets.campaignsTitle'))}"></table></div></section>` : renderEmptyState({ title: t('ui.saleSailWidgets.noCampaignsYet') })}
    </div>`;
    if (campaigns.length) {
      initDataTable('#sale-sail-campaigns-table', {
        data: campaigns,
        tableClass: 'tt-table-stack',
        entityLabel: t('ui.saleSailWidgets.campaignsEntity'),
        searchPlaceholder: t('ui.saleSailWidgets.searchCampaignsPlaceholder'),
        pagination: campaigns.length > 10,
        columns: [
          {
            field: 'name', title: t('ui.saleSailWidgets.campaignColumnTitle'), sortable: true,
            formatter: (value, campaign) => `<div data-sale-sail-campaign="${escapeHtml(campaign.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><span class="fw-semibold">${escapeHtml(campaign.name)}</span>${campaign.product ? badge(campaign.product, 'primary', 'bi-box') : ''}</div>${badge(t('ui.saleSailWidgets.campaignLeadCounts', { open: String(Number(campaign.openLeadCount ?? 0)), total: String(Number(campaign.leadCount ?? 0)) }), 'light')}<div class="small text-body-secondary mt-1">${campaign.context ? escapeHtml(campaign.context) : escapeHtml(t('ui.saleSailWidgets.noCampaignContext'))}</div></div>`,
          },
          {
            field: 'keyMessages', title: t('ui.saleSailWidgets.keyMessagesColumnTitle'), sortable: false,
            formatter: (value, campaign) => `<div class="small">${campaign.keyMessages ? `<div><strong>${escapeHtml(t('ui.saleSailWidgets.keyPrefix'))}</strong> ${escapeHtml(campaign.keyMessages)}</div>` : ''}${campaign.objectionHandling ? `<div class="text-body-secondary"><strong>${escapeHtml(t('ui.saleSailWidgets.objectionsPrefix'))}</strong> ${escapeHtml(campaign.objectionHandling)}</div>` : ''}</div>`,
          },
          {
            field: 'callScript', title: t('ui.saleSailWidgets.callScriptColumnTitle'), sortable: false,
            formatter: (value, campaign) => `<div class="small">${campaign.callScript ? `<details><summary class="fw-semibold tt-cursor-pointer" >${escapeHtml(t('ui.saleSailWidgets.callScriptSummary'))}</summary><div class="mt-1 tt-pre-wrap" >${escapeHtml(normaliseMultiline(campaign.callScript))}</div></details>` : `<span class="text-body-secondary">${escapeHtml(t('ui.saleSailWidgets.noBaseScript'))}</span>`}${Array.isArray(campaign.materials) && campaign.materials.length ? `<div class="mt-1"><strong>${escapeHtml(t('ui.saleSailWidgets.materialsPrefix'))}</strong> ${campaign.materials.map((m) => m.url ? `<a class="me-2" href="${escapeHtml(m.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(m.label || m.url)}</a>` : `<span class="me-2">${escapeHtml(m.label || '')}</span>`).join('')}</div>` : ''}</div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 96, formatter: (value, campaign) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-campaign="${escapeHtml(campaign.id)}" title="${escapeHtml(t('ui.saleSailWidgets.editCampaignAction'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button> <button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-campaign="${escapeHtml(campaign.id)}" title="${escapeHtml(t('ui.saleSailWidgets.deleteCampaignAction'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>` }] : []),
        ],
      });
    }
    const byId = new Map(campaigns.map((campaign) => [campaign.id, campaign]));
    shell.actionsEl.querySelector('[data-sale-sail-new-campaign]')?.addEventListener('click', () => openCampaignModal(null, draw));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-campaign]').forEach((btn) => btn.addEventListener('click', () => openCampaignModal(byId.get(btn.getAttribute('data-sale-sail-edit-campaign')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-campaign]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-delete-campaign');
      confirmAndDelete({ title: t('ui.saleSailWidgets.deleteCampaignAction'), message: t('ui.saleSailWidgets.deleteCampaignConfirmMessage'), action: () => dataSource.deleteSaleSailCampaign(id), done: draw });
    }));
  };
  await draw();
}

export async function openActivityModal(defaults, onSaved) {
  try {
    const saved = await openFormModal({
      title: t('ui.saleSailWidgets.logActivityTitle'),
      formName: 'sale_sail_activity',
      values: { type: 'call', direction: 'outbound', ...(defaults || {}) },
      onSubmit: async (payload) => dataSource.createSaleSailActivity(payload),
    });
    if (saved) {
      toast(t('ui.saleSailWidgets.activityLoggedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.activityNotLoggedTitle'));
  }
}

export async function openCompanyModal(company, onSaved) {
  try {
    const saved = await openFormModal({
      title: company ? t('pages.routing.editModalTitle', { name: company.name }) : t('ui.saleSailWidgets.newCompanyTitle'),
      formName: 'sale_sail_company',
      values: company ? {
        name: company.name, status: company.status, website: company.website, industry: company.industry,
        phone: company.phone, city: company.city, country: company.country, description: company.description,
        ownerTeamId: company.ownerTeamId || '',
      } : { status: 'prospect', ownerTeamId: defaultSaleSailTeamId() },
      onSubmit: async (payload) => (company ? dataSource.updateSaleSailCompany(company.id, payload) : dataSource.createSaleSailCompany(payload)),
    });
    if (saved) {
      toast(company ? t('ui.saleSailWidgets.companyUpdatedToast') : t('ui.saleSailWidgets.companyCreatedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.companyNotSavedTitle'));
  }
}

export async function openContactModal(contact, onSaved) {
  try {
    const saved = await openFormModal({
      title: contact ? t('pages.routing.editModalTitle', { name: contact.name }) : t('ui.saleSailWidgets.newContactTitle'),
      formName: 'sale_sail_contact',
      values: contact ? {
        companyId: contact.companyId || '', name: contact.name, email: contact.email,
        phone: contact.phone, jobTitle: contact.jobTitle, notes: contact.notes,
        ownerTeamId: contact.ownerTeamId || '',
      } : { ownerTeamId: defaultSaleSailTeamId() },
      onSubmit: async (payload) => (contact ? dataSource.updateSaleSailContact(contact.id, payload) : dataSource.createSaleSailContact(payload)),
    });
    if (saved) {
      toast(contact ? t('ui.saleSailWidgets.contactUpdatedToast') : t('ui.saleSailWidgets.contactCreatedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
      if (typeof onSaved === 'function') await onSaved(saved);
    }
  } catch (error) {
    showError(error, t('ui.saleSailWidgets.contactNotSavedTitle'));
  }
}

export async function confirmAndDelete({ title, message, action, done }) {
  const ok = await confirmDialog({ title, message, confirmLabel: t('catalogue.fields.delete'), variant: 'danger' });
  if (!ok) return;
  try {
    await action();
    toast(t('ui.saleSailWidgets.deletedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailTitle') });
    if (typeof done === 'function') await done();
  } catch (error) {
    showError(error, t('pages.routing.deleteFailedTitle'));
  }
}

// --- Shared HTML fragments --------------------------------------------------

export function actionTypeLabel(value) {
  const match = ACTION_TYPES.find(([key]) => key === value);
  const translated = value ? tOptional(`domain.saleSail.action.${value}`) : null;
  return translated ?? (match ? match[1] : (value ? titleCase(value) : t('ui.saleSailWidgets.nextActionFallback')));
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
    const optionHtml = `${!field.required && !hasCurrent ? '<option value="">-</option>' : (!hasCurrent ? `<option value="">${escapeHtml(t('ui.saleSailWidgets.selectPlaceholder'))}</option>` : '')}${options.map((option) => {
      const optValue = typeof option === 'object' ? option.value : option;
      const optLabel = typeof option === 'object' ? (option.label || option.value) : option;
      const display = field.key === 'lead.nextActionType' ? actionTypeLabel(String(optValue)) : titleCase(String(optLabel));
      return `<option value="${escapeHtml(String(optValue))}" ${String(optValue) === String(value) ? 'selected' : ''}>${escapeHtml(display)}</option>`;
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

export function checklistHtml(state, { readonly = false, attrs = '', label = t('ui.saleSailWidgets.prepAssistantDefault') } = {}) {
  const items = catalogSaleSailChecklistItems(Array.isArray(state?.items) ? state.items : []);
  const done = Number(state?.done ?? 0);
  const total = Number(state?.total ?? items.length);
  const complete = Boolean(state?.complete);
  const listHtml = items.map((item) => {
    const id = `sale-step-${String(attrs || 'x').replace(/[^a-z0-9_-]/gi, '')}-${item.id}`;
    return `<button type="button" class="btn btn-sm text-start d-flex align-items-center gap-2 ${item.done ? 'btn-success' : 'btn-outline-secondary'}" id="${escapeHtml(id)}" data-sale-sail-checklist-edit="${escapeHtml(item.id)}" data-sale-sail-checklist-step="${escapeHtml(item.id)}" data-sale-sail-checklist-item="${escapeHtml(item.id)}" aria-pressed="${item.done ? 'true' : 'false'}" title="${escapeHtml(item.hint || item.label || '')}" ${readonly ? 'disabled' : ''}>
      <i class="bi ${item.done ? 'bi-check-circle-fill' : 'bi-circle'}" aria-hidden="true"></i>
      <span class="flex-grow-1 min-w-0">${escapeHtml(item.label)}</span>
      ${item.id === state.next && !complete ? `<span class="badge text-bg-primary">${escapeHtml(t('pages.i18n.next'))}</span>` : ''}
    </button>`;
  }).join('');
  return `<section class="tt-card mb-3" data-sale-sail-assistant>
    <div class="tt-card-body py-2">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>${escapeHtml(label)}</h2>
        ${badge(complete ? t('domain.workItem.status.done') : `${done}/${total}`, complete ? 'success' : 'primary', complete ? 'bi-check-circle' : 'bi-list-check')}
      </div>
      <div class="d-grid gap-1 tt-sale-checklist" data-sale-sail-checklist>${listHtml || `<div class="text-body-secondary small">${escapeHtml(t('ui.saleSailWidgets.noChecklistSteps'))}</div>`}</div>
    </div>
  </section>`;
}

export function openChecklistStepModal({ item: rawItem, attrs = '', onSave, onReopen = null }) {
  const item = catalogSaleSailChecklistItem(rawItem);
  const fields = Array.isArray(item.fields) ? item.fields : [];
  const controller = openModal({
    title: item.label || t('ui.saleSailWidgets.preparationStepTitle'),
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-checklist-modal>
      ${item.hint ? `<p class="small text-body-secondary">${escapeHtml(item.hint)}</p>` : ''}
      ${fields.length ? `<div class="row g-2">${fields.map((field) => checklistFieldHtml(item, field, false, `modal-${attrs}-${item.id}`)).join('')}</div>` : `<p class="small text-body-secondary">${escapeHtml(t('ui.saleSailWidgets.noExtraStepDetails'))}</p>`}
      <div class="form-text mt-2">${escapeHtml(t('ui.saleSailWidgets.checklistSaveHint'))}</div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>
      ${item.done && typeof onReopen === 'function' ? `<button type="button" class="btn btn-outline-warning" data-sale-sail-checklist-modal-reopen><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.reopenStepButton'))}</button>` : ''}
      <button type="button" class="btn btn-primary" data-sale-sail-checklist-modal-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.saveStepButton'))}</button>`,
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
      showError(error, t('ui.saleSailWidgets.checklistStepNotSavedTitle'));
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
      showError(error, t('ui.saleSailWidgets.checklistStepNotReopenedTitle'));
    }
  });
  controller.show();
}

export function activitiesHtml(activities, { showLinks = true } = {}) {
  if (!Array.isArray(activities) || !activities.length) {
    return renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('ui.saleSailWidgets.noActivitiesYet')) });
  }
  return `<div class="list-group list-group-flush" data-sale-sail-activities>${activities.map((activity) => {
    const icon = ACTIVITY_ICONS[activity.type] || 'bi-journal-text';
    const linked = showLinks
      ? [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(saleSailLeadLabel(activity.leadId))}</a>` : '',
        activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(saleSailOpportunityLabel(activity.opportunityId))}</a>` : ''].filter(Boolean).join(' - ')
      : '';
    return `<article class="list-group-item tt-sale-activity px-0" data-sale-sail-activity="${escapeHtml(activity.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            ${renderChip({ contentHtml: `<i class="bi ${icon} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}` })}
            ${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}
            ${activity.done ? badge(t('domain.workItem.status.done'), 'success', 'bi-check2') : badge(t('domain.improvement.action.open'), 'warning', 'bi-hourglass')}
            ${activity.source === 'inbound_email' ? badge(t('domain.saleSail.source.inbound_email'), 'info', 'bi-envelope-arrow-down') : ''}
          </div>
          <div class="fw-semibold">${escapeHtml(activity.subject)}</div>
          ${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body tt-pre-wrap" >${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}
          <div class="small text-body-secondary mt-1">${safeDate(activity.createdAt, true)}${linked ? ` - ${linked}` : ''}${activity.dueAt ? ` - ${escapeHtml(t('ui.saleSailWidgets.activityDueInline', { date: safeDate(activity.dueAt) }))}` : ''}${activity.completedAt ? ` - ${escapeHtml(t('ui.saleSailWidgets.activityCompletedInline', { date: safeDate(activity.completedAt, true) }))}` : ''}</div>
        </div>
        <div class="d-flex flex-wrap gap-1 align-items-start">
          ${!activity.done ? `<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-complete-activity="${escapeHtml(activity.id)}" title="${escapeHtml(t('ui.saleSailWidgets.markCompleteTitle'))}"><i class="bi bi-check2" aria-hidden="true"></i></button>` : ''}
          ${canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] }) ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-activity="${escapeHtml(activity.id)}" title="${escapeHtml(t('ui.saleSailWidgets.deleteActivityTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}
        </div>
      </div>
    </article>`;
  }).join('')}</div>`;
}

export function offerPermissions(offer, canManage = false) {
  if (offer && offer.access && typeof offer.access === 'object' && !Array.isArray(offer.access)) {
    return {
      canEdit: canOperation('sale_sail_offer', 'update', offer),
      canDelete: canOperation('sale_sail_offer', 'delete', offer),
      canSubmit: canOperation('sale_sail_offer', 'submit', offer),
      canApprove: canOperation('sale_sail_offer', 'approve', offer),
      canRequestChanges: canOperation('sale_sail_offer', 'request_changes', offer),
      canSendOffer: canOperation('sale_sail_offer', 'send', offer),
      canMarkAccepted: canOperation('sale_sail_offer', 'mark_accepted', offer),
      canMarkDeclined: canOperation('sale_sail_offer', 'mark_declined', offer),
      canSupersede: canOperation('sale_sail_offer', 'supersede', offer),
      selfApprovalSole: Boolean(offer.access.self_approval_sole),
      selfApprovalBlocked: Boolean(offer.access.self_approval_blocked),
    };
  }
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

export function offersCardHtml(offers, { canManage = false, canApprove = false, leadId = '', opportunityId = '', heading = t('ui.saleSailWidgets.offersHeadingDefault'), showNew = true } = {}) {
  const items = Array.isArray(offers) ? offers : [];
  const latest = items[0] || null;
  const list = items.map((offer) => {
    const perms = offerPermissions(offer, canManage);
    const status = String(offer.status || 'draft');
    const actions = [];
    if (perms.canSubmit) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-submit-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.submitForApprovalTitle'))}"><i class="bi bi-send-check me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.submitForApprovalButton'))}</button>`);
    if (perms.canApprove) actions.push(`<button type="button" class="btn btn-success btn-sm" data-sale-sail-approve-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.approveOfferTitle'))}"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.approveButton'))}</button>`);
    if (perms.canRequestChanges) actions.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-request-changes-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.requestChanges'))}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.requestChanges'))}</button>`);
    if (perms.canSendOffer) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-send-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.sendOfferTooltip'))}"><i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.sendOfferButton'))}</button>`);
    if (perms.canMarkAccepted) actions.push(`<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-offer-status="accepted" data-sale-sail-offer-id="${escapeHtml(offer.id)}">${escapeHtml(t('ui.saleSailWidgets.markAcceptedButton'))}</button>`);
    if (perms.canMarkDeclined) actions.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-offer-status="declined" data-sale-sail-offer-id="${escapeHtml(offer.id)}">${escapeHtml(t('ui.saleSailWidgets.markDeclinedButton'))}</button>`);
    if (perms.canSupersede) actions.push(`<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-offer-status="superseded" data-sale-sail-offer-id="${escapeHtml(offer.id)}">${escapeHtml(t('ui.saleSailWidgets.supersedeButton'))}</button>`);
    if (perms.canEdit) actions.push(`<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.editOfferTitle'))}" aria-label="${escapeHtml(t('ui.saleSailWidgets.editOfferAria', { title: offer.title || '' }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>`);
    if (perms.canDelete) actions.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-offer="${escapeHtml(offer.id)}" title="${escapeHtml(t('ui.saleSailWidgets.deleteOfferTitle'))}" aria-label="${escapeHtml(t('ui.saleSailWidgets.deleteOfferAria', { title: offer.title || '' }))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>`);
    const approvalBits = [];
    if (offer.submittedByName) approvalBits.push(`${escapeHtml(t('ui.saleSailWidgets.submittedBy', { name: offer.submittedByName }))}${offer.submittedAt ? ` - ${safeDate(offer.submittedAt, true)}` : ''}`);
    if (offer.decidedByName) approvalBits.push(`${escapeHtml(t(status === 'changes_requested' ? 'ui.saleSailWidgets.changesRequestedBy' : 'ui.saleSailWidgets.decidedBy', { name: offer.decidedByName }))}${offer.decidedAt ? ` - ${safeDate(offer.decidedAt, true)}` : ''}`);
    if (offer.sentAt) approvalBits.push(`${escapeHtml(t('ui.saleSailWidgets.emailedSummary'))}${offer.recipientEmail ? ` ${escapeHtml(t('ui.saleSailWidgets.emailedTo', { email: offer.recipientEmail }))}` : ''}${offer.sentByName ? ` ${escapeHtml(t('ui.saleSailWidgets.emailedBy', { name: offer.sentByName }))}` : ''} - ${safeDate(offer.sentAt, true)}`);
    if (offer.selfApproved) approvalBits.push(t('ui.saleSailWidgets.selfApprovedNote'));
    if (status === 'pending_approval' && perms.selfApprovalSole) approvalBits.push(t('ui.saleSailWidgets.soleApproverNote'));
    if (status === 'pending_approval' && perms.selfApprovalBlocked) approvalBits.push(t('ui.saleSailWidgets.otherApproverNote'));
    return `<article class="list-group-item tt-sale-activity px-0" data-sale-sail-offer="${escapeHtml(offer.id)}" data-offer-status="${escapeHtml(status)}">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="fw-semibold">${escapeHtml(offer.title || t('ui.saleSailWidgets.offerFallback'))}</span>
          ${badge(saleSailOfferTypeLabel(offer.offerType), offer.offerType === 'preliminary' ? 'info' : 'secondary', 'bi-tag')}
          ${renderDecoration(saleSailOfferStatusBadge({ status }))}
          ${offer.mailStatus ? renderDecoration(saleSailOfferMailBadge(offer.mailStatus)) : ''}
          ${offer.opportunityName ? `<span class="small text-body-secondary">${escapeHtml(offer.opportunityName)}</span>` : ''}
        </div>
        <div class="fs-5 fw-semibold">${money(offer.amount, offer.currency)}</div>
        ${offer.bodyText ? `<div class="small mt-1" data-sale-sail-offer-wording><span class="text-body-secondary">${escapeHtml(t('ui.saleSailWidgets.wordingLabel'))}</span> <span class="tt-pre-wrap">${escapeHtml(normaliseMultiline(offer.bodyText))}</span></div>` : ''}
        ${Array.isArray(offer.attachments) && offer.attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-offer-attachments>${offer.attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-offer-attachment="${escapeHtml(attachment.id || '')}" title="${escapeHtml(t('ui.saleSailWidgets.downloadAttachmentTitle', { filename: attachment.filename || t('ui.saleSailWidgets.attachmentFallback') }))}"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || t('ui.saleSailWidgets.attachmentFallback'))}</button>`).join('')}</div>` : ''}
        ${offer.notes ? `<div class="small text-body-secondary mt-1 tt-pre-wrap" >${escapeHtml(normaliseMultiline(offer.notes))}</div>` : ''}
        ${offer.mailError ? renderAlert({ tone: "danger", icon: null, role: "alert", className: "py-1 px-2 mt-1 mb-0", dataAttrs: { "data-sale-sail-offer-mail-error": "" }, contentHtml: escapeHtml(t('ui.saleSailWidgets.emailDeliveryFailed', { error: offer.mailError })) }) : ''}
        ${approvalBits.length ? `<div class="small text-body-secondary mt-1" data-sale-sail-offer-delivery>${approvalBits.join(' - ')}</div>` : ''}
        ${offer.decisionNote ? `<div class="small mt-1 p-2 rounded ${status === 'changes_requested' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-body-tertiary'}" data-sale-sail-offer-decision-note><strong>${escapeHtml(t('ui.saleSailWidgets.reviewNoteLabel'))}</strong> ${escapeHtml(normaliseMultiline(offer.decisionNote))}</div>` : ''}
        <div class="small text-body-secondary mt-1">${escapeHtml(t('ui.saleSailWidgets.recordedAt', { date: safeDate(offer.createdAt, true) }))}${offer.updatedAt && offer.updatedAt !== offer.createdAt ? ` - ${escapeHtml(t('ui.saleSailWidgets.updatedAt', { date: safeDate(offer.updatedAt, true) }))}` : ''}${offer.ownerId === null ? ` - ${escapeHtml(t('pages.problemDetail.unassigned'))}` : (offer.ownerName ? ` - ${escapeHtml(t('ui.saleSailWidgets.ownerInline', { name: offer.ownerName }))}` : '')}${offer.leadId && !leadId ? ` - ${escapeHtml(saleSailLeadLabel(offer.leadId, ''))}` : ''}</div>
      </div>
      ${actions.length ? `<div class="d-flex flex-wrap gap-1 align-items-start justify-content-end">${actions.join('')}</div>` : ''}
    </div>
  </article>`;
  }).join('');
  return `<div class="tt-card mb-3" data-sale-sail-offers>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-tags me-1" aria-hidden="true"></i>${escapeHtml(heading)}${latest ? ` ${renderChip({ contentHtml: escapeHtml(t('ui.saleSailWidgets.latestOffer', { amount: money(latest.amount, latest.currency) })) })}` : ''}</h2>
        ${canManage && showNew ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-offer data-lead-id="${escapeHtml(leadId)}" data-opportunity-id="${escapeHtml(opportunityId)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.newOfferButton'))}</button>` : ''}
      </div>
      <p class="small text-body-secondary mb-2">${escapeHtml(t('ui.saleSailWidgets.offersIntro', { scope: opportunityId ? t('ui.saleSailWidgets.offersScopeLeadAndOpportunity') : t('ui.saleSailWidgets.offersScopeLead') }))}</p>
      ${items.length ? `<div class="list-group list-group-flush" data-sale-sail-offer-list>${list}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('ui.saleSailWidgets.noOffersYet')) })}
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
      title: t('ui.saleSailWidgets.deleteOfferTitle'),
      message: t('ui.saleSailWidgets.deleteOfferConfirmMessage', { title: offer.title || t('ui.saleSailWidgets.priceOfferFallback'), currency: offer.currency || '', amount: Number(offer.amount ?? 0).toFixed(2) }),
      action: () => dataSource.deleteSaleSailOffer(offer.id),
      done: redraw,
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-submit-offer]').forEach((btn) => btn.addEventListener('click', async () => {
    const id = btn.getAttribute('data-sale-sail-submit-offer');
    btn.disabled = true;
    try {
      await dataSource.submitSaleSailOffer(id);
      toast(t('ui.saleSailWidgets.offerSubmittedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, t('ui.saleSailWidgets.offerNotSubmittedTitle'));
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-approve-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-approve-offer'));
    if (!offer) return;
    const recipientNote = offer.recipientEmail
      ? ` ${t('ui.saleSailWidgets.approveRecipientNote', { email: offer.recipientEmail })}`
      : ` ${t('ui.saleSailWidgets.approveNoRecipientNote')}`;
    openApprovalDecisionModal({
      title: t('ui.saleSailWidgets.approveOfferDialogTitle', { title: offer.title || t('ui.saleSailWidgets.priceOfferFallback') }),
      intro: t('ui.saleSailWidgets.approveOfferIntro', { amount: money(offer.amount, offer.currency), target: offer.opportunityName || saleSailLeadLabel(offer.leadId, t('ui.saleSailWidgets.thisLeadFallback')), note: recipientNote }),
      noteLabel: t('ui.saleSailWidgets.approvalNoteLabel'),
      requireNote: false,
      submitLabel: t('ui.saleSailWidgets.approveOfferTitle'),
      onSubmit: async (note) => {
        await dataSource.approveSaleSailOffer(offer.id, { decisionNote: note });
        toast(t('ui.saleSailWidgets.offerApprovedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
        await redraw();
      },
    });
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-request-changes-offer]').forEach((btn) => btn.addEventListener('click', () => {
    const offer = byId.get(btn.getAttribute('data-sale-sail-request-changes-offer'));
    if (!offer) return;
    openApprovalDecisionModal({
      title: t('ui.saleSailWidgets.requestChangesDialogTitle', { title: offer.title || t('ui.saleSailWidgets.priceOfferFallback') }),
      intro: t('ui.saleSailWidgets.requestChangesIntro'),
      noteLabel: t('ui.saleSailWidgets.whatNeedsToChangeLabel'),
      requireNote: true,
      submitLabel: t('ui.saleSailWidgets.requestChanges'),
      onSubmit: async (note) => {
        await dataSource.requestChangesSaleSailOffer(offer.id, { decisionNote: note });
        toast(t('ui.saleSailWidgets.changesRequestedToast'), { type: 'info', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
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
      showError(error, t('ui.saleSailWidgets.downloadFailedTitle'));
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
      const queuedMessage = offer.recipientEmail
        ? t('ui.saleSailWidgets.offerEmailQueuedTo', { email: offer.recipientEmail })
        : t('ui.saleSailWidgets.offerEmailQueued');
      toast(queuedMessage, { type: 'success', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, t('ui.saleSailWidgets.offerNotSentTitle'));
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-offer-status]').forEach((btn) => btn.addEventListener('click', async () => {
    const id = btn.getAttribute('data-sale-sail-offer-id');
    const status = btn.getAttribute('data-sale-sail-offer-status') || '';
    if (!id || !status) return;
    btn.disabled = true;
    try {
      await dataSource.updateSaleSailOffer(id, { status });
      toast(t('ui.saleSailWidgets.offerMarkedStatus', { status: titleCase(status) }), { type: 'success', title: t('ui.saleSailWidgets.saleSailOffersTitle') });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, t('ui.saleSailWidgets.offerStatusNotChangedTitle'));
    }
  }));
}

// --- Sale Sail mail ---------------------------------------------------------

export function splitMailAddresses(value) {
  return String(value || '').split(/[,;\s]+/).map((part) => part.trim()).filter(Boolean);
}

export function mailMessagePermissions(message, canSend = false) {
  if (message && message.access && typeof message.access === 'object' && !Array.isArray(message.access)) {
    return {
      canEdit: canOperation('sale_sail_mail_message', 'update', message),
      canSend: canOperation('sale_sail_mail_message', 'send', message),
      canRetry: canOperation('sale_sail_mail_message', 'retry', message),
    };
  }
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
  if (perms.canEdit) actions.push(`<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-edit-draft="${escapeHtml(message.id || '')}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.editDraftButton'))}</button>`);
  if (perms.canSend) actions.push(`<button type="button" class="btn btn-primary btn-sm" data-sale-sail-mail-send="${escapeHtml(message.id || '')}"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.sendEmailButton'))}</button>`);
  if (perms.canRetry || (canSend && message.status === 'failed' && direction === 'outbound')) actions.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-mail-retry="${escapeHtml(message.id || '')}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.retryDeliveryButton'))}</button>`);
  const statusText = direction === 'inbound'
    ? t('domain.saleSail.mailStatus.received')
    : t(`domain.saleSail.mailStatus.${status === 'draft' ? 'draft' : (status === 'queued' || status === 'leased' ? 'queued' : (status === 'failed' ? 'failed' : 'sent'))}`);
  return `<article class="border rounded p-2 mb-2${direction === 'inbound' ? ' bg-body-tertiary' : ''}" data-sale-sail-mail-message="${escapeHtml(message.id || '')}" data-mail-direction="${escapeHtml(direction)}" data-mail-status="${escapeHtml(status)}">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
      <div class="small"><span class="fw-semibold">${escapeHtml(statusText)}</span> - ${escapeHtml(sender)}${recipients ? ` -> ${escapeHtml(recipients)}` : ''}</div>
      <div class="d-flex flex-wrap align-items-center gap-1">${renderDecoration(saleSailMailStatusBadge(status))}<span class="small text-body-secondary">${safeDate(message.createdAt || message.receivedAt || message.sentAt, true)}</span></div>
    </div>
    ${message.subject ? `<div class="small fw-semibold mb-1">${escapeHtml(message.subject)}</div>` : ''}
    <div class="small mb-1 tt-pre-wrap"  data-sale-sail-mail-body>${escapeHtml(normaliseMultiline(message.bodyText || ''))}</div>
    ${message.error ? renderAlert({ tone: "danger", icon: null, role: "alert", className: "py-1 px-2 mb-2", contentHtml: `${escapeHtml(message.error)}` }) : ''}
    ${attachments.length ? `<div class="d-flex flex-wrap gap-2 mt-1" data-sale-sail-mail-attachments>${attachments.map((attachment) => `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-mail-attachment="${escapeHtml(attachment.id || '')}" title="${escapeHtml(t('ui.saleSailWidgets.downloadAttachmentTitle', { filename: attachment.filename || t('ui.saleSailWidgets.attachmentFallback') }))}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>${escapeHtml(attachment.filename || t('ui.saleSailWidgets.attachmentFallback'))}</button>`).join('')}</div>` : ''}
    ${actions.length ? `<div class="d-flex flex-wrap gap-1 mt-2">${actions.join('')}</div>` : ''}
  </article>`;
}

export function mailThreadsHtml(threads, { canSend = false, showLinks = false } = {}) {
  const list = Array.isArray(threads) ? threads : [];
  if (!list.length) return renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('ui.saleSailWidgets.noMailYet')) });
  return `<div class="d-grid gap-3" data-sale-sail-mail-thread-list>${list.map((thread) => {
    const messages = Array.isArray(thread.messages) ? thread.messages : [];
    const canCompose = thread.access
      ? canOperation('sale_sail_mail_thread', 'compose', thread)
      : canSend;
    return `<section class="border rounded p-2" data-sale-sail-mail-thread="${escapeHtml(thread.id || '')}">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
        <div>
          <div class="fw-semibold">${escapeHtml(thread.subject || t('ui.saleSailWidgets.noSubjectFallback'))}</div>
          <div class="small text-body-secondary">${escapeHtml(t(messages.length === 1 ? 'ui.saleSailWidgets.threadMessageCountOne' : 'ui.saleSailWidgets.threadMessageCountMany', { count: String(messages.length) }))}${thread.lastMessageAt ? ` - ${escapeHtml(t('ui.saleSailWidgets.threadLastMessageInline', { date: safeDate(thread.lastMessageAt, true) }))}` : ''}${thread.ownerName ? ` - ${escapeHtml(thread.ownerName)}` : (thread.ownerId === null ? ` - ${escapeHtml(t('pages.problemDetail.unassigned'))}` : '')}</div>
          <div class="d-flex flex-wrap gap-1 mt-1">${saleSailOwnershipBadge({ ownership: thread.ownership, ownerId: thread.ownerId })}${saleSailTeamBadge(thread)}${thread.sharingMode ? badge(saleSailMailSharingModeLabel(thread.sharingMode), 'secondary', 'bi-shield-lock') : ''}</div>
        </div>
        ${canCompose ? `<div class="d-flex flex-wrap gap-1"><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-reply="${escapeHtml(thread.id || '')}" data-sale-sail-mail-compose-thread><i class="bi bi-reply me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.replyButton'))}</button><button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-mail-forward="${escapeHtml(thread.id || '')}" data-sale-sail-mail-compose-thread><i class="bi bi-forward me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.forwardButton'))}</button></div>` : ''}
      </div>
      ${messages.map((message) => mailMessageHtml(message, { canSend })).join('') || `<div class="small text-body-secondary">${escapeHtml(t('ui.saleSailWidgets.noThreadMessages'))}</div>`}
    </section>`;
  }).join('')}</div>`;
}

export function mailComposeHtml({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '' } = {}) {
  const accounts = Array.isArray(settings.outboundAccounts) ? settings.outboundAccounts : [];
  const defaultAccount = draft?.accountId || settings.defaultAccountId || (accounts[0]?.id || '');
  const toDefault = draft ? (Array.isArray(draft.toEmails) ? draft.toEmails.join(', ') : '') : (mode === 'new' ? (lead?.email || lead?.contact?.email || '') : (replyMessage?.direction === 'inbound' ? (replyMessage.fromEmail || '') : (lead?.email || '')));
  const ccDefault = draft && Array.isArray(draft.ccEmails) ? draft.ccEmails.join(', ') : '';
  const subjectSource = thread?.subject || replyMessage?.subject || '';
  const subject = draft ? (draft.subject || '') : (prefillSubject !== '' ? prefillSubject : (mode === 'reply' ? `${t('ui.saleSailWidgets.replySubjectPrefix')}${subjectSource.replace(/^(re:\s*)+/i, '')}` : (mode === 'forward' ? `${t('ui.saleSailWidgets.forwardSubjectPrefix')}${subjectSource}` : '')));
  const forwardFrom = replyMessage ? (replyMessage.fromName ? `${replyMessage.fromName} <${replyMessage.fromEmail}>` : replyMessage.fromEmail) : '';
  const bodyDefault = draft ? (draft.bodyText || '') : (prefillBody !== '' ? prefillBody : (mode === 'forward' && replyMessage ? `\n\n${t('ui.saleSailWidgets.forwardHeader')}\n${t('ui.saleSailWidgets.forwardFrom', { from: forwardFrom })}\n${t('ui.saleSailWidgets.forwardSubject', { subject: replyMessage.subject || '' })}\n\n${normaliseMultiline(replyMessage.bodyText || '')}` : (mode === 'reply' && replyMessage ? `\n\n${t('ui.saleSailWidgets.replyAttribution', { date: formatDateTime(replyMessage.createdAt || replyMessage.receivedAt || '', browserTimeZone()), email: replyMessage.fromEmail || '' })}\n${normaliseMultiline(replyMessage.bodyText || '').split('\n').map((line) => `> ${line}`).join('\n')}` : '')));
  const existingAttachments = draft && Array.isArray(draft.attachments) ? draft.attachments : [];
  const meEmail = String(store.state.user?.email || '').trim();
  return `<div data-sale-sail-mail-compose>
    <p class="small text-body-secondary mb-2"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.composeIntro'))}</p>
    ${accounts.length ? '' : renderAlert({ tone: "warning", icon: null, role: "alert", contentHtml: t('ui.saleSailWidgets.noOutboundAccountAlert') })}
    <form data-sale-sail-mail-compose-form novalidate>
      <div class="row g-2">
        <div class="col-12 col-md-5"><label class="form-label small" for="sale-sail-mail-account">${escapeHtml(t('ui.saleSailWidgets.fromAccountLabel'))}</label><select class="form-select" id="sale-sail-mail-account" data-sale-sail-mail-account><option value="">${escapeHtml(t('ui.saleSailWidgets.firstOutboundAccountOption'))}</option>${accounts.map((account) => `<option value="${escapeHtml(account.id || '')}"${account.id === defaultAccount ? ' selected' : ''}>${escapeHtml(account.name || account.email || '')} - ${escapeHtml(account.email || '')}</option>`).join('')}</select></div>
        <div class="col-12 col-md-7"><label class="form-label small" for="sale-sail-mail-to">${escapeHtml(t('ui.saleSailWidgets.toLabel'))}</label><input class="form-control" id="sale-sail-mail-to" data-sale-sail-mail-to value="${escapeHtml(toDefault)}" placeholder="name@example.com" required></div>
        <div class="col-12 col-md-5"><label class="form-label small" for="sale-sail-mail-cc">${escapeHtml(t('ui.saleSailWidgets.ccLabel'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('ui.saleSailWidgets.optional'))}</span></label>
          <div class="input-group"><input class="form-control" id="sale-sail-mail-cc" data-sale-sail-mail-cc value="${escapeHtml(ccDefault)}" placeholder="colleague@example.com">${meEmail ? `<button type="button" class="btn btn-outline-secondary" data-sale-sail-mail-cc-me data-cc-me-email="${escapeHtml(meEmail)}" title="${escapeHtml(t('ui.saleSailWidgets.addToCcTitle', { email: meEmail }))}" aria-pressed="false"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.ccMeButton'))}</button>` : ''}</div></div>
        <div class="col-12 col-md-7"><label class="form-label small" for="sale-sail-mail-subject">${escapeHtml(t('ui.saleSailWidgets.subjectLabel'))}</label><input class="form-control" id="sale-sail-mail-subject" data-sale-sail-mail-subject value="${escapeHtml(subject)}" maxlength="200"></div>
        <div class="col-12"><label class="form-label small" for="sale-sail-mail-body">${escapeHtml(t('ui.saleSailWidgets.messagePlainTextLabel'))}</label><textarea class="form-control font-monospace" id="sale-sail-mail-body" data-sale-sail-mail-body rows="9" maxlength="100000">${escapeHtml(normaliseMultiline(bodyDefault).replace(/^\n+/, ''))}</textarea></div>
        <div class="col-12"><label class="form-label small" for="sale-sail-mail-files">${escapeHtml(t('ui.saleSailWidgets.attachmentsLabel'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('ui.saleSailWidgets.optional'))}</span></label><input class="form-control form-control-sm" type="file" id="sale-sail-mail-files" data-sale-sail-mail-files multiple>${existingAttachments.length ? `<div class="small text-body-secondary mt-1">${escapeHtml(t('ui.saleSailWidgets.existingAttachments', { files: existingAttachments.map((a) => a.filename || t('ui.saleSailWidgets.attachmentFallback')).join(', ') }))}</div>` : ''}<div class="form-text">${escapeHtml(t('ui.saleSailWidgets.attachmentsHelp'))}</div></div>
      </div>
      <div class="small text-danger mt-2 d-none" data-sale-sail-mail-compose-error role="alert"></div>
    </form>
  </div>`;
}

export function openMailComposeModal({ lead = null, thread = null, replyMessage = null, mode = 'new', settings = {}, draft = null, prefillSubject = '', prefillBody = '', opportunityId = '', onSent = null } = {}) {
  const title = draft
    ? t('ui.saleSailWidgets.editDraftDialogTitle')
    : (mode === 'reply' ? t('ui.saleSailWidgets.replyDialogTitle') : (mode === 'forward' ? t('ui.saleSailWidgets.forwardDialogTitle') : t('ui.saleSailWidgets.composeEmailDialogTitle')));
  const primary = `<button type="button" class="btn btn-primary" data-sale-sail-mail-send><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.sendEmailButton'))}</button>`;
  const controller = openModal({
    title,
    size: 'modal-lg',
    scrollable: true,
    bodyHtml: mailComposeHtml({ lead, thread, replyMessage, mode, settings, draft, prefillSubject, prefillBody }),
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.problemDetail.actionCancel'))}</button><button type="button" class="btn btn-outline-primary" data-sale-sail-mail-save-draft><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.saveDraftButton'))}</button>${primary}`,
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
    if (action !== 'draft' && !payload.toEmails.length) { showError(t('ui.saleSailWidgets.recipientRequiredError')); return; }
    if (action !== 'draft' && !payload.bodyText.trim()) { showError(t('ui.saleSailWidgets.bodyRequiredError')); return; }
    const original = button.innerHTML;
    if (button) { button.disabled = true; button.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('ui.saleSailWidgets.working'))}`; }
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
        toast(t('ui.saleSailWidgets.emailQueuedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailMailTitle') });
      } else {
        toast(t('ui.saleSailWidgets.draftSavedToast'), { type: 'success', title: t('ui.saleSailWidgets.saleSailMailTitle') });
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
    toast(t('ui.saleSailWidgets.noLeadEmailToast'), { type: 'warning', title: t('ui.saleSailWidgets.saleSailMailTitle') });
    return;
  }
  if (!canOperation('sale_sail', 'mail_use', null, { capabilityFallback: ['app:sale_sail:mail.use'] }) && !canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] }) && !canOperation('sale_sail', 'mail_manage', null, { capabilityFallback: ['app:sale_sail:mail.manage'] })) {
    toast(t('ui.saleSailWidgets.composeNotAllowedToast'), { type: 'warning', title: t('ui.saleSailWidgets.saleSailMailTitle') });
    return;
  }
  try {
    const data = await dataSource.listSaleSailMailThreads({ leadId: lead?.id || '' });
    const settings = data?.settings || {};
    const settingsCanSend = settings?.access ? canOperation('sale_sail_mail_settings', 'send', settings) : settings.canSend !== false;
    if (!settingsCanSend) {
      toast(t('ui.saleSailWidgets.mailSendingDisabledToast'), { type: 'warning', title: t('ui.saleSailWidgets.saleSailMailTitle') });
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
    showError(error, t('ui.saleSailWidgets.mailComposerUnavailableTitle'));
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
      toast(success, { type: 'success', title: t('ui.saleSailWidgets.saleSailMailTitle') });
      if (typeof onChanged === 'function') await onChanged();
    } catch (error) {
      button.disabled = false;
      showError(error, t('ui.saleSailWidgets.mailActionFailedTitle'));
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
    void messageAction(button, () => dataSource.sendSaleSailMailMessage(id), t('ui.saleSailWidgets.emailQueuedToast'));
  }));
  root.querySelectorAll('[data-sale-sail-mail-retry]').forEach((button) => button.addEventListener('click', () => {
    const id = button.getAttribute('data-sale-sail-mail-retry');
    void messageAction(button, () => dataSource.retrySaleSailMailMessage(id), t('ui.saleSailWidgets.emailQueuedToast'));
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
      showError(error, t('ui.saleSailWidgets.downloadFailedTitle'));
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
    const settingsCanSend = settings?.access ? canOperation('sale_sail_mail_settings', 'send', settings) : settings.canSend !== false;
    const canCompose = canSend && settingsCanSend;
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.emailThreadsTitle'))}</h2>
        ${canCompose ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-compose><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.composeEmailButton'))}</button>` : ''}
      </div>
      <div class="small text-body-secondary mb-2">${escapeHtml(t('ui.saleSailWidgets.leadMailCardIntro'))}</div>
      ${mailThreadsHtml(threads, { canSend: canCompose })}`;
    bindMailThreadControls(host, { threads, settings, lead, onChanged: () => hydrateLeadMailCard(shell, lead, canSend) });
  } catch (error) {
    if (!host.isConnected) return;
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h2 class="tt-card-title mb-0"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.emailThreadsTitle'))}</h2></div>${renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: escapeHtml(t('ui.saleSailWidgets.mailUnavailableDetail', { error: errorMessage(error) })) })}`;
  }
}

export async function renderMailbox(shell, state = { status: '', ownerId: '', ownerTeamId: '' }) {
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const canApproveOffers = canOperation('sale_sail', 'approve', null, { capabilityFallback: ['app:sale_sail:offers.approve'] });
  const canUse = canOperation('sale_sail', 'mail_use', null, { capabilityFallback: ['app:sale_sail:mail.use'] }) || canManage || canOperation('sale_sail', 'mail_manage', null, { capabilityFallback: ['app:sale_sail:mail.manage'] });
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const draw = async () => {
    shell.setHeader({
      title: t('ui.saleSailWidgets.mailTitle'),
      subtitle: t('ui.saleSailWidgets.mailSubtitle'),
      actionsHtml: canUse ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-mail-compose-global><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailWidgets.composeEmailButton'))}</button>` : '',
    });
    let data;
    try {
      data = await dataSource.listSaleSailMailThreads({ status: state.status || '', ownerId: state.ownerId || '', ownerTeamId: state.ownerTeamId || '' });
    } catch (error) {
      shell.contentEl.innerHTML = pageErrorHtml(error, t('ui.saleSailWidgets.mailUnavailableTitle'));
      return;
    }
    const threads = Array.isArray(data?.items) ? data.items : [];
    const settings = data?.settings || {};
    const settingsCanSend = settings?.access ? canOperation('sale_sail_mail_settings', 'send', settings) : settings.canSend !== false;
    const statusOptions = [
      ['', t('pages.tickets.allStatuses')],
      ['draft', t('ui.saleSailWidgets.statusDrafts')],
      ['queued', t('domain.saleSail.mailStatus.queued')],
      ['sent', t('domain.saleSail.mailStatus.sent')],
      ['failed', t('domain.saleSail.mailStatus.failed')],
      ['received', t('domain.saleSail.mailStatus.received')],
    ];
    shell.contentEl.innerHTML = `<div data-sale-sail-mailbox>
      ${renderAlert({ tone: "info", icon: "bi-envelope-paper", contentHtml: `<div><strong>${escapeHtml(t('ui.saleSailWidgets.mailboxIntroLead'))}</strong> ${escapeHtml(t('ui.saleSailWidgets.mailboxIntroBody'))} ${canApproveOffers ? `<a href="#/sale-sail/approvals">${escapeHtml(t('ui.saleSailWidgets.mailboxOpenApprovals'))}</a>.` : ''} ${t('ui.saleSailWidgets.mailboxAdminSettings')}</div>` })}
      <div class="tt-card mb-3"><div class="tt-card-body py-2"><div class="d-flex flex-wrap gap-2 align-items-center">
        <label class="small text-body-secondary" for="sale-sail-mail-status-filter">${escapeHtml(t('pages.i18n.status'))}</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-status-filter" data-sale-sail-mail-status-filter class="form-select form-select-sm tt-max-w-200">${statusOptions.map(([value, label]) => `<option value="${value}"${state.status === value ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('')}</select>
        <label class="small text-body-secondary" for="sale-sail-mail-owner-filter">${escapeHtml(t('pages.problemDetail.owner'))}</label>
        <select class="form-select form-select-sm" id="sale-sail-mail-owner-filter" data-sale-sail-mail-owner-filter class="tt-max-w-220"><option value="">${escapeHtml(t('ui.saleSailWidgets.allVisibleMailOption'))}</option><option value="me"${state.ownerId === 'me' ? ' selected' : ''}>${escapeHtml(t('ui.saleSailWidgets.myMailOption'))}</option><option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.problemDetail.unassigned'))}</option>${owners.map((owner) => `<option value="${escapeHtml(owner.id)}"${state.ownerId === owner.id ? ' selected' : ''}>${escapeHtml(owner.label || owner.name || owner.id)}</option>`).join('')}</select>
        ${saleSailTeamFilterHtml({ id: 'sale-sail-mail-team-filter', attr: 'data-sale-sail-mail-team-filter', value: state.ownerTeamId || '', allLabel: t('pages.saleSail.allTeams'), unassigned: true })}
        <span class="ms-auto small text-body-secondary" data-sale-sail-mail-sharing-mode>${badge(t('ui.saleSailWidgets.mailSharingModeBadge', { mode: saleSailMailSharingModeLabel(settings.sharingMode || 'owner_only') }), 'secondary', 'bi-shield-lock')}</span>
      </div></div></div>
      <div class="tt-card"><div class="tt-card-body">
        ${mailThreadsHtml(threads, { canSend: canUse && settingsCanSend, showLinks: true })}
      </div></div>
    </div>`;
    const onChanged = () => draw();
    bindMailThreadControls(shell.contentEl, { threads, settings, lead: null, onChanged });
    shell.contentEl.querySelector('[data-sale-sail-mail-status-filter]')?.addEventListener('change', (event) => { state.status = event.target.value || ''; void draw(); });
    shell.contentEl.querySelector('[data-sale-sail-mail-owner-filter]')?.addEventListener('change', (event) => { state.ownerId = event.target.value || ''; void draw(); });
    shell.contentEl.querySelector('[data-sale-sail-mail-team-filter]')?.addEventListener('change', (event) => { state.ownerTeamId = event.target.value || ''; void draw(); });
    shell.actionsEl.querySelector('[data-sale-sail-mail-compose-global]')?.addEventListener('click', () => {
      openMailComposeModal({ lead: null, settings, mode: 'new', onSent: onChanged });
    });
  };
  await draw();
}

export function quickActivityDefaults(lead, type, opportunityId = '') {
  const company = lead.companyName || lead.company?.name || t('ui.saleSailWidgets.companyFallback');
  const contact = lead.contactName || lead.contact?.name || t('ui.saleSailWidgets.contactFallbackLower');
  const interest = lead.interest || t('ui.saleSailWidgets.theirNeedsFallback');
  const email = lead.email || lead.contact?.email || '';
  const subjects = {
    info_email: t('ui.saleSailWidgets.quickInfoEmailSubject', { company }),
    info_package: t('ui.saleSailWidgets.quickInfoPackageSubject', { company }),
    offering: t('ui.saleSailWidgets.quickOfferingSubject', { company }),
    follow_up: t('ui.saleSailWidgets.quickFollowUpSubject', { contact }),
    recap: t('ui.saleSailWidgets.quickRecapSubject', { company }),
    transfer: t('ui.saleSailWidgets.quickTransferSubject', { company }),
    call: t('ui.saleSailWidgets.quickCallSubject', { contact }),
  };
  const bodies = {
    info_email: t('ui.saleSailWidgets.quickInfoEmailBody', { contact, email, interest }),
    info_package: t('ui.saleSailWidgets.quickInfoPackageBody', { contact, email, interest }),
    offering: t('ui.saleSailWidgets.quickOfferingBody', { company, interest }),
    follow_up: t('ui.saleSailWidgets.quickFollowUpBody', { contact }),
    recap: t('ui.saleSailWidgets.quickRecapBody', { contact }),
    transfer: t('ui.saleSailWidgets.quickTransferBody'),
    call: '',
  };
  const campaignTemplateBody = type === 'info_package' && lead.campaign?.infoPackageBody ? lead.campaign.infoPackageBody : '';
  const campaignTemplateSubject = type === 'info_package' && lead.campaign?.infoPackageSubject ? lead.campaign.infoPackageSubject : '';
  const template = saleSailTemplates().find((tpl) => tpl.type === type || (type === 'info_package' && tpl.id === 'info_package'));
  const body = campaignTemplateBody ? mergeTemplate(campaignTemplateBody, lead) : (template?.body ? mergeTemplate(template.body, lead) : (bodies[type] || ''));
  const subject = campaignTemplateSubject ? mergeTemplate(campaignTemplateSubject, lead) : (subjects[type] || t('ui.saleSailWidgets.quickActivitySubject', { company }));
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
    subject: template?.subject ? mergeTemplate(template.subject, lead) : t('ui.saleSailWidgets.recapPresetSubject', { company: lead.companyName || t('ui.saleSailWidgets.callFallbackLower') }),
    bodyText: template?.body ? mergeTemplate(template.body, lead) : '',
  };
}

export const DEFAULT_SALE_SAIL_TEMPLATES = [
  {
    id: 'info_package',
    type: 'info_package',
    get label() { return t('ui.saleSailWidgets.defaultInfoPackageLabel'); },
    get subject() { return t('ui.saleSailWidgets.defaultInfoPackageSubject'); },
    get body() { return t('ui.saleSailWidgets.defaultInfoPackageBody'); },
  },
  {
    id: 'offering',
    type: 'offering',
    get label() { return t('ui.saleSailWidgets.defaultOfferingLabel'); },
    get subject() { return t('ui.saleSailWidgets.defaultOfferingSubject'); },
    get body() { return t('ui.saleSailWidgets.defaultOfferingBody'); },
  },
  {
    id: 'follow_up',
    type: 'follow_up',
    get label() { return t('domain.saleSail.action.follow_up'); },
    get subject() { return t('ui.saleSailWidgets.defaultFollowUpSubject'); },
    get body() { return t('ui.saleSailWidgets.defaultFollowUpBody'); },
  },
  {
    id: 'recap',
    type: 'email',
    get label() { return t('ui.saleSailWidgets.defaultRecapLabel'); },
    get subject() { return t('ui.saleSailWidgets.defaultRecapSubject'); },
    get body() { return t('ui.saleSailWidgets.defaultRecapBody'); },
  },
];

export function saleSailTemplates() {
  const configured = store.state.meta?.saleSail?.templates;
  return Array.isArray(configured) && configured.length ? configured : DEFAULT_SALE_SAIL_TEMPLATES;
}

export function mergeTemplate(text, lead) {
  const contactName = String(lead.contactName || lead.contact?.name || '').trim();
  const firstName = contactName.split(/\s+/)[0] || t('ui.saleSailWidgets.mergeThereFallback');
  const campaign = lead.campaign || {};
  const map = {
    company: lead.companyName || lead.company?.name || t('ui.saleSailWidgets.mergeCompanyFallback'),
    contact: contactName || t('ui.saleSailWidgets.mergeThereFallback'),
    firstName: firstName || t('ui.saleSailWidgets.mergeThereFallback'),
    email: lead.email || lead.contact?.email || '',
    interest: lead.interest || lead.notes || t('ui.saleSailWidgets.mergeInterestFallback'),
    nextStep: lead.nextStep || t('ui.saleSailWidgets.mergeNextStepFallback'),
    currentSolution: lead.currentSolution || t('ui.saleSailWidgets.mergeCurrentSolutionFallback'),
    stakeholders: lead.stakeholders || t('ui.saleSailWidgets.mergeStakeholdersFallback'),
    keyPeople: lead.keyPeople || lead.stakeholders || t('ui.saleSailWidgets.mergeKeyPeopleFallback'),
    callReason: lead.callReason || '',
    product: campaign.product || '',
    context: campaign.context || '',
    budget: lead.budget || t('ui.saleSailWidgets.mergeToConfirmFallback'),
    timeline: lead.timeline || t('ui.saleSailWidgets.mergeToConfirmFallback'),
    employees: lead.employees || '',
    annualTurnover: lead.annualTurnover || '',
    profitTrend: lead.profitTrend || '',
    rep: store.state.user?.name || t('ui.saleSailWidgets.mergeRepFallback'),
  };
  return normaliseMultiline(text).replace(/\{\{\s*(\w+)\s*\}\}/g, (_, key) => map[key] ?? '');
}
