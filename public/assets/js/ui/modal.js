/**
 * Bootstrap modal helpers. `openFormModal` combines a modal with the
 * data-driven FormRenderer so every admin dialog shares the same behaviour:
 * template loading, validation errors, busy state, escape and backdrop close.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';
import { FormRenderer } from './form-renderer.js';
import { localizedText } from './i18n-text.js';

export function openModal({
  title,
  bodyHtml = '',
  footerHtml = '',
  size = '',
  scrollable = false,
  onShown = null,
} = {}) {
  const wrapper = document.createElement('div');
  wrapper.className = 'modal fade';
  wrapper.tabIndex = -1;
  wrapper.setAttribute('aria-hidden', 'true');
  const dialogClass = ['modal-dialog', 'modal-dialog-centered', size, scrollable ? 'modal-dialog-scrollable' : ''].filter(Boolean).join(' ');
  wrapper.innerHTML = `
    <div class="${dialogClass}">
      <div class="modal-content tt-modal">
        <div class="modal-header">
          <h2 class="modal-title fs-5" data-modal-title></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="${escapeHtml(t('ui.modal.close'))}"></button>
        </div>
        <div class="modal-body" data-modal-body></div>
        ${footerHtml ? `<div class="modal-footer" data-modal-footer>${footerHtml}</div>` : ''}
      </div>
    </div>`;
  wrapper.querySelector('[data-modal-title]').textContent = title || '';
  const body = wrapper.querySelector('[data-modal-body]');
  body.innerHTML = bodyHtml;
  document.body.appendChild(wrapper);
  const modal = new window.bootstrap.Modal(wrapper, { backdrop: true, keyboard: true, focus: true });
  let shown = false;
  wrapper.addEventListener('shown.bs.modal', () => { shown = true; });
  const hideModal = () => {
    if (shown) {
      modal.hide();
      return;
    }
    // Bootstrap ignores hide() while the show transition is still running.
    // Defer the hide until the modal has finished showing, then close it.
    wrapper.addEventListener('shown.bs.modal', () => modal.hide(), { once: true });
  };
  let shownHandler = null;
  if (typeof onShown === 'function') {
    shownHandler = () => onShown(api);
    wrapper.addEventListener('shown.bs.modal', shownHandler, { once: true });
  }
  wrapper.addEventListener('hidden.bs.modal', () => {
    wrapper.remove();
    modal.dispose();
  });
  // Links inside modal content should close the dialog before navigating to
  // the hash route; without this Bootstrap's dismiss handling or the body-level
  // modal can swallow the click / leave the old modal covering the new page.
  wrapper.addEventListener('click', (event) => {
    const dismiss = event.target.closest('[data-bs-dismiss="modal"]');
    if (dismiss && wrapper.contains(dismiss)) {
      event.preventDefault();
      event.stopPropagation();
      hideModal();
      return;
    }
    const link = event.target.closest('a[href^="#/"]');
    if (!link || link.target === '_blank') return;
    const href = link.getAttribute('href');
    if (!href) return;
    event.preventDefault();
    hideModal();
    window.location.hash = href;
  });
  const api = {
    el: wrapper,
    modal,
    body,
    show() {
      modal.show();
    },
    hide() {
      hideModal();
    },
    setTitle(nextTitle) {
      wrapper.querySelector('[data-modal-title]').textContent = nextTitle || '';
    },
  };
  return api;
}

/**
 * Open a data-driven form inside a modal.
 * @returns {Promise<any>} resolves with the value returned by onSubmit after success.
 */
export async function openFormModal({
  title,
  formName,
  values = {},
  context = {},
  size = 'modal-lg',
  submitLabel = null,
  busyLabel = null,
  onSubmit,
  intro = null,
  onRenderer = null,
  localDateTime = false,
}) {
  const template = await dataSource.getForm(formName);
  const formId = `tt-modal-form-${Date.now()}-${Math.floor(Math.random() * 100000)}`;
  const label = submitLabel || localizedText(template.submitLabel, '') || t('actions.save');
  const resolvedBusyLabel = busyLabel || t('ui.modal.saving');
  const templateDescription = localizedText(template.description, '');
  const introHtml = intro === null ? (templateDescription ? `<p class="text-body-secondary small mb-3">${escapeHtml(templateDescription)}</p>` : '') : intro;
  const controller = openModal({
    title,
    size,
    scrollable: true,
    bodyHtml: `<div class="tt-modal-form">${introHtml}<div data-form-host></div></div>`,
    footerHtml: `
      <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('ui.modal.cancel'))}</button>
      <button type="submit" form="${formId}" class="btn btn-primary" data-modal-submit>${escapeHtml(label)}</button>`,
  });

  return new Promise((resolve, reject) => {
    let settled = false;
    const submitButton = controller.el.querySelector('[data-modal-submit]');
    const host = controller.el.querySelector('[data-form-host]');

    const renderer = new FormRenderer({
      form: template,
      meta: store.state.meta,
      permissions: store.state.permissions,
      values,
      context,
      formId,
      localDateTime,
      showSubmit: false,
      onSubmit: async (payload, instance) => {
        const result = await onSubmit(payload, instance);
        if (!settled) {
          settled = true;
          controller.hide();
          resolve(result);
        }
      },
      onError: (error) => {
        if (!settled && !error.fields) {
          reject(error);
        }
      },
    });

    renderer.mount(host);
    if (typeof onRenderer === 'function') onRenderer(renderer, controller);
    controller.el.addEventListener('tt:busy', (event) => {
      const busy = Boolean(event.detail && event.detail.busy);
      submitButton.disabled = busy;
      submitButton.innerHTML = busy
        ? `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(resolvedBusyLabel)}`
        : escapeHtml(label);
    });

    controller.el.addEventListener('hidden.bs.modal', () => {
      if (!settled) {
        settled = true;
        resolve(null); // dismissed by the user
      }
    });

    controller.show();
    controller.el.addEventListener('shown.bs.modal', () => renderer.focusFirst(), { once: true });
  });
}
