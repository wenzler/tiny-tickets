/**
 * Project-local epic roadmap and portfolio roadmap: timeline bars, filters,
 * explicit blocked-by/depends-on links across accessible projects and epic
 * creation. Dates are display-only; no scheduling engine is applied.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderPortfolioSidebar, renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  workItemStatusBadge, workItemPriorityBadge, progressBarHtml, formatDate, emptyBlock,
} from '../ui/project-widgets.js';
import { metaLabel } from '../ui/meta.js';
import { renderFilterBar, renderChip, renderLinkChip, renderCardHead } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';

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
    return emptyBlock('bi-diagram-3', t('pages.roadmap.noDependenciesTitle'), t('pages.roadmap.noDependenciesMessage'));
  }
  return `<div class="tt-roadmap-dependencies-host"><table id="roadmap-dependencies-table" data-dependency-table aria-label="${escapeHtml(t('pages.roadmap.dependencyViewTitle'))}"></table></div>`;
}

function renderDependenciesTable(dependencies) {
  const table = document.querySelector('#roadmap-dependencies-table');
  if (!table) return;
  initDataTable('#roadmap-dependencies-table', {
    entityLabel: t('pages.roadmap.colWorkItem'),
    data: dependencies.map((edge, index) => ({ id: `${edge.from.id}-${edge.to.id}-${index}`, ...edge })),
    pagination: dependencies.length > 10,
    search: true,
    rowAttributes: (row) => ({
      'data-dependency-from': row.from?.id || '',
      'data-dependency-to': row.to?.id || '',
      ...(row.crossProject ? { 'data-cross-project': 'true' } : {}),
    }),
    columns: [
      { field: 'from', title: t('pages.roadmap.colWorkItem'), formatter: (value, edge) => `<a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(edge.from.id)}">${escapeHtml(edge.from.reference)}</a><a href="#/work-items/${encodeURIComponent(edge.from.id)}">${escapeHtml(edge.from.title)}</a><div class="small text-body-secondary">${escapeHtml(edge.from.projectKey || '')} - ${escapeHtml(edge.from.type || '')}</div>` },
      { field: 'relationship', title: t('pages.roadmap.colRelationship'), formatter: () => badge(t('pages.roadmap.dependsOnBadge'), 'secondary', 'bi-link-45deg') },
      { field: 'to', title: t('pages.roadmap.dependsOnBadge'), formatter: (value, edge) => `<a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(edge.to.id)}">${escapeHtml(edge.to.reference)}</a><a href="#/work-items/${encodeURIComponent(edge.to.id)}">${escapeHtml(edge.to.title)}</a><div class="small text-body-secondary">${escapeHtml(edge.to.projectKey || '')} - ${escapeHtml(metaLabel('workItemStatuses', edge.to.status, edge.to.status || ''))}</div>` },
      { field: 'crossProject', title: t('pages.roadmap.colScope'), formatter: (value, edge) => edge.crossProject ? badge(t('pages.roadmap.crossProjectBadge'), 'info', 'bi-diagram-3') : badge(t('pages.roadmap.sameProjectBadge'), 'secondary', 'bi-folder') },
      { field: 'blocked', title: t('pages.roadmap.colState'), formatter: (value, edge) => edge.blocked ? badge(t('pages.roadmap.unresolvedBlockerBadge'), 'danger', 'bi-exclamation-octagon') : badge(t('domain.problem.status.resolved'), 'success', 'bi-check2-circle') },
    ],
  });
}

function projectOptionsHtml(projects, selectedId, includeAll) {
  return `${includeAll ? `<option value="">${escapeHtml(t('pages.roadmap.allProjects'))}</option>` : ''}${projects.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === selectedId ? ' selected' : ''}>${escapeHtml(p.key)} - ${escapeHtml(p.name)}</option>`).join('')}`;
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
    title: portfolio ? t('pages.roadmap.portfolioTitle') : t('pages.roadmap.projectTitle'),
    subtitle: portfolio
      ? t('pages.roadmap.portfolioSubtitle')
      : t('pages.roadmap.projectSubtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.roadmap.loadingRoadmap'))}</div></div>`,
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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: basePath, title: t('pages.roadmap.unableLoad'), notFoundLabel: t('pages.notFound.entity') });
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
  const canWorkFor = (p) => Boolean(p) && canOperation('project', 'work', p, { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] });
  const hasScopedPermissions = projects.some((p) => p.access);
  const canWork = hasScopedPermissions
    ? (selectedProject ? canWorkFor(selectedProject) : projects.some(canWorkFor))
    : canOperation('project', 'work', null, { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] });
  const span = timelineRange(epics, portfolio ? data.range : null);

  const actionHost = shell.actionsEl || shell.app.querySelector('[data-page-actions]');
  if (actionHost) {
    actionHost.innerHTML = canWork && projects.length
      ? `<button type="button" class="btn btn-primary" data-action="new-epic"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.newEpic'))}</button>`
      : '';
  }

  if (portfolio) renderPortfolioSidebar(shell, allProjects, { active: 'roadmap' });
  else if (selectedProject) renderProjectSidebar(shell, selectedProject, 'roadmap', { projects: allProjects });
  else renderPortfolioSidebar(shell, allProjects, { active: 'roadmap' });

  const roadmapRowHtml = (epic) => {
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
            ${epic.dependencyBlocked ? badge(t('pages.roadmap.blockedByDependency', { count: deps.filter((d) => !d.isDone).length }), 'danger', 'bi-link-45deg') : ''}
          </div>
          <a class="tt-change-card-title d-block" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.title)}</a>
          <div class="small text-body-secondary mt-1">${escapeHtml(formatDate(epic.startDate))} -> ${escapeHtml(formatDate(epic.dueDate))}${epic.assigneeName ? ` - ${escapeHtml(epic.assigneeName)}` : ''}</div>
          ${deps.length ? `<div class="small text-body-secondary mt-1" data-epic-dependencies>${escapeHtml(t('pages.roadmap.dependsOnList', { items: '{items}' })).replace('{items}', () => deps.map(dependencyLink).join('; '))}</div>` : ''}
        </div>
        <div class="col-lg-4">
          ${timelineBar(epic, span) || `<span class="small text-body-secondary">${escapeHtml(t('pages.roadmap.noDatesScheduled'))}</span>`}
        </div>
        <div class="col-lg-3">
          <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(t('pages.roadmap.childrenDone', { done: epic.doneChildren ?? 0, total: epic.childCount ?? 0 }))}</span><strong>${escapeHtml(String(epic.progress ?? 0))}%</strong></div>
          ${progressBarHtml(epic.progress ?? 0, (epic.progress ?? 0) >= 100 ? 'success' : 'primary', t('pages.roadmap.epicProgressAria', { title: epic.title }))}
          <div class="small text-body-secondary mt-1">${escapeHtml(t('pages.roadmap.pointsFraction', { done: epic.donePoints ?? 0, total: epic.childPoints ?? 0 }))}${epic.storyPoints ? ` - ${escapeHtml(t('pages.roadmap.epicPoints', { points: epic.storyPoints }))}` : ''}${epic.dependentCount ? ` - ${escapeHtml(t('pages.roadmap.blocksItems', { count: epic.dependentCount }))}` : ''}</div>
        </div>
      </div>
    </div>
  </article>`;
  };

  const projectChips = allProjects
    .filter((p) => !projectFilter || p.id === projectFilter)
    .map((p) => renderLinkChip({ className: p.id === (portfolio ? projectFilter : selectedProject?.id) ? 'is-active' : '', href: `#${portfolio ? '/portfolio/roadmap' : '/roadmap'}?projectId=${encodeURIComponent(p.id)}`, label: `${p.key} - ${p.name}` })).join('');

  let portfolioFilters = '';
  if (portfolio) {
    const typeOptions = (store.list('projectTypes') || []).length
      ? store.list('projectTypes')
      : [{ id: 'scrum', label: t('domain.project.type.scrum') }, { id: 'kanban', label: t('domain.project.type.kanban') }, { id: 'waterfall', label: t('domain.project.type.waterfall') }];
    const statusOptions = store.list('projectStatuses') || [];
    const epicStatusOptions = store.list('workItemStatuses') || [];
    portfolioFilters = `<div class="tt-filter">
        <label for="roadmap-type">${escapeHtml(t('pages.roadmap.methodology'))}</label>
        <select class="form-select" id="roadmap-type">${filterOptions(typeOptions, methodologyFilter, t('pages.roadmap.allMethodologies'))}</select>
      </div>
      <div class="tt-filter">
        <label for="roadmap-project-status">${escapeHtml(t('pages.roadmap.projectStatus'))}</label>
        <select class="form-select" id="roadmap-project-status">${filterOptions(statusOptions, projectStatusFilter, t('pages.roadmap.allProjectStatuses'))}</select>
      </div>
      <div class="tt-filter">
        <label for="roadmap-status">${escapeHtml(t('pages.roadmap.epicStatus'))}</label>
        <select class="form-select" id="roadmap-status">${filterOptions(epicStatusOptions, epicStatusFilter, t('pages.roadmap.allEpicStatuses'))}</select>
      </div>`;
  }

  const projectSelectLabel = portfolio ? t('pages.roadmap.projectFilter') : t('pages.roadmap.projectLabel');
  const selectedSelectProject = portfolio ? projectFilter : (selectedProject?.id || '');
  const navLinks = portfolio
    ? `<a class="btn btn-sm btn-outline-secondary" href="#/projects"><i class="bi bi-kanban me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a>
       <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.deliveryReport'))}</a>`
    : `<a class="btn btn-sm btn-outline-secondary" href="#/portfolio/roadmap"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.portfolioTitle'))}</a>
       <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.deliveryReport'))}</a>`;

  const headingHtml = portfolio
    ? `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('pages.roadmap.portfolioTitle'))}</span></div>
       <div class="tt-pm-project-head"><div class="min-w-0"><h2 class="h4 fw-bold mb-0">${escapeHtml(t('pages.roadmap.portfolioTitle'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(t('pages.roadmap.portfolioIntro'))}</p></div></div>`
    : (selectedProject ? `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a><span aria-hidden="true">/</span><a href="#/projects/${encodeURIComponent(selectedProject.id)}">${escapeHtml(selectedProject.key || '')} - ${escapeHtml(selectedProject.name || '')}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('pages.roadmap.projectTitle'))}</span></div>
       <div class="tt-pm-project-head"><div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><h2 class="h4 fw-bold mb-0">${escapeHtml(t('pages.roadmap.projectRoadmapTitle', { project: selectedProject.name || '' }))}</h2></div><p class="text-body-secondary mb-0">${escapeHtml(t('pages.roadmap.projectRoadmapIntro'))}</p></div></div>`
      : `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('pages.roadmap.projectTitle'))}</span></div>`);

  shell.contentEl.innerHTML = `${headingHtml}
    <div class="d-flex flex-wrap gap-2 mb-3">${navLinks}</div>
    ${renderFilterBar({ ariaLabel: t('pages.roadmap.filterRoadmapAria'), filtersHtml: `      <div class="tt-filter">
        <label for="roadmap-project">${escapeHtml(projectSelectLabel)}</label>
        <select class="form-select" id="roadmap-project">
          ${projectOptionsHtml(allProjects, selectedSelectProject, portfolio)}
        </select>
      </div>
      ${portfolioFilters}
      <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('nav.projects'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${portfolio ? `${renderLinkChip({ className: projectFilter ? '' : 'is-active', href: '#/portfolio/roadmap', label: t('pages.roadmap.allProjects') })}` : ''}
        ${projectChips}
      </div></div>
    ` })}
    ${span ? `<div class="tt-roadmap-axis d-flex flex-wrap justify-content-between small text-body-secondary mb-3"><span><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(formatDate(data.range?.from || epics[0]?.startDate))}</span><span>${escapeHtml(t('pages.roadmap.epicSchedule'))}</span><span>${escapeHtml(formatDate(data.range?.to || epics[epics.length - 1]?.dueDate))}</span></div>` : ''}
    <div class="d-flex flex-wrap gap-2 mb-3">
      ${badge(t(epics.length === 1 ? 'pages.roadmap.epicCountOne' : 'pages.roadmap.epicCountMany', { count: epics.length }), 'primary', 'bi-lightning-charge')}
      ${renderChip({ contentHtml: `<i class="bi bi-folder" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.projectCount', { count: projects.length }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.dependencyLinkCount', { count: dependencies.length }))}` })}
      ${!portfolio && selectedProject ? `${renderLinkChip({ href: `#/projects/${encodeURIComponent(selectedProject.id)}/backlog`, contentHtml: `<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.projectBacklogLink', { key: selectedProject.key }))}` })}` : ''}
    </div>
    ${epics.length ? `<div class="tt-roadmap-list"><section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.roadmap.epicSchedule'))}"><div class="tt-card-body tt-card-body-flush"><table id="roadmap-table" aria-label="${escapeHtml(t('pages.roadmap.epicSchedule'))}"></table></div></section></div>` : `<div class="tt-card mb-4"><div class="tt-card-body">${emptyBlock('bi-signpost-split', t('pages.roadmap.noEpicsTitle'), portfolio ? t('pages.roadmap.noEpicsPortfolioMessage') : t('pages.roadmap.noEpicsProjectMessage'))}</div></div>`}
    <section class="tt-card tt-table-card" aria-labelledby="roadmap-dependencies-title" data-roadmap-dependencies>
      ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.roadmap.dependencyViewTitle'))}`, subtitleHtml: escapeHtml(t('pages.roadmap.dependencyViewSubtitle')), actionsHtml: `${renderChip({ contentHtml: escapeHtml(t('pages.roadmap.linkCount', { count: dependencies.length })) })}`, headingId: "roadmap-dependencies-title" })}
      <div class="${dependencies.length ? 'tt-card-body tt-card-body-flush' : 'tt-card-body'}">${dependenciesHtml(dependencies)}</div>
    </section>`;

  if (epics.length) {
    initDataTable('#roadmap-table', {
      entityLabel: t('pages.roadmap.epicSchedule'),
      data: epics,
      pagination: epics.length > 10,
      search: true,
      rowAttributes: (row) => ({ 'data-epic-row': row.id || '' }),
      columns: [{
        field: 'title',
        title: t('pages.roadmap.epicSchedule'),
        sortable: true,
        formatter: (value, row) => roadmapRowHtml(row),
      }],
    });
  }
  renderDependenciesTable(dependencies);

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
      ? (projects.find((p) => p.id === projectFilter) || projects.find(canWorkFor) || projects[0])
      : selectedProject;
    if (!targetProject) { toast(t('pages.roadmap.createProjectFirst'), { type: 'warning' }); return; }
    try {
      const created = await openFormModal({
        title: t('pages.roadmap.newEpicInProject', { key: targetProject.key }),
        formName: 'work_item',
        values: { type: 'epic', status: 'backlog', priority: 'high' },
        submitLabel: t('pages.roadmap.createEpicSubmit'),
        onSubmit: (values) => dataSource.createWorkItem(targetProject.id, values),
      });
      if (created) { toast(t('pages.roadmap.epicAddedToast', { reference: created.reference }), { type: 'success', title: t('pages.roadmap.epicCreatedTitle') }); await renderRoadmapView(navCtx, { portfolio }); }
    } catch (error) { toast(error.message || t('pages.roadmap.createEpicFailed'), { type: 'danger', title: t('pages.problems.createFailedTitle') }); }
  });
}

export async function renderRoadmapPage(navCtx) {
  return renderRoadmapView(navCtx, { portfolio: false });
}

export async function renderPortfolioRoadmapPage(navCtx) {
  return renderRoadmapView(navCtx, { portfolio: true });
}
