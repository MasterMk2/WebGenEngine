import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { adoptedText, adoptLines, adoptWrites, afterWords, changedText, checkLines, copiedText, deletable, deleteWords, describePlugin, disableCheck, importRefusal, offTooText, originText, pagesLine, partsLine, ruleLine, RULES_PRIVACY, rulesLines, rulesOffNote, segmentsText, stylesLine, typesLine } from './plugins-core.mjs';
import { PRIVACY_NOTE } from './rules-core.mjs';

test('a plugin that is off offers to be turned on with its rights', () => {
  const d = describePlugin({ state: 'off', permissions: [{ id: 'data-types', label: '…' }] });
  assert.equal(d.state, '無効');
  assert.deepEqual(d.action, { kind: 'enable', text: '上の権限を許可して有効にする', primary: true });
});

test('one that is on offers to be turned off, not as the main button', () => {
  assert.deepEqual(describePlugin({ state: 'on' }).action, { kind: 'disable', text: '無効にする', primary: false });
});

test('changed rights ask for a new approval, saying what was approved', () => {
  const d = describePlugin({ state: 'changed', approved: [] });
  assert.equal(d.action.kind, 'enable');
  assert.match(d.note, /前に許可した権限: なし/);
  assert.match(describePlugin({ state: 'changed', approved: ['data-types'] }).note, /data-types/);
});

test('a new version with scripts past what a page loads waits, saying why and what to do (plugins.md §8.6.1 の 5)', () => {
  const message = '新しいバージョンでスクリプトが 4 個から 5 個に増え、有効なプラグインのスクリプトが合わせて 11 個になり、1 ページに読み込める 10 個を超えるため、このプラグインは動作していません';
  const d = describePlugin({ state: 'changed', reason: 'scripts-many', approved: ['viewer-script'], problem: { key: 'scripts', message } });
  assert.equal(d.state, '無効（スクリプトの数が上限を超えます）');
  assert.deepEqual(d.action, { kind: 'enable', text: '有効にし直す', primary: true });
  assert.equal(d.note, `${message}。ほかのスクリプトのプラグインを無効にしてから、有効にし直してください。`);
  assert.doesNotMatch(d.note, /権限/);
  // Changed rights read as before.
  assert.equal(describePlugin({ state: 'changed', approved: [] }).state, '無効（必要な権限が変わりました）');
});

test('one that cannot be turned on says why and who can fix it, with no button', () => {
  for (const state of ['broken', 'clash']) {
    const d = describePlugin({ state, problem: { key: 'types', message: '型「event」は、types.json の型と同じ名前です' } });
    assert.equal(d.action, null);
    assert.match(d.note, /^types: 型「event」/);
    assert.match(d.note, /サーバー管理者/);
  }
});

test('where a plugin is from (plugins.md §9): WebGenEngine\'s own, a copy of it, one of its names with other bytes', () => {
  assert.equal(originText({ bundled: true, from: 'wge' }), 'WebGenEngine に同梱');
  assert.match(originText({ bundled: true }), /同梱（サーバー管理者が置いたコピー）/);
  assert.match(originText({ bundled: false }), /内容が異なる/);
  assert.match(originText({ bundled: false, from: 'wge' }), /同梱のものと内容が異なる/);
  assert.equal(originText({}), '');
});

test('where only WebGenEngine\'s own scripts run, another\'s says why, with no button that would be refused', () => {
  for (const state of ['off', 'changed']) {
    const d = describePlugin({ state, sameOrigin: true, approved: [] });
    assert.equal(d.action, null);
    assert.match(d.note, /同じアドレス（オリジン）/);
    assert.match(d.note, /同梱のもの/);
  }
  assert.match(describePlugin({ state: 'off', sameOrigin: true, bundled: false }).note, /同じ名前ですが内容が異なります/);
  // Turned on before (§8.3): it stays on, and can be turned off.
  assert.deepEqual(describePlugin({ state: 'on', sameOrigin: true }).action, { kind: 'disable', text: '無効にする', primary: false });
});

