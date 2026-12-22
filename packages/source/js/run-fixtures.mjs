// Runs ../fixtures/*.json against the JS implementation. Usage: node run-fixtures.mjs
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createSourceFormat, SourceError, EditError } from './source-format.mjs';
import { createRenderer, knownTheme, RenderError, validateTheme } from './render.mjs';
import { createFonts } from './fonts.mjs';
import { createParts, PartError } from './parts.mjs';
import { createTemplates, TemplateError } from './templates.mjs';
import { rawHtmlProblem } from './sanitize-html.mjs';
import { createDisplays, DisplayError, DISPLAY_ALLOWED } from './displays.mjs';
import { readWith } from './messages.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const fmt = createSourceFormat(JSON.parse(readFileSync(join(root, 'schema.json'), 'utf8')));

// Key-sorted JSON, so both runners compare trees the same way.
function canon(v) {
  if (Array.isArray(v)) return `[${v.map(canon).join(',')}]`;
  if (v !== null && typeof v === 'object') return `{${Object.keys(v).sort().map((k) => `${JSON.stringify(k)}:${canon(v[k])}`).join(',')}}`;
  return JSON.stringify(v);
}

function applyOp(doc, op) {
  switch (op.op) {
    case 'setProp': return fmt.edit.setProp(doc, op.path, op.name, op.value);
    case 'insert': return fmt.edit.insert(doc, op.parent, op.index, op.node);
    case 'remove': return fmt.edit.remove(doc, op.path);
    case 'move': return fmt.edit.move(doc, op.from, op.parent, op.index);
    case 'setInline': return fmt.edit.setInline(doc, op.path, op.children);
    case 'setRaw': return fmt.edit.setRaw(doc, op.path, op.raw);
    default: throw new Error(`unknown op ${op.op}`);
  }
}

// A source is a string, or a list of strings and {"repeat": s, "times": n} (for the limits'
// cases, source-format.md §12). So is a part's definition (fixtures/parts.json).
function textOf(s) {
  return typeof s === 'string' ? s : s.map((p) => (typeof p === 'string' ? p : p.repeat.repeat(p.times))).join('');
}
function sourceOf(c) {
  return textOf(c.source);
}

// Elements and comments in a tree's JSON, counted again (the kept count must be this).
function recount(list) {
  return list.reduce((n, c) => (c.type === 'text' ? n : n + 1 + recount(c.children ?? [])), 0);
}

function runCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  const source = sourceOf(c);

  let doc;
  try {
    doc = fmt.parse(source);
  } catch (e) {
    if (!(e instanceof SourceError)) throw e;
    if (c.error) {
      const got = { code: e.code, line: e.line, column: e.column };
      check(canon(got) === canon(c.error), 'error', got, c.error);
    } else {
      errors.push(`unexpected error: ${e.message}`);
    }
    return errors;
  }
  if (c.error) return [`expected error ${canon(c.error)} but parsed`];

  if (c.tree) check(canon(fmt.toJSON(doc)) === canon(c.tree), 'tree', fmt.toJSON(doc), c.tree);
  check(fmt.serialize(doc) === source, 'untouched serialize must return the source', fmt.serialize(doc), source);
  const canonical = fmt.serializeCanonical(doc);
  if (c.canonical !== undefined) check(canonical === c.canonical, 'canonical', canonical, c.canonical);
  const again = fmt.parse(canonical);
  check(fmt.serializeCanonical(again) === canonical, 'canonical must be stable', fmt.serializeCanonical(again), canonical);
  check(canon(fmt.toJSON(again)) === canon(fmt.toJSON(doc)), 'canonical must keep the tree', fmt.toJSON(again), fmt.toJSON(doc));

  if (c.edits) {
    for (const op of c.edits) {
      try {
        applyOp(doc, op);
        if (op.expectError) errors.push(`op ${op.op} should fail with ${op.expectError}`);
      } catch (e) {
        if (!(e instanceof EditError)) throw e;
        if (op.expectError !== e.code) errors.push(`op ${op.op} failed: ${e.message}`);
      }
    }
    const kept = recount(fmt.toJSON(doc).children);
    check(doc.nodeCount === kept, 'the kept count of elements and comments', doc.nodeCount, kept);
    const out = fmt.serialize(doc);
    if (c.output !== undefined) check(out === c.output, 'output after edits', out, c.output);
    // The preserved output must read back as the edited tree.
    const reread = fmt.parse(out);
    check(canon(fmt.toJSON(reread)) === canon(fmt.toJSON(doc)), 'output must reparse to the edited tree', fmt.toJSON(reread), fmt.toJSON(doc));
    if (c.canonicalAfter !== undefined) check(fmt.serializeCanonical(doc) === c.canonicalAfter, 'canonical after edits', fmt.serializeCanonical(doc), c.canonicalAfter);
  }
  return errors;
}

