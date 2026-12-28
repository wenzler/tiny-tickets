/**
 * Plugin-app navigation chrome (Option B): a slim application rail swaps the
 * whole context sidebar between Tiny Tickets and enabled workspace plugins.
 * Plugin routes show the plugin's own sidebar tree; Tiny Tickets entries stay
 * hidden behind the rail's Tiny Tickets icon.
 */
import { store } from '../core/store.js';
import { escapeHtml, badge } from '../core/dom.js';
import { activePluginForPath, appEnabled } from '../modules/index.js';
import { WORK_PLAZA_TAB_ROUTES, workPlazaPath } from '../modules/work-plaza.js';
import { applyResolvedNavActive } from '../config/navigation.js';
import { hasCapability, canOperation } from '../core/authorization.js';
import { appNavigation, getAppGate } from '../core/gatekeeping.js';
import { t, tOptional } from '../i18n/messages.js';

const PRIMARY_ACTION_LABEL_KEYS = {
  'new-incident': 'shell.defaultNewIncident',
  'new-project': 'pages.projects.newProject',
  'new-drawer': 'pages.drawer.newDrawer',
  'new-document': 'pages.drawer.newDocument',
  'new-lead': 'pages.saleSail.newLead',
};

export function primaryActionLabel(action) {
  if (!action) return '';
  const key = action.labelKey || PRIMARY_ACTION_LABEL_KEYS[action.id] || '';
  const translated = key ? tOptional(key) : null;
  return translated ?? String(action.label || '');
}

const TT_RAIL = {
  id: 'tiny_tickets',
  label: 'Tiny Tickets',
  shortLabel: 'TT',
  icon: 'bi-ticket-perforated-fill',
  route: '/dashboard',
};

function pluginEntryFromManifest(id, plugin) {
  if (!plugin) return null;
  return {
    id: plugin.id || id,
    label: plugin.label || plugin.brand || id,
    brand: plugin.brand || plugin.label || id,
    shortLabel: plugin.railShortLabel || (plugin.brand || plugin.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase(),
    icon: plugin.railIcon || 'bi-puzzle',
    route: plugin.entryRoute || '/projects',
    description: plugin.description || '',
    sidebarNote: plugin.sidebarNote || t('ui.pluginSidebar.workspacePlugin'),
    primaryAction: plugin.primaryAction || null,
  };
}

function pluginEntries(meta = store.state.meta) {
  const available = meta?.workspacePlugins?.available || {};
  const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : [];
  const entries = [];
  for (const id of enabled) {
    const plugin = available[id];
    if (!plugin || plugin.enabled === false || id === 'tiny_tickets') continue;
    if (plugin.frontend?.mode === 'remote' || plugin.standaloneDeployment?.mode === 'remote') continue;
    const entry = pluginEntryFromManifest(id, plugin);
    if (entry) entries.push(entry);
  }
  return entries;
}

export function enabledPluginEntries(meta = store.state.meta) {
  return pluginEntries(meta);
}

export function pluginById(pluginId, meta = store.state.meta, { includeDisabled = false } = {}) {
  const enabledEntry = pluginEntries(meta).find((plugin) => plugin.id === pluginId);
  if (enabledEntry || !includeDisabled) return enabledEntry || null;
  const plugin = meta?.workspacePlugins?.available?.[pluginId];
  return plugin ? pluginEntryFromManifest(pluginId, plugin) : null;
}

const SETUP_RAIL = {
  id: 'platform',
  labelKey: 'shell.administration',
  icon: 'bi-gear-wide-connected',
  route: '/admin/overview',
};

export function renderAppRail(path, meta = store.state.meta, forcedPluginId = '') {
  const plugins = pluginEntries(meta);
  const activePlugin = activePluginForPath(path, meta) || forcedPluginId || null;
  const setupActive = path === '/admin' || path.startsWith('/admin/');
  const ttEnabled = appEnabled('tiny_tickets', meta);
  const ttMeta = meta?.workspacePlugins?.available?.tiny_tickets || {};
  const ttItem = {
    ...TT_RAIL,
    label: ttMeta.label || TT_RAIL.label,
    shortLabel: ttMeta.railShortLabel || TT_RAIL.shortLabel,
    icon: ttMeta.railIcon || TT_RAIL.icon,
    route: ttMeta.entryRoute || TT_RAIL.route,
    active: activePlugin === null && !setupActive && ttEnabled,
  };
  const setupVisible = meta?.platform?.canAccessSetup !== false;
  const setupItem = {
    id: SETUP_RAIL.id,
    label: t(SETUP_RAIL.labelKey),
    icon: SETUP_RAIL.icon,
    route: SETUP_RAIL.route,
    active: setupActive,
    setup: true,
  };
  const items = [
    ...(ttEnabled ? [ttItem] : []),
    ...plugins.map((plugin) => ({ ...plugin, active: activePlugin === plugin.id })),
    ...(setupVisible ? [setupItem] : []),
  ];
  return `<nav class="tt-app-rail" aria-label="${escapeHtml(t('ui.pluginSidebar.applicationsAria'))}">
    ${items.map((item) => `<a class="tt-app-rail-link${item.active ? ' active' : ''}${item.setup ? ' tt-app-rail-setup' : ''}" href="#${escapeHtml(item.route)}" title="${escapeHtml(item.label)}" aria-label="${escapeHtml(item.label)}"${item.active ? ' aria-current="true"' : ''}>
      <span class="tt-app-rail-icon"><i class="bi ${escapeHtml(item.icon)}" aria-hidden="true"></i></span>
      ${item.shortLabel ? `<span class="tt-app-rail-code">${escapeHtml(item.shortLabel)}</span>` : ''}
    </a>`).join('')}
  </nav>`;
}

function canUsePrimaryAction(action, meta) {
  if (!action) return false;
  if (action.id === 'new-project') {
    const projectPermissions = meta?.projectPermissions;
    if (projectPermissions) {
      return canOperation('project', 'create', projectPermissions, { capabilityFallback: ['app:scope_crepe:projects.manage'] });
    }
  }
  if (action.id === 'new-document' && meta?.drawerPermissions) {
    return canOperation('drawer', 'edit_any', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] });
  }
  if (action.id === 'new-drawer' && meta?.drawerPermissions) {
    return canOperation('drawer', 'manage_drawers', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
  }
  return !action.permission || hasCapability(action.permission);
}

