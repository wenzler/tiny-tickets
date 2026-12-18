/** Resolve the signed-in user's preferred main-app hash route from metadata. */
import { store } from './store.js';

export function mainAppHash(meta = store.state.meta) {
  const route = meta?.platform?.mainApp?.entryRoute;
  if (typeof route === 'string' && route.startsWith('/')) return `#${route}`;
  return '#/dashboard';
}

export function mainAppLabel(meta = store.state.meta) {
  return meta?.platform?.mainApp?.label || 'Tiny Tickets';
}
