// Reads the children of an element edited in place (contenteditable) back into the
// inline nodes of the source format. The browser adds markup of its own while editing
// (<b>, <span style>, a trailing <br>), so the DOM is never trusted: only the tags the
// renderer writes for Strong, Em, Small, Link, BlogLink, Br, Color, Mark and Underline are kept, and
// everything else is unwrapped to its text. Uses only nodeType, nodeName, childNodes and
// getAttribute, so it runs on the preview's DOM and on plain objects in the tests.
// Spec: docs/design/editor-ux.md §3.2.
// Every inline component of the schema must be here, or editing its text in place loses it.

const TEXT_NODE = 3;
const ELEMENT_NODE = 1;
const WRAPPERS = { STRONG: 'Strong', B: 'Strong', EM: 'Em', I: 'Em', SMALL: 'Small', MARK: 'Mark', U: 'Underline' };
// Words in a theme colour and underlined words are <span>s known by their classes (rendering.md §7.18).
// Only the colours the schema's Color names are kept (the test checks this list against it): any
// other would be refused when the words are saved, and the words written with them lost.
const COLORS = new Set(['primary', 'muted', 'alert']);

export function inlineFromDom(el) {
  const list = convert(el.childNodes);
  // A <br> at the very end draws nothing; browsers leave one behind when a block is emptied.
  if (list.at(-1)?.type === 'Br') list.pop();
  return list;
}

function convert(nodes) {
  const out = [];
  for (const node of nodes) {
    if (node.nodeType === TEXT_NODE) {
      // Typed runs of spaces arrive as no-break spaces.
      out.push({ type: 'text', value: node.nodeValue.replace(/ /g, ' ') });
      continue;
    }
    if (node.nodeType !== ELEMENT_NODE) continue;
    const name = node.nodeName.toUpperCase();
    const span = name === 'SPAN' ? spanMark(node) : null;
    if (name === 'BR') {
      out.push({ type: 'Br', props: {} });
    } else if (WRAPPERS[name]) {
      out.push({ type: WRAPPERS[name], props: {}, children: convert(node.childNodes) });
    } else if (span) {
      out.push({ ...span, children: convert(node.childNodes) });
    } else if (name === 'A' && classesOf(node).includes('wge-blog-link')) {
      // A link to the blog or its feed (BlogLink, rendering.md §7.21): known by its class, which also
      // says which, with or without an address.
      const to = ['index', 'feed'].find((v) => classesOf(node).includes(`wge-blog-link-${v}`));
      out.push({ type: 'BlogLink', props: to ? { to } : {}, children: convert(node.childNodes) });
    } else if (name === 'A' && node.getAttribute('href') !== null) {
      // A link that opens a new tab (rendering.md §7.13) keeps that; other targets are the browser's.
      const props = { href: node.getAttribute('href') };
      if (node.getAttribute('target') === '_blank') props.target = '_blank';
      out.push({ type: 'Link', props, children: convert(node.childNodes) });
    } else {
      out.push(...convert(node.childNodes));
    }
  }
  // Wrappers left empty by deleting their text would come back as empty tags.
  return out.filter((n) => (n.type === 'text' ? n.value !== '' : n.type === 'Br' || n.children.length > 0));
}

function classesOf(node) {
  return (node.getAttribute('class') ?? '').split(/\s+/);
}

function spanMark(node) {
  const classes = classesOf(node);
  if (classes.includes('wge-underline')) return { type: 'Underline', props: {} };
  const name = classes.find((c) => c.startsWith('wge-color-'))?.slice('wge-color-'.length);
  return classes.includes('wge-color') && COLORS.has(name) ? { type: 'Color', props: { name } } : null;
}
