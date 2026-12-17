import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderDcimPage(navCtx) {
  const canManage = store.can('assets.manage');
  const shell = renderShell({ path: '/dcim', title: 'Data centre & racks', subtitle: 'Rooms contain racks; racks contain servers/switches. Drag a server/switch onto a rack slot to move it.', actionsHtml: '<a class="btn btn-outline-secondary" href="#/admin/assets"><i class="bi bi-hdd-stack me-1"></i>Assets &amp; CIs</a>', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading DCIM…</div></div>' });
  let assets;
  try { assets = (await dataSource.listAssets()).rows || []; } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load assets'); return; }
  if (!navCtx.isCurrent()) return;
  const rooms = assets.filter(a => a.type === 'room');
  const racks = assets.filter(a => a.type === 'rack');
  const nodes = assets.filter(a => ['server','switch'].includes(a.type));
  const byId = new Map(assets.map(a => [a.id, a]));
  function render() {
    if (!racks.length) { shell.contentEl.innerHTML = '<div class="tt-empty text-center py-5">Create room/rack/server CIs in Assets &amp; CIs to use the DCIM view.</div>'; return; }
    shell.contentEl.innerHTML = `<div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i>${canManage ? 'Drag a server or switch block and drop it on a rack slot (U position) to move it. Overlap and capacity checks run on the server.' : 'Read-only DCIM view. Asset managers can drag servers/switches between rack slots.'}</div>${racks.map(rack => {
      const room = rack.roomId ? byId.get(rack.roomId) : null;
      const cap = rack.rackCapacityU || 42;
      const occupants = nodes.filter(n => n.rackId === rack.id);
      const slots = [];
      for (let u = cap; u >= 1; u--) {
        const occ = occupants.find(n => { const s = n.rackPositionU || 1; return u >= s && u < s + (n.heightU || 1); });
        slots.push({ u, occ, isStart: occ && (occ.rackPositionU || 1) === u });
      }
      return `<div class="tt-card mb-4" data-rack-id="${escapeHtml(rack.id)}"><div class="tt-card-head"><div><h2 class="tt-card-title">${escapeHtml(rack.ciNumber)} · ${escapeHtml(rack.name)}</h2><p class="tt-card-subtitle">${room ? 'Room: ' + escapeHtml(room.name) : 'No room'} · ${cap}U capacity</p></div></div><div class="tt-card-body"><div class="tt-rack-grid">${slots.map(slot => slot.occ ? (slot.isStart ? `<div class="tt-rack-node ${slot.occ.type}" draggable="${canManage ? 'true' : 'false'}" data-asset-id="${escapeHtml(slot.occ.id)}" style="grid-row: span ${slot.occ.heightU || 1}"><strong>${escapeHtml(slot.occ.ciNumber)}</strong> ${escapeHtml(slot.occ.name)} <span class="text-body-secondary">(${slot.occ.heightU || 1}U @ U${slot.occ.rackPositionU || 1})</span></div>` : '') : `<div class="tt-rack-slot" data-drop-u="${slot.u}"><span>U${slot.u}</span></div>`).join('')}</div></div></div>`;
    }).join('')}`;
  }
  render();
  if (!canManage) return;
  let dragId = null;
  shell.app.addEventListener('dragstart', (e) => { const n = e.target.closest('.tt-rack-node'); if (!n) return; dragId = n.dataset.assetId; e.dataTransfer?.setData('text/plain', dragId); });
  shell.app.addEventListener('dragover', (e) => { if (e.target.closest('.tt-rack-slot')) e.preventDefault(); });
  shell.app.addEventListener('drop', async (e) => {
    const slot = e.target.closest('.tt-rack-slot'); const rackEl = e.target.closest('[data-rack-id]'); if (!slot || !rackEl) return;
    e.preventDefault(); const assetId = dragId || e.dataTransfer?.getData('text/plain'); if (!assetId) return;
    const u = Number(slot.dataset.dropU); const rackId = rackEl.dataset.rackId;
    try { await dataSource.updateAsset(assetId, { rackId, rackPositionU: u }); toast('Server/switch moved in rack.', { type: 'success' }); assets = (await dataSource.listAssets()).rows || []; render(); } catch (err) { toast(err.message || 'Unable to move CI.', { type: 'danger', title: 'Rack move blocked' }); }
  });
}
