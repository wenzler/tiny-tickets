/**
 * SLA & calendars workspace: tenant business calendars (working intervals,
 * timezone, holidays and contract/CI/group/default assignments), tenant SLA
 * policy (pause statuses, service-request and change targets, near-breach
 * threshold) and the idempotent escalation alert log.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { renderEmptyState, renderChip, renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';

const DAY_LABEL_KEYS = ['pages.sla.daySun', 'pages.sla.dayMon', 'pages.sla.dayTue', 'pages.sla.dayWed', 'pages.sla.dayThu', 'pages.sla.dayFri', 'pages.sla.daySat'];
const PRIORITIES = ['critical', 'high', 'medium', 'low'];
const PRIORITY_LABEL_KEYS = { critical: 'domain.priority.critical', high: 'domain.priority.high', medium: 'domain.priority.medium', low: 'domain.priority.low' };
const CHANGE_TYPES = ['emergency', 'normal', 'standard'];
const CHANGE_TYPE_LABEL_KEYS = { emergency: 'domain.change.type.emergency', normal: 'domain.change.type.normal', standard: 'domain.change.type.standard' };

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
  if (calendar.is24x7) return t('pages.sla.intervals24x7');
  const intervals = Array.isArray(calendar.intervals) ? calendar.intervals : [];
  if (!intervals.length) return t('pages.sla.noIntervals');
  const byDay = new Map();
  for (const row of intervals) {
    const key = Number(row.day);
    if (!byDay.has(key)) byDay.set(key, []);
    byDay.get(key).push(`${row.start}-${row.end}`);
  }
  return Array.from(byDay.entries()).sort((a, b) => a[0] - b[0]).map(([day, rows]) => {
    const dayLabel = DAY_LABEL_KEYS[day] ? t(DAY_LABEL_KEYS[day]) : String(day);
    return `${dayLabel} ${rows.join(', ')}`;
  }).join(' - ');
}

function windowSummary(calendar) {
  const holidays = Array.isArray(calendar.holidays) ? calendar.holidays : [];
  const assignmentBits = [
    ...(calendar.supportGroups || []).map((g) => t('pages.sla.assignmentGroup', { label: g.label })),
    ...(calendar.assets || []).map((a) => t('pages.sla.assignmentCi', { label: a.label })),
    ...(calendar.contracts || []).map((c) => t('pages.sla.assignmentContract', { label: c.label })),
  ];
  const holidayDates = `${holidays.slice(0, 4).map((h) => h.date).join(', ')}${holidays.length > 4 ? '...' : ''}`;
  return `
    <div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(calendarIntervalsLabel(calendar))} ${renderChip({ className: "ms-1", contentHtml: `${escapeHtml(calendar.timezone)}` })}</div>
    <div class="small text-body-secondary mt-1"><i class="bi bi-calendar-x me-1" aria-hidden="true"></i>${holidays.length ? escapeHtml(t(holidays.length === 1 ? 'pages.sla.holidayOne' : 'pages.sla.holidayMany', { count: holidays.length, dates: holidayDates })) : escapeHtml(t('pages.sla.noHolidays'))}</div>
    <div class="small text-body-secondary mt-1"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>${assignmentBits.length ? assignmentBits.map(escapeHtml).join(' - ') : escapeHtml(t('pages.sla.noAssignments'))}</div>`;
}

export async function renderSlaPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:data.manage') || store.can('app:tiny_tickets:data.approve');
  const shell = renderShell({
    path: '/sla',
    title: t('nav.slaCalendars'),
    subtitle: t('pages.sla.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/data?tab=sla"><i class="bi bi-table me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sla.slaMatrix'))}</a> ${canManage ? `<button type="button" class="btn btn-primary" data-action="new-sla-calendar"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sla.newCalendar'))}</button>` : ''}`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.sla.loading'))}</div></div>`,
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
    const statusLabelMap = (items, prefix) => new Map((items || []).map((status) => {
      const id = String(status.id ?? status.value ?? '');
      return [id, t(`${prefix}.${id}`)];
    }));
    const incidentStatusLabels = statusLabelMap(incidentStatuses, 'domain.incident.status');
    const changeStatusLabels = statusLabelMap(changeStatuses, 'domain.change.status');
    const requestStatusLabels = statusLabelMap(requestStatuses, 'domain.serviceRequest.status');
    const pauseLabels = (list, labels) => (Array.isArray(list) ? list.map((s) => labels.get(String(s)) || String(s)).join(', ') || t('pages.sla.none') : t('pages.sla.none'));
    const mapRows = (map, keys, labels = {}) => keys.map((key) => `<tr><td>${escapeHtml(labels[key] || key)}</td><td class="text-end fw-semibold">${escapeHtml(String(map?.[key] ?? '-'))} ${escapeHtml(t('pages.sla.minutesUnit'))}</td></tr>`).join('');
    const defaultCalendarName = defaultCalendar?.name || t('pages.sla.fallback24x7');

    shell.contentEl.innerHTML = `
      <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-primary"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.sla.businessCalendars'))}</span><span class="tt-stat-icon"><i class="bi bi-calendar3" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(calendars.length))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.sla.calendarsHint', { active: activeCalendars, default: defaultCalendarName }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-info"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.sla.nearBreachThreshold'))}</span><span class="tt-stat-icon"><i class="bi bi-stopwatch" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(policy.nearBreachPercent ?? 20))}%</div><div class="tt-stat-hint">${escapeHtml(t('pages.sla.nearBreachHint'))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-${(alertCounts.breach || 0) > 0 ? 'danger' : 'success'}"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.sla.breachAlerts'))}</span><span class="tt-stat-icon"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(alertCounts.breach || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.sla.breachAlertsHint'))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card tt-stat-warning"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.sla.nearBreachAlerts'))}</span><span class="tt-stat-icon"><i class="bi bi-hourglass-split" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(alertCounts.near_breach || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.sla.nearBreachAlertsHint'))}</div></div></div>
      </div>

      <section class="tt-card mb-4" aria-labelledby="sla-calendars-title" data-sla-calendars>
        ${renderCardHead({ titleHtml: `<i class="bi bi-calendar3" aria-hidden="true"></i>${escapeHtml(t('pages.sla.businessCalendars'))}`, subtitleHtml: escapeHtml(t('pages.sla.calendarsSubtitle')), headingId: "sla-calendars-title" })}
        <div class="tt-card-body pt-1">
          ${calendars.length ? `<div class="tt-list-tight">${calendars.map((calendar) => `
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 border-bottom py-2" data-sla-calendar-id="${escapeHtml(calendar.id)}">
              <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <span class="fw-semibold">${escapeHtml(calendar.name)}</span>
                  ${calendar.isDefault ? badge(t('pages.sla.badgeDefault'), 'primary', 'bi-star-fill') : ''}
                  ${calendar.is24x7 ? badge(t('pages.sla.badge24x7'), 'info', 'bi-infinity') : badge(t('pages.sla.badgeBusinessHours'), 'secondary', 'bi-clock')}
                  ${calendar.active === false ? badge(t('pages.groups.inactive'), 'secondary', 'bi-pause-circle') : badge(t('domain.project.status.active'), 'success', 'bi-check-circle')}
                </div>
                ${windowSummary(calendar)}
              </div>
              ${canManage ? `<div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sla-calendar" data-calendar-id="${escapeHtml(calendar.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.edit'))}</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-sla-calendar" data-calendar-id="${escapeHtml(calendar.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.delete'))}</button>
              </div>` : ''}
            </div>`).join('')}</div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.sla.calendarsEmpty')) })}
        </div>
      </section>

      <section class="tt-card tt-table-card mb-4" aria-labelledby="sla-policy-title" data-sla-policy>
        ${renderCardHead({ titleHtml: `<i class="bi bi-sliders" aria-hidden="true"></i>${escapeHtml(t('pages.sla.policyTitle'))}`, subtitleHtml: escapeHtml(t('pages.sla.policySubtitle')), actionsHtml: `${canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sla-policy"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sla.editPolicy'))}</button>` : ''}`, headingId: "sla-policy-title" })}
        <div class="tt-card-body pt-1">
          <div class="row g-3">
            <div class="col-lg-6">
              <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.sla.pauseConditions'))}</div>
              <dl class="tt-info-list mb-0">
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.sla.incidentPauseStatuses'))}</dt><dd>${escapeHtml(pauseLabels(policy.incidentPauseStatuses || ['on_hold'], incidentStatusLabels))}</dd></div>
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.sla.requestPauseStatuses'))}</dt><dd>${escapeHtml(pauseLabels(policy.requestPauseStatuses || [], requestStatusLabels))}</dd></div>
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.sla.changePauseStatuses'))}</dt><dd>${escapeHtml(pauseLabels(policy.changePauseStatuses || [], changeStatusLabels))}</dd></div>
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.sla.nearBreachThreshold'))}</dt><dd>${escapeHtml(t('pages.sla.nearBreachValue', { percent: policy.nearBreachPercent ?? 20 }))}</dd></div>
              </dl>
            </div>
            <div class="col-lg-3">
              <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.sla.serviceRequestsMinutes'))}</div>
              <table class="table table-sm tt-table mb-0"><thead><tr><th>${escapeHtml(t('pages.tickets.priority'))}</th><th class="text-end">${escapeHtml(t('pages.sla.colTarget'))}</th></tr></thead><tbody>
                ${PRIORITIES.map((p) => `<tr><td>${escapeHtml(t(PRIORITY_LABEL_KEYS[p]))}</td><td class="text-end small">${escapeHtml(t('pages.sla.requestTargets', { response: String(policy.requestResponseMinutes?.[p] ?? '-'), fulfilment: String(policy.requestFulfilmentMinutes?.[p] ?? '-') }))}</td></tr>`).join('')}
              </tbody></table>
            </div>
            <div class="col-lg-3">
              <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.sla.changeImplementationMinutes'))}</div>
              <table class="table table-sm tt-table mb-0"><thead><tr><th>${escapeHtml(t('pages.sla.colChangeType'))}</th><th class="text-end">${escapeHtml(t('pages.sla.colTarget'))}</th></tr></thead><tbody>
                ${CHANGE_TYPES.map((type) => `<tr><td>${escapeHtml(t(CHANGE_TYPE_LABEL_KEYS[type]))}</td><td class="text-end fw-semibold">${escapeHtml(String(policy.changeImplementationMinutes?.[type] ?? '-'))}</td></tr>`).join('')}
              </tbody></table>
            </div>
          </div>
        </div>
      </section>

      <section class="tt-card tt-table-card mb-4" aria-labelledby="sla-alerts-title" data-sla-alerts>
        ${renderCardHead({ titleHtml: `<i class="bi bi-bell" aria-hidden="true"></i>${escapeHtml(t('pages.sla.alertsTitle'))}`, subtitleHtml: `${escapeHtml(t('pages.sla.alertsSubtitleBefore'))}<code>php bin/sla-check</code>${escapeHtml(t('pages.sla.alertsSubtitleAfter'))}`, actionsHtml: `<span class="small text-body-secondary">${escapeHtml(t('pages.sla.alertsTotal', { count: alerts.total || alerts.items?.length || 0 }))}</span>`, headingId: "sla-alerts-title" })}
        <div class="tt-card-body pt-1">
          ${(alerts.items || []).length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.sla.alertsTableAria'))}">
            <thead><tr><th>${escapeHtml(t('pages.sla.colAlert'))}</th><th>${escapeHtml(t('pages.sla.colEntity'))}</th><th>${escapeHtml(t('pages.sla.colClock'))}</th><th>${escapeHtml(t('pages.sla.colThreshold'))}</th><th>${escapeHtml(t('pages.sla.colDue'))}</th><th>${escapeHtml(t('pages.sla.colBasis'))}</th><th>${escapeHtml(t('pages.sla.colTriggered'))}</th></tr></thead>
            <tbody>${alerts.items.map((alert) => `<tr data-sla-alert-id="${escapeHtml(alert.id)}">
              <td><span class="tt-mono">${escapeHtml(alert.reference)}</span></td>
              <td>${escapeHtml(alert.entityTypeLabel || alert.entityType)}</td>
              <td>${escapeHtml(alert.clockLabel || alert.clock)}</td>
              <td>${badge(alert.thresholdLabel || alert.threshold, alert.threshold === 'breach' ? 'danger' : 'warning', alert.threshold === 'breach' ? 'bi-exclamation-octagon' : 'bi-hourglass-split')}</td>
              <td class="small">${escapeHtml(String(alert.details?.dueAt || '-').slice(0, 16).replace('T', ' '))}</td>
              <td class="small">${escapeHtml(alert.details?.policySource || '-')}${alert.details?.calendarName ? ' - ' + escapeHtml(alert.details.calendarName) : ''}</td>
              <td class="small">${escapeHtml(String(alert.triggeredAt || '').slice(0, 16).replace('T', ' '))}</td>
            </tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: `${escapeHtml(t('pages.sla.alertsEmptyBefore'))}<code>php bin/sla-check</code>${escapeHtml(t('pages.sla.alertsEmptyAfter'))}` })}
        </div>
      </section>

      <section class="tt-card" aria-labelledby="sla-matrix-summary-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-table" aria-hidden="true"></i>${escapeHtml(t('pages.sla.matrixTitle'))}`, subtitleHtml: escapeHtml(t('pages.sla.matrixSubtitle')), headingId: "sla-matrix-summary-title" })}
        <div class="tt-card-body pt-1">
          <div class="small text-body-secondary">${escapeHtml(t(levels.length === 1 ? 'pages.sla.levelsConfiguredOne' : 'pages.sla.levelsConfiguredMany', { count: levels.length }))} <a href="#/data?tab=sla">${escapeHtml(t('pages.sla.openLevels'))}</a></div>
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
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.sla.unableLoad'));
    }
  }

  async function openCalendarEditor(calendar = null) {
    try {
      const saved = await openFormModal({
        title: calendar ? t('pages.routing.editAria', { name: calendar.name }) : t('pages.sla.newCalendarTitle'),
        formName: 'sla_calendar',
        size: 'modal-xl',
        values: calendarValues(calendar),
        context: { isCreate: !calendar },
        submitLabel: calendar ? t('pages.sla.saveCalendar') : t('pages.sla.createCalendar'),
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
        toast(t('pages.sla.calendarSavedToast', { name: saved.name }), { type: 'success', title: t('pages.sla.calendarSavedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.sla.calendarSaveFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function openPolicyEditor() {
    try {
      const saved = await openFormModal({
        title: t('pages.sla.editPolicyTitle'),
        formName: 'sla_policy',
        size: 'modal-xl',
        values: policyValues(policy),
        submitLabel: t('pages.sla.savePolicy'),
        onSubmit: async (values) => dataSource.updateSlaPolicy(policyPayload(values)),
      });
      if (saved) {
        toast(t('pages.sla.policySavedToast'), { type: 'success', title: t('pages.sla.policySavedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.sla.policySaveFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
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
        title: t('pages.sla.deleteConfirmTitle', { name: calendar.name }),
        message: t('pages.sla.deleteConfirmMessage'),
        confirmLabel: t('pages.sla.deleteCalendarLabel'),
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!ok) return;
      try {
        await dataSource.deleteSlaCalendar(calendar.id);
        toast(t('pages.sla.calendarDeletedToast', { name: calendar.name }), { type: 'success', title: t('pages.sla.calendarDeletedTitle') });
        await load();
      } catch (error) {
        toast(error.message || t('pages.sla.calendarDeleteFailed'), { type: 'danger', title: t('pages.routing.deleteFailedTitle') });
      }
    }
  });

  shell.actionsEl?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="new-sla-calendar"]');
    if (button) openCalendarEditor(null);
  });

  await load();
}
