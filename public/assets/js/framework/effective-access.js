/**
 * Effective-access projection client and URL context helpers.
 * The projection is the sole browser authorization/UI contract; this module
 * never reads role names, permission bundles or derives local policy rules.
 */
export const CONTEXT_KEYS = ['activeTeamId', 'workspaceId', 'workspaceType', 'scopeType', 'scopeId'];

export function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

export function normalizeFrameworkContext(context = {}) {
  const out = {};
  if (!isPlainObject(context)) return out;
  for (const key of CONTEXT_KEYS) {
    if (context[key] !== undefined && context[key] !== null && String(context[key]).trim() !== '') {
      out[key] = String(context[key]).trim();
    }
  }
  if (!out.activeTeamId && context.teamId !== undefined && context.teamId !== null && String(context.teamId).trim() !== '') {
    out.activeTeamId = String(context.teamId).trim();
  }
  return out;
}

export function parseHashQuery(hash = '') {
  const raw = String(hash || '').replace(/^#/, '');
  const queryIndex = raw.indexOf('?');
  if (queryIndex < 0) return { path: raw || '/', query: {} };
  const path = raw.slice(0, queryIndex) || '/';
  const query = {};
  new URLSearchParams(raw.slice(queryIndex + 1)).forEach((value, key) => {
    query[key] = value;
  });
  return { path, query };
}

export function contextFromQuery(query = {}) {
  return normalizeFrameworkContext(query || {});
}

export function buildFrameworkQuery(query = {}, context = {}) {
  const merged = {};
  if (isPlainObject(query)) {
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== null && String(value) !== '') merged[key] = String(value);
    }
  }
  for (const key of CONTEXT_KEYS) {
    const value = context[key];
    if (value !== undefined && value !== null && String(value) !== '') merged[key] = String(value);
    else delete merged[key];
  }
  return merged;
}

export function hashWithContext(path, existingQuery = {}, context = {}) {
  const query = buildFrameworkQuery(existingQuery, context);
  const params = new URLSearchParams();
  Object.entries(query).forEach(([key, value]) => params.set(key, value));
  const suffix = params.toString() ? `?${params.toString()}` : '';
  const cleanPath = String(path || '/').startsWith('/') ? String(path || '/') : `/${path}`;
  return `#${cleanPath}${suffix}`;
}

export class EffectiveAccessClient {
  constructor(dataSource) {
    this.dataSource = dataSource;
  }

  async fetch(context = {}, options = {}) {
    const normalized = normalizeFrameworkContext(context);
    if (isPlainObject(options)) {
      for (const key of ['view', 'app']) {
        if (typeof options[key] === 'string' && options[key].trim() !== '') {
          normalized[key] = options[key].trim();
        }
      }
    }
    const projection = await this.dataSource.getEffectiveAccess(normalized);
    if (!isPlainObject(projection)) {
      throw new Error('Effective access projection is unavailable.');
    }
    return projection;
  }
}
