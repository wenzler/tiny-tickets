import test, { beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { registerTemplates, renderTemplate, renderTemplateHtml, hasTemplate } = await import('../../public/assets/js/ui/view.js');
const { renderBadge, renderChip, renderLinkChip, renderEmptyState, renderStatCard, renderLinkStatCard, renderFilterBar, renderCard, renderCardHead, renderSkeletonLines, renderLoadingCard, renderAlert, infoRow } = await import('../../public/assets/js/ui/components.js');
const { metaLabel } = await import('../../public/assets/js/ui/meta.js');
const { renderDecoration, createCellFormatter, resolveCellRenderer } = await import('../../public/assets/js/ui/decoration.js');
const { formatUnitValue, formatMoney, formatClock, formatTargetMinutes, humanizeKey } = await import('../../public/assets/js/ui/formatters.js');
const { normalizePagedRows } = await import('../../public/assets/js/ui/data-shapes.js');
const { loadCatalog, setLocale, t, tp, tOptional, getLocale } = await import('../../public/assets/js/i18n/messages.js');
const { FormRenderer } = await import('../../public/assets/js/ui/form-renderer.js');
const { localizedText } = await import('../../public/assets/js/ui/i18n-text.js');
const { toTimelineItem, timelineEventMessage } = await import('../../public/assets/js/transformers/view-models.js');
const { localizeApiError, localizeFieldErrors } = await import('../../public/assets/js/i18n/errors.js');
const { incidentStatusBadge } = await import('../../public/assets/js/ui/decorators/incidents.js');
const { assetLifecycleBadge } = await import('../../public/assets/js/ui/decorators/assets.js');
const { privacyRequestStatusBadge, privacyRequestStatusLabel, PRIVACY_REQUEST_STATUSES } = await import('../../public/assets/js/ui/decorators/privacy.js');
const { serviceRequestStatusBadge } = await import('../../public/assets/js/ui/decorators/service-requests.js');
const { knowledgeStatusBadge, knowledgeAudienceBadge } = await import('../../public/assets/js/ui/decorators/knowledge.js');
const { saleSailLeadStatusBadge, saleSailStageBadge, SALE_SAIL_STAGE_IDS } = await import('../../public/assets/js/ui/decorators/sales.js');
const { releaseOutcomeBadge, releaseStatusBadge, releaseOutcomeLabel, releaseVerificationLabel, releaseVerificationBadge, changeRiskBadge } = await import('../../public/assets/js/ui/decorators/changes.js');
const { majorStatusBadge, majorUpdateVisibilityBadge } = await import('../../public/assets/js/ui/decorators/incidents.js');
const { prince2StatusBadge, sprintStatusBadge, ceremonyKindBadge } = await import('../../public/assets/js/ui/decorators/projects.js');
const { outboxStatusBadge, outboxKindBadge } = await import('../../public/assets/js/ui/decorators/notifications.js');
const { slaStateBadge } = await import('../../public/assets/js/ui/decorators/sla.js');
const { saleSailFollowUpBadge } = await import('../../public/assets/js/ui/decorators/sales.js');
const { workPlazaRequestStatusBadge } = await import('../../public/assets/js/ui/decorators/work-plaza.js');
const { workflowStatusBadge, severityBadge, criticalityBadge } = await import('../../public/assets/js/ui/decorators/operations.js');
const { skywriterStatusBadgeDescriptor, skywriterStatusTone } = await import('../../public/assets/js/ui/decorators/skywriter.js');
const { initDataTable } = await import('../../public/assets/js/ui/table.js');
const { renderListScreen } = await import('../../public/assets/js/ui/list-screen.js');
const { renderTableCard } = await import('../../public/assets/js/ui/components.js');
const { registerPageDescriptor, loadPageDescriptor } = await import('../../public/assets/js/ui/page-descriptors.js');
const { catalogProjectPlanningTechniques, catalogProjectStandupChecklist, catalogSaleSailChecklistItem } = await import('../../public/assets/js/ui/catalog-labels.js');

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
});

test('template runtime fills text, class, attributes, conditionals and trusted slots with escaping by default', () => {
  assert.ok(hasTemplate('tt-badge'), 'static templates are registered by the DOM test setup');
  registerTemplates(`
    <template id="test-card">
      <article class="tt-card" data-tt-class="cardClass">
        <h2 data-tt-text="title"></h2>
        <a data-tt-attr="href:url; title:title">link</a>
        <span data-tt-if="showNote" data-tt-text="note"></span>
        <div data-tt-slot="body"></div>
      </article>
    </template>`);
  const html = renderTemplateHtml('test-card', {
    title: '<script>alert(1)</script>',
    cardClass: 'is-active extra',
    url: 'javascript:alert(1)',
    showNote: false,
    note: 'hidden',
    body: '<p class="slot">trusted slot</p>',
  });
  assert.ok(html.includes('class="tt-card is-active extra"'));
  assert.ok(html.includes('&lt;script&gt;alert(1)&lt;/script&gt;'), 'text binding escapes HTML');
  const host = document.createElement('div');
  host.innerHTML = html;
  assert.equal(host.querySelector('script'), null, 'text binding cannot create executable markup');
  assert.equal(host.querySelector('h2').textContent, '<script>alert(1)</script>');
  assert.ok(html.includes('href="#"'), 'unsafe URL schemes are neutralised');
  assert.ok(!html.includes('hidden'), 'falsy conditional is removed');
  assert.ok(html.includes('<p class="slot">trusted slot</p>'), 'explicit slot accepts trusted composed markup');
  assert.equal(renderTemplate('missing-template', {}), null);
});

