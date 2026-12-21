/**
 * Public unsubscribe landing page. Opening the link from an email never
 * changes anything by itself (link scanners are harmless); the preference is
 * only withdrawn after the recipient confirms with a POST request.
 */
import { dataSource } from '../data/index.js';
import { renderPublicLayout } from '../ui/shell.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';
import { t } from '../i18n/messages.js';

function cardHtml({ iconName, tone, title, message, actions = '' }) {
  return `
    <div class="tt-public-card text-center">
      <span class="tt-stat-icon tt-stat-icon-xl mx-auto mb-3" style="--stat-color:${tone};">
        <i class="bi ${iconName}" aria-hidden="true"></i>
      </span>
      <h1>${escapeHtml(title)}</h1>
      <p>${message}</p>
      ${actions ? `<div class="d-flex justify-content-center flex-wrap gap-2 mt-4">${actions}</div>` : ''}
      <div class="tt-auth-switch"><a href="#/privacy">${escapeHtml(t('shell.privacyData'))}</a> · <a href="#/login">${escapeHtml(t('pages.unsubscribe.signInToServiceDesk'))}</a></div>
    </div>`;
}

export function renderUnsubscribePage(navCtx) {
  const token = typeof navCtx.query.token === 'string' ? navCtx.query.token.trim() : '';

  const mount = (html) => {
    renderPublicLayout({ contentHtml: `<div class="w-100">${html}</div>`, showBrandLink: true });
  };

  if (!token) {
    mount(cardHtml({
      iconName: 'bi-link-45deg',
      tone: '#f0586b',
      title: t('pages.unsubscribe.missingTitle'),
      message: escapeHtml(t('pages.unsubscribe.missingMessage')),
    }));
    return;
  }

  mount(cardHtml({
    iconName: 'bi-envelope-slash',
    tone: '#f59e0b',
    title: t('pages.unsubscribe.confirmTitle'),
    message: escapeHtml(t('pages.unsubscribe.confirmMessage')),
    actions: `
      <button type="button" class="btn btn-primary" id="unsubscribe-confirm"><i class="bi bi-envelope-slash me-1" aria-hidden="true"></i>${escapeHtml(t('pages.unsubscribe.confirmAction'))}</button>
      <a class="btn btn-outline-secondary" href="#/login">${escapeHtml(t('pages.unsubscribe.keepUpdates'))}</a>`,
  }));

  const button = document.getElementById('unsubscribe-confirm');
  button.focus();
  button.addEventListener('click', async () => {
    setButtonLoading(button, true, t('pages.unsubscribe.updating'));
    try {
      const result = await dataSource.unsubscribe(token);
      mount(cardHtml({
        iconName: 'bi-check-circle-fill',
        tone: '#2fbf8f',
        title: result.alreadyUnsubscribed ? t('pages.unsubscribe.alreadyOffTitle') : t('pages.unsubscribe.nowOffTitle'),
        message: `${escapeHtml(t('pages.unsubscribe.nowOffMessageBefore'))}<strong class="text-body">${escapeHtml(result.ticketNumber)}</strong>${escapeHtml(t('pages.unsubscribe.nowOffMessageAfter'))}`,
        actions: `<a class="btn btn-outline-secondary" href="#/privacy">${escapeHtml(t('pages.unsubscribe.privacyInfo'))}</a>`,
      }));
    } catch (error) {
      mount(cardHtml({
        iconName: 'bi-exclamation-octagon-fill',
        tone: '#f0586b',
        title: t('pages.unsubscribe.errorTitle'),
        message: escapeHtml(t('pages.unsubscribe.errorMessage')),
        actions: `<a class="btn btn-outline-secondary" href="#/privacy">${escapeHtml(t('pages.unsubscribe.privacyInfo'))}</a>`,
      }));
    }
  });
}
