/**
 * Project-local access management modal: user, support group and AD/LDAP
 * directory-group entries mapped to project roles, with effective access
 * preview, coverage warnings and audit history.
 */
import { dataSource } from '../data/index.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openModal } from './modal.js';

function typeLabel(type) {
  return type === 'user' ? 'User' : type === 'group' ? 'Support group' : 'AD/LDAP group';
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
    title: 'Project access',
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: '<div data-project-access><div class="small text-body-secondary">Loading project access...</div></div>',
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
  });
  const host = modal.el.querySelector('[data-project-access]');
  let payload = null;

  const render = () => {
    if (!payload) return;
    const canManage = Boolean(payload.permissions?.canManage) && !payload.project?.archived;
    const roleLabelMap = Object.fromEntries((payload.roleOptions || []).map((role) => [String(role.value), role.label]));
    const userNameMap = Object.fromEntries((payload.users || []).map((user) => [String(user.id), user.name]));
    const groupNameMap = Object.fromEntries((payload.groups || []).map((group) => [String(group.id), group.name]));
    const roleLabel = (role) => roleLabelMap[String(role)] || role;
    const principalName = (entry) => entry.principalType === 'user'
      ? (userNameMap[String(entry.principalId)] || entry.principalId)
      : entry.principalType === 'group' ? (groupNameMap[String(entry.principalId)] || entry.principalId) : entry.principalId;
    const roleOptions = (payload.roleOptions || []).map((role) => `<option value="${escapeHtml(role.value)}">${escapeHtml(role.label)}</option>`).join('');
    const userOptions = (payload.users || []).map((user) => `<option value="${escapeHtml(user.id)}">${escapeHtml(user.name)} (${escapeHtml(user.email || '')})</option>`).join('');
    const groupOptions = (payload.groups || []).map((group) => `<option value="${escapeHtml(group.id)}">${escapeHtml(group.name)}${group.code ? ` (${escapeHtml(group.code)})` : ''}</option>`).join('');
    const entriesHtml = (payload.entries || []).length
      ? payload.entries.map((entry, index) => `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom py-2" data-project-access-entry="${index}">
          <div><span class="tt-chip">${escapeHtml(typeLabel(entry.principalType))}</span> <strong>${escapeHtml(principalName(entry))}</strong> ${badge(roleLabel(entry.role), 'info', 'bi-person-badge')} ${entry.effective === false ? badge('Missing/inactive principal', 'warning', 'bi-exclamation-triangle') : ''}</div>
          ${canManage ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-project-access-remove="${index}" aria-label="Remove access entry" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
        </div>`).join('')
      : '<div class="small text-body-secondary py-2">No project ACL entries yet. Users-page scoped role assignments and tenant administrators still apply.</div>';
    const directHtml = (payload.directAssignments || []).length
      ? `<div class="mb-3"><div class="small fw-semibold mb-1">Users-page scoped assignments</div><div class="d-flex flex-wrap gap-2">${payload.directAssignments.map((a) => `<span class="tt-chip">${escapeHtml(a.userName)} - ${escapeHtml(roleLabel(a.role))}${a.active === false ? ' (inactive)' : ''}</span>`).join('')}</div></div>`
      : '';
    const previewRows = (payload.effectivePreview || []).map((row) => `<tr data-effective-user="${escapeHtml(row.userId)}"><td>${escapeHtml(row.userName)}<div class="tt-cell-sub">${escapeHtml(row.email || '')}</div></td><td>${(row.roles || []).length ? row.roles.map((r) => `<span class="tt-chip">${escapeHtml(roleLabel(r))}</span>`).join(' ') : '<span class="text-body-secondary">-</span>'} ${row.tenantAdminOverride ? badge('Tenant admin override', 'secondary', 'bi-shield-lock') : ''}</td><td class="small">${row.permissions?.view ? 'view ' : ''}${row.permissions?.work ? 'work ' : ''}${row.permissions?.ceremony ? 'ceremony ' : ''}${row.permissions?.manage ? 'manage' : ''}</td></tr>`).join('');
    const events = (payload.events || []).slice(0, 8).map((ev) => `<div class="small text-body-secondary py-1 border-bottom">${escapeHtml(String(ev.at || '').slice(0, 16).replace('T', ' '))} UTC - ${escapeHtml(ev.summary || ev.type || '')} by ${escapeHtml(ev.byName || 'System')}</div>`).join('');
    host.innerHTML = `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2"><div><span class="tt-mono">${escapeHtml(payload.project?.key || '')}</span> <strong>${escapeHtml(payload.project?.name || '')}</strong></div>${badge(`${payload.adminCoverage?.activeProjectManagers ?? 0} active project manager(s)`, (payload.adminCoverage?.activeProjectManagers ?? 0) >= 2 ? 'success' : 'warning', 'bi-people')}</div>
      ${payload.project?.archived ? '<div class="alert alert-secondary small" role="note">This project is archived and access is read-only.</div>' : ''}
      ${(payload.warnings || []).length ? `<div class="alert alert-warning small mb-3" role="note" data-project-access-warning><strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Access coverage</strong><ul class="mb-0 mt-1">${payload.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>` : ''}
      <div class="solution-block mb-3"><h3 class="h6 fw-bold">Project ACL entries</h3>${entriesHtml}</div>
      ${canManage ? `<div class="tt-card mb-3"><div class="tt-card-body" data-project-access-add-form>
        <h3 class="h6 fw-bold mb-2">Add access entry</h3>
        <div class="row g-2 align-items-end">
          <div class="col-md-3"><label class="form-label small fw-semibold">Principal type</label><select class="form-select form-select-sm" data-pa-type><option value="user">User</option><option value="group">Support group</option><option value="directory_group">AD/LDAP group</option></select></div>
          <div class="col-md-4" data-pa-principal-wrap><label class="form-label small fw-semibold">Principal</label><select class="form-select form-select-sm" data-pa-principal>${userOptions}</select></div>
          <div class="col-md-4" data-pa-directory-wrap hidden><label class="form-label small fw-semibold">AD/LDAP group DN or CN</label><input class="form-control form-control-sm" data-pa-directory maxlength="500" placeholder="CN=ProjectBoard,OU=Groups,DC=example"></div>
          <div class="col-md-3"><label class="form-label small fw-semibold">Project role</label><select class="form-select form-select-sm" data-pa-role>${roleOptions}</select></div>
          <div class="col-auto"><button type="button" class="btn btn-sm btn-primary" data-project-access-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add</button></div>
        </div>
        <div class="form-text">ACL entries grant project-scoped roles only inside this project; directory groups match the directory groups captured at the user's last LDAP/AD sync.</div>
      </div></div>` : ''}
      ${directHtml}
      <div class="mb-3"><h3 class="h6 fw-bold">Effective access preview</h3>
        ${previewRows ? `<div class="table-responsive"><table class="table table-sm align-middle mb-0" data-project-access-preview><thead><tr><th>User</th><th>Project roles / overrides</th><th>Granted project permissions</th></tr></thead><tbody>${previewRows}</tbody></table></div>` : '<div class="small text-body-secondary">No users currently match this project.</div>'}
      </div>
      <div><h3 class="h6 fw-bold">Access audit history</h3>${events || '<div class="small text-body-secondary">No project access changes recorded yet.</div>'}</div>`;
  };

  const load = async () => {
    try {
      payload = await dataSource.getProjectAccess(projectId);
      render();
    } catch (error) {
      host.innerHTML = `<div class="alert alert-danger small mb-0">${escapeHtml(error.message || 'Unable to load project access.')}</div>`;
    }
  };

  const save = async (entries, successMessage) => {
    try {
      payload = await dataSource.updateProjectAccess(projectId, { entries });
      render();
      toast(successMessage, { type: 'success' });
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || 'Unable to update project access.', { type: 'danger', title: 'Project access' });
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
      await save(entries, 'Project access entry removed.');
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
      toast('Choose a principal and project role.', { type: 'warning' });
      return;
    }
    add.disabled = true;
    const entries = roleEntries(payload);
    entries.push({ principalType: type, principalId, role });
    await save(entries, 'Project access entry added.');
    add.disabled = false;
  });

  modal.show();
  await load();
}
