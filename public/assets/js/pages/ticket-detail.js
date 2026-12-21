/**
 * Incident detail page: summary, description, resolution, full timeline and
 * side panels for people, classification, SLA clocks and audit details.
 * Edit and comment dialogs use the data-driven ticket_update/comment forms.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { toTicketDetailView } from '../transformers/view-models.js';
import { escapeHtml, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';
import { renderTableSkeleton, renderAlert } from '../ui/components.js';
import { detailHtml, headerActions, majorIncidentPanelHtml } from '../ui/ticket-detail-widgets.js';

export async function renderTicketDetailPage(navCtx) {
  const id = navCtx.params.id;
  const shell = renderShell({
    path: '/tickets',
    title: 'Incident',
    subtitle: 'Loading incident details…',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Incidents</a>',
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
    const canManageMajor = store.can('app:tiny_tickets:major_incidents.manage');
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
      subtitle: `${vm.number} · Reported by ${vm.requesterName} · Updated ${vm.updatedLabel}`,
      actionsHtml: headerActions(vm),
    });
    shell.contentEl.innerHTML = detailHtml(vm);
    shell.contentEl.appendChild(createAttachmentsPanel({
      entityType: 'ticket',
      entityId: ticket.id,
      canUpload: store.can('app:tiny_tickets:tickets.update') || store.can('app:tiny_tickets:tickets.create'),
    }));
    appendWorkflowPanel(shell, { parentType: 'ticket', parentId: ticket.id });
    refreshMajorPanel(ticket);
  }

  async function refresh({ silent = false } = {}) {
    try {
      const ticket = await dataSource.getTicket(id);
      if (navCtx.isCurrent()) renderTicket(ticket);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) toast(error.message || 'Unable to refresh the incident.', { type: 'danger' });
      else {
        shell.setHeader({ title: 'Incident not found', subtitle: 'It may have been moved or you may not have access to it.', actionsHtml: '<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to incidents</a>' });
        shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to open this incident');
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
          title: `Edit ${ticket.number}`,
          formName: 'ticket_update',
          values,
          context: {
            isCreate: false,
            statusOptions: Array.isArray(ticket.statusOptions) && ticket.statusOptions.length ? ticket.statusOptions : [ticket.status, ...(ticket.allowedTransitions || [])],
          },
          busyLabel: 'Saving changes…',
          onSubmit: async (payload) => {
            payload.version = ticket.version;
            return dataSource.updateTicket(ticket.id, payload);
          },
        });
        if (updated) {
          toast(`${updated.number} was updated. Requester status emails are queued for the mail agent according to their preference.`, { type: 'success', title: 'Incident saved' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to update the incident.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'comment') {
      const ticket = current;
      let submittedVisibility = 'public';
      try {
        const updated = await openFormModal({
          title: `Add update to ${ticket.number}`,
          formName: 'comment',
          values: { visibility: 'public', viaEmail: false },
          busyLabel: 'Adding update…',
          submitLabel: ticket.permissions && ticket.permissions.canCommentInternal ? 'Add update' : 'Send reply',
          onSubmit: async (payload) => {
            submittedVisibility = payload.visibility;
            return dataSource.addComment(ticket.id, payload);
          },
        });
        if (updated) {
          const reopened = ['resolved', 'closed'].includes(ticket.status) && updated.status === 'in_progress';
          if (submittedVisibility === 'internal') {
            toast('Internal note added. It was not emailed and is hidden from the requester.', { type: 'success', title: 'Internal note saved' });
          } else if (reopened) {
            toast('Your reply was added and the incident was reopened automatically.', { type: 'success', title: 'Incident reopened' });
          } else if (ticket.permissions && ticket.permissions.canCommentInternal) {
            toast('Public reply added. It is now visible to the requester; a customer email is queued only when marked as via email.', { type: 'success', title: 'Reply posted' });
          } else {
            toast('Your reply was added to the incident timeline.', { type: 'success', title: 'Reply posted' });
          }
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to add the update.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'declare-major') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: `Declare major incident — ${ticket.number}`,
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: ticket.assigneeId || store.state.user.id,
            commsLeadId: '', scribeId: '', majorStatus: 'declared',
            stakeholderSummary: '', nextUpdateDueAt: '',
          },
          submitLabel: 'Declare major incident',
          busyLabel: 'Declaring major incident…',
          onSubmit: (values) => dataSource.declareMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast('Major incident declared. Assign command roles and post the first stakeholder update.', { type: 'success', title: 'Major incident declared' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to declare the major incident.', { type: 'danger', title: 'Declaration failed' });
      }
      return;
    }

    if (action === 'edit-major') {
      const ticket = current;
      const panel = currentMajorPanel || await dataSource.getMajorIncident(ticket.id).catch(() => null);
      if (!panel) return;
      try {
        const updated = await openFormModal({
          title: `Major incident command — ${ticket.number}`,
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: panel.incidentCommanderId || '',
            commsLeadId: panel.commsLeadId || '',
            scribeId: panel.scribeId || '',
            majorStatus: panel.majorStatus || 'declared',
            stakeholderSummary: panel.stakeholderSummary || '',
            nextUpdateDueAt: panel.nextUpdateDueAt ? String(panel.nextUpdateDueAt).slice(0, 16) : '',
          },
          submitLabel: 'Save command details',
          onSubmit: (values) => dataSource.updateMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast('Major incident command details updated.', { type: 'success', title: 'Command updated' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to update the major incident.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'undeclare-major') {
      const ticket = current;
      if (!(await confirmDialog({ title: 'Remove major incident declaration?', message: 'Command roles and the major incident status will be cleared. Existing updates stay in the audit history.', confirmLabel: 'Undeclare major incident', variant: 'danger' }))) return;
      try {
        await dataSource.undeclareMajorIncident(ticket.id);
        toast('Major incident declaration removed.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to update the major incident.', { type: 'danger' });
      }
      return;
    }

    if (action === 'post-major-update') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: `Post major incident update — ${ticket.number}`,
          formName: 'major_incident_update',
          values: { title: '', body: '', visibility: 'public', channel: 'portal', nextUpdateDueAt: '' },
          submitLabel: 'Post update',
          busyLabel: 'Posting update…',
          onSubmit: (values) => dataSource.addMajorIncidentUpdate(ticket.id, values),
        });
        if (updated) {
          toast('Major incident update posted.', { type: 'success', title: 'Update posted' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to post the major incident update.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'link-major-child') {
      const ticket = current;
      const select = shell.contentEl.querySelector('#major-child-select');
      const childId = select?.value || '';
      if (!childId) { toast('Select a child or duplicate incident first.', { type: 'warning' }); return; }
      try {
        await dataSource.linkMajorIncidentChild(ticket.id, childId);
        toast('Child incident linked.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to link the incident.', { type: 'danger', title: 'Link failed' });
      }
      return;
    }

    if (action === 'unlink-major-child') {
      const ticket = current;
      const childId = button.dataset.childId || '';
      if (!childId) return;
      try {
        await dataSource.unlinkMajorIncidentChild(ticket.id, childId);
        toast('Child incident unlinked.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to unlink the incident.', { type: 'danger', title: 'Unlink failed' });
      }
      return;
    }

    if (action === 'assign-me') {
      const ticket = current;
      button.disabled = true;
      try {
        const updated = await dataSource.updateTicket(ticket.id, { assigneeId: store.state.user.id, version: ticket.version });
        toast(updated.status === 'assigned' && ticket.status === 'new' ? `${updated.number} is now assigned to you.` : `${updated.number} is now assigned to you.`, { type: 'success', title: 'Assigned' });
        await refresh({ silent: true });
      } catch (error) {
        button.disabled = false;
        toast(error.message || 'Unable to assign the incident.', { type: 'danger', title: 'Assignment failed' });
        if (error && error.code === 'version_conflict') await refresh({ silent: true });
      }
    }
  });
}
