/**
 * Governance framework custom slot adapters. Mounts rich governance screens
 * inside framework-projected slots and routes every app call through the
 * projected method client.
 */
import { registerFrameworkSlot } from '../../framework/slots.js';
import { setGovernanceDataContext } from './data.js';
import { setGovernanceSlotContext } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';
import { renderGovernancePage } from './lifecycle.js';
import { renderGovernanceCompliancePage } from './compliance.js';
import { renderGovernanceServiceDossiersPage, renderGovernanceServiceDossierPage } from './service-dossier.js';
import { renderGovernanceAuditPage } from './audit.js';
import { renderGovernancePrivacyPage } from './privacy.js';

function currentRoutePath(api, fallback) {
  const route = api?.screen?.metadata?.route || api?.screen?.route;
  if (typeof route === 'string' && route.startsWith('/')) return route;
  const hash = String(window.location.hash || '').replace(/^#/, '').split('?')[0];
  return hash && hash.startsWith('/') ? hash : fallback;
}

function mountGovernanceSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-governance-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.governance.loading'))}</div></div>`;
  setTimeout(() => {
    const path = options.path || currentRoutePath(api, '/governance');
    const navCtx = {
      path,
      query: api?.routeQuery || {},
      params: api?.routeParams || {},
      isCurrent: () => true,
    };
    setGovernanceDataContext(api);
    setGovernanceSlotContext({ root });
    Promise.resolve()
      .then(() => render(navCtx))
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('pages.governance.unableLoad')) });
        toast(error?.message || t('pages.governance.unableLoad'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export async function governanceLifecycleSlot(api) { return mountGovernanceSlot(api, renderGovernancePage, { path: '/governance' }); }
export async function governanceComplianceSlot(api) { return mountGovernanceSlot(api, renderGovernanceCompliancePage, { path: '/governance/compliance' }); }
export async function governanceServiceDossiersSlot(api) { return mountGovernanceSlot(api, renderGovernanceServiceDossiersPage, { path: '/governance/services' }); }
export async function governanceServiceDossierSlot(api) { return mountGovernanceSlot(api, renderGovernanceServiceDossierPage); }
export async function governanceAuditSlot(api) { return mountGovernanceSlot(api, renderGovernanceAuditPage, { path: '/governance/audit' }); }
export async function governancePrivacySlot(api) { return mountGovernanceSlot(api, renderGovernancePrivacyPage, { path: '/governance/privacy' }); }

export function registerGovernanceSlots() {
  registerFrameworkSlot('governance-lifecycle', governanceLifecycleSlot);
  registerFrameworkSlot('governance-compliance', governanceComplianceSlot);
  registerFrameworkSlot('governance-service-dossiers', governanceServiceDossiersSlot);
  registerFrameworkSlot('governance-service-dossier', governanceServiceDossierSlot);
  registerFrameworkSlot('governance-audit', governanceAuditSlot);
  registerFrameworkSlot('governance-privacy', governancePrivacySlot);
}
registerGovernanceSlots();
