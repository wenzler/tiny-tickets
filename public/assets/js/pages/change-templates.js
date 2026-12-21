/**
 * Change templates / standard change models. Change coordinators and managers
 * can define reusable prefilled content, recurring UTC windows and pre-approved
 * standard changes.
 */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderDecoration } from '../ui/decoration.js';
import { changeTypeBadge } from '../ui/decorators/changes.js';
import { metaLabel } from '../ui/meta.js';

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

const SCHEDULE_DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

function formatSchedule(template = {}) {
  const day = template.scheduleDay;
  const start = template.scheduleStartTime;
  const duration = Number(template.scheduleDurationMinutes);
  if (day === null || day === undefined || !start || template.scheduleDurationMinutes === null || template.scheduleDurationMinutes === undefined) {
    return 'No recurring window';
  }
  const total = Number.isFinite(duration) ? Math.max(0, duration) : 0;
  const hours = Math.floor(total / 60);
  const mins = total % 60;
  const durationText = [hours > 0 ? `${hours}h` : '', mins > 0 ? `${mins}m` : ''].filter(Boolean).join(' ');
  return `${SCHEDULE_DAYS[Number(day)] || '?'} ${start} UTC${durationText ? ` · ${durationText}` : ''}`;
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
              ${template.preApproved ? badge('Pre-approved', 'success', 'bi-shield-check') : ''}
              ${template.active === false ? badge('Inactive', 'secondary', 'bi-pause-circle') : ''}
              <span class="tt-chip"><i class="bi bi-clock" aria-hidden="true"></i>v${escapeHtml(String(template.version || 1))}</span>
            </div>
            <div class="small text-body-secondary">${escapeHtml(template.description || 'No description')}</div>
            <div class="d-flex flex-wrap gap-2 mt-2 small">
              <span class="tt-chip">Risk: ${escapeHtml(metaLabel('changeRisks', template.risk, template.risk || ''))}</span>
              <span class="tt-chip">Impact: ${escapeHtml(metaLabel('changeImpacts', template.impact, template.impact || ''))}</span>
              <span class="tt-chip">${escapeHtml(metaLabel('changeCategories', template.category, template.category || ''))}</span>
              <span class="tt-chip"><i class="bi bi-calendar-week" aria-hidden="true"></i>${escapeHtml(formatSchedule(template))}</span>
            </div>
            <div class="tt-prose tt-prose-sm mt-2">${escapeHtml(template.titleTemplate || '')}</div>
          </div>
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-template" data-template-id="${escapeHtml(template.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>
            ${template.active !== false ? `<button type="button" class="btn btn-sm btn-outline-danger" data-action="deactivate-template" data-template-id="${escapeHtml(template.id)}"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Deactivate</button>` : ''}
          </div>
        </div>
      </div>
    </div>`;
}

export async function renderChangeTemplatesPage(navCtx) {
  const shell = renderShell({
    path: '/changes',
    title: 'Change templates',
    subtitle: 'Pre-approved standard change models and reusable prefilled plans. Applying a template snapshots its name and version on the change.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Changes</a> <a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Change calendar</a> <button type="button" class="btn btn-primary" data-action="new-template"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New template</button>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading change templates…</div></div>',
  });

  let templates = [];

  async function load() {
    try {
      templates = await dataSource.listChangeTemplates(true);
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = templates.length
        ? `<div class="alert alert-info small d-flex gap-2 align-items-start" role="note"><i class="bi bi-info-circle mt-1" aria-hidden="true"></i><div>Placeholders <code>${'${date}'}</code>, <code>${'${service}'}</code> and <code>${'${title}'}</code> are replaced when a coordinator applies a template. Pre-approved templates apply only to <strong>standard</strong> changes and are audited as <code>change_preapproved</code>.</div></div>
           <div data-template-list>${templates.map(templateCard).join('')}</div>`
        : `<div class="tt-card"><div class="tt-card-body tt-empty text-center py-5"><i class="bi bi-file-earmark-text fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No change templates yet</div><div class="small text-body-secondary mb-3">Create a reusable model for patch windows, certificate renewals or access reviews.</div><button type="button" class="btn btn-primary" data-action="new-template"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New template</button></div></div>`;
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load change templates');
    }
  }

  async function openTemplateEditor(template = null) {
    try {
      const saved = await openFormModal({
        title: template ? `Edit ${template.name}` : 'New change template',
        formName: 'change_template',
        size: 'modal-xl',
        values: templateValues(template || {}),
        context: { isCreate: !template },
        submitLabel: template ? 'Save template' : 'Create template',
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
        toast(`Template “${saved.name}” v${saved.version} saved.`, { type: 'success', title: 'Template saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the template.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function deactivate(template) {
    const ok = await confirmDialog({
      title: `Deactivate “${template.name}”?`,
      message: 'Existing changes keep their template snapshot and remain valid. Coordinators will no longer be able to apply this template to new changes.',
      confirmLabel: 'Deactivate template',
      variant: 'danger',
      iconName: 'bi-slash-circle',
    });
    if (!ok) return;
    try {
      await dataSource.deactivateChangeTemplate(template.id);
      toast(`Template “${template.name}” was deactivated.`, { type: 'success', title: 'Template deactivated' });
      await load();
    } catch (error) {
      toast(error.message || 'Unable to deactivate the template.', { type: 'danger', title: 'Update failed' });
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