test('shared components render semantic tone tokens and escape labels', () => {
  const badge = renderBadge({ label: 'Critical <x>', tone: 'danger', icon: 'bi-fire' });
  assert.ok(badge.includes('tt-badge--danger'));
  assert.ok(badge.includes('bi-fire'));
  assert.ok(badge.includes('Critical &lt;x&gt;'));
  assert.ok(!badge.includes('text-bg-danger'));
  assert.ok(renderChip({ label: '3 items', icon: 'bi-list' }).includes('tt-chip'));
  const empty = renderEmptyState({ icon: 'bi-inbox', title: 'No results', message: 'Try another filter.' });
  assert.ok(empty.includes('No results'));
  assert.ok(empty.includes('Try another filter.'));
});

test('decoration descriptors and cell formatters build badges/values without page markup', () => {
  assert.equal(renderDecoration({ kind: 'text', text: '<b>raw</b>' }), '&lt;b&gt;raw&lt;/b&gt;');
  const badge = renderDecoration({ kind: 'badge', label: 'Approved', tone: 'success', icon: 'bi-check' });
  assert.ok(badge.includes('tt-badge--success'));
  assert.ok(badge.includes('Approved'));
  assert.equal(renderDecoration(['a', 'b']), 'ab');

  store.state.meta = {
    ...store.state.meta,
    statuses: [{ id: 'new', label: 'Fresh from metadata', color: 'info', icon: 'bi-inbox' }],
    assetLifecycleStatuses: [{ id: 'in_use', label: 'In service', color: 'success', icon: 'bi-check-circle' }],
  };
  const statusDescriptor = incidentStatusBadge({ status: 'new', statusLabel: 'Stale server label', statusColor: 'secondary', statusIcon: 'bi-x' });
  assert.equal(statusDescriptor.label, 'Fresh from metadata', 'stable metadata ID wins over API display label');
  assert.equal(statusDescriptor.tone, 'info');
  assert.equal(statusDescriptor.icon, 'bi-inbox');
  assert.ok(renderDecoration(statusDescriptor).includes('New'));

  const lifecycleDescriptor = assetLifecycleBadge({ lifecycleStatus: 'in_use', lifecycleLabel: 'Ignored' });
  assert.equal(lifecycleDescriptor.label, 'In service');

  const formatter = createCellFormatter({ field: 'status', cell: { renderer: 'badge', labelField: 'statusLabel', toneField: 'statusColor', iconField: 'statusIcon' } });
  assert.equal(typeof formatter, 'function');
  const cellHtml = formatter('x', { statusLabel: 'Pending', statusColor: 'warning', statusIcon: 'bi-hourglass' });
  assert.ok(cellHtml.includes('tt-badge--warning'));
  assert.ok(cellHtml.includes('Pending'));
  assert.equal(resolveCellRenderer('no.such.renderer'), null);
});

test('bootstrap-table columns support declarative cell renderers', async () => {
  document.body.innerHTML = '<table id="cell-table"></table>';
  initDataTable('#cell-table', {
    data: [{ id: 'row_1', status: 'new', statusLabel: 'New', statusColor: 'info', statusIcon: 'bi-inbox' }],
    pagination: false,
    search: false,
    columns: [
      { field: 'id', title: 'ID' },
      { field: 'status', title: 'Status', cell: { renderer: 'badge', labelField: 'statusLabel', toneField: 'statusColor', iconField: 'statusIcon' } },
    ],
  });
  const cell = document.querySelector('#cell-table tbody td:nth-child(2)');
  assert.ok(cell.querySelector('.tt-badge.tt-badge--info'));
  assert.match(cell.textContent, /New/);
});

