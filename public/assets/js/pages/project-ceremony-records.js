/**
 * Read-only ceremony records (artifacts). Completed ceremony sessions are
 * frozen with a definition snapshot, notes, checklists, votes, decisions,
 * action items and refined work items, and can be printed or exported.
 */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import {
  projectHeaderHtml, emptyBlock, formatDate,
} from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';

function formatDateTime(value) {
  if (!value) return '—';
  const date = formatDate(value);
  const time = String(value).slice(11, 16);
  return time ? `${date} ${time} UTC` : date;
}

function kindBadge(kind) {
  const map = {
    discussion: ['Discussion', 'info', 'bi-chat-dots'],
    notes: ['Notes', 'secondary', 'bi-journal-text'],
    checklist: ['Checklist', 'primary', 'bi-list-check'],
    vote: ['Vote', 'warning', 'bi-hand-thumbs-up'],
    estimate: ['Refine & estimate', 'success', 'bi-diamond'],
    decision: ['Decision', 'primary', 'bi-signpost-split'],
  };
  const [label, color, icon] = map[kind] || [kind || 'Step', 'secondary', 'bi-circle'];
  return badge(label, color, icon);
}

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
  lines.push(`# ${record.ceremonyLabel || record.ceremonyId}`);
  lines.push('');
  lines.push(`- Project: ${record.projectId}`);
  lines.push(`- Completed: ${record.completedAt || '—'}`);
  lines.push(`- Context: ${record.sprintName || record.contextLabel || record.contextId || '—'}`);
  lines.push(`- Facilitator: ${record.facilitatorName || '—'}`);
  lines.push('');
  if (record.summary) {
    lines.push('## Summary');
    lines.push('');
    lines.push(record.summary);
    lines.push('');
  }
  lines.push('## Steps');
  for (const step of record.steps || []) {
    lines.push('');
    lines.push(`### ${step.label || step.id}`);
    if (step.prompt) lines.push(`_${step.prompt}_`);
    if (step.notes) lines.push('', step.notes);
    if (step.vote !== null && step.vote !== undefined && step.vote !== '') lines.push('', `Vote: ${step.vote}`);
    if (step.decision) lines.push('', `Decision: ${step.decision}`);
    for (const item of step.checklist || []) {
      lines.push(`- [${item.checked ? 'x' : ' '}] ${item.label}${item.notes ? ` — ${item.notes}` : ''}`);
    }
    if (!step.notes && !step.decision && !(step.checklist || []).length && (step.vote === null || step.vote === undefined || step.vote === '')) {
      lines.push('_No answers recorded._');
    }
  }
  const decisions = (record.decisionLog || []).filter((e) => e.type === 'decision');
  if (decisions.length) {
    lines.push('', '## Decisions');
    for (const entry of decisions) lines.push(`- ${entry.text}${entry.byName ? ` (${entry.byName})` : ''}`);
  }
  if ((record.actionItems || []).length) {
    lines.push('', '## Action items');
    for (const item of record.actionItems) {
      lines.push(`- [${item.status || 'open'}] ${item.text}${item.ownerName ? ` — owner: ${item.ownerName}` : ''}${item.dueDate ? ` — due ${item.dueDate}` : ''}${item.reference ? ` — ${item.reference}` : ''}`);
    }
  }
  return `${lines.join('\n')}\n`;
}

