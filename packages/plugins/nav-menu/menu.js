// WebGenEngine bundled plugin "nav-menu" (docs/design/plugins.md §8.4): a menu that WebGenEngine
// marked to fold on a narrow screen (nav.wge-nav-narrow-menu) gets a button before it that opens and
// closes it. Below the theme's breakpoint, WebGenEngine's CSS hides the menu while the button says it
// is closed (aria-expanded="false") and shows the button; above it, the button is hidden and the menu
// is always there. Without this script every link stays in sight. Nothing else on the page is read
// or changed.
(() => {
  const english = /^en\b/i.test(document.documentElement.lang);
  const words = english ? { open: 'Menu', close: 'Close' } : { open: 'メニュー', close: '閉じる' };
  let n = 0;
  for (const nav of document.querySelectorAll('nav.wge-nav-narrow-menu')) {
    if (!nav.id) {
      do n += 1; while (document.getElementById(`wge-menu-${n}`));
      nav.id = `wge-menu-${n}`;
    }
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'wge-nav-toggle';
    button.setAttribute('aria-controls', nav.id);
    const set = (open) => {
      button.setAttribute('aria-expanded', String(open));
      button.textContent = open ? words.close : words.open;
    };
    set(false);
    button.addEventListener('click', () => set(button.getAttribute('aria-expanded') !== 'true'));
    // Esc closes the menu from inside it, and the keyboard's place goes back to the button.
    nav.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && button.getAttribute('aria-expanded') === 'true' && getComputedStyle(button).display !== 'none') {
        set(false);
        button.focus();
      }
    });
    nav.before(button);
  }
})();
