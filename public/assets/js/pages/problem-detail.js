import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { createDetailScreen, loadDetailScreen } from '../ui/detail-screen.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { contactButton } from '../ui/contacts.js';
import { renderDecoration } from '../ui/decoration.js';
import { problemStatusBadge } from '../ui/decorators/problems.js';
import { metaLabel } from '../ui/meta.js';

import { renderLinkChip } from '../ui/components.js';
export async function renderProblemDetailPage(navCtx) {
  const id = navCtx.params.id;
  const screen = createDetailScreen({ path: '/problems', title: 'Problem', subtitle: 'Loading problem…', actionsHtml: '<a class="btn btn-outline-secondary" href="#/problems"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Problems</a>' });
  const p = await loadDetailScreen(screen, navCtx, () => dataSource.getProblem(id), 'Unable to load problem');
  if (!p || !navCtx.isCurrent()) return;
  const canManage = store.can('app:tiny_tickets:problems.manage');
  const actions = [];
  if (canManage) actions.push('<button class="btn btn-outline-secondary" data-action="edit-problem">Edit</button>');
  if (p.status === 'identified' && canManage) actions.push('<button class="btn btn-primary" data-action="investigate">Start investigation</button>');
  if (['identified','investigating'].includes(p.status) && canManage) actions.push('<button class="btn btn-outline-primary" data-action="known-error">Declare known error</button>');
  if (['investigating','known_error'].includes(p.status) && canManage) actions.push('<button class="btn btn-success" data-action="resolve">Resolve</button>');
  if (p.status === 'resolved' && store.can('app:tiny_tickets:problems.close')) actions.push('<button class="btn btn-success" data-action="close">Close</button>');
  if (['resolved','closed','known_error'].includes(p.status) && canManage) actions.push('<button class="btn btn-outline-secondary" data-action="reopen">Reopen</button>');
  if (!['closed','cancelled'].includes(p.status) && canManage) actions.push('<button class="btn btn-outline-danger" data-action="cancel">Cancel</button>');
  actions.push('<a class="btn btn-outline-secondary" href="#/problems">Back</a>');
  const shell = screen.shell;
  screen.setHeader({
    title: p.title,
    subtitle: `${p.reference} · ${p.status.replace(/_/g, ' ')} · ${metaLabel('priorities', p.priority, p.priority || '')}`,
    actionsHtml: actions.join(' '),
  });
  screen.setContent(`
      <div class="tt-card mb-3"><div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 mb-3">${renderDecoration(problemStatusBadge(p))}${p.isKnownError ? badge('Known error', 'warning', 'bi-exclamation-triangle') : ''}</div>
        <p class="tt-prose">${escapeHtml(p.description)}</p>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Category</dt><dd>${escapeHtml(metaLabel('problemCategories', p.category, p.category || ''))}</dd></div>
          <div class="tt-info-row"><dt>Owner</dt><dd>${p.ownerId ? contactButton(p.ownerId, p.ownerName || 'Unknown') : escapeHtml(p.ownerName || 'Unassigned')}</dd></div>
          <div class="tt-info-row"><dt>Affected CIs</dt><dd>${(p.assets || []).map((a) => renderLinkChip({ className: 'me-1', href: `#/${store.can('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(a.id)}`, label: `${a.ciNumber} · ${a.name}` })).join('') || '—'}</dd></div>
          <div class="tt-info-row"><dt>Linked incidents</dt><dd>${(p.linkedIncidents || []).length ? p.linkedIncidents.map((t) => `<a class="d-block small" href="#/tickets/${encodeURIComponent(t.id)}"><strong>${escapeHtml(t.reference)}</strong> · ${escapeHtml(t.title)} <span class="text-body-secondary">(${escapeHtml((t.status || '').replace(/_/g, ' '))})</span></a>`).join('') : (p.incidentIds.length || '—')}</dd></div>
          <div class="tt-info-row"><dt>Linked changes</dt><dd>${(p.linkedChanges || []).length ? p.linkedChanges.map((c) => `<a class="d-block small" href="#/changes/${encodeURIComponent(c.id)}"><strong>${escapeHtml(c.reference)}</strong> · ${escapeHtml(c.title)} <span class="text-body-secondary">(${escapeHtml((c.status || '').replace(/_/g, ' '))})</span></a>`).join('') : (p.changeIds.length || '—')}</dd></div>
        </dl>
      </div></div>
      ${['symptoms','workaround','rootCause','resolutionNotes'].map((k) => p[k] ? `<div class="tt-card mb-3"><div class="tt-card-head"><h2 class="tt-card-title">${escapeHtml({symptoms:'Symptoms',workaround:'Workaround',rootCause:'Root cause',resolutionNotes:'Resolution notes'}[k])}</h2></div><div class="tt-card-body"><div class="tt-prose">${escapeHtml(p[k])}</div></div></div>` : '').join('')}
      <div class="tt-card"><div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-clock-history"></i>Timeline</h2></div><div class="tt-card-body">
        ${(p.events || []).map((e) => `<div class="small mb-2"><span class="text-body-secondary">${escapeHtml(e.at)}</span> · <strong>${escapeHtml(e.actorName || 'System')}</strong> — ${escapeHtml(e.message)}</div>`).join('') || '<span class="text-body-secondary">No events yet.</span>'}
      </div></div>`);
  shell.contentEl.appendChild(createAttachmentsPanel({
    entityType: 'problem',
    entityId: p.id,
    canUpload: store.can('app:tiny_tickets:problems.manage') || store.can('app:tiny_tickets:problems.create'),
  }));
  appendWorkflowPanel(shell, { parentType: 'problem', parentId: p.id });
  shell.app.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-action]'); if (!btn) return;
    const action = btn.dataset.action;
    try {
      if (action === 'edit-problem') {
        const updated = await openFormModal({ title: `Edit ${p.reference}`, formName: 'problem', values: { ...p, category: p.category, priority: p.priority, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: 'Save problem', onSubmit: (v) => dataSource.updateProblem(id, v) });
        if (updated) { toast('Problem updated.', { type: 'success' }); location.reload(); }
        return;
      }
      if (action === 'known-error') {
        const updated = await openFormModal({ title: 'Declare known error', formName: 'problem', values: { ...p, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: 'Save workaround', onSubmit: async (v) => { await dataSource.updateProblem(id, v); return dataSource.transitionProblem(id, { action: 'known_error', workaround: v.workaround }); } });
        if (updated) location.reload(); return;
      }
      if (action === 'resolve') {
        const updated = await openFormModal({ title: 'Resolve problem', formName: 'problem', values: { ...p, assetIds: p.assetIds || [], ownerId: p.ownerId || '', supportGroupId: p.supportGroupId || '' }, submitLabel: 'Save and resolve', onSubmit: async (v) => { await dataSource.updateProblem(id, v); return dataSource.transitionProblem(id, { action: 'resolve', rootCause: v.rootCause, resolutionNotes: v.resolutionNotes }); } });
        if (updated) location.reload(); return;
      }
      if (action === 'cancel') {
        const reason = window.prompt('Cancellation reason?'); if (!reason) return;
        await dataSource.transitionProblem(id, { action: 'cancel', reason }); location.reload(); return;
      }
      if (action === 'close' || action === 'investigate' || action === 'reopen') {
        const ok = await confirmDialog({ title: action === 'close' ? 'Close problem?' : action === 'reopen' ? 'Reopen problem?' : 'Start investigation?', message: 'The timeline will record this transition.' });
        if (!ok) return;
        await dataSource.transitionProblem(id, { action }); location.reload();
      }
    } catch (err) { toast(err.message || 'Action failed.', { type: 'danger', title: 'Problem action' }); }
  });
}
