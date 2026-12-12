// Differential test, step 1: generate random sources and edits, record the JS results.
// Usage: node gen.mjs <out.json> [count] [seed] [small]
// Step 2 (check.php) replays the same cases in PHP and reports every difference.
// "small" lowers the limits on parts and levels (source-format.md §12) so that random pages reach
// them often; the limits used are written with the cases, and check.php reads them from there.
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createSourceFormat, SourceError, EditError } from '../js/source-format.mjs';
import { createRenderer } from '../js/render.mjs';
import { createSanitizer } from '../js/sanitize-html.mjs';
import { createParts, PartError } from '../js/parts.mjs';
import { createTemplates, TemplateError } from '../js/templates.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const schema = JSON.parse(readFileSync(join(root, 'schema.json'), 'utf8'));
const [out, count = '2000', seedArg = '1', mode = ''] = process.argv.slice(2);
// About one page in ten is over each (most have 0–5 parts and 0–3 levels). The size stays: a
// canonical form read again may be longer than its source.
if (mode === 'small') schema.limits = { ...schema.limits, nodes: 6, depth: 3 };
const fmt = createSourceFormat(schema);
const renderer = createRenderer(schema, JSON.parse(readFileSync(join(root, 'theme.default.json'), 'utf8')), readFileSync(join(root, 'render', 'base.css'), 'utf8'));
// A site with a form has the forms' rules too (rendering.md §7.15), and one with layouts theirs (§7.21):
// the classes are checked against all of them.
const css = renderer.stylesheet({ forms: true, layout: true });
// Where the server says a form sends, for the HTML of a published page with forms (rendering.md §7.15).
const ACTION = 'https://cms.example.com/api/forms/p/';
const formAction = (props) => ACTION + props.name;

// The site's parts (source-format.md §13): three definitions as fixtures/parts.json has them (so pages
// taken from there expand too), and one a definition's rules refuse. Each holds at most 6 parts in 3
// levels, so that "small" reads them. They go with the cases; check.php reads them from there.
const PART_SOURCES = {
  'staff-card': '<Stack surface="card" gap="sm">\n  <Image src="sample/photo.svg" alt="" ratio="1:1" slot="photo" />\n  <Heading level="3" slot="name">お名前</Heading>\n  <Text tone="muted" slot="role">役割</Text>\n  <Text>ひとことを書きます。</Text>\n</Stack>\n',
  cta: '<Section padding="lg">\n  <Heading level="2">お問い合わせ</Heading>\n  <Button href="/contact" slot="action">相談する</Button>\n</Section>\n',
  notice: '<Stack surface="notice">\n  <!-- お知らせ -->\n  <Text slot="body">お<Strong>知らせ</Strong></Text>\n  <Html><b onclick="x()">太字</b><script>x()</script></Html>\n</Stack>\n',
  title: '<Heading level="1">題</Heading>\n',
};
const defs = Object.fromEntries(Object.entries(PART_SOURCES).map(([k, v]) => [k, fmt.parse(v)]));
const defTrees = JSON.stringify(Object.values(defs).map((d) => fmt.toJSON(d)));
const parts = createParts(schema);
// The same with limits far above the page's, to see that a refusal for the limits is one.
const bigParts = createParts({ ...schema, limits: { bytes: 1e12, nodes: 1e9, depth: 1e6 } });
// Names a page may use: the definitions', none, and one every object has.
const PART_NAMES = [...Object.keys(PART_SOURCES), 'menu', 'constructor'];
const SLOT_NAMES = ['photo', 'name', 'role', 'action', 'body', 'extra', 'constructor'];

// The site's layouts (rendering.md §7.21): a post's, a list's and a page's as a site would have them
// (the page's with a part), and one expanding refuses (the page twice). Each holds at most 6 parts in
// 3 levels, so that "small" reads them. They go with the cases; check.php reads them from there. Every
// page read is put in each, written with the site's parts and the links to the blog.
const TEMPLATE_SOURCES = {
  post: '<Stack>\n  <PostTitle />\n  <PostDate />\n  <Content />\n  <Text><BlogLink>記事一覧</BlogLink></Text>\n</Stack>\n',
  posts: '<Stack>\n  <ListTitle />\n  <PostList view="rows" />\n  <Text><BlogLink to="feed">RSS</BlogLink></Text>\n</Stack>\n',
  page: '<Grid columns="2" sizes="2-1">\n  <Content />\n  <Aside aria-label="サイドバー">\n    <Part name="cta" />\n  </Aside>\n</Grid>\n',
  twice: '<Content />\n<Content />\n',
};
const templates = Object.fromEntries(Object.entries(TEMPLATE_SOURCES).map(([k, v]) => [k, fmt.parse(v)]));
const templateTrees = JSON.stringify(Object.values(templates).map((d) => fmt.toJSON(d)));
const templatesApi = createTemplates(schema);
const bigTemplates = createTemplates({ ...schema, limits: { bytes: 1e12, nodes: 1e9, depth: 1e6 } });
// Where links to the blog and its feed go from the pages written with them.
const HREFS = { blogHref: '../', feedHref: '../feed.xml' };
// The parts that belong in layouts only, and those the server fills (the blog's boxes).
const LAYOUT_ONLY = new Set(schema.components.filter((c) => c.layout).map((c) => c.name));
const BOXES = schema.components.filter((c) => c.render?.blog).map((c) => [c.name, c.render.class]);

let seed = Number(seedArg) >>> 0;
function rand() {
  seed = (seed + 0x6d2b79f5) >>> 0;
  let t = seed;
  t = Math.imul(t ^ (t >>> 15), t | 1);
  t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
}
const pick = (a) => a[Math.floor(rand() * a.length)];
const chance = (p) => rand() < p;

const comps = schema.components;
const byKind = (kinds) => comps.filter((c) => kinds.includes(c.kind));
const WORDS = ['ようこそ', '日本語の文', 'Hello', 'world', '𠮷野家', '🍣', '「引用」', 'A&amp;B', '&lt;x&gt;', '&#x1F363;', '&#32;', 'カタカナ', 'ｶﾀｶﾅ', '한국어', 'x'];
const WS = [' ', '  ', '\n', '\n  ', '\n    ', '\t', '\r\n', '\r\n  ', ''];
const BAD_VALUES = ['13px', 'javascript:x', '', '0', '7', 'middle', 'a b', 'DATA:x', 'a\rb', 'a\r\nb'];
// Pieces of Html content, including what the sanitizer has to remove (rendering.md §7).
const RAW = [
  '<b>x</b>', '\n<iframe></iframe>\n', '', '<p title="t">段落</p>', '<br>', '　', 'a < b > c &amp; &nbsp;',
  '<script>alert(1)</script>', '<SCRIPT src=//x>', '</script >', '<style>p{}</style>', '<textarea><b>t</b></textarea>',
  '<img src=x onerror=alert(1)>', '<img/src="/a.png"/onload="x()"/alt=\'a\'>', '<p　onclick=x>全角</p>',
  '<a href="javascript:alert(1)" onclick="x()">j</a>', '<a href="jav&#x09;ascript:x">t</a>', '<a href="&#106;avascript:x">n</a>',
  '<a href=" JaVaScRiPt:x">s</a>', '<a href="https://example.com/?a=1&amp;b=2" title="&quot;q&quot; &copy;">ok</a>',
  '<a href=/x title=t>u</a>', '<img src="data:image/png;base64,AA" alt="&#x1F363;&#0;&#xD800;&#1114112;">',
  '<svg onload=alert(1)><circle/></svg>', '<math><mi>x</mi></math>', '<!-- c -->', '<!-->', '<!DOCTYPE html>', '<?x y?>',
  '<scr<script>ipt>', '<p>未閉じ<b>太字', '</div></main>', '<b>x</i></b>', '<a href="/x"><a href="/y">n</a></a>',
  '<table><tr><td colspan=2 style="x">セル</td></tr></table>', '<P TITLE=\'x"y\' title=z>q</P>', '<img src="/a.png" alt="',
];

