/** Governance-wide audit/evidence ledger, retention KPIs and compliance exception dashboard. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, formatDateTime } from '../core/dom.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderGovernanceSidebar } from '../ui/plugin-sidebar.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';

const SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];
const OUTCOMES = ['info', 'success', 'warning', 'error'];
const SEVERITY_TONES = { critical: 'danger', high: 'danger', medium: 'warning', low: 'info', info: 'secondary' };
const OUTCOME_TONES = { info: 'secondary', success: 'success', warning: 'warning', error: 'danger' };
const STATUS_TONES = {
  verified: 'success', active: 'success', released: 'success', archived_stage1: 'success',
  pending: 'warning', pending_verification: 'warning', provided: 'info', snapshot: 'info',
  prepared: 'info', superseded: 'secondary', retained: 'secondary', scheduled_destruction: 'warning',
  scheduled_review: 'secondary', scheduled_anonymisation: 'info', anonymisation_pending: 'warning',
  pending_destruction: 'warning', blocked: 'danger', pending_approval: 'info', review_pending: 'warning',
  revoked: 'danger', expired: 'dark', anonymised: 'info', tombstone: 'dark',
};

function humanize(value) {
  const text = String(value || '').replace(/[._-]+/g, ' ').trim();
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
}

function translatedOr(key, fallback) {
  const value = t(key);
  return value === key ? fallback : value;
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename || 'download';
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function statusTone(status) {
  return STATUS_TONES[status] || 'secondary';
}

function exceptionItemText(item) {
  if (!item || typeof item !== 'object') return String(item || '');
  const parts = [
    item.reference || item.serviceName || item.label || item.title || item.id || '',
    item.title && item.reference ? item.title : '',
    item.serviceName && item.label && item.label !== item.serviceName ? item.label : '',
    item.status || '',
    item.severity || '',
    item.dueAt || item.dueDate || item.nextDueAt || item.at || '',
    item.ownerName || item.evidenceOwnerName || item.actorName || '',
  ].filter(Boolean);
  return parts.join(' - ');
}

function renderExceptionItem(item) {
  const text = exceptionItemText(item);
  const link = item && typeof item === 'object' ? String(item.link || '') : '';
  return link
    ? `<li><a href="${escapeHtml(link)}">${escapeHtml(text)}</a></li>`
    : `<li>${escapeHtml(text)}</li>`;
}

export async function renderGovernanceAuditPage(navCtx) {
  const shell = renderShell({
    path: '/governance/audit',
    title: t('pages.governanceAudit.title'),
    subtitle: t('pages.governanceAudit.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governanceAudit.loading'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'audit');
  let filters = {};
  let data;

  const load = async () => {
    data = await dataSource.getGovernanceAuditLedger(filters);
    if (navCtx.isCurrent()) render();
  };

  const render = () => {
    const canExport = canOperation('governance_audit_ledger', 'export', data, { capabilityFallback: ['core:governance.view', 'core:governance.manage', 'core:governance.risk.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit'] });
    const kpis = data.kpis || {};
    const sources = Array.isArray(data.sources) ? data.sources : [];
    const evidenceSources = Array.isArray(data.evidenceSources) ? data.evidenceSources : [];
    const events = Array.isArray(data.events) ? data.events : [];
    const evidence = Array.isArray(data.evidence) ? data.evidence : [];
    const exceptions = Array.isArray(data.exceptions) ? data.exceptions : [];
    const exceptionCounts = data.exceptionCounts || {};
    const counts = data.counts || {};
    const categories = [...new Set(sources.map((source) => source.category).filter(Boolean))].sort();
    const evidenceStatuses = Object.keys(counts.evidenceByStatus || {}).sort();
    const activeFilters = data.filters || {};

    shell.setHeader({
      actionsHtml: canExport ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-governance-audit-action="export-events-csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.exportEventsCsv'))}</button> <button type="button" class="btn btn-outline-secondary btn-sm" data-governance-audit-action="export-evidence-csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.exportEvidenceCsv'))}</button> <button type="button" class="btn btn-primary btn-sm" data-governance-audit-action="export-bundle"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.exportBundle'))}</button>` : '',
    });

    const sourceOptions = sources.map((source) => `<option value="${escapeHtml(source.id)}"${activeFilters.source === source.id ? ' selected' : ''}>${escapeHtml(translatedOr(`pages.governanceAudit.source.${source.id}`, source.label || source.id))} (${escapeHtml(String(source.eventCount || 0))})</option>`).join('');
    const categoryOptions = categories.map((category) => `<option value="${escapeHtml(category)}"${activeFilters.category === category ? ' selected' : ''}>${escapeHtml(translatedOr(`pages.governanceAudit.category.${category}`, humanize(category)))}</option>`).join('');
    const outcomeOptions = OUTCOMES.map((outcome) => `<option value="${escapeHtml(outcome)}"${activeFilters.outcome === outcome ? ' selected' : ''}>${escapeHtml(translatedOr(`pages.governanceAudit.outcome.${outcome}`, humanize(outcome)))}</option>`).join('');
    const evidenceSourceOptions = evidenceSources.map((source) => `<option value="${escapeHtml(source.id)}"${activeFilters.evidenceSource === source.id ? ' selected' : ''}>${escapeHtml(translatedOr(`pages.governanceAudit.evidenceSource.${source.id}`, source.label || source.id))} (${escapeHtml(String(source.evidenceCount || 0))})</option>`).join('');
    const evidenceStatusOptions = evidenceStatuses.map((status) => `<option value="${escapeHtml(status)}"${activeFilters.evidenceStatus === status ? ' selected' : ''}>${escapeHtml(translatedOr(`pages.governanceAudit.evidenceStatus.${status}`, humanize(status)))}</option>`).join('');

    const filtersHtml = `<section class="tt-card mb-3" aria-labelledby="governance-audit-filters-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-funnel" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.filtersTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceAudit.filtersSubtitle')), headingId: 'governance-audit-filters-title' })}
      <div class="tt-card-body">
        <form data-governance-audit-filters class="row g-2 align-items-end">
          <div class="col-md-4"><label class="form-label small mb-1" for="gov-audit-q">${escapeHtml(t('pages.governanceAudit.filterSearch'))}</label><input class="form-control form-control-sm" id="gov-audit-q" name="q" maxlength="200" value="${escapeHtml(activeFilters.q || '')}" placeholder="${escapeHtml(t('pages.governanceAudit.filterSearchPlaceholder'))}"></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-source">${escapeHtml(t('pages.governanceAudit.filterSource'))}</label><select class="form-select form-select-sm" id="gov-audit-source" name="source"><option value="">${escapeHtml(t('pages.governanceAudit.allSources'))}</option>${sourceOptions}</select></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-category">${escapeHtml(t('pages.governanceAudit.filterCategory'))}</label><select class="form-select form-select-sm" id="gov-audit-category" name="category"><option value="">${escapeHtml(t('pages.governanceAudit.allCategories'))}</option>${categoryOptions}</select></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-outcome">${escapeHtml(t('pages.governanceAudit.filterOutcome'))}</label><select class="form-select form-select-sm" id="gov-audit-outcome" name="outcome"><option value="">${escapeHtml(t('pages.governanceAudit.allOutcomes'))}</option>${outcomeOptions}</select></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-actor">${escapeHtml(t('pages.governanceAudit.filterActor'))}</label><input class="form-control form-control-sm" id="gov-audit-actor" name="actor" maxlength="120" value="${escapeHtml(activeFilters.actor || '')}"></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-from">${escapeHtml(t('pages.governanceAudit.filterFrom'))}</label><input class="form-control form-control-sm" id="gov-audit-from" type="date" name="from" value="${escapeHtml(String(activeFilters.from || '').slice(0, 10))}"></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-to">${escapeHtml(t('pages.governanceAudit.filterTo'))}</label><input class="form-control form-control-sm" id="gov-audit-to" type="date" name="to" value="${escapeHtml(String(activeFilters.to || '').slice(0, 10))}"></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-evidence-source">${escapeHtml(t('pages.governanceAudit.filterEvidenceSource'))}</label><select class="form-select form-select-sm" id="gov-audit-evidence-source" name="evidenceSource"><option value="">${escapeHtml(t('pages.governanceAudit.allEvidenceSources'))}</option>${evidenceSourceOptions}</select></div>
          <div class="col-md-2"><label class="form-label small mb-1" for="gov-audit-evidence-status">${escapeHtml(t('pages.governanceAudit.filterEvidenceStatus'))}</label><select class="form-select form-select-sm" id="gov-audit-evidence-status" name="evidenceStatus"><option value="">${escapeHtml(t('pages.governanceAudit.allEvidenceStatuses'))}</option>${evidenceStatusOptions}</select></div>
          <div class="col-md-4 d-flex gap-2 justify-content-md-end">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-governance-audit-action="clear-filters">${escapeHtml(t('pages.governanceAudit.clearFilters'))}</button>
            <button type="submit" class="btn btn-sm btn-primary" data-governance-audit-action="apply-filters"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.applyFilters'))}</button>
          </div>
        </form>
      </div>
    </section>`;

    const kpiCards = [
      ['activeRecords', kpis.activeRecords],
      ['policies', `${kpis.policiesEnabled ?? 0}/${kpis.policiesTotal ?? 0} (${kpis.policyCoveragePercent ?? 0}%)`],
      ['stage1Entries', kpis.stage1Entries],
      ['stage2Packages', kpis.stage2Packages],
      ['tombstones', kpis.tombstones],
      ['activeHolds', kpis.activeHolds],
      ['pendingDestruction', kpis.pendingDestruction],
      ['blockedDestruction', kpis.blockedDestruction],
      ['pendingApprovals', kpis.pendingApprovals],
      ['pendingReviews', kpis.pendingReviews],
      ['evidenceTotal', kpis.evidenceTotal],
      ['evidenceVerified', kpis.evidenceVerified],
      ['evidencePending', kpis.evidencePending],
      ['evidenceRevoked', kpis.evidenceRevoked],
    ].map(([key, value]) => `<div class="col-6 col-md-4 col-xl-2" data-governance-kpi="${escapeHtml(key)}">
        <div class="border rounded p-2 h-100">
          <div class="small text-body-secondary">${escapeHtml(t(`pages.governanceAudit.kpi.${key}`))}</div>
          <div class="fs-5 fw-semibold">${escapeHtml(String(value ?? 0))}</div>
        </div>
      </div>`).join('');
    const kpiSection = `<section class="tt-card mb-3" aria-labelledby="governance-audit-kpis-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.kpiTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceAudit.kpiSubtitle', {
        archive: kpis.lastArchiveAt ? formatDateTime(kpis.lastArchiveAt, store.timezone()) : t('pages.governanceAudit.never'),
        policy: kpis.lastPolicyUpdatedAt ? formatDateTime(kpis.lastPolicyUpdatedAt, store.timezone()) : t('pages.governanceAudit.never'),
      })), headingId: 'governance-audit-kpis-title' })}
      <div class="tt-card-body"><div class="row g-2">${kpiCards}</div></div>
    </section>`;

    const exceptionChips = `<div class="d-flex flex-wrap gap-2 mb-2">
      ${renderChip({ contentHtml: `<i class="bi bi-exclamation-diamond" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.exceptionTotal', { count: String(exceptionCounts.total || 0) }))}` })}
      ${SEVERITIES.filter((severity) => Number(exceptionCounts[severity] || 0) > 0).map((severity) => renderChip({ contentHtml: `${escapeHtml(t(`pages.governanceAudit.severity.${severity}`))}: ${escapeHtml(String(exceptionCounts[severity]))}` })).join('')}
    </div>`;
    const exceptionTableRows = exceptions.map((exception) => {
      const severity = String(exception.severity || 'info');
      const items = Array.isArray(exception.items) ? exception.items : [];
      const label = translatedOr(`pages.governanceAudit.exception.${exception.code}`, exception.message || humanize(exception.code));
      return {
        id: String(exception.code || exception.message || ''),
        code: String(exception.code || ''),
        severity,
        category: String(exception.category || ''),
        label,
        count: Number(exception.count || 0),
        message: String(exception.message || ''),
        source: String(exception.source || ''),
        items,
      };
    });
    const exceptionSection = `<section class="tt-card tt-table-card mb-3" aria-labelledby="governance-audit-exceptions-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.exceptionsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceAudit.exceptionsSubtitle')), headingId: 'governance-audit-exceptions-title' })}
      <div class="tt-card-body pb-2">
        ${exceptionChips}
      </div>
      <div class="tt-card-body tt-card-body-flush">
        <table id="governance-exceptions-table" aria-label="${escapeHtml(t('pages.governanceAudit.exceptionsTitle'))}"></table>
      </div>
    </section>`;

    const evidenceTableRows = evidence.map((item, index) => ({
      ...item,
      id: String(item.id || `evidence-${index}`),
      sourceText: translatedOr(`pages.governanceAudit.evidenceSource.${item.source}`, item.sourceLabel || item.source || ''),
      evidenceTypeText: translatedOr(`pages.governanceAudit.evidenceType.${item.evidenceType}`, humanize(item.evidenceType || 'evidence')),
      statusText: translatedOr(`pages.governanceAudit.evidenceStatus.${item.status}`, humanize(item.status || 'unknown')),
    }));
    const evidenceSection = `<section class="tt-card tt-table-card mb-3" aria-labelledby="governance-audit-evidence-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-patch-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.evidenceTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceAudit.evidenceSubtitle', { shown: String(evidence.length), total: String(counts.evidenceFiltered ?? evidence.length) })), headingId: 'governance-audit-evidence-title' })}
      <div class="tt-card-body tt-card-body-flush"><table id="governance-evidence-table" aria-label="${escapeHtml(t('pages.governanceAudit.evidenceTitle'))}"></table></div>
    </section>`;

    const eventTableRows = events.map((event, index) => {
      const outcome = String(event.outcome || 'info');
      return {
        ...event,
        id: String(event.id || `event-${index}`),
        outcome,
        sourceText: translatedOr(`pages.governanceAudit.source.${event.source}`, event.sourceLabel || event.source || ''),
        categoryText: translatedOr(`pages.governanceAudit.category.${event.category || ''}`, humanize(event.category || '')),
        actionText: translatedOr(`pages.governanceAudit.action.${event.action}`, humanize(String(event.action || '').replace(/^[^.]+\./, ''))),
        outcomeText: translatedOr(`pages.governanceAudit.outcome.${outcome}`, humanize(outcome)),
      };
    });
    const eventsSection = `<section class="tt-card tt-table-card" aria-labelledby="governance-audit-events-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.governanceAudit.eventsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceAudit.eventsSubtitle', { shown: String(events.length), total: String(counts.eventsFiltered ?? events.length) })), headingId: 'governance-audit-events-title' })}
      <div class="tt-card-body tt-card-body-flush"><table id="governance-events-table" aria-label="${escapeHtml(t('pages.governanceAudit.eventsTitle'))}"></table></div>
    </section>`;

    shell.contentEl.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.governanceAudit.intro')) })}
      ${filtersHtml}${kpiSection}${exceptionSection}${evidenceSection}${eventsSection}`;

    initDataTable('#governance-exceptions-table', {
      entityLabel: t('pages.governanceAudit.exceptionsTitle'),
      data: exceptionTableRows,
      pagination: exceptionTableRows.length > 10,
      noRecordsText: t('pages.governanceAudit.noExceptions'),
      rowAttributes: (row) => ({ 'data-governance-exception': row.code, 'data-governance-exception-severity': row.severity }),
      columns: [
        { field: 'severity', title: t('pages.governanceAudit.colSeverity'), sortable: true, formatter: (value) => badge(t(`pages.governanceAudit.severity.${value}`), SEVERITY_TONES[value] || 'secondary') },
        { field: 'category', title: t('pages.governanceAudit.colCategory'), sortable: true, formatter: (value) => `<span class="small">${escapeHtml(translatedOr(`pages.governanceAudit.category.${value || ''}`, humanize(value)))}</span>` },
        { field: 'label', title: t('pages.governanceAudit.colException'), sortable: true, formatter: (value, row) => {
          const details = row.items.length
            ? `<details class="mt-1"><summary class="small">${escapeHtml(t('pages.governanceAudit.exceptionItems', { count: String(row.items.length) }))}</summary><ul class="small mb-0 mt-1">${row.items.map(renderExceptionItem).join('')}</ul></details>`
            : '';
          return `<strong>${escapeHtml(row.label)}</strong> ${badge(String(row.count || 0), SEVERITY_TONES[row.severity] || 'secondary')}<div class="small text-body-secondary">${escapeHtml(row.message || '')}</div>${details}`;
        } },
        { field: 'source', title: t('pages.governanceAudit.colSource'), sortable: true, formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
      ],
    });

    initDataTable('#governance-evidence-table', {
      entityLabel: t('pages.governanceAudit.evidenceTitle'),
      data: evidenceTableRows,
      pagination: evidenceTableRows.length > 10,
      noRecordsText: t('pages.governanceAudit.noEvidence'),
      rowAttributes: (row) => ({ 'data-governance-evidence-item': row.id || '', 'data-governance-evidence-source': row.source || '' }),
      columns: [
        { field: 'at', title: t('pages.governanceAudit.colWhen'), sortable: true, formatter: (value) => `<span class="small text-nowrap">${escapeHtml(value ? formatDateTime(value, store.timezone()) : '-')}</span>` },
        { field: 'sourceText', title: t('pages.governanceAudit.colEvidenceSource'), sortable: true, formatter: (value, row) => `<span class="small"><strong>${escapeHtml(value || '')}</strong><div class="text-body-secondary">${escapeHtml(row.evidenceTypeText || '')}${row.app ? ` - ${escapeHtml(row.app)}` : ''}</div></span>` },
        { field: 'reference', title: t('pages.governanceAudit.colEvidence'), sortable: true, formatter: (value, row) => `<span class="small"><strong>${escapeHtml(row.reference || '')}</strong><div>${escapeHtml(row.title || '')}</div>${row.expiresAt ? `<div class="text-body-secondary">${escapeHtml(t('pages.governanceAudit.expiresAt', { at: formatDateTime(row.expiresAt, store.timezone()) }))}</div>` : ''}</span>` },
        { field: 'targetLabel', title: t('pages.governanceAudit.colTarget'), sortable: true, formatter: (value, row) => `<span class="small">${escapeHtml(row.targetLabel || row.targetId || '')}</span>` },
        { field: 'status', title: t('pages.governanceAudit.colStatus'), sortable: true, formatter: (value, row) => `<span class="small">${badge(row.statusText || translatedOr(`pages.governanceAudit.evidenceStatus.${value}`, humanize(value || 'unknown')), statusTone(value))} ${row.verified ? badge(t('pages.governanceAudit.verified'), 'success', 'bi-patch-check') : badge(t('pages.governanceAudit.unverified'), 'warning', 'bi-question-circle')}</span>` },
        { field: 'manifestId', title: t('pages.governanceAudit.colManifest'), formatter: (value, row) => {
          const hash = row.hash ? `<div class="small tt-mono text-body-secondary" title="${escapeHtml(row.hash)}">${escapeHtml(String(row.hash).slice(0, 16))}...</div>` : '';
          return `<span class="small">${row.manifestId ? `<div class="tt-mono">${escapeHtml(row.manifestId)}</div>` : ''}${hash}</span>`;
        } },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => row.link ? `<a class="btn btn-sm btn-outline-secondary" href="${escapeHtml(row.link)}">${escapeHtml(t('pages.governanceAudit.openLink'))}</a>` : '' },
      ],
    });

    initDataTable('#governance-events-table', {
      entityLabel: t('pages.governanceAudit.eventsTitle'),
      data: eventTableRows,
      pagination: eventTableRows.length > 10,
      noRecordsText: t('pages.governanceAudit.noEvents'),
      rowAttributes: (row) => ({ 'data-governance-event': row.id || '', 'data-governance-event-source': row.source || '', 'data-governance-event-outcome': row.outcome || 'info' }),
      columns: [
        { field: 'at', title: t('pages.governanceAudit.colWhen'), sortable: true, formatter: (value) => `<span class="small text-nowrap">${escapeHtml(value ? formatDateTime(value, store.timezone()) : '-')}</span>` },
        { field: 'sourceText', title: t('pages.governanceAudit.colSource'), sortable: true, formatter: (value, row) => `<span class="small"><strong>${escapeHtml(value || '')}</strong><div class="text-body-secondary">${escapeHtml(row.categoryText || '')}</div></span>` },
        { field: 'actionText', title: t('pages.governanceAudit.colAction'), sortable: true, formatter: (value, row) => `<span class="small">${badge(row.outcomeText || row.outcome || '', OUTCOME_TONES[row.outcome] || 'secondary')} <span class="fw-semibold">${escapeHtml(value || '')}</span></span>` },
        { field: 'actorName', title: t('pages.governanceAudit.colActor'), sortable: true, formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
        { field: 'targetLabel', title: t('pages.governanceAudit.colTarget'), sortable: true, formatter: (value, row) => `<span class="small">${escapeHtml(row.targetLabel || row.targetId || '')}<div class="text-body-secondary tt-mono small">${escapeHtml(row.targetType || '')}</div></span>` },
        { field: 'summary', title: t('pages.governanceAudit.colSummary'), formatter: (value, row) => {
          const detailsJson = row.details && Object.keys(row.details).length ? `<details class="small mt-1"><summary>${escapeHtml(t('pages.governanceAudit.details'))}</summary><pre class="small mb-0 mt-1 text-wrap">${escapeHtml(JSON.stringify(row.details, null, 2))}</pre></details>` : '';
          return `<span class="small">${escapeHtml(row.summary || '')}${detailsJson}</span>`;
        } },
      ],
    });
  };

  const readFilters = () => {
    const form = shell.contentEl.querySelector('[data-governance-audit-filters]');
    if (!form) return {};
    const out = {};
    for (const name of ['q', 'source', 'category', 'outcome', 'actor', 'from', 'to', 'evidenceSource', 'evidenceStatus']) {
      const input = form.elements?.namedItem(name);
      const value = input ? String(input.value || '').trim() : '';
      if (value !== '') out[name] = value;
    }
    return out;
  };

  shell.app.addEventListener('submit', function (event) {
    const form = event.target.closest?.('[data-governance-audit-filters]');
    if (!form) return;
    event.preventDefault();
    filters = readFilters();
    load().catch((error) => toast(error?.message || t('pages.governanceAudit.unableLoad'), { type: 'danger' }));
  });

  shell.app.addEventListener('click', async function (event) {
    const button = event.target.closest?.('[data-governance-audit-action]');
    if (!button || button.disabled) return;
    const action = button.dataset.governanceAuditAction;
    if (action === 'apply-filters') {
      event.preventDefault();
      filters = readFilters();
      try { await load(); } catch (error) { toast(error?.message || t('pages.governanceAudit.unableLoad'), { type: 'danger' }); }
    } else if (action === 'clear-filters') {
      filters = {};
      try { await load(); } catch (error) { toast(error?.message || t('pages.governanceAudit.unableLoad'), { type: 'danger' }); }
    } else if (action === 'export-bundle' || action === 'export-events-csv' || action === 'export-evidence-csv') {
      const params = { ...filters };
      if (action === 'export-events-csv') { params.format = 'csv'; params.entity = 'events'; }
      else if (action === 'export-evidence-csv') { params.format = 'csv'; params.entity = 'evidence'; }
      else { params.format = 'json'; }
      try {
        const result = await dataSource.downloadGovernanceAuditExport(params);
        downloadBlob(result.blob, result.filename || 'governance-audit-export.json');
        toast(t('pages.governanceAudit.exportCompleted'), { type: 'success' });
      } catch (error) {
        toast(error?.message || t('pages.governanceAudit.exportFailed'), { type: 'danger' });
      }
    }
  });

  try {
    await load();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/governance/audit', title: t('pages.governanceAudit.unableLoad') });
  }
}
