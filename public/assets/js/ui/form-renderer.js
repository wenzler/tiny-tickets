/**
 * Data-driven form renderer.
 *
 * Forms are described by JSON templates from /api/meta/forms/{name}:
 * field types, layout columns, validation hints, conditional visibility and
 * option sources all come from the template and the metadata bundle. No page
 * hard-codes the inputs for tickets, users, groups, routing rules or setup.
 */
import { ApiError } from '../core/http.js';
import { store } from '../core/store.js';
import { badge, escapeHtml, icon, toDateTimeLocalInput, dateTimeLocalInputToIso } from '../core/dom.js';
import { t, tOptional } from '../i18n/messages.js';
import { localizedText } from './i18n-text.js';
import { AutocompleteWidget, autocompleteHtml } from './autocomplete.js';
import { MultiSelectTableWidget } from './multi-select-table.js';

let formCounter = 0;
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const ADAPTIVE_AUTOCOMPLETE_THRESHOLD = 30;
const ADAPTIVE_MULTISELECT_THRESHOLD = 12;
const MULTI_VALUE_TYPES = ['checkbox-group', 'ci-multiselect', 'multiselect-table'];

function fieldLabel(field) {
  return localizedText(field.label, field.name || '');
}
function fieldHelp(field) {
  return localizedText(field.help, '');
}
function fieldPlaceholder(field) {
  return localizedText(field.placeholder, '');
}
function fieldEmptyOption(field) {
  return localizedText(field.emptyOption, '');
}
function hasEmptyOption(field) {
  return field.emptyOption !== undefined && field.emptyOption !== null;
}
function fieldAddLabel(field) {
  return localizedText(field.addLabel, t('ui.formRenderer.addRow'));
}
function fieldKeyPlaceholder(field) {
  return localizedText(field.keyPlaceholder, t('ui.formRenderer.fieldName'));
}
function fieldValuePlaceholder(field) {
  return localizedText(field.valuePlaceholder, t('ui.formRenderer.value'));
}
function fieldValueError(field) {
  return localizedText(field.valueError, t('ui.formRenderer.wholeNumber'));
}
function slugifyText(value) {
  return String(value ?? '')
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}
function normalizedTextValue(field, value, final = true) {
  let text = value === null || value === undefined ? '' : String(value);
  if (!field) return text;
  if (field.slug === true) return final ? slugifyText(text) : text.toLowerCase();
  if (field.uppercase === true) return text.toUpperCase();
  if (field.lowercase === true) return text.toLowerCase();
  return text;
}
function sectionTitle(section) {
  return localizedText(section.title, '');
}
function sectionDescription(section) {
  return localizedText(section.description, '');
}

export class FormRenderer {
  /**
   * @param {Object} options
   * @param {Object} options.form       form template JSON
   * @param {Object} [options.meta]     metadata bundle (defaults to store.state.meta)
   * @param {string[]} [options.permissions]
   * @param {Object} [options.values]   initial values
   * @param {Object} [options.context]  extra conditions, e.g. { isCreate: true, statusOptions: [...] }
   * @param {Function} options.onSubmit async (values, renderer) => any
   * @param {string} [options.section]  render only fields belonging to this section
   * @param {boolean} [options.showSubmit=true]
   * @param {string} [options.formId]
   */
  constructor(options = {}) {
    this.options = options;
    this.form = options.form || { fields: [] };
    this.uid = ++formCounter;
    this.meta = options.meta || store.state.meta || {};
    this.permissions = options.permissions || store.state.permissions || [];
    this.context = options.context || {};
    this.localDateTime = Boolean(options.localDateTime);
    this.onSubmit = options.onSubmit || (async () => {});
    this.formId = options.formId || `tt-form-${this.uid}`;
    this.submitLabel = options.submitLabel || localizedText(this.form.submitLabel, '') || t('actions.save');
    this.fields = this.selectFields();
    this.wrappers = {};
    this.autocompleteWidgets = new Map();
    this.multiSelectWidgets = new Map();
    this.listControlCounter = 0;
    this.pendingMultiSelectTables = [];
    this.values = {};
    this.requiredState = {};
    this.errors = {};
    this.busy = false;
    this.initValues();
    this.formEl = this.buildForm();
    this.bindEvents();
    this.applyConditions();
    this.updateComputed();
  }

  selectFields() {
    const all = Array.isArray(this.form.fields) ? this.form.fields : [];
    if (this.options.section) {
      return all.filter((field) => (field.section || '') === this.options.section);
    }
    return all;
  }

  initValues() {
    this.fields.forEach((field) => {
      this.values[field.name] = this.initialValue(field);
    });
  }

  initialValue(field) {
    const provided = this.options.values && Object.prototype.hasOwnProperty.call(this.options.values, field.name)
      ? this.options.values[field.name]
      : undefined;
    let value = provided;
    if (value === undefined || value === null) {
      if (field.default !== undefined) value = field.default;
      else if (field.type === 'checkbox') value = false;
      else if (MULTI_VALUE_TYPES.includes(field.type)) value = [];
      else value = '';
    }
    if (field.type === 'checkbox') return Boolean(value);
    if (MULTI_VALUE_TYPES.includes(field.type)) return Array.isArray(value) ? value.map(String) : [];
    if (field.type === 'role-assignments') return Array.isArray(value) ? value.filter((v) => v && typeof v === 'object') : [];
    if (field.type === 'key-value') {
      let obj = value;
      if (typeof value === 'string') {
        try { obj = value.trim() ? JSON.parse(value) : {}; } catch (error) { obj = {}; }
      }
      if (!obj || typeof obj !== 'object' || Array.isArray(obj)) return [];
      return Object.entries(obj).map(([key, val]) => ({ key: String(key), value: val === null || val === undefined ? '' : String(val) }));
    }
    if (field.type === 'list') {
      let arr = value;
      if (typeof value === 'string') {
        try { arr = value.trim() ? JSON.parse(value) : []; } catch (error) { arr = []; }
      }
      if (!Array.isArray(arr)) return [];
      return arr.filter((item) => item && typeof item === 'object').map((item) => {
        const row = {};
        (field.itemFields || []).forEach((sub) => {
          const raw = item[sub.name];
          row[sub.name] = raw === null || raw === undefined ? '' : String(raw);
        });
        return row;
      });
    }
    if (field.type === 'computed') return '';
    if (field.type === 'datetime-local') {
      if (this.localDateTime) return toDateTimeLocalInput(value);
      const text = value === null || value === undefined ? '' : String(value);
      return text ? text.slice(0, 16) : '';
    }
    if (field.type === 'autocomplete') {
      return value === null || value === undefined ? '' : String(value);
    }
    if (field.type === 'select' || field.type === 'ci-select') {
      let current = String(value);
      // Make the current value available to optionsFor(field) so that an
      // existing inactive target (e.g. a routing rule pointing at a paused
      // group) stays selectable while editing other fields.
      this.values[field.name] = current;
      const options = this.optionsFor(field);
      const exists = options.some((option) => String(option.value) === current);
      if (!exists && current !== '' && field.preserveUnknown !== false) {
        // Keep legacy/managed-list values that are no longer offered so an edit
        // does not silently erase existing data; the select renders it as an
        // "(existing value)" option below.
        return current;
      }
      if (!exists) {
        current = hasEmptyOption(field) ? '' : (options.length ? String(options[0].value) : '');
      }
      return current;
    }
    return normalizedTextValue(field, value);
  }

  hasPermission(permission) {
    return this.permissions.includes('*') || this.permissions.includes(permission);
  }

