// What the list of plugins shows for each one (docs/design/plugins.md §4): its state in words, the
// button that changes it, and a note under it. Kept apart from the page so that it is tested. And the
// words of a plugin added from a zip on this list (nocode-plugins.md §4.4), the check before one
// whose parts pages use is turned off (§4.5), and a plugin's rules (§5.9). Taking one out is
// plugin-export-core.mjs.

const STATES = {
  on: '有効',
  off: '無効',
  changed: '無効（必要な権限が変わりました）',
  clash: '無効（データの種類の名前が重複しています）',
  broken: '読み込めません',
  held: '停止中（同梱のものと内容が異なります）',
};

// Where the site shares the editor's address, only WebGenEngine's own scripts run (standalone.md §8.3).
const SAME_ORIGIN = '編集画面と公開サイトが同じアドレス（オリジン）にあるため、有効にできません。この構成で有効にできるのは、サイトを見る人のブラウザで動くスクリプトのうち、WebGenEngine に同梱のもの（内容が同一のもの）だけです。公開サイトを別のサブドメインに分けるか、サーバー管理者に相談してください。';

/**
 * Where a plugin comes from, after its id and version (plugins.md §9): WebGenEngine's own (its bytes
 * are the ones WGE ships), and whether the operator put the copy that is used; one an admin added
 * from this screen (nocode-plugins.md §4.4). Nothing for another plugin the operator put, as before.
 *
 * @param {{bundled?: boolean, from?: string}} plugin
 */
export function originText(plugin) {
  if (plugin.from === 'added') return '画面からインポート';
  if (plugin.bundled === true) return plugin.from === 'wge' ? 'WebGenEngine に同梱' : 'WebGenEngine に同梱（サーバー管理者が置いたコピー）';
  if (plugin.bundled === false) return plugin.from === 'wge' ? 'WebGenEngine のフォルダにあるが、同梱のものと内容が異なる' : '同梱のものと同じ名前の、サーバー管理者が置いたもの（内容が異なる）';
  return '';
}

/**
 * @param {{state: string, problem?: {key: string, message: string}, approved?: string[], permissions?: {id: string, label: string}[], id?: string, bundled?: boolean, sameOrigin?: boolean, from?: string}} plugin
 * @returns {{state: string, action: null | {kind: 'enable' | 'disable', text: string, primary: boolean}, note: string}}
 */
export function describePlugin(plugin) {
  // A new version whose scripts would be past what a page loads waits as one with new rights does (plugins.md §8.6.1 の 5).
  const scriptsMany = plugin.state === 'changed' && plugin.reason === 'scripts-many';
  const state = plugin.state === 'clash' && plugin.problem?.key === 'parts' ? '無効（共通パーツの名前が重複しています）' : scriptsMany ? '無効（スクリプトの数が上限を超えます）' : (STATES[plugin.state] ?? plugin.state);
  const problem = plugin.problem ? `${plugin.problem.key}: ${plugin.problem.message}` : '';
  // One added from this screen is fixed by whoever made it, and added again (or deleted) here.
  const fixer = plugin.from === 'added' ? 'プラグインを修正してインポートし直すか、削除してください。' : null;
  // Not WebGenEngine's own bytes, where only those may run: why, and no button that would be refused.
  if (plugin.sameOrigin === true && (plugin.state === 'off' || plugin.state === 'changed')) {
    return { state, action: null, note: plugin.bundled === false ? `${SAME_ORIGIN}このプラグインは、同梱のものと同じ名前ですが内容が異なります。` : SAME_ORIGIN };
  }
  switch (plugin.state) {
    case 'on':
      return { state, action: { kind: 'disable', text: '無効にする', primary: false }, note: '' };
    case 'off':
      return { state, action: { kind: 'enable', text: '上の権限を許可して有効にする', primary: true }, note: '' };
    case 'changed': {
      if (scriptsMany) {
        return { state, action: { kind: 'enable', text: '有効にし直す', primary: true }, note: `${plugin.problem?.message ?? ''}。ほかのスクリプトのプラグインを無効にしてから、有効にし直してください。` };
      }
      const was = (plugin.approved ?? []).join('・') || 'なし';
      return { state, action: { kind: 'enable', text: '上の権限を許可し直して有効にする', primary: true }, note: `前に許可した権限: ${was}。新しいバージョンが別の権限を必要としているため、許可し直すまで動作しません。` };
    }
    case 'held':
      return {
        state,
        action: { kind: 'disable', text: '無効にする', primary: false },
        note: `内容が WebGenEngine に同梱のものと異なるため、公開サイトでは動作していません（ページはこのプラグインなしで表示されます）。サーバー管理者がサーバーの WGE_DATA/plugins/${plugin.id ?? ''}/ にあるコピーを削除すると、同梱のものが使われます。`,
      };
    case 'clash':
      return { state, action: null, note: `${problem}。${fixer ?? (plugin.problem?.key === 'parts' ? 'サイトの共通パーツか、プラグインの共通パーツの名前を変更してください。' : 'サーバー管理者に、プラグインか types.json のデータの種類の名前を変更するよう依頼してください。')}` };
    case 'broken':
      return { state, action: null, note: `${problem}。${fixer ?? 'サーバー管理者に、プラグインのフォルダの修正を依頼してください。'}` };
    default:
      return { state, action: null, note: problem };
  }
}

