/**
 * Shared page-level form controller. Renders a standard two-column create/edit
 * screen with a loading skeleton, loads a data-driven form template and mounts
 * FormRenderer with optional before/side slots.
 */
import { dataSource } from '../data/index.js';
import { t } from '../i18n/messages.js';
import { store } from '../core/store.js';
import { renderShell } from './shell.js';
import { renderTableSkeleton } from './components.js';
import { pageErrorHtml } from './page-error.js';
import { FormRenderer } from './form-renderer.js';

export function createFormScreen({
  path = '',
  title = '',
  subtitle = '',
  actionsHtml = '',
  beforeHtml = '',
  asideHtml = '',
  formCardId = 'tt-form-card',
  shellRenderer = renderShell,
} = {}) {
  const shell = shellRenderer({
    path,
    title,
    subtitle,
    actionsHtml,
    contentHtml: `<div class="row g-4">
      <div class="col-xl-8">
        ${beforeHtml ? `<div data-form-before>${beforeHtml}</div>` : ''}
        <div class="tt-card tt-card-body" id="${formCardId}" data-form-card>${renderTableSkeleton()}</div>
      </div>
      <div class="col-xl-4" data-form-aside>${asideHtml}</div>
    </div>`,
  });
  return {
    shell,
    formCard: shell.app.querySelector('[data-form-card]'),
    beforeHost: shell.app.querySelector('[data-form-before]'),
    asideHost: shell.app.querySelector('[data-form-aside]'),
  };
}

export async function mountFormScreen(screen, navCtx, {
  formName,
  formOptions = {},
  errorTitle = t('ui.formScreen.loadError'),
  onMounted = null,
} = {}) {
  let template;
  try {
    template = await dataSource.getForm(formName);
  } catch (error) {
    if (!navCtx || typeof navCtx.isCurrent !== 'function' || navCtx.isCurrent()) {
      screen.shell.contentEl.innerHTML = pageErrorHtml(error, errorTitle);
    }
    return null;
  }
  if (navCtx && typeof navCtx.isCurrent === 'function' && !navCtx.isCurrent()) return null;
  const host = document.createElement('div');
  screen.formCard.replaceChildren(host);
  const renderer = new FormRenderer({
    form: template,
    meta: store.state.meta,
    permissions: store.state.permissions,
    ...formOptions,
  });
  renderer.mount(host);
  if (typeof onMounted === 'function') await onMounted(renderer, screen);
  return renderer;
}
