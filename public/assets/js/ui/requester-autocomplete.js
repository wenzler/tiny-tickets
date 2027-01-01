/**
 * Requester name/email autocomplete against active users and contacts in the
 * current tenant. It reuses the shared AutocompleteWidget markup, keyboard
 * navigation and menu styling while keeping the visible inputs as the
 * submitted text/email fields. Selecting a suggestion fills name, email, job
 * title, phone and location fields when present in the form.
 */
import { coreDataSource as dataSource } from './core/data.js';
import { t } from '../i18n/messages.js';
import { AutocompleteWidget } from './autocomplete.js';

function enhanceRequesterInput(input, fieldName, fetchOptions) {
  if (!input || input.dataset.requesterAutocomplete === fieldName) return null;
  const wrapper = document.createElement('div');
  wrapper.className = 'tt-autocomplete';
  wrapper.dataset.autocomplete = '';
  wrapper.dataset.requesterAutocomplete = fieldName;
  const menuId = `${input.id || fieldName}_menu`;
  const hidden = document.createElement('input');
  hidden.type = 'hidden';
  hidden.dataset.autocompleteValue = '';
  hidden.value = input.value || '';
  const menu = document.createElement('div');
  menu.className = 'list-group tt-autocomplete-menu';
  menu.id = menuId;
  menu.dataset.autocompleteMenu = '';
  menu.setAttribute('role', 'listbox');
  menu.hidden = true;
  input.parentNode.insertBefore(wrapper, input);
  wrapper.appendChild(hidden);
  wrapper.appendChild(input);
  wrapper.appendChild(menu);
  input.classList.add('tt-autocomplete-input');
  input.dataset.autocompleteInput = '';
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'false');
  input.setAttribute('aria-controls', menuId);
  input.setAttribute('autocomplete', 'off');
  input.dataset.requesterAutocomplete = fieldName;
  input.dataset.requesterAutocompleteMenu = menuId;
  return { input, wrapper, hidden, menu };
}

export function attachRequesterAutocomplete(renderer, options = {}) {
  const form = renderer?.formEl;
  if (!form) return;
  const fields = {
    name: options.nameField || 'requesterName',
    email: options.emailField || 'requesterEmail',
    jobTitle: options.jobTitleField || 'requesterJobTitle',
    phone: options.phoneField || 'requesterPhone',
    location: options.locationField || 'requesterLocation',
  };
  const nameInput = form.querySelector(`[name="${fields.name}"]`);
  const emailInput = form.querySelector(`[name="${fields.email}"]`);
  if (!nameInput && !emailInput) return;

  const widgets = new Map();
  const selectedByOptionValue = new Map();

  const contactOptions = (result) => {
    const rows = Array.isArray(result?.rows) ? result.rows : [];
    return rows.map((contact) => {
      const key = String(contact.id || contact.email || contact.name || '');
      if (!key) return null;
      selectedByOptionValue.set(key, contact);
      const label = contact.name || contact.email || t('pages.problemDetail.unknown');
      const meta = [contact.email, contact.title, contact.phone, contact.location].filter(Boolean).join(' - ');
      return {
        value: key,
        label,
        meta,
        searchText: [contact.name, contact.email, contact.title, contact.phone, contact.location].filter(Boolean).join(' '),
        raw: contact,
      };
    }).filter(Boolean);
  };

  const fetchOptions = async (query) => {
    try {
      const result = await dataSource.lookupContacts(query);
      return contactOptions(result);
    } catch (error) {
      return [];
    }
  };

  const setField = (fieldName, value) => {
    const next = value || '';
    const state = widgets.get(fieldName);
    if (state) {
      state.widget.setValue(next, next, { silent: true });
      state.widget.close();
      state.input.dispatchEvent(new Event('change', { bubbles: true }));
      return;
    }
    const control = form.querySelector(`[name="${fieldName}"]`);
    if (control) {
      control.value = next;
      control.dispatchEvent(new Event('change', { bubbles: true }));
    }
  };

  const apply = (contact) => {
    if (!contact) return;
    setField(fields.name, contact.name || '');
    setField(fields.email, contact.email || '');
    setField(fields.jobTitle, contact.title || '');
    setField(fields.phone, contact.phone || '');
    setField(fields.location, contact.location || '');
    if (typeof renderer.syncFromDom === 'function') renderer.syncFromDom();
    if (typeof renderer.applyConditions === 'function') renderer.applyConditions();
  };

  [nameInput, emailInput].filter(Boolean).forEach((input) => {
    const fieldName = input === nameInput ? fields.name : fields.email;
    const parts = enhanceRequesterInput(input, fieldName, fetchOptions);
    if (!parts) return;
    const widget = new AutocompleteWidget(parts.wrapper, {
      options: [],
      allowCustom: true,
      formatExistingValue: (value) => value,
      noResultsText: t('ui.requesterAutocomplete.noMatches'),
      fetchOptions,
      onSelect: (option) => apply(selectedByOptionValue.get(String(option.value)) || option.raw || null),
    });
    widgets.set(fieldName, { input, widget, ...parts });
  });
}
