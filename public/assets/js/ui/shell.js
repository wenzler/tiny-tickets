/**
 * Application shell assembled in JavaScript: sidebar navigation, top bar with
 * dark-mode toggle, tenant switcher (master administrators), user menu and the
 * page header. Public pages (login, setup, unsubscribe) share the lighter
 * `renderPublicLayout`.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { NAV_SECTIONS, isNavItemActive } from '../config/navigation.js';
import { activePluginForPath, appEnabled, brandForPath } from '../modules/index.js';
import { enabledPluginEntries, pluginById, pluginSidebarFootHtml, pluginSidebarHeadHtml, pluginSidebarPlaceholderHtml, renderAppRail } from './plugin-sidebar.js';
import { escapeHtml, initials, toast } from '../core/dom.js';
import { bindThemeToggles } from '../core/theme.js';


/**
 * Return a fresh #app root for each rendered layout. Replacing the element
 * (rather than only innerHTML) drops delegated listeners installed by the
 * previous page; otherwise old page handlers survive navigation and trigger
 * stale actions/modals.
 */
function freshAppRoot() {
  const current = document.getElementById('app');
  if (!current) return document.body.appendChild(Object.assign(document.createElement('div'), { id: 'app' }));
  const next = current.cloneNode(false);
  current.replaceWith(next);
  return next;
}

function pluginEnabled(pluginId) {
  if (!pluginId) return true;
  return appEnabled(pluginId, store.state.meta);
}

function canSeeItem(item) {
  if (item.plugin && !pluginEnabled(item.plugin)) return false;
  if (item.app && !appEnabled(item.app, store.state.meta)) return false;
  if (item.ownerOnly) {
    const ownedAssets = Array.isArray(store.state.meta?.ownedAssets) ? store.state.meta.ownedAssets : [];
    return !store.can('assets.view') && ownedAssets.length > 0;
  }
  if (item.permission && !store.can(item.permission)) return false;
  if (Array.isArray(item.anyPermission) && !item.anyPermission.some((permission) => store.can(permission))) return false;
  return true;
}

function navItemLabel(item) {
  if (item.ownerLabel && !store.can('changes.viewAll')) {
    return item.ownerLabel;
  }
  if (item.tenantAdminLabel && !store.isMasterAdmin() && store.can('admin.tenant')) {
    return item.tenantAdminLabel;
  }
  return item.label;
}

function buildNavHtml(path) {
  return NAV_SECTIONS.map((section) => {
    const items = section.items.filter(canSeeItem);
    if (!items.length) return '';
    return `
      <div class="tt-nav-section">
        <div class="tt-nav-label">${escapeHtml(section.label)}</div>
        <nav class="nav flex-column gap-1" aria-label="${escapeHtml(section.label)}">
          ${items.map((item) => {
            const active = isNavItemActive(item, path);
            return `<a class="tt-nav-link${active ? ' active' : ''}" href="#${escapeHtml(item.route)}"${active ? ' aria-current="page"' : ''}>
              <i class="bi ${escapeHtml(item.icon)}" aria-hidden="true"></i>
              <span>${escapeHtml(navItemLabel(item))}</span>
            </a>`;
          }).join('')}
        </nav>
      </div>`;
  }).join('');
}

function buildTenantSwitcher() {
  if (!store.isMasterAdmin() || !Array.isArray(store.state.tenants) || store.state.tenants.length < 1) return '';
  return `
    <div class="tt-tenant-switcher d-none d-md-flex align-items-center gap-2">
      <i class="bi bi-buildings text-body-secondary" aria-hidden="true"></i>
      <label class="visually-hidden" for="tt-tenant-select">Active tenant</label>
      <select class="form-select form-select-sm" id="tt-tenant-select" aria-label="Active tenant">
        ${store.state.tenants.map((tenant) => `<option value="${escapeHtml(tenant.id)}"${tenant.id === store.state.tenant.id ? ' selected' : ''}>${escapeHtml(tenant.name)}</option>`).join('')}
      </select>
    </div>`;
}

/**
 * Render the authenticated application shell into #app and return handles for
 * the page script. The page header can be updated later via setHeader().
 */
