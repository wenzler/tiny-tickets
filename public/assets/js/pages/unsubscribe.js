/**
 * Public unsubscribe landing page. Opening the link from an email never
 * changes anything by itself (link scanners are harmless); the preference is
 * only withdrawn after the recipient confirms with a POST request.
 */
import { dataSource } from '../data/index.js';
import { renderPublicLayout } from '../ui/shell.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';

function cardHtml({ iconName, tone, title, message, actions = '' }) {
  return `
    <div class="tt-public-card text-center">
      <span class="tt-stat-icon mx-auto mb-3" style="--stat-color:${tone};width:58px;height:58px;font-size:1.55rem;">
        <i class="bi ${iconName}" aria-hidden="true"></i>
      </span>
      <h1>${escapeHtml(title)}</h1>
      <p>${message}</p>
      ${actions ? `<div class="d-flex justify-content-center flex-wrap gap-2 mt-4">${actions}</div>` : ''}
      <div class="tt-auth-switch"><a href="#/privacy">Privacy &amp; data</a> · <a href="#/login">Sign in to the service desk</a></div>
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
      title: 'Unsubscribe link missing',
      message: 'This page needs the personal link from your incident email. Open that link again, or contact the service desk and ask them to stop email updates for your incident.',
    }));
    return;
  }

  mount(cardHtml({
    iconName: 'bi-envelope-slash',
    tone: '#f59e0b',
    title: 'Stop email updates for this incident?',
    message: 'You are about to turn off transactional email updates for the incident linked to this email. You will still be able to contact the service desk and view the incident through your usual channels. This does not delete your incident data.',
    actions: `
      <button type="button" class="btn btn-primary" id="unsubscribe-confirm"><i class="bi bi-envelope-slash me-1" aria-hidden="true"></i>Yes, stop email updates</button>
      <a class="btn btn-outline-secondary" href="#/login">Keep updates and sign in</a>`,
  }));

  const button = document.getElementById('unsubscribe-confirm');
  button.focus();
  button.addEventListener('click', async () => {
    setButtonLoading(button, true, 'Updating preference…');
    try {
      const result = await dataSource.unsubscribe(token);
      mount(cardHtml({
        iconName: 'bi-check-circle-fill',
        tone: '#2fbf8f',
        title: result.alreadyUnsubscribed ? 'Email updates were already off' : 'Email updates are now off',
        message: `We will not send further update emails for incident <strong class="text-body">${escapeHtml(result.ticketNumber)}</strong>. If you contact the service desk, you can ask for updates to be enabled again at any time.`,
        actions: '<a class="btn btn-outline-secondary" href="#/privacy">Read the privacy information</a>',
      }));
    } catch (error) {
      mount(cardHtml({
        iconName: 'bi-exclamation-octagon-fill',
        tone: '#f0586b',
        title: 'This link could not be used',
        message: 'The unsubscribe link is invalid or has expired. Open the most recent incident email and try again, or ask the service desk to turn off email updates for your incident.',
        actions: '<a class="btn btn-outline-secondary" href="#/privacy">Read the privacy information</a>',
      }));
    }
  });
}