// ---------------------------------------------------------------- render

const schema = JSON.parse(readFileSync(join(root, 'schema.json'), 'utf8'));
const defaultTheme = JSON.parse(readFileSync(join(root, 'theme.default.json'), 'utf8'));
const baseCss = readFileSync(join(root, 'render', 'base.css'), 'utf8');

// Deep merge where null deletes a key.
function patch(base, p) {
  const out = { ...base };
  for (const [k, v] of Object.entries(p)) {
    if (v === null) delete out[k];
    else if (v && typeof v === 'object' && !Array.isArray(v) && out[k] && typeof out[k] === 'object') out[k] = patch(out[k], v);
    else out[k] = v;
  }
  return out;
}

// As patch, each key set as the object's own: a file's "__proto__" is a key, as JSON.parse makes it.
function patchOwn(base, p) {
  const out = {};
  const put = (k, v) => Object.defineProperty(out, k, { value: v, enumerable: true, writable: true, configurable: true });
  for (const [k, v] of Object.entries(base)) put(k, v);
  for (const [k, v] of Object.entries(p)) {
    const own = Object.prototype.hasOwnProperty.call(out, k);
    put(k, v && typeof v === 'object' && !Array.isArray(v) && own && out[k] && typeof out[k] === 'object' ? patchOwn(out[k], v) : v);
  }
  return out;
}

// Every class name the schema can put on an element. A form's are in base.css's "@forms" block,
// which only a stylesheet with forms has (rendering.md §7.15); the layouts' and their parts' (a
// component or an attribute marked "css": "layout") in its "@layout" block the same way (§7.21).
function producibleClasses(withForms = false, withLayout = false) {
  const list = [];
  for (const comp of schema.components) {
    if (!comp.render || (comp.render.css === 'forms' && !withForms) || (comp.render.css === 'layout' && !withLayout)) continue;
    if (comp.render.class) list.push(comp.render.class);
    if (comp.render.link) list.push(comp.render.link.class);
    // A quotation's figure and caption, a disclosure's summary (rendering.md §7.17).
    if (comp.render.caption) list.push(comp.render.caption.class, comp.render.caption.captionClass);
    if (comp.render.summary) list.push(comp.render.summary.class);
    // A stacked table's cells' column headings (rendering.md §7.22).
    if (comp.render.cellLabels) list.push(comp.render.cellLabels.class);
    for (const entry of comp.render.classes ?? []) {
      const [name, prefix = name] = entry.split(':');
      const attr = comp.attributes.find((a) => a.name === name);
      if (attr.css === 'layout' && !withLayout) continue;
      const values = attr.type === 'space' ? schema.tokens.space
        : attr.type === 'enum' ? attr.values
          : Array.from({ length: attr.max - attr.min + 1 }, (_, i) => String(attr.min + i));
      for (const v of values) list.push(`wge-${prefix}-${v.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`);
    }
  }
  return list;
}

function runRenderCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  try {
    let theme = c.themePatch ? patch(defaultTheme, c.themePatch) : defaultTheme;
    // `themeRead` is a theme as a file gives it (a later version's, updates.md §11): read as the entries
    // read one (knownTheme), the keys left out said in `unknown`.
    if (c.themeRead) {
      const read = knownTheme(schema, patchOwn(defaultTheme, c.themeRead));
      check(canon(read.unknown) === canon(c.unknown), 'unknown', read.unknown, c.unknown);
      theme = read.theme;
    }
    const renderer = createRenderer(schema, theme, baseCss);
    // `forms` asks for the stylesheet of a site with a form (rendering.md §7.15), `layout` for that of
    // a site with layouts (§7.21).
    const forms = c.forms === true;
    const layout = c.layout === true;
    // `pluginStyles` are the plugins' styles at the stylesheet's end (plugins.md §12).
    const plugins = c.pluginStyles === undefined ? null : c.pluginStyles;
    // `stylesheetEnd` is what follows the named stylesheet (the plugins' styles), not kept in a file of its own.
    if (c.stylesheet) check(renderer.stylesheet({ forms, layout, plugins }) === readFileSync(join(root, 'fixtures', 'render', c.stylesheet), 'utf8') + (c.stylesheetEnd ?? ''), 'stylesheet', renderer.stylesheet({ forms, layout, plugins }), c.stylesheet);
    if (c.classCoverage) {
      const css = renderer.stylesheet({ forms, layout });
      for (const cls of producibleClasses(forms, layout)) {
        if (!new RegExp(`\\.${cls}(?![a-z0-9-])`).test(css)) errors.push(`no CSS rule for .${cls}`);
      }
    }
    if (c.source !== undefined) {
      const doc = fmt.parse(c.source);
      // `unchecked` puts values on the tree as they are, past the checks of the source (as a rewrite of
      // the server's might leave them, site.md §3.1): each a path of child indexes, a prop and its value.
      for (const u of c.unchecked ?? []) u.path.reduce((n, i) => n.children[i], doc).props[u.name] = u.value;
      // `trustRaw` marks a case rendered for an author who may publish raw HTML: true (every Html), or the
      // contents an admin trusted for the page (rendering.md §7.23).
      const trustRaw = Array.isArray(c.trustRaw) ? c.trustRaw : c.trustRaw === true;
      // `formAction` is where the server says a form sends: the address before the form's name.
      const formAction = typeof c.formAction === 'string' ? (props) => c.formAction + props.name : null;
      // Where links to the blog and its feed go from the page (BlogLink, rendering.md §7.21).
      const hrefs = { blogHref: c.blogHref ?? null, feedHref: c.feedHref ?? null };
      if (c.html !== undefined) {
        const html = renderer.renderFragment(doc, '', { trustRaw, lang: c.lang ?? 'ja', formAction, ...hrefs });
        check(html === c.html, 'html', html, c.html);
      }
      if (c.page) {
        // The site's header and footer are given as sources (site.md §5).
        const parts = { header: c.page.header === undefined ? null : fmt.parse(c.page.header), footer: c.page.footer === undefined ? null : fmt.parse(c.page.footer) };
        const page = renderer.renderPage(doc, { ...c.page, ...parts, trustRaw, formAction, ...hrefs });
        if (c.pageHtml !== undefined) check(page === c.pageHtml, 'page', page, c.pageHtml);
      }
    }
    if (c.renderError) errors.push(`expected ${canon(c.renderError)} but rendered`);
  } catch (e) {
    if (!(e instanceof RenderError)) throw e;
    const got = { code: e.code, key: e.key };
    if (c.renderError) check(canon(got) === canon(c.renderError), 'render error', got, c.renderError);
    else errors.push(`unexpected error: ${e.message}`);
  }
  return errors;
}

