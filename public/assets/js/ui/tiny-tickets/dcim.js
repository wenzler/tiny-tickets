/**
 * DCIM / rack view: cascading country -> location -> room filters, plain object
 * search, accurate grid-row rack unit placement and drag/drop moves with an
 * explicit confirmation popup. Moves call the normal CI update API so capacity,
 * slot-overlap and dependency validation stay server-side.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, toast, confirmDialog } from '../../core/dom.js';
import { openModal, openFormModal } from '../../ui/modal.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { metaLabel } from '../../ui/meta.js';
import { renderEmptyState, renderAlert, renderCardHead } from '../../ui/components.js';
import { t } from '../../i18n/messages.js';

function roomCountry(room) {
  if (room.country) return room.country;
  const location = String(room.location ? metaLabel('assetLocations', room.location, room.location) : '');
  if (/london|manchester|leeds|birmingham/i.test(location)) return t('pages.dcim.countryUnitedKingdom');
  if (/frankfurt|berlin|munich/i.test(location)) return t('pages.dcim.countryGermany');
  if (/amsterdam/i.test(location)) return t('pages.dcim.countryNetherlands');
  if (/paris/i.test(location)) return t('pages.dcim.countryFrance');
  if (/dublin/i.test(location)) return t('pages.dcim.countryIreland');
  return t('pages.dcim.unspecified');
}

function roomLocation(room) {
  return room.location ? metaLabel('assetLocations', room.location, room.location) : t('pages.dcim.unspecified');
}

function assetRackLabel(asset) {
  const start = Math.max(1, Number(asset.rackPositionU) || 1);
  const height = Math.max(1, Number(asset.heightU) || 1);
  return height > 1 ? `U${start}-U${start + height - 1}` : `U${start}`;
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
  const shell = renderShell({
    path: '/dcim',
    title: t('pages.dcim.title'),
    subtitle: t('pages.dcim.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/configuration"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(t('nav.configurationItems'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.dcim.loading'))}</div></div>`,
  });

  let assets = [];
  try {
    assets = (await dataSource.listAssets()).rows || [];
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.dcim.unableLoadAssets'));
    return;
  }
  if (!navCtx.isCurrent()) return;
  const canManageAsset = (asset) => canOperation('asset', 'update', asset, { capabilityFallback: ['app:tiny_tickets:assets.manage'] });
  const canManage = assets.some((asset) => canManageAsset(asset));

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
    const unracked = nodes.filter((a) => !a.rackId);
    const byId = new Map(active.map((a) => [a.id, a]));
    return { rooms, racks, nodes, unracked, byId };
  }

  function distinct(values) {
    return [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b));
  }

  function ensureLayout() {
    shell.contentEl.innerHTML = `
      ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: `<div>${canManage
          ? escapeHtml(t('pages.dcim.introManage'))
          : escapeHtml(t('pages.dcim.introReadOnly'))}
          ${escapeHtml(t('pages.dcim.introScope'))}</div>` })}
      <div class="tt-card mb-3">
        <div class="tt-card-body">
          <div class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-country">${escapeHtml(t('pages.dcim.country'))}</label>
              <select class="form-select" id="dcim-country" data-dcim-filter="country"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-location">${escapeHtml(t('pages.dcim.location'))}</label>
              <select class="form-select" id="dcim-location" data-dcim-filter="location"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-room">${escapeHtml(t('pages.dcim.room'))}</label>
              <select class="form-select" id="dcim-room" data-dcim-filter="room"></select>
            </div>
            <div class="col-12 col-md-3">
              <label class="form-label tt-label" for="dcim-search">${escapeHtml(t('pages.dcim.searchLabel'))}</label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                <input class="form-control" id="dcim-search" type="search" data-dcim-search placeholder="${escapeHtml(t('pages.dcim.searchPlaceholder'))}" value="${escapeHtml(state.search)}" autocomplete="off">
              </div>
            </div>
          </div>
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
            <div class="small text-body-secondary" data-dcim-summary></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-dcim-clear><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.dcim.clearFilters'))}</button>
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
    countryEl.innerHTML = `<option value="">${escapeHtml(t('pages.dcim.selectCountry'))}</option>` + countries.map((c) => `<option value="${escapeHtml(c)}"${c === state.country ? ' selected' : ''}>${escapeHtml(c)}</option>`).join('');
    countryEl.value = state.country;

    const locations = state.country ? distinct(d.rooms.filter((r) => roomCountry(r) === state.country).map(roomLocation)) : [];
    if (state.location && !locations.includes(state.location)) state.location = '';
    locationEl.disabled = !state.country;
    locationEl.innerHTML = state.country
      ? `<option value="">${escapeHtml(t('pages.dcim.selectLocation'))}</option>` + locations.map((l) => `<option value="${escapeHtml(l)}"${l === state.location ? ' selected' : ''}>${escapeHtml(l)}</option>`).join('')
      : `<option value="">${escapeHtml(t('pages.dcim.chooseCountryFirst'))}</option>`;
    locationEl.value = state.location;

    const rooms = state.country && state.location
      ? d.rooms.filter((r) => roomCountry(r) === state.country && roomLocation(r) === state.location)
      : [];
    if (state.room && !rooms.some((r) => r.id === state.room)) state.room = '';
    roomEl.disabled = !state.location;
    roomEl.innerHTML = state.location
      ? `<option value="">${escapeHtml(t('pages.dcim.selectRoom'))}</option>` + rooms.map((r) => `<option value="${escapeHtml(r.id)}"${r.id === state.room ? ' selected' : ''}>${escapeHtml(r.ciNumber)} - ${escapeHtml(r.name)}</option>`).join('')
      : `<option value="">${escapeHtml(t('pages.dcim.chooseLocationFirst'))}</option>`;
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
          const title = `${occ.ciNumber} - ${occ.name} (${occ.type}) ${assetRackLabel(occ)}${occ.hostname ? ' - ' + occ.hostname : ''}`;
          rows.push(`<div class="tt-rack-node ${escapeHtml(occ.type)}${isMatch ? ' tt-rack-node-match' : ''}${moved ? ' tt-rack-node-moved' : ''}"${canManageAsset(occ) ? ' draggable="true"' : ''} data-asset-id="${escapeHtml(occ.id)}" style="grid-row: ${row} / span ${span};" title="${escapeHtml(title)}">
            <span class="tt-rack-node-u">${escapeHtml(assetRackLabel(occ))}</span>
            <span class="tt-rack-node-main"><strong>${escapeHtml(occ.ciNumber)}</strong> ${escapeHtml(occ.name)}</span>
          </div>`);
        }
      } else {
        const rackEditable = canManageAsset(rack);
        const actionAttrs = rackEditable
          ? ` data-rack-id="${escapeHtml(rack.id)}" role="button" tabindex="0" title="${escapeHtml(t('pages.dcim.slotActionTitle', { rack: rack.ciNumber, u }))}" aria-label="${escapeHtml(t('pages.dcim.slotActionAria', { u }))}"`
          : ` aria-label="${escapeHtml(t('pages.dcim.slotAria', { u }))}"`;
        rows.push(`<div class="tt-rack-slot${rackEditable ? ' tt-rack-slot-action' : ''}" data-drop-u="${u}" ${actionAttrs} style="grid-row: ${row} / span 1;"><span class="tt-rack-u">U${u}</span>${rackEditable ? '<span class="tt-rack-slot-add" aria-hidden="true"><i class="bi bi-plus-lg"></i></span>' : ''}</div>`);
      }
    }
    const occupiedU = occupants.reduce((sum, n) => sum + Math.max(1, Number(n.heightU) || 1), 0);
    const roomLabel = room
      ? `${escapeHtml(roomCountry(room))} - ${escapeHtml(roomLocation(room))} - ${escapeHtml(t('pages.dcim.roomPrefix', { room: room.name }))}`
      : escapeHtml(t('pages.dcim.noRoomAssigned'));
    const subtitleHtml = `${roomLabel} - ${escapeHtml(t('pages.dcim.capacity', { capacity: cap }))} - ${escapeHtml(t(occupants.length === 1 ? 'pages.dcim.deviceOne' : 'pages.dcim.deviceMany', { count: occupants.length }))} (${escapeHtml(t('pages.dcim.usedU', { used: occupiedU }))})`;
    return `<section class="tt-card mb-4 tt-rack-card" data-dcim-rack="${escapeHtml(rack.id)}" data-rack-id="${escapeHtml(rack.id)}">
      ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-rack" aria-hidden="true"></i>${escapeHtml(rack.ciNumber)} - ${escapeHtml(rack.name)}`, subtitleHtml })}
      <div class="tt-card-body">
        <div class="tt-rack-wrap">
          <div class="tt-rack-scale" aria-hidden="true"><span>U${cap}</span><span>U${Math.round(cap / 2)}</span><span>U1</span></div>
          <div class="tt-rack-grid" style="grid-template-rows: repeat(${cap}, 25px);">${rows.join('')}</div>
        </div>
      </div>
    </section>`;
  }

  function unrackedHtml(d) {
    if (!d.unracked.length || !d.unracked.some(canManageAsset)) return '';
    const sorted = [...d.unracked].sort((a, b) => String(a.ciNumber || '').localeCompare(String(b.ciNumber || ''), undefined, { numeric: true }));
    return `<section class="tt-card mb-3" data-dcim-unracked-panel>
      ${renderCardHead({ titleHtml: `<i class="bi bi-inbox" aria-hidden="true"></i>${escapeHtml(t('pages.dcim.unrackedTitle', { count: sorted.length }))}`, subtitleHtml: escapeHtml(t('pages.dcim.unrackedSubtitle')) })}
      <div class="tt-card-body pt-1">
        <details${sorted.length <= 8 ? ' open' : ''}>
          <summary class="small text-body-secondary mb-2">${escapeHtml(t('pages.dcim.showUnracked'))}</summary>
          <div class="tt-unracked-list">
            ${sorted.map((n) => `<div class="tt-unracked-item" draggable="true" data-dcim-draggable data-asset-id="${escapeHtml(n.id)}" title="${escapeHtml(t('pages.dcim.dragTitle', { ci: n.ciNumber, name: n.name }))}">
              <span class="tt-unracked-main"><strong>${escapeHtml(n.ciNumber)}</strong> ${escapeHtml(n.name)}</span>
              <span class="tt-unracked-meta">${escapeHtml(n.type)} - ${Math.max(1, Number(n.heightU) || 1)}U</span>
            </div>`).join('')}
          </div>
        </details>
      </div>
    </section>`;
  }

  function renderResults() {
    const d = derived();
    const resultsEl = shell.contentEl.querySelector('[data-dcim-results]');
    const summaryEl = shell.contentEl.querySelector('[data-dcim-summary]');
    if (!resultsEl) return;
    if (!d.rooms.length || !d.racks.length) {
      if (summaryEl) summaryEl.textContent = t('pages.dcim.noRoomsVisible');
      const linkHtml = `<a href="#/configuration">${escapeHtml(t('pages.dcim.assetsLink'))}</a>`;
      resultsEl.innerHTML = unrackedHtml(d) + renderEmptyState({ icon: "bi-inbox", contentHtml: t('pages.dcim.emptyCreate', { link: linkHtml }), className: 'py-2' });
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
        ? t('pages.dcim.selectPrompt')
        : (!state.location ? t('pages.dcim.selectLocationPrompt') : t('pages.dcim.selectRoomPrompt'));
      if (summaryEl) summaryEl.textContent = message;
      resultsEl.innerHTML = unrackedHtml(d) + `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(message)}</div></div>`;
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
      const rackLabel = t(visibleRacks.length === 1 ? 'pages.dcim.rackOne' : 'pages.dcim.rackMany', { count: visibleRacks.length });
      summaryEl.textContent = query
        ? t('pages.dcim.searchSummary', {
          query: state.search.trim(),
          racks: rackLabel,
          devices: t(nodeMatches === 1 ? 'pages.dcim.matchingDeviceOne' : 'pages.dcim.matchingDeviceMany', { count: nodeMatches }),
        })
        : t('pages.dcim.racksInRoom', { racks: rackLabel });
    }
    resultsEl.innerHTML = unrackedHtml(d) + (visibleRacks.length
      ? visibleRacks.map((rack) => renderRack(rack, d, query)).join('')
      : `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.dcim.noMatches'))}</div></div>`);
  }

  function refresh() {
    syncFilters();
    renderResults();
  }

  async function reloadAssets() {
    assets = (await dataSource.listAssets()).rows || [];
  }

  async function moveAssetToSlot(asset, targetRack, targetU) {
    const d = derived();
    if (asset.rackId === targetRack.id && Number(asset.rackPositionU || 1) === targetU) {
      toast(t('pages.dcim.alreadyAt', { ci: asset.ciNumber, u: targetU, rack: targetRack.ciNumber }), { type: 'info' });
      return false;
    }
    const oldRack = asset.rackId ? d.byId.get(asset.rackId) : null;
    const fromLabel = oldRack ? `${oldRack.ciNumber} - ${oldRack.name} ${assetRackLabel(asset)}` : t('pages.dcim.notRackMounted');
    const height = Math.max(1, Number(asset.heightU) || 1);
    const targetLabel = `${targetRack.ciNumber} - ${targetRack.name}`;
    const span = height > 1 ? t('pages.dcim.spanSuffix', { range: assetRackLabel({ rackPositionU: targetU, heightU: height }) }) : '';
    const confirmed = await confirmDialog({
      title: oldRack ? t('pages.dcim.moveTitle', { ci: asset.ciNumber }) : t('pages.dcim.placeTitle', { ci: asset.ciNumber }),
      message: t(oldRack ? 'pages.dcim.moveMessage' : 'pages.dcim.placeMessage', {
        name: asset.name, from: fromLabel, to: targetLabel, u: targetU, span,
      }),
      confirmLabel: oldRack ? t('pages.dcim.confirmMove') : t('pages.dcim.placeDevice'),
      variant: 'primary',
      iconName: oldRack ? 'bi-arrows-move' : 'bi-box-arrow-in-down',
    });
    if (!confirmed) return false;
    try {
      await dataSource.updateAsset(asset.id, { rackId: targetRack.id, rackPositionU: targetU });
      lastMovedId = asset.id;
      toast(t(oldRack ? 'pages.dcim.movedToast' : 'pages.dcim.placedToast', { ci: asset.ciNumber, rack: targetLabel, u: targetU }), { type: 'success', title: t('pages.dcim.rackUpdatedTitle') });
      await reloadAssets();
      refresh();
      window.setTimeout(() => {
        lastMovedId = null;
        shell.contentEl.querySelectorAll('.tt-rack-node-moved').forEach((el) => el.classList.remove('tt-rack-node-moved'));
      }, 2400);
      return true;
    } catch (error) {
      toast(error.message || t('pages.dcim.rackUpdateFailedMessage'), { type: 'danger', title: t('pages.dcim.rackUpdateBlockedTitle') });
      refresh();
      return false;
    }
  }

  function openSlotModal(rackId, targetU) {
    const d = derived();
    const rack = d.byId.get(rackId);
    if (!rack || !Number.isInteger(targetU) || targetU < 1) return;
    const room = d.byId.get(rack.roomId);
    const nodes = [...d.nodes].sort((a, b) => {
      const au = a.rackId ? 1 : 0;
      const bu = b.rackId ? 1 : 0;
      return au - bu || String(a.ciNumber || '').localeCompare(String(b.ciNumber || ''), undefined, { numeric: true });
    });
    const optionHtml = nodes.map((n) => {
      const currRack = n.rackId ? d.byId.get(n.rackId) : null;
      const where = currRack ? `${currRack.ciNumber} ${assetRackLabel(n)}` : t('pages.dcim.unrackedOption');
      return `<option value="${escapeHtml(n.id)}">${escapeHtml(`${n.ciNumber} - ${n.name} (${n.type}, ${Math.max(1, Number(n.heightU) || 1)}U) - ${where}`)}</option>`;
    }).join('');
    const roomPart = room ? `${escapeHtml(roomCountry(room))} - ${escapeHtml(roomLocation(room))} - ${escapeHtml(t('pages.dcim.roomPrefix', { room: room.name }))} - ` : '';
    const slotInfo = t('pages.dcim.slotInfo', {
      rack: `<strong>${escapeHtml(rack.ciNumber)}</strong>`,
      position: `<strong>U${targetU}</strong>`,
    });
    const modal = openModal({
      title: `${rack.ciNumber} - ${rack.name} - U${targetU}`,
      size: 'modal-lg',
      bodyHtml: `
        ${renderAlert({ tone: "info", icon: "bi-hdd-rack", contentHtml: `<div>${roomPart}${slotInfo}</div>` })}
        <div class="mb-3">
          <label class="form-label tt-label" for="dcim-place-asset">${escapeHtml(t('pages.dcim.placeLabel'))}</label>
          <select class="form-select" id="dcim-place-asset"><option value="">${escapeHtml(t('pages.dcim.chooseCi'))}</option>${optionHtml}</select>
          <div class="form-text">${escapeHtml(t('pages.dcim.placeHelp'))}</div>
          <button type="button" class="btn btn-outline-primary btn-sm mt-2" data-dcim-place-selected><i class="bi bi-box-arrow-in-down me-1" aria-hidden="true"></i>${escapeHtml(t('pages.dcim.placeSelected'))}</button>
        </div>
        <hr>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
          <div>
            <div class="fw-semibold">${escapeHtml(t('pages.dcim.newInSlotTitle'))}</div>
            <div class="small text-body-secondary">${escapeHtml(t('pages.dcim.newInSlotHelp'))}</div>
          </div>
          <button type="button" class="btn btn-primary" data-dcim-create-in-slot><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.dcim.createInSlot'))}</button>
        </div>`,
    });
    modal.el.addEventListener('click', async (event) => {
      if (event.target.closest('[data-dcim-place-selected]')) {
        const select = modal.el.querySelector('#dcim-place-asset');
        const assetId = select ? select.value : '';
        if (!assetId) {
          toast(t('pages.dcim.chooseServerToast'), { type: 'info' });
          return;
        }
        const asset = d.nodes.find((n) => n.id === assetId);
        if (!asset) return;
        modal.hide();
        await moveAssetToSlot(asset, rack, targetU);
        return;
      }
      if (event.target.closest('[data-dcim-create-in-slot]')) {
        modal.hide();
        try {
          const created = await openFormModal({
            title: t('pages.dcim.newCiTitle', { rack: rack.ciNumber, u: targetU }),
            formName: 'asset',
            size: 'modal-xl',
            values: {
              type: 'server',
              lifecycleStatus: 'active',
              criticality: 'medium',
              environment: 'production',
              rackId: rack.id,
              rackPositionU: String(targetU),
              heightU: '1',
            },
            intro: renderAlert({
              tone: "info",
              icon: "bi-hdd-rack",
              contentHtml: t('pages.dcim.newCiIntro', {
                rack: `<strong>${escapeHtml(rack.ciNumber)} - ${escapeHtml(rack.name)}</strong>`,
                position: `<strong>U${targetU}</strong>`,
              }),
            }),
            submitLabel: t('pages.dcim.createCiSubmit'),
            busyLabel: t('pages.dcim.createCiBusy'),
            onSubmit: async (values) => dataSource.createAsset(values),
          });
          if (created) {
            lastMovedId = created.id;
            toast(t('pages.dcim.createdToast', {
              ci: created.ciNumber || 'CI',
              name: created.name,
              rack: `${rack.ciNumber} - ${rack.name}`,
              u: targetU,
            }), { type: 'success', title: t('pages.dcim.ciCreatedTitle') });
            await reloadAssets();
            refresh();
            window.setTimeout(() => {
              lastMovedId = null;
              shell.contentEl.querySelectorAll('.tt-rack-node-moved').forEach((el) => el.classList.remove('tt-rack-node-moved'));
            }, 2400);
          }
        } catch (error) {
          toast(error.message || t('pages.dcim.createCiFailedMessage'), { type: 'danger', title: t('pages.dcim.createCiFailedTitle') });
        }
      }
    });
    modal.show();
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
    const node = event.target.closest('.tt-rack-node, .tt-unracked-item');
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
    await moveAssetToSlot(asset, targetRack, targetU);
  });

  shell.contentEl.addEventListener('click', (event) => {
    const slot = event.target.closest('.tt-rack-slot-action');
    if (!slot) return;
    const rackId = slot.dataset.rackId || slot.closest('[data-dcim-rack]')?.dataset.dcimRack || '';
    const targetU = Number(slot.dataset.dropU);
    if (rackId) openSlotModal(rackId, targetU);
  });

  shell.contentEl.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    const slot = event.target.closest('.tt-rack-slot-action');
    if (!slot) return;
    event.preventDefault();
    const rackId = slot.dataset.rackId || slot.closest('[data-dcim-rack]')?.dataset.dcimRack || '';
    const targetU = Number(slot.dataset.dropU);
    if (rackId) openSlotModal(rackId, targetU);
  });
}
