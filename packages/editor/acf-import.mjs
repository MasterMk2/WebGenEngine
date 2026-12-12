// The section 「カスタムフィールド（ACF）」 of the screen of the migration plugin's zip (docs/design/
// wp-plugin-data.md §4, D3c), with the DOM: the post types offered as data types (those marked as
// holding people's details not chosen at first), each data type's fields (used or not, and their kind
// among their alternatives), the fields of the posts' and the pages' tables, what is not taken; before
// the WXR files are imported, the declaration saved (POST /api/types: a dry run, then with the hash
// read again); after, what was made. Every word read from the export is set as text (and through
// plainLabel or plainWords: acf-import-core.mjs). The work without the DOM is acf-import-core.mjs's.

import { h, text } from './admin-dom.mjs';
import {
  acfReports, acfSummary, archiveWords, chooseField, chooseKind, chooseTable, chooseType, entryNotes, entryWords, factWords, fieldRows, kindWords, limitLines,
  markLines, movesWords, nameWords, otherLines, savedWhy, saveTypes, sectionName, sentence, tableRows, typeLines, typesThere,
} from './acf-import-core.mjs';
import { call } from './session.mjs';

// What the section says of when and how its things are made (the words checked by the tests: wording.md).
export const SECTION_HINT = 'データの種類とデータ、記事・固定ページの表は、「記事とページ」をインポートするときに作成します。データは下書きです。データの種類はインポートの前に保存します（保存すると公開中のページが更新されますが、見た目は変わりません。データは、ページにデータの一覧を置くまで公開ページに表示されません）。';
// The same for a site without ACF (wp-plugin-data.md §10.5): its post types registered for the public.
export const SECTION_HINT_NO_ACF = 'WordPress に登録された投稿タイプ（記事と固定ページのほか）を、データの種類にできます。データの種類とデータは、「記事とページ」をインポートするときに作成します。データは下書きです。データの種類はインポートの前に保存します（保存すると公開中のページが更新されますが、見た目は変わりません。データは、ページにデータの一覧を置くまで公開ページに表示されません）。';

/** The site's data types (GET /api/types), read before the section is drawn (and again before they are saved: saveTypes). */
export const readTypes = async () => typesThere(await call('/types'));

/**
 * The section's nodes at the check. `state`: { acf, noAcf (acfSource's: a site without ACF, §10.5),
 * summaries, site, choices, plan, facts (what the second check said: acfReports, or null), factsWhy,
 * tooLarge }. `change(choices)`: the screen plans again and draws the section again (the focus kept on
 * the control changed).
 */
export function checkNodes(state, change) {
  const { plan, site, facts } = state;
  const out = [text('h4', 'wpi-sub', sectionName(state.noAcf))];
  out.push(text('p', 'posts-hint', acfSummary(plan, site, state.acf, state.noAcf)));
  out.push(text('p', 'posts-hint', state.noAcf === true ? SECTION_HINT_NO_ACF : SECTION_HINT));
  if (!site.ok) out.push(text('p', 'posts-status warn', facts?.refused?.message ? sentence(facts.refused.message) : site.why));
  else if (facts?.refused?.message) out.push(text('p', 'posts-status warn', sentence(facts.refused.message)));
  if (state.factsWhy) out.push(text('p', 'posts-status warn', `データの件数を事前チェックできませんでした：${state.factsWhy}`));
  for (const l of limitLines(plan)) out.push(text('p', 'posts-status warn', sentence(l)));
  if (state.tooLarge.length > 0) out.push(text('p', 'posts-status error', state.noAcf === true ? `${state.tooLarge.join('・')} は、選択した投稿タイプの項目と合わせると大きすぎるため、インポートできないことがあります。選択する投稿タイプや項目を減らしてください。` : `${state.tooLarge.join('・')} は、選択したカスタムフィールドの項目と合わせると大きすぎるため、インポートできないことがあります。選択する投稿タイプや項目を減らしてください。`));
  const making = site.ok && site.existing === null && plan.types.some((t) => t.use && !t.kept);
  if (making && facts?.dataPages) out.push(dataPagesNodes(facts.dataPages, 'check', state));
  // The second check failed: whether a first declaration would close pages is known when it is saved.
  else if (making && facts === null) out.push(text('p', 'posts-status warn', '識別名が「data-」で始まるページがあるかは、インポートのときに確認します。あれば、データの種類は保存せず、記事とページ・表だけを作成します（そのページは、データの種類を初めて保存するとエディタで開けなくなるためです）。'));
  out.push(typesNodes(state, change));
  for (const dest of ['post', 'page']) {
    if (plan.posts[dest].fields.length > 0) out.push(tableNodes(state, dest, change));
  }
  const others = otherLines(plan);
  if (others.length > 0) {
    out.push(h('details', { class: 'wpi-more', id: 'acf-others' }, text('summary', '', `移さないもの・注意（${others.length} 件）`),
      h('ul', { class: 'wpi-notes' }, others.map((r) => text('li', r.level === 'warn' ? 'problem' : '', sentence(r.text))))));
  }
  return out;
}