let passed = 0;
let failed = 0;
for (const c of JSON.parse(readFileSync(join(root, 'fixtures', 'render', 'cases.json'), 'utf8'))) {
  const errors = runRenderCase(c);
  if (errors.length === 0) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL render/cases.json :: ${c.name}`);
    for (const e of errors) console.log(`    ${e}`);
  }
}

// ---------------------------------------------------------------- a site's design (design.md)

const fontList = JSON.parse(readFileSync(join(root, 'fonts.json'), 'utf8'));
const fonts = createFonts(fontList);

function runDesignCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  if (c.sourceError) {
    try {
      fmt.parse(c.source);
      errors.push(`expected ${canon(c.sourceError)} but parsed`);
    } catch (e) {
      if (!(e instanceof SourceError)) throw e;
      const got = { code: e.code, line: e.line, column: e.column };
      check(canon(got) === canon(c.sourceError), 'source error', got, c.sourceError);
    }
    return errors;
  }
  if ('check' in c) {
    const problem = fonts.check(c.design);
    const got = problem === null ? null : { key: problem.key };
    check(canon(got) === canon(c.check), 'check', got, c.check);
  }
  if (c.google) check(fonts.google(c.google) === c.url, 'google', fonts.google(c.google), c.url);
  try {
    const base = c.themePatch ? patch(defaultTheme, c.themePatch) : defaultTheme;
    const theme = c.design !== undefined ? fonts.apply(base, c.design) : base;
    if (c.font) check(canon(theme.font) === canon(c.font), 'font', theme.font, c.font);
    if (c.rootFonts || c.source !== undefined || c.renderError) {
      const renderer = createRenderer(schema, theme, baseCss);
      if (c.rootFonts) {
        const got = renderer.stylesheet().split('\n').filter((l) => /^ {2}--wge-font-(?!size-)/.test(l));
        check(canon(got) === canon(c.rootFonts), 'root fonts', got, c.rootFonts);
      }
      if (c.source !== undefined) {
        const doc = fmt.parse(c.source);
        if (c.html !== undefined) check(renderer.renderFragment(doc) === c.html, 'html', renderer.renderFragment(doc), c.html);
        if (c.page) check(renderer.renderPage(doc, c.page) === c.pageHtml, 'page', renderer.renderPage(doc, c.page), c.pageHtml);
      }
    }
    if (c.renderError) errors.push(`expected ${canon(c.renderError)} but rendered`);
  } catch (e) {
    if (!(e instanceof RenderError)) throw e;
    const got = { code: e.code, key: e.key };
    if (c.renderError) check(canon(got) === canon(c.renderError), 'render error', got, c.renderError);
    else errors.push(`unexpected error: ${e.message}`);
  }
  return errors;
}

// The list itself: ids once, known kinds and groups, Google's families and weights as the css2 API
// takes them, every candidate a theme accepts in both slots, and the slots the parts' "font" names.
function listProblems() {
  const errors = [];
  const ids = new Set();
  for (const f of fontList.fonts) {
    if (ids.has(f.id) || !/^[a-z0-9]+(-[a-z0-9]+)*$/.test(f.id)) errors.push(`id ${f.id}`);
    ids.add(f.id);
    if (!['system', 'google'].includes(f.kind) || !Object.hasOwn(fontList.groups, f.group) || typeof f.label !== 'string') errors.push(`kind, group or label of ${f.id}`);
    if (f.kind === 'google' && (!/^[A-Za-z0-9]+( [A-Za-z0-9]+)*$/.test(f.family) || !f.weights.every((w) => Number.isInteger(w) && w >= 100 && w <= 900 && w % 100 === 0))) errors.push(`family or weights of ${f.id}`);
    try {
      createRenderer(schema, fonts.apply(defaultTheme, { fonts: { body: f.id, heading: f.id } }), baseCss);
    } catch (e) {
      errors.push(`${f.id}: ${e.message}`);
    }
  }
  for (const name of ['Heading', 'Text']) {
    const values = schema.components.find((comp) => comp.name === name).attributes.find((a) => a.name === 'font')?.values;
    if (canon(values) !== canon(fontList.slots)) errors.push(`${name}'s font is not the slots`);
  }
  return errors;
}

