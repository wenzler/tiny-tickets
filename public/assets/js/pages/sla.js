/**
 * SLA & calendars workspace: tenant business calendars (working intervals,
 * timezone, holidays and contract/CI/group/default assignments), tenant SLA
 * policy (pause statuses, service-request and change targets, near-breach
 * threshold) and the idempotent escalation alert log.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderEmptyState, renderChip } from '../ui/components.js';

const DAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const PRIORITIES = ['critical', 'high', 'medium', 'low'];
const CHANGE_TYPES = ['emergency', 'normal', 'standard'];

function calendarValues(calendar = null) {
  return {
    name: calendar?.name || '',
    timezone: calendar?.timezone || store.timezone() || 'UTC',
    is24x7: Boolean(calendar?.is24x7),
    isDefault: Boolean(calendar?.isDefault),
    active: calendar ? Boolean(calendar.active) : true,
    intervals: Array.isArray(calendar?.intervals) ? calendar.intervals.map((i) => ({ day: String(i.day), start: i.start, end: i.end })) : [],
    holidays: Array.isArray(calendar?.holidays) ? calendar.holidays.map((h) => (h.label ? `${h.date}, ${h.label}` : h.date)).join('\n') : '',
    supportGroupIds: Array.isArray(calendar?.supportGroupIds) ? [...calendar.supportGroupIds] : [],
    assetIds: Array.isArray(calendar?.assetIds) ? [...calendar.assetIds] : [],
    contractIds: Array.isArray(calendar?.contractIds) ? [...calendar.contractIds] : [],
  };
}

function policyValues(policy = {}) {
  const values = {
    incidentPauseStatuses: Array.isArray(policy.incidentPauseStatuses) ? [...policy.incidentPauseStatuses] : ['on_hold'],
    requestPauseStatuses: Array.isArray(policy.requestPauseStatuses) ? [...policy.requestPauseStatuses] : [],
    changePauseStatuses: Array.isArray(policy.changePauseStatuses) ? [...policy.changePauseStatuses] : [],
    nearBreachPercent: policy.nearBreachPercent ?? 20,
  };
  const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1);
  for (const priority of PRIORITIES) {
    values[`requestResponse${cap(priority)}`] = policy.requestResponseMinutes?.[priority] ?? '';
    values[`requestFulfilment${cap(priority)}`] = policy.requestFulfilmentMinutes?.[priority] ?? '';
  }
  for (const type of CHANGE_TYPES) {
    values[`changeImplementation${cap(type)}`] = policy.changeImplementationMinutes?.[type] ?? '';
  }
  return values;
}

function policyPayload(values) {
  const requestResponseMinutes = {};
  const requestFulfilmentMinutes = {};
  const changeImplementationMinutes = {};
  const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1);
  for (const priority of PRIORITIES) {
    requestResponseMinutes[priority] = Number(values[`requestResponse${cap(priority)}`]);
    requestFulfilmentMinutes[priority] = Number(values[`requestFulfilment${cap(priority)}`]);
  }
  for (const type of CHANGE_TYPES) {
    changeImplementationMinutes[type] = Number(values[`changeImplementation${cap(type)}`]);
  }
  return {
    incidentPauseStatuses: values.incidentPauseStatuses || [],
    requestPauseStatuses: values.requestPauseStatuses || [],
    changePauseStatuses: values.changePauseStatuses || [],
    requestResponseMinutes,
    requestFulfilmentMinutes,
    changeImplementationMinutes,
    nearBreachPercent: Number(values.nearBreachPercent),
  };
}

function calendarIntervalsLabel(calendar) {
  if (calendar.is24x7) return '24/7 continuous coverage';
  const intervals = Array.isArray(calendar.intervals) ? calendar.intervals : [];
  if (!intervals.length) return 'No working intervals';
  const byDay = new Map();
  for (const row of intervals) {
    const key = Number(row.day);
    if (!byDay.has(key)) byDay.set(key, []);
    byDay.get(key).push(`${row.start}–${row.end}`);
  }
  return Array.from(byDay.entries()).sort((a, b) => a[0] - b[0]).map(([day, rows]) => `${DAY_LABELS[day] || day} ${rows.join(', ')}`).join(' · ');
}

function windowSummary(calendar) {
  const holidays = Array.isArray(calendar.holidays) ? calendar.holidays : [];
  const assignmentBits = [
    ...(calendar.supportGroups || []).map((g) => `Group: ${g.label}`),
    ...(calendar.assets || []).map((a) => `CI: ${a.label}`),
    ...(calendar.contracts || []).map((c) => `Contract: ${c.label}`),
  ];
  return `
    <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(calendarIntervalsLabel(calendar))} ${renderChip({ className: "ms-1", contentHtml: `${escapeHtml(calendar.timezone)}` })}</div>
    <div class="small text-body-secondary mt-1"><i class="bi bi-calendar-x me-1" aria-hidden="true"></i>${holidays.length ? `${holidays.length} holiday${holidays.length === 1 ? '' : 's'}: ${holidays.slice(0, 4).map((h) => escapeHtml(h.date)).join(', ')}${holidays.length > 4 ? '…' : ''}` : 'No holiday exceptions'}</div>
    <div class="small text-body-secondary mt-1"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>${assignmentBits.length ? assignmentBits.map(escapeHtml).join(' · ') : 'No explicit assignments'}</div>`;
}

export async function renderSlaPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:data.manage') || store.can('app:tiny_tickets:data.approve');
  const shell = renderShell({
    path: '/sla',
    title: 'SLA & calendars',
    subtitle: 'Business calendars, pause conditions, service-request and change clocks, and idempotent escalation alerts.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/data?tab=sla"><i class="bi bi-table me-1" aria-hidden="true"></i>SLA matrix</a> ${canManage ? '<button type="button" class="btn btn-primary" data-action="new-sla-calendar"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New calendar</button>' : ''}`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading SLA configuration…</div></div>',
  });

  let calendars = [];
  let policy = {};
  let alerts = { items: [], counts: {} };
  let levels = [];

  function renderPage() {
    const defaultCalendar = calendars.find((c) => c.isDefault);
    const activeCalendars = calendars.filter((c) => c.active !== false).length;
    const alertCounts = alerts.counts || {};
    const incidentStatuses = store.list('statuses');
    const changeStatuses = store.list('changeStatuses');
    const requestStatuses = store.list('slaRequestStatuses');
    const statusLabels = new Map([...incidentStatuses, ...changeStatuses, ...requestStatuses].map((s) => [String(s.id), String(s.label || s.id)]));
    const pauseLabels = (list) => (Array.isArray(list) ? list.map((s) => statusLabels.get(String(s)) || String(s)).join(', ') || 'None' : 'None');
    const mapRows = (map, keys, labels = {}) => keys.map((key) => `<tr><td>${escapeHtml(labels[key] || key)}</td><td class="text-end fw-semibold">${escapeHtml(String(map?.[key] ?? '—'))} min</td></tr>`).join('');

    shell.contentEl.innerHTML = `
      <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-primary"><div class="tt-stat-top"><span class="tt-stat-label">Business calendars</span><span class="tt-stat-icon"><i class="bi bi-calendar3" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(calendars.length))}</div><div class="tt-stat-hint">${escapeHtml(String(activeCalendars))} active · default: ${escapeHtml(defaultCalendar?.name || '24/7 fallback')}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-info"><div class="tt-stat-top"><span class="tt-stat-label">Near-breach threshold</span><span class="tt-stat-icon"><i class="bi bi-stopwatch" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(policy.nearBreachPercent ?? 20))}%</div><div class="tt-stat-hint">Of target remaining</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-${(alertCounts.breach || 0) > 0 ? 'danger' : 'success'}"><div class="tt-stat-top"><span class="tt-stat-label">Breach alerts</span><span class="tt-stat-icon"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(alertCounts.breach || 0))}</div><div class="tt-stat-hint">Recorded escalation alerts</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-warning"><div class="tt-stat-top"><span class="tt-stat-label">Near-breach alerts</span><span class="tt-stat-icon"><i class="bi bi-hourglass-split" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(alertCounts.near_breach || 0))}</div><div class="tt-stat-hint">Idempotent per entity/clock</div></div></div>
      </div>

      <section class="tt-card mb-4" aria-labelledby="sla-calendars-title" data-sla-calendars>
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="sla-calendars-title"><i class="bi bi-calendar3" aria-hidden="true"></i>Business calendars</h2>
            <p class="tt-card-subtitle">Resolution precedence: contract → linked CI/service → support group → tenant default → 24/7 fallback. Existing tenants without calendars keep 24/7 behaviour.</p>
          </div>
        </div>
        <div class="tt-card-body pt-1">
          ${calendars.length ? `<div class="tt-list-tight">${calendars.map((calendar) => `
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 border-bottom py-2" data-sla-calendar-id="${escapeHtml(calendar.id)}">
              <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <span class="fw-semibold">${escapeHtml(calendar.name)}</span>
                  ${calendar.isDefault ? badge('Default', 'primary', 'bi-star-fill') : ''}
                  ${calendar.is24x7 ? badge('24/7', 'info', 'bi-infinity') : badge('Business hours', 'secondary', 'bi-clock')}
                  ${calendar.active === false ? badge('Inactive', 'secondary', 'bi-pause-circle') : badge('Active', 'success', 'bi-check-circle')}
                </div>
                ${windowSummary(calendar)}
              </div>
              ${canManage ? `<div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sla-calendar" data-calendar-id="${escapeHtml(calendar.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-sla-calendar" data-calendar-id="${escapeHtml(calendar.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>
              </div>` : ''}
            </div>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: "No business calendars yet. All SLA clocks currently run 24/7. Create a calendar to define working hours, timezone and holidays." })}
        </div>
      </section>

      <section class="tt-card mb-4" aria-labelledby="sla-policy-title" data-sla-policy>
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="sla-policy-title"><i class="bi bi-sliders" aria-hidden="true"></i>Tenant SLA policy</h2>
            <p class="tt-card-subtitle">Effective targets are snapshotted on new records with their calendar and policy source. Incident targets use contract → service/CI matrix → priority defaults.</p>
          </div>
          ${canManage ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sla-policy"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit policy</button>' : ''}
        </div>
        <div class="tt-card-body pt-1">
          <div class="row g-3">
            <div class="col-lg-6">
              <div class="small fw-semibold text-body-secondary mb-2">Pause conditions</div>
              <dl class="tt-info-list mb-0">
                <div class="tt-info-row"><dt>Incident pause statuses</dt><dd>${escapeHtml(pauseLabels(policy.incidentPauseStatuses || ['on_hold']))}</dd></div>
                <div class="tt-info-row"><dt>Service request pause statuses</dt><dd>${escapeHtml(pauseLabels(policy.requestPauseStatuses || []))}</dd></div>
                <div class="tt-info-row"><dt>Change pause statuses</dt><dd>${escapeHtml(pauseLabels(policy.changePauseStatuses || []))}</dd></div>
                <div class="tt-info-row"><dt>Near-breach threshold</dt><dd>${escapeHtml(String(policy.nearBreachPercent ?? 20))}% of target remaining</dd></div>
              </dl>
            </div>
            <div class="col-lg-3">
              <div class="small fw-semibold text-body-secondary mb-2">Service requests (minutes)</div>
              <table class="table table-sm tt-table mb-0"><thead><tr><th>Priority</th><th class="text-end">Target</th></tr></thead><tbody>
                ${PRIORITIES.map((p) => `<tr><td>${escapeHtml(p)}</td><td class="text-end small">resp ${escapeHtml(String(policy.requestResponseMinutes?.[p] ?? '—'))} · fulfil ${escapeHtml(String(policy.requestFulfilmentMinutes?.[p] ?? '—'))}</td></tr>`).join('')}
              </tbody></table>
            </div>
            <div class="col-lg-3">
              <div class="small fw-semibold text-body-secondary mb-2">Change implementation (minutes)</div>
              <table class="table table-sm tt-table mb-0"><thead><tr><th>Change type</th><th class="text-end">Target</th></tr></thead><tbody>
                ${CHANGE_TYPES.map((t) => `<tr><td>${escapeHtml(t)}</td><td class="text-end fw-semibold">${escapeHtml(String(policy.changeImplementationMinutes?.[t] ?? '—'))}</td></tr>`).join('')}
              </tbody></table>
            </div>
          </div>
        </div>
      </section>

      <section class="tt-card mb-4" aria-labelledby="sla-alerts-title" data-sla-alerts>
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="sla-alerts-title"><i class="bi bi-bell" aria-hidden="true"></i>Escalation alert log</h2>
            <p class="tt-card-subtitle">Generated idempotently by <code>php bin/sla-check</code> (or the alert checker) per entity, clock and threshold. Staff escalation pointers are queued through the outbox.</p>
          </div>
          <span class="small text-body-secondary">${escapeHtml(String(alerts.total || alerts.items?.length || 0))} total</span>
        </div>
        <div class="tt-card-body pt-1">
          ${(alerts.items || []).length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="SLA alerts">
            <thead><tr><th>Alert</th><th>Entity</th><th>Clock</th><th>Threshold</th><th>Due</th><th>Basis</th><th>Triggered</th></tr></thead>
            <tbody>${alerts.items.map((alert) => `<tr data-sla-alert-id="${escapeHtml(alert.id)}">
              <td><span class="tt-mono">${escapeHtml(alert.reference)}</span></td>
              <td>${escapeHtml(alert.entityTypeLabel || alert.entityType)}</td>
              <td>${escapeHtml(alert.clockLabel || alert.clock)}</td>
              <td>${badge(alert.thresholdLabel || alert.threshold, alert.threshold === 'breach' ? 'danger' : 'warning', alert.threshold === 'breach' ? 'bi-exclamation-octagon' : 'bi-hourglass-split')}</td>
              <td class="small">${escapeHtml(String(alert.details?.dueAt || '—').slice(0, 16).replace('T', ' '))}</td>
              <td class="small">${escapeHtml(alert.details?.policySource || '—')}${alert.details?.calendarName ? ' · ' + escapeHtml(alert.details.calendarName) : ''}</td>
              <td class="small">${escapeHtml(String(alert.triggeredAt || '').slice(0, 16).replace('T', ' '))}</td>
            </tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: "No escalation alerts recorded yet. Run <code>php bin/sla-check</code> from cron to detect near-breach/breach clocks." })}
        </div>
      </section>

      <section class="tt-card" aria-labelledby="sla-matrix-summary-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="sla-matrix-summary-title"><i class="bi bi-table" aria-hidden="true"></i>CI criticality × environment matrix</h2>
            <p class="tt-card-subtitle">Used for service owner SLO reporting and as the service/CI precedence tier for incident SLA targets. Edit rows in Data management → SLA levels.</p>
          </div>
        </div>
        <div class="tt-card-body pt-1">
          <div class="small text-body-secondary">${escapeHtml(String(levels.length))} SLA level row${levels.length === 1 ? '' : 's'} configured. <a href="#/data?tab=sla">Open SLA levels →</a></div>
        </div>
      </section>`;
  }

  async function load() {
    try {
      const [calendarData, policyData, alertData, levelData] = await Promise.all([
        dataSource.listSlaCalendars(),
        dataSource.getSlaPolicy(),
        dataSource.listSlaAlerts().catch(() => ({ items: [], total: 0, counts: {} })),
        dataSource.listSlaLevels().catch(() => ({ levels: [] })),
      ]);
      calendars = Array.isArray(calendarData.items) ? calendarData.items : [];
      policy = policyData || {};
      alerts = alertData || { items: [], total: 0, counts: {} };
      levels = Array.isArray(levelData.levels) ? levelData.levels : [];
      if (!navCtx.isCurrent()) return;
      renderPage();
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load SLA configuration');
    }
  }

  async function openCalendarEditor(calendar = null) {
    try {
      const saved = await openFormModal({
        title: calendar ? `Edit ${calendar.name}` : 'New SLA business calendar',
        formName: 'sla_calendar',
        size: 'modal-xl',
        values: calendarValues(calendar),
        context: { isCreate: !calendar },
        submitLabel: calendar ? 'Save calendar' : 'Create calendar',
        onSubmit: async (values) => {
          const payload = {
            ...values,
            intervals: (Array.isArray(values.intervals) ? values.intervals : []).map((row) => ({
              day: Number(row.day), start: String(row.start || '').trim(), end: String(row.end || '').trim(),
            })),
          };
          return calendar ? dataSource.updateSlaCalendar(calendar.id, payload) : dataSource.createSlaCalendar(payload);
        },
      });
      if (saved) {
        toast(`SLA calendar “${saved.name}” saved.`, { type: 'success', title: 'Calendar saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the SLA calendar.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function openPolicyEditor() {
    try {
      const saved = await openFormModal({
        title: 'Edit tenant SLA policy',
        formName: 'sla_policy',
        size: 'modal-xl',
        values: policyValues(policy),
        submitLabel: 'Save policy',
        onSubmit: async (values) => dataSource.updateSlaPolicy(policyPayload(values)),
      });
      if (saved) {
        toast('Tenant SLA policy saved.', { type: 'success', title: 'Policy saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the SLA policy.', { type: 'danger', title: 'Save failed' });
    }
  }

  shell.contentEl.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'edit-sla-policy') {
      openPolicyEditor();
      return;
    }
    const calendar = calendars.find((c) => c.id === button.dataset.calendarId);
    if (!calendar) return;
    if (action === 'edit-sla-calendar') {
      openCalendarEditor(calendar);
    } else if (action === 'delete-sla-calendar') {
      const ok = await confirmDialog({
        title: `Delete “${calendar.name}”?`,
        message: 'Existing SLA due dates are snapshotted and stay unchanged. New clocks will fall back to the next matching calendar or 24/7.',
        confirmLabel: 'Delete calendar',
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteSlaCalendar(calendar.id);
        toast(`SLA calendar “${calendar.name}” deleted.`, { type: 'success', title: 'Calendar deleted' });
        await load();
      } catch (error) {
        toast(error.message || 'Unable to delete the calendar.', { type: 'danger', title: 'Delete failed' });
      }
    }
  });

  shell.actionsEl?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="new-sla-calendar"]');
    if (button) openCalendarEditor(null);
  });

  await load();
}