/**
 * The pages a first declaration closes (data.md §7): their number, and up to 20 of them. `when`:
 * 'check' (with the check box the declaration is saved by: the review of D3c, low-1), 'done' (saved),
 * 'kept' (not saved for them).
 */
function dataPagesNodes(dp, when, state = null) {
  const lead = {
    check: `データの種類を初めて保存すると、識別名が「data-」で始まるページ ${dp.count} 件は、エディタで開けなくなります。内容が要るページは、インポートの前に識別名を変えるか、内容を控えてください。`,
    done: `データの種類を初めて保存したため、識別名が「data-」で始まるページ ${dp.count} 件は、エディタで開けなくなりました。`,
    kept: `データの種類を初めて保存すると、識別名が「data-」で始まるページ ${dp.count} 件がエディタで開けなくなるため、データの種類は保存していません。新しいデータの種類のデータも作成していません。内容が要るページの識別名を変えるか内容を控えてから、もう一度 zip を選択し、事前チェックでこの注意を確認してインポートしてください（インポート済みの記事とページは作成しません）。`,
  }[when];
  const box = when === 'check'
    ? h('label', { class: 'wpi-confirm acf-close-ok', for: 'acf-close-ok' },
      h('input', { type: 'checkbox', id: 'acf-close-ok', checked: state?.closeOk === true, onchange: (e) => { state.closeOk = e.target.checked; } }),
      text('span', '', 'これらのページが開けなくなることを確認しました（選択しないと、データの種類は保存しません。記事とページ・表は作成します）'))
    : null;
  return h('div', { class: 'acf-data-pages' }, text('p', when === 'done' ? 'posts-status warn' : 'posts-status error', lead),
    h('ul', { class: 'wpi-notes' }, dp.pages.map((p) => text('li', '', `${nameWords(p.title, '（タイトルなし）')}（識別名 ${sentence(p.id)}）`))),
    dp.count > dp.pages.length ? text('p', 'wpi-detail', `ほか ${dp.count - dp.pages.length} 件`) : null, box);
}