/** The line after a change, and whether it can be undone from there. */
export function changedText(name, kind) {
  return kind === 'enable' ? `「${name}」を有効にしました。` : `「${name}」を無効にしました。入力したデータは削除されていません。もう一度有効にすると元どおり表示されます。`;
}

/**
 * After turning one off: the plugins left off by a name it had whose approvals it forgot (offToo, the
 * review of #150), so they do not come on by themselves; "" when there are none.
 */
export function offTooText(offToo) {
  if (!Array.isArray(offToo) || offToo.length === 0) return '';
  return `名前が重なって止まっていたプラグイン${offToo.map((o) => `「${o.name}」`).join('')}も無効にしました（ひとりでに有効にはなりません）。使うときは、一覧でもう一度有効にしてください。`;
}

/** Whether a plugin may be deleted here: one added from this screen that is not on (nocode-plugins.md §4.4). */
export const deletable = (plugin) => plugin?.from === 'added' && plugin.state !== 'on';

// "追加するもの: <kind> 「a」「b」" in segments (as ruleLine's): each name the plugin wrote apart, to be shown
// isolated (the second review of ⑤b, 低-b); none without any.
const addsLine = (kind, labels) => (labels.length === 0 ? [] : [{ text: `追加するもの: ${kind} ` }, ...labels.flatMap((l) => [{ text: '「' }, { text: String(l ?? ''), value: true }, { text: '」' }])]);

/** What a plugin adds besides types and scripts: its parts, as one line in segments (none without them). */
export function partsLine(plugin) {
  return addsLine('共通パーツ', (Array.isArray(plugin?.parts) ? plugin.parts : []).map((p) => p.label));
}

/** Its data types, as one line in segments (none without them). */
export function typesLine(plugin) {
  return addsLine('データの種類', (Array.isArray(plugin?.types) ? plugin.types : []).map((t) => t.label));
}

/** Its stylesheets (plugins.md §12.3), by their files' names, as one line in segments (none without them). */
export function stylesLine(plugin) {
  return addsLine('スタイル（CSS）', (Array.isArray(plugin?.styles) ? plugin.styles : []).filter((f) => typeof f === 'string'));
}

// ------------------------------------------------------------ a plugin's rules (nocode-plugins.md §5.9)

// A condition in words, by the field's name (the plugin's list knows no form's labels). As rules-core.mjs
// says them, kept here so that this page needs no other file.
const OPS = { equals: 'と等しい', contains: 'を含む', filled: 'が空でない', empty: 'が空' };

