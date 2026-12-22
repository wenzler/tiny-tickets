/**
 * Presentational fragments shared by the Scope Crepe delivery pages: project
 * headers, work-item rows, badges, progress bars and small formatting helpers.
 * All fragments escape untrusted values and return plain HTML strings.
 */
import { escapeHtml, badge } from '../core/dom.js';
import { renderDecoration } from './decoration.js';
import { formatHours as formatHoursValue, formatMoney as formatMoneyValue, formatShortDate } from './formatters.js';
import { renderEmptyState } from './components.js';
import { t } from '../i18n/messages.js';
import {
  projectStatusBadge as projectStatusDescriptor,
  projectTypeBadge as projectTypeDescriptor,
  workItemStatusBadge as workItemStatusDescriptor,
  workItemTypeBadge as workItemTypeDescriptor,
  workItemPriorityBadge as workItemPriorityDescriptor,
} from './decorators/projects.js';
import { metaLabel } from './meta.js';

export function formatDate(value) {
  return escapeHtml(formatShortDate(value));
}

export function formatMoney(amount, currency = 'EUR') {
  return formatMoneyValue(amount ?? 0, currency, { precision: 0 });
}

export function formatHours(hours) {
  return formatHoursValue(hours);
}

export function progressBarHtml(percent, color = 'primary', label = '') {
  const pct = Math.max(0, Math.min(100, Number(percent) || 0));
  return `<div class="tt-progress" role="progressbar" aria-label="${escapeHtml(label || t('ui.projectWidgets.progress'))}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}">
    <div class="progress-bar bg-${escapeHtml(color)}" style="width:${pct}%"></div>
  </div>`;
}

export function projectStatusBadge(project) {
  return renderDecoration(projectStatusDescriptor(project));
}

export function projectTypeBadge(project) {
  return renderDecoration(projectTypeDescriptor(project));
}

export function workItemStatusBadge(item) {
  return renderDecoration(workItemStatusDescriptor(item));
}

export function workItemTypeBadge(item) {
  return renderDecoration(workItemTypeDescriptor(item));
}

export function workItemPriorityBadge(item) {
  return renderDecoration(workItemPriorityDescriptor(item));
}

export function workItemRowHtml(item, { showProject = false, actionsHtml = '', compact = false } = {}) {
  const meta = [];
  if (showProject && item.projectKey) meta.push(`<a class="tt-chip" href="#/projects/${encodeURIComponent(item.projectId)}">${escapeHtml(item.projectKey)}</a>`);
  if (item.assigneeName) meta.push(`<span class="tt-chip"><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(item.assigneeName)}</span>`);
  if (item.storyPoints !== null && item.storyPoints !== undefined) meta.push(`<span class="tt-chip"><i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(t('ui.projectWidgets.storyPoints', { points: String(item.storyPoints) }))}</span>`);
  if (item.estimateHours !== null && item.estimateHours !== undefined) meta.push(`<span class="tt-chip"><i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(formatHours(item.estimateHours))}</span>`);
  if (item.sprintName) meta.push(`<span class="tt-chip"><i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(item.sprintName)}</span>`);
  if (item.phase) meta.push(`<span class="tt-chip"><i class="bi bi-water" aria-hidden="true"></i>${escapeHtml(metaLabel('waterfallPhases', item.phase, item.phase))}</span>`);
  if (item.dueDate) meta.push(`<span class="tt-chip"><i class="bi bi-calendar-event" aria-hidden="true"></i>${escapeHtml(t('ui.projectWidgets.dueDate', { date: formatDate(item.dueDate) }))}</span>`);
  const subtitle = showProject && item.projectName ? `<span class="tt-change-card-desc">${escapeHtml(item.projectName)}</span>` : '';
  return `<div class="tt-work-item-row${compact ? ' tt-work-item-row-compact' : ''}" data-work-item-id="${escapeHtml(item.id)}">
    <div class="tt-work-item-main">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.reference || '')}</a>
        ${workItemTypeBadge(item)}
        ${workItemStatusBadge(item)}
        ${workItemPriorityBadge(item)}
      </div>
      <a class="tt-change-card-title d-block" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.title || '')}</a>
      ${subtitle}
      ${meta.length ? `<div class="tt-work-item-meta">${meta.join('')}</div>` : ''}
    </div>
    ${actionsHtml ? `<div class="tt-work-item-actions">${actionsHtml}</div>` : ''}
  </div>`;
}

