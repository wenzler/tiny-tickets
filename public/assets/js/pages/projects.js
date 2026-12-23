/**
 * Project portfolio: filter Scrum, Kanban and Waterfall projects, see delivery
 * progress and create projects with the data-driven project form.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderPortfolioSidebar } from '../ui/plugin-sidebar.js';
import { projectStatusBadge, projectTypeBadge, progressBarHtml, formatMoney, emptyBlock } from '../ui/project-widgets.js';
import { metaLabel } from '../ui/meta.js';
import { renderFilterBar, renderChip } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';

function projectCard(p) {
  const stats = p.stats || {};
  const forecast = p.forecast || {};
  const active = stats.activeSprint;
  const typeLinks = [];
  if (!p.archived) {
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/backlog">${escapeHtml(t('domain.workItem.status.backlog'))}</a>`);
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/board">${escapeHtml(t('pages.projects.actionBoard'))}</a>`);
    if (p.type === 'scrum') typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/planning">${escapeHtml(t('pages.projects.actionPlanning'))}</a>`);
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/standup">${escapeHtml(t('pages.projects.actionStandup'))}</a>`);
  }
  const memberCount = (p.members || []).length;
  const memberLabel = t(memberCount === 1 ? 'pages.projects.memberOne' : 'pages.projects.memberMany', { count: memberCount });
  const pointsSuffix = stats.pointsTotal
    ? escapeHtml(t('pages.projects.pointsSuffix', { done: stats.pointsDone ?? 0, total: stats.pointsTotal }))
    : '';
  const activeSprintLabel = active
    ? renderChip({ contentHtml: `<i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(t('pages.projects.activeSprintChip', { name: active.name, done: active.doneCount ?? 0, total: active.itemCount ?? 0 }))}` })
    : '';
  return `<article class="tt-card tt-project-card" data-project-id="${escapeHtml(p.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start mb-3">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(p.key)}</span>
            ${projectTypeBadge(p)}
            ${projectStatusBadge(p)}
          </div>
          <h2 class="h5 fw-bold mb-1"><a class="text-reset text-decoration-none" href="#/projects/${encodeURIComponent(p.id)}">${escapeHtml(p.name)}</a></h2>
          ${p.description ? `<p class="text-body-secondary small mb-2">${escapeHtml(p.description)}</p>` : ''}
          <div class="d-flex flex-wrap gap-2 small text-body-secondary">
            ${p.leadName ? `<span><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(p.leadName)}</span>` : ''}
            ${p.targetDate ? `<span><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projects.targetDate', { date: p.targetDate }))}</span>` : ''}
            ${p.currentPhase ? `<span><i class="bi bi-water me-1" aria-hidden="true"></i>${escapeHtml(metaLabel('waterfallPhases', p.currentPhase, p.currentPhase))}</span>` : ''}
            <span><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(memberLabel)}</span>
          </div>
        </div>
        <div class="tt-project-progress tt-min-w-190">
          <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(t('pages.projects.deliveryProgress'))}</span><strong>${escapeHtml(String(stats.progress ?? 0))}%</strong></div>
          ${progressBarHtml(stats.progress ?? 0, stats.progress >= 100 ? 'success' : 'primary', t('pages.projects.progressAria', { name: p.name }))}
          <div class="small text-body-secondary mt-1">${escapeHtml(t('pages.projects.workItemsDone', { done: stats.done ?? 0, total: stats.total ?? 0 }))}${pointsSuffix}</div>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2 mb-3 small">
        ${renderChip({ contentHtml: `<i class="bi bi-inbox" aria-hidden="true"></i>${escapeHtml(t('pages.projects.countTodo', { count: stats.todo ?? 0 }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-play-circle" aria-hidden="true"></i>${escapeHtml(t('pages.projects.countInProgress', { count: stats.inProgress ?? 0 }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-check2-all" aria-hidden="true"></i>${escapeHtml(t('pages.projects.countDone', { count: stats.done ?? 0 }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-cash-coin" aria-hidden="true"></i>${escapeHtml(t('pages.projects.forecastChip', { amount: formatMoney(forecast.forecastCost, forecast.currency) }))}` })}
        ${active ? activeSprintLabel : ''}
      </div>
      <div class="d-flex flex-wrap gap-2">${typeLinks.join('')}</div>
    </div>
  </article>`;
}

export async function renderProjectsPage(navCtx) {
  const projectPermissions = store.state.meta?.projectPermissions || null;
  const canManage = canOperation('project', 'create', projectPermissions, {
    capabilityFallback: ['app:scope_crepe:projects.manage'],
  });
  const query = navCtx.query || {};
  const type = query.type || '';
  const status = query.status || '';
  const search = query.search || '';
  const shell = renderShell({
    path: '/projects',
    title: t('pages.projects.title'),
    subtitle: t('pages.projects.subtitle'),
    actionsHtml: canManage ? `<button type="button" class="btn btn-primary" data-action="new-project"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projects.newProject'))}</button>` : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.projects.loading'))}</div></div>`,
  });

  let data;
  try {
    const params = {};
    if (type) params.type = type;
    if (status) params.status = status;
    if (search) params.search = search;
    if (status === 'archived') params.includeArchived = '1';
    data = await dataSource.listProjects(params);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projects.unableLoad'), notFoundLabel: t('pages.notFound.entity') });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const projects = data.projects || [];
  const counts = data.counts || {};
  renderPortfolioSidebar(shell, projects, { active: 'projects' });
  const projectTypeOptions = ['scrum', 'kanban', 'waterfall'].map((typeName) => `<option value="${typeName}"${type === typeName ? ' selected' : ''}>${escapeHtml(t(`domain.project.type.${typeName}`))}</option>`).join('');
  const filters = `<div class="d-flex flex-wrap gap-2 mb-3" data-portfolio-links>
      <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/roadmap"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projects.portfolioRoadmap'))}</a>
      <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projects.deliveryReport'))}</a>
    </div>
    ${renderFilterBar({ ariaLabel: t('pages.projects.filterAria'), filtersHtml: `    <div class="tt-filter">
      <label for="projects-type">${escapeHtml(t('pages.projects.methodology'))}</label>
      <select class="form-select" id="projects-type">
        <option value="">${escapeHtml(t('pages.projects.allMethodologies'))}</option>
        ${projectTypeOptions}
      </select>
    </div>
    <div class="tt-filter">
      <label for="projects-status">${escapeHtml(t('pages.routing.colStatus'))}</label>
      <select class="form-select" id="projects-status">
        <option value="">${escapeHtml(t('pages.projects.allActiveViews'))}</option>
        <option value="active"${status === 'active' ? ' selected' : ''}>${escapeHtml(t('domain.project.status.active'))}</option>
        <option value="on_hold"${status === 'on_hold' ? ' selected' : ''}>${escapeHtml(t('domain.project.status.on_hold'))}</option>
        <option value="completed"${status === 'completed' ? ' selected' : ''}>${escapeHtml(t('domain.project.status.completed'))}</option>
        <option value="archived"${status === 'archived' ? ' selected' : ''}>${escapeHtml(t('domain.project.status.archived'))}</option>
      </select>
    </div>
    <div class="tt-filter tt-filter-grow">
      <label for="projects-search">${escapeHtml(t('pages.projects.searchLabel'))}</label>
      <input class="form-control" id="projects-search" type="search" value="${escapeHtml(search)}" placeholder="${escapeHtml(t('pages.projects.searchPlaceholder'))}">
    </div>
  ` })}
  <div class="d-flex flex-wrap gap-2 mb-3">
    ${renderChip({ contentHtml: `<i class="bi bi-kanban" aria-hidden="true"></i>${escapeHtml(t('pages.projects.shownChip', { count: data.total ?? projects.length }))}` })}
    ${renderChip({ contentHtml: `<i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(t('pages.projects.scrumChip', { count: counts.scrum ?? 0 }))}` })}
    ${renderChip({ contentHtml: `<i class="bi bi-columns-gap" aria-hidden="true"></i>${escapeHtml(t('pages.projects.kanbanChip', { count: counts.kanban ?? 0 }))}` })}
    ${renderChip({ contentHtml: `<i class="bi bi-water" aria-hidden="true"></i>${escapeHtml(t('pages.projects.waterfallChip', { count: counts.waterfall ?? 0 }))}` })}
    ${badge(t('pages.projects.forecastBadge'), 'secondary', 'bi-calculator')}
  </div>`;

  shell.contentEl.innerHTML = `${filters}
    <div class="tt-project-list">${projects.length
      ? `<section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.projects.title'))}"><div class="tt-card-body tt-card-body-flush"><table id="projects-table" aria-label="${escapeHtml(t('pages.projects.title'))}"></table></div></section>`
      : emptyBlock('bi-kanban', t('pages.projects.emptyTitle'), canManage ? t('pages.projects.emptyMessageManager') : t('pages.projects.emptyMessageOther'))}</div>`;
  if (projects.length) {
    initDataTable('#projects-table', {
      entityLabel: t('pages.projects.title'),
      data: projects,
      pagination: projects.length > 10,
      search: true,
      searchPlaceholder: t('pages.projects.searchPlaceholder'),
      rowAttributes: (row) => ({ 'data-project-row': row.id || '' }),
      columns: [{
        field: 'name',
        title: t('pages.projects.title'),
        sortable: true,
        formatter: (value, row) => projectCard(row),
      }],
    });
  }

  const navigate = (patch) => {
    const next = { type, status, search, ...patch };
    const q = new URLSearchParams();
    if (next.type) q.set('type', next.type);
    if (next.status) q.set('status', next.status);
    if (next.search) q.set('search', next.search);
    window.location.hash = `#/projects${q.toString() ? '?' + q.toString() : ''}`;
    window.dispatchEvent(new HashChangeEvent('hashchange'));
  };

  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.id === 'projects-type') navigate({ type: event.target.value });
    if (event.target.id === 'projects-status') navigate({ status: event.target.value });
  });
  let searchTimer = null;
  shell.contentEl.addEventListener('input', (event) => {
    if (event.target.id !== 'projects-search') return;
    clearTimeout(searchTimer);
    const value = event.target.value;
    searchTimer = setTimeout(() => navigate({ search: value }), 350);
  });

  const openNewProject = async () => {
    try {
      const created = await openFormModal({
        title: t('pages.projects.newProject'),
        formName: 'project',
        values: { type: 'scrum', status: 'active', sprintLengthDays: 10 },
        submitLabel: t('pages.projects.createSubmit'),
        onSubmit: (values) => dataSource.createProject(values),
      });
      if (created && created.id) {
        toast(t('pages.projects.createdToast', { key: created.key, name: created.name }), { type: 'success', title: t('pages.projects.createdTitle') });
        window.location.hash = `#/projects/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || t('pages.projects.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') });
    }
  };

  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="new-project"]')) return;
    await openNewProject();
  });

  if ((query.new === '1' || query.new === 1 || query.new === 'true') && canManage) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/projects`);
    openNewProject();
  }
}