export function pluginSidebarHeadHtml(plugin, tenant, meta = store.state.meta) {
  const action = plugin.primaryAction;
  const actionLabel = primaryActionLabel(action);
  const actionHtml = canUsePrimaryAction(action, meta)
    ? `<a class="btn btn-primary tt-new-btn" href="#${escapeHtml(action.href)}" data-plugin-primary-action="${escapeHtml(action.id)}" title="${escapeHtml(actionLabel)}"><i class="bi ${escapeHtml(action.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(actionLabel)}</span></a>`
    : '';
  return `<div class="tt-sidebar-head tt-plugin-sidebar-head">
    <a class="tt-brand" href="#${escapeHtml(plugin.route)}" aria-label="${escapeHtml(t('ui.pluginSidebar.brandOverview', { brand: plugin.brand }))}">
      <span class="tt-brand-mark tt-plugin-brand-mark"><i class="bi ${escapeHtml(plugin.icon)}" aria-hidden="true"></i></span>
      <span class="tt-brand-text">
        <span class="tt-brand-name">${escapeHtml(plugin.brand)}</span>
        <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
      </span>
    </a>
    ${actionHtml}
  </div>`;
}

const PLUGIN_NOTE_KEYS = {
  tiny_tickets: 'ui.pluginSidebar.noteTinyTickets',
  scope_crepe: 'ui.pluginSidebar.noteProjects',
  doc_drawer: 'ui.pluginSidebar.noteDocDrawer',
  sale_sail: 'ui.pluginSidebar.noteSaleSail',
  skywriter: 'ui.pluginSidebar.noteSkywriter',
  governance: 'ui.pluginSidebar.noteGovernance',
};

export function pluginSidebarNoteLabel(plugin) {
  const id = String(plugin?.id || '');
  const key = plugin?.sidebarNoteKey || PLUGIN_NOTE_KEYS[id] || '';
  const translated = key ? tOptional(key) : null;
  return translated ?? String(plugin?.sidebarNote || '');
}

export function pluginSidebarFootHtml(plugin, meta = store.state.meta) {
  return `<div class="tt-sidebar-foot">
    <div class="tt-sidebar-note">
      <i class="bi bi-puzzle" aria-hidden="true"></i>
      <span>${escapeHtml(pluginSidebarNoteLabel(plugin))}<br><span class="text-body-secondary">${escapeHtml(t('ui.pluginSidebar.workspacePluginNote'))}</span></span>
    </div>
  </div>`;
}

export function pluginSidebarPlaceholderHtml(plugin = null) {
  const label = plugin?.brand || plugin?.label || '';
  const note = label
    ? t('ui.pluginSidebar.loadingNamed', { label })
    : t('ui.pluginSidebar.loading');
  return `<div class="tt-sidebar-loading" data-plugin-sidebar-loading>
    <div class="tt-skeleton mb-2"></div>
    <div class="tt-skeleton mb-2" style="width:82%"></div>
    <div class="tt-skeleton mb-2" style="width:68%"></div>
    <div class="tt-sidebar-loading-note">${escapeHtml(note)}</div>
  </div>`;
}

function normalizedProjects(projects) {
  return (Array.isArray(projects) ? projects : []).map((project) => ({
    id: String(project.id || ''),
    key: project.key || '',
    name: project.name || project.label || '',
  })).filter((project) => project.id !== '');
}

function projectLink(href, label, iconName, active) {
  return `<a class="tt-tree-link${active ? ' active' : ''}" href="${href}"${active ? ' aria-current="page"' : ''}><i class="bi ${iconName}" aria-hidden="true"></i><span>${escapeHtml(label)}</span></a>`;
}

function treeRootSwitcherHtml({ icon, key, name, items, ariaLabel }) {
  const menu = items.length
    ? items.map((item) => `<a class="tt-tree-link${item.current ? ' is-current' : ''}" href="${item.href}"${item.current ? ' aria-current="true"' : ''}><span class="tt-tree-mini-key">${escapeHtml(item.key || '')}</span><span>${escapeHtml(item.name || '')}</span></a>`).join('')
    : `<span class="tt-tree-empty">${escapeHtml(t('ui.pluginSidebar.noItemsYet'))}</span>`;
  return `<details class="tt-tree-switcher" data-tree-root-switcher>
    <summary class="tt-tree-switcher-toggle" aria-label="${escapeHtml(ariaLabel)}">
      <i class="bi ${escapeHtml(icon)} tt-tree-switcher-icon" aria-hidden="true"></i>
      <span class="tt-tree-switcher-text"><span class="tt-tree-project-key">${escapeHtml(key || '')}</span><span class="tt-tree-project-name">${escapeHtml(name || '')}</span></span>
      <i class="bi bi-chevron-down tt-tree-switcher-caret" aria-hidden="true"></i>
    </summary>
    <div class="tt-tree-switcher-menu">${menu}</div>
  </details>`;
}

/**
 * Render the project tree body for the plugin sidebar. Pages call
 * renderProjectSidebar() once the project has loaded.
 */
