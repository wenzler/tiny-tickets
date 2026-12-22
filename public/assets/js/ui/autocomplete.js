/**
 * Shared searchable autocomplete/combobox widget.
 *
 * A visible text input filters options while a hidden input keeps the
 * canonical record id. The same widget is used by FormRenderer autocomplete
 * fields and custom question widgets so assignment/selection stays flexible
 * without asking users to type opaque ids.
 */
import { escapeHtml } from '../core/dom.js';

let autocompleteCounter = 0;

export function normalizeAutocompleteOptions(options = []) {
  return (Array.isArray(options) ? options : []).map((option) => {
    if (option && typeof option === 'object') {
      const value = option.value ?? option.id ?? '';
      const raw = option.raw && typeof option.raw === 'object' ? option.raw : option;
      const label = String(option.label ?? option.name ?? option.title ?? value);
      const searchText = String(option.searchText ?? [
        label,
        value,
        raw.email,
        raw.reference,
        raw.title,
        raw.name,
        raw.ciNumber,
        raw.code,
        raw.key,
        raw.phone,
        raw.location,
      ].filter((part) => part !== undefined && part !== null && String(part) !== '').join(' '));
      const meta = String(option.meta ?? '').trim();
      return { value: String(value), label, meta, searchText, raw };
    }
    return { value: String(option), label: String(option), meta: '', searchText: String(option), raw: option };
  }).filter((option) => option.value !== '');
}

export function autocompleteHtml({
  id,
  name = '',
  value = '',
  displayValue = '',
  placeholder = '',
  describedBy = '',
  disabled = false,
  extraHiddenAttrs = '',
  extraInputAttrs = '',
  rootAttrs = '',
}) {
  const menuId = `${id}_menu`;
  return `<div class="tt-autocomplete" data-autocomplete${rootAttrs}>
    <input type="hidden"${name ? ` name="${escapeHtml(name)}"` : ''} data-autocomplete-value value="${escapeHtml(value ?? '')}"${extraHiddenAttrs}${disabled ? ' disabled' : ''}>
    <input class="form-control tt-autocomplete-input" type="text" id="${escapeHtml(id)}" data-autocomplete-input value="${escapeHtml(displayValue ?? '')}" placeholder="${escapeHtml(placeholder || '')}" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="${escapeHtml(menuId)}"${describedBy ? ` aria-describedby="${escapeHtml(describedBy)}"` : ''} autocomplete="off"${extraInputAttrs}${disabled ? ' disabled' : ''}>
    <div class="list-group tt-autocomplete-menu" id="${escapeHtml(menuId)}" data-autocomplete-menu role="listbox" hidden></div>
  </div>`;
}

export class AutocompleteWidget {
  constructor(root, {
    options = [],
    allowCustom = false,
    formatExistingValue = (value) => String(value),
    noResultsText = 'No matching options',
    maxItems = 100,
    fetchOptions = null,
    fetchDelay = 180,
    onSelect = null,
  } = {}) {
    if (!root) throw new Error('AutocompleteWidget requires a root element.');
    this.root = root;
    this.input = root.querySelector('[data-autocomplete-input]');
    this.hidden = root.querySelector('[data-autocomplete-value]');
    this.menu = root.querySelector('[data-autocomplete-menu]');
    if (!this.input || !this.hidden || !this.menu) throw new Error('AutocompleteWidget markup is incomplete.');
    this.allowCustom = Boolean(allowCustom);
    this.formatExistingValue = typeof formatExistingValue === 'function' ? formatExistingValue : (value) => String(value);
    this.noResultsText = String(noResultsText || 'No matching options');
    this.maxItems = Math.max(1, Number(maxItems) || 100);
    this.fetchOptions = typeof fetchOptions === 'function' ? fetchOptions : null;
    this.fetchDelay = Math.max(0, Number(fetchDelay) || 0);
    this.onSelect = typeof onSelect === 'function' ? onSelect : null;
    this.fetchTimer = null;
    this.fetchToken = 0;
    this.options = [];
    this.filtered = [];
    this.activeIndex = -1;
    this.isOpen = false;
    this.uid = `tt-ac-${++autocompleteCounter}`;
    this.bind();
    this.setOptions(options, { preserveDisplay: true });
    if (this.input.value === '' && this.hidden.value !== '') {
      this.setValue(this.hidden.value, null, { silent: true });
    }
    this.close();
  }

