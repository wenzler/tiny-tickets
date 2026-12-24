import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderLoginPage } = await import('../../public/assets/js/pages/login.js');
const { renderSetupPage } = await import('../../public/assets/js/pages/setup.js');
const { loadCatalog, setLocale, hasCatalog } = await import('../../public/assets/js/i18n/messages.js');

const originalSetupStatus = dataSource.setupStatus;

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.authenticated = false;
  store.state.loginContext = {
    companyName: 'Northwind Technology Group',
    modules: [
      { id: 'tiny_tickets', label: 'IT service management', description: 'Incidents, changes, problems, service requests and knowledge.', icon: 'bi-diagram-3' },
      { id: 'scope_crepe', label: 'Project delivery', description: 'Projects, backlogs, sprints, boards and ceremonies.', icon: 'bi-kanban' },
    ],
  };
  dataSource.setupStatus = async () => ({ initialized: true });
});

afterEach(() => {
  dataSource.setupStatus = originalSetupStatus;
});

test('login page is neutral, branded with company ITSM and lists enabled modules without tt-brand chrome', () => {
  renderLoginPage();
  const heading = document.querySelector('[data-login-heading]');
  assert.ok(heading);
  assert.equal(heading.textContent.replace(/\s+/g, ' ').trim(), 'Northwind Technology Group - ITSM');
  assert.equal(document.title, 'Northwind Technology Group - ITSM');
  assert.equal(document.querySelectorAll('.tt-brand').length, 0, 'no tt-brand elements on login page');
  assert.doesNotMatch(document.body.textContent, /Tiny Tickets|Calm incident handling/);
  assert.match(document.querySelector('.tt-auth-hero p').textContent, /Welcome to Northwind Technology Group/);
  assert.match(document.querySelector('.tt-auth-card h2').textContent, /Welcome/);
  assert.ok(document.querySelector('#login-form'));
  const modules = document.querySelectorAll('[data-login-module]');
  assert.equal(modules.length, 2);
  assert.equal(modules[0].getAttribute('data-login-module'), 'tiny_tickets');
  assert.match(modules[0].textContent, /IT service management/);
  assert.match(modules[0].textContent, /Incidents, changes, problems/);
  assert.match(modules[1].textContent, /Project delivery/);
  assert.match(document.querySelector('.tt-public-foot').textContent, /Northwind Technology Group - ITSM/);
});

test('public language selector loads the selected catalog on demand before re-rendering', async () => {
  assert.equal(hasCatalog('ru'), false, 'Russian catalog is not preloaded in the English test runtime');
  renderLoginPage();
  const select = document.querySelector('[data-locale-select]');
  assert.ok(select);
  select.value = 'ru';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => hasCatalog('ru') && document.documentElement.lang === 'ru');
  renderLoginPage();
  assert.equal(document.querySelector('#login-title').textContent, 'Добро пожаловать');
  assert.equal(document.querySelector('label[for="login-email"]').textContent, 'Рабочий email');
  assert.match(document.querySelector('.tt-auth-lead').textContent, /Войдите с рабочим email/);
  setLocale('en', { persist: false });
});

test('login page renders translated copy and labels in German', async () => {
  await loadCatalog('de');
  setLocale('de', { persist: false });
  renderLoginPage();
  assert.equal(document.querySelector('#login-title').textContent, 'Willkommen');
  assert.match(document.querySelector('.tt-auth-lead').textContent, /Melden Sie sich mit Ihrer geschäftlichen E-Mail-Adresse/);
  assert.equal(document.querySelector('label[for="login-email"]').textContent, 'Geschäftliche E-Mail');
  assert.equal(document.querySelector('label[for="login-password"]').textContent, 'Passwort');
  assert.match(document.querySelector('#login-submit').textContent, /Anmelden/);
  assert.match(document.querySelector('.tt-auth-switch').textContent, /Probleme bei der Anmeldung/);
  setLocale('en', { persist: false });
});


test('first-run setup renders localized step titles, descriptions and submit labels without [object Object]', async () => {
  const originalGetForm = dataSource.getForm;
  dataSource.setupStatus = async () => ({ initialized: false, timezones: ['UTC'], appName: 'Tiny Tickets' });
  dataSource.getForm = async (name) => {
    if (name !== 'setup') throw new Error('unexpected form ' + name);
    return {
      id: 'setup',
      title: { en: 'Set up your workspace' },
      description: { en: 'Create the first tenant.' },
      submitLabel: { en: 'Create workspace' },
      fields: [],
      sections: [
        { id: 'organisation', title: { en: 'Organisation', de: 'Organisation', ru: 'Организация' }, description: { en: 'Organisation details', de: 'Organisationsdetails', ru: 'Данные организации' }, fields: [] },
        { id: 'administrator', title: { en: 'Master administrator', de: 'Master-Administrator', ru: 'Главный администратор' }, description: { en: 'Administrator details', de: 'Administratordetails', ru: 'Данные администратора' }, fields: [] },
      ],
    };
  };
  try {
    await renderSetupPage();
    const head = await waitFor(() => document.querySelector('[data-step-head] h2'));
    assert.equal(head.textContent, 'Organisation');
    assert.equal(document.querySelector('[data-step-head] p').textContent, 'Organisation details');
    const steps = document.querySelectorAll('[data-steps] .tt-step');
    assert.equal(steps.length, 2);
    assert.match(steps[0].textContent, /Organisation/);
    assert.match(steps[1].textContent, /Master administrator/);
    assert.doesNotMatch(document.querySelector('.tt-setup-card').textContent, /\[object Object\]/);
    assert.equal(document.querySelector('[data-next-label]').textContent, 'Continue');
    document.querySelector('[data-action="next"]').click();
    await waitFor(() => document.querySelector('[data-step-head] h2').textContent === 'Master administrator');
    assert.equal(document.querySelector('[data-step-head] p').textContent, 'Administrator details');
    assert.equal(document.querySelector('[data-next-label]').textContent, 'Create workspace');
    assert.doesNotMatch(document.querySelector('.tt-setup-card').textContent, /\[object Object\]/);
  } finally {
    dataSource.getForm = originalGetForm;
  }
});
