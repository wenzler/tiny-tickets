/**
 * Scope Crepe framework custom slot adapters. Mounts the rich project screen
 * components inside framework-projected slots and routes all service calls
 * through the projected method client.
 */
import { registerFrameworkSlot } from '../../framework/slots.js';
import { setProjectDataContext } from './data.js';
import { setProjectSlotContext } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';
import { renderProjectsPage } from './projects.js';
import { renderProjectOverviewPage } from './project-overview.js';
import { renderProjectBacklogPage } from './project-backlog.js';
import { renderProjectBoardPage } from './project-board.js';
import { renderProjectPlanningPage } from './project-planning.js';
import { renderProjectStandupPage } from './project-standup.js';
import { renderProjectCeremoniesPage } from './project-ceremonies.js';
import { renderProjectCeremonyRecordsPage } from './project-ceremony-records.js';
import { renderProjectPrince2Page } from './project-prince2.js';
import { renderRoadmapPage, renderPortfolioRoadmapPage } from './roadmap.js';
import { renderPortfolioReportPage } from './portfolio-report.js';
import { renderSprintReviewPage } from './sprint-review.js';
import { renderWorkItemDetailPage } from './work-item-detail.js';

function currentRoutePath(api, fallback) {
  const route = api?.screen?.metadata?.route || api?.screen?.route;
  if (typeof route === 'string' && route.startsWith('/')) return route;
  const hash = String(window.location.hash || '').replace(/^#/, '').split('?')[0];
  return hash && hash.startsWith('/') ? hash : fallback;
}

function mountProjectSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-project-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.projects.loading'))}</div></div>`;
  setTimeout(() => {
    const path = options.path || currentRoutePath(api, '/projects');
    const navCtx = {
      path,
      query: api?.routeQuery || {},
      params: api?.routeParams || {},
      isCurrent: () => true,
    };
    setProjectDataContext(api);
    setProjectSlotContext({ root });
    Promise.resolve()
      .then(() => {
        if (options.select) return options.select(api, path, navCtx);
        return render(navCtx);
      })
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('pages.projects.unableLoad')) });
        toast(error?.message || t('pages.projects.unableLoad'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export async function projectsPortfolioSlot(api) { return mountProjectSlot(api, renderProjectsPage, { path: '/projects' }); }
export async function projectsRoadmapSlot(api) {
  return mountProjectSlot(api, renderRoadmapPage, {
    select: (_api, path, navCtx) => path.startsWith('/portfolio/roadmap') ? renderPortfolioRoadmapPage(navCtx) : renderRoadmapPage(navCtx),
  });
}
export async function projectsPortfolioReportSlot(api) { return mountProjectSlot(api, renderPortfolioReportPage, { path: '/portfolio/report' }); }
export async function projectOverviewSlot(api) { return mountProjectSlot(api, renderProjectOverviewPage); }
export async function projectBacklogSlot(api) { return mountProjectSlot(api, renderProjectBacklogPage); }
export async function projectBoardSlot(api) { return mountProjectSlot(api, renderProjectBoardPage); }
export async function projectPlanningSlot(api) { return mountProjectSlot(api, renderProjectPlanningPage); }
export async function projectStandupSlot(api) { return mountProjectSlot(api, renderProjectStandupPage); }
export async function projectCeremoniesSlot(api) { return mountProjectSlot(api, renderProjectCeremoniesPage); }
export async function projectCeremonyRecordsSlot(api) { return mountProjectSlot(api, renderProjectCeremonyRecordsPage); }
export async function projectPrince2Slot(api) { return mountProjectSlot(api, renderProjectPrince2Page); }
export async function sprintReviewSlot(api) { return mountProjectSlot(api, renderSprintReviewPage); }
export async function workItemDetailSlot(api) { return mountProjectSlot(api, renderWorkItemDetailPage); }

export function registerProjectSlots() {
  registerFrameworkSlot('projects-portfolio', projectsPortfolioSlot);
  registerFrameworkSlot('projects-roadmap', projectsRoadmapSlot);
  registerFrameworkSlot('projects-portfolio-report', projectsPortfolioReportSlot);
  registerFrameworkSlot('project-overview', projectOverviewSlot);
  registerFrameworkSlot('project-backlog', projectBacklogSlot);
  registerFrameworkSlot('project-board', projectBoardSlot);
  registerFrameworkSlot('project-planning', projectPlanningSlot);
  registerFrameworkSlot('project-standup', projectStandupSlot);
  registerFrameworkSlot('project-ceremonies', projectCeremoniesSlot);
  registerFrameworkSlot('project-ceremony-records', projectCeremonyRecordsSlot);
  registerFrameworkSlot('project-prince2', projectPrince2Slot);
  registerFrameworkSlot('sprint-review', sprintReviewSlot);
  registerFrameworkSlot('work-item-detail', workItemDetailSlot);
}

registerProjectSlots();
