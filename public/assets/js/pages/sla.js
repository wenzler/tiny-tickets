import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderSlaPage(navCtx) {
  const shell = renderShell({ path: '/admin/sla', title: 'SLA levels', subtitle: 'One tenant-wide SLA matrix spread by CI business criticality and environment.', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading SLA levels…</div></div>' });
  let data;
  try { data = await dataSource.listSlaLevels(); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load SLA levels'); return; }
  if (!navCtx.isCurrent()) return;
  let rows = data.levels || [];
  function render() {
    shell.contentEl.innerHTML = `<div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">SLA levels</h2><p class="tt-card-subtitle">SLO reporting compares service incidents against the level matching the service CI criticality and environment. Edit targets inline with the edit button.</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0"><thead><tr><th>Level</th><th>Criticality</th><th>Environment</th><th>Response (m)</th><th>Resolution (m)</th><th>Availability</th><th></th></tr></thead><tbody>${rows.map(r=>`<tr><td>${escapeHtml(r.name)}</td><td>${escapeHtml(r.criticality)}</td><td>${escapeHtml(r.environment)}</td><td>${r.responseMinutes}</td><td>${r.resolutionMinutes}</td><td>${escapeHtml(r.availabilityTarget||'—')}</td><td class="text-end"><button class="btn btn-sm btn-outline-secondary" data-action="edit-sla" data-id="${escapeHtml(r.id)}">Edit</button></td></tr>`).join('')}</tbody></table></div></div></div>`;
  }
  render();
  shell.app.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-action="edit-sla"]'); if (!b) return;
    const row = rows.find(x => x.id === b.dataset.id); if (!row) return;
    try { const updated = await openFormModal({ title: `Edit ${row.name}`, formName: 'sla_level', values: { name: row.name, responseMinutes: row.responseMinutes, resolutionMinutes: row.resolutionMinutes, availabilityTarget: row.availabilityTarget || '' }, submitLabel: 'Save SLA level', onSubmit: (v) => dataSource.updateSlaLevel(row.id, v) }); if (updated) { toast('SLA level saved.', { type: 'success' }); rows = rows.map(x => x.id === updated.id ? updated : x); render(); } } catch (err) { toast(err.message || 'Unable to save SLA level.', { type: 'danger' }); }
  });
}