  bind() {
    this.menu.addEventListener('mousedown', (event) => event.preventDefault());
    this.root.addEventListener('click', (event) => {
      const option = event.target.closest?.('[data-autocomplete-option]');
      if (!option || !this.root.contains(option)) return;
      event.preventDefault();
      const index = Number(option.dataset.autocompleteOption);
      if (Number.isInteger(index)) this.selectIndex(index);
    });
    this.input.addEventListener('focus', () => {
      if (this.fetchOptions) this.scheduleFetch({ immediate: true });
      else this.openMenu(true);
    });
    this.input.addEventListener('click', () => {
      if (this.isOpen) return;
      if (this.fetchOptions) this.scheduleFetch();
      else this.openMenu(true);
    });
    this.input.addEventListener('input', () => {
      const raw = String(this.input.value ?? '');
      if (this.hidden.value !== '') {
        const selected = this.options.find((option) => option.value === this.hidden.value);
        if (!selected || raw !== selected.label) {
          this.hidden.value = '';
          this.notify();
        }
      }
      if (this.allowCustom) {
        const custom = raw.trim();
        if (this.hidden.value !== custom) {
          this.hidden.value = custom;
          this.notify();
        }
      }
      if (this.fetchOptions) this.scheduleFetch();
      else this.openMenu(false);
    });
    this.input.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (!this.isOpen) this.openMenu(false);
        if (this.filtered.length) {
          this.activeIndex = Math.min(this.filtered.length - 1, this.activeIndex + 1);
          this.renderMenu();
        }
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (!this.isOpen) this.openMenu(false);
        if (this.filtered.length) {
          this.activeIndex = Math.max(0, this.activeIndex - 1);
          this.renderMenu();
        }
      } else if (event.key === 'Enter') {
        if (this.isOpen && this.activeIndex >= 0 && this.filtered[this.activeIndex]) {
          event.preventDefault();
          this.selectIndex(this.activeIndex);
        }
      } else if (event.key === 'Escape') {
        if (this.isOpen) {
          event.preventDefault();
          this.close();
        }
      } else if (event.key === 'Tab') {
        this.close();
      }
    });
    this.root.addEventListener('focusout', (event) => {
      if (this.root.contains(event.relatedTarget)) return;
      this.normalizeDisplay();
      this.close();
    });
  }

  scheduleFetch({ immediate = false } = {}) {
    if (!this.fetchOptions) return;
    window.clearTimeout(this.fetchTimer);
    const run = async () => {
      const query = String(this.input.value ?? '');
      const token = ++this.fetchToken;
      let rows = [];
      try {
        const result = await this.fetchOptions(query);
        rows = Array.isArray(result) ? result : [];
      } catch (error) {
        rows = [];
      }
      if (token !== this.fetchToken) return;
      this.setOptions(rows, { preserveDisplay: true });
      if (!this.input.disabled) this.openMenu(false);
    };
    if (immediate) run();
    else this.fetchTimer = window.setTimeout(run, this.fetchDelay);
  }

  setAllowCustom(allowCustom) {
    this.allowCustom = Boolean(allowCustom);
    const custom = this.hidden.value || '';
    if (this.allowCustom) {
      this.hidden.value = custom;
    } else if (custom !== '' && !this.options.some((option) => option.value === custom)) {
      this.hidden.value = '';
    }
  }

  setOptions(options = [], { preserveDisplay = false } = {}) {
    this.options = normalizeAutocompleteOptions(options);
    if (this.isOpen) this.renderMenu();
    const current = this.hidden.value;
    if (current !== '') {
      const match = this.options.find((option) => option.value === current);
      if (match) this.input.value = match.label;
      else if (!preserveDisplay || this.input.value === '') this.input.value = this.formatExistingValue(current);
    }
  }

  setValue(value, label = null, { silent = false } = {}) {
    const next = value === null || value === undefined ? '' : String(value);
    const previous = this.hidden.value;
    const previousLabel = String(this.input.value ?? '');
    this.hidden.value = next;
    if (next === '') {
      this.input.value = '';
    } else {
      const match = this.options.find((option) => option.value === next);
      if (match) this.input.value = match.label;
      else if (label !== null && label !== undefined) this.input.value = String(label);
      else if (this.allowCustom) this.input.value = next;
      else if (previous === next && previousLabel !== '') this.input.value = previousLabel;
      else this.input.value = this.formatExistingValue(next);
    }
    this.close();
    if (!silent && previous !== next) this.notify();
  }

  getValue() {
    return String(this.hidden.value ?? '');
  }

  notify() {
    this.hidden.dispatchEvent(new Event('change', { bubbles: true }));
  }

  openMenu(showAll = false) {
    if (this.input.disabled) return;
    const query = String(this.input.value ?? '').trim();
    const selected = this.options.find((option) => option.value === this.hidden.value);
    if (showAll && selected && query === selected.label) {
      this.filtered = this.options.slice(0, this.maxItems);
    } else if (query === '') {
      this.filtered = this.options.slice(0, this.maxItems);
    } else {
      const needle = query.toLowerCase();
      this.filtered = this.options.filter((option) => option.searchText.toLowerCase().includes(needle)).slice(0, this.maxItems);
    }
    this.activeIndex = showAll && selected ? this.filtered.findIndex((option) => option.value === selected.value) : (this.filtered.length ? 0 : -1);
    this.renderMenu();
    this.menu.hidden = false;
    this.isOpen = true;
    this.input.setAttribute('aria-expanded', 'true');
  }

  renderMenu() {
    const activeId = this.isOpen && this.activeIndex >= 0 ? `${this.uid}-opt-${this.activeIndex}` : '';
    if (activeId) this.input.setAttribute('aria-activedescendant', activeId);
    else this.input.removeAttribute('aria-activedescendant');
    if (!this.filtered.length) {
      this.menu.innerHTML = `<div class="list-group-item tt-autocomplete-empty small text-body-secondary">${escapeHtml(this.noResultsText)}</div>`;
      return;
    }
    this.menu.innerHTML = this.filtered.map((option, index) => `<button type="button" class="list-group-item list-group-item-action tt-autocomplete-option${index === this.activeIndex ? ' active' : ''}" id="${escapeHtml(`${this.uid}-opt-${index}`)}" role="option" aria-selected="${option.value === this.hidden.value ? 'true' : 'false'}" data-autocomplete-option="${index}" data-autocomplete-option-value="${escapeHtml(option.value)}"${option.value === this.hidden.value ? ' data-selected="true"' : ''}><span class="tt-autocomplete-option-label">${escapeHtml(option.label)}</span>${option.meta ? `<span class="tt-autocomplete-option-meta">${escapeHtml(option.meta)}</span>` : ''}</button>`).join('');
  }

  selectIndex(index) {
    const option = this.filtered[index];
    if (!option) return;
    this.hidden.value = option.value;
    this.input.value = option.label;
    this.close();
    this.notify();
    if (this.onSelect) this.onSelect(option);
  }

  normalizeDisplay() {
    const value = String(this.hidden.value ?? '');
    if (value === '') {
      if (!this.allowCustom) this.input.value = '';
      return;
    }
    const match = this.options.find((option) => option.value === value);
    this.input.value = match ? match.label : (this.allowCustom ? this.input.value : this.formatExistingValue(value));
  }

  close() {
    this.menu.hidden = true;
    this.isOpen = false;
    this.activeIndex = -1;
    this.input.setAttribute('aria-expanded', 'false');
    this.input.removeAttribute('aria-activedescendant');
  }
}
