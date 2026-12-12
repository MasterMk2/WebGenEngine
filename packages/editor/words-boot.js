// Before a page whose words are in the tables is drawn (docs/design/admin-english.md §8): its language,
// as words.mjs will choose it (the cookie wge_lang, else the browser's first language WGE has, else
// English). In another language than Japanese the page is hidden until words.mjs has put its words in
// (applyWords), and shown after 3 seconds whatever happens, so that a page whose scripts stopped is
// never left blank. A classic script in the head (the editor's CSP lets the editor's own files run).
(function () {
  var langs = ['ja', 'en'];
  var m = /(?:^|;\s*)wge_lang=([a-z]+)(?:;|$)/.exec(document.cookie);
  var lang = m && langs.indexOf(m[1]) >= 0 ? m[1] : null;
  if (lang === null) {
    var list = navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language];
    lang = 'en';
    for (var i = 0; i < list.length; i++) {
      var base = String(list[i]).toLowerCase().split('-')[0];
      if (langs.indexOf(base) >= 0) {
        lang = base;
        break;
      }
    }
  }
  var root = document.documentElement;
  root.lang = lang;
  if (lang !== 'ja') {
    root.classList.add('wge-words-pending');
    setTimeout(function () {
      root.classList.remove('wge-words-pending');
    }, 3000);
  }
})();
