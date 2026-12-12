// node --test packages/editor/plugin-export-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { BUNDLED_IDS, exportRefusalWords, exportWarnings, partNote, pluginIdFor } from './plugin-export-core.mjs';

test('a plugin\'s id from its name: its Latin letters, else my-parts; never one taken nor WebGenEngine\'s own', () => {
  assert.equal(pluginIdFor('Staff Cards'), 'staff-cards');
  assert.equal(pluginIdFor('スタッフ紹介'), 'my-parts');
  assert.equal(pluginIdFor('スタッフ紹介', new Set(['my-parts'])), 'my-parts-2');
  assert.equal(pluginIdFor('Nav menu'), 'nav-menu-2');
  assert.match(pluginIdFor('a'.repeat(40), new Set(['a'.repeat(32)])), /^a{30}-2$/);
});

test('the ids of WebGenEngine\'s own are those the server keeps (Plugins::BUNDLED)', () => {
  const php = readFileSync(new URL('../server/Plugins.php', import.meta.url), 'utf8');
  const bundled = php.slice(php.indexOf('public const BUNDLED = ['), php.indexOf('];', php.indexOf('public const BUNDLED = [')));
  const ids = [...bundled.matchAll(/^ {8}'([a-z0-9-]+)' => \[/gm)].map((m) => m[1]);
  assert.deepEqual([...BUNDLED_IDS].sort(), ids.sort());
});

test('before taking out a part with a list of a type not taken with it, it is said', () => {
  const info = { parts: [{ name: 'card', label: 'カード', types: ['stall', 'other'] }, { name: 'band', label: '帯', types: [] }], types: [{ id: 'stall', label: '出展' }] };
  assert.deepEqual(exportWarnings(info, ['card'], []), ['共通パーツ「カード」には、データの種類「出展」の一覧があります。一緒にエクスポートしないと、インポートしたサイトに同じデータの種類が無い場合、一覧は空になります。']);
  assert.deepEqual(exportWarnings(info, ['card'], ['stall']), []);
  assert.deepEqual(exportWarnings(info, ['band'], []), []);
});

test('a part with changes not published: said on its line, and before taking it out (the published one goes; the review of #233, information 3)', () => {
  assert.equal(partNote({ published: false }), '（まだ公開していません。公開するとエクスポートできます）');
  assert.equal(partNote({ published: true, changed: true }), '（公開していない変更があります）');
  assert.equal(partNote({ published: true, changed: false }), '');
  assert.equal(partNote({ published: true }), '', 'an older server says nothing of changes');
  const info = { parts: [{ name: 'card', label: 'カード', published: true, changed: true, types: [] }, { name: 'band', label: '帯', published: true, changed: false, types: [] }], types: [] };
  assert.deepEqual(exportWarnings(info, ['card', 'band'], []), ['共通パーツ「カード」には、公開していない変更があります。エクスポートされるのは公開中の内容です。変更も含めるときは、先に共通パーツを公開してからエクスポートしてください。']);
  assert.deepEqual(exportWarnings(info, ['band'], []), [], 'not chosen: not said');
});

test('why an export was not made, by the field it is about', () => {
  assert.equal(exportRefusalWords({ reason: 'invalid', problem: { key: 'name', message: '1 行で 60 文字までにしてください' } }), 'プラグインの名前: 1 行で 60 文字までにしてください。');
  assert.match(exportRefusalWords({ reason: 'invalid', problem: { key: 'parts[0].file', message: 'card.wge が使う media/x.png: ありません' } }), /^エクスポートできません（parts\[0\]\.file）/);
  assert.equal(exportRefusalWords({ reason: 'part', message: '共通パーツ「カード」はまだ公開していません。' }), '共通パーツ「カード」はまだ公開していません。');
  assert.match(exportRefusalWords({ reason: 'too-large' }), /大きすぎる/);
  assert.equal(exportRefusalWords({ reason: 'network' }), null);
});