  /** Resolve select/checkbox-group options from static lists or the metadata bundle. */
  optionsFor(field) {
    let raw = [];
    if (field.type === 'ci-select' || field.type === 'ci-multiselect') {
      const refs = Array.isArray(this.meta.ciReferences) ? this.meta.ciReferences : [];
      const allowedTypes = Array.isArray(field.ciTypes) ? field.ciTypes.map(String) : [];
      raw = refs
        .filter((ref) => !allowedTypes.length || allowedTypes.includes(String(ref.type || '')))
        .map((ref) => ({
          value: ref.id,
          label: `${ref.ciNumber || ''} ${ref.name || ''}`.trim() || String(ref.id || ''),
          type: ref.type || '',
          raw: ref,
        }));
    } else if (Array.isArray(field.options)) {
      raw = field.options.map((option) => (
        option && typeof option === 'object'
          ? { ...option, value: option.value ?? option.id, label: localizedText(option.label ?? option.name, String(option.value ?? option.id)) }
          : { value: String(option), label: String(option) }
      ));
    } else if (field.optionsSource === 'subcategories') {
      const parent = this.meta.categories && this.meta.categories.find((category) => category.id === this.values[field.parentField]);
      raw = (parent && Array.isArray(parent.subcategories) ? parent.subcategories : []).map((sub) => ({
        value: sub.id,
        label: localizedText(sub.label, ''),
      }));
    } else if (field.optionsSource === 'groups') {
      raw = (this.meta.groups || []).map((group) => ({
        value: group.id,
        label: `${group.name}${group.active === false ? t('ui.formRenderer.inactiveSuffix') : ''}`,
        active: group.active,
        raw: group,
      }));
    } else if (field.optionsSource === 'assignableUsers') {
      raw = (this.meta.assignableUsers || []).map((user) => ({
        value: user.id,
        label: `${user.name}${user.active === false ? t('ui.formRenderer.inactiveSuffix') : ''}`,
        active: user.active,
        raw: user,
      }));
    } else if (field.optionsSource === 'roles') {
      raw = (this.meta.roles || []).map((role) => ({
        value: role.id,
        label: localizedText(role.label, ''),
        permission: role.permission || null,
        raw: role,
      }));
    } else if (field.optionsSource) {
      const list = this.meta[field.optionsSource];
      const labelPrefixes = {
        statuses: 'domain.incident.status',
        changeStatuses: 'domain.change.status',
        slaRequestStatuses: 'domain.serviceRequest.status',
        priorities: 'domain.incident.priority',
        changeTypes: 'domain.change.type',
      };
      if (Array.isArray(list)) {
        raw = list.map((item) => {
          if (item && typeof item === 'object') {
            let label = localizedText(item.label ?? item.name, '');
            const itemId = item.id ?? item.value;
            const labelKey = item.labelKey || (labelPrefixes[field.optionsSource] && itemId !== undefined && itemId !== null
              ? `${labelPrefixes[field.optionsSource]}.${itemId}`
              : null);
            const translated = labelKey ? tOptional(labelKey) : null;
            if (translated !== null) label = translated;
            if (item.reference && item.title) label = `${item.reference} - ${item.title}`;
            else if (item.number && item.title) label = `${item.number} - ${item.title}`;
            else if (item.ciNumber && item.name) label = `${item.ciNumber} - ${item.name}`;
            else if (item.name && item.start && item.end && item.label === undefined) {
              label = `${item.name} - ${String(item.start).slice(0, 16).replace('T', ' ')} -> ${String(item.end).slice(11, 16)} UTC`;
            }
            if (!label) label = item.name ?? String(item.id ?? item.value);
            if (item.active === false) label += t('ui.formRenderer.inactiveSuffix');
            return {
              value: item.id ?? item.value,
              label,
              permission: item.permission || null,
              icon: item.icon || null,
              color: item.color || null,
              shortLabel: item.shortLabel || null,
              active: item.active !== undefined ? item.active : null,
              raw: item,
            };
          }
          return { value: String(item), label: String(item) };
        });
      }
    }

    let options = raw.map((option) => ({ ...option, value: String(option.value) }));
    if (field.optionLabelField) {
      options = options.map((option) => ({
        ...option,
        label: (option.raw && option.raw[field.optionLabelField]) || option[field.optionLabelField] || option.label,
      }));
    }
    if (field.filterByField) {
      const parentValue = String(this.values[field.filterByField] ?? '');
      const allowAll = field.filterAllValue !== undefined && parentValue === String(field.filterAllValue);
      if (!allowAll) {
        options = options.filter((option) => {
          const raw = option.raw;
          if (!raw || typeof raw !== 'object') return false;
          const candidate = raw[field.filterByField];
          if (Array.isArray(candidate)) return candidate.map(String).includes(parentValue);
          return candidate !== undefined && candidate !== null && String(candidate) === parentValue;
        });
      }
    }
    options = options.map((option) => ({
      ...option,
      searchText: option.searchText || [
        option.label,
        option.value,
        option.raw && option.raw.email,
        option.raw && option.raw.reference,
        option.raw && option.raw.title,
        option.raw && option.raw.name,
        option.raw && option.raw.ciNumber,
        option.raw && option.raw.code,
      ].filter((part) => part !== undefined && part !== null && String(part) !== '').join(' '),
    }));
    if (field.activeOnly) {
      const currentRaw = this.values[field.name];
      const selectedValues = Array.isArray(currentRaw)
        ? currentRaw.map(String)
        : [String(currentRaw ?? '')];
      options = options.filter((option) => option.active !== false || selectedValues.includes(String(option.value)));
    }
    options = options.filter((option) => !option.permission || this.hasPermission(option.permission));

    if (field.optionFilter) {
      const allowed = this.context[field.optionFilter];
      if (Array.isArray(allowed)) {
        const lookup = new Map(options.map((option) => [String(option.value), option]));
        options = allowed.map((id) => lookup.get(String(id))).filter(Boolean);
      }
    }
    return options;
  }

  shouldUseAdaptiveAutocomplete(field, options) {
    if (field.forceSelect === true || field.autocompleteMode === 'select') return false;
    if (field.type !== 'select' && field.type !== 'ci-select') return false;
    const threshold = field.autocompleteThreshold !== undefined
      ? Number(field.autocompleteThreshold)
      : ADAPTIVE_AUTOCOMPLETE_THRESHOLD;
    return options.length > threshold;
  }

  shouldUseMultiSelectTable(field, options) {
    if (field.type === 'multiselect-table') return true;
    if (field.multiSelectMode === 'checkbox-group') return false;
    if (field.type !== 'checkbox-group' && field.type !== 'ci-multiselect') return false;
    const threshold = field.multiSelectThreshold !== undefined
      ? Number(field.multiSelectThreshold)
      : ADAPTIVE_MULTISELECT_THRESHOLD;
    return options.length > threshold;
  }

  selectOptionsHtml(field, options, selectedValue) {
    const parts = [];
    if (hasEmptyOption(field)) {
      parts.push(`<option value="">${escapeHtml(fieldEmptyOption(field))}</option>`);
    }
    if (!options.length && !hasEmptyOption(field)) {
      parts.push(`<option value="">${escapeHtml(t('ui.formRenderer.noOptions'))}</option>`);
    }
    options.forEach((option) => {
      const selected = String(option.value) === String(selectedValue) ? ' selected' : '';
      parts.push(`<option value="${escapeHtml(option.value)}"${selected}>${escapeHtml(option.label)}</option>`);
    });
    if (selectedValue !== '' && selectedValue !== null && selectedValue !== undefined
      && !options.some((option) => String(option.value) === String(selectedValue))) {
      parts.push(`<option value="${escapeHtml(selectedValue)}" selected>${escapeHtml(t('ui.formRenderer.existingValue', { value: selectedValue }))}</option>`);
    }
    return parts.join('');
  }

  controlId(field, suffix = '') {
    return `f_${field.name}_${this.uid}${suffix ? '_' + suffix : ''}`;
  }

  requiredMark() {
    return '<span class="text-danger tt-required" data-required hidden aria-hidden="true">*</span>';
  }

