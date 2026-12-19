/**
 * Neutral sign-in page showing the organisation ITSM heading, enabled module
 * summaries from the public login context and the login form; successful login
 * loads the session context and continues to the page originally requested.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';
import { mainAppHash } from '../core/main-app.js';

export function renderLoginPage() {
  const loginContext = store.state.loginContext || {};
  const companyName = String(loginContext.companyName || '').trim();
  const modules = Array.isArray(loginContext.modules) ? loginContext.modules : [];
  const headingText = companyName ? `${companyName} - ITSM` : 'ITSM';
  const safeCompany = escapeHtml(companyName || 'this workspace');
  const app = renderPublicLayout({
    showBrand: false,
    footerNote: headingText,
    contentHtml: `
      <div class="tt-auth-wrap">
        <section class="tt-auth-hero" aria-label="${escapeHtml(headingText)}">
          <span class="tt-eyebrow"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Welcome</span>
          <h1 data-login-heading>${companyName ? `${escapeHtml(companyName)} - <span>ITSM</span>` : '<span>ITSM</span>'}</h1>
          <p>Welcome to ${safeCompany}. Sign in to use the modules enabled for this workspace.</p>
          ${modules.length ? `<div class="tt-hero-points" data-login-modules aria-label="Enabled modules">
            ${modules.map((module) => `
              <div class="tt-hero-point" data-login-module="${escapeHtml(module.id || '')}">
                <i class="bi ${escapeHtml(module.icon || 'bi-grid')}" aria-hidden="true"></i>
                <div><strong>${escapeHtml(module.label || module.id || '')}</strong><small>${escapeHtml(module.description || '')}</small></div>
              </div>`).join('')}
          </div>` : ''}
        </section>
        <section class="tt-auth-card" aria-labelledby="login-title">
          <h2 id="login-title">Welcome</h2>
          <p class="tt-auth-lead">Sign in with your work email and password to continue.</p>
          <div class="alert alert-danger d-none" id="login-error" role="alert"></div>
          <form id="login-form" novalidate>
            <div class="mb-3">
              <label class="form-label" for="login-email">Work email</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-envelope" aria-hidden="true"></i></span>
                <input type="email" class="form-control" id="login-email" name="email" autocomplete="username" placeholder="you@example.com" required>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label" for="login-password">Password</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key" aria-hidden="true"></i></span>
                <input type="password" class="form-control" id="login-password" name="password" autocomplete="current-password" placeholder="Your password" required>
              </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 mt-2" id="login-submit">
              <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Sign in
            </button>
          </form>
          <div class="tt-auth-switch">
            Trouble signing in? Contact your administrator.
            <br><a href="#/privacy">Privacy &amp; data</a>
          </div>
        </section>
      </div>`,
  });
  document.title = headingText;

  const form = app.querySelector('#login-form');
  const errorEl = app.querySelector('#login-error');
  const submitBtn = app.querySelector('#login-submit');
  const emailInput = app.querySelector('#login-email');
  const passwordInput = app.querySelector('#login-password');

  const showError = (message) => {
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  };

  // If the installation is not initialised after all, send the user to setup.
  dataSource.setupStatus().then((status) => {
    if (!status.initialized) {
      window.location.hash = '#/setup';
    }
  }).catch(() => {});

  emailInput.focus();

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    errorEl.classList.add('d-none');
    const email = emailInput.value.trim();
    const password = passwordInput.value;
    if (!email || !password) {
      showError('Enter your email address and password.');
      if (!email) emailInput.focus(); else passwordInput.focus();
      return;
    }
    setButtonLoading(submitBtn, true, 'Signing in…');
    try {
      const context = await dataSource.login(email, password);
      store.applyContext(context);
      dataSource.clearFormCache();
      let next = mainAppHash();
      try {
        const intended = window.sessionStorage.getItem('tiny-tickets-intended');
        if (intended && intended.startsWith('#/') && !intended.startsWith('#/login')) {
          next = intended;
        }
        window.sessionStorage.removeItem('tiny-tickets-intended');
      } catch (error) {
        /* ignore storage errors */
      }
      if (window.location.hash === next) {
        window.dispatchEvent(new HashChangeEvent('hashchange'));
      } else {
        window.location.hash = next;
      }
    } catch (error) {
      setButtonLoading(submitBtn, false);
      showError(error && error.message ? error.message : 'Sign-in failed. Please try again.');
      passwordInput.select();
    }
  });
}
