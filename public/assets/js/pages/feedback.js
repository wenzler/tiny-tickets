/**
 * Public post-closure feedback page opened from a tokenised email link.
 * No sign-in is required; the HMAC token authorises one response for one incident.
 */
import { dataSource } from '../data/index.js';
import { renderPublicLayout } from '../ui/shell.js';
import { escapeHtml, setButtonLoading } from '../core/dom.js';
import { renderAlert } from '../ui/components.js';

function cardHtml({ iconName, tone, title, message, body = '' }) {
  return `
    <div class="tt-public-card">
      <div class="text-center">
        <span class="tt-stat-icon mx-auto mb-3" style="--stat-color:${tone};width:58px;height:58px;font-size:1.55rem;"><i class="bi ${iconName}" aria-hidden="true"></i></span>
        <h1>${escapeHtml(title)}</h1>
        <div class="tt-prose">${message}</div>
      </div>
      ${body}
      <div class="tt-auth-switch"><a href="#/privacy">Privacy &amp; data</a> · <a href="#/login">Sign in to the service desk</a></div>
    </div>`;
}

export function renderFeedbackPage(navCtx) {
  const token = typeof navCtx.query.token === 'string' ? navCtx.query.token.trim() : '';
  const mount = (html) => {
    renderPublicLayout({ contentHtml: `<div class="w-100">${html}</div>`, showBrandLink: true });
  };

  if (!token) {
    mount(cardHtml({
      iconName: 'bi-link-45deg', tone: '#f0586b', title: 'Feedback link missing',
      message: 'This page needs the personal link from your incident email. Open that link again, or contact the service desk.',
    }));
    return;
  }

  mount(`<div class="tt-public-card text-center"><span class="spinner-border text-primary" aria-hidden="true"></span><p class="mt-3 mb-0 text-body-secondary">Loading your feedback request…</p></div>`);

  dataSource.getFeedback(token).then((feedback) => {
    if (feedback.alreadySubmitted) {
      mount(cardHtml({
        iconName: 'bi-check-circle-fill', tone: '#2fbf8f', title: 'Thank you for your feedback',
        message: `We already received your rating for incident <strong class="text-body">${escapeHtml(feedback.ticketNumber)}</strong>${feedback.score ? ` (${escapeHtml(String(feedback.score))} / 5)` : ''}.`,
        body: feedback.comment ? renderAlert({ tone: "secondary", icon: null, className: "mt-3 mb-0", contentHtml: `${escapeHtml(feedback.comment)}` }) : '',
      }));
      return;
    }
    const body = `
      <form id="feedback-form" class="tt-form text-start mt-4" novalidate>
        <div class="alert alert-info small d-none" data-feedback-error role="alert"></div>
        <div class="mb-3 text-center">
          <div class="fw-semibold">How satisfied are you with the support you received?</div>
          <div class="small text-body-secondary mb-2">1 = very dissatisfied · 5 = very satisfied</div>
          <div class="d-flex justify-content-center flex-wrap gap-2" role="radiogroup" aria-label="Satisfaction score">
            ${[1, 2, 3, 4, 5].map((n) => `<label class="btn btn-outline-primary tt-feedback-star"><input type="radio" name="score" value="${n}" class="visually-hidden" required> ${n} <i class="bi bi-star-fill ms-1" aria-hidden="true"></i></label>`).join('')}
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="feedback-resolved">Was your issue resolved by this contact?</label>
          <select class="form-select" id="feedback-resolved" name="resolved">
            <option value="">Prefer not to say</option>
            <option value="yes">Yes, resolved</option>
            <option value="no">No, not fully resolved</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label tt-label" for="feedback-comment">Any comments? (optional)</label>
          <textarea class="form-control" id="feedback-comment" name="comment" rows="4" maxlength="2000" placeholder="What went well, or what could we improve?"></textarea>
        </div>
        <div class="form-check mb-4">
          <input class="form-check-input" type="checkbox" id="feedback-consent" name="consentContact">
          <label class="form-check-label" for="feedback-consent">You may contact me to follow up about this feedback.</label>
        </div>
        <div class="d-grid"><button type="submit" class="btn btn-primary" id="feedback-submit"><i class="bi bi-send me-1" aria-hidden="true"></i>Send feedback</button></div>
      </form>`;
    mount(cardHtml({
      iconName: 'bi-chat-heart', tone: '#4f8cff', title: 'How did we do?',
      message: `You recently contacted us about incident <strong class="text-body">${escapeHtml(feedback.ticketNumber)}</strong> — ${escapeHtml(feedback.ticketTitle || '')}. One short question helps us improve.`,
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
        showError('Select a satisfaction score from 1 to 5.');
        return;
      }
      errorBox.classList.add('d-none');
      const button = document.getElementById('feedback-submit');
      setButtonLoading(button, true, 'Sending feedback…');
      try {
        const resolvedRaw = form.querySelector('#feedback-resolved').value;
        const result = await dataSource.submitFeedback(token, {
          score: Number(selected.value),
          resolved: resolvedRaw === '' ? null : resolvedRaw === 'yes',
          comment: form.querySelector('#feedback-comment').value,
          consentContact: form.querySelector('#feedback-consent').checked,
        });
        mount(cardHtml({
          iconName: 'bi-check-circle-fill', tone: '#2fbf8f', title: 'Thank you for your feedback',
          message: `Your ${escapeHtml(String(result.score))} / 5 rating for incident <strong class="text-body">${escapeHtml(result.ticketNumber)}</strong> has been recorded.`,
          body: '<div class="text-center mt-4"><a class="btn btn-outline-secondary" href="#/privacy">Read the privacy information</a></div>',
        }));
      } catch (error) {
        setButtonLoading(button, false);
        showError(error.message || 'Your feedback could not be submitted. The link may have expired.');
      }
    });
  }).catch((error) => {
    mount(cardHtml({
      iconName: 'bi-exclamation-octagon-fill', tone: '#f0586b', title: 'This feedback link could not be used',
      message: error && error.status === 410
        ? 'This feedback link has expired. If you would still like to share feedback, please contact the service desk.'
        : 'The feedback link is invalid or has expired. Open the most recent incident email and try again, or contact the service desk.',
    }));
  });
}
