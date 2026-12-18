import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';

export async function renderKnowledgePage(navCtx) {
  const canCreate = store.can('app:tiny_tickets:knowledge.create') || store.can('app:tiny_tickets:knowledge.manage');
  const shell = renderShell({
    path: '/knowledge', title: 'Knowledge base', subtitle: 'KCS articles, known-error workarounds and service coverage.',
    actionsHtml: canCreate ? '<button class="btn btn-primary" data-action="new-kb"><i class="bi bi-plus-lg me-1"></i>New article</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading knowledge…</div></div>',
  });
  const mine = navCtx.query?.mine === '1' || navCtx.query?.mine === 'me';
  let data;
  try { data = await dataSource.listKnowledge(mine ? { mine: '1' } : {}); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load knowledge'); return; }
  if (!navCtx.isCurrent()) return;
  const color = (s) => ({ published: 'success', archived: 'secondary', in_review: 'warning' }[s] || 'info');
  function render() {
    const items = data.items || [];
    shell.contentEl.innerHTML = `<div class="tt-filter-bar" role="search" aria-label="Filter knowledge"><div class="tt-filter"><label for="kb-mine">Authored by</label><select class="form-select" id="kb-mine"><option value="">Anyone</option><option value="mine"${mine ? ' selected' : ''}>Authored by me</option></select></div></div>${items.length ? `<div class="tt-change-list">${items.map((a) => `
      <div class="tt-change-card" role="button" tabindex="0" data-action="open-kb" data-id="${escapeHtml(a.id)}">
        <div class="tt-change-card-top"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="tt-ticket-number">${escapeHtml(a.reference)}</span>${badge(a.status.replace(/_/g,' '), color(a.status), 'bi-journal-bookmark')}</div><i class="bi bi-chevron-right text-body-secondary"></i></div>
        <div class="tt-change-card-title">${escapeHtml(a.title)}</div>
        <div class="tt-change-meta"><span>${escapeHtml(a.summary || '')}</span></div>
        ${(a.assets || []).length ? `<div class="tt-asset-chip-list mt-2">${a.assets.map((x) => `<span class="tt-chip">${escapeHtml(x.ciNumber)} · ${escapeHtml(x.name)}</span>`).join('')}</div>` : ''}
      </div>`).join('')}</div>` : '<div class="tt-empty text-center py-5">No knowledge articles.</div>'}`;
  }
  render();
  async function openArticle(id) {
    try {
      const a = await dataSource.getKnowledge(id);
      const canManage = store.can('app:tiny_tickets:knowledge.manage') || store.can('app:tiny_tickets:knowledge.create');
      const buttons = [];
      if (canManage && !['archived'].includes(a.status)) buttons.push('<button class="btn btn-sm btn-outline-secondary" data-kb-action="edit">Edit</button>');
      if (inReviewAllowed(a.status) && canManage) buttons.push('<button class="btn btn-sm btn-outline-primary" data-kb-action="submit_review">Submit for review</button>');
      if (store.can('app:tiny_tickets:knowledge.publish') && ['draft','in_review'].includes(a.status)) buttons.push('<button class="btn btn-sm btn-success" data-kb-action="publish">Publish</button>');
      if (store.can('app:tiny_tickets:knowledge.archive') && a.status !== 'archived') buttons.push('<button class="btn btn-sm btn-outline-danger" data-kb-action="archive">Archive</button>');
      if (store.can('app:tiny_tickets:knowledge.archive') && a.status === 'archived') buttons.push('<button class="btn btn-sm btn-outline-secondary" data-kb-action="reopen">Reopen</button>');
      const modal = openModal({ title: `${a.reference} — ${a.title}`, size: 'modal-lg', scrollable: true, bodyHtml: `<div class="mb-2">${badge(a.status.replace(/_/g,' '), color(a.status), 'bi-journal-bookmark')}</div><p class="text-body-secondary">${escapeHtml(a.summary || '')}</p><div class="tt-prose" style="white-space:pre-wrap">${escapeHtml(a.body || '')}</div><div class="mt-3">${(a.assets||[]).map(x=>`<a class="tt-chip me-1" href="#/${store.can('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(x.id)}">${escapeHtml(x.ciNumber)} · ${escapeHtml(x.name)}</a>`).join('')}</div>${buttons.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${buttons.join('')}</div>` : ''}` });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'knowledge',
        entityId: a.id,
        canUpload: store.can('app:tiny_tickets:knowledge.manage') || store.can('app:tiny_tickets:knowledge.create'),
      }));
      modal.el.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-kb-action]'); if (!b) return;
        const action = b.dataset.kbAction;
        if (action === 'edit') { modal.hide(); openEdit(a); return; }
        try { await dataSource.actionKnowledge(id, { action }); modal.hide(); data = await dataSource.listKnowledge(mine ? { mine: '1' } : {}); render(); toast('Article updated.', { type: 'success' }); } catch (err) { toast(err.message || 'Action failed.', { type: 'danger' }); }
      });
      modal.show();
    } catch (e) { toast(e.message || 'Unable to open article.', { type: 'danger' }); }
  }
  const inReviewAllowed = (s) => ['draft','in_review'].includes(s);
  async function openEdit(a) {
    try {
      const values = { ...a, assetIds: a.assetIds || [], tags: Array.isArray(a.tags) ? a.tags.join(', ') : (a.tags || '') };
      const updated = await openFormModal({ title: `Edit ${a.reference}`, formName: 'knowledge', values, submitLabel: 'Save article', onSubmit: (v) => dataSource.updateKnowledge(a.id, v) });
      if (updated) { data = await dataSource.listKnowledge(mine ? { mine: '1' } : {}); render(); toast('Article saved.', { type: 'success' }); }
    } catch (err) { toast(err.message || 'Unable to save article.', { type: 'danger' }); }
  }
  shell.contentEl.addEventListener('change', (e) => { if (e.target.id !== 'kb-mine') return; window.location.hash = e.target.value === 'mine' ? '#/knowledge?mine=1' : '#/knowledge'; });
  shell.app.addEventListener('click', async (e) => {
    if (e.target.closest('[data-action="new-kb"]')) {
      try { const created = await openFormModal({ title: 'New knowledge article', formName: 'knowledge', values: { category: 'howto', assetIds: [] }, submitLabel: 'Create draft', onSubmit: (v) => dataSource.createKnowledge(v) }); if (created) { toast(`${created.reference} drafted.`, { type: 'success' }); data = await dataSource.listKnowledge(mine ? { mine: '1' } : {}); render(); } } catch (err) { toast(err.message || 'Unable to create article.', { type: 'danger' }); }
      return;
    }
    const card = e.target.closest('[data-action="open-kb"]'); if (card) openArticle(card.dataset.id);
  });
}
