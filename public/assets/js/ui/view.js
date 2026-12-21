/**
 * Tiny browser-native template runtime.
 *
 * Templates live in static HTML files as native <template> elements. The
 * runtime parses them once per document, clones them and fills explicit
 * markers:
 *   data-i18n="key"                 -> translated textContent via stable message key
 *   data-i18n-attr="attr:key; ..."   -> translated attribute values
 *   data-tt-text="prop"             -> textContent (escaped by the DOM)
 *   data-tt-class="prop"            -> add whitespace-separated class tokens
 *   data-tt-attr="name:prop; ..."   -> set attributes (safe URL check)
 *   data-tt-if="prop"               -> remove element when prop is falsy
 *   data-tt-slot="name"             -> replace children with trusted node/HTML
 *   data-tt-html="prop"             -> explicit trusted HTML property
 *
 * No expression language, no inline handlers and no eval are supported.
 */
import { t } from '../i18n/messages.js';

const templateSources = new Map();
const parsedByDocument = new WeakMap();
const MAX_TEMPLATE_CACHE = 64;
let loadingPromise = null;

function parseTemplateSources(html) {
  const source = String(html ?? '');
  const marker = /<template\b[^>]*\bid=["']([^"']+)["'][^>]*>([\s\S]*?)<\/template>/gi;
  let match;
  let count = 0;
  while ((match = marker.exec(source)) !== null) {
    templateSources.set(match[1], match[2].trim());
    count += 1;
  }
  if (templateSources.size > MAX_TEMPLATE_CACHE) {
    const oldest = templateSources.keys().next().value;
    templateSources.delete(oldest);
  }
  return count;
}

/** Register an HTML fragment containing one or more <template id="..."> blocks. */
export function registerTemplates(html) {
  return parseTemplateSources(html);
}

export function resetTemplates() {
  templateSources.clear();
  loadingPromise = null;
}

export function hasTemplate(id) {
  return templateSources.has(String(id));
}

function templateUrls() {
  const meta = typeof document !== 'undefined' ? document.querySelector('meta[name="tiny-tickets-base-path"]') : null;
  const base = String(meta?.getAttribute('content') || '').replace(/\/+$/, '');
  return [`${base}/assets/templates/layouts.html`, `${base}/assets/templates/components.html`];
}

/**
 * Load the default static template bundles once. Tests register templates
 * directly through registerTemplates(); production loads the cached files.
 */
export async function ensureTemplates() {
  if (templateSources.has('tt-badge') && templateSources.has('tt-page-layout')) return;
  if (loadingPromise) return loadingPromise;
  loadingPromise = (async () => {
    const urls = templateUrls();
    const responses = await Promise.all(urls.map((url) => fetch(url, { credentials: 'same-origin' })));
    responses.forEach((response) => {
      if (!response.ok) throw new Error(`Unable to load UI templates (${response.status}).`);
    });
    const bodies = await Promise.all(responses.map((response) => response.text()));
    bodies.forEach(registerTemplates);
  })().finally(() => {
    loadingPromise = null;
  });
  return loadingPromise;
}

function templateElement(id) {
  const source = templateSources.get(id);
  if (!source || typeof document === 'undefined') return null;
  let cache = parsedByDocument.get(document);
  if (!cache) {
    cache = new Map();
    parsedByDocument.set(document, cache);
  }
  let element = cache.get(id);
  if (!element) {
    element = document.createElement('template');
    element.innerHTML = source;
    cache.set(id, element);
  }
  return element;
}

function safeTokens(value) {
  return String(value ?? '')
    .split(/\s+/)
    .map((token) => token.trim())
    .filter((token) => /^[a-zA-Z0-9_-]+$/.test(token));
}

function safeAttributeValue(name, value) {
  if (value === null || value === undefined || value === false) return null;
  const text = String(value);
  if (name === 'href' || name === 'src' || name === 'xlink:href') {
    const trimmed = text.trim();
    if (/^\s*(javascript|vbscript|data):/i.test(trimmed)) return '#';
    return trimmed;
  }
  return text;
}