test('table presentation follows the approved Bootstrap Table and plain-table card patterns', () => {
  const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
  const css = fs.readFileSync(path.join(root, 'public/assets/css/app.css'), 'utf8');
  assert.match(css, /\.tt-card-body-flush \.bootstrap-table \.fixed-table-toolbar\s*\{[^}]*padding:\s*0 16px 12px;/s, 'flush Bootstrap Table toolbars rely on card head top spacing and keep side/bottom padding');
  assert.match(css, /\.tt-table-card > \.tt-card-body-flush:first-child \.bootstrap-table \.fixed-table-toolbar\s*\{[^}]*padding-top:\s*12px;/s, 'headless table cards keep a small toolbar top offset');
  assert.match(css, /\.tt-card \.table\s*\{[^}]*--bs-table-bg:\s*transparent;/s, 'card tables cannot inherit the default Bootstrap background');
  const card = renderTableCard({ title: 'Queues', contentHtml: '<table id="queue-table"></table>' });
  assert.ok(card.includes('tt-card tt-table-card'));
  assert.ok(card.includes('tt-card-body tt-card-body-flush'));

  const files = [];
  const walk = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) walk(full);
      else if (/\.(html|js)$/.test(entry.name)) files.push(full);
    }
  };
  walk(path.join(root, 'public/assets/js'));
  walk(path.join(root, 'public/assets/templates'));
  const issues = [];
  for (const file of files) {
    const source = fs.readFileSync(file, 'utf8');
    for (const match of source.matchAll(/<table\b[^>]*>/g)) {
      const tag = match[0];
      const classes = (tag.match(/class="([^"]*)"/) || [])[1]?.split(/\s+/) || [];
      if (classes.includes('tt-matrix-table')) continue;
      if (!classes.length && /\bid=/.test(tag)) continue;
      if (!classes.includes('tt-table')) issues.push(`${path.relative(root, file)}: ${tag}`);
    }
    if (/<div class="table-responsive">\s*<table id=/.test(source)) issues.push(`${path.relative(root, file)}: wraps a Bootstrap Table placeholder in table-responsive`);
  }
  assert.deepEqual(issues, [], `table markup must follow approved patterns:\n${issues.join('\n')}`);
});

test('unit and currency formatters keep raw numeric values and format locale-aware units at render time', () => {
  assert.equal(formatUnitValue(12.5, 'minutes', { precision: 1 }), '12.5 min');
  assert.equal(formatUnitValue(3.2, 'hours', { precision: 2 }), '3.2 h');
  assert.equal(formatUnitValue(90, 'percent', { precision: 1 }), '90%');
  assert.equal(formatUnitValue(null, 'percent'), '-');
  assert.equal(formatMoney(1200, 'GBP'), '\u00A31,200');
  assert.equal(formatClock(95), '01:35');
  assert.equal(formatTargetMinutes(90), '1 h 30 min');
  assert.equal(formatTargetMinutes(45), '45 min');
  assert.equal(humanizeKey('in_progress'), 'In progress');
  assert.deepEqual(normalizePagedRows({ bucket: { id: 'x' } }, 'bucket'), { total: 0, rows: [] });
  assert.deepEqual(normalizePagedRows({ total: 5, rows: [{ id: 'x' }] }, 'bucket'), { total: 5, rows: [{ id: 'x' }] });
});

test('stat cards, info rows and layout templates are shared across pages', () => {
  const card = renderStatCard({ label: 'Open incidents', value: 4, hint: '2 assigned to you', tone: 'warning', icon: 'bi-ticket', columnClass: 'col-6 col-xl-3' });
  assert.ok(card.includes('col-6 col-xl-3'));
  assert.ok(card.includes('tt-stat-card tt-stat-warning'));
  assert.ok(card.includes('bi-ticket'));
  assert.ok(card.includes('Open incidents'));
  assert.ok(card.includes('2 assigned to you'));
  const plain = renderStatCard({ label: 'Projects', value: 3 });
  assert.ok(plain.startsWith('<div class="tt-card tt-stat-card'));
  const row = infoRow('Owner', '<a href="#/users/usr_1">Dana</a>');
  assert.match(row, /<dt[^>]*>Owner<\/dt>/);
  assert.ok(row.includes('<a href="#/users/usr_1">Dana</a>'));
  assert.ok(hasTemplate('tt-page-layout'));
  assert.ok(hasTemplate('tt-public-layout'));
});