for (const [name, errors] of [
  ...JSON.parse(readFileSync(join(root, 'fixtures', 'render', 'design.json'), 'utf8')).map((c) => [`render/design.json :: ${c.name}`, runDesignCase(c)]),
  ['fonts.json :: the list of candidates', listProblems()],
]) {
  if (errors.length === 0) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL ${name}`);
    for (const e of errors) console.log(`    ${e}`);
  }
}

// (displays.json holds definitions and things, not pages: it is read below, on its own.)
for (const file of readdirSync(join(root, 'fixtures')).filter((f) => f.endsWith('.json') && f !== 'displays.json').sort()) {
  for (const c of JSON.parse(readFileSync(join(root, 'fixtures', file), 'utf8'))) {
    const errors = runCase(c);
    if (errors.length === 0) {
      passed++;
    } else {
      failed++;
      console.log(`FAIL ${file} :: ${c.name}`);
      for (const e of errors) console.log(`    ${e}`);
    }
  }
}

// ---------------------------------------------------------------- parts (source-format.md §13)

const partsApi = createParts(schema);
const partsRenderer = createRenderer(schema, defaultTheme, baseCss);
const placeOf = (p) => (p === null ? null : { code: p.code, line: p.line, column: p.column });

// A page with its parts' definitions: the definitions' rules, the page's slots, the expansion (or
// why it is refused), the Fills noted, the HTML; and, on every case, that writing the page with
// its parts is writing the page expanded, and that the page and the definitions are not changed.
function runPartsCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  const source = sourceOf(c);
  const page = fmt.parse(source);
  const texts = Object.fromEntries(Object.entries(c.parts ?? {}).map(([k, v]) => [k, textOf(v)]));
  const parts = Object.fromEntries(Object.entries(texts).map(([k, v]) => [k, fmt.parse(v)]));
  for (const [name, def] of Object.entries(parts)) {
    const got = placeOf(partsApi.definitionProblem(def));
    check(canon(got) === canon(c.definitionErrors?.[name] ?? null), `definition ${name}`, got, c.definitionErrors?.[name] ?? null);
  }
  const pageGot = placeOf(partsApi.pageProblem(page));
  check(canon(pageGot) === canon(c.pageError ?? null), 'page', pageGot, c.pageError ?? null);
  if (c.names) check(canon(partsApi.partNames(page)) === canon(c.names), 'names', partsApi.partNames(page), c.names);
  const trustRaw = c.trustRaw === true;
  const trees = [page, ...Object.values(parts)].map((d) => canon(fmt.toJSON(d)));
  const notices = [];
  let out;
  try {
    out = partsApi.expandParts(page, parts, { lenient: c.lenient === true, notices });
  } catch (e) {
    if (!(e instanceof PartError)) throw e;
    const got = { code: e.code, line: e.line, column: e.column };
    if (c.partError) check(canon(got) === canon(c.partError), 'part error', got, c.partError);
    else errors.push(`unexpected error: ${e.message}`);
    // The renderer refuses it the same way.
    try {
      partsRenderer.renderFragment(page, '', { parts, partsLenient: c.lenient === true, trustRaw });
      errors.push('the renderer wrote a page it cannot expand');
    } catch (e2) {
      if (!(e2 instanceof PartError) || e2.code !== e.code) throw e2;
    }
    return errors;
  }
  if (c.partError) return [`expected ${canon(c.partError)} but expanded`];
  const expanded = fmt.serializeCanonical(out);
  if (c.expanded !== undefined) check(expanded === c.expanded, 'expanded', expanded, c.expanded);
  if (c.nodes !== undefined) check(out.nodeCount === c.nodes, 'nodes', out.nodeCount, c.nodes);
  const noted = notices.map((n) => ({ code: n.code, slot: n.slot, line: n.line, column: n.column }));
  check(canon(noted) === canon(c.notices ?? []), 'notices', noted, c.notices ?? []);
  // The expansion is a page as the format has it: the count it keeps, its canonical form read again.
  check(out.nodeCount === recount(fmt.toJSON(out).children), 'the kept count of the expansion', out.nodeCount, recount(fmt.toJSON(out).children));
  check(fmt.serialize(out) === expanded, 'the expansion is written in the canonical form', fmt.serialize(out), expanded);
  if (expanded.length <= 300000) check(canon(fmt.toJSON(fmt.parse(expanded))) === canon(fmt.toJSON(out)), 'the expansion reads back as itself', null, null);
  const html = partsRenderer.renderFragment(page, '', { parts, partsLenient: c.lenient === true, trustRaw });
  if (c.html !== undefined) check(html === c.html, 'html', html, c.html);
  if (!trustRaw) check(partsRenderer.renderFragment(out) === html, 'writing with the parts is writing the expansion', partsRenderer.renderFragment(out), html);
  if (c.htmlWithoutParts !== undefined) check(partsRenderer.renderFragment(page) === c.htmlWithoutParts, 'html without the parts', partsRenderer.renderFragment(page), c.htmlWithoutParts);
  if (c.page) {
    const site = { header: c.page.header === undefined ? null : fmt.parse(c.page.header), footer: c.page.footer === undefined ? null : fmt.parse(c.page.footer) };
    const written = partsRenderer.renderPage(page, { ...c.page, ...site, trustRaw, parts, partsLenient: c.lenient === true });
    if (c.pageHtml !== undefined) check(written === c.pageHtml, 'page', written, c.pageHtml);
  }
  // Nothing was changed in what was given.
  check(fmt.serialize(page) === source, 'the page is written as it was read', fmt.serialize(page), source);
  for (const [name, def] of Object.entries(parts)) check(fmt.serialize(def) === texts[name], `definition ${name} is written as it was read`, null, null);
  check(canon([page, ...Object.values(parts)].map((d) => canon(fmt.toJSON(d)))) === canon(trees), 'the page and the definitions are as they were', null, null);
  return errors;
}

for (const c of JSON.parse(readFileSync(join(root, 'fixtures', 'parts.json'), 'utf8'))) {
  const errors = runPartsCase(c);
  if (errors.length === 0) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL parts.json (expanding) :: ${c.name}`);
    for (const e of errors) console.log(`    ${e}`);
  }
}

