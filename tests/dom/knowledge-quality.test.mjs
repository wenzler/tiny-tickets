import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderKnowledgePage } = await import('../../public/assets/js/ui/tiny-tickets/knowledge.js');
const { renderKnowledgeFeedbackPage } = await import('../../public/assets/js/ui/tiny-tickets/knowledge-feedback.js');
const { renderTicketKnowledgePanel } = await import('../../public/assets/js/ui/knowledge-panel.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta(overrides = {}) {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
      },
      enabled: ['tiny_tickets'], canManage: false,
    },
    platform: { canAccessSetup: false, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] }, adminSections: [] },
    roles: [], groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [], knowledgeCategories: [],
    ...overrides,
  };
}

function knowledgeArticle(overrides = {}) {
  return {
    id: 'kb_1', reference: 'KB-000012', title: 'VPN payroll troubleshooting', summary: 'Recover payroll VPN access.',
    category: 'troubleshooting', status: 'published', audience: 'end_user', assetIds: [], assets: [], tags: ['vpn', 'payroll'],
    ownerId: 'usr_hannah', ownerName: 'Hannah Brooks', reviewIntervalDays: 30, reviewDueAt: '2025-01-01T00:00:00.000Z',
    lastReviewedAt: null, reviewState: 'overdue', reviewOverdue: true, reviewDueSoon: false, daysUntilDue: -30,
    feedbackSummary: { total: 2, helpful: 1, notHelpful: 1, helpfulPercent: 50, comments: [] },
    linkedIncidentCount: 2, versionCount: 2, updatedAt: '2026-12-01T00:00:00.000Z',
    access: { read: true, update: true, submit_review: true, publish: false, archive: true, reopen: false, feedback: true, view_versions: true, restore_version: true, mark_reviewed: true, upload_attachment: false, delete_attachment: false },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_hannah', name: 'Hannah Brooks', email: 'hannah@example.test', roles: ['app:tiny_tickets:knowledge_manager'], roleLabel: 'Knowledge Manager' };
  store.state.tenant = { id: 'ten_1', name: 'Northwind', slug: 'northwind', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Knowledge page shows review/helpfulness indicators, submits feedback and restores versions', async () => {
  const listArticle = knowledgeArticle({ feedbackSummary: { total: 2, helpful: 1, notHelpful: 1, helpfulPercent: 50, comments: 0 } });
  const detailArticle = knowledgeArticle({
    body: 'Detailed VPN recovery steps.', feedbackToken: 'public.token',
    feedbackSummary: { total: 2, helpful: 1, notHelpful: 1, helpfulPercent: 50, comments: [{ id: 'kbf_1', helpful: true, comment: 'Clear steps', submittedByName: 'Hannah', createdAt: '2026-12-01T00:00:00.000Z' }] },
  });
  const calls = { feedback: [], restored: [], actions: [] };
  let detail = detailArticle;
  stubDataSource({
    listKnowledge: async () => ({ items: [listArticle], counts: { total: 1, published: 1, reviewDue: 1, staleReviews: 1, dueSoon: 0 } }),
    getKnowledge: async () => detail,
    submitKnowledgeFeedback: async (id, payload) => {
      calls.feedback.push({ id, payload });
      return { submitted: true, helpful: true, summary: { total: 3, helpful: 2, notHelpful: 1, helpfulPercent: 66.7, comments: [] } };
    },
    listKnowledgeVersions: async (id) => ({
      items: [
        { id: 'kbv_2', articleId: id, version: 2, title: 'VPN payroll troubleshooting', summary: 'Latest', body: 'Latest body', status: 'published', source: 'published', createdAt: '2026-12-02T10:00:00.000Z', note: null },
        { id: 'kbv_1', articleId: id, version: 1, title: 'Original VPN payroll troubleshooting', summary: 'Original', body: 'Original body', status: 'draft', source: 'created', createdAt: '2026-12-01T10:00:00.000Z', note: null },
      ],
      total: 2,
    }),
    restoreKnowledgeVersion: async (id, version) => {
      calls.restored.push({ id, version });
      detail = knowledgeArticle({ title: 'Original VPN payroll troubleshooting', body: 'Original body', status: 'draft', access: { ...detailArticle.access, publish: true } });
      return detail;
    },
    actionKnowledge: async (id, payload) => {
      calls.actions.push({ id, payload });
      return detail;
    },
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    deleteAttachment: async () => ({}),
  });
  await renderKnowledgePage({ path: '/knowledge', query: { reviewStatus: 'overdue' }, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-action="open-kb"]'));
  assert.ok(document.querySelector('[data-kb-review-alert]'));
  assert.equal(document.querySelector('#kb-review').value, 'overdue');
  assert.equal(card.querySelector('[data-kb-review-state="overdue"]') !== null, true);
  assert.match(card.textContent, /50% helpful \(2 votes\)/);
  assert.match(card.textContent, /Review due 2025-01-01/);

  card.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /50% helpful \(1\/2\)/);
  assert.ok(modal.querySelector('[data-kb-feedback-comment-row]'));
  assert.ok(modal.querySelector('[data-kb-public-feedback-link]'));
  modal.querySelector('[data-kb-feedback-comment]').value = 'Very clear';
  modal.querySelector('[data-kb-feedback="true"]').click();
  await waitFor(() => calls.feedback.length === 1);
  assert.deepEqual(calls.feedback[0], { id: 'kb_1', payload: { helpful: true, comment: 'Very clear' } });
  await waitFor(() => modal.textContent.includes('66.7% helpful'));
  assert.match(modal.textContent, /Thanks for your feedback/);

  modal.querySelector('[data-kb-action="history"]').click();
  const versionsModal = await waitFor(() => document.querySelectorAll('.modal.show')[1]);
  assert.match(versionsModal.textContent, /Version history - KB-000012/);
  assert.equal(versionsModal.querySelectorAll('[data-kb-version]').length, 2);
  assert.match(versionsModal.textContent, /Original VPN payroll troubleshooting/);
  versionsModal.querySelector('[data-kb-restore-version="1"]').click();
  await waitFor(() => calls.restored.length === 1);
  assert.deepEqual(calls.restored[0], { id: 'kb_1', version: '1' });
  await waitFor(() => document.querySelectorAll('.modal.show').length === 0);

  // Re-open the refreshed card and exercise mark reviewed.
  const refreshedCard = await waitFor(() => document.querySelector('#knowledge-table [data-action="open-kb"]'));
  refreshedCard.click();
  const reopened = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => reopened.querySelector('[data-kb-action="mark_reviewed"]'));
  reopened.querySelector('[data-kb-action="mark_reviewed"]').click();
  await waitFor(() => calls.actions.length === 1);
  assert.deepEqual(calls.actions[0], { id: 'kb_1', payload: { action: 'mark_reviewed' } });
});