test('domain decorators cover privacy, requests, knowledge, projects and sales statuses', () => {
  assert.equal(privacyRequestStatusLabel('identity_pending'), 'Identity pending');
  assert.equal(privacyRequestStatusBadge('verified').tone, 'info');
  assert.ok(PRIVACY_REQUEST_STATUSES.includes('awaiting_requester'));
  assert.equal(serviceRequestStatusBadge('fulfilled').tone, 'success');
  assert.equal(knowledgeStatusBadge('published').tone, 'success');
  assert.equal(knowledgeAudienceBadge({ audience: 'end_user' }).label, 'End user');
  assert.equal(saleSailLeadStatusBadge({ status: 'qualified' }).tone, 'success');
  assert.equal(saleSailStageBadge({ stage: 'proposal' }).tone, 'warning');
  assert.ok(SALE_SAIL_STAGE_IDS.includes('negotiation'));
  store.state.meta = { ...store.state.meta, releaseStatuses: [{ id: 'deployed', label: 'Deployed', color: 'success', icon: 'bi-check2-circle' }] };
  assert.equal(releaseStatusBadge({ status: 'deployed' }).tone, 'success');
  assert.equal(releaseOutcomeBadge({ outcome: 'deployed', outcomeLabel: 'Deployed' }).tone, 'success');
  assert.equal(majorStatusBadge({ majorStatus: 'monitoring' }).tone, 'warning');
  assert.equal(prince2StatusBadge('tolerance', 'exceeded').tone, 'danger');
  assert.equal(prince2StatusBadge('product', 'baselined').tone, 'primary');
  assert.equal(ceremonyKindBadge('vote').tone, 'warning');
  store.state.meta = { ...store.state.meta, sprintStatuses: [{ id: 'active', label: 'Active sprint', color: 'primary', icon: 'bi-play' }] };
  assert.equal(sprintStatusBadge({ status: 'active' }).label, 'Active sprint');
  assert.equal(skywriterStatusTone('failed'), 'danger');
  assert.equal(skywriterStatusBadgeDescriptor('ready', 'Ready').tone, 'success');
  assert.equal(skywriterStatusBadgeDescriptor('failed').icon, 'bi-exclamation-triangle');
  assert.equal(resolveCellRenderer('skywriter.status')(null, { status: 'ready', statusLabel: 'Ready' }).tone, 'success');
});

test('stable message keys render templates, attributes and descriptors in the selected locale', async () => {
  await loadCatalog('de');
  await loadCatalog('ru');
  setLocale('de', { persist: false });
  assert.equal(getLocale(), 'de');
  assert.equal(t('shell.signOut'), 'Abmelden');
  assert.equal(tOptional('domain.privacy.status.verified'), 'Verifiziert');
  registerTemplates(`<template id="test-i18n"><div><span data-i18n="shell.language" data-i18n-attr="title:shell.signOut"></span><input data-i18n-attr="placeholder:shell.language"><span data-i18n="domain.changeWindow.freeze"></span></div></template>`);
  const html = renderTemplateHtml('test-i18n', {});
  assert.ok(html.includes('Sprache'));
  assert.ok(html.includes('title="Abmelden"'));
  assert.ok(html.includes('placeholder="Sprache"'));
  assert.ok(html.includes('Sperre'));
  const localizedBadge = renderBadge({ label: 'Submitted', labelKey: 'domain.privacy.status.submitted', tone: 'secondary' });
  assert.ok(localizedBadge.includes('Eingereicht'));
  assert.equal(privacyRequestStatusLabel('identity_pending'), 'Identität ausstehend');
  assert.equal(releaseOutcomeLabel('failed'), 'Fehlgeschlagen und zurückgerollt');
  assert.ok(renderDecoration(releaseOutcomeBadge({ outcome: 'rolled_back' })).includes('Zurückgerollt'));
  assert.equal(releaseVerificationLabel('failed'), 'Verifizierung fehlgeschlagen');
  assert.ok(renderDecoration(releaseVerificationBadge({ verificationResult: 'verified' })).includes('Verifizierung: Verifiziert'));
  assert.ok(renderDecoration(changeRiskBadge({ risk: 'high' })).includes('Risiko: Hoch'));
  assert.ok(renderDecoration(majorStatusBadge({ majorStatus: 'monitoring' })).includes('Überwachung'));
  assert.ok(renderDecoration(majorUpdateVisibilityBadge({ visibility: 'internal' })).includes('Nur intern'));
  assert.ok(renderDecoration(outboxStatusBadge({ status: 'sent' })).includes('Gesendet'));
  assert.ok(renderDecoration(outboxKindBadge({ kind: 'created' })).includes('Incident erhalten (Kunde)'));
  assert.ok(renderDecoration(slaStateBadge('breached')).includes('Verletzt'));
  assert.ok(renderDecoration(workPlazaRequestStatusBadge({ status: 'fulfilled' })).includes('Erfüllt'));
  assert.ok(renderDecoration(prince2StatusBadge('tolerance', 'exceeded')).includes('Überschritten'));
  assert.ok(renderDecoration(saleSailFollowUpBadge({ overdue: true, kind: 'callback' }, 'Rückruf')).includes('Rückruf überfällig'));
  assert.ok(renderDecoration(workflowStatusBadge('in_progress')).includes('In Bearbeitung'));
  assert.ok(renderDecoration(severityBadge('high')).includes('Hoch'));
  assert.ok(renderDecoration(criticalityBadge('high')).includes('Hoch'));
  setLocale('ru', { persist: false });
  assert.equal(t('shell.signOut'), 'Выйти');
  assert.ok(renderBadge({ label: 'Submitted', labelKey: 'domain.privacy.status.submitted', tone: 'secondary' }).includes('Отправлен'));
  setLocale('en', { persist: false });
});