export function projectSidebarBodyHtml({
  project, active = 'overview', sprint = null, ceremonyId = '', projects = [], recordCount = null,
}) {
  const id = encodeURIComponent(project.id);
  const base = `#/projects/${id}`;
  const supportsSprints = project.type === 'scrum';
  const switcherItems = [
    { id: project.id, key: project.key || '', name: project.name || '', current: true, href: `#/projects/${id}` },
    ...normalizedProjects(projects).filter((p) => p.id !== project.id).map((p) => ({ ...p, current: false, href: `#/projects/${encodeURIComponent(p.id)}` })),
  ];
  const sprintBase = (ceremony) => `${base}/ceremonies?ceremonyId=${encodeURIComponent(ceremony)}${sprint?.id ? `&sprintId=${encodeURIComponent(sprint.id)}` : ''}`;
  const projectLinks = [
    { key: 'overview', href: base, label: t('shell.overview'), icon: 'bi-speedometer2' },
    { key: 'roadmap', href: `#/roadmap?projectId=${id}`, label: t('ui.pluginSidebar.roadmap'), icon: 'bi-signpost-split' },
    { key: 'backlog', href: `${base}/backlog`, label: t('ui.pluginSidebar.backlogAndEpics'), icon: 'bi-list-task' },
  ];
  if (!supportsSprints) projectLinks.push({ key: 'board', href: `${base}/board`, label: t('ui.pluginSidebar.board'), icon: 'bi-kanban' });
  if (project.governanceFramework === 'prince2') projectLinks.push({ key: 'prince2', href: `${base}/prince2`, label: t('ui.pluginSidebar.prince2Governance'), icon: 'bi-shield-check' });
  let ceremonyLinks = [];
  if (supportsSprints) {
    if (sprint) {
      ceremonyLinks = [
        { key: 'sprint-items', href: `#/sprints/${encodeURIComponent(sprint.id)}/review`, label: t('ui.pluginSidebar.items'), icon: 'bi-list-check' },
        { key: 'board', href: `${base}/board`, label: t('ui.pluginSidebar.board'), icon: 'bi-kanban' },
      ];
    }
    const specialActive = (ceremonyKey, pageKey) => active === pageKey || (active === 'ceremonies' && ceremonyId === ceremonyKey);
    ceremonyLinks.push(
      { href: sprintBase('sprint_planning'), label: t('ui.pluginSidebar.planning'), icon: 'bi-calendar2-range', active: active === 'planning' || specialActive('sprint_planning', '__none') },
      { href: `${base}/standup`, label: t('ui.pluginSidebar.standup'), icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('sprint_review'), label: t('ui.pluginSidebar.review'), icon: 'bi-clipboard-check', active: specialActive('sprint_review', '__none') },
      { href: sprintBase('retrospective'), label: t('ui.pluginSidebar.retrospective'), icon: 'bi-arrow-repeat', active: specialActive('retrospective', '__none') },
    );
  } else if (project.type === 'kanban') {
    ceremonyLinks = [
      { href: `${base}/standup`, label: t('ui.pluginSidebar.standup'), icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('flow_review'), label: t('ui.pluginSidebar.flowReview'), icon: 'bi-graph-up-arrow', active: active === 'ceremonies' && ceremonyId === 'flow_review' },
      { href: sprintBase('retrospective'), label: t('ui.pluginSidebar.retrospective'), icon: 'bi-arrow-repeat', active: active === 'ceremonies' && ceremonyId === 'retrospective' },
    ];
  } else {
    ceremonyLinks = [
      { href: `${base}/standup`, label: t('ui.pluginSidebar.standup'), icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('phase_gate'), label: t('ui.pluginSidebar.phaseGate'), icon: 'bi-shield-check', active: active === 'ceremonies' && ceremonyId === 'phase_gate' },
      { href: sprintBase('lessons_learned'), label: t('ui.pluginSidebar.lessonsLearned'), icon: 'bi-journal-text', active: active === 'ceremonies' && ceremonyId === 'lessons_learned' },
    ];
  }
  const ceremonyLinkHtml = (link) => projectLink(link.href, link.label, link.icon, Boolean(link.active ?? (active === link.key)));
  const recordsHref = `${base}/ceremonies/records`;
  const recordsLabel = t('ui.pluginSidebar.ceremonyRecords') + (recordCount !== null ? ` (${recordCount})` : '');
  const projectGroup = projectLinks.map((link) => projectLink(link.href, link.label, link.icon, active === link.key)).join('')
    + (supportsSprints ? projectLink(`${base}/planning`, t('ui.pluginSidebar.sprints'), 'bi-calendar2-range', active === 'planning') : '');

  let sprintBranch = '';
  if (supportsSprints && sprint) {
    const itemLink = ceremonyLinks.filter((link) => ['sprint-items', 'board'].includes(link.key)).map(ceremonyLinkHtml).join('');
    const ceremonyBranch = ceremonyLinks.filter((link) => !['sprint-items', 'board'].includes(link.key)).map(ceremonyLinkHtml).join('')
      + projectLink(recordsHref, recordsLabel, 'bi-archive', active === 'records');
    sprintBranch = `<details class="tt-tree-details" open>
      <summary class="tt-tree-label">${escapeHtml(t('ui.pluginSidebar.sprint'))}</summary>
      <div class="tt-tree-sprint-name">${escapeHtml(sprint.name || t('ui.pluginSidebar.currentSprint'))}</div>
      <div class="tt-tree-links tt-tree-links-nested">${itemLink}</div>
      <details class="tt-tree-details tt-tree-details-nested" open>
        <summary class="tt-tree-label">${escapeHtml(t('ui.pluginSidebar.ceremonies'))}</summary>
        <div class="tt-tree-links tt-tree-links-nested">${ceremonyBranch}</div>
      </details>
    </details>`;
  } else {
    const leafLinks = ceremonyLinks.map(ceremonyLinkHtml).join('');
    sprintBranch = `<details class="tt-tree-details" open>
      <summary class="tt-tree-label">${escapeHtml(t('ui.pluginSidebar.ceremonies'))}</summary>
      <div class="tt-tree-links">${leafLinks}${projectLink(recordsHref, recordsLabel, 'bi-archive', active === 'records')}</div>
    </details>`;
  }
  const recordsInSprint = '';
  const navName = project.name || project.key || t('ui.pluginSidebar.project');
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.projectNavigation', { name: navName }))}">
    ${treeRootSwitcherHtml({ icon: 'bi-folder2-open', key: project.key || '', name: project.name || '', items: switcherItems, ariaLabel: t('ui.pluginSidebar.switchProject') })}
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2-open" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.project'))}</div>
      <div class="tt-tree-links">${projectGroup}</div>
    </div>
    ${sprintBranch}
    ${recordsInSprint ? `<div class="tt-tree-records">${recordsInSprint}</div>` : ''}
  </nav>`;
}

export function portfolioSidebarBodyHtml({ projects = [], active = 'projects', selectedProject = null } = {}) {
  if (selectedProject) {
    return projectSidebarBodyHtml({ project: selectedProject, active, projects });
  }
  const list = normalizedProjects(projects);
  const activeClass = active === 'projects' ? ' active' : '';
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.projectsNavigation'))}">
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.portfolio'))}</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link${activeClass}" href="#/projects"><i class="bi bi-kanban" aria-hidden="true"></i><span>${escapeHtml(t('nav.projects'))}</span></a>
        <a class="tt-tree-link${active === 'roadmap' ? ' active' : ''}" href="#/portfolio/roadmap"><i class="bi bi-signpost-split" aria-hidden="true"></i><span>${escapeHtml(t('ui.pluginSidebar.portfolioRoadmap'))}</span></a>
        <a class="tt-tree-link${active === 'report' ? ' active' : ''}" href="#/portfolio/report"><i class="bi bi-clipboard-data" aria-hidden="true"></i><span>${escapeHtml(t('ui.pluginSidebar.deliveryReport'))}</span></a>
      </div>
    </div>
    <details class="tt-tree-details" open>
      <summary class="tt-tree-label">${escapeHtml(t('nav.projects'))} <span class="tt-chip">${escapeHtml(String(list.length))}</span></summary>
      <div class="tt-tree-links">${list.map((p) => `<a class="tt-tree-link" href="#/projects/${encodeURIComponent(p.id)}"><span class="tt-tree-mini-key">${escapeHtml(p.key || '')}</span><span>${escapeHtml(p.name)}</span></a>`).join('') || `<span class="small text-body-secondary">${escapeHtml(t('ui.pluginSidebar.noProjectsYet'))}</span>`}</div>
    </details>
  </nav>`;
}