/** The post types offered as data types: a check box each; under one chosen, its fields. */
function typesNodes(state, change) {
  const { plan, site, facts, choices } = state;
  const box = h('fieldset', { class: 'wpi-part acf-types' }, h('legend', { text: 'データの種類にする投稿タイプ' }));
  if (plan.candidates.length === 0) {
    box.append(text('p', 'posts-hint', 'データの種類にできる投稿タイプはありません（記事と固定ページのほかに、投稿タイプがありません）。'));
    return box;
  }
  box.append(text('p', 'posts-hint', '選択した投稿タイプを、データの種類にします。その投稿タイプの投稿は、データの下書きになります。注文・会員のように個人情報を含むと思われるものは、選択していません。'));
  plan.candidates.forEach((cand, i) => {
    const id = `acf-type-${i}`;
    const type = plan.types.find((t) => t.cpt === cand.type) ?? null;
    const input = h('input', {
      type: 'checkbox', id, checked: cand.selected && site.ok, disabled: !site.ok, 'data-acf-type': String(i), 'aria-describedby': `${id}-why`,
      onchange: (e) => change(chooseType(choices, cand.type, e.target.checked), id),
    });
    const lines = [];
    for (const m of markLines(cand)) lines.push(text('p', 'posts-status warn', sentence(m)));
    const fact = facts?.types.get(cand.type);
    const about = [];
    const moves = movesWords(state.summaries.find((s) => s.type === cand.type));
    about.push(state.noAcf === true ? `${moves}を移します。` : cand.groups.length > 0 ? `フィールドグループ：${cand.groups.map((g) => `「${nameWords(g)}」`).join('・')}。` : cand.acf ? 'ACF で作成した投稿タイプです。' : `ACF のフィールドグループは付いていません（${moves}だけを移します）。`);
    if (fact) about.push(factWords(fact));
    if (type?.use && type.kept) about.push(`作成済みのデータの種類「${nameWords(type.label)}」（識別名 ${type.id}）に追加します。`);
    else if (type?.use) about.push(`識別名 ${type.id} で作成します。`);
    if (type?.use && fact?.archive) about.push(archiveWords(fact.archive));
    else if (type?.use && type.archive) about.push(`元の一覧のアドレス（${sentence(type.archive.path)}）が空いていれば、データの一覧のページを下書きで作成します。`);
    lines.push(h('p', { class: 'wpi-detail', id: `${id}-why` }, about.join('')));
    // What a limit undid (past 30 fields, past 20 types) or changed (its id taken), said by its check box.
    for (const l of typeLines(plan, cand.type)) lines.push(text('p', 'posts-status warn', sentence(l)));
    const row = h('div', { class: 'cti-take acf-type' },
      h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', `「${nameWords(cand.label)}」（投稿タイプ ${sentence(cand.type)}・${cand.count.toLocaleString('en-US')} 件）`)), ...lines);
    if (type?.use) row.append(fieldsNodes(state, type, i, change));
    box.append(row);
  });
  return box;
}

/** A data type's fields: used or not (the title always), and the kind among its alternatives. */
function fieldsNodes(state, type, i, change) {
  const rows = fieldRows(type, state.plan.report);
  const used = rows.filter((r) => r.use).length;
  const body = h('tbody', {});
  rows.forEach((r, j) => {
    const fid = `acf-field-${i}-${j}`;
    const use = h('input', {
      type: 'checkbox', id: fid, checked: r.use, disabled: r.locked, 'aria-label': `「${nameWords(r.label)}」を使う`,
      onchange: (e) => change(chooseField(state.choices, type.cpt, r.key, e.target.checked), fid),
    });
    let kind = text('span', '', kindWords(r.kind));
    if (r.kinds.length > 1) {
      const kid = `acf-kind-${i}-${j}`;
      kind = h('select', { id: kid, 'aria-label': `「${nameWords(r.label)}」の入力形式`, onchange: (e) => change(chooseKind(state.choices, type.cpt, r.key, e.target.value), kid) },
        r.kinds.map((k) => h('option', { value: k, selected: k === r.kind, text: kindWords(k) })));
    }
    body.append(h('tr', {},
      h('td', { 'data-label': '使う' }, h('label', { class: 'acf-use' }, use)),
      h('td', { 'data-label': 'WordPress の項目', text: nameWords(r.label) }),
      h('td', { 'data-label': '入力形式' }, kind),
      h('td', { 'data-label': '注意', text: r.locked ? 'データのタイトルです。いつも使います。' : r.notes.map(sentence).join('') })));
  });
  const did = `acf-fields-${i}`;
  return h('details', { class: 'wpi-more acf-fields', id: did, open: state.open.has(did), ontoggle: (e) => (e.target.open ? state.open.add(did) : state.open.delete(did)) },
    text('summary', '', `項目（${rows.length} 個のうち ${used} 個を使う。30 個まで）`),
    h('div', { class: 'wpi-scroll' }, h('table', { class: 'wpi-table acf-field-table' },
      h('thead', {}, h('tr', {}, ...['使う', 'WordPress の項目', '入力形式', '注意'].map((t) => h('th', { scope: 'col', text: t })))), body)));
}

/** The fields of the posts' (post) or the pages' (page) table: a check box each (the pictures listed, never in it). */
function tableNodes(state, dest, change) {
  const words = dest === 'post' ? '記事' : '固定ページ';
  const box = h('fieldset', { class: 'wpi-part acf-table' }, h('legend', { text: `${words}の表に含める項目` }));
  box.append(text('p', 'posts-hint', `選択した項目の値を、${words}ごとに、下書きの本文の最後に表として追加します。メールアドレス・アドレス（URL）・ファイルの項目は、選択していません。画像は表に入れず、元の画像のアドレスを一覧に表示します。`));
  tableRows(state.plan.posts[dest], state.plan.report).forEach((r, j) => {
    const id = `acf-table-${dest}-${j}`;
    const input = h('input', {
      type: 'checkbox', id, checked: r.use, disabled: r.picture, 'data-acf-table': dest, 'aria-describedby': `${id}-why`,
      onchange: (e) => change(chooseTable(state.choices, dest, r.key, e.target.checked), id),
    });
    const note = [r.group ? `フィールドグループ「${nameWords(r.group)}」。` : '', r.picture ? '画像の項目は表に入れません。' : '', ...r.notes.map(sentence)].join('');
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', `「${nameWords(r.label)}」`)), h('p', { class: 'wpi-detail', id: `${id}-why`, text: note })));
  });
  return box;
}

/** Before the WXR files: the new data types saved (acf-import-core.mjs saveTypes). */
export const beforeImport = (state) => saveTypes(state, call);

/** What was done, for the result: the types saved, the data made of each, the tables, the items' notes. `noAcf`: the section's (its name). */
export function resultNodes(done, reports, noAcf = false) {
  const out = [text('h3', 'wpi-sub', sectionName(noAcf))];
  const all = acfReports(reports);
  const lines = [];
  if (done.added.length > 0) lines.push(text('li', '', `データの種類 ${done.added.map((l) => `「${nameWords(l)}」`).join('')}を保存しました。`));
  // (Not saved for the pages of data- ids it would close: said with them, under the list.)
  if (done.why && !done.dataPages) lines.push(h('li', { class: 'problem', text: savedWhy(done.why) }));
  if (all.refused?.message) lines.push(h('li', { class: 'problem', text: sentence(all.refused.message) }));
  for (const [, t] of all.types) {
    if (t.state === 'refused') {
      lines.push(h('li', { class: 'problem', text: `「${nameWords(t.label)}」：${sentence(t.message)}` }));
      continue;
    }
    const parts = [`「${nameWords(t.label)}」：${t.create.toLocaleString('en-US')} 件のデータを下書きで作成しました`];
    if (t.exists > 0) parts.push(`（インポート済み ${t.exists.toLocaleString('en-US')} 件）`);
    if (t.skip > 0) parts.push(`（作成できなかったもの ${t.skip.toLocaleString('en-US')} 件）`);
    lines.push(text('li', '', `${parts.join('')}。${archiveWords(t.archive, true)}`));
  }
  if (all.counts.tables > 0) lines.push(text('li', '', `記事・固定ページ ${all.counts.tables.toLocaleString('en-US')} 件の下書きに、カスタムフィールドの値の表を追加しました。`));
  if (lines.length === 0) lines.push(text('li', '', '作成したデータの種類・データ・表はありません。'));
  out.push(h('ul', { class: 'wpi-summary' }, lines));
  if (done.dataPages) out.push(dataPagesNodes(done.dataPages, done.why ? 'kept' : 'done'));
  const noted = all.entries.filter((e) => e.action !== 'create' || (Array.isArray(e.notes) && e.notes.length > 0) || (Array.isArray(e.images) && e.images.length > 0));
  if (noted.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', `確認が要るデータ（${noted.length} 件${all.entriesTrimmed ? '。報告が大きいため一部' : ''}）`),
      h('ul', { class: 'wpi-notes' }, noted.map((e) => h('li', {}, text('span', '', entryWords(e)),
        h('ul', {}, [...entryNotes(e).map((l) => text('li', '', l)), ...(Array.isArray(e.images) ? e.images : []).map((img) => text('li', '', `画像（移していません）：${sentence(img?.url) || '（アドレスなし）'}（項目「${nameWords(img?.near, '項目')}」）`))]))))));
  }
  const links = [];
  if (done.added.length > 0 || [...all.types.values()].some((t) => t.create > 0)) links.push(h('a', { class: 'link', href: 'types.html', text: 'データの種類を開く' }));
  for (const [, t] of all.types) {
    if (t.archive?.state === 'create' && t.archive.id) links.push(h('a', { class: 'link', href: `index.html#p=${encodeURIComponent(t.archive.id)}`, text: `「${nameWords(t.label)}」の一覧のページをエディタで開く` }));
  }
  if (links.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, links));
  return out;
}
