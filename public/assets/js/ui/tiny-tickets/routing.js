/**
 * Routing rules: ordered first-match rules evaluated when an incident is
 * created. Rules are managed through config/forms/routing_rule.json and can be
 * dry-run with the template-driven "Test routing" dialog.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { renderTableSkeleton, renderAlert, renderChip, renderCardHead } from '../components.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { openFormModal, openModal } from '../modal.js';
import { FormRenderer } from '../form-renderer.js';
import { toRuleRow } from '../../transformers/view-models.js';
import { metaLabel } from '../meta.js';
import { escapeHtml, badge, confirmDialog, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { t } from '../../i18n/messages.js';

export async function renderRoutingPage(navCtx) {
  const groups = store.list('groups');
  const hasActiveGroup = groups.some((group) => group.active !== false);

  const shell = renderShell({
    path: '/data/routing',
    title: t('pages.routing.title'),
    subtitle: t('pages.routing.subtitle'),
    actionsHtml: `
      <button type="button" class="btn btn-outline-secondary" data-action="test-routing"><i class="bi bi-shuffle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.routing.testRouting'))}</button>
      <button type="button" class="btn btn-primary" data-action="add-rule"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.routing.addRule'))}</button>`,
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-signpost-split", contentHtml: `<div>${escapeHtml(t('pages.routing.intro'))}</div>` })}
      ${!hasActiveGroup ? renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", role: "alert", contentHtml: `<div>${escapeHtml(t('pages.routing.noGroups'))}</div>` }) : ''}
      <section class="tt-card tt-table-card" aria-labelledby="rules-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-signpost-split" aria-hidden="true"></i>${escapeHtml(t('pages.routing.cardTitle', { tenant: store.state.tenant.name }))}`, subtitleHtml: escapeHtml(t('pages.routing.cardSubtitle')), headingId: "rules-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="rules-table-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  let rows = [];

  function renderTable() {
    const host = shell.app.querySelector('#rules-table-host');
    if (!host) return;
    host.innerHTML = `<table id="rules-table" aria-label="${escapeHtml(t('pages.routing.tableAria'))}"></table>`;
    initDataTable('#rules-table', {
      entityLabel: t('pages.routing.entity'),
      data: rows,
      pageSize: 10,
      pagination: rows.length > 10,
      searchPlaceholder: t('pages.routing.searchPlaceholder'),
      columns: [
        {
          field: 'order',
          title: t('pages.routing.colOrder'),
          sortable: true,
          width: 76,
          cell: { renderer: 'codePill', prefix: '#' },
        },
        {
          field: 'name',
          title: t('pages.routing.colRule'),
          sortable: true,
          cell: { renderer: 'mainSub', subField: 'description', subFallback: t('pages.routing.noDescription') },
        },
        {
          field: 'conditions',
          title: t('pages.routing.colConditions'),
          sortable: false,
          formatter: (value, row) => row.isCatchAll
            ? renderChip({ contentHtml: `<i class="bi bi-asterisk" aria-hidden="true"></i>${escapeHtml(t('pages.routing.catchAll'))}` })
            : `<div class="tt-conditions">${row.conditions.map((condition) => `${renderChip({ contentHtml: `<i class="bi ${escapeHtml(condition.icon)}" aria-hidden="true"></i>${escapeHtml(condition.label)}` })}`).join('')}</div><span class="tt-cell-sub">${escapeHtml(metaLabel('ruleMatchModes', row.match, row.match || ''))}</span>`,
        },
        {
          field: 'targetLabel',
          title: t('pages.routing.colRouteTo'),
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main">${escapeHtml(value)}</span><span class="tt-cell-sub">${escapeHtml(metaLabel('routingStrategies', row.strategy, row.strategy || ''))}</span>`,
        },
        {
          field: 'active',
          title: t('pages.routing.colStatus'),
          sortable: true,
          cell: { renderer: 'booleanBadge', trueLabel: t('pages.routing.active'), falseLabel: t('pages.routing.paused'), falseIcon: 'bi-pause-circle' },
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          formatter: (value, row) => `<span class="tt-row-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-rule" data-rule-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.routing.editAria', { name: row.name }))}" title="${escapeHtml(t('pages.routing.editTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-rule" data-rule-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.routing.deleteAria', { name: row.name }))}" title="${escapeHtml(t('pages.routing.deleteTitle'))}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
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
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.routing.unableLoad'));
    }
  }

  const findRule = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    const firstActiveGroup = groups.find((group) => group.active !== false);
    try {
      const created = await openFormModal({
        title: t('pages.routing.addModalTitle'),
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
        submitLabel: t('pages.routing.createSubmit'),
        busyLabel: t('pages.routing.createBusy'),
        onSubmit: async (values) => dataSource.createRoutingRule(values),
      });
      if (created) {
        if (created.pending) { toast(t('pages.routing.pendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.routing.createdToast', { name: created.name, order: created.order }), { type: 'success', title: t('pages.routing.createdTitle') }); await loadRules(); }
      }
    } catch (error) {
      toast(error.message || t('pages.routing.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') });
    }
  }

  async function openEdit(rule) {
    try {
      const updated = await openFormModal({
        title: t('pages.routing.editModalTitle', { name: rule.name }),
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
        submitLabel: t('pages.routing.saveSubmit'),
        busyLabel: t('pages.routing.saveBusy'),
        onSubmit: async (values) => dataSource.updateRoutingRule(rule.id, values),
      });
      if (updated) {
        if (updated.pending) { toast(t('pages.routing.pendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); }
        else { toast(t('pages.routing.savedToast', { name: updated.name }), { type: 'success', title: t('pages.routing.savedTitle') }); await loadRules(); }
      }
    } catch (error) {
      toast(error.message || t('pages.routing.saveFailedMessage'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
    }
  }

  async function removeRule(rule) {
    const confirmed = await confirmDialog({
      title: t('pages.routing.deleteConfirmTitle', { name: rule.name }),
      message: t('pages.routing.deleteConfirmMessage'),
      confirmLabel: t('pages.routing.deleteConfirmLabel'),
      variant: 'danger',
      iconName: 'bi-trash3',
    });
    if (!confirmed) return;
    try {
      const result = await dataSource.deleteRoutingRule(rule.id);
      if (result?.pending) { toast(t('pages.routing.pendingToast'), { type: 'info', title: t('pages.routing.pendingTitle'), delay: 6000 }); return; }
      toast(t('pages.routing.deletedToast', { name: rule.name }), { type: 'success', title: t('pages.routing.deletedTitle') });
      await loadRules();
    } catch (error) {
      toast(error.message || t('pages.routing.deleteFailedMessage'), { type: 'danger', title: t('pages.routing.deleteFailedTitle') });
    }
  }

  function renderTestResult(container, result) {
    if (result && result.matched) {
      container.innerHTML = `
        <div class="tt-rule-test-result">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <span class="fw-semibold"><i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i>${escapeHtml(t('pages.routing.ruleMatched'))}</span>
            ${badge(result.ruleName, 'primary', 'bi-signpost-split')}
          </div>
          <dl class="tt-info-list mb-3">
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.routing.evaluationOrder'))}</dt><dd>#${escapeHtml(String(result.ruleOrder))}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.routing.targetGroup'))}</dt><dd>${escapeHtml(result.groupName)}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.routing.assignment'))}</dt><dd>${escapeHtml(metaLabel('routingStrategies', result.strategy, result.strategy || ''))}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.routing.eligibleMembers'))}</dt><dd>${escapeHtml(String(result.eligibleMembers))}</dd></div>
          </dl>
          <p class="small text-body-secondary mb-0">${escapeHtml(result.strategy === 'queue'
            ? t('pages.routing.matchQueue')
            : result.eligibleMembers > 0
              ? t('pages.routing.matchAssigned', { group: result.groupName })
              : t('pages.routing.matchNoMembers'))}</p>
        </div>`;
    } else {
      container.innerHTML = renderAlert({ tone: "warning", icon: "bi-shuffle", role: "alert", className: "mb-0", contentHtml: `${escapeHtml(result?.messageCode === 'routing_no_match' ? t('pages.routing.noMatch') : (result && result.message ? result.message : t('pages.routing.noMatch')))}` });
    }
  }

  async function openTest() {
    let template;
    try {
      template = await dataSource.getForm('routing_test');
    } catch (error) {
      toast(error.message || t('pages.routing.testFormFailed'), { type: 'danger' });
      return;
    }
    const formId = `routing-test-${Date.now()}`;
    const controller = openModal({
      title: t('pages.routing.testModalTitle'),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<p class="text-body-secondary small mb-3">${escapeHtml(template.description || '')}</p><div data-form-host></div><div class="mt-3" data-result></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button><button type="submit" form="${formId}" class="btn btn-primary" data-test-submit><i class="bi bi-shuffle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.routing.testRouting'))}</button>`,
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
        ? `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.routing.testing'))}`
        : `<i class="bi bi-shuffle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.routing.testRouting'))}`;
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
