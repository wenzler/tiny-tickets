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
    sidebarNote: plugin.sidebarNote || 'Workspace plugin',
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
  label: 'Administration',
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
  const items = [
    ...(ttEnabled ? [ttItem] : []),
    ...plugins.map((plugin) => ({ ...plugin, active: activePlugin === plugin.id })),
    ...(setupVisible ? [{ ...SETUP_RAIL, active: setupActive, setup: true }] : []),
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
  return `<div class="tt-sidebar-foot">
    <div class="tt-sidebar-note">
      <i class="bi bi-puzzle" aria-hidden="true"></i>
      <span>${escapeHtml(plugin.sidebarNote)}<br><span class="text-body-secondary">Tiny Tickets workspace plugin</span></span>
    </div>
  </div>`;
}

export function pluginSidebarPlaceholderHtml(plugin = null) {
  const label = plugin?.brand || plugin?.label || '';
  const note = label ? `Loading ${label} navigation…` : 'Loading navigation…';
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
    : '<span class="tt-tree-empty">No items yet.</span>';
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
    { key: 'overview', href: base, label: 'Overview', icon: 'bi-speedometer2' },
    { key: 'roadmap', href: `#/roadmap?projectId=${id}`, label: 'Roadmap', icon: 'bi-signpost-split' },
    { key: 'backlog', href: `${base}/backlog`, label: 'Backlog & Epics', icon: 'bi-list-task' },
  ];
  if (!supportsSprints) projectLinks.push({ key: 'board', href: `${base}/board`, label: 'Board', icon: 'bi-kanban' });
  if (project.governanceFramework === 'prince2') projectLinks.push({ key: 'prince2', href: `${base}/prince2`, label: 'PRINCE2 governance', icon: 'bi-shield-check' });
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
    ${treeRootSwitcherHtml({ icon: 'bi-folder2-open', key: project.key || '', name: project.name || '', items: switcherItems, ariaLabel: 'Switch project' })}
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-folder2-open" aria-hidden="true"></i>Project</div>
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
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="Projects navigation">
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>Portfolio</div>
      <div class="tt-tree-links">
        <a class="tt-tree-link${activeClass}" href="#/projects"><i class="bi bi-kanban" aria-hidden="true"></i><span>Projects</span></a>
        <a class="tt-tree-link${active === 'roadmap' ? ' active' : ''}" href="#/portfolio/roadmap"><i class="bi bi-signpost-split" aria-hidden="true"></i><span>Portfolio roadmap</span></a>
        <a class="tt-tree-link${active === 'report' ? ' active' : ''}" href="#/portfolio/report"><i class="bi bi-clipboard-data" aria-hidden="true"></i><span>Delivery report</span></a>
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
  const activeDrawer = list.find((drawer) => drawer.id === activeDrawerId) || null;
  const tree = activeDrawer ? drawerTreeHtml(activeDrawer.tree || [], activeNodeId) : '';
  const switcherItems = list.map((drawer) => ({
    key: drawer.key || '',
    name: drawer.name || 'Untitled drawer',
    href: `#/drawer/drawers/${encodeURIComponent(drawer.id || '')}`,
    current: drawer.id === activeDrawerId,
  }));
  const switchKey = activeDrawer ? (activeDrawer.key || '') : 'DOC DRAWER';
  const switchName = activeDrawer ? (activeDrawer.name || '') : 'Choose a drawer';
  return `<nav class="tt-plugin-tree tt-project-tree tt-drawer-tree" aria-label="Doc Drawer navigation" data-drawer-sidebar>
    ${treeRootSwitcherHtml({ icon: 'bi-journal-richtext', key: switchKey, name: switchName, items: switcherItems, ariaLabel: 'Switch drawer' })}
    ${activeDrawer ? (tree ? `<div class="tt-tree-links tt-drawer-side-tree">${tree}</div>` : '<span class="tt-tree-empty">No pages or files yet.</span>') : ''}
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
function workPlazaSidebarBodyHtml({ active = 'offerings' } = {}) {
  const links = [
    { key: 'offerings', href: '#/plaza', label: 'Offerings', icon: 'bi-shop-window' },
    { key: 'requests', href: '#/plaza?tab=requests', label: 'My requests', icon: 'bi-cart-check' },
    { key: 'products', href: '#/plaza?tab=products', label: 'My products', icon: 'bi-box-seam' },
    { key: 'incidents', href: '#/plaza?tab=incidents', label: 'My incidents', icon: 'bi-ticket-perforated' },
    { key: 'approvals', href: '#/plaza?tab=approvals', label: 'Approvals', icon: 'bi-check2-square' },
    { key: 'feedback', href: '#/plaza?tab=feedback', label: 'Feedback', icon: 'bi-chat-heart' },
    { key: 'help', href: '#/plaza?tab=help', label: 'Help', icon: 'bi-question-circle' },
  ];
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="Work Plaza navigation" data-work-plaza-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-compass" aria-hidden="true"></i>Self-service</div>
      <div class="tt-tree-links">${links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-work-plaza-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${link.label}</span></a>`).join('')}</div>
    </div>
  </nav>`;
}

export function renderWorkPlazaSidebar(shell, active = 'offerings') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = workPlazaSidebarBodyHtml({ active });
}

/** Sale Sail CRM app navigation tree. */
export function saleSailSidebarBodyHtml({ active = 'overview', leadId = '', leadLabel = '' } = {}) {
  const canApprove = store.can('app:sale_sail:offers.approve') || store.can('app:sale_sail:mail.approve');
  const groups = [
    { label: 'Pipeline', icon: 'bi-briefcase', links: [
      { key: 'overview', href: '#/sale-sail', label: 'Overview', icon: 'bi-speedometer2' },
      { key: 'campaigns', href: '#/sale-sail/campaigns', label: 'Campaigns', icon: 'bi-megaphone' },
      { key: 'cold-calling', href: '#/sale-sail/cold-calling', label: 'Cold calling', icon: 'bi-telephone-outbound-fill' },
      { key: 'follow-ups', href: '#/sale-sail/follow-ups', label: 'Follow-ups', icon: 'bi-calendar-week' },
      { key: 'leads', href: '#/sale-sail/leads', label: 'Leads', icon: 'bi-person-lines-fill' },
      { key: 'pipeline', href: '#/sale-sail/pipeline', label: 'Opportunities', icon: 'bi-graph-up-arrow' },
      { key: 'companies', href: '#/sale-sail/companies', label: 'Companies & contacts', icon: 'bi-buildings' },
      { key: 'mail', href: '#/sale-sail/mail', label: 'Mail', icon: 'bi-envelope-paper' },
      ...(canApprove ? [{ key: 'approvals', href: '#/sale-sail/approvals', label: 'Approvals', icon: 'bi-check2-square' }] : []),
      { key: 'activities', href: '#/sale-sail/activities', label: 'Activities', icon: 'bi-activity' },
    ] },
    { label: 'Tiny Tickets & insight', icon: 'bi-ticket-perforated', links: [
      { key: 'customers', href: '#/sale-sail/customers', label: 'Tiny Tickets customers', icon: 'bi-people-fill' },
      { key: 'reports', href: '#/sale-sail/reports', label: 'Reports', icon: 'bi-clipboard-data' },
    ] },
  ];
  const linksHtml = (links) => links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-sale-sail-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('');
  const leads = Array.isArray(store.state.meta?.saleSailLeads) ? store.state.meta.saleSailLeads : [];
  const metaLead = leadId ? leads.find((lead) => String(lead.id ?? lead.value ?? '') === String(leadId)) : null;
  const resolvedLeadLabel = leadLabel || metaLead?.label || metaLead?.name || '';
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="Sale Sail navigation" data-sale-sail-sidebar>
    ${groups.map((group) => `<div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi ${group.icon}" aria-hidden="true"></i>${escapeHtml(group.label)}</div>
      <div class="tt-tree-links">${linksHtml(group.links)}</div>
    </div>`).join('')}
    ${leadId ? `<div class="tt-tree-group" data-sale-sail-current-lead><div class="tt-tree-label"><i class="bi bi-list-check" aria-hidden="true"></i>Current lead</div><div class="tt-tree-links"><a class="tt-tree-link active" href="#/sale-sail/leads/${encodeURIComponent(leadId)}" aria-current="page"><i class="bi bi-person-vcard" aria-hidden="true"></i><span>${escapeHtml(resolvedLeadLabel || 'Lead details')}</span></a></div></div>` : ''}
  </nav>`;
}

export function renderSaleSailSidebar(shell, active = 'overview', leadId = '', leadLabel = '') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = saleSailSidebarBodyHtml({ active, leadId, leadLabel });
}

export function hydratePluginSidebar(shell, path = '', pluginId = '') {
  if (!shell?.sidebarBodyEl) return false;
  const meta = store.state.meta || {};
  const id = pluginId || activePluginForPath(path, meta);
  if (!id) return false;
  if (!appEnabled(id, meta)) {
    shell.sidebarBodyEl.innerHTML = '<div class="tt-sidebar-loading-note p-3 text-body-secondary" data-plugin-sidebar-unavailable>This app is disabled for the current tenant.</div>';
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
    renderDrawerSidebar(shell, { drawers, activeDrawerId, view: 'home' });
    return true;
  }
  if (id === 'work_plaza') {
    renderWorkPlazaSidebar(shell, 'offerings');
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
