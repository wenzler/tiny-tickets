/**
 * Client-side metadata label/tone/icon resolution for controlled identifiers.
 * The API returns stable IDs/codes; the browser resolves base labels from the
 * metadata bundle and falls back to humanised IDs when a tenant list item is
 * missing.
 */
import { store } from '../core/store.js';
import { t, tOptional } from '../i18n/messages.js';
import { catalogCeremonyLabel, catalogCeremonyStepNotesLabel } from './catalog-labels.js';

const OPTION_META_KEYS = {
  asset_locations: 'assetLocations',
  asset_countries: 'assetCountries',
  service_hours: 'serviceHours',
  availability_targets: 'availabilityTargets',
  asset_vendors: 'assetVendors',
  asset_operating_systems: 'operatingSystems',
  environments: 'environments',
  service_catalog: 'serviceCatalog',
  service_catalog_categories: 'serviceCatalogCategories',
};

export function metaList(name) {
  const meta = store.state.meta || {};
  const direct = meta[name];
  if (Array.isArray(direct)) return direct;
  const mapped = OPTION_META_KEYS[name] ? meta[OPTION_META_KEYS[name]] : null;
  if (Array.isArray(mapped)) return mapped;
  const base = meta.optionLists?.[name]?.base;
  return Array.isArray(base) ? base : [];
}

export function metaEntry(listName, id) {
  if (id === null || id === undefined) return null;
  return metaList(listName).find((item) => String(item.id ?? item.value ?? '') === String(id)) || null;
}

export function humanizeId(value) {
  const text = String(value ?? '').replace(/_/g, ' ').trim();
  return text ? text.replace(/\b\w/g, (c) => c.toUpperCase()) : '';
}

export function metaLabel(listName, id, fallback = '', { short = false } = {}) {
  if (id === null || id === undefined || id === '') return fallback;
  const entry = metaEntry(listName, id);
  const key = short ? (entry?.shortLabelKey ?? entry?.labelKey) : entry?.labelKey;
  const translated = key ? tOptional(key) : null;
  const label = translated ?? (short ? (entry?.shortLabel ?? entry?.label) : (entry?.label ?? entry?.name));
  return String(label || fallback || humanizeId(id) || id);
}

export function metaColor(listName, id, fallback = 'secondary') {
  const entry = metaEntry(listName, id);
  return String(entry?.color || fallback);
}

export function metaIcon(listName, id, fallback = null) {
  const entry = metaEntry(listName, id);
  return entry?.icon || fallback;
}

export function roleEntry(id) {
  return metaEntry('roles', id);
}

export function roleLabel(id, fallback = '') {
  return metaLabel('roles', id, fallback);
}

export function roleColor(id, fallback = 'secondary') {
  return metaColor('roles', id, fallback);
}

export function metaSubcategoryLabel(categoryId, subcategoryId, fallback = '') {
  if (!subcategoryId) return fallback;
  const parent = metaEntry('categories', categoryId);
  const sub = (parent?.subcategories || []).find((item) => String(item.id) === String(subcategoryId));
  const translated = sub?.labelKey ? tOptional(sub.labelKey) : null;
  return String(translated ?? sub?.label ?? fallback ?? humanizeId(subcategoryId) ?? subcategoryId);
}

export function assetOptionLabel(asset) {
  if (!asset) return '';
  const type = metaLabel('assetTypes', asset.type, '');
  const suffix = asset.isDecommissioned || asset.active === false ? t('ui.meta.decommissionedSuffix') : '';
  return `${asset.ciNumber || ''} - ${asset.name || ''}${type ? ` (${type})` : ''}${suffix}`;
}

export const API_TOKEN_TYPE_LABELS = {
  full: 'ui.meta.tokenFull',
  mail_gateway: 'ui.meta.tokenMailGateway',
  sale_sail_inbound: 'ui.meta.tokenSaleSailInbound',
  sale_sail_mail_gateway: 'ui.meta.tokenSaleSailGateway',
  ci_register: 'ui.meta.tokenCiRegister',
  ci_register_update: 'ui.meta.tokenCiRegisterUpdate',
  integration: 'ui.meta.tokenIntegration',
  scim: 'ui.meta.tokenScim',
};

export function apiTokenTypeLabel(type) {
  const key = API_TOKEN_TYPE_LABELS[type];
  return key ? t(key) : String(type || '');
}

export function authHandlerLabel(handler) {
  if (handler === 'ldap') return 'LDAP / Active Directory';
  if (handler === 'local') return t('ui.meta.localAccounts');
  return humanizeId(handler) || t('ui.meta.localAccounts');
}

export function providerLabel(id, meta = store.state.meta || {}) {
  const available = meta.workspacePlugins?.available || {};
  const app = available[id];
  return app?.label || app?.brand || metaLabel('apps', id, humanizeId(id) || id);
}

export function ceremonyLabel(ceremonyId, fallback = '') {
  return catalogCeremonyLabel(ceremonyId, metaLabel('projectCeremonyDefinitions', ceremonyId, metaLabel('ceremonyDefinitions', ceremonyId, fallback || humanizeId(ceremonyId))));
}

export function ceremonyStepNotesLabel(ceremonyId, stepId, fallback = null) {
  const definition = metaEntry('ceremonyDefinitions', ceremonyId) || metaEntry('projectCeremonyDefinitions', ceremonyId);
  const step = (definition?.steps || []).find((item) => String(item.id) === String(stepId));
  const source = String(step?.notesLabel || fallback || t('ui.meta.notes'));
  return catalogCeremonyStepNotesLabel(ceremonyId, stepId, source);
}
