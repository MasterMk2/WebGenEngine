// What the list of plugins shows for each one (docs/design/plugins.md §4): its state in words, the
// button that changes it, and a note under it. Kept apart from the page so that it is tested.

const STATES = {
  on: '有効',
  off: '無効',
  changed: '無効（求める権限が変わりました）',
  clash: '無効（型の名前がぶつかっています）',
  broken: '読めません',
  held: '止めています（中身が同梱のものと違います）',
};

// Where the site shares the editor's address, only WebGenEngine's own scripts run (standalone.md §8.3).
const SAME_ORIGIN = '編集画面と公開サイトが同じアドレス（オリジン）にあるため、有効にできません。この形で有効にできるのは、サイトを見る人のブラウザで動くスクリプトのうち、WebGenEngine に同梱のもの（中身が同じもの）だけです。公開サイトを別のサブドメインに分けるか、サイトの運営者に相談してください。';

/**
 * Where a plugin comes from, after its id and version (plugins.md §9): WebGenEngine's own (its bytes
 * are the ones WGE ships), and whether the operator put the copy that is used. Nothing for another
 * plugin the operator put, as before.
 *
 * @param {{bundled?: boolean, from?: string}} plugin
 */
export function originText(plugin) {
  if (plugin.bundled === true) return plugin.from === 'wge' ? 'WebGenEngine に同梱' : 'WebGenEngine に同梱（サイトの運営者が置いた写し）';
  if (plugin.bundled === false) return plugin.from === 'wge' ? 'WebGenEngine のフォルダにあるが、同梱のものと中身が違う' : '同梱のものと同じ名前の、サイトの運営者が置いたもの（中身が違う）';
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
    return { state, action: null, note: plugin.bundled === false ? `${SAME_ORIGIN}このプラグインは、同梱のものと同じ名前ですが中身が違います。` : SAME_ORIGIN };
  }
  switch (plugin.state) {
    case 'on':
      return { state, action: { kind: 'disable', text: '無効にする', primary: false }, note: '' };
    case 'off':
      return { state, action: { kind: 'enable', text: '上の権限を許可して有効にする', primary: true }, note: '' };
    case 'changed': {
      const was = (plugin.approved ?? []).join('・') || 'なし';
      return { state, action: { kind: 'enable', text: '上の権限を許可し直して有効にする', primary: true }, note: `前に許可した権限: ${was}。新しい版が別の権限を求めているので、許可し直すまで何もしません。` };
    }
    case 'held':
      return {
        state,
        action: { kind: 'disable', text: '無効にする', primary: false },
        note: `中身が WebGenEngine に同梱のものと違うため、編集画面と同じアドレスのサイトには書き出していません（ページは、このプラグインが無い形で出ます）。サイトの運営者がサーバーの WGE_DATA/plugins/${plugin.id ?? ''}/ にある写しを消すと、同梱のものが使われます。`,
      };
    case 'clash':
      return { state, action: null, note: `${problem}。サイトの運営者に、プラグインか types.json の型の名前を変えてもらってください。` };
    case 'broken':
      return { state, action: null, note: `${problem}。サイトの運営者に、プラグインのフォルダを直してもらってください。` };
    default:
      return { state, action: null, note: problem };
  }
}

/** The line after a change, and whether it can be undone from there. */
export function changedText(name, kind) {
  return kind === 'enable' ? `「${name}」を有効にしました。` : `「${name}」を無効にしました。入力したものは消えていません。有効にし直すと元どおりに出ます。`;
}