function attrValue(attr) {
  if (chance(0.04)) return pick(BAD_VALUES);
  switch (attr.type) {
    case 'space': return pick(schema.tokens.space);
    case 'enum': return pick(attr.values);
    case 'int': return String(attr.min + Math.floor(rand() * (attr.max - attr.min + 1)));
    case 'url': return pick(['/', '/a/b', '#top', 'https://example.com/?a=1&amp;b=2', 'mailto:x@example.com', '../x']);
    // Allowed places, and places an Embed must refuse (another host, a backslash, a lookalike).
    case 'embed': return pick([
      'https://www.google.com/maps/embed?pb=1&amp;z=2', 'https://maps.google.com/maps?q=x&amp;output=embed', '/map/viewer.html?v=1', '/',
      '//evil.example/x', '/\\evil.example', 'https://evil.example/x', 'https://www.google.com/maps/embedded', 'HTTPS://www.google.com/maps/embed?x',
      'map/x.html', 'javascript:x', 'https://www.google.com.evil.example/maps/embed?x',
      // A video (rendering.md §7.17): its id and start, and what its rule refuses.
      'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_', 'https://www.youtube-nocookie.com/embed/a-b_c-D9xyZ?start=90',
      'https://www.youtube-nocookie.com/embed/', 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj', 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?autoplay=1',
      'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?start=0', 'https://www.youtube-nocookie.com/embed/../../x/AbCdEfGhIj_', 'https://www.youtube.com/embed/AbCdEfGhIj_',
      // A page of this site (rendering.md §7.2): dot segments, written or escaped, and WebGenEngine's
      // folder are refused; dots in a name, or after the path, and lookalike folders are not.
      '/../cms/editor/', '/map/../../cms/', '/./x', '/map/..', '/map/..?v=1', '/%2e%2E/x', '/.%2e/x', '/%2E./x', '/map/%2e', '/_wge/analytics.js', '/_WGE/x', '/_wge',
      '/map/.../x.html', '/map/viewer.html?from=../x', '/x#/../y', '/_wge-map/x.html', '/map/_wge/x', '/.map/x', '/%2e%2e%2e/x', '/x?%2e%2e',
    ]);
    // Names of forms and fields (few, so they repeat), and names a form must refuse.
    case 'ident': return pick(['contact', 'name', 'email', 'message', 'a', 'kind-2', 'x1', 'tel', 'agree', 'note', 'Contact', 'a_b']);
    case 'choices': return pick(['見学|出展|その他', 'a', 'a&amp;b|&quot;q&quot;|&lt;c&gt;', '東京|大阪', 'x|y|z', '𠮷|🍣', '甲', 'a||b', 'a|a']);
    default: return pick(['', '説明', '"q"'.replace(/"/g, '&quot;'), 'a&amp;b']);
  }
}

function attrs(comp) {
  let s = '';
  const list = comp.attributes.filter((a) => a.required || chance(0.5));
  for (const a of chance(0.3) ? list.reverse() : list) s += pick([' ', '  ', '\n  ']) + `${a.name}="${attrValue(a)}"`;
  return s;
}

function inline(depth, excluded) {
  let s = '';
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) {
    if (depth < 3 && chance(0.3)) {
      const comp = pick(byKind(['inline', 'inline-void']).filter((c) => !excluded.includes(c.name)));
      if (comp.kind === 'inline-void') s += `<${comp.name}${attrs(comp)}${pick(['/>', ' />'])}`;
      else s += `<${comp.name}${attrs(comp)}>${inline(depth + 1, excluded.concat(comp.excludes ?? []))}</${comp.name}>`;
    } else {
      s += pick(WORDS) + pick(WS);
    }
  }
  return s;
}

// A table as its rules want it (rows of header cells and cells), with the spacing varied.
function table(depth) {
  const indent = '  '.repeat(depth + 1);
  let s = `<Table${attrs(components.get('Table'))}>`;
  const rows = Math.floor(rand() * 3);
  for (let r = 0; r < rows; r++) {
    s += pick(['\n' + indent, '\n', ' ']) + '<Row>';
    const cells = Math.floor(rand() * 3);
    for (let c = 0; c < cells; c++) {
      const comp = chance(0.4) ? components.get('HeaderCell') : components.get('Cell');
      s += pick(['\n' + indent + '  ', '']) + (chance(0.1) ? `<${comp.name}${attrs(comp)} />` : `<${comp.name}${attrs(comp)}>${inline(0, [])}</${comp.name}>`);
    }
    s += pick(['\n' + indent, '']) + '</Row>';
  }
  return s + pick(['\n' + '  '.repeat(depth), '']) + '</Table>';
}
// A menu as its rules want it (items only, each with its words), with the spacing varied.
function nav(depth) {
  const indent = '  '.repeat(depth + 1);
  const item = components.get('NavLink');
  let s = `<Nav${attrs(components.get('Nav'))}>`;
  const items = Math.floor(rand() * 4);
  for (let i = 0; i < items; i++) {
    s += pick(['\n' + indent, '\n', ' ', '']) + (chance(0.1) ? `<NavLink${attrs(item)} />` : `<NavLink${attrs(item)}>${inline(0, item.excludes ?? [])}</NavLink>`);
  }
  return s + pick(['\n' + '  '.repeat(depth), '']) + '</Nav>';
}
// A contact form as its rules want it (fields, a paragraph, the button), with the spacing varied.
function form(depth) {
  const indent = '  '.repeat(depth + 1);
  let s = `<Form${attrs(components.get('Form'))}>`;
  const n = Math.floor(rand() * 5);
  for (let i = 0; i < n; i++) {
    const r = rand();
    const comp = components.get(r < 0.6 ? 'Field' : r < 0.85 ? 'Submit' : 'Text');
    s += pick(['\n' + indent, '\n', ' ', '']);
    if (comp.kind === 'void') s += `<Field${attrs(comp)}${pick(['/>', ' />'])}`;
    else s += chance(0.1) ? `<${comp.name}${attrs(comp)} />` : `<${comp.name}${attrs(comp)}>${inline(0, comp.excludes ?? [])}</${comp.name}>`;
  }
  return s + pick(['\n' + '  '.repeat(depth), '']) + '</Form>';
}
// A quotation or a disclosure as its rules want it (only the blocks its children name, a few of
// them containers' own forms), with the spacing varied (rendering.md §7.17).
function framed(comp, depth) {
  const indent = '  '.repeat(depth + 1);
  let s = `<${comp.name}${attrs(comp)}>`;
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) {
    const kid = components.get(pick(comp.children));
    const one = kid.name === 'Table' ? table(depth + 1) : kid.name === 'List' ? list(depth + 1) : kid.name === 'Quote' ? framed(kid, depth + 1)
      : kid.kind === 'void' ? `<${kid.name}${attrs(kid)} />`
        : kid.kind === 'raw' ? `<Html>${pick(RAW)}</Html>` : `<${kid.name}${attrs(kid)}>${inline(0, kid.excludes ?? [])}</${kid.name}>`;
    s += pick(['\n' + indent, '\n', ' ', '']) + (chance(0.1) ? `<!--${pick([' メモ ', ''])}-->` : one);
  }
  return s + pick(['\n' + '  '.repeat(depth), '']) + `</${comp.name}>`;
}

// A list as its rules want it (items of words, now and then a comment), with the spacing varied.
function list(depth) {
  const indent = '  '.repeat(depth + 1);
  const item = components.get('ListItem');
  let s = `<List${attrs(components.get('List'))}>`;
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) {
    s += pick(['\n' + indent, '\n', ' ', '', '\r\n' + indent]);
    if (chance(0.1)) s += `<!--${pick([' メモ ', ''])}-->`;
    else s += chance(0.1) ? '<ListItem />' : `<ListItem>${pick(WS)}${inline(0, item.excludes ?? [])}</ListItem>`;
  }
  return s + pick(['\n' + '  '.repeat(depth), '']) + '</List>';
}
const components = new Map(comps.map((c) => [c.name, c]));

// A Part as its rules want it (Fills, now and then a comment), naming a slot of a definition or not,
// with the Fill's own attributes now and then (source-format.md §13).
function part(depth) {
  const indent = '  '.repeat(depth + 1);
  const fill = components.get('Fill');
  const s = `<Part name="${pick(PART_NAMES)}"`;
  if (chance(0.2)) return s + pick([' />', '/>']);
  let out = `${s}>`;
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) {
    out += pick(['\n' + indent, '\n', ' ', '', '\r\n' + indent]);
    if (chance(0.1)) {
      out += `<!--${pick([' メモ ', ''])}-->`;
      continue;
    }
    let open = `<Fill slot="${pick(SLOT_NAMES)}"`;
    for (const a of fill.attributes) if (a.name !== 'slot' && chance(0.25)) open += ` ${a.name}="${attrValue(a)}"`;
    out += chance(0.3) ? `${open}${pick([' />', '/>'])}` : `${open}>${pick(WS)}${inline(0, [])}</Fill>`;
  }
  return out + pick(['\n' + '  '.repeat(depth), '']) + '</Part>';
}

