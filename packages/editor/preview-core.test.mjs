// Tests of the import screen's previews (preview-core.mjs): a frame sandboxed with allow-same-origin
// only, whose document starts with a CSP of its own (classic-theme-import.md §3.8, the review of E3a:
// M1 for the classic theme's preview, and its information 2 for the block theme's header and footer,
// theme-import.md §11). Both screens make their frames so, and write nothing else into them.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const core = () => import('./preview-core.mjs');
const CSP = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'";
const HEAD = `<!doctype html><html lang="ja"><head><meta http-equiv="Content-Security-Policy" content="${CSP}">`;

test('the frame: sandboxed with allow-same-origin only, its document under a CSP first in its head', async () => {
  const { PREVIEW_CSP, PREVIEW_SANDBOX, previewDocument, previewFailed } = await core();
  assert.equal(PREVIEW_SANDBOX, 'allow-same-origin');
  assert.equal(PREVIEW_CSP, CSP);
  const doc = previewDocument({ header: 'H', main: null, note: '<b>&"\'', footer: 'F' }, { fragment: (src) => `<p>${src}</p>\n`, stylesheet: '.x { }' });
  assert.ok(doc.startsWith(HEAD), doc.slice(0, 200));
  assert.match(doc, /<header class="wge-site-header">\n<p>H<\/p>\n<\/header>/);
  assert.match(doc, /<p class="wpi-preview-main">&#60;b&#62;&#38;&#34;&#39;<\/p>/);
  assert.match(doc, /<footer class="wge-site-footer">\n<p>F<\/p>\n<\/footer>/);
  assert.ok(previewDocument({ header: null, main: 'M', note: '', footer: null }, { fragment: (s) => s, stylesheet: '' }).includes('<main class="wge-page">\nM</main>'));
  assert.equal((doc.match(/<meta\s[^>]*http-equiv/g) ?? []).length, 1);
  const failed = previewFailed('描けませんでした。<x>');
  assert.ok(failed.startsWith(HEAD));
  assert.match(failed, /描けませんでした。&#60;x&#62;<\/body><\/html>$/);
});

test('the block theme\'s header and footer (theme-parts.mjs): the same frame and document', async () => {
  const { PREVIEW_SANDBOX } = await core();
  const html = read('./import.html');
  const frame = /<iframe[^>]*id="theme-preview"[^>]*>/.exec(html)?.[0] ?? '';
  assert.match(frame, new RegExp(`\\ssandbox="${PREVIEW_SANDBOX}"`));
  assert.match(frame, /\sinert[\s>]/);
  const screen = read('./theme-parts.mjs');
  const writes = [...screen.matchAll(/srcdoc = ([^;]+);/g)].map((m) => m[1].trim());
  assert.equal(writes.length, 2);
  assert.ok(writes.some((w) => w.startsWith('previewDocument(')), writes.join(' / '));
  assert.ok(writes.some((w) => w.startsWith('previewFailed(')), writes.join(' / '));
  assert.match(screen, /from '\.\/preview-core\.mjs'/);
});

test('the classic theme\'s preview (classic-import.mjs) takes the same from here', async () => {
  const shared = await core();
  const classic = await import('./classic-import-core.mjs');
  assert.equal(classic.PREVIEW_SANDBOX, shared.PREVIEW_SANDBOX);
  assert.equal(classic.previewDocument, shared.previewDocument);
  assert.ok(classic.PREVIEW_FAILED.startsWith(HEAD));
});
