/**
 * Slot/view shell adapter for Doc Drawer screen components. In framework slots
 * it renders content/header into the framework-owned shell and a custom drawer
 * tree region inside the framework sidebar; in direct view tests it delegates
 * to the generic fallback shell renderer with the Doc Drawer context.
 */
import { renderShell as renderLegacyShell } from '../shell.js';

let activeSlot = null;
export function setDrawerSlotContext(context) { activeSlot = context || null; }
export function clearDrawerSlotContext() { activeSlot = null; }
export function hasDrawerSlotContext() { return Boolean(activeSlot && activeSlot.root); }

export function renderShell({ path = '/drawer', title = '', subtitle = '', actionsHtml = '', contentHtml = '' } = {}) {
  if (activeSlot && activeSlot.root) {
    const root = activeSlot.root;
    root.innerHTML = `<div class="tt-page-body" data-page-body>${contentHtml}</div>`;
    const contentEl = root.querySelector('[data-page-body]');
    const titleEl = document.querySelector('[data-framework-title]');
    const subtitleEl = document.querySelector('[data-framework-subtitle]');
    const actionsEl = document.querySelector('[data-framework-page-actions]');
    const setHeader = ({ title: nextTitle, subtitle: nextSubtitle, actionsHtml: nextActions } = {}) => {
      if (nextTitle !== undefined && titleEl) titleEl.textContent = String(nextTitle);
      if (nextSubtitle !== undefined && subtitleEl) subtitleEl.textContent = String(nextSubtitle);
      if (nextActions !== undefined && actionsEl) actionsEl.innerHTML = String(nextActions);
    };
    setHeader({ title, subtitle, actionsHtml });
    let sidebarBodyEl = document.querySelector('[data-framework-drawer-sidebar]');
    if (!sidebarBodyEl) {
      const nav = document.querySelector('.tt-framework-sidebar .tt-sidebar-nav');
      if (nav) {
        Array.from(nav.children).forEach((child) => {
          if (!child.hasAttribute('data-framework-drawer-sidebar')) child.hidden = true;
        });
        sidebarBodyEl = nav.querySelector('[data-framework-drawer-sidebar]');
        if (!sidebarBodyEl) {
          sidebarBodyEl = document.createElement('div');
          sidebarBodyEl.setAttribute('data-framework-drawer-sidebar', '');
          nav.appendChild(sidebarBodyEl);
        }
      }
    }
    const app = document.querySelector('[data-framework-shell]') || root;
    return {
      app, root, contentEl, titleEl, subtitleEl, actionsEl, setHeader,
      sidebarBodyEl, setSidebarBody: (html) => { if (sidebarBodyEl) sidebarBodyEl.innerHTML = html; },
      closeSidebar: () => {},
    };
  }
  return renderLegacyShell({ path, title, subtitle, actionsHtml, contentHtml, pluginId: 'doc_drawer' });
}
