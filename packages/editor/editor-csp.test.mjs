// The editor's pages run this server's scripts alone (standalone.md §7.1, Standalone.php HEADERS:
// script-src 'self'): nothing in packages/editor/ may need more. No script inline, no handler in an
// attribute, no javascript: address, no eval or code from a string, no module from another site.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const files = (ext) => readdirSync(here).filter((f) => f.endsWith(ext) && !f.endsWith(`.test${ext}`));
const read = (f) => readFileSync(join(here, f), 'utf8');

test('no page has a script written in it, nor one from another site', () => {
  for (const f of files('.html')) {
    for (const [tag] of read(f).matchAll(/<script\b[^>]*>/gi)) {
      // A module, or the editor's two classic scripts (words-boot.js: the page's language before it is
      // drawn; look-boot.js: its look, light or dark).
      assert.match(tag, /\bsrc="(?:[a-z0-9-]+\.mjs|words-boot\.js|look-boot\.js)"/, `${f}: ${tag}`);
      assert.doesNotMatch(tag, /src="(?:https?:)?\/\//, `${f}: ${tag}`);
    }
  }
});

test('no page has a handler in an attribute nor a javascript: address', () => {
  for (const f of files('.html')) {
    const src = read(f).replace(/<!--[\s\S]*?-->/g, '');
    assert.doesNotMatch(src, /<[a-z][^>]*\son[a-z]+\s*=/i, f);
    assert.doesNotMatch(src, /javascript:/i, f);
  }
});

test('no module runs code from a string, sets a handler as an attribute or loads a module from another site', () => {
  for (const f of [...files('.mjs'), ...files('.js')]) {
    // Comments may name what is not done.
    const src = read(f).replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/.*$/gm, '$1');
    assert.doesNotMatch(src, /\beval\s*\(/, `${f}: eval`);
    assert.doesNotMatch(src, /\bnew\s+Function\s*\(/, `${f}: new Function`);
    assert.doesNotMatch(src, /\bset(?:Timeout|Interval)\s*\(\s*['"`]/, `${f}: a timer given a string`);
    assert.doesNotMatch(src, /setAttribute\(\s*['"`]on/i, `${f}: a handler set as an attribute`);
    assert.doesNotMatch(src, /\bimport\s*\(\s*['"`](?:https?:)?\/\//, `${f}: a module from another site`);
    assert.doesNotMatch(src, /^\s*import\b[^;]*from\s*['"`](?:https?:)?\/\//m, `${f}: a module from another site`);
  }
});