/**
 * What one of a plugin's rules does, as it is declared (the admin reads it before allowing its rights),
 * in segments (the review of ⑤b, 低-1): WGE's words ({text}), what the plugin wrote ({text, value: true}:
 * its label, form, fields, subject, a condition's value, a data type's name — the page shows each apart,
 * isolated in <bdi>, so that it can never pass for WGE's words), and first the rule's state as WGE says
 * it ({text, state}). The form it is on, its conditions, and each action: the subject and the fields put in
 * (all of them when it names none), the data type and whose it is, and which field goes in which item.
 *
 * `listed`: the line of the list of plugins, where `off` is a rule an admin turned off on the rules' screen
 * (said as that screen says the plugin's own: 「無効（プラグインで設定）」). Elsewhere (the check of an
 * update) `off` is one that comes in off, said 「無効」.
 *
 * @param {{label: string, enabled?: boolean, off?: boolean, on: {form: string}, if?: {all?: object[], any?: object[]}, do: object[]}} rule
 * @param {{listed?: boolean}} [options]
 * @returns {{text: string, value?: boolean, state?: 'on'|'off'}[]}
 */
export function ruleLine(rule, { listed = false } = {}) {
  const w = (text) => ({ text });
  const v = (text) => ({ text: String(text ?? ''), value: true });
  const off = rule.enabled === false;
  // In the check of an update, one an admin turned off, or that comes in off (`off`, the review of #216);
  // in the list, one an admin turned off (A18's finding).
  const state = off ? '無効（プラグインで設定）' : rule.off === true ? (listed ? ADMIN_OFF : '無効') : '有効';
  const out = [{ text: state, state: state === '有効' ? 'on' : 'off' }, w(' ルール「'), v(rule.label), w('」：フォーム「'), v(rule.on?.form), w('」が送信されたとき')];
  const rows = rule.if?.all ?? rule.if?.any ?? [];
  rows.forEach((c, i) => {
    out.push(w(i === 0 ? '（条件: ' : (rule.if?.all ? '、かつ ' : '、または ')), w('欄「'), v(c.field));
    out.push(...(c.is === 'equals' || c.is === 'contains' ? [w('」が「'), v(c.value), w(`」${OPS[c.is]}`)] : [w(`」${OPS[c.is] ?? ''}`)]));
    if (i === rows.length - 1) out.push(w('）'));
  });
  for (const a of rule.do ?? []) {
    out.push(w('、'));
    if (a.action === 'notify') {
      out.push(w('メールで通知（件名「'), v(a.subject));
      if (!Array.isArray(a.fields)) out.push(w('」、含める欄: すべての欄）'));
      else if (a.fields.length === 0) out.push(w('」、内容を含めない）'));
      else out.push(w('」、含める欄: '), ...a.fields.flatMap((f, i) => [...(i > 0 ? [w('・')] : []), v(f)]), w('）'));
      continue;
    }
    out.push(w('データ「'), v(a.typeLabel ?? a.type));
    if (a.typeFrom === 'site') out.push(w('」（サイトのデータの種類）'));
    else if (a.typeFrom === 'self') out.push(w('」（このプラグインのデータの種類）'));
    else if (a.typeFrom?.plugin) out.push(w('」（プラグイン「'), v(a.typeFrom.plugin), w('」のデータの種類）'));
    else out.push(w('」（このサイトに無いデータの種類）'));
    out.push(w('の下書きを作成（コピー: '), ...Object.entries(a.map ?? {}).flatMap(([item, field], i) => [...(i > 0 ? [w('、')] : []), w('欄 '), v(field), w(' → 項目 '), v(item)]), w('）'));
  }
  return out;
}

/** Segments as plain words (the tests, and what a screen reader of the whole line reads). */
export const segmentsText = (segments) => (Array.isArray(segments) ? segments.map((s) => s.text).join('') : String(segments ?? ''));

/** A plugin's rules, a line each (none without rules); `options` as ruleLine's. */
export function rulesLines(plugin, options = {}) {
  return (Array.isArray(plugin?.rules) ? plugin.rules : []).map((rule) => ruleLine(rule, options));
}

/** A rule an admin turned off on the rules' screen, as the list of plugins says it (A18's finding). */
export const ADMIN_OFF = '無効（フォームのルールの画面で設定）';

