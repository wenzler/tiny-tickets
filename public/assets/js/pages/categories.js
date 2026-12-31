import { dataSource } from '../data/index.js';
import { tinyTicketsDataSource } from '../ui/tiny-tickets/data.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { openRequestFieldsEditor, requestFieldsSummaryHtml } from '../ui/request-fields-editor.js';
import { t } from '../i18n/messages.js';
import { formatItemPricing } from '../ui/pricing.js';
import { renderAlert, renderCardHead } from '../ui/components.js';
import { initDataTable } from '../ui/table.js';

const TYPES = [['incident','pages.categories.typeIncidents'],['change','pages.categories.typeChanges'],['asset','pages.categories.typeAssets'],['problem','pages.categories.typeProblems'],['service_request','pages.categories.typeServiceRequests'],['knowledge','pages.categories.typeKnowledge']];

export async function renderCategoriesPage(navCtx) {
  const appId = String(navCtx.query?.app || '').trim();
  const appMetaEntry = appId ? (store.state.meta?.appDataAdmin?.[appId] || null) : null;
  const centralCatalog = store.state.meta?.dataAdmin && typeof store.state.meta.dataAdmin === 'object' ? store.state.meta.dataAdmin : null;
  const dataAdminMeta = appId ? (appMetaEntry?.catalog || null) : centralCatalog;
  const appLabel = appId ? (appMetaEntry?.label || appMetaEntry?.brand || appId) : '';
  const canManage = canOperation('data_admin_catalog', 'manage', dataAdminMeta, { capabilityFallback: ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] });
  const canApprove = canOperation('data_admin_catalog', 'approve', dataAdminMeta, { capabilityFallback: ['core:data.approve', 'app:tiny_tickets:data.approve'] });
  const canCatalogue = hasCapability('app:tiny_tickets:service_catalog.manage') || hasCapability('app:tiny_tickets:service_catalog.manageOwn');
  const hasResourceCatalog = Array.isArray(dataAdminMeta?.resources) && dataAdminMeta.resources.length > 0;
  const hasOptionCatalog = Array.isArray(dataAdminMeta?.optionLists) && dataAdminMeta.optionLists.length > 0;
  const allowedTabs = appId
    ? [...(hasOptionCatalog ? ['lists'] : []), ...(hasResourceCatalog ? ['resources'] : [])]
    : [
        ...(canManage ? ['categories', 'lists', 'sla'] : []),
        ...(canCatalogue ? ['catalogue'] : []),
        ...((canManage || canCatalogue) && hasResourceCatalog ? ['resources'] : []),
        ...(canManage ? ['approvals', 'log'] : []),
      ];
  let tab = allowedTabs.includes(navCtx.query?.tab) ? navCtx.query.tab : (appId ? (allowedTabs[0] || '') : (canManage ? 'categories' : 'catalogue'));
  let objectType = navCtx.query?.type || 'incident';
  const appOptionListKeys = appId ? (dataAdminMeta?.optionLists || []).map((row) => String(row.key || row.id || '')) : null;
  let listKey = navCtx.query?.list || (appOptionListKeys?.length ? appOptionListKeys[0] : 'asset_locations');
  const shell = renderShell({
    path: '/data',
    title: appId ? t('pages.categories.appDataTitle', { app: appLabel }) : t('pages.categories.title'),
    subtitle: appId ? t('pages.categories.appDataSubtitle', { app: appLabel }) : t('pages.categories.subtitle'),
    actionsHtml: '',
    contentHtml: `<div id="cat-host" class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.categories.loading'))}</div></div>`,
  });
  const host = shell.app.querySelector('#cat-host');
  let categoryData = null;
  let listData = null;
  let slaRows = [];
  let changesData = null;
  let catalogueData = null;
  let logData = null;
  let logArea = '';
  let logEvent = '';
  let logSearch = '';

  function listDescriptor() {
    return (listData?.listKeys || []).find((row) => String(row.key || row.id || '') === String(listKey)) || null;
  }

  function listActions(descriptor = null) {
    const source = descriptor || {};
    if (source && (source.access || source.accessMap)) {
      return new Set(['create', 'update', 'deactivate'].filter((operation) => canOperation('data_admin_option_list', operation, source, { capabilityFallback: ['core:data.manage', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] })));
    }
    const actions = Array.isArray(source.allowedActions) ? source.allowedActions : (Array.isArray(source.actions) ? source.actions : ['create', 'update', 'deactivate']);
    return new Set(actions.map(String));
  }

  function renderActions() {
    const descriptor = listDescriptor();
    const enabled = listActions(descriptor);
    const canCreateList = canManage && (descriptor === null || enabled.has('create'));
    const actions = {
      categories: canManage ? `<button class="btn btn-primary" data-action="add-cat"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.categories.actionAddCategory'))}</button>` : '',
      lists: canCreateList ? `<button class="btn btn-primary" data-action="add-list"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.categories.actionAddListEntry'))}</button>` : '',
      sla: canManage ? `<button class="btn btn-primary" data-action="add-sla-environment"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.categories.actionAddSlaEnvironment'))}</button>` : '',
      catalogue: canCatalogue ? `<button class="btn btn-primary" data-action="add-catalogue"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.categories.actionAddCatalogue'))}</button>` : '',
      resources: '',
      approvals: '',
      log: '',
    };
    shell.setHeader({ actionsHtml: actions[tab] || '' });
  }

  function appBannerHtml() {
    if (!appId) return '';
    const canOpenCentral = canOperation('data_admin_catalog', 'read', centralCatalog, { capabilityFallback: ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] });
    return renderAlert({
      tone: 'info',
      icon: 'bi-grid-1x2',
      contentHtml: `<div><strong>${escapeHtml(appLabel)}</strong> ${escapeHtml(t('pages.categories.appDataScopeInfo'))}${canOpenCentral ? ` <a href="#/data" class="fw-semibold" data-app-data-all>${escapeHtml(t('pages.categories.appDataAllLink'))}</a>` : ''}</div>`,
    });
  }

  function renderAppEmpty() {
    const canOpenCentral = canOperation('data_admin_catalog', 'read', centralCatalog, { capabilityFallback: ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] });
    host.innerHTML = `${appBannerHtml()}${renderAlert({
      tone: 'info',
      icon: 'bi-inbox',
      contentHtml: `<div>${escapeHtml(t('pages.categories.appDataEmpty', { app: appLabel }))}${canOpenCentral ? ` <a href="#/data" class="fw-semibold" data-app-data-all>${escapeHtml(t('pages.categories.appDataAllLink'))}</a>` : ''}</div>`,
    })}`;
  }

  function tabsHtml() {
    const tabs = appId
      ? [
          ...(hasOptionCatalog ? [['lists', 'pages.categories.tabLists']] : []),
          ...(hasResourceCatalog ? [['resources', 'pages.categories.tabResources']] : []),
        ]
      : [
          ...(canManage ? [['categories', 'pages.categories.tabCategories'], ['lists', 'pages.categories.tabLists'], ['sla', 'pages.categories.tabSla']] : []),
          ...(canCatalogue ? [['catalogue', 'pages.categories.tabCatalogue']] : []),
          ...((canManage || canCatalogue) && hasResourceCatalog ? [['resources', 'pages.categories.tabResources']] : []),
          ...(canManage ? [['approvals', canApprove ? 'pages.categories.tabApprovals' : 'pages.categories.tabMyChanges']] : []),
          ...(canManage ? [['log', 'pages.categories.tabLog']] : []),
        ];
    return `<div class="tt-change-tabs mb-3" role="tablist">
      ${tabs.map(([id, label]) => `<button class="tt-change-tab${tab === id ? ' active' : ''}" data-data-tab="${id}">${escapeHtml(t(label))}</button>`).join('')}
    </div>`;
  }

  function renderDataTable(selector, { columns, rows, rowAttributes = null, entityLabel = '', pagination = true, search = true, noRecordsText = '' }) {
    if (!host.querySelector(selector)) return;
    initDataTable(selector, {
      columns,
      data: rows,
      entityLabel: entityLabel || t('ui.table.entityRecords'),
      pagination: pagination && rows.length > 10,
      search,
      ...(noRecordsText ? { noRecordsText } : {}),
      ...(rowAttributes ? { rowAttributes } : {}),
    });
  }

  function renderCategories() {
    const rows = categoryData?.categories || [];
    host.innerHTML = `${tabsHtml()}<section class="tt-card tt-table-card">${renderCardHead({ extraHtml: `<div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="cat-type">${escapeHtml(t('pages.categories.filterObjectType'))}</label><select id="cat-type" class="form-select form-select-sm tt-max-w-220" >${TYPES.map(([v,l])=>`<option value="${v}"${v===objectType?' selected':''}>${escapeHtml(t(l))}</option>`).join('')}</select></div>` })}<div class="tt-card-body tt-card-body-flush"><table id="data-categories-table" aria-label="${escapeHtml(t('pages.categories.tabCategories'))}"></table></div></section>`;
    renderDataTable('#data-categories-table', {
      entityLabel: t('pages.categories.tabCategories'),
      rows,
      rowAttributes: (row) => ({ 'data-category-record': row.id || '' }),
      columns: [
        { field: 'id', title: t('pages.categories.colKey'), sortable: true, formatter: (value) => `<span class="tt-mono">${escapeHtml(value || '')}</span>` },
        { field: 'label', title: t('pages.categories.colLabel'), sortable: true, formatter: (value) => escapeHtml(value || '') },
        { field: 'description', title: t('pages.categories.colDescription'), formatter: (value) => escapeHtml(value || '') },
        { field: 'base', title: t('pages.categories.colSource'), formatter: (value) => value ? badge(t('pages.categories.badgeBase'),'secondary','bi-lock') : badge(t('pages.categories.badgeCustom'),'primary','bi-tag') },
        { field: 'active', title: t('pages.categories.colStatus'), formatter: (value) => value ? badge(t('pages.categories.badgeActive'),'success') : badge(t('pages.categories.badgeInactive'),'secondary') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => row.base ? '' : `<button class="btn btn-sm btn-outline-secondary" data-action="edit-cat" data-id="${escapeHtml(row.id)}" data-label="${escapeHtml(row.label)}" data-desc="${escapeHtml(row.description||'')}">${escapeHtml(t('catalogue.fields.edit'))}</button> <button class="btn btn-sm btn-outline-danger" data-action="off-cat" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.categories.actionDeactivate'))}</button>` },
      ],
    });
  }

  function renderLists() {
    const scopedKeys = appId ? new Set((dataAdminMeta?.optionLists || []).map((row) => String(row.key || row.id || ''))) : null;
    const keys = (listData?.listKeys || []).filter((row) => !scopedKeys || scopedKeys.has(String(row.key || row.id || '')));
    const entries = listData?.entries || [];
    const descriptor = keys.find((k) => k.key === listKey);
    const enabled = listActions(descriptor);
    const canEdit = canManage && enabled.has('update');
    const canDeactivate = canManage && enabled.has('deactivate');
    const appearance = (r) => {
      if (!r.icon && !r.color && !(r.sortOrder && r.sortOrder !== 100)) return '<span class="text-body-secondary">-</span>';
      return `<span class="d-inline-flex align-items-center gap-2"><span class="tt-stat-icon tt-stat-icon--sm" style="--stat-color: var(--bs-${escapeHtml(r.color || 'primary')});"><i class="bi ${escapeHtml(r.icon || 'bi-tag')}" aria-hidden="true"></i></span><span class="tt-mono small">${escapeHtml(String(r.sortOrder ?? 100))}</span></span>`;
    };
    host.innerHTML = `${appBannerHtml()}${tabsHtml()}<section class="tt-card tt-table-card">${renderCardHead({ extraHtml: `<div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="list-key">${escapeHtml(t('pages.categories.filterOptionList'))}</label><select id="list-key" class="form-select form-select-sm tt-max-w-300" >${keys.map((k)=>`<option value="${escapeHtml(k.key)}"${k.key===listKey?' selected':''}>${escapeHtml(k.label)}</option>`).join('')}</select><span class="small text-body-secondary">${escapeHtml(descriptor?.description || '')}</span></div>` })}<div class="tt-card-body tt-card-body-flush"><table id="data-lists-table" aria-label="${escapeHtml(t('pages.categories.tabLists'))}"></table></div></section>`;
    renderDataTable('#data-lists-table', {
      entityLabel: t('pages.categories.tabLists'),
      rows: entries,
      rowAttributes: (row) => ({ 'data-list-entry': row.id || '' }),
      columns: [
        { field: 'id', title: t('pages.categories.colKey'), sortable: true, formatter: (value) => `<span class="tt-mono">${escapeHtml(value || '')}</span>` },
        { field: 'label', title: t('pages.categories.colLabel'), sortable: true, formatter: (value) => escapeHtml(value || '') },
        { field: 'description', title: t('pages.categories.colDescription'), formatter: (value) => escapeHtml(value || '') },
        { field: 'icon', title: t('pages.categories.colAppearance'), formatter: (value, row) => appearance(row) },
        { field: 'base', title: t('pages.categories.colSource'), formatter: (value) => value ? badge(t('pages.categories.badgeBase'),'secondary','bi-lock') : badge(t('pages.categories.badgeCustom'),'primary','bi-tag') },
        { field: 'active', title: t('pages.categories.colStatus'), formatter: (value) => value ? badge(t('pages.categories.badgeActive'),'success') : badge(t('pages.categories.badgeInactive'),'secondary') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => row.base ? '' : `${canEdit?`<button class="btn btn-sm btn-outline-secondary" data-action="edit-list" data-id="${escapeHtml(row.id)}">${escapeHtml(t('catalogue.fields.edit'))}</button> `:''}${canDeactivate?`<button class="btn btn-sm btn-outline-danger" data-action="off-list" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.categories.actionDeactivate'))}</button>`:''}` },
      ],
    });
  }

  function renderSla() {
    host.innerHTML = `${tabsHtml()}<section class="tt-card tt-table-card">${renderCardHead({ titleHtml: escapeHtml(t('pages.categories.tabSla')), subtitleHtml: escapeHtml(t('pages.categories.slaCardSubtitle')) })}<div class="tt-card-body tt-card-body-flush"><table id="data-sla-table" aria-label="${escapeHtml(t('pages.categories.tabSla'))}"></table></div></section>`;
    renderDataTable('#data-sla-table', {
      entityLabel: t('pages.categories.tabSla'),
      rows: slaRows,
      rowAttributes: (row) => ({ 'data-sla-id': row.id || '' }),
      columns: [
        { field: 'name', title: t('pages.categories.colLevel'), sortable: true, formatter: (value) => escapeHtml(value || '') },
        { field: 'criticality', title: t('pages.categories.colCriticality'), sortable: true, formatter: (value) => escapeHtml(value || '') },
        { field: 'environment', title: t('pages.categories.colEnvironment'), sortable: true, formatter: (value) => escapeHtml(value || '') },
        { field: 'responseMinutes', title: t('pages.categories.colResponseMinutes'), sortable: true, formatter: (value) => escapeHtml(String(value ?? '')) },
        { field: 'resolutionMinutes', title: t('pages.categories.colResolutionMinutes'), sortable: true, formatter: (value) => escapeHtml(String(value ?? '')) },
        { field: 'availabilityTarget', title: t('pages.categories.colAvailability'), formatter: (value) => escapeHtml(value || '-') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => canManage?`<button class="btn btn-sm btn-outline-secondary" data-action="edit-sla" data-id="${escapeHtml(row.id)}">${escapeHtml(t('catalogue.fields.edit'))}</button>`:'' },
      ],
    });
  }

  function renderCatalogue() {
    const items = catalogueData?.items || [];
    const groupNames = new Map((store.state.meta?.groups || []).map((g) => [g.id, g.name]));
    const categoryLabels = new Map((store.state.meta?.serviceCatalogCategories || []).map((c) => [String(c.id), c.label || c.id]));
    const pricingLabel = (i) => formatItemPricing(i);
    const ownScope = catalogueData?.access?.manage === false && catalogueData?.access?.manage_own === true;
    host.innerHTML = `${tabsHtml()}${renderAlert({ tone: "info", icon: "bi-box-seam", contentHtml: `<div>${escapeHtml(t(ownScope ? 'pages.categories.catalogueOwnScopeInfo' : 'pages.categories.catalogueInfo'))}</div>` })}<section class="tt-card tt-table-card">${renderCardHead({ titleHtml: escapeHtml(t(ownScope ? 'pages.categories.catalogueTitleOwn' : 'pages.categories.catalogueTitle')) })}<div class="tt-card-body tt-card-body-flush"><table id="data-catalogue-table" aria-label="${escapeHtml(t('pages.categories.catalogueTableAria'))}"></table></div></section>`;
    renderDataTable('#data-catalogue-table', {
      entityLabel: t('pages.categories.tabCatalogue'),
      rows: items,
      rowAttributes: (row) => ({ 'data-catalogue-item': row.id || '' }),
      columns: [
        { field: 'name', title: t('pages.categories.colItem'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.name)}</strong><div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(row.code)}</span> - v${escapeHtml(String(row.version ?? 1))}${row.billingModel === 'subscription' ? ` - ${escapeHtml(t('pages.categories.subscriptionSuffix'))}` : ''}</div>` },
        { field: 'category', title: t('pages.categories.colCategory'), sortable: true, formatter: (value) => escapeHtml(categoryLabels.get(String(value || 'other')) || value || 'other') },
        { field: 'supportGroupId', title: t('pages.categories.colSupportQueue'), formatter: (value) => escapeHtml(groupNames.get(value) || value || '-') },
        { field: 'visibility', title: t('pages.categories.colVisibility'), formatter: (value) => badge(value || 'public', value === 'hidden' ? 'secondary' : value === 'internal' ? 'warning' : 'info', 'bi-eye') },
        { field: 'defaultPriority', title: t('pages.categories.colPriority'), formatter: (value) => escapeHtml(value || 'medium') },
        { field: 'pricing', title: t('pages.categories.colPricing'), formatter: (value, row) => `<span class="small">${escapeHtml(pricingLabel(row))}</span>` },
        { field: 'formFields', title: t('pages.categories.colFormFields'), formatter: (value, row) => escapeHtml(String((row.formFields || []).length)) },
        { field: 'active', title: t('pages.categories.colStatus'), formatter: (value) => value ? badge(t('pages.categories.badgeActive'), 'success', 'bi-check-circle') : badge(t('pages.categories.badgeInactive'), 'secondary', 'bi-slash-circle') },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<button class="btn btn-sm btn-outline-secondary" data-action="edit-catalogue" data-id="${escapeHtml(row.id)}">${escapeHtml(t('catalogue.fields.edit'))}</button>${row.active ? ` <button class="btn btn-sm btn-outline-danger" data-action="off-catalogue" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.categories.actionDeactivate'))}</button>` : ''}` },
      ],
    });
  }

  function renderResources() {
    const catalog = dataAdminMeta || {};
    const resources = Array.isArray(catalog.resources) ? catalog.resources : [];
    const kindLabel = (resource) => t(resource.kind === 'option_lists' ? 'pages.categories.resourceKindOptionLists' : 'pages.categories.resourceKindResource');
    const approvalBadge = (resource) => resource.approval
      ? badge(t('pages.categories.resourceMakerChecker'), 'warning', 'bi-shield-check')
      : (resource.auditOnly ? badge(t('pages.categories.resourceAuditOnly'), 'info', 'bi-journal-text') : badge(t('pages.categories.resourceDirect'), 'secondary', 'bi-lightning'));
    host.innerHTML = `${appBannerHtml()}${tabsHtml()}<section class="tt-card tt-table-card">${renderCardHead({ titleHtml: escapeHtml(t('pages.categories.resourcesTitle')), subtitleHtml: escapeHtml(t('pages.categories.resourcesSubtitle')) })}<div class="tt-card-body tt-card-body-flush"><table id="data-resources-table" aria-label="${escapeHtml(t('pages.categories.resourcesTitle'))}"></table></div></section>`;
    renderDataTable('#data-resources-table', {
      entityLabel: t('pages.categories.tabResources'),
      rows: resources,
      rowAttributes: (row) => ({ 'data-data-resource': row.id || '' }),
      columns: [
        { field: 'label', title: t('pages.categories.colResource'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.label || row.id || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.description || '')}</div><div class="small tt-mono">${escapeHtml(row.id || '')}</div>` },
        { field: 'group', title: t('pages.categories.colResourceGroup'), sortable: true, formatter: (value, row) => `<span class="small">${escapeHtml(row.group || row.app || 'Core')}</span>` },
        { field: 'kind', title: t('pages.categories.colResourceKind'), formatter: (value, row) => `<span class="small">${escapeHtml(kindLabel(row))}</span>` },
        { field: 'actionNames', title: t('pages.categories.colResourceActions'), formatter: (value, row) => { const names = Array.isArray(row.actionNames) ? row.actionNames : Object.keys(row.actions || {}); return names.map((action) => badge(action, 'light', 'bi-lightning-charge')).join(' '); } },
        { field: 'approval', title: t('pages.categories.colResourceApproval'), formatter: (value, row) => approvalBadge(row) },
        { field: 'route', title: '', sortable: false, align: 'right', formatter: (value, row) => row.route ? `<a class="btn btn-sm btn-outline-secondary" href="#${escapeHtml(row.route)}">${escapeHtml(t('pages.categories.resourceOpen'))}</a>` : '' },
      ],
    });
  }

  const LOG_AREA_KEYS = {
    categories: 'pages.categories.logAreaCategories',
    lists: 'pages.categories.logAreaLists',
    sla_levels: 'pages.categories.logAreaSlaLevels',
    sla_calendars: 'pages.categories.logAreaSlaCalendars',
    sla_policy: 'pages.categories.logAreaSlaPolicy',
    customers: 'pages.categories.logAreaCustomers',
    'customers.organisations': 'pages.categories.logAreaCustomersOrganisations',
    'customers.contacts': 'pages.categories.logAreaCustomersContacts',
    'customers.sites': 'pages.categories.logAreaCustomersSites',
    'customers.contracts': 'pages.categories.logAreaCustomersContracts',
    routing_rules: 'pages.categories.logAreaRoutingRules',
    support_queues: 'pages.categories.logAreaSupportQueues',
    groups: 'pages.categories.logAreaGroups',
    service_catalog: 'pages.categories.logAreaServiceCatalog',
  };
  const LOG_EVENT_KEYS = {
    submitted: ['pages.categories.logEventSubmitted', 'info', 'bi-send'],
    approved: ['pages.categories.logEventApproved', 'success', 'bi-check2-circle'],
    rejected: ['pages.categories.logEventRejected', 'danger', 'bi-x-circle'],
    direct: ['pages.categories.logEventDirect', 'primary', 'bi-lightning-charge'],
  };
  const LOG_ACTION_KEYS = {
    create: 'pages.categories.logActionCreate',
    update: 'pages.categories.logActionUpdate',
    deactivate: 'pages.categories.logActionDeactivate',
  };
  const logText = (map, code, fallback = '') => {
    const key = map[code];
    return key ? t(key) : (fallback || code || '-');
  };

  function renderLog() {
    const entries = logData?.entries || [];
    const areas = Array.from(new Set(entries.map((entry) => entry.area).filter(Boolean)))
      .sort((a, b) => logText(LOG_AREA_KEYS, a).localeCompare(logText(LOG_AREA_KEYS, b)));
    const events = Array.from(new Set(entries.map((entry) => entry.event).filter(Boolean)));
    const query = logSearch.trim().toLowerCase();
    const filtered = entries.filter((entry) => {
      if (logArea && entry.area !== logArea) return false;
      if (logEvent && entry.event !== logEvent) return false;
      if (query) {
        const haystack = [entry.actorName, entry.actorEmail, entry.targetLabel, entry.targetId, entry.summary, entry.path, entry.action, entry.scope]
          .filter(Boolean).join(' ').toLowerCase();
        if (!haystack.includes(query)) return false;
      }
      return true;
    });
    const filters = `<div class="d-flex flex-wrap gap-2 align-items-center">
      <select id="log-area" class="form-select form-select-sm tt-max-w-220" aria-label="${escapeHtml(t('pages.categories.logColArea'))}">
        <option value="">${escapeHtml(t('pages.categories.logAllAreas'))}</option>
        ${areas.map((area) => `<option value="${escapeHtml(area)}"${logArea === area ? ' selected' : ''}>${escapeHtml(logText(LOG_AREA_KEYS, area))}</option>`).join('')}
      </select>
      <select id="log-event" class="form-select form-select-sm tt-max-w-220" aria-label="${escapeHtml(t('pages.categories.logColEvent'))}">
        <option value="">${escapeHtml(t('pages.categories.logAllEvents'))}</option>
        ${events.map((event) => `<option value="${escapeHtml(event)}"${logEvent === event ? ' selected' : ''}>${escapeHtml(LOG_EVENT_KEYS[event] ? t(LOG_EVENT_KEYS[event][0]) : event)}</option>`).join('')}
      </select>
      <input id="log-search" class="form-control form-control-sm tt-max-w-260" type="search" value="${escapeHtml(logSearch)}" placeholder="${escapeHtml(t('pages.categories.logSearchPlaceholder'))}" aria-label="${escapeHtml(t('pages.categories.logSearchPlaceholder'))}">
    </div>`;
    host.innerHTML = `${tabsHtml()}<section class="tt-card tt-table-card">${renderCardHead({ titleHtml: escapeHtml(t('pages.categories.logTitle')), subtitleHtml: escapeHtml(t('pages.categories.logSubtitle')), extraHtml: filters })}<div class="tt-card-body tt-card-body-flush"><table id="data-log-table" aria-label="${escapeHtml(t('pages.categories.logTitle'))}"></table></div></section>`;
    renderDataTable('#data-log-table', {
      entityLabel: t('pages.categories.tabLog'),
      noRecordsText: t('pages.categories.logEmpty'),
      rows: filtered.map((row) => ({ id: row.id || '', ...row })),
      rowAttributes: (row) => ({ 'data-log-entry': row.id || '', 'data-log-area': row.area || '', 'data-log-event': row.event || '' }),
      columns: [
        { field: 'at', title: t('pages.categories.logColWhen'), sortable: true, formatter: (value) => `<span class="small text-nowrap">${escapeHtml(formatDateTime(value, store.timezone()))}</span>` },
        { field: 'actorName', title: t('pages.categories.logColActor'), formatter: (value, row) => `<span class="small"><strong>${escapeHtml(row.actorName || '-')}</strong><div class="text-body-secondary">${escapeHtml(row.actorEmail || '')}</div></span>` },
        { field: 'event', title: t('pages.categories.logColEvent'), formatter: (value, row) => { const def = LOG_EVENT_KEYS[row.event] || [null, 'secondary', 'bi-dot']; return badge(def[0] ? t(def[0]) : String(row.event || '-'), def[1], def[2]); } },
        { field: 'area', title: t('pages.categories.logColArea'), formatter: (value, row) => `<span class="small">${escapeHtml(logText(LOG_AREA_KEYS, row.area))}${row.scope ? `<div class="text-body-secondary tt-mono">${escapeHtml(row.scope)}</div>` : ''}</span>` },
        { field: 'action', title: t('pages.categories.logColAction'), formatter: (value) => `<span class="small">${escapeHtml(logText(LOG_ACTION_KEYS, value))}</span>` },
        { field: 'targetLabel', title: t('pages.categories.logColTarget'), formatter: (value, row) => `<span class="small"><strong>${escapeHtml(row.targetLabel || row.targetId || '-')}</strong>${row.targetId && row.targetId !== row.targetLabel ? `<div class="text-body-secondary tt-mono">${escapeHtml(row.targetId)}</div>` : ''}</span>` },
        { field: 'payload', title: t('pages.categories.logDetails'), formatter: (value, row) => {
          const details = {
            event: row.event, method: row.method, path: row.path,
            ...(row.scope ? { scope: row.scope } : {}),
            ...(row.summary ? { summary: row.summary } : {}),
            ...(row.changeId ? { changeId: row.changeId } : {}),
            ...(row.decisionNote ? { decisionNote: row.decisionNote } : {}),
            payload: row.payload ?? {},
          };
          return `<span class="small"><details data-log-details="${escapeHtml(row.id || '')}"><summary>${escapeHtml(t('pages.categories.logDetails'))}</summary><pre class="tt-pre-wrap tt-mono small mb-0 mt-1">${escapeHtml(JSON.stringify(details, null, 2))}</pre></details></span>`;
        } },
      ],
    });
  }

  function renderApprovals() {
    const changes = changesData?.changes || [];
    host.innerHTML = `${tabsHtml()}${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div>${escapeHtml(t('pages.categories.approvalsInfo'))}</div>` })}<section class="tt-card tt-table-card">${renderCardHead({ titleHtml: escapeHtml(t('pages.categories.approvalsTitle')), subtitleHtml: escapeHtml(t(canApprove ? 'pages.categories.approvalsSubtitleApprover' : 'pages.categories.approvalsSubtitleSubmitter')) })}<div class="tt-card-body tt-card-body-flush"><table id="data-approvals-table" aria-label="${escapeHtml(t('pages.categories.approvalsTitle'))}"></table></div></section>`;
    renderDataTable('#data-approvals-table', {
      entityLabel: t('pages.categories.tabApprovals'),
      rows: changes,
      rowAttributes: (row) => ({ 'data-data-change': row.id || '' }),
      columns: [
        { field: 'summary', title: t('pages.categories.colChange'), formatter: (value, row) => `<strong>${escapeHtml(row.summary||t('pages.categories.fallbackChangeSummary'))}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(row.method||'')} ${escapeHtml(row.path||'')}</div>` },
        { field: 'submittedByName', title: t('pages.categories.colSubmittedBy'), formatter: (value, row) => `<span class="small">${escapeHtml(row.submittedByName||'')}<div class="text-body-secondary">${escapeHtml(String(row.submittedAt||'').slice(0,16).replace('T',' '))}</div></span>` },
        { field: 'status', title: t('pages.categories.colStatus'), formatter: (value) => value==='pending'?badge(t('pages.categories.statusPending'),'warning','bi-hourglass-split'):value==='approved'?badge(t('pages.categories.statusApproved'),'success','bi-check2-circle'):badge(t('pages.categories.statusRejected'),'danger','bi-x-circle') },
        { field: 'decidedByName', title: t('pages.categories.colDecision'), formatter: (value, row) => `<span class="small">${escapeHtml(row.decidedByName||'-')}${row.decisionNote?`<div class="text-body-secondary">${escapeHtml(row.decisionNote)}</div>`:''}</span>` },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => canApprove && row.status==='pending'?`<button class="btn btn-sm btn-primary" data-action="approve-change" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.categories.actionApprove'))}</button> <button class="btn btn-sm btn-outline-danger" data-action="reject-change" data-id="${escapeHtml(row.id)}">${escapeHtml(t('pages.categories.actionReject'))}</button>`:'' },
      ],
    });
  }

  async function load() {
    renderActions();
    try {
      if (appId && allowedTabs.length === 0) {
        renderAppEmpty();
      } else if (tab === 'lists') {
        listData = await dataSource.listDataLists(listKey);
        const allowedKeys = appId ? new Set((dataAdminMeta?.optionLists || []).map((row) => String(row.key || row.id || ''))) : null;
        if (allowedKeys !== null) {
          const nextKeys = (listData?.listKeys || []).filter((row) => allowedKeys.has(String(row.key || row.id || '')));
          if (nextKeys.length > 0 && !allowedKeys.has(String(listData.listKey || listKey))) {
            listKey = String(nextKeys[0].key || nextKeys[0].id || listKey);
            listData = await dataSource.listDataLists(listKey);
          }
          listData = { ...(listData || {}), listKeys: nextKeys };
          if (nextKeys.length === 0) {
            renderAppEmpty();
            return;
          }
        }
        listKey = listData.listKey || listKey;
        renderActions();
        renderLists();
      } else if (tab === 'resources') {
        renderResources();
      } else if (tab === 'sla') {
        const data = await tinyTicketsDataSource.listSlaLevels();
        slaRows = data.levels || [];
        renderSla();
      } else if (tab === 'approvals') {
        changesData = await dataSource.listDataChanges();
        renderApprovals();
      } else if (tab === 'log') {
        logData = await dataSource.getDataManagementLog();
        renderLog();
      } else if (tab === 'catalogue') {
        catalogueData = await tinyTicketsDataSource.getServiceCatalog({}, true);
        renderCatalogue();
      } else {
        categoryData = await dataSource.listCategories(objectType);
        renderCategories();
      }
    } catch (e) {
      host.innerHTML = `${tabsHtml()}${pageErrorHtml(e, t('pages.categories.unableLoad'))}`;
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
      title: item ? t('pages.categories.editCatalogueTitle', { name: item.name }) : t('pages.categories.addCatalogueTitle'),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<form data-catalogue-form><div class="alert alert-danger small d-none" data-cat-error role="alert"></div>
        <div class="row g-2">
          <div class="col-md-6"><label class="form-label small" for="cat-name">${escapeHtml(t('pages.categories.fieldName'))}</label><input class="form-control" id="cat-name" name="name" required value="${escapeHtml(v.name)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-code">${escapeHtml(t('pages.categories.fieldCode'))}</label><input class="form-control tt-mono" id="cat-code" name="code" placeholder="${escapeHtml(t('pages.categories.placeholderCode'))}" value="${escapeHtml(v.code)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-category">${escapeHtml(t('pages.categories.fieldCategory'))}</label><select class="form-select" id="cat-category" name="category">${(() => { const cats = store.state.meta?.serviceCatalogCategories || []; const opts = cats.length ? cats : [{ id: 'other', label: t('pages.categories.optionOther') }]; const hasCurrent = opts.some((c) => String(c.id) === String(v.category)); return [...opts.map((c) => `<option value="${escapeHtml(c.id)}"${String(c.id) === String(v.category) ? ' selected' : ''}>${escapeHtml(c.label || c.id)}</option>`), ...(hasCurrent ? [] : [`<option value="${escapeHtml(v.category || 'other')}" selected>${escapeHtml(v.category || 'other')}</option>`])].join(''); })()}</select></div>
          <div class="col-12"><label class="form-label small" for="cat-description">${escapeHtml(t('pages.categories.fieldDescription'))}</label><textarea class="form-control" id="cat-description" name="description" rows="2">${escapeHtml(v.description)}</textarea></div>
          <div class="col-md-2"><label class="form-label small" for="cat-icon">${escapeHtml(t('pages.categories.fieldIcon'))}</label><input class="form-control" id="cat-icon" name="icon" value="${escapeHtml(v.icon)}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-color">${escapeHtml(t('pages.categories.fieldColour'))}</label><input class="form-control" id="cat-color" name="color" value="${escapeHtml(v.color)}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-visibility">${escapeHtml(t('pages.categories.fieldVisibility'))}</label><select class="form-select" id="cat-visibility" name="visibility">${['public','internal','hidden'].map((x)=>`<option value="${x}"${v.visibility===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-2"><label class="form-label small" for="cat-sort">${escapeHtml(t('pages.categories.fieldSortOrder'))}</label><input class="form-control" type="number" id="cat-sort" name="sortOrder" value="${escapeHtml(String(v.sortOrder))}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-priority">${escapeHtml(t('pages.categories.fieldDefaultPriority'))}</label><select class="form-select" id="cat-priority" name="defaultPriority">${['low','medium','high'].map((x)=>`<option value="${x}"${v.defaultPriority===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-2"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" id="cat-active" name="active"${v.active?' checked':''}><label class="form-check-label" for="cat-active">${escapeHtml(t('pages.categories.optionActive'))}</label></div></div>
          <div class="col-md-4"><label class="form-label small" for="cat-group">${escapeHtml(t('pages.categories.fieldSupportQueue'))}</label><select class="form-select" id="cat-group" name="supportGroupId" required><option value="">${escapeHtml(t('pages.categories.selectSupportQueue'))}</option>${groups.map((g)=>`<option value="${escapeHtml(g.id)}"${v.supportGroupId===g.id?' selected':''}>${escapeHtml(g.name)}</option>`).join('')}</select><div class="form-text">${escapeHtml(t('pages.categories.supportQueueHelp'))}</div></div>
          <div class="col-md-4"><label class="form-label small" for="cat-owner">${escapeHtml(t('pages.categories.fieldOwner'))}</label><select class="form-select" id="cat-owner" name="ownerId"><option value="">${escapeHtml(t('pages.categories.optionNoOwner'))}</option>${users.map((u)=>`<option value="${escapeHtml(u.id)}"${v.ownerId===u.id?' selected':''}>${escapeHtml(u.name || u.label || u.id)}</option>`).join('')}</select></div>
          <div class="col-md-2"><label class="form-label small" for="cat-cost">${escapeHtml(t('pages.categories.fieldCost'))}</label><input class="form-control" type="number" step="0.01" id="cat-cost" name="cost" value="${escapeHtml(String(v.cost))}"></div>
          <div class="col-md-2"><label class="form-label small" for="cat-currency">${escapeHtml(t('pages.categories.fieldCurrency'))}</label><input class="form-control" id="cat-currency" name="currency" placeholder="GBP / EUR / USD" maxlength="3" value="${escapeHtml(v.currency)}"><div class="form-text">${escapeHtml(t('pages.categories.currencyHelp'))}</div></div>
          <div class="col-md-3"><label class="form-label small" for="cat-approval">${escapeHtml(t('pages.categories.fieldApprovalRequired'))}</label><select class="form-select" id="cat-approval" name="approvalRequired"><option value="0"${!v.approvalRequired?' selected':''}>${escapeHtml(t('pages.categories.optionNo'))}</option><option value="1"${v.approvalRequired?' selected':''}>${escapeHtml(t('pages.categories.optionYes'))}</option></select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-approver">${escapeHtml(t('pages.categories.fieldApproverType'))}</label><select class="form-select" id="cat-approver" name="approverType">${['none','manager','owner','service_request_manager'].map((x)=>`<option value="${x}"${v.approverType===x?' selected':''}>${x}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-threshold">${escapeHtml(t('pages.categories.fieldApprovalThreshold'))}</label><input class="form-control" type="number" step="0.01" id="cat-threshold" name="approvalThresholdCost" value="${escapeHtml(String(v.approvalThresholdCost))}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-duration">${escapeHtml(t('pages.categories.fieldFulfilmentMinutes'))}</label><input class="form-control" type="number" id="cat-duration" name="fulfilmentDurationMinutes" value="${escapeHtml(String(v.fulfilmentDurationMinutes))}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-billing">${escapeHtml(t('pages.categories.fieldBillingModel'))}</label><select class="form-select" id="cat-billing" name="billingModel">${['one_time','subscription'].map((x)=>`<option value="${x}"${v.billingModel===x?' selected':''}>${escapeHtml(t(x === 'subscription' ? 'pages.categories.optionSubscription' : 'pages.categories.optionOneTime'))}</option>`).join('')}</select></div>
          <div class="col-md-3"><label class="form-label small" for="cat-quantity-field">${escapeHtml(t('pages.categories.fieldQuantityField'))}</label><input class="form-control" id="cat-quantity-field" name="quantityField" placeholder="${escapeHtml(t('pages.categories.placeholderQuantityField'))}" value="${escapeHtml(v.quantityField)}"><div class="form-text">${escapeHtml(t('pages.categories.quantityFieldHelp'))}</div></div>
          <div class="col-md-3"><label class="form-label small" for="cat-product-key">${escapeHtml(t('pages.categories.fieldProductKey'))}</label><input class="form-control tt-mono" id="cat-product-key" name="productKey" placeholder="${escapeHtml(t('pages.categories.placeholderProductKey'))}" value="${escapeHtml(v.productKey)}"></div>
          <div class="col-md-3"><label class="form-label small" for="cat-removal-item">${escapeHtml(t('pages.categories.fieldRemovalItem'))}</label><select class="form-select" id="cat-removal-item" name="removalCatalogItemId"><option value="">${escapeHtml(t('pages.categories.optionNone'))}</option>${(catalogueData?.items || []).filter((row) => row.id !== item?.id).map((row) => `<option value="${escapeHtml(row.id)}"${v.removalCatalogItemId === row.id ? ' selected' : ''}>${escapeHtml(row.name)}</option>`).join('')}${v.removalCatalogItemId && !(catalogueData?.items || []).some((row) => row.id === v.removalCatalogItemId) ? `<option value="${escapeHtml(v.removalCatalogItemId)}" selected>${escapeHtml(v.removalCatalogItemId)}</option>` : ''}</select></div>
          <div class="col-md-6"><label class="form-label small" for="cat-pricing">${escapeHtml(t('pages.categories.fieldPricing'))}</label><textarea class="form-control tt-mono" id="cat-pricing" name="pricing" rows="3">${escapeHtml(v.pricing)}</textarea><div class="form-text">${escapeHtml(t('pages.categories.pricingHelp'))}</div></div>
          <div class="col-md-6"><label class="form-label small" for="cat-hooks">${escapeHtml(t('pages.categories.fieldHooks'))}</label><textarea class="form-control tt-mono" id="cat-hooks" name="hooks" rows="3">${escapeHtml(v.hooks)}</textarea><div class="form-text">${escapeHtml(t('pages.categories.hooksHelp'))}</div></div>
          <div class="col-md-6"><label class="form-label small" for="cat-change-template">${escapeHtml(t('pages.categories.fieldChangeTemplate'))}</label><input class="form-control" id="cat-change-template" name="linkedChangeTemplateId" value="${escapeHtml(v.linkedChangeTemplateId)}"></div>
          <div class="col-md-6"><label class="form-label small" for="cat-knowledge">${escapeHtml(t('pages.categories.fieldKnowledge'))}</label><input class="form-control" id="cat-knowledge" name="referenceKnowledgeArticleId" value="${escapeHtml(v.referenceKnowledgeArticleId)}"></div>
          <div class="col-md-6"><label class="form-label small" for="cat-checklist">${escapeHtml(t('pages.categories.fieldChecklist'))}</label><textarea class="form-control" id="cat-checklist" name="fulfilmentChecklist" rows="4">${escapeHtml(v.fulfilmentChecklist)}</textarea></div>
          <div class="col-md-6"><label class="form-label small" for="cat-eligibility">${escapeHtml(t('pages.categories.fieldEligibility'))}</label><textarea class="form-control tt-mono" id="cat-eligibility" name="eligibility" rows="4">${escapeHtml(v.eligibility)}</textarea><div class="form-text">${escapeHtml(t('pages.categories.eligibilityHelp'))}</div></div>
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
              <div class="form-text">${escapeHtml(t('pages.categories.fieldsJsonHelp'))}</div>
            </details>
          </div>
        </div></form>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-catalogue><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.categories.submitCatalogueButton'))}</button>`,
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
        title: name ? `${t('catalogue.fields.title')} - ${name}` : t('catalogue.fields.title'),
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
        errorEl.textContent = t('pages.categories.invalidJsonError');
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
        errorEl.textContent = t('pages.categories.supportQueueRequiredError');
        errorEl.classList.remove('d-none');
        return;
      }
      const save = modal.el.querySelector('[data-save-catalogue]');
      save.disabled = true;
      try {
        const saved = item ? await tinyTicketsDataSource.updateServiceCatalogItem(item.id, payload) : await tinyTicketsDataSource.createServiceCatalogItem(payload);
        modal.hide();
        if (saved?.pending) toast(t('pages.categories.pendingCatalogueToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
        else { toast(t('pages.categories.savedCatalogueToast', { name: saved.name || payload.name }), { type: 'success', title: t('pages.categories.savedCatalogueTitle') }); await load(); }
      } catch (err) {
        const fields = err?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || err.message || t('pages.categories.saveCatalogueFailed');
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
        const created = await openFormModal({ title: t('pages.categories.actionAddCategory'), formName: 'category', values: { objectType }, submitLabel: t('pages.categories.submitCategory'), onSubmit: (v) => dataSource.createCategory(v) });
        if (created) {
          if (created.pending) toast(t('pages.categories.pendingCategoryToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { toast(t('pages.categories.createdCategoryToast', { label: created.label }), { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.createCategoryFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-cat') {
      try {
        const updated = await openFormModal({ title: t('pages.categories.editCategoryTitle'), formName: 'category', values: { objectType, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: t('pages.categories.submitCategoryChange'), onSubmit: (v) => dataSource.updateCategory(b.dataset.id, { label: v.label, description: v.description, active: true }) });
        if (updated) {
          if (updated.pending) toast(t('pages.categories.pendingCategoryToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { toast(t('pages.categories.updatedCategoryToast'), { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.updateCategoryFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'off-cat') {
      if (!(await confirmDialog({ title: t('pages.categories.deactivateCategoryTitle'), message: t('pages.categories.deactivateCategoryMessage'), confirmLabel: t('pages.categories.actionDeactivate'), variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateCategory(b.dataset.id);
        if (res?.pending) toast(t('pages.categories.pendingDeactivationToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
        else { toast(t('pages.categories.deactivatedCategoryToast'), { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || t('pages.categories.deactivateCategoryFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'add-list') {
      try {
        const isCategories = listKey === 'service_catalog_categories';
        const created = await openFormModal({ title: t('pages.categories.actionAddListEntry'), formName: 'data_list_item', values: { listKey, id: '', label: '', description: '', icon: isCategories ? 'bi-tag' : '', color: isCategories ? 'primary' : '', sortOrder: 100 }, submitLabel: t('pages.categories.submitListEntry'), onSubmit: (v) => dataSource.createDataListEntry(v) });
        if (created) {
          if (created.pending) toast(t('pages.categories.pendingListToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { listKey = created.listKey || listKey; toast(t('pages.categories.createdListToast', { label: created.label }), { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.createListFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-list') {
      try {
        const entry = (listData?.entries || []).find((row) => row.id === b.dataset.id) || {};
        const updated = await openFormModal({ title: t('pages.categories.editListTitle'), formName: 'data_list_item', values: { listKey, id: b.dataset.id, label: entry.label || '', description: entry.description || '', icon: entry.icon || '', color: entry.color || '', sortOrder: entry.sortOrder ?? 100 }, submitLabel: t('pages.categories.submitListChange'), onSubmit: (v) => dataSource.updateDataListEntry(listKey, b.dataset.id, { label: v.label, description: v.description, active: true, icon: v.icon || '', color: v.color || '', sortOrder: v.sortOrder ?? 100 }) });
        if (updated) {
          if (updated.pending) toast(t('pages.categories.pendingListToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { toast(t('pages.categories.updatedListToast'), { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.updateListFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'add-catalogue') {
      openCatalogueModal();
    } else if (b.dataset.action === 'edit-catalogue') {
      const item = (catalogueData?.items || []).find((x) => x.id === b.dataset.id);
      if (item) openCatalogueModal(item);
    } else if (b.dataset.action === 'off-catalogue') {
      if (!(await confirmDialog({ title: t('pages.categories.deactivateCatalogueTitle'), message: t('pages.categories.deactivateCatalogueMessage'), confirmLabel: t('pages.categories.actionDeactivate'), variant: 'danger' }))) return;
      try {
        const res = await tinyTicketsDataSource.deactivateServiceCatalogItem(b.dataset.id);
        if (res?.pending) toast(t('pages.categories.pendingCatalogueDeactivationToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
        else { toast(t('pages.categories.deactivatedCatalogueToast'), { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || t('pages.categories.deactivateCatalogueFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'off-list') {
      if (!(await confirmDialog({ title: t('pages.categories.deactivateListTitle'), message: t('pages.categories.deactivateListMessage'), confirmLabel: t('pages.categories.actionDeactivate'), variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateDataListEntry(listKey, b.dataset.id);
        if (res?.pending) toast(t('pages.categories.pendingDeactivationToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
        else { toast(t('pages.categories.deactivatedListToast'), { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || t('pages.categories.deactivateListFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'add-sla-environment') {
      try {
        const created = await openFormModal({ title: t('pages.categories.addSlaEnvironmentTitle'), formName: 'data_list_item', values: { listKey: 'environments', id: '', label: '', description: 'Deployment environment', icon: '', color: '', sortOrder: 100 }, submitLabel: t('pages.categories.addSlaEnvironmentSubmit'), onSubmit: (v) => dataSource.createDataListEntry({ ...v, listKey: 'environments' }) });
        if (created) {
          if (created.pending) toast(t('pages.categories.pendingListToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { toast(t('pages.categories.createdSlaEnvironmentToast', { label: created.label || created.id || '' }), { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.createListFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-sla') {
      const row = slaRows.find(x => x.id === b.dataset.id); if (!row) return;
      try {
        const updated = await openFormModal({ title: t('pages.categories.editSlaTitle', { name: row.name }), formName: 'sla_level', values: { name: row.name, responseMinutes: row.responseMinutes, resolutionMinutes: row.resolutionMinutes, availabilityTarget: row.availabilityTarget || '' }, submitLabel: t('pages.categories.submitSlaChange'), onSubmit: (v) => tinyTicketsDataSource.updateSlaLevel(row.id, v) });
        if (updated) {
          if (updated.pending) toast(t('pages.categories.pendingSlaToast'), { type: 'info', title: t('pages.categories.pendingTitle'), delay: 6000 });
          else { toast(t('pages.categories.savedSlaToast'), { type: 'success' }); slaRows = slaRows.map(x => x.id === updated.id ? updated : x); await load(); }
        }
      } catch (err) { toast(err.message || t('pages.categories.saveSlaFailed'), { type: 'danger' }); }
    } else if (b.dataset.action === 'approve-change') {
      try {
        await dataSource.approveDataChange(b.dataset.id, { note: 'Approved' });
        toast(t('pages.categories.approvedToast'), { type: 'success', title: t('pages.categories.statusApproved') });
        await load();
      } catch (err) {
        const fields = err?.fields || {};
        toast(Object.values(fields)[0] || err.message || t('pages.categories.approveFailed'), { type: 'danger' });
      }
    } else if (b.dataset.action === 'reject-change') {
      const change = (changesData?.changes || []).find(x => x.id === b.dataset.id);
      const modal = openModal({
        title: t('pages.categories.rejectTitle'),
        bodyHtml: `<div class="alert alert-danger small d-none" data-reject-error role="alert"></div><p class="small text-body-secondary">${escapeHtml(change?.summary || t('pages.categories.fallbackChangeSummary'))}</p><label class="form-label fw-semibold" for="reject-note">${escapeHtml(t('pages.categories.fieldReason'))}</label><textarea class="form-control" id="reject-note" rows="3" placeholder="${escapeHtml(t('pages.categories.rejectNotePlaceholder'))}"></textarea>`,
        footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-danger" data-confirm-reject>${escapeHtml(t('pages.categories.rejectConfirmButton'))}</button>`,
      });
      modal.el.querySelector('[data-confirm-reject]').addEventListener('click', async () => {
        const errorEl = modal.el.querySelector('[data-reject-error]');
        errorEl.classList.add('d-none');
        try {
          await dataSource.rejectDataChange(b.dataset.id, { note: modal.el.querySelector('#reject-note').value.trim() });
          modal.hide();
          toast(t('pages.categories.rejectedToast'), { type: 'success' });
          await load();
        } catch (err) {
          const fields = err?.fields || {};
          errorEl.textContent = Object.values(fields)[0] || err.message || t('pages.categories.rejectFailed');
          errorEl.classList.remove('d-none');
        }
      });
      modal.show();
    }
  });

  shell.app.addEventListener('change', async (e) => {
    if (e.target.id === 'cat-type') { objectType = e.target.value; await load(); }
    if (e.target.id === 'list-key') { listKey = e.target.value; await load(); }
    if (e.target.id === 'log-area') { logArea = e.target.value; renderLog(); }
    if (e.target.id === 'log-event') { logEvent = e.target.value; renderLog(); }
  });
  shell.app.addEventListener('input', (e) => {
    if (e.target.id !== 'log-search') return;
    const cursor = e.target.selectionStart;
    logSearch = e.target.value;
    renderLog();
    const next = host.querySelector('#log-search');
    if (next) {
      next.focus();
      try { next.setSelectionRange(cursor, cursor); } catch (error) { /* non-text input */ }
    }
  });
}
