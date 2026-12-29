/**
 * Sale Sail - CRM workspace app.
 * Pipeline overview, leads with the checklist-driven cold-call-to-sale
 * assistant, opportunities, isolated prospect companies/contacts, activities,
 * read-only Tiny Tickets customer views (via cross-app grants) and reports.
 */
import { dataSource } from '../data/index.js';
import { registerFrameworkSlot } from '../framework/slots.js';
import { renderDecoration } from '../ui/decoration.js';
import { renderLinkStatCard, renderEmptyState, renderLoadingCard, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { formatMoneyCode } from '../ui/formatters.js';
import {
  SALE_SAIL_STAGE_IDS, saleSailCompanyStatusBadge, saleSailContractStatusBadge,
  saleSailFollowUpBadge, saleSailLeadRatingBadge, saleSailLeadStatusBadge,
  saleSailMailStatusBadge, saleSailOfferMailBadge, saleSailOfferStatusBadge,
  saleSailStageBadge,
} from '../ui/decorators/sales.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog, browserTimeZone, toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso } from '../core/dom.js';
import { pageErrorHtml, renderErrorPage, renderPluginLoadError, errorStatus } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';
import { metaLabel } from '../ui/meta.js';
import { t, getLocale } from '../i18n/messages.js';
import { FormRenderer } from '../ui/form-renderer.js';
import {
  SOURCE_LABELS, ACTIVITY_ICONS, ACTION_TYPES, SAMPLE_COLD_CALL_TABLE, pendingPrepState,
  saleSailLeadLabel, saleSailOpportunityLabel, saleSailOfferTypeLabel, saleSailOwnerOptionsHtml,
  titleCase, normaliseMultiline, sourceLabel, money, safeDate, telHref, telLink, errorMessage, showError,
  progressBar, resolveRoute, openLeadModal, rememberSaleSailOpportunity, openOpportunityModal,
  opportunityPresetsFromLead, leadOpportunityChoices, defaultLeadOpportunity, offerPresetsFromLead,
  offerTypeRequiresPdf, openOfferModal, openApprovalDecisionModal, openCampaignModal, renderCampaigns,
  openActivityModal, openCompanyModal, openContactModal, confirmAndDelete, actionTypeLabel,
  checklistFieldHtml, checklistHtml, openChecklistStepModal, activitiesHtml, offerPermissions,
  offersCardHtml, bindOfferControls, splitMailAddresses, mailMessagePermissions, mailMessageHtml,
  mailThreadsHtml, mailComposeHtml, openMailComposeModal, composeSaleSailMailFromLead,
  bindMailThreadControls, hydrateLeadMailCard, renderMailbox,
  saleSailTeamOptionsHtml, saleSailTeamBadge, saleSailOwnershipBadge, saleSailCollisionAlert, saleSailTeamFilterHtml,
  quickActivityDefaults, offeringTemplateBody, recapTemplatePreset, saleSailTemplates, mergeTemplate, DEFAULT_SALE_SAIL_TEMPLATES,
} from '../ui/sale-sail-widgets.js';
import { bestTimeNextDayIso, buildCallScriptSections, callScriptHtml, localClockHint, nextActionCardHtml, onboardingCardHtml, openCallScriptEditor, openTemplateModal, ownerLabel, suggestNextAction, watchlistCardHtml } from '../ui/sale-sail-lead-widgets.js';
import { openSaleSailImportModal, renderColdCalling } from '../ui/sale-sail-cold-calling.js';

function saleSailAssignableOwners(currentOwnerId = '', currentOwnerName = '') {
  const owners = (Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [])
    .map((owner) => ({ id: String(owner.id ?? owner.value ?? ''), label: String(owner.label || owner.name || owner.id || '') }))
    .filter((owner) => owner.id !== '' && owner.id !== 'me' && owner.id !== 'unassigned');
  const current = currentOwnerId === null || currentOwnerId === undefined ? '' : String(currentOwnerId);
  if (current !== '' && !owners.some((owner) => owner.id === current)) {
    const label = ownerLabel(current, currentOwnerName || '');
    owners.push({ id: current, label: t('pages.saleSail.currentOwnerOption', { name: label }) });
  }
  return owners;
}

function saleSailOwnerFieldHtml({
  ownerId = null,
  ownerName = '',
  canAssign = false,
  selectAttr = '',
  saveAttr = '',
  wrapAttr = '',
  ariaLabel = '',
  ownerTeamId = '',
  teamSelectAttr = '',
} = {}) {
  const ownerLabelText = escapeHtml(t('pages.saleSail.ownerLabel'));
  if (!canAssign) {
    const value = ownerId === null || ownerId === undefined || ownerId === ''
      ? badge(t('pages.saleSail.unassigned'), 'warning', 'bi-person-exclamation')
      : escapeHtml(ownerLabel(ownerId, ownerName || ''));
    return `<span class="text-body-secondary">${ownerLabelText}</span> ${value}`;
  }
  const current = ownerId === null || ownerId === undefined ? '' : String(ownerId);
  const owners = saleSailAssignableOwners(current, ownerName);
  const currentOption = current !== '' ? owners.find((owner) => owner.id === current) : null;
  const orderedOwners = currentOption
    ? [currentOption, ...owners.filter((owner) => owner.id !== current)]
    : owners;
  const unassignedOption = `<option value=""${current === '' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.unassigned'))}</option>`;
  const ownerOptions = orderedOwners.map((owner) => `<option value="${escapeHtml(owner.id)}"${current === owner.id ? ' selected' : ''}>${escapeHtml(owner.label)}</option>`).join('');
  const options = currentOption ? `${ownerOptions}${unassignedOption}` : `${unassignedOption}${ownerOptions}`;
  return `<label class="text-body-secondary d-block" for="${escapeHtml(selectAttr.replace(/^data-/, ''))}">${ownerLabelText}</label>
    <div class="d-flex flex-wrap gap-1 align-items-center mt-1" ${wrapAttr}>
      <select class="form-select form-select-sm tt-max-w-220" id="${escapeHtml(selectAttr.replace(/^data-/, ''))}" ${selectAttr} aria-label="${escapeHtml(ariaLabel)}">${options}</select>
      ${teamSelectAttr ? `<select class="form-select form-select-sm tt-max-w-220" id="${escapeHtml(teamSelectAttr.replace(/^data-/, ''))}" ${teamSelectAttr} aria-label="${escapeHtml(t('pages.saleSail.assignTeamAria'))}"><option value=""${!ownerTeamId ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.noTeam'))}</option>${saleSailTeamOptionsHtml(ownerTeamId || '', { all: false, unassigned: false })}</select>` : ''}
      <button type="button" class="btn btn-outline-primary btn-sm" ${saveAttr}>${escapeHtml(t('pages.saleSail.assignAction'))}</button>
    </div>`;
}

// --- Overview ---------------------------------------------------------------

async function renderOverview(shell, ctx) {
  if (!canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] }) && !canOperation('sale_sail', 'read', null, { capabilityFallback: ['app:sale_sail:view'] })) {
    shell.contentEl.innerHTML = pageErrorHtml({ message: t('pages.saleSail.noViewPermission') }, t('pages.saleSail.unavailableTitle'));
    return;
  }
  const overview = await dataSource.getSaleSailOverview();
  const counts = overview.counts || {};
  const pipeline = overview.pipeline || {};
  const canManage = canOperation('sale_sail', 'manage', overview, { capabilityFallback: ['app:sale_sail:manage'] });
  shell.setHeader({
    title: t('pages.saleSail.title'),
    subtitle: t('pages.saleSail.subtitle'),
    actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.importVcard'))}</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button>` : '',
  });
  const statCard = (label, statId, value, icon, href, tone = 'primary') => renderLinkStatCard({
    label,
    value,
    icon,
    href,
    tone,
    dataAttrs: { 'data-sale-sail-stat': statId },
  });
  const currencyTotals = Array.isArray(pipeline.currencies) ? pipeline.currencies : [];
  const pipelineSummary = currencyTotals.length
    ? currencyTotals.map((row) => escapeHtml(t('pages.saleSail.pipelineSummaryLine', {
      currency: row.currency || '',
      open: money(row.openValue || 0),
      weighted: money(row.weightedValue || 0),
      won: money(row.wonValue || 0),
    }))).join(' | ')
    : escapeHtml(t('pages.saleSail.noPipelineValue'));
  const valueList = (rows, key = 'value') => {
    const list = Array.isArray(rows) ? rows : [];
    return list.length ? list.map((row) => money(row[key] ?? 0, row.currency || '')).join(' - ') : '-';
  };
  const stageRows = (pipeline.stages || []).map((row) => `<tr>
    <td>${renderDecoration(saleSailStageBadge(row))}</td>
    <td class="text-end">${escapeHtml(String(row.count))}</td>
    <td class="text-end">${valueList(row.values)}</td>
  </tr>`).join('');
  const reminders = overview.reminders || {};
  const overdueCount = Number(reminders.overdue || 0);
  const staleCount = Number(reminders.stale || 0);
  const attentionLeads = Array.isArray(overview.attentionLeads) ? overview.attentionLeads : [];
  const attentionHtml = (overdueCount + staleCount > 0)
    ? `<div class="tt-card mb-3" data-sale-sail-attention>
        <div class="tt-card-body">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <h2 class="tt-card-title mb-0"><i class="bi bi-bell me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.needsAttention'))}</h2>
            <div class="d-flex flex-wrap gap-2">
              <a class="btn btn-outline-warning btn-sm" href="#/sale-sail/leads"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(t(overdueCount === 1 ? 'pages.saleSail.overdueNextActionOne' : 'pages.saleSail.overdueNextActionMany', { count: String(overdueCount) }))}</a>
              <a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/leads"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>${escapeHtml(t(staleCount === 1 ? 'pages.saleSail.staleLeadOne' : 'pages.saleSail.staleLeadMany', { count: String(staleCount) }))}</a>
              <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/follow-ups"><i class="bi bi-calendar-week me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.followUps7Day'))}</a>
            </div>
          </div>
          ${attentionLeads.length ? `<div class="list-group list-group-flush">${attentionLeads.map((lead) => `<a class="list-group-item list-group-item-action px-0 py-2" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}" data-sale-sail-attention-lead="${escapeHtml(lead.id)}">
            <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
              <span><strong>${escapeHtml(lead.companyName)}</strong> - ${escapeHtml(lead.contactName)}</span>
              <span class="d-flex flex-wrap gap-1">${lead.nextActionOverdue ? badge(t('pages.saleSail.badgeOverdueNextAction'), 'warning', 'bi-alarm') : ''}${lead.stale ? badge(t('pages.saleSail.badgeStaleDays', { days: lead.staleDays }), 'secondary', 'bi-hourglass-split') : ''}</span>
            </div>
            <div class="small text-body-secondary">${lead.nextActionAt ? escapeHtml(t('pages.saleSail.nextActionSummary', { type: actionTypeLabel(lead.nextActionType || 'call'), date: safeDate(lead.nextActionAt, true) })) : escapeHtml(t('pages.saleSail.noNextActionScheduled'))}${lead.lastContactAt ? ` - ${escapeHtml(t('pages.saleSail.lastContactSummary', { date: safeDate(lead.lastContactAt, true) }))}` : ` - ${escapeHtml(t('pages.saleSail.neverContacted'))}`}</div>
          </a>`).join('')}</div>` : ''}
        </div>
      </div>`
    : '';
  const recentLeads = (overview.recentLeads || []).map((lead) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}" data-sale-sail-recent-lead="${escapeHtml(lead.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div><div class="fw-semibold">${escapeHtml(lead.companyName)} - ${escapeHtml(lead.contactName)}</div>
      <div class="small text-body-secondary">${escapeHtml(lead.email)} - ${escapeHtml(sourceLabel(lead.source))}</div></div>
      <div class="text-end">${renderDecoration(saleSailLeadStatusBadge(lead))}
      <div class="small text-body-secondary mt-1">${escapeHtml(t('pages.saleSail.checklistProgress', { done: String(lead.checklistDone ?? 0), total: String(lead.checklistTotal ?? 0) }))}</div></div>
    </div>
  </a>`).join('') || renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noLeadsYet')) });
  const unassignedLeads = Number(counts.unassignedLeads || 0);
  const pendingOfferApprovals = Number(counts.pendingOfferApprovals || 0);
  const canApproveOffers = canOperation('sale_sail', 'approve', overview, { capabilityFallback: ['app:sale_sail:offers.approve'] });
  const workflowNotice = (unassignedLeads > 0 || pendingOfferApprovals > 0)
    ? `<div class="tt-card mb-3" data-sale-sail-workflow-notice><div class="tt-card-body py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <span class="fw-semibold"><i class="bi bi-inboxes me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.teamWorkflow'))}</span>
          ${unassignedLeads > 0 ? `<a class="btn btn-outline-warning btn-sm" href="#/sale-sail/leads?ownerId=unassigned"><i class="bi bi-person-exclamation me-1" aria-hidden="true"></i>${escapeHtml(t(unassignedLeads === 1 ? 'pages.saleSail.unassignedLeadOne' : 'pages.saleSail.unassignedLeadMany', { count: String(unassignedLeads) }))}</a>` : ''}
          ${canApproveOffers && pendingOfferApprovals > 0 ? `<a class="btn btn-outline-primary btn-sm" href="#/sale-sail/approvals"><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(t(pendingOfferApprovals === 1 ? 'pages.saleSail.pendingOfferApprovalOne' : 'pages.saleSail.pendingOfferApprovalMany', { count: String(pendingOfferApprovals) }))}</a>` : ''}
        </div>
        <a class="small" href="#/sale-sail/leads?ownerId=unassigned">${escapeHtml(t('pages.saleSail.reviewUnassignedPool'))}</a>
      </div></div>`
    : '';
  shell.contentEl.innerHTML = `<div data-sale-sail-overview>
    <div class="row g-3 mb-3">
      ${statCard(t('pages.saleSail.openLeads'), 'open-leads', counts.openLeads ?? 0, 'bi-person-lines-fill', '#/sale-sail/leads', 'primary')}
      ${statCard(t('pages.saleSail.openOpportunities'), 'open-opportunities', counts.openOpportunities ?? 0, 'bi-briefcase', '#/sale-sail/pipeline', 'warning')}
      ${statCard(t('pages.saleSail.prospectCompanies'), 'prospect-companies', counts.companies ?? 0, 'bi-building', '#/sale-sail/companies', 'info')}
      ${statCard(t('pages.saleSail.activities'), 'activities', counts.activities ?? 0, 'bi-activity', '#/sale-sail/activities', 'success')}
    </div>
    ${workflowNotice}
    ${attentionHtml}
    <div class="row g-3 mb-3">
      <div class="col-lg-7">
        <div class="tt-card tt-table-card h-100"><div class="tt-card-body">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="tt-card-title mb-0"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.pipeline'))}</h2>
            <a class="small" href="#/sale-sail/pipeline">${escapeHtml(t('pages.saleSail.viewOpportunities'))}</a>
          </div>
          <div class="small text-body-secondary mb-2" data-sale-sail-pipeline-summary>${pipelineSummary}</div>
          <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-pipeline-table>
            <thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.colStage'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colCount'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colValue'))}</th></tr></thead>
            <tbody>${stageRows}</tbody>
          </table></div>
        </div></div>
      </div>
      <div class="col-lg-5">
        <div class="tt-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-1"><i class="bi bi-lightbulb me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.coldCallAssistant'))}</h2>
          <p class="small text-body-secondary">${escapeHtml(t('pages.saleSail.coldCallAssistantSteps', { steps: String((overview.checklist?.items) || 0) }))} ${escapeHtml(t('pages.saleSail.averageChecklistCompletionBefore'))} <strong>${escapeHtml(String(overview.checklist?.percent ?? 0))}%</strong>.</p>
          ${progressBar(overview.checklist?.percent ?? 0, overview.checklist?.percent === 100)}
          <div class="mt-3 d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary btn-sm" href="#/sale-sail/leads">${escapeHtml(t('pages.saleSail.openLeads'))}</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/companies">${escapeHtml(t('pages.saleSail.prospectCompanies'))}</a>
          </div>
        </div></div>
      </div>
    </div>
    <div class="row g-3">
      <div class="col-lg-7"><div class="tt-card"><div class="tt-card-body">
        <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="tt-card-title mb-0">${escapeHtml(t('pages.saleSail.recentActivities'))}</h2><a class="small" href="#/sale-sail/activities">${escapeHtml(t('pages.saleSail.viewAll'))}</a></div>
        ${activitiesHtml(overview.recentActivities || [])}
      </div></div></div>
      <div class="col-lg-5"><div class="tt-card"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2">${escapeHtml(t('pages.saleSail.recentLeads'))}</h2>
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
  const state = { status: '', search: '', reminder: '', ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || ''), ownerTeamId: String(ctx?.query?.ownerTeamId || '') };
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const data = await dataSource.listSaleSailLeads(state);
    const counts = data.counts || {};
    const reminderCounts = data.reminderCounts || {};
    const leads = Array.isArray(data.items) ? data.items : [];
    const tabs = [
      ['', t('pages.saleSail.tabAll')],
      ['new', t('domain.saleSail.leadStatus.new')],
      ['working', t('domain.saleSail.leadStatus.working')],
      ['qualified', t('domain.saleSail.leadStatus.qualified')],
      ['converted', t('domain.saleSail.leadStatus.converted')],
      ['disqualified', t('domain.saleSail.leadStatus.disqualified')],
    ];
    shell.setHeader({
      title: t('pages.saleSail.leads'),
      subtitle: t('pages.saleSail.leadsSubtitle'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.importVcard'))}</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-lead><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button>` : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-leads>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
          <div class="btn-group flex-wrap" role="tablist" aria-label="${escapeHtml(t('pages.saleSail.filterLeadsByStatusAria'))}">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.status === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-status-filter="${value}">${escapeHtml(label)} <span class="badge text-bg-light ms-1">${value === '' ? Object.values(counts).reduce((a, b) => a + Number(b || 0), 0) : Number(counts[value] || 0)}</span></button>`).join('')}
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <label class="small text-body-secondary" for="sale-sail-leads-owner">${escapeHtml(t('pages.saleSail.owner'))}</label>
            <select class="form-select form-select-sm" id="sale-sail-leads-owner" data-sale-sail-leads-owner-filter class="tt-max-w-220">
              <option value=""${state.ownerId === '' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.allVisibleLeads'))}</option>
              <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.myLeads'))}</option>
              <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.unassignedLeads'))}</option>
              ${(store.state.meta?.saleSailOwners || []).filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
            </select>
            ${saleSailTeamFilterHtml({ id: 'sale-sail-leads-team', attr: 'data-sale-sail-leads-team-filter', value: state.ownerTeamId, allLabel: t('pages.saleSail.allTeams'), unassigned: true })}
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center mt-2" data-sale-sail-reminder-filters>
          <span class="small text-body-secondary">${escapeHtml(t('pages.saleSail.needsAttentionLabel'))}</span>
          <button type="button" class="btn btn-sm ${state.reminder === 'overdue' ? 'btn-warning' : 'btn-outline-warning'}" data-sale-sail-reminder-filter="overdue"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.badgeOverdueNextAction'))} <span class="badge text-bg-light ms-1">${Number(reminderCounts.overdue || 0)}</span></button>
          <button type="button" class="btn btn-sm ${state.reminder === 'stale' ? 'btn-secondary' : 'btn-outline-secondary'}" data-sale-sail-reminder-filter="stale"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.staleLeads'))} <span class="badge text-bg-light ms-1">${Number(reminderCounts.stale || 0)}</span></button>
        </div>
      </div></div>
      ${leads.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="sale-sail-leads-table" aria-label="${escapeHtml(t('pages.saleSail.leads'))}"></table></div></section>` : renderEmptyState({ title: t('pages.saleSail.noLeadsMatchFilters') })}
    </div>`;
    if (leads.length) {
      initDataTable('#sale-sail-leads-table', {
        data: leads,
        tableClass: 'tt-table-stack',
        entityLabel: t('pages.saleSail.entityLeads'),
        searchPlaceholder: t('pages.saleSail.searchLeadsPlaceholder'),
        pagination: leads.length > 10,
        rowHref: (lead) => `#/sale-sail/leads/${encodeURIComponent(lead.id)}`,
        columns: [
          {
            field: 'companyName', title: t('pages.saleSail.colLead'), sortable: true,
            formatter: (value, lead) => `<div data-sale-sail-lead="${escapeHtml(lead.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><a class="fw-semibold" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}">${escapeHtml(lead.companyName)} - ${escapeHtml(lead.contactName)}</a>${renderDecoration(saleSailLeadStatusBadge(lead))}${renderDecoration(saleSailLeadRatingBadge(lead))}${lead.campaignName ? badge(lead.campaignName, 'primary', 'bi-megaphone') : ''}${saleSailTeamBadge(lead)}${saleSailOwnershipBadge(lead)}${lead.nextActionOverdue ? badge(t('pages.saleSail.badgeNextActionOverdue'), 'warning', 'bi-alarm') : ''}</div><div class="small text-body-secondary">${escapeHtml(lead.email)}${lead.phone ? ` - ${escapeHtml(lead.phone)}` : ''}${lead.jobTitle ? ` - ${escapeHtml(lead.jobTitle)}` : ''}</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.sourcePrefix'))} ${escapeHtml(sourceLabel(lead.source))} - ${escapeHtml(t('pages.saleSail.valuePrefix'))} <strong>${money(lead.estimatedValue, lead.currency)}</strong>${lead.ownerId === null ? ` - <span class="text-warning">${escapeHtml(t('pages.saleSail.unassigned'))}</span>` : (lead.ownerName ? ` - ${escapeHtml(t('pages.saleSail.ownerValue', { name: lead.ownerName }))}` : '')}</div></div>`,
          },
          {
            field: 'nextActionAt', title: t('pages.saleSail.nextActionTitle'), sortable: false,
            formatter: (value, lead) => `<div class="small">${lead.nextActionAt ? `<div class="${lead.nextActionOverdue ? 'text-danger fw-semibold' : ''}"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(actionTypeLabel(lead.nextActionType || 'call'))} - ${safeDate(lead.nextActionAt, true)}${lead.nextActionOverdue ? ` - ${escapeHtml(t('pages.saleSail.overdue'))}` : ''}</div>` : `<div class="text-body-secondary">${escapeHtml(t('pages.saleSail.notScheduled'))}</div>`}${lead.nextStep ? `<div class="text-body-secondary">${escapeHtml(t('pages.saleSail.nextStepInline', { step: lead.nextStep }))}</div>` : ''}<div class="mt-1 d-flex flex-wrap gap-1">${lead.doNotCall ? badge(t('pages.saleSail.doNotCall'), 'danger', 'bi-slash-circle') : ''}${lead.stale ? badge(t('pages.saleSail.badgeStaleDays', { days: lead.staleDays }), 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(t(Number(lead.callAttempts) === 1 ? 'pages.saleSail.attemptOne' : 'pages.saleSail.attemptMany', { count: String(lead.callAttempts) }), 'light', 'bi-telephone') : ''}</div></div>`,
          },
          {
            field: 'checklistPercent', title: t('pages.saleSail.colChecklist'), sortable: false, width: 190,
            formatter: (value, lead) => `<div>${progressBar(lead.checklistPercent ?? 0, Boolean(lead.checklistComplete))}<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.saleSail.checklistProgress', { done: String(lead.checklistDone ?? 0), total: String(lead.checklistTotal ?? 0) }))}${lead.status === 'converted' ? ` - ${escapeHtml(t('pages.saleSail.transferred'))}` : ''}</div></div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 150, formatter: (value, lead) => `<span class="tt-row-actions">${(lead.access ? canOperation('sale_sail_lead', 'claim', lead, { capabilityFallback: ['app:sale_sail:manage'] }) : (lead.ownerId === null && canManage)) ? `<button type="button" class="btn btn-outline-warning btn-sm" data-sale-sail-claim-lead="${escapeHtml(lead.id)}" title="${escapeHtml(t('pages.saleSail.claimUnassignedTitle'))}"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.claim'))}</button>` : ''}${(lead.access ? canOperation('sale_sail_lead', 'manage', lead, { capabilityFallback: ['app:sale_sail:manage'] }) : canManage) && lead.status !== 'converted' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead="${escapeHtml(lead.id)}" title="${escapeHtml(t('pages.saleSail.deleteLeadTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}</span>` }] : []),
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
    shell.contentEl.querySelector('[data-sale-sail-leads-team-filter]')?.addEventListener('change', async (event) => {
      state.ownerTeamId = event.target.value || '';
      await draw();
    });
    shell.contentEl.querySelectorAll('[data-sale-sail-claim-lead]').forEach((btn) => btn.addEventListener('click', async () => {
      const id = btn.getAttribute('data-sale-sail-claim-lead');
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailLead(id);
        toast(t('pages.saleSail.leadClaimedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, t('pages.saleSail.leadNotClaimed'));
      }
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-lead]').forEach((btn) => btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-sale-sail-delete-lead');
      confirmAndDelete({ title: t('pages.saleSail.deleteLeadTitle'), message: t('pages.saleSail.deleteLeadConfirmMessage'), action: () => dataSource.deleteSaleSailLead(id), done: draw });
    }));
  };
  await draw();
}

async function renderLeadDetail(shell, id) {
  if (!id) { window.location.hash = '#/sale-sail/leads'; return; }
  const canManageGlobal = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const lead = await dataSource.getSaleSailLead(id);
    const leadHasMeta = Boolean(lead.access);
    const canManage = leadHasMeta ? canOperation('sale_sail_lead', 'manage', lead, { capabilityFallback: ['app:sale_sail:manage'] }) : canManageGlobal;
    const canClaim = leadHasMeta ? canOperation('sale_sail_lead', 'claim', lead, { capabilityFallback: ['app:sale_sail:manage'] }) : (canManageGlobal && lead.ownerId === null);
    const canAssignLead = leadHasMeta ? canOperation('sale_sail_lead', 'assign', lead, { capabilityFallback: ['app:sale_sail:manage'] }) : canOperation('sale_sail', 'assign', null, { capabilityFallback: ['app:sale_sail:assign'] });
    const converted = lead.status === 'converted';
    shell.setHeader({
      title: `${lead.companyName} - ${lead.contactName}`,
      subtitle: t('pages.saleSail.leadDetailSubtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/leads"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.allLeads'))}</a>
        ${canClaim ? `<button type="button" class="btn btn-warning btn-sm" data-sale-sail-claim-lead-detail><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.claimLead'))}</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-lead><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.editLead'))}</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-lead><i class="bi bi-trash3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.deleteAction'))}</button>` : ''}`,
    });
    const statusBadges = `${renderDecoration(saleSailLeadStatusBadge(lead))} ${renderDecoration(saleSailLeadRatingBadge(lead))} ${saleSailTeamBadge(lead)} ${saleSailOwnershipBadge(lead)} ${lead.source ? badge(sourceLabel(lead.source), 'secondary', 'bi-signpost') : ''}${lead.doNotCall ? badge(t('pages.saleSail.doNotCall'), 'danger', 'bi-slash-circle') : ''}${lead.nextActionOverdue ? badge(t('pages.saleSail.badgeNextActionOverdue'), 'warning', 'bi-alarm') : ''}${lead.stale ? badge(t('pages.saleSail.badgeStaleDays', { days: lead.staleDays }), 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(t(Number(lead.callAttempts) === 1 ? 'pages.saleSail.attemptOne' : 'pages.saleSail.attemptMany', { count: String(lead.callAttempts) }), 'light', 'bi-telephone') : ''}`;
    const convertedLinks = converted ? `${renderAlert({ tone: "success", icon: null, role: "status", dataAttrs: {"data-sale-sail-converted": ""}, contentHtml: `<div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>${escapeHtml(t(lead.convertedAt ? 'pages.saleSail.transferredIntoTTOn' : 'pages.saleSail.transferredIntoTT', { date: safeDate(lead.convertedAt, true) }))}</div>
      <div class="small">${escapeHtml(t('pages.saleSail.ttOrganisationLabel'))} <span class="tt-mono">${escapeHtml(lead.convertedOrganisationId || '-')}</span> - ${escapeHtml(t('pages.saleSail.ttContactLabel'))} <span class="tt-mono">${escapeHtml(lead.convertedContactId || '-')}</span>${lead.convertedContractId ? ` - ${escapeHtml(t('pages.saleSail.ttDraftContractLabel'))} <span class="tt-mono">${escapeHtml(lead.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">${escapeHtml(t('pages.saleSail.viewTTCustomers'))}</a></div>` })}` : '';
    const opportunities = (lead.opportunities || []).map((opp) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}" data-sale-sail-lead-opportunity="${escapeHtml(opp.id)}">
      <div class="d-flex justify-content-between gap-2"><span class="fw-semibold">${escapeHtml(opp.name)}</span>${renderDecoration(saleSailStageBadge(opp))}</div>
      <div class="small text-body-secondary">${money(opp.amount, opp.currency)} - ${escapeHtml(String(opp.probability))}% - ${escapeHtml(t('pages.saleSail.weightedValueInline', { amount: money(opp.weightedAmount ?? 0, opp.currency) }))}${opp.converted ? ` - ${escapeHtml(t('pages.saleSail.customerCreated'))}` : ''}</div>
    </a>`).join('');
    const opportunitiesCard = `<div class="tt-card mb-3" data-sale-sail-lead-opportunities>
      <div class="tt-card-body">
        <h2 class="tt-card-title mb-1"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.opportunities'))}</h2>
        <p class="small text-body-secondary mb-2">${t('pages.saleSail.opportunitiesIntro', { opportunity: `<strong>${escapeHtml(t('pages.saleSail.opportunityWord'))}</strong>`, won: `<strong>${escapeHtml(t('domain.saleSail.stage.won'))}</strong>` })}</p>
        ${opportunities ? `<div class="list-group list-group-flush">${opportunities}</div>` : `<div class="text-body-secondary small">${escapeHtml(t('pages.saleSail.noOpportunityYet', { opportunity: t('pages.saleSail.opportunityWord') }))}</div>`}
      </div>
    </div>`;
    const canApproveOffers = Boolean(canOperation('sale_sail', 'approve', null, { capabilityFallback: ['app:sale_sail:offers.approve'] }));
    const offersCard = offersCardHtml(lead.offers || [], { canManage: canManage && !converted, canApprove: canApproveOffers, leadId: lead.id, showNew: false });
    const nextAction = nextActionCardHtml(lead, { canManage, converted });
    const onboarding = onboardingCardHtml(lead.onboarding);
    const callScript = callScriptHtml(lead, null, lead.callScript || [], canManage && !converted);
    const clockHint = localClockHint();
    const campaignName = lead.campaign?.name || lead.campaignName || t('pages.saleSail.noCampaign');
    const watchlist = watchlistCardHtml(lead);
    shell.contentEl.innerHTML = `<div data-sale-sail-lead-detail="${escapeHtml(lead.id)}">
      ${saleSailCollisionAlert(lead)}
      <div class="row g-3">
        <div class="col-lg-8">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${statusBadges}</div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.contactLabel'))}</span> <strong>${escapeHtml(lead.contactName)}</strong>${lead.jobTitle ? `, ${escapeHtml(lead.jobTitle)}` : ''}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.emailLabel'))}</span> <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(lead.email)}">${escapeHtml(lead.email)}</a></div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.phoneLabel'))}</span> ${lead.phone ? telLink(lead.phone) : '-'}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.estimatedValueLabel'))}</span> <strong>${money(lead.estimatedValue, lead.currency)}</strong></div>
              <div class="col-md-6">${saleSailOwnerFieldHtml({
                ownerId: lead.ownerId,
                ownerName: lead.ownerName || '',
                canAssign: canAssignLead,
                selectAttr: 'data-sale-sail-assign-lead',
                saveAttr: 'data-sale-sail-assign-lead-save',
                wrapAttr: 'data-sale-sail-assign-lead-wrap',
                ariaLabel: t('pages.saleSail.assignLeadOwnerAria'),
                ownerTeamId: lead.ownerTeamId || '',
                teamSelectAttr: canAssignLead ? 'data-sale-sail-assign-lead-team' : '',
              })}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.lastContactLabel'))}</span> ${safeDate(lead.lastContactAt, true)}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.bestTimeToCallLabel'))}</span> ${escapeHtml(lead.bestCallTime || t('pages.saleSail.notSet'))} <span class="text-body-tertiary">${escapeHtml(t('pages.saleSail.nowClockHint', { time: clockHint }))}</span></div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.callAttemptsLabel'))}</span> ${escapeHtml(String(lead.callAttempts ?? 0))}</div>
              <div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.nextStepLabel'))}</span> ${escapeHtml(lead.nextStep || t('pages.saleSail.notSet'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.industryLabel'))}</span> ${escapeHtml(lead.company?.industry || lead.industry || '-')}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.websiteLabel'))}</span> ${(lead.company?.website || lead.website) ? `<a href="${escapeHtml(lead.company?.website || lead.website)}" target="_blank" rel="noopener noreferrer">${escapeHtml(lead.company?.website || lead.website)}</a>` : '-'}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.locationLabel'))}</span> ${escapeHtml([lead.company?.city || lead.city, lead.company?.country || lead.country].filter(Boolean).join(', ') || '-')}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.companyDescriptionLabel'))}</span> ${escapeHtml(lead.company?.description || lead.companyDescription || '-')}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.currentSolutionLabel'))}</span> ${escapeHtml(lead.currentSolution || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.stakeholdersLabel'))}</span> ${escapeHtml(lead.stakeholders || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.employeesLabel'))}</span> ${escapeHtml(lead.employees || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.annualTurnoverLabel'))}</span> ${escapeHtml(lead.annualTurnover || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.profitTrendLabel'))}</span> ${escapeHtml(lead.profitTrend || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.keyPeopleLabel'))}</span> ${escapeHtml(lead.keyPeople || t('pages.saleSail.notCaptured'))}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.campaignLabel'))}</span> ${escapeHtml(campaignName)}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.callNotesLabel'))}</span> ${escapeHtml(lead.notes || '-')}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.companyNotesLabel'))}</span> ${escapeHtml(lead.companyNotes || '-')}</div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.contactNotesLabel'))}</span> ${escapeHtml(lead.contactNotes || '-')}</div>
              ${lead.referrerName ? `<div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.referredByLabel'))}</span> ${escapeHtml(lead.referrerName)}${lead.referrerEmail ? ` - <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(lead.referrerEmail)}">${escapeHtml(lead.referrerEmail)}</a>` : ''}${lead.referrerPhone ? ` - ${telLink(lead.referrerPhone)}` : ''}</div>` : ''}
            </div>
          </div></div>
          ${lead.doNotCall ? renderAlert({ tone: "danger", icon: null, role: "alert", dataAttrs: { "data-sale-sail-lead-dnc": "" }, contentHtml: `<strong>${escapeHtml(t('pages.saleSail.doNotCallHeading'))}</strong> ${escapeHtml(t('pages.saleSail.dncAlertMessage'))}` }) : ''}
          ${convertedLinks}
          ${nextAction}
          <div class="tt-card mb-3" data-sale-sail-mail-card><div class="tt-card-body"><div class="d-flex align-items-center gap-2 text-body-secondary small"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span>${escapeHtml(t('pages.saleSail.loadingMailThreads'))}</div></div></div>
          ${callScript}
          <div class="tt-card mb-3"><div class="tt-card-body">
            <h2 class="tt-card-title mb-2"><i class="bi bi-activity me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.activityLog'))}</h2>
            ${activitiesHtml(lead.activities || [], { showLinks: false })}
          </div></div>
          ${opportunitiesCard}
          ${offersCard}
        </div>
        <div class="col-lg-4">
          ${watchlist}
          ${checklistHtml(lead.checklistState || {}, { readonly: converted || !canManage, attrs: lead.id, label: t('pages.saleSail.prepAssistantLabel') })}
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
    void hydrateLeadMailCard(shell, lead, canManage && (canOperation('sale_sail', 'mail_use', null, { capabilityFallback: ['app:sale_sail:mail.use'] }) || canOperation('sale_sail', 'mail_manage', null, { capabilityFallback: ['app:sale_sail:mail.manage'] })));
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
        toast(t('pages.saleSail.nextActionSavedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        if (button) button.disabled = false;
        showError(error, t('pages.saleSail.nextActionNotSaved'));
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-suggest-next-action]')?.addEventListener('click', () => {
      const suggestion = suggestNextAction('called');
      const typeEl = shell.contentEl.querySelector('[data-sale-sail-next-action-type]');
      const atEl = shell.contentEl.querySelector('[data-sale-sail-next-action-at]');
      if (typeEl) typeEl.value = suggestion.type;
      if (atEl) atEl.value = suggestion.at;
      toast(t('pages.saleSail.suggestedFollowUpToast'), { type: 'info', title: t('pages.saleSail.nextActionTitle') });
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
      confirmAndDelete({ title: t('pages.saleSail.deleteLeadTitle'), message: t('pages.saleSail.deleteLeadConfirmMessageShort'), action: () => dataSource.deleteSaleSailLead(lead.id), done: async () => { window.location.hash = '#/sale-sail/leads'; } });
    });
    shell.actionsEl.querySelector('[data-sale-sail-claim-lead-detail]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailLead(lead.id);
        toast(t('pages.saleSail.leadClaimedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, t('pages.saleSail.leadNotClaimed'));
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-assign-lead-save]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      const ownerId = shell.contentEl.querySelector('[data-sale-sail-assign-lead]')?.value || '';
      const teamSelect = shell.contentEl.querySelector('[data-sale-sail-assign-lead-team]');
      const payload = teamSelect ? { ownerId, ownerTeamId: teamSelect.value || '' } : { ownerId };
      btn.disabled = true;
      try {
        await dataSource.assignSaleSailLead(lead.id, payload);
        toast(ownerId ? t('pages.saleSail.leadReassignedToast') : t('pages.saleSail.leadReturnedUnassignedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, t('pages.saleSail.leadNotReassigned'));
      }
    });
    if (pendingPrepState.leadId === lead.id) {
      pendingPrepState.leadId = '';
      if (canManage && !converted) {
        const nextItem = (lead.checklistState?.items || []).find((item) => !item.done && Array.isArray(item.fields) && item.fields.length);
        if (nextItem) {
          openChecklistStepModal({
            item: nextItem,
            attrs: `kick-${lead.id}`,
            onSave: async (fields) => {
              await dataSource.updateSaleSailLeadChecklist(lead.id, nextItem.id, undefined, fields);
              toast(t('pages.saleSail.prepAssistantStartedToast'), { type: 'success', title: t('pages.saleSail.title') });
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
  const state = { stage: '', search: '', ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || ''), ownerTeamId: String(ctx?.query?.ownerTeamId || '') };
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const data = await dataSource.listSaleSailOpportunities(state);
    const counts = data.counts || {};
    const opportunities = Array.isArray(data.items) ? data.items : [];
    const tabs = [['', t('pages.saleSail.tabAll')], ...SALE_SAIL_STAGE_IDS.map((stage) => [stage, t(`domain.saleSail.stage.${stage}`)])];
    shell.setHeader({
      title: t('pages.saleSail.pipeline'),
      subtitle: t('pages.saleSail.pipelineSubtitle'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-opportunity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newOpportunity'))}</button>` : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-pipeline>
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
          <div class="btn-group flex-wrap" role="tablist" aria-label="${escapeHtml(t('pages.saleSail.filterOpportunitiesByStageAria'))}">
            ${tabs.map(([value, label]) => `<button type="button" class="btn btn-sm ${state.stage === value ? 'btn-primary' : 'btn-outline-secondary'}" data-sale-sail-stage-filter="${value}">${escapeHtml(label)}${value !== '' ? ` <span class="badge text-bg-light ms-1">${Number(counts[value] || 0)}</span>` : ''}</button>`).join('')}
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <label class="small text-body-secondary" for="sale-sail-pipeline-owner">${escapeHtml(t('pages.saleSail.owner'))}</label>
            <select class="form-select form-select-sm" id="sale-sail-pipeline-owner" data-sale-sail-pipeline-owner-filter class="tt-max-w-220">
              <option value=""${state.ownerId === '' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.allVisibleOpportunities'))}</option>
              <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.myOpportunities'))}</option>
              <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.unassignedOpportunities'))}</option>
              ${(store.state.meta?.saleSailOwners || []).filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
            </select>
            ${saleSailTeamFilterHtml({ id: 'sale-sail-pipeline-team', attr: 'data-sale-sail-pipeline-team-filter', value: state.ownerTeamId, allLabel: t('pages.saleSail.allTeams'), unassigned: true })}
          </div>
        </div>
      </div></div>
      ${opportunities.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="sale-sail-opportunities-table" aria-label="${escapeHtml(t('pages.saleSail.opportunities'))}"></table></div></section>` : renderEmptyState({ title: t('pages.saleSail.noOpportunitiesYet') })}
    </div>`;
    if (opportunities.length) {
      initDataTable('#sale-sail-opportunities-table', {
        data: opportunities,
        tableClass: 'tt-table-stack',
        entityLabel: t('pages.saleSail.entityOpportunities'),
        searchPlaceholder: t('pages.saleSail.searchOpportunitiesPlaceholder'),
        pagination: opportunities.length > 10,
        rowHref: (opp) => `#/sale-sail/opportunities/${encodeURIComponent(opp.id)}`,
        columns: [
          {
            field: 'name', title: t('pages.saleSail.colOpportunity'), sortable: true,
            formatter: (value, opp) => `<div data-sale-sail-opportunity="${escapeHtml(opp.id)}"><div class="d-flex flex-wrap gap-2 align-items-center mb-1"><a class="fw-semibold" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}">${escapeHtml(opp.name)}</a>${renderDecoration(saleSailStageBadge(opp))}${saleSailTeamBadge(opp)}${saleSailOwnershipBadge(opp)}${opp.converted ? badge(t('pages.saleSail.customerCreated'), 'dark', 'bi-check-circle') : (opp.conversionReady ? badge(t('pages.saleSail.readyToConvert'), 'success', 'bi-trophy') : '')}</div><div class="small text-body-secondary">${escapeHtml(opp.companyName)}${opp.contactName ? ` - ${escapeHtml(opp.contactName)}` : ''}${opp.email ? ` - ${escapeHtml(opp.email)}` : ''}</div><div class="small text-body-secondary">${escapeHtml(opp.userName || '')}</div></div>`,
          },
          {
            field: 'amount', title: t('pages.saleSail.colCommercial'), sortable: true,
            formatter: (value, opp) => `<div class="small">${escapeHtml(t('pages.saleSail.amountWord'))} <strong>${money(opp.amount, opp.currency)}</strong><div>${escapeHtml(t('pages.saleSail.probabilityWord'))} <strong>${escapeHtml(String(opp.probability))}%</strong></div><div>${escapeHtml(t('pages.saleSail.weightedWord'))} <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong></div></div>`,
          },
          {
            field: 'expectedCloseDate', title: t('pages.saleSail.colCloseOwner'), sortable: true,
            formatter: (value, opp) => `<div class="small">${opp.expectedCloseDate ? safeDate(opp.expectedCloseDate) : `<span class="text-body-secondary">${escapeHtml(t('pages.saleSail.noCloseDate'))}</span>`}<div class="text-body-secondary">${opp.ownerId === null ? badge(t('pages.saleSail.unassigned'), 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(opp.ownerId, opp.ownerName || ''))}</div>${opp.nextStep ? `<div class="text-body-secondary">${escapeHtml(opp.nextStep)}</div>` : ''}</div>`,
          },
          {
            field: 'checklistPercent', title: t('pages.saleSail.colChecklist'), sortable: false, width: 170,
            formatter: (value, opp) => `<div>${progressBar(opp.checklistPercent ?? 0, Boolean(opp.checklistComplete))}<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.saleSail.checklistProgress', { done: String(opp.checklistDone ?? 0), total: String(opp.checklistTotal ?? 0) }))}</div></div>`,
          },
        ],
      });
    }
    shell.actionsEl.querySelector('[data-sale-sail-new-opportunity]')?.addEventListener('click', () => openOpportunityModal(null, async (opp) => {
      if (opp?.id) window.location.hash = `#/sale-sail/opportunities/${encodeURIComponent(opp.id)}`;
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-stage-filter]').forEach((btn) => btn.addEventListener('click', async () => { state.stage = btn.getAttribute('data-sale-sail-stage-filter') || ''; await draw(); }));
    shell.contentEl.querySelector('[data-sale-sail-pipeline-owner-filter]')?.addEventListener('change', async (event) => { state.ownerId = event.target.value || ''; await draw(); });
    shell.contentEl.querySelector('[data-sale-sail-pipeline-team-filter]')?.addEventListener('change', async (event) => { state.ownerTeamId = event.target.value || ''; await draw(); });
  };
  await draw();
}

async function openOpportunityReasonModal(opp, outcome, onSaved) {
  const won = outcome === 'won';
  try {
    const result = await openFormModal({
      title: t(won ? 'pages.saleSail.markWonModalTitle' : 'pages.saleSail.markLostModalTitle', { name: opp.name }),
      formName: 'sale_sail_reason',
      submitLabel: t(won ? 'pages.saleSail.markWonSubmit' : 'pages.saleSail.markLostSubmit'),
      values: { reason: won ? (opp.winReason || '') : (opp.lostReason || '') },
      intro: `<p class="text-body-secondary small mb-3">${escapeHtml(t(won ? 'pages.saleSail.markWonIntro' : 'pages.saleSail.markLostIntro'))}</p>`,
      onSubmit: async (payload) => dataSource.updateSaleSailOpportunity(opp.id, won
        ? { stage: 'won', winReason: payload.reason || '' }
        : { stage: 'lost', lostReason: payload.reason || '' }),
    });
    if (result) {
      toast(t(won ? 'pages.saleSail.opportunityMarkedWonToast' : 'pages.saleSail.opportunityMarkedLostToast'), { type: 'success', title: t('pages.saleSail.title') });
      if (typeof onSaved === 'function') await onSaved(result);
    }
  } catch (error) {
    showError(error, t('pages.saleSail.opportunityNotUpdated'));
  }
}

async function renderOpportunityDetail(shell, id) {
  const canManageGlobal = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const opp = await dataSource.getSaleSailOpportunity(id);
    const oppHasMeta = Boolean(opp.access);
    const canManage = oppHasMeta ? canOperation('sale_sail_opportunity', 'manage', opp, { capabilityFallback: ['app:sale_sail:manage'] }) : canManageGlobal;
    const canClaim = oppHasMeta ? canOperation('sale_sail_opportunity', 'claim', opp, { capabilityFallback: ['app:sale_sail:manage'] }) : (canManageGlobal && opp.ownerId === null);
    const canAssignOpp = oppHasMeta ? canOperation('sale_sail_opportunity', 'assign', opp, { capabilityFallback: ['app:sale_sail:manage'] }) : canOperation('sale_sail', 'assign', null, { capabilityFallback: ['app:sale_sail:assign'] });
    const converted = Boolean(opp.converted || opp.convertedOrganisationId);
    const won = opp.stage === 'won';
    const checklistComplete = Boolean(opp.checklistState?.complete ?? opp.checklistComplete);
    const canConvert = (oppHasMeta ? canOperation('sale_sail_opportunity', 'transfer', opp, { capabilityFallback: ['app:sale_sail:transfer'] }) : canOperation('sale_sail', 'transfer', null, { capabilityFallback: ['app:sale_sail:transfer'] })) && won && !converted && checklistComplete;
    shell.setHeader({
      title: opp.name,
      subtitle: t('pages.saleSail.opportunityDetailSubtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/sale-sail/pipeline"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.pipeline'))}</a>
        ${canClaim ? `<button type="button" class="btn btn-warning btn-sm" data-sale-sail-claim-opportunity-detail><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.claimOpportunity'))}</button>` : ''}
        ${canManage && !converted ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-opportunity><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.editAction'))}</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-opportunity><i class="bi bi-trash3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.deleteAction'))}</button>` : ''}`,
    });
    const convertedPanel = converted ? `${renderAlert({ tone: "success", icon: null, role: "status", dataAttrs: {"data-sale-sail-opportunity-converted": ""}, contentHtml: `<div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>${escapeHtml(t(opp.convertedAt ? 'pages.saleSail.customerCreatedInTTOn' : 'pages.saleSail.customerCreatedInTT', { date: safeDate(opp.convertedAt, true) }))}</div>
      <div class="small">${escapeHtml(t('pages.saleSail.ttOrganisationLabel'))} <span class="tt-mono">${escapeHtml(opp.convertedOrganisationId || '-')}</span> - ${escapeHtml(t('pages.saleSail.ttContactLabel'))} <span class="tt-mono">${escapeHtml(opp.convertedContactId || '-')}</span>${opp.convertedContractId ? ` - ${escapeHtml(t('pages.saleSail.ttDraftContractLabel'))} <span class="tt-mono">${escapeHtml(opp.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">${escapeHtml(t('pages.saleSail.viewTTCustomers'))}</a></div>` })}` : '';
    const conversionPanel = !converted ? (won
      ? `<div class="alert ${canConvert ? 'alert-success' : 'alert-warning'} d-flex flex-wrap justify-content-between align-items-center gap-2" role="status" data-sale-sail-convert-opportunity-panel>
          <div><i class="bi bi-trophy me-1" aria-hidden="true"></i><strong>${escapeHtml(t('pages.saleSail.offerAcceptedWonHeading'))}</strong> ${escapeHtml(t(canConvert ? 'pages.saleSail.convertOpportunityHint' : 'pages.saleSail.convertOpportunityBlockedHint'))}</div>
          <button type="button" class="btn btn-primary btn-sm" data-sale-sail-transfer-opportunity ${canConvert ? '' : 'disabled'} title="${escapeHtml(t(canConvert ? 'pages.saleSail.convertOpportunityTitle' : 'pages.saleSail.convertOpportunityBlockedTitle'))}"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.convertToCustomerOnboard'))}</button>
        </div>`
      : `${renderAlert({ tone: "info", icon: null, dataAttrs: {"data-sale-sail-opportunity-stage-hint": ""}, contentHtml: `<div><i class="bi bi-info-circle me-1" aria-hidden="true"></i>${t('pages.saleSail.finalStepHint', { finalStep: `<strong>${escapeHtml(t('pages.saleSail.finalStepHeading'))}</strong>`, won: `<strong>${escapeHtml(t('domain.saleSail.stage.won'))}</strong>` })}</div>
          ${canManage ? `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-mark-opportunity-won><i class="bi bi-trophy me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.markWonOfferAccepted'))}</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-mark-opportunity-lost><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.markLostSubmit'))}</button></div>` : ''}` })}`) : '';
    const onboarding = onboardingCardHtml(opp.onboarding);
    const canApproveOffers = Boolean(canOperation('sale_sail', 'approve', null, { capabilityFallback: ['app:sale_sail:offers.approve'] }));
    const offersCard = offersCardHtml(opp.offers || [], { canManage: canManage && !converted, canApprove: canApproveOffers, leadId: opp.leadId || '', opportunityId: opp.id });
    const quickLead = { id: opp.leadId || '', companyName: opp.companyName, contactName: opp.contactName, email: opp.email, interest: opp.notes, estimatedValue: opp.amount, currency: opp.currency };
    const oppCollision = saleSailCollisionAlert({ collision: opp.collision, ownership: opp.ownership });
    shell.contentEl.innerHTML = `<div data-sale-sail-opportunity-detail="${escapeHtml(opp.id)}">
      ${oppCollision}
      <div class="row g-3">
        <div class="col-lg-8">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
              ${renderDecoration(saleSailStageBadge(opp))}
              ${saleSailTeamBadge(opp)}
              ${saleSailOwnershipBadge(opp)}
              ${opp.leadId ? `<a class="small" href="#/sale-sail/leads/${encodeURIComponent(opp.leadId)}">${escapeHtml(t('pages.saleSail.viewSourceLead'))}</a>` : ''}
              ${badge(t(opp.checklistComplete ? 'pages.saleSail.prepReady' : 'pages.saleSail.prepInProgress'), opp.checklistComplete ? 'success' : 'warning')}
              ${converted ? badge(t('pages.saleSail.customerCreated'), 'dark', 'bi-check-circle') : ''}
            </div>
            <div class="row g-2 small">
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.companyLabel'))}</span> <strong>${escapeHtml(opp.companyName)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.contactLabel'))}</span> ${escapeHtml(opp.contactName || '-')}${opp.email ? ` - <a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(opp.email)}">${escapeHtml(opp.email)}</a>` : ''}</div>
              <div class="col-md-4"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.amountLabel'))}</span> <strong>${money(opp.amount, opp.currency)}</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.probabilityLabel'))}</span> <strong>${escapeHtml(String(opp.probability))}%</strong></div>
              <div class="col-md-4"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.weightedLabel'))}</span> <strong>${money(opp.weightedAmount ?? 0, opp.currency)}</strong></div>
              <div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.expectedCloseLabel'))}</span> ${safeDate(opp.expectedCloseDate)}</div>
              <div class="col-md-6">${saleSailOwnerFieldHtml({
                ownerId: opp.ownerId,
                ownerName: opp.ownerName || '',
                canAssign: canAssignOpp,
                selectAttr: 'data-sale-sail-assign-opportunity',
                saveAttr: 'data-sale-sail-assign-opportunity-save',
                wrapAttr: 'data-sale-sail-assign-opportunity-wrap',
                ariaLabel: t('pages.saleSail.assignOpportunityOwnerAria'),
                ownerTeamId: opp.ownerTeamId || '',
                teamSelectAttr: canAssignOpp ? 'data-sale-sail-assign-opportunity-team' : '',
              })}</div>
              ${opp.closedAt ? `<div class="col-md-6"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.closedLabel'))}</span> ${safeDate(opp.closedAt, true)}</div>` : ''}
              ${opp.winReason ? `<div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.winReasonLabel'))}</span> ${escapeHtml(opp.winReason)}</div>` : ''}
              ${opp.lostReason ? `<div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.lostReasonLabel'))}</span> ${escapeHtml(opp.lostReason)}</div>` : ''}
              <div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.nextStepLabel'))}</span> ${escapeHtml(opp.nextStep || t('pages.saleSail.notSet'))}</div>
              <div class="col-12"><span class="text-body-secondary">${escapeHtml(t('pages.saleSail.notesLabel'))}</span> ${escapeHtml(opp.notes || '-')}</div>
            </div>
          </div></div>
          ${convertedPanel}
          ${conversionPanel}
          ${offersCard}
          <div class="tt-card"><div class="tt-card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
              <h2 class="tt-card-title mb-0"><i class="bi bi-activity me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.activityLog'))}</h2>
              ${canManage && !converted ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.logActivity'))}</button>` : ''}
            </div>
            ${canManage && !converted ? `<div class="d-flex flex-wrap gap-2 mb-2" data-sale-sail-quick-actions>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="info_email"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.infoEmail'))}</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="follow_up"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.followUp'))}</button>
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
        title: t('pages.saleSail.offerTitlePreset', { name: opp.name }),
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
          title: t('pages.saleSail.convertOpportunityModalTitle', { name: opp.name }),
          formName: 'sale_sail_transfer',
          submitLabel: t('pages.saleSail.convertAndOnboardSubmit'),
          values: {
            opportunityName: opp.name,
            stage: 'won',
            amount: opp.amount,
            probability: opp.probability,
            expectedCloseDate: opp.expectedCloseDate || '',
            nextStep: opp.nextStep,
            createContract: false,
          },
          intro: `<p class="text-body-secondary small mb-3">${escapeHtml(t('pages.saleSail.convertOpportunityIntro'))}</p>`,
          onSubmit: async (payload) => dataSource.transferSaleSailOpportunity(opp.id, payload),
        });
        if (result?.transferred || result?.converted) {
          toast(t('pages.saleSail.convertedToast'), { type: 'success', title: t('pages.saleSail.conversionCompleteTitle') });
          await draw();
        }
      } catch (error) {
        showError(error, t('pages.saleSail.conversionFailed'));
      }
    });
    shell.actionsEl.querySelector('[data-sale-sail-claim-opportunity-detail]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      btn.disabled = true;
      try {
        await dataSource.claimSaleSailOpportunity(opp.id);
        toast(t('pages.saleSail.opportunityClaimedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, t('pages.saleSail.opportunityNotClaimed'));
      }
    });
    shell.contentEl.querySelector('[data-sale-sail-assign-opportunity-save]')?.addEventListener('click', async (event) => {
      const btn = event.currentTarget;
      const ownerId = shell.contentEl.querySelector('[data-sale-sail-assign-opportunity]')?.value || '';
      const teamSelect = shell.contentEl.querySelector('[data-sale-sail-assign-opportunity-team]');
      const payload = teamSelect ? { ownerId, ownerTeamId: teamSelect.value || '' } : { ownerId };
      btn.disabled = true;
      try {
        await dataSource.assignSaleSailOpportunity(opp.id, payload);
        toast(ownerId ? t('pages.saleSail.opportunityReassignedToast') : t('pages.saleSail.opportunityReturnedUnassignedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await draw();
      } catch (error) {
        btn.disabled = false;
        showError(error, t('pages.saleSail.opportunityNotReassigned'));
      }
    });
    shell.actionsEl.querySelector('[data-sale-sail-edit-opportunity]')?.addEventListener('click', () => openOpportunityModal(opp, draw));
    shell.actionsEl.querySelector('[data-sale-sail-delete-opportunity]')?.addEventListener('click', () => {
      confirmAndDelete({ title: t('pages.saleSail.deleteOpportunityTitle'), message: t('pages.saleSail.deleteOpportunityConfirmMessage'), action: () => dataSource.deleteSaleSailOpportunity(opp.id), done: async () => { window.location.hash = '#/sale-sail/pipeline'; } });
    });
  };
  await draw();
}

// --- Companies, contacts & activities ---------------------------------------

async function renderCompanies(shell, ctx = {}) {
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const state = { ownerTeamId: String(ctx?.query?.ownerTeamId || '') };
  const draw = async () => {
    const [companyData, contactData] = await Promise.all([
      dataSource.listSaleSailCompanies({ ownerTeamId: state.ownerTeamId }),
      dataSource.listSaleSailContacts({ ownerTeamId: state.ownerTeamId }),
    ]);
    const companyRows = Array.isArray(companyData.items) ? companyData.items : [];
    const contactRows = Array.isArray(contactData.items) ? contactData.items : [];
    shell.setHeader({
      title: t('pages.saleSail.companiesTitle'),
      subtitle: t('pages.saleSail.companiesSubtitle'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-import-vcard><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.importVcard'))}</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-new-contact><i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newContact'))}</button><button type="button" class="btn btn-primary btn-sm" data-sale-sail-new-company><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newCompany'))}</button>` : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-companies>
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: escapeHtml(t('pages.saleSail.companiesIntro')) })}
      ${(Array.isArray(store.state.meta?.saleSailTeams) && store.state.meta.saleSailTeams.length) ? `<div class="tt-card mb-3"><div class="tt-card-body py-2"><div class="d-flex flex-wrap gap-2 align-items-center">${saleSailTeamFilterHtml({ id: 'sale-sail-companies-team', attr: 'data-sale-sail-companies-team-filter', value: state.ownerTeamId, allLabel: t('pages.saleSail.allTeams'), unassigned: true })}</div></div></div>` : ''}
      <section class="tt-card tt-table-card mb-3">
        ${renderCardHead({ titleHtml: `<i class="bi bi-buildings me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.companiesHeading'))} <span class="badge text-bg-light">${escapeHtml(String(companyData.total ?? companyRows.length))}</span>` })}
        ${companyRows.length ? `<div class="tt-card-body tt-card-body-flush"><table id="sale-sail-companies-table" aria-label="${escapeHtml(t('pages.saleSail.prospectCompaniesAria'))}"></table></div>` : `<div class="tt-card-body">${renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noProspectCompaniesYet')) })}</div>`}
      </section>
      <section class="tt-card tt-table-card">
        ${renderCardHead({ titleHtml: `<i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.contactsHeading'))} <span class="badge text-bg-light">${escapeHtml(String(contactData.total ?? contactRows.length))}</span>` })}
        ${contactRows.length ? `<div class="tt-card-body tt-card-body-flush"><table id="sale-sail-contacts-table" aria-label="${escapeHtml(t('pages.saleSail.prospectContactsAria'))}"></table></div>` : `<div class="tt-card-body">${renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noProspectContactsYet')) })}</div>`}
      </section>
    </div>`;
    if (companyRows.length) {
      initDataTable('#sale-sail-companies-table', {
        data: companyRows,
        tableClass: 'tt-table-stack',
        entityLabel: t('pages.saleSail.entityProspectCompanies'),
        searchPlaceholder: t('pages.saleSail.searchProspectCompaniesPlaceholder'),
        pagination: companyRows.length > 10,
        columns: [
          {
            field: 'name', title: t('pages.saleSail.colCompany'), sortable: true,
            formatter: (value, c) => `<div data-sale-sail-company="${escapeHtml(c.id)}"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold">${escapeHtml(c.name)}</span>${renderDecoration(saleSailCompanyStatusBadge(c))}${saleSailTeamBadge(c)}${c.primaryOwnerName ? saleSailOwnershipBadge(c) : ''}${c.converted ? badge(t('pages.saleSail.inTinyTickets'), 'dark', 'bi-check-circle') : badge(t('pages.saleSail.isolatedInSaleSail'), 'light', 'bi-shield-lock')}</div><div class="small text-body-secondary">${escapeHtml(c.industry || t('pages.saleSail.industryNotSet'))}${c.city ? ` - ${escapeHtml(c.city)}` : ''}${c.country ? `, ${escapeHtml(c.country)}` : ''}${c.website ? ` - <a href="${escapeHtml(c.website)}" target="_blank" rel="noopener noreferrer">${escapeHtml(t('pages.saleSail.websiteWord'))}</a>` : ''}${c.phone ? ` - ${escapeHtml(c.phone)}` : ''}</div>${c.primaryOwnerName ? `<div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.primaryOwnerPrefix'))} ${escapeHtml(c.primaryOwnerName)}${Number(c.ownerCount || 0) > 1 ? ` (${escapeHtml(t('pages.saleSail.sharedOwnersCount', { count: String(c.ownerCount) }))})` : ''}</div>` : ''}${saleSailCollisionAlert(c)}${c.description ? `<div class="small text-body-secondary">${escapeHtml(c.description)}</div>` : ''}</div>`,
          },
          { field: 'contactCount', title: t('pages.saleSail.contactsHeading'), sortable: true, width: 110, cell: 'text' },
          { field: 'source', title: t('pages.saleSail.sourceWord'), sortable: true, formatter: (value, c) => escapeHtml(sourceLabel(c.source)) },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 230, class: 'text-nowrap', formatter: (value, c) => (!c.converted ? `<div class="d-inline-flex flex-nowrap align-items-center justify-content-end gap-1"><button type="button" class="btn btn-primary btn-sm text-nowrap" data-sale-sail-company-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-company="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.saleSail.editCompanyTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-company="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.saleSail.deleteCompanyTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : '') }] : []),
        ],
      });
    }
    if (contactRows.length) {
      initDataTable('#sale-sail-contacts-table', {
        data: contactRows,
        tableClass: 'tt-table-stack',
        entityLabel: t('pages.saleSail.entityProspectContacts'),
        searchPlaceholder: t('pages.saleSail.searchProspectContactsPlaceholder'),
        pagination: contactRows.length > 10,
        columns: [
          {
            field: 'name', title: t('pages.saleSail.colContact'), sortable: true,
            formatter: (value, c) => `<div data-sale-sail-contact="${escapeHtml(c.id)}"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold">${escapeHtml(c.name)}</span>${c.converted ? badge(t('pages.saleSail.inTinyTickets'), 'dark', 'bi-check-circle') : ''}</div><div class="small text-body-secondary">${escapeHtml(c.jobTitle || t('pages.saleSail.roleNotSet'))}${c.companyName ? ` - ${escapeHtml(c.companyName)}` : ` - ${escapeHtml(t('pages.saleSail.independentContact'))}`} ${saleSailTeamBadge(c)} ${c.primaryOwnerName ? saleSailOwnershipBadge(c) : ''}</div><div class="small text-body-secondary">${c.email ? `<a target="_blank" rel="noopener noreferrer" href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : escapeHtml(t('pages.saleSail.noEmail'))}${c.phone ? ` - ${escapeHtml(c.phone)}` : ''}${c.notes ? ` - ${escapeHtml(c.notes)}` : ''}</div>${c.primaryOwnerName ? `<div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.primaryOwnerPrefix'))} ${escapeHtml(c.primaryOwnerName)}</div>` : ''}${saleSailCollisionAlert(c)}</div>`,
          },
          ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 230, class: 'text-nowrap', formatter: (value, c) => (!c.converted ? `<div class="d-inline-flex flex-nowrap align-items-center justify-content-end gap-1"><button type="button" class="btn btn-primary btn-sm text-nowrap" data-sale-sail-contact-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-edit-contact="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.saleSail.editContactTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-contact="${escapeHtml(c.id)}" title="${escapeHtml(t('pages.saleSail.deleteContactTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button></div>` : '') }] : []),
        ],
      });
    }
    const companyById = new Map(companyRows.map((c) => [c.id, c]));
    const contactById = new Map(contactRows.map((c) => [c.id, c]));
    shell.contentEl.querySelector('[data-sale-sail-companies-team-filter]')?.addEventListener('change', async (event) => { state.ownerTeamId = event.target.value || ''; await draw(); });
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
        source: company.source || 'outbound_call', ownerTeamId: company.ownerTeamId || '',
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
        source: company?.source || contact.source || 'outbound_call', ownerTeamId: company?.ownerTeamId || contact.ownerTeamId || '',
      });
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-company]').forEach((btn) => btn.addEventListener('click', () => openCompanyModal(companyById.get(btn.getAttribute('data-sale-sail-edit-company')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-edit-contact]').forEach((btn) => btn.addEventListener('click', () => openContactModal(contactById.get(btn.getAttribute('data-sale-sail-edit-contact')), draw)));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-company]').forEach((btn) => btn.addEventListener('click', () => {
      const company = companyById.get(btn.getAttribute('data-sale-sail-delete-company'));
      confirmAndDelete({ title: t('pages.saleSail.deleteCompanyTitle'), message: t('pages.saleSail.deleteCompanyConfirmMessage', { name: company?.name || t('pages.saleSail.thisCompany') }), action: () => dataSource.deleteSaleSailCompany(company?.id), done: draw });
    }));
    shell.contentEl.querySelectorAll('[data-sale-sail-delete-contact]').forEach((btn) => btn.addEventListener('click', () => {
      const contact = contactById.get(btn.getAttribute('data-sale-sail-delete-contact'));
      confirmAndDelete({ title: t('pages.saleSail.deleteContactTitle'), message: t('pages.saleSail.deleteContactConfirmMessage', { name: contact?.name || t('pages.saleSail.thisContact') }), action: () => dataSource.deleteSaleSailContact(contact?.id), done: draw });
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
        toast(t('pages.saleSail.checklistStepSavedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await redraw();
      },
      onReopen: item.done ? async () => {
        await update(itemId, false, null);
        toast(t('pages.saleSail.checklistStepReopenedToast'), { type: 'success', title: t('pages.saleSail.title') });
        await redraw();
      } : null,
    });
  }));
}

