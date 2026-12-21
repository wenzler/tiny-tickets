/**
 * Static page descriptor registry/loader. Descriptors live as browser-cached
 * JSON under public/assets/pages/ and contain UI structure/message keys only.
 */
const descriptors = new Map();
const loading = new Map();

function assetBase() {
  if (typeof document === 'undefined') return '';
  const meta = document.querySelector('meta[name="tiny-tickets-base-path"]');
  return String(meta?.getAttribute('content') || '').replace(/\/+$/, '');
}

export function registerPageDescriptor(name, descriptor) {
  if (!name || !descriptor || typeof descriptor !== 'object') return;
  descriptors.set(String(name), descriptor);
}

export async function loadPageDescriptor(name) {
  const id = String(name);
  if (descriptors.has(id)) return descriptors.get(id);
  if (loading.has(id)) return loading.get(id);
  const request = fetch(`${assetBase()}/assets/pages/${encodeURIComponent(id)}.json`, { credentials: 'same-origin' })
    .then((response) => {
      if (!response.ok) throw new Error(`Page descriptor "${id}" could not be loaded (${response.status}).`);
      return response.json();
    })
    .then((descriptor) => {
      registerPageDescriptor(id, descriptor);
      return descriptor;
    })
    .finally(() => loading.delete(id));
  loading.set(id, request);
  return request;
}