test('static page descriptors drive standard list screens with stable keys and cell renderers', async () => {
  const descriptor = await loadPageDescriptor('notifications');
  assert.equal(descriptor.layout, 'list');
  const calls = [];
  const { tableId } = await renderListScreen('notifications', { query: {}, params: {}, isCurrent: () => true }, {
    params: { tenant: 'Northwind' },
    columns: [
      { field: 'subject', title: 'Subject' },
      { field: 'status', title: 'Status', cell: { renderer: 'outbox.status' } },
    ],
    fetchPage: async (params) => {
      calls.push(params);
      return {
        total: 1,
        rows: [{ id: 'ntf_1', subject: 'Incident update', status: 'sent', statusLabel: 'Sent', statusColor: 'success', createdAt: '2026-12-19T10:00:00Z' }],
      };
    },
  });
  assert.equal(tableId, 'notifications-table');
  const title = await waitFor(() => document.querySelector('[data-page-title]'));
  assert.equal(title.textContent, 'Email log');
  assert.match(document.body.textContent, /Outbox for Northwind/);
  await waitFor(() => document.querySelector('#notifications-table tbody tr'));
  const row = document.querySelector('#notifications-table tbody tr');
  assert.match(row.textContent, /Incident update/);
  assert.ok(row.querySelector('.tt-badge--success'));
  assert.match(row.querySelector('.tt-badge--success').textContent, /Sent/);
  assert.ok(calls.length >= 1);
  registerPageDescriptor('_test_list', { id: '_test_list', layout: 'list', titleKey: 'pages.notifications.title', table: { id: 'test-table' } });
  assert.equal((await loadPageDescriptor('_test_list')).id, '_test_list');
});

test('plural helper, form message keys and metadata decorator keys render localized content', async () => {
  await loadCatalog('de');
  await loadCatalog('ru');
  setLocale('de', { persist: false });
  assert.equal(tp('common.items', 1), '1 Eintrag');
  assert.equal(tp('common.items', 5), '5 Einträge');
  setLocale('ru', { persist: false });
  assert.equal(tp('common.items', 2), '2 элемента');
  assert.equal(tp('common.items', 5), '5 элементов');
  assert.ok(renderDecoration(incidentStatusBadge({ status: 'new', statusLabel: 'New' })).includes('Новый'));

  setLocale('de', { persist: false });
  const host = document.createElement('div');
  document.body.appendChild(host);
  const renderer = new FormRenderer({
    form: {
      id: 'i18n_form',
      submitLabel: { en: 'Save', de: 'Speichern', ru: 'Сохранить' },
      fields: [
        { name: 'title', type: 'text', label: { en: 'Title', de: 'Titel', ru: 'Заголовок' }, help: { en: 'Help', de: 'Hilfe', ru: 'Справка' }, placeholder: { en: 'Placeholder', de: 'Platzhalter', ru: 'Подсказка' }, required: true, requiredMessage: { en: 'Required', de: 'Erforderlich', ru: 'Обязательно' } },
        { name: 'kind', type: 'select', label: { en: 'Kind', de: 'Art', ru: 'Вид' }, emptyOption: { en: 'None', de: 'Keine', ru: 'Нет' }, options: [{ value: 'a', label: { en: 'Choice A', de: 'Auswahl A', ru: 'Вариант A' } }] },
      ],
    },
    meta: {},
    permissions: [],
    onSubmit: async () => {},
  });
  renderer.mount(host);
  const titleField = host.querySelector('[data-field="title"]');
  assert.match(titleField.textContent, /Titel/);
  assert.match(titleField.textContent, /Hilfe/);
  assert.equal(titleField.querySelector('input').getAttribute('placeholder'), 'Platzhalter');
  const kindField = host.querySelector('[data-field="kind"]');
  assert.match(kindField.querySelector('option').textContent, /Keine/);
  assert.match(host.textContent, /Auswahl A/);
  assert.equal(host.querySelector('[data-submit-button]').textContent, 'Speichern');
  titleField.querySelector('input').value = '';
  assert.equal(renderer.validate(), false);
  assert.match(titleField.querySelector('[data-error]').textContent, /Erforderlich/);
  setLocale('en', { persist: false });
});

