/**
 * Core administration framework custom slot adapters. Mounts the existing rich
 * administration pages inside framework-projected slots and routes calls
 * through the projected core method adapter.
 */
import { registerFrameworkSlot } from '../../framework/slots.js';
import { setCoreDataContext } from './data.js';
import { setCoreSlotContext } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';
import { renderPlatformPage } from './platform.js';
import { renderTenantsPage } from './tenants.js';
import { renderTenantStoragePage } from './tenant-storage.js';
import { renderUsersPage } from './users.js';
import { renderGroupsPage } from './groups.js';
import { renderMailPage } from './mail.js';
import { renderNotificationsPage } from './notifications.js';
import { renderNotificationSettingsPage } from './notification-settings.js';
import { renderIntegrationsPage } from './integrations.js';
import { renderI18nPage } from './i18n.js';
import { renderCategoriesPage } from './categories.js';
import { renderAccountSecurityPage } from './account-security.js';
import { renderPrivacyPage } from '../governance/privacy.js';

function routePath(api, fallback) {
  let route = api?.screen?.metadata?.route || api?.screen?.route;
  if (typeof route === 'string' && route.startsWith('/')) {
    Object.entries(api?.routeParams || {}).forEach(([key, value]) => {
      route = route.replace(new RegExp(`:${key}(?=/|$)`), encodeURIComponent(String(value ?? '')));
    });
    if (!route.includes(':')) return route;
  }
  const hash = String(window.location.hash || '').replace(/^#/, '').split('?')[0];
  return hash && hash.startsWith('/') ? hash : fallback;
}

function mountSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-core-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('ui.table.loading'))}</div></div>`;
  setTimeout(() => {
    const navCtx = {
      path: options.path || routePath(api, '/admin/overview'),
      query: api?.routeQuery || {},
      params: api?.routeParams || {},
      isCurrent: () => true,
    };
    setCoreDataContext(api);
    setCoreSlotContext({ root });
    Promise.resolve()
      .then(() => render(navCtx))
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('ui.table.loadingFailed')) });
        toast(error?.message || t('ui.table.loadingFailed'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export function registerCoreSlots() {
  registerFrameworkSlot('core-admin-overview', (api) => mountSlot(api, renderPlatformPage, { path: '/admin/overview' }));
  registerFrameworkSlot('core-admin-auth', (api) => mountSlot(api, renderPlatformPage, { path: '/admin/auth' }));
  registerFrameworkSlot('core-admin-apps', (api) => mountSlot(api, renderPlatformPage, { path: '/admin/apps' }));
  registerFrameworkSlot('core-admin-tenants', (api) => mountSlot(api, renderTenantsPage, { path: '/admin/tenants' }));
  registerFrameworkSlot('core-admin-users', (api) => mountSlot(api, renderUsersPage, { path: '/admin/users' }));
  registerFrameworkSlot('core-admin-storage', (api) => mountSlot(api, renderTenantStoragePage, { path: '/admin/storage' }));
  registerFrameworkSlot('core-admin-integrations', (api) => mountSlot(api, renderIntegrationsPage, { path: '/admin/integrations' }));
  registerFrameworkSlot('core-admin-mail', (api) => mountSlot(api, renderMailPage, { path: '/admin/mail' }));
  registerFrameworkSlot('core-admin-notifications', (api) => mountSlot(api, renderNotificationsPage, { path: '/admin/notifications' }));
  registerFrameworkSlot('core-admin-notification-settings', (api) => mountSlot(api, renderNotificationSettingsPage, { path: '/admin/notification-settings' }));
  registerFrameworkSlot('core-admin-i18n', (api) => mountSlot(api, renderI18nPage, { path: '/admin/i18n' }));
  registerFrameworkSlot('core-data-categories', (api) => mountSlot(api, renderCategoriesPage, { path: '/data' }));
  registerFrameworkSlot('core-data-groups', (api) => mountSlot(api, renderGroupsPage, { path: '/data/groups' }));
  registerFrameworkSlot('core-account-security', (api) => mountSlot(api, renderAccountSecurityPage, { path: '/account/security' }));
  registerFrameworkSlot('core-privacy', (api) => {
    const root = document.createElement('div');
    root.className = 'tt-core-slot';
    setTimeout(() => {
      setCoreDataContext(api);
      setCoreSlotContext({ root });
      renderPrivacyPage();
    }, 0);
    return root;
  });
}
registerCoreSlots();
