/**
 * Generic AppModel method/query/action client. It consumes only the
 * effective-access projection (allowed methods, paths, query/field contracts)
 * and routes calls through the shared dataSource boundary; the server remains
 * the enforcement boundary.
 */
export class FrameworkAccessError extends Error {
  constructor(reason = 'denied_default', message = 'You do not have permission to perform this action.') {
    super(message);
    this.name = 'FrameworkAccessError';
    this.status = 403;
    this.code = 'framework_denied';
    this.reason = reason;
  }
}

export class FrameworkQueryError extends Error {
  constructor(fields = {}, message = 'The query is not allowed for this list.') {
    super(message);
    this.name = 'FrameworkQueryError';
    this.status = 422;
    this.code = 'validation_failed';
    this.fields = fields;
  }
}

const CONTEXT_KEYS = ['activeTeamId', 'workspaceId', 'workspaceType', 'scopeType', 'scopeId'];
const BASE_QUERY_KEYS = new Set([...CONTEXT_KEYS, 'limit', 'offset', 'sort', 'order', 'search']);

function isObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

export function normalizeFilterKey(key) {
  const raw = String(key || '');
  const separator = raw.includes('__') ? '__' : (raw.includes('.') ? '.' : '');
  if (!separator) return { name: raw, operator: null };
  const index = raw.lastIndexOf(separator);
  return { name: raw.slice(0, index), operator: raw.slice(index + separator.length).toLowerCase() };
}

/** Validate a query intent against the projected QueryContract without calling the server. */
export function validateQueryIntent(contract, intent = {}) {
  const errors = {};
  const output = {};
  if (!isObject(intent)) {
    return { valid: false, query: {}, errors: { query: 'Query parameters must be an object.' } };
  }
  for (const key of CONTEXT_KEYS) {
    if (intent[key] !== undefined && intent[key] !== null && intent[key] !== '') {
      output[key] = String(intent[key]);
    }
  }
  if (!contract || typeof contract !== 'object') {
    for (const key of Object.keys(intent)) {
      if (!CONTEXT_KEYS.includes(key) && intent[key] !== undefined && intent[key] !== null && intent[key] !== '') {
        errors[key] = 'This method does not declare a query contract.';
      }
    }
    return { valid: Object.keys(errors).length === 0, query: output, errors };
  }
  const filters = isObject(contract.filters) ? contract.filters : {};
  if (intent.limit !== undefined && intent.limit !== null && intent.limit !== '') {
    const value = Number(intent.limit);
    if (!Number.isInteger(value) || value < 1 || value > Number(contract.maxLimit || 100)) {
      errors.limit = `Limit must be between 1 and ${contract.maxLimit || 100}.`;
    } else {
      output.limit = value;
    }
  }
  if (intent.offset !== undefined && intent.offset !== null && intent.offset !== '') {
    const value = Number(intent.offset);
    if (!Number.isInteger(value) || value < 0) errors.offset = 'Offset must be zero or a positive whole number.';
    else output.offset = value;
  }
  if (intent.sort !== undefined && intent.sort !== null && intent.sort !== '') {
    const allowed = Array.isArray(contract.sorts) ? contract.sorts : [];
    if (!allowed.includes(String(intent.sort))) errors.sort = `Sort must be one of: ${allowed.join(', ')}.`;
    else output.sort = String(intent.sort);
  }
  if (intent.order !== undefined && intent.order !== null && intent.order !== '') {
    const order = String(intent.order).toLowerCase();
    if (!['asc', 'desc'].includes(order)) errors.order = 'Order must be asc or desc.';
    else output.order = order;
  }
  if (intent.search !== undefined && intent.search !== null && intent.search !== '') {
    if (!Array.isArray(contract.search) || contract.search.length === 0) errors.search = 'Search is not allowed for this list.';
    else if (String(intent.search).length > 200) errors.search = 'Search must be 200 characters or fewer.';
    else output.search = String(intent.search);
  }
  if (intent.scopeType !== undefined && intent.scopeType !== null && intent.scopeType !== '') {
    const scope = String(intent.scopeType);
    const allowedScopes = Array.isArray(contract.scopeKinds) ? contract.scopeKinds : ['tenant'];
    if (!allowedScopes.includes(scope)) errors.scopeType = 'Scope type is not allowed for this list.';
    else output.scopeType = scope;
  }
  if (intent.scopeId !== undefined && intent.scopeId !== null && intent.scopeId !== '') {
    output.scopeId = String(intent.scopeId);
  }
  if (output.scopeType && !['tenant', 'platform', 'global', 'owner'].includes(output.scopeType) && !output.scopeId) {
    errors.scopeId = 'This scope requires a scope id.';
  }
  if (output.scopeType && output.scopeId && isObject(contract.scopeValues)) {
    const allowedValues = Array.isArray(contract.scopeValues[output.scopeType]) ? contract.scopeValues[output.scopeType] : [];
    if (allowedValues.length && !allowedValues.includes(output.scopeId)) {
      errors.scopeId = 'The selected scope is outside your allowed scope values.';
    }
  }
  for (const [key, value] of Object.entries(intent)) {
    if (BASE_QUERY_KEYS.has(key) || value === undefined || value === null || value === '') continue;
    const { name, operator } = normalizeFilterKey(key);
    const definition = filters[name];
    if (!definition) {
      errors[key] = 'Unknown query filter.';
      continue;
    }
    const allowedOperators = Array.isArray(definition.operators) ? definition.operators : ['eq'];
    const ops = operator ? [operator] : (Array.isArray(value) ? ['in'] : ['eq']);
    const op = ops[0];
    if (!allowedOperators.includes(op)) {
      errors[key] = `Operator "${op}" is not allowed for filter ${name}.`;
      continue;
    }
    output[key] = value;
  }
  return { valid: Object.keys(errors).length === 0, query: output, errors };
}

