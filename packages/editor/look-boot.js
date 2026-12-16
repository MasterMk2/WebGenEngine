// Before a page is drawn (docs/design/admin-look.md): the editor's look chosen on this browser, light or
// dark, put on the page as data-look so that editor.css uses its colours from the first paint. Without
// a choice (automatic) nothing is put, and editor.css follows the device (prefers-color-scheme). A
// choice made in another tab is taken at once. The key and its values are look.mjs's. A classic script
// in the head, as words-boot.js (the editor's CSP lets the editor's own files run).
(function () {
  var KEY = 'wge-look';
  var root = document.documentElement;
  function apply(value) {
    if (value === 'light' || value === 'dark') root.setAttribute('data-look', value);
    else root.removeAttribute('data-look');
  }
  try {
    apply(window.localStorage.getItem(KEY));
  } catch (e) {
    // Storage refused (a browser's privacy setting): the device's look.
  }
  window.addEventListener('storage', function (e) {
    if (e.key === KEY || e.key === null) apply(e.newValue);
  });
})();
