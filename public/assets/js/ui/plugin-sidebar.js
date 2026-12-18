/**
 * Plugin-app navigation chrome (Option B): a slim application rail swaps the
 * whole context sidebar between Tiny Tickets and enabled workspace plugins.
 * Plugin routes show the plugin's own sidebar tree; Tiny Tickets entries stay
 * hidden behind the rail's Tiny Tickets icon.
 */
import { store } from '../core/store.js';
import { escapeHtml, badge } from '../core/dom.js';
import { activePluginForPath, appEnabled } from '../modules/index.js';

const TT_RAIL = {
  id: 'tiny_tickets',
  label: 'Tiny Tickets',
  shortLabel: 'TT',
  icon: 'bi-ticket-perforated-fill',
  route: '/dashboard',
};

function pluginEntries(meta = store.state.meta) {
  const available = meta?.workspacePlugins?.available || {};
  const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : [];
  const entries = [];
  for (const id of enabled) {
    const plugin = available[id];
    if (!plugin || plugin.enabled === false || id === 'tiny_tickets') continue;
    entries.push({
      id: plugin.id || id,
      label: plugin.label || plugin.brand || id,
      brand: plugin.brand || plugin.label || id,
      shortLabel: plugin.railShortLabel || (plugin.brand || plugin.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase(),
      icon: plugin.railIcon || 'bi-puzzle',
      route: plugin.entryRoute || '/projects',
      description: plugin.description || '',
      sidebarNote: plugin.sidebarNote || 'Workspace plugin',
      primaryAction: plugin.primaryAction || null,
    });
  }
  return entries;
}

export function enabledPluginEntries(meta = store.state.meta) {
  return pluginEntries(meta);
}

export function pluginById(pluginId, meta = store.state.meta) {
  return pluginEntries(meta).find((plugin) => plugin.id === pluginId) || null;
}

const SETUP_RAIL = {
  id: 'platform',
  label: 'Setup',
  icon: 'bi-gear-wide-connected',
  route: '/platform',
};

export function renderAppRail(path, meta = store.state.meta) {
  const plugins = pluginEntries(meta);
  const activePlugin = activePluginForPath(path, meta);
  const kernelAdminPaths = ['/admin/users', '/admin/groups', '/admin/tenants', '/admin/mail', '/admin/notifications'];
  const setupActive = path === '/platform' || path.startsWith('/platform/') || kernelAdminPaths.some((p) => path === p || path.startsWith(p + '/'));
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
  const items = [
    ...(ttEnabled ? [ttItem] : []),
    ...plugins.map((plugin) => ({ ...plugin, active: activePlugin === plugin.id })),
    { ...SETUP_RAIL, active: setupActive, setup: true },
  ];
  return `<nav class="tt-app-rail" aria-label="Applications">
    ${items.map((item) => `<a class="tt-app-rail-link${item.active ? ' active' : ''}${item.setup ? ' tt-app-rail-setup' : ''}" href="#${escapeHtml(item.route)}" title="${escapeHtml(item.label)}" aria-label="${escapeHtml(item.label)}"${item.active ? ' aria-current="true"' : ''}>
      <span class="tt-app-rail-icon"><i class="bi ${escapeHtml(item.icon)}" aria-hidden="true"></i></span>
      ${item.shortLabel ? `<span class="tt-app-rail-code">${escapeHtml(item.shortLabel)}</span>` : ''}
    </a>`).join('')}
  </nav>`;
}

function canUsePrimaryAction(action, meta) {
  if (!action) return false;
  if (action.id === 'new-project' && typeof meta?.projectPermissions?.canCreate === 'boolean') {
    return meta.projectPermissions.canCreate;
  }
  if (action.id === 'new-document' && typeof meta?.drawerPermissions?.canEdit === 'boolean') {
    return meta.drawerPermissions.canEdit;
  }
  return !action.permission || store.can(action.permission);
}

export function pluginSidebarHeadHtml(plugin, tenant, meta = store.state.meta) {
  const action = plugin.primaryAction;
  const actionHtml = canUsePrimaryAction(action, meta)
    ? `<a class="btn btn-primary tt-new-btn" href="#${escapeHtml(action.href)}" data-plugin-primary-action="${escapeHtml(action.id)}" title="${escapeHtml(action.label)}"><i class="bi ${escapeHtml(action.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(action.label)}</span></a>`
    : '';
  return `<div class="tt-sidebar-head tt-plugin-sidebar-head">
    <a class="tt-brand" href="#${escapeHtml(plugin.route)}" aria-label="${escapeHtml(plugin.brand)} overview">
      <span class="tt-brand-mark tt-plugin-brand-mark"><i class="bi ${escapeHtml(plugin.icon)}" aria-hidden="true"></i></span>
      <span class="tt-brand-text">
        <span class="tt-brand-name">${escapeHtml(plugin.brand)}</span>
        <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
      </span>
    </a>
    ${actionHtml}
  </div>`;
}

export function pluginSidebarFootHtml(plugin, meta = store.state.meta) {
  const canManage = Boolean(meta?.workspacePlugins?.canManage);
  return `<div class="tt-sidebar-foot">
    <div class="tt-sidebar-note">
      <i class="bi bi-puzzle" aria-hidden="true"></i>
      <span>${escapeHtml(plugin.sidebarNote)}<br><span class="text-body-secondary">Tiny Tickets workspace plugin</span></span>
    </div>
    <div class="tt-plugin-foot-links">
      <a href="#${escapeHtml(plugin.route)}"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>${escapeHtml(plugin.id === 'doc_drawer' ? 'All drawers' : 'All projects')}</a>
      ${canManage ? '<a href="#/platform/apps"><i class="bi bi-gear-wide-connected" aria-hidden="true"></i>Setup &amp; plugins</a>' : ''}
    </div>
  </div>`;
}

export function pluginSidebarPlaceholderHtml() {
  return `<div class="tt-sidebar-loading" data-plugin-sidebar-loading>
    <div class="tt-skeleton mb-2"></div>
    <div class="tt-skeleton mb-2" style="width:82%"></div>
    <div class="tt-skeleton mb-2" style="width:68%"></div>
    <div class="tt-sidebar-loading-note">Loading project navigation…</div>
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
  const otherProjects = normalizedProjects(projects).filter((p) => p.id !== project.id);
  const sprintBase = (ceremony) => `${base}/ceremonies?ceremonyId=${encodeURIComponent(ceremony)}${sprint?.id ? `&sprintId=${encodeURIComponent(sprint.id)}` : ''}`;
  const projectLinks = [
    { key: 'overview', href: base, label: 'Overview', icon: 'bi-speedometer2' },
    { key: 'roadmap', href: `#/roadmap?projectId=${id}`, label: 'Roadmap', icon: 'bi-signpost-split' },
    { key: 'backlog', href: `${base}/backlog`, label: 'Backlog & Epics', icon: 'bi-list-task' },
  ];
  if (!supportsSprints) projectLinks.push({ key: 'board', href: `${base}/board`, label: 'Board', icon: 'bi-kanban' });
  let ceremonyLinks = [];
  if (supportsSprints) {
    if (sprint) {
      ceremonyLinks = [
        { key: 'sprint-items', href: `#/sprints/${encodeURIComponent(sprint.id)}/review`, label: 'Items', icon: 'bi-list-check' },
        { key: 'board', href: `${base}/board`, label: 'Board', icon: 'bi-kanban' },
      ];
    }
    const specialActive = (ceremonyKey, pageKey) => active === pageKey || (active === 'ceremonies' && ceremonyId === ceremonyKey);
    ceremonyLinks.push(
      { href: sprintBase('sprint_planning'), label: 'Planning', icon: 'bi-calendar2-range', active: active === 'planning' || specialActive('sprint_planning', '__none') },
      { href: `${base}/standup`, label: 'Standup', icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('sprint_review'), label: 'Review', icon: 'bi-clipboard-check', active: specialActive('sprint_review', '__none') },
      { href: sprintBase('retrospective'), label: 'Retrospective', icon: 'bi-arrow-repeat', active: specialActive('retrospective', '__none') },
    );
  } else if (project.type === 'kanban') {
    ceremonyLinks = [
      { href: `${base}/standup`, label: 'Standup', icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('flow_review'), label: 'Flow review', icon: 'bi-graph-up-arrow', active: active === 'ceremonies' && ceremonyId === 'flow_review' },
      { href: sprintBase('retrospective'), label: 'Retrospective', icon: 'bi-arrow-repeat', active: active === 'ceremonies' && ceremonyId === 'retrospective' },
    ];
  } else {
    ceremonyLinks = [
      { href: `${base}/standup`, label: 'Standup', icon: 'bi-people', active: active === 'standup' },
      { href: sprintBase('phase_gate'), label: 'Phase gate', icon: 'bi-shield-check', active: active === 'ceremonies' && ceremonyId === 'phase_gate' },
      { href: sprintBase('lessons_learned'), label: 'Lessons learned', icon: 'bi-journal-text', active: active === 'ceremonies' && ceremonyId === 'lessons_learned' },
    ];
  }
  const ceremonyLinkHtml = (link) => projectLink(link.href, link.label, link.icon, Boolean(link.active ?? (active === link.key)));
  const recordsHref = `${base}/ceremonies/records`;
  const projectGroup = projectLinks.map((link) => projectLink(link.href, link.label, link.icon, active === link.key)).join('')
    + (supportsSprints ? projectLink(`${base}/planning`, 'Sprints', 'bi-calendar2-range', active === 'planning') : '');

  let sprintBranch = '';
  if (supportsSprints && sprint) {
    const itemLink = ceremonyLinks.filter((link) => ['sprint-items', 'board'].includes(link.key)).map(ceremonyLinkHtml).join('');
    const ceremonyBranch = ceremonyLinks.filter((link) => !['sprint-items', 'board'].includes(link.key)).map(ceremonyLinkHtml).join('')
      + projectLink(recordsHref, `Ceremony records${recordCount !== null ? ` (${recordCount})` : ''}`, 'bi-archive', active === 'records');
    sprintBranch = `<details class="tt-tree-details" open>
      <summary class="tt-tree-label">Sprint</summary>
      <div class="tt-tree-sprint-name">${escapeHtml(sprint.name || 'Current sprint')}</div>
      <div class="tt-tree-links tt-tree-links-nested">${itemLink}</div>
      <details class="tt-tree-details tt-tree-details-nested" open>
        <summary class="tt-tree-label">Ceremonies</summary>
        <div class="tt-tree-links tt-tree-links-nested">${ceremonyBranch}</div>
      </details>
    </details>`;
  } else {
    const leafLinks = ceremonyLinks.map(ceremonyLinkHtml).join('');
    sprintBranch = `<details class="tt-tree-details" open>
      <summary class="tt-tree-label">Ceremonies</summary>
      <div class="tt-tree-links">${leafLinks}${projectLink(recordsHref, `Ceremony records${recordCount !== null ? ` (${recordCount})` : ''}`, 'bi-archive', active === 'records')}</div>
    </details>`;
  }
  const recordsInSprint = '';
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(project.name || project.key || 'Project')} navigation">
    <div class="tt-tree-project-head">
      <a href="${base}"><span class="tt-tree-project-key">${escapeHtml(project.key || '')}</span><span class="tt-tree-project-name">${escapeHtml(project.name || '')}</span></a>
    </div>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2-open" aria-hidden="true"></i>Project</div>
      <div class="tt-tree-links">${projectGroup}</div>
    </div>
    ${sprintBranch}
    ${recordsInSprint ? `<div class="tt-tree-records">${recordsInSprint}</div>` : ''}
    <div class="tt-tree-group tt-tree-other">
      <a class="tt-tree-link tt-tree-all" href="#/projects"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i><span>All projects</span></a>
      ${otherProjects.length ? `<details class="tt-tree-details">
        <summary class="tt-tree-label">Other projects <span class="tt-chip">${escapeHtml(String(otherProjects.length))}</span></summary>
        <div class="tt-tree-links">${otherProjects.map((p) => `<a class="tt-tree-link" href="#/projects/${encodeURIComponent(p.id)}"><span class="tt-tree-mini-key">${escapeHtml(p.key || '')}</span><span>${escapeHtml(p.name)}</span></a>`).join('')}</div>
      </details>` : ''}
    </div>
  </nav>`;
}

export function portfolioSidebarBodyHtml({ projects = [], active = 'projects', selectedProject = null } = {}) {
  if (selectedProject) {
    return projectSidebarBodyHtml({ project: selectedProject, active, projects });
  }
  const list = normalizedProjects(projects);
  const activeClass = active === 'projects' ? ' active' : '';
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="Projects navigation">
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>Portfolio</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link${activeClass}" href="#/projects"><i class="bi bi-kanban" aria-hidden="true"></i><span>Projects</span></a>
        <a class="tt-tree-link${active === 'roadmap' ? ' active' : ''}" href="#/roadmap"><i class="bi bi-signpost-split" aria-hidden="true"></i><span>Roadmap</span></a>
      </div>
    </div>
    <details class="tt-tree-details" open>
      <summary class="tt-tree-label">Projects <span class="tt-chip">${escapeHtml(String(list.length))}</span></summary>
      <div class="tt-tree-links">${list.map((p) => `<a class="tt-tree-link" href="#/projects/${encodeURIComponent(p.id)}"><span class="tt-tree-mini-key">${escapeHtml(p.key || '')}</span><span>${escapeHtml(p.name)}</span></a>`).join('') || '<span class="small text-body-secondary">No projects yet.</span>'}</div>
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
        <summary class="tt-tree-node tt-tree-folder"><i class="bi bi-folder2" aria-hidden="true"></i><span>${escapeHtml(node.title || 'Folder')}</span></summary>
        <div class="tt-tree-links tt-tree-links-nested">${children || '<span class="tt-tree-empty">Empty folder</span>'}</div>
      </details>`;
    }
    const isPage = node.type === 'page';
    const href = isPage ? `#/drawer/pages/${id}` : `#/drawer/files/${id}`;
    const icon = isPage ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down';
    const isDraft = isPage && (!node.publishedRevisionId || node.currentRevisionId !== node.publishedRevisionId);
    return `<a class="tt-tree-link tt-drawer-node${activeNodeId === node.id ? ' active' : ''}" href="${href}"${activeNodeId === node.id ? ' aria-current="page"' : ''}><i class="bi ${icon}" aria-hidden="true"></i><span>${escapeHtml(node.title || (isPage ? 'Untitled' : 'File'))}</span>${isDraft ? '<span class="tt-tree-draft-dot" title="Unpublished draft"></span>' : ''}</a>`;
  }).join('');
}

