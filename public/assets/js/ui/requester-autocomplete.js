/**
 * Requester name/email autocomplete against active users in the current
 * tenant. Selecting a suggestion fills name, email job title, phone and
 * location fields when present in the form.
 */
import { dataSource } from '../data/index.js';
import { t } from '../i18n/messages.js';
import { escapeHtml } from '../core/dom.js';

export function attachRequesterAutocomplete(renderer, options = {}) {
  const form = renderer?.formEl;
  if (!form) return;
  const fields = {
    name: options.nameField || 'requesterName',
    email: options.emailField || 'requesterEmail',
    jobTitle: options.jobTitleField || 'requesterJobTitle',
    phone: options.phoneField || 'requesterPhone',
    location: options.locationField || 'requesterLocation',
  };
  const nameInput = form.querySelector(`[name="${fields.name}"]`);
  const emailInput = form.querySelector(`[name="${fields.email}"]`);
  if (!nameInput && !emailInput) return;

  const menu = document.createElement('div');
  menu.className = 'tt-suggest-menu d-none';
  menu.setAttribute('role', 'listbox');
  document.body.appendChild(menu);
  let timer = null;
  let items = [];
  let activeIndex = -1;
  let anchorInput = null;

  const hide = () => {
    menu.classList.add('d-none');
    menu.innerHTML = '';
    items = [];
    activeIndex = -1;
  };

  const position = (input) => {
    const rect = input.getBoundingClientRect();
    menu.style.left = `${rect.left + window.scrollX}px`;
    menu.style.top = `${rect.bottom + window.scrollY + 4}px`;
    menu.style.width = `${Math.max(260, rect.width)}px`;
  };

  const apply = (contact) => {
    const setValue = (fieldName, value) => {
      const input = form.querySelector(`[name="${fieldName}"]`);
      if (input) {
        input.value = value || '';
        input.dispatchEvent(new Event('change', { bubbles: true }));
      }
    };
    setValue(fields.name, contact.name || '');
    setValue(fields.email, contact.email || '');
    setValue(fields.jobTitle, contact.title || '');
    setValue(fields.phone, contact.phone || '');
    setValue(fields.location, contact.location || '');
    if (typeof renderer.syncFromDom === 'function') renderer.syncFromDom();
    if (typeof renderer.applyConditions === 'function') renderer.applyConditions();
    hide();
  };

  const render = () => {
    if (!items.length) {
      menu.innerHTML = `<div class="tt-suggest-empty">${escapeHtml(t('ui.requesterAutocomplete.noMatches'))}</div>`;
      menu.classList.remove('d-none');
      return;
    }
    menu.innerHTML = items.map((contact, index) => `
      <button type="button" class="tt-suggest-item${index === activeIndex ? ' active' : ''}" role="option" data-suggest-index="${index}">
        <span class="tt-suggest-name">${escapeHtml(contact.name || contact.email || t('pages.problemDetail.unknown'))}</span>
        <span class="tt-suggest-meta">${escapeHtml([contact.email, contact.title, contact.phone, contact.location].filter(Boolean).join(' · '))}</span>
      </button>`).join('');
    menu.classList.remove('d-none');
  };

  const search = async (input) => {
    const query = input.value.trim();
    try {
      const result = await dataSource.lookupContacts(query);
      if (anchorInput !== input) return;
      items = result.rows || [];
      activeIndex = -1;
      position(input);
      render();
    } catch (error) {
      hide();
    }
  };

  const schedule = (input) => {
    anchorInput = input;
    window.clearTimeout(timer);
    timer = window.setTimeout(() => search(input), 180);
  };

  [nameInput, emailInput].filter(Boolean).forEach((input) => {
    input.setAttribute('autocomplete', 'off');
    input.addEventListener('input', () => schedule(input));
    input.addEventListener('focus', () => { anchorInput = input; schedule(input); });
    input.addEventListener('keydown', (event) => {
      if (menu.classList.contains('d-none')) return;
      if (event.key === 'ArrowDown') {
        event.preventDefault();
        activeIndex = Math.min(items.length - 1, activeIndex + 1);
        render();
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        activeIndex = Math.max(0, activeIndex - 1);
        render();
      } else if (event.key === 'Enter' && activeIndex >= 0 && items[activeIndex]) {
        event.preventDefault();
        apply(items[activeIndex]);
      } else if (event.key === 'Escape') {
        hide();
      }
    });
  });

  menu.addEventListener('mousedown', (event) => {
    // Keep focus on the input while selecting.
    event.preventDefault();
    const button = event.target.closest('[data-suggest-index]');
    if (!button) return;
    const contact = items[Number(button.dataset.suggestIndex)];
    if (contact) apply(contact);
  });

  document.addEventListener('mousedown', (event) => {
    if (menu.contains(event.target) || event.target === nameInput || event.target === emailInput) return;
    hide();
  });
  window.addEventListener('resize', () => { if (!menu.classList.contains('d-none') && anchorInput) position(anchorInput); });
  window.addEventListener('scroll', () => { if (!menu.classList.contains('d-none') && anchorInput) position(anchorInput); }, true);
}
