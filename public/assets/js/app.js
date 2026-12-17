/**
 * Tiny Tickets browser entry point.
 *
 * Boot sequence: read /api/auth/session (initialised? signed in? CSRF token),
 * load /api/auth/context when signed in, then start the hash router. Every
 * page is assembled in JavaScript and talks to the backend exclusively via
 * the dataSource abstraction.
 */
import { http, dataSource } from './data/index.js';
import { store } from './core/store.js';
import { Router } from './core/router.js';
import { renderShell, renderPublicLayout } from './ui/shell.js';
import { escapeHtml } from './core/dom.js';
import { renderSetupPage } from './pages/setup.js';
import { renderLoginPage } from './pages/login.js';
import { renderDashboardPage } from './pages/dashboard.js';
import { renderTicketsPage } from './pages/tickets.js';
import { renderTicketNewPage } from './pages/ticket-new.js';
import { renderTicketDetailPage } from './pages/ticket-detail.js';
import { renderChangesPage } from './pages/changes.js';
import { renderChangeNewPage } from './pages/change-new.js';
import { renderChangeDetailPage } from './pages/change-detail.js';
import { renderUsersPage } from './pages/users.js';
import { renderGroupsPage } from './pages/groups.js';
import { renderAssetsPage } from './pages/assets.js';
import { renderRoutingPage } from './pages/routing.js';
import { renderTenantsPage } from './pages/tenants.js';
import { renderNotificationsPage } from './pages/notifications.js';
import { renderMailPage } from './pages/mail.js';
import { renderProblemsPage } from './pages/problems.js';
import { renderProblemDetailPage } from './pages/problem-detail.js';
import { renderServiceRequestsPage } from './pages/service-requests.js';
import { renderKnowledgePage } from './pages/knowledge.js';
import { renderReportsPage } from './pages/reports.js';
import { renderCategoriesPage } from './pages/categories.js';
import { renderSlaPage } from './pages/sla.js';
import { renderDcimPage } from './pages/dcim.js';
import { renderPrivacyPage } from './pages/privacy.js';
import { renderUnsubscribePage } from './pages/unsubscribe.js';
import { renderNotFoundPage, renderForbiddenPage } from './pages/not-found.js';

const router = new Router({ fallback: () => renderNotFoundPage() });

function rememberIntendedRoute() {
  try {
    const hash = window.location.hash;
    if (hash && hash.startsWith('#/') && !hash.startsWith('#/login') && !hash.startsWith('#/setup')) {
      window.sessionStorage.setItem('tiny-tickets-intended', hash);
    }
  } catch (error) {
    /* sessionStorage may be unavailable */
  }
}

function redirect(path) {
  router.navigate(path, { replace: true });
}

function renderFatal(error) {
  const message = error && error.message ? error.message : 'An unexpected error occurred while rendering this page.';
  const card = `
    <div class="tt-card">
      <div class="tt-card-body tt-error-page">
        <div class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:54px;height:54px;font-size:1.45rem;"><i class="bi bi-bug" aria-hidden="true"></i></div>
        <h2 class="h5 fw-bold mb-2">Something went wrong</h2>
        <p class="text-body-secondary mb-4">${escapeHtml(message)}</p>
        <a class="btn btn-outline-secondary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Reload page</a>
      </div>
    </div>`;
  if (store.state.authenticated) {
    renderShell({ path: '', title: 'Something went wrong', subtitle: 'The page could not be rendered.', contentHtml: card });
  } else {
    renderPublicLayout({ contentHtml: `<div class="tt-public-card tt-public-card-wide">${card}</div>`, showBrandLink: false });
  }
}

const safe = (pageFn) => async (ctx) => {
  try {
    await pageFn(ctx);
  } catch (error) {
    console.error('Page error', error);
    if (ctx.isCurrent()) renderFatal(error);
  }
};

/**
 * Wrap a page with session and permission checks. Permissions are enforced by
 * the API as well; this guard only avoids rendering pages a user cannot use.
 */
const guard = (pageFn, permissions = []) => safe(async (ctx) => {
  if (!store.state.authenticated) {
    rememberIntendedRoute();
    redirect('/login');
    return;
  }
  if (permissions.length && !permissions.some((permission) => store.can(permission))) {
    renderForbiddenPage();
    return;
  }
  await pageFn(ctx);
});