function block(depth) {
  if (chance(0.08)) return `<!--${pick([' メモ ', '', 'a\nb'])}-->`;
  // Forms a little more often than their share, so that enough of them read as forms.
  if (chance(0.03)) return form(depth);
  // Parts too, so that enough pages expand (source-format.md §13).
  if (chance(0.06)) return part(depth);
  let comp = pick(byKind(depth > 3 ? ['text', 'void', 'raw'] : ['container', 'text', 'void', 'raw']));
  // Parts that stand only in a table appear out of place now and then (to see them refused).
  while (comp.parents && chance(0.85)) comp = pick(byKind(['container', 'text', 'void', 'raw']));
  if (comp.name === 'Table' && chance(0.85)) return table(depth);
  if (comp.name === 'Nav' && chance(0.85)) return nav(depth);
  if (comp.name === 'Form' && chance(0.85)) return form(depth);
  if ((comp.name === 'Quote' || comp.name === 'Details') && chance(0.85)) return framed(comp, depth);
  if (comp.name === 'List' && chance(0.85)) return list(depth);
  if (comp.name === 'Part' && chance(0.85)) return part(depth);
  const open = `<${comp.name}${attrs(comp)}`;
  if (comp.kind === 'void') return open + pick(['/>', ' />']);
  if (comp.kind === 'raw') return `${open}>${pick(RAW)}${chance(0.5) ? pick(RAW) + pick(RAW) : ''}</Html>`;
  if (chance(0.1)) return open + ' />';
  if (comp.kind === 'text') return `${open}>${pick(WS)}${inline(0, comp.excludes ?? [])}</${comp.name}>`;
  const indent = '  '.repeat(depth + 1);
  let s = `${open}>`;
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) s += pick(['\n' + indent, '\n', ' ', '\r\n' + indent]) + block(depth + 1);
  return s + pick(['\n' + '  '.repeat(depth), '']) + `</${comp.name}>`;
}

function documentSource() {
  let s = chance(0.05) ? '﻿' : '';
  const n = Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) s += block(0) + pick(['\n', '\n\n', '\r\n', '']);
  return s;
}

function mutate(s) {
  const cps = Array.from(s);
  const k = 1 + Math.floor(rand() * 3);
  for (let i = 0; i < k && cps.length > 0; i++) {
    const at = Math.floor(rand() * cps.length);
    const r = rand();
    if (r < 0.4) cps.splice(at, 1);
    else if (r < 0.8) cps.splice(at, 0, pick(['<', '>', '/', '&', '"', '=', ' ', '\n', '\r', 'a', 'あ', '-', '!']));
    else cps[at] = pick(['<', '>', '"', 'x', '\r']);
  }
  return cps.join('');
}

// Random edits addressed by paths into the parsed tree.
function paths(node, prefix, outList) {
  (node.children ?? []).forEach((c, i) => {
    const p = prefix.concat(i);
    outList.push({ path: p, node: c });
    paths(c, p, outList);
  });
  return outList;
}

