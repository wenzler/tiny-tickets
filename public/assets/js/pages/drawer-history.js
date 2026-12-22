/** Revision history and line diff for a Doc Drawer page. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { loadDrawerNavigation } from '../ui/drawer-common.js';
import { renderDecoration } from '../ui/decoration.js';
import { drawerWorkflowStatusBadge } from '../ui/decorators/drawer.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

function lineDiff(baseText, nextText) {
  const a = String(baseText || '').replace(/\r\n/g, '\n').split('\n');
  const b = String(nextText || '').replace(/\r\n/g, '\n').split('\n');
  const rows = a.length;
  const cols = b.length;
  const dp = Array.from({ length: rows + 1 }, () => new Array(cols + 1).fill(0));
  for (let i = rows - 1; i >= 0; i -= 1) {
    for (let j = cols - 1; j >= 0; j -= 1) {
      dp[i][j] = a[i] === b[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
    }
  }
  const out = [];
  let i = 0;
  let j = 0;
  while (i < rows && j < cols) {
    if (a[i] === b[j]) {
      out.push({ type: 'same', text: a[i] });
      i += 1;
      j += 1;
    } else if (dp[i + 1][j] >= dp[i][j + 1]) {
      out.push({ type: 'removed', text: a[i] });
      i += 1;
    } else {
      out.push({ type: 'added', text: b[j] });
      j += 1;
    }
  }
  while (i < rows) { out.push({ type: 'removed', text: a[i] }); i += 1; }
  while (j < cols) { out.push({ type: 'added', text: b[j] }); j += 1; }
  return out;
}

export async function renderDrawerHistoryPage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawerHistory.unableLoad'), notFoundLabel: t('pages.drawerHistory.notFoundEntity'), backHref: '#/drawer', backLabel: t('pages.drawerHistory.backToDrawers') });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  const revisions = data.revisions || [];
  const currentId = data.node.publishedRevisionId || data.revision?.id || data.node.currentRevisionId || revisions[0]?.id || '';
  const previous = revisions.find((r) => r.id !== currentId) || revisions[0] || null;
  const defaultFrom = previous?.id || currentId;
  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}/history`,
    title: t('pages.drawerHistory.historyTitle', { title: data.node.title }),
    subtitle: `${data.drawer.key} - ${data.drawer.name}`,
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerHistory.backToDocument'))}</a>`,
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.drawer.id, activeNodeId: id, view: 'page' });
  if (!navCtx.isCurrent()) return;
  const options = revisions.map((rev) => `<option value="${escapeHtml(rev.id)}">r${escapeHtml(String(rev.revisionNumber))} - ${escapeHtml(String(rev.createdAt || '').slice(0, 16).replace('T', ' '))} - ${escapeHtml(rev.authorName || t('pages.problemDetail.unknown'))} - ${escapeHtml(String(rev.status || 'draft').replace(/_/g, ' '))}</option>`).join('');
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerHistory.drawersBreadcrumb'))}</a><span aria-hidden="true">/</span><a href="#/drawer/drawers/${encodeURIComponent(data.drawer.id)}">${escapeHtml(data.drawer.key)}</a><span aria-hidden="true">/</span><a href="#/drawer/pages/${encodeURIComponent(id)}">${escapeHtml(data.node.title)}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('pages.drawerHistory.historyBreadcrumb'))}</span></div>
    <div class="row g-4">
      <div class="col-xl-4">
        <section class="tt-card" aria-labelledby="drawer-revisions-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.drawerHistory.revisionsTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String(revisions.length))}` })}`, subtitleHtml: escapeHtml(t('pages.drawerHistory.revisionsSubtitle')), headingId: "drawer-revisions-title" })}
          <div class="tt-card-body">
            <div class="tt-drawer-revision-list">${revisions.length ? revisions.map((rev) => `<div class="tt-drawer-revision-item${rev.id === currentId ? ' is-current' : ''}" data-revision-id="${escapeHtml(rev.id)}" data-revision-status="${escapeHtml(rev.status || 'draft')}">
              <div class="d-flex flex-wrap justify-content-between gap-2 mb-1"><strong>r${escapeHtml(String(rev.revisionNumber))}</strong><span class="d-flex flex-wrap gap-1">${renderDecoration(drawerWorkflowStatusBadge(rev.status))}${rev.isPublished ? badge(t('pages.drawerHistory.publishedVersionBadge'), 'success', 'bi-globe2') : ''}${rev.isCurrent && !rev.isPublished ? badge(t('pages.drawerHistory.latestDraftBadge'), 'secondary', 'bi-pencil') : ''}</span></div>
              <div class="small text-body-secondary">${escapeHtml(rev.authorName || t('pages.problemDetail.unknown'))} - ${escapeHtml(String(rev.createdAt || '').slice(0, 16).replace('T', ' '))} UTC</div>
              ${rev.message ? `<div class="small mt-1">${escapeHtml(rev.message)}</div>` : ''}
              ${rev.approval ? `<div class="small mt-1"><i class="bi bi-patch-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerHistory.approvedBy', { name: rev.approval.byName || t('pages.problemDetail.unknown') }))}${rev.approval.selfApproved ? escapeHtml(t('pages.drawerHistory.selfApprovedSuffix')) : ''}${rev.approval.note ? ` - ${escapeHtml(rev.approval.note)}` : ''}</div>` : ''}
              ${(rev.workflow || []).length ? `<details class="small mt-1"><summary>${escapeHtml(t('pages.drawerHistory.workflowHistory', { count: String((rev.workflow || []).length) }))}</summary><ul class="mb-0 ps-3">${(rev.workflow || []).map((ev) => `<li>${escapeHtml(String(ev.action || '').replace(/_/g, ' '))} - ${escapeHtml(ev.byName || '')} - ${escapeHtml(String(ev.at || '').slice(0, 16).replace('T', ' '))} UTC${ev.selfApproved ? escapeHtml(t('pages.drawerHistory.selfApprovedEventSuffix')) : ''}${ev.note ? ` - ${escapeHtml(ev.note)}` : ''}</li>`).join('')}</ul></details>` : ''}
              <div class="small tt-mono text-body-secondary mt-1" title="${escapeHtml(t('pages.drawerHistory.contentHash'))}">${escapeHtml(String(rev.hash || '').slice(0, 14))}</div>
            </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.drawerHistory.noRevisions'))}</span>`}</div>
          </div>
        </section>
      </div>
      <div class="col-xl-8">
        <section class="tt-card" aria-labelledby="drawer-diff-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-diff" aria-hidden="true"></i>${escapeHtml(t('pages.drawerHistory.compareTitle'))}`, subtitleHtml: escapeHtml(t('pages.drawerHistory.compareSubtitle')), headingId: "drawer-diff-title" })}
          <div class="tt-card-body">
            <div class="row g-2 align-items-end mb-3">
              <div class="col-md-5"><label class="form-label small fw-semibold" for="diff-from">${escapeHtml(t('pages.drawerHistory.fromLabel'))}</label><select class="form-select form-select-sm" id="diff-from" data-diff-from>${options}</select></div>
              <div class="col-md-5"><label class="form-label small fw-semibold" for="diff-to">${escapeHtml(t('pages.drawerHistory.toLabel'))}</label><select class="form-select form-select-sm" id="diff-to" data-diff-to>${options}</select></div>
              <div class="col-md-2"><button type="button" class="btn btn-sm btn-primary w-100" data-action="run-diff">${escapeHtml(t('pages.drawerHistory.compareAction'))}</button></div>
            </div>
            <div class="tt-diff-view" data-diff-view><div class="small text-body-secondary">${escapeHtml(t('pages.drawerHistory.diffPrompt'))}</div></div>
          </div>
        </section>
      </div>
    </div>`;

  const fromSelect = shell.contentEl.querySelector('[data-diff-from]');
  const toSelect = shell.contentEl.querySelector('[data-diff-to]');
  const diffView = shell.contentEl.querySelector('[data-diff-view]');
  fromSelect.value = defaultFrom;
  toSelect.value = currentId;

  const runDiff = async () => {
    const fromId = fromSelect.value;
    const toId = toSelect.value;
    if (!fromId || !toId) return;
    diffView.innerHTML = `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerHistory.loadingDiff'))}</div>`;
    try {
      const [fromRev, toRev] = await Promise.all([
        dataSource.getDrawerRevision(id, fromId),
        dataSource.getDrawerRevision(id, toId),
      ]);
      if (fromId === toId) {
        diffView.innerHTML = `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerHistory.sameRevision'))}</div>`;
        return;
      }
      const rows = lineDiff(fromRev.markdown || '', toRev.markdown || '');
      const added = rows.filter((r) => r.type === 'added').length;
      const removed = rows.filter((r) => r.type === 'removed').length;
      diffView.innerHTML = `<div class="d-flex flex-wrap gap-2 mb-2">${renderChip({ className: "text-success-emphasis", contentHtml: escapeHtml(t('pages.drawerHistory.addedCount', { count: String(added) })) })}${renderChip({ className: "text-danger-emphasis", contentHtml: escapeHtml(t('pages.drawerHistory.removedCount', { count: String(removed) })) })}${renderChip({ contentHtml: `r${escapeHtml(String(fromRev.revisionNumber))} -> r${escapeHtml(String(toRev.revisionNumber))}` })}</div>
        <div class="tt-diff-lines" role="table" aria-label="${escapeHtml(t('pages.drawerHistory.diffAria'))}">${rows.map((row) => `<div class="tt-diff-line tt-diff-${row.type}"><span class="tt-diff-sign">${row.type === 'added' ? '+' : row.type === 'removed' ? '-' : ' '}</span><span class="tt-diff-text">${escapeHtml(row.text)}</span></div>`).join('')}</div>`;
    } catch (error) {
      diffView.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || t('pages.drawerHistory.unableDiff'))}` });
    }
  };
  shell.contentEl.addEventListener('click', (event) => {
    if (event.target.closest('[data-action="run-diff"]')) runDiff();
  });
  if (revisions.length >= 2) runDiff();
}
