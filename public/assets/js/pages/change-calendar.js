/**
 * Month view of changes, change freezes and maintenance windows.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderDecoration } from '../ui/decoration.js';
import { renderEmptyState, renderChip } from '../ui/components.js';
import { changeStatusBadge, changeWindowTypeBadge, releaseStatusBadge } from '../ui/decorators/changes.js';

const DAY_MS = 24 * 60 * 60 * 1000;
const MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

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
  const canManage = store.can('app:tiny_tickets:changes.manage');
  const anchor = parseMonth(navCtx.query?.month);
  const month = monthKey(anchor);
  const prev = new Date(anchor.getTime()); prev.setUTCMonth(prev.getUTCMonth() - 1);
  const next = new Date(anchor.getTime()); next.setUTCMonth(next.getUTCMonth() + 1);
  const firstWeekday = (anchor.getUTCDay() + 6) % 7; // Monday = 0
  const gridStart = addDays(isoDay(anchor), -firstWeekday);
  const gridEnd = addDays(isoDay(gridStart), 41);

  const shell = renderShell({
    path: '/changes',
    title: 'Change calendar',
    subtitle: 'Plan around approved windows, maintenance periods and change freezes. Weeks and times are UTC.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Changes</a> <a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>Releases</a> ${canManage ? '<a class="btn btn-outline-secondary" href="#/change-templates"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Templates</a> <button type="button" class="btn btn-primary" data-action="new-window"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New window</button>' : ''}`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading change calendar…</div></div>',
  });

  let calendar;
  try {
    calendar = await dataSource.getChangeCalendar(isoDay(gridStart), isoDay(gridEnd));
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load the change calendar');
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
          ${dayWindows.map((w) => `<span class="tt-cal-event tt-cal-${escapeHtml(w.type)}" title="${escapeHtml(w.name)} (${escapeHtml(changeWindowTypeBadge(w.type).label)})"><i class="bi ${w.type === 'freeze' ? 'bi-snow' : 'bi-tools'}" aria-hidden="true"></i>${escapeHtml(w.name)}</span>`).join('')}
          ${dayReleases.map((r) => `<a class="tt-cal-event tt-cal-release" href="#/releases/${encodeURIComponent(r.id)}" data-cal-release="${escapeHtml(r.id)}" title="${escapeHtml(`${r.reference} · ${r.name} · ${r.plannedStart} → ${r.plannedEnd} UTC · ${r.changeCount} linked change${r.changeCount === 1 ? '' : 's'}`)}"><i class="bi bi-rocket-takeoff" aria-hidden="true"></i>${renderDecoration(releaseStatusBadge(r))} ${escapeHtml(r.reference)} <span class="text-body-secondary">${escapeHtml(String(r.changeCount || 0))} chg</span>${r.hasFreezeConflict ? ' ⚠' : ''}${r.hasCollisions ? ' ⚠' : ''}</a>`).join('')}
          ${dayChanges.map((c) => `<a class="tt-cal-event tt-cal-change" href="#/changes/${encodeURIComponent(c.id)}" title="${escapeHtml(c.reference + ' · ' + c.title)}">${renderDecoration(changeStatusBadge(c))} ${escapeHtml(c.reference)}${c.hasFreezeConflict ? ' ⚠' : ''}${c.hasCollisions ? ' ⚠' : ''}</a>`).join('')}
        </div>
      </div>`);
  }

  const weekdayHeads = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => `<div class="tt-cal-weekday">${d}</div>`).join('');
  shell.contentEl.innerHTML = `
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
      <div class="d-flex align-items-center gap-2">
        <a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/change-calendar?month=${monthKey(prev)}" aria-label="Previous month"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
        <h2 class="h5 fw-bold mb-0" data-calendar-month>${escapeHtml(MONTH_NAMES[anchor.getUTCMonth()])} ${anchor.getUTCFullYear()}</h2>
        <a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/change-calendar?month=${monthKey(next)}" aria-label="Next month"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
        <a class="btn btn-sm btn-outline-secondary" href="#/change-calendar">Today</a>
      </div>
      <div class="d-flex flex-wrap gap-2 small">
        ${renderChip({ contentHtml: `<i class="bi bi-arrow-left-right" aria-hidden="true"></i>Change` })}
        ${renderChip({ contentHtml: `<i class="bi bi-snow" aria-hidden="true"></i>Freeze` })}
        ${renderChip({ contentHtml: `<i class="bi bi-tools" aria-hidden="true"></i>Maintenance` })}
        ${renderChip({ contentHtml: `<i class="bi bi-rocket-takeoff" aria-hidden="true"></i>Release` })}
      </div>
    </div>
    <div class="tt-calendar tt-card mb-4">
      <div class="tt-cal-grid tt-cal-head">${weekdayHeads}</div>
      <div class="tt-cal-grid">${days.join('')}</div>
    </div>
    <section class="tt-card" aria-labelledby="calendar-windows-title">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title" id="calendar-windows-title"><i class="bi bi-snow" aria-hidden="true"></i>Freezes &amp; maintenance windows this month</h2>
          <p class="tt-card-subtitle">Freeze windows block submission, approval and start of changes whose planned window overlaps them. Empty CI lists apply globally.</p>
        </div>
      </div>
      <div class="tt-card-body pt-1" data-calendar-windows>
        ${monthWindows.length ? `<div class="tt-list-tight">${monthWindows.map((w) => `
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-window-id="${escapeHtml(w.id)}">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                ${renderDecoration(changeWindowTypeBadge(w.type))}
                <span class="fw-semibold">${escapeHtml(w.name)}</span>
                ${w.active === false ? badge('Inactive', 'secondary', 'bi-pause-circle') : ''}
              </div>
              <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(w.start)} → ${escapeHtml(w.end)} UTC</div>
              <div class="small text-body-secondary">${w.appliesToAll ? 'Applies to every CI' : 'Applies to: ' + (w.assets || []).map((a) => escapeHtml(`${a.ciNumber} ${a.name}`)).join(', ')}</div>
              ${w.description ? `<div class="small text-body-secondary mt-1">${escapeHtml(w.description)}</div>` : ''}
            </div>
            ${canManage ? `<div class="d-flex gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-window" data-window-id="${escapeHtml(w.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>
              <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-window" data-window-id="${escapeHtml(w.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>
            </div>` : ''}
          </div>`).join('')}</div>` : renderEmptyState({ title: 'No change freezes or maintenance windows overlap this month.', className: 'small' })}
      </div>
    </section>
    <section class="tt-card mt-4" aria-labelledby="calendar-releases-title">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title" id="calendar-releases-title"><i class="bi bi-rocket-takeoff" aria-hidden="true"></i>Release windows this month</h2>
          <p class="tt-card-subtitle">Planned deployment windows with linked change counts, collision and freeze warnings. Open a release to run go/no-go checks and record outcomes.</p>
        </div>
        <a class="btn btn-sm btn-outline-secondary" href="#/releases"><i class="bi bi-list-ul me-1" aria-hidden="true"></i>All releases</a>
      </div>
      <div class="tt-card-body pt-1" data-calendar-releases>
        ${monthReleases.length ? `<div class="tt-list-tight">${monthReleases.map((r) => `
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-bottom py-2" data-calendar-release-id="${escapeHtml(r.id)}">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                ${renderDecoration(releaseStatusBadge(r))}
                <a class="fw-semibold" href="#/releases/${encodeURIComponent(r.id)}"><span class="tt-mono">${escapeHtml(r.reference)}</span> · ${escapeHtml(r.name)}</a>
                ${r.version ? `${renderChip({ contentHtml: `v${escapeHtml(r.version)}` })}` : ''}
                ${r.hasFreezeConflict ? badge(`${r.freezeCount} freeze conflict${r.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow') : ''}
                ${r.hasCollisions ? badge(`${r.collisionCount} collision${r.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill') : ''}
              </div>
              <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(r.plannedStart)} → ${escapeHtml(r.plannedEnd)} UTC · ${escapeHtml(String(r.changeCount || 0))} linked change${(r.changeCount || 0) === 1 ? '' : 's'}</div>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="#/releases/${encodeURIComponent(r.id)}">Open release</a>
          </div>`).join('')}</div>` : renderEmptyState({ title: 'No release windows overlap this month.', className: 'small' })}
      </div>
    </section>`;

  async function openWindowEditor(window = null) {
    try {
      const saved = await openFormModal({
        title: window ? `Edit ${window.name}` : 'New calendar window',
        formName: 'change_calendar_window',
        size: 'modal-lg',
        values: windowValues(window || {}),
        context: { isCreate: !window },
        submitLabel: window ? 'Save window' : 'Create window',
        onSubmit: async (values) => (window ? dataSource.updateCalendarWindow(window.id, values) : dataSource.createCalendarWindow(values)),
      });
      if (saved) {
        toast(`Calendar window “${saved.name}” saved.`, { type: 'success', title: 'Window saved' });
        await renderChangeCalendarPage(navCtx);
      }
    } catch (error) {
      toast(error.message || 'Unable to save the calendar window.', { type: 'danger', title: 'Save failed' });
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
        title: `Delete “${window.name}”?`,
        message: 'This removes the calendar window from future change planning. Existing changes are not modified.',
        confirmLabel: 'Delete window',
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteCalendarWindow(window.id);
        toast(`Window “${window.name}” deleted.`, { type: 'success', title: 'Window deleted' });
        await renderChangeCalendarPage(navCtx);
      } catch (error) {
        toast(error.message || 'Unable to delete the window.', { type: 'danger', title: 'Delete failed' });
      }
    }
  });
}
