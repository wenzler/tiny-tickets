/**
 * Read-only ceremony records (artifacts). Completed ceremony sessions are
 * frozen with a definition snapshot, notes, checklists, votes, decisions,
 * action items and refined work items, and can be printed or exported.
 */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import {
  projectHeaderHtml, emptyBlock, formatDate,
} from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import { renderDecoration } from '../ui/decoration.js';
import { ceremonyKindBadge } from '../ui/decorators/projects.js';
import { ceremonyLabel, ceremonyStepNotesLabel } from '../ui/meta.js';
import { formatShortDateTimeUtc } from '../ui/formatters.js';
import { renderFilterBar, renderChip, renderLinkChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';
import { catalogCeremonyRecord } from '../ui/catalog-labels.js';

function recordDownload(filename, content, type) {
  const blob = new Blob([content], { type });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

function artifactMarkdown(record) {
  const lines = [];
  lines.push(`# ${ceremonyLabel(record.ceremonyId, record.ceremonyId)}`);
  lines.push('');
  lines.push(t('pages.projectCeremonyRecords.mdProject', { value: record.projectId }));
  lines.push(t('pages.projectCeremonyRecords.mdCompleted', { value: record.completedAt || '-' }));
  lines.push(t('pages.projectCeremonyRecords.mdContext', { value: record.sprintName || record.contextId || '-' }));
  lines.push(t('pages.projectCeremonyRecords.mdFacilitator', { value: record.facilitatorName || '-' }));
  lines.push('');
  if (record.summary) {
    lines.push(t('pages.projectCeremonyRecords.mdSummary'));
    lines.push('');
    lines.push(record.summary);
    lines.push('');
  }
  lines.push(t('pages.projectCeremonyRecords.mdSteps'));
  for (const step of record.steps || []) {
    lines.push('');
    lines.push(`### ${step.label || step.id}`);
    if (step.prompt) lines.push(`_${step.prompt}_`);
    if (step.notes) lines.push('', step.notes);
    if (step.vote !== null && step.vote !== undefined && step.vote !== '') lines.push('', t('pages.projectCeremonyRecords.mdVote', { vote: step.vote }));
    if (step.decision) lines.push('', t('pages.projectCeremonyRecords.mdDecision', { decision: step.decision }));
    for (const item of step.checklist || []) {
      lines.push(`- [${item.checked ? 'x' : ' '}] ${item.label}${item.notes ? ` - ${item.notes}` : ''}`);
    }
    if (!step.notes && !step.decision && !(step.checklist || []).length && (step.vote === null || step.vote === undefined || step.vote === '')) {
      lines.push(t('pages.projectCeremonyRecords.mdNoAnswers'));
    }
  }
  const decisions = (record.decisionLog || []).filter((e) => e.type === 'decision');
  if (decisions.length) {
    lines.push('', t('pages.projectCeremonyRecords.mdDecisions'));
    for (const entry of decisions) lines.push(`- ${entry.text}${entry.byName ? ` (${entry.byName})` : ''}`);
  }
  if ((record.actionItems || []).length) {
    lines.push('', t('pages.projectCeremonyRecords.mdActionItems'));
    for (const item of record.actionItems) {
      lines.push(`- [${item.status || 'open'}] ${item.text}${item.ownerName ? t('pages.projectCeremonyRecords.mdOwner', { name: item.ownerName }) : ''}${item.dueDate ? t('pages.projectCeremonyRecords.mdDue', { date: item.dueDate }) : ''}${item.reference ? ` - ${item.reference}` : ''}`);
    }
  }
  return `${lines.join('\n')}\n`;
}

function artifactHtml(record, canExportRecords = true) {
  const refinedById = {};
  for (const item of record.refinedItems || []) {
    if (item.itemId) refinedById[item.itemId] = item;
  }
  const steps = (record.steps || []).map((step) => {
    const checklist = (step.checklist || []).length ? `<ul class="tt-artifact-checklist">${step.checklist.map((item) => `<li><i class="bi ${item.checked ? 'bi-check-square-fill text-success' : 'bi-square text-body-secondary'}" aria-hidden="true"></i><span>${escapeHtml(item.label)}${item.notes ? `<span class="d-block small text-body-secondary">${escapeHtml(item.notes)}</span>` : ''}</span></li>`).join('')}</ul>` : '';
    const vote = step.vote !== null && step.vote !== undefined && step.vote !== '' ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">${escapeHtml(t('pages.projectCeremonyRecords.voteLabel'))}</div><div class="tt-artifact-vote">${escapeHtml(typeof step.vote === 'object' ? JSON.stringify(step.vote) : String(step.vote))}</div></div>` : '';
    const estimates = (step.estimates || []).length ? `<div class="small text-body-secondary mt-2">${t('pages.projectCeremonyRecords.estimates', { items: step.estimates.map((est) => {
      const ref = refinedById[est.itemId];
      return `${escapeHtml(ref?.reference || est.itemId)}${est.storyPoints !== null && est.storyPoints !== undefined ? ` ${escapeHtml(t('pages.projectCeremonyRecords.pointsInParens', { points: est.storyPoints }))}` : ''}`;
    }).join(', ') })}</div>` : '';
    return `<article class="tt-artifact-step${step.hasContent ? '' : ' is-empty'}" data-artifact-step="${escapeHtml(step.id || '')}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
        <h3 class="h6 fw-bold mb-0">${escapeHtml(step.label || step.id || '')}</h3>
        ${renderDecoration(ceremonyKindBadge(step.kind))}
      </div>
      ${step.prompt ? `<p class="small text-body-secondary mb-2">${escapeHtml(step.prompt)}</p>` : ''}
      ${vote}
      ${step.notes ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">${escapeHtml(ceremonyStepNotesLabel(record.ceremonyId, step.id, t('pages.projectCeremonyRecords.notesLabel')))}</div><div class="tt-prose">${escapeHtml(step.notes)}</div></div>` : ''}
      ${step.decision ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">${escapeHtml(t('pages.projectCeremonyRecords.decisionActionLabel'))}</div><div class="tt-prose">${escapeHtml(step.decision)}</div></div>` : ''}
      ${checklist}
      ${estimates}
      ${!step.hasContent ? `<div class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonyRecords.noAnswersStep'))}</div>` : ''}
    </article>`;
  }).join('');

  const decisionLog = (record.decisionLog || []).map((entry) => {
    const isItem = entry.type === 'item_refined' || entry.type === 'action_promoted';
    const title = isItem ? (entry.title || '') : (entry.text || '');
    const meta = entry.type === 'item_refined'
      ? t(entry.storyPoints !== null && entry.storyPoints !== undefined ? 'pages.projectCeremonyRecords.itemRefinedPoints' : 'pages.projectCeremonyRecords.itemRefined', { reference: entry.reference || '', points: entry.storyPoints ?? '' })
      : entry.type === 'action_promoted'
        ? t('pages.projectCeremonyRecords.actionPromoted', { reference: entry.reference || '' })
        : (entry.byName ? t('pages.projectCeremonyRecords.decisionBy', { name: entry.byName }) : t('pages.projectCeremonyRecords.decision'));
    return `<div class="tt-ceremony-decision mb-2"><div class="small text-body-secondary">${escapeHtml(meta)}</div><div>${isItem && entry.itemId ? `<a href="#/work-items/${encodeURIComponent(entry.itemId)}">${escapeHtml(title)}</a>` : escapeHtml(title)}</div></div>`;
  }).join('');

  const actionItems = (record.actionItems || []).map((item) => `<div class="tt-action-row" data-artifact-action="${escapeHtml(item.id || '')}">
    <div class="min-w-0 flex-grow-1"><div class="fw-semibold">${escapeHtml(item.text || '')}</div>
      <div class="small text-body-secondary">${item.ownerName ? escapeHtml(t('pages.problems.owner', { name: item.ownerName })) : escapeHtml(t('pages.projectCeremonyRecords.noOwner'))}${item.dueDate ? ` - ${escapeHtml(t('pages.projectCeremonyRecords.dueLabel', { date: formatDate(item.dueDate) }))}` : ''}${item.reference ? ` - <a href="#/work-items/${encodeURIComponent(item.workItemId || '')}">${escapeHtml(item.reference)}</a>` : ''}</div>
    </div>
    ${item.workItemId ? badge(t('pages.projectCeremonyRecords.workItemCreated'), 'success', 'bi-check2-circle') : badge(String(item.status || 'open'), 'secondary', 'bi-hourglass')}
  </div>`).join('');

  return `<section class="tt-card mb-4" data-artifact-record="${escapeHtml(record.id || '')}">
      ${renderCardHead({
        titleHtml: `<i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(ceremonyLabel(record.ceremonyId, record.ceremonyId || t('pages.projectCeremonyRecords.ceremonyRecordFallback')))}`,
        subtitleHtml: escapeHtml(record.ceremonyDescription ? record.ceremonyDescription : t('pages.projectCeremonyRecords.readOnlyRecordSubtitle')),
        extraHtml: `<div class="d-flex flex-wrap align-items-center gap-2 mb-1">${badge(t('pages.projectCeremonyRecords.recordedArtifact'), 'success', 'bi-lock')}</div>
          <div class="tt-record-meta">
            ${record.sprintName || record.contextId ? `<span><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(record.sprintName || record.contextId)}</span>` : ''}
            <span><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.completedAt', { date: formatShortDateTimeUtc(record.completedAt) }))}</span>
            <span><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(record.facilitatorName || t('pages.projectCeremonyRecords.facilitatorNotRecorded'))}</span>
          </div>`,
        actionsHtml: canExportRecords ? `<div class="d-flex flex-wrap gap-2 tt-record-actions">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="print-record"><i class="bi bi-printer me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.print'))}</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="export-record-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>JSON</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="export-record-md"><i class="bi bi-filetype-md me-1" aria-hidden="true"></i>Markdown</button>
        </div>` : '',
      })}
      <div class="tt-card-body">
        <div class="tt-ceremony-summary mb-3">
          <div class="small text-body-secondary text-uppercase mb-1">${escapeHtml(t('pages.projectCeremonyRecords.summaryDocumentation'))}</div>
          <div class="tt-prose">${record.summary ? escapeHtml(record.summary) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectCeremonyRecords.noSummary'))}</span>`}</div>
        </div>
        ${steps || emptyBlock('bi-journal-text', t('pages.projectCeremonyRecords.noStepsTitle'), t('pages.projectCeremonyRecords.noStepsMessage'))}
      </div>
    </section>
    <div class="row g-4">
      <div class="col-lg-6">
        <section class="tt-card h-100" data-artifact-actions>
          ${renderCardHead({ titleHtml: `<i class="bi bi-check2-square" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.actionItemsTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String((record.actionItems || []).length))}` })}`, subtitleHtml: escapeHtml(t('pages.projectCeremonyRecords.actionItemsSubtitle')) })}
          <div class="tt-card-body">${actionItems || `<span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonyRecords.noActionItems'))}</span>`}</div>
        </section>
      </div>
      <div class="col-lg-6">
        <section class="tt-card h-100" data-artifact-decisions>
          ${renderCardHead({ titleHtml: `<i class="bi bi-signpost-split" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.decisionsRefinedTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String((record.decisionLog || []).length))}` })}`, subtitleHtml: escapeHtml(t('pages.projectCeremonyRecords.decisionsRefinedSubtitle')) })}
          <div class="tt-card-body">${decisionLog || `<span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonyRecords.noDecisionsRefined'))}</span>`}</div>
        </section>
      </div>
    </div>`;
}

export async function renderProjectCeremonyRecordsPage(navCtx) {
  const id = navCtx.params.id;
  const query = navCtx.query || {};
  const params = {};
  if (query.sprintId) params.sprintId = query.sprintId;
  if (query.ceremonyId) params.ceremonyId = query.ceremonyId;
  if (query.date) params.date = query.date;
  let data;
  try {
    data = await dataSource.getCeremonyRecords(id, params);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectCeremonyRecords.unableLoad'), notFoundLabel: t('pages.projectCeremonyRecords.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectCeremonyRecords.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const records = data.records || [];
  const selectedRecordRaw = records.find((record) => record.id === query.recordId) || records[0] || null;
  const selectedRecord = selectedRecordRaw ? catalogCeremonyRecord(selectedRecordRaw) : null;
  const filterSprintId = query.sprintId || '';
  const selectedSprint = (data.sprints || []).find((sprint) => sprint.id === filterSprintId)
    || (selectedRecord?.sprintId ? { id: selectedRecord.sprintId, name: selectedRecord.sprintName || '' } : null);
  const exportSource = selectedRecord?.access ? selectedRecord : (data.access ? data : null);
  const canExportRecords = selectedRecord
    ? canOperation('ceremony_record', 'export', exportSource, { capabilityFallback: ['app:scope_crepe:projects.view'] })
    : false;

  const shell = renderShell({
    path: `/projects/${encodeURIComponent(project.id)}/ceremonies/records`,
    title: t('pages.projectCeremonyRecords.titleWithProject', { project: project.name }),
    subtitle: t('pages.projectCeremonyRecords.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies${filterSprintId ? `?sprintId=${encodeURIComponent(filterSprintId)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.openCeremonyPanel'))}</a>`,
    contentHtml: '',
  });
  renderProjectSidebar(shell, project, 'records', {
    sprint: selectedSprint,
    recordCount: typeof data.total === 'number' ? data.total : records.length,
  });

  const listHtml = records.length ? `<div class="tt-record-list">${records.map((record) => {
    const active = selectedRecord && record.id === selectedRecord.id;
    const linkParams = new URLSearchParams();
    linkParams.set('recordId', record.id);
    if (filterSprintId) linkParams.set('sprintId', filterSprintId);
    return `<a class="tt-record-item${active ? ' active' : ''}" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records?${linkParams.toString()}" data-record-id="${escapeHtml(record.id || '')}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1"><strong>${escapeHtml(ceremonyLabel(record.ceremonyId, record.ceremonyId || t('pages.projectCeremonyRecords.ceremonyFallback')))}</strong>${badge(t('pages.projectCeremonyRecords.recorded'), 'success', 'bi-archive')}</div>
      <div class="small text-body-secondary mb-1">${escapeHtml(formatShortDateTimeUtc(record.completedAt))}${record.sprintName ? ` - ${escapeHtml(record.sprintName)}` : ''}</div>
      <div class="tt-record-meta"><span><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.actionCount', { count: (record.actionItems || []).length }))}</span><span><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.logItemCount', { count: (record.decisionLog || []).length }))}</span></div>
      ${record.summary ? `<div class="small mt-1 text-truncate">${escapeHtml(record.summary)}</div>` : ''}
    </a>`;
  }).join('')}</div>` : emptyBlock('bi-archive', t('pages.projectCeremonyRecords.noRecordsTitle'), t('pages.projectCeremonyRecords.noRecordsMessage'));

  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'ceremonies')}
    ${renderFilterBar({ ariaLabel: t('pages.projectCeremonyRecords.filtersAria'), filtersHtml: `      <div class="tt-filter">
        <label for="records-sprint">${escapeHtml(t('pages.projectCeremonyRecords.sprintLabel'))}</label>
        <select class="form-select" id="records-sprint" data-records-sprint>
          <option value="">${escapeHtml(t('pages.projectCeremonyRecords.allSprintsOption'))}</option>
          ${(data.sprints || []).map((s) => `<option value="${escapeHtml(s.id)}"${s.id === filterSprintId ? ' selected' : ''}>${escapeHtml(s.name)} - ${escapeHtml(s.status)}</option>`).join('')}
        </select>
      </div>
      <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('pages.projectCeremonyRecords.artifactsLabel'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${badge(t(records.length === 1 ? 'pages.projectCeremonyRecords.recordCountOne' : 'pages.projectCeremonyRecords.recordCountMany', { count: records.length }), 'primary', 'bi-archive')}
        ${filterSprintId ? `${renderLinkChip({ href: `#/projects/${encodeURIComponent(project.id)}/ceremonies/records`, contentHtml: `<i class="bi bi-x-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.clearSprintFilter'))}` })}` : ''}
      </div></div>
    ` })}
    ${records.length ? `<div class="tt-record-layout">
      <aside aria-label="${escapeHtml(t('pages.projectCeremonyRecords.recordListAria'))}"><section class="tt-card">${renderCardHead({ titleHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonyRecords.recordsTitle'))} ${renderChip({ label: String(records.length) })}`, subtitleHtml: escapeHtml(t('pages.projectCeremonyRecords.recordsSubtitle')) })}<div class="tt-card-body">${listHtml}</div></section></aside>
      <div class="tt-record-detail">${selectedRecord ? artifactHtml(selectedRecord, canExportRecords) : emptyBlock('bi-archive', t('pages.projectCeremonyRecords.selectRecordTitle'), t('pages.projectCeremonyRecords.selectRecordMessage'))}</div>
    </div>` : `<div class="tt-card"><div class="tt-card-body">${listHtml}</div></div>`}`;

  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.id !== 'records-sprint') return;
    const sprintId = event.target.value;
    window.location.hash = `#/projects/${encodeURIComponent(project.id)}/ceremonies/records${sprintId ? `?sprintId=${encodeURIComponent(sprintId)}` : ''}`;
    window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
  });

  shell.contentEl.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !selectedRecord) return;
    if (button.dataset.action === 'print-record') {
      window.print();
      return;
    }
    if (button.dataset.action === 'export-record-json') {
      recordDownload(`ceremony-${selectedRecord.ceremonyId}-${String(selectedRecord.completedAt || '').slice(0, 10) || 'record'}.json`, JSON.stringify(selectedRecord, null, 2), 'application/json');
      toast(t('pages.projectCeremonyRecords.exportedJson'), { type: 'success' });
      return;
    }
    if (button.dataset.action === 'export-record-md') {
      recordDownload(`ceremony-${selectedRecord.ceremonyId}-${String(selectedRecord.completedAt || '').slice(0, 10) || 'record'}.md`, artifactMarkdown(selectedRecord), 'text/markdown');
      toast(t('pages.projectCeremonyRecords.exportedMarkdown'), { type: 'success' });
    }
  });
}
