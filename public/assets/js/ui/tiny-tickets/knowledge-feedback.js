/**
 * Public tokenised knowledge article feedback page. No sign-in is required;
 * the HMAC link authorises one helpfulness response per token.
 */
import { dataSource } from '../../data/index.js';
import { renderPublicLayout } from '../shell.js';
import { escapeHtml, setButtonLoading } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';

function publicCard({ title, message, body = '' }) {
  return `<div class="tt-public-card">
    <div class="text-center">
      <span class="tt-stat-icon tt-stat-icon-xl mx-auto mb-3" style="--stat-color:#4f8cff;"><i class="bi bi-journal-bookmark" aria-hidden="true"></i></span>
      <h1>${escapeHtml(title)}</h1>
      <div class="tt-prose">${message}</div>
    </div>
    ${body}
    <div class="tt-auth-switch"><a href="#/privacy">${escapeHtml(t('shell.privacyData'))}</a> - <a href="#/login">${escapeHtml(t('pages.knowledgeFeedback.signIn'))}</a></div>
  </div>`;
}

export function renderKnowledgeFeedbackPage(navCtx) {
  const token = typeof navCtx.query.token === 'string' ? navCtx.query.token.trim() : '';
  const mount = (html) => renderPublicLayout({ contentHtml: `<div class="w-100">${html}</div>`, showBrandLink: true });
  if (!token) {
    mount(publicCard({ title: t('pages.knowledgeFeedback.missingTitle'), message: escapeHtml(t('pages.knowledgeFeedback.missingMessage')) }));
    return;
  }
  mount(`<div class="tt-public-card text-center"><span class="spinner-border text-primary" aria-hidden="true"></span><p class="mt-3 mb-0 text-body-secondary">${escapeHtml(t('pages.knowledgeFeedback.loading'))}</p></div>`);
  dataSource.getPublicKnowledgeFeedback(token).then((article) => {
    if (article.alreadySubmitted) {
      mount(publicCard({
        title: t('pages.knowledgeFeedback.thanksTitle'),
        message: `${escapeHtml(t('pages.knowledgeFeedback.alreadyBefore'))}<strong class="text-body">${escapeHtml(article.reference || '')}</strong>${escapeHtml(t('pages.knowledgeFeedback.alreadyAfter'))}`,
      }));
      return;
    }
    const summary = article.feedbackSummary || {};
    const body = `
      <div class="tt-prose tt-pre-wrap mt-4 text-start" data-knowledge-feedback-article>${escapeHtml(article.body || '')}</div>
      <form id="knowledge-feedback-form" class="tt-form text-start mt-4" novalidate>
        <div class="alert alert-info small d-none" data-kb-public-error role="alert"></div>
        <div class="fw-semibold mb-2">${escapeHtml(t('pages.knowledgeFeedback.question'))}</div>
        <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="${escapeHtml(t('pages.knowledgeFeedback.questionAria'))}">
          <button type="button" class="btn btn-outline-success" data-kb-public-choice="true"><i class="bi bi-hand-thumbs-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.helpfulYes'))}</button>
          <button type="button" class="btn btn-outline-secondary" data-kb-public-choice="false"><i class="bi bi-hand-thumbs-down me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.helpfulNo'))}</button>
        </div>
        <div class="mb-3">
          <label class="form-label" for="kb-public-comment">${escapeHtml(t('pages.knowledge.feedbackCommentLabel'))}</label>
          <textarea class="form-control" id="kb-public-comment" rows="3" maxlength="1000" placeholder="${escapeHtml(t('pages.knowledge.feedbackCommentPlaceholder'))}"></textarea>
        </div>
        <div class="d-grid"><button type="submit" class="btn btn-primary" id="kb-public-submit" disabled>${escapeHtml(t('pages.knowledgeFeedback.submit'))}</button></div>
      </form>`;
    mount(publicCard({
      title: article.title || t('pages.knowledgeFeedback.title'),
      message: `${escapeHtml(article.reference || '')} - ${escapeHtml(article.summary || '')}`,
      body,
    }));
    const form = document.getElementById('knowledge-feedback-form');
    const errorBox = form.querySelector('[data-kb-public-error]');
    const submit = document.getElementById('kb-public-submit');
    let helpful = null;
    form.querySelectorAll('[data-kb-public-choice]').forEach((button) => {
      button.addEventListener('click', () => {
        helpful = button.dataset.kbPublicChoice === 'true';
        form.querySelectorAll('[data-kb-public-choice]').forEach((candidate) => {
          candidate.classList.toggle('btn-success', candidate === button);
          candidate.classList.toggle('btn-outline-success', candidate === button && helpful);
          candidate.classList.toggle('btn-secondary', candidate === button && !helpful);
          candidate.classList.toggle('btn-outline-secondary', candidate !== button);
        });
        submit.disabled = false;
      });
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (helpful === null) {
        errorBox.textContent = t('pages.knowledgeFeedback.selectRequired');
        errorBox.classList.remove('d-none');
        return;
      }
      errorBox.classList.add('d-none');
      setButtonLoading(submit, true, t('pages.knowledgeFeedback.sending'));
      try {
        await dataSource.submitPublicKnowledgeFeedback(token, { helpful, comment: document.getElementById('kb-public-comment').value });
        mount(publicCard({
          title: t('pages.knowledgeFeedback.thanksTitle'),
          message: t('pages.knowledgeFeedback.thanksMessage'),
          body: `<div class="text-center mt-4"><a class="btn btn-outline-secondary" href="#/login">${escapeHtml(t('pages.knowledgeFeedback.signIn'))}</a></div>`,
        }));
      } catch (error) {
        setButtonLoading(submit, false);
        errorBox.textContent = error.message || t('pages.knowledgeFeedback.failed');
        errorBox.classList.remove('d-none');
      }
    });
    if ((summary.total || 0) > 0) {
      const note = renderAlert({ tone: 'secondary', icon: 'bi-hand-thumbs-up', className: 'mt-3 mb-0', contentHtml: escapeHtml(t('pages.knowledgeFeedback.communitySummary', { percent: String(summary.helpfulPercent ?? '-'), total: String(summary.total) })) });
      form.insertAdjacentHTML('beforebegin', note);
    }
  }).catch((error) => {
    mount(publicCard({
      title: t('pages.knowledgeFeedback.errorTitle'),
      message: error && error.status === 410 ? escapeHtml(t('pages.knowledgeFeedback.expiredMessage')) : escapeHtml(t('pages.knowledgeFeedback.invalidMessage')),
    }));
  });
}