export function renderProjectSidebar(shell, project, active = 'overview', options = {}) {
  if (!shell?.sidebarBodyEl) return;
  const projects = options.projects || store.state.meta?.projects || [];
  shell.sidebarBodyEl.innerHTML = projectSidebarBodyHtml({ ...options, project, active, projects });
}

export function renderPortfolioSidebar(shell, projects = [], options = {}) {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = portfolioSidebarBodyHtml({ projects, ...options });
}


function drawerTreeHtml(nodes, activeNodeId, depth = 0) {
  if (!Array.isArray(nodes) || !nodes.length) return '';
  return nodes.map((node) => {
    const id = encodeURIComponent(node.id || '');
    if (node.type === 'folder') {
      const children = drawerTreeHtml(node.children || [], activeNodeId, depth + 1);
      return `<details class="tt-tree-details tt-drawer-folder"${children ? ' open' : ''}>
        <summary class="tt-tree-node tt-tree-folder"><i class="bi bi-folder2" aria-hidden="true"></i><span>${escapeHtml(node.title || t('ui.pluginSidebar.folder'))}</span></summary>
        <div class="tt-tree-links tt-tree-links-nested">${children || `<span class="tt-tree-empty">${escapeHtml(t('ui.pluginSidebar.emptyFolder'))}</span>`}</div>
      </details>`;
    }
    const isPage = node.type === 'page';
    const href = isPage ? `#/drawer/pages/${id}` : `#/drawer/files/${id}`;
    const icon = isPage ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down';
    const isDraft = isPage && (!node.publishedRevisionId || node.currentRevisionId !== node.publishedRevisionId);
    return `<a class="tt-tree-link tt-drawer-node${activeNodeId === node.id ? ' active' : ''}" href="${href}"${activeNodeId === node.id ? ' aria-current="page"' : ''}><i class="bi ${icon}" aria-hidden="true"></i><span>${escapeHtml(node.title || (isPage ? t('ui.pluginSidebar.untitled') : t('ui.pluginSidebar.file')))}</span>${isDraft ? `<span class="tt-tree-draft-dot" title="${escapeHtml(t('ui.pluginSidebar.unpublishedDraft'))}"></span>` : ''}</a>`;
  }).join('');
}

function drawerLibraryGroupHtml({ active = false } = {}) {
  return `<div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.library'))}</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link${active ? ' active' : ''}" href="#/drawer"${active ? ' aria-current="page"' : ''} data-drawer-nav="library"><i class="bi bi-journals" aria-hidden="true"></i><span>${escapeHtml(t('ui.pluginSidebar.library'))}</span></a>
        <span class="tt-tree-link tt-tree-link-disabled" aria-disabled="true" data-drawer-nav="bookmarks" data-drawer-bookmarks-inactive><i class="bi bi-bookmark" aria-hidden="true"></i><span>${escapeHtml(t('ui.pluginSidebar.bookmarks'))}</span></span>
      </div>
    </div>`;
}

