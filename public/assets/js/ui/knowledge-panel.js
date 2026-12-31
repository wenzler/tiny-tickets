/**
 * Incident knowledge panel: shows linked published articles and deterministic
 * resolution suggestions, letting staff link/unlink an article on the ticket.
 */
import { serviceDeskDataSource as dataSource } from './tiny-tickets/data.js';
import { canOperation } from '../core/authorization.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderAlert, renderCardHead, renderChip } from './components.js';
import { renderDecoration } from './decoration.js';
import { knowledgeAudienceBadge } from './decorators/knowledge.js';
import { t } from '../i18n/messages.js';

function linkedRowsHtml(ticket, canLink) {
  const rows = Array.isArray(ticket.knowledgeArticles) ? ticket.knowledgeArticles : [];
  if (!rows.length) return '';
  return `<div class="mb-3" data-knowledge-linked>
    <div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.knowledgePanel.linkedTitle'))}</div>
    <div class="d-flex flex-column gap-2">
      ${rows.map((article) => `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border rounded p-2" data-knowledge-linked-article="${escapeHtml(article.id)}">
        <div class="min-w-0">
          <div class="fw-semibold"><span class="tt-ticket-number">${escapeHtml(article.reference || '')}</span> ${escapeHtml(article.title || '')}</div>
          <div class="small text-body-secondary">${escapeHtml(article.summary || '')}</div>
        </div>
        <div class="d-flex align-items-center gap-2">
          ${renderDecoration(knowledgeAudienceBadge(article))}
          ${canLink ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-knowledge-unlink="${escapeHtml(article.id)}"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.knowledgePanel.unlink'))}</button>` : ''}
        </div>
      </div>`).join('')}
    </div>
  </div>`;
}

function suggestionsHtml(ticket, suggestions, canLink) {
  const linked = new Set((Array.isArray(ticket.knowledgeArticles) ? ticket.knowledgeArticles : []).map((row) => String(row.id)));
  const items = (Array.isArray(suggestions) ? suggestions : []).filter((row) => !linked.has(String(row.id)));
  if (!items.length) {
    return `<div class="small text-body-secondary" data-knowledge-no-suggestions>${escapeHtml(t('ui.knowledgePanel.noSuggestions'))}</div>`;
  }
  return `<div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.knowledgePanel.suggestionsTitle'))}</div>
    <div class="d-flex flex-column gap-2">
      ${items.map((article) => `<div class="border rounded p-2" data-knowledge-suggestion="${escapeHtml(article.id)}">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
          <div class="min-w-0">
            <div class="fw-semibold"><span class="tt-ticket-number">${escapeHtml(article.reference || '')}</span> ${escapeHtml(article.title || '')}</div>
            <div class="small text-body-secondary">${escapeHtml(article.summary || '')}</div>
            <div class="mt-1 d-flex flex-wrap gap-1 align-items-center">
              ${renderDecoration(knowledgeAudienceBadge(article))}
              ${article.relevanceScore !== undefined ? renderChip({ contentHtml: `${escapeHtml(t('ui.knowledgePanel.relevance'))} ${escapeHtml(String(article.relevanceScore))}` }) : ''}
              ${renderChip({ contentHtml: `${escapeHtml(t('ui.knowledgePanel.linkedIncidents', { count: String(article.linkedIncidentCount ?? 0) }))}` })}
              ${article.feedbackSummary?.helpfulPercent !== null && article.feedbackSummary?.helpfulPercent !== undefined ? renderChip({ contentHtml: `${escapeHtml(t('ui.knowledgePanel.helpfulPercent', { percent: String(article.feedbackSummary.helpfulPercent), count: String(article.feedbackSummary.total ?? 0) }))}` }) : ''}
            </div>
          </div>
          ${canLink ? `<button type="button" class="btn btn-sm btn-outline-primary" data-knowledge-link="${escapeHtml(article.id)}"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.knowledgePanel.link'))}</button>` : ''}
        </div>
      </div>`).join('')}
    </div>`;
}

export async function renderTicketKnowledgePanel(host, ticket, { onChanged } = {}) {
  if (!host || !ticket || !ticket.id) return;
  const canLink = canOperation('incident', 'update', ticket, { capabilityFallback: ['app:tiny_tickets:tickets.update'] });
  const existingLinked = Array.isArray(ticket.knowledgeArticles) ? ticket.knowledgeArticles : [];
  if (!canLink && existingLinked.length === 0) {
    host.innerHTML = '';
    return;
  }
  const linkedHtml = linkedRowsHtml(ticket, canLink);
  host.innerHTML = `<section class="tt-card mb-4" data-knowledge-panel-card aria-labelledby="incident-knowledge-title">
    ${renderCardHead({ titleHtml: `<i class="bi bi-journal-bookmark" aria-hidden="true"></i>${escapeHtml(t('ui.knowledgePanel.title'))}`, subtitleHtml: escapeHtml(t('ui.knowledgePanel.subtitle')), headingId: 'incident-knowledge-title' })}
    <div class="tt-card-body pt-1" data-knowledge-panel-body>${linkedHtml}<div class="small text-body-secondary">${escapeHtml(t('ui.knowledgePanel.loading'))}</div></div>
  </section>`;
  let suggestions = [];
  try {
    const result = await dataSource.getKnowledgeSuggestions({ ticketId: ticket.id, limit: 5 });
    suggestions = Array.isArray(result?.items) ? result.items : [];
  } catch (error) {
    const body = host.querySelector('[data-knowledge-panel-body]');
    if (body) {
      body.innerHTML = `${linkedHtml}${canLink ? '' : ''}`;
    }
    bind(canLink);
    return;
  }
  const body = host.querySelector('[data-knowledge-panel-body]');
  if (!body) return;
  body.innerHTML = `${linkedHtml}${suggestionsHtml(ticket, suggestions, canLink)}`;
  bind(canLink);

  function bind(canLinkNow) {
    if (!host) return;
    const linkedIds = () => (Array.isArray(ticket.knowledgeArticleIds) ? [...ticket.knowledgeArticleIds] : []);
    host.querySelectorAll('[data-knowledge-link]').forEach((button) => {
      button.addEventListener('click', async () => {
        if (!canLinkNow) return;
        const id = button.dataset.knowledgeLink || '';
        if (!id) return;
        const next = Array.from(new Set([...linkedIds(), id]));
        button.disabled = true;
        try {
          await dataSource.updateTicket(ticket.id, { knowledgeArticleIds: next, version: ticket.version });
          ticket.knowledgeArticleIds = next;
          toast(t('ui.knowledgePanel.linkedToast'), { type: 'success', title: t('ui.knowledgePanel.title') });
          if (typeof onChanged === 'function') await onChanged();
        } catch (error) {
          button.disabled = false;
          toast(error.message || t('ui.knowledgePanel.linkFailed'), { type: 'danger', title: t('ui.knowledgePanel.title') });
        }
      });
    });
    host.querySelectorAll('[data-knowledge-unlink]').forEach((button) => {
      button.addEventListener('click', async () => {
        if (!canLinkNow) return;
        const id = button.dataset.knowledgeUnlink || '';
        if (!id) return;
        const next = linkedIds().filter((candidate) => candidate !== id);
        button.disabled = true;
        try {
          await dataSource.updateTicket(ticket.id, { knowledgeArticleIds: next, version: ticket.version });
          ticket.knowledgeArticleIds = next;
          toast(t('ui.knowledgePanel.unlinkedToast'), { type: 'success', title: t('ui.knowledgePanel.title') });
          if (typeof onChanged === 'function') await onChanged();
        } catch (error) {
          button.disabled = false;
          toast(error.message || t('ui.knowledgePanel.linkFailed'), { type: 'danger', title: t('ui.knowledgePanel.title') });
        }
      });
    });
  }
}

export function bindNewTicketKnowledgeSuggestions(host, renderer) {
  if (!host || !renderer) return;
  let timer = null;
  let requestId = 0;
  const refresh = async () => {
    const values = renderer.getValues();
    const criteria = {
      title: values.title || '',
      description: values.description || '',
      category: values.category || '',
      assetIds: Array.isArray(values.assetIds) ? values.assetIds : [],
    };
    if (!String(criteria.title).trim() && !String(criteria.description).trim() && !criteria.category && criteria.assetIds.length === 0) {
      host.innerHTML = renderAlert({ tone: 'secondary', icon: 'bi-journal-bookmark', className: 'mb-0', contentHtml: escapeHtml(t('ui.knowledgePanel.newTicketHint')) });
      return;
    }
    const current = ++requestId;
    try {
      const result = await dataSource.getKnowledgeSuggestions({ ...criteria, limit: 4 });
      if (current !== requestId) return;
      const items = Array.isArray(result?.items) ? result.items : [];
      host.innerHTML = items.length
        ? `<div class="tt-aside-list">${items.map((article) => `<div class="border-top pt-2" data-new-ticket-knowledge="${escapeHtml(article.id)}">
            <div class="fw-semibold small"><span class="tt-ticket-number">${escapeHtml(article.reference || '')}</span> ${escapeHtml(article.title || '')}</div>
            <div class="small text-body-secondary">${escapeHtml(article.summary || '')}</div>
          </div>`).join('')}</div>`
        : `<div class="small text-body-secondary">${escapeHtml(t('ui.knowledgePanel.noSuggestions'))}</div>`;
    } catch (error) {
      if (current !== requestId) return;
      host.innerHTML = '';
    }
  };
  const schedule = () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(refresh, 250);
  };
  const original = renderer.options.onValuesChange;
  renderer.options.onValuesChange = (values) => {
    if (typeof original === 'function') original(values);
    schedule();
  };
  renderer.formEl.addEventListener('change', schedule);
  refresh();
}
