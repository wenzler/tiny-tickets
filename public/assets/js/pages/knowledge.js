import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { renderDecoration } from '../ui/decoration.js';
import { renderEmptyState, renderFilterBar, renderChip, renderLinkChip } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';
import { knowledgeAudience as audienceFor, knowledgeAudienceBadge, knowledgeStatusBadge } from '../ui/decorators/knowledge.js';
import { t } from '../i18n/messages.js';

export async function renderKnowledgePage(navCtx) {
  const canCreate = canOperation('knowledge_article', 'create', null, { capabilityFallback: ['app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage'] });
  const shell = renderShell({
    path: '/knowledge', title: t('pages.knowledge.title'), subtitle: t('pages.knowledge.subtitle'),
    actionsHtml: canCreate ? `<button class="btn btn-primary" data-action="new-kb"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.knowledge.newArticle'))}</button>` : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.knowledge.loading'))}</div></div>`,
  });
  const mine = navCtx.query?.mine === '1' || navCtx.query?.mine === 'me';
  const requestedAudience = navCtx.query?.audience;
  const audience = ['internal', 'end_user'].includes(requestedAudience) ? requestedAudience : '';
  const listParams = () => {
    const params = {};
    if (mine) params.mine = '1';
    if (audience) params.audience = audience;
    return params;
  };
  let data;
  try { data = await dataSource.listKnowledge(listParams()); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, t('pages.knowledge.unableLoad')); return; }
  if (!navCtx.isCurrent()) return;
  function render() {
    const items = data.items || [];
    shell.contentEl.innerHTML = `${renderFilterBar({ ariaLabel: t('pages.knowledge.filterAria'), filtersHtml: `      <div class="tt-filter"><label for="kb-mine">${escapeHtml(t('pages.knowledge.authoredBy'))}</label><select class="form-select" id="kb-mine"><option value="">${escapeHtml(t('pages.knowledge.anyone'))}</option><option value="mine"${mine ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.authoredByMe'))}</option></select></div>
      <div class="tt-filter"><label for="kb-audience">${escapeHtml(t('pages.knowledge.audience'))}</label><select class="form-select" id="kb-audience"><option value="">${escapeHtml(t('pages.knowledge.allAudiences'))}</option><option value="internal"${audience === 'internal' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.agentsOnly'))}</option><option value="end_user"${audience === 'end_user' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.endUserHelp'))}</option></select></div>
    ` })}${items.length ? `<section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.knowledge.title'))}"><div class="tt-card-body tt-card-body-flush"><table id="knowledge-table" aria-label="${escapeHtml(t('pages.knowledge.title'))}"></table></div></section>` : renderEmptyState({ title: t('pages.knowledge.empty'), className: 'py-5' })}`;
    if (items.length) {
      initDataTable('#knowledge-table', {
        entityLabel: t('pages.knowledge.title'),
        data: items,
        pagination: items.length > 10,
        search: true,
        rowAttributes: (row) => ({ 'data-knowledge-row': row.id || '' }),
        columns: [{
          field: 'title',
          title: t('pages.knowledge.title'),
          sortable: true,
          formatter: (value, a) => `<div class="tt-change-card" role="button" tabindex="0" data-action="open-kb" data-id="${escapeHtml(a.id)}">
            <div class="tt-change-card-top"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="tt-ticket-number">${escapeHtml(a.reference)}</span>${renderDecoration(knowledgeStatusBadge(a.status))}${renderDecoration(knowledgeAudienceBadge(a))}</div><i class="bi bi-chevron-right text-body-secondary"></i></div>
            <div class="tt-change-card-title">${escapeHtml(a.title)}</div>
            <div class="tt-change-meta"><span>${escapeHtml(a.summary || '')}</span></div>
            ${(a.assets || []).length ? `<div class="tt-asset-chip-list mt-2">${a.assets.map((x) => `${renderChip({ contentHtml: `${escapeHtml(x.ciNumber)} - ${escapeHtml(x.name)}` })}`).join('')}</div>` : ''}
          </div>`,
        }],
      });
    }
  }
  render();
  async function openArticle(id) {
    try {
      const a = await dataSource.getKnowledge(id);
      const fallbackEdit = ['app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.create'];
      const buttons = [];
      if (canOperation('knowledge_article', 'update', a, { capabilityFallback: fallbackEdit }) && !['archived'].includes(a.status)) buttons.push(`<button class="btn btn-sm btn-outline-secondary" data-kb-action="edit">${escapeHtml(t('pages.knowledge.actionEdit'))}</button>`);
      if (inReviewAllowed(a.status) && canOperation('knowledge_article', 'submit_review', a, { capabilityFallback: fallbackEdit })) buttons.push(`<button class="btn btn-sm btn-outline-primary" data-kb-action="submit_review">${escapeHtml(t('pages.knowledge.actionSubmitReview'))}</button>`);
      if (canOperation('knowledge_article', 'publish', a, { capabilityFallback: ['app:tiny_tickets:knowledge.publish'] }) && ['draft','in_review'].includes(a.status)) buttons.push(`<button class="btn btn-sm btn-success" data-kb-action="publish">${escapeHtml(t('pages.knowledge.actionPublish'))}</button>`);
      if (canOperation('knowledge_article', 'archive', a, { capabilityFallback: ['app:tiny_tickets:knowledge.archive'] }) && a.status !== 'archived') buttons.push(`<button class="btn btn-sm btn-outline-danger" data-kb-action="archive">${escapeHtml(t('pages.knowledge.actionArchive'))}</button>`);
      if (canOperation('knowledge_article', 'reopen', a, { capabilityFallback: fallbackEdit }) && a.status === 'archived') buttons.push(`<button class="btn btn-sm btn-outline-secondary" data-kb-action="reopen">${escapeHtml(t('pages.knowledge.actionReopen'))}</button>`);
      const modal = openModal({ title: `${a.reference} - ${a.title}`, size: 'modal-lg', scrollable: true, bodyHtml: `<div class="mb-2 d-flex flex-wrap gap-2">${renderDecoration(knowledgeStatusBadge(a.status))}${renderDecoration(knowledgeAudienceBadge(a))}</div><p class="text-body-secondary">${escapeHtml(a.summary || '')}</p><div class="tt-prose tt-pre-wrap" >${escapeHtml(a.body || '')}</div><div class="mt-3">${(a.assets||[]).map(x=>renderLinkChip({ className: 'me-1', href: `#/${hasCapability('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(x.id)}`, label: `${x.ciNumber} - ${x.name}` })).join('')}</div>${buttons.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${buttons.join('')}</div>` : ''}` });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'knowledge',
        entityId: a.id,
        canUpload: canOperation('knowledge_article', 'upload_attachment', a, { capabilityFallback: ['app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.create'] }),
      }));
      modal.el.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-kb-action]'); if (!b) return;
        const action = b.dataset.kbAction;
        if (action === 'edit') { modal.hide(); openEdit(a); return; }
        try { await dataSource.actionKnowledge(id, { action }); modal.hide(); data = await dataSource.listKnowledge(listParams()); render(); toast(t('pages.knowledge.updatedToast'), { type: 'success' }); } catch (err) { toast(err.message || t('pages.knowledge.actionFailed'), { type: 'danger' }); }
      });
      modal.show();
    } catch (e) { toast(e.message || t('pages.knowledge.openFailed'), { type: 'danger' }); }
  }
  const inReviewAllowed = (s) => ['draft','in_review'].includes(s);
  async function openEdit(a) {
    try {
      const values = { ...a, audience: audienceFor(a), assetIds: a.assetIds || [], tags: Array.isArray(a.tags) ? a.tags.join(', ') : (a.tags || '') };
      const updated = await openFormModal({ title: t('pages.knowledge.editTitle', { reference: a.reference }), formName: 'knowledge', values, submitLabel: t('pages.knowledge.saveArticle'), onSubmit: (v) => dataSource.updateKnowledge(a.id, v) });
      if (updated) { data = await dataSource.listKnowledge(listParams()); render(); toast(t('pages.knowledge.savedToast'), { type: 'success' }); }
    } catch (err) { toast(err.message || t('pages.knowledge.saveFailed'), { type: 'danger' }); }
  }
  shell.contentEl.addEventListener('change', (e) => {
    if (e.target.id !== 'kb-mine' && e.target.id !== 'kb-audience') return;
    const nextMine = shell.contentEl.querySelector('#kb-mine')?.value === 'mine' ? '1' : '';
    const nextAudience = shell.contentEl.querySelector('#kb-audience')?.value || '';
    const q = new URLSearchParams();
    if (nextMine) q.set('mine', '1');
    if (nextAudience) q.set('audience', nextAudience);
    window.location.hash = `#/knowledge${q.toString() ? '?' + q.toString() : ''}`;
  });
  shell.contentEl.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const card = e.target.closest('[data-action="open-kb"]');
    if (!card || e.target !== card) return;
    e.preventDefault();
    openArticle(card.dataset.id);
  });
  shell.app.addEventListener('click', async (e) => {
    if (e.target.closest('[data-action="new-kb"]')) {
      try { const created = await openFormModal({ title: t('pages.knowledge.newArticle'), formName: 'knowledge', values: { category: 'howto', audience: 'internal', assetIds: [] }, submitLabel: t('pages.knowledge.createDraft'), onSubmit: (v) => dataSource.createKnowledge(v) }); if (created) { toast(t('pages.knowledge.createdToast', { reference: created.reference }), { type: 'success' }); data = await dataSource.listKnowledge(listParams()); render(); } } catch (err) { toast(err.message || t('pages.knowledge.createFailed'), { type: 'danger' }); }
      return;
    }
    const card = e.target.closest('[data-action="open-kb"]'); if (card) openArticle(card.dataset.id);
  });
}
