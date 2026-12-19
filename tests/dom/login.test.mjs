import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderLoginPage } = await import('../../public/assets/js/pages/login.js');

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