// ---------------------------------------------------------------- layouts (rendering.md §7.21)

const templatesApi = createTemplates(schema);

// A layout (its "source"): where its parts break the rules for a kind of layout ("kind", null for a
// source that is no layout); and with a "page" (a source, or null for a list's layout), the page in
// it (or why it is refused), its HTML with the site's parts and the links to the blog, the whole page.
// On every case: writing the page in its layout is writing the expansion, and nothing given changes.
function runTemplatesCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  const source = sourceOf(c);
  const layout = fmt.parse(source);
  if ('kind' in c) {
    const got = placeOf(templatesApi.templateProblem(layout, c.kind));
    check(canon(got) === canon(c.problem ?? null), 'problem', got, c.problem ?? null);
  }
  if (!('page' in c)) return errors;
  const pageText = c.page === null ? '' : textOf(c.page);
  const page = fmt.parse(pageText);
  const texts = Object.fromEntries(Object.entries(c.parts ?? {}).map(([k, v]) => [k, textOf(v)]));
  const parts = c.parts === undefined ? null : Object.fromEntries(Object.entries(texts).map(([k, v]) => [k, fmt.parse(v)]));
  const hrefs = { blogHref: c.blogHref ?? null, feedHref: c.feedHref ?? null };
  const trees = [layout, page, ...Object.values(parts ?? {})].map((d) => canon(fmt.toJSON(d)));
  let out;
  try {
    out = templatesApi.expandTemplate(layout, c.page === null ? null : page);
  } catch (e) {
    if (!(e instanceof TemplateError)) throw e;
    const got = { code: e.code, line: e.line, column: e.column };
    if (c.templateError) check(canon(got) === canon(c.templateError), 'template error', got, c.templateError);
    else errors.push(`unexpected error: ${e.message}`);
    // The renderer refuses it the same way.
    try {
      partsRenderer.renderFragment(page, '', { template: layout, parts, ...hrefs });
      errors.push('the renderer wrote a page it cannot put in its layout');
    } catch (e2) {
      if (!(e2 instanceof TemplateError) || e2.code !== e.code) throw e2;
    }
    return errors;
  }
  if (c.templateError) return [`expected ${canon(c.templateError)} but expanded`];
  const expanded = fmt.serializeCanonical(out);
  if (c.expanded !== undefined) check(expanded === c.expanded, 'expanded', expanded, c.expanded);
  if (c.nodes !== undefined) check(out.nodeCount === c.nodes, 'nodes', out.nodeCount, c.nodes);
  // The expansion is a page as the format has it: the count it keeps, its canonical form read again.
  check(out.nodeCount === recount(fmt.toJSON(out).children), 'the kept count of the expansion', out.nodeCount, recount(fmt.toJSON(out).children));
  check(fmt.serialize(out) === expanded, 'the expansion is written in the canonical form', fmt.serialize(out), expanded);
  if (expanded.length <= 300000) check(canon(fmt.toJSON(fmt.parse(expanded))) === canon(fmt.toJSON(out)), 'the expansion reads back as itself', null, null);
  const html = partsRenderer.renderFragment(page, '', { template: layout, parts, ...hrefs });
  if (c.html !== undefined) check(html === c.html, 'html', html, c.html);
  check(partsRenderer.renderFragment(out, '', { parts, ...hrefs }) === html, 'writing the page in its layout is writing the expansion', partsRenderer.renderFragment(out, '', { parts, ...hrefs }), html);
  if (c.pageHtml !== undefined) {
    const p = c.pageOptions ?? {};
    const site = { header: p.header === undefined ? null : fmt.parse(p.header), footer: p.footer === undefined ? null : fmt.parse(p.footer) };
    const written = partsRenderer.renderPage(page, { ...p, ...site, template: layout, parts, ...hrefs });
    check(written === c.pageHtml, 'page', written, c.pageHtml);
  }
  // Nothing was changed in what was given.
  check(fmt.serialize(layout) === source, 'the layout is written as it was read', fmt.serialize(layout), source);
  check(fmt.serialize(page) === pageText, 'the page is written as it was read', fmt.serialize(page), pageText);
  check(canon([layout, page, ...Object.values(parts ?? {})].map((d) => canon(fmt.toJSON(d)))) === canon(trees), 'the layout, the page and the parts are as they were', null, null);
  return errors;
}