function drawerIsMine(drawer) {
  if (!drawer || typeof drawer !== 'object') return false;
  if (drawer.isOwner === true || drawer.isMember === true) return true;
  if (drawer.isOwner === false || drawer.isMember === false) return false;
  return true;
}

export function drawerSidebarBodyHtml({ drawers = [], activeDrawerId = '', activeNodeId = '', view = 'home' } = {}) {
  const list = Array.isArray(drawers) ? drawers : [];
  const activeDrawer = list.find((drawer) => drawer.id === activeDrawerId) || null;
  const tree = activeDrawer ? drawerTreeHtml(activeDrawer.tree || [], activeNodeId) : '';
  const mine = list.filter(drawerIsMine);
  const switcherList = activeDrawer && !mine.some((drawer) => drawer.id === activeDrawer.id)
    ? [activeDrawer, ...mine]
    : mine;
  const switcherItems = switcherList.map((drawer) => ({
    key: drawer.key || '',
    name: drawer.name || t('ui.pluginSidebar.untitledDrawer'),
    href: `#/drawer/drawers/${encodeURIComponent(drawer.id || '')}`,
    current: drawer.id === activeDrawerId,
  }));
  const canEdit = (drawer) => Boolean(drawer && canOperation('drawer', 'edit', drawer, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] }) && !drawer.archived && drawer.storageStage !== 'stage1');
  if (!activeDrawer && !activeDrawerId) {
    const drawerLinks = mine.map((drawer) => `<a class="tt-tree-link" href="#/drawer/drawers/${encodeURIComponent(drawer.id || '')}" data-drawer-nav="drawer"><span class="tt-tree-mini-key">${escapeHtml(drawer.key || '')}</span><span>${escapeHtml(drawer.name || t('ui.pluginSidebar.untitledDrawer'))}</span></a>`).join('');
    return `<nav class="tt-plugin-tree tt-project-tree tt-drawer-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.docDrawerNavigation'))}" data-drawer-sidebar>
      ${drawerLibraryGroupHtml({ active: true })}
      <details class="tt-tree-details" open data-drawer-list>
        <summary class="tt-tree-label">${escapeHtml(t('ui.pluginSidebar.drawers'))} <span class="tt-chip">${escapeHtml(String(mine.length))}</span></summary>
        <div class="tt-tree-links">${drawerLinks || `<span class="small text-body-secondary">${escapeHtml(t('ui.pluginSidebar.noDrawersYet'))}</span>`}</div>
      </details>
    </nav>`;
  }
  const switchKey = activeDrawer ? (activeDrawer.key || '') : 'DOC DRAWER';
  const switchName = activeDrawer ? (activeDrawer.name || '') : t('ui.pluginSidebar.chooseDrawer');
  const mainHref = activeDrawer ? `#/drawer/drawers/${encodeURIComponent(activeDrawer.id || '')}` : '#/drawer';
  return `<nav class="tt-plugin-tree tt-project-tree tt-drawer-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.docDrawerNavigation'))}" data-drawer-sidebar>
    ${treeRootSwitcherHtml({ icon: 'bi-journal-richtext', key: switchKey, name: switchName, items: switcherItems, ariaLabel: t('ui.pluginSidebar.switchDrawer') })}
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.drawer'))}</div>
      <div class="tt-tree-links">
        ${activeDrawer ? `<a class="tt-tree-link${view === 'space' ? ' active' : ''}" href="${mainHref}"${view === 'space' ? ' aria-current="page"' : ''} data-drawer-main-page><i class="bi bi-journal-text" aria-hidden="true"></i><span>${escapeHtml(t('ui.pluginSidebar.drawerMainPage'))}</span></a>` : ''}
        ${canEdit(activeDrawer) ? `<a class="tt-tree-link" href="${mainHref}?new=document" data-drawer-sidebar-new-document><i class="bi bi-file-earmark-plus" aria-hidden="true"></i><span>${escapeHtml(t('pages.drawer.newDocument'))}</span></a>` : ''}
      </div>
    </div>
    ${tree ? `<div class="tt-tree-links tt-drawer-side-tree">${tree}</div>` : `<span class="tt-tree-empty">${escapeHtml(t('ui.pluginSidebar.noPagesOrFilesYet'))}</span>`}
  </nav>`;
}
export function renderDrawerSidebar(shell, payload = {}) {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = drawerSidebarBodyHtml(payload);
}

/**
 * Populate a plugin sidebar for error pages so it never stays on the loading
 * placeholder. Uses cached metadata project/drawer lists for a complete tree.
 */
function workPlazaSidebarBodyHtml({ active = 'offerings', path = '' } = {}) {
  const links = [
    { key: 'offerings', label: t('ui.pluginSidebar.offerings'), icon: 'bi-shop-window' },
    { key: 'requests', label: t('ui.pluginSidebar.myRequests'), icon: 'bi-cart-check' },
    { key: 'products', label: t('ui.pluginSidebar.myProducts'), icon: 'bi-box-seam' },
    { key: 'incidents', label: t('pages.tickets.titleMine'), icon: 'bi-ticket-perforated' },
    { key: 'approvals', label: t('ui.pluginSidebar.approvals'), icon: 'bi-check2-square' },
    { key: 'feedback', label: t('ui.pluginSidebar.feedback'), icon: 'bi-chat-heart' },
    { key: 'help', label: t('ui.pluginSidebar.help'), icon: 'bi-question-circle' },
  ].map((link) => ({
    ...link,
    href: `#${workPlazaPath(link.key)}`,
    match: workPlazaPath(link.key),
  }));
  const activePath = path || workPlazaPath(active);
  const resolved = applyResolvedNavActive(links, activePath);
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.workPlazaNavigation'))}" data-work-plaza-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-compass" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.selfService'))}</div>
      <div class="tt-tree-links">${resolved.map((link) => `<a class="tt-tree-link${link.active ? ' active' : ''}" href="${link.href}"${link.active ? ' aria-current="page"' : ''} data-work-plaza-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('')}</div>
    </div>
  </nav>`;
}

export function renderWorkPlazaSidebar(shell, active = 'offerings', path = '') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = workPlazaSidebarBodyHtml({ active, path });
}

