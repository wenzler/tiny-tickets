/**
 * Sale Sail — CRM workspace app.
 * Pipeline overview, leads with the checklist-driven cold-call-to-sale
 * assistant, opportunities, isolated prospect companies/contacts, activities,
 * read-only Tiny Tickets customer views (via cross-app grants) and reports.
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
  quickActivityDefaults, offeringTemplateBody, recapTemplatePreset, saleSailTemplates, mergeTemplate, DEFAULT_SALE_SAIL_TEMPLATES,
} from '../ui/sale-sail-widgets.js';
import { bestTimeNextDayIso, buildCallScriptSections, callScriptHtml, localClockHint, nextActionCardHtml, onboardingCardHtml, openCallScriptEditor, openTemplateModal, ownerLabel, suggestNextAction, watchlistCardHtml } from '../ui/sale-sail-lead-widgets.js';
import { openSaleSailImportModal, renderColdCalling } from '../ui/sale-sail-cold-calling.js';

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
  const statCard = (label, value, icon, href, tone = 'primary') => renderLinkStatCard({
    label,
    value,
    icon,
    href,
    tone,
    dataAttrs: { 'data-sale-sail-stat': label.toLowerCase().replace(/\s+/g, '-') },
  });
  const currencyTotals = Array.isArray(pipeline.currencies) ? pipeline.currencies : [];
  const pipelineSummary = currencyTotals.length
    ? currencyTotals.map((row) => `${escapeHtml(row.currency || '')} ${money(row.openValue || 0)} open · ${money(row.weightedValue || 0)} weighted · ${money(row.wonValue || 0)} won`).join(' | ')
    : 'No pipeline value yet.';
  const valueList = (rows, key = 'value') => {
    const list = Array.isArray(rows) ? rows : [];
    return list.length ? list.map((row) => money(row[key] ?? 0, row.currency || '')).join(' · ') : '—';
  };
  const stageRows = (pipeline.stages || []).map((row) => `<tr>
    <td>${renderDecoration(saleSailStageBadge(row))}</td>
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
      <div class="text-end">${renderDecoration(saleSailLeadStatusBadge(lead))}
      <div class="small text-body-secondary mt-1">Checklist ${escapeHtml(String(lead.checklistDone ?? 0))}/${escapeHtml(String(lead.checklistTotal ?? 0))}</div></div>
    </div>
  </a>`).join('') || renderEmptyState({ icon: "bi-inbox", contentHtml: "No leads yet. Create the first lead to start calling." });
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
            <select class="form-select form-select-sm" id="sale-sail-leads-owner" data-sale-sail-leads-owner-filter class="tt-max-w-220">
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
      ${leads.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-leads-table" aria-label="Leads"></table></div></div></div>' : renderEmptyState({ title: 'No leads match your filters.' })}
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
            formatter: (value, lead) => `<div data-sale-sail-lead="${escapeHtml(lead.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><a class="fw-semibold" href="#/sale-sail/leads/${encodeURIComponent(lead.id)}">${escapeHtml(lead.companyName)} · ${escapeHtml(lead.contactName)}</a>${renderDecoration(saleSailLeadStatusBadge(lead))}${renderDecoration(saleSailLeadRatingBadge(lead))}${lead.campaignName ? badge(lead.campaignName, 'primary', 'bi-megaphone') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}</div><div class="small text-body-secondary">${escapeHtml(lead.email)}${lead.phone ? ` · ${escapeHtml(lead.phone)}` : ''}${lead.jobTitle ? ` · ${escapeHtml(lead.jobTitle)}` : ''}</div><div class="small text-body-secondary">Source: ${escapeHtml(sourceLabel(lead.source))} · Value: <strong>${money(lead.estimatedValue, lead.currency)}</strong>${lead.ownerId === null ? ' · <span class="text-warning">Unassigned</span>' : (lead.ownerName ? ` · Owner ${escapeHtml(lead.ownerName)}` : '')}</div></div>`,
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
    const statusBadges = `${renderDecoration(saleSailLeadStatusBadge(lead))} ${renderDecoration(saleSailLeadRatingBadge(lead))} ${lead.source ? badge(sourceLabel(lead.source), 'secondary', 'bi-signpost') : ''}${lead.doNotCall ? badge('Do not call', 'danger', 'bi-slash-circle') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(`${lead.callAttempts} attempt${Number(lead.callAttempts) === 1 ? '' : 's'}`, 'light', 'bi-telephone') : ''}`;
    const convertedLinks = converted ? `${renderAlert({ tone: "success", icon: null, role: "status", dataAttrs: {"data-sale-sail-converted": ""}, contentHtml: `<div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Transferred into Tiny Tickets${lead.convertedAt ? ` on ${safeDate(lead.convertedAt, true)}` : ''}</div>
      <div class="small">Tiny Tickets organisation <span class="tt-mono">${escapeHtml(lead.convertedOrganisationId || '—')}</span> · contact <span class="tt-mono">${escapeHtml(lead.convertedContactId || '—')}</span>${lead.convertedContractId ? ` · draft contract <span class="tt-mono">${escapeHtml(lead.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">View Tiny Tickets customers</a></div>` })}` : '';
    const opportunities = (lead.opportunities || []).map((opp) => `<a class="list-group-item list-group-item-action px-0" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}" data-sale-sail-lead-opportunity="${escapeHtml(opp.id)}">
      <div class="d-flex justify-content-between gap-2"><span class="fw-semibold">${escapeHtml(opp.name)}</span>${renderDecoration(saleSailStageBadge(opp))}</div>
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
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${lead.ownerId === null ? badge('Unassigned', 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(lead.ownerId, lead.ownerName || ''))}${canAssignLead ? `<div class="d-flex flex-wrap gap-1 align-items-center mt-1" data-sale-sail-assign-lead-wrap><select class="form-select form-select-sm tt-max-w-220"  data-sale-sail-assign-lead aria-label="Assign lead owner"><option value=""${!lead.ownerId ? ' selected' : ''}>Unassigned</option>${(store.state.meta?.saleSailOwners || []).map((o) => `<option value="${escapeHtml(o.id)}"${lead.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}</select><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-assign-lead-save>Assign</button></div>` : ''}</div>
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
          ${lead.doNotCall ? renderAlert({ tone: "danger", icon: null, role: "alert", dataAttrs: { "data-sale-sail-lead-dnc": "" }, contentHtml: "<strong>Do not call.</strong> This lead is flagged do not call and is excluded from the calling queue. Edit the lead to remove the flag." }) : ''}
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
    const tabs = [['', 'All'], ...SALE_SAIL_STAGE_IDS.map((stage) => [stage, titleCase(stage)])];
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
            <select class="form-select form-select-sm" id="sale-sail-pipeline-owner" data-sale-sail-pipeline-owner-filter class="tt-max-w-220">
              <option value=""${state.ownerId === '' ? ' selected' : ''}>All visible opportunities</option>
              <option value="me"${state.ownerId === 'me' ? ' selected' : ''}>My opportunities</option>
              <option value="unassigned"${state.ownerId === 'unassigned' ? ' selected' : ''}>Unassigned opportunities</option>
              ${(store.state.meta?.saleSailOwners || []).filter((o) => o.id && o.id !== 'me').map((o) => `<option value="${escapeHtml(o.id)}"${state.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}
            </select>
          </div>
        </div>
      </div></div>
      ${opportunities.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-opportunities-table" aria-label="Opportunities"></table></div></div></div>' : renderEmptyState({ title: 'No opportunities yet.' })}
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
            formatter: (value, opp) => `<div data-sale-sail-opportunity="${escapeHtml(opp.id)}"><div class="d-flex flex-wrap gap-2 align-items-center mb-1"><a class="fw-semibold" href="#/sale-sail/opportunities/${encodeURIComponent(opp.id)}">${escapeHtml(opp.name)}</a>${renderDecoration(saleSailStageBadge(opp))}${opp.converted ? badge('Customer created', 'dark', 'bi-check-circle') : (opp.conversionReady ? badge('Ready to convert', 'success', 'bi-trophy') : '')}</div><div class="small text-body-secondary">${escapeHtml(opp.companyName)}${opp.contactName ? ` · ${escapeHtml(opp.contactName)}` : ''}${opp.email ? ` · ${escapeHtml(opp.email)}` : ''}</div><div class="small text-body-secondary">${escapeHtml(opp.userName || '')}</div></div>`,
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
    const convertedPanel = converted ? `${renderAlert({ tone: "success", icon: null, role: "status", dataAttrs: {"data-sale-sail-opportunity-converted": ""}, contentHtml: `<div class="fw-semibold mb-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Customer created in Tiny Tickets${opp.convertedAt ? ` on ${safeDate(opp.convertedAt, true)}` : ''}</div>
      <div class="small">Tiny Tickets organisation <span class="tt-mono">${escapeHtml(opp.convertedOrganisationId || '—')}</span> · contact <span class="tt-mono">${escapeHtml(opp.convertedContactId || '—')}</span>${opp.convertedContractId ? ` · draft contract <span class="tt-mono">${escapeHtml(opp.convertedContractId)}</span>` : ''}.
      <a class="ms-1" href="#/sale-sail/customers">View Tiny Tickets customers</a></div>` })}` : '';
    const conversionPanel = !converted ? (won
      ? `<div class="alert ${canConvert ? 'alert-success' : 'alert-warning'} d-flex flex-wrap justify-content-between align-items-center gap-2" role="status" data-sale-sail-convert-opportunity-panel>
          <div><i class="bi bi-trophy me-1" aria-hidden="true"></i><strong>Offer accepted (Won).</strong> ${canConvert ? 'Convert this opportunity to create the Tiny Tickets customer and start onboarding.' : 'Complete the preparation checklist and required fields, and make sure your role can transfer customers.'}</div>
          <button type="button" class="btn btn-primary btn-sm" data-sale-sail-transfer-opportunity ${canConvert ? '' : 'disabled'} title="${escapeHtml(canConvert ? 'Create Tiny Tickets customer records and onboarding tasks' : 'Complete the checklist; transfer permission is also required')}"><i class="bi bi-send me-1" aria-hidden="true"></i>Convert to customer &amp; onboard</button>
        </div>`
      : `${renderAlert({ tone: "info", icon: null, dataAttrs: {"data-sale-sail-opportunity-stage-hint": ""}, contentHtml: `<div><i class="bi bi-info-circle me-1" aria-hidden="true"></i><strong>Final step:</strong> when the prospect accepts the offer, move this opportunity to <strong>Won</strong>. That unlocks conversion into a Tiny Tickets customer and the onboarding checklist.</div>
          ${canManage ? `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-success btn-sm" data-sale-sail-mark-opportunity-won><i class="bi bi-trophy me-1" aria-hidden="true"></i>Mark Won (offer accepted)</button><button type="button" class="btn btn-outline-danger btn-sm" data-sale-sail-mark-opportunity-lost><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Mark Lost</button></div>` : ''}` })}`) : '';
    const onboarding = onboardingCardHtml(opp.onboarding);
    const canApproveOffers = Boolean(opp.permissions?.canApproveOffers ?? store.can('app:sale_sail:offers.approve'));
    const offersCard = offersCardHtml(opp.offers || [], { canManage: canManage && !converted, canApprove: canApproveOffers, leadId: opp.leadId || '', opportunityId: opp.id });
    const quickLead = { id: opp.leadId || '', companyName: opp.companyName, contactName: opp.contactName, email: opp.email, interest: opp.notes, estimatedValue: opp.amount, currency: opp.currency };
    shell.contentEl.innerHTML = `<div data-sale-sail-opportunity-detail="${escapeHtml(opp.id)}">
      <div class="row g-3">
        <div class="col-lg-8">
          <div class="tt-card mb-3"><div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
              ${renderDecoration(saleSailStageBadge(opp))}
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
              <div class="col-md-6"><span class="text-body-secondary">Owner:</span> ${opp.ownerId === null ? badge('Unassigned', 'warning', 'bi-person-exclamation') : escapeHtml(ownerLabel(opp.ownerId, opp.ownerName || ''))}${canAssignOpp ? `<div class="d-flex flex-wrap gap-1 align-items-center mt-1" data-sale-sail-assign-opportunity-wrap><select class="form-select form-select-sm tt-max-w-220"  data-sale-sail-assign-opportunity aria-label="Assign opportunity owner"><option value=""${!opp.ownerId ? ' selected' : ''}>Unassigned</option>${(store.state.meta?.saleSailOwners || []).map((o) => `<option value="${escapeHtml(o.id)}"${opp.ownerId === o.id ? ' selected' : ''}>${escapeHtml(o.label || o.name || o.id)}</option>`).join('')}</select><button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-assign-opportunity-save>Assign</button></div>` : ''}</div>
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
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: `Prospect companies and contacts are optional directory/dedupe records; leads carry their own company/contact snapshot and profile.` })}
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <h2 class="tt-card-title mb-0"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Companies <span class="badge text-bg-light">${escapeHtml(String(companyData.total ?? companyRows.length))}</span></h2>
        </div>
        ${companyRows.length ? '<div class="table-responsive"><table id="sale-sail-companies-table" aria-label="Prospect companies"></table></div>' : renderEmptyState({ icon: "bi-inbox", contentHtml: "No prospect companies yet." })}
      </div></div>
      <div class="tt-card"><div class="tt-card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <h2 class="tt-card-title mb-0"><i class="bi bi-people me-1" aria-hidden="true"></i>Contacts <span class="badge text-bg-light">${escapeHtml(String(contactData.total ?? contactRows.length))}</span></h2>
        </div>
        ${contactRows.length ? '<div class="table-responsive"><table id="sale-sail-contacts-table" aria-label="Prospect contacts"></table></div>' : renderEmptyState({ icon: "bi-inbox", contentHtml: "No prospect contacts yet." })}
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
            formatter: (value, c) => `<div data-sale-sail-company="${escapeHtml(c.id)}"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="fw-semibold">${escapeHtml(c.name)}</span>${renderDecoration(saleSailCompanyStatusBadge(c))}${c.converted ? badge('In Tiny Tickets', 'dark', 'bi-check-circle') : badge('Isolated in Sale Sail', 'light', 'bi-shield-lock')}</div><div class="small text-body-secondary">${escapeHtml(c.industry || 'Industry not set')}${c.city ? ` · ${escapeHtml(c.city)}` : ''}${c.country ? `, ${escapeHtml(c.country)}` : ''}${c.website ? ` · <a href="${escapeHtml(c.website)}" target="_blank" rel="noopener noreferrer">Website</a>` : ''}${c.phone ? ` · ${escapeHtml(c.phone)}` : ''}</div>${c.description ? `<div class="small text-body-secondary">${escapeHtml(c.description)}</div>` : ''}</div>`,
          },
          { field: 'contactCount', title: 'Contacts', sortable: true, width: 110, cell: 'text' },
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
      ${activities.length ? '<div class="tt-card"><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table id="sale-sail-activities-table" aria-label="Activities"></table></div></div></div>' : renderEmptyState({ title: 'No activities logged yet.' })}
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
            formatter: (value, activity) => `<div data-sale-sail-activity="${escapeHtml(activity.id)}"><div class="d-flex flex-wrap align-items-center gap-2 mb-1">${renderChip({ contentHtml: `<i class="bi ${icons[activity.type] || 'bi-journal-text'} me-1" aria-hidden="true"></i>${escapeHtml(titleCase(activity.type))}` })}${activity.direction ? badge(titleCase(activity.direction), 'secondary') : ''}${activity.done ? badge('Done', 'success', 'bi-check2') : badge('Open', 'warning', 'bi-hourglass')}${activity.source === 'inbound_email' ? badge('Inbound email', 'info', 'bi-envelope-arrow-down') : ''}</div><div class="fw-semibold">${escapeHtml(activity.subject)}</div>${activity.body ? `<div class="small text-body-secondary tt-sale-activity-body tt-pre-wrap" >${escapeHtml(normaliseMultiline(activity.body))}</div>` : ''}</div>`,
          },
          {
            field: 'leadId', title: 'Linked to', sortable: false,
            formatter: (value, activity) => {
              const linked = [activity.leadId ? `<a href="#/sale-sail/leads/${encodeURIComponent(activity.leadId)}">${escapeHtml(saleSailLeadLabel(activity.leadId))}</a>` : '', activity.opportunityId ? `<a href="#/sale-sail/opportunities/${encodeURIComponent(activity.opportunityId)}">${escapeHtml(saleSailOpportunityLabel(activity.opportunityId))}</a>` : ''].filter(Boolean).join('<br>');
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

async function renderCustomers(shell) {
  let data;
  try {
    data = await dataSource.getSaleSailCustomers();
  } catch (error) {
    shell.setHeader({ title: 'Tiny Tickets customers', subtitle: 'Current customers, contacts and contracts from Tiny Tickets' });
    shell.contentEl.innerHTML = renderAlert({ tone: "warning", icon: null, role: "alert", dataAttrs: { "data-sale-sail-customers-error": "" }, contentHtml: `<strong>Tiny Tickets customer data is unavailable.</strong> ${escapeHtml(errorMessage(error))}` });
    return;
  }
  const canManage = store.can('app:sale_sail:manage');
  shell.setHeader({
    title: 'Tiny Tickets customers',
    subtitle: 'Read-only Tiny Tickets customers, contacts and contracts — start a new lead/deal for an existing customer',
  });
  if (data.available === false && data.reason === 'tiny_tickets_disabled') {
    shell.contentEl.innerHTML = renderAlert({ tone: "info", icon: null, role: "status", dataAttrs: { "data-sale-sail-customers-disabled": "" }, contentHtml: `<strong>Tiny Tickets is disabled for this tenant.</strong> Sale Sail runs as a CRM without Tiny Tickets customer views or conversion. Enable the Tiny Tickets app in <a href="#/admin/apps">Administration → Apps &amp; plugins</a> when you want to transfer or convert records into Tiny Tickets customers.` });
    return;
  }
  const organisations = Array.isArray(data.organisations) ? data.organisations : [];
  const contacts = Array.isArray(data.contacts) ? data.contacts : [];
  const contracts = Array.isArray(data.contracts) ? data.contracts : [];
  shell.contentEl.innerHTML = `<div data-sale-sail-customers>
    ${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div class="small"><strong>Source: Tiny Tickets.</strong> These records are read-only and owned by Tiny Tickets. Use <strong>New lead</strong> on an organisation or contact to open a Sale Sail lead/deal for an existing customer; converting a Won opportunity creates/updates the customer records there.</div>` })}
    <div class="row g-3 mb-3">
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.organisations ?? organisations.length))}</div><div class="small text-body-secondary">Organisations</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contacts ?? contacts.length))}</div><div class="small text-body-secondary">Contacts</div></div></div></div>
      <div class="col-4"><div class="tt-card"><div class="tt-card-body text-center"><div class="fs-4 fw-bold">${escapeHtml(String(data.counts?.contracts ?? contracts.length))}</div><div class="small text-body-secondary">Contracts</div></div></div></div>
    </div>
    <div class="tt-card mb-3"><div class="tt-card-body">
      <h2 class="tt-card-title mb-2"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Customer organisations</h2>
      ${organisations.length ? '<div class="table-responsive"><table id="sale-sail-tt-orgs-table" data-sale-sail-tt-organisations aria-label="Tiny Tickets customer organisations"></table></div>' : renderEmptyState({ icon: "bi-inbox", contentHtml: "No Tiny Tickets organisations are visible to your role." })}
    </div></div>
    <div class="row g-3">
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-people me-1" aria-hidden="true"></i>Customer contacts</h2>
        ${contacts.length ? '<div class="table-responsive"><table id="sale-sail-tt-contacts-table" data-sale-sail-tt-contacts aria-label="Tiny Tickets customer contacts"></table></div>' : renderEmptyState({ icon: "bi-inbox", contentHtml: "No Tiny Tickets contacts are visible to your role." })}
      </div></div></div>
      <div class="col-lg-6"><div class="tt-card h-100"><div class="tt-card-body">
        <h2 class="tt-card-title mb-2"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Customer contracts</h2>
        ${contracts.length ? '<div class="table-responsive"><table id="sale-sail-tt-contracts-table" data-sale-sail-tt-contracts aria-label="Tiny Tickets customer contracts"></table></div>' : renderEmptyState({ icon: "bi-inbox", contentHtml: "No Tiny Tickets contracts are visible to your role." })}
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
        { field: 'status', title: 'Status', sortable: true, cell: { renderer: 'text', empty: '' } },
        { field: 'accountManagerName', title: 'Account manager', sortable: true, cell: 'text' },
        { field: 'primaryContactName', title: 'Primary contact', sortable: true, cell: 'text' },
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
        { field: 'email', title: 'Email', sortable: true, cell: { renderer: 'text', empty: '' } },
        { field: 'phone', title: 'Phone', sortable: true, cell: 'text' },
        { field: 'organisationName', title: 'Organisation', sortable: true, cell: 'text' },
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
        { field: 'status', title: 'Status', sortable: true, cell: { renderer: 'saleSail.contractStatus' } },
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
    const href = isOpp ? `#/sale-sail/opportunities/${encodeURIComponent(item.opportunityId)}` : `#/sale-sail/leads/${encodeURIComponent(item.leadId)}`;
    return `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2" data-sale-sail-follow-up="${escapeHtml(item.leadId || item.opportunityId || '')}">
      <div class="min-w-0">
        <a class="fw-semibold" href="${href}">${escapeHtml(item.companyName || 'Company')}${item.contactName ? ` · ${escapeHtml(item.contactName)}` : ''}</a>
        <div class="small text-body-secondary">${escapeHtml(item.name || kindLabel)}${item.kind === 'opportunity_close' ? ` · ${escapeHtml(titleCase(item.stage || ''))}` : ''}${item.overdue ? ' · overdue' : ''}</div>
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
    <div class="row g-3">${daysHtml || '<div class="col-12">' + renderEmptyState({ title: 'No follow-ups found.' }) + '</div>'}</div>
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
      shell.contentEl.innerHTML = renderAlert({ tone: "warning", icon: null, role: "alert", dataAttrs: { "data-sale-sail-reports-error": "" }, contentHtml: `<strong>Sale Sail reports are unavailable.</strong> ${escapeHtml(errorMessage(error))}` });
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
      <td>${renderDecoration(saleSailStageBadge(row))}</td><td class="text-end">${escapeHtml(String(row.count))}</td><td class="text-end">${reportValueList(row.byCurrency, 'value')}</td><td class="text-end">${reportValueList(row.byCurrency, 'weighted')}</td>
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
          <select class="form-select form-select-sm" id="sale-sail-report-owner" data-sale-sail-report-owner-filter class="tt-max-w-260">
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
    ${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div><strong>Offer approval queue.</strong> Offers prepared by sales reps wait here until a sales manager reviews the pricing, wording and attached PDF, then approves the offer or requests changes. Approvers cannot approve an offer they submitted themselves unless they are the only eligible approver (audited self-approval); strict four-eyes workspaces always require another approver. Sales mail is sent directly from the mailbox and is not queued for approval.</div>` })}
    <div data-sale-sail-approvals-offers>
      ${canApproveOffers ? offersCardHtml(offers, { canManage: false, canApprove: true, heading: 'Pending offer approvals', showNew: false }) : renderEmptyState({ title: 'Your role cannot review offer approvals.' })}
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
    contentHtml: renderLoadingCard({ title: 'Loading Sale Sail…', lines: [65, 100] }),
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
