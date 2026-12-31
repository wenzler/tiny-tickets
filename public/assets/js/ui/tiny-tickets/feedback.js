/**
 * Public post-closure feedback page opened from a tokenised email link.
 * No sign-in is required; the HMAC token authorises one response for one incident.
 */
import { dataSource } from '../../data/index.js';
import { renderPublicLayout } from '../../ui/shell.js';
import { escapeHtml, setButtonLoading } from '../../core/dom.js';
import { renderAlert } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';

function cardHtml({ iconName, tone, title, message, body = '' }) {
  return `
    <div class="tt-public-card">
      <div class="text-center">
        <span class="tt-stat-icon tt-stat-icon-xl mx-auto mb-3" style="--stat-color:${tone};"><i class="bi ${iconName}" aria-hidden="true"></i></span>
        <h1>${escapeHtml(title)}</h1>
        <div class="tt-prose">${message}</div>
      </div>
      ${body}
      <div class="tt-auth-switch"><a href="#/privacy">${escapeHtml(t('shell.privacyData'))}</a> - <a href="#/login">${escapeHtml(t('pages.feedback.signInToServiceDesk'))}</a></div>
    </div>`;
}

export function renderFeedbackPage(navCtx) {
  const token = typeof navCtx.query.token === 'string' ? navCtx.query.token.trim() : '';
  const mount = (html) => {
    renderPublicLayout({ contentHtml: `<div class="w-100">${html}</div>`, showBrandLink: true });
  };

  if (!token) {
    mount(cardHtml({
      iconName: 'bi-link-45deg', tone: '#f0586b', title: t('pages.feedback.missingTitle'),
      message: escapeHtml(t('pages.feedback.missingMessage')),
    }));
    return;
  }

  mount(`<div class="tt-public-card text-center"><span class="spinner-border text-primary" aria-hidden="true"></span><p class="mt-3 mb-0 text-body-secondary">${escapeHtml(t('pages.feedback.loading'))}</p></div>`);

  dataSource.getFeedback(token).then((feedback) => {
    if (feedback.alreadySubmitted) {
      mount(cardHtml({
        iconName: 'bi-check-circle-fill', tone: '#2fbf8f', title: t('pages.feedback.thanksTitle'),
        message: `${escapeHtml(t('pages.feedback.alreadyMessageBefore'))}<strong class="text-body">${escapeHtml(feedback.ticketNumber)}</strong>${feedback.score ? ` (${escapeHtml(String(feedback.score))} / 5)` : ''}${escapeHtml(t('pages.feedback.alreadyMessageAfter'))}`,
        body: feedback.comment ? renderAlert({ tone: "secondary", icon: null, className: "mt-3 mb-0", contentHtml: `${escapeHtml(feedback.comment)}` }) : '',
      }));
      return;
    }
    const body = `
      <form id="feedback-form" class="tt-form text-start mt-4" novalidate>
        <div class="alert alert-info small d-none" data-feedback-error role="alert"></div>
        <div class="mb-3 text-center">
          <div class="fw-semibold">${escapeHtml(t('pages.feedback.satisfactionQuestion'))}</div>
          <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.feedback.scaleHint'))}</div>
          <div class="d-flex justify-content-center flex-wrap gap-2" role="radiogroup" aria-label="${escapeHtml(t('pages.feedback.scoreAria'))}">
            ${[1, 2, 3, 4, 5].map((n) => `<label class="btn btn-outline-primary tt-feedback-star"><input type="radio" name="score" value="${n}" class="visually-hidden" required> ${n} <i class="bi bi-star-fill ms-1" aria-hidden="true"></i></label>`).join('')}
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="feedback-resolved">${escapeHtml(t('pages.feedback.resolvedQuestion'))}</label>
          <select class="form-select" id="feedback-resolved" name="resolved">
            <option value="">${escapeHtml(t('pages.feedback.resolvedUnset'))}</option>
            <option value="yes">${escapeHtml(t('pages.feedback.resolvedYes'))}</option>
            <option value="no">${escapeHtml(t('pages.feedback.resolvedNo'))}</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="feedback-comment">${escapeHtml(t('pages.feedback.commentsLabel'))}</label>
          <textarea class="form-control" id="feedback-comment" name="comment" rows="4" maxlength="2000" placeholder="${escapeHtml(t('pages.feedback.commentsPlaceholder'))}"></textarea>
        </div>
        <div class="form-check mb-4">
          <input class="form-check-input" type="checkbox" id="feedback-consent" name="consentContact">
          <label class="form-check-label" for="feedback-consent">${escapeHtml(t('pages.feedback.consentLabel'))}</label>
        </div>
        <div class="d-grid"><button type="submit" class="btn btn-primary" id="feedback-submit"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.feedback.submit'))}</button></div>
      </form>`;
    mount(cardHtml({
      iconName: 'bi-chat-heart', tone: '#4f8cff', title: t('pages.feedback.title'),
      message: `${escapeHtml(t('pages.feedback.introBefore'))}<strong class="text-body">${escapeHtml(feedback.ticketNumber)}</strong> - ${escapeHtml(feedback.ticketTitle || '')}${escapeHtml(t('pages.feedback.introAfter'))}`,
      body,
    }));

    const form = document.getElementById('feedback-form');
    const errorBox = form.querySelector('[data-feedback-error]');
    const showError = (message) => { errorBox.textContent = message; errorBox.classList.remove('d-none'); };
    form.querySelectorAll('input[name="score"]').forEach((input) => {
      input.addEventListener('change', () => {
        form.querySelectorAll('.tt-feedback-star').forEach((label) => label.classList.toggle('btn-primary', label.querySelector('input').checked));
        form.querySelectorAll('.tt-feedback-star').forEach((label) => label.classList.toggle('btn-outline-primary', !label.querySelector('input').checked));
      });
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const selected = form.querySelector('input[name="score"]:checked');
      if (!selected) {
        showError(t('pages.feedback.scoreRequired'));
        return;
      }
      errorBox.classList.add('d-none');
      const button = document.getElementById('feedback-submit');
      setButtonLoading(button, true, t('pages.feedback.sending'));
      try {
        const resolvedRaw = form.querySelector('#feedback-resolved').value;
        const result = await dataSource.submitFeedback(token, {
          score: Number(selected.value),
          resolved: resolvedRaw === '' ? null : resolvedRaw === 'yes',
          comment: form.querySelector('#feedback-comment').value,
          consentContact: form.querySelector('#feedback-consent').checked,
        });
        mount(cardHtml({
          iconName: 'bi-check-circle-fill', tone: '#2fbf8f', title: t('pages.feedback.thanksTitle'),
          message: `${escapeHtml(t('pages.feedback.recordedPrefix', { score: String(result.score) }))}<strong class="text-body">${escapeHtml(result.ticketNumber)}</strong>${escapeHtml(t('pages.feedback.recordedSuffix'))}`,
          body: `<div class="text-center mt-4"><a class="btn btn-outline-secondary" href="#/privacy">${escapeHtml(t('pages.feedback.privacyInfo'))}</a></div>`,
        }));
      } catch (error) {
        setButtonLoading(button, false);
        showError(error.message || t('pages.feedback.submitFailed'));
      }
    });
  }).catch((error) => {
    mount(cardHtml({
      iconName: 'bi-exclamation-octagon-fill', tone: '#f0586b', title: t('pages.feedback.errorTitle'),
      message: error && error.status === 410
        ? escapeHtml(t('pages.feedback.expiredMessage'))
        : escapeHtml(t('pages.feedback.invalidMessage')),
    }));
  });
}