  renderField(field) {
    const wrapper = document.createElement('div');
    const col = Number(field.col) || 12;
    wrapper.className = `col-12 col-md-${col} tt-field tt-field-${escapeHtml(field.type || 'text')}`;
    wrapper.dataset.field = field.name;

    if (field.type === 'computed') {
      wrapper.innerHTML = `<span class="form-label tt-label d-block">${escapeHtml(fieldLabel(field))}</span><div class="tt-computed" data-computed></div>`;
      return wrapper;
    }

    if (field.type === 'role-assignments') {
      const label = escapeHtml(fieldLabel(field));
      const help = fieldHelp(field) ? `<div class="form-text">${escapeHtml(fieldHelp(field))}</div>` : '';
      wrapper.innerHTML = `
        <span class="form-label tt-label d-block">${label}</span>
        <div class="tt-assignment-rows" data-role-assignments></div>
        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-assignment-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.formRenderer.addScopedAssignment'))}</button>
        ${help}
        <div class="invalid-feedback" data-error></div>`;
      this.renderAssignmentRows(wrapper, field);
      return wrapper;
    }

    if (field.type === 'key-value') {
      const label = escapeHtml(fieldLabel(field));
      const help = fieldHelp(field) ? `<div class="form-text">${escapeHtml(fieldHelp(field))}</div>` : '';
      wrapper.innerHTML = `
        <span class="form-label tt-label d-block">${label}</span>
        <div class="tt-kv-rows" data-kv-rows></div>
        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-kv-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(fieldAddLabel(field))}</button>
        ${help}
        <div class="invalid-feedback" data-error></div>`;
      this.renderKeyValueRows(wrapper, field);
      return wrapper;
    }

    if (field.type === 'list') {
      const label = escapeHtml(fieldLabel(field));
      const help = fieldHelp(field) ? `<div class="form-text">${escapeHtml(fieldHelp(field))}</div>` : '';
      wrapper.innerHTML = `
        <span class="form-label tt-label d-block">${label}</span>
        <div class="tt-list-rows" data-list-rows></div>
        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-list-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(fieldAddLabel(field))}</button>
        ${help}
        <div class="invalid-feedback" data-error></div>`;
      this.renderListRows(wrapper, field);
      return wrapper;
    }

    const controlId = this.controlId(field);
    const helpId = `${controlId}_help`;
    const errorId = `${controlId}_error`;
    const helpText = fieldHelp(field);
    const describedBy = helpText ? `${helpId} ${errorId}` : errorId;
    const helpHtml = helpText ? `<div class="form-text" id="${helpId}">${escapeHtml(helpText)}</div>` : '';

    if (field.type === 'checkbox') {
      wrapper.innerHTML = `
        <div class="form-check ${field.switch ? 'form-switch' : ''} tt-check-single">
          <input class="form-check-input" type="checkbox" role="${field.switch ? 'switch' : 'checkbox'}" id="${controlId}" name="${escapeHtml(field.name)}" ${this.values[field.name] ? 'checked' : ''} aria-describedby="${describedBy}">
          <label class="form-check-label" for="${controlId}">${escapeHtml(fieldLabel(field))} ${this.requiredMark()}</label>
        </div>
        ${helpHtml}
        <div class="invalid-feedback" id="${errorId}" data-error></div>`;
      return wrapper;
    }

    if (MULTI_VALUE_TYPES.includes(field.type)) {
      const options = this.optionsFor(field);
      if (this.shouldUseMultiSelectTable(field, options)) {
        wrapper.innerHTML = `
          <span class="form-label tt-label d-block">${escapeHtml(fieldLabel(field))} ${this.requiredMark()}</span>
          <div class="tt-multiselect" data-multiselect-table data-multiselect-field="${escapeHtml(field.name)}" aria-describedby="${describedBy}"></div>
          ${helpHtml}
          <div class="invalid-feedback" id="${errorId}" data-error></div>`;
        const root = wrapper.querySelector('[data-multiselect-table]');
        this.pendingMultiSelectTables.push({ field, root, options });
        return wrapper;
      }
      const selected = this.values[field.name] || [];
      const items = options.map((option) => {
        const id = this.controlId(field, option.value);
        const checked = selected.includes(String(option.value)) ? ' checked' : '';
        return `<div class="form-check">
          <input class="form-check-input" type="checkbox" id="${escapeHtml(id)}" name="${escapeHtml(field.name)}" value="${escapeHtml(option.value)}"${checked}>
          <label class="form-check-label" for="${escapeHtml(id)}">${escapeHtml(option.label)}</label>
        </div>`;
      }).join('');
      wrapper.innerHTML = `
        <span class="form-label tt-label d-block">${escapeHtml(fieldLabel(field))} ${this.requiredMark()}</span>
        <div class="tt-check-grid" role="group" aria-label="${escapeHtml(fieldLabel(field))}" aria-describedby="${describedBy}">
          ${items || `<span class="text-body-secondary small">${escapeHtml(t('ui.formRenderer.noOptionsYet'))}</span>`}
        </div>
        ${helpHtml}
        <div class="invalid-feedback" id="${errorId}" data-error></div>`;
      return wrapper;
    }

    const labelHtml = `<label class="form-label tt-label" for="${controlId}">${escapeHtml(fieldLabel(field))} ${this.requiredMark()}</label>`;
    const placeholderValue = fieldPlaceholder(field) || fieldEmptyOption(field);
    const placeholder = placeholderValue !== undefined ? ` placeholder="${escapeHtml(placeholderValue)}"` : '';
    const autocomplete = field.autocomplete ? ` autocomplete="${escapeHtml(field.autocomplete)}"` : '';
    const value = this.values[field.name] ?? '';

    if (field.type === 'autocomplete' || field.type === 'select' || field.type === 'ci-select') {
      const options = this.optionsFor(field);
      const useAutocomplete = field.type === 'autocomplete' || this.shouldUseAdaptiveAutocomplete(field, options);
      if (useAutocomplete) {
        const current = value === null || value === undefined ? '' : String(value);
        const allowCustom = field.type === 'autocomplete' ? this.isAutocompleteAllowCustom(field) : false;
        let widgetOptions = options;
        if (current !== '' && !allowCustom && !options.some((option) => String(option.value) === current)) {
          widgetOptions = [...options, {
            value: current,
            label: t('ui.formRenderer.existingValue', { value: current }),
          }];
        }
        const selected = widgetOptions.find((option) => String(option.value) === current);
        const display = current === '' ? '' : (selected ? selected.label : (allowCustom ? current : t('ui.formRenderer.existingValue', { value: current })));
        wrapper.innerHTML = `
          ${labelHtml}
          ${autocompleteHtml({
            id: controlId,
            name: field.name,
            value: current,
            displayValue: display,
            placeholder: placeholderValue,
            describedBy,
          })}
          ${helpHtml}
          <div class="invalid-feedback" id="${errorId}" data-error></div>`;
        const widget = new AutocompleteWidget(wrapper.querySelector('[data-autocomplete]'), {
          options: widgetOptions,
          allowCustom,
          formatExistingValue: (existing) => t('ui.formRenderer.existingValue', { value: existing }),
          noResultsText: t('ui.formRenderer.noResults'),
        });
        this.autocompleteWidgets.set(field.name, widget);
        return wrapper;
      }
      wrapper.innerHTML = `
        ${labelHtml}
        <select class="form-select" id="${controlId}" name="${escapeHtml(field.name)}" aria-describedby="${describedBy}">
          ${this.selectOptionsHtml(field, options, value)}
        </select>
        ${helpHtml}
        <div class="invalid-feedback" id="${errorId}" data-error></div>`;
      return wrapper;
    }

    if (field.type === 'textarea') {
      const rows = Number(field.rows) || 3;
      const min = field.minLength ? ` minlength="${Number(field.minLength)}"` : '';
      const max = field.maxLength ? ` maxlength="${Number(field.maxLength)}"` : '';
      wrapper.innerHTML = `
        ${labelHtml}
        <textarea class="form-control" id="${controlId}" name="${escapeHtml(field.name)}" rows="${rows}"${placeholder}${min}${max} aria-describedby="${describedBy}">${escapeHtml(value)}</textarea>
        ${helpHtml}
        <div class="invalid-feedback" id="${errorId}" data-error></div>`;
      return wrapper;
    }

    const inputType = ['text', 'email', 'password', 'number', 'color', 'tel', 'url', 'date', 'datetime-local'].includes(field.type) ? field.type : 'text';
    const min = field.minLength ? ` minlength="${Number(field.minLength)}"` : '';
    const max = field.maxLength ? ` maxlength="${Number(field.maxLength)}"` : '';
    const numMin = inputType === 'number' && field.min !== undefined ? ` min="${escapeHtml(field.min)}"` : '';
    const numMax = inputType === 'number' && field.max !== undefined ? ` max="${escapeHtml(field.max)}"` : '';
    const step = inputType === 'number' ? ` step="${field.step !== undefined ? escapeHtml(field.step) : '1'}"` : '';
    const pattern = field.pattern ? ` pattern="${escapeHtml(field.pattern)}"` : '';
    const extraClass = inputType === 'color' ? ' form-control-color' : '';
    const maxAttr = inputType === 'color' ? '' : max;

    const caseAttrs = field.uppercase === true
      ? ' autocapitalize="characters" spellcheck="false"'
      : ((field.lowercase === true || field.slug === true) ? ' autocapitalize="none" spellcheck="false"' : '');
    const inputHtml = `<input class="form-control${extraClass}" type="${inputType}" id="${controlId}" name="${escapeHtml(field.name)}" value="${escapeHtml(value)}"${placeholder}${autocomplete}${inputType === 'color' ? '' : min}${maxAttr}${numMin}${numMax}${step}${pattern}${caseAttrs} aria-describedby="${describedBy}">`;
    const unit = this.unitText(field);
    wrapper.innerHTML = `
      ${labelHtml}
      ${unit ? `<div class="input-group">${inputHtml}<span class="input-group-text" data-unit-for="${escapeHtml(field.name)}">${escapeHtml(unit)}</span></div>` : inputHtml}
      ${helpHtml}
      <div class="invalid-feedback" id="${errorId}" data-error></div>`;
    return wrapper;
  }