/** Sale Sail CRM app navigation tree. */
export function saleSailSidebarBodyHtml({ active = 'overview', leadId = '', leadLabel = '' } = {}) {
  const canApprove = store.can('app:sale_sail:offers.approve');
  const groups = [
    { label: t('ui.pluginSidebar.pipeline'), icon: 'bi-briefcase', links: [
      { key: 'overview', href: '#/sale-sail', label: t('shell.overview'), icon: 'bi-speedometer2' },
      { key: 'campaigns', href: '#/sale-sail/campaigns', label: t('ui.pluginSidebar.campaigns'), icon: 'bi-megaphone' },
      { key: 'cold-calling', href: '#/sale-sail/cold-calling', label: t('ui.pluginSidebar.coldCalling'), icon: 'bi-telephone-outbound-fill' },
      { key: 'follow-ups', href: '#/sale-sail/follow-ups', label: t('ui.pluginSidebar.followUps'), icon: 'bi-calendar-week' },
      { key: 'leads', href: '#/sale-sail/leads', label: t('ui.pluginSidebar.leads'), icon: 'bi-person-lines-fill' },
      { key: 'pipeline', href: '#/sale-sail/pipeline', label: t('ui.pluginSidebar.opportunities'), icon: 'bi-graph-up-arrow' },
      { key: 'companies', href: '#/sale-sail/companies', label: t('ui.pluginSidebar.companiesContacts'), icon: 'bi-buildings' },
      { key: 'mail', href: '#/sale-sail/mail', label: t('ui.pluginSidebar.mail'), icon: 'bi-envelope-paper' },
      ...(canApprove ? [{ key: 'approvals', href: '#/sale-sail/approvals', label: t('ui.pluginSidebar.approvals'), icon: 'bi-check2-square' }] : []),
      { key: 'activities', href: '#/sale-sail/activities', label: t('ui.pluginSidebar.activities'), icon: 'bi-activity' },
    ] },
    { label: t('ui.pluginSidebar.tinyTicketsInsight'), icon: 'bi-ticket-perforated', links: [
      { key: 'customers', href: '#/sale-sail/customers', label: t('ui.pluginSidebar.tinyTicketsCustomers'), icon: 'bi-people-fill' },
      { key: 'reports', href: '#/sale-sail/reports', label: t('nav.reports'), icon: 'bi-clipboard-data' },
    ] },
  ];
  const linksHtml = (links) => links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-sale-sail-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('');
  const leads = Array.isArray(store.state.meta?.saleSailLeads) ? store.state.meta.saleSailLeads : [];
  const metaLead = leadId ? leads.find((lead) => String(lead.id ?? lead.value ?? '') === String(leadId)) : null;
  const resolvedLeadLabel = leadLabel || metaLead?.label || metaLead?.name || '';
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('ui.pluginSidebar.saleSailNavigation'))}" data-sale-sail-sidebar>
    ${groups.map((group) => `<div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi ${group.icon}" aria-hidden="true"></i>${escapeHtml(group.label)}</div>
      <div class="tt-tree-links">${linksHtml(group.links)}</div>
    </div>`).join('')}
    ${leadId ? `<div class="tt-tree-group" data-sale-sail-current-lead><div class="tt-tree-label"><i class="bi bi-list-check" aria-hidden="true"></i>${escapeHtml(t('ui.pluginSidebar.currentLead'))}</div><div class="tt-tree-links"><a class="tt-tree-link active" href="#/sale-sail/leads/${encodeURIComponent(leadId)}" aria-current="page"><i class="bi bi-person-vcard" aria-hidden="true"></i><span>${escapeHtml(resolvedLeadLabel || t('ui.pluginSidebar.leadDetails'))}</span></a></div></div>` : ''}
  </nav>`;
}

export function renderSaleSailSidebar(shell, active = 'overview', leadId = '', leadLabel = '') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = saleSailSidebarBodyHtml({ active, leadId, leadLabel });
}

const SKYWRITER_FALLBACK_GROUPS = [
  { key: 'fleet', labelKey: 'pages.skywriter.nav.fleet', icon: 'bi-hdd-rack', links: [
    { key: 'overview', href: '#/skywriter', labelKey: 'pages.skywriter.nav.overview', icon: 'bi-speedometer2' },
    { key: 'sites', href: '#/skywriter/sites', labelKey: 'pages.skywriter.nav.sites', icon: 'bi-geo-alt' },
    { key: 'site-cells', href: '#/skywriter/site-cells', labelKey: 'pages.skywriter.nav.siteCells', icon: 'bi-broadcast' },
    { key: 'hosts', href: '#/skywriter/hosts', labelKey: 'pages.skywriter.nav.hosts', icon: 'bi-hdd-rack' },
    { key: 'virtual-machines', href: '#/skywriter/virtual-machines', labelKey: 'pages.skywriter.nav.virtualMachines', icon: 'bi-pc-display' },
  ] },
  { key: 'resources', labelKey: 'pages.skywriter.nav.resources', icon: 'bi-boxes', links: [
    { key: 'storage', href: '#/skywriter/storage', labelKey: 'pages.skywriter.nav.storage', icon: 'bi-hdd-stack' },
    { key: 'networks', href: '#/skywriter/networks', labelKey: 'pages.skywriter.nav.networks', icon: 'bi-diagram-3' },
    { key: 'templates', href: '#/skywriter/templates', labelKey: 'pages.skywriter.nav.templates', icon: 'bi-file-earmark-richtext' },
    { key: 'images', href: '#/skywriter/images', labelKey: 'pages.skywriter.nav.images', icon: 'bi-disc' },
  ] },
  { key: 'operations', labelKey: 'pages.skywriter.nav.operationsGroup', icon: 'bi-arrow-repeat', links: [
    { key: 'operations', href: '#/skywriter/operations', labelKey: 'pages.skywriter.nav.operations', icon: 'bi-arrow-repeat' },
    { key: 'plans', href: '#/skywriter/plans', labelKey: 'pages.skywriter.nav.plans', icon: 'bi-diagram-3-fill' },
    { key: 'usage', href: '#/skywriter/usage', labelKey: 'pages.skywriter.nav.usage', icon: 'bi-bar-chart-line' },
    { key: 'billing', href: '#/skywriter/billing', labelKey: 'pages.skywriter.nav.billing', icon: 'bi-receipt' },
    { key: 'backups', href: '#/skywriter/backups', labelKey: 'pages.skywriter.nav.backups', icon: 'bi-cloud-arrow-up' },
    { key: 'recovery', href: '#/skywriter/recovery', labelKey: 'pages.skywriter.nav.recovery', icon: 'bi-life-preserver' },
    { key: 'upgrades', href: '#/skywriter/upgrades', labelKey: 'pages.skywriter.nav.upgrades', icon: 'bi-arrow-up-circle' },
    { key: 'healing', href: '#/skywriter/healing', labelKey: 'pages.skywriter.nav.healing', icon: 'bi-heart-pulse' },
    { key: 'alerts', href: '#/skywriter/alerts', labelKey: 'pages.skywriter.nav.alerts', icon: 'bi-bell' },
    { key: 'approvals', href: '#/skywriter/approvals', labelKey: 'pages.skywriter.nav.approvals', icon: 'bi-check2-square' },
    { key: 'audit-log', href: '#/skywriter/audit-log', labelKey: 'pages.skywriter.nav.auditLog', icon: 'bi-journal-check' },
  ] },
];

function gateLabel(labelKey, fallback) {
  const translated = labelKey ? tOptional(labelKey) : null;
  return translated ?? fallback;
}

/** Skywriter infrastructure control-plane navigation tree. */
export function skywriterSidebarBodyHtml({ active = 'overview', path = '' } = {}) {
  let groups = null;
  if (getAppGate('skywriter')) {
    const projected = appNavigation('skywriter') || [];
    groups = projected.map((group) => {
      let links = (group.links || []).map((link) => ({
        key: link.key,
        href: link.href || `#${link.match || link.route || ''}`,
        match: link.match || link.route || '',
        labelKey: link.labelKey || '',
        label: link.label || link.key,
        icon: link.icon || 'bi-square',
        view: link.view || null,
      }));
      links = path
        ? applyResolvedNavActive(links, path)
        : links.map((link) => ({ ...link, active: link.key === active }));
      return {
        key: group.id || group.key,
        labelKey: group.labelKey || '',
        label: group.label || group.id || '',
        icon: group.icon || 'bi-folder2',
        links,
      };
    }).filter((group) => group.links.length);
  } else {
    groups = SKYWRITER_FALLBACK_GROUPS.map((group) => ({
      ...group,
      links: group.links.map((link) => ({ ...link, active: link.key === active })),
    }));
  }
  const linksHtml = (links) => links.map((link) => `<a class="tt-tree-link${link.active ? ' active' : ''}" href="${escapeHtml(link.href)}"${link.active ? ' aria-current="page"' : ''} data-skywriter-nav="${escapeHtml(link.key)}"><i class="bi ${escapeHtml(link.icon)}" aria-hidden="true"></i><span>${escapeHtml(gateLabel(link.labelKey, link.label || link.key))}</span></a>`).join('');
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('pages.skywriter.nav.navigation'))}" data-skywriter-sidebar>
    ${groups.map((group) => `<div class="tt-tree-group" data-skywriter-nav-group="${escapeHtml(group.key)}">
      <div class="tt-tree-label"><i class="bi ${escapeHtml(group.icon)}" aria-hidden="true"></i>${escapeHtml(gateLabel(group.labelKey, group.label || group.key))}</div>
      <div class="tt-tree-links">${linksHtml(group.links)}</div>
    </div>`).join('')}
  </nav>`;
}

export function renderSkywriterSidebar(shell, active = 'overview', path = '') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = skywriterSidebarBodyHtml({ active, path });
}

/** Governance app navigation tree (used by the app and non-403 error pages). */
export function governanceSidebarBodyHtml({ active = 'lifecycle' } = {}) {
  const canViewGovernance = store.can('core:governance.view') || store.can('core:governance.manage') || store.can('core:governance.audit');
  const canUseCompliance = canViewGovernance || store.can('core:governance.risk.manage') || store.can('core:governance.review') || store.can('core:governance.approve') || store.can('core:governance.respond') || store.can('core:governance.respond.assigned');
  const canAuditLedger = store.can('core:governance.view') || store.can('core:governance.manage') || store.can('core:governance.risk.manage') || store.can('core:governance.review') || store.can('core:governance.approve') || store.can('core:governance.audit');
  const links = [
    ...(canViewGovernance ? [
      { key: 'lifecycle', href: '#/governance', label: t('pages.governance.tabLifecycle'), icon: 'bi-archive' },
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canUseCompliance && !canViewGovernance ? [
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canAuditLedger ? [
      { key: 'audit', href: '#/governance/audit', label: t('pages.governance.tabAudit'), icon: 'bi-journal-check' },
    ] : []),
    ...(store.can('core:governance.privacy.manage') ? [
      { key: 'privacy', href: '#/governance/privacy', label: t('pages.governance.tabPrivacy'), icon: 'bi-person-lock' },
    ] : []),
  ];
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('pages.governance.navigation'))}" data-governance-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.governance.title'))}</div>
      <div class="tt-tree-links">${links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-governance-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('')}</div>
    </div>
  </nav>`;
}

