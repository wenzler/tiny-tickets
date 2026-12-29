/**
 * Framework custom screen/region slot registry (#139).
 * Components receive a frozen restricted context API: projected access,
 * obligations/query contracts, generic method client and safe navigation/
 * refresh helpers. They cannot replace shell/navigation/route/policy logic.
 */
const registry = new Map();

export function registerFrameworkSlot(componentId, component) {
  const id = String(componentId || '').trim();
  if (!id || typeof component !== 'function') {
    throw new Error('Framework slot registration requires an id and render function.');
  }
  registry.set(id, component);
}

export function unregisterFrameworkSlot(componentId) {
  registry.delete(String(componentId || '').trim());
}

export function clearFrameworkSlots() {
  registry.clear();
}

export function getFrameworkSlot(componentId) {
  return registry.get(String(componentId || '').trim()) || null;
}

export function hasFrameworkSlot(componentId) {
  return registry.has(String(componentId || '').trim());
}
