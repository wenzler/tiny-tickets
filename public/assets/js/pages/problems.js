import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderProblemsPage(navCtx) {
  const canCreate = store.can('app:tiny_tickets:problems.create') || store.can('app:tiny_tickets:problems.manage');
  const shell = renderShell({
    path: '/problems', title: 'Problems', subtitle: 'Problem management, known errors, workarounds and root causes.',
    actionsHtml: canCreate ? '<button type="button" class="btn btn-primary" data-action="new-problem"><i class="bi bi-plus-lg me-1"></i>New problem</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading problems…</div></div>',
  });
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  let data;
  try { data = await dataSource.listProblems(openedBy === 'me' ? { openedBy: 'me' } : {}); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load problems'); return; }
  if (!navCtx.isCurrent()) return;
  const activeTab = navCtx.query?.tab || 'open';
  const renderTab = (key) => {
    const rows = data[key] || [];
    return rows.length ? rows.map((p) => `
      <a class="tt-change-card" href="#/problems/${encodeURIComponent(p.id)}">
        <div class="tt-change-card-top"><div class="d-flex flex-wrap gap-2 align-items-center">
          <span class="tt-ticket-number">${escapeHtml(p.reference)}</span>
          ${badge(p.status.replace(/_/g, ' '), p.status === 'known_error' ? 'warning' : p.status === 'resolved' || p.status === 'closed' ? 'success' : 'info', 'bi-life-preserver')}
          ${badge(p.priorityLabel, 'secondary', 'bi-flag')}
        </div><i class="bi bi-chevron-right text-body-secondary"></i></div>
        <div class="tt-change-card-title">${escapeHtml(p.title)}</div>
        <div class="tt-change-meta"><span>${escapeHtml(p.description || '')}</span></div>
        ${p.workaround ? `<div class="tt-change-reason"><strong>Workaround:</strong> ${escapeHtml(p.workaround)}</div>` : ''}
        ${(p.assets || []).length ? `<div class="tt-asset-chip-list mt-2">${p.assets.map((a) => `<span class="tt-chip">${escapeHtml(a.ciNumber)} · ${escapeHtml(a.name)}</span>`).join('')}</div>` : ''}
      </a>`).join('') : '<div class="tt-empty text-center py-5">No problems in this view.</div>';
  };
  const tabs = [['open', 'Open', data.counts?.open || 0], ['knownErrors', 'Known errors', data.counts?.knownErrors || 0], ['past', 'Past', data.counts?.past || 0]].map(([k, l, n]) => `<button class="tt-change-tab${activeTab === k ? ' active' : ''}" data-problem-tab="${k}">${l} <span class="tt-change-tab-count">${n}</span></button>`).join('');
  shell.contentEl.innerHTML = `<div class="tt-filter-bar" role="search" aria-label="Filter problems">
      <div class="tt-filter">
        <label for="problems-opened-by">Opened by</label>
        <select class="form-select" id="problems-opened-by">
          <option value="">Anyone</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option>
        </select>
      </div>
    </div><div class="tt-change-tabs" role="tablist">${tabs}</div><div class="tt-change-list">${renderTab(activeTab)}</div>`;
  shell.contentEl.addEventListener('click', (e) => { const b = e.target.closest('[data-problem-tab]'); if (!b) return; const q = new URLSearchParams(); if (b.dataset.problemTab) q.set('tab', b.dataset.problemTab); if (openedBy === 'me') q.set('openedBy', 'me'); window.location.hash = `#/problems${q.toString() ? '?' + q.toString() : ''}`; window.dispatchEvent(new HashChangeEvent('hashchange')); });
  shell.contentEl.addEventListener('change', (e) => { if (e.target.id !== 'problems-opened-by') return; const q = new URLSearchParams(); if (activeTab) q.set('tab', activeTab); if (e.target.value === 'me') q.set('openedBy', 'me'); window.location.hash = `#/problems${q.toString() ? '?' + q.toString() : ''}`; });
  shell.app.addEventListener('click', async (e) => {
    if (!e.target.closest('[data-action="new-problem"]')) return;
    try {
      const created = await openFormModal({ title: 'New problem', formName: 'problem', values: { category: 'other', priority: 'medium', assetIds: [] }, submitLabel: 'Create problem', onSubmit: (v) => dataSource.createProblem(v) });
      if (created) { toast(`${created.reference} created.`, { type: 'success', title: 'Problem created' }); window.location.hash = `#/problems/${encodeURIComponent(created.id)}`; }
    } catch (err) { toast(err.message || 'Unable to create problem.', { type: 'danger', title: 'Create failed' }); }
  });
}
