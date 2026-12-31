/**
 * Tiny Tickets service-desk framework custom slot adapters. Mounts the rich
 * service-desk screens inside framework-projected slots and routes every app
 * call through the projected method client.
 */
import { registerFrameworkSlot } from '../../framework/slots.js';
import { setTinyTicketsDataContext } from './data.js';
import { setTinyTicketsSlotContext } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';
import { renderDashboardPage } from './dashboard.js';
import { renderTicketsPage } from './tickets.js';
import { renderTicketNewPage } from './ticket-new.js';
import { renderTicketDetailPage } from './ticket-detail.js';
import { renderServiceRequestsPage } from './service-requests.js';
import { renderKnowledgePage } from './knowledge.js';
import { renderViewsPage } from './views.js';
import { renderRoutingPage } from './routing.js';
import { renderSupportQueuesPage } from './support-queues.js';
import { renderSlaPage } from './sla.js';
import { renderServicesPage, renderServiceProfilePage } from './services.js';
import { renderOperationsPage } from './operations.js';
import { renderAssetsPage } from './assets.js';
import { renderDcimPage } from './dcim.js';
import { renderChangesPage } from './changes.js';
import { renderChangeNewPage } from './change-new.js';
import { renderChangeDetailPage } from './change-detail.js';
import { renderChangeTemplatesPage } from './change-templates.js';
import { renderChangeCalendarPage } from './change-calendar.js';
import { renderProblemsPage } from './problems.js';
import { renderProblemDetailPage } from './problem-detail.js';
import { renderReleasesPage } from './releases.js';
import { renderReleaseDetailPage } from './release-detail.js';
import { renderImprovementPage } from './improvement.js';
import { renderCustomersPage } from './customers.js';
import { renderReportsPage } from './reports.js';
import { renderKpiReportPage } from './report-kpis.js';

function routePath(api, fallback) {
  let route = api?.screen?.metadata?.route || api?.screen?.route;
  if (typeof route === 'string' && route.startsWith('/')) {
    Object.entries(api?.routeParams || {}).forEach(([key, value]) => {
      route = route.replace(new RegExp(`:${key}(?=/|$)`), encodeURIComponent(String(value ?? '')));
    });
    if (!route.includes(':')) return route;
  }
  const hash = String(window.location.hash || '').replace(/^#/, '').split('?')[0];
  return hash && hash.startsWith('/') ? hash : fallback;
}

function mountSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-tiny-tickets-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('ui.table.loading'))}</div></div>`;
  setTimeout(() => {
    const navCtx = {
      path: options.path || routePath(api, '/dashboard'),
      query: api?.routeQuery || {},
      params: api?.routeParams || {},
      isCurrent: () => true,
    };
    setTinyTicketsDataContext(api);
    setTinyTicketsSlotContext({ root });
    Promise.resolve()
      .then(() => render(navCtx))
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('ui.table.loadingFailed')) });
        toast(error?.message || t('ui.table.loadingFailed'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export function registerTinyTicketsSlots() {
  registerFrameworkSlot('tiny-tickets-dashboard', (api) => mountSlot(api, renderDashboardPage, { path: '/dashboard' }));
  registerFrameworkSlot('tiny-tickets-tickets', (api) => mountSlot(api, renderTicketsPage, { path: '/tickets' }));
  registerFrameworkSlot('tiny-tickets-ticket-new', (api) => mountSlot(api, renderTicketNewPage, { path: '/tickets/new' }));
  registerFrameworkSlot('tiny-tickets-ticket-detail', (api) => mountSlot(api, renderTicketDetailPage));
  registerFrameworkSlot('tiny-tickets-views', (api) => mountSlot(api, renderViewsPage, { path: '/views' }));
  registerFrameworkSlot('tiny-tickets-service-requests', (api) => mountSlot(api, renderServiceRequestsPage, { path: '/service-requests' }));
  registerFrameworkSlot('tiny-tickets-knowledge', (api) => mountSlot(api, renderKnowledgePage, { path: '/knowledge' }));
  registerFrameworkSlot('tiny-tickets-routing', (api) => mountSlot(api, renderRoutingPage, { path: '/data/routing' }));
  registerFrameworkSlot('tiny-tickets-support-queues', (api) => mountSlot(api, renderSupportQueuesPage, { path: '/data/support-queues' }));
  registerFrameworkSlot('tiny-tickets-sla', (api) => mountSlot(api, renderSlaPage, { path: '/sla' }));
  registerFrameworkSlot('tiny-tickets-services', (api) => mountSlot(api, renderServicesPage, { path: '/services' }));
  registerFrameworkSlot('tiny-tickets-service-profile', (api) => mountSlot(api, renderServiceProfilePage));
  registerFrameworkSlot('tiny-tickets-operations', (api) => mountSlot(api, renderOperationsPage, { path: '/reports/operations' }));
  registerFrameworkSlot('tiny-tickets-assets', (api) => mountSlot(api, renderAssetsPage, { path: '/configuration' }));
  registerFrameworkSlot('tiny-tickets-my-cis', (api) => mountSlot(api, renderAssetsPage, { path: '/my-cis' }));
  registerFrameworkSlot('tiny-tickets-dcim', (api) => mountSlot(api, renderDcimPage, { path: '/dcim' }));
  registerFrameworkSlot('tiny-tickets-changes', (api) => mountSlot(api, renderChangesPage, { path: '/changes' }));
  registerFrameworkSlot('tiny-tickets-change-new', (api) => mountSlot(api, renderChangeNewPage, { path: '/changes/new' }));
  registerFrameworkSlot('tiny-tickets-change-detail', (api) => mountSlot(api, renderChangeDetailPage));
  registerFrameworkSlot('tiny-tickets-change-templates', (api) => mountSlot(api, renderChangeTemplatesPage, { path: '/change-templates' }));
  registerFrameworkSlot('tiny-tickets-change-calendar', (api) => mountSlot(api, renderChangeCalendarPage, { path: '/change-calendar' }));
  registerFrameworkSlot('tiny-tickets-problems', (api) => mountSlot(api, renderProblemsPage, { path: '/problems' }));
  registerFrameworkSlot('tiny-tickets-problem-detail', (api) => mountSlot(api, renderProblemDetailPage));
  registerFrameworkSlot('tiny-tickets-releases', (api) => mountSlot(api, renderReleasesPage, { path: '/releases' }));
  registerFrameworkSlot('tiny-tickets-release-detail', (api) => mountSlot(api, renderReleaseDetailPage));
  registerFrameworkSlot('tiny-tickets-improvement', (api) => mountSlot(api, renderImprovementPage, { path: '/improvement' }));
  registerFrameworkSlot('tiny-tickets-improvement-report', (api) => mountSlot(api, renderImprovementPage, { path: '/reports/improvement' }));
  registerFrameworkSlot('tiny-tickets-customers', (api) => mountSlot(api, renderCustomersPage, { path: '/customers' }));
  registerFrameworkSlot('tiny-tickets-reports', (api) => mountSlot(api, renderReportsPage, { path: '/reports' }));
  registerFrameworkSlot('tiny-tickets-report-kpis', (api) => mountSlot(api, renderKpiReportPage, { path: '/reports/kpis' }));
}
registerTinyTicketsSlots();
