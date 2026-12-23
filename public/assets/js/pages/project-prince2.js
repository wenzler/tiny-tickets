/**
 * PRINCE2 v7 governance overlay for a Scope Crepe project: tailoring,
 * principles, roles, tolerances, management products, registers, process
 * ceremonies and auditable board/stage/exception decisions.
 */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { openModal } from '../ui/modal.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import { initDataTable } from '../ui/table.js';
import { projectHeaderHtml, emptyBlock, formatDate } from '../ui/project-widgets.js';
import { renderDecoration } from '../ui/decoration.js';
import { prince2StatusBadge } from '../ui/decorators/projects.js';
import { priorityBadge } from '../ui/decorators/operations.js';
import { metaLabel } from '../ui/meta.js';
import { renderAlert, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

function label(value) {
  return String(value || '').replace(/_/g, ' ');
}

function toleranceMessage(tol) {
  if (!tol) return '';
  if (tol.status === 'exceeded') {
    const diff = Math.round((Number(tol.actual || 0) - Number(tol.threshold || 0)) * 100) / 100;
    return t('pages.projectPrince2.toleranceExceeded', { label: tol.label || tol.id, diff, unit: tol.unit ? ` ${tol.unit}` : '' });
  }
  if (tol.status === 'warning') return t('pages.projectPrince2.toleranceWarning', { label: tol.label || tol.id });
  return '';
}

function optionList(options, selected, emptyLabel = '') {
  const rows = [];
  if (emptyLabel !== null && emptyLabel !== undefined) rows.push(`<option value="">${escapeHtml(emptyLabel)}</option>`);
  return rows.concat((options || []).map((o) => {
    const value = String(o.id ?? o.value ?? '');
    const text = String(o.name ?? o.label ?? value);
    return `<option value="${escapeHtml(value)}"${value === String(selected ?? '') ? ' selected' : ''}>${escapeHtml(text)}</option>`;
  })).join('');
}

function selectedValues(select) {
  return select ? Array.from(select.selectedOptions).map((o) => o.value).filter(Boolean) : [];
}

function modalField(labelText, inputHtml, help = '', col = 6) {
  return `<div class="col-md-${col}"><label class="form-label fw-semibold small">${escapeHtml(labelText)}</label>${inputHtml}${help ? `<div class="form-text">${escapeHtml(help)}</div>` : ''}</div>`;
}

export async function renderProjectPrince2Page(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getPrince2Governance(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectPrince2.unableLoad'), notFoundLabel: t('pages.projectPrince2.entityProject'), backHref: '#/projects', backLabel: t('pages.projectPrince2.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const shell = renderShell({
    path: '/projects',
    title: t('pages.projectPrince2.pageTitle', { name: data.project.name }),
    subtitle: t('pages.projectPrince2.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(data.project.id)}"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>${escapeHtml(t('shell.overview'))}</a>`,
    contentHtml: '',
  });
  renderProjectSidebar(shell, data.project, 'prince2', {});

  function configLabel(list, idValue, fallback = '') {
    const found = (list || []).find((item) => String(item.id ?? item) === String(idValue));
    return found ? String(found.label ?? found) : (fallback || label(idValue));
  }

  function renderPage() {
    const project = data.project;
    const permissions = data.permissions || {};
    const hasAccessMap = Boolean(data.access && typeof data.access === 'object' && !Array.isArray(data.access));
    const fallback = { capabilityFallback: ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] };
    const canManage = hasAccessMap ? canOperation('prince2_governance', 'manage', data) : Boolean(permissions.canManage);
    const canEdit = hasAccessMap ? canOperation('prince2_governance', 'edit', data) : Boolean(permissions.canEdit);
    const canDecide = hasAccessMap ? canOperation('prince2_governance', 'decide', data) : Boolean(permissions.canDecide);
    const decisionCanDecide = (decision) => !archived && (decision?.access ? canOperation('prince2_decision', 'decide', decision) : canDecide);
    const productCanEdit = (row) => canEdit && !archived && (!row?.access || canOperation('prince2_product', 'update', row));
    const productCanDelete = (row) => canEdit && !archived && (!row?.access || canOperation('prince2_product', 'delete', row));
    const registerCanEdit = (row) => canEdit && !archived && (!row?.access || canOperation('prince2_register', 'update', row));
    const registerCanDelete = (row) => canEdit && !archived && (!row?.access || canOperation('prince2_register', 'delete', row));
    const productActions = (row) => {
      const edit = productCanEdit(row);
      const del = productCanDelete(row);
      if (!edit && !del) return '';
      return `<span class="tt-row-actions">${edit ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-prince2-product" data-product-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.projectPrince2.editNamed', { name: row.title }))}" title="${escapeHtml(t('pages.projectPrince2.editTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}${del ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-prince2-product" data-product-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.projectPrince2.deleteNamed', { name: row.title }))}" title="${escapeHtml(t('pages.projectPrince2.deleteTitle'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}</span>`;
    };
    const registerActions = (row) => {
      const edit = registerCanEdit(row);
      const del = registerCanDelete(row);
      if (!edit && !del) return '';
      return `<span class="tt-row-actions">${edit ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-prince2-register" data-register-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.projectPrince2.editNamed', { name: row.reference || row.title }))}" title="${escapeHtml(t('pages.projectPrince2.editTitle'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}${del ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-prince2-register" data-register-id="${escapeHtml(row.id)}" aria-label="${escapeHtml(t('pages.projectPrince2.deleteNamed', { name: row.reference || row.title }))}" title="${escapeHtml(t('pages.projectPrince2.deleteTitle'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>` : ''}</span>`;
    };
    const summary = data.summary || {};
    const config = data.config || {};
    const archived = Boolean(project.archived);
    const escalations = data.escalations || [];
    const products = data.products || [];
    const registers = data.registers || [];
    const decisions = data.decisions || [];
    const processes = data.processes || [];
    const roleCards = (data.roles || []).map((role) => `<div class="tt-card mb-3" data-prince2-role="${escapeHtml(role.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
          <strong>${escapeHtml(role.label)}</strong>
          ${role.isBoard ? badge(t('pages.projectPrince2.roleBoard'), 'primary', 'bi-people-fill') : badge(t('pages.projectPrince2.roleManagementTeam'), 'secondary', 'bi-person')}
        </div>
        <div class="small ${role.assigned ? 'fw-semibold' : 'text-body-secondary'} mb-1">${role.assigned ? escapeHtml(role.userName || role.userId) : escapeHtml(t('pages.projectPrince2.unassigned'))}</div>
        <div class="small text-body-secondary mb-2">${escapeHtml(role.description || '')}</div>
        <ul class="small mb-0 ps-3">${(role.responsibilities || []).map((r) => `<li>${escapeHtml(r)}</li>`).join('')}</ul>
      </div>
    </div>`).join('');
    const toleranceCards = (data.tolerances || []).map((tol) => `<div class="tt-card mb-3" data-prince2-tolerance="${escapeHtml(tol.id)}" data-tolerance-status="${escapeHtml(tol.status)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
          <strong>${escapeHtml(tol.label)}</strong>
          ${renderDecoration(prince2StatusBadge('tolerance', tol.status))}
        </div>
        <div class="small">${escapeHtml(t('pages.projectPrince2.actualLabel'))} <strong>${escapeHtml(String(tol.actual))}</strong> / ${escapeHtml(t('pages.projectPrince2.thresholdLabel'))} <strong>${escapeHtml(String(tol.threshold))}</strong> ${escapeHtml(tol.unit || '')}</div>
        ${tol.baseline !== null && tol.baseline !== undefined ? `<div class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.baselineValue', { value: tol.baseline }))}</div>` : ''}
        ${toleranceMessage(tol) ? `<div class="small mt-1 ${tol.status === 'exceeded' ? 'text-danger' : 'text-warning-emphasis'}">${escapeHtml(toleranceMessage(tol))}</div>` : ''}
      </div>
    </div>`).join('');
    const processCards = processes.map((proc) => `<div class="col-md-6 col-xl-4" data-prince2-process="${escapeHtml(proc.id)}">
      <div class="tt-insight-card h-100">
        <div class="fw-semibold mb-1">${escapeHtml(proc.label || proc.id)}</div>
        <div class="small text-body-secondary mb-2">${escapeHtml(proc.description || '')}</div>
        <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=${encodeURIComponent(proc.ceremonyId || '')}"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.openProcessCeremony'))}</a>
      </div>
    </div>`).join('');
    const decisionCards = decisions.map((decision) => `<div class="tt-card mb-3" data-prince2-decision="${escapeHtml(decision.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <strong>${escapeHtml(decision.title)}</strong>
          ${renderDecoration(prince2StatusBadge('decision', decision.status))}
          ${badge(configLabel(config.decisionTypes, decision.type), 'info')}
          ${decision.toleranceStatus === 'exceeded' ? badge(t('pages.projectPrince2.toleranceExceededBadge'), 'danger', 'bi-exclamation-octagon') : badge(t('pages.projectPrince2.withinToleranceBadge'), 'success', 'bi-check-circle')}
        </div>
        <div class="small text-body-secondary mb-2">${escapeHtml(configLabel(config.processes, decision.type, label(decision.type)))}${decision.stage ? ` - ${escapeHtml(decision.stage)}` : ''} - ${escapeHtml(t('pages.projectPrince2.proposedBy', { name: decision.requestedByName || decision.requestedBy || t('pages.projectPrince2.unknown') }))}${decision.requestedAt ? ` ${escapeHtml(t('pages.projectPrince2.proposedOn', { date: String(decision.requestedAt).slice(0, 10) }))}` : ''}</div>
        ${decision.context ? `<p class="small mb-2">${escapeHtml(decision.context)}</p>` : ''}
        ${decision.decidedAt ? renderAlert({ tone: decision.status === 'approved' ? 'success' : decision.status === 'rejected' ? 'danger' : 'secondary', icon: null, className: 'mb-2', contentHtml: `<strong>${escapeHtml(label(decision.status))}</strong> ${escapeHtml(t('pages.projectPrince2.decidedBy', { name: decision.decidedByName || decision.decidedBy || t('pages.projectPrince2.unknown') }))} ${escapeHtml(t('pages.projectPrince2.decidedOn', { date: `${String(decision.decidedAt).replace('T', ' ').slice(0, 16)} UTC` }))}${decision.rationale ? ` - ${escapeHtml(decision.rationale)}` : ''}` }) : ''}
        ${decision.status === 'pending' && !archived ? (decisionCanDecide(decision)
          ? `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-success" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="approve"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.approve'))}</button><button type="button" class="btn btn-sm btn-outline-danger" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="reject"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.reject'))}</button><button type="button" class="btn btn-sm btn-outline-secondary" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="defer"><i class="bi bi-pause-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.defer'))}</button></div>`
          : `<div class="small text-body-secondary" data-prince2-awaiting-board><i class="bi bi-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.awaitingBoardDecision'))}</div>`)
          : ''}
        <details class="small mt-2"><summary>${escapeHtml(t('pages.projectPrince2.auditTrailSummary'))}</summary><div class="mt-1 text-body-secondary">${(decision.events || []).map((ev) => `<div>${escapeHtml(String(ev.at || '').slice(0, 19).replace('T', ' '))} - ${escapeHtml(ev.summary || ev.type || '')}</div>`).join('') || escapeHtml(t('pages.projectPrince2.noEvents'))}</div></details>
      </div>
    </div>`).join('');

    shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'overview')}
      ${archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectPrince2.archivedBanner')) }) : ''}
      <div data-prince2-workspace data-prince2-project="${escapeHtml(project.id)}">
        ${escalations.length ? `${renderAlert({ tone: "danger", icon: null, role: "alert", dataAttrs: {"data-prince2-escalations": ""}, contentHtml: `<strong><i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.escalationRequired'))}</strong><ul class="mb-0 mt-1">${escalations.map((tol) => `<li>${escapeHtml(tol.label)}: ${escapeHtml(toleranceMessage(tol) || t('pages.projectPrince2.actualExceeds', { actual: tol.actual, threshold: tol.threshold }))}</li>`).join('')}</ul>` })}` : ''}
        <div class="row g-3 mb-4">
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.projectPrince2.statProducts'))}</span><span class="tt-stat-icon"><i class="bi bi-file-earmark-text"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.products || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.projectPrince2.statProductsHint', { baselined: summary.productsByStatus?.baselined || 0, approved: summary.productsByStatus?.approved || 0 }))}</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.projectPrince2.statRegisters'))}</span><span class="tt-stat-icon"><i class="bi bi-journal-check"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.registers || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.projectPrince2.statRegistersHint', { highRisks: summary.highRisks || 0, openIssues: summary.openIssues || 0 }))}</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.projectPrince2.statTolerances'))}</span><span class="tt-stat-icon"><i class="bi bi-speedometer2"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.exceededTolerances || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.projectPrince2.statTolerancesHint', { warning: summary.warningTolerances || 0, total: (data.tolerances || []).length }))}</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.projectPrince2.statPendingDecisions'))}</span><span class="tt-stat-icon"><i class="bi bi-signpost-split"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.pendingDecisions || 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.projectPrince2.statPendingDecisionsHint'))}</div></div></div>
        </div>

        <section class="tt-card mb-4" aria-labelledby="prince2-tailoring-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.tailoringTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.tailoringSubtitle', { approach: metaLabel('projectTypes', project.type, project.type || '') })), actionsHtml: `${canManage && !archived ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-prince2-settings"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.editSettings'))}</button>` : ''}`, headingId: "prince2-tailoring-title" })}
          <div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 mb-3">
              ${badge(t('pages.projectPrince2.badgeApproach', { approach: metaLabel('projectTypes', project.type, project.type || '') }), 'primary', 'bi-kanban')}
              ${badge(t('pages.projectPrince2.badgeSize', { size: configLabel(config.tailoringSizes, data.tailoring?.size) }), 'info', 'bi-aspect-ratio')}
              ${badge(t('pages.projectPrince2.badgeEnvironment', { environment: configLabel(config.environments, data.tailoring?.environment) }), 'secondary', 'bi-globe')}
              ${badge(t('pages.projectPrince2.badgeCurrency', { currency: project.currency || 'EUR' }), 'secondary', 'bi-cash-coin')}
            </div>
            ${data.tailoring?.notes ? `<p class="small mb-3">${escapeHtml(data.tailoring.notes)}</p>` : ''}
            <div class="d-flex flex-wrap gap-2" data-prince2-principles>${(data.principles || []).map((p) => badge(p.tailored ? p.label : t('pages.projectPrince2.principleNotTailored', { label: p.label }), p.tailored ? 'success' : 'secondary', p.tailored ? 'bi-check-circle' : 'bi-circle')).join('')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-processes-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.processesTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.processesSubtitle')), headingId: "prince2-processes-title" })}
          <div class="tt-card-body"><div class="row g-3" data-prince2-processes>${processCards || `<div class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.processesEmpty'))}</div>`}</div></div>
        </section>

        <div class="row g-4">
          <div class="col-xl-6">
            <section class="tt-card mb-4" aria-labelledby="prince2-roles-title">
              ${renderCardHead({ titleHtml: `<i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.rolesTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.rolesSubtitle')), headingId: "prince2-roles-title" })}
              <div class="tt-card-body" data-prince2-roles>${roleCards || `<div class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.rolesEmpty'))}</div>`}</div>
            </section>
          </div>
          <div class="col-xl-6">
            <section class="tt-card mb-4" aria-labelledby="prince2-tolerances-title">
              ${renderCardHead({ titleHtml: `<i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.tolerancesTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.tolerancesSubtitle')), headingId: "prince2-tolerances-title" })}
              <div class="tt-card-body" data-prince2-tolerances>${toleranceCards || `<div class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.tolerancesEmpty'))}</div>`}</div>
            </section>
          </div>
        </div>

        <section class="tt-card mb-4" aria-labelledby="prince2-products-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.productsTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.productsSubtitle')), actionsHtml: `${canEdit && !archived ? `<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-product"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.newProduct'))}</button>` : ''}`, headingId: "prince2-products-title" })}
          <div class="tt-card-body tt-card-body-flush" data-prince2-products>
            ${products.length ? `<table id="prince2-products-table" aria-label="${escapeHtml(t('pages.projectPrince2.productsTableAria'))}"></table>` : emptyBlock('bi-file-earmark-plus', t('pages.projectPrince2.productsEmptyTitle'), t('pages.projectPrince2.productsEmptyMessage'))}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-registers-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-journal-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.registersTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.registersSubtitle')), actionsHtml: `${canEdit && !archived ? `<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-register"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.newRegisterEntry'))}</button>` : ''}`, headingId: "prince2-registers-title" })}
          <div class="tt-card-body tt-card-body-flush" data-prince2-registers>
            ${registers.length ? `<table id="prince2-registers-table" aria-label="${escapeHtml(t('pages.projectPrince2.registersTableAria'))}"></table>` : emptyBlock('bi-journal-plus', t('pages.projectPrince2.registersEmptyTitle'), t('pages.projectPrince2.registersEmptyMessage'))}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-decisions-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-signpost-split me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.decisionsTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPrince2.decisionsSubtitle')), actionsHtml: `${canEdit && !archived ? `<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-decision"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.proposeDecision'))}</button>` : ''}`, headingId: "prince2-decisions-title" })}
          <div class="tt-card-body" data-prince2-decisions>${decisionCards || emptyBlock('bi-signpost', t('pages.projectPrince2.decisionsEmptyTitle'), t('pages.projectPrince2.decisionsEmptyMessage'))}</div>
        </section>

        <section class="tt-card" aria-labelledby="prince2-events-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPrince2.eventsTitle'))}`, headingId: "prince2-events-title" })}
          <div class="tt-card-body" data-prince2-events>${(data.events || []).length ? `<div class="tt-list-tight">${(data.events || []).slice(0, 12).map((ev) => `<div class="border-bottom py-2 small"><span class="text-body-secondary">${escapeHtml(String(ev.at || '').replace('T', ' ').slice(0, 19))} UTC</span> - <strong>${escapeHtml(ev.summary || ev.type || '')}</strong> <span class="text-body-secondary">${escapeHtml(t('pages.projectPrince2.eventBy', { name: ev.byName || ev.by || t('pages.projectPrince2.system') }))}</span></div>`).join('')}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.eventsEmpty'))}</div>`}</div>
        </section>
      </div>`;

    if (products.length) {
      initDataTable('#prince2-products-table', {
        data: products,
        entityLabel: t('pages.projectPrince2.productsEntity'),
        searchPlaceholder: t('pages.projectPrince2.productsSearchPlaceholder'),
        pagination: products.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-prince2-product': row.id }),
        onRowClick: (row) => (productCanEdit(row) ? openProductEditor(row) : null),
        columns: [
          { field: 'type', title: t('pages.projectPrince2.type'), sortable: true, formatter: (v, p) => badge(configLabel(config.productTypes, p.type), 'info', 'bi-file-earmark-text') },
          {
            field: 'title', title: t('pages.projectPrince2.product'), sortable: true,
            formatter: (v, p) => `<strong>${escapeHtml(p.title)}</strong>${p.stage ? `<div class="tt-cell-sub">${escapeHtml(p.stage)}</div>` : ''}${p.content ? `<div class="small text-body-secondary">${escapeHtml(String(p.content).slice(0, 120))}${String(p.content).length > 120 ? '...' : ''}</div>` : ''}`,
          },
          { field: 'status', title: t('pages.projectPrince2.status'), sortable: true, formatter: (v, p) => `${renderDecoration(prince2StatusBadge('product', p.status, label(p.status)))}<div class="tt-cell-sub">v${escapeHtml(String(p.version ?? 1))}</div>` },
          { field: 'ownerName', title: t('pages.projectPrince2.owner'), sortable: true, formatter: (v, p) => (p.ownerName ? escapeHtml(p.ownerName) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectPrince2.unassigned'))}</span>`) },
          {
            field: 'dueDate', title: t('pages.projectPrince2.linkedDue'), sortable: true,
            formatter: (v, p) => `<span class="small">${p.dueDate ? escapeHtml(t('pages.projectPrince2.dueOn', { date: p.dueDate })) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectPrince2.noDueDate'))}</span>`}</span><div class="tt-cell-sub">${escapeHtml(t('pages.projectPrince2.linkedCounts', { workItems: (p.linkedWorkItemIds || []).length, sprints: (p.linkedSprintIds || []).length }))}</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right',
            formatter: (v, p) => productActions(p),
          },
        ],
      });
    }
    if (registers.length) {
      initDataTable('#prince2-registers-table', {
        data: registers,
        entityLabel: t('pages.projectPrince2.registersEntity'),
        searchPlaceholder: t('pages.projectPrince2.registersSearchPlaceholder'),
        pagination: registers.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-prince2-register': row.id, ...(row.severity === 'high' || row.severity === 'critical' ? {} : {}) }),
        onRowClick: (row) => (registerCanEdit(row) ? openRegisterEditor(row) : null),
        columns: [
          { field: 'registerType', title: t('pages.projectPrince2.register'), sortable: true, formatter: (v, r) => badge(configLabel(config.registerTypes, r.registerType), 'info', 'bi-journal') },
          {
            field: 'reference', title: t('pages.projectPrince2.entry'), sortable: true,
            formatter: (v, r) => `<span class="tt-mono small">${escapeHtml(r.reference || '')}</span><div class="fw-semibold">${escapeHtml(r.title)}</div>${r.description ? `<div class="small text-body-secondary">${escapeHtml(String(r.description).slice(0, 120))}${String(r.description).length > 120 ? '...' : ''}</div>` : ''}`,
          },
          {
            field: 'status', title: t('pages.projectPrince2.statusPriority'), sortable: true,
            formatter: (v, r) => `${renderDecoration(prince2StatusBadge('register', r.status, label(r.status)))} ${renderDecoration(priorityBadge(r.priority))}${r.severity ? `<div class="tt-cell-sub">${escapeHtml(t('pages.projectPrince2.severityLabel', { severity: r.severity }))}${r.likelihood ? ` - L${escapeHtml(String(r.likelihood))}` : ''}</div>` : ''}`,
          },
          { field: 'ownerName', title: t('pages.projectPrince2.ownerDue'), sortable: true, formatter: (v, r) => `${r.ownerName ? escapeHtml(r.ownerName) : `<span class="text-body-secondary">${escapeHtml(t('pages.projectPrince2.unassigned'))}</span>`}<div class="tt-cell-sub">${r.dueDate ? escapeHtml(t('pages.projectPrince2.dueOn', { date: r.dueDate })) : escapeHtml(t('pages.projectPrince2.noDueDate'))}</div>` },
          {
            field: 'plannedValue', title: t('pages.projectPrince2.valueLinks'), sortable: true,
            formatter: (v, r) => `${r.plannedValue !== null && r.plannedValue !== undefined ? `<div class="small">${escapeHtml(t('pages.projectPrince2.planValue', { value: r.plannedValue }))}${r.actualValue !== null && r.actualValue !== undefined ? ` - ${escapeHtml(t('pages.projectPrince2.actualValue', { value: r.actualValue }))}` : ''}</div>` : ''}<div class="tt-cell-sub">${r.linkedWorkItemId ? escapeHtml(t('pages.projectPrince2.linkWorkItem')) : ''}${r.linkedProductId ? ` - ${escapeHtml(t('pages.projectPrince2.linkProduct'))}` : ''}${r.linkedTicketId ? ` - ${escapeHtml(t('pages.projectPrince2.linkIncident'))}` : ''}${r.linkedChangeId ? ` - ${escapeHtml(t('pages.projectPrince2.linkChange'))}` : ''}${r.linkedReleaseId ? ` - ${escapeHtml(t('pages.projectPrince2.linkRelease'))}` : ''}${!r.linkedWorkItemId && !r.linkedProductId && !r.linkedTicketId && !r.linkedChangeId && !r.linkedReleaseId ? escapeHtml(t('pages.projectPrince2.noLinks')) : ''}</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right',
            formatter: (v, r) => registerActions(r),
          },
        ],
      });
    }
  }

  function openProductEditor(product = null) {
    const editing = Boolean(product);
    const config = data.config || {};
    const options = data.options || {};
    const selectedWorkItems = new Set(product?.linkedWorkItemIds || []);
    const selectedSprints = new Set(product?.linkedSprintIds || []);
    const selectedProducts = new Set(product?.linkedProductIds || []);
    const modal = openModal({
      title: editing ? t('pages.projectPrince2.editNamed', { name: product.title }) : t('pages.projectPrince2.newProductModalTitle'),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-product-form>
        ${modalField(t('pages.projectPrince2.productType'), `<select class="form-select" name="type">${optionList(config.productTypes, product?.type || 'pid', null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.status'), `<select class="form-select" name="status">${optionList((config.productStatuses || []).map((s) => ({ id: s, label: label(s) })), product?.status || 'draft', null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.title'), `<input class="form-control" name="title" required maxlength="200" value="${escapeHtml(product?.title || '')}">`, '', 12)}
        ${modalField(t('pages.projectPrince2.owner'), `<select class="form-select" name="ownerId">${optionList(options.users, product?.ownerId || '', t('pages.projectPrince2.unassigned'))}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.stageMilestone'), `<input class="form-control" name="stage" maxlength="120" value="${escapeHtml(product?.stage || '')}">`, '', 6)}
        ${modalField(t('pages.projectPrince2.dueDate'), `<input class="form-control" type="date" name="dueDate" value="${escapeHtml(product?.dueDate || '')}">`, '', 6)}
        ${modalField(t('pages.projectPrince2.contentDescription'), `<textarea class="form-control" name="content" rows="4" maxlength="10000">${escapeHtml(product?.content || '')}</textarea>`, '', 12)}
        ${modalField(t('pages.projectPrince2.linkedWorkItems'), `<select class="form-select" name="linkedWorkItemIds" multiple size="4">${optionList((options.workItems || []).map((i) => ({ id: i.id, label: `${i.reference} - ${i.title}` })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedWorkItems.has(val) ? ' selected' : ''}>`)}</select>`, t('pages.projectPrince2.multiSelectHelp'), 6)}
        ${modalField(t('pages.projectPrince2.linkedSprints'), `<select class="form-select" name="linkedSprintIds" multiple size="4">${optionList((options.sprints || []).map((s) => ({ id: s.id, label: `${s.name} (${s.status})` })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedSprints.has(val) ? ' selected' : ''}>`)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.linkedProducts'), `<select class="form-select" name="linkedProductIds" multiple size="3">${optionList((options.products || []).filter((p) => p.id !== product?.id).map((p) => ({ id: p.id, label: p.title })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedProducts.has(val) ? ' selected' : ''}>`)}</select>`, '', 12)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.projectPrince2.cancel'))}</button><button type="button" class="btn btn-primary" data-prince2-save>${escapeHtml(t('pages.projectPrince2.saveProduct'))}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const form = modal.el.querySelector('[data-prince2-product-form]');
      const payload = {
        type: form.querySelector('[name="type"]').value,
        status: form.querySelector('[name="status"]').value,
        title: form.querySelector('[name="title"]').value.trim(),
        ownerId: form.querySelector('[name="ownerId"]').value,
        stage: form.querySelector('[name="stage"]').value.trim(),
        dueDate: form.querySelector('[name="dueDate"]').value,
        content: form.querySelector('[name="content"]').value,
        linkedWorkItemIds: selectedValues(form.querySelector('[name="linkedWorkItemIds"]')),
        linkedSprintIds: selectedValues(form.querySelector('[name="linkedSprintIds"]')),
        linkedProductIds: selectedValues(form.querySelector('[name="linkedProductIds"]')),
      };
      save.disabled = true;
      try {
        if (editing) await dataSource.updatePrince2Product(id, product.id, payload);
        else await dataSource.createPrince2Product(id, payload);
        modal.hide();
        toast(t('pages.projectPrince2.productSavedToast', { title: payload.title }), { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || t('pages.projectPrince2.saveProductFailed'), { type: 'danger', title: t('pages.projectPrince2.productEntity') });
      }
    });
    modal.show();
  }

  function openRegisterEditor(entry = null) {
    const editing = Boolean(entry);
    const config = data.config || {};
    const options = data.options || {};
    const modal = openModal({
      title: editing ? t('pages.projectPrince2.editNamed', { name: entry.reference || entry.title }) : t('pages.projectPrince2.newRegisterEntry'),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-register-form>
        ${modalField(t('pages.projectPrince2.register'), `<select class="form-select" name="registerType">${optionList(config.registerTypes, entry?.registerType || 'risk', null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.status'), `<select class="form-select" name="status">${optionList((config.registerStatuses || []).map((s) => ({ id: s, label: label(s) })), entry?.status || 'open', null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.reference'), `<input class="form-control" name="reference" maxlength="40" placeholder="${escapeHtml(t('pages.projectPrince2.referencePlaceholder'))}" value="${escapeHtml(entry?.reference || '')}">`, '', 4)}
        ${modalField(t('pages.projectPrince2.title'), `<input class="form-control" name="title" required maxlength="200" value="${escapeHtml(entry?.title || '')}">`, '', 8)}
        ${modalField(t('pages.projectPrince2.description'), `<textarea class="form-control" name="description" rows="3" maxlength="5000">${escapeHtml(entry?.description || '')}</textarea>`, '', 12)}
        ${modalField(t('pages.projectPrince2.priority'), `<select class="form-select" name="priority">${optionList((config.priorities || []).map((p) => ({ id: p, label: label(p) })), entry?.priority || 'medium', null)}</select>`, '', 4)}
        ${modalField(t('pages.projectPrince2.severity'), `<select class="form-select" name="severity">${optionList((config.priorities || []).map((p) => ({ id: p, label: label(p) })), entry?.severity || '', t('pages.projectPrince2.notSet'))}</select>`, '', 4)}
        ${modalField(t('pages.projectPrince2.likelihood'), `<input class="form-control" type="number" min="1" max="5" name="likelihood" value="${escapeHtml(entry?.likelihood ?? '')}">`, '', 4)}
        ${modalField(t('pages.projectPrince2.owner'), `<select class="form-select" name="ownerId">${optionList(options.users, entry?.ownerId || '', t('pages.projectPrince2.unassigned'))}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.dueDate'), `<input class="form-control" type="date" name="dueDate" value="${escapeHtml(entry?.dueDate || '')}">`, '', 6)}
        ${modalField(t('pages.projectPrince2.plannedValue'), `<input class="form-control" type="number" step="0.01" min="0" name="plannedValue" value="${escapeHtml(entry?.plannedValue ?? '')}">`, t('pages.projectPrince2.plannedValueHelp'), 6)}
        ${modalField(t('pages.projectPrince2.actualValue'), `<input class="form-control" type="number" step="0.01" min="0" name="actualValue" value="${escapeHtml(entry?.actualValue ?? '')}">`, '', 6)}
        ${modalField(t('pages.projectPrince2.linkedProduct'), `<select class="form-select" name="linkedProductId">${optionList(options.products, entry?.linkedProductId || '', t('pages.projectPrince2.none'))}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.linkedWorkItem'), `<select class="form-select" name="linkedWorkItemId">${optionList((options.workItems || []).map((i) => ({ id: i.id, label: `${i.reference} - ${i.title}` })), entry?.linkedWorkItemId || '', t('pages.projectPrince2.none'))}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.linkedSprint'), `<select class="form-select" name="linkedSprintId">${optionList((options.sprints || []).map((s) => ({ id: s.id, label: `${s.name} (${s.status})` })), entry?.linkedSprintId || '', t('pages.projectPrince2.none'))}</select>`, '', 6)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.projectPrince2.cancel'))}</button><button type="button" class="btn btn-primary" data-prince2-save>${escapeHtml(t('pages.projectPrince2.saveRegisterEntry'))}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const form = modal.el.querySelector('[data-prince2-register-form]');
      const number = (name) => {
        const v = form.querySelector(`[name="${name}"]`).value;
        return v === '' ? null : Number(v);
      };
      const payload = {
        registerType: form.querySelector('[name="registerType"]').value,
        status: form.querySelector('[name="status"]').value,
        reference: form.querySelector('[name="reference"]').value.trim(),
        title: form.querySelector('[name="title"]').value.trim(),
        description: form.querySelector('[name="description"]').value.trim(),
        priority: form.querySelector('[name="priority"]').value,
        severity: form.querySelector('[name="severity"]').value,
        likelihood: number('likelihood'),
        ownerId: form.querySelector('[name="ownerId"]').value,
        dueDate: form.querySelector('[name="dueDate"]').value,
        plannedValue: number('plannedValue'),
        actualValue: number('actualValue'),
        linkedProductId: form.querySelector('[name="linkedProductId"]').value,
        linkedWorkItemId: form.querySelector('[name="linkedWorkItemId"]').value,
        linkedSprintId: form.querySelector('[name="linkedSprintId"]').value,
      };
      save.disabled = true;
      try {
        if (editing) await dataSource.updatePrince2RegisterEntry(id, entry.id, payload);
        else await dataSource.createPrince2RegisterEntry(id, payload);
        modal.hide();
        toast(t('pages.projectPrince2.registerEntrySavedToast', { title: payload.title }), { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || t('pages.projectPrince2.saveRegisterEntryFailed'), { type: 'danger', title: t('pages.projectPrince2.register') });
      }
    });
    modal.show();
  }

  function openDecisionEditor() {
    const config = data.config || {};
    const modal = openModal({
      title: t('pages.projectPrince2.proposeDecisionTitle'),
      size: 'modal-lg',
      bodyHtml: `<form class="row g-3" data-prince2-decision-form>
        ${modalField(t('pages.projectPrince2.decisionType'), `<select class="form-select" name="type">${optionList(config.decisionTypes, 'stage_gate', null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.stageMilestone'), `<input class="form-control" name="stage" maxlength="120" placeholder="${escapeHtml(t('pages.projectPrince2.stagePlaceholder'))}">`, '', 6)}
        ${modalField(t('pages.projectPrince2.title'), `<input class="form-control" name="title" required maxlength="200">`, '', 12)}
        ${modalField(t('pages.projectPrince2.contextAndRequest'), `<textarea class="form-control" name="context" rows="4" maxlength="5000"></textarea>`, t('pages.projectPrince2.decisionContextHelp'), 12)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.projectPrince2.cancel'))}</button><button type="button" class="btn btn-primary" data-prince2-save>${escapeHtml(t('pages.projectPrince2.proposeDecision'))}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const form = modal.el.querySelector('[data-prince2-decision-form]');
      const payload = {
        type: form.querySelector('[name="type"]').value,
        stage: form.querySelector('[name="stage"]').value.trim(),
        title: form.querySelector('[name="title"]').value.trim(),
        context: form.querySelector('[name="context"]').value.trim(),
      };
      save.disabled = true;
      try {
        await dataSource.createPrince2Decision(id, payload);
        modal.hide();
        toast(t('pages.projectPrince2.decisionProposedToast', { title: payload.title }), { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || t('pages.projectPrince2.proposeDecisionFailed'), { type: 'danger', title: t('pages.projectPrince2.decisionEntity') });
      }
    });
    modal.show();
  }

  function openDecisionAction(decision, action) {
    const actionLabel = action === 'approve' ? t('pages.projectPrince2.approve') : action === 'reject' ? t('pages.projectPrince2.reject') : t('pages.projectPrince2.defer');
    const modal = openModal({
      title: t('pages.projectPrince2.decisionActionTitle', { action: actionLabel, title: decision.title }),
      size: 'modal-lg',
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.projectPrince2.finalSnapshotNote'))}</p>
        <label class="form-label fw-semibold small" for="prince2-rationale">${escapeHtml(t(action === 'reject' ? 'pages.projectPrince2.rationaleRequired' : 'pages.projectPrince2.rationale'))}</label>
        <textarea class="form-control" id="prince2-rationale" rows="4" maxlength="5000"></textarea>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.projectPrince2.cancel'))}</button><button type="button" class="btn btn-${action === 'reject' ? 'danger' : action === 'approve' ? 'success' : 'secondary'}" data-prince2-save>${escapeHtml(actionLabel)}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const rationale = modal.el.querySelector('#prince2-rationale').value.trim();
      if (action === 'reject' && !rationale) {
        toast(t('pages.projectPrince2.rejectionReasonRequired'), { type: 'warning', title: t('pages.projectPrince2.rationaleRequiredTitle') });
        return;
      }
      save.disabled = true;
      try {
        await dataSource.decidePrince2Decision(id, decision.id, { action, rationale });
        modal.hide();
        const resultKey = action === 'approve' ? 'pages.projectPrince2.decisionApprovedToast' : action === 'reject' ? 'pages.projectPrince2.decisionRejectedToast' : 'pages.projectPrince2.decisionDeferredToast';
        toast(t(resultKey), { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || t('pages.projectPrince2.recordDecisionFailed'), { type: 'danger', title: t('pages.projectPrince2.decisionEntity') });
      }
    });
    modal.show();
  }

  function openSettingsEditor() {
    const config = data.config || {};
    const tailoringOptions = data.roles || [];
    const roleUserMap = Object.fromEntries(tailoringOptions.map((r) => [r.id, r.userId || '']));
    const toleranceMap = Object.fromEntries((data.tolerances || []).map((tol) => [tol.id, tol]));
    const roleFields = (config.roles || []).map((role) => modalField(`${role.label}${role.board ? t('pages.projectPrince2.boardSuffix') : ''}`, `<select class="form-select" name="role-${escapeHtml(role.id)}">${optionList(data.options?.users, roleUserMap[role.id] || '', t('pages.projectPrince2.unassigned'))}</select>`, role.description || '', 6)).join('');
    const toleranceFields = (config.tolerances || []).map((def) => {
      const current = toleranceMap[def.id] || {};
      const unitLabel = def.id === 'cost' ? (project.currency || 'EUR') : (def.unit || '');
      return `<div class="col-md-6" data-prince2-tolerance-setting="${escapeHtml(def.id)}"><div class="tt-insight-card"><div class="fw-semibold mb-1">${escapeHtml(def.label)} <span class="small text-body-secondary">(${escapeHtml(unitLabel)})</span></div><div class="row g-2"><div class="col-6"><label class="form-label small mb-0">${escapeHtml(t('pages.projectPrince2.threshold'))}</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="tolerance-${escapeHtml(def.id)}-threshold" value="${escapeHtml(current.threshold ?? def.default ?? 0)}"></div><div class="col-6"><label class="form-label small mb-0">${escapeHtml(t('pages.projectPrince2.baseline'))}</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="tolerance-${escapeHtml(def.id)}-baseline" value="${escapeHtml(current.baseline ?? '')}" placeholder="${escapeHtml(t('pages.projectPrince2.optional'))}"></div></div><div class="form-text">${escapeHtml(def.description || '')}</div></div></div>`;
    }).join('');
    const modal = openModal({
      title: t('pages.projectPrince2.editSettingsTitle'),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-settings-form>
        <div class="col-12"><h3 class="h6 fw-bold mb-1">${escapeHtml(t('pages.projectPrince2.tailoringSection'))}</h3></div>
        ${modalField(t('pages.projectPrince2.projectSize'), `<select class="form-select" name="size">${optionList(config.tailoringSizes, data.tailoring?.size, null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.environment'), `<select class="form-select" name="environment">${optionList(config.environments, data.tailoring?.environment, null)}</select>`, '', 6)}
        ${modalField(t('pages.projectPrince2.tailoringNotes'), `<textarea class="form-control" name="notes" rows="2" maxlength="4000">${escapeHtml(data.tailoring?.notes || '')}</textarea>`, '', 12)}
        <div class="col-12 mt-4"><h3 class="h6 fw-bold mb-1">${escapeHtml(t('pages.projectPrince2.rolesSection'))}</h3></div>
        ${roleFields}
        <div class="col-12 mt-4"><h3 class="h6 fw-bold mb-1">${escapeHtml(t('pages.projectPrince2.tolerancesSection'))}</h3></div>
        ${toleranceFields}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.projectPrince2.cancel'))}</button><button type="button" class="btn btn-primary" data-prince2-save>${escapeHtml(t('pages.projectPrince2.saveSettings'))}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const form = modal.el.querySelector('[data-prince2-settings-form]');
      const roles = {};
      for (const role of (config.roles || [])) roles[role.id] = form.querySelector(`[name="role-${role.id}"]`).value;
      const tolerances = {};
      for (const def of (config.tolerances || [])) {
        const threshold = Number(form.querySelector(`[name="tolerance-${def.id}-threshold"]`).value);
        const baselineRaw = form.querySelector(`[name="tolerance-${def.id}-baseline"]`).value;
        tolerances[def.id] = { threshold, baseline: baselineRaw === '' ? null : Number(baselineRaw) };
      }
      const payload = {
        tailoring: {
          size: form.querySelector('[name="size"]').value,
          environment: form.querySelector('[name="environment"]').value,
          notes: form.querySelector('[name="notes"]').value,
        },
        roles,
        tolerances,
      };
      save.disabled = true;
      try {
        data = await dataSource.updatePrince2Settings(id, payload);
        modal.hide();
        renderPage();
        toast(t('pages.projectPrince2.settingsSavedToast'), { type: 'success' });
      } catch (error) {
        save.disabled = false;
        toast(error.message || t('pages.projectPrince2.saveSettingsFailed'), { type: 'danger', title: t('pages.projectPrince2.settingsEntity') });
      }
    });
    modal.show();
  }

  async function reload() {
    try {
      data = await dataSource.getPrince2Governance(id).catch(() => null) || data;
      if (!navCtx.isCurrent()) return;
      renderPage();
    } catch (error) {
      toast(error.message || t('pages.projectPrince2.refreshFailed'), { type: 'danger', title: t('pages.projectPrince2.governanceEntity') });
    }
  }

  renderPage();

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'edit-prince2-settings') { openSettingsEditor(); return; }
    if (action === 'new-prince2-product') { openProductEditor(null); return; }
    if (action === 'edit-prince2-product') {
      const product = (data.products || []).find((p) => p.id === button.dataset.productId);
      if (product) openProductEditor(product);
      return;
    }
    if (action === 'delete-prince2-product') {
      const product = (data.products || []).find((p) => p.id === button.dataset.productId);
      if (!product) return;
      const ok = await confirmDialog({ title: t('pages.projectPrince2.deleteNamedQuestion', { name: product.title }), message: t('pages.projectPrince2.deleteProductMessage'), confirmLabel: t('pages.projectPrince2.deleteProductConfirm'), variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deletePrince2Product(id, product.id);
        toast(t('pages.projectPrince2.deletedNamedToast', { name: product.title }), { type: 'success' });
        await reload();
      } catch (error) { toast(error.message || t('pages.projectPrince2.deleteProductFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'new-prince2-register') { openRegisterEditor(null); return; }
    if (action === 'edit-prince2-register') {
      const entry = (data.registers || []).find((r) => r.id === button.dataset.registerId);
      if (entry) openRegisterEditor(entry);
      return;
    }
    if (action === 'delete-prince2-register') {
      const entry = (data.registers || []).find((r) => r.id === button.dataset.registerId);
      if (!entry) return;
      const ok = await confirmDialog({ title: t('pages.projectPrince2.deleteNamedQuestion', { name: entry.reference || entry.title }), message: t('pages.projectPrince2.deleteRegisterMessage'), confirmLabel: t('pages.projectPrince2.deleteRegisterConfirm'), variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deletePrince2RegisterEntry(id, entry.id);
        toast(t('pages.projectPrince2.deletedNamedToast', { name: entry.reference || entry.title }), { type: 'success' });
        await reload();
      } catch (error) { toast(error.message || t('pages.projectPrince2.deleteRegisterFailed'), { type: 'danger' }); }
      return;
    }
    if (action === 'new-prince2-decision') { openDecisionEditor(); return; }
    if (action === 'decide-prince2') {
      const decision = (data.decisions || []).find((d) => d.id === button.dataset.decisionId);
      if (decision) openDecisionAction(decision, button.dataset.decisionAction || 'approve');
    }
  });
}