test('a copy of WebGenEngine\'s own with other bytes is held: why, and how it comes back', () => {
  const d = describePlugin({ state: 'held', id: 'nav-menu', bundled: false, sameOrigin: true });
  assert.match(d.state, /停止中/);
  assert.deepEqual(d.action, { kind: 'disable', text: '無効にする', primary: false });
  assert.match(d.note, /WGE_DATA\/plugins\/nav-menu\//);
});

test('the line after a change', () => {
  assert.equal(changedText('出展', 'enable'), '「出展」を有効にしました。');
  assert.match(changedText('出展', 'disable'), /削除されていません/);
});

test('turning one off says the approvals it forgot (offToo, the review of #150): none, nothing', () => {
  assert.equal(offTooText([]), '');
  assert.equal(offTooText(undefined), '');
  assert.equal(offTooText([{ id: 'zz-op', name: '運営者の部品' }, { id: 'b', name: 'B' }]), '名前が重なって止まっていたプラグイン「運営者の部品」「B」も無効にしました（ひとりでに有効にはなりません）。使うときは、一覧でもう一度有効にしてください。');
});

// ------------------------------------------------------------ plugins' parts and those added from a zip (nocode-plugins.md §4.4, §4.5)

test('one added from the screen says so, and is fixed by importing it again, never by the operator', () => {
  assert.equal(originText({ from: 'added' }), '画面からインポート');
  const d = describePlugin({ state: 'broken', from: 'added', problem: { key: 'parts[0].file', message: 'card.wge 2 行 3 列: x' } });
  assert.match(d.note, /^parts\[0\]\.file: card\.wge 2 行 3 列/);
  assert.match(d.note, /インポートし直す/);
  assert.doesNotMatch(d.note, /サーバー管理者/);
  assert.equal(deletable({ from: 'added', state: 'off' }), true);
  assert.equal(deletable({ from: 'added', state: 'on' }), false);
  assert.equal(deletable({ state: 'off' }), false);
  assert.equal(deletable({ from: 'wge', state: 'off' }), false);
});

test('a part of the same name keeps one off: said as a clash of parts', () => {
  const d = describePlugin({ state: 'clash', problem: { key: 'parts', message: '共通パーツ「card」は、サイトの共通パーツと同じ名前です' } });
  assert.match(d.state, /共通パーツの名前が重複/);
  assert.match(d.note, /共通パーツの名前を変更/);
  assert.match(describePlugin({ state: 'clash', problem: { key: 'types', message: 'x' } }).state, /データの種類の名前/);
});

test('its parts in one line, and nothing for one without', () => {
  assert.equal(segmentsText(partsLine({ parts: [{ name: 'a', label: 'カード' }, { name: 'b', label: '帯' }] })), '追加するもの: 共通パーツ 「カード」「帯」');
  assert.deepEqual(partsLine({}), []);
});

test('its stylesheets in one line (plugins.md §12.3), and nothing for one without', () => {
  assert.equal(segmentsText(stylesLine({ styles: ['card.css', 'print.css'] })), '追加するもの: スタイル（CSS） 「card.css」「print.css」');
  assert.deepEqual(stylesLine({}), []);
  assert.deepEqual(stylesLine({ styles: [1] }), []);
  assert.equal(importRefusal({ reason: 'styles', message: 'スタイル（CSS）を含むプラグインは、画面からインポートできません。' }), 'スタイル（CSS）を含むプラグインは、画面からインポートできません。');
});

test('the second review of ⑤b (低-b): what it adds says each name the plugin wrote apart (its parts, its data types)', () => {
  const parts = partsLine({ parts: [{ name: 'a', label: 'カード」「偽' }] });
  assert.deepEqual(parts.filter((s) => s.value).map((s) => s.text), ['カード」「偽']);
  const types = typesLine({ types: [{ id: 'stall', label: '出展' }, { id: 'zz', label: '名簿' }] });
  assert.equal(segmentsText(types), '追加するもの: データの種類 「出展」「名簿」');
  assert.deepEqual(types.filter((s) => s.value).map((s) => s.text), ['出展', '名簿']);
  assert.deepEqual(typesLine({ types: [] }), []);
  // The check's line too.
  const what = checkLines({ plugin: { parts: [{ label: 'スタッフ' }], types: [{ label: '出展」（偽' }], media: 0 }, after: 'off' })[0];
  assert.equal(segmentsText(what), '追加するもの: 共通パーツ「スタッフ」、データの種類「出展」（偽」');
  assert.deepEqual(what.filter((s) => s.value).map((s) => s.text), ['スタッフ', '出展」（偽']);
});

test('before turning off one whose parts pages use: where, and the two ways', () => {
  assert.equal(disableCheck({ state: 'on', name: 'カード', pages: [] }), null);
  assert.equal(disableCheck({ state: 'off', name: 'カード', pages: [{ id: 'a', title: 'A', live: true }] }), null);
  const live = disableCheck({ state: 'on', name: 'カード', pages: [{ id: 'a', title: 'A', live: true }, { id: 'b', title: 'B', live: false }] });
  assert.equal(live.words, '「カード」の共通パーツは、公開中のページ 1 件（「A」）で使われています。');
  assert.match(live.copy, /サイトにコピーしてから無効にする/);
  assert.doesNotMatch(live.copy, /データ一覧/);
  // Its data types are not copied: their lists empty (nocode-plugins.md §4.7).
  const typed = disableCheck({ state: 'on', name: '出展', types: [{ id: 'stall', label: '出展' }], pages: [{ id: 'a', title: 'A', live: true }] });
  assert.match(typed.copy, /データの種類（「出展」）は無効になるため、ページの「データ一覧」は空になります（入力したデータは削除されません）。$/);
  assert.match(live.plain, /そのまま無効にする/);
  const drafts = disableCheck({ state: 'on', name: 'カード', pages: [{ id: 'b', title: 'B', live: false }] });
  assert.match(drafts.words, /下書きのページ 1 件（「B」）/);
  assert.equal(pagesLine([{ id: 'a', title: 'A' }, { id: 'b', title: '' }, { id: 'c', title: 'C' }, { id: 'd', title: 'D' }]), '「A」「b」「C」ほか 1 ページ');
  assert.match(copiedText('カード', ['card']), /共通パーツ 1 個をサイトにコピー/);
});

test('the check of a zip in lines: what it adds, what becomes of it, what stops, what is left out', () => {
  const lines = checkLines({
    plugin: { name: 'カード', parts: [{ label: 'スタッフ' }], types: [{ label: '出展' }], media: 2 },
    update: true, previous: { name: 'カード', version: '1.0.0' }, after: 'changed',
    stops: [{ id: 'a', title: 'A', live: true }], clashes: ['共通パーツ「card」は、サイトの共通パーツと同じ名前です。'], ignored: ['card/x.php'],
  });
  assert.equal(segmentsText(lines[0]), '追加するもの: 共通パーツ「スタッフ」、データの種類「出展」（共通パーツが使う画像 2 個を含みます）');
  assert.match(lines[1], /インストール済みの「カード」（バージョン 1\.0\.0）を置き換えます/);
  assert.match(lines[2], /権限を許可し直す/);
  assert.match(lines[3], /1 ページ（「A」）は、次に公開するとき/);
  assert.match(lines[4], /名前を変更した版をインポートしてください。$/);
  assert.match(lines[5], /card\/x\.php/);
  // The other sites its parts show or link to (the review of 2026-12-11).
  assert.ok(checkLines({ plugin: { external: ['example.org', 'img.example.com'], externalOthers: 0 }, after: 'off' }).includes('ほかのサイトの画像・埋め込み・リンクを含みます: example.org、img.example.com'));
  // Those past 30, and those whose names cannot be shown, are counted.
  assert.ok(checkLines({ plugin: { external: ['img.example.com'], externalOthers: 2 }, after: 'off' }).includes('ほかのサイトの画像・埋め込み・リンクを含みます: img.example.com、ほか 2 件'));
  assert.ok(checkLines({ plugin: { external: [], externalOthers: 1 }, after: 'off' }).includes('ほかのサイトの画像・埋め込み・リンクを含みます: ほか 1 件'));
  // Approved before and left off now by a name taken: said so.
  assert.match(afterWords('clash'), /インポートしても動作しません/);
  // One left off by a name this frees is turned off, not on (the review of 2026-12-11).
  assert.ok(checkLines({ plugin: {}, after: 'on', offToo: [{ id: 'pb', name: 'B の部品' }] }).includes('名前が重なって止まっていたプラグイン「B の部品」は、無効になります。使うときは、一覧でもう一度有効にしてください。'));
  assert.deepEqual(checkLines({ plugin: { parts: [] }, after: 'off' }), [afterWords('off')]);
  assert.match(afterWords('on'), /有効のまま/);
});

test('v1\'s A5: what importing a zip into the site does, a line each, the zip\'s names apart', () => {
  const res = {
    exported: true,
    parts: [{ name: 'card', label: 'カード', state: 'change' }, { name: 'badge', label: '名札', state: 'new' }, { name: 'old', label: '古い」は消えます（', state: 'conflict' }],
    types: [{ id: 'stall', label: '出展', state: 'same' }, { id: 'owned', label: '持ち物', state: 'refused', why: 'plugin', plugin: { id: 'owner', name: '持ち主' } }],
    rules: [{ id: 'tell', label: '通知', state: 'new' }, { id: 'keep', label: '控え', state: 'conflict' }],
    refs: [{ type: 'visit', typeLabel: '来場', field: 'guest', to: 'guest' }],
  };
  const lines = adoptLines(res).map(segmentsText);
  assert.deepEqual(lines, [
    '共通パーツ「カード」の下書きを、zip の内容に置き換えます（公開はしません。公開中のページは、公開するまで変わりません）。',
    '共通パーツ「名札」を下書きとして作成します（公開するまで、ページには置けません）。',
    '共通パーツ「古い」は消えます（」：エクスポートしたあとにサイトで変更されているため、上書きしません。',
    'データの種類「出展」：エクスポートしたときから変わっていないため、何もしません。',
    'データの種類「持ち物」：有効なプラグイン「持ち主」が同じ名前を使っているため、インポートできません。',
    'ルール「通知」を無効のまま追加します。動かすときは、「フォームのルール」の画面で有効にしてください。',
    'ルール「控え」：サイトに同じ id のルールがあるため、上書きしません。',
    'データの種類「来場」の項目「guest」の参照先を、インポートするデータの種類（このサイトのもの）にします。',
  ]);
  // What the zip wrote is a value of its own.
  assert.deepEqual(adoptLines(res)[2].filter((s) => s.value).map((s) => s.text), ['古い」は消えます（']);
  assert.equal(segmentsText(adoptLines({ exported: false, parts: [{ label: 'x', state: 'conflict' }] })[0]), '共通パーツ「x」：サイトに同じ名前のものがあり、エクスポートしたときの記録が無いため、上書きしません。');
  assert.deepEqual(adoptLines({ parts: [], types: [] }), ['インポートするものはありません。']);
  assert.equal(adoptWrites(res), true);
  assert.equal(adoptWrites({ parts: [{ state: 'already' }], types: [{ state: 'same' }] }), false);
  assert.equal(adoptedText({ taken: { types: { ok: true }, parts: { card: { ok: true } } } }), 'サイトにインポートしました。共通パーツは下書きです。「ページ一覧」の「共通パーツ」から確認して公開してください。');
  assert.equal(adoptedText({ taken: { types: { ok: false, status: 409 }, parts: {} } }), 'サイトにインポートしました。次のものはインポートしませんでした：データの種類（ほかの画面で変更されたため）。もう一度選択してやり直してください。');
});

test('a plugin\'s rules, each in a line as declared: the form, the conditions, what is sent and what is copied (nocode-plugins.md §5.9)', () => {
  const tell = { id: 'tell', label: '申し込みの通知', on: { form: 'apply' }, do: [{ action: 'notify', subject: '申し込みがありました', fields: ['name'] }] };
  const keep = { id: 'keep', label: '申し込みをデータに', enabled: false, on: { form: 'apply' }, if: { any: [{ field: 'kind', is: 'equals', value: '模擬店' }, { field: 'agree', is: 'filled' }] }, do: [{ action: 'entry', type: 'stall', typeLabel: '出展', typeFrom: 'site', map: { name: 'name', about: 'message' } }, { action: 'notify', subject: 'x', fields: [] }] };
  assert.equal(segmentsText(ruleLine(tell)), '有効 ルール「申し込みの通知」：フォーム「apply」が送信されたとき、メールで通知（件名「申し込みがありました」、含める欄: name）');
  assert.equal(segmentsText(ruleLine(keep)), '無効（プラグインで設定） ルール「申し込みをデータに」：フォーム「apply」が送信されたとき（条件: 欄「kind」が「模擬店」と等しい、または 欄「agree」が空でない）、データ「出展」（サイトのデータの種類）の下書きを作成（コピー: 欄 name → 項目 name、欄 message → 項目 about）、メールで通知（件名「x」、内容を含めない）');
  assert.deepEqual(rulesLines({ rules: [tell] }), [ruleLine(tell)]);
  assert.deepEqual(rulesLines({ parts: [] }), []);
  // The check: each rule, what copying into data means (only with a draft), and what the site makes of them.
  const lines = checkLines({ plugin: { rules: [tell, keep] }, after: 'off', ruleNotes: ['ルール「申し込みをデータに」：x。'] });
  assert.deepEqual(lines.slice(0, 4), [ruleLine(tell), ruleLine(keep), RULES_PRIVACY, 'ルール「申し込みをデータに」：x。']);
  assert.ok(!checkLines({ plugin: { rules: [tell] }, after: 'off' }).includes(RULES_PRIVACY));
  // An update kept on with the same rights says its rules run as they are now, not approved again.
  const again = '権限が同じため、ルールも承認し直さずに、インポートした時点から上の新しい内容で実行されます。';
  assert.ok(checkLines({ plugin: { rules: [tell] }, update: true, after: 'on' }).includes(again));
  assert.ok(!checkLines({ plugin: { rules: [tell] }, update: true, after: 'changed' }).includes(again) && !checkLines({ plugin: { parts: [] }, update: true, after: 'on' }).includes(again));
});

test('the list of plugins says a rule an admin turned off on the rules\' screen, and where to turn it back on (A18\'s finding)', () => {
  const tell = { id: 'tell', label: '申し込みの通知', on: { form: 'apply' }, do: [{ action: 'notify', subject: 'x' }], off: true };
  const keep = { id: 'keep', label: '控え', on: { form: 'apply' }, do: [{ action: 'notify', subject: 'y' }] };
  // In the list: said as the rules' screen says the plugin's own (「無効（プラグインで設定）」).
  assert.deepEqual(ruleLine(tell, { listed: true })[0], { text: '無効（フォームのルールの画面で設定）', state: 'off' });
  assert.deepEqual(rulesLines({ rules: [tell, keep] }, { listed: true }).map((l) => l[0].text), ['無効（フォームのルールの画面で設定）', '有効']);
  // In the check of an update, as before: 無効 (it comes in off).
  assert.deepEqual(ruleLine(tell)[0], { text: '無効', state: 'off' });
  // Where to turn it back on, only when one is off.
  assert.equal(rulesOffNote({ rules: [tell, keep] }), '無効にしたルールは、「フォームのルール」の画面で有効に戻せます。');
  assert.equal(rulesOffNote({ rules: [keep] }), null);
  assert.equal(rulesOffNote({}), null);
});

test('the review of #216 (中-1): an update of a plugin with rules turned off says what becomes of them, each name apart', () => {
  const tell2 = { id: 'tell-2', label: '申し込みの通知', on: { form: 'apply' }, do: [{ action: 'notify', subject: 'x' }], off: true };
  // A rule that comes in off (an admin's, kept or new): its line says so.
  assert.deepEqual(ruleLine(tell2)[0], { text: '無効', state: 'off' });
  const lines = checkLines({ plugin: { rules: [tell2] }, update: true, after: 'on', ruleOffs: {
    kept: [{ id: 'keep', label: '申し込みをデータに' }], gone: [{ id: 'tell', label: '申し込みの通知' }], new: [{ id: 'tell-2', label: '申し込みの通知」は有効です（' }],
  } });
  const said = lines.filter((l) => Array.isArray(l) && l !== lines[0]);
  assert.deepEqual(said.map(segmentsText), [
    'ルール「申し込みをデータに」は、無効にしてあるため、更新しても無効のままです。',
    '無効にしてあるルール「申し込みの通知」は、この版に無いため無くなります。',
    '新しいルール「申し込みの通知」は有効です（」は、このプラグインに無効にしたルールがあるため、無効のまま入ります。使うときは、「フォームのルール」の画面で有効にしてください。',
  ]);
  // What the plugin wrote (a label) is a value of its own.
  assert.deepEqual(said[2].filter((s) => s.value).map((s) => s.text), ['申し込みの通知」は有効です（']);
  // One the plugin had off in the version before, on in this one (the second review of #216, 低-1): said as such.
  const woken = checkLines({ plugin: { rules: [] }, update: true, after: 'on', ruleOffs: { kept: [], gone: [], new: [{ id: 'later', label: 'あとで使う通知', wasOff: true }] } });
  assert.deepEqual(woken.filter(Array.isArray).map(segmentsText), ['プラグインが無効にしていたルール「あとで使う通知」は、この版で有効になりますが、このプラグインに無効にしたルールがあるため、無効のまま入ります。使うときは、「フォームのルール」の画面で有効にしてください。']);
  // None said: nothing.
  assert.equal(checkLines({ plugin: { rules: [] }, update: true, after: 'on' }).filter(Array.isArray).length, 0);
  // Kept on with the same rights: the line on running never says that rules said off run.
  const again = '権限が同じため、ルールも承認し直さずに、インポートした時点から上の新しい内容で実行されます';
  const tell = { id: 'tell', label: 'x', on: { form: 'apply' }, do: [] };
  assert.ok(!lines.some((l) => typeof l === 'string' && l.startsWith(again)), 'all off: nothing said of running');
  assert.ok(checkLines({ plugin: { rules: [tell, tell2] }, update: true, after: 'on' }).includes(`${again}（「無効」のルールは実行されません）。`));
  assert.ok(checkLines({ plugin: { rules: [tell, { ...tell, id: 'idle', enabled: false }] }, update: true, after: 'on' }).includes(`${again}（「無効」のルールは実行されません）。`));
  assert.ok(checkLines({ plugin: { rules: [tell] }, update: true, after: 'on' }).includes(`${again}。`));
});

test('the review of ⑤b (低-1・低-2): what a plugin wrote is shown apart from WGE\'s words, the state before it; all fields, and whose type', () => {
  // A label that closes the 「」 and says it is off: a value of its own, after the state WGE says.
  const spoof = { id: 'tell', label: '集計の通知」（プラグインで無効にされています', on: { form: 'apply' }, if: { all: [{ field: 'kind', is: 'equals', value: '模擬店」と等しい' }] }, do: [{ action: 'notify', subject: '集計」、内容を含めない' }, { action: 'entry', type: 'zz', typeLabel: '名簿', typeFrom: { plugin: '名簿のプラグイン' }, map: { note: 'contact' } }] };
  const segs = ruleLine(spoof);
  assert.deepEqual(segs[0], { text: '有効', state: 'on' });
  const values = segs.filter((s) => s.value).map((s) => s.text);
  assert.deepEqual(values, ['集計の通知」（プラグインで無効にされています', 'apply', 'kind', '模擬店」と等しい', '集計」、内容を含めない', '名簿', '名簿のプラグイン', 'contact', 'note']);
  // A notice that names no fields sends all of them (when the settings put them in): said so.
  assert.match(segmentsText(segs), /メールで通知（件名「集計」、内容を含めない」、含める欄: すべての欄）/);
  assert.match(segmentsText(segs), /データ「名簿」（プラグイン「名簿のプラグイン」のデータの種類）の下書きを作成（コピー: 欄 contact → 項目 note）/);
  assert.match(segmentsText(ruleLine({ ...spoof, do: [{ action: 'entry', type: 'zz', typeLabel: '名簿', typeFrom: 'self', map: { note: 'contact' } }] })), /（このプラグインのデータの種類）/);
  assert.match(segmentsText(ruleLine({ ...spoof, do: [{ action: 'entry', type: 'gone', map: { note: 'contact' } }] })), /データ「gone」（このサイトに無いデータの種類）/);
  // The check says the same of copying as the rules screen (an address typed in a line of words is copied; 低-4).
  assert.ok(RULES_PRIVACY.includes('ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます。') && PRIVACY_NOTE.includes('ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます。'));
  assert.ok(RULES_PRIVACY.includes('下書きをゴミ箱に移しても、お問い合わせを削除しても、データベースと変更履歴・バックアップには残ります。'));
});

test('the review of ⑤b (中-1): before turning off or deleting one whose types hold drafts the rules made, how many stay', () => {
  const d = disableCheck({ state: 'on', name: '名簿', types: [{ id: 'zz', label: '名簿' }], pages: [], ruleDrafts: 3 });
  assert.equal(d.copy, null);
  assert.equal(d.drafts, 'このプラグインのデータの種類に、ルールが作成した未確認の下書きが 3 件あります。無効にすると表示されなくなり、ルールの下書きの上限にも数えなくなります（データベースには残り、もう一度有効にすると表示されます）。');
  assert.equal(disableCheck({ state: 'on', name: '名簿', pages: [], ruleDrafts: 0 }), null);
  const both = disableCheck({ state: 'on', name: 'カード', pages: [{ id: 'a', title: 'A', live: true }], ruleDrafts: 2 });
  assert.match(both.copy, /サイトにコピーしてから無効にする/);
  assert.match(both.drafts, /未確認の下書きが 2 件/);
  assert.equal(deleteWords({ name: '名簿', ruleDrafts: 3 }), 'プラグイン「名簿」を削除しますか？\nインポートしたファイルはサーバーから削除され、元に戻せません（もう一度使うときは、zip ファイルをインポートし直します）。\nこのプラグインのデータの種類にある、ルールが作成した未確認の下書き 3 件は、データベースに残ります（同じプラグインをインポートして有効にすると、また表示されます）。');
  assert.equal(deleteWords({ name: '名簿' }), 'プラグイン「名簿」を削除しますか？\nインポートしたファイルはサーバーから削除され、元に戻せません（もう一度使うときは、zip ファイルをインポートし直します）。');
});

test('why a zip was refused: the server\'s words for scripts and ids, the place for a plugin that does not read', () => {
  assert.equal(importRefusal({ reason: 'scripts', message: 'スクリプトを含むプラグインは、画面からインポートできません。' }), 'スクリプトを含むプラグインは、画面からインポートできません。');
  assert.match(importRefusal({ reason: 'invalid', problem: { key: 'parts[0].file', message: 'card.wge 2 行 3 列: x' } }), /plugin\.json の parts\[0\]\.file）: card\.wge 2 行 3 列: x。$/);
  assert.equal(importRefusal({ reason: 'zip', zip: 'not-zip' }), null);
  // The limits and a version that would take a name (the review of 2026-12-11): as the server says them.
  for (const reason of ['too-many', 'too-large', 'clash']) assert.equal(importRefusal({ reason, message: 'x。' }), 'x。');
  assert.equal(importRefusal({ reason: 'too-large', limit: 1 }), null);
});

test('the hosts the check says are those a browser goes to: the fixture\'s "browser" is how the URL standard reads each (Plugins::hostOf says "said", test.php)', () => {
  const { base, cases } = JSON.parse(readFileSync(new URL('../server/fixtures/external-hosts.json', import.meta.url), 'utf8'));
  const own = new URL(base).hostname;
  for (const c of cases) {
    let host = null;
    try {
      const h = new URL(c.url, base).hostname;
      host = h === own || h === '' ? null : h;
    } catch {
      host = null;
    }
    assert.equal(host, c.browser, JSON.stringify(c.url));
    // Where a browser goes to another site, the check says something.
    if (c.browser !== null) assert.notEqual(c.said, null, JSON.stringify(c.url));
  }
});
