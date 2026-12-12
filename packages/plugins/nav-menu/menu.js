// WebGenEngine bundled plugin "nav-menu" (docs/design/plugins.md §8.4): a menu that WebGenEngine
// marked to fold on a narrow screen (nav.wge-nav-narrow-menu) gets a button before it that opens and
// closes it. Below the theme's breakpoint, WebGenEngine's CSS hides the menu while the button says it
// is closed (aria-expanded="false") and shows the button; above it, the button is hidden and the menu
// is always there. Without this script every link stays in sight. Nothing else on the page is read
// or changed; a press elsewhere on it is heard only to close an open menu.
(() => {
  let n = 0;
  for (const nav of document.querySelectorAll('nav.wge-nav-narrow-menu')) {
    if (!nav.id) {
      do n += 1; while (document.getElementById(`wge-menu-${n}`));
      nav.id = `wge-menu-${n}`;
    }
    // The button's word is the menu's language (a page's header may be the main language's, i18n.md §5).
    // It stays the same open or closed: aria-expanded alone says which (rendering.md §7.22).
    const english = /^en\b/i.test(nav.closest('[lang]')?.getAttribute('lang') ?? '');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'wge-nav-toggle';
    button.setAttribute('aria-controls', nav.id);
    button.textContent = english ? 'Menu' : 'メニュー';
    const open = () => button.getAttribute('aria-expanded') === 'true' && getComputedStyle(button).display !== 'none';
    // Opened under a header kept at the top that leaves it less than a link's height (a header taller
    // than nearly the whole screen), the menu is marked to open in the header's flow instead, the
    // header scrolled as a whole (WebGenEngine's CSS; rendering.md §7.22.6). Closed, the mark goes.
    const set = (isOpen) => {
      button.setAttribute('aria-expanded', String(isOpen));
      nav.removeAttribute('data-wge-menu-flow');
      const first = nav.querySelector('a');
      if (isOpen && open() && first && nav.clientHeight < first.offsetHeight) nav.setAttribute('data-wge-menu-flow', '');
    };
    set(false);
    button.addEventListener('click', () => set(button.getAttribute('aria-expanded') !== 'true'));
    // Esc closes the menu from inside it, and the keyboard's place goes back to the button.
    nav.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && open()) {
        set(false);
        button.focus();
      }
    });
    // The keyboard's place leaving the button and the menu for another part of the page closes it, so
    // that an open menu does not stay over what has the place (a header kept at the top of the screen).
    const leave = (e) => {
      if (open() && e.relatedTarget instanceof Element && e.relatedTarget !== button && !nav.contains(e.relatedTarget)) set(false);
    };
    nav.addEventListener('focusout', leave);
    button.addEventListener('focusout', leave);
    // A press (a mouse button, a touch or a pen going down) outside the button and the open menu closes
    // it. Heard as it goes down, not as a click: a tap on plain words sends no click to the page in some
    // phones' browsers. The press is not stopped: what was pressed does what it does at once (the open
    // menu lies over the page, so closing it moves nothing under the press; rendering.md §7.22.6).
    document.addEventListener('pointerdown', (e) => {
      if (open() && e.target instanceof Node && !button.contains(e.target) && !nav.contains(e.target)) set(false);
    });
    // A link of the open menu followed closes it: one within the page is then in sight, not under it.
    nav.addEventListener('click', (e) => {
      if (open() && e.target instanceof Element && e.target.closest('a[href]')) set(false);
    });
    nav.before(button);
  }
})();