function bindActivityButtons(shell, redraw) {
  shell.contentEl.querySelectorAll('[data-sale-sail-complete-activity]').forEach((btn) => btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      await dataSource.completeSaleSailActivity(btn.getAttribute('data-sale-sail-complete-activity'));
      toast(t('pages.saleSail.activityCompletedToast'), { type: 'success', title: t('pages.saleSail.title') });
      await redraw();
    } catch (error) {
      btn.disabled = false;
      showError(error, t('pages.saleSail.activityNotCompleted'));
    }
  }));
  shell.contentEl.querySelectorAll('[data-sale-sail-delete-activity]').forEach((btn) => btn.addEventListener('click', () => {
    const id = btn.getAttribute('data-sale-sail-delete-activity');
    confirmAndDelete({ title: t('pages.saleSail.deleteActivityTitle'), message: t('pages.saleSail.deleteActivityConfirmMessage'), action: () => dataSource.deleteSaleSailActivity(id), done: redraw });
  }));
}

async function renderActivities(shell) {
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  const draw = async () => {
    const data = await dataSource.listSaleSailActivities();
    const activities = Array.isArray(data.items) ? data.items : [];
    shell.setHeader({
      title: t('pages.saleSail.activities'),
      subtitle: t('pages.saleSail.activitiesSubtitle'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-sale-sail-log-activity><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.logActivity'))}</button>` : '',
    });
    shell.contentEl.innerHTML = `<div data-sale-sail-activity-list>
      ${activities.length ? `<section class="tt-card tt-table-card"><div class="tt-card-body tt-card-body-flush"><table id="sale-sail-activities-table" aria-label="${escapeHtml(t('pages.saleSail.activities'))}"></table></div></section>` : renderEmptyState({ title: t('pages.saleSail.noActivitiesYet') })}
    </div>`;
    if (activities.length) {
      const icons = ACTIVITY_ICONS;
      initDataTable('#sale-sail-activities-table', {
        data: activities,
        tableClass: 'tt-table-stack',
        entityLabel: t('pages.saleSail.entityActivities'),
        searchPlaceholder: t('pages.saleSail.searchActivitiesPlaceholder'),
        pagination: activities.length > 10,
        columns: [
          {
            field: 'subject', title: t('pages.saleSail.colActivity'), sortable: true,
            formatter: (value, activity) => `<div data-sale-sail-activity="${escapeHtml(activity.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1">${renderChip({ contentHtml: `<i class="bi ${icons[activity.type] || 'bi-journal-text'} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}` })}${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}${activity.done ? badge(t('pages.saleSail.doneStatus'), 'success', 'bi-check2') : badge(t('pages.saleSail.openStatus'), 'warning', 'bi-hourglass')}${activity.source === 'inbound_email' ? badge(t('pages.saleSail.inboundEmail'), 'info', 'bi-envelope-arrow-down') : ''}</div><div class="fw-semibold">${escapeHtml(activity.subject)}</div>${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body tt-pre-wrap" >${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}</div>`,
          },
          {
            field: 'leadId', title: t('pages.saleSail.colLinkedTo'), sortable: false,
            formatter: (value, activity) => {
              const linked = [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(saleSailLeadLabel(activity.leadId))}</a>` : '', activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(saleSailOpportunityLabel(activity.opportunityId))}</a>` : ''].filter(Boolean).join('<br>');
              return linked || '<span class="text-body-secondary">-</span>';
            },
          },
          {
            field: 'createdAt', title: t('pages.saleSail.colWhen'), sortable: true,
            formatter: (value, activity) => `<div class="small">${safeDate(activity.createdAt, true)}${activity.dueAt ? `<div>${escapeHtml(t('pages.saleSail.duePrefix', { date: safeDate(activity.dueAt) }))}</div>` : ''}${activity.completedAt ? `<div>${escapeHtml(t('pages.saleSail.completedPrefix', { date: safeDate(activity.completedAt, true) }))}</div>` : ''}</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right', width: 96,
            formatter: (value, activity) => `<div class="d-flex justify-content-end gap-1">${!activity.done ? `<button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-complete-activity="${escapeHtml(activity.id)}" title="${escapeHtml(t('pages.saleSail.markCompleteTitle'))}"><i class="bi bi-check2" aria-hidden="true"></i></button>` : ''}${canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] }) ? `<button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-delete-activity="${escapeHtml(activity.id)}" title="${escapeHtml(t('pages.saleSail.deleteActivityTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>` : ''}</div>`,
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

async function renderCustomers(shell) {
  let data;
  try {
    data = await dataSource.getSaleSailCustomers();
  } catch (error) {
    shell.setHeader({ title: t('pages.saleSail.ttCustomersTitle'), subtitle: t('pages.saleSail.ttCustomersSubtitle') });
    shell.contentEl.innerHTML = renderAlert({ tone: "warning", icon: null, role: "alert", dataAttrs: { "data-sale-sail-customers-error": "" }, contentHtml: `<strong>${escapeHtml(t('pages.saleSail.ttCustomerDataUnavailable'))}</strong> ${escapeHtml(errorMessage(error))}` });
    return;
  }
  const canManage = canOperation('sale_sail', 'manage', null, { capabilityFallback: ['app:sale_sail:manage'] });
  shell.setHeader({
    title: t('pages.saleSail.ttCustomersTitle'),
    subtitle: t('pages.saleSail.ttCustomersReadOnlySubtitle'),
  });
  if (data.available === false && data.reason === 'tiny_tickets_disabled') {
    shell.contentEl.innerHTML = renderAlert({ tone: "info", icon: null, role: "status", dataAttrs: { "data-sale-sail-customers-disabled": "" }, contentHtml: `<strong>${escapeHtml(t('pages.saleSail.ttDisabledHeading'))}</strong> ${t('pages.saleSail.ttDisabledInfo', { link: `<a href="#/admin/apps">${escapeHtml(t('pages.saleSail.adminAppsPluginsLink'))}</a>` })}` });
    return;
  }
  const organisations = Array.isArray(data.organisations) ? data.organisations : [];
  const contacts = Array.isArray(data.contacts) ? data.contacts : [];
  const contracts = Array.isArray(data.contracts) ? data.contracts : [];
  shell.contentEl.innerHTML = `<div data-sale-sail-customers>
    ${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div class="small"><strong>${escapeHtml(t('pages.saleSail.customersSourceHeading'))}</strong> ${t('pages.saleSail.customersReadOnlyInfo', { newLead: `<strong>${escapeHtml(t('pages.saleSail.newLead'))}</strong>`, won: escapeHtml(t('domain.saleSail.stage.won')) })}</div>` })}
    <div class="row g-3 mb-3">
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.organisations ?? organisations.length))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.organisations'))}</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contacts ?? contacts.length))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.contactsHeading'))}</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contracts ?? contracts.length))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.contracts'))}</div></div></div></div>
    </div>
    <section class="tt-card tt-table-card mb-3">
      ${renderCardHead({ titleHtml: `<i class="bi bi-buildings me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.customerOrganisations'))}` })}
      ${organisations.length ? `<div class="tt-card-body tt-card-body-flush"><table id="sale-sail-tt-orgs-table" data-sale-sail-tt-organisations aria-label="${escapeHtml(t('pages.saleSail.ttCustomerOrgsAria'))}"></table></div>` : `<div class="tt-card-body">${renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noTTOrgsVisible')) })}</div>`}
    </section>
    <div class="row g-3">
      <div class="col-lg-6"><section class="tt-card tt-table-card h-100">
        ${renderCardHead({ titleHtml: `<i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.customerContacts'))}` })}
        ${contacts.length ? `<div class="tt-card-body tt-card-body-flush"><table id="sale-sail-tt-contacts-table" data-sale-sail-tt-contacts aria-label="${escapeHtml(t('pages.saleSail.ttCustomerContactsAria'))}"></table></div>` : `<div class="tt-card-body">${renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noTTContactsVisible')) })}</div>`}
      </section></div>
      <div class="col-lg-6"><section class="tt-card tt-table-card h-100">
        ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.customerContracts'))}` })}
        ${contracts.length ? `<div class="tt-card-body tt-card-body-flush"><table id="sale-sail-tt-contracts-table" data-sale-sail-tt-contracts aria-label="${escapeHtml(t('pages.saleSail.ttCustomerContractsAria'))}"></table></div>` : `<div class="tt-card-body">${renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSail.noTTContractsVisible')) })}</div>`}
      </section></div>
    </div>
  </div>`;
  if (organisations.length) {
    initDataTable('#sale-sail-tt-orgs-table', {
      data: organisations,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.saleSail.entityCustomerOrganisations'),
      searchPlaceholder: t('pages.saleSail.searchCustomerOrganisationsPlaceholder'),
      pagination: organisations.length > 10,
      columns: [
        { field: 'name', title: t('pages.saleSail.organisationCol'), sortable: true, formatter: (value, o) => `<div data-sale-sail-tt-organisation="${escapeHtml(o.id)}"><span class="fw-semibold">${escapeHtml(o.name || '')}</span>${o.code ? ` <span class="tt-mono small text-body-secondary">${escapeHtml(o.code)}</span>` : ''}</div>` },
        { field: 'status', title: t('pages.saleSail.statusCol'), sortable: true, cell: { renderer: 'text', empty: '' } },
        { field: 'accountManagerName', title: t('pages.saleSail.colAccountManager'), sortable: true, cell: 'text' },
        { field: 'primaryContactName', title: t('pages.saleSail.colPrimaryContact'), sortable: true, cell: 'text' },
        ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 120, formatter: (value, o) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-tt-org-lead="${escapeHtml(o.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button>` }] : []),
      ],
    });
  }
  if (contacts.length) {
    initDataTable('#sale-sail-tt-contacts-table', {
      data: contacts,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.saleSail.entityCustomerContacts'),
      searchPlaceholder: t('pages.saleSail.searchCustomerContactsPlaceholder'),
      pagination: contacts.length > 10,
      columns: [
        { field: 'name', title: t('pages.saleSail.colName'), sortable: true, formatter: (value, c) => `<div data-sale-sail-tt-contact="${escapeHtml(c.id)}"><span class="fw-semibold">${escapeHtml(c.name || '')}</span>${c.jobTitle ? `<div class="small text-body-secondary">${escapeHtml(c.jobTitle)}</div>` : ''}</div>` },
        { field: 'email', title: t('pages.saleSail.colEmail'), sortable: true, cell: { renderer: 'text', empty: '' } },
        { field: 'phone', title: t('pages.saleSail.colPhone'), sortable: true, cell: 'text' },
        { field: 'organisationName', title: t('pages.saleSail.organisationCol'), sortable: true, cell: 'text' },
        ...(canManage ? [{ field: 'id', title: '', sortable: false, align: 'right', width: 120, formatter: (value, c) => `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-tt-contact-lead="${escapeHtml(c.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.newLead'))}</button>` }] : []),
      ],
    });
  }
  if (contracts.length) {
    initDataTable('#sale-sail-tt-contracts-table', {
      data: contracts,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.saleSail.entityCustomerContracts'),
      searchPlaceholder: t('pages.saleSail.searchCustomerContractsPlaceholder'),
      pagination: contracts.length > 10,
      columns: [
        { field: 'name', title: t('pages.saleSail.colContract'), sortable: true, formatter: (value, c) => `<div data-sale-sail-tt-contract="${escapeHtml(c.id)}"><span class="fw-semibold">${escapeHtml(c.name || '')}</span> <span class="tt-mono small text-body-secondary">${escapeHtml(c.reference || '')}</span></div>` },
        { field: 'organisationName', title: t('pages.saleSail.organisationCol'), sortable: true, formatter: (value, c) => escapeHtml(c.organisationName || '-') },
        { field: 'status', title: t('pages.saleSail.statusCol'), sortable: true, cell: { renderer: 'saleSail.contractStatus' } },
        { field: 'endDate', title: t('pages.saleSail.colEnds'), sortable: true, formatter: (value, c) => safeDate(c.endDate) },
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
      notes: org.code
        ? t('pages.saleSail.existingCustomerOrgNoteWithCode', { code: org.code })
        : t('pages.saleSail.existingCustomerOrgNote'),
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
      notes: contact.organisationName
        ? t('pages.saleSail.existingCustomerContactNoteAt', { organisation: contact.organisationName })
        : t('pages.saleSail.existingCustomerContactNote'),
    });
  }));
}

