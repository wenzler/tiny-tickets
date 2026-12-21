/**
 * Project portfolio: filter Scrum, Kanban and Waterfall projects, see delivery
 * progress and create projects with the data-driven project form.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderPortfolioSidebar } from '../ui/plugin-sidebar.js';
import { projectStatusBadge, projectTypeBadge, progressBarHtml, formatMoney, emptyBlock } from '../ui/project-widgets.js';
import { metaLabel } from '../ui/meta.js';
import { renderFilterBar, renderChip } from '../ui/components.js';

function projectCard(p) {
  const stats = p.stats || {};
  const forecast = p.forecast || {};
  const active = stats.activeSprint;
  const typeLinks = [];
  if (!p.archived) {
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/backlog">Backlog</a>`);
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/board">Board</a>`);
    if (p.type === 'scrum') typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/planning">Planning</a>`);
    typeLinks.push(`<a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id)}/standup">Standup</a>`);
  }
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
            ${p.targetDate ? `<span><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Target ${escapeHtml(p.targetDate)}</span>` : ''}
            ${p.currentPhase ? `<span><i class="bi bi-water me-1" aria-hidden="true"></i>${escapeHtml(metaLabel('waterfallPhases', p.currentPhase, p.currentPhase))}</span>` : ''}
            <span><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(String((p.members || []).length))} member${(p.members || []).length === 1 ? '' : 's'}</span>
          </div>
        </div>
        <div class="tt-project-progress tt-min-w-190">
          <div class="d-flex justify-content-between small mb-1"><span>Delivery progress</span><strong>${escapeHtml(String(stats.progress ?? 0))}%</strong></div>
          ${progressBarHtml(stats.progress ?? 0, stats.progress >= 100 ? 'success' : 'primary', `${p.name} progress`)}
          <div class="small text-body-secondary mt-1">${escapeHtml(String(stats.done ?? 0))} of ${escapeHtml(String(stats.total ?? 0))} work items done${stats.pointsTotal ? ` · ${escapeHtml(String(stats.pointsDone ?? 0))}/${escapeHtml(String(stats.pointsTotal))} pts` : ''}</div>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2 mb-3 small">
        ${renderChip({ contentHtml: `<i class="bi bi-inbox" aria-hidden="true"></i>${escapeHtml(String(stats.todo ?? 0))} to do` })}
        ${renderChip({ contentHtml: `<i class="bi bi-play-circle" aria-hidden="true"></i>${escapeHtml(String(stats.inProgress ?? 0))} in progress` })}
        ${renderChip({ contentHtml: `<i class="bi bi-check2-all" aria-hidden="true"></i>${escapeHtml(String(stats.done ?? 0))} done` })}
        ${renderChip({ contentHtml: `<i class="bi bi-cash-coin" aria-hidden="true"></i>Forecast ${escapeHtml(formatMoney(forecast.forecastCost, forecast.currency))}` })}
        ${active ? `${renderChip({ contentHtml: `<i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(active.name)} · ${escapeHtml(String(active.doneCount ?? 0))}/${escapeHtml(String(active.itemCount ?? 0))} done` })}` : ''}
      </div>
      <div class="d-flex flex-wrap gap-2">${typeLinks.join('')}</div>
    </div>
  </article>`;
}

export async function renderProjectsPage(navCtx) {
  const canManage = typeof store.state.meta?.projectPermissions?.canCreate === 'boolean'
    ? store.state.meta.projectPermissions.canCreate
    : store.can('app:scope_crepe:projects.manage');
  const query = navCtx.query || {};
  const type = query.type || '';
  const status = query.status || '';
  const search = query.search || '';
  const shell = renderShell({
    path: '/projects',
    title: 'Projects',
    subtitle: 'Plan and deliver work with Scrum, Kanban or Waterfall methodologies.',
    actionsHtml: canManage ? '<button type="button" class="btn btn-primary" data-action="new-project"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New project</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading projects…</div></div>',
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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load projects', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const projects = data.projects || [];
  const counts = data.counts || {};
  renderPortfolioSidebar(shell, projects, { active: 'projects' });
  const filters = `<div class="d-flex flex-wrap gap-2 mb-3" data-portfolio-links>
      <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/roadmap"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>Portfolio roadmap</a>
      <a class="btn btn-sm btn-outline-secondary" href="#/portfolio/report"><i class="bi bi-clipboard-data me-1" aria-hidden="true"></i>Delivery report</a>
    </div>
    ${renderFilterBar({ ariaLabel: "Filter projects", filtersHtml: `    <div class="tt-filter">
      <label for="projects-type">Methodology</label>
      <select class="form-select" id="projects-type">
        <option value="">All methodologies</option>
        ${(['scrum', 'kanban', 'waterfall']).map((t) => `<option value="${t}"${type === t ? ' selected' : ''}>${t[0].toUpperCase() + t.slice(1)}</option>`).join('')}
      </select>
    </div>
    <div class="tt-filter">
      <label for="projects-status">Status</label>
      <select class="form-select" id="projects-status">
        <option value="">All active views</option>
        <option value="active"${status === 'active' ? ' selected' : ''}>Active</option>
        <option value="on_hold"${status === 'on_hold' ? ' selected' : ''}>On hold</option>
        <option value="completed"${status === 'completed' ? ' selected' : ''}>Completed</option>
        <option value="archived"${status === 'archived' ? ' selected' : ''}>Archived</option>
      </select>
    </div>
    <div class="tt-filter tt-filter-grow">
      <label for="projects-search">Search</label>
      <input class="form-control" id="projects-search" type="search" value="${escapeHtml(search)}" placeholder="Name, key or description">
    </div>
  ` })}
  <div class="d-flex flex-wrap gap-2 mb-3">
    ${renderChip({ contentHtml: `<i class="bi bi-kanban" aria-hidden="true"></i>${escapeHtml(String(data.total ?? projects.length))} shown` })}
    ${renderChip({ contentHtml: `<i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(String(counts.scrum ?? 0))} Scrum` })}
    ${renderChip({ contentHtml: `<i class="bi bi-columns-gap" aria-hidden="true"></i>${escapeHtml(String(counts.kanban ?? 0))} Kanban` })}
    ${renderChip({ contentHtml: `<i class="bi bi-water" aria-hidden="true"></i>${escapeHtml(String(counts.waterfall ?? 0))} Waterfall` })}
    ${badge('Forecasts are planning estimates', 'secondary', 'bi-calculator')}
  </div>`;

  shell.contentEl.innerHTML = `${filters}
    <div class="tt-project-list">${projects.length
      ? projects.map(projectCard).join('')
      : emptyBlock('bi-kanban', 'No projects match these filters', canManage ? 'Create a project or clear the filters to see the portfolio.' : 'Ask a project manager to create a project for this tenant.')}</div>`;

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
        title: 'New project',
        formName: 'project',
        values: { type: 'scrum', status: 'active', sprintLengthDays: 10 },
        submitLabel: 'Create project',
        onSubmit: (values) => dataSource.createProject(values),
      });
      if (created && created.id) {
        toast(`${created.key} · ${created.name} created.`, { type: 'success', title: 'Project created' });
        window.location.hash = `#/projects/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || 'Unable to create project.', { type: 'danger', title: 'Create failed' });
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
