// 一覧の絞り込み: the WebGenEngine plugin "collection-filter" (docs/design/plugins.md §8, data.md §9.6).
// Works on the lists of data the server marks for it, and on no other. A list grouped by a field
// whose links to the groups (nav.wge-collection-jump) also have the class wge-collection-filter gets
// buttons that show one group, with one more for all of them; one whose links have
// wge-collection-tabs gets tabs, one group at a time. It reads only what WGE writes for such a list
// (the .wge-collection box, its nav, section.wge-collection-group with the ids of their headings, and
// the ids of the things in them) and adds no class: the look of the chosen one and of a hidden group
// is in the site's CSS. Without it, or on a list not marked, the headings and the links work as before.
(() => {
  'use strict';

  // The things a group holds: cards, the rows of a table, logos, those a plugin's display writes
  // (display-templates.md §3, 2.2.0).
  const ITEMS = 'li.wge-card, tr.wge-data-row, li.wge-logo, li.wge-collection-item';

  // Its words in the page's language (i18n.md §7): English for a page in English, else Japanese
  // (read as nav-menu reads it).
  const english = /^en\b/i.test(document.documentElement.lang);
  const allWords = (count) => (english ? `All (${count})` : `すべて（${count}）`);
  const filterName = (name) => (english ? `${name} filter` : `${name}で絞り込む`);

  // The groups of a list and the links to them, when they are as WGE writes them.
  function partsOf(nav) {
    const groups = [...nav.parentElement.children].filter((el) => el.matches('section.wge-collection-group'));
    const links = [...nav.querySelectorAll(':scope > a[href^="#"]')];
    const heads = groups.map((g) => g.querySelector(':scope > .wge-collection-group-title'));
    if (groups.length < 2 || links.length !== groups.length || heads.some((h) => !h || !h.id)) return null;
    return { groups, links, heads };
  }

  // -1 shows them all.
  const show = (groups, index) => groups.forEach((g, i) => {
    g.hidden = index !== -1 && i !== index;
  });

  // The address says what is shown, so it can be shared; the page does not jump.
  const setAddress = (hash) => history.replaceState(history.state, '', hash === '' ? location.pathname + location.search : `#${hash}`);

  // "filter": a button for all of them, then one for each group (plugins.md §8.2).
  function filter(nav, { groups, links, heads }) {
    const count = groups.reduce((n, g) => n + g.querySelectorAll(ITEMS).length, 0);
    const all = links[0].cloneNode(false);
    all.textContent = allWords(count);
    all.setAttribute('href', location.pathname + location.search);
    nav.prepend(all);
    const buttons = [all, ...links];
    for (const b of buttons) b.setAttribute('role', 'button');
    nav.setAttribute('aria-label', filterName(nav.getAttribute('aria-label') ?? ''));

    const choose = (index) => {
      show(groups, index);
      buttons.forEach((b, i) => b.setAttribute('aria-pressed', String(i === index + 1)));
    };
    nav.addEventListener('click', (e) => {
      const b = e.target.closest('a[role="button"]');
      if (!b || !nav.contains(b)) return;
      e.preventDefault();
      const index = buttons.indexOf(b) - 1;
      choose(index);
      setAddress(index === -1 ? '' : heads[index].id);
    });
    // A link is pressed with Enter; as a button, with the space bar too.
    nav.addEventListener('keydown', (e) => {
      if (e.key === ' ' && e.target instanceof Element && e.target.matches('a[role="button"]')) {
        e.preventDefault();
        e.target.click();
      }
    });
    // A group's heading shows that group; anything else (such as a card) shows all, so that what
    // it points to is there to be seen.
    return (id) => {
      const index = heads.findIndex((h) => h.id === id);
      choose(index);
      return index === -1 ? null : heads[index];
    };
  }

  // "tabs": one group at a time, the first at first (data.md §9.6). The tabs and the groups get ids
  // made from their headings' (timetable--1-tab), which have "--" as no thing's name has.
  function tabs(nav, { groups, links, heads }) {
    nav.setAttribute('role', 'tablist');
    links.forEach((tab, i) => {
      const panel = groups[i];
      if (!tab.id) tab.id = `${heads[i].id}-tab`;
      if (!panel.id) panel.id = `${heads[i].id}-panel`;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', panel.id);
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', tab.id);
      // The panel's first part is its heading, which takes no focus: the panel itself does.
      panel.tabIndex = 0;
    });
    let current = -1;
    // Only the chosen tab is in the order of Tab; the arrows move between them.
    const choose = (index) => {
      current = index;
      show(groups, index);
      links.forEach((tab, i) => {
        tab.setAttribute('aria-selected', String(i === index));
        tab.tabIndex = i === index ? 0 : -1;
      });
    };
    const pick = (index) => {
      choose(index);
      setAddress(heads[index].id);
    };
    nav.addEventListener('click', (e) => {
      const tab = e.target.closest('a[role="tab"]');
      if (!tab || !nav.contains(tab)) return;
      e.preventDefault();
      pick(links.indexOf(tab));
    });
    nav.addEventListener('keydown', (e) => {
      const at = links.indexOf(e.target);
      if (at === -1) return;
      if (e.key === ' ') {
        e.preventDefault();
        e.target.click();
        return;
      }
      const to = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: links.length - 1 }[e.key];
      if (to === undefined || e.altKey || e.ctrlKey || e.metaKey) return;
      e.preventDefault();
      const index = (to + links.length) % links.length;
      pick(index);
      links[index].focus();
    });
    // A group's heading shows that group; a thing (a card, a row) the group it is in. Anything
    // else leaves the tab as it is (the first, when the page opens).
    return (id) => {
      const head = heads.findIndex((h) => h.id === id);
      if (head !== -1) {
        choose(head);
        return heads[head];
      }
      const target = id === '' ? null : document.getElementById(id);
      const holder = target ? groups.findIndex((g) => g.contains(target)) : -1;
      if (holder !== -1) {
        choose(holder);
        return target;
      }
      if (current === -1) choose(0);
      return null;
    };
  }

  const lists = [];
  for (const nav of document.querySelectorAll('.wge-collection > nav.wge-collection-jump')) {
    const make = nav.classList.contains('wge-collection-tabs') ? tabs : nav.classList.contains('wge-collection-filter') ? filter : null;
    const parts = make && partsOf(nav);
    if (parts) lists.push(make(nav, parts));
  }

  // From the address. The browser has scrolled to what it points to before the groups above it are
  // hidden (or while it was hidden), so it is brought back into view (not every browser does that).
  const fromAddress = () => {
    let id = '';
    try {
      id = decodeURIComponent(location.hash.slice(1));
    } catch {
      id = '';
    }
    for (const fromId of lists) fromId(id)?.scrollIntoView({ block: 'start' });
  };
  fromAddress();
  window.addEventListener('hashchange', fromAddress);
})();
