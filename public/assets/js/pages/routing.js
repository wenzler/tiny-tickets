/**
 * Routing rules: ordered first-match rules evaluated when an incident is
 * created. Rules are managed through config/forms/routing_rule.json and can be
 * dry-run with the template-driven "Test routing" dialog.
 */
import { dataSource } from '../data/index.js';
import { renderTableSkeleton } from '../ui/components.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { toRuleRow } from '../transformers/view-models.js';
import { metaLabel } from '../ui/meta.js';
import { escapeHtml, badge, confirmDialog, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderRoutingPage(navCtx) {
  const groups = store.list('groups');
  const hasActiveGroup = groups.some((group) => group.active !== false);

  const shell = renderShell({
    path: '/data/routing',
    title: 'Routing rules',
    subtitle: 'When an incident is created, active rules are checked in ascending order and the first match wins.',
    actionsHtml: `
      <button type="button" class="btn btn-outline-secondary" data-action="test-routing"><i class="bi bi-shuffle me-1" aria-hidden="true"></i>Test routing</button>
      <button type="button" class="btn btn-primary" data-action="add-rule"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add rule</button>`,
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-signpost-split mt-1" aria-hidden="true"></i>
        <div>Rules target a support queue and choose an assignment strategy. With <strong>All conditions</strong> every filled-in condition must match; with <strong>Any condition</strong> one is enough. Keywords are matched case-insensitively in the summary and description; blank conditions act as wildcards.</div>
      </div>
      ${!hasActiveGroup ? `<div class="alert alert-warning small d-flex gap-2 align-items-start" role="alert"><i class="bi bi-exclamation-triangle mt-1" aria-hidden="true"></i><div>There are no active support groups yet. Create one under <a href="#/data/support-queues" class="fw-semibold">Support queues</a> before adding routing rules.</div></div>` : ''}
      <section class="tt-card tt-table-card" aria-labelledby="rules-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="rules-title"><i class="bi bi-signpost-split" aria-hidden="true"></i>Rules in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Rules whose target group is inactive are skipped, so routing falls through to the next matching rule.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="rules-table-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  let rows = [];

  function renderTable() {
    const host = shell.app.querySelector('#rules-table-host');
    if (!host) return;
    host.innerHTML = '<table id="rules-table" aria-label="Routing rules"></table>';
    initDataTable('#rules-table', {
      entityLabel: 'routing rules',
      data: rows,
      pageSize: 10,
      pagination: rows.length > 10,
      searchPlaceholder: 'Search rules…',
      columns: [
        {
          field: 'order',
          title: 'Order',
          sortable: true,
          width: 76,
          formatter: (value) => `<span class="tt-code-pill">#${escapeHtml(String(value))}</span>`,
        },
        {
          field: 'name',
          title: 'Rule',
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(row.description || 'No description')}</span>`,
        },
        {
          field: 'conditions',
          title: 'Conditions',
          sortable: false,
          formatter: (value, row) => row.isCatchAll
            ? '<span class="tt-chip"><i class="bi bi-asterisk" aria-hidden="true"></i>Catch-all</span>'
            : `<div class="tt-conditions">${row.conditions.map((condition) => `<span class="tt-chip"><i class="bi ${escapeHtml(condition.icon)}" aria-hidden="true"></i>${escapeHtml(condition.label)}</span>`).join('')}</div><span class="tt-cell-sub">${escapeHtml(metaLabel('ruleMatchModes', row.match, row.match || ''))}</span>`,
        },
        {
          field: 'targetLabel',
          title: 'Route to',
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(metaLabel('routingStrategies', row.strategy, row.strategy || ''))}</span>`,
        },
        {
          field: 'active',
          title: 'Status',
          sortable: true,
          formatter: (value) => value ? badge('Active', 'success', 'bi-check-circle') : badge('Paused', 'secondary', 'bi-pause-circle'),
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => `<span class="tt-row-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-rule" data-rule-id="${escapeHtml(row.id)}" aria-label="Edit ${escapeHtml(row.name)}" title="Edit rule"><i class="bi bi-pencil" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-rule" data-rule-id="${escapeHtml(row.id)}" aria-label="Delete ${escapeHtml(row.name)}" title="Delete rule"><i class="bi bi-trash3" aria-hidden="true"></i></button>
          </span>`,
        },
      ],
    });
  }

  async function loadRules() {
    try {
      const result = await dataSource.listRoutingRules();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toRuleRow);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load routing rules');
    }
  }

  const findRule = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    const firstActiveGroup = groups.find((group) => group.active !== false);
    try {
      const created = await openFormModal({
        title: 'Add routing rule',
        formName: 'routing_rule',
        values: {
          order: 100,
          active: true,
          match: 'all',
          description: '',
          category: '',
          priority: '',
          channel: '',
          keywords: '',
          groupId: firstActiveGroup ? firstActiveGroup.id : '',
          strategy: 'group_default',
        },
        context: { isCreate: true },
        submitLabel: 'Create rule',
        busyLabel: 'Creating rule…',
        onSubmit: async (values) => dataSource.createRoutingRule(values),
      });
      if (created) {
        if (created.pending) { toast('Routing rule change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Rule “${created.name}” was created at order #${created.order}.`, { type: 'success', title: 'Rule created' }); await loadRules(); }
      }
    } catch (error) {
      toast(error.message || 'Unable to create the rule.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(rule) {
    try {
      const updated = await openFormModal({
        title: `Edit ${rule.name}`,
        formName: 'routing_rule',
        values: {
          name: rule.name,
          order: rule.order,
          active: Boolean(rule.active),
          description: rule.description || '',
          match: rule.match,
          category: rule.category || '',
          priority: rule.priority || '',
          channel: rule.channel || '',
          keywords: (rule.keywords || []).join(', '),
          groupId: rule.groupId,
          strategy: rule.strategy,
        },
        context: { isCreate: false },
        submitLabel: 'Save rule',
        busyLabel: 'Saving rule…',
        onSubmit: async (values) => dataSource.updateRoutingRule(rule.id, values),
      });
      if (updated) {
        if (updated.pending) { toast('Routing rule change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); }
        else { toast(`Rule “${updated.name}” was saved.`, { type: 'success', title: 'Rule saved' }); await loadRules(); }
      }
    } catch (error) {
      toast(error.message || 'Unable to save the rule.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function removeRule(rule) {
    const confirmed = await confirmDialog({
      title: `Delete “${rule.name}”?`,
      message: 'New incidents will no longer be routed by this rule. Incidents already routed keep their group and assignment, and their audit timeline is unchanged.',
      confirmLabel: 'Delete rule',
      variant: 'danger',
      iconName: 'bi-trash3',
    });
    if (!confirmed) return;
    try {
      const result = await dataSource.deleteRoutingRule(rule.id);
      if (result?.pending) { toast('Routing rule deletion submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); return; }
      toast(`Rule “${rule.name}” was deleted.`, { type: 'success', title: 'Rule deleted' });
      await loadRules();
    } catch (error) {
      toast(error.message || 'Unable to delete the rule.', { type: 'danger', title: 'Delete failed' });
    }
  }

  function renderTestResult(container, result) {
    if (result && result.matched) {
      container.innerHTML = `
        <div class="tt-rule-test-result">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <span class="fw-semibold"><i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i>Rule matched</span>
            ${badge(result.ruleName, 'primary', 'bi-signpost-split')}
          </div>
          <dl class="tt-info-list mb-3">
            <div class="tt-info-row"><dt>Evaluation order</dt><dd>#${escapeHtml(String(result.ruleOrder))}</dd></div>
            <div class="tt-info-row"><dt>Target group</dt><dd>${escapeHtml(result.groupName)}</dd></div>
            <div class="tt-info-row"><dt>Assignment</dt><dd>${escapeHtml(metaLabel('routingStrategies', result.strategy, result.strategy || ''))}</dd></div>
            <div class="tt-info-row"><dt>Eligible members</dt><dd>${escapeHtml(String(result.eligibleMembers))}</dd></div>
          </dl>
          <p class="small text-body-secondary mb-0">${result.strategy === 'queue'
            ? 'The incident would be routed to the group queue and left unassigned.'
            : result.eligibleMembers > 0
              ? `The incident would be routed to ${escapeHtml(result.groupName)} and assigned to one active eligible member.`
              : 'No active eligible members are in the group, so it would stay in the group queue unassigned.'}</p>
        </div>`;
    } else {
      container.innerHTML = `<div class="alert alert-warning mb-0"><i class="bi bi-shuffle me-1" aria-hidden="true"></i>${escapeHtml(result && result.message ? result.message : 'No rule would match.')}</div>`;
    }
  }

  async function openTest() {
    let template;
    try {
      template = await dataSource.getForm('routing_test');
    } catch (error) {
      toast(error.message || 'Unable to load the routing test form.', { type: 'danger' });
      return;
    }
    const formId = `routing-test-${Date.now()}`;
    const controller = openModal({
      title: 'Test routing rules',
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<p class="text-body-secondary small mb-3">${escapeHtml(template.description || '')}</p><div data-form-host></div><div class="mt-3" data-result></div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="submit" form="' + formId + '" class="btn btn-primary" data-test-submit><i class="bi bi-shuffle me-1" aria-hidden="true"></i>Test routing</button>',
    });
    const resultEl = controller.el.querySelector('[data-result]');
    const submitBtn = controller.el.querySelector('[data-test-submit]');
    const renderer = new FormRenderer({
      form: template,
      meta: store.state.meta,
      permissions: store.state.permissions,
      formId,
      showSubmit: false,
      values: { category: '', priority: '', channel: '', keywords: '' },
      onSubmit: async (values) => {
        const result = await dataSource.testRouting(values);
        renderTestResult(resultEl, result);
      },
    });
    renderer.mount(controller.el.querySelector('[data-form-host]'));
    controller.el.addEventListener('tt:busy', (event) => {
      const busy = Boolean(event.detail && event.detail.busy);
      submitBtn.disabled = busy;
      submitBtn.innerHTML = busy
        ? '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Testing…'
        : '<i class="bi bi-shuffle me-1" aria-hidden="true"></i>Test routing';
    });
    controller.el.addEventListener('shown.bs.modal', () => renderer.focusFirst(), { once: true });
    controller.show();
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-rule') openCreate();
    else if (action === 'test-routing') openTest();
    else if (action === 'edit-rule') {
      const rule = findRule(button.dataset.ruleId);
      if (rule) openEdit(rule);
    } else if (action === 'delete-rule') {
      const rule = findRule(button.dataset.ruleId);
      if (rule) removeRule(rule);
    }
  });

  await loadRules();
}
