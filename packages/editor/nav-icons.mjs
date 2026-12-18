// The admin navigation's icons (editor-ux.md §4.1.1): line drawings on a 24×24 grid, one color (the
// item's text color, so the current item's is blue), drawn by admin-nav.mjs as inline SVG made in the
// page (no file to fetch, nothing the CSP has to allow). Each name is a list of path data; a path that
// is a single point (`h.01`) draws a dot with the round line caps.

export const NAV_ICONS = {
  home: ['M3 10.5 12 3l9 7.5', 'M5 9v11h14V9', 'M10 20v-6h4v6'],
  document: ['M6 3h8l4 4v14H6z', 'M14 3v4h4', 'M9 12h6', 'M9 16h6'],
  files: ['M8 3h8l4 4v11H8z', 'M16 3v4h4', 'M4 7v14h12'],
  layers: ['M12 3 3 8l9 5 9-5-9-5z', 'M3 13l9 5 9-5', 'M3 18l9 5 9-5'],
  users: ['M9 11a3.5 3.5 0 1 0 0-7a3.5 3.5 0 1 0 0 7z', 'M2.5 20a6.5 6.5 0 0 1 13 0', 'M16.5 6a2.5 2.5 0 1 1 0 5', 'M17.5 14a4.5 4.5 0 0 1 4 4.5V20'],
  image: ['M3 5h18v14H3z', 'M10 9.5a1.5 1.5 0 1 1-3 0a1.5 1.5 0 1 1 3 0', 'M21 15l-5-5-8 9'],
  mail: ['M3 6h18v12H3z', 'M3 7l9 6 9-6'],
  palette: ['M12 3a9 9 0 1 0 0 18c1 0 1.5-.7 1.5-1.5 0-.9-.7-1.3-.7-2.1 0-.8.7-1.4 1.5-1.4H17a4 4 0 0 0 4-4c0-5-4-9-9-9z', 'M7.5 11.5h.01', 'M10 7.5h.01', 'M14.5 7.5h.01'],
  type: ['M2.5 19 7.5 5h1l5 14', 'M4.6 14h6.8', 'M20.5 12v7', 'M20.5 16a2.5 2.5 0 1 1-5 0a2.5 2.5 0 1 1 5 0'],
  plug: ['M9 2v5', 'M15 2v5', 'M6 7h12v4a6 6 0 0 1-12 0z', 'M12 17v5'],
  screen: ['M3 4h18v13H3z', 'M8 21h8', 'M12 17v4'],
  sliders: ['M4 6h9', 'M17 6h3', 'M15 4v4', 'M4 12h3', 'M11 12h9', 'M9 10v4', 'M4 18h11', 'M19 18h1', 'M17 16v4'],
  database: ['M4 6c0-1.7 3.6-3 8-3s8 1.3 8 3-3.6 3-8 3-8-1.3-8-3z', 'M4 6v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6', 'M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3'],
  calendar: ['M3 5h18v16H3z', 'M3 10h18', 'M8 3v4', 'M16 3v4'],
  redirect: ['M4 20v-7a5 5 0 0 1 5-5h11', 'M16 4l4 4-4 4'],
  shield: ['M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z'],
  history: ['M3 12a9 9 0 1 0 2.6-6.4L3 8', 'M3 3v5h5', 'M12 7v5l3 2'],
  'arrows-up-down': ['M7 20V4', 'M3 8l4-4 4 4', 'M17 4v16', 'M13 16l4 4 4-4'],
  download: ['M12 3v12', 'M7 10l5 5 5-5', 'M4 20h16'],
  search: ['M17 10.5a6.5 6.5 0 1 1-13 0a6.5 6.5 0 1 1 13 0', 'M15.2 15.2 21 21'],
};

const SVG = 'http://www.w3.org/2000/svg';

/** The icon `name` as an <svg> for the page (hidden from screen readers: the item's words say it), or null. */
export function navIcon(name, doc = document) {
  const paths = Object.hasOwn(NAV_ICONS, name) ? NAV_ICONS[name] : null;
  if (!paths) return null;
  const svg = doc.createElementNS(SVG, 'svg');
  for (const [k, v] of [['class', 'admin-nav-icon'], ['viewBox', '0 0 24 24'], ['fill', 'none'], ['stroke', 'currentColor'], ['stroke-width', '1.75'], ['stroke-linecap', 'round'], ['stroke-linejoin', 'round'], ['aria-hidden', 'true'], ['focusable', 'false']]) {
    svg.setAttribute(k, v);
  }
  for (const d of paths) {
    const path = doc.createElementNS(SVG, 'path');
    path.setAttribute('d', d);
    svg.append(path);
  }
  return svg;
}
