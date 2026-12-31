import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal, openModal } from '../modal.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { createAttachmentsPanel } from '../attachments.js';
import { renderDecoration } from '../decoration.js';
import { renderEmptyState, renderFilterBar, renderChip, renderLinkChip } from '../components.js';
import { initDataTable } from '../table.js';
import { knowledgeAudience as audienceFor, knowledgeAudienceBadge, knowledgeStatusBadge } from '../decorators/knowledge.js';
import { t } from '../../i18n/messages.js';

const FEEDBACK_FALLBACK = ['app:tiny_tickets:knowledge.viewPublished', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage'];
const VERSION_FALLBACK = ['app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.publish', 'app:tiny_tickets:knowledge.archive'];

function reviewStateLabel(state) {
  return t(`pages.knowledge.reviewState.${state || 'none'}`);
}

function reviewBadgeHtml(a) {
  if (!a || a.status !== 'published' || !['overdue', 'due_soon', 'ok'].includes(a.reviewState)) return '';
  const tone = a.reviewState === 'overdue' ? 'danger' : (a.reviewState === 'due_soon' ? 'warning' : 'success');
  const icon = a.reviewState === 'overdue' ? 'bi-exclamation-triangle' : (a.reviewState === 'due_soon' ? 'bi-clock-history' : 'bi-calendar-check');
  return `<span data-kb-review-state="${escapeHtml(a.reviewState)}">${renderChip({ contentHtml: `<i class="bi ${icon}" aria-hidden="true"></i>${escapeHtml(reviewStateLabel(a.reviewState))}` })}</span>`;
}

function feedbackSummaryHtml(summary, { includeComments = false } = {}) {
  const data = summary && typeof summary === 'object' ? summary : { total: 0, helpful: 0, notHelpful: 0, helpfulPercent: null, comments: 0 };
  const total = Number(data.total || 0);
  const percent = data.helpfulPercent;
  const comments = data.comments;
  const commentsHtml = includeComments && Array.isArray(comments) && comments.length
    ? `<div class="mt-2" data-kb-feedback-comments>${comments.map((row) => `<div class="border rounded p-2 mb-2 small" data-kb-feedback-comment-row>
        <div class="fw-semibold">${escapeHtml(row.submittedByName || t('pages.knowledge.anonymousReader'))} - ${escapeHtml(row.helpful ? t('pages.knowledge.helpfulYes') : t('pages.knowledge.helpfulNo'))}</div>
        <div>${escapeHtml(row.comment || '')}</div>
      </div>`).join('')}</div>`
    : '';
  return `<div data-kb-feedback-summary>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      ${renderChip({ contentHtml: `<i class="bi bi-hand-thumbs-up" aria-hidden="true"></i>${escapeHtml(total > 0 && percent !== null && percent !== undefined ? t('pages.knowledge.helpfulSummary', { percent: String(percent), helpful: String(data.helpful || 0), total: String(total) }) : t('pages.knowledge.noFeedback'))}` })}
      ${total > 0 ? renderChip({ contentHtml: `${escapeHtml(t('pages.knowledge.notHelpfulCount', { count: String(data.notHelpful || 0) }))}` }) : ''}
    </div>
    ${commentsHtml}
  </div>`;
}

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
  const requestedReview = navCtx.query?.reviewStatus;
  const reviewStatus = ['overdue', 'due_soon', 'none'].includes(requestedReview) ? requestedReview : '';
  const listParams = () => {
    const params = {};
    if (mine) params.mine = '1';
    if (audience) params.audience = audience;
    if (reviewStatus) params.reviewStatus = reviewStatus;
    return params;
  };
  let data;
  try { data = await dataSource.listKnowledge(listParams()); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, t('pages.knowledge.unableLoad')); return; }
  if (!navCtx.isCurrent()) return;
  function render() {
    const items = data.items || [];
    const counts = data.counts || {};
    shell.contentEl.innerHTML = `${renderFilterBar({ ariaLabel: t('pages.knowledge.filterAria'), filtersHtml: `      <div class="tt-filter"><label for="kb-mine">${escapeHtml(t('pages.knowledge.authoredBy'))}</label><select class="form-select" id="kb-mine"><option value="">${escapeHtml(t('pages.knowledge.anyone'))}</option><option value="mine"${mine ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.authoredByMe'))}</option></select></div>
      <div class="tt-filter"><label for="kb-audience">${escapeHtml(t('pages.knowledge.audience'))}</label><select class="form-select" id="kb-audience"><option value="">${escapeHtml(t('pages.knowledge.allAudiences'))}</option><option value="internal"${audience === 'internal' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.agentsOnly'))}</option><option value="end_user"${audience === 'end_user' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.endUserHelp'))}</option></select></div>
      <div class="tt-filter"><label for="kb-review">${escapeHtml(t('pages.knowledge.reviewFilter'))}</label><select class="form-select" id="kb-review"><option value="">${escapeHtml(t('pages.knowledge.allReviews'))}</option><option value="overdue"${reviewStatus === 'overdue' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.reviewState.overdue'))}</option><option value="due_soon"${reviewStatus === 'due_soon' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.reviewState.due_soon'))}</option><option value="none"${reviewStatus === 'none' ? ' selected' : ''}>${escapeHtml(t('pages.knowledge.reviewState.none'))}</option></select></div>
    ` })}${Number(counts.reviewDue || 0) > 0 ? `<div class="alert alert-warning d-flex flex-wrap gap-2 align-items-center mb-3" data-kb-review-alert><i class="bi bi-calendar-x" aria-hidden="true"></i><span>${escapeHtml(t('pages.knowledge.reviewDueAlert', { overdue: String(counts.staleReviews || 0), dueSoon: String(counts.dueSoon || 0) }))}</span></div>` : ''}${items.length ? `<section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.knowledge.title'))}"><div class="tt-card-body tt-card-body-flush"><table id="knowledge-table" aria-label="${escapeHtml(t('pages.knowledge.title'))}"></table></div></section>` : renderEmptyState({ title: t('pages.knowledge.empty'), className: 'py-5' })}`;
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
            <div class="tt-change-card-top"><div class="d-flex flex-wrap gap-2 align-items-center"><span class="tt-ticket-number">${escapeHtml(a.reference)}</span>${renderDecoration(knowledgeStatusBadge(a.status))}${renderDecoration(knowledgeAudienceBadge(a))}${reviewBadgeHtml(a)}</div><i class="bi bi-chevron-right text-body-secondary"></i></div>
            <div class="tt-change-card-title">${escapeHtml(a.title)}</div>
            <div class="tt-change-meta"><span>${escapeHtml(a.summary || '')}</span></div>
            <div class="tt-change-meta d-flex flex-wrap gap-2 align-items-center mt-1" data-knowledge-card-feedback>
              <span class="small text-body-secondary">${escapeHtml(t('pages.knowledge.helpfulCardSummary', { percent: a.feedbackSummary?.helpfulPercent !== null && a.feedbackSummary?.helpfulPercent !== undefined ? String(a.feedbackSummary.helpfulPercent) : '-', total: String(a.feedbackSummary?.total ?? 0), linked: String(a.linkedIncidentCount ?? 0) }))}</span>
              ${a.reviewDueAt ? `<span class="small text-body-secondary">${escapeHtml(t('pages.knowledge.reviewDueOn', { date: String(a.reviewDueAt).slice(0, 10) }))}</span>` : ''}
            </div>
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
      if (canOperation('knowledge_article', 'mark_reviewed', a, { capabilityFallback: ['app:tiny_tickets:knowledge.manage'] }) && a.status !== 'archived') buttons.push(`<button class="btn btn-sm btn-outline-primary" data-kb-action="mark_reviewed"><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.actionMarkReviewed'))}</button>`);
      const canSeeVersions = canOperation('knowledge_article', 'view_versions', a, { capabilityFallback: VERSION_FALLBACK });
      if (canSeeVersions) buttons.push(`<button class="btn btn-sm btn-outline-secondary" data-kb-action="history"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.actionHistory', { count: String(a.versionCount ?? 0) }))}</button>`);
      const canFeedback = canOperation('knowledge_article', 'feedback', a, { capabilityFallback: FEEDBACK_FALLBACK }) && a.status === 'published';
      const metaRows = [
        [t('pages.knowledge.ownerLabel'), escapeHtml(a.ownerName || a.ownerId || '-')],
        [t('pages.knowledge.reviewCadenceLabel'), Number(a.reviewIntervalDays ?? 0) > 0 ? escapeHtml(t('pages.knowledge.everyDays', { days: String(a.reviewIntervalDays) })) : escapeHtml(t('pages.knowledge.noAutomaticReview'))],
        [t('pages.knowledge.reviewDueLabel'), a.reviewDueAt ? `${escapeHtml(String(a.reviewDueAt).slice(0, 10))}${a.reviewState ? ` - ${escapeHtml(reviewStateLabel(a.reviewState))}` : ''}` : '-'],
        [t('pages.knowledge.lastReviewedLabel'), a.lastReviewedAt ? escapeHtml(String(a.lastReviewedAt).slice(0, 10)) : '-'],
        [t('pages.knowledge.linkedIncidentsLabel'), escapeHtml(String(a.linkedIncidentCount ?? 0))],
      ].map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd class="fw-normal">${value}</dd></div>`).join('');
      const feedbackHtml = canFeedback
        ? `<div class="border rounded p-3 mt-3" data-kb-feedback-box>
            <div class="fw-semibold mb-2">${escapeHtml(t('pages.knowledge.feedbackQuestion'))}</div>
            <div class="d-flex flex-wrap gap-2 mb-2">
              <button type="button" class="btn btn-sm btn-outline-success" data-kb-feedback="true"><i class="bi bi-hand-thumbs-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.helpfulYes'))}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-kb-feedback="false"><i class="bi bi-hand-thumbs-down me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.helpfulNo'))}</button>
            </div>
            <label class="form-label small text-body-secondary" for="kb-feedback-comment">${escapeHtml(t('pages.knowledge.feedbackCommentLabel'))}</label>
            <textarea class="form-control form-control-sm" id="kb-feedback-comment" data-kb-feedback-comment rows="2" maxlength="1000" placeholder="${escapeHtml(t('pages.knowledge.feedbackCommentPlaceholder'))}"></textarea>
          </div>`
        : '';
      const publicLinkHtml = a.feedbackToken
        ? `<div class="mt-2"><a class="small" target="_blank" rel="noopener" data-kb-public-feedback-link href="#/knowledge-feedback?token=${encodeURIComponent(a.feedbackToken)}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.openPublicFeedbackLink'))}</a></div>`
        : '';
      const parentModal = openModal({
        title: `${a.reference} - ${a.title}`, size: 'modal-lg', scrollable: true,
        bodyHtml: `<div class="mb-2 d-flex flex-wrap gap-2">${renderDecoration(knowledgeStatusBadge(a.status))}${renderDecoration(knowledgeAudienceBadge(a))}${reviewBadgeHtml(a)}</div><p class="text-body-secondary">${escapeHtml(a.summary || '')}</p><div class="tt-prose tt-pre-wrap">${escapeHtml(a.body || '')}</div><div class="mt-3">${(a.assets||[]).map(x=>renderLinkChip({ className: 'me-1', href: `#/${hasCapability('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(x.id)}`, label: `${x.ciNumber} - ${x.name}` })).join('')}</div><div class="mt-3 d-flex flex-wrap gap-2 align-items-center">${feedbackSummaryHtml(a.feedbackSummary, { includeComments: true })}${publicLinkHtml}</div><dl class="tt-info-list mt-3">${metaRows}</dl>${feedbackHtml}${buttons.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${buttons.join('')}</div>` : ''}`,
      });
      parentModal.body.appendChild(createAttachmentsPanel({
        entityType: 'knowledge',
        entityId: a.id,
        canUpload: canOperation('knowledge_article', 'upload_attachment', a, { capabilityFallback: ['app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.create'] }),
      }));
      parentModal.el.addEventListener('click', async (e) => {
        const feedbackButton = e.target.closest('[data-kb-feedback]');
        if (feedbackButton) {
          const helpful = feedbackButton.dataset.kbFeedback === 'true';
          const comment = parentModal.el.querySelector('[data-kb-feedback-comment]')?.value || '';
          parentModal.el.querySelectorAll('[data-kb-feedback]').forEach((button) => { button.disabled = true; });
          try {
            const result = await dataSource.submitKnowledgeFeedback(id, { helpful, comment });
            const box = parentModal.el.querySelector('[data-kb-feedback-box]');
            if (box) {
              const summary = result?.summary || result?.feedbackSummary || {};
              box.innerHTML = `<div class="fw-semibold mb-2">${escapeHtml(t('pages.knowledge.feedbackThanks'))}</div>${feedbackSummaryHtml(summary)}`;
            }
            toast(t('pages.knowledge.feedbackSavedToast'), { type: 'success' });
            data = await dataSource.listKnowledge(listParams());
            render();
          } catch (err) {
            parentModal.el.querySelectorAll('[data-kb-feedback]').forEach((button) => { button.disabled = false; });
            toast(err.message || t('pages.knowledge.feedbackFailed'), { type: 'danger' });
          }
          return;
        }
        const b = e.target.closest('[data-kb-action]'); if (!b) return;
        const action = b.dataset.kbAction;
        if (action === 'edit') { parentModal.hide(); openEdit(a); return; }
        if (action === 'history') { openVersions(a, parentModal); return; }
        try { await dataSource.actionKnowledge(id, { action }); parentModal.hide(); data = await dataSource.listKnowledge(listParams()); render(); toast(t('pages.knowledge.updatedToast'), { type: 'success' }); } catch (err) { toast(err.message || t('pages.knowledge.actionFailed'), { type: 'danger' }); }
      });
      parentModal.show();
    } catch (e) { toast(e.message || t('pages.knowledge.openFailed'), { type: 'danger' }); }
  }
  async function openVersions(a, parentModal) {
    try {
      const result = await dataSource.listKnowledgeVersions(a.id);
      const versions = Array.isArray(result?.items) ? result.items : [];
      const canRestore = canOperation('knowledge_article', 'restore_version', a, { capabilityFallback: ['app:tiny_tickets:knowledge.manage'] });
      const versionsModal = openModal({
        title: t('pages.knowledge.versionsTitle', { reference: a.reference }), size: 'modal-lg', scrollable: true,
        bodyHtml: versions.length
          ? `<div class="d-flex flex-column gap-2" data-kb-versions-list>${versions.map((version) => `<div class="border rounded p-3" data-kb-version="${escapeHtml(String(version.version))}">
              <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
                <div>
                  <div class="fw-semibold">${escapeHtml(t('pages.knowledge.versionLabel', { version: String(version.version) }))} - ${escapeHtml(version.title || '')}</div>
                  <div class="small text-body-secondary">${escapeHtml(String(version.createdAt || '').slice(0, 16).replace('T', ' '))} - ${escapeHtml(version.source || '')} - ${escapeHtml(version.status || '')}${version.note ? ` - ${escapeHtml(version.note)}` : ''}</div>
                </div>
                ${canRestore ? `<button type="button" class="btn btn-sm btn-outline-primary" data-kb-restore-version="${escapeHtml(String(version.version))}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.actionRestoreVersion'))}</button>` : ''}
              </div>
              <details class="mt-2"><summary class="small">${escapeHtml(t('pages.knowledge.viewVersionContent'))}</summary><div class="small text-body-secondary mt-1">${escapeHtml(version.summary || '')}</div><div class="tt-prose tt-pre-wrap mt-2">${escapeHtml(version.body || '')}</div></details>
            </div>`).join('')}</div>`
          : `<div class="small text-body-secondary">${escapeHtml(t('pages.knowledge.noVersions'))}</div>`,
      });
      versionsModal.el.addEventListener('click', async (e) => {
        const restore = e.target.closest('[data-kb-restore-version]');
        if (!restore) return;
        const version = restore.dataset.kbRestoreVersion || '';
        restore.disabled = true;
        try {
          await dataSource.restoreKnowledgeVersion(a.id, version);
          versionsModal.hide();
          if (parentModal) parentModal.hide();
          data = await dataSource.listKnowledge(listParams());
          render();
          toast(t('pages.knowledge.versionRestoredToast', { version }), { type: 'success' });
        } catch (err) {
          restore.disabled = false;
          toast(err.message || t('pages.knowledge.actionFailed'), { type: 'danger' });
        }
      });
      versionsModal.show();
    } catch (err) { toast(err.message || t('pages.knowledge.versionsLoadFailed'), { type: 'danger' }); }
  }
  const inReviewAllowed = (s) => ['draft','in_review'].includes(s);
  async function openEdit(a) {
    try {
      const values = { ...a, audience: audienceFor(a), assetIds: a.assetIds || [], tags: Array.isArray(a.tags) ? a.tags.join(', ') : (a.tags || ''), ownerId: a.ownerId || '', reviewIntervalDays: String(a.reviewIntervalDays ?? 90) };
      const updated = await openFormModal({ title: t('pages.knowledge.editTitle', { reference: a.reference }), formName: 'knowledge', values, submitLabel: t('pages.knowledge.saveArticle'), onSubmit: (v) => dataSource.updateKnowledge(a.id, v) });
      if (updated) { data = await dataSource.listKnowledge(listParams()); render(); toast(t('pages.knowledge.savedToast'), { type: 'success' }); }
    } catch (err) { toast(err.message || t('pages.knowledge.saveFailed'), { type: 'danger' }); }
  }
  shell.contentEl.addEventListener('change', (e) => {
    if (e.target.id !== 'kb-mine' && e.target.id !== 'kb-audience' && e.target.id !== 'kb-review') return;
    const nextMine = shell.contentEl.querySelector('#kb-mine')?.value === 'mine' ? '1' : '';
    const nextAudience = shell.contentEl.querySelector('#kb-audience')?.value || '';
    const nextReview = shell.contentEl.querySelector('#kb-review')?.value || '';
    const q = new URLSearchParams();
    if (nextMine) q.set('mine', '1');
    if (nextAudience) q.set('audience', nextAudience);
    if (nextReview) q.set('reviewStatus', nextReview);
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
      try { const created = await openFormModal({ title: t('pages.knowledge.newArticle'), formName: 'knowledge', values: { category: 'howto', audience: 'internal', assetIds: [], ownerId: store.state.user?.id || '', reviewIntervalDays: '90' }, submitLabel: t('pages.knowledge.createDraft'), onSubmit: (v) => dataSource.createKnowledge(v) }); if (created) { toast(t('pages.knowledge.createdToast', { reference: created.reference }), { type: 'success' }); data = await dataSource.listKnowledge(listParams()); render(); } } catch (err) { toast(err.message || t('pages.knowledge.createFailed'), { type: 'danger' }); }
      return;
    }
    const card = e.target.closest('[data-action="open-kb"]'); if (card) openArticle(card.dataset.id);
  });
}