export function renderShell({ path, title = '', subtitle = '', actionsHtml = '', contentHtml = '' } = {}) {
  const app = freshAppRoot();
  const user = store.state.user;
  const tenant = store.state.tenant;
  const roleLabel = user?.roleLabel || '';
  const canCreate = store.can('tickets.create');
  const meta = store.state.meta || {};
  const kernelAdminPaths = ['/admin/users', '/admin/groups', '/admin/tenants', '/admin/mail', '/admin/notifications'];
  const kernelAdminPath = kernelAdminPaths.some((p) => path === p || path.startsWith(p + '/'));
  const setupMode = path === '/platform' || path.startsWith('/platform/') || kernelAdminPath;
  const activePluginId = activePluginForPath(path, meta);
  const activePlugin = activePluginId ? pluginById(activePluginId, meta) : null;
  const pluginMode = activePlugin !== null && !setupMode;
  const ttEnabled = appEnabled('tiny_tickets', meta);
  const ttApp = meta.workspacePlugins?.available?.tiny_tickets || {};
  const ttPrimary = ttApp.primaryAction || { label: 'New incident', icon: 'bi-plus-lg', href: '/tickets/new', permission: 'tickets.create' };
  const ttPrimaryVisible = ttEnabled && (!ttPrimary.permission || store.can(ttPrimary.permission));
  const tinyTicketsSidebar = `<div class="tt-sidebar-head">
      <a class="tt-brand" href="#${escapeHtml(ttApp.entryRoute || '/dashboard')}" aria-label="${escapeHtml(ttApp.brand || 'Tiny Tickets')} dashboard">
        <span class="tt-brand-mark"><i class="bi ${escapeHtml(ttApp.railIcon || 'bi-ticket-perforated-fill')}" aria-hidden="true"></i></span>
        <span class="tt-brand-text">
          <span class="tt-brand-name">${escapeHtml(ttApp.brand || 'Tiny Tickets')}</span>
          <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
        </span>
      </a>
      ${ttPrimaryVisible ? `<a class="btn btn-primary tt-new-btn" href="#${escapeHtml(ttPrimary.href || '/tickets/new')}"><i class="bi ${escapeHtml(ttPrimary.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(ttPrimary.label || 'New incident')}</span></a>` : ''}
    </div>
    <div class="tt-sidebar-nav">
      ${buildNavHtml(path)}
    </div>
    <div class="tt-sidebar-foot">
      <div class="tt-sidebar-note">
        <i class="bi bi-shield-lock" aria-hidden="true"></i>
        <span>${escapeHtml(ttApp.sidebarNote || 'ITSM incident desk')}<br><span class="text-body-secondary">English (UK) · v${escapeHtml(meta.app?.version || '1.0.0')}</span></span>
      </div>
    </div>`;
  // When Tiny Tickets is disabled and no workspace plugin owns the route,
  // fall back to the Setup shell rather than rendering an app sidebar for a disabled app.
  const setupFallback = setupMode || (!pluginMode && !ttEnabled);
  const hasRail = true;
  const pluginSidebar = pluginMode ? `${pluginSidebarHeadHtml(activePlugin, tenant, meta)}
    <div class="tt-sidebar-nav tt-plugin-sidebar-nav">
      <div data-plugin-sidebar-body>${pluginSidebarPlaceholderHtml()}</div>
    </div>
    ${pluginSidebarFootHtml(activePlugin, meta)}` : '';
  const setupLinks = [
    { href: '#/platform', label: 'Overview', icon: 'bi-grid-1x2', active: path === '/platform' },
    { href: '#/platform/auth', label: 'Authentication', icon: 'bi-shield-lock', active: path === '/platform/auth' },
    { href: '#/platform/apps', label: 'Apps & plugins', icon: 'bi-puzzle', active: path === '/platform/apps' },
  ];
  const canAnyPermission = (permissions = []) => permissions.length === 0 || permissions.some((permission) => store.can(permission));
  const setupAdminLinks = [
    { href: '#/admin/users', path: '/admin/users', label: 'Users & roles', icon: 'bi-people-fill', permissions: ['admin.users'] },
    { href: '#/admin/groups', path: '/admin/groups', label: 'Teams & groups', icon: 'bi-diagram-3-fill', permissions: ['admin.groups'] },
    { href: '#/admin/tenants', path: '/admin/tenants', label: 'Workspace & directory', icon: 'bi-buildings-fill', permissions: ['admin.tenants', 'admin.tenant'] },
    { href: '#/admin/mail', path: '/admin/mail', label: 'Mail accounts', icon: 'bi-envelope-arrow-up-fill', permissions: ['admin.mail', 'admin.notifications'] },
    { href: '#/admin/notifications', path: '/admin/notifications', label: 'Outbox & email log', icon: 'bi-envelope-check-fill', permissions: ['admin.notifications'] },
  ].filter((link) => canAnyPermission(link.permissions)).map((link) => ({ ...link, active: path === link.path || path.startsWith(link.path + '/') }));
  const setupSidebar = `<div class="tt-sidebar-head">
      <a class="tt-brand" href="#/platform" aria-label="Platform setup overview">
        <span class="tt-brand-mark tt-plugin-brand-mark"><i class="bi bi-gear-wide-connected" aria-hidden="true"></i></span>
        <span class="tt-brand-text">
          <span class="tt-brand-name">Setup</span>
          <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
        </span>
      </a>
    </div>
    <div class="tt-sidebar-nav">
      <div class="tt-nav-section">
        <div class="tt-nav-label">Platform</div>
        <nav class="nav flex-column gap-1" aria-label="Setup sections">
          ${setupLinks.map((link) => `<a class="tt-nav-link${link.active ? ' active' : ''}" href="${link.href}"${link.active ? ' aria-current="page"' : ''}><i class="bi ${link.icon}" aria-hidden="true"></i><span>${link.label}</span></a>`).join('')}
        </nav>
      </div>
      ${setupAdminLinks.length ? `<div class="tt-nav-section">
        <div class="tt-nav-label">Shared administration</div>
        <nav class="nav flex-column gap-1" aria-label="Shared administration">
          ${setupAdminLinks.map((link) => `<a class="tt-nav-link${link.active ? ' active' : ''}" href="${link.href}"${link.active ? ' aria-current="page"' : ''}><i class="bi ${link.icon}" aria-hidden="true"></i><span>${link.label}</span></a>`).join('')}
        </nav>
      </div>` : ''}
    </div>
    <div class="tt-sidebar-foot">
      <div class="tt-sidebar-note">
        <i class="bi bi-gear-wide-connected" aria-hidden="true"></i>
        <span>Shared shell setup<br><span class="text-body-secondary">Auth · apps · administration</span></span>
      </div>
    </div>`;

  const mainApp = meta?.platform?.mainApp || {};
  const mainAppOptions = Array.isArray(mainApp.options) ? mainApp.options : [];
  const userMainAppMenu = mainAppOptions.length > 1
    ? `<li class="px-3 py-2">
        <label class="form-label small fw-semibold mb-1" for="tt-user-main-app"><i class="bi bi-window-stack me-1" aria-hidden="true"></i>Main app</label>
        <select class="form-select form-select-sm" id="tt-user-main-app" data-user-main-app aria-label="Main app for next sign-in">
          ${mainAppOptions.map((option) => `<option value="${escapeHtml(option.id)}"${option.id === mainApp.current ? ' selected' : ''}>${escapeHtml(option.label || option.id)}</option>`).join('')}
        </select>
        <div class="form-text">Opens after sign-in</div>
      </li>
      <li><hr class="dropdown-divider"></li>`
    : '';
  app.innerHTML = `
    <div class="tt-shell${hasRail ? ' has-app-rail' : ''}${pluginMode ? ' is-plugin-app' : ''}${setupFallback ? ' is-setup-app' : ''}" data-workspace-app="${setupFallback ? 'platform' : (pluginMode ? escapeHtml(activePlugin.id) : 'tiny_tickets')}">
      ${renderAppRail(path, meta)}
      <aside class="tt-sidebar${pluginMode ? ' tt-sidebar-plugin' : ''}" id="tt-sidebar" aria-label="${setupFallback ? 'Setup navigation' : (pluginMode ? escapeHtml(activePlugin.brand) + ' navigation' : 'Main navigation')}">
        ${setupFallback ? setupSidebar : (pluginMode ? pluginSidebar : tinyTicketsSidebar)}
      </aside>
      <div class="tt-sidebar-backdrop" id="tt-sidebar-backdrop" hidden></div>
      <div class="tt-main">
        <header class="tt-topbar">
          <div class="d-flex align-items-center gap-2 min-w-0">
            <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn d-lg-none" id="tt-sidebar-toggle" aria-label="Open navigation" aria-controls="tt-sidebar" aria-expanded="false">
              <i class="bi bi-list" aria-hidden="true"></i>
            </button>
            <div class="tt-topbar-context text-truncate">
              <i class="bi bi-buildings me-1" aria-hidden="true"></i><span class="d-none d-sm-inline">${escapeHtml(tenant?.name || '')}</span>
              <span class="tt-topbar-dot d-none d-sm-inline" aria-hidden="true">·</span>
              <span class="text-body-secondary" data-context-brand>${escapeHtml(setupFallback ? 'Setup' : (brandForPath(path, store.state.meta) || store.state.meta?.app?.name || 'Tiny Tickets'))}</span>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2">
            ${buildTenantSwitcher()}
            <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn" data-theme-toggle aria-label="Toggle colour mode"></button>
            <div class="dropdown">
              <button class="btn btn-sm tt-user-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <span class="tt-avatar tt-avatar-sm" aria-hidden="true">${escapeHtml(initials(user?.name || '?'))}</span>
                <span class="tt-user-meta d-none d-sm-flex">
                  <span class="tt-user-name">${escapeHtml(user?.name || '')}</span>
                  <span class="tt-user-role">${escapeHtml(roleLabel)}</span>
                </span>
              </button>
              <ul class="dropdown-menu dropdown-menu-end tt-user-menu">
                <li class="px-3 py-2">
                  <div class="fw-semibold">${escapeHtml(user?.name || '')}</div>
                  <div class="small text-body-secondary">${escapeHtml(user?.email || '')}</div>
                  <div class="small text-body-secondary mt-1">${escapeHtml(roleLabel)}</div>
                </li>
                <li><hr class="dropdown-divider"></li>
                ${userMainAppMenu}
                <li><a class="dropdown-item" href="#/privacy"><i class="bi bi-shield-check me-2" aria-hidden="true"></i>Privacy &amp; data</a></li>
                <li><button class="dropdown-item text-danger" type="button" data-action="logout"><i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>Sign out</button></li>
              </ul>
            </div>
          </div>
        </header>
        <main class="tt-content" id="tt-main-content">
          <div class="tt-content-inner">
            <div class="tt-page-head">
              <div class="min-w-0">
                <h1 class="tt-page-title" data-page-title></h1>
                <p class="tt-page-subtitle" data-page-subtitle></p>
              </div>
              <div class="tt-page-actions" data-page-actions></div>
            </div>
            <div class="tt-page-body" data-page-body></div>
          </div>
        </main>
        <footer class="tt-footer">
          <span>Tiny Tickets · JSON-backed ITSM incident desk</span>
          <span class="d-none d-md-inline">Privacy by design · No trackers</span>
        </footer>
      </div>
    </div>`;

  const contentEl = app.querySelector('[data-page-body]');
  contentEl.innerHTML = contentHtml;
  const titleEl = app.querySelector('[data-page-title]');
  const subtitleEl = app.querySelector('[data-page-subtitle]');
  const actionsEl = app.querySelector('[data-page-actions]');

  const setHeader = ({ title: nextTitle, subtitle: nextSubtitle, actionsHtml: nextActions } = {}) => {
    if (nextTitle !== undefined) titleEl.textContent = nextTitle;
    if (nextSubtitle !== undefined) subtitleEl.textContent = nextSubtitle;
    if (nextActions !== undefined) actionsEl.innerHTML = nextActions;
  };
  setHeader({ title, subtitle, actionsHtml });

  bindThemeToggles(app);

  // Mobile sidebar
  const sidebar = app.querySelector('#tt-sidebar');
  const sidebarBodyEl = app.querySelector('[data-plugin-sidebar-body]');
  const backdrop = app.querySelector('#tt-sidebar-backdrop');
  const toggle = app.querySelector('#tt-sidebar-toggle');
  const setSidebar = (open) => {
    sidebar.classList.toggle('open', open);
    backdrop.hidden = !open;
    backdrop.classList.toggle('show', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  toggle.addEventListener('click', () => setSidebar(!sidebar.classList.contains('open')));
  backdrop.addEventListener('click', () => setSidebar(false));
  sidebar.addEventListener('click', (event) => {
    if (event.target.closest('a')) setSidebar(false);
  });

  // Sign out
  app.querySelector('[data-action="logout"]').addEventListener('click', async () => {
    try {
      await dataSource.logout();
    } catch (error) {
      /* Even if the network call fails, clear the local session UI. */
    }
    store.clearAuth();
    dataSource.clearFormCache();
    window.location.hash = '#/login';
    window.location.reload();
  });

  // Personal main-app preference (applies to next sign-in / root redirect)
  const userMainApp = app.querySelector('#tt-user-main-app');
  if (userMainApp) {
    userMainApp.addEventListener('change', async () => {
      const nextId = userMainApp.value;
      const nextLabel = userMainApp.options[userMainApp.selectedIndex]?.textContent || nextId;
      const previous = store.state.meta?.platform?.mainApp?.current || '';
      userMainApp.disabled = true;
      try {
        await dataSource.setPlatformMainApp(nextId);
        const context = await dataSource.getContext();
        store.applyContext(context);
        toast(`Main app set to ${nextLabel}. It opens after sign-in.`, { type: 'success', title: 'Main app updated' });
        userMainApp.disabled = false;
      } catch (error) {
        userMainApp.value = previous;
        userMainApp.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || 'Unable to save main app.', { type: 'danger' });
      }
    });
  }

  // Master tenant switcher
  const tenantSelect = app.querySelector('#tt-tenant-select');
  if (tenantSelect) {
    tenantSelect.addEventListener('change', async () => {
      const previous = store.state.tenant.id;
      const nextId = tenantSelect.value;
      tenantSelect.disabled = true;
      try {
        const context = await dataSource.switchTenant(nextId);
        store.applyContext(context);
        dataSource.clearFormCache();
        toast(`Switched to ${store.state.tenant.name}.`, { type: 'success', title: 'Tenant changed' });
        if (window.location.hash === '#/dashboard') {
          window.dispatchEvent(new HashChangeEvent('hashchange'));
        } else {
          window.location.hash = '#/dashboard';
        }
      } catch (error) {
        tenantSelect.value = previous;
        tenantSelect.disabled = false;
        toast(error.message || 'Unable to switch tenant.', { type: 'danger' });
      }
    });
  }

  const setSidebarBody = (html) => {
    if (sidebarBodyEl) sidebarBodyEl.innerHTML = html;
  };
  return { app, contentEl, titleEl, subtitleEl, actionsEl, setHeader, sidebarBodyEl, setSidebarBody, closeSidebar: () => setSidebar(false) };
}

/** Full-page layout for unauthenticated screens (login, setup, unsubscribe, public privacy). */
export function renderPublicLayout({ contentHtml = '', showBrandLink = false, topRightHtml = '' } = {}) {
  const app = freshAppRoot();
  app.innerHTML = `
    <div class="tt-public">
      <div class="tt-public-bg" aria-hidden="true"><span></span><span></span><span></span></div>
      <header class="tt-public-top">
        ${showBrandLink
          ? '<a class="tt-brand" href="#/login"><span class="tt-brand-mark"><i class="bi bi-ticket-perforated-fill" aria-hidden="true"></i></span><span class="tt-brand-text"><span class="tt-brand-name">Tiny Tickets</span><span class="tt-brand-tenant">ITSM incident desk</span></span></a>'
          : '<div class="tt-brand"><span class="tt-brand-mark"><i class="bi bi-ticket-perforated-fill" aria-hidden="true"></i></span><span class="tt-brand-text"><span class="tt-brand-name">Tiny Tickets</span><span class="tt-brand-tenant">ITSM incident desk</span></span></div>'}
        <div class="d-flex align-items-center gap-2">
          ${topRightHtml}
          <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn" data-theme-toggle aria-label="Toggle colour mode"></button>
        </div>
      </header>
      <main class="tt-public-main">
        ${contentHtml}
      </main>
      <footer class="tt-public-foot">
        <span>Tiny Tickets · small, private, data-driven ITSM</span>
        <span>English (UK)</span>
      </footer>
    </div>`;
  bindThemeToggles(app);
  return app;
}
