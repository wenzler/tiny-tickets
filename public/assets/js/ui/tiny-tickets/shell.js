/**
 * Slot/view shell adapter for Tiny Tickets service-desk screens. In framework
 * slots it renders content/header into the framework-owned shell; in direct
 * page tests it delegates to the legacy standalone shell renderer.
 */
import { renderShell as renderLegacyShell, renderPublicLayout } from '../shell.js';

let activeSlot = null;
export function setTinyTicketsSlotContext(context) { activeSlot = context || null; }
export function clearTinyTicketsSlotContext() { activeSlot = null; }
export function hasTinyTicketsSlotContext() { return Boolean(activeSlot && activeSlot.root); }
export { renderPublicLayout };

export function renderShell({ path = '/dashboard', title = '', subtitle = '', actionsHtml = '', contentHtml = '' } = {}) {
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
    const app = document.querySelector('[data-framework-shell]') || root;
    return {
      app, root, contentEl, titleEl, subtitleEl, actionsEl, setHeader,
      sidebarBodyEl: document.querySelector('.tt-framework-sidebar .tt-sidebar-nav') || null,
      setSidebarBody: (html) => {
        const body = document.querySelector('.tt-framework-sidebar .tt-sidebar-nav');
        if (body) body.innerHTML = html;
      },
      closeSidebar: () => {},
    };
  }
  return renderLegacyShell({ path, title, subtitle, actionsHtml, contentHtml, pluginId: 'tiny_tickets' });
}
