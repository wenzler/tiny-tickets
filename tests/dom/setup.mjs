/**
 * Minimal jsdom + real Bootstrap test environment for the browser UI modules.
 * tests/dom/*.test.mjs run with:  npm run test:dom
 */
import { JSDOM } from 'jsdom';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { registerTemplates } from '../../public/assets/js/ui/view.js';
import { registerCatalog, setLocale } from '../../public/assets/js/i18n/messages.js';
import { registerPageDescriptor } from '../../public/assets/js/ui/page-descriptors.js';
import enMessages from '../../public/assets/js/i18n/locales/en.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '../..');
for (const file of ['layouts.html', 'components.html']) {
  registerTemplates(fs.readFileSync(path.join(root, 'public/assets/templates', file), 'utf8'));
}
registerCatalog('en', enMessages);
setLocale('en', { persist: false });
const pagesDir = path.join(root, 'public/assets/pages');
if (fs.existsSync(pagesDir)) {
  for (const file of fs.readdirSync(pagesDir).filter((entry) => entry.endsWith('.json'))) {
    registerPageDescriptor(file.replace(/\.json$/, ''), JSON.parse(fs.readFileSync(path.join(pagesDir, file), 'utf8')));
  }
}
const bootstrapJs = fs.readFileSync(path.join(root, 'public/assets/vendor/bootstrap/bootstrap.bundle.min.js'), 'utf8');
const jqueryJs = fs.readFileSync(path.join(root, 'public/assets/vendor/jquery/jquery.min.js'), 'utf8');
const bootstrapTableJs = fs.readFileSync(path.join(root, 'public/assets/vendor/bootstrap-table/bootstrap-table.min.js'), 'utf8');

export const sleep = (ms = 20) => new Promise((resolve) => setTimeout(resolve, ms));

export async function waitFor(predicate, { timeout = 4000, interval = 15 } = {}) {
  const started = Date.now();
  let lastError = null;
  while (Date.now() - started < timeout) {
    try {
      const value = predicate();
      if (value) return value;
    } catch (error) {
      lastError = error;
    }
    await sleep(interval);
  }
  throw lastError || new Error('Timed out waiting for DOM condition');
}

export function createDom() {
  const dom = new JSDOM(
    '<!doctype html><html data-bs-theme="dark"><head><meta name="tiny-tickets-base-path" content=""></head><body><div id="app" class="app-root"></div></body></html>',
    { url: 'http://localhost/', pretendToBeVisual: true, runScripts: 'dangerously' },
  );
  const { window } = dom;
  window.eval(jqueryJs);
  window.eval(bootstrapJs);
  window.eval(bootstrapTableJs);
  if (!window.matchMedia) {
    window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
  }
  return dom;
}

export function installGlobals(dom) {
  const { window } = dom;
  const globals = {
    window,
    document: window.document,
    navigator: window.navigator,
    HTMLElement: window.HTMLElement,
    Element: window.Element,
    Node: window.Node,
    DocumentFragment: window.DocumentFragment,
    Event: window.Event,
    CustomEvent: window.CustomEvent,
    KeyboardEvent: window.KeyboardEvent,
    MouseEvent: window.MouseEvent,
    FocusEvent: window.FocusEvent,
    FormData: window.FormData,
    File: window.File,
    Blob: window.Blob,
    FileList: window.FileList,
    getComputedStyle: window.getComputedStyle.bind(window),
    requestAnimationFrame: window.requestAnimationFrame.bind(window),
    cancelAnimationFrame: window.cancelAnimationFrame.bind(window),
    localStorage: window.localStorage,
    location: window.location,
  };
  Object.entries(globals).forEach(([key, value]) => {
    Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
  });
  window.URL.createObjectURL = window.URL.createObjectURL || (() => 'blob:mock');
  window.URL.revokeObjectURL = window.URL.revokeObjectURL || (() => {});
  return window;
}

/** Fresh DOM body/session state used before each test. */
export function resetDomState(dom, store) {
  const { window } = dom;
  window.document.body.innerHTML = '<div id="app" class="app-root"></div>';
  window.document.body.className = '';
  window.document.querySelectorAll('.modal-backdrop').forEach((el) => el.remove());
  window.location.hash = '';
  if (store) {
    Object.assign(store.state, {
      initialized: true,
      authenticated: true,
      csrfToken: 'csrf-test',
      user: { id: 'usr_demo', name: 'Dana Demo', email: 'demo', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator' },
      tenant: { id: 'ten_demo', name: 'Northwind Technology Group', slug: 'northwind-tech', timezone: 'UTC', brandColor: '#4f8cff' },
      tenants: [],
      permissions: ['*'],
      access: null,
      meta: { app: { name: 'Tiny Tickets', version: '1.5.0' }, roles: [], groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [] },
      serverOffsetMs: 0,
      platformAdmin: false,
      masterAdmin: false,
    });
  }
  return window;
}
