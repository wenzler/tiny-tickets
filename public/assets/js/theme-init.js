/*
 * Apply the saved colour scheme before first paint. Dark mode is the default.
 * Loaded synchronously in <head>; the full app toggles it at runtime.
 */
(function () {
  'use strict';
  var theme = 'dark';
  try {
    var saved = window.localStorage.getItem('tiny-tickets-theme');
    if (saved === 'light' || saved === 'dark') {
      theme = saved;
    }
  } catch (error) {
    /* localStorage can be unavailable in locked-down browsers */
  }
  var root = document.documentElement;
  root.setAttribute('data-bs-theme', theme);
  root.style.colorScheme = theme;
})();