export function drawerSidebarBodyHtml({ drawers = [], activeDrawerId = '', activeNodeId = '', view = 'home' } = {}) {
  const list = Array.isArray(drawers) ? drawers : [];
  const drawerRows = list.map((drawer) => {
    const active = drawer.id === activeDrawerId;
    const id = encodeURIComponent(drawer.id || '');
    const tree = active ? drawerTreeHtml(drawer.tree || [], activeNodeId) : '';
    return `<div class="tt-drawer-side-group">
      <a class="tt-tree-link tt-drawer-side-head${active && view === 'space' ? ' active' : ''}" href="#/drawer/drawers/${id}"${active && view === 'space' ? ' aria-current="page"' : ''}>
        <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
        <span class="min-w-0"><span class="tt-tree-mini-key">${escapeHtml(drawer.key || '')}</span> ${escapeHtml(drawer.name || '')}</span>
      </a>
      ${active && tree ? `<div class="tt-tree-links tt-tree-links-nested tt-drawer-side-tree">${tree}</div>` : ''}
    </div>`;
  }).join('');
  return `<nav class="tt-plugin-tree tt-project-tree tt-drawer-tree" aria-label="Doc Drawer navigation" data-drawer-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2-open" aria-hidden="true"></i>Drawers</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link${view === 'home' ? ' active' : ''}" href="#/drawer"${view === 'home' ? ' aria-current="page"' : ''}><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i><span>All drawers</span></a>
      </div>
    </div>
    <div class="tt-tree-group tt-drawer-side-list">
      ${drawerRows || '<span class="small text-body-secondary px-2">No drawers yet.</span>'}
    </div>
  </nav>`;
}

export function renderDrawerSidebar(shell, payload = {}) {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = drawerSidebarBodyHtml(payload);
}
