/**
 * Clickable contact cards for tenant users. Any element carrying
 * data-contact-id opens a compact contact modal populated from the tenant
 * directory/user record (LDAP-mapped fields included).
 */
import { coreDataSource as dataSource } from './core/data.js';
import { t } from '../i18n/messages.js';
import { openModal } from './modal.js';
import { escapeHtml, badge, avatar, toast } from '../core/dom.js';
import { metaLabel } from './meta.js';

export function contactButton(userId, name, extraClass = '') {
  if (!userId) return escapeHtml(name || '');
  return `<button type="button" class="tt-contact-link${extraClass ? ' ' + extraClass : ''}" data-contact-id="${escapeHtml(userId)}" title="${escapeHtml(t('ui.contacts.viewDetails'))}">${escapeHtml(name || t('pages.problemDetail.unknown'))}</button>`;
}

function contactBody(c) {
  const rows = [
    [t('ui.contacts.jobTitle'), c.title || '-'],
    [t('catalogue.fields.type.email'), c.email ? `<a href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : '-'],
    [t('catalogue.fields.type.tel'), c.phone ? `<a href="tel:${escapeHtml(String(c.phone).replace(/[^+0-9]/g, ''))}">${escapeHtml(c.phone)}</a>` : '-'],
    [t('ui.contacts.location'), c.location || '-'],
    [t('ui.contacts.roles'), (c.roles || []).length ? c.roles.map((r) => `<span class="tt-chip me-1 mb-1">${escapeHtml(metaLabel('roles', r, r))}</span>`).join('') : '-'],
    [t('ui.contacts.supportGroups'), (c.groups || []).length ? c.groups.map((g) => `<span class="tt-chip me-1 mb-1">${escapeHtml(g.name)}</span>`).join('') : '-'],
    [t('ui.contacts.identitySource'), escapeHtml(c.authSource === 'ldap' ? t('ui.contacts.authLdap') : t('ui.contacts.authLocal'))],
  ];
  const status = c.active === false ? badge(t('pages.groups.inactive'), 'secondary', 'bi-slash-circle') : badge(t('pages.groups.active'), 'success', 'bi-check-circle');
  return `
    <div class="d-flex align-items-center gap-3 mb-3">
      ${avatar(c.name || '?', 'accent', 'lg')}
      <div class="min-w-0">
        <div class="tt-person-name">${escapeHtml(c.name || t('pages.problemDetail.unknown'))}</div>
        <div class="tt-person-sub">${escapeHtml(c.email || '')}</div>
        <div class="mt-1">${status}</div>
      </div>
    </div>
    <dl class="tt-info-list mb-0">
      ${rows.map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd class="fw-normal">${value}</dd></div>`).join('')}
    </dl>`;
}

export async function openContactModal(id) {
  try {
    const contact = await dataSource.getContact(id);
    const modal = openModal({
      title: contact.name || t('ui.contacts.detailsTitle'),
      bodyHtml: contactBody(contact),
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>`,
      size: 'modal-lg',
      scrollable: true,
    });
    modal.show();
  } catch (error) {
    toast(error.message || t('ui.contacts.loadFailed'), { type: 'danger', title: t('ui.contacts.detailsTitle') });
  }
}

export function initContactLinks() {
  if (window.__ttContactLinksBound) return;
  window.__ttContactLinksBound = true;
  document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-contact-id]');
    if (!trigger) return;
    if (trigger.closest('a') && trigger.tagName === 'A') return;
    event.preventDefault();
    event.stopPropagation();
    openContactModal(trigger.dataset.contactId);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    const trigger = event.target.closest('[data-contact-id]');
    if (!trigger || trigger.tagName === 'BUTTON' || trigger.tagName === 'A') return;
    event.preventDefault();
    openContactModal(trigger.dataset.contactId);
  });
}