  isAutocompleteAllowCustom(field) {
    if (field.allowCustom === true) return true;
    return field.allowCustomIf ? this.evalCondition(field.allowCustomIf) : false;
  }

  unitText(field) {
    const rawUnit = String(field.unit || field.suffix || '');
    if (!rawUnit) return '';
    const selected = typeof this.values.currency === 'string' ? this.values.currency.trim().toUpperCase() : '';
    const fallback = String(this.meta.projectDefaultCurrency || this.meta.costForecast?.currency || 'EUR');
    return rawUnit.replace(/\{currency\}/g, selected || fallback);
  }

  updateUnitLabels() {
    this.fields.forEach((field) => {
      const wrapper = this.wrappers[field.name];
      const target = wrapper?.querySelector(`[data-unit-for="${field.name}"]`);
      if (target) target.textContent = this.unitText(field);
    });
  }

  keyValueOptionsFor(field) {
    if (!Array.isArray(field.keyOptions) && !field.keyOptionsSource) return null;
    return this.optionsFor({
      ...field,
      name: `${field.name}__key`,
      optionsSource: field.keyOptionsSource || null,
      options: Array.isArray(field.keyOptions) ? field.keyOptions : undefined,
      activeOnly: false,
      optionFilter: field.keyOptionFilter,
      labelKey: field.keyLabelKey,
    });
  }