function formatFollowUpDay(date) {
  const raw = String(date || '');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw;
  const parsed = new Date(`${raw}T00:00:00Z`);
  if (Number.isNaN(parsed.getTime())) return raw;
  const locale = getLocale();
  const intlLocale = locale === 'de' ? 'de-DE' : (locale === 'ru' ? 'ru-RU' : 'en-GB');
  return new Intl.DateTimeFormat(intlLocale, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).format(parsed).replace(',', '');
}

async function renderFollowUps(shell) {
  shell.setHeader({
    title: t('pages.saleSail.followUpsTitle'),
    subtitle: t('pages.saleSail.followUpsSubtitle'),
    actionsHtml: `<a class="btn btn-outline-primary btn-sm" href="#/sale-sail/cold-calling"><i class="bi bi-telephone-outbound me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.coldCallingAction'))}</a>`,
  });
  let data;
  try {
    data = await dataSource.getSaleSailFollowUps({ days: 7 });
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.saleSail.followUpsUnavailable'));
    return;
  }
  const itemHtml = (item) => {
    const isOpp = item.kind === 'opportunity_close' || item.opportunityId;
    const kindLabel = item.kind === 'callback' ? t('pages.saleSail.callbackKind') : (item.kind === 'opportunity_close' ? t('pages.saleSail.expectedCloseKind') : actionTypeLabel(item.actionType || 'follow_up'));
    const href = isOpp ? `#/sale-sail/opportunities/${encodeURIComponent(item.opportunityId)}` : `#/sale-sail/leads/${encodeURIComponent(item.leadId)}`;
    return `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2" data-sale-sail-follow-up="${escapeHtml(item.leadId || item.opportunityId || '')}">
      <div class="min-w-0">
        <a class="fw-semibold" href="${href}">${escapeHtml(item.companyName || t('pages.saleSail.companyFallback'))}${item.contactName ? ` - ${escapeHtml(item.contactName)}` : ''}</a>
        <div class="small text-body-secondary">${escapeHtml(item.name || kindLabel)}${item.kind === 'opportunity_close' ? ` - ${escapeHtml(titleCase(item.stage || ''))}` : ''}${item.overdue ? ` - ${escapeHtml(t('pages.saleSail.overdue'))}` : ''}</div>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2">
        ${renderDecoration(saleSailFollowUpBadge(item, kindLabel))}
        <span class="small text-body-secondary">${item.kind === 'opportunity_close' ? safeDate(item.at) : safeDate(item.at, true)}</span>
      </div>
    </div>`;
  };
  const overdueItems = (Array.isArray(data.overdue) ? data.overdue : []);
  const overdueHtml = overdueItems.length
    ? `<div class="tt-card mb-3" data-sale-sail-followups-overdue>
        <div class="tt-card-body">
          <h2 class="tt-card-title mb-2"><i class="bi bi-exclamation-triangle me-1 text-warning" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.overdueHeading', { count: String(overdueItems.length) }))}</h2>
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
        ${items.length ? `<div class="list-group list-group-flush">${items.map(itemHtml).join('')}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.nothingScheduled'))}</div>`}
      </div></div>
    </div>`;
  }).join('');
  shell.contentEl.innerHTML = `<div data-sale-sail-follow-ups>
    ${overdueHtml}
    <div class="row g-3">${daysHtml || '<div class="col-12">' + renderEmptyState({ title: t('pages.saleSail.noFollowUpsFound') }) + '</div>'}</div>
  </div>`;
}

async function renderReports(shell, ctx = {}) {
  const state = { ownerId: String(ctx?.query?.ownerId || ctx?.query?.owner || ''), ownerTeamId: String(ctx?.query?.ownerTeamId || '') };
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const draw = async () => {
    shell.setHeader({ title: t('pages.saleSail.reportsTitle'), subtitle: t('pages.saleSail.reportsSubtitle'), actionsHtml: '' });
    let reports;
    try {
      reports = await dataSource.getSaleSailReports({ ownerId: state.ownerId, ownerTeamId: state.ownerTeamId });
    } catch (error) {
      shell.contentEl.innerHTML = renderAlert({ tone: "warning", icon: null, role: "alert", dataAttrs: { "data-sale-sail-reports-error": "" }, contentHtml: `<strong>${escapeHtml(t('pages.saleSail.reportsUnavailableHeading'))}</strong> ${escapeHtml(errorMessage(error))}` });
      return;
    }
    const sources = (reports.leads?.bySource || []).map((row) => `<tr>
      <td>${escapeHtml(sourceLabel(row.source))}</td><td class="text-end">${escapeHtml(String(row.total))}</td><td class="text-end">${escapeHtml(String(row.converted))}</td><td class="text-end">${Number(row.total) > 0 ? Math.round((Number(row.converted) * 100) / Number(row.total)) : 0}%</td>
    </tr>`).join('') || `<tr><td colspan="4" class="text-body-secondary">${escapeHtml(t('pages.saleSail.noLeadsRecorded'))}</td></tr>`;
    const reportValueList = (rows, key) => {
      const list = Array.isArray(rows) ? rows : [];
      return list.length ? list.map((row) => money(row[key] ?? 0, row.currency || '')).join(' - ') : '-';
    };
    const stages = (reports.pipeline || []).map((row) => `<tr>
      <td>${renderDecoration(saleSailStageBadge(row))}</td><td class="text-end">${escapeHtml(String(row.count))}</td><td class="text-end">${reportValueList(row.byCurrency, 'value')}</td><td class="text-end">${reportValueList(row.byCurrency, 'weighted')}</td>
    </tr>`).join('');
    const forecastRows = (reports.forecast || []).map((row) => `<tr>
      <td>${row.month === 'unscheduled' ? `<span class="text-body-secondary">${escapeHtml(t('pages.saleSail.unscheduled'))}</span>` : escapeHtml(row.month)}</td>
      <td class="text-end">${escapeHtml(String(row.count ?? 0))}</td>
      <td class="text-end">${reportValueList(row.byCurrency, 'value')}</td>
      <td class="text-end">${reportValueList(row.byCurrency, 'weighted')}</td>
    </tr>`).join('') || `<tr><td colspan="4" class="text-body-secondary">${escapeHtml(t('pages.saleSail.noPipelineForecast'))}</td></tr>`;
    const ownerRows = (reports.byOwner || []).map((row) => `<tr>
      <td>${row.ownerId === null ? `<span class="text-warning">${escapeHtml(t('pages.saleSail.unassigned'))}</span>` : escapeHtml(row.ownerName || row.ownerId || '')}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.total ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.converted ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.leads?.conversionRate ?? 0))}%</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.open ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.won ?? 0))}/${escapeHtml(String(row.opportunities?.lost ?? 0))}</td>
      <td class="text-end">${escapeHtml(String(row.opportunities?.winRate ?? 0))}%</td>
      <td class="text-end">${reportValueList(row.opportunities?.byCurrency, 'value')}<div class="text-body-secondary">${reportValueList(row.opportunities?.byCurrency, 'weighted')}</div></td>
      <td class="text-end">${escapeHtml(String(row.activities?.total ?? 0))}<div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.ownerActivityBreakdown', { calls: String(row.activities?.calls ?? 0), emails: String(row.activities?.emails ?? 0), offers: String(row.activities?.offers ?? 0) }))}</div></td>
    </tr>`).join('') || `<tr><td colspan="9" class="text-body-secondary">${escapeHtml(t('pages.saleSail.noOwnerActivity'))}</td></tr>`;
    const reasonRows = (rows) => (Array.isArray(rows) ? rows : []).map((row) => `<tr><td>${escapeHtml(row.reason || '')}</td><td class="text-end">${escapeHtml(String(row.count ?? 0))}</td></tr>`).join('');
    const winReasons = reasonRows(reports.opportunities?.winReasons) || `<tr><td colspan="2" class="text-body-secondary">${escapeHtml(t('pages.saleSail.noWinReasons'))}</td></tr>`;
    const lossReasons = reasonRows(reports.opportunities?.lossReasons) || `<tr><td colspan="2" class="text-body-secondary">${escapeHtml(t('pages.saleSail.noLossReasons'))}</td></tr>`;
    shell.contentEl.innerHTML = `<div data-sale-sail-reports>
      <div class="tt-card mb-3"><div class="tt-card-body py-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <label class="small text-body-secondary" for="sale-sail-report-owner">${escapeHtml(t('pages.saleSail.ownerTeamViewLabel'))}</label>
          <select class="form-select form-select-sm" id="sale-sail-report-owner" data-sale-sail-report-owner-filter class="tt-max-w-260">
            <option value=""${state.ownerId === '' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.allVisibleOwners'))}</option>
            <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.myRecords'))}</option>
            <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.saleSail.unassigned'))}</option>
            ${owners.filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
          </select>
          ${saleSailTeamFilterHtml({ id: 'sale-sail-report-team', attr: 'data-sale-sail-report-team-filter', value: state.ownerTeamId, allLabel: t('pages.saleSail.allTeams'), unassigned: true })}
          <span class="small text-body-secondary">${escapeHtml(t('pages.saleSail.ownerFilterHint'))}</span>
        </div>
      </div></div>
      <div class="row g-3 mb-3">
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.total ?? 0))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.leads'))}</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.leads?.conversionRate ?? 0))}%</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.leadConversion'))}</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.opportunities?.winRate ?? 0))}%</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.opportunityWinRate'))}</div></div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card h-100"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(reports.checklist?.percent ?? 0))}%</div><div class="small text-body-secondary">${escapeHtml(t('pages.saleSail.checklistCompletion'))}</div></div></div></div>
      </div>
      <div class="tt-card tt-table-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.forecastByMonth'))}</h2>
        <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-forecast><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.colMonth'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colOpenOpps'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colOpenValue'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.weightedWord'))}</th></tr></thead><tbody>${forecastRows}</tbody></table></div>
      </div></div>
      <div class="tt-card tt-table-card mb-3"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSail.performanceByOwner'))}</h2>
        <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-owners><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.owner'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.leads'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colConverted'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colConvRate'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colOpenOpps'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colWonLost'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colWinRate'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colPipelineWeighted'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.activities'))}</th></tr></thead><tbody>${ownerRows}</tbody></table></div>
      </div></div>
      <div class="row g-3">
        <div class="col-lg-6"><div class="tt-card tt-table-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">${escapeHtml(t('pages.saleSail.leadConversionBySource'))}</h2>
          <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-sources><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.sourceWord'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.leads'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colConverted'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colRate'))}</th></tr></thead><tbody>${sources}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card tt-table-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">${escapeHtml(t('pages.saleSail.pipelineByStage'))}</h2>
          <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-pipeline><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.colStage'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colCount'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.colValue'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.saleSail.weightedWord'))}</th></tr></thead><tbody>${stages}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card tt-table-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">${escapeHtml(t('pages.saleSail.winReasonsHeading'))}</h2>
          <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-win-reasons><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.colReason'))}</th><th scope="col" class="text-end">${escapeHtml(t('domain.saleSail.stage.won'))}</th></tr></thead><tbody>${winReasons}</tbody></table></div>
        </div></div></div>
        <div class="col-lg-6"><div class="tt-card tt-table-card h-100"><div class="tt-card-body">
          <h2 class="tt-card-title mb-2">${escapeHtml(t('pages.saleSail.lossReasonsHeading'))}</h2>
          <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-sale-sail-report-loss-reasons><thead><tr><th scope="col">${escapeHtml(t('pages.saleSail.colReason'))}</th><th scope="col" class="text-end">${escapeHtml(t('domain.saleSail.stage.lost'))}</th></tr></thead><tbody>${lossReasons}</tbody></table></div>
        </div></div></div>
      </div>
    </div>`;
    shell.contentEl.querySelector('[data-sale-sail-report-owner-filter]')?.addEventListener('change', async (event) => {
      state.ownerId = event.target.value || '';
      await draw();
    });
    shell.contentEl.querySelector('[data-sale-sail-report-team-filter]')?.addEventListener('change', async (event) => {
      state.ownerTeamId = event.target.value || '';
      await draw();
    });
  };
  await draw();
}

async function renderApprovals(shell) {
  const canApproveOffers = canOperation('sale_sail', 'approve', null, { capabilityFallback: ['app:sale_sail:offers.approve'] });
  shell.setHeader({
    title: t('pages.saleSail.approvalsTitle'),
    subtitle: t('pages.saleSail.approvalsSubtitle'),
    actionsHtml: '',
  });
  let offerData = { items: [] };
  try {
    offerData = canApproveOffers
      ? await dataSource.listSaleSailOffers({ status: 'pending_approval' })
      : { items: [] };
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.saleSail.approvalsUnavailable'));
    return;
  }
  const offers = Array.isArray(offerData?.items) ? offerData.items : [];
  shell.contentEl.innerHTML = `<div data-sale-sail-approvals>
    ${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div><strong>${escapeHtml(t('pages.saleSail.offerApprovalQueueHeading'))}</strong> ${escapeHtml(t('pages.saleSail.offerApprovalQueueInfo'))}</div>` })}
    <div data-sale-sail-approvals-offers>
      ${canApproveOffers ? offersCardHtml(offers, { canManage: false, canApprove: true, heading: t('pages.saleSail.pendingOfferApprovalsHeading'), showNew: false }) : renderEmptyState({ title: t('pages.saleSail.cannotReviewApprovals') })}
    </div>
  </div>`;
  const redraw = () => renderApprovals(shell);
  bindOfferControls(shell, offers, { redraw, canManage: false });
}


