// Apply the theme before first paint to avoid a flash. Follow system on first
// visit, then honor the user's persisted choice. Kept as an external same-origin
// file (not inline) so a strict Content-Security-Policy can use `script-src
// 'self'` without an inline-hash that would break on every build.
(function () {
  try {
    var stored = localStorage.getItem('theme');
    var dark =
      stored === 'dark' ||
      (!stored && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
  } catch (e) {}
})();
