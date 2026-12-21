/**
 * Visual editor for service-catalogue request form fields.
 *
 * Produces the same JSON schema that ServiceCatalogService validates and
 * FormRenderer renders. The editor owns a working copy of fields, validates
 * names/options client-side, and hands the ordered field list back to the
 * caller (the catalogue item modal writes it into its JSON field).
 */
import { escapeHtml } from '../core/dom.js';
import { store } from '../core/store.js';
import { openModal } from './modal.js';
import { renderEmptyState, renderChip } from './components.js';
import { renderDecoration } from './decoration.js';
import { FormRenderer } from './form-renderer.js';
import { localizedText } from './i18n-text.js';
import { SUPPORTED_LOCALES, t } from '../i18n/messages.js';

export const REQUEST_FIELD_TYPES = [
  'text', 'textarea', 'email', 'tel', 'number', 'select', 'checkbox',
  'checkbox-group', 'date', 'datetime-local', 'url', 'hidden',
  'ci-select', 'ci-multiselect',
];

const CI_TYPES = new Set(['ci-select', 'ci-multiselect']);
const FIELD_ARRAY_DEFAULTS = new Set(['checkbox-group', 'ci-multiselect']);
const OPTION_TYPES = new Set(['select', 'checkbox-group']);

const LOCALE_IDS = SUPPORTED_LOCALES.map((entry) => entry.id);

const WIDTHS = [
  [12, 'catalogue.fields.width.full'],
  [9, 'catalogue.fields.width.threeQuarters'],
  [8, 'catalogue.fields.width.twoThirds'],
  [6, 'catalogue.fields.width.half'],
  [4, 'catalogue.fields.width.third'],
  [3, 'catalogue.fields.width.quarter'],
];

function typeLabel(type) {
  return t(`catalogue.fields.type.${type}`);
}

function clone(value) {
  try { return JSON.parse(JSON.stringify(value)); } catch (error) { return value; }
}

function storedTextBlock(value) {
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    const block = {};
    for (const locale of LOCALE_IDS) {
      if (typeof value[locale] === 'string') block[locale] = value[locale];
    }
    if (typeof block.en !== 'string') {
      const fallback = LOCALE_IDS.map((locale) => block[locale]).find((text) => typeof text === 'string' && text !== '');
      if (typeof fallback === 'string') block.en = fallback;
    }
    return block;
  }
  if (value === null || value === undefined) return {};
  return { en: String(value) };
}

function textBlockValue(value, locale = 'en') {
  const block = storedTextBlock(value);
  if (typeof block[locale] === 'string' && block[locale] !== '') return block[locale];
  return typeof block.en === 'string' ? block.en : '';
}

function completeTextBlock(value) {
  const block = storedTextBlock(value);
  const en = typeof block.en === 'string' ? block.en.trim() : '';
  if (en === '') return null;
  const out = { en };
  for (const locale of LOCALE_IDS) {
    if (locale === 'en') continue;
    const translated = typeof block[locale] === 'string' ? block[locale].trim() : '';
    out[locale] = translated !== '' ? translated : en;
  }
  return out;
}

function applyTextInput(value, input, locale) {
  const block = storedTextBlock(value);
  const shown = typeof block[locale] === 'string' && block[locale] !== '' ? block[locale] : (block.en ?? '');
  if (locale === 'en') {
    block.en = input;
  } else if (input !== shown || Object.prototype.hasOwnProperty.call(block, locale)) {
    block[locale] = input;
  }
  return block;
}

function fieldLabelText(field) {
  const label = field?.label;
  const hasLocalized = label && typeof label === 'object' && !Array.isArray(label) && typeof label.en === 'string';
  const text = hasLocalized ? localizedText(label, '') : (label === null || label === undefined ? '' : String(label));
  if (text.trim() !== '') return text;
  return String(field?.name || '') || t('catalogue.fields.unnamed');
}

export function normaliseRequestField(field = {}) {
  const source = clone(field && typeof field === 'object' ? field : {});
  const type = REQUEST_FIELD_TYPES.includes(String(source.type || '').toLowerCase())
    ? String(source.type).toLowerCase()
    : 'text';
  const clean = { ...source, name: String(source.name || ''), label: storedTextBlock(source.label), type };
  clean.required = Boolean(source.required);
  clean.col = Math.max(1, Math.min(12, Number(source.col) || 12));
  if (source.options !== undefined) clean.options = normaliseOptions(source.options);
  for (const key of ['placeholder', 'help', 'emptyOption']) {
    if (Object.prototype.hasOwnProperty.call(source, key)) clean[key] = storedTextBlock(source[key]);
  }
  return clean;
}

export function normaliseRequestFields(fields) {
  return (Array.isArray(fields) ? fields : []).map(normaliseRequestField);
}

