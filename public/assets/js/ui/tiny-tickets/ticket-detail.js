/**
 * Incident detail page: summary, description, resolution, full timeline and
 * side panels for people, classification, SLA clocks and audit details.
 * Edit and comment dialogs use the data-driven ticket_update/comment forms.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../modal.js';
import { toTicketDetailView } from '../../transformers/view-models.js';
import { escapeHtml, toast, confirmDialog } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { createAttachmentsPanel } from '../attachments.js';
import { appendWorkflowPanel } from '../workflow-panel.js';
import { renderTicketKnowledgePanel } from '../knowledge-panel.js';
import { renderTableSkeleton, renderAlert } from '../components.js';
import { detailHtml, headerActions, majorIncidentPanelHtml } from '../ticket-detail-widgets.js';
import { t } from '../../i18n/messages.js';

export async function renderTicketDetailPage(navCtx) {
  const id = navCtx.params.id;
  const shell = renderShell({
    path: '/tickets',
    title: t('pages.ticketDetail.title'),
    subtitle: t('pages.ticketDetail.loadingSubtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.ticketDetail.backToIncidents'))}</a>`,
    contentHtml: `
      <div class="row g-4">
        <div class="col-xl-8"><div class="tt-card tt-card-body mb-4">${renderTableSkeleton()}</div></div>
        <div class="col-xl-4"><div class="tt-card tt-card-body">${renderTableSkeleton()}</div></div>
      </div>`,
  });

  let current = null;
  let currentMajorPanel = null;

  async function refreshMajorPanel(ticket) {
    const ticketId = ticket.id;
    const host = shell.contentEl.querySelector('[data-major-incident-host]');
    if (!host) return;
    const canManageMajor = ticket.access && typeof ticket.access === 'object'
      ? canOperation('incident', 'major_manage', ticket)
      : hasCapability('app:tiny_tickets:major_incidents.manage');
    if (!ticket.majorIncident && !canManageMajor) {
      host.innerHTML = '';
      currentMajorPanel = null;
      return;
    }
    try {
      const panel = await dataSource.getMajorIncident(ticketId);
      if (!navCtx.isCurrent() || !current || current.id !== ticketId) return;
      currentMajorPanel = panel;
      const target = shell.contentEl.querySelector('[data-major-incident-host]');
      if (target) target.innerHTML = majorIncidentPanelHtml(panel);
    } catch (error) {
      if (navCtx.isCurrent() && current && current.id === ticketId) {
        const target = shell.contentEl.querySelector('[data-major-incident-host]');
        if (target) target.innerHTML = '';
      }
    }
  }

  function renderTicket(ticket) {
    current = ticket;
    const vm = toTicketDetailView(ticket);
    shell.setHeader({
      title: vm.title,
      subtitle: t('pages.ticketDetail.subtitleReportedBy', { number: vm.number, requester: vm.requesterName, updated: vm.updatedLabel }),
      actionsHtml: headerActions(vm),
    });
    shell.contentEl.innerHTML = detailHtml(vm);
    shell.contentEl.appendChild(createAttachmentsPanel({
      entityType: 'ticket',
      entityId: ticket.id,
      canUpload: hasCapability('app:tiny_tickets:tickets.update') || hasCapability('app:tiny_tickets:tickets.create'),
    }));
    appendWorkflowPanel(shell, { parentType: 'ticket', parentId: ticket.id });
    refreshMajorPanel(ticket);
    renderTicketKnowledgePanel(shell.contentEl.querySelector('[data-knowledge-panel]'), ticket, {
      onChanged: async () => { await refresh({ silent: true }); },
    });
  }

  async function refresh({ silent = false } = {}) {
    try {
      const ticket = await dataSource.getTicket(id);
      if (navCtx.isCurrent()) renderTicket(ticket);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) toast(error.message || t('pages.ticketDetail.refreshFailed'), { type: 'danger' });
      else {
        shell.setHeader({ title: t('pages.ticketDetail.notFoundTitle'), subtitle: t('pages.ticketDetail.notFoundSubtitle'), actionsHtml: `<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.ticketDetail.notFoundBack'))}</a>` });
        shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.ticketDetail.unableOpen'));
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !current) return;
    const action = button.dataset.action;
    if (!['edit', 'comment', 'assign-me', 'declare-major', 'undeclare-major', 'edit-major', 'post-major-update', 'link-major-child', 'unlink-major-child'].includes(action)) return;
    if (!shell.actionsEl.contains(button) && !shell.contentEl.contains(button)) return;
    event.preventDefault();

    if (action === 'edit') {
      const ticket = current;
      const values = {
        title: ticket.title,
        description: ticket.description,
        status: ticket.status,
        groupId: ticket.groupId || '',
        assigneeId: ticket.assigneeId || '',
        category: ticket.category,
        subcategory: ticket.subcategory || '',
        impact: ticket.impact,
        urgency: ticket.urgency,
        majorIncident: Boolean(ticket.majorIncident),
        assetIds: Array.isArray(ticket.assetIds) ? [...ticket.assetIds] : [],
        resolutionCode: ticket.resolutionCode || '',
        resolutionNotes: ticket.resolutionNotes || '',
        customerOrganisationId: ticket.customerOrganisationId || '',
        customerContactId: ticket.customerContactId || '',
        siteId: ticket.siteId || '',
        contractId: ticket.contractId || '',
      };
      try {
        const updated = await openFormModal({
          title: t('pages.ticketDetail.editModalTitle', { number: ticket.number }),
          formName: 'ticket_update',
          values,
          context: {
            isCreate: false,
            statusOptions: Array.isArray(ticket.statusOptions) && ticket.statusOptions.length ? ticket.statusOptions : [ticket.status, ...(ticket.allowedTransitions || [])],
          },
          busyLabel: t('pages.ticketDetail.editBusy'),
          onSubmit: async (payload) => {
            payload.version = ticket.version;
            return dataSource.updateTicket(ticket.id, payload);
          },
        });
        if (updated) {
          toast(t('pages.ticketDetail.updatedToast', { number: updated.number }), { type: 'success', title: t('pages.ticketDetail.updatedTitle') });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.updateFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.updateFailedTitle') });
      }
      return;
    }

    if (action === 'comment') {
      const ticket = current;
      let submittedVisibility = 'public';
      try {
        const updated = await openFormModal({
          title: t('pages.ticketDetail.commentTitle', { number: ticket.number }),
          formName: 'comment',
          values: { visibility: 'public', viaEmail: false },
          busyLabel: t('pages.ticketDetail.commentBusy'),
          submitLabel: canOperation('incident', 'comment_internal', ticket) ? t('pages.ticketDetail.submitAddUpdate') : t('pages.ticketDetail.submitSendReply'),
          onSubmit: async (payload) => {
            submittedVisibility = payload.visibility;
            return dataSource.addComment(ticket.id, payload);
          },
        });
        if (updated) {
          const reopened = ['resolved', 'closed'].includes(ticket.status) && updated.status === 'in_progress';
          if (submittedVisibility === 'internal') {
            toast(t('pages.ticketDetail.internalNoteToast'), { type: 'success', title: t('pages.ticketDetail.internalNoteTitle') });
          } else if (reopened) {
            toast(t('pages.ticketDetail.reopenedToast'), { type: 'success', title: t('pages.ticketDetail.reopenedTitle') });
          } else if (canOperation('incident', 'comment_internal', ticket)) {
            toast(t('pages.ticketDetail.publicReplyToast'), { type: 'success', title: t('pages.ticketDetail.replyPostedTitle') });
          } else {
            toast(t('pages.ticketDetail.replyToast'), { type: 'success', title: t('pages.ticketDetail.replyPostedTitle') });
          }
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.commentFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.updateFailedTitle') });
      }
      return;
    }

    if (action === 'declare-major') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: t('pages.ticketDetail.declareTitle', { number: ticket.number }),
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: ticket.assigneeId || store.state.user.id,
            commsLeadId: '', scribeId: '', majorStatus: 'declared',
            stakeholderSummary: '', nextUpdateDueAt: '',
          },
          submitLabel: t('pages.ticketDetail.declareSubmit'),
          busyLabel: t('pages.ticketDetail.declareBusy'),
          onSubmit: (values) => dataSource.declareMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast(t('pages.ticketDetail.declaredToast'), { type: 'success', title: t('pages.ticketDetail.declaredTitle') });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.declareFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.declareFailedTitle') });
      }
      return;
    }

    if (action === 'edit-major') {
      const ticket = current;
      const panel = currentMajorPanel || await dataSource.getMajorIncident(ticket.id).catch(() => null);
      if (!panel) return;
      try {
        const updated = await openFormModal({
          title: t('pages.ticketDetail.commandTitle', { number: ticket.number }),
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: panel.incidentCommanderId || '',
            commsLeadId: panel.commsLeadId || '',
            scribeId: panel.scribeId || '',
            majorStatus: panel.majorStatus || 'declared',
            stakeholderSummary: panel.stakeholderSummary || '',
            nextUpdateDueAt: panel.nextUpdateDueAt ? String(panel.nextUpdateDueAt).slice(0, 16) : '',
          },
          submitLabel: t('pages.ticketDetail.commandSubmit'),
          onSubmit: (values) => dataSource.updateMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast(t('pages.ticketDetail.commandUpdatedToast'), { type: 'success', title: t('pages.ticketDetail.commandUpdatedTitle') });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.majorUpdateFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.updateFailedTitle') });
      }
      return;
    }

    if (action === 'undeclare-major') {
      const ticket = current;
      if (!(await confirmDialog({ title: t('pages.ticketDetail.undeclareTitle'), message: t('pages.ticketDetail.undeclareMessage'), confirmLabel: t('pages.ticketDetail.undeclareConfirm'), variant: 'danger' }))) return;
      try {
        await dataSource.undeclareMajorIncident(ticket.id);
        toast(t('pages.ticketDetail.undeclaredToast'), { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.majorUpdateFailedMessage'), { type: 'danger' });
      }
      return;
    }

    if (action === 'post-major-update') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: t('pages.ticketDetail.postUpdateTitle', { number: ticket.number }),
          formName: 'major_incident_update',
          values: { title: '', body: '', visibility: 'public', channel: 'portal', nextUpdateDueAt: '' },
          submitLabel: t('pages.ticketDetail.postUpdateSubmit'),
          busyLabel: t('pages.ticketDetail.postUpdateBusy'),
          onSubmit: (values) => dataSource.addMajorIncidentUpdate(ticket.id, values),
        });
        if (updated) {
          toast(t('pages.ticketDetail.postedUpdateToast'), { type: 'success', title: t('pages.ticketDetail.postedUpdateTitle') });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.postUpdateFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.updateFailedTitle') });
      }
      return;
    }

    if (action === 'link-major-child') {
      const ticket = current;
      const select = shell.contentEl.querySelector('#major-child-select');
      const childId = select?.value || '';
      if (!childId) { toast(t('pages.ticketDetail.selectChildWarning'), { type: 'warning' }); return; }
      try {
        await dataSource.linkMajorIncidentChild(ticket.id, childId);
        toast(t('pages.ticketDetail.childLinkedToast'), { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.linkFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.linkFailedTitle') });
      }
      return;
    }

    if (action === 'unlink-major-child') {
      const ticket = current;
      const childId = button.dataset.childId || '';
      if (!childId) return;
      try {
        await dataSource.unlinkMajorIncidentChild(ticket.id, childId);
        toast(t('pages.ticketDetail.childUnlinkedToast'), { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || t('pages.ticketDetail.unlinkFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.unlinkFailedTitle') });
      }
      return;
    }

    if (action === 'assign-me') {
      const ticket = current;
      button.disabled = true;
      try {
        const updated = await dataSource.updateTicket(ticket.id, { assigneeId: store.state.user.id, version: ticket.version });
        toast(t('pages.ticketDetail.assignedToast', { number: updated.number }), { type: 'success', title: t('pages.ticketDetail.assignedTitle') });
        await refresh({ silent: true });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.ticketDetail.assignFailedMessage'), { type: 'danger', title: t('pages.ticketDetail.assignFailedTitle') });
        if (error && error.code === 'version_conflict') await refresh({ silent: true });
      }
    }
  });
}