function createSlotShell() {
  const root = document.createElement('div');
  root.className = 'tt-sale-sail-widget';
  const actionsEl = document.createElement('div');
  actionsEl.className = 'tt-widget-actions d-flex flex-wrap gap-2 mb-2';
  const contentEl = document.createElement('div');
  root.append(actionsEl, contentEl);
  return {
    root,
    contentEl,
    actionsEl,
    setHeader(meta = {}) {
      actionsEl.innerHTML = meta.actionsHtml || '';
    },
  };
}

function slotId(api) {
  return String(api?.objectId || api?.routeParams?.id || api?.routeParams?.objectId || '').trim();
}

function slotNotice(message) {
  return renderAlert({ tone: 'warning', icon: null, role: 'alert', contentHtml: escapeHtml(message) });
}

export async function saleSailOverviewSlot(api) {
  const shell = createSlotShell();
  await renderOverview(shell, { query: api?.query || {} });
  return shell.root;
}

export async function saleSailLeadWorkspaceSlot(api) {
  const id = slotId(api);
  if (!id) return slotNotice(t('pages.saleSail.unableLoadSaleSail'));
  const shell = createSlotShell();
  await renderLeadDetail(shell, id);
  return shell.root;
}

export async function saleSailOpportunityWorkspaceSlot(api) {
  const id = slotId(api);
  if (!id) return slotNotice(t('pages.saleSail.unableLoadSaleSail'));
  const shell = createSlotShell();
  await renderOpportunityDetail(shell, id);
  return shell.root;
}

