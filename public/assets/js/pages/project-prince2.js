/**
 * PRINCE2 v7 governance overlay for a Scope Crepe project: tailoring,
 * principles, roles, tolerances, management products, registers, process
 * ceremonies and auditable board/stage/exception decisions.
 */
import { dataSource } from '../data/index.js';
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
import { renderAlert } from '../ui/components.js';

function label(value) {
  return String(value || '').replace(/_/g, ' ');
}

function toleranceMessage(tol) {
  if (!tol) return '';
  if (tol.status === 'exceeded') {
    const diff = Math.round((Number(tol.actual || 0) - Number(tol.threshold || 0)) * 100) / 100;
    return `${tol.label || tol.id} tolerance exceeded by ${diff}${tol.unit ? ` ${tol.unit}` : ''} - escalate to the project board.`;
  }
  if (tol.status === 'warning') return `${tol.label || tol.id} tolerance is close to its threshold.`;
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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load PRINCE2 governance', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const shell = renderShell({
    path: '/projects',
    title: `${data.project.name} - PRINCE2 governance`,
    subtitle: 'Tailored PRINCE2 v7 roles, tolerances, management products, registers and board decisions.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(data.project.id)}"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>Overview</a>`,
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
          ${role.isBoard ? badge('Project board', 'primary', 'bi-people-fill') : badge('Management team', 'secondary', 'bi-person')}
        </div>
        <div class="small ${role.assigned ? 'fw-semibold' : 'text-body-secondary'} mb-1">${role.assigned ? escapeHtml(role.userName || role.userId) : 'Unassigned'}</div>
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
        <div class="small">Actual <strong>${escapeHtml(String(tol.actual))}</strong> / threshold <strong>${escapeHtml(String(tol.threshold))}</strong> ${escapeHtml(tol.unit || '')}</div>
        ${tol.baseline !== null && tol.baseline !== undefined ? `<div class="small text-body-secondary">Baseline ${escapeHtml(String(tol.baseline))}</div>` : ''}
        ${toleranceMessage(tol) ? `<div class="small mt-1 ${tol.status === 'exceeded' ? 'text-danger' : 'text-warning-emphasis'}">${escapeHtml(toleranceMessage(tol))}</div>` : ''}
      </div>
    </div>`).join('');
    const processCards = processes.map((proc) => `<div class="col-md-6 col-xl-4" data-prince2-process="${escapeHtml(proc.id)}">
      <div class="tt-insight-card h-100">
        <div class="fw-semibold mb-1">${escapeHtml(proc.label || proc.id)}</div>
        <div class="small text-body-secondary mb-2">${escapeHtml(proc.description || '')}</div>
        <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=${encodeURIComponent(proc.ceremonyId || '')}"><i class="bi bi-easel me-1" aria-hidden="true"></i>Open process ceremony</a>
      </div>
    </div>`).join('');
    const decisionCards = decisions.map((decision) => `<div class="tt-card mb-3" data-prince2-decision="${escapeHtml(decision.id)}">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <strong>${escapeHtml(decision.title)}</strong>
          ${renderDecoration(prince2StatusBadge('decision', decision.status))}
          ${badge(configLabel(config.decisionTypes, decision.type), 'info')}
          ${decision.toleranceStatus === 'exceeded' ? badge('Tolerance exceeded', 'danger', 'bi-exclamation-octagon') : badge('Within tolerance', 'success', 'bi-check-circle')}
        </div>
        <div class="small text-body-secondary mb-2">${escapeHtml(configLabel(config.processes, decision.type, label(decision.type)))}${decision.stage ? ` - ${escapeHtml(decision.stage)}` : ''} - Proposed by ${escapeHtml(decision.requestedByName || decision.requestedBy || 'Unknown')}${decision.requestedAt ? ` on ${escapeHtml(String(decision.requestedAt).slice(0, 10))}` : ''}</div>
        ${decision.context ? `<p class="small mb-2">${escapeHtml(decision.context)}</p>` : ''}
        ${decision.decidedAt ? renderAlert({ tone: decision.status === 'approved' ? 'success' : decision.status === 'rejected' ? 'danger' : 'secondary', icon: null, className: 'mb-2', contentHtml: `<strong>${escapeHtml(label(decision.status))}</strong> by ${escapeHtml(decision.decidedByName || decision.decidedBy || 'Unknown')} on ${escapeHtml(String(decision.decidedAt).replace('T', ' ').slice(0, 16))} UTC${decision.rationale ? ` - ${escapeHtml(decision.rationale)}` : ''}` }) : ''}
        ${decision.status === 'pending' && !archived ? (permissions.canDecide
          ? `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-success" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="approve"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Approve</button><button type="button" class="btn btn-sm btn-outline-danger" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="reject"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Reject</button><button type="button" class="btn btn-sm btn-outline-secondary" data-action="decide-prince2" data-decision-id="${escapeHtml(decision.id)}" data-decision-action="defer"><i class="bi bi-pause-circle me-1" aria-hidden="true"></i>Defer</button></div>`
          : '<div class="small text-body-secondary" data-prince2-awaiting-board><i class="bi bi-lock me-1" aria-hidden="true"></i>Awaiting a PRINCE2 project board decision.</div>')
          : ''}
        <details class="small mt-2"><summary>Audit trail and snapshot</summary><div class="mt-1 text-body-secondary">${(decision.events || []).map((ev) => `<div>${escapeHtml(String(ev.at || '').slice(0, 19).replace('T', ' '))} - ${escapeHtml(ev.summary || ev.type || '')}</div>`).join('') || 'No events.'}</div></details>
      </div>
    </div>`).join('');

    shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'overview')}
      ${archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: "This project is archived and read-only." }) : ''}
      <div data-prince2-workspace data-prince2-project="${escapeHtml(project.id)}">
        ${escalations.length ? `${renderAlert({ tone: "danger", icon: null, role: "alert", dataAttrs: {"data-prince2-escalations": ""}, contentHtml: `<strong><i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>Tolerance escalation required</strong><ul class="mb-0 mt-1">${escalations.map((tol) => `<li>${escapeHtml(tol.label)}: ${escapeHtml(toleranceMessage(tol) || `${tol.actual} exceeds ${tol.threshold}`)}</li>`).join('')}</ul>` })}` : ''}
        <div class="row g-3 mb-4">
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Management products</span><span class="tt-stat-icon"><i class="bi bi-file-earmark-text"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.products || 0))}</div><div class="tt-stat-hint">${escapeHtml(String(summary.productsByStatus?.baselined || 0))} baselined - ${escapeHtml(String(summary.productsByStatus?.approved || 0))} approved</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Registers</span><span class="tt-stat-icon"><i class="bi bi-journal-check"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.registers || 0))}</div><div class="tt-stat-hint">${escapeHtml(String(summary.highRisks || 0))} high risks - ${escapeHtml(String(summary.openIssues || 0))} open issues</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Tolerances</span><span class="tt-stat-icon"><i class="bi bi-speedometer2"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.exceededTolerances || 0))}</div><div class="tt-stat-hint">${escapeHtml(String(summary.warningTolerances || 0))} warning - ${escapeHtml(String((data.tolerances || []).length))} total</div></div></div>
          <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Pending decisions</span><span class="tt-stat-icon"><i class="bi bi-signpost-split"></i></span></div><div class="tt-stat-value">${escapeHtml(String(summary.pendingDecisions || 0))}</div><div class="tt-stat-hint">Board and stage gates awaiting a decision</div></div></div>
        </div>

        <section class="tt-card mb-4" aria-labelledby="prince2-tailoring-title">
          <div class="tt-card-head">
            <div><h2 class="tt-card-title" id="prince2-tailoring-title"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Tailoring and principles</h2><p class="tt-card-subtitle">${escapeHtml(metaLabel('projectTypes', project.type, project.type || ''))} delivery wrapped with PRINCE2 v7 governance. Sprints, boards, standups and existing ceremonies stay available.</p></div>
            ${permissions.canManage && !archived ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-prince2-settings"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit tailoring, roles and tolerances</button>' : ''}
          </div>
          <div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 mb-3">
              ${badge(`Approach: ${metaLabel('projectTypes', project.type, project.type || '')}`, 'primary', 'bi-kanban')}
              ${badge(`Size: ${configLabel(config.tailoringSizes, data.tailoring?.size)}`, 'info', 'bi-aspect-ratio')}
              ${badge(`Environment: ${configLabel(config.environments, data.tailoring?.environment)}`, 'secondary', 'bi-globe')}
              ${badge(`Currency: ${project.currency || 'EUR'}`, 'secondary', 'bi-cash-coin')}
            </div>
            ${data.tailoring?.notes ? `<p class="small mb-3">${escapeHtml(data.tailoring.notes)}</p>` : ''}
            <div class="d-flex flex-wrap gap-2" data-prince2-principles>${(data.principles || []).map((p) => badge(p.tailored ? p.label : `${p.label} (not tailored)`, p.tailored ? 'success' : 'secondary', p.tailored ? 'bi-check-circle' : 'bi-circle')).join('')}</div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-processes-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-processes-title"><i class="bi bi-easel me-1" aria-hidden="true"></i>PRINCE2 processes as ceremonies</h2><p class="tt-card-subtitle">Facilitate each process in the existing ceremony panel; completed sessions become immutable ceremony records.</p></div></div>
          <div class="tt-card-body"><div class="row g-3" data-prince2-processes>${processCards || '<div class="small text-body-secondary">No PRINCE2 process definitions configured.</div>'}</div></div>
        </section>

        <div class="row g-4">
          <div class="col-xl-6">
            <section class="tt-card mb-4" aria-labelledby="prince2-roles-title">
              <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-roles-title"><i class="bi bi-people me-1" aria-hidden="true"></i>Roles and responsibilities</h2><p class="tt-card-subtitle">Project board, project manager, team manager, assurance and optional change authority mapped to tenant users.</p></div></div>
              <div class="tt-card-body" data-prince2-roles>${roleCards || '<div class="small text-body-secondary">No PRINCE2 roles configured.</div>'}</div>
            </section>
          </div>
          <div class="col-xl-6">
            <section class="tt-card mb-4" aria-labelledby="prince2-tolerances-title">
              <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-tolerances-title"><i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>Tolerances and escalation</h2><p class="tt-card-subtitle">Time, cost, scope, quality, risk and benefit thresholds with live forecasts and register counts.</p></div></div>
              <div class="tt-card-body" data-prince2-tolerances>${toleranceCards || '<div class="small text-body-secondary">No tolerances configured.</div>'}</div>
            </section>
          </div>
        </div>

        <section class="tt-card mb-4" aria-labelledby="prince2-products-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-products-title"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Management products and reports</h2><p class="tt-card-subtitle">Project brief/PID, business case, plans, product descriptions and breakdowns, reports and benefits tracking.</p></div>${permissions.canEdit && !archived ? '<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-product"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New product</button>' : ''}</div>
          <div class="tt-card-body tt-card-body-flush" data-prince2-products>
            ${products.length ? '<table id="prince2-products-table" aria-label="PRINCE2 management products"></table>' : emptyBlock('bi-file-earmark-plus', 'No management products yet', 'Create a PID, business case, plans or reports to baseline governance products.')}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-registers-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-registers-title"><i class="bi bi-journal-check me-1" aria-hidden="true"></i>Registers and logs</h2><p class="tt-card-subtitle">Quality, risk, issue, change, lessons and benefit registers linked to work items, products and service management records.</p></div>${permissions.canEdit && !archived ? '<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-register"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New register entry</button>' : ''}</div>
          <div class="tt-card-body tt-card-body-flush" data-prince2-registers>
            ${registers.length ? '<table id="prince2-registers-table" aria-label="PRINCE2 registers"></table>' : emptyBlock('bi-journal-plus', 'No register entries yet', 'Add risks, issues, quality checks, changes, lessons or benefits to the project registers.')}
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="prince2-decisions-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="prince2-decisions-title"><i class="bi bi-signpost-split me-1" aria-hidden="true"></i>Stage gates, exceptions and board decisions</h2><p class="tt-card-subtitle">Auditable proposals with tolerance snapshots; decided items are immutable and exception approvals require a board role.</p></div>${permissions.canEdit && !archived ? '<button type="button" class="btn btn-sm btn-primary" data-action="new-prince2-decision"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Propose decision</button>' : ''}</div>
          <div class="tt-card-body" data-prince2-decisions>${decisionCards || emptyBlock('bi-signpost', 'No decisions yet', 'Propose a stage gate, exception report or project board decision.')}</div>
        </section>

        <section class="tt-card" aria-labelledby="prince2-events-title">
          <div class="tt-card-head"><h2 class="tt-card-title" id="prince2-events-title"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Governance audit history</h2></div>
          <div class="tt-card-body" data-prince2-events>${(data.events || []).length ? `<div class="tt-list-tight">${(data.events || []).slice(0, 12).map((ev) => `<div class="border-bottom py-2 small"><span class="text-body-secondary">${escapeHtml(String(ev.at || '').replace('T', ' ').slice(0, 19))} UTC</span> - <strong>${escapeHtml(ev.summary || ev.type || '')}</strong> <span class="text-body-secondary">by ${escapeHtml(ev.byName || ev.by || 'System')}</span></div>`).join('')}</div>` : '<div class="small text-body-secondary">No governance events recorded yet.</div>'}</div>
        </section>
      </div>`;

    if (products.length) {
      initDataTable('#prince2-products-table', {
        data: products,
        entityLabel: 'management products',
        searchPlaceholder: 'Search management products...',
        pagination: products.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-prince2-product': row.id }),
        onRowClick: permissions.canEdit && !archived ? (row) => openProductEditor(row) : null,
        columns: [
          { field: 'type', title: 'Type', sortable: true, formatter: (v, p) => badge(configLabel(config.productTypes, p.type), 'info', 'bi-file-earmark-text') },
          {
            field: 'title', title: 'Product', sortable: true,
            formatter: (v, p) => `<strong>${escapeHtml(p.title)}</strong>${p.stage ? `<div class="tt-cell-sub">${escapeHtml(p.stage)}</div>` : ''}${p.content ? `<div class="small text-body-secondary">${escapeHtml(String(p.content).slice(0, 120))}${String(p.content).length > 120 ? '...' : ''}</div>` : ''}`,
          },
          { field: 'status', title: 'Status', sortable: true, formatter: (v, p) => `${renderDecoration(prince2StatusBadge('product', p.status, label(p.status)))}<div class="tt-cell-sub">v${escapeHtml(String(p.version ?? 1))}</div>` },
          { field: 'ownerName', title: 'Owner', sortable: true, formatter: (v, p) => (p.ownerName ? escapeHtml(p.ownerName) : '<span class="text-body-secondary">Unassigned</span>') },
          {
            field: 'dueDate', title: 'Linked / due', sortable: true,
            formatter: (v, p) => `<span class="small">${p.dueDate ? `Due ${escapeHtml(p.dueDate)}` : '<span class="text-body-secondary">No due date</span>'}</span><div class="tt-cell-sub">${(p.linkedWorkItemIds || []).length} work item(s) - ${(p.linkedSprintIds || []).length} sprint(s)</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right',
            formatter: (v, p) => permissions.canEdit && !archived ? `<span class="tt-row-actions"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-prince2-product" data-product-id="${escapeHtml(p.id)}" aria-label="Edit ${escapeHtml(p.title)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-prince2-product" data-product-id="${escapeHtml(p.id)}" aria-label="Delete ${escapeHtml(p.title)}" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i></button></span>` : '',
          },
        ],
      });
    }
    if (registers.length) {
      initDataTable('#prince2-registers-table', {
        data: registers,
        entityLabel: 'register entries',
        searchPlaceholder: 'Search registers...',
        pagination: registers.length > 10,
        sortName: null,
        rowAttributes: (row) => ({ 'data-prince2-register': row.id, ...(row.severity === 'high' || row.severity === 'critical' ? {} : {}) }),
        onRowClick: permissions.canEdit && !archived ? (row) => openRegisterEditor(row) : null,
        columns: [
          { field: 'registerType', title: 'Register', sortable: true, formatter: (v, r) => badge(configLabel(config.registerTypes, r.registerType), 'info', 'bi-journal') },
          {
            field: 'reference', title: 'Entry', sortable: true,
            formatter: (v, r) => `<span class="tt-mono small">${escapeHtml(r.reference || '')}</span><div class="fw-semibold">${escapeHtml(r.title)}</div>${r.description ? `<div class="small text-body-secondary">${escapeHtml(String(r.description).slice(0, 120))}${String(r.description).length > 120 ? '...' : ''}</div>` : ''}`,
          },
          {
            field: 'status', title: 'Status / priority', sortable: true,
            formatter: (v, r) => `${renderDecoration(prince2StatusBadge('register', r.status, label(r.status)))} ${renderDecoration(priorityBadge(r.priority))}${r.severity ? `<div class="tt-cell-sub">Severity: ${escapeHtml(r.severity)}${r.likelihood ? ` - L${escapeHtml(String(r.likelihood))}` : ''}</div>` : ''}`,
          },
          { field: 'ownerName', title: 'Owner / due', sortable: true, formatter: (v, r) => `${r.ownerName ? escapeHtml(r.ownerName) : '<span class="text-body-secondary">Unassigned</span>'}<div class="tt-cell-sub">${r.dueDate ? `Due ${escapeHtml(r.dueDate)}` : 'No due date'}</div>` },
          {
            field: 'plannedValue', title: 'Value / links', sortable: true,
            formatter: (v, r) => `${r.plannedValue !== null && r.plannedValue !== undefined ? `<div class="small">Plan ${escapeHtml(String(r.plannedValue))}${r.actualValue !== null && r.actualValue !== undefined ? ` - actual ${escapeHtml(String(r.actualValue))}` : ''}</div>` : ''}<div class="tt-cell-sub">${r.linkedWorkItemId ? 'Work item linked' : ''}${r.linkedProductId ? ' - Product linked' : ''}${r.linkedTicketId ? ' - Incident linked' : ''}${r.linkedChangeId ? ' - Change linked' : ''}${r.linkedReleaseId ? ' - Release linked' : ''}${!r.linkedWorkItemId && !r.linkedProductId && !r.linkedTicketId && !r.linkedChangeId && !r.linkedReleaseId ? 'No links' : ''}</div>`,
          },
          {
            field: 'id', title: '', sortable: false, align: 'right',
            formatter: (v, r) => permissions.canEdit && !archived ? `<span class="tt-row-actions"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-prince2-register" data-register-id="${escapeHtml(r.id)}" aria-label="Edit ${escapeHtml(r.reference || r.title)}" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="delete-prince2-register" data-register-id="${escapeHtml(r.id)}" aria-label="Delete ${escapeHtml(r.reference || r.title)}" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i></button></span>` : '',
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
      title: editing ? `Edit ${product.title}` : 'New management product',
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-product-form>
        ${modalField('Product type', `<select class="form-select" name="type">${optionList(config.productTypes, product?.type || 'pid', null)}</select>`, '', 6)}
        ${modalField('Status', `<select class="form-select" name="status">${optionList((config.productStatuses || []).map((s) => ({ id: s, label: label(s) })), product?.status || 'draft', null)}</select>`, '', 6)}
        ${modalField('Title', `<input class="form-control" name="title" required maxlength="200" value="${escapeHtml(product?.title || '')}">`, '', 12)}
        ${modalField('Owner', `<select class="form-select" name="ownerId">${optionList(options.users, product?.ownerId || '', 'Unassigned')}</select>`, '', 6)}
        ${modalField('Stage / milestone', `<input class="form-control" name="stage" maxlength="120" value="${escapeHtml(product?.stage || '')}">`, '', 6)}
        ${modalField('Due date', `<input class="form-control" type="date" name="dueDate" value="${escapeHtml(product?.dueDate || '')}">`, '', 6)}
        ${modalField('Content / description', `<textarea class="form-control" name="content" rows="4" maxlength="10000">${escapeHtml(product?.content || '')}</textarea>`, '', 12)}
        ${modalField('Linked work items', `<select class="form-select" name="linkedWorkItemIds" multiple size="4">${optionList((options.workItems || []).map((i) => ({ id: i.id, label: `${i.reference} - ${i.title}` })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedWorkItems.has(val) ? ' selected' : ''}>`)}</select>`, 'Ctrl/Cmd-click to select multiple.', 6)}
        ${modalField('Linked sprints', `<select class="form-select" name="linkedSprintIds" multiple size="4">${optionList((options.sprints || []).map((s) => ({ id: s.id, label: `${s.name} (${s.status})` })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedSprints.has(val) ? ' selected' : ''}>`)}</select>`, '', 6)}
        ${modalField('Linked management products', `<select class="form-select" name="linkedProductIds" multiple size="3">${optionList((options.products || []).filter((p) => p.id !== product?.id).map((p) => ({ id: p.id, label: p.title })), null, null).replace(/<option value="([^"]+)">/g, (m, val) => `<option value="${val}"${selectedProducts.has(val) ? ' selected' : ''}>`)}</select>`, '', 12)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-prince2-save>Save product</button>`,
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
        toast(`Management product ${payload.title} saved.`, { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || 'Unable to save the product.', { type: 'danger', title: 'Product' });
      }
    });
    modal.show();
  }

  function openRegisterEditor(entry = null) {
    const editing = Boolean(entry);
    const config = data.config || {};
    const options = data.options || {};
    const modal = openModal({
      title: editing ? `Edit ${entry.reference || entry.title}` : 'New register entry',
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-register-form>
        ${modalField('Register', `<select class="form-select" name="registerType">${optionList(config.registerTypes, entry?.registerType || 'risk', null)}</select>`, '', 6)}
        ${modalField('Status', `<select class="form-select" name="status">${optionList((config.registerStatuses || []).map((s) => ({ id: s, label: label(s) })), entry?.status || 'open', null)}</select>`, '', 6)}
        ${modalField('Reference', `<input class="form-control" name="reference" maxlength="40" placeholder="Auto-generated when blank" value="${escapeHtml(entry?.reference || '')}">`, '', 4)}
        ${modalField('Title', `<input class="form-control" name="title" required maxlength="200" value="${escapeHtml(entry?.title || '')}">`, '', 8)}
        ${modalField('Description', `<textarea class="form-control" name="description" rows="3" maxlength="5000">${escapeHtml(entry?.description || '')}</textarea>`, '', 12)}
        ${modalField('Priority', `<select class="form-select" name="priority">${optionList((config.priorities || []).map((p) => ({ id: p, label: label(p) })), entry?.priority || 'medium', null)}</select>`, '', 4)}
        ${modalField('Severity', `<select class="form-select" name="severity">${optionList((config.priorities || []).map((p) => ({ id: p, label: label(p) })), entry?.severity || '', 'Not set')}</select>`, '', 4)}
        ${modalField('Likelihood (1-5)', `<input class="form-control" type="number" min="1" max="5" name="likelihood" value="${escapeHtml(entry?.likelihood ?? '')}">`, '', 4)}
        ${modalField('Owner', `<select class="form-select" name="ownerId">${optionList(options.users, entry?.ownerId || '', 'Unassigned')}</select>`, '', 6)}
        ${modalField('Due date', `<input class="form-control" type="date" name="dueDate" value="${escapeHtml(entry?.dueDate || '')}">`, '', 6)}
        ${modalField('Planned value', `<input class="form-control" type="number" step="0.01" min="0" name="plannedValue" value="${escapeHtml(entry?.plannedValue ?? '')}">`, 'Used for benefit register tracking.', 6)}
        ${modalField('Actual value', `<input class="form-control" type="number" step="0.01" min="0" name="actualValue" value="${escapeHtml(entry?.actualValue ?? '')}">`, '', 6)}
        ${modalField('Linked product', `<select class="form-select" name="linkedProductId">${optionList(options.products, entry?.linkedProductId || '', 'None')}</select>`, '', 6)}
        ${modalField('Linked work item', `<select class="form-select" name="linkedWorkItemId">${optionList((options.workItems || []).map((i) => ({ id: i.id, label: `${i.reference} - ${i.title}` })), entry?.linkedWorkItemId || '', 'None')}</select>`, '', 6)}
        ${modalField('Linked sprint', `<select class="form-select" name="linkedSprintId">${optionList((options.sprints || []).map((s) => ({ id: s.id, label: `${s.name} (${s.status})` })), entry?.linkedSprintId || '', 'None')}</select>`, '', 6)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-prince2-save>Save register entry</button>`,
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
        toast(`Register entry ${payload.title} saved.`, { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || 'Unable to save the register entry.', { type: 'danger', title: 'Register' });
      }
    });
    modal.show();
  }

  function openDecisionEditor() {
    const config = data.config || {};
    const modal = openModal({
      title: 'Propose PRINCE2 decision',
      size: 'modal-lg',
      bodyHtml: `<form class="row g-3" data-prince2-decision-form>
        ${modalField('Decision type', `<select class="form-select" name="type">${optionList(config.decisionTypes, 'stage_gate', null)}</select>`, '', 6)}
        ${modalField('Stage / milestone', `<input class="form-control" name="stage" maxlength="120" placeholder="Optional stage or milestone">`, '', 6)}
        ${modalField('Title', `<input class="form-control" name="title" required maxlength="200">`, '', 12)}
        ${modalField('Context and request', `<textarea class="form-control" name="context" rows="4" maxlength="5000"></textarea>`, 'A tolerance snapshot is captured when the decision is proposed.', 12)}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-prince2-save>Propose decision</button>`,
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
        toast(`Decision ${payload.title} proposed.`, { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || 'Unable to propose the decision.', { type: 'danger', title: 'PRINCE2 decision' });
      }
    });
    modal.show();
  }

  function openDecisionAction(decision, action) {
    const actionLabel = action === 'approve' ? 'Approve' : action === 'reject' ? 'Reject' : 'Defer';
    const modal = openModal({
      title: `${actionLabel} - ${decision.title}`,
      size: 'modal-lg',
      bodyHtml: `<p class="small text-body-secondary">A final snapshot of the decision and current tolerances will be recorded. Decided items are immutable.</p>
        <label class="form-label fw-semibold small" for="prince2-rationale">Rationale${action === 'reject' ? ' (required)' : ''}</label>
        <textarea class="form-control" id="prince2-rationale" rows="4" maxlength="5000"></textarea>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-${action === 'reject' ? 'danger' : action === 'approve' ? 'success' : 'secondary'}" data-prince2-save>${escapeHtml(actionLabel)}</button>`,
    });
    const save = modal.el.querySelector('[data-prince2-save]');
    save.addEventListener('click', async () => {
      const rationale = modal.el.querySelector('#prince2-rationale').value.trim();
      if (action === 'reject' && !rationale) {
        toast('Enter a rejection reason.', { type: 'warning', title: 'Rationale required' });
        return;
      }
      save.disabled = true;
      try {
        await dataSource.decidePrince2Decision(id, decision.id, { action, rationale });
        modal.hide();
        toast(`Decision ${action}ed.`, { type: 'success' });
        await reload();
      } catch (error) {
        save.disabled = false;
        toast(error.message || 'Unable to record the decision.', { type: 'danger', title: 'PRINCE2 decision' });
      }
    });
    modal.show();
  }

  function openSettingsEditor() {
    const config = data.config || {};
    const tailoringOptions = data.roles || [];
    const roleUserMap = Object.fromEntries(tailoringOptions.map((r) => [r.id, r.userId || '']));
    const toleranceMap = Object.fromEntries((data.tolerances || []).map((t) => [t.id, t]));
    const roleFields = (config.roles || []).map((role) => modalField(`${role.label}${role.board ? ' (board)' : ''}`, `<select class="form-select" name="role-${escapeHtml(role.id)}">${optionList(data.options?.users, roleUserMap[role.id] || '', 'Unassigned')}</select>`, role.description || '', 6)).join('');
    const toleranceFields = (config.tolerances || []).map((def) => {
      const current = toleranceMap[def.id] || {};
      const unitLabel = def.id === 'cost' ? (project.currency || 'EUR') : (def.unit || '');
      return `<div class="col-md-6" data-prince2-tolerance-setting="${escapeHtml(def.id)}"><div class="tt-insight-card"><div class="fw-semibold mb-1">${escapeHtml(def.label)} <span class="small text-body-secondary">(${escapeHtml(unitLabel)})</span></div><div class="row g-2"><div class="col-6"><label class="form-label small mb-0">Threshold</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="tolerance-${escapeHtml(def.id)}-threshold" value="${escapeHtml(current.threshold ?? def.default ?? 0)}"></div><div class="col-6"><label class="form-label small mb-0">Baseline</label><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="tolerance-${escapeHtml(def.id)}-baseline" value="${escapeHtml(current.baseline ?? '')}" placeholder="Optional"></div></div><div class="form-text">${escapeHtml(def.description || '')}</div></div></div>`;
    }).join('');
    const modal = openModal({
      title: 'Edit PRINCE2 tailoring, roles and tolerances',
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<form class="row g-3" data-prince2-settings-form>
        <div class="col-12"><h3 class="h6 fw-bold mb-1">Tailoring</h3></div>
        ${modalField('Project size', `<select class="form-select" name="size">${optionList(config.tailoringSizes, data.tailoring?.size, null)}</select>`, '', 6)}
        ${modalField('Environment', `<select class="form-select" name="environment">${optionList(config.environments, data.tailoring?.environment, null)}</select>`, '', 6)}
        ${modalField('Tailoring notes', `<textarea class="form-control" name="notes" rows="2" maxlength="4000">${escapeHtml(data.tailoring?.notes || '')}</textarea>`, '', 12)}
        <div class="col-12 mt-4"><h3 class="h6 fw-bold mb-1">Roles</h3></div>
        ${roleFields}
        <div class="col-12 mt-4"><h3 class="h6 fw-bold mb-1">Tolerances</h3></div>
        ${toleranceFields}
      </form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-prince2-save>Save settings</button>`,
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
        toast('PRINCE2 governance settings saved.', { type: 'success' });
      } catch (error) {
        save.disabled = false;
        toast(error.message || 'Unable to save settings.', { type: 'danger', title: 'PRINCE2 settings' });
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
      toast(error.message || 'Unable to refresh PRINCE2 governance.', { type: 'danger', title: 'PRINCE2 governance' });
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
      const ok = await confirmDialog({ title: `Delete ${product.title}?`, message: 'The management product is removed from the governance workspace.', confirmLabel: 'Delete product', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deletePrince2Product(id, product.id);
        toast(`${product.title} deleted.`, { type: 'success' });
        await reload();
      } catch (error) { toast(error.message || 'Unable to delete product.', { type: 'danger' }); }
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
      const ok = await confirmDialog({ title: `Delete ${entry.reference || entry.title}?`, message: 'The register entry is removed from the project registers.', confirmLabel: 'Delete entry', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deletePrince2RegisterEntry(id, entry.id);
        toast(`${entry.reference || entry.title} deleted.`, { type: 'success' });
        await reload();
      } catch (error) { toast(error.message || 'Unable to delete register entry.', { type: 'danger' }); }
      return;
    }
    if (action === 'new-prince2-decision') { openDecisionEditor(); return; }
    if (action === 'decide-prince2') {
      const decision = (data.decisions || []).find((d) => d.id === button.dataset.decisionId);
      if (decision) openDecisionAction(decision, button.dataset.decisionAction || 'approve');
    }
  });
}