/**
 * Project-local secondary navigation tree. It sits inside the project workspace
 * rather than cluttering the main Tiny Tickets sidebar: Project views, then a
 * Sprint branch when a sprint context is active, and methodology ceremonies.
 */
export function projectTreeHtml(project, active = 'overview', options = {}) {
  const id = encodeURIComponent(project.id);
  const base = `#/projects/${id}`;
  const sprint = options.sprint || null;
  const caps = project.capabilities || {};
  const supportsSprints = Boolean(caps.sprints) || project.type === 'scrum';
  const ceremonyLinks = [];
  const addCeremony = (ceremonyId, label, iconName, hrefOverride = '') => {
    const suffix = sprint?.id && ceremonyId !== 'standup' ? `&sprintId=${encodeURIComponent(sprint.id)}` : '';
    const href = hrefOverride || `${base}/ceremonies?ceremonyId=${encodeURIComponent(ceremonyId)}${suffix}`;
    const isActive = active === ceremonyId || (active === 'ceremonies' && (options.ceremonyId || '') === ceremonyId);
    ceremonyLinks.push({ active: isActive, href, label, iconName });
  };
  if (supportsSprints) {
    addCeremony('sprint_planning', t('ui.projectWidgets.ceremonyPlanning'), 'bi-calendar2-range');
    addCeremony('standup', t('ui.projectWidgets.ceremonyStandup'), 'bi-people', `${base}/standup`);
    addCeremony('sprint_review', t('ui.projectWidgets.ceremonyReview'), 'bi-clipboard-check');
    addCeremony('retrospective', t('ui.projectWidgets.ceremonyRetrospective'), 'bi-arrow-repeat');
  } else if (project.type === 'kanban') {
    addCeremony('standup', t('ui.projectWidgets.ceremonyStandup'), 'bi-people', `${base}/standup`);
    addCeremony('flow_review', t('ui.projectWidgets.ceremonyFlowReview'), 'bi-graph-up-arrow');
    addCeremony('retrospective', t('ui.projectWidgets.ceremonyRetrospective'), 'bi-arrow-repeat');
  } else {
    addCeremony('standup', t('ui.projectWidgets.ceremonyStandup'), 'bi-people', `${base}/standup`);
    addCeremony('phase_gate', t('ui.projectWidgets.ceremonyPhaseGate'), 'bi-shield-check');
    addCeremony('lessons_learned', t('ui.projectWidgets.ceremonyLessonsLearned'), 'bi-journal-text');
  }
  if (active === 'standup' && !ceremonyLinks.some((l) => l.href === `${base}/standup`)) {
    ceremonyLinks.unshift({ active: true, href: `${base}/standup`, label: t('ui.projectWidgets.ceremonyStandup'), iconName: 'bi-people' });
  }
  for (const link of ceremonyLinks) {
    if (link.href === `${base}/standup`) link.active = active === 'standup';
  }
  const projectLinks = [
    { key: 'overview', href: base, label: t('shell.overview'), iconName: 'bi-speedometer2' },
    { key: 'roadmap', href: `#/roadmap?projectId=${id}`, label: t('ui.projectWidgets.roadmap'), iconName: 'bi-signpost-split' },
    { key: 'backlog', href: `${base}/backlog`, label: t('ui.projectWidgets.backlogEpics'), iconName: 'bi-list-task' },
  ];
  if (supportsSprints) projectLinks.push({ key: 'planning', href: `${base}/planning`, label: t('ui.projectWidgets.sprints'), iconName: 'bi-calendar2-range' });
  if (project.governanceFramework === 'prince2') projectLinks.push({ key: 'prince2', href: `${base}/prince2`, label: t('ui.projectWidgets.prince2Governance'), iconName: 'bi-shield-check' });

  const linkHtml = (link) => `<a class="tt-tree-link${link.active ? ' active' : ''}" href="${link.href}"${link.active ? ' aria-current="page"' : ''}><i class="bi ${link.iconName}" aria-hidden="true"></i>${escapeHtml(link.label)}</a>`;
  const sprintLinks = [
    { key: 'sprint-items', href: sprint?.id ? `#/sprints/${encodeURIComponent(sprint.id)}/review` : `${base}/backlog`, label: t('ui.projectWidgets.items'), iconName: 'bi-list-check' },
    { key: 'board', href: `${base}/board`, label: t('ui.projectWidgets.board'), iconName: 'bi-kanban' },
  ];
  return `<nav class="tt-project-tree" aria-label="${escapeHtml(t('ui.projectWidgets.projectNavigation'))}">
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2-open" aria-hidden="true"></i>${escapeHtml(t('ui.projectWidgets.project'))}</div>
      <div class="tt-tree-links">${projectLinks.map((l) => linkHtml({ ...l, active: active === l.key })).join('')}</div>
    </div>
    ${sprint ? `<div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(t('ui.projectWidgets.sprint'))}${sprint.name ? ` - ${escapeHtml(sprint.name)}` : ''}</div>
      <div class="tt-tree-links">${sprintLinks.map((l) => linkHtml({ ...l, active: active === l.key })).join('')}</div>
    </div>` : ''}
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-stars" aria-hidden="true"></i>${escapeHtml(t('ui.projectWidgets.ceremonies'))}</div>
      <div class="tt-tree-links">${ceremonyLinks.map(linkHtml).join('')}</div>
    </div>
  </nav>`;
}

