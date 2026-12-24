/** Governance compliance assessments, findings, schedules, frameworks and service dossiers. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { openModal, openFormModal } from '../ui/modal.js';
import { renderMarkdownHtml } from '../ui/drawer-common.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { AutocompleteWidget, autocompleteHtml } from '../ui/autocomplete.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderGovernanceSidebar } from '../ui/plugin-sidebar.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';

const STATUS_TONES = {
  draft: 'secondary', submitted: 'info', in_review: 'primary', changes_requested: 'warning',
  approved: 'success', rejected: 'danger', expired: 'dark', withdrawn: 'secondary',
};
const FINDING_STATUS_TONES = { open: 'danger', in_treatment: 'warning', pending_board_approval: 'info', accepted: 'secondary', closed: 'success' };
const SEVERITY_TONES = { low: 'secondary', medium: 'warning', high: 'danger', critical: 'dark' };

function statusLabel(status) {
  const key = `pages.governanceCompliance.status.${status}`;
  const translated = t(key);
  return translated === key ? String(status || '').replace(/_/g, ' ') : translated;
}

function statusBadge(status) {
  return badge(statusLabel(status), STATUS_TONES[status] || 'secondary');
}

function findingBadge(status) {
  const key = `pages.governanceCompliance.findingStatus.${status}`;
  const value = t(key);
  return badge(value === key ? String(status || '').replace(/_/g, ' ') : value, FINDING_STATUS_TONES[status] || 'secondary');
}

function severityBadge(severity) {
  const key = `pages.governanceCompliance.severity.${severity}`;
  const value = t(key);
  return badge(value === key ? String(severity || '') : value, SEVERITY_TONES[severity] || 'secondary');
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename || 'download';
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function optionHtml(options, selected, placeholder = '') {
  const rows = Array.isArray(options) ? options : [];
  const current = selected === null || selected === undefined ? '' : String(selected);
  return `${placeholder ? `<option value="">${escapeHtml(placeholder)}</option>` : ''}${rows.map((row) => {
    const id = String(row.id ?? row.value ?? '');
    const label = typeof row.label === 'string' ? row.label : String(row.id ?? '');
    return `<option value="${escapeHtml(id)}"${id === current ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  }).join('')}`;
}

function userAutocompleteOptions() {
  const users = Array.isArray(store.state.meta?.governanceRespondentUsers) ? store.state.meta.governanceRespondentUsers : [];
  const rows = users.map((user) => ({
    value: String(user.id ?? ''),
    label: String(user.label || user.name || user.email || user.id || ''),
    email: user.email || '',
  })).filter((row) => row.value !== '');
  if (!rows.length && store.state.user?.id) {
    rows.push({
      value: String(store.state.user.id),
      label: String(store.state.user.name || store.state.user.email || store.state.user.id),
      email: store.state.user.email || '',
    });
  }
  return rows;
}

function serviceAutocompleteOptions() {
  const services = Array.isArray(store.state.meta?.governanceServiceOptions) ? store.state.meta.governanceServiceOptions : [];
  return services.map((service) => ({
    value: String(service.id ?? service.value ?? ''),
    label: String(service.label || service.name || service.id || service.value || ''),
  })).filter((row) => row.value !== '');
}

function questionAutocompleteOptions(source) {
  return source === 'service' ? serviceAutocompleteOptions() : userAutocompleteOptions();
}

function questionAutocompleteHtml({ id, answerId, current, options, source, placeholder, hiddenAttrs = '', disabled = false }) {
  const selected = options.find((option) => String(option.value) === String(current));
  const display = current === '' ? '' : (selected ? selected.label : t('ui.formRenderer.existingValue', { value: current }));
  return autocompleteHtml({
    id: answerId,
    value: current,
    displayValue: display,
    placeholder,
    disabled,
    extraHiddenAttrs: hiddenAttrs,
    rootAttrs: ` data-autocomplete-source="${escapeHtml(source)}"`,
  });
}

function mountQuestionAutocompletes(root) {
  if (!root) return;
  root.querySelectorAll('[data-autocomplete]').forEach((el) => {
    if (el.dataset.autocompleteInitialized === '1') return;
    const source = el.dataset.autocompleteSource || 'user';
    const options = questionAutocompleteOptions(source);
    const hidden = el.querySelector('[data-autocomplete-value]');
    const value = String(hidden?.value || '');
    const visible = el.querySelector('[data-autocomplete-input]');
    new AutocompleteWidget(el, {
      options,
      formatExistingValue: (existing) => t('ui.formRenderer.existingValue', { value: existing }),
      noResultsText: t('ui.formRenderer.noResults'),
    });
    if (visible && value !== '' && visible.value === '') {
      const selected = options.find((option) => String(option.value) === value);
      visible.value = selected ? selected.label : t('ui.formRenderer.existingValue', { value });
    }
    el.dataset.autocompleteInitialized = '1';
  });
}

function questionInputHtml(question, value, disabled, assessment = {}) {
  const id = String(question.id || '');
  const answerId = `gov-ans-${id}`;
  const name = `gov-ans-${id}`;
  const dis = disabled ? ' disabled' : '';
  const type = String(question.type || 'text');
  if (type === 'rich_text') {
    const text = value === null || value === undefined ? '' : String(value);
    return `<div class="tt-richtext" data-richtext-wrapper>
      <div class="d-flex flex-wrap gap-1 mb-1" role="toolbar" aria-label="${escapeHtml(t('pages.governanceCompliance.richTextToolbar'))}">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-richtext-cmd="bold" data-richtext-target="${escapeHtml(answerId)}"${dis}>B</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-richtext-cmd="italic" data-richtext-target="${escapeHtml(answerId)}"${dis}>I</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-richtext-cmd="heading" data-richtext-target="${escapeHtml(answerId)}"${dis}>H</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-richtext-cmd="list" data-richtext-target="${escapeHtml(answerId)}"${dis}>-</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-richtext-cmd="link" data-richtext-target="${escapeHtml(answerId)}"${dis}>Link</button>
      </div>
      <textarea class="form-control form-control-sm" id="${escapeHtml(answerId)}" rows="6" data-answer="${escapeHtml(id)}" data-answer-type="text" data-richtext-input="${escapeHtml(id)}"${dis}>${escapeHtml(text)}</textarea>
      <div class="border rounded p-2 mt-2 small" data-richtext-preview="${escapeHtml(id)}">${text ? (renderMarkdownHtml(text).html || '') : ''}</div>
    </div>`;
  }
  if (type === 'owner') {
    const current = value === null || value === undefined ? '' : String(value);
    return questionAutocompleteHtml({
      id,
      answerId,
      current,
      options: userAutocompleteOptions(),
      source: 'user',
      placeholder: t('pages.governanceCompliance.searchOwnerPlaceholder'),
      hiddenAttrs: ` data-answer="${escapeHtml(id)}" data-answer-type="single"`,
      disabled,
    });
  }
  if (type === 'service') {
    const current = value === null || value === undefined ? '' : String(value);
    return questionAutocompleteHtml({
      id,
      answerId,
      current,
      options: serviceAutocompleteOptions(),
      source: 'service',
      placeholder: t('pages.governanceCompliance.searchServicePlaceholder'),
      hiddenAttrs: ` data-answer="${escapeHtml(id)}" data-answer-type="single"`,
      disabled,
    });
  }
  if (type === 'evidence_link') {
    const links = Array.isArray(store.state.meta?.governanceEvidenceLinks) ? store.state.meta.governanceEvidenceLinks.slice() : [];
    const ev = assessment?.evidence || {};
    if (ev.drawerLink) {
      links.unshift({ id: 'assessment_evidence', label: t('pages.governanceCompliance.openEvidenceDrawer'), link: `#${ev.drawerLink}` });
    }
    const listId = `gov-evidence-links-${id}`;
    const current = value === null || value === undefined ? '' : String(value);
    return `<input class="form-control form-control-sm" list="${escapeHtml(listId)}" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="text" maxlength="500" value="${escapeHtml(current)}" placeholder="${escapeHtml(t('pages.governanceCompliance.evidenceLinkPlaceholder'))}"${dis}>
      <datalist id="${escapeHtml(listId)}">${links.map((link) => `<option value="${escapeHtml(link.link || link.id || '')}">${escapeHtml(link.label || link.id || '')}</option>`).join('')}</datalist>`;
  }
  if (type === 'follow_up') {
    const row = value && typeof value === 'object' ? value : {};
    const statuses = Array.isArray(store.state.meta?.governanceFollowUpStatuses) && store.state.meta.governanceFollowUpStatuses.length
      ? store.state.meta.governanceFollowUpStatuses
      : [{ id: 'open', label: 'Open' }, { id: 'in_progress', label: 'In progress' }, { id: 'done', label: 'Done' }];
    const owner = row.ownerId ? String(row.ownerId) : '';
    const ownerHtml = questionAutocompleteHtml({
      id,
      answerId: `${answerId}-owner`,
      current: owner,
      options: userAutocompleteOptions(),
      source: 'user',
      placeholder: t('pages.governanceCompliance.searchOwnerPlaceholder'),
      hiddenAttrs: ` data-answer-followup="${escapeHtml(id)}" data-followup-field="ownerId"`,
      disabled,
    });
    return `<div class="border rounded p-2" data-followup-widget="${escapeHtml(id)}">
      <div class="row g-2">
        <div class="col-12"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.followUpNote'))}</label><textarea class="form-control form-control-sm" rows="2" maxlength="2000" data-answer-followup="${escapeHtml(id)}" data-followup-field="note"${dis}>${escapeHtml(String(row.note || ''))}</textarea></div>
        <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.followUpOwner'))}</label>${ownerHtml}</div>
        <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.followUpDue'))}</label><input class="form-control form-control-sm" type="date" data-answer-followup="${escapeHtml(id)}" data-followup-field="dueDate" value="${escapeHtml(row.dueDate ? String(row.dueDate).slice(0, 10) : '')}"${dis}></div>
        <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.followUpStatus'))}</label><select class="form-select form-select-sm" data-answer-followup="${escapeHtml(id)}" data-followup-field="status"${dis}>${optionHtml(statuses, row.status || 'open')}</select></div>
      </div>
    </div>`;
  }
  if (type === 'boolean') {
    return `<div class="form-check"><input class="form-check-input" type="checkbox" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="boolean"${value === true ? ' checked' : ''}${dis}></div>`;
  }
  if (type === 'single_select' || type === 'control_status') {
    const options = type === 'control_status'
      ? (store.state.meta?.governanceControlStatuses || [])
      : (question.options || []).map((item) => ({ id: item, label: String(item).replace(/_/g, ' ') }));
    return `<select class="form-select form-select-sm" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="single"${dis}>${optionHtml(options, value, t('pages.governanceCompliance.selectOption'))}</select>`;
  }
  if (type === 'multi_select') {
    const options = Array.isArray(question.options) ? question.options : [];
    const selected = Array.isArray(value) ? value.map(String) : [];
    return `<div class="d-flex flex-wrap gap-3">${options.map((item) => {
      const itemId = String(item);
      return `<div class="form-check"><input class="form-check-input" type="checkbox" id="${escapeHtml(answerId)}-${escapeHtml(itemId)}" data-answer="${escapeHtml(id)}" data-answer-type="multi" value="${escapeHtml(itemId)}"${selected.includes(itemId) ? ' checked' : ''}${dis}><label class="form-check-label small" for="${escapeHtml(answerId)}-${escapeHtml(itemId)}">${escapeHtml(itemId.replace(/_/g, ' '))}</label></div>`;
    }).join('')}</div>`;
  }
  if (type === 'risk') {
    const l = value && typeof value === 'object' ? value.likelihood ?? '' : '';
    const i = value && typeof value === 'object' ? value.impact ?? '' : '';
    return `<div class="d-flex flex-wrap gap-2 align-items-end">
      <div><label class="form-label small mb-0" for="${escapeHtml(answerId)}-l">${escapeHtml(t('pages.governanceCompliance.likelihood'))}</label><input class="form-control form-control-sm" type="number" min="1" max="5" id="${escapeHtml(answerId)}-l" data-answer-risk="${escapeHtml(id)}" data-risk-part="likelihood" value="${escapeHtml(String(l))}"${dis}></div>
      <div><label class="form-label small mb-0" for="${escapeHtml(answerId)}-i">${escapeHtml(t('pages.governanceCompliance.impact'))}</label><input class="form-control form-control-sm" type="number" min="1" max="5" id="${escapeHtml(answerId)}-i" data-answer-risk="${escapeHtml(id)}" data-risk-part="impact" value="${escapeHtml(String(i))}"${dis}></div>
    </div>`;
  }
  if (type === 'textarea') {
    return `<textarea class="form-control form-control-sm" id="${escapeHtml(answerId)}" rows="3" data-answer="${escapeHtml(id)}" data-answer-type="text"${dis}>${escapeHtml(value === null || value === undefined ? '' : String(value))}</textarea>`;
  }
  if (type === 'number' || type === 'rating') {
    const min = question.min ?? 1;
    const max = question.max ?? (type === 'rating' ? 5 : 100);
    return `<input class="form-control form-control-sm" type="number" min="${escapeHtml(String(min))}" max="${escapeHtml(String(max))}" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="number" value="${escapeHtml(value === null || value === undefined ? '' : String(value))}"${dis}>`;
  }
  if (type === 'date') {
    return `<input class="form-control form-control-sm" type="date" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="text" value="${escapeHtml(value ? String(value).slice(0, 10) : '')}"${dis}>`;
  }
  return `<input class="form-control form-control-sm" type="text" id="${escapeHtml(answerId)}" data-answer="${escapeHtml(id)}" data-answer-type="text" maxlength="${escapeHtml(String(question.maxLength || 2000))}" value="${escapeHtml(value === null || value === undefined ? '' : String(value))}"${dis}>`;
}

function renderQuestions(assessment, disabled) {
  const template = assessment.template || {};
  const answers = assessment.answers || {};
  const sections = Array.isArray(template.sections) ? template.sections : [];
  if (!sections.length) return `<div class="text-body-secondary small">${escapeHtml(t('pages.governanceCompliance.noQuestions'))}</div>`;
  return sections.map((section) => `<div class="border rounded p-3 mb-3" data-question-section="${escapeHtml(section.id || '')}">
    <h4 class="h6 fw-bold mb-2">${escapeHtml(section.title || '')}</h4>
    ${(section.questions || []).map((question) => `<div class="mb-3" data-question="${escapeHtml(question.id || '')}">
      <label class="form-label small fw-semibold mb-1" for="gov-ans-${escapeHtml(question.id || '')}">${escapeHtml(question.label || question.id || '')}${question.required ? ' <span class="text-danger" aria-hidden="true">*</span>' : ''}${question.reference ? ` <span class="tt-chip">${escapeHtml(question.reference)}</span>` : ''}</label>
      ${questionInputHtml(question, answers[question.id], disabled, assessment)}
      ${question.help ? `<div class="form-text">${escapeHtml(question.help)}</div>` : ''}
    </div>`).join('')}
  </div>`).join('');
}

function collectAnswers(root) {
  const out = {};
  root.querySelectorAll('[data-answer]').forEach((el) => {
    if (el.closest('[data-question]')?.querySelector(`[data-answer="${el.dataset.answer}"]`) !== el && el.dataset.answerType === 'multi') {
      // Each multi checkbox is processed below.
    }
  });
  const booleanInputs = root.querySelectorAll('[data-answer][data-answer-type="boolean"]');
  booleanInputs.forEach((el) => { out[el.dataset.answer] = Boolean(el.checked); });
  const singleInputs = root.querySelectorAll('[data-answer][data-answer-type="single"], [data-answer][data-answer-type="text"], [data-answer][data-answer-type="number"]');
  singleInputs.forEach((el) => {
    const value = String(el.value || '').trim();
    if (value !== '') out[el.dataset.answer] = el.dataset.answerType === 'number' ? Number(value) : value;
  });
  const multiGroups = new Map();
  root.querySelectorAll('[data-answer][data-answer-type="multi"]').forEach((el) => {
    const key = el.dataset.answer;
    if (!multiGroups.has(key)) multiGroups.set(key, []);
    if (el.checked) multiGroups.get(key).push(el.value);
  });
  multiGroups.forEach((values, key) => { out[key] = values; });
  const risks = new Map();
  root.querySelectorAll('[data-answer-risk]').forEach((el) => {
    const key = el.dataset.answerRisk;
    if (!risks.has(key)) risks.set(key, {});
    const value = String(el.value || '').trim();
    if (value !== '') risks.get(key)[el.dataset.riskPart] = Number(value);
  });
  risks.forEach((value, key) => {
    if (value.likelihood !== undefined && value.impact !== undefined) out[key] = value;
  });
  const followUps = new Map();
  root.querySelectorAll('[data-answer-followup]').forEach((el) => {
    const key = el.dataset.answerFollowup;
    if (!followUps.has(key)) followUps.set(key, {});
    const current = followUps.get(key);
    const field = el.dataset.followupField;
    const raw = String(el.value || '').trim();
    current[field] = field === 'status' ? (raw || 'open') : raw;
  });
  followUps.forEach((value, key) => {
    if (value.note || value.ownerId || value.dueDate || (value.status && value.status !== 'open')) out[key] = value;
  });
  return out;
}

function evidenceBadge(evidence) {
  if (!evidence || !evidence.nodeId) return badge(t('pages.governanceCompliance.evidenceNone'), 'secondary');
  if (evidence.verified) return badge(t('pages.governanceCompliance.evidenceVerified'), 'success', 'bi-patch-check');
  return badge(t('pages.governanceCompliance.evidencePending'), 'info', 'bi-hourglass-split');
}

function clocksSummaryHtml(clocks) {
  const rows = Array.isArray(clocks) ? clocks : [];
  if (!rows.length) return '<span class="text-body-secondary">-</span>';
  return rows.map((clock) => `<span class="tt-chip me-1 mb-1" data-governance-clock="${escapeHtml(clock.id || '')}">${escapeHtml(clock.label || clock.stage || '')} - ${escapeHtml(String(clock.hours || 0))}h${clock.recipient ? ` - ${escapeHtml(clock.recipient)}` : ''}</span>`).join('');
}

function serviceScopeLabel(obligation) {
  const ids = Array.isArray(obligation.serviceIds) ? obligation.serviceIds : [];
  if (!ids.length) return t('pages.governanceCompliance.allServices');
  const names = Array.isArray(obligation.serviceNames) ? obligation.serviceNames : [];
  return names.length ? names.join(', ') : ids.join(', ');
}

function obligationFormPayload(values) {
  const clocks = Array.isArray(values.notificationClocks) ? values.notificationClocks.map((clock) => ({
    stage: clock.stage || 'custom',
    label: clock.label || '',
    hours: clock.hours === '' || clock.hours === null || clock.hours === undefined ? '' : Number(clock.hours),
    anchor: clock.anchor || 'awareness',
    recipient: clock.recipient || '',
    notes: clock.notes || '',
  })).filter((clock) => clock.label || clock.hours !== '') : [];
  return {
    title: values.title || '',
    frameworkId: values.frameworkId || '',
    reference: values.reference || '',
    regulator: values.regulator || '',
    recurrence: values.recurrence || 'annual',
    evidenceOwnerId: values.evidenceOwnerId || '',
    description: values.description || '',
    evidence: values.evidence || '',
    serviceIds: Array.isArray(values.serviceIds) ? values.serviceIds : [],
    notificationClocks: clocks,
    active: Boolean(values.active),
  };
}

function obligationEvidenceTone(status) {
  return { pending: 'secondary', in_progress: 'warning', provided: 'info', verified: 'success', rejected: 'danger', not_applicable: 'dark' }[status] || 'secondary';
}

function obligationEvidenceLabel(status) {
  const key = `pages.governanceCompliance.obligationEvidence.${status}`;
  const translated = t(key);
  return translated === key ? String(status || 'pending').replace(/_/g, ' ') : translated;
}

function templateQuestionRowHtml(question = {}) {
  const types = (Array.isArray(store.state.meta?.governanceQuestionTypes) && store.state.meta.governanceQuestionTypes.length)
    ? store.state.meta.governanceQuestionTypes
    : ['boolean', 'single_select', 'multi_select', 'text', 'textarea', 'rich_text', 'date', 'number', 'rating', 'risk', 'control_status', 'owner', 'service', 'evidence_link', 'follow_up'].map((id) => ({ id, label: id.replace(/_/g, ' ') }));
  const typeOptions = types.map((item) => `<option value="${escapeHtml(item.id)}"${String(question.type || 'text') === item.id ? ' selected' : ''}>${escapeHtml(item.label || item.id)}</option>`).join('');
  return `<div class="border rounded p-2 mb-2" data-tpl-question>
    <div class="row g-2 align-items-end">
      <div class="col-md-3"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionId'))}</label><input class="form-control form-control-sm" data-tpl-question-id value="${escapeHtml(question.id || '')}" maxlength="80"></div>
      <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionLabel'))}</label><input class="form-control form-control-sm" data-tpl-question-label value="${escapeHtml(question.label || '')}" maxlength="500"></div>
      <div class="col-md-2"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionType'))}</label><select class="form-select form-select-sm" data-tpl-question-type>${typeOptions}</select></div>
      <div class="col-md-2"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionReference'))}</label><input class="form-control form-control-sm" data-tpl-question-reference value="${escapeHtml(question.reference || '')}" maxlength="80"></div>
      <div class="col-md-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-tpl-remove-question title="${escapeHtml(t('pages.governanceCompliance.templateRemoveQuestion'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button></div>
      <div class="col-md-2"><div class="form-check"><input class="form-check-input" type="checkbox" data-tpl-question-required${question.required ? ' checked' : ''}><label class="form-check-label small">${escapeHtml(t('pages.governanceCompliance.templateQuestionRequired'))}</label></div></div>
      <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionOptions'))}</label><input class="form-control form-control-sm" data-tpl-question-options value="${escapeHtml(Array.isArray(question.options) ? question.options.join(', ') : '')}" placeholder="Option A, Option B"></div>
      <div class="col-md-6"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateQuestionHelp'))}</label><input class="form-control form-control-sm" data-tpl-question-help value="${escapeHtml(question.help || '')}" maxlength="500"></div>
    </div>
  </div>`;
}

function templateSectionRowHtml(section = {}) {
  const questions = Array.isArray(section.questions) && section.questions.length ? section.questions : [{}];
  return `<div class="border rounded p-2 mb-3" data-tpl-section>
    <div class="row g-2 align-items-end mb-2">
      <div class="col-md-3"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateSectionId'))}</label><input class="form-control form-control-sm" data-tpl-section-id value="${escapeHtml(section.id || '')}" maxlength="60"></div>
      <div class="col-md-7"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateSectionTitle'))}</label><input class="form-control form-control-sm" data-tpl-section-title value="${escapeHtml(section.title || '')}" maxlength="200"></div>
      <div class="col-md-2 text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-tpl-remove-section title="${escapeHtml(t('pages.governanceCompliance.templateRemoveSection'))}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    </div>
    <div data-tpl-questions>${questions.map((question) => templateQuestionRowHtml(question)).join('')}</div>
    <button type="button" class="btn btn-sm btn-outline-secondary" data-tpl-add-question><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.templateAddQuestion'))}</button>
  </div>`;
}

function openTemplateAuthorModal({ title, submitLabel, initial = {}, onSubmit }) {
  const meta = store.state.meta || {};
  const frameworks = Array.isArray(meta.governanceFrameworks) ? meta.governanceFrameworks : [];
  const templateTypes = Array.isArray(meta.governanceTemplateTypes) && meta.governanceTemplateTypes.length
    ? meta.governanceTemplateTypes
    : ['screening', 'impact_assessment', 'risk_assessment', 'control_self_assessment', 'third_party', 'maturity_review', 'attestation'].map((id) => ({ id, label: id.replace(/_/g, ' ') }));
  const subjectTypes = Array.isArray(meta.governanceSubjectTypes) ? meta.governanceSubjectTypes : ['service', 'asset', 'application', 'supplier', 'practice', 'tenant', 'custom'].map((id) => ({ id, label: id }));
  const selectedScopes = Array.isArray(initial.scopeTypes) && initial.scopeTypes.length ? initial.scopeTypes.map(String) : ['service', 'tenant'];
  const sections = Array.isArray(initial.sections) && initial.sections.length ? initial.sections : [];
  const frameworkOptions = frameworks.map((fw) => `<option value="${escapeHtml(fw.id)}"${String(initial.frameworkId || 'gdpr') === fw.id ? ' selected' : ''}>${escapeHtml(fw.label || fw.id)}</option>`).join('');
  const typeOptions = templateTypes.map((item) => `<option value="${escapeHtml(item.id)}"${String(initial.type || 'control_self_assessment') === item.id ? ' selected' : ''}>${escapeHtml(item.label || item.id)}</option>`).join('');
  const scopeHtml = subjectTypes.map((scope) => `<label class="form-check form-check-inline small"><input class="form-check-input" type="checkbox" data-tpl-scope value="${escapeHtml(scope.id)}"${selectedScopes.includes(String(scope.id)) ? ' checked' : ''}><span class="form-check-label">${escapeHtml(scope.label || scope.id)}</span></label>`).join('');
  const bodyHtml = `<div data-template-author>
    <div class="row g-2 mb-3">
      <div class="col-md-8"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateTitleLabel'))}</label><input class="form-control" data-tpl-title maxlength="200" value="${escapeHtml(initial.title || '')}"></div>
      <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.colFramework'))}</label><select class="form-select" data-tpl-framework>${frameworkOptions}</select></div>
      <div class="col-md-4"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.colType'))}</label><select class="form-select" data-tpl-type>${typeOptions}</select></div>
      <div class="col-md-2"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateInterval'))}</label><input class="form-control" type="number" min="1" max="120" data-tpl-interval value="${escapeHtml(String(initial.defaultIntervalMonths || 12))}"></div>
      <div class="col-md-2"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateRiskScale'))}</label><input class="form-control" type="number" min="2" max="10" data-tpl-risk-scale value="${escapeHtml(String(initial.riskScale || 5))}"></div>
      <div class="col-md-2"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateBoardThreshold'))}</label><input class="form-control" type="number" min="1" max="100" data-tpl-board-threshold value="${escapeHtml(String(initial.riskBoardThreshold || 16))}"></div>
      <div class="col-12"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateScopeTypes'))}</label><div>${scopeHtml}</div></div>
      <div class="col-12"><label class="form-label small mb-0">${escapeHtml(t('pages.governanceCompliance.templateDescription'))}</label><textarea class="form-control" rows="2" maxlength="2000" data-tpl-description>${escapeHtml(initial.description || '')}</textarea></div>
    </div>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
      <h3 class="h6 fw-bold mb-0">${escapeHtml(t('pages.governanceCompliance.templateSectionsTitle'))}</h3>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-tpl-add-section><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.templateAddSection'))}</button>
    </div>
    <div data-tpl-error class="text-danger small mb-2" hidden></div>
    <div data-tpl-sections>${sections.map((section) => templateSectionRowHtml(section)).join('')}</div>
  </div>`;
  const modal = openModal({
    title: title || t('pages.governanceCompliance.newTemplateAction'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('ui.modal.cancel'))}</button><button type="button" class="btn btn-primary" data-template-submit>${escapeHtml(submitLabel || t('pages.governanceCompliance.saveTemplateAction'))}</button>`,
  });
  const sectionsEl = modal.el.querySelector('[data-tpl-sections]');
  const errorEl = modal.el.querySelector('[data-tpl-error]');
  if (!sections.length) {
    sectionsEl.innerHTML = templateSectionRowHtml({ id: 'section_1', title: 'Section 1', questions: [{ id: 'question_1', label: '', type: 'boolean' }] });
  }
  modal.el.addEventListener('click', (event) => {
    if (event.target.closest('[data-tpl-add-section]')) {
      sectionsEl.insertAdjacentHTML('beforeend', templateSectionRowHtml({ id: `section_${sectionsEl.querySelectorAll('[data-tpl-section]').length + 1}`, title: '', questions: [{}] }));
      return;
    }
    if (event.target.closest('[data-tpl-add-question]')) {
      event.target.closest('[data-tpl-section]')?.querySelector('[data-tpl-questions]')?.insertAdjacentHTML('beforeend', templateQuestionRowHtml({}));
      return;
    }
    const removeSection = event.target.closest('[data-tpl-remove-section]');
    if (removeSection) {
      removeSection.closest('[data-tpl-section]')?.remove();
      return;
    }
    const removeQuestion = event.target.closest('[data-tpl-remove-question]');
    if (removeQuestion) {
      removeQuestion.closest('[data-tpl-question]')?.remove();
    }
  });
  let settled = false;
  const submitButton = modal.el.querySelector('[data-template-submit]');
  submitButton.addEventListener('click', async () => {
    if (settled) return;
    errorEl.hidden = true;
    const payload = {
      title: String(modal.el.querySelector('[data-tpl-title]')?.value || '').trim(),
      frameworkId: String(modal.el.querySelector('[data-tpl-framework]')?.value || ''),
      type: String(modal.el.querySelector('[data-tpl-type]')?.value || ''),
      description: String(modal.el.querySelector('[data-tpl-description]')?.value || '').trim(),
      defaultIntervalMonths: Number(modal.el.querySelector('[data-tpl-interval]')?.value || 12),
      riskScale: Number(modal.el.querySelector('[data-tpl-risk-scale]')?.value || 5),
      riskBoardThreshold: Number(modal.el.querySelector('[data-tpl-board-threshold]')?.value || 16),
      scopeTypes: Array.from(modal.el.querySelectorAll('[data-tpl-scope]:checked')).map((input) => input.value),
      sections: Array.from(modal.el.querySelectorAll('[data-tpl-section]')).map((sectionEl) => ({
        id: String(sectionEl.querySelector('[data-tpl-section-id]')?.value || '').trim(),
        title: String(sectionEl.querySelector('[data-tpl-section-title]')?.value || '').trim(),
        questions: Array.from(sectionEl.querySelectorAll('[data-tpl-question]')).map((questionEl) => {
          const options = String(questionEl.querySelector('[data-tpl-question-options]')?.value || '').split(',').map((item) => item.trim()).filter(Boolean);
          const question = {
            id: String(questionEl.querySelector('[data-tpl-question-id]')?.value || '').trim(),
            label: String(questionEl.querySelector('[data-tpl-question-label]')?.value || '').trim(),
            type: String(questionEl.querySelector('[data-tpl-question-type]')?.value || 'text'),
            reference: String(questionEl.querySelector('[data-tpl-question-reference]')?.value || '').trim(),
            required: Boolean(questionEl.querySelector('[data-tpl-question-required]')?.checked),
            help: String(questionEl.querySelector('[data-tpl-question-help]')?.value || '').trim(),
          };
          if (options.length) question.options = options;
          return question;
        }),
      })),
    };
    submitButton.disabled = true;
    try {
      const result = await onSubmit(payload);
      settled = true;
      modal.hide();
      return result;
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed');
      errorEl.hidden = false;
      submitButton.disabled = false;
    }
  });
  modal.el.addEventListener('hidden.bs.modal', () => {
    if (!settled) settled = true; // dismissed; action reloads explicitly on resolve elsewhere
  });
  modal.show();
  return modal;
}

function assessmentRowHtml(row) {
  const evidence = row.evidence || {};
  return `<tr data-governance-assessment="${escapeHtml(row.id)}">
    <td><strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div></td>
    <td>${statusBadge(row.status)} ${row.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger', 'bi-exclamation-octagon') : ''}</td>
    <td class="small">${escapeHtml(row.frameworkLabel || '')}<div class="text-body-secondary">${escapeHtml(row.templateTitle || '')} v${escapeHtml(String(row.templateVersion || 1))}</div></td>
    <td class="small">${escapeHtml(row.subject?.name || '')}<div class="text-body-secondary">${escapeHtml(row.assignedToName || row.owner?.name || t('pages.governanceCompliance.unassigned'))}</div></td>
    <td class="small">${row.dueAt ? escapeHtml(formatDateTime(row.dueAt, store.timezone())) : ''}</td>
    <td class="small">${row.riskScore !== null && row.riskScore !== undefined ? `<strong>${escapeHtml(String(row.riskScore))}</strong> ${escapeHtml(row.riskLevel || '')}` : '-'}</td>
    <td>${evidenceBadge(evidence)}</td>
    <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="open-assessment" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.openAction'))}</button></td>
  </tr>`;
}

const FINDING_RISK_EDITOR_FALLBACK = ['core:governance.manage', 'core:governance.review', 'core:governance.risk.manage'];

function findingAction(row, operation, fallback = FINDING_RISK_EDITOR_FALLBACK) {
  return canOperation('governance_compliance_finding', operation, row, { capabilityFallback: fallback });
}

function findingRowHtml(row) {
  const linked = row.linkedImprovementActionId ? ` ${badge(t('pages.governanceCompliance.improvementLinked'), 'info', 'bi-lightbulb')}` : '';
  const improvement = findingAction(row, 'create_improvement', FINDING_RISK_EDITOR_FALLBACK)
    ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="finding-improvement" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.createImprovementAction'))}</button>`
    : '';
  const taskButton = findingAction(row, 'create_task', FINDING_RISK_EDITOR_FALLBACK)
    ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="finding-task" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.createTaskAction'))}</button>`
    : '';
  const taskCount = Array.isArray(row.linkedTaskIds) && row.linkedTaskIds.length ? ` ${badge(t('pages.governanceCompliance.taskLinkedCount', { count: String(row.linkedTaskIds.length) }), 'info', 'bi-list-task')}` : '';
  const acceptButton = findingAction(row, 'accept', ['core:governance.approve'])
    ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="accept-finding" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.acceptFindingAction'))}</button>`
    : '';
  return `<tr data-governance-finding="${escapeHtml(row.id)}">
    <td><strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div>${linked}${taskCount}</td>
    <td>${findingBadge(row.status)} ${severityBadge(row.severity)} ${row.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger') : ''}</td>
    <td class="small">${escapeHtml(row.ownerName || t('pages.governanceCompliance.unassigned'))}<div class="text-body-secondary">${escapeHtml(row.subject?.name || '')}</div></td>
    <td class="small">${row.dueDate ? escapeHtml(String(row.dueDate)) : ''}</td>
    <td class="small">${row.riskScore !== null && row.riskScore !== undefined ? escapeHtml(String(row.riskScore)) : '-'}</td>
    <td class="text-end">${improvement ? `${improvement} ` : ''}${taskButton ? `${taskButton} ` : ''}${acceptButton ? `${acceptButton} ` : ''}${findingAction(row, 'update', FINDING_RISK_EDITOR_FALLBACK) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="edit-finding" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.editAction'))}</button>` : ''}</td>
  </tr>`;
}

export async function openGovernanceAssessmentModal(assessmentId, onChanged) {
  const assessment = await dataSource.getGovernanceAssessment(assessmentId);
  const canAssessment = (operation, fallback) => canOperation('governance_compliance_assessment', operation, assessment, { capabilityFallback: fallback });
  const caps = {
    canEdit: canAssessment('update', ['core:governance.manage', 'core:governance.risk.manage', 'core:governance.respond', 'core:governance.respond.assigned']),
    canWithdraw: canAssessment('withdraw', ['core:governance.manage', 'core:governance.respond', 'core:governance.respond.assigned']),
    canExtend: canAssessment('extend', ['core:governance.manage', 'core:governance.review']),
    assign: canAssessment('assign', ['core:governance.manage', 'core:governance.review']),
    canManageFindings: canAssessment('manage_findings', ['core:governance.manage', 'core:governance.review', 'core:governance.respond', 'core:governance.respond.assigned']),
    canMigrate2022: canAssessment('migrate', ['core:governance.manage']),
    canReview: canAssessment('review', ['core:governance.manage', 'core:governance.review']),
    canApprove: canAssessment('approve', ['core:governance.manage', 'core:governance.review', 'core:governance.approve']),
  };
  const template = assessment.template || {};
  const evidence = assessment.evidence || {};
  const files = Array.isArray(evidence.attachments) ? evidence.attachments : [];
  const answerHtml = renderQuestions(assessment, !caps.canEdit);
  const evidenceHtml = `<div class="border rounded p-3 mb-3" data-governance-assessment-evidence>
    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
      <h4 class="h6 fw-bold mb-0">${escapeHtml(t('pages.governanceCompliance.evidenceTitle'))}</h4>
      ${evidenceBadge(evidence)}
      ${evidence.drawerLink ? `<a class="btn btn-sm btn-outline-secondary" href="#${escapeHtml(evidence.drawerLink)}" data-governance-evidence-link>${escapeHtml(t('pages.governanceCompliance.openEvidenceDrawer'))}</a>` : ''}
      ${evidence.manifestId ? `<button type="button" class="btn btn-sm btn-outline-info" data-governance-compliance-action="verify-evidence" data-manifest-id="${escapeHtml(evidence.manifestId)}">${escapeHtml(t('pages.governanceCompliance.verifyEvidence'))}</button><button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="download-evidence" data-manifest-id="${escapeHtml(evidence.manifestId)}">${escapeHtml(t('pages.governanceCompliance.downloadEvidence'))}</button>` : ''}
    </div>
    ${evidence.manifestId ? `<div class="small text-body-secondary tt-mono">${escapeHtml(evidence.manifestId)}${evidence.verified ? ` - ${escapeHtml(String(evidence.manifestHash || ''))}` : ''}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.governanceCompliance.evidenceNoneHelp'))}</div>`}
    ${files.length ? `<ul class="small mt-2 mb-0">${files.map((f) => `<li>${escapeHtml(f.filename || '')} - <span class="tt-mono">${escapeHtml(String(f.sha256 || '').slice(0, 16))}...</span></li>`).join('')}</ul>` : ''}
    ${caps.canEdit ? `<div class="d-flex flex-wrap gap-2 align-items-end mt-2"><div><label class="form-label small mb-0" for="gov-evidence-file">${escapeHtml(t('pages.governanceCompliance.evidenceUploadLabel'))}</label><input class="form-control form-control-sm" type="file" id="gov-evidence-file" data-governance-evidence-file></div><button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="upload-evidence" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.uploadEvidence'))}</button></div>` : ''}
  </div>`;
  const eventsHtml = Array.isArray(assessment.events) && assessment.events.length ? `<div class="border rounded p-3 mb-3"><h4 class="h6 fw-bold mb-2">${escapeHtml(t('pages.governanceCompliance.eventsTitle'))}</h4><div class="small">${assessment.events.slice().reverse().slice(0, 12).map((ev) => `<div class="border-bottom py-1"><span class="text-body-secondary">${escapeHtml(formatDateTime(ev.at, store.timezone()))}</span> <strong>${escapeHtml(ev.byName || '')}</strong> - ${escapeHtml(ev.summary || ev.type || '')}</div>`).join('')}</div></div>` : '';
  const bodyHtml = `<div data-governance-assessment-detail="${escapeHtml(assessment.id)}">
    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
      <span class="tt-mono fw-semibold">${escapeHtml(assessment.reference || '')}</span>
      ${statusBadge(assessment.status)}
      ${assessment.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger') : ''}
      ${assessment.requiresBoardApproval && assessment.status !== 'approved' ? badge(t('pages.governanceCompliance.boardRequired'), 'warning') : ''}
    </div>
    <div class="small text-body-secondary mb-3">${escapeHtml(assessment.frameworkLabel || '')} (${escapeHtml(assessment.frameworkVersion || '')}) - ${escapeHtml(assessment.templateTitle || '')} v${escapeHtml(String(assessment.templateVersion || 1))} - ${escapeHtml(assessment.subject?.name || '')} - ${escapeHtml(t('pages.governanceCompliance.dueLabel'))} ${assessment.dueAt ? escapeHtml(formatDateTime(assessment.dueAt, store.timezone())) : '-'}${assessment.riskScore !== null && assessment.riskScore !== undefined ? ` - ${escapeHtml(t('pages.governanceCompliance.riskLabel'))} ${escapeHtml(String(assessment.riskScore))} (${escapeHtml(assessment.riskLevel || '')})` : ''}</div>
    ${assessment.branchedFromAssessmentId ? `<div class="small mb-2">${escapeHtml(t('pages.governanceCompliance.branchedFrom'))} <span class="tt-mono">${escapeHtml(assessment.branchedFromAssessmentId)}</span></div>` : ''}
    ${Array.isArray(assessment.linkedAssessmentIds) && assessment.linkedAssessmentIds.length ? `<div class="small mb-2">${escapeHtml(t('pages.governanceCompliance.branchedTo'))}: ${assessment.linkedAssessmentIds.map((id) => `<button type="button" class="btn btn-link btn-sm p-0 me-2" data-governance-compliance-action="open-assessment" data-id="${escapeHtml(id)}">${escapeHtml(id)}</button>`).join('')}</div>` : ''}
    ${evidenceHtml}
    <div data-governance-answer-host>${answerHtml}</div>
    <div data-governance-assessment-findings>${(assessment.findings || []).length ? `<h4 class="h6 fw-bold">${escapeHtml(t('pages.governanceCompliance.linkedFindings'))}</h4><ul class="small">${assessment.findings.map((f) => `<li>${escapeHtml(f.reference || '')} - ${escapeHtml(f.title || '')} - ${escapeHtml(String(f.status || '').replace(/_/g, ' '))}</li>`).join('')}</ul>` : ''}</div>
    ${eventsHtml}
    <div data-governance-assessment-workflow></div>
  </div>`;
  const footer = [
    `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('ui.modal.close'))}</button>`,
    caps.canWithdraw ? `<button type="button" class="btn btn-outline-secondary" data-governance-compliance-action="withdraw-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.withdrawAction'))}</button>` : '',
    caps.assign ? `<button type="button" class="btn btn-outline-secondary" data-governance-compliance-action="assign-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.assignAction'))}</button>` : '',
    caps.canExtend ? `<button type="button" class="btn btn-outline-secondary" data-governance-compliance-action="extend-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.extendAction'))}</button>` : '',
    caps.canManageFindings ? `<button type="button" class="btn btn-outline-secondary" data-governance-compliance-action="finding-from-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.addFindingAction'))}</button>` : '',
    caps.canMigrate2022 ? `<button type="button" class="btn btn-outline-secondary" data-governance-compliance-action="migrate-2022" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.migrate2022Action'))}</button>` : '',
    (caps.canReview || caps.canApprove) ? `<button type="button" class="btn btn-outline-primary" data-governance-compliance-action="review-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.reviewAction'))}</button>` : '',
    caps.canEdit ? `<button type="button" class="btn btn-outline-primary" data-governance-compliance-action="save-answers" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.saveDraftAction'))}</button><button type="button" class="btn btn-primary" data-governance-compliance-action="submit-assessment" data-id="${escapeHtml(assessment.id)}">${escapeHtml(t('pages.governanceCompliance.submitAction'))}</button>` : '',
  ].filter(Boolean).join(' ');
  const modal = openModal({
    title: `${assessment.reference || ''} - ${assessment.title || ''}`,
    size: 'modal-xl',
    scrollable: true,
    bodyHtml,
    footerHtml: footer,
  });
  mountQuestionAutocompletes(modal.body);
  const workflowHost = modal.body.querySelector('[data-governance-assessment-workflow]');
  if (workflowHost && store.state.meta?.approvalPermissions?.view) {
    appendWorkflowPanel({ contentEl: modal.body }, { parentType: 'governance_assessment', parentId: assessment.id, container: workflowHost });
  }
  const updateRichPreview = (textarea) => {
    if (!textarea) return;
    const wrapper = textarea.closest('[data-richtext-wrapper]');
    const preview = wrapper?.querySelector('[data-richtext-preview]');
    if (preview) preview.innerHTML = textarea.value.trim() ? (renderMarkdownHtml(textarea.value).html || '') : '';
  };
  modal.el.addEventListener('click', (event) => {
    const command = event.target.closest('[data-richtext-cmd]');
    if (!command) return;
    const textarea = modal.el.querySelector(`[data-richtext-input="${window.CSS && window.CSS.escape ? window.CSS.escape(command.dataset.richtextInput || '') : command.dataset.richtextInput || ''}"]`);
    if (!textarea || textarea.disabled) return;
    const start = textarea.selectionStart || 0;
    const end = textarea.selectionEnd || 0;
    const selected = textarea.value.slice(start, end);
    const cmd = command.dataset.richtextCmd;
    let insert = selected;
    if (cmd === 'bold') insert = `**${selected || t('pages.governanceCompliance.richTextPlaceholder')}**`;
    else if (cmd === 'italic') insert = `*${selected || t('pages.governanceCompliance.richTextPlaceholder')}*`;
    else if (cmd === 'heading') insert = `\n## ${selected || t('pages.governanceCompliance.richTextPlaceholder')}\n`;
    else if (cmd === 'list') insert = `\n- ${selected || t('pages.governanceCompliance.richTextPlaceholder')}\n`;
    else if (cmd === 'link') insert = `[${selected || t('pages.governanceCompliance.richTextLinkText')}](https://example.invalid)`;
    textarea.value = textarea.value.slice(0, start) + insert + textarea.value.slice(end);
    textarea.focus();
    const cursor = start + insert.length;
    textarea.setSelectionRange(cursor, cursor);
    updateRichPreview(textarea);
  });
  modal.el.addEventListener('input', (event) => {
    const textarea = event.target.closest('[data-richtext-input]');
    if (textarea) updateRichPreview(textarea);
  });
  const runAction = async (action, button) => {
    const detailRoot = modal.body;
    const id = assessment.id;
    if (action === 'save-answers' || action === 'submit-assessment') {
      button.disabled = true;
      try {
        const answers = collectAnswers(detailRoot);
        await dataSource.saveGovernanceAssessmentAnswers(id, answers);
        if (action === 'submit-assessment') {
          const submitted = await dataSource.submitGovernanceAssessment(id);
          toast(t('pages.governanceCompliance.submitToast', { ref: submitted.reference || id }), { type: 'success' });
        } else {
          toast(t('pages.governanceCompliance.draftSavedToast'), { type: 'success' });
        }
        modal.hide();
        if (typeof onChanged === 'function') await onChanged();
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
        button.disabled = false;
      }
      return;
    }
    if (action === 'withdraw-assessment') {
      const ok = await confirmDialog({ title: t('pages.governanceCompliance.withdrawTitle'), message: t('pages.governanceCompliance.withdrawMessage'), confirmLabel: t('pages.governanceCompliance.withdrawAction'), variant: 'danger' });
      if (!ok) return;
      try {
        await dataSource.withdrawGovernanceAssessment(id, {});
        modal.hide();
        toast(t('pages.governanceCompliance.withdrawnToast'), { type: 'success' });
        if (typeof onChanged === 'function') await onChanged();
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'assign-assessment') {
      modal.hide();
      const updated = await openFormModal({
        title: t('pages.governanceCompliance.assignTitle', { ref: assessment.reference || id }),
        formName: 'governance_assessment_assign',
        values: { assignedUserId: assessment.assignedToId || '' },
        submitLabel: t('pages.governanceCompliance.assignAction'),
        onSubmit: (values) => dataSource.assignGovernanceAssessment(id, { assignedUserId: values.assignedUserId || '' }),
      });
      if (updated) {
        toast(t('pages.governanceCompliance.assignedToast'), { type: 'success' });
        if (typeof onChanged === 'function') await onChanged();
      }
      return;
    }
    if (action === 'extend-assessment') {
      modal.hide();
      const updated = await openFormModal({
        title: t('pages.governanceCompliance.extendTitle'),
        formName: 'governance_assessment_extend',
        values: { dueAt: assessment.dueAt ? String(assessment.dueAt).slice(0, 10) : '', reason: '' },
        submitLabel: t('pages.governanceCompliance.extendAction'),
        onSubmit: (values) => dataSource.extendGovernanceAssessment(id, { dueAt: values.dueAt, reason: values.reason }),
      });
      if (updated) {
        toast(t('pages.governanceCompliance.extendedToast'), { type: 'success' });
        if (typeof onChanged === 'function') await onChanged();
      }
      return;
    }
    if (action === 'review-assessment') {
      modal.hide();
      const defaultAction = assessment.status === 'submitted' ? 'start_review' : 'approve';
      const updated = await openFormModal({
        title: t('pages.governanceCompliance.reviewTitle', { ref: assessment.reference || id }),
        formName: 'governance_review',
        values: { action: defaultAction, note: '' },
        submitLabel: t('pages.governanceCompliance.reviewAction'),
        onSubmit: (values) => dataSource.reviewGovernanceAssessment(id, { action: values.action, note: values.note || '' }),
      });
      if (updated) {
        toast(t('pages.governanceCompliance.reviewedToast'), { type: 'success' });
        if (typeof onChanged === 'function') await onChanged();
      }
      return;
    }
    if (action === 'migrate-2022') {
      const confirmed = await confirmDialog({
        title: t('pages.governanceCompliance.migrate2022Title'),
        message: t('pages.governanceCompliance.migrate2022Message', { ref: assessment.reference || id }),
        confirmLabel: t('pages.governanceCompliance.migrate2022Action'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const result = await dataSource.migrateGovernanceAssessment2022(id, {});
        toast(t('pages.governanceCompliance.migrate2022Toast', { ref: result?.assessment?.reference || '', mapped: String(result?.mappedAnswers ?? 0), unmapped: String(result?.unmappedQuestions ?? 0) }), { type: 'success' });
        modal.hide();
        if (typeof onChanged === 'function') await onChanged();
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
      return;
    }
    if (action === 'finding-from-assessment') {
      modal.hide();
      const created = await openFormModal({
        title: t('pages.governanceCompliance.newFindingAction'),
        formName: 'governance_finding',
        values: { assessmentId: id, subjectType: assessment.subject?.type || 'service', subjectId: assessment.subject?.id || '', subjectName: assessment.subject?.name || '', severity: 'medium', treatment: 'mitigate' },
        submitLabel: t('pages.governanceCompliance.saveFindingAction'),
        onSubmit: (values) => dataSource.createGovernanceFinding(values),
      });
      if (created) {
        toast(t('pages.governanceCompliance.findingCreatedToast'), { type: 'success' });
        if (typeof onChanged === 'function') await onChanged();
      }
      return;
    }
    if (action === 'upload-evidence') {
      const fileInput = detailRoot.querySelector('[data-governance-evidence-file]');
      const file = fileInput?.files?.[0];
      if (!file) {
        toast(t('pages.governanceCompliance.chooseEvidenceFile'), { type: 'warning' });
        return;
      }
      button.disabled = true;
      try {
        await dataSource.uploadGovernanceAssessmentEvidence(id, file, file.name || '');
        toast(t('pages.governanceCompliance.evidenceUploadedToast'), { type: 'success' });
        modal.hide();
        if (typeof onChanged === 'function') await onChanged();
      } catch (error) {
        toast(error?.message || t('pages.governanceCompliance.evidenceUploadFailed'), { type: 'danger' });
        button.disabled = false;
      }
      return;
    }
    if (action === 'verify-evidence') {
      try {
        const result = await dataSource.getGovernanceEvidenceManifest(button.dataset.manifestId || '');
        const verification = result.manifest?.verification || {};
        toast(t(verification.active ? 'pages.governanceCompliance.evidenceVerifyOk' : 'pages.governanceCompliance.evidenceVerifyFailed'), { type: verification.active ? 'success' : 'danger' });
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.evidenceVerifyFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'download-evidence') {
      try {
        const result = await dataSource.downloadGovernanceEvidenceBundle(button.dataset.manifestId || '');
        downloadBlob(result.blob, result.filename || 'governance-evidence.json');
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.evidenceDownloadFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'open-assessment') {
      modal.hide();
      await openGovernanceAssessmentModal(button.dataset.id || '', onChanged);
    }
  };
  modal.el.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-governance-compliance-action]');
    if (!button || button.disabled) return;
    const action = button.dataset.governanceComplianceAction;
    if (action === 'open-assessment') {
      event.preventDefault();
      modal.hide();
      await openGovernanceAssessmentModal(button.dataset.id || '', onChanged);
      return;
    }
    await runAction(action, button);
  });
  modal.show();
  return modal;
}

export async function renderGovernanceCompliancePage(navCtx) {
  const shell = renderShell({
    path: '/governance/compliance',
    title: t('pages.governanceCompliance.title'),
    subtitle: t('pages.governanceCompliance.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governanceCompliance.loading'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'compliance');
  let data;
  try {
    data = await dataSource.getGovernanceCompliance();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/governance/compliance', title: t('pages.governanceCompliance.unableLoad') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const host = shell.contentEl;
  let runResult = null;
  let busy = false;

  const reload = async () => {
    data = await dataSource.getGovernanceCompliance();
    if (navCtx.isCurrent()) render();
  };

  const render = () => {
    const hasDomainAccess = Boolean(data.access && typeof data.access === 'object' && !Array.isArray(data.access));
    const canManage = canOperation('governance_compliance', 'manage', data, { capabilityFallback: ['core:governance.manage'] });
    const canManageRisk = canOperation('governance_compliance', 'manage_risk', data, { capabilityFallback: ['core:governance.manage', 'core:governance.risk.manage'] }) || (!hasDomainAccess && canManage);
    const canReview = canOperation('governance_compliance', 'review', data, { capabilityFallback: ['core:governance.manage', 'core:governance.review'] }) || canOperation('governance_compliance', 'approve', data, { capabilityFallback: ['core:governance.approve'] });
    const canRespond = canOperation('governance_compliance', 'respond', data, { capabilityFallback: ['core:governance.manage', 'core:governance.respond', 'core:governance.respond.assigned'] }) || (!hasDomainAccess && (canReview || canManage || canManageRisk));
    const currentUserId = String(store.state.user?.id || '');
    const canAcknowledgeObligation = (ob) => {
      if (ob && (ob.access || ob.accessMap)) return canOperation('governance_compliance_obligation', 'acknowledge', ob, { capabilityFallback: ['core:governance.risk.manage', 'core:governance.manage'] });
      return canManageRisk || String(ob?.evidenceOwnerId || '') === currentUserId;
    };
    const counts = data.counts || {};
    const findingCounts = data.findingCounts || {};
    const assessments = Array.isArray(data.assessments?.items) ? data.assessments.items : [];
    const findings = Array.isArray(data.findings?.items) ? data.findings.items : [];
    const schedules = Array.isArray(data.schedules) ? data.schedules : [];
    const schedulePresets = Array.isArray(data.schedulePresets) ? data.schedulePresets : [];
    const templates = Array.isArray(data.templates) ? data.templates : [];
    const obligations = Array.isArray(data.obligations) ? data.obligations : [];
    const frameworks = Array.isArray(data.frameworks) ? data.frameworks : [];
    const mappings = Array.isArray(data.mappings) ? data.mappings : [];
    const dossiers = Array.isArray(data.serviceDossiers?.services) ? data.serviceDossiers.services : [];
    const exceptions = Array.isArray(data.serviceDossiers?.exceptions) ? data.serviceDossiers.exceptions : [];
    const myAssessments = Array.isArray(data.myAssessments) ? data.myAssessments : [];
    const reviewQueue = Array.isArray(data.reviewQueue) ? data.reviewQueue : [];
    const openCount = (counts.draft || 0) + (counts.submitted || 0) + (counts.in_review || 0) + (counts.changes_requested || 0);

    const headerActions = [
      canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-governance-compliance-action="apply-schedule-preset"${busy ? ' disabled' : ''}><i class="bi bi-calendar2-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.applyPresetAction'))}</button>` : '',
      canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="new-schedule"${busy ? ' disabled' : ''}><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newScheduleAction'))}</button>` : '',
      canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="run-schedules"${busy ? ' disabled' : ''}><i class="bi bi-play-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.runSchedulesAction'))}</button>` : '',
      canManageRisk ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="new-obligation"${busy ? ' disabled' : ''}><i class="bi bi-card-checklist me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newObligationAction'))}</button>` : '',
      canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="new-template"${busy ? ' disabled' : ''}><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newTemplateAction'))}</button>` : '',
      canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="settings"${busy ? ' disabled' : ''}><i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.settingsAction'))}</button>` : '',
      canManageRisk ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-compliance-action="new-finding"${busy ? ' disabled' : ''}><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newFindingAction'))}</button>` : '',
      canManageRisk ? `<button type="button" class="btn btn-primary btn-sm" data-governance-compliance-action="new-assessment"${busy ? ' disabled' : ''}><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newAssessmentAction'))}</button>` : '',
    ].filter(Boolean).join(' ');
    shell.setHeader({ actionsHtml: headerActions });

    const chips = `<div class="d-flex flex-wrap gap-2 mb-3">
      ${renderChip({ contentHtml: `<i class="bi bi-clipboard2-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.openChip', { count: String(openCount) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.overdueChip', { count: String(counts.overdue || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.myChip', { count: String(myAssessments.length) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-shield-exclamation" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.findingsChip', { count: String(findingCounts.open || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.servicesChip', { count: String(data.serviceDossiers?.total || 0) }))}` })}
    </div>`;

    const resultHtml = runResult ? renderAlert({
      tone: 'success', icon: 'bi-check2-circle',
      contentHtml: `<div><strong>${escapeHtml(t('pages.governanceCompliance.schedulesResultTitle'))}</strong><div class="small mt-1">${escapeHtml(t('pages.governanceCompliance.schedulesResultSummary', { count: String(runResult.createdCount || 0) }))}</div></div>`,
    }) : '';

    const assessmentRows = assessments.length ? assessments.map(assessmentRowHtml).join('') : `<tr><td colspan="8" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noAssessments'))}</td></tr>`;
    const findingRows = findings.length ? findings.map((row) => findingRowHtml(row)).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noFindings'))}</td></tr>`;
    const scheduleRows = schedules.length ? schedules.map((row) => `<tr data-governance-schedule="${escapeHtml(row.id || '')}">
      <td><strong>${escapeHtml(row.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.templateTitle || '')}</div></td>
      <td class="small">${escapeHtml(row.subject?.name || row.subject?.id || '')}</td>
      <td class="small">${escapeHtml(String(row.interval || '').replace(/_/g, ' '))}${row.intervalDays ? ` (${escapeHtml(String(row.intervalDays))} d)` : ''}</td>
      <td class="small">${row.nextDueAt ? escapeHtml(formatDateTime(row.nextDueAt, store.timezone())) : '-'}</td>
      <td>${row.active ? badge(t('pages.governanceCompliance.scheduleActive'), 'success') : badge(t('pages.governanceCompliance.schedulePaused'), 'secondary')}</td>
      <td class="text-end">${canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="toggle-schedule" data-id="${escapeHtml(row.id || '')}" data-active="${row.active ? '1' : '0'}">${escapeHtml(row.active ? t('pages.governanceCompliance.pauseAction') : t('pages.governanceCompliance.resumeAction'))}</button>` : ''}</td>
    </tr>`).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noSchedules'))}</td></tr>`;
    const obligationRows = obligations.length ? obligations.map((ob) => `<tr data-governance-obligation="${escapeHtml(ob.id || '')}">
      <td><strong>${escapeHtml(ob.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(ob.reference || '')}${ob.builtIn ? ` - ${escapeHtml(t('pages.governanceCompliance.builtIn'))}` : ''}${ob.overridden ? ` - ${escapeHtml(t('pages.governanceCompliance.overridden'))}` : ''}</div><div class="small text-body-secondary">${escapeHtml(ob.frameworkLabel || ob.frameworkId || '')} ${escapeHtml(ob.frameworkVersion || '')}</div></td>
      <td class="small">${escapeHtml(ob.regulator || '')}<div class="text-body-secondary">${escapeHtml(ob.recurrence || '')}</div></td>
      <td class="small">${escapeHtml(ob.evidenceOwnerName || t('pages.governanceCompliance.unassigned'))} ${badge(obligationEvidenceLabel(ob.evidenceStatus || 'pending'), obligationEvidenceTone(ob.evidenceStatus || 'pending'))}${ob.evidence ? `<div class="text-body-secondary">${escapeHtml(ob.evidence)}</div>` : ''}${ob.evidenceNotes ? `<div class="text-body-secondary">${escapeHtml(ob.evidenceNotes)}</div>` : ''}</td>
      <td class="small">${escapeHtml(serviceScopeLabel(ob))}</td>
      <td class="small">${clocksSummaryHtml(ob.notificationClocks)}</td>
      <td>${ob.active !== false ? badge(t('pages.governanceCompliance.obligationActive'), 'success') : badge(t('pages.governanceCompliance.obligationInactive'), 'secondary')}</td>
      <td class="text-end text-nowrap">${canAcknowledgeObligation(ob) ? `<button type="button" class="btn btn-sm btn-outline-success me-1" data-governance-compliance-action="acknowledge-obligation" data-id="${escapeHtml(ob.id || '')}"><i class="bi bi-check2-square" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.acknowledgeObligationAction'))}</span></button>` : ''}${canManageRisk ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-compliance-action="edit-obligation" data-id="${escapeHtml(ob.id || '')}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.editObligationAction'))}</span></button><button type="button" class="btn btn-sm btn-outline-danger" data-governance-compliance-action="delete-obligation" data-id="${escapeHtml(ob.id || '')}"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.deleteObligationAction'))}</span></button>` : ''}</td>
    </tr>`).join('') : `<tr><td colspan="7" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noObligations'))}</td></tr>`;
    const frameworkCards = frameworks.map((fw) => `<div class="border rounded p-3 h-100" data-governance-framework="${escapeHtml(fw.id || '')}">
      <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(fw.label || '')}</strong> ${fw.active ? badge(t('pages.governanceCompliance.frameworkActive'), 'success') : badge(t('pages.governanceCompliance.frameworkOptionalInactive'), 'secondary')} ${fw.optional ? badge(t('pages.governanceCompliance.frameworkOptional'), 'info') : ''}</div>
      <div class="small text-body-secondary">v${escapeHtml(fw.version || '')} - ${(fw.obligations || []).length} ${escapeHtml(t('pages.governanceCompliance.obligations'))}</div>
      <div class="small mt-1">${escapeHtml(fw.baselineNote || '')}</div>
    </div>`).join('');
    const mappingRows = mappings.length ? mappings.map((map) => `<tr data-governance-mapping="${escapeHtml(map.id || '')}">
      <td class="small"><strong>${escapeHtml(map.sourceFramework || '')}</strong><div class="text-body-secondary">${escapeHtml(map.sourceRef || '')} - ${escapeHtml(map.sourceLabel || '')}</div></td>
      <td class="small"><strong>${escapeHtml(map.targetFramework || '')}</strong><div class="text-body-secondary">${escapeHtml(map.targetRef || '')} - ${escapeHtml(map.targetLabel || '')}</div></td>
      <td class="small">${escapeHtml(map.relationship || '')}</td>
      <td class="small">${escapeHtml(map.note || '')}</td>
    </tr>`).join('') : `<tr><td colspan="4" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noMappings'))}</td></tr>`;
    const templateRows = templates.length ? templates.map((tpl) => `<tr data-governance-template="${escapeHtml(tpl.id || '')}">
      <td><strong>${escapeHtml(tpl.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(tpl.description || '')}</div></td>
      <td class="small">${escapeHtml(tpl.frameworkLabel || '')}<div class="text-body-secondary">v${escapeHtml(tpl.frameworkVersion || '')}</div></td>
      <td class="small">${escapeHtml(tpl.type || '')}</td>
      <td class="small">v${escapeHtml(String(tpl.version || 1))} ${tpl.builtIn ? badge(t('pages.governanceCompliance.builtIn'), 'secondary') : badge(t('pages.governanceCompliance.custom'), 'info')}</td>
      <td class="small">${escapeHtml(String(tpl.questionCount || 0))}</td>
      <td class="text-end">${(canManage && !tpl.builtIn) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="new-template-version" data-id="${escapeHtml(tpl.id || '')}"><i class="bi bi-layers me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newTemplateVersionAction'))}</button>` : ''}</td>
    </tr>`).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noTemplates'))}</td></tr>`;
    const dossierRows = dossiers.length ? dossiers.map((s) => `<tr data-governance-service="${escapeHtml(s.id || '')}">
      <td><strong>${escapeHtml(s.name || '')}</strong><div class="small text-body-secondary">${escapeHtml(s.ciNumber || '')} - ${escapeHtml(s.criticality || '')} / ${escapeHtml(s.environment || '')}</div></td>
      <td class="small">${escapeHtml(s.ownerName || t('pages.governanceCompliance.unassigned'))}${s.unowned ? ` ${badge(t('pages.governanceCompliance.unowned'), 'danger')}` : ''}</td>
      <td class="small">${escapeHtml(String(s.openAssessmentCount || 0))} / ${escapeHtml(String(s.assessmentCount || 0))}${s.overdueAssessmentCount ? ` - ${badge(t('pages.governanceCompliance.overdueCount', { count: String(s.overdueAssessmentCount) }), 'danger')}` : ''}</td>
      <td class="small">${escapeHtml(String(s.openFindingCount || 0))}</td>
      <td class="small">${s.nextDueAt ? escapeHtml(formatDateTime(s.nextDueAt, store.timezone())) : '-'}</td>
      <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="#/governance/services/${encodeURIComponent(s.id || '')}" data-governance-open-service="${escapeHtml(s.id || '')}">${escapeHtml(t('pages.governanceCompliance.openDossierAction'))}</a></td>
    </tr>`).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noServices'))}</td></tr>`;
    const exceptionHtml = exceptions.length ? renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', contentHtml: `<strong>${escapeHtml(t('pages.governanceCompliance.exceptionsTitle'))}</strong><ul class="small mb-0 mt-1">${exceptions.slice(0, 8).map((ex) => `<li>${escapeHtml(ex.serviceName || '')}: ${escapeHtml(ex.message || ex.type || '')}</li>`).join('')}</ul>` }) : '';
    const myObligations = obligations.filter((ob) => String(ob.evidenceOwnerId || '') === currentUserId);
    const myObligationsHtml = myObligations.length ? renderAlert({ tone: 'info', icon: 'bi-card-checklist', contentHtml: `<strong>${escapeHtml(t('pages.governanceCompliance.myObligationsTitle'))}</strong><ul class="small mb-0 mt-1">${myObligations.slice(0, 8).map((ob) => `<li data-governance-my-obligation="${escapeHtml(ob.id || '')}"><strong>${escapeHtml(ob.title || '')}</strong> - ${escapeHtml(ob.regulator || '')} - ${badge(obligationEvidenceLabel(ob.evidenceStatus || 'pending'), obligationEvidenceTone(ob.evidenceStatus || 'pending'))}${(ob.notificationClocks || []).length ? ` - ${escapeHtml((ob.notificationClocks || []).map((c) => `${c.label || c.stage || ''} ${c.hours || 0}h`).join(', '))}` : ''}</li>`).join('')}</ul>` }) : '';
    const myHtml = myAssessments.length ? renderAlert({ tone: 'info', icon: 'bi-person-check', contentHtml: `<strong>${escapeHtml(t('pages.governanceCompliance.myInboxTitle'))}</strong><ul class="small mb-0 mt-1">${myAssessments.slice(0, 5).map((a) => `<li><button type="button" class="btn btn-link btn-sm p-0 me-1" data-governance-compliance-action="open-assessment" data-id="${escapeHtml(a.id)}">${escapeHtml(a.reference || '')}</button> ${escapeHtml(a.title || '')} - ${statusLabel(a.status)}${a.overdue ? ` - ${t('pages.governanceCompliance.overdue')}` : ''}</li>`).join('')}</ul>` }) : '';
    const queueHtml = canReview && reviewQueue.length ? renderAlert({ tone: 'secondary', icon: 'bi-inbox', contentHtml: `<strong>${escapeHtml(t('pages.governanceCompliance.reviewQueueTitle'))}</strong><ul class="small mb-0 mt-1">${reviewQueue.slice(0, 5).map((a) => `<li><button type="button" class="btn btn-link btn-sm p-0 me-1" data-governance-compliance-action="open-assessment" data-id="${escapeHtml(a.id)}">${escapeHtml(a.reference || '')}</button> ${escapeHtml(a.title || '')} - ${statusLabel(a.status)}</li>`).join('')}</ul>` }) : '';

    host.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-clipboard2-check', contentHtml: escapeHtml(t('pages.governanceCompliance.intro')) })}
      ${chips}${resultHtml}${myHtml}${myObligationsHtml}${queueHtml}${exceptionHtml}
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-assessments-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard2-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.assessmentsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.assessmentsSubtitle')), headingId: 'governance-assessments-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-assessments-table" aria-label="${escapeHtml(t('pages.governanceCompliance.assessmentsTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-findings-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.findingsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.findingsSubtitle')), headingId: 'governance-findings-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-findings-table" aria-label="${escapeHtml(t('pages.governanceCompliance.findingsTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-schedules-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-week" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.schedulesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.schedulesSubtitle')), headingId: 'governance-schedules-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-schedules-table" aria-label="${escapeHtml(t('pages.governanceCompliance.schedulesTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossiers-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.dossiersSubtitle')), headingId: 'governance-dossiers-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossiers-table" aria-label="${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-obligations-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-card-checklist" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.obligationsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.obligationsSubtitle')), headingId: 'governance-obligations-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-obligations-table" aria-label="${escapeHtml(t('pages.governanceCompliance.obligationsTitle'))}"></table></div>
      </section>
      <section class="tt-card mb-3" aria-labelledby="governance-frameworks-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-bank" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.frameworksTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.frameworksSubtitle')), headingId: 'governance-frameworks-title' })}
        <div class="tt-card-body"><div class="row g-2">${frameworkCards}</div></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-mappings-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-shuffle" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.mappingsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.mappingsSubtitle')), headingId: 'governance-mappings-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-mappings-table" aria-label="${escapeHtml(t('pages.governanceCompliance.mappingsTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="governance-templates-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-text" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.templatesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.templatesSubtitle')), headingId: 'governance-templates-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-templates-table" aria-label="${escapeHtml(t('pages.governanceCompliance.templatesTitle'))}"></table></div>
      </section>`;

    initDataTable('#governance-assessments-table', {
      entityLabel: t('pages.governanceCompliance.assessmentsTitle'),
      data: assessments,
      pagination: assessments.length > 10,
      rowAttributes: (row) => ({ 'data-governance-assessment': row.id || '' }),
      columns: [
        { field: 'reference', title: t('pages.governanceCompliance.colAssessment'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div>` },
        { field: 'status', title: t('pages.governanceCompliance.colStatus'), sortable: true, formatter: (value, row) => `${statusBadge(row.status)} ${row.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger', 'bi-exclamation-octagon') : ''}` },
        { field: 'frameworkLabel', title: t('pages.governanceCompliance.colFramework'), sortable: true, formatter: (value, row) => `<span class="small">${escapeHtml(row.frameworkLabel || '')}<div class="text-body-secondary">${escapeHtml(row.templateTitle || '')} v${escapeHtml(String(row.templateVersion || 1))}</div></span>` },
        { field: 'subject', title: t('pages.governanceCompliance.colSubject'), formatter: (value, row) => `<span class="small">${escapeHtml(row.subject?.name || '')}<div class="text-body-secondary">${escapeHtml(row.assignedToName || row.owner?.name || t('pages.governanceCompliance.unassigned'))}</div></span>` },
        { field: 'dueAt', title: t('pages.governanceCompliance.colDue'), sortable: true, formatter: (value) => `<span class="small">${value ? escapeHtml(formatDateTime(value, store.timezone())) : ''}</span>` },
        { field: 'riskScore', title: t('pages.governanceCompliance.colRisk'), sortable: true, formatter: (value, row) => `<span class="small">${row.riskScore !== null && row.riskScore !== undefined ? `<strong>${escapeHtml(String(row.riskScore))}</strong> ${escapeHtml(row.riskLevel || '')}` : '-'}</span>` },
        { field: 'evidence', title: t('pages.governanceCompliance.colEvidence'), formatter: (value, row) => evidenceBadge(row.evidence || {}) },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="open-assessment" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.openAction'))}</button>` },
      ],
    });
    initDataTable('#governance-findings-table', {
      entityLabel: t('pages.governanceCompliance.findingsTitle'),
      data: findings,
      pagination: findings.length > 10,
      rowAttributes: (row) => ({ 'data-governance-finding': row.id || '' }),
      columns: [
        { field: 'reference', title: t('pages.governanceCompliance.colFinding'), sortable: true, formatter: (value, row) => { const linked = row.linkedImprovementActionId ? ` ${badge(t('pages.governanceCompliance.improvementLinked'), 'info', 'bi-lightbulb')}` : ''; const taskCount = Array.isArray(row.linkedTaskIds) && row.linkedTaskIds.length ? ` ${badge(t('pages.governanceCompliance.taskLinkedCount', { count: String(row.linkedTaskIds.length) }), 'info', 'bi-list-task')}` : ''; return `<strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div>${linked}${taskCount}`; } },
        { field: 'status', title: t('pages.governanceCompliance.colStatus'), sortable: true, formatter: (value, row) => `${findingBadge(row.status)} ${severityBadge(row.severity)} ${row.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger') : ''}` },
        { field: 'ownerName', title: t('pages.governanceCompliance.colOwner'), formatter: (value, row) => `<span class="small">${escapeHtml(row.ownerName || t('pages.governanceCompliance.unassigned'))}<div class="text-body-secondary">${escapeHtml(row.subject?.name || '')}</div></span>` },
        { field: 'dueDate', title: t('pages.governanceCompliance.colDue'), sortable: true, formatter: (value) => `<span class="small">${value ? escapeHtml(String(value)) : ''}</span>` },
        { field: 'riskScore', title: t('pages.governanceCompliance.colRisk'), sortable: true, formatter: (value, row) => `<span class="small">${row.riskScore !== null && row.riskScore !== undefined ? escapeHtml(String(row.riskScore)) : '-'}</span>` },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => { const improvement = findingAction(row, 'create_improvement', FINDING_RISK_EDITOR_FALLBACK, data) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="finding-improvement" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.createImprovementAction'))}</button>` : ''; const taskButton = findingAction(row, 'create_task', FINDING_RISK_EDITOR_FALLBACK, data) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="finding-task" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.createTaskAction'))}</button>` : ''; const acceptButton = findingAction(row, 'accept', ['core:governance.approve'], data) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-compliance-action="accept-finding" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.acceptFindingAction'))}</button>` : ''; const edit = findingAction(row, 'update', FINDING_RISK_EDITOR_FALLBACK, data) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="edit-finding" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.governanceCompliance.editAction'))}</button>` : ''; return [improvement, taskButton, acceptButton, edit].filter(Boolean).join(' '); } },
      ],
    });
    initDataTable('#governance-schedules-table', {
      entityLabel: t('pages.governanceCompliance.schedulesTitle'),
      data: schedules,
      pagination: schedules.length > 10,
      rowAttributes: (row) => ({ 'data-governance-schedule': row.id || '' }),
      columns: [
        { field: 'title', title: t('pages.governanceCompliance.colSchedule'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.templateTitle || '')}</div>` },
        { field: 'subject', title: t('pages.governanceCompliance.colSubject'), formatter: (value, row) => `<span class="small">${escapeHtml(row.subject?.name || row.subject?.id || '')}</span>` },
        { field: 'interval', title: t('pages.governanceCompliance.colInterval'), formatter: (value, row) => `<span class="small">${escapeHtml(String(row.interval || '').replace(/_/g, ' '))}${row.intervalDays ? ` (${escapeHtml(String(row.intervalDays))} d)` : ''}</span>` },
        { field: 'nextDueAt', title: t('pages.governanceCompliance.colNextDue'), sortable: true, formatter: (value) => `<span class="small">${value ? escapeHtml(formatDateTime(value, store.timezone())) : '-'}</span>` },
        { field: 'active', title: t('pages.governanceCompliance.colStatus'), formatter: (value, row) => row.active ? badge(t('pages.governanceCompliance.scheduleActive'), 'success') : badge(t('pages.governanceCompliance.schedulePaused'), 'secondary') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="toggle-schedule" data-id="${escapeHtml(row.id || '')}" data-active="${row.active ? '1' : '0'}">${escapeHtml(row.active ? t('pages.governanceCompliance.pauseAction') : t('pages.governanceCompliance.resumeAction'))}</button>` : '' },
      ],
    });
    initDataTable('#governance-dossiers-table', {
      entityLabel: t('pages.governanceCompliance.dossiersTitle'),
      data: dossiers,
      pagination: dossiers.length > 10,
      rowAttributes: (row) => ({ 'data-governance-service': row.id || '' }),
      columns: [
        { field: 'name', title: t('pages.governanceCompliance.colService'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.name || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.ciNumber || '')} - ${escapeHtml(row.criticality || '')} / ${escapeHtml(row.environment || '')}</div>` },
        { field: 'ownerName', title: t('pages.governanceCompliance.colOwner'), formatter: (value, row) => `<span class="small">${escapeHtml(row.ownerName || t('pages.governanceCompliance.unassigned'))}${row.unowned ? ` ${badge(t('pages.governanceCompliance.unowned'), 'danger')}` : ''}</span>` },
        { field: 'openAssessmentCount', title: t('pages.governanceCompliance.colAssessments'), formatter: (value, row) => `<span class="small">${escapeHtml(String(row.openAssessmentCount || 0))} / ${escapeHtml(String(row.assessmentCount || 0))}${row.overdueAssessmentCount ? ` - ${badge(t('pages.governanceCompliance.overdueCount', { count: String(row.overdueAssessmentCount) }), 'danger')}` : ''}</span>` },
        { field: 'openFindingCount', title: t('pages.governanceCompliance.colFindings'), formatter: (value) => `<span class="small">${escapeHtml(String(value || 0))}</span>` },
        { field: 'nextDueAt', title: t('pages.governanceCompliance.colNextDue'), sortable: true, formatter: (value) => `<span class="small">${value ? escapeHtml(formatDateTime(value, store.timezone())) : '-'}</span>` },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<a class="btn btn-sm btn-outline-primary" href="#/governance/services/${encodeURIComponent(row.id || '')}" data-governance-open-service="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.governanceCompliance.openDossierAction'))}</a>` },
      ],
    });
    initDataTable('#governance-obligations-table', {
      entityLabel: t('pages.governanceCompliance.obligationsTitle'),
      data: obligations,
      pagination: obligations.length > 10,
      rowAttributes: (row) => ({ 'data-governance-obligation': row.id || '' }),
      columns: [
        { field: 'title', title: t('pages.governanceCompliance.colObligation'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.reference || '')}${row.builtIn ? ` - ${escapeHtml(t('pages.governanceCompliance.builtIn'))}` : ''}${row.overridden ? ` - ${escapeHtml(t('pages.governanceCompliance.overridden'))}` : ''}</div><div class="small text-body-secondary">${escapeHtml(row.frameworkLabel || row.frameworkId || '')} ${escapeHtml(row.frameworkVersion || '')}</div>` },
        { field: 'regulator', title: t('pages.governanceCompliance.colRegulatorRecurrence'), formatter: (value, row) => `<span class="small">${escapeHtml(row.regulator || '')}<div class="text-body-secondary">${escapeHtml(row.recurrence || '')}</div></span>` },
        { field: 'evidenceOwnerName', title: t('pages.governanceCompliance.colEvidenceOwner'), formatter: (value, row) => `<span class="small">${escapeHtml(row.evidenceOwnerName || t('pages.governanceCompliance.unassigned'))} ${badge(obligationEvidenceLabel(row.evidenceStatus || 'pending'), obligationEvidenceTone(row.evidenceStatus || 'pending'))}${row.evidence ? `<div class="text-body-secondary">${escapeHtml(row.evidence)}</div>` : ''}${row.evidenceNotes ? `<div class="text-body-secondary">${escapeHtml(row.evidenceNotes)}</div>` : ''}</span>` },
        { field: 'serviceIds', title: t('pages.governanceCompliance.colApplicability'), formatter: (value, row) => `<span class="small">${escapeHtml(serviceScopeLabel(row))}</span>` },
        { field: 'notificationClocks', title: t('pages.governanceCompliance.colClocks'), formatter: (value, row) => `<span class="small">${clocksSummaryHtml(row.notificationClocks)}</span>` },
        { field: 'active', title: t('pages.governanceCompliance.colStatus'), formatter: (value, row) => row.active !== false ? badge(t('pages.governanceCompliance.obligationActive'), 'success') : badge(t('pages.governanceCompliance.obligationInactive'), 'secondary') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<span class="text-nowrap">${canAcknowledgeObligation(row) ? `<button type="button" class="btn btn-sm btn-outline-success me-1" data-governance-compliance-action="acknowledge-obligation" data-id="${escapeHtml(row.id || '')}"><i class="bi bi-check2-square" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.acknowledgeObligationAction'))}</span></button>` : ''}${canManageRisk ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-governance-compliance-action="edit-obligation" data-id="${escapeHtml(row.id || '')}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.editObligationAction'))}</span></button><button type="button" class="btn btn-sm btn-outline-danger" data-governance-compliance-action="delete-obligation" data-id="${escapeHtml(row.id || '')}"><i class="bi bi-trash" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.governanceCompliance.deleteObligationAction'))}</span></button>` : ''}</span>` },
      ],
    });
    initDataTable('#governance-mappings-table', {
      entityLabel: t('pages.governanceCompliance.mappingsTitle'),
      data: mappings.map((row, index) => ({ id: row.id || `mapping-${index}`, ...row })),
      pagination: mappings.length > 10,
      rowAttributes: (row) => ({ 'data-governance-mapping': row.id || '' }),
      columns: [
        { field: 'sourceFramework', title: t('pages.governanceCompliance.colMappingSource'), formatter: (value, row) => `<span class="small"><strong>${escapeHtml(row.sourceFramework || '')}</strong><div class="text-body-secondary">${escapeHtml(row.sourceRef || '')} - ${escapeHtml(row.sourceLabel || '')}</div></span>` },
        { field: 'targetFramework', title: t('pages.governanceCompliance.colMappingTarget'), formatter: (value, row) => `<span class="small"><strong>${escapeHtml(row.targetFramework || '')}</strong><div class="text-body-secondary">${escapeHtml(row.targetRef || '')} - ${escapeHtml(row.targetLabel || '')}</div></span>` },
        { field: 'relationship', title: t('pages.governanceCompliance.colRelationship'), formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
        { field: 'note', title: t('pages.governanceCompliance.colNote'), formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
      ],
    });
    initDataTable('#governance-templates-table', {
      entityLabel: t('pages.governanceCompliance.templatesTitle'),
      data: templates,
      pagination: templates.length > 10,
      rowAttributes: (row) => ({ 'data-governance-template': row.id || '' }),
      columns: [
        { field: 'title', title: t('pages.governanceCompliance.colTemplate'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.title || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.description || '')}</div>` },
        { field: 'frameworkLabel', title: t('pages.governanceCompliance.colFramework'), formatter: (value, row) => `<span class="small">${escapeHtml(row.frameworkLabel || '')}<div class="text-body-secondary">v${escapeHtml(row.frameworkVersion || '')}</div></span>` },
        { field: 'type', title: t('pages.governanceCompliance.colType'), formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
        { field: 'version', title: t('pages.governanceCompliance.colVersion'), formatter: (value, row) => `<span class="small">v${escapeHtml(String(row.version || 1))} ${row.builtIn ? badge(t('pages.governanceCompliance.builtIn'), 'secondary') : badge(t('pages.governanceCompliance.custom'), 'info')}</span>` },
        { field: 'questionCount', title: t('pages.governanceCompliance.colQuestions'), formatter: (value) => `<span class="small">${escapeHtml(String(value || 0))}</span>` },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => (canManage && !row.builtIn) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-compliance-action="new-template-version" data-id="${escapeHtml(row.id || '')}"><i class="bi bi-layers me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.newTemplateVersionAction'))}</button>` : '' },
      ],
    });
  };

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-governance-compliance-action]');
    if (!button || button.disabled) return;
    const action = button.dataset.governanceComplianceAction;
    if (action === 'new-assessment') {
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.newAssessmentAction'),
          formName: 'governance_assessment_create',
          values: { subjectType: 'service' },
          submitLabel: t('pages.governanceCompliance.createAssessmentAction'),
          onSubmit: (values) => dataSource.createGovernanceAssessment({
            templateId: values.templateId || '',
            templateVersion: values.templateVersion ? Number(values.templateVersion) : undefined,
            subjectType: values.subjectType || 'tenant',
            subjectId: values.subjectId || '',
            subjectName: values.subjectName || '',
            assignedUserId: values.assignedUserId || '',
            title: values.title || '',
            dueAt: values.dueAt || '',
          }),
        });
        if (created) {
          toast(t('pages.governanceCompliance.assessmentCreatedToast', { ref: created.reference || '' }), { type: 'success' });
          await reload();
          await openGovernanceAssessmentModal(created.id, reload);
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'new-finding') {
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.newFindingAction'),
          formName: 'governance_finding',
          values: { subjectType: 'tenant', severity: 'medium', treatment: 'mitigate' },
          submitLabel: t('pages.governanceCompliance.saveFindingAction'),
          onSubmit: (values) => dataSource.createGovernanceFinding(values),
        });
        if (created) {
          toast(t('pages.governanceCompliance.findingCreatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'finding-improvement') {
      const finding = (data.findings?.items || []).find((f) => f.id === button.dataset.id);
      const confirmed = await confirmDialog({
        title: t('pages.governanceCompliance.createImprovementTitle'),
        message: t('pages.governanceCompliance.createImprovementMessage', { reference: finding?.reference || button.dataset.id || '' }),
        confirmLabel: t('pages.governanceCompliance.createImprovementAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const created = await dataSource.createGovernanceFindingImprovement(button.dataset.id || '');
        toast(t('pages.governanceCompliance.improvementCreatedToast', { id: created?.improvementAction?.id || '' }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'finding-task') {
      const finding = (data.findings?.items || []).find((f) => f.id === button.dataset.id);
      const confirmed = await confirmDialog({
        title: t('pages.governanceCompliance.createTaskTitle'),
        message: t('pages.governanceCompliance.createTaskMessage', { reference: finding?.reference || button.dataset.id || '' }),
        confirmLabel: t('pages.governanceCompliance.createTaskAction'),
        variant: 'primary',
      });
      if (!confirmed) return;
      try {
        const created = await dataSource.createGovernanceFindingTask(button.dataset.id || '', {});
        toast(t('pages.governanceCompliance.taskCreatedToast', { id: created?.task?.id || '' }), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'accept-finding') {
      const finding = (data.findings?.items || []).find((f) => f.id === button.dataset.id);
      if (!finding) return;
      try {
        const updated = await openFormModal({
          title: t('pages.governanceCompliance.acceptFindingTitle', { ref: finding.reference || '' }),
          formName: 'governance_finding_acceptance',
          values: { status: finding.status || 'open', residualScore: finding.residualScore ?? '', note: '' },
          submitLabel: t('pages.governanceCompliance.acceptFindingAction'),
          onSubmit: (values) => dataSource.updateGovernanceFinding(finding.id, {
            status: values.status,
            residualScore: values.residualScore === '' || values.residualScore === null ? '' : Number(values.residualScore),
            note: values.note || '',
          }),
        });
        if (updated) {
          toast(t('pages.governanceCompliance.acceptFindingToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'edit-finding') {
      const finding = (data.findings?.items || []).find((f) => f.id === button.dataset.id);
      if (!finding) return;
      try {
        const updated = await openFormModal({
          title: t('pages.governanceCompliance.editFindingTitle', { ref: finding.reference || '' }),
          formName: 'governance_finding_update',
          values: {
            status: finding.status || 'open', severity: finding.severity || 'medium', treatment: finding.treatment || 'mitigate',
            ownerId: finding.ownerId || '', dueDate: finding.dueDate || '', residualScore: finding.residualScore ?? '',
          },
          submitLabel: t('pages.governanceCompliance.saveFindingAction'),
          onSubmit: (values) => dataSource.updateGovernanceFinding(finding.id, {
            status: values.status,
            severity: values.severity,
            treatment: values.treatment,
            ownerId: values.ownerId || '',
            dueDate: values.dueDate || '',
            residualScore: values.residualScore === '' || values.residualScore === null ? '' : Number(values.residualScore),
          }),
        });
        if (updated) {
          toast(t('pages.governanceCompliance.findingUpdatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'open-assessment') {
      await openGovernanceAssessmentModal(button.dataset.id || '', reload);
    } else if (action === 'new-template') {
      openTemplateAuthorModal({
        title: t('pages.governanceCompliance.newTemplateAction'),
        submitLabel: t('pages.governanceCompliance.createTemplateAction'),
        initial: {},
        onSubmit: async (payload) => {
          const created = await dataSource.createGovernanceComplianceTemplate(payload);
          if (created) {
            toast(t('pages.governanceCompliance.templateCreatedToast'), { type: 'success' });
            await reload();
          }
          return created;
        },
      });
    } else if (action === 'new-template-version') {
      const template = (Array.isArray(data.templates) ? data.templates : []).find((row) => String(row.id || '') === String(button.dataset.id || ''));
      if (!template) return;
      openTemplateAuthorModal({
        title: t('pages.governanceCompliance.newTemplateVersionTitle', { title: template.title || template.id || '' }),
        submitLabel: t('pages.governanceCompliance.saveTemplateAction'),
        initial: template,
        onSubmit: async (payload) => {
          const updated = await dataSource.createGovernanceComplianceTemplateVersion(button.dataset.id || '', payload);
          if (updated) {
            toast(t('pages.governanceCompliance.templateVersionCreatedToast'), { type: 'success' });
            await reload();
          }
          return updated;
        },
      });
    } else if (action === 'acknowledge-obligation') {
      const obligation = (Array.isArray(data.obligations) ? data.obligations : []).find((o) => o.id === button.dataset.id);
      if (!obligation) return;
      try {
        const acknowledged = await openFormModal({
          title: t('pages.governanceCompliance.acknowledgeObligationTitle', { title: obligation.title || '' }),
          formName: 'governance_obligation_evidence',
          values: { evidenceStatus: obligation.evidenceStatus || 'pending', evidenceNotes: obligation.evidenceNotes || '' },
          submitLabel: t('pages.governanceCompliance.saveEvidenceAction'),
          onSubmit: (values) => dataSource.acknowledgeGovernanceObligation(obligation.id, {
            evidenceStatus: values.evidenceStatus || 'pending', evidenceNotes: values.evidenceNotes || '',
          }),
        });
        if (acknowledged) {
          toast(t('pages.governanceCompliance.obligationEvidenceSavedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'new-obligation') {
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.newObligationAction'),
          formName: 'governance_obligation',
          values: { frameworkId: 'gdpr', recurrence: 'annual', active: true, serviceIds: [], notificationClocks: [] },
          submitLabel: t('pages.governanceCompliance.saveObligationAction'),
          onSubmit: (values) => dataSource.createGovernanceObligation(obligationFormPayload(values)),
        });
        if (created) {
          toast(t('pages.governanceCompliance.obligationCreatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'edit-obligation') {
      const obligation = (Array.isArray(data.obligations) ? data.obligations : []).find((o) => o.id === button.dataset.id);
      if (!obligation) return;
      try {
        const updated = await openFormModal({
          title: t('pages.governanceCompliance.editObligationTitle', { title: obligation.title || '' }),
          formName: 'governance_obligation',
          values: {
            title: obligation.title || '', frameworkId: obligation.frameworkId || '', reference: obligation.reference || '',
            regulator: obligation.regulator || '', recurrence: obligation.recurrence || 'annual',
            evidenceOwnerId: obligation.evidenceOwnerId || '', description: obligation.description || '',
            evidence: obligation.evidence || '', serviceIds: Array.isArray(obligation.serviceIds) ? obligation.serviceIds : [],
            notificationClocks: Array.isArray(obligation.notificationClocks) ? obligation.notificationClocks : [],
            active: obligation.active !== false,
          },
          submitLabel: t('pages.governanceCompliance.saveObligationAction'),
          onSubmit: (values) => dataSource.updateGovernanceObligation(obligation.id, obligationFormPayload(values)),
        });
        if (updated) {
          toast(t('pages.governanceCompliance.obligationUpdatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'delete-obligation') {
      const obligation = (Array.isArray(data.obligations) ? data.obligations : []).find((o) => o.id === button.dataset.id);
      if (!obligation) return;
      const isBuiltIn = Boolean(obligation.builtIn);
      const confirmed = await confirmDialog({
        title: t(isBuiltIn ? 'pages.governanceCompliance.resetObligationTitle' : 'pages.governanceCompliance.deleteObligationTitle'),
        message: t(isBuiltIn ? 'pages.governanceCompliance.resetObligationMessage' : 'pages.governanceCompliance.deleteObligationMessage', { title: obligation.title || '' }),
        confirmLabel: t(isBuiltIn ? 'pages.governanceCompliance.resetObligationAction' : 'pages.governanceCompliance.deleteObligationAction'),
        variant: 'danger',
      });
      if (!confirmed) return;
      try {
        await dataSource.deleteGovernanceObligation(obligation.id);
        toast(t(isBuiltIn ? 'pages.governanceCompliance.obligationResetToast' : 'pages.governanceCompliance.obligationDeletedToast'), { type: 'success' });
        await reload();
      } catch (error) {
        toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'settings') {
      const current = data.settings?.enabledOptionalFrameworks || [];
      try {
        const updated = await openFormModal({
          title: t('pages.governanceCompliance.settingsAction'),
          formName: 'governance_settings',
          values: { enabledOptionalFrameworks: current },
          submitLabel: t('pages.governanceCompliance.saveSettingsAction'),
          onSubmit: (values) => dataSource.updateGovernanceComplianceSettings({ enabledOptionalFrameworks: Array.isArray(values.enabledOptionalFrameworks) ? values.enabledOptionalFrameworks : [] }),
        });
        if (updated) {
          toast(t('pages.governanceCompliance.settingsSavedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' }); }
    } else if (action === 'apply-schedule-preset') {
      const defaultPreset = schedulePresets[0] || { id: 'service_owner_yearly', interval: 'yearly' };
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.applyPresetTitle'),
          formName: 'governance_schedule_preset',
          values: { presetId: defaultPreset.id, subjectType: 'service', interval: defaultPreset.interval || 'yearly' },
          submitLabel: t('pages.governanceCompliance.applyPresetAction'),
          onSubmit: (values) => dataSource.applyGovernanceSchedulePreset(values.presetId || defaultPreset.id, {
            subjectType: values.subjectType || 'service',
            subjectId: values.subjectId || '',
            subjectName: values.subjectName || '',
            assignedUserId: values.assignedUserId || '',
            nextDueAt: values.nextDueAt || '',
            interval: values.interval || defaultPreset.interval || 'yearly',
            intervalDays: values.interval === 'custom' && values.intervalDays ? Number(values.intervalDays) : undefined,
          }),
        });
        if (created) {
          toast(t('pages.governanceCompliance.presetAppliedToast', { created: String(created.created?.length || 0), skipped: String(created.skipped?.length || 0) }), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'new-schedule') {
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.newScheduleAction'),
          formName: 'governance_schedule_create',
          values: { subjectType: 'service', interval: 'yearly' },
          submitLabel: t('pages.governanceCompliance.createScheduleAction'),
          onRenderer: (renderer, controller) => {
            const select = controller.el.querySelector('select[name="templateId"]');
            if (!select) return;
            const syncTemplateInterval = () => {
              const templateId = String(select.value || renderer.values?.templateId || '');
              const tpl = (Array.isArray(data.templates) ? data.templates : []).find((row) => String(row.id || '') === templateId);
              if (!tpl) return;
              const months = Math.max(1, Number(tpl.defaultIntervalMonths || 12));
              let interval = 'yearly';
              let days = '';
              if (months === 1) interval = 'monthly';
              else if (months === 3) interval = 'quarterly';
              else if (months === 12) interval = 'yearly';
              else { interval = 'custom'; days = String(Math.min(3650, months * 30)); }
              renderer.setValues({ interval, intervalDays: days });
            };
            select.addEventListener('change', syncTemplateInterval);
            syncTemplateInterval();
          },
          onSubmit: (values) => dataSource.createGovernanceSchedule({
            templateId: values.templateId || '',
            subjectType: values.subjectType || 'tenant',
            subjectId: values.subjectId || '',
            subjectName: values.subjectName || '',
            interval: values.interval || 'yearly',
            intervalDays: values.interval === 'custom' && values.intervalDays ? Number(values.intervalDays) : undefined,
            nextDueAt: values.nextDueAt || '',
            assignedUserId: values.assignedUserId || '',
            title: values.title || '',
          }),
        });
        if (created) {
          toast(t('pages.governanceCompliance.scheduleCreatedToast'), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'toggle-schedule') {
      const active = button.dataset.active === '1';
      try {
        await dataSource.updateGovernanceSchedule(button.dataset.id || '', { active: !active });
        toast(t(active ? 'pages.governanceCompliance.schedulePausedToast' : 'pages.governanceCompliance.scheduleResumedToast'), { type: 'success' });
        await reload();
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' }); }
    } else if (action === 'run-schedules') {
      busy = true;
      render();
      try {
        runResult = await dataSource.runGovernanceSchedules();
        toast(t('pages.governanceCompliance.schedulesRunToast', { count: String(runResult.createdCount || 0) }), { type: 'success' });
      } catch (error) {
        toast(error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      } finally {
        busy = false;
        try { await reload(); } catch { render(); }
      }
    }
  });

  render();
}