export async function saleSailApprovalsSlot() {
  const shell = createSlotShell();
  await renderApprovals(shell);
  return shell.root;
}

export async function saleSailMailboxSlot(api) {
  const shell = createSlotShell();
  await renderMailbox(shell, {
    status: String(api?.query?.status || ''),
    ownerId: String(api?.query?.ownerId || api?.query?.owner || ''),
    ownerTeamId: String(api?.query?.ownerTeamId || api?.query?.ownerTeamId || ''),
  });
  return shell.root;
}

export async function saleSailColdCallingSlot() {
  const shell = createSlotShell();
  await renderColdCalling(shell);
  return shell.root;
}

export async function saleSailFollowUpsSlot() {
  const shell = createSlotShell();
  await renderFollowUps(shell);
  return shell.root;
}

export async function saleSailCustomersSlot() {
  const shell = createSlotShell();
  await renderCustomers(shell);
  return shell.root;
}

export async function saleSailReportsSlot(api) {
  const shell = createSlotShell();
  await renderReports(shell, { query: api?.query || {} });
  return shell.root;
}


function renderPolicyOptions(selected) {
  const options = [
    ['create_lead', 'pages.saleSailMailSettings.policyCreateLead'],
    ['ignore', 'pages.saleSailMailSettings.policyIgnore'],
  ];
  return options.map(([value, labelKey]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(t(labelKey))}</option>`).join('');
}

function renderSharingOptions(selected) {
  const options = [
    ['owner_only', 'pages.saleSailMailSettings.sharingModeOwnerOnly'],
    ['team_shared', 'pages.saleSailMailSettings.sharingModeTeamShared'],
    ['tenant_view_all', 'pages.saleSailMailSettings.sharingModeTenantViewAll'],
  ];
  return options.map(([value, labelKey]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(t(labelKey))}</option>`).join('');
}