/** Where to turn back on what an admin turned off, under a plugin's rules in the list; null when none is. */
export function rulesOffNote(plugin) {
  return (Array.isArray(plugin?.rules) ? plugin.rules : []).some((r) => r?.off === true) ? '無効にしたルールは、「フォームのルール」の画面で有効に戻せます。' : null;
}

/**
 * What an update does to the rules an admin turned off (the check's `ruleOffs`, A9; the review of #216,
 * 中-1), a line each, the rule's label apart: those that stay off, those this version has not, and the new
 * ones (and those the plugin had off, now on), which come in off where any of its rules is turned off.
 */
export function ruleOffsLines(ruleOffs) {
  const list = (key) => (Array.isArray(ruleOffs?.[key]) ? ruleOffs[key] : []);
  const named = (before, r, after) => [{ text: before }, { text: String(r?.label ?? ''), value: true }, { text: after }];
  return [
    ...list('kept').map((r) => named('ルール「', r, '」は、無効にしてあるため、更新しても無効のままです。')),
    ...list('gone').map((r) => named('無効にしてあるルール「', r, '」は、この版に無いため無くなります。')),
    // A rule the plugin had off in the version before, on in this one (wasOff; the second review of #216, 低-1).
    ...list('new').map((r) => (r?.wasOff === true
      ? named('プラグインが無効にしていたルール「', r, '」は、この版で有効になりますが、このプラグインに無効にしたルールがあるため、無効のまま入ります。使うときは、「フォームのルール」の画面で有効にしてください。')
      : named('新しいルール「', r, '」は、このプラグインに無効にしたルールがあるため、無効のまま入ります。使うときは、「フォームのルール」の画面で有効にしてください。'))),
  ];
}

/**
 * Who sees what a plugin's rules copy into data, and where it stays: the facts the rules screen says
 * (rules-core.mjs's PRIVACY_NOTE; the review of ⑤b, 低-4), without what only the site's own rule's
 * author can do (choose the fields).
 */
export const RULES_PRIVACY = 'ルールがデータの下書きにコピーした内容は、データを編集できるすべての人（書き手を含む）に表示され、変更履歴に残り、バックアップとサイトのエクスポートにも含まれます。下書きをゴミ箱に移しても、お問い合わせを削除しても、データベースと変更履歴・バックアップには残ります。メールアドレスと電話番号の入力形式の欄はコピーしませんが、ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます。';

/** What stays of the drafts the rules made in a plugin's types, said before it is turned off (中-1). */
const draftsWords = (n) => `このプラグインのデータの種類に、ルールが作成した未確認の下書きが ${n} 件あります。無効にすると表示されなくなり、ルールの下書きの上限にも数えなくなります（データベースには残り、もう一度有効にすると表示されます）。`;

/** The question before deleting one added from the screen, with what stays of its types' drafts. */
export function deleteWords(plugin) {
  const n = Number.isInteger(plugin?.ruleDrafts) ? plugin.ruleDrafts : 0;
  return `プラグイン「${plugin?.name ?? ''}」を削除しますか？\nインポートしたファイルはサーバーから削除され、元に戻せません（もう一度使うときは、zip ファイルをインポートし直します）。${n > 0 ? `\nこのプラグインのデータの種類にある、ルールが作成した未確認の下書き ${n} 件は、データベースに残ります（同じプラグインをインポートして有効にすると、また表示されます）。` : ''}`;
}

/** Pages as one line: 「A」「B」ほか 2 ページ (the first $max by their titles). */
export function pagesLine(pages, max = 3) {
  const titles = (Array.isArray(pages) ? pages : []).map((p) => `「${p.title || p.id}」`);
  return titles.length > max ? `${titles.slice(0, max).join('')}ほか ${titles.length - max} ページ` : titles.join('');
}

