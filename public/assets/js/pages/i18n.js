/**
 * Installation translation editor. Master administrators can inspect every
 * browser message key, see missing/stub/placeholder-mismatch states and fill
 * values directly in the static locale catalogs. User-generated data is never
 * part of these catalogs.
 */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { renderFilterBar, renderStatCard, renderAlert, renderCardHead } from '../ui/components.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { t } from '../i18n/messages.js';

const PAGE_SIZE = 100;
const LOCALES = ['en', 'de', 'ru'];

function stateBadge(state, locale) {
  if (state === 'ok') return '';
  const labelKey = state === 'missing' ? 'pages.i18n.stateMissing' : state === 'stub' ? 'pages.i18n.stateStub' : 'pages.i18n.stateMismatch';
  const tone = state === 'missing' ? 'danger' : state === 'stub' ? 'warning' : 'danger';
  return badge(t(labelKey), tone, 'bi-exclamation-triangle');
}

export async function renderI18nPage(navCtx) {
  const shell = renderShell({
    path: '/admin/i18n',
    title: t('pages.i18n.title'),
    subtitle: t('pages.i18n.subtitle'),
    actionsHtml: `<button type="button" class="btn btn-outline-secondary" data-i18n-reload><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.i18n.reload'))}</button>
      <button type="button" class="btn btn-primary" data-i18n-save disabled><i class="bi bi-save me-1" aria-hidden="true"></i><span>${escapeHtml(t('pages.i18n.save'))}</span></button>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.i18n.saving'))}</div></div>`,
  });

  let data = null;
  let query = { search: '', filter: 'all' };
  let page = 1;
  let dirty = { en: {}, de: {}, ru: {} };

  function dirtyCount() {
    return LOCALES.reduce((sum, locale) => sum + Object.keys(dirty[locale]).length, 0);
  }

  function canUpdateCatalog() {
    if (!data) return false;
    return canOperation('core_i18n', 'update', data, { capabilityFallback: ['core:admin.i18n'] });
  }

  function updateSaveButton() {
    const save = shell.actionsEl.querySelector('[data-i18n-save]');
    const count = dirtyCount();
    if (!save) return;
    save.disabled = count === 0 || !canUpdateCatalog();
    const label = count ? `${t('pages.i18n.save')} (${t('pages.i18n.unsaved', { count })})` : t('pages.i18n.save');
    const span = save.querySelector('span');
    if (span) span.textContent = label;
  }

  function filteredKeys() {
    const needle = query.search.trim().toLowerCase();
    return (data.keys || []).filter((entry) => {
      if (needle) {
        const haystack = `${entry.key} ${LOCALES.map((locale) => entry.values[locale] || '').join(' ')}`.toLowerCase();
        if (!haystack.includes(needle)) return false;
      }
      const states = LOCALES.filter((locale) => locale !== 'en').map((locale) => entry.states[locale]);
      if (query.filter === 'gaps') return states.some((state) => state !== 'ok');
      if (query.filter === 'missing') return states.includes('missing');
      if (query.filter === 'stub') return states.includes('stub');
      if (query.filter === 'mismatch') return states.includes('mismatch');
      return true;
    });
  }

  function statsCardsHtml() {
    const total = data.stats.en?.total ?? (data.keys || []).length;
    const cards = [renderStatCard({ tone: 'primary', icon: 'bi-key', label: t('pages.i18n.total'), value: total, columnClass: 'col-6 col-xl-3' })];
    for (const locale of ['de', 'ru']) {
      const stats = data.stats[locale] || {};
      cards.push(renderStatCard({
        tone: (stats.missing || stats.stub || stats.mismatch) ? 'warning' : 'success',
        icon: 'bi-translate',
        label: t(`pages.i18n.${locale}`),
        value: `${(stats.total || total) - (stats.missing || 0) - (stats.stub || 0) - (stats.mismatch || 0)} / ${stats.total || total}`,
        hint: `${t('pages.i18n.missingCount')}: ${stats.missing || 0} - ${t('pages.i18n.stubCount')}: ${stats.stub || 0} - ${t('pages.i18n.mismatchCount')}: ${stats.mismatch || 0}`,
        columnClass: 'col-6 col-xl-3',
      }));
    }
    return `<div class="row g-3 mb-3">${cards.join('')}</div>`;
  }

  function tableHtml() {
    const rows = filteredKeys();
    const pages = Math.max(1, Math.ceil(rows.length / PAGE_SIZE));
    page = Math.min(Math.max(1, page), pages);
    const start = (page - 1) * PAGE_SIZE;
    const visible = rows.slice(start, start + PAGE_SIZE);
    const header = `<thead><tr>
      <th scope="col">${escapeHtml(t('pages.i18n.key'))}</th>
      ${LOCALES.map((locale) => `<th scope="col">${escapeHtml(t(`pages.i18n.${locale}`))}</th>`).join('')}
      <th scope="col">${escapeHtml(t('pages.i18n.status'))}</th>
    </tr></thead>`;
    const body = visible.length ? visible.map((entry) => {
      const cells = LOCALES.map((locale) => {
        const value = dirty[locale][entry.key] !== undefined ? dirty[locale][entry.key] : (entry.values[locale] || '');
        const state = entry.states[locale] || 'ok';
        const placeholder = locale === 'en' ? '' : (entry.values.en || '');
        return `<td><input class="form-control form-control-sm ${state === 'mismatch' ? 'is-invalid' : ''}" data-i18n-input data-locale="${locale}" data-key="${escapeHtml(entry.key)}" value="${escapeHtml(value)}" placeholder="${escapeHtml(placeholder)}" aria-label="${escapeHtml(`${entry.key} ${locale}`)}"${canUpdateCatalog() ? '' : ' disabled'}>${state !== 'ok' && locale !== 'en' ? `<div class="mt-1">${stateBadge(state, locale)}</div>` : ''}</td>`;
      }).join('');
      const states = LOCALES.filter((locale) => locale !== 'en').map((locale) => entry.states[locale]).filter((state) => state !== 'ok');
      const status = states.length ? states.map((state) => stateBadge(state)).join(' ') : badge(t('pages.i18n.stateOk'), 'success', 'bi-check2');
      return `<tr data-i18n-row="${escapeHtml(entry.key)}"><td><span class="tt-mono small">${escapeHtml(entry.key)}</span></td>${cells}<td>${status}</td></tr>`;
    }).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-4">${escapeHtml(t('pages.i18n.empty'))}</td></tr>`;
    const from = rows.length ? start + 1 : 0;
    const to = Math.min(start + PAGE_SIZE, rows.length);
    const pager = `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
      <span class="small text-body-secondary">${escapeHtml(t('pages.i18n.pageInfo', { from, to, total: rows.length }))}</span>
      <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-i18n-page="prev"${page <= 1 ? ' disabled' : ''}>${escapeHtml(t('pages.i18n.prev'))}</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-i18n-page="next"${page >= pages ? ' disabled' : ''}>${escapeHtml(t('pages.i18n.next'))}</button>
      </div>
    </div>`;
    return `<div class="table-responsive"><table class="table table-sm align-middle mb-0 tt-table" data-i18n-table>${header}<tbody>${body}</tbody></table></div>${pager}`;
  }

  function render() {
    if (!navCtx.isCurrent()) return;
    const filter = renderFilterBar({
      ariaLabel: t('pages.i18n.title'),
      filtersHtml: `<div class="tt-filter">
          <label for="i18n-search">${escapeHtml(t('pages.i18n.searchPlaceholder'))}</label>
          <input class="form-control" id="i18n-search" type="search" value="${escapeHtml(query.search)}" placeholder="${escapeHtml(t('pages.i18n.searchPlaceholder'))}">
        </div>
        <div class="tt-filter">
          <label for="i18n-filter">${escapeHtml(t('pages.i18n.status'))}</label>
          <select class="form-select" id="i18n-filter">
            ${[['all', 'pages.i18n.filterAll'], ['gaps', 'pages.i18n.filterGaps'], ['missing', 'pages.i18n.filterMissing'], ['stub', 'pages.i18n.filterStub'], ['mismatch', 'pages.i18n.filterMismatch']].map(([value, key]) => `<option value="${value}"${query.filter === value ? ' selected' : ''}>${escapeHtml(t(key))}</option>`).join('')}
          </select>
        </div>`,
    });
    shell.contentEl.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-translate', contentHtml: `<div>${escapeHtml(t('pages.i18n.subtitle'))}</div>` })}
      ${statsCardsHtml()}
      ${filter}
      <section class="tt-card tt-table-card">
        ${renderCardHead({ titleHtml: `<i class="bi bi-list-check" aria-hidden="true"></i>${escapeHtml(t('pages.i18n.title'))}` })}
        <div class="tt-card-body tt-card-body-flush">${tableHtml()}</div>
      </section>`;
    bind();
    updateSaveButton();
  }

  function bind() {
    shell.contentEl.querySelector('#i18n-search')?.addEventListener('input', (event) => {
      query.search = event.target.value || '';
      page = 1;
      render();
      const input = shell.contentEl.querySelector('#i18n-search');
      if (input) { input.focus(); input.setSelectionRange(input.value.length, input.value.length); }
    });
    shell.contentEl.querySelector('#i18n-filter')?.addEventListener('change', (event) => {
      query.filter = event.target.value || 'all';
      page = 1;
      render();
    });
    shell.contentEl.querySelectorAll('[data-i18n-page]').forEach((button) => {
      button.addEventListener('click', () => {
        page += button.dataset.i18nPage === 'next' ? 1 : -1;
        render();
      });
    });
    shell.contentEl.querySelectorAll('[data-i18n-input]').forEach((input) => {
      input.addEventListener('input', () => {
        const locale = input.dataset.locale;
        const key = input.dataset.key;
        if (LOCALES.includes(locale)) dirty[locale][key] = input.value;
        updateSaveButton();
      });
    });
  }

  async function load() {
    try {
      data = await dataSource.getI18nCatalog();
      if (!navCtx.isCurrent()) return;
      dirty = { en: {}, de: {}, ru: {} };
      render();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.i18n.unableLoad'));
    }
  }

  async function save() {
    const saveButton = shell.actionsEl.querySelector('[data-i18n-save]');
    const count = dirtyCount();
    if (!count) return;
    if (saveButton) {
      saveButton.disabled = true;
        const label = saveButton.querySelector('span');
      if (label) label.textContent = t('pages.i18n.saving');
    }
    try {
      for (const locale of LOCALES) {
        const translations = dirty[locale];
        if (Object.keys(translations).length) {
          await dataSource.updateI18nLocale(locale, translations);
        }
      }
      toast(t('pages.i18n.saved'), { type: 'success' });
      await load();
    } catch (error) {
      toast(error.message || t('pages.i18n.saveFailed'), { type: 'danger', title: t('pages.i18n.saveFailed') });
      if (saveButton) saveButton.disabled = false;
    }
  }

  shell.actionsEl.querySelector('[data-i18n-save]')?.addEventListener('click', save);
  shell.actionsEl.querySelector('[data-i18n-reload]')?.addEventListener('click', load);
  await load();
}
