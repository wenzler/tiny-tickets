/**
 * New change request page. The form is rendered from config/forms/change.json
 * and creates a draft; approval and implementation happen on the change page.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { escapeHtml, toast, badge } from '../../core/dom.js';
import { renderDecoration } from '../../ui/decoration.js';
import { changeStatusBadge, changeWindowTypeBadge } from '../../ui/decorators/changes.js';
import { renderAlert, renderCardHead } from '../../ui/components.js';
import { createFormScreen, mountFormScreen } from '../../ui/form-screen.js';
import { t } from '../../i18n/messages.js';

export async function renderChangeNewPage(navCtx) {
  const approvedLabel = `<strong>${escapeHtml(t('pages.changeNew.approved'))}</strong>`;
  const inProgressLabel = `<strong>${escapeHtml(t('pages.changeNew.inProgress'))}</strong>`;
  const coordinatorCode = `<strong>${escapeHtml('app:tiny_tickets:change_coordinator')}</strong>`;
  const managerCode = `<strong>${escapeHtml('app:tiny_tickets:change_manager')}</strong>`;
  const asideHtml = `
    <div class="tt-card mb-4">
      ${renderCardHead({ titleHtml: `<i class="bi bi-check2-circle" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.approvalProcedure'))}` })}
      <div class="tt-card-body pt-0">
        <div class="tt-info-list">
          <div class="d-flex gap-2"><i class="bi bi-1-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('domain.change.status.draft'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.changeNew.stepDraftDesc'))}</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-2-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('pages.changeNew.stepManagerTitle'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.changeNew.stepManagerDesc', { manager: t('pages.changeNew.changeManager') }))}</div></div></div>
          <div class="d-flex gap-2"><i class="bi bi-3-circle text-primary mt-1" aria-hidden="true"></i><div><div class="fw-semibold small">${escapeHtml(t('pages.changeNew.stepImplementationTitle'))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.changeNew.stepImplementationDesc'))}</div></div></div>
        </div>
        ${renderAlert({ tone: "info", icon: "bi-people", className: "mt-3 mb-0", contentHtml: `${escapeHtml(t('pages.changeNew.rejectedNote'))}` })}
      </div>
    </div>
    <div class="tt-card mb-4">
      ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.collisionHandlingTitle'))}` })}
      <div class="tt-card-body pt-0">
        <p class="small text-body-secondary">${t('pages.changeNew.collisionIntro', { approved: approvedLabel, inProgress: inProgressLabel })}</p>
        <ul class="small text-body-secondary mb-0">
          <li>${escapeHtml(t('pages.changeNew.collisionBulletOverlap'))}</li>
          <li>${escapeHtml(t('pages.changeNew.collisionBulletInProgress'))}</li>
          <li>${escapeHtml(t('pages.changeNew.collisionBulletWarnings'))}</li>
        </ul>
      </div>
    </div>
    <div class="tt-card">
      ${renderCardHead({ titleHtml: `<i class="bi bi-eye" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.whoSeesWhatTitle'))}` })}
      <div class="tt-card-body pt-0">
        <p class="small text-body-secondary mb-0">${t('pages.changeNew.whoSeesWhatDesc', { coordinator: coordinatorCode, manager: managerCode })}</p>
      </div>
    </div>`;
  const screen = createFormScreen({
    path: '/changes',
    title: t('pages.changeNew.title'),
    subtitle: t('pages.changeNew.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.backToChanges'))}</a>`,
    beforeHtml: '<div id="change-template-picker" class="mb-4"></div>',
    asideHtml,
    formCardId: 'new-change-card',
  });
  const shell = screen.shell;

  let activeTemplateId = '';
  const renderer = await mountFormScreen(screen, navCtx, {
    formName: 'change',
    errorTitle: t('pages.changeNew.formLoadError'),
    formOptions: {
      context: {},
      submitLabel: t('pages.changeNew.submit'),
      busyLabel: t('pages.changeNew.busy'),
      onValuesChange: () => scheduleCalendar(),
      onSubmit: async (values) => {
        const payload = activeTemplateId ? { ...values, templateId: activeTemplateId } : values;
        const created = await dataSource.createChange(payload);
        const message = created.status === 'approved'
          ? t('pages.changeNew.createdPreApprovedToast', { reference: created.reference })
          : t('pages.changeNew.createdDraftToast', { reference: created.reference });
        toast(message, { type: 'success', title: t('pages.changeNew.createdTitle') });
        window.location.hash = `#/changes/${encodeURIComponent(created.id)}`;
        return created;
      },
    },
  });
  if (!renderer) return;

  // --- Change templates: pick and apply prefilled content/window ----------
  function replacePlaceholders(text, vars) {
    return String(text || '')
      .replace(/\$\{date\}/g, vars.date)
      .replace(/\$\{service\}/g, vars.service)
      .replace(/\$\{title\}/g, vars.title);
  }
  function pad2(n) { return String(n).padStart(2, '0'); }
  function nextTemplateWindow(tpl) {
    if (tpl.scheduleDay === null || tpl.scheduleDay === undefined || !tpl.scheduleStartTime || !tpl.scheduleDurationMinutes) return null;
    const [hour, minute] = String(tpl.scheduleStartTime).split(':').map(Number);
    const now = new Date();
    const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate(), hour, minute, 0));
    const delta = ((Number(tpl.scheduleDay) - now.getUTCDay()) + 7) % 7;
    if (delta === 0 && start <= now) start.setUTCDate(start.getUTCDate() + 7);
    else start.setUTCDate(start.getUTCDate() + delta);
    start.setUTCSeconds(0, 0);
    const end = new Date(start.getTime() + Number(tpl.scheduleDurationMinutes) * 60000);
    const fmt = (d) => `${d.getUTCFullYear()}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())}T${pad2(d.getUTCHours())}:${pad2(d.getUTCMinutes())}`;
    return { start: fmt(start), end: fmt(end) };
  }
  function applyTemplate(tpl) {
    activeTemplateId = tpl.id;
    const current = renderer.getValues();
    const assetList = (store.state.meta.assets || []).filter((a) => (current.assetIds || []).includes(a.id)).map((a) => a.name);
    const vars = {
      date: new Date().toISOString().slice(0, 10),
      service: assetList.length ? assetList.join(', ') : t('pages.changeNew.affectedService'),
      title: current.title || tpl.titleTemplate || '',
    };
    const patch = {
      type: tpl.changeType,
      risk: tpl.risk,
      impact: tpl.impact,
      category: tpl.category,
      title: replacePlaceholders(tpl.titleTemplate, vars).slice(0, 160),
      description: replacePlaceholders(tpl.descriptionTemplate, vars),
      reason: replacePlaceholders(tpl.reasonTemplate, vars),
      implementationPlan: replacePlaceholders(tpl.implementationPlan, vars),
      rollbackPlan: replacePlaceholders(tpl.rollbackPlan, vars),
      testPlan: replacePlaceholders(tpl.testPlan, vars),
    };
    const window = nextTemplateWindow(tpl);
    if (window) {
      patch.plannedStart = window.start;
      patch.plannedEnd = window.end;
    }
    renderer.setValues(patch);
    const notice = shell.app.querySelector('#change-template-notice');
    if (notice) {
      const note = tpl.preApproved ? t('pages.changeNew.templatePreApprovedNote') : t('pages.changeNew.templateReviewNote');
      const windowNote = window
        ? ` ${escapeHtml(t('pages.changeNew.templateWindowNote', { start: window.start.replace('T', ' '), end: window.end.slice(11) }))}`
        : '';
      notice.innerHTML = `<i class="bi ${tpl.preApproved ? 'bi-shield-check' : 'bi-file-earmark-text'} me-1" aria-hidden="true"></i><strong>${escapeHtml(tpl.name)}</strong> ${escapeHtml(t('pages.changeNew.templateApplied', { version: String(tpl.version || 1) }))} ${escapeHtml(note)}${windowNote}`;
    }
    scheduleCalendar();
  }
  async function initTemplates() {
    let templates = [];
    try {
      templates = await dataSource.listChangeTemplates();
    } catch (error) {
      return; // Templates are optional; the change form still works.
    }
    if (!navCtx.isCurrent() || !Array.isArray(templates) || !templates.length) return;
    const picker = shell.app.querySelector('#change-template-picker');
    if (!picker) return;
    picker.innerHTML = `
      <div class="tt-card">
        <div class="tt-card-body">
          <div class="row g-3 align-items-end">
            <div class="col-md-7">
              <label class="form-label tt-label" for="change-template-select"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.templatePickerLabel'))}</label>
              <select class="form-select" id="change-template-select">
                <option value="">${escapeHtml(t('pages.changeNew.blankChangeOption'))}</option>
                ${templates.map((tpl) => `<option value="${escapeHtml(tpl.id)}">${escapeHtml(tpl.name)}${tpl.preApproved ? escapeHtml(t('pages.changeNew.preApprovedStandardSuffix')) : ''}</option>`).join('')}
              </select>
            </div>
            <div class="col-md-5">
              <div class="form-text mb-0">${escapeHtml(t('pages.changeNew.templatePickerHelp'))}</div>
            </div>
          </div>
          <div class="small mt-3 d-none" id="change-template-notice" role="status"></div>
        </div>
      </div>`;
    const select = picker.querySelector('#change-template-select');
    const notice = picker.querySelector('#change-template-notice');
    select.addEventListener('change', () => {
      const tpl = templates.find((item) => item.id === select.value);
      if (notice) notice.classList.toggle('d-none', !tpl);
      if (tpl) applyTemplate(tpl);
      else { activeTemplateId = ''; if (notice) notice.classList.add('d-none'); }
    });
  }
  initTemplates();

  // Calendar day/week strip showing nearby changes to help pick a collision-free window.
  const calCard = document.createElement('div');
  calCard.className = 'tt-card mb-4';
  calCard.innerHTML = `${renderCardHead({ titleHtml: `<i class="bi bi-calendar3" aria-hidden="true"></i>${escapeHtml(t('pages.changeNew.nearbyCalendar'))}` })}<div class="tt-card-body pt-0" data-change-calendar><span class="small text-body-secondary">${escapeHtml(t('pages.changeNew.calendarHint'))}</span></div>`;
  const rightCol = shell.app.querySelector('.col-xl-4');
  if (rightCol) rightCol.insertBefore(calCard, rightCol.firstChild);
  const calHost = calCard.querySelector('[data-change-calendar]');
  let calTimer = null;
  function scheduleCalendar() { window.clearTimeout(calTimer); calTimer = window.setTimeout(refreshCalendar, 250); }
  function utcDate(iso) { return iso && /^\d{4}-\d{2}-\d{2}/.test(iso) ? iso.slice(0, 10) : new Date().toISOString().slice(0, 10); }
  function addDays(dateStr, n) { const d = new Date(dateStr + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
  async function refreshCalendar() {
    if (!navCtx.isCurrent()) return;
    const v = renderer.getValues();
    const start = utcDate(v.plannedStart);
    const from = addDays(start, -1); const to = addDays(start, 8);
    const selectedAssets = Array.isArray(v.assetIds) ? v.assetIds : [];
    try {
      const data = await dataSource.getChangeCalendar(from, to);
      const changes = data.changes || [];
      const windows = data.windows || [];
      const days = [];
      for (let i = 0; i < 8; i++) {
        const day = addDays(start, i);
        const dayChanges = changes.filter((c) => c.plannedStart.slice(0, 10) <= day && c.plannedEnd.slice(0, 10) >= day);
        const dayWindows = windows.filter((w) => w.start.slice(0, 10) <= day && w.end.slice(0, 10) >= day);
        const blocked = dayWindows.some((w) => w.type === 'freeze');
        days.push(`<div class="mb-2"><div class="small fw-semibold ${day === start ? 'text-primary' : ''}">${escapeHtml(day)}${day === start ? escapeHtml(t('pages.changeNew.plannedStartSuffix')) : ''}</div>${dayWindows.map((w) => `<div class="small mb-1">${renderDecoration(changeWindowTypeBadge(w.type))} <span class="${w.type === 'freeze' ? 'text-danger' : 'text-body-secondary'}">${escapeHtml(w.name)}</span></div>`).join('')}${dayChanges.length ? dayChanges.map((c) => {
          const shared = selectedAssets.length && Array.isArray(c.assetIds) && c.assetIds.some((id) => selectedAssets.includes(id));
          return `<a class="d-block small text-decoration-none mb-1" href="#/changes/${encodeURIComponent(c.id)}" title="${escapeHtml(c.title)}">${renderDecoration(changeStatusBadge(c))} <span class="tt-mono">${escapeHtml(c.reference)}</span>${shared ? ` <span class="text-danger">${escapeHtml(t('pages.changeNew.calendarSharedCi'))}</span>` : ''} ${c.hasFreezeConflict ? `<span class="text-danger">${escapeHtml(t('pages.changeNew.calendarFreezeWarning'))}</span> ` : ''}<span class="text-body-secondary">${escapeHtml(c.plannedStart.slice(11, 16))}-${escapeHtml(c.plannedEnd.slice(11, 16))} ${escapeHtml(c.title)}</span></a>`;
        }).join('') : (blocked ? `<div class="small text-danger">${escapeHtml(t('pages.changeNew.dayFreeze'))}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.changeNew.dayFree'))}</div>`)}</div>`);
      }
      calHost.innerHTML = days.join('');
    } catch (error) {
      calHost.innerHTML = `<span class="small text-body-secondary">${escapeHtml(error.message || t('pages.changeNew.calendarUnavailable'))}</span>`;
    }
  }
  scheduleCalendar();
}
