/**
 * Personal account security: MFA (TOTP + recovery codes) and active session
 * listing/revocation. API responses never expose secrets or token hashes.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { openModal, openFormModal } from '../modal.js';
import { escapeHtml, badge, formatDateTime, toast, confirmDialog } from '../../core/dom.js';
import { renderAlert, renderCardHead } from '../components.js';
import { pageErrorHtml } from '../page-error.js';
import { t } from '../../i18n/messages.js';

export async function renderAccountSecurityPage(navCtx) {
  const shell = renderShell({
    path: '/account/security',
    title: t('pages.accountSecurity.title'),
    subtitle: t('pages.accountSecurity.subtitle'),
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.accountSecurity.loading'))}</div></div>`,
  });
  let mfa;
  let sessions = [];
  try {
    const [mfaData, sessionData] = await Promise.all([
      dataSource.getMfaStatus(),
      dataSource.listAuthSessions(),
    ]);
    mfa = mfaData || {};
    sessions = Array.isArray(sessionData?.items) ? sessionData.items : [];
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.accountSecurity.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  function render() {
    if (!navCtx.isCurrent()) return;
    const requiredNotice = mfa.required && !mfa.enabled
      ? renderAlert({ tone: 'warning', icon: 'bi-shield-exclamation', className: 'mb-3', contentHtml: escapeHtml(t('pages.accountSecurity.mfaRequiredNotice')) })
      : '';
    const mfaStatus = mfa.enabled
      ? badge(t('pages.accountSecurity.mfaEnabled'), 'success', 'bi-shield-check')
      : badge(t('pages.accountSecurity.mfaDisabled'), 'secondary', 'bi-shield-slash');
    const mfaActions = mfa.enabled
      ? `<button type="button" class="btn btn-outline-danger btn-sm" data-action="mfa-disable"><i class="bi bi-shield-slash me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.disableMfa'))}</button>`
      : `<button type="button" class="btn btn-primary btn-sm" data-action="mfa-begin"><i class="bi bi-shield-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.enableMfa'))}</button>`;
    const sessionRows = sessions.map((session) => `<tr data-session-id="${escapeHtml(session.id)}">
      <td><div class="fw-semibold">${escapeHtml(session.provider || 'password')}${session.current ? ` ${badge(t('pages.accountSecurity.current'), 'info', 'bi-laptop')}` : ''}</div><div class="small text-body-secondary">${escapeHtml(session.ip || '')}</div></td>
      <td class="small">${escapeHtml(session.userAgent || '-')}</td>
      <td class="small">${escapeHtml(formatDateTime(session.createdAt || '', store.timezone()))}<br><span class="text-body-secondary">${escapeHtml(t('pages.accountSecurity.lastSeen', { at: formatDateTime(session.lastSeenAt || session.createdAt || '', store.timezone()) }))}</span></td>
      <td class="text-end">${session.current ? '' : `<button type="button" class="btn btn-sm btn-outline-danger" data-action="session-revoke" data-session-id="${escapeHtml(session.id)}">${escapeHtml(t('pages.accountSecurity.revoke'))}</button>`}</td>
    </tr>`).join('');
    shell.contentEl.innerHTML = `${requiredNotice}
      <div class="row g-3">
        <div class="col-xl-5"><section class="tt-card h-100" data-mfa-card>${renderCardHead({ titleHtml: `<i class="bi bi-phone me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.mfaTitle'))}` })}<div class="tt-card-body">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${mfaStatus}${mfa.enabled ? `<span class="small text-body-secondary">${escapeHtml(t('pages.accountSecurity.recoveryRemaining', { count: mfa.recoveryCodesRemaining ?? 0 }))}</span>` : ''}</div>
          <p class="small text-body-secondary">${escapeHtml(t('pages.accountSecurity.mfaHelp'))}</p>
          <div class="d-flex flex-wrap gap-2 mt-3">${mfaActions}</div>
        </div></section></div>
        <div class="col-xl-7"><section class="tt-card tt-table-card h-100" data-sessions-card>${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.sessionsTitle'))}`, actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-action="sessions-revoke-others"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.revokeOthers'))}</button>` })}<div class="tt-card-body">
          ${sessions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-session-table aria-label="${escapeHtml(t('pages.accountSecurity.sessionsTitle'))}"><thead><tr><th>${escapeHtml(t('pages.accountSecurity.colSession'))}</th><th>${escapeHtml(t('pages.accountSecurity.colClient'))}</th><th>${escapeHtml(t('pages.accountSecurity.colTimes'))}</th><th></th></tr></thead><tbody>${sessionRows}</tbody></table></div>` : `<div class="p-3 small text-body-secondary">${escapeHtml(t('pages.accountSecurity.noSessions'))}</div>`}
        </div></section></div>
      </div>`;
  }

  async function load() {
    try {
      const [mfaData, sessionData] = await Promise.all([dataSource.getMfaStatus(), dataSource.listAuthSessions()]);
      mfa = mfaData || {};
      sessions = Array.isArray(sessionData?.items) ? sessionData.items : [];
      store.set({ mfaEnrollmentRequired: false });
      render();
    } catch (error) {
      toast(error?.message || t('pages.accountSecurity.unableLoad'), { type: 'danger' });
    }
  }

  async function beginMfa() {
    try {
      const started = await dataSource.beginMfa();
      const modal = openModal({
        title: t('pages.accountSecurity.enableMfa'),
        size: 'modal-lg',
        bodyHtml: `${renderAlert({ tone: 'info', icon: 'bi-phone', contentHtml: escapeHtml(t('pages.accountSecurity.enrollHelp')) })}
          <div class="alert alert-danger d-none" data-mfa-error role="alert"></div>
          <div class="mb-3"><div class="small fw-semibold mb-1">${escapeHtml(t('pages.accountSecurity.secretKey'))}</div><code class="d-block p-2 user-select-all" data-mfa-secret>${escapeHtml(started.secret || '')}</code></div>
          <div class="mb-3 small text-break"><span class="text-body-secondary">${escapeHtml(t('pages.accountSecurity.otpauth'))}</span> <code data-mfa-uri>${escapeHtml(started.otpauthUrl || '')}</code></div>
          <div class="mb-2"><label class="form-label small fw-semibold" for="mfa-confirm-code">${escapeHtml(t('pages.login.mfaCode'))}</label><input class="form-control" id="mfa-confirm-code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456"></div>`,
        footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-mfa-confirm><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.accountSecurity.confirmMfa'))}</button>`,
      });
      const confirm = modal.el.querySelector('[data-mfa-confirm]');
      confirm.addEventListener('click', async () => {
        const errorEl = modal.el.querySelector('[data-mfa-error]');
        errorEl.classList.add('d-none');
        const code = modal.el.querySelector('#mfa-confirm-code').value.trim();
        if (!code) {
          errorEl.textContent = t('pages.login.mfaCodeRequired');
          errorEl.classList.remove('d-none');
          return;
        }
        confirm.disabled = true;
        try {
          const result = await dataSource.confirmMfa(code);
          modal.hide();
          const codes = Array.isArray(result?.recoveryCodes) ? result.recoveryCodes : [];
          const show = openModal({
            title: t('pages.accountSecurity.recoveryCodesTitle'),
            size: 'modal-lg',
            bodyHtml: `${renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(t('pages.accountSecurity.recoveryCodesWarning')) })}
              <div class="d-flex flex-wrap gap-2" data-recovery-codes>${codes.map((value) => `<code class="p-2 user-select-all">${escapeHtml(value)}</code>`).join('')}</div>`,
            footerHtml: `<button type="button" class="btn btn-primary" data-bs-dismiss="modal">${escapeHtml(t('domain.improvement.action.done'))}</button>`,
          });
          show.show();
          toast(t('pages.accountSecurity.mfaEnabledToast'), { type: 'success' });
          await load();
        } catch (error) {
          errorEl.textContent = Object.values(error?.fields || {})[0] || error?.message || t('pages.accountSecurity.mfaConfirmFailed');
          errorEl.classList.remove('d-none');
          confirm.disabled = false;
        }
      });
      modal.show();
    } catch (error) {
      toast(Object.values(error?.fields || {})[0] || error?.message || t('pages.accountSecurity.mfaBeginFailed'), { type: 'danger' });
    }
  }

  async function disableMfa() {
    const modal = openModal({
      title: t('pages.accountSecurity.disableMfa'),
      size: 'modal-md',
      bodyHtml: `<div class="alert alert-danger d-none" data-mfa-error role="alert"></div>
        <p class="small text-body-secondary">${escapeHtml(t('pages.accountSecurity.disableHelp'))}</p>
        <div class="mb-2"><label class="form-label small fw-semibold" for="mfa-disable-code">${escapeHtml(t('pages.login.mfaCode'))}</label><input class="form-control" id="mfa-disable-code" inputmode="numeric" autocomplete="one-time-code"></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-danger" data-mfa-disable-confirm>${escapeHtml(t('pages.accountSecurity.disableMfa'))}</button>`,
    });
    modal.el.querySelector('[data-mfa-disable-confirm]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-mfa-error]');
      errorEl.classList.add('d-none');
      button.disabled = true;
      try {
        await dataSource.disableMfa({ code: modal.el.querySelector('#mfa-disable-code').value.trim() });
        modal.hide();
        toast(t('pages.accountSecurity.mfaDisabledToast'), { type: 'success' });
        await load();
      } catch (error) {
        errorEl.textContent = Object.values(error?.fields || {})[0] || error?.message || t('pages.accountSecurity.mfaDisableFailed');
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
  }

  shell.contentEl.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'mfa-begin') { await beginMfa(); return; }
    if (action === 'mfa-disable') { await disableMfa(); return; }
    if (action === 'sessions-revoke-others') {
      const confirmed = await confirmDialog({ title: t('pages.accountSecurity.revokeOthers'), message: t('pages.accountSecurity.revokeOthersConfirm'), confirmLabel: t('pages.accountSecurity.revokeOthers'), variant: 'danger' });
      if (!confirmed) return;
      try {
        const result = await dataSource.revokeOtherAuthSessions();
        toast(t('pages.accountSecurity.revokedOthersToast', { count: result?.revoked ?? 0 }), { type: 'success' });
        await load();
      } catch (error) {
        toast(error?.message || t('pages.accountSecurity.revokeFailed'), { type: 'danger' });
      }
      return;
    }
    if (action === 'session-revoke') {
      try {
        await dataSource.revokeAuthSession(button.dataset.sessionId);
        toast(t('pages.accountSecurity.revokedToast'), { type: 'success' });
        await load();
      } catch (error) {
        toast(error?.message || t('pages.accountSecurity.revokeFailed'), { type: 'danger' });
      }
    }
  });

  render();
}