function slugFieldName(label, existingNames, currentName = '') {
  let base = String(label || '')
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .replace(/_+/g, '_');
  if (!base) base = 'field';
  if (!/^[a-z]/.test(base)) base = `field_${base}`;
  base = base.slice(0, 56);
  let candidate = base;
  let index = 2;
  while (existingNames.has(candidate) && candidate !== currentName) {
    candidate = `${base}_${index++}`;
  }
  return candidate;
}

function getAssetTypes() {
  const types = Array.isArray(store.state.meta?.assetTypes) ? store.state.meta.assetTypes : [];
  return types.filter((type) => type && type.id).map((type) => ({
    id: String(type.id),
    label: String(type.label || type.name || type.id),
  }));
}

function normaliseOptions(options, keepEmpty = false) {
  if (!Array.isArray(options)) return [];
  return options.map((option) => {
    if (option && typeof option === 'object') {
      return {
        value: String(option.value ?? option.id ?? ''),
        label: storedTextBlock(option.label ?? option.name ?? option.value ?? option.id ?? ''),
      };
    }
    const text = String(option ?? '');
    return { value: text, label: storedTextBlock(text) };
  }).filter((option) => keepEmpty || option.value !== '' || textBlockValue(option.label, 'en') !== '');
}

function cleanFieldForType(field) {
  const type = field.type;
  const clean = {
    name: String(field.name || '').trim(),
    label: completeTextBlock(field.label) || { en: '' },
    type,
    required: Boolean(field.required),
    col: Math.max(1, Math.min(12, Number(field.col) || 12)),
  };
  const copyString = (key) => {
    if (field[key] !== undefined && field[key] !== null && String(field[key]).trim() !== '') clean[key] = String(field[key]).trim();
  };
  const copyText = (key) => {
    const block = completeTextBlock(field[key]);
    if (block) clean[key] = block;
  };
  if (!['checkbox', 'checkbox-group', 'ci-multiselect'].includes(type)) {
    copyString('default');
    if (type === 'number' && clean.default !== undefined) {
      const numeric = Number(clean.default);
      if (Number.isFinite(numeric)) clean.default = numeric;
    }
  } else if (type === 'checkbox') {
    clean.default = Boolean(field.default);
  } else if (FIELD_ARRAY_DEFAULTS.has(type)) {
    // Arrays are intentionally omitted; request defaults for multi-selects stay empty.
  }
  if (['text', 'textarea', 'email', 'tel', 'url', 'number', 'date', 'datetime-local', 'select', 'ci-select'].includes(type)) {
    copyText('placeholder');
  }
  copyText('help');
  if (type === 'textarea') {
    const rows = Number(field.rows);
    if (Number.isFinite(rows) && rows > 0) clean.rows = Math.trunc(rows);
  }
  if (type === 'number') {
    if (field.min !== undefined && field.min !== null && String(field.min).trim() !== '') {
      const value = Number(field.min);
      if (Number.isFinite(value)) clean.min = value;
    }
    if (field.max !== undefined && field.max !== null && String(field.max).trim() !== '') {
      const value = Number(field.max);
      if (Number.isFinite(value)) clean.max = value;
    }
  }
  if (['text', 'textarea', 'email', 'tel', 'url', 'password'].includes(type)) {
    for (const key of ['minLength', 'maxLength']) {
      if (field[key] !== undefined && field[key] !== null && String(field[key]).trim() !== '') {
        const value = Number(field[key]);
        if (Number.isFinite(value) && value >= 0) clean[key] = Math.trunc(value);
      }
    }
  }
  if (OPTION_TYPES.has(type)) {
    clean.options = normaliseOptions(field.options).map((option) => {
      const value = option.value.trim();
      return {
        value,
        label: completeTextBlock(option.label) || completeTextBlock(value) || { en: value },
      };
    });
  }
  if (type === 'select' || type === 'ci-select') copyText('emptyOption');
  if (CI_TYPES.has(type)) {
    const selected = Array.isArray(field.ciTypes) ? field.ciTypes.map((value) => String(value).toLowerCase()) : [];
    if (selected.length) clean.ciTypes = [...new Set(selected)];
  }
  return clean;
}


export function requestFieldsSummaryHtml(fields) {
  const list = Array.isArray(fields) ? fields : [];
  if (!list.length) return `<div class="small text-body-secondary">${escapeHtml(t('catalogue.fields.summaryEmpty'))}</div>`;
  return `<div class="d-flex flex-wrap gap-2">${list.map((field) => `<span class="tt-chip tt-chip-wrap" title="${escapeHtml(field.name || '')}"><i class="bi bi-input-cursor-text me-1" aria-hidden="true"></i>${escapeHtml(fieldLabelText(field))}${field.required ? ' *' : ''} <span class="text-body-secondary">(${escapeHtml(typeLabel(field.type || 'text'))})</span></span>`).join('')}</div>`;
}