router
  .add('/', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    if (!store.state.authenticated) return redirect('/login');
    return redirect('/dashboard');
  }))
  .add('/setup', safe(async (ctx) => {
    if (store.state.initialized) return redirect(store.state.authenticated ? '/dashboard' : '/login');
    return renderSetupPage(ctx);
  }))
  .add('/login', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    if (store.state.authenticated) return redirect('/dashboard');
    return renderLoginPage();
  }))
  .add('/unsubscribe', safe(async (ctx) => {
    if (!store.state.initialized) return redirect('/setup');
    return renderUnsubscribePage(ctx);
  }))
  .add('/privacy', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    return renderPrivacyPage();
  }))
  .add('/dashboard', guard(renderDashboardPage))
  .add('/tickets', guard(renderTicketsPage))
  .add('/tickets/new', guard(renderTicketNewPage, ['tickets.create']))
  .add('/tickets/:id', guard(renderTicketDetailPage))
  .add('/changes', guard(renderChangesPage, ['changes.viewBasic', 'changes.viewAll']))
  .add('/changes/new', guard(renderChangeNewPage, ['changes.manage']))
  .add('/changes/:id', guard(renderChangeDetailPage, ['changes.viewBasic', 'changes.viewAll']))
  .add('/admin/users', guard(renderUsersPage, ['admin.users']))
  .add('/admin/groups', guard(renderGroupsPage, ['admin.groups']))
  .add('/admin/assets', guard(renderAssetsPage, ['assets.view']))
  .add('/my-cis', guard(renderAssetsPage))
  .add('/admin/routing', guard(renderRoutingPage, ['admin.routing']))
  .add('/admin/tenants', guard(renderTenantsPage, ['admin.tenants', 'admin.tenant']))
  .add('/admin/notifications', guard(renderNotificationsPage, ['admin.notifications']))
  .add('/admin/mail', guard(renderMailPage, ['admin.mail', 'admin.notifications']))
  .add('/problems', guard(renderProblemsPage, ['problems.viewAll', 'problems.create', 'problems.manage']))
  .add('/problems/:id', guard(renderProblemDetailPage, ['problems.viewAll', 'problems.create', 'problems.manage']))
  .add('/service-requests', guard(renderServiceRequestsPage, ['service_requests.viewAll', 'service_requests.viewOwn', 'service_requests.create', 'service_requests.manage']))
  .add('/knowledge', guard(renderKnowledgePage, ['knowledge.viewAll', 'knowledge.viewPublished', 'knowledge.create', 'knowledge.manage']))
  .add('/reports', guard(renderReportsPage))
  .add('/dcim', guard(renderDcimPage, ['assets.view']))
  .add('/admin/categories', guard(renderCategoriesPage, ['admin.categories']))
  .add('/admin/sla', guard(renderSlaPage, ['admin.sla']));

http.setUnauthorizedHandler(() => {
  if (!store.state.authenticated) return;
  rememberIntendedRoute();
  store.clearAuth();
  dataSource.clearFormCache();
  router.navigate('/login', { replace: true });
});

async function boot() {
  try {
    const session = await dataSource.session();
    store.setSessionInfo(session);
    store.set({
      initialized: Boolean(session.initialized),
      authenticated: Boolean(session.authenticated),
      csrfToken: session.csrfToken || null,
    });

    if (session.initialized && session.authenticated) {
      try {
        const context = await dataSource.getContext();
        store.applyContext(context);
      } catch (error) {
        if (error && error.status === 401) {
          store.clearAuth();
        } else {
          throw error;
        }
      }
    }
  } catch (error) {
    const app = document.getElementById('app');
    app.innerHTML = `
      <div class="app-boot">
        <div class="tt-public-card text-center" style="max-width:480px;">
          <span class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:54px;height:54px;font-size:1.45rem;"><i class="bi bi-cloud-slash" aria-hidden="true"></i></span>
          <h1 class="h5 fw-bold mb-2">Tiny Tickets could not start</h1>
          <p class="text-body-secondary mb-4">${escapeHtml(error && error.message ? error.message : 'The server did not respond.')}</p>
          <a class="btn btn-primary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}">Try again</a>
        </div>
      </div>`;
    return;
  }
  router.start();
}

boot();