function appendSlotContent(element, content) {
  if (content === null || content === undefined) {
    element.replaceChildren();
    return;
  }
  if (Array.isArray(content)) {
    element.replaceChildren();
    content.forEach((part) => {
      if (part === null || part === undefined) return;
      if (typeof part === 'string') {
        const template = document.createElement('template');
        template.innerHTML = part;
        element.appendChild(template.content);
      } else if (typeof part === 'object' && 'nodeType' in part) {
        element.appendChild(part);
      } else {
        element.appendChild(document.createTextNode(String(part)));
      }
    });
    return;
  }
  if (typeof content === 'object' && 'nodeType' in content) {
    element.replaceChildren(content);
    return;
  }
  // String slots are trusted composed-component markup, never raw user data.
  if (typeof content === 'string') {
    element.innerHTML = content;
    return;
  }
  element.textContent = String(content);
}

/**
 * Render a registered template into a cloned DOM element. Returns null when
 * the template is unknown so callers can fall back gracefully.
 */
export function renderTemplate(id, props = {}) {
  const template = templateElement(String(id));
  if (!template) return null;
  const fragment = template.content.cloneNode(true);

  const conditional = [...fragment.querySelectorAll('[data-tt-if]')];
  if (fragment.firstElementChild && fragment.firstElementChild.hasAttribute('data-tt-if')) {
    conditional.push(fragment.firstElementChild);
  }
  for (const element of conditional) {
    const key = element.getAttribute('data-tt-if');
    if (!key) continue;
    if (!props[key]) element.remove();
  }

  const root = fragment.firstElementChild;
  if (!root) return null;
  const elements = [root, ...root.querySelectorAll('*')];
  for (const element of elements) {
    const i18nKey = element.getAttribute('data-i18n');
    if (i18nKey) element.textContent = t(i18nKey);

    const i18nAttrSpec = element.getAttribute('data-i18n-attr');
    if (i18nAttrSpec) {
      for (const pair of i18nAttrSpec.split(';')) {
        const [rawName, key] = pair.split(':').map((part) => part.trim());
        if (!rawName || !key) continue;
        if (!/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/.test(rawName)) continue;
        const value = safeAttributeValue(rawName, t(key));
        if (value === null) element.removeAttribute(rawName);
        else element.setAttribute(rawName, value);
      }
    }

    const textKey = element.getAttribute('data-tt-text');
    if (textKey !== null) {
      const value = props[textKey];
      element.textContent = value === null || value === undefined ? '' : String(value);
    }

    const htmlKey = element.getAttribute('data-tt-html');
    if (htmlKey !== null) {
      const value = props[htmlKey];
      element.innerHTML = value === null || value === undefined ? '' : String(value);
    }

    const slotKey = element.getAttribute('data-tt-slot');
    if (slotKey !== null) {
      if (Object.prototype.hasOwnProperty.call(props, slotKey)) {
        appendSlotContent(element, props[slotKey]);
      }
    }

    const classKey = element.getAttribute('data-tt-class');
    if (classKey) {
      const tokens = safeTokens(props[classKey]);
      if (tokens.length) element.classList.add(...tokens);
    }

    const attrSpec = element.getAttribute('data-tt-attr');
    if (attrSpec) {
      for (const pair of attrSpec.split(';')) {
        const [rawName, rawKey] = pair.split(':').map((part) => part.trim());
        if (!rawName || !rawKey) continue;
        if (!/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/.test(rawName)) continue;
        const value = safeAttributeValue(rawName, props[rawKey]);
        if (value === null) element.removeAttribute(rawName);
        else element.setAttribute(rawName, value);
      }
    }

    const dataAttrKey = element.getAttribute('data-tt-data-attrs');
    if (dataAttrKey) {
      const extra = props[dataAttrKey];
      if (extra && typeof extra === 'object' && !Array.isArray(extra)) {
        for (const [rawName, rawValue] of Object.entries(extra)) {
          if (!/^data-[a-z0-9:_-]+$/i.test(rawName)) continue;
          if (rawValue === null || rawValue === undefined || rawValue === false) continue;
          element.setAttribute(rawName, rawValue === true ? '' : String(rawValue));
        }
      }
    }
  }
  return root;
}

/** Render a template and return its outer HTML string (or null when unknown). */
export function renderTemplateHtml(id, props = {}) {
  const element = renderTemplate(id, props);
  return element ? element.outerHTML : null;
}
