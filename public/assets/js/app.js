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
import { renderForgotPasswordPage, renderResetPasswordPage } from './pages/password-reset.js';
import { renderUnsubscribePage } from './pages/unsubscribe.js';
import { renderFeedbackPage } from './ui/tiny-tickets/feedback.js';
import { renderKnowledgeFeedbackPage } from './ui/tiny-tickets/knowledge-feedback.js';
import { renderNotFoundPage, renderForbiddenPage } from './pages/not-found.js';
import { MODULES } from './modules/index.js';
import { routeDecision } from './core/authorization.js';
import { initContactLinks } from './ui/contacts.js';
import { mainAppHash } from './core/main-app.js';
import { ensureTemplates } from './ui/view.js';
import { initI18n, t, tOptional } from './i18n/messages.js';
import { createFrameworkRuntime } from './framework/index.js';
import './ui/sale-sail-slots.js';
import './ui/work-plaza-slots.js';
import './ui/skywriter-slots.js';
import './ui/projects/slots.js';
import './ui/drawer/slots.js';
import './ui/governance/slots.js';
import './ui/tiny-tickets/slots.js';

const router = new Router({ fallback: (ctx) => renderNotFoundPage(ctx) });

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
  const message = error && error.message ? error.message : t('app.fatalMessage');
  const card = `
    <div class="tt-card">
      <div class="tt-card-body tt-error-page">
        <div class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:54px;height:54px;font-size:1.45rem;"><i class="bi bi-bug" aria-hidden="true"></i></div>
        <h2 class="h5 fw-bold mb-2">${escapeHtml(t('app.fatalTitle'))}</h2>
        <p class="text-body-secondary mb-4">${escapeHtml(message)}</p>
        <a class="btn btn-outline-secondary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('app.reload'))}</a>
      </div>
    </div>`;
  if (store.state.authenticated) {
    renderShell({ path: '', title: t('app.fatalTitle'), subtitle: t('app.fatalSubtitle'), contentHtml: card });
  } else {
    renderPublicLayout({ contentHtml: `<div class="tt-public-card tt-public-card-wide">${card}</div>`, showBrandLink: false });
  }
}

const frameworkRuntime = createFrameworkRuntime({ router, dataSource });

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
const guard = (pageFn, permissions = [], plugin = null, app = null, routeView = null) => safe(async (ctx) => {
  if (!store.state.authenticated) {
    rememberIntendedRoute();
    redirect('/login');
    return;
  }
  if (store.state.mfaEnrollmentRequired && ctx.path !== '/account/security') {
    redirect('/account/security');
    return;
  }
  const decision = routeDecision({ permissions, plugin, app, view: routeView || ctx.routeView || null, path: ctx.path });
  if (!decision.allowed) {
    renderForbiddenPage({
      path: ctx.path,
      pluginId: decision.pluginId || plugin || app || '',
      message: decision.reason === 'disabled' ? t('app.disabledApp') : t('app.forbidden'),
    });
    return;
  }
  await pageFn({ ...ctx, routeView });
});

router
  .add('/', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    if (!store.state.authenticated) return redirect('/login');
    return redirect(mainAppHash().slice(1));
  }))
  .add('/setup', safe(async (ctx) => {
    if (store.state.initialized) return redirect(store.state.authenticated ? mainAppHash().slice(1) : '/login');
    return renderSetupPage(ctx);
  }))
  .add('/login', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    if (store.state.authenticated) return redirect(mainAppHash().slice(1));
    return renderLoginPage();
  }))
  .add('/forgot-password', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    if (store.state.authenticated) return redirect(mainAppHash().slice(1));
    return renderForgotPasswordPage();
  }))
  .add('/reset-password', safe(async () => {
    if (!store.state.initialized) return redirect('/setup');
    return renderResetPasswordPage();
  }))
  .add('/unsubscribe', safe(async (ctx) => {
    if (!store.state.initialized) return redirect('/setup');
    return renderUnsubscribePage(ctx);
  }))
  .add('/feedback', safe(async (ctx) => {
    if (!store.state.initialized) return redirect('/setup');
    return renderFeedbackPage(ctx);
  }))
  .add('/knowledge-feedback', safe(async (ctx) => {
    if (!store.state.initialized) return redirect('/setup');
    return renderKnowledgeFeedbackPage(ctx);
  }));

// Module routes are registered from the shared frontend registry. Each page is
// loaded lazily from the module's own descriptor so adding a sub-system does
// not require editing this entry point.
for (const module of MODULES) {
  for (const route of module.routes || []) {
    const page = async (ctx) => {
      const loaded = await route.load();
      const render = loaded[route.exportName];
      if (typeof render !== 'function') throw new Error(`Page handler ${route.exportName} is missing for ${route.path}.`);
      await render({ ...ctx, routeView: route.view || null });
    };
    router.add(route.path, guard(page, route.permissions || [], route.plugin || module.plugin || null, route.app || module.app || null, route.view || null));
  }
}

http.setUnauthorizedHandler(() => {
  if (!store.state.authenticated) return;
  rememberIntendedRoute();
  store.clearAuth();
  dataSource.clearFormCache();
  router.navigate('/login', { replace: true });
});

initContactLinks();

async function boot() {
  const templatesReady = ensureTemplates().catch((error) => {
    console.warn('UI templates could not be loaded; using built-in fallbacks.', error);
  });
  const i18nReady = initI18n().catch((error) => {
    console.warn('Message catalogs could not be loaded; using English fallback.', error);
  });
  try {
    let requestedTenant = '';
    try {
      const pathMatch = String(window.location.pathname || '').match(/\/t\/([a-z0-9][a-z0-9-]{0,31})(?:\/|$)/i);
      if (pathMatch) requestedTenant = pathMatch[1].toLowerCase();
      if (!requestedTenant) requestedTenant = new URLSearchParams(window.location.search).get('tenant') || '';
      if (!requestedTenant && window.location.hash.includes('?')) {
        requestedTenant = new URLSearchParams(window.location.hash.split('?')[1] || '').get('tenant') || '';
      }
    } catch (error) { /* ignore */ }
    const session = await dataSource.session(requestedTenant);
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
        if (context.mfaEnrollmentRequired && !window.location.hash.startsWith('#/account/security')) {
          window.location.hash = '#/account/security';
        }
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
          <h1 class="h5 fw-bold mb-2">${escapeHtml(tOptional('app.bootTitle') ?? 'Tiny Tickets could not start')}</h1>
          <p class="text-body-secondary mb-4">${escapeHtml(error && error.message ? error.message : (tOptional('app.bootMessage') ?? 'The server did not respond.'))}</p>
          <a class="btn btn-primary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}">${escapeHtml(tOptional('app.tryAgain') ?? 'Try again')}</a>
        </div>
      </div>`;
    return;
  }
  await Promise.all([templatesReady, i18nReady]);
  if (store.state.authenticated) {
    try {
      await frameworkRuntime.bootstrap(router);
    } catch (error) {
      console.warn('Framework UI routes unavailable', error);
    }
  }
  router.start();
  window.addEventListener('tt:locale-changed', () => {
    router.resolve().catch((error) => console.error('Locale re-render failed', error));
  });
}

boot();
