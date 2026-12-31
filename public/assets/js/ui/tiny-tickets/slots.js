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
}
registerTinyTicketsSlots();