function randomNode() {
  return pick([
    { type: 'Text', props: { size: 'lg' }, children: [{ type: 'text', value: '追加 の\n文' }] },
    { type: 'Stack', props: { gap: 'sm' }, children: [{ type: 'Heading', props: { level: '2' }, children: [] }] },
    { type: 'Image', props: { src: '/n.png', alt: '<新>' } },
    { type: 'Embed', props: { src: pick(['/map/viewer.html?v=1', '//evil.example/x', 'https://www.google.com/maps/embed?pb=1', '/../cms/editor/', '/_wge/x.js']), title: '地図' } },
    { type: 'Row', props: {}, children: [{ type: 'Cell', props: {}, children: [{ type: 'text', value: 'セル' }] }] },
    { type: 'Cell', props: {}, children: [{ type: 'text', value: '新しいセル' }] },
    { type: 'HeaderCell', props: { scope: 'row' }, children: [] },
    { type: 'Table', props: {}, children: [{ type: 'Row', props: {}, children: [] }] },
    { type: 'Nav', props: { 'aria-label': 'メニュー' }, children: [{ type: 'NavLink', props: { href: '/', 'aria-current': 'page' }, children: [{ type: 'text', value: 'トップ' }] }] },
    { type: 'NavLink', props: { href: '/blog/' }, children: [{ type: 'text', value: '<記事>' }] },
    { type: 'comment', value: ' new ' },
    { type: 'comment', value: pick(['-', 'a\rb', 'a\r\nb']) },
    { type: 'Html', props: {}, raw: '<hr>' },
    { type: 'Strong', props: {}, children: [] },
    { type: 'Grid', props: {}, children: [] },
    { type: 'Form', props: { name: pick(['contact', 'a']) }, children: [{ type: 'Field', props: { type: 'email', name: 'email', label: 'メール', required: 'true' } }, { type: 'Submit', props: {}, children: [{ type: 'text', value: '送る' }] }] },
    { type: 'Field', props: { type: pick(['text', 'select', 'checkbox', 'textarea']), name: pick(['name', 'kind']), label: '<欄>', options: '甲|乙' } },
    { type: 'Submit', props: {}, children: [{ type: 'text', value: '送信' }] },
    { type: 'Divider', props: {} },
    { type: 'Quote', props: pick([{}, { source: '<人> & "本"', cite: '/a?b=1&c=2' }, { source: '' }]), children: [{ type: 'Text', props: {}, children: [{ type: 'text', value: '引用' }] }] },
    { type: 'Details', props: { summary: pick(['<質問>', '']), ...(chance(0.5) ? { open: 'true' } : {}) }, children: pick([[], [{ type: 'Text', props: {}, children: [{ type: 'text', value: '答え' }] }], [{ type: 'Heading', props: { level: '3' }, children: [] }]]) },
    { type: 'Embed', props: { src: pick(['https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?start=5', 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_&x=1']), title: '動画' } },
    { type: 'List', props: pick([{}, { ordered: 'true' }]), children: [{ type: 'ListItem', props: {}, children: [{ type: 'text', value: '項目' }] }] },
    { type: 'ListItem', props: {}, children: [{ type: 'text', value: '<新しい項目>' }] },
    // A Part and its Fills as the editor would put them (source-format.md §13), and a Fill alone.
    { type: 'Part', props: { name: pick(PART_NAMES) }, children: [{ type: 'Fill', props: { slot: pick(SLOT_NAMES), ...(chance(0.3) ? { src: '/n.png' } : {}) }, children: [{ type: 'text', value: '<差し込み>' }] }] },
    { type: 'Fill', props: { slot: 'name' }, children: [] },
    // A layout's parts and those that stand anywhere (rendering.md §7.21), as the editor would put them.
    { type: pick(['Content', 'PostTitle', 'PostDate', 'PostPager', 'ListTitle']), props: {} },
    { type: pick(['PostTerms', 'TermList']), props: pick([{ kind: 'tags' }, {}]) },
    { type: 'PostList', props: pick([{ view: 'cards', columns: '3' }, { thumb: 'side' }]) },
    { type: 'RecentPosts', props: pick([{ view: 'titles', count: '5' }, { count: '0' }]) },
    { type: 'Aside', props: { 'aria-label': '<補足>' }, children: [{ type: 'Text', props: {}, children: [{ type: 'BlogLink', props: pick([{}, { to: 'feed' }]), children: [{ type: 'text', value: 'ブログ' }] }] }] },
    { type: 'Grid', props: { columns: '2', sizes: pick(['1-3', '2-2']) }, children: [] },
  ]);
}

// Words as the editor writes them, with colours, markers and underlines (rendering.md §7.18), now and
// then nested or named as the schema refuses (a colour in a colour, a link in an underline).
function markedWords() {
  const mark = () => (chance(0.1)
    ? pick([{ type: 'Color', props: { name: 'red' } }, { type: 'Color', props: {} }, { type: 'Link', props: { href: '/a' } }])
    : pick([{ type: 'Color', props: { name: pick(['primary', 'muted', 'alert']) } }, { type: 'Mark', props: {} }, { type: 'Underline', props: {} }, { type: 'Strong', props: {} }, { type: 'BlogLink', props: pick([{}, { to: 'feed' }]) }]));
  const words = (depth) => Array.from({ length: 1 + Math.floor(rand() * 3) }, () => (depth < 2 && chance(0.4) ? { ...mark(), children: words(depth + 1) } : { type: 'text', value: pick(WORDS) + pick(WS) }));
  return words(0);
}

function randomOps(doc) {
  const ops = [];
  const n = 1 + Math.floor(rand() * 4);
  for (let i = 0; i < n; i++) {
    const all = paths(doc, [], [{ path: [], node: doc }]);
    const t = pick(all);
    const r = rand();
    const len = (t.node.children ?? []).length;
    let op;
    if (r < 0.25) {
      const comp = comps.find((c) => c.name === t.node.type);
      const attr = comp && comp.attributes.length ? pick(comp.attributes) : { name: 'gap', type: 'space' };
      op = { op: 'setProp', path: t.path, name: attr.name, value: chance(0.2) ? null : attrValue(attr) };
    } else if (r < 0.45) {
      op = { op: 'insert', parent: t.path, index: Math.floor(rand() * (len + 2)), node: randomNode() };
    } else if (r < 0.6) {
      op = { op: 'remove', path: t.path };
    } else if (r < 0.75) {
      const to = pick(all);
      op = { op: 'move', from: t.path, parent: to.path, index: Math.floor(rand() * ((to.node.children ?? []).length + 1)) };
    } else if (r < 0.92) {
      op = { op: 'setInline', path: t.path, children: chance(0.4) ? markedWords() : [{ type: 'text', value: pick(WORDS) + pick(WS) }, { type: 'Em', props: {}, children: [{ type: 'text', value: ' e ' }] }, { type: 'text', value: pick(WS) + 'z' }] };
    } else {
      op = { op: 'setRaw', path: t.path, raw: pick(['<p>r</p>', 'a\r\nb', 'x</Html>', 'a\rb', pick(RAW)]) };
    }
    ops.push(op);
    try {
      apply(doc, op);
    } catch (e) {
      if (!(e instanceof EditError)) throw e;
    }
  }
  return ops;
}

function apply(doc, op) {
  switch (op.op) {
    case 'setProp': return fmt.edit.setProp(doc, op.path, op.name, op.value);
    case 'insert': return fmt.edit.insert(doc, op.parent, op.index, op.node);
    case 'remove': return fmt.edit.remove(doc, op.path);
    case 'move': return fmt.edit.move(doc, op.from, op.parent, op.index);
    case 'setInline': return fmt.edit.setInline(doc, op.path, op.children);
    default: return fmt.edit.setRaw(doc, op.path, op.raw);
  }
}

const noticeList = (list) => list.map((n) => [n.code, n.slot, n.line, n.column]);

// What both implementations must say of a page's parts (source-format.md §13): the slot written on
// it, the parts it names, the expansion or its refusal, the Fills noted, the HTML with the parts, and
// the same written again (lenient). Null for a page with neither a slot nor a Part.
function partsResult(doc) {
  const out = {};
  const slot = parts.pageProblem(doc);
  if (slot) out.slot = [slot.code, slot.line, slot.column];
  const names = parts.partNames(doc);
  if (names.length === 0) return slot ? out : null;
  out.names = names;
  const notices = [];
  try {
    const x = parts.expandParts(doc, defs, { notices });
    out.expanded = fmt.serializeCanonical(x);
    out.count = x.nodeCount;
    out.html = renderer.renderFragment(doc, '', { parts: defs });
  } catch (e) {
    if (!(e instanceof PartError)) throw e;
    out.error = [e.code, e.part, e.slot, e.line, e.column];
  }
  out.notices = noticeList(notices);
  const lenientNotices = [];
  try {
    out.lenient = fmt.serializeCanonical(parts.expandParts(doc, defs, { lenient: true, notices: lenientNotices }));
  } catch (e) {
    if (!(e instanceof PartError)) throw e;
    out.lenient = [e.code, e.line, e.column];
  }
  out.lenientNotices = noticeList(lenientNotices);
  return out;
}

// What both implementations must say of a page and the layouts (rendering.md §7.21): where its parts
// break the rules, as a page and as each kind of layout; the page in each of the layouts (or why not)
// and written there with the site's parts and the links to the blog (or why not); and the page written
// with those links.
function templatesResult(doc) {
  const out = { problems: [null, ...schema.layouts].map((k) => {
    const p = templatesApi.templateProblem(doc, k);
    // The words too: the server shows them as they are.
    return p === null ? null : [p.code, p.line, p.column, p.message];
  }) };
  out.htmlBlog = renderer.renderFragment(doc, '', HREFS);
  out.in = {};
  for (const [name, tpl] of Object.entries(templates)) {
    const r = {};
    try {
      const x = templatesApi.expandTemplate(tpl, doc);
      r.expanded = fmt.serializeCanonical(x);
      r.count = x.nodeCount;
    } catch (e) {
      if (!(e instanceof TemplateError)) throw e;
      r.error = [e.code, e.line, e.column];
      out.in[name] = r;
      continue;
    }
    try {
      r.html = renderer.renderFragment(doc, '', { template: tpl, parts: defs, ...HREFS });
    } catch (e) {
      if (!(e instanceof PartError)) throw e;
      r.htmlError = [e.code, e.part, e.slot];
    }
    out.in[name] = r;
  }
  return out;
}

// What both implementations must agree on for one case.
function result(source, ops) {
  let doc;
  try {
    doc = fmt.parse(source);
  } catch (e) {
    if (!(e instanceof SourceError)) throw e;
    return { error: [e.code, e.line, e.column] };
  }
  const res = { tree: fmt.toJSON(doc), canonical: fmt.serializeCanonical(doc), html: renderer.renderFragment(doc), htmlLive: renderer.renderFragment(doc, '', { formAction }) };
  const partsBefore = partsResult(doc);
  if (partsBefore) res.parts = partsBefore;
  res.layouts = templatesResult(doc);
  if (ops) {
    res.editErrors = ops.map((op) => {
      try {
        apply(doc, op);
        return null;
      } catch (e) {
        if (!(e instanceof EditError)) throw e;
        return e.code;
      }
    });
    res.output = fmt.serialize(doc);
    // The elements and comments the page holds after the edits, as each side keeps it.
    res.count = doc.nodeCount;
    res.htmlAfter = renderer.renderFragment(doc);
    res.htmlLiveAfter = renderer.renderFragment(doc, '', { formAction });
    const partsAfter = partsResult(doc);
    if (partsAfter) res.partsAfter = partsAfter;
    res.layoutsAfter = templatesResult(doc);
  }
  return res;
}

// R4 on the published HTML: layout lives only in classes (no style attribute or
// other attributes outside a fixed set), and every class has a CSS rule.
// Raw Html blocks are the author's own markup, so they are left out of the check.
const ALLOWED_ATTRS = new Set(['class', 'href', 'src', 'alt', 'width', 'height', 'loading', 'decoding', 'title', 'scope', 'aria-label', 'aria-current', 'target', 'rel',
  // A form's (rendering.md §7.15): its address only from the server (formProblem).
  'method', 'action', 'id', 'for', 'type', 'name', 'value', 'maxlength', 'rows', 'required', 'disabled', 'autocomplete', 'aria-describedby', 'aria-hidden', 'tabindex',
  // A date's and a number's (forms.md §2.2): the browser checks them as the server does.
  'max', 'inputmode', 'pattern',
  // A quotation's address, an open disclosure, and what a video player asks for (rendering.md §7.17).
  'cite', 'open', 'allow', 'allowfullscreen', 'referrerpolicy']);
// The values a few of them may have (rendering.md §7.13): a link opens a new tab only with
// rel="noopener", and a rel comes only with such a target. A form's are fixed by the schema.
const FIXED_VALUES = {
  target: ['_blank'], rel: ['noopener'], loading: ['lazy', 'eager'], decoding: ['async'],
  method: ['post'], required: [''], disabled: [''], 'aria-hidden': ['true'], tabindex: ['-1'], rows: ['6'],
  type: ['text', 'email', 'tel', 'checkbox', 'radio', 'date', 'submit'], maxlength: Object.values(schema.forms.maxLength).map(String),
  max: ['9999-12-31'], inputmode: ['numeric'], pattern: ['[0-9]*'],
  autocomplete: [...comps.find((c) => c.name === 'Field').attributes.find((a) => a.name === 'autocomplete').values, 'off'],
  open: [''],
};
// An <iframe> loads only from the places schema.embedSources lists, and is always closed. A place
// with a rule (embedRules) takes only the rest its pattern names, whole, and its iframes alone carry
// the attributes it asks for, all of them and in its order (rendering.md §7.17).
const EMBED_SOURCES = schema.embedSources ?? [];
const EMBED_RULES = schema.embedRules ?? {};
const RULE_ATTRS = new Set(Object.values(EMBED_RULES).flatMap((r) => r.attrs.map(([k]) => k)));
for (const rule of Object.values(EMBED_RULES)) for (const [k, v] of rule.attrs) (FIXED_VALUES[k] ??= []).push(v);
const decodeAttr = (v) => v.replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const restOk = (s, src) => !EMBED_RULES[s] || new RegExp(`^(?:${EMBED_RULES[s].rest})$`).test(src.slice(s.length));
// A page of this site: no segment of its path that a browser reads as "." or "..", and not in a
// folder the schema keeps for WebGenEngine (rendering.md §7.2). Written apart from the format's.
const EMBED_RESERVED = schema.embedReserved ?? [];
const sitePageOk = (src) => {
  if (!src.startsWith('/') || src.startsWith('//')) return false;
  const path = src.slice(1).replace(/[?#][\s\S]*$/, '');
  const segments = path.split('/').map((s) => s.replace(/%2e/gi, '.'));
  return !segments.some((s) => s === '.' || s === '..') && !EMBED_RESERVED.some((r) => segments[0].toLowerCase() === r && /^[\x21-\x7e]*$/.test(segments[0]));
};
const embedPlaceOk = (src) => !/[\x00-\x20\x7f\\]/.test(src) && EMBED_SOURCES.some((s) => (s === '/' ? sitePageOk(src) : src.startsWith(s) && restOk(s, src)));
const ruleAttrsOf = (src) => Object.entries(EMBED_RULES).find(([s]) => src.startsWith(s))?.[1].attrs ?? [];
// The url rule (source-format.md §5), for a quotation's address.
const urlOk = (v) => {
  const scheme = /^([A-Za-z][A-Za-z0-9+.-]*):/.exec(v);
  return v !== '' && !/[\x00-\x20\x7f]/.test(v) && (!scheme || schema.urlSchemes.includes(scheme[1].toLowerCase()));
};
function htmlProblem(doc, live = false) {
  const html = renderer.renderFragment(stripRaw(doc), '', live ? { formAction, ...HREFS } : {});
  const layoutProblem = blogProblem(doc, html, live);
  if (layoutProblem) return layoutProblem;
  if ((html.match(/<iframe[\s>]/g) ?? []).length !== (html.match(/<\/iframe>/g) ?? []).length) return 'an <iframe> left open';
  for (const tag of html.matchAll(/<([a-z0-9]+)((?:\s[a-z-]+="[^"]*")*)>/g)) {
    if (/\starget="/.test(tag[2]) !== /\srel="noopener"/.test(tag[2])) return `a target without rel="noopener", or a rel without a target: ${tag[0]}`;
    if (tag[1] === 'iframe') {
      const src = decodeAttr(/\ssrc="([^"]*)"/.exec(tag[2])?.[1] ?? '');
      const want = ruleAttrsOf(src).map(([k, v]) => ` ${k}="${v}"`).join('');
      const got = [...tag[2].matchAll(/\s([a-z-]+)="([^"]*)"/g)].filter(([, k]) => RULE_ATTRS.has(k)).map(([m]) => m).join('');
      if (got !== want || (want !== '' && !tag[2].endsWith(want))) return `an <iframe> with the attributes of another place, or without its own: ${tag[0]}`;
    } else if (RULE_ATTRS.size > 0 && [...RULE_ATTRS].some((k) => new RegExp(`\\s${k}="`).test(tag[2]))) {
      return `a video player's attribute on <${tag[1]}>`;
    }
    for (const [, name, value] of tag[2].matchAll(/\s([a-z-]+)="([^"]*)"/g)) {
      if (!ALLOWED_ATTRS.has(name)) return `attribute ${name} on <${tag[1]}>`;
      if (FIXED_VALUES[name] && !FIXED_VALUES[name].includes(value)) return `${name}="${value}" on <${tag[1]}>`;
      if (tag[1] === 'iframe' && name === 'src' && !embedPlaceOk(decodeAttr(value))) return `an <iframe> loads from ${value}`;
      if (name === 'cite' && (tag[1] !== 'blockquote' || !urlOk(decodeAttr(value)))) return `cite="${value}" on <${tag[1]}>`;
      if (name === 'open' && tag[1] !== 'details') return `open on <${tag[1]}>`;
      if (name !== 'class') continue;
      for (const cls of value.split(' ')) {
        if (!new RegExp(`\\.${cls}(?![a-z0-9-])`).test(css)) return `class .${cls} has no CSS rule`;
      }
    }
  }
  // Every start tag must have been matched by the pattern above.
  const starts = (html.match(/<[a-z]/g) ?? []).length;
  const matched = [...html.matchAll(/<([a-z0-9]+)((?:\s[a-z-]+="[^"]*")*)>/g)].length;
  if (starts !== matched) return `unexpected tag syntax in ${html}`;
  // A list of data is its empty box and nothing else, whatever its attributes (rendering.md §7.8,
  // data.md §9.2): only the server fills it.
  const lists = (html.match(/<div class="wge-collection[" ]/g) ?? []).length;
  if (lists !== countOf(doc, 'Collection') || (html.match(/<div class="wge-collection"><\/div>/g) ?? []).length !== lists) return 'a list of data written with more than its empty box';
  // So is a language switch (i18n.md §4): only the server fills it.
  const switches = (html.match(/<div class="wge-lang-switch[" ]/g) ?? []).length;
  if (switches !== countOf(doc, 'LangSwitch') || (html.match(/<div class="wge-lang-switch"><\/div>/g) ?? []).length !== switches) return 'a language switch written with more than its empty box';
  // A list (rendering.md §7.16): an <ol> for each numbered List, a <ul> for each other one, and an
  // <li> for each item; nothing else outside Html writes an <li>.
  const listNodes = all(doc, 'List');
  const numbered = listNodes.filter((l) => l.props.ordered === 'true').length;
  const bulleted = listNodes.length - numbered;
  if ((html.match(/<ol[\s>]/g) ?? []).length !== numbered || (html.match(/<ol class="wge-list">/g) ?? []).length !== numbered) return 'the <ol>s written are not the numbered Lists';
  if ((html.match(/<ul[\s>]/g) ?? []).length !== bulleted || (html.match(/<ul class="wge-list">/g) ?? []).length !== bulleted) return 'the <ul>s written are not the other Lists';
  const items = countOf(doc, 'ListItem');
  if ((html.match(/<li[\s>]/g) ?? []).length !== items || (html.match(/<li>/g) ?? []).length !== items || (html.match(/<\/li>/g) ?? []).length !== items) return 'the <li>s written are not the ListItems';
  return framedProblem(doc, html) ?? formProblem(doc, html, live);
}

// A disclosure is one <details> with its <summary> first (open="" only when marked open); a
// quotation one <blockquote>, in a <figure> with one caption when its source is not empty, the
// caption a link when it names its address too; a divider one <hr> (rendering.md §7.17).
function framedProblem(doc, html) {
  const count = (re) => (html.match(re) ?? []).length;
  const details = all(doc, 'Details');
  if (count(/<details[ >]/g) !== details.length || count(/<\/details>/g) !== details.length) return 'the <details> written are not the Details';
  if (count(/<details[^>]*>\n\s*<summary class="wge-details-summary">[^<]*<\/summary>/g) !== details.length || count(/<summary[ >]/g) !== details.length) return 'a <details> without its summary first, or a <summary> elsewhere';
  if (count(/<details[^>]* open=""/g) !== details.filter((d) => d.props.open === 'true').length) return 'open where a disclosure is not marked open, or not where it is';
  const quotes = all(doc, 'Quote');
  const sourced = quotes.filter((q) => (q.props.source ?? '') !== '');
  if (count(/<blockquote[ >]/g) !== quotes.length || count(/<\/blockquote>/g) !== quotes.length) return 'the <blockquote>s written are not the Quotes';
  if (count(/<figure class="wge-quote-figure">\n\s*<blockquote /g) !== sourced.length || count(/<figure[ >]/g) !== sourced.length || count(/<\/figure>/g) !== sourced.length) return 'a figure where a quotation has no source, or none where it has';
  if (count(/<\/blockquote>\n\s*<figcaption class="wge-quote-source">/g) !== sourced.length || count(/<figcaption[ >]/g) !== sourced.length) return 'a quotation\'s caption that is not its source';
  if (count(/<figcaption class="wge-quote-source"><a href="/g) !== sourced.filter((q) => Object.hasOwn(q.props, 'cite')).length) return 'a source that links where the quotation names no address, or does not where it does';
  if (count(/<hr[ >]/g) !== all(doc, 'Divider').length) return 'the <hr>s written are not the Dividers';
  return null;
}

// A form (rendering.md §7.15): one <form> for each Form, sent to the server's address and with the
// field for robots only when the server gives one; otherwise it says it cannot be sent and its button
// is disabled. Every control has its label, every hint its control, and on a page whose forms and
// fields have names of their own no id comes twice.
function formProblem(doc, html, live) {
  const forms = all(doc, 'Form');
  const opens = [...html.matchAll(/<form class="wge-form"[^>]*>/g)];
  if (opens.length !== forms.length || (html.match(/<\/form>/g) ?? []).length !== forms.length) return 'the <form>s written are not the Forms';
  for (const [i, m] of opens.entries()) {
    if (!m[0].endsWith(live ? ` method="post" action="${ACTION}${forms[i].props.name}">` : ' method="post">')) return `a form written as ${m[0]}`;
  }
  if ((html.match(/ action="/g) ?? []).length !== (live ? forms.length : 0)) return 'an address that is not a form\'s from the server';
  if ((html.match(/ name="wge_trap"/g) ?? []).length !== (live ? forms.length : 0)) return 'the field for robots where a form does not send, or missing where it does';
  if ((html.match(/<p class="wge-form-closed">/g) ?? []).length !== (live ? 0 : forms.length)) return 'a form that cannot be sent does not say so';
  const buttons = [...html.matchAll(/<button class="wge-button" type="submit"( disabled="")?>/g)];
  if (buttons.length !== all(doc, 'Submit').length || buttons.some((b) => (b[1] !== undefined) === live)) return 'a button that sends where nothing is sent, or a disabled one where it is';
  const ids = [...html.matchAll(/<(?:input|select|textarea) [^>]*?id="([^"]*)"/g)].map((m) => m[1]).sort();
  const fors = [...html.matchAll(/<label [^>]*?for="([^"]*)"/g)].map((m) => m[1]).sort();
  if (JSON.stringify(ids) !== JSON.stringify(fors)) return 'a control without its label, or a label without its control';
  for (const [, id] of html.matchAll(/ aria-describedby="([^"]*)"/g)) {
    if (!html.includes(`<p class="wge-field-hint" id="${id}">`)) return `a hint that is not there: ${id}`;
  }
  const own = forms.every((f, i) => forms.findIndex((g) => g.props.name === f.props.name) === i && new Set(all(f, 'Field').map((x) => x.props.name)).size === all(f, 'Field').length);
  const every = [...html.matchAll(/ id="([^"]*)"/g)].map((m) => m[1]);
  if (own && new Set(every).size !== every.length) return 'an id twice where every form and field has a name of its own';
  return null;
}

// The blog's boxes and links (rendering.md §7.21): each box its empty element and nothing else, whatever
// its attributes (only the server fills it); a layout's Content nothing at all; a link to the blog its
// words only where the page is given no address, and an <a> to the one it names where it is.
function blogProblem(doc, html, linked) {
  // What is written of a page: not what stands in a Part (a Fill's words), which writes nothing here.
  const written = (node, test) => (node.type === 'Part' ? 0 : (test(node) ? 1 : 0) + (node.children ?? []).reduce((n, c) => n + written(c, test), 0));
  for (const [name, cls] of BOXES) {
    const n = written(doc, (x) => x.type === name);
    if ((html.match(new RegExp(`class="${cls}"`, 'g')) ?? []).length !== n || (html.match(new RegExp(`<div class="${cls}"></div>`, 'g')) ?? []).length !== n) return `a ${name} written with more than its empty box`;
  }
  if (renderer.renderFragment(stripType(stripRaw(doc), 'Content'), '', linked ? { formAction, ...HREFS } : {}) !== html) return 'a Content that writes something';
  const links = written(doc, (x) => x.type === 'BlogLink');
  const feeds = written(doc, (x) => x.type === 'BlogLink' && x.props.to === 'feed');
  if (!linked) return /wge-blog-link/.test(html) ? 'a link to the blog written where it has no address' : null;
  if ((html.match(/<a class="wge-blog-link[" ]/g) ?? []).length !== links) return 'the links to the blog written are not the BlogLinks';
  if ((html.match(/<a class="wge-blog-link(?: wge-blog-link-index)?" href="\.\.\/">/g) ?? []).length !== links - feeds) return 'a link to the blog that does not go to it';
  if ((html.match(/<a class="wge-blog-link wge-blog-link-feed" href="\.\.\/feed\.xml">/g) ?? []).length !== feeds) return 'a link to the feed that does not go to it';
  return null;
}

function stripType(node, type) {
  if (!node.children) return node;
  return { ...node, children: node.children.filter((c) => c.type !== type).map((c) => stripType(c, type)) };
}

function all(node, type) {
  return [...(node.type === type ? [node] : []), ...(node.children ?? []).flatMap((c) => all(c, type))];
}

function countOf(node, type) {
  return (node.type === type ? 1 : 0) + (node.children ?? []).reduce((n, c) => n + countOf(c, type), 0);
}

// Every part stands where the schema lets it: none inside a part that excludes it, however deep (a
// link in a button, a colour in a colour or a link, a link in an underline; rendering.md §7.18).
function excludesProblem(node, excluded = new Set()) {
  if (excluded.has(node.type)) return `${node.type} inside a part that excludes it`;
  const inner = new Set([...excluded, ...(components.get(node.type)?.excludes ?? [])]);
  for (const c of node.children ?? []) {
    const problem = excludesProblem(c, inner);
    if (problem) return problem;
  }
  return null;
}

function stripRaw(node) {
  if (!node.children) return node;
  return { ...node, children: node.children.filter((c) => c.type !== 'Html').map(stripRaw) };
}

// What sanitizing promises for every Html block (rendering.md §7): only allowed elements
// and attributes, URLs that pass the `url` rule, balanced elements, every `<` and `>` part
// of such a tag, and nothing more to change when sanitized again.
const policy = comps.find((c) => c.kind === 'raw').sanitize;
const sanitize = createSanitizer(policy, schema.urlSchemes);
function rawProblem(node) {
  if (node.type === 'Html') {
    const html = sanitize(node.raw);
    const where = `in ${JSON.stringify(html)}`;
    if (sanitize(html) !== html) return `sanitizing again changes the result ${where}`;
    const open = [];
    let tags = 0;
    for (const [, closing, name, list] of html.matchAll(/<(\/?)([a-z0-9]+)((?: [a-z]+="[^"<>]*")*)>/g)) {
      tags++;
      if (!Object.hasOwn(policy.elements, name)) return `element ${name} ${where}`;
      if (closing) {
        if (open.pop() !== name) return `unbalanced </${name}> ${where}`;
        continue;
      }
      for (const [, attr, value] of list.matchAll(/ ([a-z]+)="([^"]*)"/g)) {
        if (!policy.elements[name].includes(attr) && !policy.globalAttributes.includes(attr)) return `attribute ${attr} on ${name} ${where}`;
        if (!policy.urlAttributes.includes(attr)) continue;
        const url = value.replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
        const scheme = /^([A-Za-z][A-Za-z0-9+.-]*):/.exec(url);
        if (url === '' || /[\x00-\x20\x7f]/.test(url) || (scheme && !schema.urlSchemes.includes(scheme[1].toLowerCase()))) return `unsafe ${attr} ${where}`;
      }
      if (!policy.void.includes(name)) open.push(name);
    }
    if (open.length > 0) return `unclosed ${open.join(' ')} ${where}`;
    if ((html.match(/</g) ?? []).length !== tags || (html.match(/>/g) ?? []).length !== tags) return `markup outside allowed tags ${where}`;
    return null;
  }
  for (const c of node.children ?? []) {
    const problem = rawProblem(c);
    if (problem) return problem;
  }
  return null;
}

// Sources written out in full only: the limits' cases build theirs from repeats (fixtures/limits.json).
const fixtureSources = readdirSync(join(root, 'fixtures')).filter((f) => f.endsWith('.json'))
  .flatMap((f) => JSON.parse(readFileSync(join(root, 'fixtures', f), 'utf8')).map((c) => c.source)).filter((s) => typeof s === 'string');

// Elements and comments in a tree's JSON, counted again (the kept count must be this).
function recount(list) {
  return list.reduce((n, c) => (c.type === 'text' ? n : n + 1 + recount(c.children ?? [])), 0);
}

// Counted apart from parts.mjs (source-format.md §13.4): slots marked outside the Parts (a Fill's own
// slot names the one it fills), the bytes of the words, attribute values, Html and comments, the levels.
function ownSlots(node) {
  if (node.type === 'Part' || node.type === 'Fill' || node.type === 'text' || node.type === 'comment') return 0;
  return (Object.hasOwn(node.props ?? {}, 'slot') ? 1 : 0) + (node.children ?? []).reduce((n, c) => n + ownSlots(c), 0);
}
function weight(node) {
  if (node.type === 'text' || node.type === 'comment') return Buffer.byteLength(node.value);
  return Object.values(node.props ?? {}).reduce((b, v) => b + Buffer.byteLength(v), 0) + (node.raw === undefined ? 0 : Buffer.byteLength(node.raw))
    + (node.children ?? []).reduce((b, c) => b + weight(c), 0);
}
function levels(node) {
  if (node.type === 'text' || node.type === 'comment') return 0;
  return (node.type === 'document' ? 0 : 1) + Math.max(0, ...(node.children ?? []).map(levels));
}

// An expansion is a page as the format has it, within the limits: no Part, Fill or slot of a part
// left, the count it keeps, its canonical form read back as itself, and HTML as any page's.
function expansionProblem(doc, x) {
  const tree = fmt.toJSON(x);
  if (all(tree, 'Part').length > 0 || all(tree, 'Fill').length > 0) return 'a Part or a Fill left in the expansion';
  if (ownSlots(tree) !== ownSlots(fmt.toJSON(doc))) return 'a slot of a part left in the expansion';
  if (x.nodeCount !== recount(tree.children)) return `the expansion keeps ${x.nodeCount} for ${recount(tree.children)} parts and comments`;
  if (x.nodeCount > schema.limits.nodes || levels(tree) > schema.limits.depth || weight(tree) > schema.limits.bytes) return 'an expansion over the limits';
  const canonical = fmt.serializeCanonical(x);
  if (fmt.serialize(x) !== canonical) return 'an expansion not written in the canonical form';
  try {
    if (JSON.stringify(fmt.toJSON(fmt.parse(canonical))) !== JSON.stringify(tree)) return 'an expansion reads back as a different tree';
  } catch (e) {
    if (e instanceof SourceError) return `an expansion does not parse: ${e.message}`;
    throw e;
  }
  const problem = htmlProblem(x) ?? htmlProblem(x, true) ?? rawProblem(x) ?? excludesProblem(tree);
  if (problem) return `expanded: ${problem}`;
  if (/ slot="/.test(renderer.renderFragment(x))) return 'slot in the HTML';
  return null;
}

// What expanding promises (source-format.md §13): writing with the parts is writing the expansion; the
// page and the definitions stay as they were; written again (lenient), no Fill is refused, and where
// nothing was refused the result is the same; a refusal for the limits is one (with limits far above,
// the same page goes over them).
function partsProblem(doc) {
  if (parts.partNames(doc).length === 0) return null;
  const tree = JSON.stringify(fmt.toJSON(doc));
  const written = fmt.serialize(doc);
  const run = (api, lenient) => {
    const notices = [];
    try {
      return { x: api.expandParts(doc, defs, { lenient, notices }), notices };
    } catch (e) {
      if (!(e instanceof PartError)) throw e;
      return { error: e, notices };
    }
  };
  const strict = run(parts, false);
  const lenient = run(parts, true);
  if (JSON.stringify(fmt.toJSON(doc)) !== tree || fmt.serialize(doc) !== written) return 'expanding changed the page';
  if (JSON.stringify(Object.values(defs).map((d) => fmt.toJSON(d))) !== defTrees) return 'expanding changed a definition';
  if (lenient.error?.code === 'part-fill') return 'a Fill refused when written again';
  if (!strict.error) {
    if (lenient.error || fmt.serializeCanonical(lenient.x) !== fmt.serializeCanonical(strict.x) || JSON.stringify(noticeList(lenient.notices)) !== JSON.stringify(noticeList(strict.notices))) return 'written again otherwise where nothing was refused';
  } else if (strict.error.code !== 'part-fill') {
    const [a, b] = [strict.error, lenient.error];
    if (!b || a.code !== b.code || a.line !== b.line || a.column !== b.column) return 'written again refused otherwise';
  } else if (!lenient.notices.some((n) => n.code === 'part-fill')) {
    return 'a Fill refused, not noted when written again';
  }
  for (const [r, options] of [[strict, {}], [lenient, { partsLenient: true }]]) {
    if (!r.x) continue;
    const problem = expansionProblem(doc, r.x);
    if (problem) return problem;
    if (renderer.renderFragment(doc, '', { parts: defs, ...options }) !== renderer.renderFragment(r.x)) return 'writing with the parts is not writing the expansion';
  }
  if (strict.error?.code === 'part-too-large') {
    const big = run(bigParts, true);
    if (big.x) {
      const t = fmt.toJSON(big.x);
      if (big.x.nodeCount <= schema.limits.nodes && levels(t) <= schema.limits.depth && weight(t) <= schema.limits.bytes) return 'refused for the limits, within them';
    }
  }
  return null;
}

// What putting a page in a layout promises (rendering.md §7.21): the page where the layout's Content
// stood, and nothing of the layout's Content left (a Content of the page's own stays); a page as the
// format has it, within the limits, or refused for them when it is over them; writing the page in its
// layout is writing the expansion, with the site's parts too; the page and the layouts stay as they
// were. And of the rules: a page that is no layout is refused exactly when it has a layout's part.
function templatesProblem(doc) {
  const tree = JSON.stringify(fmt.toJSON(doc));
  const written = fmt.serialize(doc);
  const own = all(fmt.toJSON(doc), 'Content').length;
  for (const [name, tpl] of Object.entries(templates)) {
    let x;
    try {
      x = templatesApi.expandTemplate(tpl, doc);
    } catch (e) {
      if (!(e instanceof TemplateError)) throw e;
      if (name === 'twice') {
        if (e.code !== 'template-twice') return `the layout with the page twice refused as ${e.code}`;
        continue;
      }
      if (e.code !== 'template-too-large') return `a page refused by the ${name} layout as ${e.code}`;
      const big = bigTemplates.expandTemplate(tpl, doc);
      const t = fmt.toJSON(big);
      if (big.nodeCount <= schema.limits.nodes && levels(t) <= schema.limits.depth && weight(t) <= schema.limits.bytes) return 'refused for the limits in a layout, within them';
      continue;
    }
    if (name === 'twice') return 'the layout with the page twice expanded';
    const t = fmt.toJSON(x);
    if (all(t, 'Content').length !== own * (all(fmt.toJSON(tpl), 'Content').length)) return `a Content of the ${name} layout left, or one of the page's lost`;
    if (x.nodeCount !== recount(t.children)) return `the ${name} layout's expansion keeps ${x.nodeCount} for ${recount(t.children)}`;
    if (x.nodeCount > schema.limits.nodes || levels(t) > schema.limits.depth || weight(t) > schema.limits.bytes) return 'an expansion in a layout over the limits';
    const canonical = fmt.serializeCanonical(x);
    if (fmt.serialize(x) !== canonical) return 'an expansion in a layout not written in the canonical form';
    try {
      if (JSON.stringify(fmt.toJSON(fmt.parse(canonical))) !== JSON.stringify(t)) return 'an expansion in a layout reads back as a different tree';
    } catch (e) {
      if (e instanceof SourceError) return `an expansion in a layout does not parse: ${e.message}`;
      throw e;
    }
    const problem = htmlProblem(x) ?? htmlProblem(x, true) ?? rawProblem(x) ?? excludesProblem(t);
    if (problem) return `in the ${name} layout: ${problem}`;
    if (renderer.renderFragment(doc, '', { template: tpl, ...HREFS }) !== renderer.renderFragment(x, '', HREFS)) return 'writing the page in its layout is not writing the expansion';
    const withParts = (d, o) => {
      try {
        return renderer.renderFragment(d, '', { parts: defs, ...HREFS, ...o });
      } catch (e) {
        if (e instanceof PartError) return `${e.code} ${e.part} ${e.slot}`;
        throw e;
      }
    };
    if (withParts(doc, { template: tpl }) !== withParts(x, {})) return 'writing the page in its layout with the parts is not writing the expansion with them';
  }
  if (JSON.stringify(fmt.toJSON(doc)) !== tree || fmt.serialize(doc) !== written) return 'putting it in a layout changed the page';
  if (JSON.stringify(Object.values(templates).map((d) => fmt.toJSON(d))) !== templateTrees) return 'putting a page in it changed a layout';
  const layoutParts = [...LAYOUT_ONLY].reduce((n, type) => n + all(fmt.toJSON(doc), type).length, 0);
  if ((templatesApi.templateProblem(doc, null) === null) !== (layoutParts === 0)) return 'a page refused for a layout\'s part it does not have, or let through with one';
  return null;
}

// Agreement between JS and PHP says nothing about bugs they share, so check the
// same invariants as the fixture runners on every case. Returns a violation or null.
function invariant(source, ops) {
  let doc;
  try {
    doc = fmt.parse(source);
  } catch (e) {
    if (e instanceof SourceError) return null;
    throw e;
  }
  if (fmt.serialize(doc) !== source) return 'untouched serialize differs from the source';
  const before = htmlProblem(doc) ?? htmlProblem(doc, true) ?? rawProblem(doc);
  if (before) return before;
  const placed = excludesProblem(doc);
  if (placed) return placed;
  const canonical = fmt.serializeCanonical(doc);
  const again = fmt.parse(canonical);
  if (fmt.serializeCanonical(again) !== canonical) return 'canonical is not stable';
  if (JSON.stringify(fmt.toJSON(again)) !== JSON.stringify(fmt.toJSON(doc))) return 'canonical changes the tree';
  const partsBefore = partsProblem(doc);
  if (partsBefore) return partsBefore;
  const layoutsBefore = templatesProblem(doc);
  if (layoutsBefore) return layoutsBefore;
  // Expanding and writing with the parts left the page to read and write as it was.
  if (fmt.serialize(doc) !== source) return 'the page is written otherwise after expanding';
  for (const op of ops) {
    try {
      apply(doc, op);
    } catch (e) {
      if (!(e instanceof EditError)) throw e;
    }
  }
  const after = htmlProblem(doc) ?? htmlProblem(doc, true) ?? rawProblem(doc);
  if (after) return after;
  const placedAfter = excludesProblem(doc);
  if (placedAfter) return placedAfter;
  if (doc.nodeCount !== recount(fmt.toJSON(doc).children)) return `the kept count ${doc.nodeCount} is not the parts and comments on the page`;
  const partsAfter = partsProblem(doc);
  if (partsAfter) return partsAfter;
  const layoutsAfter = templatesProblem(doc);
  if (layoutsAfter) return layoutsAfter;
  const output = fmt.serialize(doc);
  try {
    if (JSON.stringify(fmt.toJSON(fmt.parse(output))) !== JSON.stringify(fmt.toJSON(doc))) return 'edited output reads back as a different tree';
  } catch (e) {
    if (e instanceof SourceError) return `edited output does not parse: ${e.message}`;
    throw e;
  }
  return null;
}

const cases = [];
const violations = [];
for (let i = 0; i < Number(count); i++) {
  let source = chance(0.2) ? pick(fixtureSources) : documentSource();
  if (chance(0.35)) source = mutate(source);
  let ops = null;
  try {
    ops = randomOps(fmt.parse(source));
  } catch (e) {
    if (!(e instanceof SourceError)) throw e;
  }
  cases.push({ source, ops, js: result(source, ops) });
  const v = ops ? invariant(source, ops) : null;
  if (v) violations.push({ i, v, source, ops });
}
// One line of JSON for the limits and the parts, then one for each case: check.php reads them one at a
// time, so the cases of a run need not fit in its memory_limit at once.
writeFileSync(out, [{ limits: schema.limits, parts: PART_SOURCES, templates: TEMPLATE_SOURCES, hrefs: HREFS }, ...cases].map((x) => JSON.stringify(x)).join('\n') + '\n');
const errorsSeen = new Set(cases.filter((c) => c.js.error).map((c) => c.js.error[0]));
const edited = cases.filter((c) => c.ops && c.js.output !== c.source).length;
console.log(`generated ${cases.length} cases (${cases.filter((c) => c.js.error).length} parse errors, ${edited} changed by edits, codes: ${[...errorsSeen].sort().join(' ')})`);
// How often the limits were met, reading and editing (source-format.md §12).
const met = (code) => `${cases.filter((c) => c.js.error?.[0] === code).length} read, ${cases.filter((c) => c.js.editErrors?.includes(code)).length} edited`;
console.log(`limits ${JSON.stringify(schema.limits)}: E_TOO_MANY ${met('E_TOO_MANY')}; E_TOO_DEEP ${met('E_TOO_DEEP')}`);
// How many lists were read (rendering.md §7.16), so a run shows they were tried.
const readLists = cases.filter((c) => c.js.tree).map((c) => [countOf(c.js.tree, 'List'), countOf(c.js.tree, 'ListItem')]);
console.log(`lists: ${readLists.filter(([n]) => n > 0).length} cases read with a list, ${readLists.reduce((s, [n]) => s + n, 0)} lists, ${readLists.reduce((s, [, k]) => s + k, 0)} items`);
// How many pages named parts, how they expanded and why not (source-format.md §13), so a run shows they were tried.
const partsLine = (key) => {
  const list = cases.map((c) => c.js[key]).filter((p) => p?.names);
  const codes = {};
  for (const p of list) if (p.error) codes[p.error[0]] = (codes[p.error[0]] ?? 0) + 1;
  const noted = (k, code) => list.reduce((n, p) => n + p[k].filter((x) => x[0] === code).length, 0);
  return `${list.length} with a Part, ${list.filter((p) => p.expanded !== undefined).length} expanded, refused ${JSON.stringify(codes)}, `
    + `${noted('notices', 'part-unused')} Fills not used, ${list.filter((p) => typeof p.lenient === 'string').length} written again (${noted('lenientNotices', 'part-fill')} Fills kept as the part has them)`;
};
console.log(`parts read: ${partsLine('parts')}; slots on pages: ${cases.filter((c) => c.js.parts?.slot).length}`);
console.log(`parts edited: ${partsLine('partsAfter')}`);
// How the pages went into the layouts and how the rules took them (rendering.md §7.21), so a run shows they were tried.
const layoutsLine = (key) => {
  const list = cases.map((c) => c.js[key]).filter(Boolean);
  const refused = {};
  const codes = {};
  let expanded = 0;
  for (const l of list) {
    for (const p of l.problems) if (p) codes[p[0]] = (codes[p[0]] ?? 0) + 1;
    for (const [name, r] of Object.entries(l.in)) {
      if (r.error) refused[`${name} ${r.error[0]}`] = (refused[`${name} ${r.error[0]}`] ?? 0) + 1;
      else expanded++;
    }
  }
  const withParts = list.filter((l) => l.problems[0]?.[0] === 'template-only').length;
  return `${list.length} pages, ${withParts} with a layout's part, ${expanded} put in a layout, refused ${JSON.stringify(refused)}, rules ${JSON.stringify(codes)}`;
};
console.log(`layouts read: ${layoutsLine('layouts')}`);
console.log(`layouts edited: ${layoutsLine('layoutsAfter')}`);
const linked = cases.filter((c) => /wge-blog-link/.test(c.js.layouts?.htmlBlog ?? '')).length;
console.log(`links to the blog: ${linked} pages read with one; boxes: ${cases.filter((c) => /wge-blog-(?!link)/.test(c.js.html ?? '')).length} pages read with one`);
for (const x of violations.slice(0, 3)) console.log(`VIOLATION case ${x.i}: ${x.v}\n  source: ${JSON.stringify(x.source)}\n  ops:    ${JSON.stringify(x.ops)}`);
console.log(`invariants: ${violations.length} violations`);
if (violations.length > 0) process.exitCode = 1;
