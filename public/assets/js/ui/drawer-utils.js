/**
 * Shared Doc Drawer URL, byte formatting and visibility badge helpers.
 */
import { apiBaseUrl } from '../data/index.js';
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';

export function fileContentUrl(id, download = false) {
  return `${apiBaseUrl()}/drawer/files/${encodeURIComponent(id)}/content${download ? '?download=1' : ''}`;
}

export function drawerAssetUrl(path) {
  const meta = document.querySelector('meta[name="tiny-tickets-base-path"]');
  const raw = String(meta?.content || '').trim().replace(/^\/+|\/+$/g, '');
  return `${raw ? `/${raw}` : ''}/assets/${String(path || '').replace(/^\/+/, '')}`;
}

export function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

export function drawerVisibilityBadge(visibility) {
  return visibility === 'restricted'
    ? `<span class="tt-chip tt-chip-warning"><i class="bi bi-lock" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.restricted'))}</span>`
    : `<span class="tt-chip"><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('pages.drawer.tenantWideRead'))}</span>`;
}

