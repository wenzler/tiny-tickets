/**
 * Shared kernel teams / groups administration: identity, membership unit and
 * application ACL/scope principal. Tiny Tickets support-queue behaviour lives
 * in the Tiny Tickets app (Support queues).
 */
import { coreDataSource as dataSource } from './data.js';
import { renderTableSkeleton, renderAlert, renderCardHead } from '../components.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { openFormModal } from '../modal.js';
import { toGroupRow } from '../../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { t } from '../../i18n/messages.js';

export async function renderGroupsPage(navCtx) {
  const shell = renderShell({
    path: '/data/groups',
    title: t('pages.groups.title'),
    subtitle: t('pages.groups.subtitle'),
    actionsHtml: `<button type="button" class="btn btn-primary" data-action="add-group"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.groups.addTeam'))}</button>`,
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: `<div>${escapeHtml(t('pages.groups.introBefore'))} <a href="#/admin/users" class="fw-semibold">${escapeHtml(t('pages.groups.introUsersLink'))}</a>. ${escapeHtml(t('pages.groups.introMid'))} <a href="#/data/support-queues" class="fw-semibold">${escapeHtml(t('pages.groups.introSupportLink'))}</a> ${escapeHtml(t('pages.groups.introAfter'))}</div>` })}
      <section class="tt-card tt-table-card" aria-labelledby="groups-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.groups.cardTitle', { tenant: store.state.tenant.name }))}`, subtitleHtml: escapeHtml(t('pages.groups.cardSubtitle')), headingId: "groups-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="groups-table-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  let rows = [];

  async function refreshContext() {
    try {
      const context = await dataSource.getContext();
      store.applyContext(context);
    } catch (error) {
      /* keep the current table usable */
    }
  }

  function renderTable() {
    const host = shell.app.querySelector('#groups-table-host');
    if (!host) return;
    host.innerHTML = `<table id="groups-table" aria-label="${escapeHtml(t('pages.groups.tableAria'))}"></table>`;
    initDataTable('#groups-table', {
      entityLabel: t('pages.groups.entity'),
      data: rows,
      pageSize: 10,
      searchPlaceholder: t('pages.groups.searchPlaceholder'),
      columns: [
        {
          field: 'name',
          title: t('pages.groups.colName'),
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)} <span class="tt-code-pill ms-1">${escapeHtml(row.code)}</span></span><span class="tt-cell-sub">${escapeHtml(row.description || t('pages.groups.noDescription'))}</span>`,
        },
        {
          field: 'memberSummary',
          title: t('pages.groups.colMembers'),
          sortable: false,
          formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(row.memberNames || t('pages.groups.noMembers'))}</span>`,
        },
        {
          field: 'active',
          title: t('pages.groups.colStatus'),
          sortable: true,
          cell: { renderer: 'booleanBadge', trueLabel: t('pages.groups.active'), falseLabel: t('pages.groups.inactive') },
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => `<span class="tt-row-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-group" data-group-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.groups.editGroupAria', { name: row.name }))}" title="${escapeHtml(t('pages.groups.editGroupTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
            ${row.active
              ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="deactivate-group" data-group-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.groups.deactivateGroupAria', { name: row.name }))}" title="${escapeHtml(t('pages.groups.deactivateGroupTitle'))}"><i class="bi bi-slash-circle" aria-hidden="true"></i></button>`
              : `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="activate-group" data-group-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.groups.activateGroupAria', { name: row.name }))}" title="${escapeHtml(t('pages.groups.activateGroupTitle'))}"><i class="bi bi-check-circle" aria-hidden="true"></i></button>`}
          </span>`,
        },
      ],
    });
  }

  async function loadGroups() {
    try {
      const result = await dataSource.listGroups();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toGroupRow);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.groups.unableLoad'));
    }
  }

  const findGroup = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: t('pages.groups.addModalTitle'),
        formName: 'team',
        values: { active: true, kind: 'team', parentId: '', managerIds: [], deputyIds: [] },
        context: { isCreate: true },
        submitLabel: t('pages.groups.createSubmit'),
        busyLabel: t('pages.groups.createBusy'),
        onSubmit: async (values) => {
          const payload = { ...values };
          if (payload.active === undefined) payload.active = true;
          return dataSource.createGroup(payload);
        },
      });
      if (created) {
        if (created.pending) { toast(t('pages.groups.pendingToast'), { type: 'info', title: t('pages.groups.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.groups.createdToast', { name: created.name, code: created.code }), { type: 'success', title: t('pages.groups.createdTitle') }); await refreshContext(); await loadGroups(); }
      }
    } catch (error) {
      toast(error.message || t('pages.groups.createFailedMessage'), { type: 'danger', title: t('pages.groups.createFailedTitle') });
    }
  }

  async function openEdit(group) {
    try {
      const updated = await openFormModal({
        title: t('pages.groups.editModalTitle', { name: group.name }),
        formName: 'team',
        values: {
          name: group.name,
          code: group.code,
          kind: group.kind || 'team',
          parentId: group.parentId || '',
          managerIds: group.managerIds || [],
          deputyIds: group.deputyIds || [],
          description: group.description || '',
          active: Boolean(group.active),
        },
        context: { isCreate: false },
        submitLabel: t('pages.groups.saveSubmit'),
        busyLabel: t('pages.groups.saveBusy'),
        onSubmit: async (values) => dataSource.updateGroup(group.id, values),
      });
      if (updated) {
        if (updated.pending) { toast(t('pages.groups.pendingToast'), { type: 'info', title: t('pages.groups.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.groups.updatedToast', { name: updated.name }), { type: 'success', title: t('pages.groups.updatedTitle') }); await refreshContext(); await loadGroups(); }
      }
    } catch (error) {
      toast(error.message || t('pages.groups.saveFailedMessage'), { type: 'danger', title: t('pages.groups.saveFailedTitle') });
    }
  }

  async function toggleGroup(group, activate) {
    if (!activate) {
      const confirmed = await confirmDialog({
        title: t('pages.groups.deactivateConfirmTitle', { name: group.name }),
        message: t('pages.groups.deactivateConfirmMessage'),
        confirmLabel: t('pages.groups.deactivateConfirmLabel'),
        variant: 'danger',
        iconName: 'bi-slash-circle',
      });
      if (!confirmed) return;
    }
    try {
      const result = activate ? await dataSource.updateGroup(group.id, { active: true }) : await dataSource.deactivateGroup(group.id);
      if (result?.pending) { toast(t('pages.groups.pendingToast'), { type: 'info', title: t('pages.groups.pendingTitle'), delay: 6000 }); return; }
      toast(activate ? t('pages.groups.activatedToast', { name: group.name }) : t('pages.groups.deactivatedToast', { name: group.name }), { type: 'success', title: activate ? t('pages.groups.activatedTitle') : t('pages.groups.deactivatedTitle') });
      await refreshContext();
      await loadGroups();
    } catch (error) {
      toast(error.message || t('pages.groups.actionFailedMessage'), { type: 'danger', title: t('pages.groups.actionFailedTitle') });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-group') {
      openCreate();
    } else if (action === 'edit-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) openEdit(group);
    } else if (action === 'deactivate-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) toggleGroup(group, false);
    } else if (action === 'activate-group') {
      const group = findGroup(button.dataset.groupId);
      if (group) toggleGroup(group, true);
    }
  });

  await loadGroups();
}
