/**
 * Asset & configuration item (CMDB) register.
 *
 * Manages services, software and servers with common ITIL CI attributes.
 * Forms are rendered from config/forms/asset.json and
 * config/forms/decommission_asset.json. Incidents link to these CIs from the
 * incident create/edit forms (ticket_create.json / ticket_update.json).
 */
import { dataSource } from '../data/index.js';
import { renderTableSkeleton } from '../ui/components.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { toAssetView, toTicketView } from '../transformers/view-models.js';
import { escapeHtml, badge, confirmDialog, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { emptyState, statusBadge, priorityBadge } from '../ui/ticket-widgets.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { contactButton } from '../ui/contacts.js';
import { renderDecoration } from '../ui/decoration.js';
import { infoRow } from '../ui/components.js';
import { assetCriticalityBadge, assetLifecycleBadge, assetTypeBadge } from '../ui/decorators/assets.js';
import { metaLabel, metaIcon, assetOptionLabel } from '../ui/meta.js';


function valueOrDash(value) {
  return value === null || value === undefined || value === '' ? '<span class="text-body-secondary fw-normal">—</span>' : escapeHtml(value);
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
    typeFields.push(infoRow('Service hours', valueOrDash(asset.serviceHours ? metaLabel('serviceHours', asset.serviceHours, asset.serviceHours) : null)));
    typeFields.push(infoRow('Availability target', valueOrDash(asset.availabilityTarget ? metaLabel('availabilityTargets', asset.availabilityTarget, asset.availabilityTarget) : null)));
  } else if (asset.type === 'software') {
    typeFields.push(infoRow('Vendor', valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow('Version', valueOrDash(asset.version)));
    typeFields.push(infoRow('Licence type', valueOrDash(asset.licenseType ? metaLabel('licenseTypes', asset.licenseType, asset.licenseType) : null)));
    typeFields.push(infoRow('Licence count', valueOrDash(asset.licenseCount)));
    typeFields.push(infoRow('Licence expiry', valueOrDash(asset.licenseExpiryLabel)));
  } else if (asset.type === 'room') {
    typeFields.push(infoRow('Rack capacity', valueOrDash(asset.rackCapacity ? `${asset.rackCapacity} racks` : null)));
  } else if (asset.type === 'rack') {
    typeFields.push(infoRow('Room', valueOrDash(asset.roomId)));
    typeFields.push(infoRow('Rack capacity', valueOrDash(asset.rackCapacityU ? `${asset.rackCapacityU}U` : null)));
  } else if (asset.type === 'network') {
    typeFields.push(infoRow('Vendor', valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow('Notes / subnet', valueOrDash(asset.notes)));
  } else if (asset.type === 'switch') {
    typeFields.push(infoRow('Hostname / FQDN', valueOrDash(asset.hostname)));
    typeFields.push(infoRow('IP address', valueOrDash(asset.ipAddress)));
    typeFields.push(infoRow('Vendor / manufacturer', valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow('Model', valueOrDash(asset.model)));
    typeFields.push(infoRow('Operating system', valueOrDash(asset.operatingSystem ? metaLabel('operatingSystems', asset.operatingSystem, asset.operatingSystem) : null)));
    typeFields.push(infoRow('Switch ports', valueOrDash(asset.portCount)));
    typeFields.push(infoRow('Rack position', valueOrDash(asset.rackPositionU ? `U${asset.rackPositionU} · ${asset.heightU || 1}U · ${asset.powerDrawWatts || 0}W` : null)));
  } else {
    typeFields.push(infoRow('Hostname / FQDN', valueOrDash(asset.hostname)));
    typeFields.push(infoRow('IP address', valueOrDash(asset.ipAddress)));
    typeFields.push(infoRow('Operating system', valueOrDash(asset.operatingSystem ? metaLabel('operatingSystems', asset.operatingSystem, asset.operatingSystem) : null)));
    typeFields.push(infoRow('Vendor / manufacturer', valueOrDash(asset.vendor ? metaLabel('assetVendors', asset.vendor, asset.vendor) : null)));
    typeFields.push(infoRow('Model', valueOrDash(asset.model)));
    typeFields.push(infoRow('Serial number', valueOrDash(asset.serialNumber)));
    typeFields.push(infoRow('Asset tag', valueOrDash(asset.assetTag)));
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
         <h3 class="h6 fw-bold mb-3"><i class="bi bi-hdd-rack me-1 text-primary" aria-hidden="true"></i>Rack placement</h3>
         <dl class="tt-info-list mb-0">
           ${infoRow('Rack', valueOrDash(asset.rackId ? assetLabel(asset.rackId) : null))}
           ${infoRow('Position', valueOrDash(asset.rackPositionU ? `U${asset.rackPositionU} (${asset.heightU || 1}U)` : null))}
           ${infoRow('Power draw', valueOrDash(asset.powerDrawWatts !== null && asset.powerDrawWatts !== undefined ? `${asset.powerDrawWatts} W` : null))}
           ${infoRow('Network', valueOrDash(asset.networkId ? assetLabel(asset.networkId) : null))}
         </dl>
       </div>`
    : '';

  const decommissionBlock = asset.isDecommissioned
    ? `<div class="alert alert-secondary d-flex gap-2 align-items-start mb-3" role="note">
         <i class="bi bi-archive-fill mt-1" aria-hidden="true"></i>
         <div>
           <div class="fw-semibold">Decommissioned ${escapeHtml(asset.decommissionedLabel)}${asset.decommissionedByName ? ' by ' + escapeHtml(asset.decommissionedByName) : ''}</div>
           <div class="small mt-1"><strong>Reason:</strong> ${escapeHtml(asset.decommissionReason || '—')}</div>
           <div class="small text-body-secondary mt-1">This CI is read-only, cannot be selected for new incident links, and can be reactivated by an asset manager if needed.</div>
         </div>
       </div>`
    : '';

  return `
    ${decommissionBlock}
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
      ${renderDecoration(assetTypeBadge(asset))}
      ${renderDecoration(assetLifecycleBadge(asset))}
      ${renderDecoration(assetCriticalityBadge(asset))}
      <span class="tt-chip"><i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(metaLabel('environments', asset.environment, asset.environment || ''))}</span>
      <span class="tt-chip"><i class="bi bi-ticket-perforated" aria-hidden="true"></i>${escapeHtml(asset.incidentSummary)}</span>
    </div>
    <p class="tt-prose mb-3">${escapeHtml(asset.description || 'No description recorded for this configuration item.')}</p>
    <div class="row g-3">
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-info-circle me-1 text-primary" aria-hidden="true"></i>Common attributes</h3>
          <dl class="tt-info-list mb-0">
            ${infoRow('CI number', `<span class="tt-mono">${escapeHtml(asset.ciNumber)}</span>`)}
            ${infoRow('Type', renderDecoration(assetTypeBadge(asset)))}
            ${infoRow('Lifecycle', renderDecoration(assetLifecycleBadge(asset)))}
            ${infoRow('Criticality', renderDecoration(assetCriticalityBadge(asset)))}
            ${infoRow('Environment', escapeHtml(metaLabel('environments', asset.environment, asset.environment || '')))}
            ${infoRow('Location', valueOrDash(asset.location ? metaLabel('assetLocations', asset.location, asset.location) : null))}
            ${infoRow('CI owner', asset.ownerName ? contactButton(asset.ownerId, asset.ownerName) : valueOrDash(null))}
            ${infoRow('Support group', valueOrDash(asset.supportGroupName))}
          </dl>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')} me-1 text-primary" aria-hidden="true"></i>${escapeHtml(metaLabel('assetTypes', asset.type, asset.type))} details</h3>
          <dl class="tt-info-list mb-0">${typeFields.join('')}</dl>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-calendar3 me-1 text-primary" aria-hidden="true"></i>Governance &amp; dates</h3>
          <dl class="tt-info-list mb-0">
            ${infoRow('Go-live', valueOrDash(asset.goLiveLabel))}
            ${infoRow('End of support', valueOrDash(asset.endOfSupportLabel))}
            ${infoRow('Vendor support ends', valueOrDash(asset.vendorSupportEndDate))}
            ${infoRow('Next review', valueOrDash(asset.reviewLabel))}
            ${infoRow('CI refresh / revalidation', valueOrDash(asset.refreshDate))}
            ${infoRow('Last verified', valueOrDash(asset.lastVerifiedAt))}
            ${infoRow('Compliance', valueOrDash(complianceLabel))}
            ${infoRow('Compliance expiry', valueOrDash(asset.complianceExpiry))}
            ${infoRow('Created', escapeHtml(asset.createdLabel))}
            ${infoRow('Last updated', escapeHtml(asset.updatedLabel))}
            ${infoRow('Asset tag', valueOrDash(asset.assetTag))}
          </dl>
          ${rackDetails}
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-ticket-perforated me-1 text-primary" aria-hidden="true"></i>Linked incidents</h3>
          ${linked.length ? `
            <div class="tt-list-tight">
              ${linked.map((vm) => `
                <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}">
                  <span class="tt-attention-main">
                    <span class="tt-attention-title d-block">${escapeHtml(vm.number)} · ${escapeHtml(vm.title)}</span>
                    <span class="tt-attention-meta">${statusBadge(vm)} ${priorityBadge(vm)}</span>
                  </span>
                  <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
                </a>`).join('')}
            </div>
            <div class="tt-sla-note mt-2">${asset.linkedTotal > linked.length ? `Showing ${linked.length} of ${asset.linkedTotal} linked incidents (limited to 50 and to incidents you can access).` : `${asset.linkedTotal} linked incident${asset.linkedTotal === 1 ? '' : 's'} within your access scope.`}</div>
          ` : emptyState('bi-ticket-perforated', 'No linked incidents', 'Staff can relate incidents to this CI from the incident form.')}
        </div>
      </div>
    </div>
    <div class="row g-3 mt-1">
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-diagram-3 me-1 text-primary" aria-hidden="true"></i>Dependencies &amp; custom fields</h3>
          <dl class="tt-info-list mb-3">
            ${infoRow('Depends on', dependencies.length ? dependencies.map((id) => `<span class="tt-chip me-1 mb-1">${escapeHtml(assetLabel(id))}</span>`).join('') : '<span class="text-body-secondary fw-normal">None</span>')}
          </dl>
          ${customFields.length ? `<div class="tt-kv-display">${customFields.map(([key, value]) => `<div class="tt-kv-line"><span class="tt-kv-key">${escapeHtml(key)}</span><span class="tt-kv-value">${escapeHtml(value === null || value === undefined ? '' : String(value))}</span></div>`).join('')}</div>` : '<div class="small text-body-secondary">No custom fields recorded.</div>'}
        </div>
      </div>
      <div class="col-lg-6">
        <div class="tt-rule-test-result h-100">
          <h3 class="h6 fw-bold mb-3"><i class="bi bi-ethernet me-1 text-primary" aria-hidden="true"></i>Network interfaces</h3>
          ${interfaces.length ? `<div class="table-responsive"><table class="table table-sm tt-table mb-0"><thead><tr><th>Interface</th><th>IP / MAC</th><th>Switch / port</th></tr></thead><tbody>${interfaces.map((iface) => `<tr><td class="fw-semibold">${escapeHtml(iface.name || '—')}</td><td><span class="tt-mono">${escapeHtml(iface.ipAddress || '—')}</span><span class="tt-cell-sub">${escapeHtml(iface.mac || '')}${iface.speedMbps ? ` · ${escapeHtml(String(iface.speedMbps))} Mbps` : ''}</span></td><td>${escapeHtml(iface.connectedSwitchId ? assetLabel(iface.connectedSwitchId) : '—')}<span class="tt-cell-sub">${escapeHtml(iface.switchPort || '')}</span></td></tr>`).join('')}</tbody></table></div>` : '<div class="small text-body-secondary">No network interfaces recorded.</div>'}
        </div>
      </div>
    </div>
    ${asset.notes ? `<div class="mt-3"><h3 class="h6 fw-bold mb-2"><i class="bi bi-journal-text me-1 text-primary" aria-hidden="true"></i>Notes</h3><div class="tt-prose">${escapeHtml(asset.notes)}</div></div>` : ''}`;
}

export async function renderAssetsPage(navCtx) {
  const canViewAllAssets = store.can('app:tiny_tickets:assets.view');
  const canManage = store.can('app:tiny_tickets:assets.manage');
  const meta = store.state.meta;
  const actionButtons = [];
  if (!canViewAllAssets) {
    actionButtons.push('<a class="btn btn-outline-secondary" href="#/changes"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Impacting changes</a>');
  }
  if (canManage) {
    actionButtons.push('<button type="button" class="btn btn-primary" data-action="add-asset"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add CI</button>');
  }
  const assetTypes = meta.assetTypes || [];
  const lifecycleStatuses = meta.assetLifecycleStatuses || [];
  const criticalities = meta.criticalities || [];
  const environments = meta.environments || [];

  const shell = renderShell({
    path: canViewAllAssets ? '/configuration' : '/my-cis',
    title: canViewAllAssets ? 'Configuration items' : 'My configuration items',
    subtitle: canViewAllAssets
      ? 'Configuration items — services, software and servers — that incidents can be related to.'
      : 'Detailed information about the configuration items you own, and the changes that may affect them.',
    actionsHtml: actionButtons.join(''),
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-hdd-stack mt-1" aria-hidden="true"></i>
        <div>
          ${canViewAllAssets
            ? `Configuration items follow a simple ITIL lifecycle: <strong>Planned → Active ↔ In maintenance → Decommissioned</strong>.
               Staff can relate incidents to one or more CIs in the incident form. Decommissioning records a reason and timestamp, keeps historical incident links,
               and is refused while open incidents are still linked. ${canManage ? '' : 'Your role can view CIs and link them to incidents, but not register, edit or decommission them.'}`
            : `You are recorded as the owner of these configuration items, so you can see their details and lifecycle state here.
               Approved, in-progress and past changes affecting your CIs are summarised (basic information only) under <a href="#/changes" class="fw-semibold">My CI changes</a>.
               Only asset managers can edit or decommission a CI.`}
        </div>
      </div>
      <div class="tt-filter-bar" role="search" aria-label="Filter configuration items">
        <div class="tt-filter">
          <label for="asset-filter-type">CI type</label>
          <select class="form-select" id="asset-filter-type">
            <option value="">All types</option>
            ${assetTypes.map((t) => `<option value="${escapeHtml(t.id)}">${escapeHtml(t.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-lifecycle">Lifecycle</label>
          <select class="form-select" id="asset-filter-lifecycle">
            <option value="">All lifecycle states</option>
            ${lifecycleStatuses.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-criticality">Criticality</label>
          <select class="form-select" id="asset-filter-criticality">
            <option value="">All criticalities</option>
            ${criticalities.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter">
          <label for="asset-filter-environment">Environment</label>
          <select class="form-select" id="asset-filter-environment">
            <option value="">All environments</option>
            ${environments.map((e) => `<option value="${escapeHtml(e.id)}">${escapeHtml(e.label)}</option>`).join('')}
          </select>
        </div>
        <div class="tt-filter-actions">
          <button type="button" class="btn btn-outline-secondary" id="asset-filter-clear"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Clear</button>
        </div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="assets-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="assets-title"><i class="bi bi-hdd-stack" aria-hidden="true"></i>Configuration items in ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Common CMDB attributes: identity, classification, ownership, criticality, environment, lifecycle dates and decommission details, plus a few type-specific fields.</p>
          </div>
        </div>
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
    host.innerHTML = '<table id="assets-table" aria-label="Configuration items"></table>';
    initDataTable('#assets-table', {
      entityLabel: 'configuration items',
      tableClass: 'tt-table-wide',
      data,
      pageSize: 10,
      pagination: data.length > 10,
      searchPlaceholder: 'Search CIs by name, CI number, owner or hostname…',
      columns: [
        {
          field: 'name',
          title: 'Configuration item',
          sortable: true,
          formatter: (value, row) => {
            const id = escapeHtml(row.id);
            return `<span class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="tt-link-button tt-ticket-number" data-action="view-asset" data-asset-id="${id}" title="View CI details">${escapeHtml(row.ciNumber)}</button>
                ${renderDecoration(assetTypeBadge(row))}
              </span>
              <span class="d-block mt-1"><button type="button" class="tt-link-button tt-ticket-link" data-action="view-asset" data-asset-id="${id}">${escapeHtml(value)}</button></span>
              <span class="tt-cell-sub">${escapeHtml(row.descriptionLabel)}</span>`;
          },
        },
        {
          field: 'lifecycleStatus',
          title: 'Lifecycle',
          sortable: true,
          width: 126,
          cell: { renderer: 'asset.lifecycle' },
        },
        {
          field: 'criticality',
          title: 'Criticality',
          sortable: true,
          width: 108,
          cell: { renderer: 'asset.criticality' },
        },
        {
          field: 'ownerName',
          title: 'Ownership',
          sortable: true,
          formatter: (value, row) => `<span class="tt-cell-main ${row.ownerName ? '' : 'text-body-secondary fw-normal'}">${escapeHtml(row.ownerLabel)}</span><span class="tt-cell-sub">${escapeHtml(row.supportGroupLabel)}</span>`,
        },
        {
          field: 'environment',
          title: 'Environment',
          sortable: true,
          width: 118,
          formatter: (value, row) => `<span class="tt-chip"><i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(metaLabel('environments', value, value || ''))}</span>${row.location ? `<span class="tt-cell-sub">${escapeHtml(metaLabel('assetLocations', row.location, row.location))}</span>` : ''}`,
        },
        {
          field: 'incidentCount',
          title: 'Incidents',
          sortable: true,
          width: 102,
          formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(String(row.incidentCount))} linked</span><span class="tt-cell-sub">${row.openIncidentCount > 0 ? `<span class="tt-sla-warning">${escapeHtml(String(row.openIncidentCount))} open</span>` : 'No open'}</span>`,
        },
        {
          field: 'id',
          title: '',
          align: 'right',
          sortable: false,
          width: 136,
          formatter: (value, row) => {
            const id = escapeHtml(row.id);
            const name = escapeHtml(row.name);
            return `<span class="tt-row-actions">
              <button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="view-asset" data-asset-id="${id}" aria-label="View ${name}" title="View CI"><i class="bi bi-eye" aria-hidden="true"></i></button>
              ${row.canEdit ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-asset" data-asset-id="${id}" aria-label="Edit ${name}" title="Edit CI"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : ''}
              ${row.canDecommission ? `<button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-action="decommission-asset" data-asset-id="${id}" aria-label="Decommission ${name}" title="Decommission CI"><i class="bi bi-archive" aria-hidden="true"></i></button>` : ''}
              ${row.canReactivate ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="reactivate-asset" data-asset-id="${id}" aria-label="Reactivate ${name}" title="Reactivate CI"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button>` : ''}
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
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load configuration items');
    }
  }

  const findAsset = (id) => rows.find((row) => row.id === id) || null;

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add configuration item',
        formName: 'asset',
        size: 'modal-xl',
        values: { type: 'service', lifecycleStatus: 'active', criticality: 'medium', environment: 'production', ownerId: '', supportGroupId: '' },
        context: { isCreate: true },
        submitLabel: 'Create CI',
        busyLabel: 'Creating configuration item…',
        onSubmit: async (values) => dataSource.createAsset(values),
      });
      if (created) {
        toast(`${created.ciNumber} · ${created.name} was added to the register.`, { type: 'success', title: 'Configuration item created' });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the configuration item.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(asset) {
    try {
      const updated = await openFormModal({
        title: `Edit ${asset.ciNumber}`,
        formName: 'asset',
        size: 'modal-xl',
        values: editValues(asset),
        context: { isCreate: false },
        submitLabel: 'Save configuration item',
        busyLabel: 'Saving configuration item…',
        onSubmit: async (values) => dataSource.updateAsset(asset.id, values),
      });
      if (updated) {
        toast(`${updated.ciNumber} · ${updated.name} was updated.`, { type: 'success', title: 'Configuration item saved' });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || 'Unable to save the configuration item.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function openView(id) {
    try {
      const asset = toAssetView(await dataSource.getAsset(id));
      if (!navCtx.isCurrent()) return;
      const modal = openModal({
        title: `${asset.ciNumber} · ${asset.name}`,
        bodyHtml: assetDetailHtml(asset),
        footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
        size: 'modal-xl',
        scrollable: true,
      });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'asset',
        entityId: asset.id,
        canUpload: store.can('app:tiny_tickets:assets.manage') || store.can('app:tiny_tickets:ci.updateAny'),
      }));
      modal.show();
    } catch (error) {
      toast(error.message || 'Unable to load the configuration item.', { type: 'danger', title: 'Unable to view CI' });
    }
  }

  async function startDecommission(asset) {
    if (asset.openIncidentCount > 0) {
      toast(
        `${asset.ciNumber} · ${asset.name} is linked to ${asset.openIncidentCount} open incident${asset.openIncidentCount === 1 ? '' : 's'}. Resolve or close ${asset.openIncidentCount === 1 ? 'it' : 'them'} before decommissioning.`,
        { type: 'danger', title: 'Cannot decommission yet', delay: 6500 },
      );
      return;
    }
    try {
      const retired = await openFormModal({
        title: `Decommission ${asset.ciNumber}`,
        formName: 'decommission_asset',
        size: 'modal-lg',
        values: { reason: '' },
        intro: `<div class="alert alert-warning small d-flex gap-2 align-items-start"><i class="bi bi-exclamation-triangle mt-1" aria-hidden="true"></i><div>You are about to decommission <strong>${escapeHtml(asset.ciNumber)} · ${escapeHtml(asset.name)}</strong>. It will be read-only and cannot be selected for new incident links. Historical links are kept. An asset manager can reactivate it later if needed.</div></div>`,
        submitLabel: 'Decommission CI',
        busyLabel: 'Decommissioning…',
        onSubmit: async (values) => dataSource.decommissionAsset(asset.id, values),
      });
      if (retired) {
        toast(`${retired.ciNumber} · ${retired.name} was decommissioned.`, { type: 'success', title: 'Configuration item decommissioned' });
        await refreshContext();
        await loadAssets();
      }
    } catch (error) {
      toast(error.message || 'Unable to decommission the configuration item.', { type: 'danger', title: 'Decommission failed' });
    }
  }

  async function reactivate(asset) {
    const confirmed = await confirmDialog({
      title: `Reactivate ${asset.ciNumber}?`,
      message: `“${asset.name}” will return to Active, become editable again and be selectable for new incident links. The previous decommission record is cleared.`,
      confirmLabel: 'Reactivate CI',
      variant: 'primary',
      iconName: 'bi-arrow-counterclockwise',
    });
    if (!confirmed) return;
    try {
      const restored = await dataSource.reactivateAsset(asset.id);
      toast(`${restored.ciNumber} · ${restored.name} is active again.`, { type: 'success', title: 'Configuration item reactivated' });
      await refreshContext();
      await loadAssets();
    } catch (error) {
      toast(error.message || 'Unable to reactivate the configuration item.', { type: 'danger', title: 'Reactivation failed' });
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