/**
 * The check before turning off a plugin whose parts pages use (nocode-plugins.md §4.5, §8 の 6 A), or
 * whose types hold drafts the rules made not looked at yet (§5.9; the review of ⑤b, 中-1): what it does
 * to them, said in words, or null when there is neither (turned off at once, as before). "copy" (the way
 * that keeps the pages) only when pages use its parts; "drafts" only when there are such drafts.
 */
export function disableCheck(plugin) {
  const pages = Array.isArray(plugin?.pages) ? plugin.pages : [];
  const drafts = Number.isInteger(plugin?.ruleDrafts) ? plugin.ruleDrafts : 0;
  if (plugin?.state !== 'on' || (pages.length === 0 && drafts === 0)) return null;
  if (pages.length === 0) return { pages, words: '', copy: null, plain: '', drafts: draftsWords(drafts) };
  const live = pages.filter((p) => p.live);
  const where = live.length > 0 ? `公開中のページ ${live.length} 件（${pagesLine(live)}）` : `下書きのページ ${pages.length} 件（${pagesLine(pages)}）`;
  // Its data types go with it either way (only the parts are copied): their lists on the pages empty.
  const types = Array.isArray(plugin.types) ? plugin.types : [];
  const typesWords = types.length === 0 ? '' : `ただし、このプラグインのデータの種類（${types.map((t) => `「${t.label}」`).join('')}）は無効になるため、ページの「データ一覧」は空になります（入力したデータは削除されません）。`;
  return {
    pages,
    words: `「${plugin.name}」の共通パーツは、${where}で使われています。`,
    copy: `「サイトにコピーしてから無効にする」と、同じ名前の作成した共通パーツとしてサイトに残り、ページは今のまま表示されます（おすすめ）。${typesWords}`,
    plain: '「そのまま無効にする」と、公開中のページは今のファイルのまま残りますが、次にそのページを公開するときに「共通パーツがありません」と断られます。',
    drafts: drafts > 0 ? draftsWords(drafts) : '',
  };
}

/** The line after turning one off with its parts copied to the site. */
export function copiedText(name, copied) {
  const parts = Array.isArray(copied) ? copied.length : 0;
  return `「${name}」の共通パーツ ${parts} 個をサイトにコピーしてから、無効にしました。コピーした共通パーツは、ページ一覧の「作成した共通パーツ」で編集できます。`;
}

// ------------------------------------------------------------ adding one from a zip (§4.4)

/** What the check says of what adding it does: off until turned on, kept on, or waiting for new rights. */
export function afterWords(after) {
  return {
    off: 'インポートしたあと、一覧の「上の権限を許可して有効にする」を押すまで動作しません。',
    on: '有効のまま新しいバージョンに更新します。共通パーツを使っているページは、すぐに新しい内容で更新されます。',
    changed: '必要な権限が変わるため、インポートすると無効になり、権限を許可し直すまで動作しません。',
    // Approved before but left off now, a name taken (the lines below say which): it stays so.
    clash: '名前がほかのものと重なるため、インポートしても動作しません（理由は下に表示します）。',
  }[after] ?? '';
}

