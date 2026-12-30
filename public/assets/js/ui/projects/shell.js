/**
 * Slot/view shell adapter for Scope Crepe screen components. Inside framework
 * custom slots it renders page content into the projected content region and
 * updates the framework-owned header; in direct view tests it renders a
 * standalone page container.
 */
let activeSlot = null;

export function setProjectSlotContext(context) {
  activeSlot = context || null;
}

export function clearProjectSlotContext() {
  activeSlot = null;
}

export function hasProjectSlotContext() {
  return Boolean(activeSlot && activeSlot.root);
}

export function renderShell({ title = '', subtitle = '', actionsHtml = '', contentHtml = '' } = {}) {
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
    return { app, root, contentEl, titleEl, subtitleEl, actionsEl, setHeader, sidebarBodyEl: null, setSidebarBody: () => {}, closeSidebar: () => {} };
  }
  const current = document.getElementById('app');
  const app = current
    ? (() => { const next = current.cloneNode(false); current.replaceWith(next); return next; })()
    : document.body.appendChild(Object.assign(document.createElement('div'), { id: 'app' }));
  app.innerHTML = `<div class="tt-content"><div class="tt-content-inner">
    <div class="tt-page-head">
      <div class="min-w-0"><h1 class="tt-page-title" data-page-title></h1><p class="tt-page-subtitle" data-page-subtitle></p></div>
      <div class="tt-page-actions" data-page-actions></div>
    </div>
    <div class="tt-page-body" data-page-body>${contentHtml}</div>
  </div></div>`;
  const contentEl = app.querySelector('[data-page-body]');
  const titleEl = app.querySelector('[data-page-title]');
  const subtitleEl = app.querySelector('[data-page-subtitle]');
  const actionsEl = app.querySelector('[data-page-actions]');
  const setHeader = ({ title: nextTitle, subtitle: nextSubtitle, actionsHtml: nextActions } = {}) => {
    if (nextTitle !== undefined) titleEl.textContent = String(nextTitle);
    if (nextSubtitle !== undefined) subtitleEl.textContent = String(nextSubtitle);
    if (nextActions !== undefined) actionsEl.innerHTML = String(nextActions);
  };
  setHeader({ title, subtitle, actionsHtml });
  return { app, root: app, contentEl, titleEl, subtitleEl, actionsEl, setHeader, sidebarBodyEl: null, setSidebarBody: () => {}, closeSidebar: () => {} };
}
