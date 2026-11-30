// What the list of plugins shows for each one (docs/design/plugins.md §4): its state in words, the
// button that changes it, and a note under it. Kept apart from the page so that it is tested.

const STATES = {
  on: '有効',
  off: '無効',
  changed: '無効（求める権限が変わりました）',
  clash: '無効（型の名前がぶつかっています）',
  broken: '読めません',
};

/**
 * @param {{state: string, problem?: {key: string, message: string}, approved?: string[], permissions?: {id: string, label: string}[]}} plugin
 * @returns {{state: string, action: null | {kind: 'enable' | 'disable', text: string, primary: boolean}, note: string}}
 */
export function describePlugin(plugin) {
  const state = STATES[plugin.state] ?? plugin.state;
  const problem = plugin.problem ? `${plugin.problem.key}: ${plugin.problem.message}` : '';
  switch (plugin.state) {
    case 'on':
      return { state, action: { kind: 'disable', text: '無効にする', primary: false }, note: '' };
    case 'off':
      return { state, action: { kind: 'enable', text: '上の権限を許可して有効にする', primary: true }, note: '' };
    case 'changed': {
      const was = (plugin.approved ?? []).join('・') || 'なし';
      return { state, action: { kind: 'enable', text: '上の権限を許可し直して有効にする', primary: true }, note: `前に許可した権限: ${was}。新しい版が別の権限を求めているので、許可し直すまで何もしません。` };
    }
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