/** The check's result as lines: the plugin, what it adds, what becomes of the one before, what stops. */
export function checkLines(res) {
  const p = res?.plugin ?? {};
  const lines = [];
  // What it adds, each name it wrote apart (segments, shown isolated; the second review of ⑤b, 低-b).
  const what = [
    ...(p.parts ?? []).map((x) => ['共通パーツ「', x.label]),
    ...(p.types ?? []).map((x) => ['データの種類「', x.label]),
  ];
  if (what.length > 0) {
    lines.push([{ text: '追加するもの: ' }, ...what.flatMap(([kind, label], i) => [{ text: `${i > 0 ? '、' : ''}${kind}` }, { text: String(label ?? ''), value: true }, { text: '」' }]),
      ...(p.media > 0 ? [{ text: `（共通パーツが使う画像 ${p.media} 個を含みます）` }] : [])]);
  }
  // Its rules (§5.9): each as declared, what copying into data means, and what this site makes of them.
  lines.push(...rulesLines(p));
  if ((p.rules ?? []).some((r) => (r.do ?? []).some((a) => a.action === 'entry'))) lines.push(RULES_PRIVACY);
  lines.push(...(Array.isArray(res?.ruleNotes) ? res.ruleNotes : []));
  lines.push(...ruleOffsLines(res?.ruleOffs));
  if (res?.update) lines.push(`インストール済みの「${res.previous?.name ?? p.name}」${res.previous?.version ? `（バージョン ${res.previous.version}）` : ''}を置き換えます。`);
  lines.push(afterWords(res?.after));
  // Kept on with the same rights, a new version's rules run as they are now, not approved again (§5.9);
  // those said off above do not (the plugin's, and those an admin turned off or that come in off; the
  // review of #216), and where none would run, nothing is said of running.
  const all = p.rules ?? [];
  const running = all.filter((r) => r.enabled !== false && r.off !== true);
  if (res?.update && res.after === 'on' && running.length > 0) {
    lines.push(`権限が同じため、ルールも承認し直さずに、インポートした時点から上の新しい内容で実行されます${running.length < all.length ? '（「無効」のルールは実行されません）' : ''}。`);
  }
  if (Array.isArray(res?.stops) && res.stops.length > 0) lines.push(`共通パーツを使っている ${res.stops.length} ページ（${pagesLine(res.stops)}）は、次に公開するときに「共通パーツがありません」と断られます。`);
  // The server says which one stops (this one: the one on first keeps the name); the way out is a version renamed.
  for (const clash of res?.clashes ?? []) lines.push(`${clash}名前を変更した版をインポートしてください。`);
  // Those left off by a name this one frees are not turned on by it (the review of 2026-12-11): they are turned off.
  for (const o of res?.offToo ?? []) lines.push(`名前が重なって止まっていたプラグイン「${o.name}」は、無効になります。使うときは、一覧でもう一度有効にしてください。`);
  // The other sites its parts show or link to (the review of 2026-12-11): those past 30 and those whose
  // names cannot be shown are counted, never left out.
  const hosts = Array.isArray(p.external) ? p.external : [];
  const others = Number.isInteger(p.externalOthers) && p.externalOthers > 0 ? p.externalOthers : 0;
  if (hosts.length + others > 0) lines.push(`ほかのサイトの画像・埋め込み・リンクを含みます: ${[...hosts, ...(others > 0 ? [`ほか ${others} 件`] : [])].join('、')}`);
  if (Array.isArray(res?.ignored) && res.ignored.length > 0) lines.push(`plugin.json に書かれていないため読み込まないファイル: ${res.ignored.join('、')}`);
  return lines.filter((l) => l !== '');
}

// ------------------------------------------------------------ a zip imported into the site (nocode-plugins.md §4.9, v1's A5)

const KIND_WORDS = { parts: '共通パーツ', types: 'データの種類', rules: 'ルール' };

/**
 * What importing a zip into the site does to each thing (POST /api/plugin-files/adopt's judgement), a
 * line each, its label apart (what the zip wrote): what it makes or replaces, what it leaves (as it is,
 * changed on the site since the export), what it may not, and the site's references it points at the
 * types it brings. The way back of R1: no plugin is added.
 */