test('Public tokenised knowledge feedback page submits helpfulness without login', async () => {
  resetDomState(dom, store);
  store.state.initialized = true;
  store.state.authenticated = false;
  const calls = [];
  stubDataSource({
    getPublicKnowledgeFeedback: async (token) => {
      assert.equal(token, 'public-token-123');
      return {
        reference: 'KB-000012', title: 'VPN payroll troubleshooting', summary: 'Recover payroll VPN access.',
        body: 'Detailed VPN recovery article body.', category: 'troubleshooting', tags: ['vpn'],
        alreadySubmitted: false, feedbackSummary: { total: 2, helpful: 1, notHelpful: 1, helpfulPercent: 50 },
      };
    },
    submitPublicKnowledgeFeedback: async (token, payload) => {
      calls.push({ token, payload });
      return { submitted: true, helpful: true, feedbackSummary: { total: 3, helpful: 2, notHelpful: 1, helpfulPercent: 66.7 } };
    },
  });
  renderKnowledgeFeedbackPage({ path: '/knowledge-feedback', query: { token: 'public-token-123' }, params: {}, isCurrent: () => true });
  const article = await waitFor(() => document.querySelector('[data-knowledge-feedback-article]'));
  assert.match(article.textContent, /Detailed VPN recovery article body/);
  const submit = document.querySelector('#kb-public-submit');
  assert.equal(submit.disabled, true);
  document.querySelector('[data-kb-public-choice="true"]').click();
  assert.equal(submit.disabled, false);
  document.querySelector('#kb-public-comment').value = 'Very useful';
  document.querySelector('#knowledge-feedback-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 1);
  assert.deepEqual(calls[0], { token: 'public-token-123', payload: { helpful: true, comment: 'Very useful' } });
  await waitFor(() => document.body.textContent.includes('Thank you'));
});

test('Incident knowledge panel links suggested articles and unlinks existing ones', async () => {
  resetDomState(dom, store);
  const updates = [];
  let changed = 0;
  stubDataSource({
    getKnowledgeSuggestions: async (params) => {
      assert.equal(params.ticketId, 'tkt_1');
      return {
        items: [
          { id: 'kb_linked', reference: 'KB-000001', title: 'Already linked', summary: 'Should not be suggested', relevanceScore: 9, linkedIncidentCount: 1, feedbackSummary: { total: 1, helpfulPercent: 100 } },
          { id: 'kb_2', reference: 'KB-000002', title: 'Payroll VPN recovery', summary: 'Reconnect the payroll VPN step by step.', relevanceScore: 18, linkedIncidentCount: 2, feedbackSummary: { total: 3, helpfulPercent: 66.7 }, audience: 'internal' },
        ],
      };
    },
    updateTicket: async (id, payload) => {
      updates.push({ id, payload });
      return { id, ...payload };
    },
  });
  const ticket = {
    id: 'tkt_1', version: 3, title: 'Payroll VPN outage', access: { update: true },
    knowledgeArticleIds: ['kb_linked'],
    knowledgeArticles: [{ id: 'kb_linked', reference: 'KB-000001', title: 'Existing linked article', summary: 'Linked guide', audience: 'end_user' }],
  };
  const host = document.createElement('div');
  document.body.appendChild(host);
  await renderTicketKnowledgePanel(host, ticket, { onChanged: () => { changed++; } });
  const suggestion = await waitFor(() => host.querySelector('[data-knowledge-suggestion="kb_2"]'));
  assert.equal(host.querySelector('[data-knowledge-suggestion="kb_linked"]'), null, 'already linked article is not repeated as suggestion');
  assert.match(host.querySelector('[data-knowledge-linked-article="kb_linked"]').textContent, /Existing linked article/);
  assert.match(suggestion.textContent, /Payroll VPN recovery/);
  assert.match(suggestion.textContent, /Relevance 18/);
  suggestion.querySelector('[data-knowledge-link="kb_2"]').click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { id: 'tkt_1', payload: { knowledgeArticleIds: ['kb_linked', 'kb_2'], version: 3 } });
  await waitFor(() => changed === 1);

  host.querySelector('[data-knowledge-unlink="kb_linked"]').click();
  await waitFor(() => updates.length === 2);
  assert.deepEqual(updates[1], { id: 'tkt_1', payload: { knowledgeArticleIds: ['kb_2'], version: 3 } });
  await waitFor(() => changed === 2);
});
