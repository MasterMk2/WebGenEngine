// The editor (editor.mjs) reads by its id, with $(), only what its page (index.html) holds: an element
// it makes itself, such as a field of the right panel, is taken out of the document while a block's
// settings take that panel, and $() then gives null. Such a field is read from the thing that made it
// (the right panel's title for search results and "not shown in search engines": seoPanel, whose
// fields the request to publish reads; before, `$('page-seo-title').value` threw with a block selected,
// and 「公開を依頼」 did nothing). An id the page does not hold is let only with ?. after it.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const read = (f) => readFileSync(join(here, f), 'utf8');

test('the editor reads by id, without ?., only what index.html holds', () => {
  const page = new Set([...read('index.html').matchAll(/\bid="([^"]+)"/g)].map((m) => m[1]));
  const src = read('editor.mjs');
  assert.match(src, /^const \$ = \(id\) => document\.getElementById\(id\);$/m, 'editor.mjs: $ is getElementById');
  const missing = [];
  for (const m of src.matchAll(/\$\('([A-Za-z0-9_-]+)'\)(\?\.)?/g)) {
    if (m[2] || page.has(m[1])) continue;
    missing.push(`${m[1]} (line ${src.slice(0, m.index).split('\n').length})`);
  }
  assert.deepEqual(missing, []);
});
