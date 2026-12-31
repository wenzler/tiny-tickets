/**
 * Asset & configuration item (CMDB) register.
 *
 * Manages services, software and servers with common ITIL CI attributes.
 * Forms are rendered from config/forms/asset.json and
 * config/forms/decommission_asset.json. Incidents link to these CIs from the
 * incident create/edit forms (ticket_create.json / ticket_update.json).
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { renderTableSkeleton, renderFilterBar, renderAlert, renderChip, renderCardHead } from '../../ui/components.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../../ui/table.js';
import { openFormModal, openModal } from '../../ui/modal.js';
import { toAssetView, toTicketView } from '../../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { emptyState, statusBadge, priorityBadge } from '../../ui/ticket-widgets.js';
import { createAttachmentsPanel } from '../../ui/attachments.js';
import { contactButton } from '../../ui/contacts.js';
import { renderDecoration } from '../../ui/decoration.js';
import { infoRow } from '../../ui/components.js';
import { assetCriticalityBadge, assetLifecycleBadge, assetTypeBadge } from '../../ui/decorators/assets.js';
import { metaLabel, metaIcon, assetOptionLabel } from '../../ui/meta.js';
import { t } from '../../i18n/messages.js';


function valueOrDash(value) {
  return value === null || value === undefined || value === '' ? '<span class="text-body-secondary fw-normal">-</span>' : escapeHtml(value);
}

function customFieldLabel(key) {
  const raw = String(key ?? '').trim();
  if (!raw) return '';
  const human = raw
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/[_-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
  return human || raw;
}

function editValues(asset) {
  const text = (value) => (value === null || value === undefined ? '' : String(value));
  return {
    name: asset.name,
    type: asset.type,
    lifecycleStatus: asset.lifecycleStatus,
    criticality: asset.criticality,
    environment: asset.environment,
    vendor: text(asset.vendor),
    description: text(asset.description),
    ownerId: text(asset.ownerId),
    supportGroupId: text(asset.supportGroupId),
    location: text(asset.location),
    goLiveDate: text(asset.goLiveDate),
    endOfSupportDate: text(asset.endOfSupportDate),
    reviewDate: text(asset.reviewDate),
    notes: text(asset.notes),
    serviceHours: text(asset.serviceHours),
    availabilityTarget: text(asset.availabilityTarget),
    version: text(asset.version),
    licenseType: text(asset.licenseType),
    licenseCount: asset.licenseCount === null || asset.licenseCount === undefined ? '' : String(asset.licenseCount),
    licenseExpiry: text(asset.licenseExpiry),
    hostname: text(asset.hostname),
    ipAddress: text(asset.ipAddress),
    operatingSystem: text(asset.operatingSystem),
    model: text(asset.model),
    serialNumber: text(asset.serialNumber),
    assetTag: text(asset.assetTag),
    category: text(asset.category),
    roomId: text(asset.roomId),
    rackId: text(asset.rackId),
    rackCapacity: text(asset.rackCapacity),
    rackCapacityU: text(asset.rackCapacityU),
    heightU: text(asset.heightU),
    rackPositionU: text(asset.rackPositionU),
    powerDrawWatts: text(asset.powerDrawWatts),
    portCount: text(asset.portCount),
    networkId: text(asset.networkId),
    refreshDate: text(asset.refreshDate),
    vendorSupportEndDate: text(asset.vendorSupportEndDate),
    complianceStatus: text(asset.complianceStatus),
    complianceExpiry: text(asset.complianceExpiry),
    lastVerifiedAt: text(asset.lastVerifiedAt),
    dependsOnIds: Array.isArray(asset.dependsOnIds) ? [...asset.dependsOnIds] : [],
    networkInterfaces: Array.isArray(asset.networkInterfaces) ? asset.networkInterfaces : [],
    customFields: asset.customFields && typeof asset.customFields === 'object' && !Array.isArray(asset.customFields) ? asset.customFields : {},
    customerOrganisationId: text(asset.customerOrganisationId),
    siteId: text(asset.siteId),
    contractId: text(asset.contractId),
  };
}

function assetDetailHtml(asset) {
  const linked = (asset.linkedIncidents || []).map(toTicketView);
  const typeFields = [];
  if (asset.type === 'service') {
    typeFields.push(infoRow(t('pages.assets.serviceHours'), valueOrDash(asset.serviceHours ? metaLabel('serviceHours', asset.serviceHours, asset.serviceHours) : null)));
    typeFields.push(infoRow(t('pages.assets.availabilityTarget'), valueOrDash(asset.availabilityTarget ? metaLabel('availabilityTargets', asset.availabilityTarget, asset.availabilityTarget) : null)));
  } else if (asset.type === 'software') {
    typeFields.push(infoRow(t('pages.assets.vendor'), valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow(t('pages.assets.version'), valueOrDash(asset.version)));
    typeFields.push(infoRow(t('pages.assets.licenceType'), valueOrDash(asset.licenseType ? metaLabel('licenseTypes', asset.licenseType, asset.licenseType) : null)));
    typeFields.push(infoRow(t('pages.assets.licenceCount'), valueOrDash(asset.licenseCount)));
    typeFields.push(infoRow(t('pages.assets.licenceExpiry'), valueOrDash(asset.licenseExpiryLabel)));
  } else if (asset.type === 'room') {
    typeFields.push(infoRow(t('pages.assets.rackCapacity'), valueOrDash(asset.rackCapacity ? t('pages.assets.rackCount', { count: asset.rackCapacity }) : null)));
  } else if (asset.type === 'rack') {
    typeFields.push(infoRow(t('pages.assets.room'), valueOrDash(asset.roomId)));
    typeFields.push(infoRow(t('pages.assets.rackCapacity'), valueOrDash(asset.rackCapacityU ? `${asset.rackCapacityU}U` : null)));
  } else if (asset.type === 'network') {
    typeFields.push(infoRow(t('pages.assets.vendor'), valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow(t('pages.assets.notesSubnet'), valueOrDash(asset.notes)));
  } else if (asset.type === 'switch') {
    typeFields.push(infoRow(t('pages.assets.hostnameFqdn'), valueOrDash(asset.hostname)));
    typeFields.push(infoRow(t('pages.assets.ipAddress'), valueOrDash(asset.ipAddress)));
    typeFields.push(infoRow(t('pages.assets.vendorManufacturer'), valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow(t('pages.assets.model'), valueOrDash(asset.model)));
    typeFields.push(infoRow(t('pages.assets.operatingSystem'), valueOrDash(asset.operatingSystem ? metaLabel('operatingSystems', asset.operatingSystem, asset.operatingSystem) : null)));
    typeFields.push(infoRow(t('pages.assets.switchPorts'), valueOrDash(asset.portCount)));
    typeFields.push(infoRow(t('pages.assets.rackPosition'), valueOrDash(asset.rackPositionU ? `U${asset.rackPositionU} - ${asset.heightU || 1}U - ${asset.powerDrawWatts || 0}W` : null)));
  } else {
    typeFields.push(infoRow(t('pages.assets.hostnameFqdn'), valueOrDash(asset.hostname)));
    typeFields.push(infoRow(t('pages.assets.ipAddress'), valueOrDash(asset.ipAddress)));
    typeFields.push(infoRow(t('pages.assets.operatingSystem'), valueOrDash(asset.operatingSystem ? metaLabel('operatingSystems', asset.operatingSystem, asset.operatingSystem) : null)));
    typeFields.push(infoRow(t('pages.assets.vendorManufacturer'), valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow(t('pages.assets.model'), valueOrDash(asset.model)));
    typeFields.push(infoRow(t('pages.assets.serialNumber'), valueOrDash(asset.serialNumber)));
    typeFields.push(infoRow(t('pages.assets.assetTag'), valueOrDash(asset.assetTag)));
  }

  const assetLabel = (id) => {
    const row = (store.state.meta?.assets || []).find((a) => a.id === id);
    return row ? assetOptionLabel(row) : id;
  };
  const customFields = asset.customFields && typeof asset.customFields === 'object' && !Array.isArray(asset.customFields) ? Object.entries(asset.customFields) : [];
  const interfaces = Array.isArray(asset.networkInterfaces) ? asset.networkInterfaces : [];
  const dependencies = Array.isArray(asset.dependsOnIds) ? asset.dependsOnIds : [];
  const complianceMeta = (store.state.meta?.complianceStatuses || []).find((c) => c.id === asset.complianceStatus);
  const complianceLabel = complianceMeta ? complianceMeta.label : asset.complianceStatus;
  const rackDetails = ['server', 'switch'].includes(asset.type) && (asset.rackId || asset.rackPositionU)
    ? `<div class="tt-rule-test-result mt-3">
         <h3 class="h6 fw-bold mb-3"><i class="bi bi-hdd-rack me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.rackPlacement'))}</h3>
         <dl class="tt-info-list mb-0">
           ${infoRow(t('pages.assets.rack'), valueOrDash(asset.rackId ? assetLabel(asset.rackId) : null))}
           ${infoRow(t('pages.assets.position'), valueOrDash(asset.rackPositionU ? `U${asset.rackPositionU} (${asset.heightU || 1}U)` : null))}
           ${infoRow(t('pages.assets.powerDraw'), valueOrDash(asset.powerDrawWatts !== null && asset.powerDrawWatts !== undefined ? `${asset.powerDrawWatts} W` : null))}
           ${infoRow(t('pages.assets.network'), valueOrDash(asset.networkId ? assetLabel(asset.networkId) : null))}
         </dl>
       </div>`
    : '';

  const decommissionBlock = asset.isDecommissioned
    ? renderAlert({ tone: "secondary", icon: "bi-archive-fill", className: "mb-3", contentHtml: `<div>
           <div class="fw-semibold">${escapeHtml(asset.decommissionedByName ? t('pages.assets.decommissionedBy', { date: asset.decommissionedLabel, name: asset.decommissionedByName }) : t('pages.assets.decommissioned', { date: asset.decommissionedLabel }))}</div>
           <div class="small mt-1"><strong>${escapeHtml(t('pages.assets.reasonLabel'))}</strong> ${escapeHtml(asset.decommissionReason || '-')}</div>
           <div class="small text-body-secondary mt-1">${escapeHtml(t('pages.assets.decommissionedNote'))}</div>
         </div>` })
    : '';

  return `
    ${decommissionBlock}
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
      ${renderDecoration(assetTypeBadge(asset))}
      ${renderDecoration(assetLifecycleBadge(asset))}
      ${renderDecoration(assetCriticalityBadge(asset))}
      ${renderChip({ contentHtml: `<i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(metaLabel('environments', asset.environment, asset.environment || ''))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-ticket-perforated" aria-hidden="true"></i>${escapeHtml(asset.incidentSummary)}` })}
    </div>
    <p class="tt-prose mb-3">${escapeHtml(asset.description || t('pages.assets.noDescription'))}</p>
    <div class="row g-3">
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-info-circle me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.commonAttributes'))}</h3>
          <dl class="tt-info-list mb-0">
            ${infoRow(t('pages.assets.ciNumber'), `<span class="tt-mono">${escapeHtml(asset.ciNumber)}</span>`)}
            ${infoRow(t('pages.assets.type'), renderDecoration(assetTypeBadge(asset)))}
            ${infoRow(t('pages.assets.lifecycle'), renderDecoration(assetLifecycleBadge(asset)))}
            ${infoRow(t('pages.assets.criticality'), renderDecoration(assetCriticalityBadge(asset)))}
            ${infoRow(t('pages.assets.environment'), escapeHtml(metaLabel('environments', asset.environment, asset.environment || '')))}
            ${infoRow(t('pages.assets.location'), valueOrDash(asset.location ? metaLabel('assetLocations', asset.location, asset.location) : null))}
            ${infoRow(t('pages.assets.ciOwner'), asset.ownerName ? contactButton(asset.ownerId, asset.ownerName) : valueOrDash(null))}
            ${infoRow(t('pages.assets.supportGroup'), valueOrDash(asset.supportGroupName))}
          </dl>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')} me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.typeDetails', { type: metaLabel('assetTypes', asset.type, asset.type) }))}</h3>
          <dl class="tt-info-list mb-0">${typeFields.join('')}</dl>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-calendar3 me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.governanceDates'))}</h3>
          <dl class="tt-info-list mb-0">
            ${infoRow(t('pages.assets.goLive'), valueOrDash(asset.goLiveLabel))}
            ${infoRow(t('pages.assets.endOfSupport'), valueOrDash(asset.endOfSupportLabel))}
            ${infoRow(t('pages.assets.vendorSupportEnds'), valueOrDash(asset.vendorSupportEndDate))}
            ${infoRow(t('pages.assets.nextReview'), valueOrDash(asset.reviewLabel))}
            ${infoRow(t('pages.assets.refreshRevalidation'), valueOrDash(asset.refreshDate))}
            ${infoRow(t('pages.assets.lastVerified'), valueOrDash(asset.lastVerifiedAt))}
            ${infoRow(t('pages.assets.compliance'), valueOrDash(complianceLabel))}
            ${infoRow(t('pages.assets.complianceExpiry'), valueOrDash(asset.complianceExpiry))}
            ${infoRow(t('pages.assets.created'), escapeHtml(asset.createdLabel))}
            ${infoRow(t('pages.assets.lastUpdated'), escapeHtml(asset.updatedLabel))}
            ${infoRow(t('pages.assets.assetTag'), valueOrDash(asset.assetTag))}
          </dl>
          ${rackDetails}
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-ticket-perforated me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.linkedIncidents'))}</h3>
          ${linked.length ? `
            <div class="tt-list-tight">
              ${linked.map((vm) => `
                <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}">
                  <span class="tt-attention-main">
                    <span class="tt-attention-title d-block">${escapeHtml(vm.number)} - ${escapeHtml(vm.title)}</span>
                    <span class="tt-attention-meta">${statusBadge(vm)} ${priorityBadge(vm)}</span>
                  </span>
                  <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
                </a>`).join('')}
            </div>
            <div class="tt-sla-note mt-2">${asset.linkedTotal > linked.length ? escapeHtml(t('pages.assets.showingLinked', { shown: linked.length, total: asset.linkedTotal })) : escapeHtml(t(asset.linkedTotal === 1 ? 'pages.assets.linkedIncidentCountOne' : 'pages.assets.linkedIncidentCountMany', { count: asset.linkedTotal }))}</div>
          ` : emptyState('bi-ticket-perforated', t('pages.assets.noLinkedTitle'), t('pages.assets.noLinkedMessage'))}
        </div>
      </div>
    </div>
    <div class="row g-3 mt-1">
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-diagram-3 me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.dependenciesCustomFields'))}</h3>
          <dl class="tt-info-list mb-3">
            ${infoRow(t('pages.assets.dependsOn'), dependencies.length ? dependencies.map((id) => `${renderChip({ className: "me-1 mb-1", contentHtml: `${escapeHtml(assetLabel(id))}` })}`).join('') : `<span class="text-body-secondary fw-normal">${escapeHtml(t('pages.assets.none'))}</span>`) }
          </dl>
          ${customFields.length ? `<div class="tt-kv-display">${customFields.map(([key, value]) => `<div class="tt-kv-line"><span class="tt-kv-key">${escapeHtml(customFieldLabel(key))}:</span><span class="tt-kv-value">${escapeHtml(value === null || value === undefined ? '' : String(value))}</span></div>`).join('')}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.assets.noCustomFields'))}</div>`}
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-ethernet me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.networkInterfaces'))}</h3>
          ${interfaces.length ? `<div class="table-responsive"><table class="table table-sm tt-table mb-0"><thead><tr><th>${escapeHtml(t('pages.assets.colInterface'))}</th><th>${escapeHtml(t('pages.assets.colIpMac'))}</th><th>${escapeHtml(t('pages.assets.colSwitchPort'))}</th></tr></thead><tbody>${interfaces.map((iface) => `<tr><td class="fw-semibold">${escapeHtml(iface.name || '-')}</td><td><span class="tt-mono">${escapeHtml(iface.ipAddress || '-')}</span><span class="tt-cell-sub">${escapeHtml(iface.mac || '')}${iface.speedMbps ? ` - ${escapeHtml(String(iface.speedMbps))} Mbps` : ''}</span></td><td>${escapeHtml(iface.connectedSwitchId ? assetLabel(iface.connectedSwitchId) : '-')}<span class="tt-cell-sub">${escapeHtml(iface.switchPort || '')}</span></td></tr>`).join('')}</tbody></table></div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.assets.noNetworkInterfaces'))}</div>`}
        </div>
      </div>
    </div>
    ${asset.notes ? `<div class="mt-3"><h3 class="h6 fw-bold mb-2"><i class="bi bi-journal-text me-1 text-primary" aria-hidden="true"></i>${escapeHtml(t('pages.assets.notes'))}</h3><div class="tt-prose">${escapeHtml(asset.notes)}</div></div>` : ''}`;
}

export async function renderAssetsPage(navCtx) {
  const canViewAllAssets = hasCapability('app:tiny_tickets:assets.view');
  const canManage = canOperation('asset', 'create', null, { capabilityFallback: ['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.register'] });
  const meta = store.state.meta;
  const actionButtons = [];
  if (!canViewAllAssets) {
    actionButtons.push(`<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.assets.impactingChanges'))}</a>`);
  }
  if (canManage) {
    actionButtons.push(`<button type="button" class="btn btn-primary" data-action="add-asset"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.assets.addCi'))}</button>`);
  }
  const assetTypes = meta.assetTypes || [];
  const lifecycleStatuses = meta.assetLifecycleStatuses || [];
  const criticalities = meta.criticalities || [];
  const environments = meta.environments || [];

  const shell = renderShell({
    path: canViewAllAssets ? '/configuration' : '/my-cis',
    title: canViewAllAssets ? t('pages.assets.title') : t('pages.assets.titleMine'),
    subtitle: canViewAllAssets ? t('pages.assets.subtitle') : t('pages.assets.subtitleMine'),
    actionsHtml: actionButtons.join(''),
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-hdd-stack", contentHtml: `<div>
          ${canViewAllAssets
            ? `${escapeHtml(t('pages.assets.introLifecycle'))} <strong>${escapeHtml(t('pages.assets.lifecycleFlow', {
                planned: t('domain.asset.lifecycle.planned'),
                active: t('domain.asset.lifecycle.active'),
                maintenance: t('domain.asset.lifecycle.maintenance'),
                decommissioned: t('domain.asset.lifecycle.decommissioned'),
              }))}</strong>.
               ${escapeHtml(t('pages.assets.introAfterLifecycle'))} ${canManage ? '' : escapeHtml(t('pages.assets.introReadOnly'))}`
            : `${escapeHtml(t('pages.assets.introMineBeforeLink'))} <a href="#/changes" class="fw-semibold">${escapeHtml(t('pages.assets.myCiChanges'))}</a>.
               ${escapeHtml(t('pages.assets.introMineAfterLink'))}`}
        </div>` })}
      ${renderFilterBar({ ariaLabel: t('pages.assets.filterAria'), filtersHtml: `        <div class="tt-filter">
          <label for="asset-filter-type">${escapeHtml(t('pages.assets.filterCiType'))}</label>
          <select class="form-select" id="asset-filter-type">
            <option value="">${escapeHtml(t('pages.assets.allTypes'))}</option>
            ${assetTypes.map((t) => `<option value="${escapeHtml(t.id)}">${escapeHtml(t.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-lifecycle">${escapeHtml(t('pages.assets.lifecycle'))}</label>
          <select class="form-select" id="asset-filter-lifecycle">
            <option value="">${escapeHtml(t('pages.assets.allLifecycleStates'))}</option>
            ${lifecycleStatuses.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-criticality">${escapeHtml(t('pages.assets.criticality'))}</label>
          <select class="form-select" id="asset-filter-criticality">
            <option value="">${escapeHtml(t('pages.assets.allCriticalities'))}</option>
            ${criticalities.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-environment">${escapeHtml(t('pages.assets.environment'))}</label>
          <select class="form-select" id="asset-filter-environment">
            <option value="">${escapeHtml(t('pages.assets.allEnvironments'))}</option>
            ${environments.map((e) => `<option value="${escapeHtml(e.id)}">${escapeHtml(e.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter-actions">
          <button type="button" class="btn btn-outline-secondary" id="asset-filter-clear"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.assets.clear'))}</button>
        </div>
      ` })}
      <section class="tt-card tt-table-card" aria-labelledby="assets-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-stack" aria-hidden="true"></i>${escapeHtml(t('pages.assets.cardTitle', { tenant: store.state.tenant.name }))}`, subtitleHtml: escapeHtml(t('pages.assets.cardSubtitle')), headingId: "assets-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="assets-table-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  const typeEl = shell.app.querySelector('#asset-filter-type');
  const lifecycleEl = shell.app.querySelector('#asset-filter-lifecycle');
  const criticalityEl = shell.app.querySelector('#asset-filter-criticality');
  const environmentEl = shell.app.querySelector('#asset-filter-environment');
  const clearBtn = shell.app.querySelector('#asset-filter-clear');

  let rows = [];

  async function refreshContext() {
    try {
      const context = await dataSource.getContext();
      store.applyContext(context);
    } catch (error) {
      /* keep the register usable even if the metadata refresh fails */
    }
  }

  function visibleRows() {
    return rows.filter((row) => (
      (!typeEl.value || row.type === typeEl.value)
      && (!lifecycleEl.value || row.lifecycleStatus === lifecycleEl.value)
      && (!criticalityEl.value || row.criticality === criticalityEl.value)
      && (!environmentEl.value || row.environment === environmentEl.value)
    ));
  }

  function renderTable() {
    const host = shell.app.querySelector('#assets-table-host');
    if (!host) return;
    const data = visibleRows();
    host.innerHTML = `<table id="assets-table" aria-label="${escapeHtml(t('pages.assets.tableAria'))}"></table>`;
    initDataTable('#assets-table', {
      entityLabel: t('pages.assets.entity'),
      tableClass: 'tt-table-wide',
      data,
      pageSize: 10,
      pagination: data.length > 10,
      searchPlaceholder: t('pages.assets.searchPlaceholder'),
      columns: [
        {
          field: 'name',
          title: t('pages.assets.colCi'),
          sortable: true,
          formatter: (value, row) => {
            const id = escapeHtml(row.id);
            return `<span class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="tt-link-button tt-ticket-number" data-action="view-asset" data-asset-id="${id}" title="${escapeHtml(t('pages.assets.viewDetailsTitle'))}">${escapeHtml(row.ciNumber)}</button>
                ${renderDecoration(assetTypeBadge(row))}
              </span>
              <span class="d-block mt-1"><button type="button" class="tt-link-button tt-ticket-link" data-action="view-asset" data-asset-id="${id}">${escapeHtml(value)}</button></span>
              <span class="tt-cell-sub">${escapeHtml(row.descriptionLabel)}</span>`;
          },
        },
        {
          field: 'lifecycleStatus',
          title: t('pages.assets.lifecycle'),
          sortable: true,
          width: 126,
          cell: { renderer: 'asset.lifecycle' },
        },
        {
          field: 'criticality',
          title: t('pages.assets.criticality'),
          sortable: true,
          width: 108,
          cell: { renderer: 'asset.criticality' },
        },
        {
          field: 'ownerName',
          title: t('pages.assets.ownership'),
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main ${row.ownerName ? '' : 'text-body-secondary fw-normal'}">${escapeHtml(row.ownerLabel)}</span><span class="tt-cell-sub">${escapeHtml(row.supportGroupLabel)}</span>`,
        },
        {
          field: 'environment',
          title: t('pages.assets.environment'),
          sortable: true,
          width: 118,
          formatter: (value, row) => `${renderChip({ contentHtml: `<i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(metaLabel('environments', value, value || ''))}` })}${row.location ? `<span class="tt-cell-sub">${escapeHtml(metaLabel('assetLocations', row.location, row.location))}</span>` : ''}`,
        },
        {
          field: 'incidentCount',
          title: t('pages.assets.incidents'),
          sortable: true,
          width: 102,
          formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(t('pages.assets.linkedCount', { count: row.incidentCount }))}</span><span class="tt-cell-sub">${row.openIncidentCount > 0 ? `<span class="tt-sla-warning">${escapeHtml(t('pages.assets.openCount', { count: row.openIncidentCount }))}</span>` : escapeHtml(t('pages.assets.noOpen'))}</span>`,
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          width: 136,
          formatter: (value, row) => {
            const id = escapeHtml(row.id);
            const name = row.name;
            return `<span class="tt-row-actions">
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="view-asset" data-asset-id="${id}" aria-label="${escapeHtml(t('pages.assets.viewAria', { name }))}" title="${escapeHtml(t('pages.assets.viewCi'))}"><i class="bi bi-eye" aria-hidden="true"></i></button>
              ${canOperation('asset', 'update', row, { capabilityFallback: ['app:tiny_tickets:assets.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-asset" data-asset-id="${id}" aria-label="${escapeHtml(t('pages.assets.editAria', { name }))}" title="${escapeHtml(t('pages.assets.editCi'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}
              ${canOperation('asset', 'decommission', row, { capabilityFallback: ['app:tiny_tickets:assets.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="decommission-asset" data-asset-id="${id}" aria-label="${escapeHtml(t('pages.assets.decommissionAria', { name }))}" title="${escapeHtml(t('pages.assets.decommissionCi'))}"><i class="bi bi-archive" aria-hidden="true"></i></button>` : ''}
              ${canOperation('asset', 'reactivate', row, { capabilityFallback: ['app:tiny_tickets:assets.manage'] }) ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="reactivate-asset" data-asset-id="${id}" aria-label="${escapeHtml(t('pages.assets.reactivateAria', { name }))}" title="${escapeHtml(t('pages.assets.reactivateCi'))}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button>` : ''}
            </span>`;
          },
        },
      ],
    });
  }

  async function loadAssets() {
    try {
      const result = await dataSource.listAssets();
      if (!navCtx.isCurrent()) return;
      rows = (result.rows || []).map(toAssetView);
      renderTable();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.assets.unableLoad'));
    }
  }

  const findAsset = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: t('pages.assets.createTitle'),
        formName: 'asset',
        size: 'modal-xl',
        values: { type: 'service', lifecycleStatus: 'active', criticality: 'medium', environment: 'production', ownerId: '', supportGroupId: '' },
        context: { isCreate: true },
        submitLabel: t('pages.assets.createSubmit'),
        busyLabel: t('pages.assets.createBusy'),
        onSubmit: async (values) => dataSource.createAsset(values),
      });
      if (created) {
        toast(t('pages.assets.createdToast', { ci: created.ciNumber, name: created.name }), { type: 'success', title: t('pages.assets.createdTitle') });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || t('pages.assets.createFailedMessage'), { type: 'danger', title: t('pages.assets.createFailedTitle') });
    }
  }

  async function openEdit(asset) {
    try {
      const updated = await openFormModal({
        title: t('pages.assets.editTitle', { ci: asset.ciNumber }),
        formName: 'asset',
        size: 'modal-xl',
        values: editValues(asset),
        context: { isCreate: false },
        submitLabel: t('pages.assets.saveSubmit'),
        busyLabel: t('pages.assets.saveBusy'),
        onSubmit: async (values) => dataSource.updateAsset(asset.id, values),
      });
      if (updated) {
        toast(t('pages.assets.updatedToast', { ci: updated.ciNumber, name: updated.name }), { type: 'success', title: t('pages.assets.updatedTitle') });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || t('pages.assets.saveFailedMessage'), { type: 'danger', title: t('pages.assets.saveFailedTitle') });
    }
  }

  async function openView(id) {
    try {
      const asset = toAssetView(await dataSource.getAsset(id));
      if (!navCtx.isCurrent()) return;
      const modal = openModal({
        title: `${asset.ciNumber} - ${asset.name}`,
        bodyHtml: assetDetailHtml(asset),
        footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.assets.close'))}</button>`,
        size: 'modal-xl',
        scrollable: true,
      });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'asset',
        entityId: asset.id,
        canUpload: canOperation('asset', 'upload_attachment', asset, { capabilityFallback: ['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.updateAny'] }),
      }));
      modal.show();
    } catch (error) {
      toast(error.message || t('pages.assets.loadFailedMessage'), { type: 'danger', title: t('pages.assets.viewFailedTitle') });
    }
  }

  async function startDecommission(asset) {
    if (asset.openIncidentCount > 0) {
      toast(
        t(asset.openIncidentCount === 1 ? 'pages.assets.cannotDecommissionOne' : 'pages.assets.cannotDecommissionMany', {
          ci: asset.ciNumber,
          name: asset.name,
          count: asset.openIncidentCount,
        }),
        { type: 'danger', title: t('pages.assets.cannotDecommissionTitle'), delay: 6500 },
      );
      return;
    }
    try {
      const retired = await openFormModal({
        title: t('pages.assets.decommissionTitle', { ci: asset.ciNumber }),
        formName: 'decommission_asset',
        size: 'modal-lg',
        values: { reason: '' },
        intro: renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", role: "alert", contentHtml: `<div>${escapeHtml(t('pages.assets.decommissionIntroLead'))} <strong>${escapeHtml(asset.ciNumber)} - ${escapeHtml(asset.name)}</strong>. ${escapeHtml(t('pages.assets.decommissionIntroNote'))}</div>` }),
        submitLabel: t('pages.assets.decommissionCi'),
        busyLabel: t('pages.assets.decommissionBusy'),
        onSubmit: async (values) => dataSource.decommissionAsset(asset.id, values),
      });
      if (retired) {
        toast(t('pages.assets.decommissionedToast', { ci: retired.ciNumber, name: retired.name }), { type: 'success', title: t('pages.assets.decommissionedTitle') });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || t('pages.assets.decommissionFailedMessage'), { type: 'danger', title: t('pages.assets.decommissionFailedTitle') });
    }
  }

  async function reactivate(asset) {
    const confirmed = await confirmDialog({
      title: t('pages.assets.reactivateTitle', { ci: asset.ciNumber }),
      message: t('pages.assets.reactivateMessage', { name: asset.name }),
      confirmLabel: t('pages.assets.reactivateCi'),
      variant: 'primary',
      iconName: 'bi-arrow-counterclockwise',
    });
    if (!confirmed) return;
    try {
      const restored = await dataSource.reactivateAsset(asset.id);
      toast(t('pages.assets.reactivatedToast', { ci: restored.ciNumber, name: restored.name }), { type: 'success', title: t('pages.assets.reactivatedTitle') });
      await refreshContext();
      await loadAssets();
    } catch (error) {
      toast(error.message || t('pages.assets.reactivateFailedMessage'), { type: 'danger', title: t('pages.assets.reactivateFailedTitle') });
    }
  }

  [typeEl, lifecycleEl, criticalityEl, environmentEl].forEach((el) => el.addEventListener('change', renderTable));
  clearBtn.addEventListener('click', () => {
    [typeEl, lifecycleEl, criticalityEl, environmentEl].forEach((el) => { el.value = ''; });
    renderTable();
  });

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-asset') {
      openCreate();
    } else if (action === 'view-asset') {
      openView(button.dataset.assetId);
    } else if (action === 'edit-asset') {
      const asset = findAsset(button.dataset.assetId);
      if (asset) openEdit(asset);
    } else if (action === 'decommission-asset') {
      const asset = findAsset(button.dataset.assetId);
      if (asset) startDecommission(asset);
    } else if (action === 'reactivate-asset') {
      const asset = findAsset(button.dataset.assetId);
      if (asset) reactivate(asset);
    }
  });

  await loadAssets();
  if (navCtx.query && navCtx.query.view && navCtx.isCurrent()) {
    await openView(navCtx.query.view);
  }
}