function fieldSummaryHtml(field) {
  const required = field.required ? renderDecoration({ kind: 'badge', label: t('catalogue.fields.requiredBadge'), tone: 'warning', icon: 'bi-asterisk' }) : '';
  const optionCount = OPTION_TYPES.has(field.type) ? ` · ${normaliseOptions(field.options).length} ${t('catalogue.fields.optionsCount')}` : '';
  const ci = CI_TYPES.has(field.type) && Array.isArray(field.ciTypes) && field.ciTypes.length ? ` · ${field.ciTypes.join(', ')}` : '';
  return `${renderDecoration({ kind: 'chip', label: typeLabel(field.type), icon: 'bi-input-cursor-text' })}
    ${required}
    <span class="tt-cell-sub">${escapeHtml(field.name || t('catalogue.fields.unnamed'))} · ${escapeHtml(t('catalogue.fields.widthValue', { width: field.col || 12 }))}${escapeHtml(optionCount + ci)}</span>`;
}

export function openRequestFieldsEditor({
  fields = [],
  title = '',
  onSave = null,
} = {}) {
  let working = normaliseRequestFields(fields);
  let editingIndex = null;
  let draft = null;
  let editorLocale = 'en';
  let previewRenderer = null;
  const modal = openModal({
    title: title || t('catalogue.fields.title'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `<div class="tt-request-fields-editor" data-rfe-root>
      <p class="small text-body-secondary mb-3">${escapeHtml(t('catalogue.fields.intro'))}</p>
      <div class="alert alert-danger small d-none" data-rfe-error role="alert"></div>
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="small text-body-secondary" data-rfe-count></div>
        <button type="button" class="btn btn-primary btn-sm" data-rfe-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.addField'))}</button>
      </div>
      <div class="row g-3">
        <div class="col-lg-6">
          <div class="border rounded p-2" data-rfe-list></div>
        </div>
        <div class="col-lg-6">
          <div class="border rounded p-2 mb-3 d-none" data-rfe-editor></div>
          <div class="border rounded p-3">
            <div class="small fw-semibold text-uppercase text-body-secondary mb-2">${escapeHtml(t('catalogue.fields.preview'))}</div>
            <div data-rfe-preview></div>
          </div>
        </div>
      </div>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-rfe-save><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.save'))}</button>`,
  });
  const root = modal.el.querySelector('[data-rfe-root]');
  const errorEl = modal.el.querySelector('[data-rfe-error]');
  const listEl = modal.el.querySelector('[data-rfe-list]');
  const editorEl = modal.el.querySelector('[data-rfe-editor]');
  const previewEl = modal.el.querySelector('[data-rfe-preview]');
  const countEl = modal.el.querySelector('[data-rfe-count]');
  const saveBtn = modal.el.querySelector('[data-rfe-save]');
  let saving = false;

  function showError(message) {
    if (!message) {
      errorEl.textContent = '';
      errorEl.classList.add('d-none');
      return;
    }
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  }

  function renderList() {
    countEl.textContent = working.length
      ? t('catalogue.fields.count', { count: working.length })
      : t('catalogue.fields.emptyCount');
    if (!working.length) {
      listEl.innerHTML = renderEmptyState({
        icon: 'bi-ui-checks-grid',
        title: t('catalogue.fields.emptyTitle'),
        message: t('catalogue.fields.emptyMessage'),
      });
      return;
    }
    listEl.innerHTML = `<div class="tt-request-field-list">${working.map((field, index) => `<article class="tt-request-field-item" data-rfe-item="${index}">
      <div class="min-w-0 flex-grow-1">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="fw-semibold">${escapeHtml(fieldLabelText(field))}</span>
          <span class="tt-chip">${escapeHtml(typeLabel(field.type))}</span>
          ${field.required ? renderDecoration({ kind: 'badge', label: t('catalogue.fields.requiredBadge'), tone: 'warning' }) : ''}
        </div>
        <div class="small text-body-secondary mt-1">${fieldSummaryHtml(field)}</div>
      </div>
      <div class="d-flex flex-wrap gap-1">
        <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-rfe-move="-1" data-rfe-index="${index}" aria-label="${escapeHtml(t('catalogue.fields.moveUp'))}" title="${escapeHtml(t('catalogue.fields.moveUp'))}"${index === 0 ? ' disabled' : ''}><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-rfe-move="1" data-rfe-index="${index}" aria-label="${escapeHtml(t('catalogue.fields.moveDown'))}" title="${escapeHtml(t('catalogue.fields.moveDown'))}"${index === working.length - 1 ? ' disabled' : ''}><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-rfe-edit="${index}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.edit'))}</button>
        <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-rfe-duplicate="${index}" aria-label="${escapeHtml(t('catalogue.fields.duplicate'))}" title="${escapeHtml(t('catalogue.fields.duplicate'))}"><i class="bi bi-copy" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-rfe-delete="${index}" aria-label="${escapeHtml(t('catalogue.fields.delete'))}" title="${escapeHtml(t('catalogue.fields.delete'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
      </div>
    </article>`).join('')}</div>`;
  }

  function renderPreview() {
    if (previewRenderer) previewRenderer = null;
    previewEl.innerHTML = '';
    if (!working.length) {
      previewEl.innerHTML = renderEmptyState({
        icon: 'bi-eye',
        title: t('catalogue.fields.previewEmptyTitle'),
        message: t('catalogue.fields.previewEmptyMessage'),
      });
      return;
    }
    const meta = store.state.meta || {};
    try {
      previewRenderer = new FormRenderer({
        form: { id: 'rfe-preview', fields: clone(working), submitLabel: t('catalogue.fields.previewSubmit') },
        meta,
        permissions: store.state.permissions || [],
        values: {},
        formId: `rfe-preview-${Date.now()}`,
        showSubmit: false,
        onSubmit: async () => {},
      });
      previewRenderer.mount(previewEl);
    } catch (error) {
      previewEl.innerHTML = `<div class="small text-danger">${escapeHtml(t('catalogue.fields.previewError'))}</div>`;
    }
  }

  function renderAll() {
    renderList();
    renderPreview();
  }

  function optionRowsHtml(options, locale = editorLocale) {
    const rows = normaliseOptions(options, true);
    const list = rows.length ? rows : [{ value: '', label: {} }];
    return list.map((option) => `<div class="input-group input-group-sm mb-2" data-rfe-option-row>
      <input class="form-control" data-rfe-option-value placeholder="${escapeHtml(t('catalogue.fields.optionValue'))}" aria-label="${escapeHtml(t('catalogue.fields.optionValue'))}" value="${escapeHtml(option.value)}">
      <input class="form-control" data-rfe-option-label placeholder="${escapeHtml(t('catalogue.fields.optionLabel'))}" aria-label="${escapeHtml(t('catalogue.fields.optionLabel'))}" value="${escapeHtml(textBlockValue(option.label, locale))}">
      <button type="button" class="btn btn-outline-danger" data-rfe-option-remove aria-label="${escapeHtml(t('catalogue.fields.removeOption'))}" title="${escapeHtml(t('catalogue.fields.removeOption'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`).join('');
  }

  function editorHtml(field) {
    const type = field.type || 'text';
    const locale = editorLocale;
    const labelValue = textBlockValue(field.label, locale);
    const placeholderValue = textBlockValue(field.placeholder, locale);
    const helpValue = textBlockValue(field.help, locale);
    const emptyOptionValue = textBlockValue(field.emptyOption, locale);
    const localeButtons = SUPPORTED_LOCALES.map(({ id, label }) => `<button type="button" class="btn btn-outline-secondary${id === locale ? ' active' : ''}" data-rfe-locale="${escapeHtml(id)}" aria-pressed="${id === locale ? 'true' : 'false'}" title="${escapeHtml(label)}">${escapeHtml(id.toUpperCase())}</button>`).join('');
    const options = WIDTHS.map(([width, key]) => `<option value="${width}"${Number(field.col) === width ? ' selected' : ''}>${escapeHtml(t(key))}</option>`).join('');
    const types = REQUEST_FIELD_TYPES.map((value) => `<option value="${value}"${value === type ? ' selected' : ''}>${escapeHtml(typeLabel(value))}</option>`).join('');
    const assetTypes = getAssetTypes();
    const selectedCi = new Set(Array.isArray(field.ciTypes) ? field.ciTypes.map((value) => String(value).toLowerCase()) : []);
    const ciHtml = assetTypes.length
      ? `<div class="form-text mb-1">${escapeHtml(t('catalogue.fields.ciTypesHelp'))}</div><div class="d-flex flex-wrap gap-3">${assetTypes.map((assetType) => `<label class="form-check small mb-0"><input class="form-check-input me-1" type="checkbox" data-rfe-ci-type value="${escapeHtml(assetType.id)}"${selectedCi.has(assetType.id.toLowerCase()) ? ' checked' : ''}>${escapeHtml(assetType.label)}</label>`).join('')}</div>`
      : `<div class="form-text">${escapeHtml(t('catalogue.fields.ciTypesUnavailable'))}</div>`;
    return `<div class="d-flex align-items-center justify-content-between gap-2 mb-2">
        <h3 class="h6 fw-bold mb-0" data-rfe-editor-title>${escapeHtml(editingIndex === null ? t('catalogue.fields.newField') : t('catalogue.fields.editField'))}</h3>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-rfe-cancel-edit>${escapeHtml(t('catalogue.fields.cancelEdit'))}</button>
      </div>
      <div class="row g-2">
        <div class="col-md-7"><label class="form-label small" for="rfe-label">${escapeHtml(t('catalogue.fields.fieldLabel'))}</label><input class="form-control form-control-sm" id="rfe-label" data-rfe-label value="${escapeHtml(labelValue)}" maxlength="160"></div>
        <div class="col-md-5"><label class="form-label small" for="rfe-name">${escapeHtml(t('catalogue.fields.fieldName'))}</label><input class="form-control form-control-sm tt-mono" id="rfe-name" data-rfe-name value="${escapeHtml(field.name || '')}" maxlength="64" pattern="[A-Za-z][A-Za-z0-9_]*"></div>
        <div class="col-md-6"><label class="form-label small" for="rfe-type">${escapeHtml(t('catalogue.fields.fieldType'))}</label><select class="form-select form-select-sm" id="rfe-type" data-rfe-type>${types}</select></div>
        <div class="col-md-6"><label class="form-label small" for="rfe-col">${escapeHtml(t('catalogue.fields.fieldWidth'))}</label><select class="form-select form-select-sm" id="rfe-col" data-rfe-col>${options}</select></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="rfe-required" data-rfe-required${field.required ? ' checked' : ''}><label class="form-check-label small" for="rfe-required">${escapeHtml(t('catalogue.fields.required'))}</label></div></div>
        <div class="col-12" data-rfe-default-wrap><label class="form-label small" for="rfe-default">${escapeHtml(t('catalogue.fields.defaultValue'))}</label><input class="form-control form-control-sm" id="rfe-default" data-rfe-default value="${escapeHtml(field.default === undefined || field.default === null ? '' : String(field.default))}"></div>
        <div class="col-12" data-rfe-checkbox-default-wrap><div class="form-check"><input class="form-check-input" type="checkbox" id="rfe-checkbox-default" data-rfe-checkbox-default${field.default === true ? ' checked' : ''}><label class="form-check-label small" for="rfe-checkbox-default">${escapeHtml(t('catalogue.fields.defaultChecked'))}</label></div></div>
        <div class="col-md-6" data-rfe-for="text,textarea,email,tel,url,number,date,datetime-local,select,ci-select"><label class="form-label small" for="rfe-placeholder">${escapeHtml(t('catalogue.fields.placeholder'))}</label><input class="form-control form-control-sm" id="rfe-placeholder" data-rfe-placeholder value="${escapeHtml(placeholderValue)}" maxlength="200"></div>
        <div class="col-md-6" data-rfe-for="text,textarea,email,tel,url,select,ci-select,checkbox,checkbox-group,number,date,datetime-local"><label class="form-label small" for="rfe-help">${escapeHtml(t('catalogue.fields.help'))}</label><input class="form-control form-control-sm" id="rfe-help" data-rfe-help value="${escapeHtml(helpValue)}" maxlength="500"></div>
        <div class="col-md-4" data-rfe-for="textarea"><label class="form-label small" for="rfe-rows">${escapeHtml(t('catalogue.fields.rows'))}</label><input class="form-control form-control-sm" id="rfe-rows" type="number" min="1" max="20" data-rfe-rows value="${escapeHtml(field.rows === undefined ? '' : String(field.rows))}"></div>
        <div class="col-md-4" data-rfe-for="number"><label class="form-label small" for="rfe-min">${escapeHtml(t('catalogue.fields.min'))}</label><input class="form-control form-control-sm" id="rfe-min" type="number" step="any" data-rfe-min value="${escapeHtml(field.min === undefined ? '' : String(field.min))}"></div>
        <div class="col-md-4" data-rfe-for="number"><label class="form-label small" for="rfe-max">${escapeHtml(t('catalogue.fields.max'))}</label><input class="form-control form-control-sm" id="rfe-max" type="number" step="any" data-rfe-max value="${escapeHtml(field.max === undefined ? '' : String(field.max))}"></div>
        <div class="col-md-4" data-rfe-for="text,textarea,email,tel,url"><label class="form-label small" for="rfe-min-length">${escapeHtml(t('catalogue.fields.minLength'))}</label><input class="form-control form-control-sm" id="rfe-min-length" type="number" min="0" data-rfe-min-length value="${escapeHtml(field.minLength === undefined ? '' : String(field.minLength))}"></div>
        <div class="col-md-4" data-rfe-for="text,textarea,email,tel,url"><label class="form-label small" for="rfe-max-length">${escapeHtml(t('catalogue.fields.maxLength'))}</label><input class="form-control form-control-sm" id="rfe-max-length" type="number" min="0" data-rfe-max-length value="${escapeHtml(field.maxLength === undefined ? '' : String(field.maxLength))}"></div>
        <div class="col-md-4" data-rfe-for="select,ci-select"><label class="form-label small" for="rfe-empty-option">${escapeHtml(t('catalogue.fields.emptyOption'))}</label><input class="form-control form-control-sm" id="rfe-empty-option" data-rfe-empty-option value="${escapeHtml(emptyOptionValue)}" maxlength="120"></div>
        <div class="col-12" data-rfe-for="select,checkbox-group">
          <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
            <span class="form-label small mb-0">${escapeHtml(t('catalogue.fields.options'))}</span>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-rfe-option-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.addOption'))}</button>
          </div>
          <div data-rfe-options>${optionRowsHtml(field.options, locale)}</div>
          <div class="form-text">${escapeHtml(t('catalogue.fields.optionsHelp'))}</div>
        </div>
        <div class="col-12" data-rfe-for="ci-select,ci-multiselect">
          <span class="form-label small d-block">${escapeHtml(t('catalogue.fields.ciTypes'))}</span>
          ${ciHtml}
        </div>
      </div>
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="small text-body-secondary">${escapeHtml(t('shell.language'))}</span>
          <div class="btn-group btn-group-sm" role="group" aria-label="${escapeHtml(t('shell.language'))}">${localeButtons}</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-rfe-cancel-edit>${escapeHtml(t('catalogue.fields.cancelEdit'))}</button>
          <button type="button" class="btn btn-sm btn-primary" data-rfe-save-field><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.saveField'))}</button>
        </div>
      </div>`;
  }

  function collectEditorField() {
    if (!draft) return null;
    const get = (selector) => editorEl.querySelector(selector);
    const current = clone(draft);
    const labelInput = get('[data-rfe-label]');
    if (labelInput) current.label = applyTextInput(current.label, labelInput.value, editorLocale);
    current.name = get('[data-rfe-name]')?.value ?? current.name;
    current.type = get('[data-rfe-type]')?.value || current.type;
    current.col = Number(get('[data-rfe-col]')?.value) || current.col;
    current.required = Boolean(get('[data-rfe-required]')?.checked);
    if (get('[data-rfe-default-wrap]') && !get('[data-rfe-default-wrap]').hidden) current.default = get('[data-rfe-default]')?.value ?? '';
    if (get('[data-rfe-checkbox-default-wrap]') && !get('[data-rfe-checkbox-default-wrap]').hidden) current.default = Boolean(get('[data-rfe-checkbox-default]')?.checked);
    for (const [key, selector] of [
      ['placeholder', '[data-rfe-placeholder]'], ['help', '[data-rfe-help]'], ['emptyOption', '[data-rfe-empty-option]'],
    ]) {
      const input = get(selector);
      if (input && !input.closest('[data-rfe-for]')?.hidden) current[key] = applyTextInput(current[key], input.value, editorLocale);
    }
    for (const [key, selector] of [
      ['rows', '[data-rfe-rows]'], ['min', '[data-rfe-min]'], ['max', '[data-rfe-max]'],
      ['minLength', '[data-rfe-min-length]'], ['maxLength', '[data-rfe-max-length]'],
    ]) {
      const input = get(selector);
      if (input && !input.closest('[data-rfe-for]')?.hidden) current[key] = input.value;
    }
    if (editorEl.querySelector('[data-rfe-options]')) {
      const existingOptions = normaliseOptions(current.options, true);
      current.options = Array.from(editorEl.querySelectorAll('[data-rfe-option-row]')).map((row, index) => {
        const existing = existingOptions[index] || { value: '', label: {} };
        const labelInput = row.querySelector('[data-rfe-option-label]');
        return {
          value: row.querySelector('[data-rfe-option-value]')?.value ?? '',
          label: labelInput ? applyTextInput(existing.label, labelInput.value, editorLocale) : existing.label,
        };
      });
    }
    current.ciTypes = Array.from(editorEl.querySelectorAll('[data-rfe-ci-type]:checked')).map((input) => input.value);
    return current;
  }

  function syncTypeVisibility() {
    const typeInput = editorEl.querySelector('[data-rfe-type]');
    const type = typeInput?.value || 'text';
    editorEl.querySelectorAll('[data-rfe-for]').forEach((block) => {
      const types = String(block.dataset.rfeFor || '').split(',');
      block.hidden = !types.includes(type);
    });
    const defaultWrap = editorEl.querySelector('[data-rfe-default-wrap]');
    const checkboxWrap = editorEl.querySelector('[data-rfe-checkbox-default-wrap]');
    const isCheckbox = type === 'checkbox';
    const multiDefault = FIELD_ARRAY_DEFAULTS.has(type);
    if (defaultWrap) defaultWrap.hidden = isCheckbox || multiDefault;
    if (checkboxWrap) checkboxWrap.hidden = !isCheckbox;
  }

  function bindEditorEvents() {
    const labelInput = editorEl.querySelector('[data-rfe-label]');
    const nameInput = editorEl.querySelector('[data-rfe-name]');
    const typeInput = editorEl.querySelector('[data-rfe-type]');
    if (labelInput && nameInput) {
      labelInput.addEventListener('input', () => {
        if (nameInput.dataset.rfeTouched === '1') return;
        const names = new Set(working.map((field, index) => (editingIndex !== null && index === editingIndex ? null : field.name)).filter(Boolean));
        const sourceLabel = editorLocale === 'en' ? labelInput.value : (draft?.label?.en || labelInput.value);
        nameInput.value = slugFieldName(sourceLabel, names, nameInput.value);
      });
      nameInput.addEventListener('input', () => { nameInput.dataset.rfeTouched = '1'; });
    }
    if (typeInput) {
      typeInput.addEventListener('change', () => {
        const current = collectEditorField();
        if (current) {
          draft = { ...current, type: typeInput.value };
          if (OPTION_TYPES.has(draft.type) && !Array.isArray(draft.options)) draft.options = [];
          if (CI_TYPES.has(draft.type) && !Array.isArray(draft.ciTypes)) draft.ciTypes = [];
          editorEl.innerHTML = editorHtml(draft);
          bindEditorEvents();
          syncTypeVisibility();
        }
      });
    }
  }

  function openEditor(index = null) {
    editingIndex = index;
    editorLocale = 'en';
    draft = index === null
      ? { name: '', label: '', type: 'text', required: false, col: 12, options: [] }
      : clone(working[index]);
    draft = normaliseRequestField(draft);
    editorEl.classList.remove('d-none');
    editorEl.innerHTML = editorHtml(draft);
    bindEditorEvents();
    syncTypeVisibility();
    editorEl.scrollIntoView?.({ block: 'nearest' });
    editorEl.querySelector('[data-rfe-label]')?.focus();
  }

  function closeEditor() {
    editingIndex = null;
    draft = null;
    editorEl.classList.add('d-none');
    editorEl.innerHTML = '';
  }

  function saveFieldFromEditor() {
    showError('');
    const candidate = collectEditorField();
    if (!candidate) return false;
    const labelBlock = completeTextBlock(candidate.label);
    candidate.label = labelBlock || { en: '' };
    candidate.name = String(candidate.name || '').trim();
    if (!labelBlock) {
      showError(t('catalogue.fields.errorLabelRequired'));
      editorEl.querySelector('[data-rfe-label]')?.focus();
      return false;
    }
    if (!/^[A-Za-z][A-Za-z0-9_]{0,63}$/.test(candidate.name)) {
      showError(t('catalogue.fields.errorNameInvalid'));
      editorEl.querySelector('[data-rfe-name]')?.focus();
      return false;
    }
    if (working.some((field, index) => index !== editingIndex && field.name === candidate.name)) {
      showError(t('catalogue.fields.errorNameDuplicate', { name: candidate.name }));
      editorEl.querySelector('[data-rfe-name]')?.focus();
      return false;
    }
    if (OPTION_TYPES.has(candidate.type)) {
      const cleaned = normaliseOptions(candidate.options).map((option) => {
        const labelText = textBlockValue(option.label, 'en');
        const value = option.value.trim() || slugFieldName(labelText, new Set()).replace(/_/g, '_');
        return {
          value,
          label: completeTextBlock(option.label) || completeTextBlock(value) || { en: value },
        };
      });
      const filled = cleaned.filter((option) => option.value !== '');
      if (!filled.length) {
        showError(t('catalogue.fields.errorOptionsRequired'));
        return false;
      }
      const seen = new Set();
      for (const option of filled) {
        if (seen.has(option.value)) {
          showError(t('catalogue.fields.errorOptionDuplicate', { value: option.value }));
          return false;
        }
        seen.add(option.value);
      }
      candidate.options = filled;
    }
    const clean = cleanFieldForType(candidate);
    if (editingIndex === null) working.push(clean);
    else working[editingIndex] = clean;
    closeEditor();
    renderAll();
    return true;
  }

  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-rfe-add]')) {
      showError('');
      openEditor(null);
      return;
    }
    const editBtn = event.target.closest('[data-rfe-edit]');
    if (editBtn) {
      showError('');
      openEditor(Number(editBtn.dataset.rfeEdit));
      return;
    }
    const delBtn = event.target.closest('[data-rfe-delete]');
    if (delBtn) {
      const index = Number(delBtn.dataset.rfeDelete);
      working.splice(index, 1);
      if (editingIndex === index) closeEditor();
      else if (editingIndex !== null && editingIndex > index) editingIndex -= 1;
      renderAll();
      return;
    }
    const dupBtn = event.target.closest('[data-rfe-duplicate]');
    if (dupBtn) {
      const index = Number(dupBtn.dataset.rfeDuplicate);
      const source = working[index];
      if (!source) return;
      const copy = clone(source);
      const names = new Set(working.map((field) => field.name));
      const base = source.name.replace(/_\d+$/, '') || 'field';
      let candidate = `${base}_copy`;
      let suffix = 2;
      while (names.has(candidate)) candidate = `${base}_copy_${suffix++}`;
      copy.name = candidate;
      const labelSuffix = ` (${t('catalogue.fields.copySuffix')})`;
      const sourceLabel = completeTextBlock(source.label) || { en: source.name || '' };
      copy.label = Object.fromEntries(LOCALE_IDS.map((locale) => [locale, `${sourceLabel[locale] || sourceLabel.en || ''}${labelSuffix}`]));
      working.splice(index + 1, 0, cleanFieldForType(copy));
      renderAll();
      return;
    }
    const moveBtn = event.target.closest('[data-rfe-move]');
    if (moveBtn) {
      const index = Number(moveBtn.dataset.rfeIndex);
      const target = index + Number(moveBtn.dataset.rfeMove);
      if (target < 0 || target >= working.length) return;
      [working[index], working[target]] = [working[target], working[index]];
      if (editingIndex === index) editingIndex = target;
      else if (editingIndex === target) editingIndex = index;
      renderAll();
      return;
    }
    const localeButton = event.target.closest('[data-rfe-locale]');
    if (localeButton && draft) {
      const nextLocale = String(localeButton.dataset.rfeLocale || '');
      if (!LOCALE_IDS.includes(nextLocale) || nextLocale === editorLocale) return;
      const current = collectEditorField();
      if (current) draft = current;
      editorLocale = nextLocale;
      editorEl.innerHTML = editorHtml(draft);
      bindEditorEvents();
      syncTypeVisibility();
      return;
    }
    if (event.target.closest('[data-rfe-cancel-edit]')) {
      closeEditor();
      return;
    }
    if (event.target.closest('[data-rfe-save-field]')) {
      saveFieldFromEditor();
      return;
    }
    if (event.target.closest('[data-rfe-option-add]')) {
      const host = editorEl.querySelector('[data-rfe-options]');
      if (host) {
        const current = collectEditorField();
        if (current) {
          draft = current;
          draft.options = normaliseOptions(draft.options, true);
          draft.options.push({ value: '', label: {} });
          host.innerHTML = optionRowsHtml(draft.options, editorLocale);
        }
      }
      return;
    }
    const removeOption = event.target.closest('[data-rfe-option-remove]');
    if (removeOption) {
      const row = removeOption.closest('[data-rfe-option-row]');
      const host = row?.parentElement;
      if (host) {
        const rows = Array.from(host.querySelectorAll('[data-rfe-option-row]'));
        const index = rows.indexOf(row);
        const current = collectEditorField();
        if (current && index >= 0) {
          draft = current;
          draft.options = normaliseOptions(draft.options, true);
          draft.options.splice(index, 1);
          host.innerHTML = optionRowsHtml(draft.options, editorLocale);
        }
      }
    }
  });

  root.addEventListener('input', (event) => {
    const optionValue = event.target.closest('[data-rfe-option-value]');
    if (optionValue) {
      const row = optionValue.closest('[data-rfe-option-row]');
      const labelInput = row?.querySelector('[data-rfe-option-label]');
      if (labelInput && labelInput.dataset.rfeTouched !== '1') {
        labelInput.value = optionValue.value;
      }
    }
    const optionLabel = event.target.closest('[data-rfe-option-label]');
    if (optionLabel) {
      optionLabel.dataset.rfeTouched = '1';
      const row = optionLabel.closest('[data-rfe-option-row]');
      const valueInput = row?.querySelector('[data-rfe-option-value]');
      if (valueInput && valueInput.value.trim() === '') {
        valueInput.value = slugFieldName(optionLabel.value, new Set()).slice(0, 64);
      }
    }
  });

  saveBtn.addEventListener('click', () => {
    if (saving) return;
    if (editingIndex !== null || draft) {
      if (!saveFieldFromEditor()) return;
    }
    showError('');
    saving = true;
    const exported = working.map((field) => cleanFieldForType(field));
    if (typeof onSave === 'function') onSave(exported);
    modal.hide();
  });

  renderAll();
  modal.show();
  return {
    modal,
    getFields: () => working.map((field) => cleanFieldForType(field)),
  };
}
