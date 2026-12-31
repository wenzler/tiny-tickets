/**
 * Change templates / standard change models. Change coordinators and managers
 * can define reusable prefilled content, recurring UTC windows and pre-approved
 * standard changes.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { renderDecoration } from '../../ui/decoration.js';
import { changeTypeBadge } from '../../ui/decorators/changes.js';
import { metaLabel } from '../../ui/meta.js';
import { renderEmptyState, renderAlert, renderChip } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';

function templateValues(template = {}) {
  return {
    name: template.name || '',
    description: template.description || '',
    changeType: template.changeType || 'standard',
    risk: template.risk || 'low',
    impact: template.impact || 'low',
    category: template.category || 'other',
    titleTemplate: template.titleTemplate || '',
    descriptionTemplate: template.descriptionTemplate || '',
    reasonTemplate: template.reasonTemplate || '',
    implementationPlan: template.implementationPlan || '',
    rollbackPlan: template.rollbackPlan || '',
    testPlan: template.testPlan || '',
    preApproved: Boolean(template.preApproved),
    scheduleDay: template.scheduleDay === null || template.scheduleDay === undefined ? '' : String(template.scheduleDay),
    scheduleStartTime: template.scheduleStartTime || '',
    scheduleDurationMinutes: template.scheduleDurationMinutes === null || template.scheduleDurationMinutes === undefined ? '' : String(template.scheduleDurationMinutes),
  };
}

const SCHEDULE_DAY_KEYS = [
  'pages.changeTemplates.daySun',
  'pages.changeTemplates.dayMon',
  'pages.changeTemplates.dayTue',
  'pages.changeTemplates.dayWed',
  'pages.changeTemplates.dayThu',
  'pages.changeTemplates.dayFri',
  'pages.changeTemplates.daySat',
];

function formatSchedule(template = {}) {
  const day = template.scheduleDay;
  const start = template.scheduleStartTime;
  const duration = Number(template.scheduleDurationMinutes);
  if (day === null || day === undefined || !start || template.scheduleDurationMinutes === null || template.scheduleDurationMinutes === undefined) {
    return t('pages.changeTemplates.noRecurringWindow');
  }
  const total = Number.isFinite(duration) ? Math.max(0, duration) : 0;
  const hours = Math.floor(total / 60);
  const mins = total % 60;
  const durationText = [hours > 0 ? `${hours}h` : '', mins > 0 ? `${mins}m` : ''].filter(Boolean).join(' ');
  return `${Number(day) >= 0 && Number(day) <= 6 ? t(SCHEDULE_DAY_KEYS[Number(day)]) : '?'} ${start} UTC${durationText ? ` - ${durationText}` : ''}`;
}

function templateCard(template) {
  return `
    <div class="tt-card mb-3" data-template-id="${escapeHtml(template.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
          <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              <h2 class="h6 fw-bold mb-0">${escapeHtml(template.name)}</h2>
              ${renderDecoration(changeTypeBadge(template))}
              ${template.preApproved ? badge(t('pages.changeTemplates.preApproved'), 'success', 'bi-shield-check') : ''}
              ${template.active === false ? badge(t('pages.changeTemplates.inactive'), 'secondary', 'bi-pause-circle') : ''}
              ${renderChip({ contentHtml: `<i class="bi bi-clock" aria-hidden="true"></i>v${escapeHtml(String(template.version || 1))}` })}
            </div>
            <div class="small text-body-secondary">${escapeHtml(template.description || t('pages.routing.noDescription'))}</div>
            <div class="d-flex flex-wrap gap-2 mt-2 small">
              ${renderChip({ contentHtml: escapeHtml(t('pages.changeTemplates.riskChip', { value: metaLabel('changeRisks', template.risk, template.risk || '') })) })}
              ${renderChip({ contentHtml: escapeHtml(t('pages.changeTemplates.impactChip', { value: metaLabel('changeImpacts', template.impact, template.impact || '') })) })}
              ${renderChip({ contentHtml: `${escapeHtml(metaLabel('changeCategories', template.category, template.category || ''))}` })}
              ${renderChip({ contentHtml: `<i class="bi bi-calendar-week" aria-hidden="true"></i>${escapeHtml(formatSchedule(template))}` })}
            </div>
            <div class="tt-prose tt-prose-sm mt-2">${escapeHtml(template.titleTemplate || '')}</div>
          </div>
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-template" data-template-id="${escapeHtml(template.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.edit'))}</button>
            ${template.active !== false ? `<button type="button" class="btn btn-sm btn-outline-danger" data-action="deactivate-template" data-template-id="${escapeHtml(template.id)}"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeTemplates.deactivate'))}</button>` : ''}
          </div>
        </div>
      </div>
    </div>`;
}

export async function renderChangeTemplatesPage(navCtx) {
  const shell = renderShell({
    path: '/changes',
    title: t('pages.changeTemplates.title'),
    subtitle: t('pages.changeTemplates.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.title'))}</a> <a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeTemplates.changeCalendar'))}</a> <button type="button" class="btn btn-primary" data-action="new-template"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeTemplates.newTemplate'))}</button>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.changeTemplates.loading'))}</div></div>`,
  });

  let templates = [];

  async function load() {
    try {
      templates = await dataSource.listChangeTemplates(true);
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = templates.length
        ? `${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: `<div>${t('pages.changeTemplates.placeholdersNote', {
            date: `<code>${escapeHtml('${date}')}</code>`,
            service: `<code>${escapeHtml('${service}')}</code>`,
            title: `<code>${escapeHtml('${title}')}</code>`,
            standard: `<strong>${escapeHtml(t('pages.changeTemplates.standard'))}</strong>`,
            audit: `<code>${escapeHtml('change_preapproved')}</code>`,
          })}</div>` })}
           <div data-template-list>${templates.map(templateCard).join('')}</div>`
        : `<div class="tt-card"><div class="tt-card-body">${renderEmptyState({ icon: 'bi-file-earmark-text', title: t('pages.changeTemplates.emptyTitle'), message: t('pages.changeTemplates.emptyMessage'), actionsHtml: `<button type="button" class="btn btn-primary" data-action="new-template"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changeTemplates.newTemplate'))}</button>` })}</div></div>`;
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.changeTemplates.unableLoad'));
    }
  }

  async function openTemplateEditor(template = null) {
    try {
      const saved = await openFormModal({
        title: template ? t('pages.changeTemplates.editTitle', { name: template.name }) : t('pages.changeTemplates.newTitle'),
        formName: 'change_template',
        size: 'modal-xl',
        values: templateValues(template || {}),
        context: { isCreate: !template },
        submitLabel: template ? t('pages.changeTemplates.saveSubmit') : t('pages.changeTemplates.createSubmit'),
        onSubmit: async (values) => {
          const payload = {
            ...values,
            scheduleDay: values.scheduleDay === '' || values.scheduleDay === null ? null : Number(values.scheduleDay),
            scheduleStartTime: values.scheduleStartTime || '',
            scheduleDurationMinutes: values.scheduleDurationMinutes === null || values.scheduleDurationMinutes === '' ? null : Number(values.scheduleDurationMinutes),
          };
          if (template) return dataSource.updateChangeTemplate(template.id, payload);
          return dataSource.createChangeTemplate(payload);
        },
      });
      if (saved) {
        toast(t('pages.changeTemplates.savedToast', { name: saved.name, version: saved.version }), { type: 'success', title: t('pages.changeTemplates.savedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.changeTemplates.saveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function deactivate(template) {
    const ok = await confirmDialog({
      title: t('pages.changeTemplates.deactivateTitle', { name: template.name }),
      message: t('pages.changeTemplates.deactivateMessage'),
      confirmLabel: t('pages.changeTemplates.deactivateConfirm'),
      variant: 'danger',
      iconName: 'bi-slash-circle',
    });
    if (!ok) return;
    try {
      await dataSource.deactivateChangeTemplate(template.id);
      toast(t('pages.changeTemplates.deactivatedToast', { name: template.name }), { type: 'success', title: t('pages.changeTemplates.deactivatedTitle') });
      await load();
    } catch (error) {
      toast(error.message || t('pages.changeTemplates.deactivateFailedMessage'), { type: 'danger', title: t('pages.changeTemplates.updateFailedTitle') });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'new-template') {
      openTemplateEditor(null);
      return;
    }
    const template = templates.find((item) => item.id === button.dataset.templateId);
    if (!template) return;
    if (action === 'edit-template') openTemplateEditor(template);
    else if (action === 'deactivate-template') deactivate(template);
  });

  await load();
}
