/**
 * Frontend module registry. Each management sub-system describes its own
 * routes (lazy page chunks) and navigation entries; app.js and navigation.js
 * consume the registry instead of hard-coding imports and route tables.
 */
import incidents from './incidents.js';
import views from './views.js';
import changes from './changes.js';
import problems from './problems.js';
import serviceRequests from './service-requests.js';
import knowledge from './knowledge.js';
import improvement from './improvement.js';
import customers from './customers.js';
import slm from './slm.js';
import admin from './admin.js';
import assets from './assets.js';
import categories from './categories.js';
import privacy from './privacy.js';

export const MODULES = [
  incidents,
  views,
  changes,
  problems,
  serviceRequests,
  knowledge,
  improvement,
  customers,
  slm,
  admin,
  assets,
  categories,
  privacy,
];
