import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { openRequestFieldsEditor, requestFieldsSummaryHtml } from '../ui/request-fields-editor.js';
import { t } from '../i18n/messages.js';
import { formatItemPricing } from '../ui/pricing.js';
import { renderAlert } from '../ui/components.js';

const TYPES = [['incident','Incidents'],['change','Changes'],['asset','Assets / CIs'],['problem','Problems'],['service_request','Service requests'],['knowledge','Knowledge']];

export async function renderCategoriesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:data.manage') || store.can('app:tiny_tickets:data.approve');
  const canApprove = store.can('app:tiny_tickets:data.approve');
  const canCatalogue = store.can('app:tiny_tickets:service_catalog.manage') || store.can('app:tiny_tickets:service_catalog.manageOwn');
  const allowedTabs = [
    ...(canManage ? ['categories', 'lists', 'sla'] : []),
    ...(canCatalogue ? ['catalogue'] : []),
    ...(canManage ? ['approvals'] : []),
  ];
  let tab = allowedTabs.includes(navCtx.query?.tab) ? navCtx.query.tab : (canManage ? 'categories' : 'catalogue');
  let objectType = navCtx.query?.type || 'incident';
  let listKey = navCtx.query?.list || 'asset_locations';
  const shell = renderShell({
    path: '/data',
    title: 'Data management',
    subtitle: 'Tenant categories, option lists, SLA levels and approval queue. Changes by data administrators are submitted for Data Manager approval.',
    actionsHtml: '',
    contentHtml: '<div id="cat-host" class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading data…</div></div>',
  });
  const host = shell.app.querySelector('#cat-host');
  let categoryData = null;
  let listData = null;
  let slaRows = [];
  let changesData = null;
  let catalogueData = null;

  function renderActions() {
    const actions = {
      categories: canManage ? '<button class="btn btn-primary" data-action="add-cat"><i class="bi bi-plus-lg me-1"></i>Add custom category</button>' : '',
      lists: canManage ? '<button class="btn btn-primary" data-action="add-list"><i class="bi bi-plus-lg me-1"></i>Add list entry</button>' : '',
      sla: '',
      catalogue: canCatalogue ? '<button class="btn btn-primary" data-action="add-catalogue"><i class="bi bi-plus-lg me-1"></i>Add catalogue item</button>' : '',
      approvals: '',
    };
    shell.setHeader({ actionsHtml: actions[tab] || '' });
  }

  function tabsHtml() {
    const tabs = [
      ...(canManage ? [['categories', 'Categories'], ['lists', 'Option lists'], ['sla', 'SLA levels']] : []),
      ...(canCatalogue ? [['catalogue', 'Service catalogue']] : []),
      ...(canManage ? [['approvals', canApprove ? 'Approvals' : 'My changes']] : []),
    ];
    return `<div class="tt-change-tabs mb-3" role="tablist">
      ${tabs.map(([id, label]) => `<button class="tt-change-tab${tab === id ? ' active' : ''}" data-data-tab="${id}">${label}</button>`).join('')}
    </div>`;
  }

  function renderCategories() {
    const rows = categoryData?.categories || [];
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="cat-type">Object type</label><select id="cat-type" class="form-select form-select-sm tt-max-w-220" >${TYPES.map(([v,l])=>`<option value="${v}"${v===objectType?' selected':''}>${l}</option>`).join('')}</select></div></div><div class="tt-card-body tt-card-body-flush"><table class="table table-sm tt-table mb-0"><thead><tr><th>Key</th><th>Label</th><th>Description</th><th>Source</th><th>Status</th><th></th></tr></thead><tbody>${rows.map(r=>`<tr><td class="tt-mono">${escapeHtml(r.id)}</td><td>${escapeHtml(r.label)}</td><td>${escapeHtml(r.description||'')}</td><td>${r.base?badge('Base','secondary','bi-lock'):badge('Custom','primary','bi-tag')}</td><td>${r.active?badge('Active','success'):badge('Inactive','secondary')}</td><td class="text-end">${r.base?'':`<button class="btn btn-sm btn-outline-secondary" data-action="edit-cat" data-id="${escapeHtml(r.id)}" data-label="${escapeHtml(r.label)}" data-desc="${escapeHtml(r.description||'')}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-action="off-cat" data-id="${escapeHtml(r.id)}">Deactivate</button>`}</td></tr>`).join('')}</tbody></table></div></div>`;
  }

  function renderLists() {
    const keys = listData?.listKeys || [];
    const entries = listData?.entries || [];
    const descriptor = keys.find((k) => k.key === listKey);
    const appearance = (r) => {
      if (!r.icon && !r.color && !(r.sortOrder && r.sortOrder !== 100)) return '<span class="text-body-secondary">-</span>';
      return `<span class="d-inline-flex align-items-center gap-2"><span class="tt-stat-icon" style="--stat-color: var(--bs-${escapeHtml(r.color || 'primary')});width:28px;height:28px;font-size:.8rem;"><i class="bi ${escapeHtml(r.icon || 'bi-tag')}" aria-hidden="true"></i></span><span class="tt-mono small">${escapeHtml(String(r.sortOrder ?? 100))}</span></span>`;
    };
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="list-key">Option list</label><select id="list-key" class="form-select form-select-sm tt-max-w-300" >${keys.map((k)=>`<option value="${escapeHtml(k.key)}"${k.key===listKey?' selected':''}>${escapeHtml(k.label)}</option>`).join('')}</select><span class="small text-body-secondary">${escapeHtml(descriptor?.description || '')}</span></div></div><div class="tt-card-body tt-card-body-flush"><table class="table table-sm tt-table mb-0"><thead><tr><th>Key</th><th>Label</th><th>Description</th><th>Appearance</th><th>Source</th><th>Status</th><th></th></tr></thead><tbody>${entries.map(r=>`<tr data-list-entry="${escapeHtml(r.id)}"><td class="tt-mono">${escapeHtml(r.id)}</td><td>${escapeHtml(r.label)}</td><td>${escapeHtml(r.description||'')}</td><td>${appearance(r)}</td><td>${r.base?badge('Base','secondary','bi-lock'):badge('Custom','primary','bi-tag')}</td><td>${r.active?badge('Active','success'):badge('Inactive','secondary')}</td><td class="text-end">${r.base?'':`<button class="btn btn-sm btn-outline-secondary" data-action="edit-list" data-id="${escapeHtml(r.id)}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-action="off-list" data-id="${escapeHtml(r.id)}">Deactivate</button>`}</td></tr>`).join('')}</tbody></table></div></div>`;
  }

  function renderSla() {
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">SLA levels</h2><p class="tt-card-subtitle">One tenant-wide SLA matrix by CI business criticality and environment. SLA changes follow the data approval workflow.</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="SLA levels"><thead><tr><th>Level</th><th>Criticality</th><th>Environment</th><th>Response (m)</th><th>Resolution (m)</th><th>Availability</th><th></th></tr></thead><tbody>${slaRows.map(r=>`<tr data-sla-id="${escapeHtml(r.id)}"><td>${escapeHtml(r.name)}</td><td>${escapeHtml(r.criticality)}</td><td>${escapeHtml(r.environment)}</td><td>${r.responseMinutes}</td><td>${r.resolutionMinutes}</td><td>${escapeHtml(r.availabilityTarget||'—')}</td><td class="text-end">${canManage?`<button class="btn btn-sm btn-outline-secondary" data-action="edit-sla" data-id="${escapeHtml(r.id)}">Edit</button>`:''}</td></tr>`).join('')}</tbody></table></div></div></div>`;
  }

  function renderCatalogue() {
    const items = catalogueData?.items || [];
    const groupNames = new Map((store.state.meta?.groups || []).map((g) => [g.id, g.name]));
    const categoryLabels = new Map((store.state.meta?.serviceCatalogCategories || []).map((c) => [String(c.id), c.label || c.id]));
    const pricingLabel = (i) => formatItemPricing(i);
    const ownScope = catalogueData?.permissions?.canManage === false && catalogueData?.permissions?.canManageOwn;
    host.innerHTML = `${tabsHtml()}${renderAlert({ tone: "info", icon: "bi-box-seam", contentHtml: `<div>${ownScope ? 'You can create and edit the catalogue offerings you own. Changes are submitted for Data Manager approval; other offerings stay with catalogue managers.' : 'Service catalogue items define custom request forms, eligibility rules, pricing (token or currency), billing cadence, product hooks and fulfilment metadata. Every item is owned by a support queue. Changes are submitted for Data Manager approval.'}</div>` })}<div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">${ownScope ? 'My catalogue offerings' : 'Service catalogue items'}</h2></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="Service catalogue items"><thead><tr><th>Item</th><th>Category</th><th>Support queue</th><th>Visibility</th><th>Priority</th><th>Pricing</th><th>Form fields</th><th>Status</th><th></th></tr></thead><tbody>${items.length ? items.map((i) => `<tr data-catalogue-item="${escapeHtml(i.id)}"><td><strong>${escapeHtml(i.name)}</strong><div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(i.code)}</span> &middot; v${escapeHtml(String(i.version ?? 1))}${i.billingModel === 'subscription' ? ' &middot; subscription' : ''}</div></td><td>${escapeHtml(categoryLabels.get(String(i.category || 'other')) || i.category || 'other')}</td><td>${escapeHtml(groupNames.get(i.supportGroupId) || i.supportGroupId || '-')}</td><td>${badge(i.visibility || 'public', i.visibility === 'hidden' ? 'secondary' : i.visibility === 'internal' ? 'warning' : 'info', 'bi-eye')}</td><td>${escapeHtml(i.defaultPriority || 'medium')}</td><td class="small">${escapeHtml(pricingLabel(i))}</td><td>${escapeHtml(String((i.formFields || []).length))}</td><td>${i.active ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-slash-circle')}</td><td class="text-end"><button class="btn btn-sm btn-outline-secondary" data-action="edit-catalogue" data-id="${escapeHtml(i.id)}">Edit</button>${i.active ? ` <button class="btn btn-sm btn-outline-danger" data-action="off-catalogue" data-id="${escapeHtml(i.id)}">Deactivate</button>` : ''}</td></tr>`).join('') : '<tr><td colspan="9" class="text-center text-body-secondary py-4">No service catalogue items yet.</td></tr>'}</tbody></table></div></div></div>`;
  }

  function renderApprovals() {
    const changes = changesData?.changes || [];
    host.innerHTML = `${tabsHtml()}${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div>All data-management changes go through approval. Data administrators submit changes; the Data Manager approves or rejects them. Approved changes are applied automatically.</div>` })}<div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">Data change approvals</h2><p class="tt-card-subtitle">${canApprove ? 'Pending changes awaiting your decision.' : 'Changes you submitted and their approval status.'}</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="Data change approvals"><thead><tr><th>Change</th><th>Submitted by</th><th>Status</th><th>Decision</th><th></th></tr></thead><tbody>${changes.length?changes.map(c=>`<tr data-data-change="${escapeHtml(c.id)}"><td><strong>${escapeHtml(c.summary||'Data change')}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(c.method||'')} ${escapeHtml(c.path||'')}</div></td><td class="small">${escapeHtml(c.submittedByName||'')}<div class="text-body-secondary">${escapeHtml(String(c.submittedAt||'').slice(0,16).replace('T',' '))}</div></td><td>${c.status==='pending'?badge('Pending','warning','bi-hourglass-split'):c.status==='approved'?badge('Approved','success','bi-check2-circle'):badge('Rejected','danger','bi-x-circle')}</td><td class="small">${escapeHtml(c.decidedByName||'—')}${c.decisionNote?`<div class="text-body-secondary">${escapeHtml(c.decisionNote)}</div>`:''}</td><td class="text-end">${canApprove && c.status==='pending'?`<button class="btn btn-sm btn-primary" data-action="approve-change" data-id="${escapeHtml(c.id)}">Approve</button> <button class="btn btn-sm btn-outline-danger" data-action="reject-change" data-id="${escapeHtml(c.id)}">Reject</button>`:''}</td></tr>`).join(''):'<tr><td colspan="5" class="text-center text-body-secondary py-4">No data change requests.</td></tr>'}</tbody></table></div></div></div>`;
  }

  async function load() {
    renderActions();
    try {
      if (tab === 'lists') {
        listData = await dataSource.listDataLists(listKey);
        listKey = listData.listKey || listKey;
        renderLists();
      } else if (tab === 'sla') {
        const data = await dataSource.listSlaLevels();
        slaRows = data.levels || [];
        renderSla();
      } else if (tab === 'approvals') {
        changesData = await dataSource.listDataChanges();
        renderApprovals();
      } else if (tab === 'catalogue') {
        catalogueData = await dataSource.getServiceCatalog({}, true);
        renderCatalogue();
      } else {
        categoryData = await dataSource.listCategories(objectType);
        renderCategories();
      }
    } catch (e) {
      host.innerHTML = `${tabsHtml()}${pageErrorHtml(e, 'Unable to load data')}`;
    }
  }

  function catalogueValues(item = null) {
    return {
      name: item?.name || '',
      code: item?.code || '',
      description: item?.description || '',
      category: item?.category || 'other',
      icon: item?.icon || 'bi-box-seam',
      color: item?.color || 'primary',
      visibility: item?.visibility || 'public',
      sortOrder: item?.sortOrder ?? 100,
      active: item?.active !== false,
      defaultPriority: item?.defaultPriority || 'medium',
      supportGroupId: item?.supportGroupId || '',
      ownerId: item?.ownerId || '',
      cost: item?.cost ?? '',
      currency: item?.currency || '',
      approvalRequired: Boolean(item?.approvalRequired),
      approverType: item?.approverType || 'none',
      approvalThresholdCost: item?.approvalThresholdCost ?? '',
      fulfilmentDurationMinutes: item?.fulfilmentDurationMinutes ?? '',
      linkedChangeTemplateId: item?.linkedChangeTemplateId || '',
      referenceKnowledgeArticleId: item?.referenceKnowledgeArticleId || '',
      fulfilmentChecklist: (item?.fulfilmentChecklist || []).join('\n'),
      formFields: JSON.stringify(item?.formFields || [], null, 2),
      eligibility: JSON.stringify(item?.eligibility || { mode: 'all' }, null, 2),
      billingModel: item?.billingModel || 'one_time',
      pricing: JSON.stringify(item?.pricing || [], null, 2),
      quantityField: item?.quantityField || '',
      productKey: item?.productKey || '',
      removalCatalogItemId: item?.removalCatalogItemId || '',
      hooks: JSON.stringify(item?.hooks || {}, null, 2),
    };
  }

  function openCatalogueModal(item = null) {
    const v = catalogueValues(item);
    const groups = store.state.meta?.groups || [];
    const users = store.state.meta?.assetOwners || store.state.meta?.assignableUsers || [];
    const modal = openModal({
      title: item ? `Edit catalogue item — ${item.name}` : 'Add service catalogue item',
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<form data-catalogue-form><div class="alert alert-danger small d-none" data-cat-error role="alert"></div>
        <div class="row g-2">
          <div class="col-md-6"><label class="form-label small" for="cat-name">Name</label><input class="form-control" id="cat-name" name="name" required value="${escapeHtml(v.name)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-code">Code</label><input class="form-control tt-mono" id="cat-code" name="code" placeholder="auto-from-name" value="${escapeHtml(v.code)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-category">Category</label><select class="form-select" id="cat-category" name="category">${(() => { const cats = store.state.meta?.serviceCatalogCategories || []; const opts = cats.length ? cats : [{ id: 'other', label: 'Other' }]; const hasCurrent = opts.some((c) => String(c.id) === String(v.category)); return [...opts.map((c) => `<option value="${escapeHtml(c.id)}"${String(c.id) === String(v.category) ? ' selected' : ''}>${escapeHtml(c.label || c.id)}</option>`), ...(hasCurrent ? [] : [`<option value="${escapeHtml(v.category || 'other')}" selected>${escapeHtml(v.category || 'other')}</option>`])].join(''); })()}</select></div>
          <div class="col-12"><label class="form-label small" for="cat-description">Description</label><textarea class="form-control" id="cat-description" name="description" rows="2">${escapeHtml(v.description)}</textarea></div>
          <div class="col-md-2"><label class="form-label small" for="cat-icon">Icon</label><input class="form-control" id="cat-icon" name="icon" value="${escapeHtml(v.icon)}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-color">Colour</label><input class="form-control" id="cat-color" name="color" value="${escapeHtml(v.color)}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-visibility">Visibility</label><select class="form-select" id="cat-visibility" name="visibility">${['public','internal','hidden'].map((x)=>`<option value="${x}"${v.visibility===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-2"><label class="form-label small" for="cat-sort">Sort order</label><input class="form-control" type="number" id="cat-sort" name="sortOrder" value="${escapeHtml(String(v.sortOrder))}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-priority">Default priority</label><select class="form-select" id="cat-priority" name="defaultPriority">${['low','medium','high'].map((x)=>`<option value="${x}"${v.defaultPriority===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-2"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" id="cat-active" name="active"${v.active?' checked':''}><label class="form-check-label" for="cat-active">Active</label></div></div>
          <div class="col-md-4"><label class="form-label small" for="cat-group">Support queue (required)</label><select class="form-select" id="cat-group" name="supportGroupId" required><option value="">Select a support queue</option>${groups.map((g)=>`<option value="${escapeHtml(g.id)}"${v.supportGroupId===g.id?' selected':''}>${escapeHtml(g.name)}</option>`).join('')}</select><div class="form-text">Requests created from this item are owned by this queue.</div></div>
          <div class="col-md-4"><label class="form-label small" for="cat-owner">Owner</label><select class="form-select" id="cat-owner" name="ownerId"><option value="">No owner</option>${users.map((u)=>`<option value="${escapeHtml(u.id)}"${v.ownerId===u.id?' selected':''}>${escapeHtml(u.name || u.label || u.id)}</option>`).join('')}</select></div>
          <div class="col-md-2"><label class="form-label small" for="cat-cost">Cost</label><input class="form-control" type="number" step="0.01" id="cat-cost" name="cost" value="${escapeHtml(String(v.cost))}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-currency">Currency</label><input class="form-control" id="cat-currency" name="currency" placeholder="GBP / EUR / USD" maxlength="3" value="${escapeHtml(v.currency)}"><div class="form-text">3-letter code per item.</div></div>
          <div class="col-md-3"><label class="form-label small" for="cat-approval">Approval required</label><select class="form-select" id="cat-approval" name="approvalRequired"><option value="0"${!v.approvalRequired?' selected':''}>No</option><option value="1"${v.approvalRequired?' selected':''}>Yes</option></select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-approver">Approver type</label><select class="form-select" id="cat-approver" name="approverType">${['none','manager','owner','service_request_manager'].map((x)=>`<option value="${x}"${v.approverType===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-threshold">Approval cost threshold</label><input class="form-control" type="number" step="0.01" id="cat-threshold" name="approvalThresholdCost" value="${escapeHtml(String(v.approvalThresholdCost))}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-duration">Fulfilment minutes</label><input class="form-control" type="number" id="cat-duration" name="fulfilmentDurationMinutes" value="${escapeHtml(String(v.fulfilmentDurationMinutes))}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-billing">Billing model</label><select class="form-select" id="cat-billing" name="billingModel">${['one_time','subscription'].map((x)=>`<option value="${x}"${v.billingModel===x?' selected':''}>${x === 'subscription' ? 'Subscription (recurring)' : 'One-time'}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-quantity-field">Quantity field</label><input class="form-control" id="cat-quantity-field" name="quantityField" placeholder="e.g. seats" value="${escapeHtml(v.quantityField)}"><div class="form-text">Numeric form field used as quantity.</div></div>
          <div class="col-md-3"><label class="form-label small" for="cat-product-key">Product key</label><input class="form-control tt-mono" id="cat-product-key" name="productKey" placeholder="auto-from-code" value="${escapeHtml(v.productKey)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-removal-item">Removal request item</label><select class="form-select" id="cat-removal-item" name="removalCatalogItemId"><option value="">None</option>${(catalogueData?.items || []).filter((row) => row.id !== item?.id).map((row) => `<option value="${escapeHtml(row.id)}"${v.removalCatalogItemId === row.id ? ' selected' : ''}>${escapeHtml(row.name)}</option>`).join('')}${v.removalCatalogItemId && !(catalogueData?.items || []).some((row) => row.id === v.removalCatalogItemId) ? `<option value="${escapeHtml(v.removalCatalogItemId)}" selected>${escapeHtml(v.removalCatalogItemId)}</option>` : ''}</select></div>
          <div class="col-md-6"><label class="form-label small" for="cat-pricing">Pricing lines (JSON)</label><textarea class="form-control tt-mono" id="cat-pricing" name="pricing" rows="3">${escapeHtml(v.pricing)}</textarea><div class="form-text">Array of {unit: token|currency, amount, cadence: one_time|monthly, perSeat, currency}. Token lines omit currency; legacy cost/currency stays available.</div></div>
          <div class="col-md-6"><label class="form-label small" for="cat-hooks">Fulfilment hooks (JSON)</label><textarea class="form-control tt-mono" id="cat-hooks" name="hooks" rows="3">${escapeHtml(v.hooks)}</textarea><div class="form-text">Optional keys activate/change/deactivate mapped to work_plaza_inventory. Subscriptions default activate/change when omitted.</div></div>
          <div class="col-md-6"><label class="form-label small" for="cat-change-template">Linked standard change template</label><input class="form-control" id="cat-change-template" name="linkedChangeTemplateId" value="${escapeHtml(v.linkedChangeTemplateId)}"></div>
          <div class="col-md-6"><label class="form-label small" for="cat-knowledge">Reference knowledge article</label><input class="form-control" id="cat-knowledge" name="referenceKnowledgeArticleId" value="${escapeHtml(v.referenceKnowledgeArticleId)}"></div>
          <div class="col-md-6"><label class="form-label small" for="cat-checklist">Fulfilment checklist (one per line)</label><textarea class="form-control" id="cat-checklist" name="fulfilmentChecklist" rows="4">${escapeHtml(v.fulfilmentChecklist)}</textarea></div>
          <div class="col-md-6"><label class="form-label small" for="cat-eligibility">Eligibility rules (JSON)</label><textarea class="form-control tt-mono" id="cat-eligibility" name="eligibility" rows="4">${escapeHtml(v.eligibility)}</textarea><div class="form-text">Keys: mode (all/any), roles, groups, organisations, contracts, locations, ciIds.</div></div>
          <div class="col-12">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
              <div>
                <span class="form-label small mb-1 d-block">${escapeHtml(t('catalogue.fields.title'))}</span>
                <div class="form-text mt-0">${escapeHtml(t('catalogue.fields.summaryHelp'))}</div>
              </div>
              <button type="button" class="btn btn-sm btn-outline-primary" data-edit-request-fields title="${escapeHtml(t('catalogue.fields.buttonHelp'))}"><i class="bi bi-ui-checks-grid me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.editButton'))}</button>
            </div>
            <div class="mt-2" data-request-fields-summary></div>
            <details class="mt-2">
              <summary class="small text-body-secondary">${escapeHtml(t('catalogue.fields.advancedJson'))}</summary>
              <label class="form-label small mt-2" for="cat-fields">${escapeHtml(t('catalogue.fields.title'))} JSON</label>
              <textarea class="form-control tt-mono" id="cat-fields" name="formFields" rows="6">${escapeHtml(v.formFields)}</textarea>
              <div class="form-text">Array of FormRenderer field definitions (name, label, type, required, col, options, default, minLength, maxLength, rows). Use type ci-select or ci-multiselect for CMDB CI pickers.</div>
            </details>
          </div>
        </div></form>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-catalogue><i class="bi bi-check2 me-1" aria-hidden="true"></i>Submit catalogue item</button>',
    });
    const fieldsTextarea = modal.el.querySelector('#cat-fields');
    const fieldsSummary = modal.el.querySelector('[data-request-fields-summary]');
    const fieldsError = modal.el.querySelector('[data-cat-error]');
    const updateFieldsSummary = () => {
      try {
        const parsed = JSON.parse(fieldsTextarea.value || '[]');
        if (!Array.isArray(parsed)) throw new Error('not array');
        fieldsSummary.innerHTML = requestFieldsSummaryHtml(parsed);
      } catch (error) {
        fieldsSummary.innerHTML = `<div class="small text-warning-emphasis">${escapeHtml(t('catalogue.fields.invalidJson'))}</div>`;
      }
    };
    fieldsTextarea.addEventListener('input', updateFieldsSummary);
    updateFieldsSummary();
    modal.el.querySelector('[data-edit-request-fields]').addEventListener('click', () => {
      let fields;
      try {
        fields = JSON.parse(fieldsTextarea.value || '[]');
        if (!Array.isArray(fields)) throw new Error('not array');
      } catch (error) {
        fieldsError.textContent = t('catalogue.fields.invalidJson');
        fieldsError.classList.remove('d-none');
        return;
      }
      fieldsError.classList.add('d-none');
      const name = modal.el.querySelector('#cat-name')?.value?.trim();
      openRequestFieldsEditor({
        fields,
        title: name ? `${t('catalogue.fields.title')} — ${name}` : t('catalogue.fields.title'),
        onSave: (nextFields) => {
          fieldsTextarea.value = JSON.stringify(nextFields, null, 2);
          updateFieldsSummary();
        },
      });
    });
    modal.el.querySelector('[data-save-catalogue]').addEventListener('click', async () => {
      const form = modal.el.querySelector('[data-catalogue-form]');
      const errorEl = modal.el.querySelector('[data-cat-error]');
      errorEl.classList.add('d-none');
      let formFields;
      let eligibility;
      let pricing;
      let hooks;
      try {
        formFields = JSON.parse(form.querySelector('#cat-fields').value || '[]');
        eligibility = JSON.parse(form.querySelector('#cat-eligibility').value || '{}');
        pricing = JSON.parse(form.querySelector('#cat-pricing').value || '[]');
        hooks = JSON.parse(form.querySelector('#cat-hooks').value || '{}');
      } catch (err) {
        errorEl.textContent = 'Form fields, eligibility, pricing and hooks must be valid JSON.';
        errorEl.classList.remove('d-none');
        return;
      }
      const fd = new FormData(form);
      const payload = {
        name: fd.get('name'), code: fd.get('code'), description: fd.get('description'), category: fd.get('category'),
        icon: fd.get('icon'), color: fd.get('color'), visibility: fd.get('visibility'), sortOrder: Number(fd.get('sortOrder') || 100),
        active: form.querySelector('#cat-active').checked, defaultPriority: fd.get('defaultPriority'),
        supportGroupId: fd.get('supportGroupId'), ownerId: fd.get('ownerId'), cost: fd.get('cost'), currency: fd.get('currency'),
        approvalRequired: fd.get('approvalRequired') === '1', approverType: fd.get('approverType'),
        approvalThresholdCost: fd.get('approvalThresholdCost'), fulfilmentDurationMinutes: fd.get('fulfilmentDurationMinutes'),
        linkedChangeTemplateId: fd.get('linkedChangeTemplateId'), referenceKnowledgeArticleId: fd.get('referenceKnowledgeArticleId'),
        fulfilmentChecklist: String(fd.get('fulfilmentChecklist') || '').split(/\r?\n/).map((s) => s.trim()).filter(Boolean),
        formFields, eligibility,
        billingModel: fd.get('billingModel') || 'one_time', pricing,
        quantityField: fd.get('quantityField') || '', productKey: fd.get('productKey') || '',
        removalCatalogItemId: fd.get('removalCatalogItemId') || '', hooks,
      };
      if (!payload.supportGroupId) {
        errorEl.textContent = 'Select the support queue that owns this catalogue item.';
        errorEl.classList.remove('d-none');
        return;
      }
      const save = modal.el.querySelector('[data-save-catalogue]');
      save.disabled = true;
      try {
        const saved = item ? await dataSource.updateServiceCatalogItem(item.id, payload) : await dataSource.createServiceCatalogItem(payload);
        modal.hide();
        if (saved?.pending) toast('Catalogue item change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast(`Catalogue item “${saved.name || payload.name}” saved.`, { type: 'success', title: 'Catalogue saved' }); await load(); }
      } catch (err) {
        const fields = err?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || err.message || 'Unable to save the catalogue item.';
        errorEl.classList.remove('d-none');
        save.disabled = false;
      }
    });
    modal.show();
  }

  await load();

  shell.app.addEventListener('click', async (e) => {
    const tabBtn = e.target.closest('[data-data-tab]');
    if (tabBtn) {
      tab = tabBtn.dataset.dataTab;
      await load();
      return;
    }
    const b = e.target.closest('[data-action]');
    if (!b) return;
    if (b.dataset.action === 'add-cat') {
      try {
        const created = await openFormModal({ title: 'Add custom category', formName: 'category', values: { objectType }, submitLabel: 'Submit category', onSubmit: (v) => dataSource.createCategory(v) });
        if (created) {
          if (created.pending) toast('Category change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast(`Category “${created.label}” created.`, { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to create category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-cat') {
      try {
        const updated = await openFormModal({ title: 'Edit category', formName: 'category', values: { objectType, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Submit category change', onSubmit: (v) => dataSource.updateCategory(b.dataset.id, { label: v.label, description: v.description, active: true }) });
        if (updated) {
          if (updated.pending) toast('Category change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('Category updated.', { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to update category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-cat') {
      if (!(await confirmDialog({ title: 'Deactivate category?', message: 'Existing records keep their category value; it will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateCategory(b.dataset.id);
        if (res?.pending) toast('Deactivation submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast('Category deactivated.', { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || 'Unable to deactivate category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'add-list') {
      try {
        const isCategories = listKey === 'service_catalog_categories';
        const created = await openFormModal({ title: 'Add list entry', formName: 'data_list_item', values: { listKey, id: '', label: '', description: '', icon: isCategories ? 'bi-tag' : '', color: isCategories ? 'primary' : '', sortOrder: 100 }, submitLabel: 'Submit list entry', onSubmit: (v) => dataSource.createDataListEntry(v) });
        if (created) {
          if (created.pending) toast('Option list change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { listKey = created.listKey || listKey; toast(`List entry “${created.label}” created.`, { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to create list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-list') {
      try {
        const entry = (listData?.entries || []).find((row) => row.id === b.dataset.id) || {};
        const updated = await openFormModal({ title: 'Edit list entry', formName: 'data_list_item', values: { listKey, id: b.dataset.id, label: entry.label || '', description: entry.description || '', icon: entry.icon || '', color: entry.color || '', sortOrder: entry.sortOrder ?? 100 }, submitLabel: 'Submit list change', onSubmit: (v) => dataSource.updateDataListEntry(listKey, b.dataset.id, { label: v.label, description: v.description, active: true, icon: v.icon || '', color: v.color || '', sortOrder: v.sortOrder ?? 100 }) });
        if (updated) {
          if (updated.pending) toast('Option list change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('List entry updated.', { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to update list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'add-catalogue') {
      openCatalogueModal();
    } else if (b.dataset.action === 'edit-catalogue') {
      const item = (catalogueData?.items || []).find((x) => x.id === b.dataset.id);
      if (item) openCatalogueModal(item);
    } else if (b.dataset.action === 'off-catalogue') {
      if (!(await confirmDialog({ title: 'Deactivate catalogue item?', message: 'Requesters will no longer see or be able to submit this catalogue item. Existing requests keep their snapshots.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateServiceCatalogItem(b.dataset.id);
        if (res?.pending) toast('Catalogue deactivation submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast('Catalogue item deactivated.', { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || 'Unable to deactivate catalogue item.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-list') {
      if (!(await confirmDialog({ title: 'Deactivate list entry?', message: 'Existing records keep their stored value; the entry will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateDataListEntry(listKey, b.dataset.id);
        if (res?.pending) toast('Deactivation submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast('List entry deactivated.', { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || 'Unable to deactivate list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-sla') {
      const row = slaRows.find(x => x.id === b.dataset.id); if (!row) return;
      try {
        const updated = await openFormModal({ title: `Edit ${row.name}`, formName: 'sla_level', values: { name: row.name, responseMinutes: row.responseMinutes, resolutionMinutes: row.resolutionMinutes, availabilityTarget: row.availabilityTarget || '' }, submitLabel: 'Submit SLA change', onSubmit: (v) => dataSource.updateSlaLevel(row.id, v) });
        if (updated) {
          if (updated.pending) toast('SLA change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('SLA level saved.', { type: 'success' }); slaRows = slaRows.map(x => x.id === updated.id ? updated : x); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to save SLA level.', { type: 'danger' }); }
    } else if (b.dataset.action === 'approve-change') {
      try {
        await dataSource.approveDataChange(b.dataset.id, { note: 'Approved' });
        toast('Data change approved and applied.', { type: 'success', title: 'Approved' });
        await load();
      } catch (err) {
        const fields = err?.fields || {};
        toast(Object.values(fields)[0] || err.message || 'Unable to approve data change.', { type: 'danger' });
      }
    } else if (b.dataset.action === 'reject-change') {
      const change = (changesData?.changes || []).find(x => x.id === b.dataset.id);
      const modal = openModal({
        title: 'Reject data change',
        bodyHtml: `<div class="alert alert-danger small d-none" data-reject-error role="alert"></div><p class="small text-body-secondary">${escapeHtml(change?.summary || 'Data change')}</p><label class="form-label fw-semibold" for="reject-note">Reason</label><textarea class="form-control" id="reject-note" rows="3" placeholder="Explain why this change is rejected"></textarea>`,
        footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" data-confirm-reject>Reject change</button>',
      });
      modal.el.querySelector('[data-confirm-reject]').addEventListener('click', async () => {
        const errorEl = modal.el.querySelector('[data-reject-error]');
        errorEl.classList.add('d-none');
        try {
          await dataSource.rejectDataChange(b.dataset.id, { note: modal.el.querySelector('#reject-note').value.trim() });
          modal.hide();
          toast('Data change rejected.', { type: 'success' });
          await load();
        } catch (err) {
          const fields = err?.fields || {};
          errorEl.textContent = Object.values(fields)[0] || err.message || 'Unable to reject data change.';
          errorEl.classList.remove('d-none');
        }
      });
      modal.show();
    }
  });

  shell.app.addEventListener('change', async (e) => {
    if (e.target.id === 'cat-type') { objectType = e.target.value; await load(); }
    if (e.target.id === 'list-key') { listKey = e.target.value; await load(); }
  });
}