// The editor's preview of a layout (JS only; rendering.md §7.21): the Content and the blog's boxes are
// frames named by layoutLabel (or by their type), and a link to the blog with no address is an <a>
// without one, so that its words edited in place read back as it (inline-dom.mjs).
{
  const doc = fmt.parse('<Stack>\n  <PostDate />\n  <Content />\n  <Text><BlogLink to="feed">RSS</BlogLink></Text>\n</Stack>\n');
  const label = (type) => (type === 'Content' ? '（ここに記事の本文が入ります）' : `[${type}]`);
  const got = [partsRenderer.renderFragment(doc, '', { annotate: true, layoutLabel: label }), partsRenderer.renderFragment(doc, '', { inert: true })];
  const want = [
    '<div data-wge-path="0" class="wge-stack">\n  <div data-wge-path="0.0" class="wge-edit-raw wge-blog-post-date">[PostDate]</div>\n  <div data-wge-path="0.1" class="wge-edit-raw">（ここに記事の本文が入ります）</div>\n  <p data-wge-path="0.2" class="wge-text"><a class="wge-blog-link wge-blog-link-feed">RSS</a></p>\n</div>\n',
    '<div class="wge-stack">\n  <div class="wge-edit-raw wge-blog-post-date">PostDate</div>\n  <div class="wge-edit-raw">Content</div>\n  <p class="wge-text"><a class="wge-blog-link wge-blog-link-feed">RSS</a></p>\n</div>\n',
  ];
  if (canon(got) === canon(want)) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL templates (the editor's preview)\n      actual:   ${JSON.stringify(got)}\n      expected: ${JSON.stringify(want)}`);
  }
}

for (const c of JSON.parse(readFileSync(join(root, 'fixtures', 'templates.json'), 'utf8'))) {
  const errors = runTemplatesCase(c);
  if (errors.length === 0) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL templates.json (layouts) :: ${c.name}`);
    for (const e of errors) console.log(`    ${e}`);
  }
}

// Whether raw HTML ends closed (rendering.md §7.23.3): the same answer as HtmlSanitizer::rawProblem.
for (const c of JSON.parse(readFileSync(join(root, 'fixtures', 'render', 'raw-html.json'), 'utf8')).cases) {
  const got = rawHtmlProblem(c.html);
  if (got === c.problem) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL render/raw-html.json :: ${JSON.stringify(c.html)}\n      actual:   ${JSON.stringify(got)}\n      expected: ${JSON.stringify(c.problem)}`);
  }
}

// ---------------------------------------------------------------- displays (display-templates.md)

const displaysApi = createDisplays(schema);
const displaysRenderer = createRenderer(schema, defaultTheme, baseCss);
const hasOwn = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

