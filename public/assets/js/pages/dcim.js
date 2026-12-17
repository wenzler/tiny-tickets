/**
 * DCIM / rack view: cascading country → location → room filters, plain object
 * search, accurate grid-row rack unit placement and drag/drop moves with an
 * explicit confirmation popup. Moves call the normal CI update API so capacity,
 * slot-overlap and dependency validation stay server-side.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

function roomCountry(room) {
  if (room.country) return room.country;
  const location = String(room.locationLabel || room.location || '');
  if (/london|manchester|leeds|birmingham/i.test(location)) return 'United Kingdom';
  if (/frankfurt|berlin|munich/i.test(location)) return 'Germany';
  if (/amsterdam/i.test(location)) return 'Netherlands';
  if (/paris/i.test(location)) return 'France';
  if (/dublin/i.test(location)) return 'Ireland';
  return 'Unspecified';
}

function roomLocation(room) {
  return room.locationLabel || room.location || 'Unspecified';
}

function assetRackLabel(asset) {
  const start = Math.max(1, Number(asset.rackPositionU) || 1);
  const height = Math.max(1, Number(asset.heightU) || 1);
  return height > 1 ? `U${start}–U${start + height - 1}` : `U${start}`;
}

function matchesSearch(asset, query) {
  if (!query) return false;
  const haystack = [
    asset.ciNumber, asset.name, asset.hostname, asset.ipAddress, asset.assetTag,
    asset.serialNumber, asset.model, asset.operatingSystem, asset.vendor,
  ].filter(Boolean).join(' ').toLowerCase();
  return haystack.includes(query);
}

export async function renderDcimPage(navCtx) {
  const canManage = store.can('assets.manage');
  const shell = renderShell({
    path: '/dcim',
    title: 'Data centre & racks',
    subtitle: 'Filter by country, location and room; drag servers/switches to empty rack units with confirmation.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/admin/assets"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>Assets &amp; CIs</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading DCIM…</div></div>',
  });

  let assets = [];
  try {
    assets = (await dataSource.listAssets()).rows || [];
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load assets');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const state = {
    country: navCtx.query?.country || '',
    location: navCtx.query?.location || '',
    room: navCtx.query?.room || '',
    search: navCtx.query?.q || '',
  };
  let draggedId = null;
  let lastMovedId = null;

  function derived() {
    const active = assets.filter((a) => !a.isDecommissioned);
    const rooms = active.filter((a) => a.type === 'room');
    const racks = active.filter((a) => a.type === 'rack');
    const nodes = active.filter((a) => ['server', 'switch'].includes(a.type));
    const byId = new Map(active.map((a) => [a.id, a]));
    return { rooms, racks, nodes, byId };
  }

  function distinct(values) {
    return [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b));
  }

  function ensureLayout() {
    shell.contentEl.innerHTML = `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
        <div>${canManage
          ? 'Choose a country, location and room to view its racks, or use the object search. Drag a server/switch block onto an empty rack unit; you will be asked to confirm the move before it is saved. Overlap and capacity checks run on the server.'
          : 'Read-only DCIM view: choose a country, location and room, or search for an object. Asset managers can drag and move servers/switches between rack units.'}
          The view shows only configuration items your role can access (tenant asset viewers see the whole register; scoped/owner-only roles see their permitted CIs).</div>
      </div>
      <div class="tt-card mb-3">
        <div class="tt-card-body">
          <div class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-country">Country</label>
              <select class="form-select" id="dcim-country" data-dcim-filter="country"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-location">Location</label>
              <select class="form-select" id="dcim-location" data-dcim-filter="location"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-room">Room</label>
              <select class="form-select" id="dcim-room" data-dcim-filter="room"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-search">Search for an object</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                <input class="form-control" id="dcim-search" type="search" data-dcim-search placeholder="CI, name, hostname, IP, serial, tag…" value="${escapeHtml(state.search)}" autocomplete="off">
              </div>
            </div>
          </div>
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
            <div class="small text-body-secondary" data-dcim-summary></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-dcim-clear><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Clear filters</button>
          </div>
        </div>
      </div>
      <div data-dcim-results></div>`;
  }

  function syncFilters() {
    const d = derived();
    const countryEl = shell.contentEl.querySelector('#dcim-country');
    const locationEl = shell.contentEl.querySelector('#dcim-location');
    const roomEl = shell.contentEl.querySelector('#dcim-room');
    if (!countryEl || !locationEl || !roomEl) return;

    const countries = distinct(d.rooms.map(roomCountry));
    if (state.country && !countries.includes(state.country)) state.country = '';
    countryEl.innerHTML = '<option value="">Select country…</option>' + countries.map((c) => `<option value="${escapeHtml(c)}"${c === state.country ? ' selected' : ''}>${escapeHtml(c)}</option>`).join('');
    countryEl.value = state.country;

    const locations = state.country ? distinct(d.rooms.filter((r) => roomCountry(r) === state.country).map(roomLocation)) : [];
    if (state.location && !locations.includes(state.location)) state.location = '';
    locationEl.disabled = !state.country;
    locationEl.innerHTML = state.country
      ? '<option value="">Select location…</option>' + locations.map((l) => `<option value="${escapeHtml(l)}"${l === state.location ? ' selected' : ''}>${escapeHtml(l)}</option>`).join('')
      : '<option value="">Choose a country first</option>';
    locationEl.value = state.location;

    const rooms = state.country && state.location
      ? d.rooms.filter((r) => roomCountry(r) === state.country && roomLocation(r) === state.location)
      : [];
    if (state.room && !rooms.some((r) => r.id === state.room)) state.room = '';
    roomEl.disabled = !state.location;
    roomEl.innerHTML = state.location
      ? '<option value="">Select room…</option>' + rooms.map((r) => `<option value="${escapeHtml(r.id)}"${r.id === state.room ? ' selected' : ''}>${escapeHtml(r.ciNumber)} · ${escapeHtml(r.name)}</option>`).join('')
      : '<option value="">Choose a location first</option>';
    roomEl.value = state.room;
  }

  function renderRack(rack, d, query) {
    const room = d.byId.get(rack.roomId);
    const cap = Math.max(1, Number(rack.rackCapacityU) || 42);
    const occupants = d.nodes.filter((n) => n.rackId === rack.id);
    const rows = [];
    for (let row = 1; row <= cap; row++) {
      const u = cap - row + 1;
      const occ = occupants.find((n) => {
        const start = Math.max(1, Number(n.rackPositionU) || 1);
        const height = Math.max(1, Number(n.heightU) || 1);
        return u >= start && u < start + height;
      });
      if (occ) {
        const start = Math.max(1, Number(occ.rackPositionU) || 1);
        const height = Math.max(1, Number(occ.heightU) || 1);
        const top = Math.min(cap, start + height - 1);
        if (u === top) {
          const span = top - Math.max(1, start) + 1;
          const isMatch = Boolean(query && matchesSearch(occ, query));
          const moved = occ.id === lastMovedId;
          const title = `${occ.ciNumber} · ${occ.name} (${occ.type}) ${assetRackLabel(occ)}${occ.hostname ? ' · ' + occ.hostname : ''}`;
          rows.push(`<div class="tt-rack-node ${escapeHtml(occ.type)}${isMatch ? ' tt-rack-node-match' : ''}${moved ? ' tt-rack-node-moved' : ''}"${canManage ? ' draggable="true"' : ''} data-asset-id="${escapeHtml(occ.id)}" style="grid-row: ${row} / span ${span};" title="${escapeHtml(title)}">
            <span class="tt-rack-node-u">${escapeHtml(assetRackLabel(occ))}</span>
            <span class="tt-rack-node-main"><strong>${escapeHtml(occ.ciNumber)}</strong> ${escapeHtml(occ.name)}</span>
          </div>`);
        }
      } else {
        rows.push(`<div class="tt-rack-slot" data-drop-u="${u}" style="grid-row: ${row} / span 1;" aria-label="Empty rack slot U${u}"><span class="tt-rack-u">U${u}</span></div>`);
      }
    }
    const occupiedU = occupants.reduce((sum, n) => sum + Math.max(1, Number(n.heightU) || 1), 0);
    return `<section class="tt-card mb-4 tt-rack-card" data-dcim-rack="${escapeHtml(rack.id)}" data-rack-id="${escapeHtml(rack.id)}">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title"><i class="bi bi-hdd-rack" aria-hidden="true"></i>${escapeHtml(rack.ciNumber)} · ${escapeHtml(rack.name)}</h2>
          <p class="tt-card-subtitle">${room ? `${escapeHtml(roomCountry(room))} · ${escapeHtml(roomLocation(room))} · Room: ${escapeHtml(room.name)}` : 'No room assigned'} · ${cap}U capacity · ${occupants.length} device${occupants.length === 1 ? '' : 's'} (${occupiedU}U used)</p>
        </div>
      </div>
      <div class="tt-card-body">
        <div class="tt-rack-wrap">
          <div class="tt-rack-scale" aria-hidden="true"><span>U${cap}</span><span>U${Math.round(cap / 2)}</span><span>U1</span></div>
          <div class="tt-rack-grid" style="grid-template-rows: repeat(${cap}, 25px);">${rows.join('')}</div>
        </div>
      </div>
    </section>`;
  }

  function renderResults() {
    const d = derived();
    const resultsEl = shell.contentEl.querySelector('[data-dcim-results]');
    const summaryEl = shell.contentEl.querySelector('[data-dcim-summary]');
    if (!resultsEl) return;
    if (!d.rooms.length || !d.racks.length) {
      if (summaryEl) summaryEl.textContent = 'No rooms or racks visible.';
      resultsEl.innerHTML = '<div class="tt-empty text-center py-5">Create room, rack and server/switch CIs in <a href="#/admin/assets">Assets &amp; CIs</a> to use the DCIM view.</div>';
      return;
    }
    const query = state.search.trim().toLowerCase();
    const scopeRacks = d.racks.filter((rack) => {
      const room = d.byId.get(rack.roomId);
      if (!room) return false;
      if (state.room) return room.id === state.room;
      if (state.location) {
        if (roomLocation(room) !== state.location) return false;
        if (state.country && roomCountry(room) !== state.country) return false;
        return true;
      }
      if (state.country) return roomCountry(room) === state.country;
      return true;
    });
    if (!query && !state.room) {
      const message = !state.country
        ? 'Select a country, location and room to view racks — or search for a server, switch or rack.'
        : (!state.location ? 'Select a location to continue.' : 'Select a room to show its racks — or use the search box.');
      if (summaryEl) summaryEl.textContent = message;
      resultsEl.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(message)}</div></div>`;
      return;
    }
    let visibleRacks = scopeRacks;
    let matchRackIds = null;
    if (query) {
      const matchingNodeRacks = new Set(d.nodes.filter((n) => n.rackId && matchesSearch(n, query)).map((n) => n.rackId));
      matchRackIds = new Set(scopeRacks.filter((r) => matchesSearch(r, query) || matchingNodeRacks.has(r.id)).map((r) => r.id));
      visibleRacks = scopeRacks.filter((r) => matchRackIds.has(r.id));
    }
    const nodeMatches = query ? d.nodes.filter((n) => visibleRacks.some((r) => r.id === n.rackId) && matchesSearch(n, query)).length : 0;
    if (summaryEl) {
      summaryEl.textContent = query
        ? `Search “${state.search.trim()}”: ${visibleRacks.length} rack${visibleRacks.length === 1 ? '' : 's'}, ${nodeMatches} matching device${nodeMatches === 1 ? '' : 's'}.`
        : `${visibleRacks.length} rack${visibleRacks.length === 1 ? '' : 's'} in the selected room.`;
    }
    resultsEl.innerHTML = visibleRacks.length
      ? visibleRacks.map((rack) => renderRack(rack, d, query)).join('')
      : `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">No racks or devices match the selected filters/search.</div></div>`;
  }

  function refresh() {
    syncFilters();
    renderResults();
  }

  ensureLayout();
  refresh();

  shell.contentEl.addEventListener('change', (event) => {
    const filter = event.target.closest('[data-dcim-filter]');
    if (!filter) return;
    const key = filter.dataset.dcimFilter;
    if (!['country', 'location', 'room'].includes(key)) return;
    state[key] = filter.value;
    if (key === 'country') { state.location = ''; state.room = ''; }
    else if (key === 'location') { state.room = ''; }
    refresh();
  });

  shell.contentEl.addEventListener('input', (event) => {
    if (!event.target.matches('[data-dcim-search]')) return;
    state.search = event.target.value || '';
    renderResults();
  });

  shell.contentEl.addEventListener('click', (event) => {
    if (!event.target.closest('[data-dcim-clear]')) return;
    state.country = '';
    state.location = '';
    state.room = '';
    state.search = '';
    const searchInput = shell.contentEl.querySelector('[data-dcim-search]');
    if (searchInput) searchInput.value = '';
    refresh();
  });

  if (!canManage) return;

  const clearHover = () => {
    shell.contentEl.querySelectorAll('.tt-rack-slot-hover').forEach((el) => el.classList.remove('tt-rack-slot-hover'));
  };

  shell.contentEl.addEventListener('dragstart', (event) => {
    const node = event.target.closest('.tt-rack-node');
    if (!node) return;
    draggedId = node.dataset.assetId || null;
    if (!draggedId) return;
    node.classList.add('tt-dragging');
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', draggedId);
    }
  });

  shell.contentEl.addEventListener('dragend', () => {
    draggedId = null;
    shell.contentEl.querySelectorAll('.tt-dragging').forEach((el) => el.classList.remove('tt-dragging'));
    clearHover();
  });

  shell.contentEl.addEventListener('dragover', (event) => {
    const slot = event.target.closest('.tt-rack-slot');
    if (!slot || !draggedId) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    clearHover();
    slot.classList.add('tt-rack-slot-hover');
  });

  shell.contentEl.addEventListener('dragleave', (event) => {
    const slot = event.target.closest('.tt-rack-slot');
    if (slot && !slot.contains(event.relatedTarget)) slot.classList.remove('tt-rack-slot-hover');
  });

  shell.contentEl.addEventListener('drop', async (event) => {
    const slot = event.target.closest('.tt-rack-slot');
    const rackEl = event.target.closest('[data-dcim-rack]');
    if (!slot || !rackEl) return;
    event.preventDefault();
    const assetId = draggedId || event.dataTransfer?.getData('text/plain') || '';
    clearHover();
    shell.contentEl.querySelectorAll('.tt-dragging').forEach((el) => el.classList.remove('tt-dragging'));
    draggedId = null;
    if (!assetId) return;
    const rackId = rackEl.dataset.dcimRack;
    const targetU = Number(slot.dataset.dropU);
    const d = derived();
    const asset = d.nodes.find((n) => n.id === assetId);
    const targetRack = d.byId.get(rackId);
    if (!asset || !targetRack || !targetU) return;
    if (asset.rackId === rackId && Number(asset.rackPositionU || 1) === targetU) {
      toast(`${asset.ciNumber} is already at U${targetU} in ${targetRack.ciNumber}.`, { type: 'info' });
      return;
    }
    const oldRack = asset.rackId ? d.byId.get(asset.rackId) : null;
    const fromLabel = oldRack ? `${oldRack.ciNumber} · ${oldRack.name} ${assetRackLabel(asset)}` : 'not rack-mounted';
    const height = Math.max(1, Number(asset.heightU) || 1);
    const confirmed = await confirmDialog({
      title: `Move ${asset.ciNumber}?`,
      message: `Move “${asset.name}” from ${fromLabel} to ${targetRack.ciNumber} · ${targetRack.name} at U${targetU}${height > 1 ? ` (spans ${assetRackLabel({ rackPositionU: targetU, heightU: height })})` : ''}.\n\nRack capacity and slot-overlap checks are enforced by the server.`,
      confirmLabel: 'Confirm move',
      variant: 'primary',
      iconName: 'bi-arrows-move',
    });
    if (!confirmed) return;
    try {
      await dataSource.updateAsset(assetId, { rackId, rackPositionU: targetU });
      lastMovedId = assetId;
      toast(`${asset.ciNumber} was moved to ${targetRack.ciNumber} · ${targetRack.name} at U${targetU}.`, { type: 'success', title: 'Rack updated' });
      assets = (await dataSource.listAssets()).rows || [];
      refresh();
      window.setTimeout(() => {
        lastMovedId = null;
        shell.contentEl.querySelectorAll('.tt-rack-node-moved').forEach((el) => el.classList.remove('tt-rack-node-moved'));
      }, 2400);
    } catch (error) {
      toast(error.message || 'Unable to move the configuration item.', { type: 'danger', title: 'Rack move blocked' });
      refresh();
    }
  });
}