export function adoptLines(res) {
  const w = (text) => ({ text });
  const v = (text) => ({ text: String(text ?? ''), value: true });
  const lines = [];
  const what = (kind, item) => [w(`${KIND_WORDS[kind]}「`), v(item.label), w('」')];
  const said = (kind, item) => {
    switch (item.state) {
      case 'new':
        return kind === 'parts' ? [...what(kind, item), w('を下書きとして作成します（公開するまで、ページには置けません）。')]
          : kind === 'types' ? [...what(kind, item), w('を追加します。')]
            : [...what(kind, item), w('を無効のまま追加します。動かすときは、「フォームのルール」の画面で有効にしてください。')];
      case 'change':
        return kind === 'parts' ? [...what(kind, item), w('の下書きを、zip の内容に置き換えます（公開はしません。公開中のページは、公開するまで変わりません）。')]
          : [...what(kind, item), w('を、zip の内容に置き換えます。')];
      case 'same':
        return [...what(kind, item), w('：エクスポートしたときから変わっていないため、何もしません。')];
      case 'already':
        return [...what(kind, item), w('：サイトの内容と同じため、何もしません。')];
      case 'conflict':
        // Rules are not exported: one of the same id is the site's own, whatever the zip says.
        return [...what(kind, item), w(kind === 'rules' ? '：サイトに同じ id のルールがあるため、上書きしません。'
          : res?.exported === true ? '：エクスポートしたあとにサイトで変更されているため、上書きしません。'
            : '：サイトに同じ名前のものがあり、エクスポートしたときの記録が無いため、上書きしません。')];
      default: {
        const why = item.why === 'plugin' ? [w('：有効なプラグイン「'), v(item.plugin?.name), w('」が同じ名前を使っているため、インポートできません。')]
          : item.why === 'deleted' ? [w('：ゴミ箱にあるため、インポートできません。ゴミ箱から復元してから、もう一度選択してください。')]
            : item.why === 'no-forms' ? [w('：このサイトはフォームを受け付けていないため、インポートできません。')]
              : item.why === 'too-many' ? [w('：ルールは 20 個までのため、インポートできません。')]
                : [w('：このサイトでは共通パーツを作成できないため、インポートできません。')];
        return [...what(kind, item), ...why];
      }
    }
  };
  for (const kind of ['parts', 'types', 'rules']) {
    for (const item of Array.isArray(res?.[kind]) ? res[kind] : []) lines.push(said(kind, item));
  }
  for (const r of Array.isArray(res?.refs) ? res.refs : []) {
    lines.push([w('データの種類「'), v(r.typeLabel), w('」の項目「'), v(r.field), w('」の参照先を、インポートするデータの種類（このサイトのもの）にします。')]);
  }
  if (lines.length === 0) lines.push('インポートするものはありません。');
  return lines;
}

/** Whether a judgement writes anything (else the button that imports is not offered). */
export const adoptWrites = (res) => ['parts', 'types', 'rules'].some((k) => (Array.isArray(res?.[k]) ? res[k] : []).some((i) => i.state === 'new' || i.state === 'change'));

/**
 * What importing into the site did (the answer's "taken"): a sentence, each thing that did not go in
 * said with why (another's change meanwhile, a refusal of the screen's own check).
 */
export function adoptedText(res) {
  const t = res?.taken ?? {};
  const failed = [];
  if (t.types && t.types.ok !== true) failed.push(`データの種類（${t.types.status === 409 ? 'ほかの画面で変更されたため' : t.types.message ?? '保存できなかったため'}）`);
  if (t.rules && t.rules.ok !== true) failed.push(`ルール（${t.rules.status === 409 ? 'ほかの画面で変更されたため' : t.rules.message ?? '保存できなかったため'}）`);
  for (const [name, p] of Object.entries(t.parts ?? {})) {
    if (p?.ok !== true) failed.push(`共通パーツ「${name}」（${p?.status === 409 ? 'ほかの画面で変更されたため' : p?.message ?? '保存できなかったため'}）`);
  }
  const parts = Object.values(t.parts ?? {}).some((p) => p?.ok === true);
  const done = `サイトにインポートしました。${parts ? '共通パーツは下書きです。「ページ一覧」の「共通パーツ」から確認して公開してください。' : ''}`;
  return failed.length === 0 ? done : `${done}次のものはインポートしませんでした：${failed.join('、')}。もう一度選択してやり直してください。`;
}

/** Why a zip was not checked or added, in words; null when the reason is not one of these (said as the server says it). */
export function importRefusal(res) {
  if (['scripts', 'styles', 'reserved-id', 'manifest', 'storage', 'on', 'too-many', 'too-large', 'clash'].includes(res?.reason) && typeof res.message === 'string') return res.message;
  if (res?.reason === 'invalid') {
    const key = res.problem?.key ?? '';
    return `プラグインを読み込めません（plugin.json の ${key}）: ${res.problem?.message ?? ''}。`;
  }
  return null;
}