// A display's definition with the fields its slots take: why it is refused (and that filling refuses it
// the same way); else one thing filled in (its canonical source), written by the renderer, with no
// script, no picture but an uploaded or stand-in one, and the definition as it was.
function runDisplaysCase(c) {
  const errors = [];
  const check = (ok, what, actual, expected) => {
    if (!ok) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  // What a display may hold, and every other part of the schema named as refused: a part allowed on
  // one side only, or one the schema gains, is caught here.
  if (c.allowed) {
    check(canon([...DISPLAY_ALLOWED].sort()) === canon([...c.allowed].sort()), 'what a display may hold', DISPLAY_ALLOWED, c.allowed);
    const named = [...c.allowed, ...c.refused].sort();
    const all = schema.components.map((x) => x.name).sort();
    check(canon(named) === canon(all), 'every part of the schema named once', named, all);
    return errors;
  }
  const def = fmt.parse(c.definition);
  const tree = canon(fmt.toJSON(def));
  const found = displaysApi.displayProblem(def, c.fields, c.declaration ?? null);
  const got = placeOf(found);
  const wanted = c.problem ? { code: c.problem.code, line: c.problem.line, column: c.problem.column } : null;
  check(canon(got) === canon(wanted), 'problem', got, wanted);
  // Its words too, where the case gives them (the same in JS and PHP).
  if (c.problem?.message !== undefined) check(found?.message === c.problem.message, 'the problem\'s words', found?.message, c.problem.message);
  // A value {"text": […]} is that text, as a source's (for the limits); any other value as it is. So are
  // the title, and "filled" when it is a list.
  const valueOf = (v) => (v !== null && typeof v === 'object' && !Array.isArray(v) && hasOwn(v, 'text') ? textOf(v.text) : v);
  const options = { titleLevel: c.titleLevel ?? 2, title: valueOf(c.title ?? '') };
  const item = Object.fromEntries(Object.entries(c.item ?? {}).map(([k, v]) => [k, valueOf(v)]));
  if (c.problem) {
    try {
      displaysApi.fillDisplay(def, c.fields, item, c.declaration ?? {}, options);
      errors.push('filled a definition that is refused');
    } catch (e) {
      if (!(e instanceof DisplayError)) throw e;
      check(e.code === c.problem.code, 'filling refuses it the same way', e.code, c.problem.code);
    }
    return errors;
  }
  const out = displaysApi.fillDisplay(def, c.fields, item, c.declaration, options);
  const filled = fmt.serializeCanonical(out);
  const want = textOf(c.filled);
  check(filled === want, 'filled', filled.length > 2000 ? `${filled.slice(0, 2000)}…` : filled, want.length > 2000 ? `${want.slice(0, 2000)}…` : want);
  const html = displaysRenderer.renderFragment(out);
  if (c.html !== undefined) check(html === c.html, 'html', html, c.html);
  check(!/<script|<img src=x|javascript:/i.test(html), 'no script nor a thing\'s markup in the HTML', html, null);
  // (A stand-in picture stands only in a slot, which a thing's picture fills or takes out.)
  for (const m of html.matchAll(/ src="([^"]*)"/g)) check(/^\.\.\/media\/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$/.test(m[1]), 'a picture is an uploaded one', m[1], '../media/…');
  check(!/ slot=/.test(filled), 'no slot is left', filled, null);
  check(canon(fmt.toJSON(def)) === tree && fmt.serialize(def) === c.definition, 'the definition is as it was', null, null);
  return errors;
}

for (const c of JSON.parse(readFileSync(join(root, 'fixtures', 'displays.json'), 'utf8'))) {
  const errors = runDisplaysCase(c);
  if (errors.length === 0) {
    passed++;
  } else {
    failed++;
    console.log(`FAIL displays.json :: ${c.name}`);
    for (const e of errors) console.log(`    ${e}`);
  }
}

// ---------------------------------------------------------------- the words of the errors (admin-english.md §36)

// The error a case's input makes, thrown or given (a part's Fill not used is its first notice); null for none.
function errorOf(c) {
  const source = () => fmt.parse(textOf(c.source));
  switch (c.do) {
    case 'parse': source(); return null;
    case 'edit': {
      const doc = source();
      for (const op of c.edits) applyOp(doc, op);
      return null;
    }
    case 'definition': return partsApi.definitionProblem(source());
    case 'page': return partsApi.pageProblem(source());
    case 'expand': {
      const notices = [];
      partsApi.expandParts(source(), Object.fromEntries(Object.entries(c.parts).map(([k, v]) => [k, fmt.parse(textOf(v))])), { lenient: c.lenient === true, notices });
      return notices[0] ?? null;
    }
    case 'layout': return templatesApi.templateProblem(source(), c.kind);
    case 'in-layout': templatesApi.expandTemplate(source(), fmt.parse(textOf(c.page))); return null;
    case 'display': return displaysApi.displayProblem(source(), c.fields, c.declaration ?? null);
    case 'fill': displaysApi.fillDisplay(source(), c.fields, {}, c.declaration); return null;
    case 'design': return fonts.check(c.design);
    case 'theme': validateTheme(schema, 'theme' in c ? c.theme : patch(defaultTheme, c.themePatch)); return null;
    case 'write': displaysRenderer.renderPage(fmt.parse(''), { ...c.page, blogHref: c.blogHref ?? null }); return null;
    case 'styles': displaysRenderer.stylesheet({ plugins: c.pluginStyles }); return null;
    default: throw new Error(`unknown do ${c.do}`);
  }
}

// A word kept, as the cases have it: without "with" when nothing fills it.
function keptAs(kept) {
  const values = Object.entries(kept.with ?? {}).map(([k, v]) => [k, v !== null && typeof v === 'object' ? keptAs(v) : v]);
  return values.length === 0 ? { word: kept.word } : { word: kept.word, with: Object.fromEntries(values) };
}

// Each case breaks one rule: the same code, key and values in JS and PHP (a difference would say another
// thing on the screen than on the server), and the Japanese they were before there was a table. What the
// words are made of is read by a reader that writes down what it is given; an exception keeps it too.
const written = (key, values) => JSON.stringify([key, values]);
const WRITTEN = '["source-errors.';
function unwritten(text) {
  const [word, values] = JSON.parse(text);
  return { word, with: Object.fromEntries(Object.entries(values).map(([k, v]) => [k, typeof v === 'string' && v.startsWith(WRITTEN) ? unwritten(v) : v])) };
}
function runWordsCase(c, seen) {
  const errors = [];
  const check = (actual, what, expected) => {
    if (canon(actual) !== canon(expected)) errors.push(`${what}\n      actual:   ${JSON.stringify(actual)}\n      expected: ${JSON.stringify(expected)}`);
  };
  const found = (words) => {
    const before = readWith(words);
    try {
      const problem = errorOf(c);
      return problem === null ? {} : { ...problem, thrown: null, names: Object.keys(problem) };
    } catch (e) {
      if (!e.words) throw e;
      return { code: e.code, key: e.key, message: e.message, thrown: e.words };
    } finally {
      readWith(before);
    }
  };
  const japanese = found(null);
  if (japanese.message === undefined) return ['no error'];
  check(japanese.code ?? null, 'code', c.expect.code ?? null);
  check(japanese.key ?? null, 'key', c.expect.key ?? null);
  // What a problem's words are made of stays inside: the program is told the sentence, and where it is.
  check((japanese.names ?? []).filter((n) => !['code', 'key', 'part', 'slot', 'line', 'column', 'message'].includes(n)), 'what else the program is told', []);
  // An exception's message has its code and its place before the words.
  if (japanese.thrown === null) check(japanese.message, 'message', c.expect.message);
  else if (!japanese.message.startsWith(`${japanese.code} `) || !japanese.message.endsWith(` ${c.expect.message}`)) check(japanese.message, 'message', c.expect.message);
  const { message, thrown } = found(written);
  const words = unwritten(message.slice(message.indexOf(WRITTEN)));
  check(keptAs(words), 'words', c.expect.words);
  if (thrown !== null) check(keptAs(thrown), 'the words the exception keeps', c.expect.words);
  const walk = (kept) => {
    seen.add(kept.word);
    for (const v of Object.values(kept.with)) if (v !== null && typeof v === 'object') walk(v);
  };
  walk(words);
  return errors;
}

{
  const seen = new Set();
  const cases = JSON.parse(readFileSync(join(root, 'fixtures', 'words', 'errors.json'), 'utf8')).filter((c) => (c.only ?? 'js') === 'js');
  const results = cases.map((c) => [c.name, runWordsCase(c, seen)]);
  // Every word of the table is in a case, but those no input reaches: a block that stands only in another
  // refused before it, a move into itself (what moves is out of the page by then), and PHP's own.
  const NOT_REACHED = ['source-errors.edit.move-inside', 'source-errors.edit.props', 'source-errors.encoding', ...['fill', 'field', 'submit', 'row', 'header-cell', 'cell', 'nav-link'].map((n) => `source-errors.part-name.${n}`)];
  const table = Object.keys(JSON.parse(readFileSync(join(root, 'words', 'ja', 'source-errors.json'), 'utf8')));
  results.push(['every word of the table is in a case', table.filter((k) => !seen.has(k) && !NOT_REACHED.includes(k))]);
  for (const [name, errors] of results) {
    if (errors.length === 0) {
      passed++;
    } else {
      failed++;
      console.log(`FAIL words/errors.json :: ${name}`);
      for (const e of errors) console.log(`    ${e}`);
    }
  }
}

console.log(`js: ${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
