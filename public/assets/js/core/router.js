/**
 * Tiny hash router. Routes look like "#/tickets/:id?tab=timeline".
 * Each navigation gets an isCurrent() helper so slow page loads can stop
 * writing into the DOM after the user has already navigated away.
 */
function parseHash() {
  const raw = window.location.hash ? window.location.hash.slice(1) : '/';
  const [pathPart, queryPart = ''] = raw.split('?');
  let path = pathPart || '/';
  if (!path.startsWith('/')) path = '/' + path;
  const query = {};
  new URLSearchParams(queryPart).forEach((value, key) => {
    query[key] = value;
  });
  return { path, query };
}

export class Router {
  constructor({ fallback = () => {} } = {}) {
    this.routes = [];
    this.fallback = fallback;
    this.currentNavigation = 0;
    this.started = false;
  }

  add(pattern, handler, meta = {}) {
    const paramNames = [];
    const regexSource = pattern
      .split('/')
      .map((part) => {
        if (part.startsWith(':')) {
          paramNames.push(part.slice(1));
          return '([^/]+)';
        }
        return part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      })
      .join('/');
    this.routes.push({ regex: new RegExp(`^${regexSource}$`), paramNames, handler, meta, pattern });
    return this;
  }

  match(path) {
    for (const route of this.routes) {
      const match = route.regex.exec(path);
      if (match) {
        const params = {};
        route.paramNames.forEach((name, index) => {
          params[name] = decodeURIComponent(match[index + 1]);
        });
        return { ...route, params };
      }
    }
    return null;
  }

  async resolve() {
    const navigation = ++this.currentNavigation;
    const { path, query } = parseHash();
    const matched = this.match(path);
    const isCurrent = () => navigation === this.currentNavigation;
    try {
      if (matched) {
        await matched.handler({ path, params: matched.params, query, isCurrent, pattern: matched.pattern });
      } else {
        await this.fallback({ path, query, isCurrent });
      }
    } catch (error) {
      if (isCurrent()) throw error;
    }
  }

  navigate(path, { replace = false } = {}) {
    const target = path.startsWith('#') ? path : `#${path.startsWith('/') ? path : '/' + path}`;
    if (window.location.hash === target) {
      this.resolve();
      return;
    }
    if (replace) {
      window.history.replaceState(null, '', target);
      this.resolve();
    } else {
      window.location.hash = target;
    }
  }

  start() {
    if (this.started) return;
    this.started = true;
    window.addEventListener('hashchange', () => {
      this.resolve().catch((error) => console.error('Navigation failed', error));
    });
    this.resolve().catch((error) => console.error('Navigation failed', error));
  }
}

export { parseHash };
