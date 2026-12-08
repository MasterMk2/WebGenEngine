// What the list of plugins shows for each one (docs/design/plugins.md §4): its state in words, the
// button that changes it, and a note under it. Kept apart from the page so that it is tested.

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
 * are the ones WGE ships), and whether the operator put the copy that is used. Nothing for another
 * plugin the operator put, as before.
 *
 * @param {{bundled?: boolean, from?: string}} plugin
 */
export function originText(plugin) {
  if (plugin.bundled === true) return plugin.from === 'wge' ? 'WebGenEngine に同梱' : 'WebGenEngine に同梱（サーバー管理者が置いたコピー）';
  if (plugin.bundled === false) return plugin.from === 'wge' ? 'WebGenEngine のフォルダにあるが、同梱のものと内容が異なる' : '同梱のものと同じ名前の、サーバー管理者が置いたもの（内容が異なる）';
  return '';
}

/**
 * @param {{state: string, problem?: {key: string, message: string}, approved?: string[], permissions?: {id: string, label: string}[], id?: string, bundled?: boolean, sameOrigin?: boolean}} plugin
 * @returns {{state: string, action: null | {kind: 'enable' | 'disable', text: string, primary: boolean}, note: string}}
 */
export function describePlugin(plugin) {
  const state = STATES[plugin.state] ?? plugin.state;
  const problem = plugin.problem ? `${plugin.problem.key}: ${plugin.problem.message}` : '';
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
      return { state, action: null, note: `${problem}。サーバー管理者に、プラグインか types.json のデータの種類の名前を変更するよう依頼してください。` };
    case 'broken':
      return { state, action: null, note: `${problem}。サーバー管理者に、プラグインのフォルダの修正を依頼してください。` };
    default:
      return { state, action: null, note: problem };
  }
}

/** The line after a change, and whether it can be undone from there. */
export function changedText(name, kind) {
  return kind === 'enable' ? `「${name}」を有効にしました。` : `「${name}」を無効にしました。入力したデータは削除されていません。もう一度有効にすると元どおり表示されます。`;
}
