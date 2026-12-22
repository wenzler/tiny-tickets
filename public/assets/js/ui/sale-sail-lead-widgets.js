/**
 * Sale Sail lead workspace builders: next-action cards, call scripts,
 * templates, watchlist and onboarding summaries.
 */
import { store } from '../core/store.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openModal, openFormModal } from '../ui/modal.js';
import { renderEmptyState, renderAlert, renderChip } from '../ui/components.js';
import { metaLabel } from '../ui/meta.js';
import { t } from '../i18n/messages.js';
import { renderDecoration } from '../ui/decoration.js';
import { saleSailFollowUpBadge, saleSailLeadRatingBadge, saleSailLeadStatusBadge } from '../ui/decorators/sales.js';
import { dataSource } from '../data/index.js';
import { renderSaleSailSidebar } from '../ui/plugin-sidebar.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { toDateTimeLocalInput as toInputDateTime, dateTimeLocalInputToIso as localInputToIso, browserTimeZone, formatDateTime } from '../core/dom.js';
import { ACTION_TYPES, ACTIVITY_ICONS, DEFAULT_SALE_SAIL_TEMPLATES, SAMPLE_COLD_CALL_TABLE, SOURCE_LABELS, actionTypeLabel, activitiesHtml, bindMailThreadControls, bindOfferControls, checklistFieldHtml, checklistHtml, composeSaleSailMailFromLead, confirmAndDelete, defaultLeadOpportunity, errorMessage, hydrateLeadMailCard, leadOpportunityChoices, mailComposeHtml, mailMessageHtml, mailMessagePermissions, mailThreadsHtml, mergeTemplate, money, normaliseMultiline, offerPermissions, offerPresetsFromLead, offerTypeRequiresPdf, offeringTemplateBody, offersCardHtml, openActivityModal, openApprovalDecisionModal, openCampaignModal, openChecklistStepModal, openCompanyModal, openContactModal, openLeadModal, openMailComposeModal, openOfferModal, openOpportunityModal, opportunityPresetsFromLead, pendingPrepState, progressBar, quickActivityDefaults, recapTemplatePreset, rememberSaleSailOpportunity, renderCampaigns, renderMailbox, resolveRoute, safeDate, saleSailLeadLabel, saleSailOfferTypeLabel, saleSailOpportunityLabel, saleSailOwnerOptionsHtml, saleSailTemplates, showError, sourceLabel, splitMailAddresses, telHref, telLink, titleCase } from '../ui/sale-sail-widgets.js';
export function suggestNextAction(kind = 'called') {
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

export function localClockHint() {
  const date = new Date(store.nowMs ? store.nowMs() : Date.now());
  const local = date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  return t('ui.saleSailLeadWidgets.clockHint', { local, utc: date.toISOString().slice(11, 16) });
}

export function ownerLabel(ownerId, ownerName = '') {
  if (!ownerId) return t('pages.problemDetail.unassigned');
  if (ownerName) return ownerName;
  const owners = Array.isArray(store.state.meta?.saleSailOwners) ? store.state.meta.saleSailOwners : [];
  const found = owners.find((owner) => String(owner.id ?? owner.value ?? '') === String(ownerId));
  if (found) return found.label || found.name || String(ownerId);
  if (String(ownerId) === String(store.state.user?.id || '')) return store.state.user?.name || String(ownerId);
  return String(ownerId);
}

export function bestTimeNextDayIso(bestCallTime) {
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

export function buildCallScriptSections(lead, campaign = null, serverScript = null) {
  const customScript = String(lead.callScriptOverride || '').trim();
  const campaignScript = String(campaign?.callScript || '').trim();
  const scriptText = customScript || campaignScript;
  if (!scriptText && Array.isArray(serverScript) && serverScript.length) return serverScript;
  const sections = [];
  if (scriptText) {
    sections.push({ label: customScript ? t('ui.saleSailLeadWidgets.customCallScript') : t('ui.saleSailLeadWidgets.campaignCallScript'), text: mergeTemplate(scriptText, lead) });
  } else {
    const contactName = String(lead.contactName || lead.contact?.name || '').trim();
    const firstName = contactName.split(/\s+/)[0] || t('ui.saleSailLeadWidgets.thereFallback');
    const company = lead.companyName || lead.company?.name || t('ui.saleSailLeadWidgets.yourCompanyFallback');
    const product = campaign?.product || '';
    let opener;
    if (product) opener = t('ui.saleSailLeadWidgets.openerProduct', { firstName, product, company });
    else if (lead.callReason) opener = `${t('ui.saleSailLeadWidgets.openerGreeting', { firstName })} ${lead.callReason}`;
    else opener = t('ui.saleSailLeadWidgets.openerQuestion', { firstName, company });
    sections.push({ label: t('ui.saleSailLeadWidgets.openerSection'), text: opener });
    const why = [campaign?.context, lead.callReason].filter(Boolean).join('\n').trim();
    if (why) sections.push({ label: t('ui.saleSailLeadWidgets.whyCallingSection'), text: why });
  }
  const companyBits = [];
  const industry = lead.company?.industry || lead.companyIndustry || '';
  if (industry) companyBits.push(t('ui.saleSailLeadWidgets.companyIndustryLine', { value: industry }));
  if (lead.employees) companyBits.push(t('ui.saleSailLeadWidgets.companyEmployeesLine', { value: lead.employees }));
  if (lead.annualTurnover) companyBits.push(t('ui.saleSailLeadWidgets.companyTurnoverLine', { value: lead.annualTurnover }));
  if (lead.profitTrend) companyBits.push(t('ui.saleSailLeadWidgets.companyProfitTrendLine', { value: lead.profitTrend }));
  const location = [lead.company?.city || lead.companyCity, lead.company?.country || lead.companyCountry].filter(Boolean).join(', ');
  if (location) companyBits.push(t('ui.saleSailLeadWidgets.companyLocationLine', { value: location }));
  const description = lead.company?.description || lead.companyDescription || '';
  if (description) companyBits.push(description);
  if (lead.companyNotes) companyBits.push(t('ui.saleSailLeadWidgets.companyNotesLine', { value: lead.companyNotes }));
  if (lead.currentSolution) companyBits.push(t('ui.saleSailLeadWidgets.companyCurrentSolutionLine', { value: lead.currentSolution }));
  if (lead.keyPeople) companyBits.push(t('ui.saleSailLeadWidgets.companyKeyPeopleLine', { value: lead.keyPeople }));
  if (lead.stakeholders) companyBits.push(t('ui.saleSailLeadWidgets.companyStakeholdersLine', { value: lead.stakeholders }));
  if (companyBits.length) sections.push({ label: t('ui.saleSailLeadWidgets.companyProfileSection'), text: companyBits.join('\n') });
  const personBits = [];
  const jobTitle = lead.jobTitle || lead.contact?.jobTitle || '';
  const notes = lead.contactNotes || lead.contactRecordNotes || lead.contact?.notes || '';
  if (jobTitle) personBits.push(t('ui.saleSailLeadWidgets.personRoleLine', { value: jobTitle }));
  if (notes) personBits.push(t('ui.saleSailLeadWidgets.personContactNotesLine', { value: notes }));
  if (lead.interest) personBits.push(t('ui.saleSailLeadWidgets.personPainLine', { value: lead.interest }));
  if (lead.timeline) personBits.push(t('ui.saleSailLeadWidgets.personUrgencyLine', { value: lead.timeline }));
  if (lead.budget) personBits.push(t('ui.saleSailLeadWidgets.personBudgetLine', { value: lead.budget }));
  if (lead.bestCallTime) personBits.push(t('ui.saleSailLeadWidgets.personBestTimeLine', { value: lead.bestCallTime }));
  if (lead.referrerName) personBits.push(lead.referrerEmail
    ? t('ui.saleSailLeadWidgets.personReferredByWithEmail', { name: lead.referrerName, email: lead.referrerEmail })
    : t('ui.saleSailLeadWidgets.personReferredBy', { name: lead.referrerName }));
  if (personBits.length) sections.push({ label: t('ui.saleSailLeadWidgets.personContextSection'), text: personBits.join('\n') });
  if (campaign?.keyMessages) sections.push({ label: t('ui.saleSailLeadWidgets.keyMessagesSection'), text: campaign.keyMessages });
  if (campaign?.objectionHandling) sections.push({ label: t('ui.saleSailLeadWidgets.objectionHandlingSection'), text: campaign.objectionHandling });
  if (lead.nextStep) sections.push({ label: t('ui.saleSailLeadWidgets.suggestedNextStepSection'), text: lead.nextStep });
  return sections;
}

export function callScriptHtml(lead, campaignOverride = null, serverScript = null, editable = false) {
  const campaign = campaignOverride || lead.campaign || null;
  const sections = buildCallScriptSections(lead, campaign, serverScript);
  const hasActivity = Array.isArray(lead.activities) && lead.activities.length > 0;
  const title = campaign?.name
    ? t('ui.saleSailLeadWidgets.callScriptWithCampaign', { campaign: campaign.name })
    : (lead.callScriptOverride ? t('ui.saleSailLeadWidgets.callScriptCustomOverride') : t('ui.saleSailLeadWidgets.callScriptTitle'));
  const email = lead.email || lead.contact?.email || '';
  const infoSubject = campaign?.infoPackageSubject || t('ui.saleSailLeadWidgets.infoPackageSubjectFallback');
  const infoBody = campaign?.infoPackageBody || t('ui.saleSailLeadWidgets.infoPackageBodyFallback');
  const infoSubjectValue = mergeTemplate(infoSubject, lead);
  const infoBodyValue = mergeTemplate(infoBody, lead);
  const materials = Array.isArray(campaign?.materials) ? campaign.materials : [];
  const sectionBoxes = sections.map((section) => `<div class="col-md-6"><div class="border rounded p-2 h-100"><div class="text-uppercase text-body-secondary small mb-1">${escapeHtml(section.label || '')}</div><div class="tt-pre-wrap">${escapeHtml(normaliseMultiline(section.text || ''))}</div></div></div>`).join('');
  const materialsBox = materials.length
    ? `<div class="col-md-6"><div class="border rounded p-2 h-100" data-sale-sail-call-materials><div class="text-uppercase text-body-secondary small mb-1">${escapeHtml(t('ui.saleSailLeadWidgets.campaignMaterialsHeading'))}</div><div class="d-flex flex-wrap gap-2">${materials.map((m) => m.url ? `<a href="${escapeHtml(m.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(m.label || m.url)}</a>` : `<span>${escapeHtml(m.label || '')}</span>`).join('')}</div></div></div>`
    : '';
  return `<details class="tt-card mb-3" data-sale-sail-call-script ${hasActivity ? '' : 'open'}>
    <summary class="tt-card-body py-2 fw-semibold tt-cursor-pointer" >
      <i class="bi bi-chat-square-quote me-1" aria-hidden="true"></i>${escapeHtml(title)}
      ${campaign?.product ? `<span class="ms-1">${badge(campaign.product, 'primary', 'bi-box')}</span>` : ''}
      ${lead.callScriptOverride ? `<span class="ms-1">${badge(t('ui.saleSailLeadWidgets.overrideBadge'), 'info', 'bi-pencil')}</span>` : ''}
      <span class="small fw-normal text-body-secondary ms-1">${escapeHtml(hasActivity ? t('ui.saleSailLeadWidgets.collapsedHint') : t('ui.saleSailLeadWidgets.noActivityYet'))}</span>
    </summary>
    <div class="tt-card-body pt-0">
      ${(sections.length || materials.length) ? `<div class="row g-2 small">${sectionBoxes}${materialsBox}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('ui.saleSailLeadWidgets.pickCampaignHint'))}</div>`}
      <div class="d-flex flex-wrap gap-2 mt-2">
        ${editable ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-edit-script><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.editCallScriptButton'))}</button>` : ''}
        ${email ? `<button type="button" class="btn btn-outline-primary btn-sm" data-sale-sail-info-package-compose data-sale-sail-compose-subject="${escapeHtml(infoSubjectValue)}" data-sale-sail-compose-body="${escapeHtml(infoBodyValue)}" title="${escapeHtml(t('ui.saleSailLeadWidgets.composeInfoPackageTitle'))}"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.composeInSaleSail'))}</button>` : ''}
      </div>
    </div>
  </details>`;
}

export function openCallScriptEditor(lead, onSaved) {
  const campaign = lead.campaign || null;
  const current = lead.callScriptOverride || campaign?.callScript || '';
  const controller = openModal({
    title: t('ui.saleSailLeadWidgets.editCallScriptTitle', { company: lead.companyName || t('ui.saleSailLeadWidgets.leadFallback') }),
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-script-editor>
      <p class="small text-body-secondary">${campaign?.name ? escapeHtml(t('ui.saleSailLeadWidgets.editorCampaignPrefix', { name: campaign.name })) : escapeHtml(t('ui.saleSailLeadWidgets.editorNoCampaign'))} ${escapeHtml(t('ui.saleSailLeadWidgets.editorHelp'))}</p>
      <textarea class="form-control" rows="10" data-sale-sail-script-override maxlength="5000">${escapeHtml(current)}</textarea>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>
      <button type="button" class="btn btn-outline-warning" data-sale-sail-script-clear>${escapeHtml(t('ui.saleSailLeadWidgets.useCampaignScriptButton'))}</button>
      <button type="button" class="btn btn-primary" data-sale-sail-script-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.saveScriptButton'))}</button>`,
  });
  const textarea = controller.el.querySelector('[data-sale-sail-script-override]');
  const save = async (value) => {
    try {
      const updated = await dataSource.updateSaleSailLead(lead.id, { callScriptOverride: value });
      toast(value ? t('ui.saleSailLeadWidgets.scriptOverrideSavedToast') : t('ui.saleSailLeadWidgets.scriptResetToast'), { type: 'success', title: t('ui.saleSailLeadWidgets.saleSailTitle') });
      controller.hide();
      if (typeof onSaved === 'function') await onSaved(updated);
    } catch (error) {
      showError(error, t('ui.saleSailLeadWidgets.scriptNotSavedTitle'));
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

export function watchlistCardHtml(lead) {
  const notCaptured = t('ui.saleSailLeadWidgets.notCaptured');
  const items = [
    [t('ui.saleSailLeadWidgets.watchlistBudget'), lead.budget || notCaptured],
    [t('ui.saleSailLeadWidgets.watchlistUrgency'), lead.timeline || notCaptured],
    [t('ui.saleSailLeadWidgets.watchlistDecisionMakers'), [lead.keyPeople, lead.stakeholders].filter(Boolean).join(' - ') || notCaptured],
    [t('ui.saleSailLeadWidgets.watchlistCurrentSolution'), lead.currentSolution || notCaptured],
  ];
  return `<div class="tt-card mb-3" data-sale-sail-watchlist>
    <div class="tt-card-body py-2">
      <h2 class="tt-card-title mb-2"><i class="bi bi-binoculars me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.keepInViewTitle'))}</h2>
      <div class="d-grid gap-1 small">
        ${items.map(([label, value]) => `<div class="border rounded p-2"><div class="text-uppercase text-body-secondary tt-text-2xs" >${escapeHtml(label)}</div><div>${escapeHtml(value)}</div></div>`).join('')}
      </div>
    </div>
  </div>`;
}

export function openTemplateModal(lead, onLogged) {
  const templates = saleSailTemplates();
  const first = templates[0] || DEFAULT_SALE_SAIL_TEMPLATES[0];
  const controller = openModal({
    title: t('ui.saleSailLeadWidgets.templatesDialogTitle', { company: lead.companyName || lead.company?.name || t('ui.saleSailLeadWidgets.leadFallback') }),
    size: 'modal-lg',
    bodyHtml: `<div data-sale-sail-template-modal>
      <div class="mb-2">
        <label class="form-label small fw-semibold" for="sale-sail-template-select">${escapeHtml(t('ui.saleSailLeadWidgets.templateFieldLabel'))}</label>
        <select class="form-select" id="sale-sail-template-select" data-sale-sail-template-select>
          ${templates.map((tpl) => `<option value="${escapeHtml(tpl.id)}">${escapeHtml(tpl.label || tpl.id)}</option>`).join('')}
        </select>
        <div class="form-text">${escapeHtml(t('ui.saleSailLeadWidgets.mergeFieldsHelp'))}</div>
      </div>
      <div class="mb-2"><label class="form-label small" for="sale-sail-template-subject">${escapeHtml(t('ui.saleSailLeadWidgets.subjectLabel'))}</label><input class="form-control" id="sale-sail-template-subject" data-sale-sail-template-subject readonly></div>
      <div class="mb-2"><label class="form-label small" for="sale-sail-template-body">${escapeHtml(t('ui.saleSailLeadWidgets.messageLabel'))}</label><textarea class="form-control" id="sale-sail-template-body" data-sale-sail-template-body rows="8" readonly></textarea></div>
      <div class="small text-body-secondary" data-sale-sail-template-status></div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>
      <button type="button" class="btn btn-outline-primary" data-sale-sail-template-copy><i class="bi bi-clipboard me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.copyButton'))}</button>
      <button type="button" class="btn btn-outline-primary" data-sale-sail-template-compose title="${escapeHtml(t('ui.saleSailLeadWidgets.composeTemplateTitle'))}"><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.composeInSaleSail'))}</button>
      <button type="button" class="btn btn-primary" data-sale-sail-template-log><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.logAsActivityButton'))}</button>`,
  });
  const select = controller.el.querySelector('[data-sale-sail-template-select]');
  const subjectEl = controller.el.querySelector('[data-sale-sail-template-subject]');
  const bodyEl = controller.el.querySelector('[data-sale-sail-template-body]');
  const statusEl = controller.el.querySelector('[data-sale-sail-template-status]');
  const current = () => templates.find((tpl) => tpl.id === select.value) || first;
  const render = () => {
    const tpl = current();
    const subject = mergeTemplate(tpl.subject, lead);
    const body = mergeTemplate(tpl.body, lead);
    subjectEl.value = subject;
    bodyEl.value = body;
    const email = lead.email || lead.contact?.email || '';
    statusEl.textContent = email ? t('ui.saleSailLeadWidgets.templateEmailStatus', { email }) : t('ui.saleSailLeadWidgets.noContactEmail');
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
      toast(t('ui.saleSailLeadWidgets.templateCopiedToast'), { type: 'success', title: t('pages.changes.templates') });
    } catch {
      subjectEl.focus();
      toast(t('ui.saleSailLeadWidgets.templateCopyManualToast'), { type: 'info', title: t('pages.changes.templates') });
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
      toast(t('ui.saleSailLeadWidgets.templateLoggedToast'), { type: 'success', title: t('pages.changes.templates') });
      controller.hide();
      if (typeof onLogged === 'function') await onLogged();
    } catch (error) {
      button.disabled = false;
      showError(error, t('ui.saleSailLeadWidgets.templateNotLoggedTitle'));
    }
  });
  controller.show();
}