test('filter bars, link stat cards, empty-state actions and timeline event titles use shared components and catalogs', async () => {
  const bar = renderFilterBar({ ariaLabel: 'Filter', filtersHtml: '<div class="tt-filter">Status</div>', actionsHtml: '<button>Clear</button>' });
  assert.ok(bar.includes('role="search"'));
  assert.ok(bar.includes('aria-label="Filter"'));
  assert.ok(bar.includes('Status'));
  assert.ok(bar.includes('Clear'));
  const linkCard = renderLinkStatCard({ label: 'Open leads', value: 2, icon: 'bi-person', tone: 'primary', href: '#/sale-sail/leads', dataAttrs: { 'data-test-stat': 'open-leads' } });
  assert.ok(linkCard.includes('data-test-stat="open-leads"'));
  assert.ok(linkCard.includes('#/sale-sail/leads'));
  assert.ok(linkCard.includes('tt-stat-icon--primary'));
  const empty = renderEmptyState({ title: 'Nothing here', actionsHtml: '<button data-new>New</button>', dataAttrs: { 'data-empty': 'yes' } });
  assert.ok(empty.includes('data-empty="yes"'));
  assert.ok(empty.includes('data-new'));
  await loadCatalog('de');
  await loadCatalog('ru');
  setLocale('de', { persist: false });
  assert.equal(toTimelineItem({ kind: 'event', type: 'status_changed', at: '2026-12-19T10:00:00Z', actorName: 'Dana' }).eventTitle, 'Status geändert');
  assert.equal(toTimelineItem({ kind: 'comment', visibility: 'internal', at: '2026-12-19T10:00:00Z', actorName: 'Dana', body: 'x' }).eventTitle, 'Interne Notiz');
  setLocale('en', { persist: false });
});


