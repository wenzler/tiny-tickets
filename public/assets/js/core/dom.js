/**
 * Small DOM / formatting helpers shared by all pages.
 * Everything that interpolates dynamic data into HTML goes through
 * escapeHtml() or builds nodes with textContent.
 */
import { renderBadge } from '../ui/components.js';
import { t } from '../i18n/messages.js';

export function escapeHtml(value) {
  if (value === null || value === undefined) return '';
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function qs(selector, root = document) {
  return root.querySelector(selector);
}

export function qsa(selector, root = document) {
  return Array.from(root.querySelectorAll(selector));
}

export function icon(name, extraClass = '') {
  const safe = /^bi-[a-z0-9-]+$/.test(String(name || '')) ? name : 'bi-circle';
  return `<i class="bi ${safe}${extraClass ? ' ' + escapeHtml(extraClass) : ''}" aria-hidden="true"></i>`;
}

const BOOTSTRAP_COLORS = ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'];

/** Build a badge through the shared template/component layer. */
export function badge(label, color = 'secondary', iconName = null, extraClass = '') {
  const tone = BOOTSTRAP_COLORS.includes(color) || /^[a-z0-9_-]+$/i.test(String(color || '')) ? color : 'secondary';
  return renderBadge({ label, tone, icon: iconName, className: extraClass });
}

export function initials(name) {
  const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
  if (!parts.length) return '?';
  return parts.slice(0, 2).map((p) => p.charAt(0).toUpperCase()).join('');
}

export function avatar(name, color = 'accent', size = '') {
  return `<span class="tt-avatar ${size ? 'tt-avatar-' + size : ''} tt-avatar-${escapeHtml(color)}" aria-hidden="true">${escapeHtml(initials(name))}</span>`;
}

function normalizeTimeZone(tz) {
  if (!tz) return 'UTC';
  try {
    new Intl.DateTimeFormat('en-GB', { timeZone: tz }).format(new Date());
    return tz;
  } catch (error) {
    return 'UTC';
  }
}

/** IANA timezone of the current browser runtime (falls back to UTC). */
export function browserTimeZone() {
  try {
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return normalizeTimeZone(zone);
  } catch (error) {
    return 'UTC';
  }
}

function pad2(value) {
  return String(value).padStart(2, '0');
}

/** Format an ISO/Date value for a datetime-local input in the browser's local timezone. */
export function toDateTimeLocalInput(value) {
  if (value === null || value === undefined || value === '') return '';
  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return '';
    return `${value.getFullYear()}-${pad2(value.getMonth() + 1)}-${pad2(value.getDate())}T${pad2(value.getHours())}:${pad2(value.getMinutes())}`;
  }
  const text = String(value).trim();
  if (!text) return '';
  if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(text)) return text;
  const date = new Date(text);
  if (Number.isNaN(date.getTime())) {
    const match = text.match(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/);
    return match ? match[0] : '';
  }
  return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}T${pad2(date.getHours())}:${pad2(date.getMinutes())}`;
}

/** Convert a zone-less datetime-local input (browser local time) to a UTC ISO timestamp. */
export function dateTimeLocalInputToIso(value) {
  const text = String(value ?? '').trim();
  if (!text) return '';
  if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(text)) {
    const date = new Date(text);
    if (!Number.isNaN(date.getTime())) return date.toISOString();
  }
  return text;
}

export function formatDateTime(iso, timezone = 'UTC', options = {}) {
  if (!iso) return '-';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '-';
  const opts = {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    timeZone: normalizeTimeZone(timezone),
    ...options,
  };
  if (!options.dateOnly) {
    opts.hour = '2-digit';
    opts.minute = '2-digit';
    opts.hour12 = false;
  }
  return new Intl.DateTimeFormat('en-GB', opts).format(date).replace(',', '');
}

export function formatDate(iso, timezone = 'UTC') {
  return formatDateTime(iso, timezone, { dateOnly: true });
}

/** "just now", "4 min ago", "3 h ago", "2 d ago" or a date for older items. */
export function relativeTime(iso, nowMs = Date.now(), timezone = 'UTC') {
  if (!iso) return '-';
  const then = new Date(iso).getTime();
  if (Number.isNaN(then)) return '-';
  const diff = Math.round((nowMs - then) / 1000);
  if (diff < 45) return 'just now';
  if (diff < 3600) return `${Math.round(diff / 60)} min ago`;
  if (diff < 86400) return `${Math.round(diff / 3600)} h ago`;
  if (diff < 86400 * 7) return `${Math.round(diff / 86400)} d ago`;
  return formatDate(iso, timezone);
}

/** Compact duration for SLA countdowns and remaining time, e.g. "2d 4h", "3h 12m", "8m". */
export function formatDuration(ms) {
  const abs = Math.abs(Number(ms) || 0);
  const minutes = Math.floor(abs / 60000);
  if (abs < 60000) return '<1m';
  const days = Math.floor(minutes / 1440);
  const hours = Math.floor((minutes % 1440) / 60);
  const mins = minutes % 60;
  if (days > 0) return `${days}d ${hours}h`;
  if (hours > 0) return `${hours}h ${mins}m`;
  return `${mins}m`;
}

export function pluralize(count, singular, plural = null) {
  return Number(count) === 1 ? singular : (plural || singular + 's');
}

export function maskEmail(email) {
  const value = String(email || '');
  const at = value.indexOf('@');
  if (at <= 0) return value;
  return value.slice(0, 1) + '***' + value.slice(at);
}

export function ensureToastContainer() {
  let container = qs('#tt-toast-container');
  if (!container) {
    container = document.createElement('div');
    container.id = 'tt-toast-container';
    container.className = 'toast-container position-fixed top-0 end-0 p-3';
    container.style.zIndex = '1095';
    container.setAttribute('aria-live', 'polite');
    container.setAttribute('aria-atomic', 'true');
    document.body.appendChild(container);
  }
  return container;
}

const TOAST_META = {
  success: { cls: 'text-bg-success', icon: 'bi-check-circle-fill', titleKey: 'ui.dom.toastSuccess' },
  danger: { cls: 'text-bg-danger', icon: 'bi-exclamation-octagon-fill', titleKey: 'ui.dom.toastError' },
  warning: { cls: 'text-bg-warning', icon: 'bi-exclamation-triangle-fill', titleKey: 'ui.dom.toastWarning' },
  info: { cls: 'text-bg-primary', icon: 'bi-info-circle-fill', titleKey: 'ui.dom.toastInfo' },
};

export function toast(message, options = {}) {
  const type = TOAST_META[options.type] ? options.type : 'success';
  const meta = TOAST_META[type];
  const container = ensureToastContainer();
  const el = document.createElement('div');
  el.className = `toast align-items-center border-0 tt-toast ${meta.cls}`;
  el.setAttribute('role', type === 'danger' ? 'alert' : 'status');
  el.setAttribute('aria-live', 'assertive');
  el.setAttribute('aria-atomic', 'true');
  const title = options.title || t(meta.titleKey);
  el.innerHTML = `
    <div class="d-flex">
      <div class="toast-body d-flex align-items-start gap-2">
        <i class="bi ${meta.icon} tt-toast-icon" aria-hidden="true"></i>
        <div>
          <div class="fw-semibold">${escapeHtml(title)}</div>
          <div class="tt-toast-message">${escapeHtml(message)}</div>
        </div>
      </div>
      <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="${escapeHtml(t('ui.modal.close'))}"></button>
    </div>`;
  container.appendChild(el);
  const instance = new window.bootstrap.Toast(el, { delay: options.delay ?? 4200 });
  el.addEventListener('hidden.bs.toast', () => el.remove());
  instance.show();
}

export function setButtonLoading(button, loading, loadingText = null) {
  if (!button) return;
  if (loading) {
    if (!button.dataset.originalHtml) button.dataset.originalHtml = button.innerHTML;
    button.disabled = true;
    button.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(loadingText || t('ui.formRenderer.working'))}`;
  } else {
    button.disabled = false;
    if (button.dataset.originalHtml) {
      button.innerHTML = button.dataset.originalHtml;
      delete button.dataset.originalHtml;
    }
  }
}

