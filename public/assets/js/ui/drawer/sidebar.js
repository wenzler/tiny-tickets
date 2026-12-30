/**
 * Doc Drawer dynamic drawer tree sidebar component. Data comes from projected
 * AppModel list/detail methods; navigation/root switcher stays inside the
 * framework shell region.
 */
import { escapeHtml } from '../../core/dom.js';
import { canOperation } from '../../core/authorization.js';
import { t } from '../../i18n/messages.js';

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

