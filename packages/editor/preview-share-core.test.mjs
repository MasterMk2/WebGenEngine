import test from 'node:test';
import assert from 'node:assert/strict';
import { DEFAULT_HOURS, HOURS, hoursWord, linkUrl, makeProblem, previewable, rowWord, rowsOf } from './preview-share-core.mjs';

const ping = { ok: true, site: true, previewLinks: true };
const token = 'A'.repeat(20) + '-_' + 'b9'.repeat(10) + 'z';

test('offered for a site\'s pages and posts only, where the server gives them', () => {
  assert.ok(previewable('top', ping) && previewable('about', ping) && previewable('news-1', ping));
  for (const id of ['part-header', 'part-footer', 'part-404', 'part-card', 'part-post', 'data-event-1']) assert.ok(!previewable(id, ping), id);
  assert.ok(!previewable('about', { ...ping, previewLinks: undefined }), 'not given (a front, an edition)');
  assert.ok(!previewable('about', { ...ping, site: undefined }), 'a blog alone');
  assert.ok(!previewable('about', null) && !previewable('', ping) && !previewable('About', ping) && !previewable(undefined, ping));
});

test('the times offered, the one chosen at first, and their words', () => {
  assert.deepEqual(HOURS, [24, 72, 168]);
  assert.ok(HOURS.includes(DEFAULT_HOURS));
  assert.deepEqual(HOURS.map(hoursWord), ['1日', '3日', '7日']);
});

test('the address: under the server\'s base, from the editor\'s folder; nothing else', () => {
  assert.equal(token.length, 43);
  assert.equal(linkUrl(`preview/${token}/about/`, 'https://cms.example/wge/editor/index.html#p=about'), `https://cms.example/wge/preview/${token}/about/`);
  assert.equal(linkUrl(`preview/${token}/`, 'http://127.0.0.1:8770/editor/index.html'), `http://127.0.0.1:8770/preview/${token}/`);
  assert.equal(linkUrl(`preview/${token}/blog/news-1/`, 'https://cms.example/editor/'), `https://cms.example/preview/${token}/blog/news-1/`);
  for (const bad of [null, '', 'preview/short/about/', `preview/${token}/../x/`, `https://evil.example/preview/${token}/`, `/preview/${token}/`, `preview/${token}/a b/`, `preview/${token}`]) {
    assert.equal(linkUrl(bad, 'https://cms.example/editor/'), null, String(bad));
  }
});

test('the list\'s rows: who and until when, anything else left out', () => {
  assert.equal(rowsOf({ ok: false }), null);
  assert.equal(rowsOf({ ok: true }), null);
  const rows = rowsOf({ ok: true, links: [{ id: 2, until: 10, madeBy: 'admin', madeAt: 1, token: 'never' }, { id: 'x', until: 1, madeBy: 'a' }, null, { id: 3, until: 5, madeBy: '' }] });
  assert.deepEqual(rows, [{ id: 2, until: 10, madeBy: 'admin', madeAt: 1 }, { id: 3, until: 5, madeBy: '', madeAt: null }]);
  const format = () => '12/18 14:00';
  assert.equal(rowWord(rows[0], format), 'admin が作成・12/18 14:00 まで');
  assert.equal(rowWord(rows[1], format), '12/18 14:00 まで');
});

test('a refusal says why', () => {
  assert.equal(makeProblem({ ok: false, reason: 'too-many', max: 10 }, 10), '有効なリンクは 10 件までです。使わないリンクを無効にしてから作成してください。');
  assert.equal(makeProblem({ ok: false, reason: 'network' }, 10), 'リンクを作成できませんでした。通信状態を確認して、もう一度お試しください。');
});
