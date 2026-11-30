// 一覧の絞り込み: the WebGenEngine plugin "collection-filter" (docs/design/plugins.md §8).
// Turns the jump links above a list of data grouped by a field into buttons that show one group at
// a time, with one more for all of them. It reads only what WGE writes for such a list (the
// .wge-collection box, its nav.wge-collection-jump, and section.wge-collection-group with the ids of
// their headings) and adds no class, so without it the headings and the jump links work as before.
(() => {
  'use strict';

  // The chosen one, marked in the colour the links already have (a plugin brings no stylesheet).
  const mark = (link, on) => {
    link.style.boxShadow = on ? 'inset 0 0 0 2px currentColor' : '';
    link.style.background = on ? 'color-mix(in srgb, currentColor 12%, transparent)' : '';
  };

  const lists = [];
  for (const nav of document.querySelectorAll('.wge-collection > nav.wge-collection-jump')) {
    const groups = [...nav.parentElement.children].filter((el) => el.matches('section.wge-collection-group'));
    const links = [...nav.querySelectorAll(':scope > a[href^="#"]')];
    const heads = groups.map((g) => g.querySelector(':scope > .wge-collection-group-title'));
    if (groups.length < 2 || links.length !== groups.length || heads.some((h) => !h || !h.id)) continue;

    const count = groups.reduce((n, g) => n + g.querySelectorAll('.wge-card').length, 0);
    const all = links[0].cloneNode(false);
    all.textContent = `すべて（${count}）`;
    all.setAttribute('href', location.pathname + location.search);
    nav.prepend(all);
    const buttons = [all, ...links];
    for (const b of buttons) b.setAttribute('role', 'button');
    nav.setAttribute('aria-label', `${nav.getAttribute('aria-label') ?? ''}で絞り込む`);

    // -1 shows them all. A group's section is display:flex in the site's CSS, so hidden alone would not hide it.
    const show = (index) => {
      groups.forEach((g, i) => {
        const off = index !== -1 && i !== index;
        g.hidden = off;
        g.style.display = off ? 'none' : '';
      });
      buttons.forEach((b, i) => {
        const on = i === index + 1;
        b.setAttribute('aria-pressed', String(on));
        mark(b, on);
      });
    };

    nav.addEventListener('click', (e) => {
      const b = e.target.closest('a[role="button"]');
      if (!b || !nav.contains(b)) return;
      e.preventDefault();
      const index = buttons.indexOf(b) - 1;
      show(index);
      // The address says what is shown, so it can be shared; the page does not jump.
      history.replaceState(history.state, '', index === -1 ? location.pathname + location.search : `#${heads[index].id}`);
    });
    // A link is pressed with Enter; as a button, with the space bar too.
    nav.addEventListener('keydown', (e) => {
      if (e.key === ' ' && e.target instanceof Element && e.target.matches('a[role="button"]')) {
        e.preventDefault();
        e.target.click();
      }
    });
    lists.push({ heads, show });
  }

  // From the address: a group's heading shows that group; anything else (such as a card) shows all,
  // so what it points to is there to be seen. The browser has scrolled to the heading before the
  // groups above it are hidden, so it is brought back into view (not every browser does that itself).
  const fromAddress = () => {
    let id = '';
    try {
      id = decodeURIComponent(location.hash.slice(1));
    } catch {
      id = '';
    }
    for (const list of lists) {
      const index = list.heads.findIndex((h) => h.id === id);
      list.show(index);
      if (index !== -1) list.heads[index].scrollIntoView({ block: 'start' });
    }
  };
  fromAddress();
  window.addEventListener('hashchange', fromAddress);
})();
