import { t } from '../i18n/messages.js';

/** Dark mode is the default; the choice is persisted per browser. */
const STORAGE_KEY = 'tiny-tickets-theme';

export function getTheme() {
  const current = document.documentElement.getAttribute('data-bs-theme');
  return current === 'light' ? 'light' : 'dark';
}

export function applyTheme(theme) {
  const next = theme === 'light' ? 'light' : 'dark';
  document.documentElement.setAttribute('data-bs-theme', next);
  document.documentElement.style.colorScheme = next;
  try {
    window.localStorage.setItem(STORAGE_KEY, next);
  } catch (error) {
    /* ignore unavailable storage */
  }
  refreshThemeButtons(next);
  return next;
}

export function toggleTheme() {
  return applyTheme(getTheme() === 'dark' ? 'light' : 'dark');
}

export function refreshThemeButtons(theme = getTheme()) {
  document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    const dark = theme !== 'light';
    button.innerHTML = `<i class="bi ${dark ? 'bi-sun-fill' : 'bi-moon-stars-fill'}" aria-hidden="true"></i>`;
    button.setAttribute('aria-label', dark ? t('theme.switchLight') : t('theme.switchDark'));
    button.setAttribute('title', dark ? t('theme.switchLight') : t('theme.switchDark'));
  });
}

export function bindThemeToggles(root = document) {
  refreshThemeButtons();
  root.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    if (button.dataset.themeBound === '1') return;
    button.dataset.themeBound = '1';
    button.addEventListener('click', () => toggleTheme());
  });
}