export async function saleSailMailSettingsSlot(api) {
  void api;

    const shell = createSlotShell();
    let settings;
    try {
      settings = await dataSource.getSaleSailMailSettings();
    } catch (error) {
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.saleSailMailSettings.unavailable'));
      return shell.root;
    }

    const canManage = canOperation('sale_sail_mail_settings', 'manage', settings, { capabilityFallback: ['core:admin.tenant', 'app:sale_sail:mail.manage'] });
    const accounts = Array.isArray(settings.accounts) ? settings.accounts : [];
    const outbound = Array.isArray(settings.outboundAccounts) ? settings.outboundAccounts : [];
    const known = Array.isArray(settings.knownDomains) ? settings.knownDomains : [];
    const allowed = Array.isArray(settings.allowedDomains) ? settings.allowedDomains : [];
    const agents = Array.isArray(settings.agents?.items) ? settings.agents.items : [];
    const accountById = new Map(accounts.map((account) => [account.id, account]));
    const defaultAccount = accountById.get(settings.defaultAccountId || '');
    const mailProfileCode = '<code>"mailProfile": "sale_sail"</code>';
    const mailAgentCode = '<code>bin/mail-agent</code>';
    const usersRolesLink = `<a href="#/admin/users">${escapeHtml(t('pages.saleSailMailSettings.usersRolesApiTokens'))}</a>`;
    const addMailAccountLink = `<a href="#/admin/mail">${escapeHtml(t('pages.saleSailMailSettings.addMailAccount'))}</a>`;
    const plainTextIntro = t('pages.saleSailMailSettings.plainTextIntro', {
      plainTextLead: `<strong>${escapeHtml(t('pages.saleSailMailSettings.plainTextLead'))}</strong>`,
      mailAgentCode,
      mailProfileCode,
      mailGateway: `<strong>${escapeHtml(t('pages.saleSailMailSettings.mailGateway'))}</strong>`,
      usersRolesLink,
    });

    shell.contentEl.innerHTML = `<div data-sale-sail-mail-settings>
      ${renderAlert({ tone: "info", icon: "bi-envelope-paper", contentHtml: `<div>${plainTextIntro}</div>` })}
      <section class="tt-card mb-3" data-sale-sail-mail-settings-form-card>
        ${renderCardHead({ titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.senderPolicyTitle'))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.senderPolicySubtitle')) })}
        <div class="tt-card-body">
          <form data-sale-sail-mail-settings-form novalidate>
            <div class="row g-3">
              <div class="col-12 col-lg-6">
                <label class="form-label" for="sale-sail-mail-default-account">${escapeHtml(t('pages.saleSailMailSettings.defaultAccountLabel'))}</label>
                <select class="form-select" id="sale-sail-mail-default-account" name="defaultAccountId" data-sale-sail-mail-default-account ${canManage ? '' : 'disabled'}>
                  <option value="">${escapeHtml(t('pages.saleSailMailSettings.firstEnabledOutbound'))}</option>
                  ${outbound.map((account) => `<option value="${escapeHtml(account.id)}"${account.id === (settings.defaultAccountId || '') ? ' selected' : ''}>${escapeHtml(account.name || account.email)} - ${escapeHtml(account.email)}${account.isDefault ? ` (${escapeHtml(t('pages.saleSailMailSettings.frameworkDefault'))})` : ''}</option>`).join('')}
                </select>
                <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.accountsManagedPrefix'))} <a href="#/admin/mail">${escapeHtml(t('pages.saleSailMailSettings.mailAccountsLink'))}</a>.</div>
              </div>
              <div class="col-12 col-lg-6">
                <label class="form-label" for="sale-sail-mail-unknown-policy">${escapeHtml(t('pages.saleSailMailSettings.unknownSenderPolicyLabel'))}</label>
                <select class="form-select" id="sale-sail-mail-unknown-policy" name="unknownSenderPolicy" data-sale-sail-mail-unknown-policy ${canManage ? '' : 'disabled'}>
                  ${renderPolicyOptions(settings.unknownSenderPolicy || 'create_lead')}
                </select>
                <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.unknownPolicyHelp'))}</div>
              </div>
              <div class="col-12 col-lg-6">
                <label class="form-label" for="sale-sail-mail-sharing-mode">${escapeHtml(t('pages.saleSailMailSettings.sharingModeLabel'))}</label>
                <select class="form-select" id="sale-sail-mail-sharing-mode" name="sharingMode" data-sale-sail-mail-sharing-mode ${canManage ? '' : 'disabled'}>
                  ${renderSharingOptions(settings.sharingMode || 'owner_only')}
                </select>
                <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.sharingModeHelp'))}</div>
              </div>
              <div class="col-12">
                <label class="form-label" for="sale-sail-mail-allowed-domains">${escapeHtml(t('pages.saleSailMailSettings.allowedDomainsLabel'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('pages.saleSailMailSettings.allowedDomainsHint'))}</span></label>
                <textarea class="form-textarea form-control font-monospace" id="sale-sail-mail-allowed-domains" name="allowedDomains" rows="3" data-sale-sail-mail-allowed-domains ${canManage ? '' : 'disabled'} placeholder="partner.example">${escapeHtml(allowed.join('\n'))}</textarea>
                <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.freeMailNote'))}</div>
              </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
              ${canManage ? `<button type="submit" class="btn btn-primary" data-sale-sail-mail-settings-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.saveButton'))}</button>` : ''}
              <span class="small text-body-secondary">${badge(defaultAccount ? t('pages.saleSailMailSettings.defaultAccountBadge', { name: defaultAccount.name || defaultAccount.email || '' }) : t('pages.saleSailMailSettings.usesFirstOutboundBadge'), 'secondary', 'bi-envelope')}</span>
            </div>
          </form>
        </div>
      </section>
      <div class="row g-3">
        <div class="col-lg-7"><section class="tt-card tt-table-card h-100" data-sale-sail-known-domains>
          ${renderCardHead({ titleHtml: `<i class="bi bi-globe2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.knownDomainsTitle', { count: known.length }))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.knownDomainsSubtitle')) })}
          <div class="tt-card-body">
            ${known.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">
              <thead><tr><th scope="col">${escapeHtml(t('pages.saleSailMailSettings.colDomain'))}</th><th scope="col">${escapeHtml(t('pages.saleSailMailSettings.colMatchedCompanies'))}</th></tr></thead>
              <tbody>${known.map((row) => `<tr data-sale-sail-known-domain="${escapeHtml(row.domain || '')}"><td><span class="tt-mono">${escapeHtml(row.domain || '')}</span></td><td>${(Array.isArray(row.companies) ? row.companies : []).map((company) => `<a class="me-2" href="#/sale-sail/companies">${escapeHtml(company.name || company.id || '')}</a>`).join('')}</td></tr>`).join('')}</tbody>
            </table></div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSailMailSettings.noKnownDomains')) })}
          </div>
        </section></div>
        <div class="col-lg-5">
          <section class="tt-card mb-3" data-sale-sail-mail-accounts>
            ${renderCardHead({ titleHtml: `<i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.sharedAccountsTitle', { count: accounts.length }))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.sharedAccountsSubtitle')) })}
            <div class="tt-card-body">
              ${accounts.length ? `<div class="list-group list-group-flush">${accounts.map((account) => `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2"><div class="min-w-0"><strong>${escapeHtml(account.name || account.email)}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(account.email || '')}</div></div><div class="d-flex flex-wrap align-items-center gap-1">${account.enabled ? badge(t('pages.saleSailMailSettings.enabledBadge'), 'success', 'bi-check-circle') : badge(t('pages.saleSailMailSettings.disabledBadge'), 'secondary', 'bi-pause-circle')}${account.outboundEnabled ? badge(t('pages.saleSailMailSettings.outboundBadge'), 'primary', 'bi-send') : ''}${account.inboundEnabled ? badge(t('pages.saleSailMailSettings.inboundBadge'), 'info', 'bi-inbox') : ''}</div></div>`).join('')}</div>` : `<div class="tt-small text-body-secondary">${t('pages.saleSailMailSettings.noSharedAccounts', { link: addMailAccountLink })}</div>`}
            </div>
          </section>
          <section class="tt-card" data-sale-sail-mail-agents>
            ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.mailAgentsTitle', { count: agents.length }))}`, subtitleHtml: t('pages.saleSailMailSettings.agentsSubtitle', { profile: mailProfileCode }) })}
            <div class="tt-card-body">
              ${agents.length ? `<div class="list-group list-group-flush">${agents.map((agent) => `<div class="list-group-item px-0 py-2 small"><strong>${escapeHtml(agent.agentName || t('pages.saleSailMailSettings.agentFallback'))}</strong>${agent.version ? ` ${renderChip({ label: agent.version })}` : ''}<div class="text-body-secondary">${escapeHtml((Array.isArray(agent.accounts) ? agent.accounts : []).join(', ') || t('pages.saleSailMailSettings.noAccountsReported'))} - ${escapeHtml(formatDateTime(agent.lastSeenAt || '', 'UTC'))}</div></div>`).join('')}</div>` : `<div class="small text-body-secondary">${t('pages.saleSailMailSettings.noAgents', { command: mailAgentCode, profile: mailProfileCode })}</div>`}
            </div>
          </section>
        </div>
      </div>
    </div>`;

    const form = shell.contentEl.querySelector('[data-sale-sail-mail-settings-form]');
    form?.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (!canManage) return;
      const button = form.querySelector('[data-sale-sail-mail-settings-save]');
      if (button) button.disabled = true;
      try {
        await dataSource.saveSaleSailMailSettings({
          defaultAccountId: form.querySelector('[data-sale-sail-mail-default-account]')?.value || '',
          unknownSenderPolicy: form.querySelector('[data-sale-sail-mail-unknown-policy]')?.value || 'create_lead',
          sharingMode: form.querySelector('[data-sale-sail-mail-sharing-mode]')?.value || 'owner_only',
          allowedDomains: form.querySelector('[data-sale-sail-mail-allowed-domains]')?.value || '',
        });
        toast(t('pages.saleSailMailSettings.savedToast'), { type: 'success', title: t('pages.saleSailMailSettings.title') });
        const refreshed = await saleSailMailSettingsSlot();
        shell.contentEl.replaceChildren(...refreshed.childNodes);
      } catch (error) {
        if (button) button.disabled = false;
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        toast(fields[0] || error?.message || t('pages.saleSailMailSettings.saveFailedMessage'), { type: 'danger', title: t('pages.saleSailMailSettings.saveFailedTitle') });
      }
    });
  return shell.root;
}

export function registerSaleSailSlots() {
  registerFrameworkSlot('sale-sail-overview', saleSailOverviewSlot);
  registerFrameworkSlot('sale-sail-lead-workspace', saleSailLeadWorkspaceSlot);
  registerFrameworkSlot('sale-sail-opportunity-workspace', saleSailOpportunityWorkspaceSlot);
  registerFrameworkSlot('sale-sail-approvals', saleSailApprovalsSlot);
  registerFrameworkSlot('sale-sail-mailbox', saleSailMailboxSlot);
  registerFrameworkSlot('sale-sail-mail-settings', saleSailMailSettingsSlot);
  registerFrameworkSlot('sale-sail-cold-calling', saleSailColdCallingSlot);
  registerFrameworkSlot('sale-sail-follow-ups', saleSailFollowUpsSlot);
  registerFrameworkSlot('sale-sail-customers', saleSailCustomersSlot);
  registerFrameworkSlot('sale-sail-reports', saleSailReportsSlot);
}

registerSaleSailSlots();