/** Promise-based confirmation modal, styled for the current theme. */
export function confirmDialog({ title = null, message = null, confirmLabel = null, cancelLabel = null, variant = 'danger', iconName = 'bi-exclamation-triangle' } = {}) {
  const resolvedTitle = title ?? t('ui.dom.confirmTitle');
  const resolvedMessage = message ?? t('ui.dom.confirmMessage');
  const resolvedConfirmLabel = confirmLabel ?? t('ui.dom.confirmLabel');
  const resolvedCancelLabel = cancelLabel ?? t('ui.dom.cancelLabel');
  return new Promise((resolve) => {
    const wrapper = document.createElement('div');
    wrapper.className = 'modal fade';
    wrapper.tabIndex = -1;
    wrapper.setAttribute('aria-hidden', 'true');
    wrapper.innerHTML = `
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content tt-modal">
          <div class="modal-header border-0 pb-0">
            <h2 class="modal-title fs-5 d-flex align-items-center gap-2"><i class="bi ${escapeHtml(iconName)} text-${variant === 'danger' ? 'danger' : 'warning'}" aria-hidden="true"></i>${escapeHtml(resolvedTitle)}</h2>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="${escapeHtml(t('ui.modal.close'))}"></button>
          </div>
          <div class="modal-body text-body-secondary tt-confirm-message"></div>
          <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(resolvedCancelLabel)}</button>
            <button type="button" class="btn btn-${escapeHtml(variant)}" data-confirm>${escapeHtml(resolvedConfirmLabel)}</button>
          </div>
        </div>
      </div>`;
    wrapper.querySelector('.tt-confirm-message').textContent = resolvedMessage;
    document.body.appendChild(wrapper);
    const modal = new window.bootstrap.Modal(wrapper, { backdrop: 'static' });
    let confirmed = false;
    let shown = false;
    wrapper.addEventListener('shown.bs.modal', () => { shown = true; });
    const hideModal = () => {
      if (shown) {
        modal.hide();
        return;
      }
      // Bootstrap ignores hide() while the show transition is still running.
      wrapper.addEventListener('shown.bs.modal', () => modal.hide(), { once: true });
    };
    wrapper.querySelector('[data-confirm]').addEventListener('click', () => {
      confirmed = true;
      hideModal();
    });
    wrapper.addEventListener('hidden.bs.modal', () => {
      wrapper.remove();
      resolve(confirmed);
    });
    modal.show();
  });
}

export function debounce(fn, wait = 250) {
  let timer = null;
  return (...args) => {
    window.clearTimeout(timer);
    timer = window.setTimeout(() => fn(...args), wait);
  };
}

export function safeJson(value) {
  try {
    return JSON.parse(value);
  } catch (error) {
    return null;
  }
}
