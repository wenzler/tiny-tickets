/**
 * Public forgot-password and tokenised reset/invite pages. Reset links are
 * single-use, tenant-scoped and emailed through the mail outbox.
 */
import { dataSource } from '../data/index.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';
import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { t } from '../i18n/messages.js';

function queryParams() {
  const raw = window.location.hash.includes('?') ? window.location.hash.split('?')[1] : '';
  const params = new URLSearchParams(raw || '');
  return {
    token: params.get('token') || '',
    tenant: params.get('tenant') || '',
    kind: params.get('kind') || 'reset',
  };
}

export function renderForgotPasswordPage() {
  const tenant = store.state.loginContext?.tenant || null;
  const tenantSlug = tenant?.slug || '';
  const companyName = String(store.state.loginContext?.companyName || '').trim();
  const headingText = companyName ? `${companyName} - ITSM` : 'ITSM';
  const app = renderPublicLayout({
    showBrand: false,
    footerNote: headingText,
    contentHtml: `
      <div class="tt-auth-wrap">
        <section class="tt-auth-hero">
          <span class="tt-eyebrow"><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.forgotPassword.eyebrow'))}</span>
          <h1>${companyName ? `${escapeHtml(companyName)} - <span>ITSM</span>` : '<span>ITSM</span>'}</h1>
          <p>${escapeHtml(t('pages.forgotPassword.lead'))}</p>
        </section>
        <section class="tt-auth-card" aria-labelledby="forgot-title">
          <h2 id="forgot-title">${escapeHtml(t('pages.forgotPassword.title'))}</h2>
          <div class="alert alert-danger d-none" id="forgot-error" role="alert"></div>
          <div class="alert alert-success d-none" id="forgot-success" role="status"></div>
          <form id="forgot-form" novalidate>
            <div class="mb-3">
              <label class="form-label" for="forgot-email">${escapeHtml(t('pages.login.workEmail'))}</label>
              <input type="email" class="form-control" id="forgot-email" name="email" autocomplete="username" required>
            </div>
            <button type="submit" class="btn btn-primary w-100" id="forgot-submit">
              <i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.forgotPassword.submit'))}
            </button>
          </form>
          <div class="tt-auth-switch"><a href="#/login">${escapeHtml(t('pages.forgotPassword.backToLogin'))}</a></div>
        </section>
      </div>`,
  });
  document.title = headingText;
  const form = app.querySelector('#forgot-form');
  const emailInput = app.querySelector('#forgot-email');
  const errorEl = app.querySelector('#forgot-error');
  const successEl = app.querySelector('#forgot-success');
  const submitBtn = app.querySelector('#forgot-submit');
  emailInput.focus();
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    errorEl.classList.add('d-none');
    successEl.classList.add('d-none');
    const email = emailInput.value.trim();
    if (!email) {
      errorEl.textContent = t('pages.forgotPassword.emailRequired');
      errorEl.classList.remove('d-none');
      emailInput.focus();
      return;
    }
    setButtonLoading(submitBtn, true, t('pages.forgotPassword.sending'));
    try {
      const payload = { email };
      if (tenantSlug) payload.tenant = tenantSlug;
      const result = await dataSource.forgotPassword(payload);
      successEl.textContent = result?.message || t('pages.forgotPassword.sent');
      successEl.classList.remove('d-none');
      form.classList.add('d-none');
    } catch (error) {
      errorEl.textContent = error?.fields?.email || error?.message || t('pages.forgotPassword.failed');
      errorEl.classList.remove('d-none');
      setButtonLoading(submitBtn, false);
    }
  });
}

export function renderResetPasswordPage() {
  const { token, tenant, kind } = queryParams();
  const invite = kind === 'invite';
  const companyName = String(store.state.loginContext?.companyName || '').trim();
  const headingText = companyName ? `${companyName} - ITSM` : 'ITSM';
  const app = renderPublicLayout({
    showBrand: false,
    footerNote: headingText,
    contentHtml: `
      <div class="tt-auth-wrap">
        <section class="tt-auth-hero">
          <span class="tt-eyebrow"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t(invite ? 'pages.resetPassword.inviteEyebrow' : 'pages.resetPassword.eyebrow'))}</span>
          <h1>${companyName ? `${escapeHtml(companyName)} - <span>ITSM</span>` : '<span>ITSM</span>'}</h1>
          <p>${escapeHtml(t(invite ? 'pages.resetPassword.inviteLead' : 'pages.resetPassword.lead'))}</p>
        </section>
        <section class="tt-auth-card" aria-labelledby="reset-title">
          <h2 id="reset-title">${escapeHtml(t(invite ? 'pages.resetPassword.inviteTitle' : 'pages.resetPassword.title'))}</h2>
          <div class="alert alert-danger d-none" id="reset-error" role="alert"></div>
          <div class="alert alert-success d-none" id="reset-success" role="status"></div>
          ${token ? `<form id="reset-form" novalidate>
            <div class="mb-3">
              <label class="form-label" for="reset-password">${escapeHtml(t('pages.resetPassword.newPassword'))}</label>
              <input type="password" class="form-control" id="reset-password" name="password" autocomplete="new-password" required>
              <div class="form-text">${escapeHtml(t('pages.resetPassword.policy'))}</div>
            </div>
            <div class="mb-3">
              <label class="form-label" for="reset-confirm">${escapeHtml(t('pages.resetPassword.confirmPassword'))}</label>
              <input type="password" class="form-control" id="reset-confirm" name="passwordConfirm" autocomplete="new-password" required>
            </div>
            <button type="submit" class="btn btn-primary w-100" id="reset-submit">
              <i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.resetPassword.submit'))}
            </button>
          </form>` : `<div class="alert alert-danger">${escapeHtml(t('pages.resetPassword.missingToken'))}</div>`}
          <div class="tt-auth-switch"><a href="#/login">${escapeHtml(t('pages.forgotPassword.backToLogin'))}</a></div>
        </section>
      </div>`,
  });
  document.title = headingText;
  const form = app.querySelector('#reset-form');
  if (!form) return;
  const errorEl = app.querySelector('#reset-error');
  const successEl = app.querySelector('#reset-success');
  const submitBtn = app.querySelector('#reset-submit');
  const passwordInput = app.querySelector('#reset-password');
  const confirmInput = app.querySelector('#reset-confirm');
  passwordInput.focus();
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    errorEl.classList.add('d-none');
    const password = passwordInput.value;
    const passwordConfirm = confirmInput.value;
    if (password !== passwordConfirm) {
      errorEl.textContent = t('pages.resetPassword.mismatch');
      errorEl.classList.remove('d-none');
      confirmInput.focus();
      return;
    }
    setButtonLoading(submitBtn, true, t('pages.resetPassword.saving'));
    try {
      const payload = { token, password, passwordConfirm };
      if (tenant) payload.tenant = tenant;
      if (invite) await dataSource.acceptInvite(payload);
      else await dataSource.resetPassword(payload);
      form.classList.add('d-none');
      successEl.innerHTML = `${escapeHtml(t('pages.resetPassword.success'))} <a href="#/login" class="fw-semibold">${escapeHtml(t('pages.resetPassword.loginLink'))}</a>`;
      successEl.classList.remove('d-none');
    } catch (error) {
      errorEl.textContent = Object.values(error?.fields || {})[0] || error?.message || t('pages.resetPassword.failed');
      errorEl.classList.remove('d-none');
      setButtonLoading(submitBtn, false);
    }
  });
}
