/**
 * Project-local access management modal: user, support group and AD/LDAP
 * directory-group entries mapped to project roles, with effective access
 * preview, coverage warnings and audit history.
 */
import { projectDataSource as dataSource } from './projects/data.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { t } from '../i18n/messages.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openModal } from './modal.js';

function typeLabel(type) {
  return type === 'user' ? t('ui.projectAccessModal.typeUser') : type === 'group' ? t('pages.tickets.supportGroup') : t('ui.projectAccessModal.typeDirectoryGroup');
}

function roleEntries(payload) {
  return (payload.entries || []).map((entry) => ({
    principalType: entry.principalType,
    principalId: entry.principalId,
    role: entry.role,
  }));
}

export async function openProjectAccessModal(projectId) {
  const modal = openModal({
    title: t('ui.projectAccessModal.title'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `<div data-project-access><div class="small text-body-secondary">${escapeHtml(t('ui.projectAccessModal.loading'))}</div></div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>`,
  });
  const host = modal.el.querySelector('[data-project-access]');
  let payload = null;

  const render = () => {
    if (!payload) return;
    const canManage = canOperation('project_access_preview', 'manage', payload, { capabilityFallback: ['app:scope_crepe:projects.manage'] }) && !payload.project?.archived;
    const metaRoles = Array.isArray(store.state.meta?.projectRoles) ? store.state.meta.projectRoles : [];
    const roleChoices = Array.isArray(payload.roleOptions) && payload.roleOptions.length ? payload.roleOptions : metaRoles.map((role) => ({ value: role.value ?? role.id, label: role.label }));
    const roleLabelMap = Object.fromEntries(roleChoices.map((role) => [String(role.value ?? role.id), role.label]));
    const userNameMap = Object.fromEntries((payload.users || []).map((user) => [String(user.id), user.name]));
    const groupNameMap = Object.fromEntries((payload.groups || []).map((group) => [String(group.id), group.name]));
    const roleLabel = (role) => roleLabelMap[String(role)] || role;
    const principalName = (entry) => entry.principalType === 'user'
      ? (userNameMap[String(entry.principalId)] || entry.principalId)
      : entry.principalType === 'group' ? (groupNameMap[String(entry.principalId)] || entry.principalId) : entry.principalId;
    const roleOptions = roleChoices.map((role) => `<option value="${escapeHtml(role.value ?? role.id)}">${escapeHtml(role.label)}</option>`).join('');
    const userOptions = (payload.users || []).map((user) => `<option value="${escapeHtml(user.id)}">${escapeHtml(user.name)} (${escapeHtml(user.email || '')})</option>`).join('');
    const groupOptions = (payload.groups || []).map((group) => `<option value="${escapeHtml(group.id)}">${escapeHtml(group.name)}${group.code ? ` (${escapeHtml(group.code)})` : ''}</option>`).join('');
    const entriesHtml = (payload.entries || []).length
      ? payload.entries.map((entry, index) => `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom py-2" data-project-access-entry="${index}">
          <div><span class="tt-chip">${escapeHtml(typeLabel(entry.principalType))}</span> <strong>${escapeHtml(principalName(entry))}</strong> ${badge(roleLabel(entry.role), 'info', 'bi-person-badge')} ${entry.effective === false ? badge(t('ui.projectAccessModal.missingPrincipal'), 'warning', 'bi-exclamation-triangle') : ''}</div>
          ${canManage ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-project-access-remove="${index}" aria-label="${escapeHtml(t('ui.projectAccessModal.removeEntryAria'))}" title="${escapeHtml(t('ui.projectAccessModal.remove'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
        </div>`).join('')
      : `<div class="small text-body-secondary py-2">${escapeHtml(t('ui.projectAccessModal.emptyAcl'))}</div>`;
    const directHtml = (payload.directAssignments || []).length
      ? `<div class="mb-3"><div class="small fw-semibold mb-1">${escapeHtml(t('ui.projectAccessModal.directAssignments'))}</div><div class="d-flex flex-wrap gap-2">${payload.directAssignments.map((a) => `<span class="tt-chip">${escapeHtml(a.userName)} - ${escapeHtml(roleLabel(a.role))}${a.active === false ? ` (${escapeHtml(t('ui.projectAccessModal.inactive'))})` : ''}</span>`).join('')}</div></div>`
      : '';
    const previewRows = (payload.effectivePreview || []).map((row) => `<tr data-effective-user="${escapeHtml(row.userId)}"><td>${escapeHtml(row.userName)}<div class="tt-cell-sub">${escapeHtml(row.email || '')}</div></td><td>${(row.roles || []).length ? row.roles.map((r) => `<span class="tt-chip">${escapeHtml(roleLabel(r))}</span>`).join(' ') : '<span class="text-body-secondary">-</span>'} ${row.tenantAdminOverride ? badge(t('ui.projectAccessModal.tenantAdminOverride'), 'secondary', 'bi-shield-lock') : ''}</td><td class="small">${row.permissions?.view ? `${escapeHtml(t('ui.projectAccessModal.permView'))} ` : ''}${row.permissions?.work ? `${escapeHtml(t('ui.projectAccessModal.permWork'))} ` : ''}${row.permissions?.ceremony ? `${escapeHtml(t('ui.projectAccessModal.permCeremony'))} ` : ''}${row.permissions?.manage ? escapeHtml(t('ui.projectAccessModal.permManage')) : ''}</td></tr>`).join('');
    const events = (payload.events || []).slice(0, 8).map((ev) => `<div class="small text-body-secondary py-1 border-bottom">${escapeHtml(t('ui.projectAccessModal.eventLine', { time: String(ev.at || '').slice(0, 16).replace('T', ' '), summary: ev.summary || ev.type || '', actor: ev.byName || t('pages.problemDetail.system') }))}</div>`).join('');
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2"><div><span class="tt-mono">${escapeHtml(payload.project?.key || '')}</span> <strong>${escapeHtml(payload.project?.name || '')}</strong></div>${badge(t('ui.projectAccessModal.activeProjectManagers', { count: payload.adminCoverage?.activeProjectManagers ?? 0 }), (payload.adminCoverage?.activeProjectManagers ?? 0) >= 2 ? 'success' : 'warning', 'bi-people')}</div>
      ${payload.project?.archived ? `<div class="alert alert-secondary small" role="note">${escapeHtml(t('ui.projectAccessModal.archivedReadOnly'))}</div>` : ''}
      ${(payload.warnings || []).length ? `<div class="alert alert-warning small mb-3" role="note" data-project-access-warning><strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(t('ui.projectAccessModal.accessCoverage'))}</strong><ul class="mb-0 mt-1">${payload.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>` : ''}
      <div class="solution-block mb-3"><h3 class="h6 fw-bold">${escapeHtml(t('ui.projectAccessModal.aclEntriesHeading'))}</h3>${entriesHtml}</div>
      ${canManage ? `<div class="tt-card mb-3"><div class="tt-card-body" data-project-access-add-form>
        <h3 class="h6 fw-bold mb-2">${escapeHtml(t('ui.projectAccessModal.addEntryHeading'))}</h3>
        <div class="row g-2 align-items-end">
          <div class="col-md-3"><label class="form-label small fw-semibold">${escapeHtml(t('ui.projectAccessModal.principalTypeLabel'))}</label><select class="form-select form-select-sm" data-pa-type><option value="user">${escapeHtml(t('ui.projectAccessModal.typeUser'))}</option><option value="group">${escapeHtml(t('pages.tickets.supportGroup'))}</option><option value="directory_group">${escapeHtml(t('ui.projectAccessModal.typeDirectoryGroup'))}</option></select></div>
          <div class="col-md-4" data-pa-principal-wrap><label class="form-label small fw-semibold">${escapeHtml(t('ui.projectAccessModal.principalLabel'))}</label><select class="form-select form-select-sm" data-pa-principal>${userOptions}</select></div>
          <div class="col-md-4" data-pa-directory-wrap hidden><label class="form-label small fw-semibold">${escapeHtml(t('ui.projectAccessModal.directoryGroupLabel'))}</label><input class="form-control form-control-sm" data-pa-directory maxlength="500" placeholder="CN=ProjectBoard,OU=Groups,DC=example"></div>
          <div class="col-md-3"><label class="form-label small fw-semibold">${escapeHtml(t('ui.projectAccessModal.roleLabel'))}</label><select class="form-select form-select-sm" data-pa-role>${roleOptions}</select></div>
          <div class="col-auto"><button type="button" class="btn btn-sm btn-primary" data-project-access-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.projectAccessModal.addSubmit'))}</button></div>
        </div>
        <div class="form-text">${escapeHtml(t('ui.projectAccessModal.aclHelp'))}</div>
      </div></div>` : ''}
      ${directHtml}
      <div class="mb-3"><h3 class="h6 fw-bold">${escapeHtml(t('ui.projectAccessModal.previewHeading'))}</h3>
        ${previewRows ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-project-access-preview><thead><tr><th>${escapeHtml(t('ui.projectAccessModal.typeUser'))}</th><th>${escapeHtml(t('ui.projectAccessModal.colRolesOverrides'))}</th><th>${escapeHtml(t('ui.projectAccessModal.colGrantedPermissions'))}</th></tr></thead><tbody>${previewRows}</tbody></table></div>` : `<div class="small text-body-secondary">${escapeHtml(t('ui.projectAccessModal.noUsersMatch'))}</div>`}
      </div>
      <div><h3 class="h6 fw-bold">${escapeHtml(t('ui.projectAccessModal.auditHeading'))}</h3>${events || `<div class="small text-body-secondary">${escapeHtml(t('ui.projectAccessModal.noAuditEvents'))}</div>`}</div>`;
  };

  const load = async () => {
    try {
      payload = await dataSource.getProjectAccess(projectId);
      render();
    } catch (error) {
      host.innerHTML = `<div class="alert alert-danger small mb-0">${escapeHtml(error.message || t('ui.projectAccessModal.loadFailed'))}</div>`;
    }
  };

  const save = async (entries, successMessage) => {
    try {
      payload = await dataSource.updateProjectAccess(projectId, { entries });
      render();
      toast(successMessage, { type: 'success' });
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('ui.projectAccessModal.updateFailed'), { type: 'danger', title: t('ui.projectAccessModal.title') });
    }
  };

  modal.el.addEventListener('change', (event) => {
    if (!event.target.matches('[data-pa-type]')) return;
    const type = event.target.value;
    const principalSelect = modal.el.querySelector('[data-pa-principal]');
    const principalWrap = modal.el.querySelector('[data-pa-principal-wrap]');
    const directoryWrap = modal.el.querySelector('[data-pa-directory-wrap]');
    if (type === 'user') {
      principalSelect.innerHTML = (payload?.users || []).map((u) => `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name)} (${escapeHtml(u.email || '')})</option>`).join('');
    } else if (type === 'group') {
      principalSelect.innerHTML = (payload?.groups || []).map((g) => `<option value="${escapeHtml(g.id)}">${escapeHtml(g.name)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('');
    }
    principalWrap.hidden = type === 'directory_group';
    directoryWrap.hidden = type !== 'directory_group';
  });

  modal.el.addEventListener('click', async (event) => {
    const remove = event.target.closest('[data-project-access-remove]');
    if (remove) {
      const index = Number(remove.dataset.projectAccessRemove);
      const entries = roleEntries(payload);
      if (!Number.isInteger(index) || index < 0 || index >= entries.length) return;
      entries.splice(index, 1);
      await save(entries, t('ui.projectAccessModal.entryRemoved'));
      return;
    }
    const add = event.target.closest('[data-project-access-add]');
    if (!add) return;
    const type = modal.el.querySelector('[data-pa-type]').value;
    const principalId = type === 'directory_group'
      ? (modal.el.querySelector('[data-pa-directory]').value || '').trim()
      : (modal.el.querySelector('[data-pa-principal]').value || '');
    const role = modal.el.querySelector('[data-pa-role]').value || '';
    if (!principalId || !role) {
      toast(t('ui.projectAccessModal.choosePrincipalRole'), { type: 'warning' });
      return;
    }
    add.disabled = true;
    const entries = roleEntries(payload);
    entries.push({ principalType: type, principalId, role });
    await save(entries, t('ui.projectAccessModal.entryAdded'));
    add.disabled = false;
  });

  modal.show();
  await load();
}