export function projectHeaderHtml(project, active = 'overview', options = {}) {
  const archived = Boolean(project.archived);
  return `<div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(project.key || '')}</span></div>
    <div class="tt-pm-project-head">
      <div class="min-w-0">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <h2 class="h4 fw-bold mb-0">${escapeHtml(project.name || '')}</h2>
          ${projectTypeBadge(project)}
          ${projectStatusBadge(project)}
          ${archived ? badge(t('ui.projectWidgets.archivedReadOnly'), 'secondary', 'bi-archive') : ''}
        </div>
        ${project.description ? `<p class="text-body-secondary mb-0">${escapeHtml(project.description)}</p>` : ''}
      </div>
    </div>`;
}

/** Values suitable for prefilling the work_item form from a work item or backlog/epic row. */
export function workItemFormValues(item = {}) {
  return {
    title: item.title || '',
    type: item.type || 'story',
    status: item.status || 'backlog',
    priority: item.priority || 'medium',
    epicId: item.epicId || '',
    parentId: item.parentId || '',
    assigneeId: item.assigneeId || '',
    sprintId: item.sprintId || '',
    storyPoints: item.storyPoints ?? '',
    estimateHours: item.estimateHours ?? '',
    remainingHours: item.remainingHours ?? '',
    startDate: item.startDate || '',
    dueDate: item.dueDate || '',
    phase: item.phase || '',
    labels: Array.isArray(item.labels) ? item.labels.join(', ') : (item.labels || ''),
    dependsOnIds: Array.isArray(item.dependsOnIds) ? [...item.dependsOnIds] : [],
    description: item.description || '',
    acceptanceCriteria: item.acceptanceCriteria || '',
  };
}

export function emptyBlock(iconName, title, message = '') {
  return renderEmptyState({ icon: iconName, title, message, className: 'py-5' });
}