  keyValueRowHtml(row = {}, field = {}) {
    const keyOptions = this.keyValueOptionsFor(field);
    const keyPlaceholder = fieldKeyPlaceholder(field);
    const valuePlaceholder = fieldValuePlaceholder(field);
    const numeric = field.valueType === 'number';
    const valueAttrs = [];
    if (numeric) {
      if (field.valueMin !== undefined) valueAttrs.push(`min="${escapeHtml(field.valueMin)}"`);
      if (field.valueMax !== undefined) valueAttrs.push(`max="${escapeHtml(field.valueMax)}"`);
      valueAttrs.push(`step="${escapeHtml(field.valueStep !== undefined ? field.valueStep : 1)}"`);
    }
    const keyControl = keyOptions
      ? `<select class="form-select form-select-sm" data-kv-key aria-label="${escapeHtml(field.keyAriaLabel || t('ui.formRenderer.fieldName'))}">${this.selectOptionsHtml({ emptyOption: field.keyEmptyOption ?? keyPlaceholder }, keyOptions, row.key ?? '')}</select>`
      : `<input class="form-control form-control-sm" type="text" data-kv-key placeholder="${escapeHtml(keyPlaceholder)}" aria-label="${escapeHtml(field.keyAriaLabel || 'Field name')}" value="${escapeHtml(row.key || '')}">`;
    const valueControl = `<input class="form-control form-control-sm" type="${numeric ? 'number' : 'text'}" data-kv-value placeholder="${escapeHtml(valuePlaceholder)}" aria-label="${escapeHtml(field.valueAriaLabel || t('ui.formRenderer.value'))}" value="${escapeHtml(row.value ?? '')}"${valueAttrs.length ? ' ' + valueAttrs.join(' ') : ''}>`;
    return `<div class="tt-kv-row" data-kv-row>
      ${keyControl}
      ${valueControl}
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-kv-remove aria-label="${escapeHtml(t('ui.formRenderer.removeField'))}" title="${escapeHtml(t('ui.formRenderer.remove'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  }

  renderKeyValueRows(wrapper, field) {
    const host = wrapper.querySelector('[data-kv-rows]');
    if (!host) return;
    const rows = Array.isArray(this.values[field.name]) ? this.values[field.name] : [];
    host.innerHTML = rows.map((row) => this.keyValueRowHtml(row, field)).join('');
    host.hidden = rows.length === 0;
    const keyInputs = host.querySelectorAll('input[data-kv-key]');
    const valInputs = host.querySelectorAll('[data-kv-value]');
    if (field.keyPlaceholder !== undefined) keyInputs.forEach((el) => { el.placeholder = fieldKeyPlaceholder(field); });
    if (field.valuePlaceholder !== undefined) valInputs.forEach((el) => { el.placeholder = fieldValuePlaceholder(field); });
  }

  syncKeyValueFromDom(field, wrapper) {
    const rows = [];
    wrapper.querySelectorAll('[data-kv-row]').forEach((row) => {
      const key = row.querySelector('[data-kv-key]')?.value ?? '';
      const value = row.querySelector('[data-kv-value]')?.value ?? '';
      if (key.trim() !== '' || value !== '') rows.push({ key, value });
    });
    this.values[field.name] = rows;
  }

  listSubfieldHtml(sub, value) {
    const col = Number(sub.col) || 3;
    const label = `<label class="visually-hidden">${escapeHtml(fieldLabel(sub))}</label>`;
    if (sub.type === 'autocomplete') {
      const options = this.optionsFor(sub);
      const current = value === null || value === undefined ? '' : String(value);
      const selected = options.find((option) => String(option.value) === current);
      const display = current === '' ? '' : (selected ? selected.label : current);
      const id = `tt-list-ac-${this.uid}-${++this.listControlCounter}-${String(sub.name).replace(/[^A-Za-z0-9_-]/g, '_')}`;
      const placeholder = fieldPlaceholder(sub) || fieldEmptyOption(sub);
      return `<div class="col-12 col-md-${col}" data-list-autocomplete-field="${escapeHtml(sub.name)}">${label}${autocompleteHtml({
        id,
        value: current,
        displayValue: display,
        placeholder,
        extraHiddenAttrs: ` data-list-field="${escapeHtml(sub.name)}" aria-label="${escapeHtml(fieldLabel(sub))}"`,
        extraInputAttrs: ` aria-label="${escapeHtml(fieldLabel(sub))}"`,
      })}</div>`;
    }
    if (sub.type === 'select') {
      const options = this.optionsFor(sub);
      const selectHtml = this.selectOptionsHtml({ ...sub, emptyOption: sub.emptyOption !== undefined ? sub.emptyOption : '' }, options, value ?? '');
      return `<div class="col-12 col-md-${col}">${label}<select class="form-select form-select-sm" data-list-field="${escapeHtml(sub.name)}" aria-label="${escapeHtml(fieldLabel(sub))}">${selectHtml}</select></div>`;
    }
    const inputType = ['number', 'email', 'url', 'date', 'text'].includes(sub.type) ? sub.type : 'text';
    const extra = inputType === 'number' ? ` step="${escapeHtml(sub.step !== undefined ? sub.step : 'any')}"${sub.min !== undefined ? ` min="${escapeHtml(sub.min)}"` : ''}${sub.max !== undefined ? ` max="${escapeHtml(sub.max)}"` : ''}` : '';
    return `<div class="col-12 col-md-${col}">${label}<input class="form-control form-control-sm" type="${inputType}" data-list-field="${escapeHtml(sub.name)}" aria-label="${escapeHtml(fieldLabel(sub))}" placeholder="${escapeHtml(fieldPlaceholder(sub) ?? '')}" value="${escapeHtml(value ?? '')}"${extra}></div>`;
  }

  listRowHtml(field, row = {}) {
    return `<div class="tt-list-row" data-list-row>
      <div class="row g-2 align-items-end">
        ${(field.itemFields || []).map((sub) => this.listSubfieldHtml(sub, row[sub.name] ?? '')).join('')}
        <div class="col-auto">
          <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-list-remove aria-label="${escapeHtml(t('ui.formRenderer.removeRow'))}" title="${escapeHtml(t('ui.formRenderer.removeRow'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
      </div>
    </div>`;
  }

  renderListRows(wrapper, field) {
    const host = wrapper.querySelector('[data-list-rows]');
    if (!host) return;
    const rows = Array.isArray(this.values[field.name]) ? this.values[field.name] : [];
    host.innerHTML = rows.map((row) => this.listRowHtml(field, row)).join('');
    host.hidden = rows.length === 0;
    (field.itemFields || []).forEach((sub) => {
      if (sub.type !== 'autocomplete') return;
      const options = this.optionsFor(sub);
      host.querySelectorAll(`[data-list-autocomplete-field="${String(sub.name).replace(/"/g, '\\"')}"] [data-autocomplete]`).forEach((root) => {
        if (root.dataset.autocompleteBound === '1') return;
        root.dataset.autocompleteBound = '1';
        new AutocompleteWidget(root, {
          options,
          allowCustom: false,
          formatExistingValue: (existing) => t('ui.formRenderer.existingValue', { value: existing }),
          noResultsText: t('ui.formRenderer.noResults'),
        });
      });
    });
  }

  syncListFromDom(field, wrapper) {
    const rows = [];
    wrapper.querySelectorAll('[data-list-row]').forEach((rowEl) => {
      const row = {};
      let any = false;
      (field.itemFields || []).forEach((sub) => {
        const control = rowEl.querySelector(`[data-list-field="${sub.name}"]`);
        let value = '';
        if (control) {
          if (control.matches('select, input, textarea')) value = control.value;
          else value = control.querySelector('[data-autocomplete-value]')?.value ?? control.value ?? '';
        }
        if (sub.type === 'number' && value !== '') value = Number(value);
        row[sub.name] = value;
        if (value !== '' && value !== null && value !== undefined) any = true;
      });
      if (any) rows.push(row);
    });
    this.values[field.name] = rows;
  }

  assignmentScopeOptions(scopeType, item = {}) {
    if (scopeType === 'queue') {
      return (this.meta.groups || []).map((group) => ({ value: String(group.id), label: `${group.name}${group.active === false ? t('ui.formRenderer.inactiveSuffix') : ''}` }));
    }
    if (scopeType === 'team') {
      return (this.meta.groups || [])
        .filter((group) => group.active !== false || String(group.id) === String(item.scopeId || ''))
        .map((group) => ({ value: String(group.id), label: `${group.name}${group.active === false ? t('ui.formRenderer.inactiveSuffix') : ''}` }));
    }
    if (scopeType === 'ci') {
      const assets = Array.isArray(this.meta.assets) && this.meta.assets.length ? this.meta.assets : (this.meta.ownedAssets || []);
      return assets.map((asset) => ({ value: String(asset.id), label: `${asset.ciNumber || asset.id} - ${asset.name || ''}`.trim() }));
    }
    if (scopeType === 'project') {
      return (this.meta.projects || []).map((project) => ({ value: String(project.id), label: project.label || `${project.key || project.id} - ${project.name || ''}` }));
    }
    if (scopeType === 'drawer') {
      return (this.meta.drawers || []).map((drawer) => ({ value: String(drawer.id), label: drawer.label || `${drawer.key || drawer.id} - ${drawer.name || ''}` }));
    }
    if (scopeType === 'admin_area') {
      return (this.meta.delegatedAdminAreas || []).map((area) => ({ value: String(area.id), label: area.label || String(area.id) }));
    }
    return [];
  }

  assignmentRowHtml(item = {}) {
    const roles = (this.meta.roles || []).map((role) => `<option value="${escapeHtml(role.id)}"${String(item.role || '') === String(role.id) ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('');
    const scopeType = ['tenant', 'queue', 'ci', 'project', 'drawer', 'team', 'admin_area'].includes(item.scopeType) ? item.scopeType : 'tenant';
    const scopeOptions = this.assignmentScopeOptions(scopeType, item);
    const scopeSelect = scopeType === 'tenant'
      ? `<select class="form-select form-select-sm" data-assignment-field="scopeId" disabled><option value="">${escapeHtml(t('ui.formRenderer.wholeTenant'))}</option></select>`
      : `<select class="form-select form-select-sm" data-assignment-field="scopeId"><option value="">${escapeHtml(t('ui.formRenderer.selectEllipsis'))}</option>${scopeOptions.map((opt) => `<option value="${escapeHtml(opt.value)}"${String(item.scopeId || '') === opt.value ? ' selected' : ''}>${escapeHtml(opt.label)}</option>`).join('')}</select>`;
    return `<div class="tt-assignment-row" data-assignment-row>
      <select class="form-select form-select-sm" data-assignment-field="role" aria-label="${escapeHtml(t('ui.formRenderer.role'))}"><option value="">${escapeHtml(t('ui.formRenderer.selectRoleEllipsis'))}</option>${roles}</select>
      <select class="form-select form-select-sm" data-assignment-field="scopeType" aria-label="${escapeHtml(t('ui.formRenderer.scopeType'))}">
        <option value="tenant"${scopeType === 'tenant' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.tenant'))}</option>
        <option value="queue"${scopeType === 'queue' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.supportQueue'))}</option>
        <option value="ci"${scopeType === 'ci' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.configurationItem'))}</option>
        <option value="project"${scopeType === 'project' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.project'))}</option>
        <option value="drawer"${scopeType === 'drawer' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.drawer'))}</option>
        <option value="team"${scopeType === 'team' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.team'))}</option>
        <option value="admin_area"${scopeType === 'admin_area' ? ' selected' : ''}>${escapeHtml(t('ui.formRenderer.adminArea'))}</option>
      </select>
      ${scopeSelect}
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-assignment-remove aria-label="${escapeHtml(t('ui.formRenderer.removeAssignment'))}" title="${escapeHtml(t('ui.formRenderer.removeAssignment'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  }

  renderAssignmentRows(wrapper, field) {
    const host = wrapper.querySelector('[data-role-assignments]');
    if (!host) return;
    const rows = Array.isArray(this.values[field.name]) ? this.values[field.name] : [];
    host.innerHTML = rows.map((item) => this.assignmentRowHtml(item)).join('');
    host.hidden = rows.length === 0;
  }

  syncAssignmentsFromDom(field, wrapper) {
    const rows = [];
    wrapper.querySelectorAll('[data-assignment-row]').forEach((row) => {
      const role = row.querySelector('[data-assignment-field="role"]')?.value || '';
      const scopeType = row.querySelector('[data-assignment-field="scopeType"]')?.value || 'tenant';
      const scopeId = scopeType === 'tenant' ? null : (row.querySelector('[data-assignment-field="scopeId"]')?.value || null);
      if (role || scopeId) rows.push({ role, scopeType, scopeId });
    });
    this.values[field.name] = rows;
  }

  buildForm() {
    const form = document.createElement('form');
    form.id = this.formId;
    form.className = 'tt-form';
    form.noValidate = true;
    form.autocomplete = 'off';
    form.innerHTML = '<div class="alert alert-danger d-none tt-form-summary" data-form-summary role="alert"></div>';

    const sections = Array.isArray(this.form.sections) ? this.form.sections : [];
    const appendRow = (fields, parent, extraClass = '') => {
      const row = document.createElement('div');
      row.className = `row g-3 ${extraClass}`.trim();
      fields.forEach((field) => {
        const wrapper = this.renderField(field);
        this.wrappers[field.name] = wrapper;
        row.appendChild(wrapper);
      });
      parent.appendChild(row);
    };

    if (!this.options.section && sections.length) {
      const used = new Set();
      sections.forEach((section) => {
        const fields = this.fields.filter((field) => (field.section || '') === section.id);
        if (!fields.length) return;
        fields.forEach((field) => used.add(field.name));
        const fieldset = document.createElement('fieldset');
        fieldset.className = 'tt-form-section';
        fieldset.innerHTML = `
          <legend class="tt-form-section-title">${escapeHtml(sectionTitle(section))}</legend>
          ${sectionDescription(section) ? `<p class="tt-form-section-desc">${escapeHtml(sectionDescription(section))}</p>` : ''}`;
        appendRow(fields, fieldset);
        form.appendChild(fieldset);
      });
      const rest = this.fields.filter((field) => !used.has(field.name));
      if (rest.length) appendRow(rest, form);
    } else {
      appendRow(this.fields, form);
    }

    if (this.options.showSubmit !== false) {
      const actions = document.createElement('div');
      actions.className = 'tt-form-actions d-flex justify-content-end gap-2 mt-4';
      actions.innerHTML = `<button type="submit" class="btn btn-primary" data-submit-button>${escapeHtml(this.submitLabel)}</button>`;
      form.appendChild(actions);
    }
    return form;
  }

  bindEvents() {
    this.formEl.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (this.busy) return;
      if (!this.validate()) return;
      this.setBusy(true);
      try {
        await this.onSubmit(this.getValues(), this);
      } catch (error) {
        this.handleError(error);
      } finally {
        this.setBusy(false);
      }
    });

    this.formEl.addEventListener('click', (event) => {
      const addButton = event.target.closest('[data-assignment-add]');
      if (addButton) {
        const wrapper = addButton.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'role-assignments');
        if (!field) return;
        this.syncFromDom();
        const rows = Array.isArray(this.values[field.name]) ? [...this.values[field.name]] : [];
        rows.push({ role: '', scopeType: 'tenant', scopeId: null });
        this.values[field.name] = rows;
        this.renderAssignmentRows(wrapper, field);
        return;
      }
      const removeButton = event.target.closest('[data-assignment-remove]');
      if (removeButton) {
        const row = removeButton.closest('[data-assignment-row]');
        const wrapper = removeButton.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'role-assignments');
        if (!row || !wrapper || !field) return;
        row.remove();
        this.syncAssignmentsFromDom(field, wrapper);
        return;
      }
      const kvAdd = event.target.closest('[data-kv-add]');
      if (kvAdd) {
        const wrapper = kvAdd.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'key-value');
        if (!wrapper || !field) return;
        this.syncKeyValueFromDom(field, wrapper);
        this.values[field.name] = [...(this.values[field.name] || []), { key: '', value: '' }];
        this.renderKeyValueRows(wrapper, field);
        return;
      }
      const kvRemove = event.target.closest('[data-kv-remove]');
      if (kvRemove) {
        const row = kvRemove.closest('[data-kv-row]');
        const wrapper = kvRemove.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'key-value');
        if (!row || !wrapper || !field) return;
        row.remove();
        this.syncKeyValueFromDom(field, wrapper);
        return;
      }
      const listAdd = event.target.closest('[data-list-add]');
      if (listAdd) {
        const wrapper = listAdd.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'list');
        if (!wrapper || !field) return;
        this.syncListFromDom(field, wrapper);
        this.values[field.name] = [...(this.values[field.name] || []), {}];
        this.renderListRows(wrapper, field);
        return;
      }
      const listRemove = event.target.closest('[data-list-remove]');
      if (listRemove) {
        const row = listRemove.closest('[data-list-row]');
        const wrapper = listRemove.closest('.tt-field');
        const field = this.fields.find((f) => f.name === wrapper?.dataset.field && f.type === 'list');
        if (!row || !wrapper || !field) return;
        row.remove();
        this.syncListFromDom(field, wrapper);
      }
    });

    this.formEl.addEventListener('input', (event) => {
      const control = event.target;
      if (!control || typeof control.closest !== 'function') return;
      const wrapper = control.closest('.tt-field');
      const field = wrapper ? this.fields.find((f) => f.name === wrapper.dataset.field) : null;
      if (!field || (field.uppercase !== true && field.lowercase !== true && field.slug !== true)) return;
      this.applyCaseControl(control, field, false);
    });

    this.formEl.addEventListener('change', (event) => {
      const assignmentScope = event.target.closest?.('[data-assignment-field="scopeType"]');
      if (assignmentScope) {
        const row = assignmentScope.closest('[data-assignment-row]');
        const wrapper = assignmentScope.closest('.tt-field');
        const field = wrapper ? this.fields.find((f) => f.name === wrapper.dataset.field && f.type === 'role-assignments') : null;
        if (row && field) {
          const current = {
            role: row.querySelector('[data-assignment-field="role"]')?.value || '',
            scopeType: assignmentScope.value,
            scopeId: null,
          };
          row.outerHTML = this.assignmentRowHtml(current);
          this.syncAssignmentsFromDom(field, wrapper);
        }
      }
      const changed = event.target;
      const changedWrapper = changed?.closest?.('.tt-field');
      const changedField = changedWrapper ? this.fields.find((f) => f.name === changedWrapper.dataset.field) : null;
      if (changedField && (changedField.uppercase === true || changedField.lowercase === true || changedField.slug === true)) {
        this.applyCaseControl(changed, changedField, true);
      }
      this.syncFromDom();
      if (changed && changed.name) {
        this.fields.forEach((field) => {
          if (field.parentField === changed.name || field.filterByField === changed.name) {
            this.refreshDependentOptions(field);
          }
        });
      }
      this.updateUnitLabels();
      this.applyConditions();
      this.updateComputed();
      if (typeof this.options.onValuesChange === 'function') {
        this.options.onValuesChange(this.values);
      }
    });
  }

  mount(container) {
    container.replaceChildren(this.formEl);
    this.mountMultiSelectTables();
    this.applyConditions();
    return this.formEl;
  }

  mountMultiSelectTables() {
    if (!this.pendingMultiSelectTables.length) return;
    const pending = this.pendingMultiSelectTables;
    this.pendingMultiSelectTables = [];
    pending.forEach(({ field, root, options }) => {
      if (this.multiSelectWidgets.has(field.name)) return;
      const widget = new MultiSelectTableWidget(root, {
        options,
        selected: this.values[field.name] || [],
        entityLabel: fieldLabel(field) || t('ui.table.entityRecords'),
        onChange: (selected) => {
          this.values[field.name] = selected;
        },
      });
      this.multiSelectWidgets.set(field.name, widget);
    });
  }

  /**
   * Update one or more field values after mount (used by change templates,
   * quick-fill actions and dependent editors). Values are normalised as if
   * they had been provided to the constructor.
   */
  setValues(values = {}) {
    this.syncFromDom();
    Object.entries(values).forEach(([name, rawValue]) => {
      const field = this.fields.find((candidate) => candidate.name === name);
      if (!field || field.type === 'computed') return;
      const wrapper = this.wrappers[name];
      if (!wrapper) return;
      if (field.type === 'checkbox') {
        const checked = Boolean(rawValue);
        this.values[name] = checked;
        const input = wrapper.querySelector('input[type="checkbox"]');
        if (input) input.checked = checked;
        return;
      }
      if (MULTI_VALUE_TYPES.includes(field.type)) {
        const selected = Array.isArray(rawValue) ? rawValue.map(String) : [];
        this.values[name] = selected;
        const tableWidget = this.multiSelectWidgets.get(name);
        if (tableWidget) {
          tableWidget.setSelected(selected);
        } else {
          wrapper.querySelectorAll('input[type="checkbox"]').forEach((input) => {
            input.checked = selected.includes(String(input.value));
          });
        }
        return;
      }
      if (field.type === 'role-assignments') {
        this.values[name] = Array.isArray(rawValue) ? rawValue.filter((item) => item && typeof item === 'object') : [];
        this.renderAssignmentRows(wrapper, field);
        return;
      }
      if (field.type === 'key-value') {
        let obj = rawValue;
        if (typeof rawValue === 'string') {
          try { obj = rawValue.trim() ? JSON.parse(rawValue) : {}; } catch (error) { obj = {}; }
        }
        this.values[name] = obj && typeof obj === 'object' && !Array.isArray(obj)
          ? Object.entries(obj).map(([key, value]) => ({ key, value: value === null || value === undefined ? '' : String(value) }))
          : [];
        this.renderKeyValueRows(wrapper, field);
        return;
      }
      if (field.type === 'list') {
        let arr = rawValue;
        if (typeof rawValue === 'string') {
          try { arr = rawValue.trim() ? JSON.parse(rawValue) : []; } catch (error) { arr = []; }
        }
        this.values[name] = Array.isArray(arr) ? arr.filter((item) => item && typeof item === 'object') : [];
        this.renderListRows(wrapper, field);
        return;
      }
      if (field.type === 'autocomplete' || this.autocompleteWidgets.has(name)) {
        this.values[name] = rawValue === null || rawValue === undefined ? '' : String(rawValue);
        this.refreshDependentOptions(field);
        return;
      }
      const text = rawValue === null || rawValue === undefined
        ? ''
        : (field.type === 'datetime-local'
          ? (this.localDateTime ? toDateTimeLocalInput(rawValue) : String(rawValue).slice(0, 16))
          : normalizedTextValue(field, rawValue));
      if (field.type === 'select' || field.type === 'ci-select') {
        this.values[name] = text;
        this.refreshDependentOptions(field);
        return;
      }
      this.values[name] = text;
      const control = wrapper.querySelector('input:not([type="hidden"]):not([data-autocomplete-value]), textarea, select');
      if (control) control.value = text;
    });
    this.fields.forEach((field) => {
      if (field.parentField && Object.prototype.hasOwnProperty.call(values, field.parentField)) {
        this.refreshDependentOptions(field);
      }
    });
    this.updateUnitLabels();
    this.applyConditions();
    this.updateComputed();
    if (typeof this.options.onValuesChange === 'function') {
      this.options.onValuesChange(this.getValues());
    }
  }

  applyCaseControl(control, field, final = false) {
    if (!control || control.tagName !== 'INPUT' || control.type !== 'text') return;
    const before = String(control.value ?? '');
    const after = normalizedTextValue(field, before, final);
    if (before === after) return;
    const start = control.selectionStart;
    const end = control.selectionEnd;
    control.value = after;
    try {
      if (start !== null && end !== null) {
        const delta = after.length - before.length;
        control.setSelectionRange(Math.max(0, start + delta), Math.max(0, end + delta));
      }
    } catch (error) {
      /* non-text input */
    }
  }

  syncFromDom() {
    this.fields.forEach((field) => {
      if (field.type === 'computed') return;
      const wrapper = this.wrappers[field.name];
      if (!wrapper) return;
      if (field.type === 'role-assignments') {
        this.syncAssignmentsFromDom(field, wrapper);
      } else if (field.type === 'key-value') {
        this.syncKeyValueFromDom(field, wrapper);
      } else if (field.type === 'list') {
        this.syncListFromDom(field, wrapper);
      } else if (field.type === 'checkbox') {
        const input = wrapper.querySelector('input[type="checkbox"]');
        this.values[field.name] = Boolean(input && input.checked);
      } else if (MULTI_VALUE_TYPES.includes(field.type)) {
        const tableWidget = this.multiSelectWidgets.get(field.name);
        if (tableWidget) this.values[field.name] = tableWidget.getValue();
        else if (wrapper.querySelector('[data-multiselect-table]')) return;
        else this.values[field.name] = Array.from(wrapper.querySelectorAll('input[type="checkbox"]:checked')).map((input) => input.value);
      } else if (field.type === 'autocomplete' || this.autocompleteWidgets.has(field.name)) {
        const hidden = wrapper.querySelector('[data-autocomplete-value]');
        this.values[field.name] = hidden ? String(hidden.value ?? '') : '';
      } else {
        const control = wrapper.querySelector('select, textarea, input:not([type="hidden"]):not([data-autocomplete-value])')
          || wrapper.querySelector('select, textarea, input');
        if (control) {
          const normalized = typeof control.value === 'string' ? normalizedTextValue(field, control.value, true) : control.value;
          if (typeof normalized === 'string' && control.value !== normalized) control.value = normalized;
          this.values[field.name] = normalized;
        }
      }
    });
  }

  refreshDependentOptions(field) {
    const wrapper = this.wrappers[field.name];
    if (!wrapper) return;
    const multiWidget = this.multiSelectWidgets.get(field.name);
    if (multiWidget) {
      const options = this.optionsFor(field);
      const allowed = new Set(options.map((option) => String(option.value)));
      const current = Array.isArray(this.values[field.name]) ? this.values[field.name].map(String) : [];
      const next = current.filter((value) => allowed.has(value));
      this.values[field.name] = next;
      multiWidget.setOptions(options);
      multiWidget.setSelected(next);
      return;
    }
    if (field.type === 'autocomplete' || this.autocompleteWidgets.has(field.name)) {
      const widget = this.autocompleteWidgets.get(field.name);
      if (!widget) return;
      const options = this.optionsFor(field);
      const current = String(this.values[field.name] ?? '');
      const allowCustom = field.type === 'autocomplete' ? this.isAutocompleteAllowCustom(field) : false;
      const next = current !== '' && (allowCustom || options.some((option) => String(option.value) === current)) ? current : '';
      this.values[field.name] = next;
      const widgetOptions = next !== '' && !allowCustom && !options.some((option) => String(option.value) === next)
        ? [...options, { value: next, label: t('ui.formRenderer.existingValue', { value: next }) }]
        : options;
      widget.setAllowCustom(allowCustom);
      widget.setOptions(widgetOptions);
      const match = widgetOptions.find((option) => String(option.value) === next);
      widget.setValue(next, match ? match.label : (allowCustom && next !== '' ? next : null), { silent: true });
      return;
    }
    const select = wrapper.querySelector('select');
    if (!select) return;
    const options = this.optionsFor(field);
    let selected = String(this.values[field.name] ?? '');
    if (!options.some((option) => String(option.value) === selected)) {
      selected = hasEmptyOption(field) ? '' : (options.length ? String(options[0].value) : '');
    }
    this.values[field.name] = selected;
    select.innerHTML = this.selectOptionsHtml(field, options, selected);
  }

  evalCondition(condition) {
    if (!condition) return true;
    if (Array.isArray(condition)) return condition.every((part) => this.evalCondition(part));
    if (Array.isArray(condition.all)) return condition.all.every((part) => this.evalCondition(part));
    if (Array.isArray(condition.any)) return condition.any.some((part) => this.evalCondition(part));
    if (condition.permission) return this.hasPermission(condition.permission);
    if (Object.prototype.hasOwnProperty.call(condition, 'context')) {
      const value = this.context[condition.context];
      if (Object.prototype.hasOwnProperty.call(condition, 'equals')) return value === condition.equals;
      if (Array.isArray(condition.in)) return condition.in.includes(value);
      return Boolean(value);
    }
    if (condition.field) {
      const value = this.values[condition.field];
      if (Array.isArray(condition.in)) return condition.in.includes(value);
      if (Array.isArray(condition.notIn)) return !condition.notIn.includes(value);
      if (Object.prototype.hasOwnProperty.call(condition, 'equals')) return value === condition.equals;
      if (Object.prototype.hasOwnProperty.call(condition, 'notEquals')) return value !== condition.notEquals;
      return Boolean(value);
    }
    return true;
  }

  applyConditions() {
    this.fields.forEach((field) => {
      const wrapper = this.wrappers[field.name];
      if (!wrapper) return;
      const visible = this.evalCondition(field.visibleIf);
      wrapper.hidden = !visible;
      wrapper.classList.toggle('d-none', !visible);
      wrapper.querySelectorAll('input, select, textarea').forEach((control) => {
        control.disabled = !visible;
      });
      const required = Boolean(field.required) || (field.requiredIf ? this.evalCondition(field.requiredIf) : false);
      this.requiredState[field.name] = required;
      wrapper.querySelectorAll('[data-required]').forEach((mark) => {
        mark.hidden = !required;
        mark.classList.toggle('d-none', !required);
      });
      const mainControl = wrapper.querySelector('select, textarea, input:not([type="checkbox"]):not([type="hidden"])');
      if (mainControl) mainControl.setAttribute('aria-required', required ? 'true' : 'false');
    });

    // Hide whole sections (e.g. "Server details") when none of their fields apply.
    this.formEl.querySelectorAll('.tt-form-section').forEach((section) => {
      const fields = Array.from(section.querySelectorAll('.tt-field'));
      if (!fields.length) return;
      const anyVisible = fields.some((field) => !field.hidden);
      section.hidden = !anyVisible;
      section.classList.toggle('d-none', !anyVisible);
    });
  }

  computePriority() {
    let id = 'medium';
    if (this.values.majorIncident) {
      id = (this.meta.app && this.meta.app.majorIncidentPriority) || 'critical';
    } else {
      const matrix = this.meta.priorityMatrix || {};
      const row = matrix[this.values.impact] || {};
      id = row[this.values.urgency] || 'medium';
    }
    return (this.meta.priorities || []).find((priority) => priority.id === id)
      || { id, label: id, color: 'secondary', icon: 'bi-flag' };
  }

  updateComputed() {
    this.fields.forEach((field) => {
      if (field.type !== 'computed') return;
      const wrapper = this.wrappers[field.name];
      if (!wrapper) return;
      const target = wrapper.querySelector('[data-computed]');
      if (!target) return;
      if (field.compute === 'priority') {
        const priority = this.computePriority();
        const help = fieldHelp(field) || t('ui.formRenderer.computedHelp');
        target.innerHTML = `${badge(priority.label, priority.color, priority.icon)}<div class="form-text">${escapeHtml(help)}</div>`;
      } else {
        target.textContent = '';
      }
    });
  }

  getValues() {
    this.syncFromDom();
    const out = {};
    this.fields.forEach((field) => {
      if (field.type === 'computed') return;
      const wrapper = this.wrappers[field.name];
      if (!wrapper || wrapper.hidden) return;
      const value = this.values[field.name];
      if (field.type === 'key-value') {
        const obj = {};
        (Array.isArray(value) ? value : []).forEach((row) => {
          const key = String(row.key ?? '').trim();
          if (key === '') return;
          const raw = row.value === null || row.value === undefined ? '' : String(row.value);
          obj[key] = field.valueType === 'number' && raw.trim() !== '' && Number.isFinite(Number(raw))
            ? Number(raw)
            : raw;
        });
        out[field.name] = obj;
      } else if (field.type === 'list') {
        out[field.name] = (Array.isArray(value) ? value : []).map((row) => ({ ...row }));
      } else if (field.type === 'checkbox') {
        out[field.name] = Boolean(value);
      } else if (MULTI_VALUE_TYPES.includes(field.type)) {
        out[field.name] = Array.isArray(value) ? [...value] : [];
      } else if (field.type === 'role-assignments') {
        out[field.name] = Array.isArray(value) ? value.map((row) => ({ ...row })) : [];
      } else if (field.type === 'number') {
        out[field.name] = value === '' || value === null || value === undefined ? null : Number(value);
      } else if (field.type === 'datetime-local') {
        const raw = value === undefined || value === null ? '' : String(value);
        if (this.localDateTime) {
          out[field.name] = dateTimeLocalInputToIso(raw);
        } else {
          // The change/asset APIs store UTC. Treat the zone-less input value as UTC.
          out[field.name] = raw === '' ? '' : (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(raw) ? `${raw}:00.000Z` : raw);
        }
      } else {
        out[field.name] = value === undefined || value === null ? '' : String(value);
      }
    });
    return out;
  }

  validate() {
    this.syncFromDom();
    this.applyConditions();
    const errors = {};
    this.fields.forEach((field) => {
      if (field.type === 'computed') return;
      const wrapper = this.wrappers[field.name];
      if (!wrapper || wrapper.hidden || wrapper.classList.contains('d-none')) return;
      const value = this.values[field.name];
      const required = Boolean(this.requiredState[field.name]);
      if (field.type === 'role-assignments') {
        const rows = Array.isArray(value) ? value : [];
        if (rows.some((row) => !row.role || !row.scopeType || (row.scopeType !== 'tenant' && !row.scopeId))) {
          errors[field.name] = t('ui.formRenderer.completeRoleAssignment');
        }
        return;
      }
      if (field.type === 'key-value') {
        const rows = Array.isArray(value) ? value : [];
        const keyOptions = this.keyValueOptionsFor(field);
        const seen = new Set();
        for (const row of rows) {
          const key = String(row.key ?? '').trim();
          const rawValue = row.value === null || row.value === undefined ? '' : String(row.value).trim();
          if (key === '') {
            if (rawValue !== '') { errors[field.name] = t('ui.formRenderer.enterNameForCustomField'); break; }
            continue;
          }
          if (seen.has(key)) { errors[field.name] = t('ui.formRenderer.uniqueKey'); break; }
          seen.add(key);
          if (keyOptions && !keyOptions.some((option) => String(option.value) === key)) {
            errors[field.name] = t('ui.formRenderer.selectValidOptionEntry');
            break;
          }
          if (field.valueType === 'number') {
            const num = Number(rawValue);
            if (rawValue === '' || !Number.isFinite(num) || !Number.isInteger(num)) {
              errors[field.name] = localizedText(field.valueError, t('ui.formRenderer.wholeNumber'));
              break;
            }
            if ((field.valueMin !== undefined && num < Number(field.valueMin))
              || (field.valueMax !== undefined && num > Number(field.valueMax))) {
              errors[field.name] = localizedText(field.valueError, t('ui.formRenderer.numberRange'));
              break;
            }
          }
        }
        return;
      }
      if (field.type === 'list') return;
      const isEmpty = field.type === 'checkbox'
        ? !value
        : Array.isArray(value)
          ? value.length === 0
          : value === '' || value === null || value === undefined;

      if ((field.type === 'autocomplete' || this.autocompleteWidgets.has(field.name)) && isEmpty && !this.isAutocompleteAllowCustom(field)) {
        const visible = wrapper.querySelector('[data-autocomplete-input]');
        if (visible && String(visible.value ?? '').trim() !== '') {
          errors[field.name] = t('ui.formRenderer.selectListedOption');
          return;
        }
      }
      if (required && isEmpty) {
        errors[field.name] = this.requiredMessage(field);
        return;
      }
      if (isEmpty || field.type === 'checkbox' || MULTI_VALUE_TYPES.includes(field.type)) return;

      const text = String(value);
      if (field.minLength && text.length < Number(field.minLength)) {
        errors[field.name] = t('ui.formRenderer.minLength', { field: fieldLabel(field), min: Number(field.minLength) });
        return;
      }
      if (field.maxLength && text.length > Number(field.maxLength)) {
        errors[field.name] = t('ui.formRenderer.maxLength', { field: fieldLabel(field), max: Number(field.maxLength) });
        return;
      }
      if (field.pattern) {
        let pattern = null;
        try {
          pattern = new RegExp(field.pattern);
        } catch (error) {
          pattern = null;
        }
        if (pattern && !pattern.test(text)) {
          errors[field.name] = localizedText(field.patternMessage, t('ui.formRenderer.invalidFormat', { field: fieldLabel(field) }));
          return;
        }
      }
      if (field.type === 'email' && !EMAIL_RE.test(text)) {
        errors[field.name] = t('ui.formRenderer.validEmail');
        return;
      }
      if (field.type === 'number') {
        const numeric = Number(text);
        if (!Number.isFinite(numeric)) {
          errors[field.name] = t('ui.formRenderer.mustBeNumber', { field: fieldLabel(field) });
          return;
        }
        if (field.min !== undefined && numeric < Number(field.min)) {
          errors[field.name] = t('ui.formRenderer.mustBeAtLeast', { field: fieldLabel(field), min: field.min });
          return;
        }
        if (field.max !== undefined && numeric > Number(field.max)) {
          errors[field.name] = t('ui.formRenderer.mustBeAtMost', { field: fieldLabel(field), max: field.max });
          return;
        }
      }
      if (field.matchField && text !== String(this.values[field.matchField] ?? '')) {
        errors[field.name] = localizedText(field.matchMessage, t('ui.formRenderer.valuesDoNotMatch'));
      }
    });

    if (Object.keys(errors).length) {
      this.errors = errors;
      this.displayErrors();
      return false;
    }
    return true;
  }

  requiredMessage(field) {
    if (field.requiredMessage !== undefined) return localizedText(field.requiredMessage, '');
    if (field.type === 'select' || field.type === 'ci-select' || field.type === 'autocomplete' || this.autocompleteWidgets.has(field.name)) return t('ui.formRenderer.selectField', { field: String(fieldLabel(field) || t('ui.formRenderer.anOption')).toLowerCase() });
    if (MULTI_VALUE_TYPES.includes(field.type)) return t('ui.formRenderer.selectAtLeastOne');
    return t('ui.formRenderer.fieldRequired', { field: fieldLabel(field) || t('ui.formRenderer.thisField') });
  }

  setErrors(errors) {
    this.errors = { ...(errors || {}) };
    this.displayErrors();
  }

  handleError(error) {
    if (error && error.fields && typeof error.fields === 'object') {
      this.errors = { ...error.fields };
      this.displayErrors(tOptional('errors.code.validation_failed') || t('ui.formRenderer.validationSummary'));
      return;
    }
    this.errors = {};
    this.displayErrors(error && error.message ? error.message : t('ui.formRenderer.genericError'));
  }

  displayErrors(summaryMessage = null) {
    Object.keys(this.wrappers).forEach((name) => {
      const wrapper = this.wrappers[name];
      const message = this.errors[name];
      const errorEl = wrapper.querySelector('[data-error]');
      const controls = wrapper.querySelectorAll('select, textarea, input');
      controls.forEach((control) => control.classList.remove('is-invalid'));
      wrapper.querySelectorAll('.tt-invalid').forEach((el) => el.classList.remove('tt-invalid'));
      if (errorEl) {
        errorEl.textContent = message || '';
        errorEl.classList.toggle('d-block', Boolean(message));
      }
      if (message) {
        controls.forEach((control) => control.classList.add('is-invalid'));
        wrapper.querySelectorAll('.tt-check-grid, .tt-multiselect-wrap').forEach((grid) => grid.classList.add('tt-invalid'));
      }
    });

    const count = Object.keys(this.errors).length;
    const summary = this.formEl.querySelector('[data-form-summary]');
    if (summary) {
      if (count > 0 || summaryMessage) {
        summary.textContent = summaryMessage || tOptional('errors.code.validation_failed') || t('ui.formRenderer.validationSummary');
        summary.classList.remove('d-none');
      } else {
        summary.textContent = '';
        summary.classList.add('d-none');
      }
    }

    if (count > 0) {
      const first = this.fields.find((field) => this.errors[field.name] && this.wrappers[field.name] && !this.wrappers[field.name].hidden);
      if (first) {
        const control = this.wrappers[first.name].querySelector('select, textarea, input:not([type="hidden"]):not([disabled])');
        if (control && typeof control.focus === 'function') control.focus({ preventScroll: false });
      }
    }
  }

  setBusy(busy) {
    this.busy = Boolean(busy);
    const button = this.formEl.querySelector('[data-submit-button]');
    if (button) {
      button.disabled = this.busy;
      button.innerHTML = this.busy
        ? `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(this.options.busyLabel || t('ui.formRenderer.working'))}`
        : escapeHtml(this.submitLabel);
    }
    this.formEl.dispatchEvent(new CustomEvent('tt:busy', { detail: { busy: this.busy }, bubbles: true }));
  }

  /** Focus the first visible control (used when a modal opens). */
  focusFirst() {
    const control = this.formEl.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
    if (control) control.focus();
  }
}

export { ApiError };