export class FrameworkMethodClient {
  constructor(dataSource, projection) {
    this.dataSource = dataSource;
    this.projection = projection;
  }

  app(appId) {
    return this.projection?.apps?.[appId] || null;
  }

  object(appId, objectType) {
    return this.app(appId)?.objects?.[objectType] || null;
  }

  method(appId, objectType, operation) {
    return this.object(appId, objectType)?.methods?.[operation] || null;
  }

  assertAllowed(method) {
    if (!method || method.allowed !== true) {
      throw new FrameworkAccessError(method?.reason || 'denied_default');
    }
  }

  resolvePath(method, params = {}) {
    let path = String(method?.path || '');
    for (const [key, value] of Object.entries(params || {})) {
      if (value === undefined || value === null) continue;
      const encoded = encodeURIComponent(String(value));
      path = path.replace(new RegExp(`\\{${key}\\}|:${key}(?=/|$)`, 'g'), encoded);
    }
    return path;
  }

  async invoke(appId, objectType, operation, { params = {}, query = {}, body = undefined, download = false } = {}) {
    const method = this.method(appId, objectType, operation);
    this.assertAllowed(method);
    const transportQuery = {};
    for (const key of CONTEXT_KEYS) {
      if (query && query[key] !== undefined && query[key] !== null && query[key] !== '') transportQuery[key] = String(query[key]);
    }
    if (method.query) {
      const validation = validateQueryIntent(method.query, query || {});
      if (!validation.valid) {
        throw new FrameworkQueryError(validation.errors);
      }
      Object.assign(transportQuery, validation.query);
    }
    const upper = String(method.httpMethod || 'GET').toUpperCase();
    forward: {
      // Context selector params are also accepted by non-query object methods.
      if (!method.query && query && typeof query === 'object') {
        for (const key of CONTEXT_KEYS) {
          if (query[key] !== undefined && query[key] !== null && query[key] !== '') transportQuery[key] = String(query[key]);
        }
      }
    }
    const payload = await this.dataSource.callAppMethod({
      httpMethod: upper,
      path: this.resolvePath(method, params),
      params,
      query: transportQuery,
      body: !['GET', 'HEAD'].includes(upper) ? (body === undefined ? {} : body) : undefined,
      responseType: download ? 'download' : 'json',
    });
    return payload;
  }

  async list(appId, objectType, operation, { params = {}, query = {} } = {}) {
    const payload = await this.invoke(appId, objectType, operation, { params, query });
    if (Array.isArray(payload?.rows)) {
      return {
        rows: payload.rows,
        total: Number(payload.total ?? payload.rows.length),
        limit: payload.limit ?? query.limit ?? null,
        offset: payload.offset ?? query.offset ?? 0,
        meta: payload.meta || null,
      };
    }
    const rows = Array.isArray(payload?.data?.rows)
      ? payload.data.rows
      : (Array.isArray(payload?.items) ? payload.items : (Array.isArray(payload?.data?.items) ? payload.data.items : []));
    return {
      rows,
      total: Number(payload?.total ?? payload?.data?.total ?? rows.length),
      limit: payload?.limit ?? payload?.data?.limit ?? null,
      offset: payload?.offset ?? payload?.data?.offset ?? 0,
      meta: payload?.meta || payload?.data?.meta || null,
    };
  }

  async count(appId, objectType, operation, { params = {}, query = {} } = {}) {
    const payload = await this.invoke(appId, objectType, operation, { params, query });
    return Number(payload?.total ?? payload?.data?.total ?? 0);
  }

  async read(appId, objectType, operation, { params = {}, query = {} } = {}) {
    const payload = await this.invoke(appId, objectType, operation, { params, query });
    return payload?.data && typeof payload.data === 'object' && !Array.isArray(payload.data) ? payload.data : payload;
  }

  async mutate(appId, objectType, operation, { params = {}, query = {}, body = {} } = {}) {
    const payload = await this.invoke(appId, objectType, operation, { params, query, body });
    return payload?.data !== undefined ? payload.data : payload;
  }
}
