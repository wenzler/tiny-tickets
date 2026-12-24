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
import { t } from '../i18n/messages.js';

export function renderLoginPage() {
  const loginContext = store.state.loginContext || {};
  const companyName = String(loginContext.companyName || '').trim();
  const modules = Array.isArray(loginContext.modules) ? loginContext.modules : [];
  const tenant = loginContext.tenant && typeof loginContext.tenant === 'object' ? loginContext.tenant : null;
  const tenants = Array.isArray(loginContext.tenants) ? loginContext.tenants : [];
  const brandColor = tenant && /^#[0-9a-fA-F]{6}$/.test(tenant.brandColor || '') ? tenant.brandColor : '';
  const loginMessage = tenant && typeof tenant.loginMessage === 'string' ? tenant.loginMessage : '';
  const oidc = tenant && tenant.oidc && typeof tenant.oidc === 'object' ? tenant.oidc : null;
  const oidcEnabled = Boolean(oidc && oidc.enabled);
  if (brandColor) document.documentElement.style.setProperty('--tt-accent', brandColor);
  const headingText = companyName ? `${companyName} - ITSM` : 'ITSM';

  const app = renderPublicLayout({
    showBrand: false,
    footerNote: headingText,
    contentHtml: `
      <div class="tt-auth-wrap">
        <section class="tt-auth-hero" aria-label="${escapeHtml(headingText)}">
          <span class="tt-eyebrow"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.login.welcome'))}</span>
          <h1 data-login-heading>${companyName ? `${escapeHtml(companyName)} - <span>ITSM</span>` : '<span>ITSM</span>'}</h1>
          <p>${escapeHtml(t('pages.login.welcomeTo', { company: companyName || t('pages.login.thisWorkspace') }))}</p>
          ${loginMessage ? `<p class="tt-auth-tenant-message" data-login-message>${escapeHtml(loginMessage)}</p>` : ''}
          ${modules.length ? `<div class="tt-hero-points" data-login-modules aria-label="${escapeHtml(t('pages.login.enabledModules'))}">
            ${modules.map((module) => `
              <div class="tt-hero-point" data-login-module="${escapeHtml(module.id || '')}">
                <i class="bi ${escapeHtml(module.icon || 'bi-grid')}" aria-hidden="true"></i>
                <div><strong>${escapeHtml(module.label || module.id || '')}</strong><small>${escapeHtml(module.description || '')}</small></div>
              </div>`).join('')}
          </div>` : ''}
        </section>
        <section class="tt-auth-card" aria-labelledby="login-title">
          <h2 id="login-title">${escapeHtml(t('pages.login.welcome'))}</h2>
          <p class="tt-auth-lead">${escapeHtml(t('pages.login.lead'))}</p>
          <div class="alert alert-danger d-none" id="login-error" role="alert"></div>
          <form id="login-form" novalidate>
            ${!tenant && tenants.length > 1 ? `<div class="mb-3">
              <label class="form-label" for="login-tenant">${escapeHtml(t('pages.login.tenant'))}</label>
              <select class="form-select" id="login-tenant" name="tenant" required>
                <option value="">${escapeHtml(t('pages.login.selectTenant'))}</option>
                ${tenants.map((item) => `<option value="${escapeHtml(item.slug || '')}">${escapeHtml(item.name || item.slug || '')}</option>`).join('')}
              </select>
            </div>` : ''}
            <div class="mb-3">
              <label class="form-label" for="login-email">${escapeHtml(t('pages.login.workEmail'))}</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-envelope" aria-hidden="true"></i></span>
                <input type="email" class="form-control" id="login-email" name="email" autocomplete="username" placeholder="you@example.com" required>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label" for="login-password">${escapeHtml(t('pages.login.password'))}</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key" aria-hidden="true"></i></span>
                <input type="password" class="form-control" id="login-password" name="password" autocomplete="current-password" placeholder="${escapeHtml(t('pages.login.passwordPlaceholder'))}" required>
              </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 mt-2" id="login-submit">
              <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.login.signIn'))}
            </button>
            <div class="d-flex justify-content-between align-items-center mt-2 small">
              <a href="#/forgot-password" data-login-forgot>${escapeHtml(t('pages.login.forgotPassword'))}</a>
            </div>
          </form>
          <form id="login-mfa-form" class="d-none mt-3" novalidate>
            <div class="alert alert-info small">${escapeHtml(t('pages.login.mfaPrompt'))}</div>
            <label class="form-label" for="login-mfa-code">${escapeHtml(t('pages.login.mfaCode'))}</label>
            <input class="form-control" id="login-mfa-code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" required>
            <button type="submit" class="btn btn-primary w-100 mt-2" id="login-mfa-submit">
              <i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.login.verifyMfa'))}
            </button>
          </form>
          ${oidcEnabled ? `<div class="d-grid mt-3"><button type="button" class="btn btn-outline-primary" id="login-oidc" data-action="oidc-login"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(oidc.displayName || t('pages.login.sso'))}</button></div>` : ''}
          <div class="tt-auth-switch">
            ${escapeHtml(t('pages.login.trouble'))}
            <br><a href="#/privacy">${escapeHtml(t('pages.login.privacy'))}</a>
          </div>
        </section>
      </div>`,
  });
  document.title = headingText;

  const form = app.querySelector('#login-form');
  const mfaForm = app.querySelector('#login-mfa-form');
  const errorEl = app.querySelector('#login-error');
  const submitBtn = app.querySelector('#login-submit');
  const mfaSubmitBtn = app.querySelector('#login-mfa-submit');
  const emailInput = app.querySelector('#login-email');
  const passwordInput = app.querySelector('#login-password');
  const tenantInput = app.querySelector('#login-tenant');
  const mfaCodeInput = app.querySelector('#login-mfa-code');
  let mfaChallengeId = '';

  const showError = (message) => {
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  };

  const finishLogin = (context) => {
    store.applyContext(context);
    dataSource.clearFormCache();
    let next = mainAppHash();
    if (context.mfaEnrollmentRequired) {
      next = '#/account/security';
    }
    try {
      const intended = window.sessionStorage.getItem('tiny-tickets-intended');
      if (!context.mfaEnrollmentRequired && intended && intended.startsWith('#/') && !intended.startsWith('#/login')) {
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
    const selectedTenant = tenantInput ? tenantInput.value : (tenant?.slug || '');
    if (tenantInput && !selectedTenant) {
      showError(t('pages.login.selectTenantRequired'));
      tenantInput.focus();
      return;
    }
    if (!email || !password) {
      showError(t('pages.login.credentialsRequired'));
      if (!email) emailInput.focus(); else passwordInput.focus();
      return;
    }
    setButtonLoading(submitBtn, true, t('pages.login.signingIn'));
    try {
      const context = await dataSource.login(email, password, selectedTenant);
      finishLogin(context);
    } catch (error) {
      setButtonLoading(submitBtn, false);
      if (error && error.code === 'mfa_required' && error.details && error.details.challengeId) {
        mfaChallengeId = String(error.details.challengeId);
        errorEl.classList.add('d-none');
        form.classList.add('d-none');
        mfaForm.classList.remove('d-none');
        mfaCodeInput.focus();
        return;
      }
      showError(error && error.message ? error.message : t('pages.login.failed'));
      passwordInput.select();
    }
  });

  mfaForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    errorEl.classList.add('d-none');
    const code = mfaCodeInput.value.trim();
    if (!code) {
      showError(t('pages.login.mfaCodeRequired'));
      mfaCodeInput.focus();
      return;
    }
    setButtonLoading(mfaSubmitBtn, true, t('pages.login.verifyingMfa'));
    try {
      const context = await dataSource.verifyMfa(mfaChallengeId, code);
      finishLogin(context);
    } catch (error) {
      setButtonLoading(mfaSubmitBtn, false);
      showError(error && error.message ? error.message : t('pages.login.mfaFailed'));
      mfaCodeInput.select();
    }
  });

  const oidcButton = app.querySelector('#login-oidc');
  if (oidcButton) {
    oidcButton.addEventListener('click', async () => {
      errorEl.classList.add('d-none');
      oidcButton.disabled = true;
      try {
        const selectedTenant = tenantInput ? tenantInput.value : (tenant?.slug || '');
        if (tenantInput && !selectedTenant) {
          showError(t('pages.login.selectTenantRequired'));
          oidcButton.disabled = false;
          return;
        }
        const result = await dataSource.oidcStart(selectedTenant, '#/');
        if (result && result.authorizeUrl) {
          window.location.href = result.authorizeUrl;
          return;
        }
        throw new Error(t('pages.login.ssoStartFailed'));
      } catch (error) {
        oidcButton.disabled = false;
        showError(error && error.message ? error.message : t('pages.login.ssoStartFailed'));
      }
    });
  }
}
