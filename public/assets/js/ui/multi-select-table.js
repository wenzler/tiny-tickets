/**
 * Searchable, paginated multi-select table for large relation pickers.
 * Uses the bundled Bootstrap Table client. Selection is tracked independently
 * of search/pagination so filtering never drops hidden selected rows.
 */
import { initDataTable } from './table.js';
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';

let selectCounter = 0;

export class MultiSelectTableWidget {
  constructor(root, {
    options = [],
    selected = [],
    entityLabel = t('ui.table.entityRecords'),
    searchPlaceholder = t('ui.table.searchPlaceholder'),
    onChange = null,
  } = {}) {
    if (!root) throw new Error('MultiSelectTableWidget requires a root element.');
    this.root = root;
    this.entityLabel = String(entityLabel || t('ui.table.entityRecords'));
    this.searchPlaceholder = String(searchPlaceholder || t('ui.table.searchPlaceholder'));
    this.onChange = typeof onChange === 'function' ? onChange : null;
    this.uid = `tt-ms-${++selectCounter}`;
    this.tableId = `${this.uid}-table`;
    this.options = [];
    this.selected = new Set((Array.isArray(selected) ? selected : []).map(String));
    this.table = null;
    this.rendering = false;
    this.root.innerHTML = `<div class="small text-body-secondary mb-1" data-multiselect-summary></div>
      <div class="tt-multiselect-wrap"><table id="${this.tableId}" aria-label="${String(this.entityLabel).replace(/[<>&"]/g, '')}"></table></div>`;
    this.summary = root.querySelector('[data-multiselect-summary]');
    this.setOptions(options);
  }

  normalizeOptions(options) {
    const list = [];
    const seen = new Set();
    (Array.isArray(options) ? options : []).forEach((option) => {
      if (!option || typeof option !== 'object') return;
      const value = String(option.value ?? option.id ?? '');
      if (value === '' || seen.has(value)) return;
      seen.add(value);
      list.push({
        value,
        label: String(option.label ?? option.name ?? value),
        meta: String(option.meta ?? option.group ?? ''),
        raw: option.raw ?? option,
      });
    });
    this.selected.forEach((value) => {
      if (seen.has(value)) return;
      seen.add(value);
      list.push({
        value,
        label: t('ui.formRenderer.existingValue', { value }),
        meta: '',
        raw: { id: value, label: value },
      });
    });
    return list;
  }

  setOptions(options = []) {
    this.options = this.normalizeOptions(options);
    this.render();
  }

  render() {
    const rows = this.options.map((option) => ({
      id: option.value,
      value: option.value,
      label: option.label,
      meta: option.meta,
    }));
    const columns = [
      { checkbox: true },
      { field: 'label', title: t('ui.formRenderer.selectionLabel'), sortable: true, formatter: (value) => escapeHtml(String(value ?? '')) },
    ];
    if (this.options.some((option) => option.meta)) {
      columns.push({ field: 'meta', title: t('ui.formRenderer.selectionDetails'), sortable: true, formatter: (value) => escapeHtml(String(value ?? '')) });
    }
    this.rendering = true;
    this.table = initDataTable(`#${this.tableId}`, {
      columns,
      data: rows,
      pagination: rows.length > 8,
      pageSize: 8,
      pageList: [8, 25, 50],
      search: true,
      searchPlaceholder: this.searchPlaceholder,
      entityLabel: this.entityLabel,
      tableClass: 'tt-multiselect-table',
      rowAttributes: (row) => ({ 'data-multiselect-row': row.id, 'data-multiselect-value': row.value }),
      onLoadSuccess: () => this.applyChecks(),
    });
    this.bindTableEvents();
    this.applyChecks();
    this.rendering = false;
    this.updateSummary();
  }

  bindTableEvents() {
    if (!this.table) return;
    this.table.off('.ttMultiSelect');
    this.table.on('check.bs.table.ttMultiSelect', (event, row) => {
      if (this.rendering || !row) return;
      this.selected.add(String(row.value ?? row.id ?? ''));
      this.selectionChanged();
    });
    this.table.on('uncheck.bs.table.ttMultiSelect', (event, row) => {
      if (this.rendering || !row) return;
      this.selected.delete(String(row.value ?? row.id ?? ''));
      this.selectionChanged();
    });
    this.table.on('check-all.bs.table.ttMultiSelect', (event, rows) => {
      if (this.rendering) return;
      (Array.isArray(rows) ? rows : this.table.bootstrapTable('getData')).forEach((row) => {
        if (row) this.selected.add(String(row.value ?? row.id ?? ''));
      });
      this.selectionChanged();
    });
    this.table.on('uncheck-all.bs.table.ttMultiSelect', (event, rows) => {
      if (this.rendering) return;
      (Array.isArray(rows) ? rows : this.table.bootstrapTable('getData')).forEach((row) => {
        if (row) this.selected.delete(String(row.value ?? row.id ?? ''));
      });
      this.selectionChanged();
    });
    this.table.on('post-body.bs.table.ttMultiSelect', () => {
      if (!this.rendering) this.applyChecks();
    });
  }

  applyChecks() {
    if (!this.table) return;
    const previous = this.rendering;
    this.rendering = true;
    try {
      this.table.bootstrapTable('uncheckAll');
      if (this.selected.size) {
        this.table.bootstrapTable('checkBy', { field: 'id', values: Array.from(this.selected) });
      }
    } catch (error) {
      /* table not initialized yet */
    }
    this.rendering = previous;
  }

  selectionChanged() {
    this.updateSummary();
    if (this.onChange) this.onChange(this.getValue());
    this.root.dispatchEvent(new Event('change', { bubbles: true }));
  }

  updateSummary() {
    if (!this.summary) return;
    this.summary.textContent = t('ui.formRenderer.selectedCount', { count: String(this.selected.size) });
  }

  setSelected(selected = []) {
    this.selected = new Set((Array.isArray(selected) ? selected : []).map(String));
    this.applyChecks();
    this.updateSummary();
  }

  getValue() {
    const out = [];
    this.options.forEach((option) => {
      if (this.selected.has(option.value)) out.push(option.value);
    });
    this.selected.forEach((value) => {
      if (!out.includes(value)) out.push(value);
    });
    return out;
  }
}
