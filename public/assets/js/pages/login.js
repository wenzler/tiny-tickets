/**
 * Sign-in page. Unauthenticated users see a compact product overview and the
 * login form; successful login loads the session context and continues to the
 * page they originally requested.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { setButtonLoading } from '../core/dom.js';
import { mainAppHash } from '../core/main-app.js';

const HERO_POINTS = [
  { icon: 'bi-diagram-3', title: 'ITSM incident handling', text: 'Priority matrix, SLA clocks, workflow and a complete audit timeline.' },
  { icon: 'bi-signpost-split', title: 'Routing that works for you', text: 'First-match rules with round robin, least-load or group queues.' },
  { icon: 'bi-envelope-check', title: 'Private by default', text: 'Minimal update emails with unsubscribe links. Internal notes never leave the desk.' },
  { icon: 'bi-buildings', title: 'Multi-tenant & role-aware', text: 'Separate workspaces, support groups and roles with strict server-side checks.' },
];

export function renderLoginPage() {
  const app = renderPublicLayout({
    contentHtml: `
      <div class="tt-auth-wrap">
        <section class="tt-auth-hero" aria-label="About Tiny Tickets">
          <span class="tt-eyebrow"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Private ITSM incident desk</span>
          <h1>Calm incident handling,<br><span>from report to resolution.</span></h1>
          <p>Tiny Tickets keeps the essentials of IT service management in one focused place: clear priorities, transparent SLAs, sensible routing and respectful email updates.</p>
          <div class="tt-hero-points">
            ${HERO_POINTS.map((point) => `
              <div class="tt-hero-point">
                <i class="bi ${point.icon}" aria-hidden="true"></i>
                <div><strong>${point.title}</strong><small>${point.text}</small></div>
              </div>`).join('')}
          </div>
        </section>
        <section class="tt-auth-card" aria-labelledby="login-title">
          <h2 id="login-title">Welcome back</h2>
          <p class="tt-auth-lead">Sign in with the work email and password provided by your service desk administrator.</p>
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
            Trouble signing in? Contact your service desk administrator.
            <br><a href="#/privacy">Privacy &amp; data</a>
          </div>
        </section>
      </div>`,
    showBrandLink: false,
  });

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