export function renderGovernanceSidebar(shell, active = 'lifecycle') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = governanceSidebarBodyHtml({ active });
}

export function hydratePluginSidebar(shell, path = '', pluginId = '') {
  if (!shell?.sidebarBodyEl) return false;
  const meta = store.state.meta || {};
  const id = pluginId || activePluginForPath(path, meta);
  if (!id) return false;
  if (!appEnabled(id, meta)) {
    shell.sidebarBodyEl.innerHTML = `<div class="tt-sidebar-loading-note p-3 text-body-secondary" data-plugin-sidebar-unavailable>${escapeHtml(t('errors.code.plugin_disabled'))}</div>`;
    return true;
  }
  if (id === 'scope_crepe') {
    const projects = Array.isArray(meta.projects) ? meta.projects : [];
    const portfolioActive = path.startsWith('/portfolio/report') ? 'report' : (path.startsWith('/portfolio/roadmap') || path.startsWith('/roadmap') ? 'roadmap' : 'projects');
    renderPortfolioSidebar(shell, projects, { active: portfolioActive });
    return true;
  }
  if (id === 'doc_drawer') {
    const drawers = Array.isArray(meta.drawers) ? meta.drawers : [];
    const match = /^\/drawer\/drawers\/([^/]+)/.exec(path);
    const activeDrawerId = match ? decodeURIComponent(match[1]) : '';
    renderDrawerSidebar(shell, { drawers, activeDrawerId, view: match ? 'space' : 'home' });
    return true;
  }
  if (id === 'governance') {
    const active = path.startsWith('/governance/audit') ? 'audit' : (path.startsWith('/governance/compliance') ? 'compliance' : (path.startsWith('/governance/services') ? 'services' : (path.startsWith('/governance/privacy') ? 'privacy' : 'lifecycle')));
    renderGovernanceSidebar(shell, active);
    return true;
  }
  if (id === 'work_plaza') {
    renderWorkPlazaSidebar(shell, 'offerings', path);
    return true;
  }
  if (id === 'skywriter') {
    let active = 'overview';
    if (path.startsWith('/skywriter/site-cells')) active = 'site-cells';
    else if (path.startsWith('/skywriter/sites')) active = 'sites';
    else if (path.startsWith('/skywriter/hosts')) active = 'hosts';
    else if (path.startsWith('/skywriter/virtual-machines')) active = 'virtual-machines';
    else if (path.startsWith('/skywriter/storage')) active = 'storage';
    else if (path.startsWith('/skywriter/networks')) active = 'networks';
    else if (path.startsWith('/skywriter/templates')) active = 'templates';
    else if (path.startsWith('/skywriter/images')) active = 'images';
    else if (path.startsWith('/skywriter/operations')) active = 'operations';
    else if (path.startsWith('/skywriter/plans')) active = 'plans';
    else if (path.startsWith('/skywriter/usage')) active = 'usage';
    else if (path.startsWith('/skywriter/billing')) active = 'billing';
    else if (path.startsWith('/skywriter/backups')) active = 'backups';
    else if (path.startsWith('/skywriter/recovery')) active = 'recovery';
    else if (path.startsWith('/skywriter/upgrades')) active = 'upgrades';
    else if (path.startsWith('/skywriter/healing')) active = 'healing';
    else if (path.startsWith('/skywriter/alerts')) active = 'alerts';
    else if (path.startsWith('/skywriter/approvals')) active = 'approvals';
    else if (path.startsWith('/skywriter/audit-log')) active = 'audit-log';
    renderSkywriterSidebar(shell, active, path);
    return true;
  }
  if (id === 'sale_sail') {
    const leadMatch = /^\/sale-sail\/leads\/([^/]+)/.exec(path);
    let active = 'overview';
    if (leadMatch) active = 'leads';
    else if (path.startsWith('/sale-sail/campaigns')) active = 'campaigns';
    else if (path.startsWith('/sale-sail/cold-calling')) active = 'cold-calling';
    else if (path.startsWith('/sale-sail/follow-ups')) active = 'follow-ups';
    else if (path.startsWith('/sale-sail/leads')) active = 'leads';
    else if (path.startsWith('/sale-sail/pipeline') || path.startsWith('/sale-sail/opportunities')) active = 'pipeline';
    else if (path.startsWith('/sale-sail/companies')) active = 'companies';
    else if (path.startsWith('/sale-sail/mail')) active = 'mail';
    else if (path.startsWith('/sale-sail/approvals')) active = 'approvals';
    else if (path.startsWith('/sale-sail/activities')) active = 'activities';
    else if (path.startsWith('/sale-sail/customers')) active = 'customers';
    else if (path.startsWith('/sale-sail/reports')) active = 'reports';
    renderSaleSailSidebar(shell, active, leadMatch ? decodeURIComponent(leadMatch[1]) : '');
    return true;
  }
  return false;
}
