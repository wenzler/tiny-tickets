import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { createDetailScreen, loadDetailScreen } from '../../ui/detail-screen.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { createAttachmentsPanel } from '../../ui/attachments.js';
import { appendWorkflowPanel } from '../../ui/workflow-panel.js';
import { contactButton } from '../../ui/contacts.js';
import { renderDecoration } from '../../ui/decoration.js';
import { problemStatusBadge } from '../../ui/decorators/problems.js';
import { metaLabel } from '../../ui/meta.js';
import { t } from '../../i18n/messages.js';

import { renderLinkChip, renderCardHead } from '../../ui/components.js';
export async function renderProblemDetailPage(navCtx) {
  const reloadPage = () => renderProblemDetailPage(navCtx);
  const id = navCtx.params.id;
  const screen = createDetailScreen({ path: '/problems', title: t('pages.problemDetail.title'), subtitle: t('pages.problemDetail.loading'), actionsHtml: `<a class="btn btn-outline-secondary" href="#/problems"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problems.title'))}</a>` });
  const p = await loadDetailScreen(screen, navCtx, () => dataSource.getProblem(id), t('pages.problemDetail.unableLoad'));
  if (!p || !navCtx.isCurrent()) return;
  const canManage = canOperation('problem', 'update', p, { capabilityFallback: ['app:tiny_tickets:problems.manage'] });
  const actions = [];
  if (canManage) actions.push(`<button class="btn btn-outline-secondary" data-action="edit-problem">${escapeHtml(t('pages.problemDetail.actionEdit'))}</button>`);
  if (p.status === 'identified' && canManage) actions.push(`<button class="btn btn-primary" data-action="investigate">${escapeHtml(t('pages.problemDetail.actionInvestigate'))}</button>`);
  if (['identified','investigating'].includes(p.status) && canManage) actions.push(`<button class="btn btn-outline-primary" data-action="known-error">${escapeHtml(t('pages.problemDetail.actionKnownError'))}</button>`);
  if (['investigating','known_error'].includes(p.status) && canManage) actions.push(`<button class="btn btn-success" data-action="resolve">${escapeHtml(t('pages.problemDetail.actionResolve'))}</button>`);
  if (p.status === 'resolved' && canOperation('problem', 'close', p, { capabilityFallback: ['app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.close'] })) actions.push(`<button class="btn btn-success" data-action="close">${escapeHtml(t('pages.problemDetail.actionClose'))}</button>`);
  if (['resolved','closed','known_error'].includes(p.status) && canManage) actions.push(`<button class="btn btn-outline-secondary" data-action="reopen">${escapeHtml(t('pages.problemDetail.actionReopen'))}</button>`);
  if (!['closed','cancelled'].includes(p.status) && canManage) actions.push(`<button class="btn btn-outline-danger" data-action="cancel">${escapeHtml(t('pages.problemDetail.actionCancel'))}</button>`);
  actions.push(`<a class="btn btn-outline-secondary" href="#/problems">${escapeHtml(t('pages.problemDetail.actionBack'))}</a>`);
  const shell = screen.shell;
  screen.setHeader({
    title: p.title,
    subtitle: `${p.reference} - ${p.status.replace(/_/g, ' ')} - ${metaLabel('priorities', p.priority, p.priority || '')}`,
    actionsHtml: actions.join(' '),
  });
  screen.setContent(`
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 mb-3">${renderDecoration(problemStatusBadge(p))}${p.isKnownError ? badge(t('pages.problemDetail.knownErrorBadge'), 'warning', 'bi-exclamation-triangle') : ''}</div>
        <p class="tt-prose">${escapeHtml(p.description)}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.problemDetail.category'))}</dt><dd>${escapeHtml(metaLabel('problemCategories', p.category, p.category || ''))}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.problemDetail.owner'))}</dt><dd>${p.ownerId ? contactButton(p.ownerId, p.ownerName || t('pages.problemDetail.unknown')) : escapeHtml(p.ownerName || t('pages.problemDetail.unassigned'))}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.problemDetail.affectedCis'))}</dt><dd>${(p.assets || []).map((a) => renderLinkChip({ className: 'me-1', href: `#/${hasCapability('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(a.id)}`, label: `${a.ciNumber} - ${a.name}` })).join('') || '-'}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.problemDetail.linkedIncidents'))}</dt><dd>${(p.linkedIncidents || []).length ? p.linkedIncidents.map((t) => `<a class="d-block small" href="#/tickets/${encodeURIComponent(t.id)}"><strong>${escapeHtml(t.reference)}</strong> - ${escapeHtml(t.title)} <span class="text-body-secondary">(${escapeHtml((t.status || '').replace(/_/g, ' '))})</span></a>`).join('') : (p.incidentIds.length || '-')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.problemDetail.linkedChanges'))}</dt><dd>${(p.linkedChanges || []).length ? p.linkedChanges.map((c) => `<a class="d-block small" href="#/changes/${encodeURIComponent(c.id)}"><strong>${escapeHtml(c.reference)}</strong> - ${escapeHtml(c.title)} <span class="text-body-secondary">(${escapeHtml((c.status || '').replace(/_/g, ' '))})</span></a>`).join('') : (p.changeIds.length || '-')}</dd></div>
        </dl>
      </div></div>
      ${['symptoms','workaround','rootCause','resolutionNotes'].map((k) => p[k] ? `<div class="tt-card mb-3">${renderCardHead({ titleHtml: `${escapeHtml(t({symptoms:'pages.problemDetail.symptoms',workaround:'pages.problemDetail.workaround',rootCause:'pages.problemDetail.rootCause',resolutionNotes:'pages.problemDetail.resolutionNotes'}[k]))}` })}<div class="tt-card-body"><div class="tt-prose">${escapeHtml(p[k])}</div></div></div>` : '').join('')}
      <div class="tt-card">${renderCardHead({ titleHtml: `<i class="bi bi-clock-history"></i>${escapeHtml(t('pages.problemDetail.timeline'))}` })}<div class="tt-card-body">
        ${(p.events || []).map((e) => `<div class="small mb-2"><span class="text-body-secondary">${escapeHtml(e.at)}</span> - <strong>${escapeHtml(e.actorName || t('pages.problemDetail.system'))}</strong> - ${escapeHtml(e.message)}</div>`).join('') || `<span class="text-body-secondary">${escapeHtml(t('pages.problemDetail.noEvents'))}</span>`}
      </div></div>`);
  shell.contentEl.appendChild(createAttachmentsPanel({
    entityType: 'problem',
    entityId: p.id,
    canUpload: canOperation('problem', 'upload_attachment', p, { capabilityFallback: ['app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.create'] }),
  }));
  appendWorkflowPanel(shell, { parentType: 'problem', parentId: p.id });
  shell.app.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-action]'); if (!btn) return;
    const action = btn.dataset.action;
    try {
      if (action === 'edit-problem') {
        const updated = await openFormModal({ title: t('pages.problemDetail.editTitle', { reference: p.reference }), formName: 'problem', values: { ...p, category: p.category, priority: p.priority, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: t('pages.problemDetail.saveProblem'), onSubmit: (v) => dataSource.updateProblem(id, v) });
        if (updated) { toast(t('pages.problemDetail.updatedToast'), { type: 'success' }); await reloadPage(); }
        return;
      }
      if (action === 'known-error') {
        const updated = await openFormModal({ title: t('pages.problemDetail.actionKnownError'), formName: 'problem', values: { ...p, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: t('pages.problemDetail.saveWorkaround'), onSubmit: async (v) => { await dataSource.updateProblem(id, v); return dataSource.transitionProblem(id, { action: 'known_error', workaround: v.workaround }); } });
        if (updated) await reloadPage(); return;
      }
      if (action === 'resolve') {
        const updated = await openFormModal({ title: t('pages.problemDetail.resolveTitle'), formName: 'problem', values: { ...p, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: t('pages.problemDetail.saveAndResolve'), onSubmit: async (v) => { await dataSource.updateProblem(id, v); return dataSource.transitionProblem(id, { action: 'resolve', rootCause: v.rootCause, resolutionNotes: v.resolutionNotes }); } });
        if (updated) await reloadPage(); return;
      }
      if (action === 'cancel') {
        const reason = window.prompt(t('pages.problemDetail.cancellationPrompt')); if (!reason) return;
        await dataSource.transitionProblem(id, { action: 'cancel', reason }); await reloadPage(); return;
      }
      if (action === 'close' || action === 'investigate' || action === 'reopen') {
        const ok = await confirmDialog({ title: action === 'close' ? t('pages.problemDetail.closeConfirmTitle') : action === 'reopen' ? t('pages.problemDetail.reopenConfirmTitle') : t('pages.problemDetail.investigateConfirmTitle'), message: t('pages.problemDetail.confirmMessage') });
        if (!ok) return;
        await dataSource.transitionProblem(id, { action }); await reloadPage();
      }
    } catch (err) { toast(err.message || t('pages.problems.createFailedMessage'), { type: 'danger', title: t('pages.problemDetail.actionFailedTitle') }); }
  });
}
