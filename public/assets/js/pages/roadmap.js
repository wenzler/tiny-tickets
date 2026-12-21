/**
 * Project-local epic roadmap and portfolio roadmap: timeline bars, filters,
 * explicit blocked-by/depends-on links across accessible projects and epic
 * creation. Dates are display-only; no scheduling engine is applied.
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
import { metaLabel } from '../ui/meta.js';
import { renderFilterBar, renderChip } from '../ui/components.js';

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

function dependencyLink(dep) {
  return `<a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.reference)}</a><a href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.title)}</a> ${renderChip({ contentHtml: `${escapeHtml(dep.projectKey || '')}` })}`;
}

function dependenciesHtml(dependencies) {
  if (!dependencies.length) {
    return emptyBlock('bi-diagram-3', 'No dependencies recorded yet', 'Add depends-on links to a work item to build the dependency view.');
  }
  const rows = dependencies.map((edge) => `<tr data-dependency-from="${escapeHtml(edge.from.id)}" data-dependency-to="${escapeHtml(edge.to.id)}"${edge.crossProject ? ' data-cross-project="true"' : ''}>
    <td><a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(edge.from.id)}">${escapeHtml(edge.from.reference)}</a><a href="#/work-items/${encodeURIComponent(edge.from.id)}">${escapeHtml(edge.from.title)}</a><div class="small text-body-secondary">${escapeHtml(edge.from.projectKey || '')} - ${escapeHtml(edge.from.type || '')}</div></td>
    <td>${badge('Depends on', 'secondary', 'bi-link-45deg')}</td>
    <td><a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(edge.to.id)}">${escapeHtml(edge.to.reference)}</a><a href="#/work-items/${encodeURIComponent(edge.to.id)}">${escapeHtml(edge.to.title)}</a><div class="small text-body-secondary">${escapeHtml(edge.to.projectKey || '')} - ${escapeHtml(metaLabel('workItemStatuses', edge.to.status, edge.to.status || ''))}</div></td>
    <td>${edge.crossProject ? badge('Cross-project', 'info', 'bi-diagram-3') : badge('Same project', 'secondary', 'bi-folder')}</td>
    <td>${edge.blocked ? badge('Unresolved blocker', 'danger', 'bi-exclamation-octagon') : badge('Resolved', 'success', 'bi-check2-circle')}</td>
  </tr>`).join('');
  return `<div class="table-responsive"><table class="table table-sm align-middle mb-0" data-dependency-table>
    <thead><tr><th>Work item</th><th>Relationship</th><th>Depends on</th><th>Scope</th><th>State</th></tr></thead>
    <tbody>${rows}</tbody>
  </table></div>`;
}

function projectOptionsHtml(projects, selectedId, includeAll) {
  return `${includeAll ? `<option value="">All projects</option>` : ''}${projects.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === selectedId ? ' selected' : ''}>${escapeHtml(p.key)} - ${escapeHtml(p.name)}</option>`).join('')}`;
}

function filterOptions(rows, selected, allLabel) {
  return `<option value="">${escapeHtml(allLabel)}</option>${rows.map((row) => {
    const value = String(row.id ?? row.value ?? '');
    const label = String(row.label ?? value);
    return `<option value="${escapeHtml(value)}"${value === selected ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  }).join('')}`;
}

function buildHash(base, params) {
  const q = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && String(value) !== '') q.set(key, String(value));
  });
  return `${base}${q.toString() ? `?${q.toString()}` : ''}`;
}

async function renderRoadmapView(navCtx, { portfolio = false } = {}) {
  const query = navCtx.query || {};
  const projectFilter = query.projectId || '';
  const methodologyFilter = portfolio ? (query.type || '') : '';
  const projectStatusFilter = portfolio ? (query.projectStatus || '') : '';
  const epicStatusFilter = portfolio ? (query.status || '') : '';
  const basePath = portfolio ? '/portfolio/roadmap' : (navCtx.path || '/roadmap');
  const shell = renderShell({
    path: portfolio ? '/portfolio/roadmap' : '/roadmap',
    title: portfolio ? 'Portfolio roadmap' : 'Roadmap',
    subtitle: portfolio
      ? 'Cross-project epic timeline, explicit dependencies and delivery risks across accessible projects.'
      : 'Project-local epic outcomes with progress, target dates and cross-project dependencies.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading roadmap...</div></div>',
  });

  const requestParams = {};
  if (projectFilter) requestParams.projectId = projectFilter;
  if (methodologyFilter) requestParams.type = methodologyFilter;
  if (projectStatusFilter) requestParams.projectStatus = projectStatusFilter;
  if (epicStatusFilter) requestParams.status = epicStatusFilter;

  let data;
  try {
    data = await dataSource.getRoadmap(requestParams);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: basePath, title: 'Unable to load roadmap', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const allProjects = data.availableProjects || data.projects || [];
  const projects = data.projects || [];
  let selectedProject = null;
  let epics = data.epics || [];
  let dependencies = data.dependencies || [];
  if (!portfolio) {
    selectedProject = projects.find((p) => p.id === projectFilter) || projects[0] || null;
    if (selectedProject) {
      epics = epics.filter((epic) => epic.projectId === selectedProject.id);
      dependencies = dependencies.filter((edge) => edge.from.projectId === selectedProject.id || edge.to.projectId === selectedProject.id);
    } else {
      epics = [];
      dependencies = [];
    }
  }
  const hasScopedPermissions = projects.some((p) => p.permissions && typeof p.permissions.canWork === 'boolean');
  const canWork = hasScopedPermissions
    ? (selectedProject ? Boolean(selectedProject.permissions?.canWork) : projects.some((p) => p.permissions?.canWork))
    : (store.can('app:scope_crepe:projects.work') || store.can('app:scope_crepe:projects.manage'));
  const span = timelineRange(epics, portfolio ? data.range : null);

  const actionHost = shell.actionsEl || shell.app.querySelector('[data-page-actions]');
  if (actionHost) {
    actionHost.innerHTML = canWork && projects.length
      ? `<button type="button" class="btn btn-primary" data-action="new-epic"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New epic</button>`
      : '';
  }

  if (portfolio) renderPortfolioSidebar(shell, allProjects, { active: 'roadmap' });
  else if (selectedProject) renderProjectSidebar(shell, selectedProject, 'roadmap', { projects: allProjects });
  else renderPortfolioSidebar(shell, allProjects, { active: 'roadmap' });

  const rows = epics.map((epic) => {
    const deps = epic.dependsOn || [];
    return `<article class="tt-card tt-roadmap-row mb-2" data-epic-id="${escapeHtml(epic.id)}" data-project-id="${escapeHtml(epic.projectId || '')}">
    <div class="tt-card-body">
      <div class="row g-3 align-items-center">
        <div class="col-lg-5">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.reference)}</a>
            ${renderChip({ contentHtml: `<i class="bi bi-folder" aria-hidden="true"></i>${escapeHtml(epic.projectKey || '')} ${escapeHtml(epic.projectName || '')}` })}
            ${workItemStatusBadge(epic)}
            ${workItemPriorityBadge(epic)}
            ${epic.dependencyBlocked ? badge(`Blocked by ${deps.filter((d) => !d.isDone).length} dependency`, 'danger', 'bi-link-45deg') : ''}
          </div>
          <a class="tt-change-card-title d-block" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.title)}</a>
          <div class="small text-body-secondary mt-1">${escapeHtml(formatDate(epic.startDate))} -> ${escapeHtml(formatDate(epic.dueDate))}${epic.assigneeName ? ` - ${escapeHtml(epic.assigneeName)}` : ''}</div>
          ${deps.length ? `<div class="small text-body-secondary mt-1" data-epic-dependencies>Depends on: ${deps.map(dependencyLink).join('; ')}</div>` : ''}
        </div>
        <div class="col-lg-4">
          ${timelineBar(epic, span) || '<span class="small text-body-secondary">No dates scheduled - set start and due dates on the epic.</span>'}
        </div>
        <div class="col-lg-3">
          <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(String(epic.doneChildren ?? 0))} / ${escapeHtml(String(epic.childCount ?? 0))} children done</span><strong>${escapeHtml(String(epic.progress ?? 0))}%</strong></div>
          ${progressBarHtml(epic.progress ?? 0, (epic.progress ?? 0) >= 100 ? 'success' : 'primary', `${epic.title} progress`)}
          <div class="small text-body-secondary mt-1">${escapeHtml(String(epic.donePoints ?? 0))}/${escapeHtml(String(epic.childPoints ?? 0))} pts${epic.storyPoints ? ` - epic ${escapeHtml(String(epic.storyPoints))} pts` : ''}${epic.dependentCount ? ` - blocks ${escapeHtml(String(epic.dependentCount))} item(s)` : ''}</div>
        </div>
      </div>
    </div>
  </article>`;
  }).join('');

  const projectChips = allProjects
    .filter((p) => !projectFilter || p.id === projectFilter)
    .map((p) => `<a class="tt-chip text-decoration-none${p.id === (portfolio ? projectFilter : selectedProject?.id) ? ' is-active' : ''}" href="#${portfolio ? '/portfolio/roadmap' : '/roadmap'}?projectId=${encodeURIComponent(p.id)}">${escapeHtml(p.key)} - ${escapeHtml(p.name)}</a>`).join('');

  let portfolioFilters = '';
  if (portfolio) {
    const typeOptions = (store.list('projectTypes') || []).length
      ? store.list('projectTypes')
      : [{ id: 'scrum', label: 'Scrum' }, { id: 'kanban', label: 'Kanban' }, { id: 'waterfall', label: 'Waterfall' }];
    const statusOptions = store.list('projectStatuses') || [];
    const epicStatusOptions = store.list('workItemStatuses') || [];
    portfolioFilters = `<div class="tt-filter">
        <label for="roadmap-type">Methodology</label>
        <select class="form-select" id="roadmap-type">${filterOptions(typeOptions, methodologyFilter, 'All methodologies')}</select>
      </div>
      <div class="tt-filter">
        <label for="roadmap-project-status">Project status</label>
        <select class="form-select" id="roadmap-project-status">${filterOptions(statusOptions, projectStatusFilter, 'All project statuses')}</select>
      </div>
      <div class="tt-filter">
        <label for="roadmap-status">Epic status</label>
        <select class="form-select" id="roadmap-status">${filterOptions(epicStatusOptions, epicStatusFilter, 'All epic statuses')}</select>
      </div>`;
  }

  const projectSelectLabel = portfolio ? 'Project filter' : 'Project';
  const selectedSelectProject = portfolio ? projectFilter : (selectedProject?.id || '');
  const navLinks = portfolio
    ? `<a class="btn btn-sm btn-outline-secondary" href="#/projects"><i class="bi bi-kanban me-1" aria-hidden="true"></i>Projects</a>
       <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>Delivery report</a>`
    : `<a class="btn btn-sm btn-outline-secondary" href="#/portfolio/roadmap"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>Portfolio roadmap</a>
       <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>Delivery report</a>`;

  const headingHtml = portfolio
    ? `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a><span aria-hidden="true">/</span><span>Portfolio roadmap</span></div>
       <div class="tt-pm-project-head"><div class="min-w-0"><h2 class="h4 fw-bold mb-0">Portfolio roadmap</h2><p class="text-body-secondary mb-0">Accessible projects on one timeline with explicit dependencies and blocked work highlighted.</p></div></div>`
    : (selectedProject ? `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a><span aria-hidden="true">/</span><a href="#/projects/${encodeURIComponent(selectedProject.id)}">${escapeHtml(selectedProject.key || '')} - ${escapeHtml(selectedProject.name || '')}</a><span aria-hidden="true">/</span><span>Roadmap</span></div>
       <div class="tt-pm-project-head"><div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><h2 class="h4 fw-bold mb-0">${escapeHtml(selectedProject.name || '')} roadmap</h2></div><p class="text-body-secondary mb-0">Project-local epic roadmap with delivery dates, progress and cross-project dependencies.</p></div></div>`
      : '<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a><span aria-hidden="true">/</span><span>Roadmap</span></div>');

  shell.contentEl.innerHTML = `${headingHtml}
    <div class="d-flex flex-wrap gap-2 mb-3">${navLinks}</div>
    ${renderFilterBar({ ariaLabel: "Filter roadmap", filtersHtml: `      <div class="tt-filter">
        <label for="roadmap-project">${projectSelectLabel}</label>
        <select class="form-select" id="roadmap-project">
          ${projectOptionsHtml(allProjects, selectedSelectProject, portfolio)}
        </select>
      </div>
      ${portfolioFilters}
      <div class="tt-filter tt-filter-grow"><label>Projects</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${portfolio ? `<a class="tt-chip text-decoration-none${projectFilter ? '' : ' is-active'}" href="#/portfolio/roadmap">All projects</a>` : ''}
        ${projectChips}
      </div></div>
    ` })}
    ${span ? `<div class="tt-roadmap-axis d-flex flex-wrap justify-content-between small text-body-secondary mb-3"><span><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(formatDate(data.range?.from || epics[0]?.startDate))}</span><span>Epic schedule</span><span>${escapeHtml(formatDate(data.range?.to || epics[epics.length - 1]?.dueDate))}</span></div>` : ''}
    <div class="d-flex flex-wrap gap-2 mb-3">
      ${badge(`${epics.length} epic${epics.length === 1 ? '' : 's'}`, 'primary', 'bi-lightning-charge')}
      ${renderChip({ contentHtml: `<i class="bi bi-folder" aria-hidden="true"></i>${escapeHtml(String(projects.length))} project(s)` })}
      ${renderChip({ contentHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(String(dependencies.length))} dependency link(s)` })}
      ${!portfolio && selectedProject ? `<a class="tt-chip text-decoration-none" href="#/projects/${encodeURIComponent(selectedProject.id)}/backlog"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>${escapeHtml(selectedProject.key)} backlog</a>` : ''}
    </div>
    ${epics.length ? `<div class="tt-roadmap-list">${rows}</div>` : `<div class="tt-card mb-4"><div class="tt-card-body">${emptyBlock('bi-signpost-split', 'No epics on the roadmap yet', portfolio ? 'Clear portfolio filters or create an epic inside a project backlog.' : 'Create an epic inside this project backlog or from the New epic button to track an outcome.')}</div></div>`}
    <section class="tt-card" aria-labelledby="roadmap-dependencies-title" data-roadmap-dependencies>
      <div class="tt-card-head"><div><h2 class="tt-card-title" id="roadmap-dependencies-title"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Dependency view</h2><p class="tt-card-subtitle">Explicit depends-on links between work items and epics. Cross-project links highlight shared delivery risk.</p></div>${renderChip({ contentHtml: `${escapeHtml(String(dependencies.length))} link(s)` })}</div>
      <div class="tt-card-body">${dependenciesHtml(dependencies)}</div>
    </section>`;

  const navigatePortfolio = (patch = {}) => {
    const next = {
      projectId: projectFilter,
      type: methodologyFilter,
      projectStatus: projectStatusFilter,
      status: epicStatusFilter,
      ...patch,
    };
    window.location.hash = buildHash('#/portfolio/roadmap', next);
    window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
  };

  shell.contentEl.addEventListener('change', (event) => {
    const id = event.target.id;
    if (id === 'roadmap-project') {
      const value = event.target.value;
      if (portfolio) {
        navigatePortfolio({ projectId: value });
      } else {
        window.location.hash = `#/roadmap${value ? `?projectId=${encodeURIComponent(value)}` : ''}`;
        window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
      }
      return;
    }
    if (!portfolio) return;
    if (id === 'roadmap-type') navigatePortfolio({ type: event.target.value });
    if (id === 'roadmap-project-status') navigatePortfolio({ projectStatus: event.target.value });
    if (id === 'roadmap-status') navigatePortfolio({ status: event.target.value });
  });

  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="new-epic"]')) return;
    const targetProject = portfolio
      ? (projects.find((p) => p.id === projectFilter) || projects.find((p) => p.permissions?.canWork) || projects[0])
      : selectedProject;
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

export async function renderRoadmapPage(navCtx) {
  return renderRoadmapView(navCtx, { portfolio: false });
}

export async function renderPortfolioRoadmapPage(navCtx) {
  return renderRoadmapView(navCtx, { portfolio: true });
}
