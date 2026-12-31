/**
 * Month view of changes, change freezes and maintenance windows.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { renderDecoration } from '../../ui/decoration.js';
import { renderEmptyState, renderChip, renderCardHead } from '../../ui/components.js';
import { changeStatusBadge, changeWindowTypeBadge, releaseStatusBadge } from '../../ui/decorators/changes.js';
import { t } from '../../i18n/messages.js';

const DAY_MS = 24 * 60 * 60 * 1000;
const MONTH_KEYS = [
  'pages.changeCalendar.monthJanuary', 'pages.changeCalendar.monthFebruary', 'pages.changeCalendar.monthMarch',
  'pages.changeCalendar.monthApril', 'pages.changeCalendar.monthMay', 'pages.changeCalendar.monthJune',
  'pages.changeCalendar.monthJuly', 'pages.changeCalendar.monthAugust', 'pages.changeCalendar.monthSeptember',
  'pages.changeCalendar.monthOctober', 'pages.changeCalendar.monthNovember', 'pages.changeCalendar.monthDecember',
];
const WEEKDAY_KEYS = [
  'pages.changeCalendar.weekdayMon', 'pages.changeCalendar.weekdayTue', 'pages.changeCalendar.weekdayWed',
  'pages.changeCalendar.weekdayThu', 'pages.changeCalendar.weekdayFri', 'pages.changeCalendar.weekdaySat',
  'pages.changeCalendar.weekdaySun',
];

function isoDay(date) { return date.toISOString().slice(0, 10); }
function addDays(dateStr, n) { return new Date(new Date(dateStr + 'T00:00:00Z').getTime() + n * DAY_MS); }
function monthKey(date) { return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`; }
function parseMonth(value) {
  if (typeof value === 'string' && /^\d{4}-\d{2}$/.test(value)) {
    const [y, m] = value.split('-').map(Number);
    if (m >= 1 && m <= 12) return new Date(Date.UTC(y, m - 1, 1));
  }
  const now = new Date();
  return new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), 1));
}
function overlapsDay(start, end, day) {
  return start.slice(0, 10) <= day && end.slice(0, 10) >= day;
}
function windowValues(window = {}) {
  return {
    name: window.name || '',
    type: window.type || 'freeze',
    start: window.start ? window.start.slice(0, 16) : '',
    end: window.end ? window.end.slice(0, 16) : '',
    assetIds: Array.isArray(window.assetIds) ? window.assetIds : [],
    description: window.description || '',
  };
}

export async function renderChangeCalendarPage(navCtx) {
  const canManage = hasCapability('app:tiny_tickets:changes.manage');
  const anchor = parseMonth(navCtx.query?.month);
  const month = monthKey(anchor);
  const prev = new Date(anchor.getTime()); prev.setUTCMonth(prev.getUTCMonth() - 1);
  const next = new Date(anchor.getTime()); next.setUTCMonth(next.getUTCMonth() + 1);
  const firstWeekday = (anchor.getUTCDay() + 6) % 7; // Monday = 0
  const gridStart = addDays(isoDay(anchor), -firstWeekday);
  const gridEnd = addDays(isoDay(gridStart), 41);

  const shell = renderShell({
    path: '/changes',
    title: t('pages.changeCalendar.title'),
    subtitle: t('pages.changeCalendar.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.changes'))}</a> <a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.releases'))}</a> ${canManage ? `<a class="btn btn-outline-secondary" href="#/change-templates"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.templates'))}</a> <button type="button" class="btn btn-primary" data-action="new-window"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeCalendar.newWindow'))}</button>` : ''}`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.changeCalendar.loading'))}</div></div>`,
  });

  let calendar;
  try {
    calendar = await dataSource.getChangeCalendar(isoDay(gridStart), isoDay(gridEnd));
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.changeCalendar.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const changes = Array.isArray(calendar.changes) ? calendar.changes : [];
  const windows = Array.isArray(calendar.windows) ? calendar.windows : [];
  const releases = Array.isArray(calendar.releases) ? calendar.releases : [];
  const monthStart = isoDay(anchor);
  const monthEnd = isoDay(new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth() + 1, 0)));
  const monthWindows = windows.filter((w) => w.start.slice(0, 10) <= monthEnd && w.end.slice(0, 10) >= monthStart);
  const monthReleases = releases.filter((r) => r.plannedStart.slice(0, 10) <= monthEnd && r.plannedEnd.slice(0, 10) >= monthStart);
  const days = [];
  for (let i = 0; i < 42; i++) {
    const date = addDays(isoDay(gridStart), i);
    const day = isoDay(date);
    const dayChanges = changes.filter((c) => overlapsDay(c.plannedStart, c.plannedEnd, day));
    const dayWindows = windows.filter((w) => overlapsDay(w.start, w.end, day));
    const dayReleases = releases.filter((r) => overlapsDay(r.plannedStart, r.plannedEnd, day));
    const inMonth = date.getUTCMonth() === anchor.getUTCMonth();
    const isToday = day === isoDay(new Date());
    days.push(`
      <div class="tt-cal-day${inMonth ? '' : ' tt-cal-day-outside'}${isToday ? ' tt-cal-day-today' : ''}" data-cal-day="${day}">
        <div class="tt-cal-day-num">${escapeHtml(String(date.getUTCDate()))}</div>
        <div class="tt-cal-day-items">
          ${dayWindows.map((w) => { const typeBadge = changeWindowTypeBadge(w.type); const typeLabel = typeBadge.labelKey ? t(typeBadge.labelKey) : typeBadge.label; return `<span class="tt-cal-event tt-cal-${escapeHtml(w.type)}" title="${escapeHtml(w.name)} (${escapeHtml(typeLabel)})"><i class="bi ${w.type === 'freeze' ? 'bi-snow' : 'bi-tools'}" aria-hidden="true"></i>${escapeHtml(w.name)}</span>`; }).join('')}
          ${dayReleases.map((r) => `<a class="tt-cal-event tt-cal-release" href="#/releases/${encodeURIComponent(r.id)}" data-cal-release="${escapeHtml(r.id)}" title="${escapeHtml(t('pages.changeCalendar.releaseEventTitle', {
            reference: r.reference,
            name: r.name,
            start: r.plannedStart,
            end: r.plannedEnd,
            changes: t(r.changeCount === 1 ? 'pages.changeCalendar.linkedChangeOne' : 'pages.changeCalendar.linkedChangeMany', { count: r.changeCount }),
          }))}"><i class="bi bi-rocket-takeoff" aria-hidden="true"></i>${renderDecoration(releaseStatusBadge(r))} ${escapeHtml(r.reference)} <span class="text-body-secondary">${escapeHtml(t('pages.changeCalendar.shortChanges', { count: r.changeCount || 0 }))}</span>${r.hasFreezeConflict ? ' !' : ''}${r.hasCollisions ? ' !' : ''}</a>`).join('')}
          ${dayChanges.map((c) => `<a class="tt-cal-event tt-cal-change" href="#/changes/${encodeURIComponent(c.id)}" title="${escapeHtml(c.reference + ' - ' + c.title)}">${renderDecoration(changeStatusBadge(c))} ${escapeHtml(c.reference)}${c.hasFreezeConflict ? ' !' : ''}${c.hasCollisions ? ' !' : ''}</a>`).join('')}
        </div>
      </div>`);
  }

  const weekdayHeads = WEEKDAY_KEYS.map((key) => `<div class="tt-cal-weekday">${escapeHtml(t(key))}</div>`).join('');
  shell.contentEl.innerHTML = `
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
      <div class="d-flex align-items-center gap-2">
        <a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/change-calendar?month=${monthKey(prev)}" aria-label="${escapeHtml(t('pages.changeCalendar.prevMonth'))}"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
        <h2 class="h5 fw-bold mb-0" data-calendar-month>${escapeHtml(t(MONTH_KEYS[anchor.getUTCMonth()]))} ${anchor.getUTCFullYear()}</h2>
        <a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/change-calendar?month=${monthKey(next)}" aria-label="${escapeHtml(t('pages.changeCalendar.nextMonth'))}"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        <a class="btn btn-sm btn-outline-secondary" href="#/change-calendar">${escapeHtml(t('pages.changeCalendar.today'))}</a>
      </div>
      <div class="d-flex flex-wrap gap-2 small">
        ${renderChip({ contentHtml: `<i class="bi bi-arrow-left-right" aria-hidden="true"></i>${escapeHtml(t('pages.changes.colChange'))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-snow" aria-hidden="true"></i>${escapeHtml(t('domain.changeWindow.freeze'))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-tools" aria-hidden="true"></i>${escapeHtml(t('domain.changeWindow.maintenance'))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-rocket-takeoff" aria-hidden="true"></i>${escapeHtml(t('pages.releases.colRelease'))}` })}
      </div>
    </div>
    <div class="tt-calendar tt-card mb-4">
      <div class="tt-cal-grid tt-cal-head">${weekdayHeads}</div>
      <div class="tt-cal-grid">${days.join('')}</div>
    </div>
    <section class="tt-card" aria-labelledby="calendar-windows-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-snow" aria-hidden="true"></i>${escapeHtml(t('pages.changeCalendar.windowsTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeCalendar.windowsSubtitle')), headingId: "calendar-windows-title" })}
      <div class="tt-card-body pt-1" data-calendar-windows>
        ${monthWindows.length ? `<div class="tt-list-tight">${monthWindows.map((w) => `
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-window-id="${escapeHtml(w.id)}">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                ${renderDecoration(changeWindowTypeBadge(w.type))}
                <span class="fw-semibold">${escapeHtml(w.name)}</span>
                ${w.active === false ? badge(t('pages.groups.inactive'), 'secondary', 'bi-pause-circle') : ''}
              </div>
              <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(w.start)} -> ${escapeHtml(w.end)} UTC</div>
              <div class="small text-body-secondary">${w.appliesToAll ? escapeHtml(t('pages.changeCalendar.appliesEveryCi')) : escapeHtml(t('pages.changeCalendar.appliesTo', { assets: (w.assets || []).map((a) => `${a.ciNumber} ${a.name}`).join(', ') }))}</div>
              ${w.description ? `<div class="small text-body-secondary mt-1">${escapeHtml(w.description)}</div>` : ''}
            </div>
            ${canManage ? `<div class="d-flex gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-window" data-window-id="${escapeHtml(w.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionEdit'))}</button>
              <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-window" data-window-id="${escapeHtml(w.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.delete'))}</button>
            </div>` : ''}
          </div>`).join('')}</div>` : renderEmptyState({ title: t('pages.changeCalendar.windowsEmpty'), className: 'small' })}
      </div>
    </section>
    <section class="tt-card mt-4" aria-labelledby="calendar-releases-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-rocket-takeoff" aria-hidden="true"></i>${escapeHtml(t('pages.changeCalendar.releasesTitle'))}`, subtitleHtml: escapeHtml(t('pages.changeCalendar.releasesSubtitle')), actionsHtml: `<a class="btn btn-sm btn-outline-secondary" href="#/releases"><i class="bi bi-list-ul me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeCalendar.allReleases'))}</a>`, headingId: "calendar-releases-title" })}
      <div class="tt-card-body pt-1" data-calendar-releases>
        ${monthReleases.length ? `<div class="tt-list-tight">${monthReleases.map((r) => `
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-calendar-release-id="${escapeHtml(r.id)}">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                ${renderDecoration(releaseStatusBadge(r))}
                <a class="fw-semibold" href="#/releases/${encodeURIComponent(r.id)}"><span class="tt-mono">${escapeHtml(r.reference)}</span> - ${escapeHtml(r.name)}</a>
                ${r.version ? `${renderChip({ contentHtml: `v${escapeHtml(r.version)}` })}` : ''}
                ${r.hasFreezeConflict ? badge(t(r.freezeCount === 1 ? 'pages.changes.freezeConflictOne' : 'pages.changes.freezeConflictMany', { count: r.freezeCount }), 'danger', 'bi-snow') : ''}
                ${r.hasCollisions ? badge(t(r.collisionCount === 1 ? 'pages.changes.collisionOne' : 'pages.changes.collisionMany', { count: r.collisionCount }), 'danger', 'bi-exclamation-octagon-fill') : ''}
              </div>
              <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeCalendar.releaseTiming', {
                start: r.plannedStart,
                end: r.plannedEnd,
                changes: t(r.changeCount === 1 ? 'pages.changeCalendar.linkedChangeOne' : 'pages.changeCalendar.linkedChangeMany', { count: r.changeCount }),
              }))}</div>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="#/releases/${encodeURIComponent(r.id)}">${escapeHtml(t('pages.changeCalendar.openRelease'))}</a>
          </div>`).join('')}</div>` : renderEmptyState({ title: t('pages.changeCalendar.releasesEmpty'), className: 'small' })}
      </div>
    </section>`;

  async function openWindowEditor(window = null) {
    try {
      const saved = await openFormModal({
        title: window ? t('pages.routing.editAria', { name: window.name }) : t('pages.changeCalendar.newWindowTitle'),
        formName: 'change_calendar_window',
        size: 'modal-lg',
        values: windowValues(window || {}),
        context: { isCreate: !window },
        submitLabel: window ? t('pages.changeCalendar.saveWindow') : t('pages.changeCalendar.createWindow'),
        onSubmit: async (values) => (window ? dataSource.updateCalendarWindow(window.id, values) : dataSource.createCalendarWindow(values)),
      });
      if (saved) {
        toast(t('pages.changeCalendar.windowSavedToast', { name: saved.name }), { type: 'success', title: t('pages.changeCalendar.windowSavedTitle') });
        await renderChangeCalendarPage(navCtx);
      }
    } catch (error) {
      toast(error.message || t('pages.changeCalendar.saveWindowFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'new-window') {
      openWindowEditor(null);
      return;
    }
    const window = monthWindows.find((w) => w.id === button.dataset.windowId);
    if (!window) return;
    if (action === 'edit-window') {
      openWindowEditor(window);
    } else if (action === 'delete-window') {
      const ok = await confirmDialog({
        title: t('pages.changeCalendar.deleteConfirmTitle', { name: window.name }),
        message: t('pages.changeCalendar.deleteConfirmMessage'),
        confirmLabel: t('pages.changeCalendar.deleteConfirmLabel'),
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteCalendarWindow(window.id);
        toast(t('pages.changeCalendar.windowDeletedToast', { name: window.name }), { type: 'success', title: t('pages.changeCalendar.windowDeletedTitle') });
        await renderChangeCalendarPage(navCtx);
      } catch (error) {
        toast(error.message || t('pages.changeCalendar.deleteWindowFailed'), { type: 'danger', title: t('pages.routing.deleteFailedTitle') });
      }
    }
  });
}