test('API error codes localize in the browser and timeline events compose from structured meta', async () => {
  await loadCatalog('de');
  await loadCatalog('ru');
  setLocale('de', { persist: false });
  assert.equal(localizeApiError({ code: 'forbidden', message: 'Server fallback' }), 'Sie haben keine Berechtigung für diese Aktion.');
  assert.equal(localizeApiError({ code: 'custom_specific_code', message: 'Specific fallback' }), 'Specific fallback');
  assert.equal(localizeApiError({ code: 'validation_failed', message: 'Server fallback' }), 'Bitte korrigieren Sie die markierten Felder.');
  assert.equal(localizeApiError({ code: 'cannot_approve_own_request', message: 'Server fallback' }), 'Sie können Ihre eigene Serviceanfrage nicht genehmigen. Ein anderer berechtigter Genehmiger muss sie prüfen.');
  assert.equal(localizeApiError({ code: 'service_request_not_approved', message: 'Server fallback' }), 'Diese Anfrage erfordert eine Genehmigung, bevor die Erfüllung gestartet oder abgeschlossen werden kann.');
  const localizedFields = localizeFieldErrors(
    { title: 'Must be between 5 and 160 characters.', choice: 'Field choice needs at least one option.', custom: 'Bespoke fallback' },
    { title: { code: 'validation.between', params: { min: 5, max: 160 } }, choice: { code: 'validation.fieldNeedsOption', params: { field: 'choice' } } },
  );
  assert.equal(localizedFields.title, 'Muss zwischen 5 und 160 Zeichen lang sein.');
  assert.equal(localizedFields.choice, 'Feld choice benötigt mindestens eine Option.');
  assert.equal(localizedFields.custom, 'Bespoke fallback');
  store.state.meta = {
    ...store.state.meta,
    statuses: [{ id: 'new', label: 'New' }, { id: 'in_progress', label: 'In progress' }],
    priorities: [{ id: 'medium', label: 'Medium' }, { id: 'high', label: 'High' }],
    channels: [{ id: 'phone', label: 'Phone' }, { id: 'email', label: 'Email' }],
    resolutionCodes: [{ id: 'fixed', label: 'Permanently fixed' }],
  };
  const statusItem = toTimelineItem({ kind: 'event', type: 'status_changed', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server prose', meta: { from: 'new', to: 'in_progress' } });
  assert.match(statusItem.message, /New/);
  assert.match(statusItem.message, /In progress/);
  assert.equal(timelineEventMessage({ type: 'resolved', meta: { resolutionCode: 'fixed' }, message: 'Server prose' }), 'Vorfall gelöst mit Code: Permanently fixed.');
  const assigned = toTimelineItem({ kind: 'event', type: 'assigned', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server prose', meta: { from: 'usr_1', fromName: 'Dana', to: 'usr_2', toName: 'Milo' } });
  assert.match(assigned.message, /Milo/);
  const fallback = toTimelineItem({ kind: 'event', type: 'notification_queued', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server archive prose', meta: {} });
  assert.equal(fallback.message, 'Server archive prose');
  assert.equal(timelineEventMessage({ type: 'service_request_created', meta: { catalogueItemName: 'Standard laptop', version: 3 }, message: 'Server prose' }), 'Serviceanfrage aus Katalogeintrag "Standard laptop" (v3) erstellt.');
  assert.equal(timelineEventMessage({ type: 'service_request_approved', meta: { selfApproved: true }, message: 'Server prose' }), 'Serviceanfrage genehmigt (Eigengenehmigung als einzige berechtigte Person).');
  assert.equal(timelineEventMessage({ type: 'service_request_message', meta: { body: 'Bitte liefern.' }, message: 'Server prose' }), 'Nachfrage des Anforderers: Bitte liefern.');
  assert.equal(timelineEventMessage({ type: 'sla_paused', meta: { domain: 'service_request' }, message: 'Server prose' }), 'SLA-Uhr der Serviceanfrage pausiert.');
  const erased = toTimelineItem({ kind: 'event', type: 'privacy_erasure', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server prose', meta: { reference: 'PRV-ABC12345' } });
  assert.equal(erased.eventTitle, 'Personenbezogene Daten gelöscht');
  assert.equal(erased.message, 'Personenbezogene Daten der anfordernden Person im Rahmen der Datenschutzanfrage PRV-ABC12345 gelöscht/anonymisiert.');
  const feedback = toTimelineItem({ kind: 'event', type: 'feedback_received', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server prose', meta: { score: 4, resolved: true } });
  assert.equal(feedback.eventTitle, 'Feedback erhalten');
  assert.equal(feedback.message, 'Feedback nach Abschluss erfasst: Zufriedenheit 4/5.');
  const preapproved = toTimelineItem({ kind: 'event', type: 'change_preapproved', at: '2026-12-19T10:00:00Z', actorName: 'Dana', message: 'Server prose', meta: { templateName: 'Monthly patching', templateVersion: 2 } });
  assert.equal(preapproved.eventTitle, 'Standardänderung vorab genehmigt');
  assert.match(preapproved.message, /Monthly patching/);
  assert.match(preapproved.message, /v2/);
  setLocale('en', { persist: false });
});


test('shared card, skeleton and alert primitives escape titles and preserve data attributes', () => {
  const card = renderCard({ title: '<img src=x onerror=alert(1)>', subtitle: 'Sub', icon: 'bi-card-text', actionsHtml: '<button data-action="x">Go</button>', contentHtml: '<p>Body</p>' });
  assert.match(card, /tt-card/);
  assert.match(card, /&lt;img src=x onerror=alert\(1\)&gt;/);
  assert.doesNotMatch(card, /<img src=x/);
  assert.match(card, /data-action="x"/);
  const skeleton = renderSkeletonLines([40, 80]);
  assert.match(skeleton, /width:40%/);
  assert.match(skeleton, /width:80%/);
  assert.match(renderLoadingCard({ title: 'Loading' }), /Loading/);
  const alert = renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', contentHtml: 'Check <strong>this</strong>', dataAttrs: { 'data-test-alert': '' } });
  assert.match(alert, /alert-warning/);
  assert.match(alert, /data-test-alert=""/);
  assert.match(alert, /Check <strong>this<\/strong>/);
});

test('localized form text blocks live in form data and resolve by active locale', () => {
  setLocale('de', { persist: false });
  assert.equal(localizedText({ en: 'Setup', de: 'Einrichtung', ru: 'Настройка' }), 'Einrichtung');
  assert.equal(localizedText('LDAPS'), 'LDAPS');
  const host = document.createElement('div');
  document.body.appendChild(host);
  const renderer = new FormRenderer({
    form: {
      title: { en: 'Setup', de: 'Einrichtung', ru: 'Настройка' },
      submitLabel: { en: 'Create workspace', de: 'Arbeitsbereich erstellen', ru: 'Создать пространство' },
      sections: [{ id: 's', title: { en: 'Identity', de: 'Identität', ru: 'Идентификация' }, description: { en: 'Complete the fields.', de: 'Felder ausfüllen.', ru: 'Заполните поля.' } }],
      fields: [{ name: 'environment', type: 'select', section: 's', label: { en: 'Environment', de: 'Umgebung', ru: 'Среда' }, options: [{ value: 'staging', label: 'Staging' }, { value: 'other', label: { en: 'Other', de: 'Sonstiges', ru: 'Другое' } }] }],
    },
    meta: {},
    permissions: [],
    onSubmit: async () => {},
  });
  renderer.mount(host);
  assert.match(host.textContent, /Identität/);
  assert.match(host.textContent, /Felder ausfüllen/);
  assert.match(host.textContent, /Umgebung/);
  assert.match(host.textContent, /Sonstiges/);
  assert.match(host.textContent, /Staging/);
  assert.match(host.querySelector('[data-submit-button]').textContent, /Arbeitsbereich erstellen/);
  setLocale('ru', { persist: false });
  assert.equal(localizedText({ en: 'Setup', de: 'Einrichtung', ru: 'Настройка' }), 'Настройка');
  setLocale('en', { persist: false });
  assert.equal(localizedText({ en: 'Setup', de: 'Einrichtung', ru: 'Настройка' }), 'Setup');
});

test('configuration catalogue copy and request status labels translate by stable IDs', async () => {
  await loadCatalog('de');
  await loadCatalog('ru');
  setLocale('ru', { persist: false });
  const checklist = catalogSaleSailChecklistItem({ id: 'research_company', label: 'Research the company and its likely needs', hint: 'Hint', fields: [{ key: 'company.industry', label: 'Industry', placeholder: 'Placeholder' }] });
  assert.equal(checklist.label, 'Изучите компанию и её вероятные потребности');
  assert.equal(checklist.fields[0].label, 'Отрасль');
  assert.match(checklist.fields[0].placeholder, /логистика/);
  const techniques = catalogProjectPlanningTechniques([{ id: 'hands_of_five', label: 'Hands of Five', bestFor: 'Consensus and confidence checks', description: 'Description', steps: ['Step'] }]);
  assert.equal(techniques[0].label, '"Пять пальцев"');
  assert.equal(techniques[0].bestFor, 'Проверка консенсуса и уверенности');
  const standup = catalogProjectStandupChecklist([{ id: 'yesterday', label: 'What did I complete yesterday?', placeholder: 'Placeholder' }]);
  assert.equal(standup[0].label, 'Что я завершил вчера?');
  assert.ok(renderBadge(serviceRequestStatusBadge('fulfilled')).includes('Выполнен'));
  setLocale('de', { persist: false });
  assert.equal(catalogSaleSailChecklistItem({ id: 'research_company', label: 'Research the company and its likely needs' }).label, 'Unternehmen und seinen wahrscheinlichen Bedarf recherchieren');
  assert.ok(renderBadge(serviceRequestStatusBadge('fulfilled')).includes('Erfüllt'));
  setLocale('en', { persist: false });
  assert.equal(catalogSaleSailChecklistItem({ id: 'research_company', label: 'Custom fixture label' }).label, 'Custom fixture label');
});

test('link chip component renders safe anchors with shared markup and data attributes', () => {
  const html = renderLinkChip({ href: '#/projects/p1', label: 'Project <One>', icon: 'bi-kanban', className: 'is-active', dataAttrs: { 'data-test-link': '1' } });
  assert.match(html, /^<a /);
  assert.match(html, /class="tt-chip text-decoration-none is-active"/);
  assert.match(html, /href="#\/projects\/p1"/);
  assert.match(html, /data-test-link="1"/);
  assert.match(html, /Project &lt;One&gt;/);
  const content = renderLinkChip({ href: '#/x', contentHtml: '<i class="bi bi-x"></i>Go', title: 'Tip' });
  assert.match(content, /<i class="bi bi-x"><\/i>Go/);
  assert.match(content, /title="Tip"/);
});

test('card head component renders title, subtitle, extras and actions in shared structure', () => {
  const html = renderCardHead({ titleHtml: '<i class="bi bi-box"></i>Card title', subtitleHtml: 'Subtitle <strong>note</strong>', extraHtml: '<span>Extra</span>', actionsHtml: '<button data-action="x">Go</button>', headingId: 'card-title', titleClass: 'mb-0' });
  assert.match(html, /class="tt-card-head"/);
  assert.match(html, /<h2 class="tt-card-title mb-0"[^>]*id="card-title">/);
  assert.match(html, /<i class="bi bi-box"><\/i>Card title/);
  assert.match(html, /Subtitle <strong>note<\/strong>/);
  assert.match(html, /<span>Extra<\/span>/);
  assert.match(html, /class="tt-card-actions"/);
  assert.match(html, /data-action="x"/);
});


test('FormRenderer normalizes uppercase and lowercase/slug fields before validation and submit', () => {
  const host = document.createElement('div');
  document.body.appendChild(host);
  const renderer = new FormRenderer({
    form: {
      id: 'normalize_form',
      fields: [
        { name: 'slug', type: 'text', label: 'Slug', required: true, minLength: 2, maxLength: 32, lowercase: true, slug: true, pattern: '^[a-z0-9][a-z0-9\\-]{0,30}[a-z0-9]$', patternMessage: 'Use letters, numbers or hyphens.' },
        { name: 'key', type: 'text', label: 'Key', required: true, uppercase: true, pattern: '[A-Z][A-Z0-9]{1,9}' },
      ],
    },
    meta: {},
    permissions: [],
    onSubmit: async () => {},
  });
  renderer.mount(host);
  const slugInput = host.querySelector('[name="slug"]');
  slugInput.value = 'Acme Corp';
  slugInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(slugInput.value, 'acme corp', 'typing lowercases slug immediately without interrupting spaces');
  slugInput.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(slugInput.value, 'acme-corp', 'blur/change slugifies the field');
  const keyInput = host.querySelector('[name="key"]');
  keyInput.value = 'ab1';
  keyInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(keyInput.value, 'AB1', 'uppercase keys normalize while typing');
  assert.equal(renderer.validate(), true);
  assert.deepEqual(renderer.getValues(), { slug: 'acme-corp', key: 'AB1' });
  host.remove();
});
