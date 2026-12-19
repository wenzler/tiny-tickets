/**
 * Cross-project epic roadmap: filter by project and see epics positioned on a
 * simple date timeline with progress derived from their child work items.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderPortfolioSidebar, renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  workItemStatusBadge, workItemPriorityBadge, progressBarHtml, formatDate, emptyBlock,
} from '../ui/project-widgets.js';

function toMs(value) {
  if (!value) return null;
  const ms = Date.parse(`${String(value).slice(0, 10)}T00:00:00Z`);
  return Number.isFinite(ms) ? ms : null;
}

function timelineRange(epics, range) {
  let min = toMs(range?.from);
  let max = toMs(range?.to);
  for (const epic of epics) {
    const s = toMs(epic.startDate);
    const e = toMs(epic.dueDate);
    if (s !== null && (min === null || s < min)) min = s;
    if (e !== null && (max === null || e > max)) max = e;
  }
  if (min !== null && max === null) max = min + 30 * 86400000;
  if (max !== null && min === null) min = max - 30 * 86400000;
  if (min === null || max === null) return null;
  if (max <= min) max = min + 86400000;
  return { min, max };
}

function timelineBar(epic, span) {
  if (!span) return '';
  const s = toMs(epic.startDate);
  const e = toMs(epic.dueDate);
  if (s === null && e === null) return '';
  const start = s ?? span.min;
  const end = e ?? Math.min(span.max, start + 14 * 86400000);
  const total = span.max - span.min;
  const left = Math.max(0, Math.min(100, ((start - span.min) / total) * 100));
  const width = Math.max(3, Math.min(100 - left, ((end - start) / total) * 100));
  const tone = epic.isDone ? 'success' : (epic.statusCategory === 'doing' ? 'primary' : 'info');
  return `<div class="tt-roadmap-track" aria-hidden="true"><span class="tt-roadmap-bar bg-${tone}" style="left:${left.toFixed(1)}%;width:${width.toFixed(1)}%"></span></div>`;
}

export async function renderRoadmapPage(navCtx) {
  const projectFilter = navCtx.query?.projectId || '';
  const shell = renderShell({
    path: '/roadmap',
    title: 'Roadmap',
    subtitle: 'Epic outcomes across projects, with progress and target dates.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading roadmap…</div></div>',
  });

  let data;
  try {
    data = await dataSource.getRoadmap(projectFilter ? { projectId: projectFilter } : {});
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/roadmap', title: 'Unable to load roadmap', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const projects = data.projects || [];
  const epics = data.epics || [];
  const selectedProject = projects.find((p) => p.id === projectFilter) || null;
  const hasScopedPermissions = projects.some((p) => p.permissions && typeof p.permissions.canWork === 'boolean');
  const canWork = hasScopedPermissions
    ? (selectedProject ? Boolean(selectedProject.permissions?.canWork) : projects.some((p) => p.permissions?.canWork))
    : (store.can('app:scope_crepe:projects.work') || store.can('app:scope_crepe:projects.manage'));
  const span = timelineRange(epics, data.range);

  const actionHost = shell.actionsEl || shell.app.querySelector('[data-page-actions]');
  if (actionHost) {
    actionHost.innerHTML = canWork && projects.length
      ? `<button type="button" class="btn btn-primary" data-action="new-epic"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New epic</button>`
      : '';
  }

  if (selectedProject) renderProjectSidebar(shell, selectedProject, 'roadmap', { projects });
  else renderPortfolioSidebar(shell, projects, { active: 'roadmap' });
  const rows = epics.map((epic) => `<article class="tt-card tt-roadmap-row mb-2" data-epic-id="${escapeHtml(epic.id)}">
    <div class="tt-card-body">
      <div class="row g-3 align-items-center">
        <div class="col-lg-5">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.reference)}</a>
            <span class="tt-chip"><i class="bi bi-folder" aria-hidden="true"></i>${escapeHtml(epic.projectKey || '')} ${escapeHtml(epic.projectName || '')}</span>
            ${workItemStatusBadge(epic)}
            ${workItemPriorityBadge(epic)}
          </div>
          <a class="tt-change-card-title d-block" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.title)}</a>
          <div class="small text-body-secondary mt-1">${escapeHtml(formatDate(epic.startDate))} → ${escapeHtml(formatDate(epic.dueDate))}${epic.assigneeName ? ` · ${escapeHtml(epic.assigneeName)}` : ''}</div>
        </div>
        <div class="col-lg-4">
          ${timelineBar(epic, span) || '<span class="small text-body-secondary">No dates scheduled — set start and due dates on the epic.</span>'}
        </div>
        <div class="col-lg-3">
          <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(String(epic.doneChildren ?? 0))} / ${escapeHtml(String(epic.childCount ?? 0))} children done</span><strong>${escapeHtml(String(epic.progress ?? 0))}%</strong></div>
          ${progressBarHtml(epic.progress ?? 0, (epic.progress ?? 0) >= 100 ? 'success' : 'primary', `${epic.title} progress`)}
          <div class="small text-body-secondary mt-1">${escapeHtml(String(epic.donePoints ?? 0))}/${escapeHtml(String(epic.childPoints ?? 0))} pts${epic.storyPoints ? ` · epic ${escapeHtml(String(epic.storyPoints))} pts` : ''}</div>
        </div>
      </div>
    </div>
  </article>`).join('');

  const projectChips = projects.map((p) => `<a class="tt-chip text-decoration-none${p.id === projectFilter ? ' is-active' : ''}" href="#/roadmap?projectId=${encodeURIComponent(p.id)}">${escapeHtml(p.key)} · ${escapeHtml(p.name)}</a>`).join('');

  shell.contentEl.innerHTML = `${selectedProject ? `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a><span aria-hidden="true">/</span><a href="#/projects/${encodeURIComponent(selectedProject.id)}">${escapeHtml(selectedProject.key || '')} · ${escapeHtml(selectedProject.name || '')}</a><span aria-hidden="true">/</span><span>Roadmap</span></div>
    <div class="tt-pm-project-head"><div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><h2 class="h4 fw-bold mb-0">${escapeHtml(selectedProject.name || '')} roadmap</h2></div><p class="text-body-secondary mb-0">Project-local epic roadmap with delivery dates and progress.</p></div></div>` : ''}
    <div class="tt-filter-bar" role="search" aria-label="Filter roadmap">
      <div class="tt-filter">
        <label for="roadmap-project">Project</label>
        <select class="form-select" id="roadmap-project">
          <option value="">All projects</option>
          ${(data.projects || []).map((p) => `<option value="${escapeHtml(p.id)}"${p.id === projectFilter ? ' selected' : ''}>${escapeHtml(p.key)} · ${escapeHtml(p.name)}</option>`).join('')}
        </select>
      </div>
      <div class="tt-filter tt-filter-grow"><label>Portfolio</label><div class="d-flex flex-wrap gap-2 pt-1">
        <a class="tt-chip text-decoration-none" href="#/roadmap">All projects</a>
        ${projectChips}
      </div></div>
    </div>
    ${span ? `<div class="tt-roadmap-axis d-flex flex-wrap justify-content-between small text-body-secondary mb-3"><span><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(formatDate(data.range?.from))}</span><span>Epic schedule</span><span>${escapeHtml(formatDate(data.range?.to))}</span></div>` : ''}
    <div class="d-flex flex-wrap gap-2 mb-3">
      ${badge(`${epics.length} epic${epics.length === 1 ? '' : 's'}`, 'primary', 'bi-lightning-charge')}
      <span class="tt-chip"><i class="bi bi-folder" aria-hidden="true"></i>${escapeHtml(String(projects.length))} project(s)</span>
      ${selectedProject ? `<a class="tt-chip text-decoration-none" href="#/projects/${encodeURIComponent(selectedProject.id)}/backlog"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>${escapeHtml(selectedProject.key)} backlog</a>` : ''}
    </div>
    ${epics.length ? `<div class="tt-roadmap-list">${rows}</div>` : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-signpost-split', 'No epics on the roadmap yet', 'Create an epic inside a project backlog or from the New epic button to track an outcome.')}</div></div>`}`;

  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.id !== 'roadmap-project') return;
    const value = event.target.value;
    window.location.hash = `#/roadmap${value ? `?projectId=${encodeURIComponent(value)}` : ''}`;
    window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
  });

  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="new-epic"]')) return;
    const targetProject = projects.find((p) => p.id === projectFilter) || projects[0];
    if (!targetProject) { toast('Create a project before adding an epic.', { type: 'warning' }); return; }
    try {
      const created = await openFormModal({
        title: `New epic in ${targetProject.key}`,
        formName: 'work_item',
        values: { type: 'epic', status: 'backlog', priority: 'high' },
        submitLabel: 'Create epic',
        onSubmit: (values) => dataSource.createWorkItem(targetProject.id, values),
      });
      if (created) { toast(`${created.reference} added to the roadmap.`, { type: 'success', title: 'Epic created' }); location.reload(); }
    } catch (error) { toast(error.message || 'Unable to create epic.', { type: 'danger', title: 'Create failed' }); }
  });
}