function artifactHtml(record) {
  const refinedById = {};
  for (const item of record.refinedItems || []) {
    if (item.itemId) refinedById[item.itemId] = item;
  }
  const steps = (record.steps || []).map((step) => {
    const checklist = (step.checklist || []).length ? `<ul class="tt-artifact-checklist">${step.checklist.map((item) => `<li><i class="bi ${item.checked ? 'bi-check-square-fill text-success' : 'bi-square text-body-secondary'}" aria-hidden="true"></i><span>${escapeHtml(item.label)}${item.notes ? `<span class="d-block small text-body-secondary">${escapeHtml(item.notes)}</span>` : ''}</span></li>`).join('')}</ul>` : '';
    const vote = step.vote !== null && step.vote !== undefined && step.vote !== '' ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">Vote</div><div class="tt-artifact-vote">${escapeHtml(typeof step.vote === 'object' ? JSON.stringify(step.vote) : String(step.vote))}</div></div>` : '';
    const estimates = (step.estimates || []).length ? `<div class="small text-body-secondary mt-2">Estimates: ${step.estimates.map((est) => {
      const ref = refinedById[est.itemId];
      return `${escapeHtml(ref?.reference || est.itemId)}${est.storyPoints !== null && est.storyPoints !== undefined ? ` (${escapeHtml(String(est.storyPoints))} pts)` : ''}`;
    }).join(', ')}</div>` : '';
    return `<article class="tt-artifact-step${step.hasContent ? '' : ' is-empty'}" data-artifact-step="${escapeHtml(step.id || '')}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
        <h3 class="h6 fw-bold mb-0">${escapeHtml(step.label || step.id || '')}</h3>
        ${kindBadge(step.kind)}
      </div>
      ${step.prompt ? `<p class="small text-body-secondary mb-2">${escapeHtml(step.prompt)}</p>` : ''}
      ${vote}
      ${step.notes ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">${escapeHtml(step.notesLabel || 'Notes')}</div><div class="tt-prose">${escapeHtml(step.notes)}</div></div>` : ''}
      ${step.decision ? `<div class="mb-2"><div class="small text-body-secondary text-uppercase">Decision / action</div><div class="tt-prose">${escapeHtml(step.decision)}</div></div>` : ''}
      ${checklist}
      ${estimates}
      ${!step.hasContent ? '<div class="small text-body-secondary">No answers recorded for this step.</div>' : ''}
    </article>`;
  }).join('');

  const decisionLog = (record.decisionLog || []).map((entry) => {
    const isItem = entry.type === 'item_refined' || entry.type === 'action_promoted';
    const title = isItem ? (entry.title || '') : (entry.text || '');
    const meta = entry.type === 'item_refined'
      ? `Item refined · ${entry.reference || ''}${entry.storyPoints !== null && entry.storyPoints !== undefined ? ` · ${escapeHtml(String(entry.storyPoints))} pts` : ''}`
      : entry.type === 'action_promoted'
        ? `Action promoted · ${entry.reference || ''}`
        : `Decision${entry.byName ? ` · ${escapeHtml(entry.byName)}` : ''}`;
    return `<div class="tt-ceremony-decision mb-2"><div class="small text-body-secondary">${escapeHtml(meta)}</div><div>${isItem && entry.itemId ? `<a href="#/work-items/${encodeURIComponent(entry.itemId)}">${escapeHtml(title)}</a>` : escapeHtml(title)}</div></div>`;
  }).join('');

  const actionItems = (record.actionItems || []).map((item) => `<div class="tt-action-row" data-artifact-action="${escapeHtml(item.id || '')}">
    <div class="min-w-0 flex-grow-1"><div class="fw-semibold">${escapeHtml(item.text || '')}</div>
      <div class="small text-body-secondary">${item.ownerName ? `Owner: ${escapeHtml(item.ownerName)}` : 'No owner'}${item.dueDate ? ` · Due ${escapeHtml(formatDate(item.dueDate))}` : ''}${item.reference ? ` · <a href="#/work-items/${encodeURIComponent(item.workItemId || '')}">${escapeHtml(item.reference)}</a>` : ''}</div>
    </div>
    ${item.workItemId ? badge('Work item created', 'success', 'bi-check2-circle') : badge(String(item.status || 'open'), 'secondary', 'bi-hourglass')}
  </div>`).join('');

  return `<section class="tt-card mb-4" data-artifact-record="${escapeHtml(record.id || '')}">
      <div class="tt-card-head">
        <div>
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <h2 class="tt-card-title mb-0"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(record.ceremonyLabel || record.ceremonyId || 'Ceremony record')}</h2>
            ${badge('Recorded artifact', 'success', 'bi-lock')}
          </div>
          <p class="tt-card-subtitle mb-1">${record.ceremonyDescription ? escapeHtml(record.ceremonyDescription) : 'Read-only record of a completed ceremony session.'}</p>
          <div class="tt-record-meta">
            ${record.sprintName || record.contextLabel ? `<span><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(record.sprintName || record.contextLabel)}</span>` : ''}
            <span><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Completed ${escapeHtml(formatDateTime(record.completedAt))}</span>
            <span><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(record.facilitatorName || 'Facilitator not recorded')}</span>
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2 tt-record-actions">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="print-record"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="export-record-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>JSON</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="export-record-md"><i class="bi bi-filetype-md me-1" aria-hidden="true"></i>Markdown</button>
        </div>
      </div>
      <div class="tt-card-body">
        <div class="tt-ceremony-summary mb-3">
          <div class="small text-body-secondary text-uppercase mb-1">Summary &amp; documentation</div>
          <div class="tt-prose">${record.summary ? escapeHtml(record.summary) : '<span class="text-body-secondary">No summary was recorded.</span>'}</div>
        </div>
        ${steps || emptyBlock('bi-journal-text', 'No steps in this record', 'The record was captured without step definitions.')}
      </div>
    </section>
    <div class="row g-4">
      <div class="col-lg-6">
        <section class="tt-card h-100" data-artifact-actions>
          <div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-check2-square" aria-hidden="true"></i>Action items <span class="tt-chip">${escapeHtml(String((record.actionItems || []).length))}</span></h2><p class="tt-card-subtitle">Owned follow-ups captured during the ceremony.</p></div></div>
          <div class="tt-card-body">${actionItems || '<span class="small text-body-secondary">No action items were recorded.</span>'}</div>
        </section>
      </div>
      <div class="col-lg-6">
        <section class="tt-card h-100" data-artifact-decisions>
          <div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-signpost-split" aria-hidden="true"></i>Decisions &amp; refined items <span class="tt-chip">${escapeHtml(String((record.decisionLog || []).length))}</span></h2><p class="tt-card-subtitle">Decision log and work items refined during the ceremony.</p></div></div>
          <div class="tt-card-body">${decisionLog || '<span class="small text-body-secondary">No decisions or refined items were recorded.</span>'}</div>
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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load ceremony records', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const records = data.records || [];
  const selectedRecord = records.find((record) => record.id === query.recordId) || records[0] || null;
  const filterSprintId = query.sprintId || '';
  const selectedSprint = (data.sprints || []).find((sprint) => sprint.id === filterSprintId)
    || (selectedRecord?.sprintId ? { id: selectedRecord.sprintId, name: selectedRecord.sprintName || '' } : null);

  const shell = renderShell({
    path: `/projects/${encodeURIComponent(project.id)}/ceremonies/records`,
    title: `${project.name} · ceremony records`,
    subtitle: 'Read-only artifacts from completed ceremonies: notes, checklists, votes, decisions and action items.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies${filterSprintId ? `?sprintId=${encodeURIComponent(filterSprintId)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>Open ceremony panel</a>`,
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
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1"><strong>${escapeHtml(record.ceremonyLabel || record.ceremonyId || 'Ceremony')}</strong>${badge('Recorded', 'success', 'bi-archive')}</div>
      <div class="small text-body-secondary mb-1">${escapeHtml(formatDateTime(record.completedAt))}${record.sprintName ? ` · ${escapeHtml(record.sprintName)}` : ''}</div>
      <div class="tt-record-meta"><span><i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(String((record.actionItems || []).length))} action(s)</span><span><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>${escapeHtml(String((record.decisionLog || []).length))} log item(s)</span></div>
      ${record.summary ? `<div class="small mt-1 text-truncate">${escapeHtml(record.summary)}</div>` : ''}
    </a>`;
  }).join('')}</div>` : emptyBlock('bi-archive', 'No ceremony records yet', 'Complete a ceremony panel to freeze its notes, decisions and actions into a read-only artifact.');

  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'ceremonies')}
    <div class="tt-filter-bar" role="search" aria-label="Ceremony record filters">
      <div class="tt-filter">
        <label for="records-sprint">Sprint</label>
        <select class="form-select" id="records-sprint" data-records-sprint>
          <option value="">All sprints / dated sessions</option>
          ${(data.sprints || []).map((s) => `<option value="${escapeHtml(s.id)}"${s.id === filterSprintId ? ' selected' : ''}>${escapeHtml(s.name)} · ${escapeHtml(s.status)}</option>`).join('')}
        </select>
      </div>
      <div class="tt-filter tt-filter-grow"><label>Artifacts</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${badge(`${records.length} record${records.length === 1 ? '' : 's'}`, 'primary', 'bi-archive')}
        ${filterSprintId ? `<a class="tt-chip text-decoration-none" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Clear sprint filter</a>` : ''}
      </div></div>
    </div>
    ${records.length ? `<div class="tt-record-layout">
      <aside aria-label="Ceremony record list"><section class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-archive" aria-hidden="true"></i>Records <span class="tt-chip">${escapeHtml(String(records.length))}</span></h2><p class="tt-card-subtitle">Select a record to inspect the read-only artifact.</p></div></div><div class="tt-card-body">${listHtml}</div></section></aside>
      <div class="tt-record-detail">${selectedRecord ? artifactHtml(selectedRecord) : emptyBlock('bi-archive', 'Select a record', 'Choose a ceremony record from the list.')}</div>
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
      toast('Ceremony record exported as JSON.', { type: 'success' });
      return;
    }
    if (button.dataset.action === 'export-record-md') {
      recordDownload(`ceremony-${selectedRecord.ceremonyId}-${String(selectedRecord.completedAt || '').slice(0, 10) || 'record'}.md`, artifactMarkdown(selectedRecord), 'text/markdown');
      toast('Ceremony record exported as Markdown.', { type: 'success' });
    }
  });
}