export function nextActionCardHtml(lead, { canManage = false, converted = false } = {}) {
  const type = lead.nextActionType || 'call';
  const at = toInputDateTime(lead.nextActionAt);
  const summary = lead.nextActionAt
    ? `${actionTypeLabel(type)} - ${formatDateTime(lead.nextActionAt, browserTimeZone())}`
    : t('ui.saleSailLeadWidgets.nextActionNotScheduled');
  const typeOptions = ACTION_TYPES.map(([value]) => `<option value="${value}" ${type === value ? 'selected' : ''}>${escapeHtml(actionTypeLabel(value))}</option>`).join('');
  const editable = canManage && !converted;
  return `<div class="tt-card mb-3" data-sale-sail-next-action-card>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-alarm me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.nextActionTitle'))}</h2>
        ${lead.nextActionAt ? badge(actionTypeLabel(type), 'primary', 'bi-clock') : badge(t('ui.saleSailLeadWidgets.notScheduled'), 'secondary')}
      </div>
      <div class="small ${lead.nextActionOverdue ? 'text-danger fw-semibold' : 'text-body-secondary'} mt-1 mb-2" data-sale-sail-next-action-summary>${escapeHtml(summary)}${lead.nextActionOverdue ? ` - ${escapeHtml(t('ui.saleSailLeadWidgets.overdueInline'))}` : ''}</div>
      ${editable ? `<form class="row g-2 align-items-end" data-sale-sail-next-action-form>
        <div class="col-6 col-md-4"><label class="form-label small" for="sale-sail-next-action-type">${escapeHtml(t('catalogue.fields.fieldType'))}</label><select class="form-select form-select-sm" id="sale-sail-next-action-type" data-sale-sail-next-action-type>${typeOptions}</select></div>
        <div class="col-6 col-md-4"><label class="form-label small" for="sale-sail-next-action-at">${escapeHtml(t('ui.saleSailLeadWidgets.timeLabel'))}</label><input class="form-control form-control-sm" id="sale-sail-next-action-at" type="datetime-local" data-sale-sail-next-action-at value="${escapeHtml(at)}"></div>
        <div class="col-12 col-md-4"><button type="submit" class="btn btn-outline-primary btn-sm w-100" data-sale-sail-next-action-save><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.saveNextActionButton'))}</button></div>
      </form>
      <div class="d-flex flex-wrap gap-2 mt-2" data-sale-sail-quick-actions>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-suggest-next-action><i class="bi bi-magic me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.suggestNextActionButton'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="info_package"><i class="bi bi-box-seam me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.quickInfoPackage'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="opportunity"><i class="bi bi-briefcase me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.quickOpportunity'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="offering"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.quickOffering'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="follow_up"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('domain.saleSail.action.follow_up'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="recap"><i class="bi bi-envelope-check me-1" aria-hidden="true"></i>${escapeHtml(t('domain.saleSail.action.recap'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="transfer"><i class="bi bi-person-up me-1" aria-hidden="true"></i>${escapeHtml(t('domain.saleSail.action.transfer'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-quick-activity="call"><i class="bi bi-telephone me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.quickLogCall'))}</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-sale-sail-template-open><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.templates'))}</button>
      </div>` : ''}
    </div>
  </div>`;
}

export function onboardingCardHtml(onboarding) {
  const items = Array.isArray(onboarding?.items) ? onboarding.items : [];
  if (!items.length) return '';
  const done = Number(onboarding?.done ?? 0);
  const total = Number(onboarding?.total ?? items.length);
  return `<div class="tt-card mb-3" data-sale-sail-onboarding>
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>${escapeHtml(t('ui.saleSailLeadWidgets.customerOnboardingTitle'))}</h2>
        ${badge(t('ui.saleSailLeadWidgets.onboardingProgress', { done: String(done), total: String(total) }), done === total ? 'success' : 'primary', 'bi-list-check')}
      </div>
      ${progressBar(total > 0 ? Math.round((done * 100) / total) : 0, total > 0 && done === total)}
      <div class="mt-2">${activitiesHtml(items, { showLinks: false })}</div>
    </div>
  </div>`;
}
