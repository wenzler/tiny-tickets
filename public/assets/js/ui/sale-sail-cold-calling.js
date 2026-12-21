/**
 * Sale Sail cold-calling workbench and import modal.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { escapeHtml, badge, toast, formatDate, formatDateTime, confirmDialog, browserTimeZone, toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso } from '../core/dom.js';
import { openModal, openFormModal } from '../ui/modal.js';
import { renderEmptyState, renderAlert, renderChip, renderLoadingCard } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderDecoration } from '../ui/decoration.js';
import { saleSailLeadStatusBadge, saleSailLeadRatingBadge, saleSailStageBadge, saleSailOfferStatusBadge, saleSailMailStatusBadge, saleSailOfferMailBadge, saleSailCompanyStatusBadge, saleSailContractStatusBadge, saleSailFollowUpBadge, SALE_SAIL_STAGE_IDS } from '../ui/decorators/sales.js';
import { metaLabel } from '../ui/meta.js';
import { ACTION_TYPES, ACTIVITY_ICONS, DEFAULT_SALE_SAIL_TEMPLATES, SAMPLE_COLD_CALL_TABLE, SOURCE_LABELS, actionTypeLabel, activitiesHtml, bindMailThreadControls, bindOfferControls, checklistFieldHtml, checklistHtml, composeSaleSailMailFromLead, confirmAndDelete, defaultLeadOpportunity, errorMessage, hydrateLeadMailCard, leadOpportunityChoices, mailComposeHtml, mailMessageHtml, mailMessagePermissions, mailThreadsHtml, mergeTemplate, money, normaliseMultiline, offerPermissions, offerPresetsFromLead, offerTypeRequiresPdf, offeringTemplateBody, offersCardHtml, openActivityModal, openApprovalDecisionModal, openCampaignModal, openChecklistStepModal, openCompanyModal, openContactModal, openLeadModal, openMailComposeModal, openOfferModal, openOpportunityModal, opportunityPresetsFromLead, pendingPrepState, progressBar, quickActivityDefaults, recapTemplatePreset, rememberSaleSailOpportunity, renderCampaigns, renderMailbox, resolveRoute, safeDate, saleSailLeadLabel, saleSailOfferTypeLabel, saleSailOpportunityLabel, saleSailOwnerOptionsHtml, saleSailTemplates, showError, sourceLabel, splitMailAddresses, telHref, telLink, titleCase } from '../ui/sale-sail-widgets.js';
import { bestTimeNextDayIso, buildCallScriptSections, callScriptHtml, localClockHint, nextActionCardHtml, onboardingCardHtml, openCallScriptEditor, openTemplateModal, ownerLabel, suggestNextAction, watchlistCardHtml } from '../ui/sale-sail-lead-widgets.js';
export function openSaleSailImportModal(onImported, { vcardOnly = false } = {}) {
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
    resultEl.className = '';
    resultEl.innerHTML = renderAlert({ tone, icon: null, className: 'mt-3', contentHtml: html });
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

export async function renderColdCalling(shell) {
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
        <select class="form-select form-select-sm" id="sale-sail-cold-campaign" class="tt-max-w-240" data-sale-sail-cold-campaign>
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
                <div class="d-flex flex-wrap gap-1">${renderDecoration(saleSailLeadStatusBadge(lead))} ${renderDecoration(saleSailLeadRatingBadge(lead))}${lead.campaign ? badge(lead.campaign.name, 'primary', 'bi-megaphone') : ''}${lead.nextActionOverdue ? badge('Next action overdue', 'warning', 'bi-alarm') : ''}${lead.stale ? badge(`Stale ${lead.staleDays}d`, 'secondary', 'bi-hourglass-split') : ''}${Number(lead.callAttempts || 0) > 0 ? badge(`${lead.callAttempts} attempt${Number(lead.callAttempts) === 1 ? '' : 's'}`, 'light', 'bi-telephone') : ''}</div>
              </div>
              ${blocked ? renderAlert({ tone: "danger", icon: null, role: "alert", className: "py-2 mb-2", dataAttrs: { "data-sale-sail-cold-dnc": "" }, contentHtml: `<strong>Do not call.</strong> This lead is flagged do not call and cannot be called from the queue. <a href="#/sale-sail/leads/${encodeURIComponent(lead.id)}">Open lead to remove the flag</a>.` }) : ''}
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
                  <textarea class="form-control flex-grow-1 tt-cold-notes" id="sale-sail-cold-notes" rows="12" data-sale-sail-cold-notes ${canManage ? '' : 'disabled'} maxlength="5000">${escapeHtml(draft.notes)}</textarea>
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
