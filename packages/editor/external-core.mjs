// Signing in with another provider's account (docs/design/external-login.md §8): the words for why the
// provider's answer did not sign one in (the server sends the sign-in page to #external=<why>), and for
// what came of confirming who one is there again (the page it came back to has #reauth=<what>). No DOM.

const LOGIN = {
  'no-role': 'このサイトでの役割が割り当てられていないため、ログインできません。サイトの管理者に依頼してください。',
  'role-ambiguous': '割り当てられた役割が 1 つに決まらないため、ログインできません。サイトの管理者に連絡してください。',
  mfa: '2 段階認証を済ませたログインが必要です。外部のアカウントで 2 段階認証（パスキーなど）を設定してから、もう一度ログインしてください。',
  stale: '外部のアカウントでのログインから時間が経っています。もう一度ログインしてください。',
  disabled: 'このアカウントは、このサイトでは無効になっています。サイトの管理者に連絡してください。',
  flow: 'ログインの途中で時間が経ったか、別のブラウザやタブで始めたログインです。もう一度、最初からログインしてください。',
  denied: '外部のアカウントでのログインが取りやめられました。',
  provider: '外部のアカウントの発行元に接続できませんでした。しばらくしてから、もう一度試してください。続くときは、サーバー管理者に連絡してください。',
  token: '外部のアカウントの発行元からの応答を確認できませんでした。続くときは、サーバー管理者に連絡してください。',
  'name-taken': 'このサイトのアカウントと名前が重なったため、ログインできません。サイトの管理者に連絡してください。',
  'last-admin': 'このサイトの最後の管理者の役割が外れるため、ログインできません。サイトの管理者に連絡してください。',
  throttled: 'ログインが続けて始められたため、しばらく受け付けません。10 分ほど待ってから、もう一度試してください。',
  'link-limit': 'リンクからのログインが続けて始められたため、自動では始めませんでした。ログインするときは、ボタンを押してください。',
};

/** A link begins by itself at most once in this long in one browser (external-login.md §8.1). */
export const LINK_GAP_MS = 120_000;

/** Whether a link may begin by itself now: the last time one did ($last, as kept in localStorage) LINK_GAP_MS ago or more. */
export function linkMayStart(last, now) {
  const at = Number(last);
  return last === null || !Number.isFinite(at) || at > now || now - at >= LINK_GAP_MS;
}

const REAUTH = {
  session: 'この画面のログインの期限が切れていたため、本人確認できませんでした。ログインし直してから、もう一度操作してください。',
  'other-person': 'この画面でログインしている人とは別のアカウントで確認されたため、本人確認できませんでした。',
};

/** Why the provider's answer did not sign one in, in words; null for nothing to say. */
export function loginWords(reason) {
  if (typeof reason !== 'string' || reason === '') return null;
  return LOGIN[reason] ?? 'ログインできませんでした。もう一度試してください。';
}

/** What came of confirming who one is at the provider: [words, ok]; null for nothing to say. */
export function reauthWords(reason) {
  if (typeof reason !== 'string' || reason === '') return null;
  if (reason === 'done') return ['本人確認が済みました。もう一度操作してください（確認後 10 分間は、確認なしで続けられます）。', true];
  return [`${REAUTH[reason] ?? LOGIN[reason] ?? '本人確認できませんでした。'}`, false];
}

/**
 * A link that begins signing in with the provider at once (external-login.md §8.1): "#external=start",
 * or "#external=start&next=<the page, encodeURIComponent'd>". Null for any other fragment (a refusal
 * coming back, "#external=flow", never begins again). The page is as written, not yet checked: the
 * sign-in page checks it as every #next= (session.mjs PAGES), and the server again.
 */
export function startLink(hash) {
  const m = /^#external=start(?:&next=([A-Za-z0-9._%-]{1,200}))?$/.exec(typeof hash === 'string' ? hash : '');
  if (!m) return null;
  let next = '';
  try {
    next = m[1] === undefined ? '' : decodeURIComponent(m[1]);
  } catch {
    // A broken escape: the home.
  }
  return { next };
}

/** Resolves once `doc` (the page's document) is in front: at once when it is, else at its visibilitychange to visible. */
export function whenShown(doc) {
  if (doc.visibilityState === 'visible') return Promise.resolve();
  return new Promise((shown) => {
    const seen = () => {
      if (doc.visibilityState !== 'visible') return;
      doc.removeEventListener('visibilitychange', seen);
      shown();
    };
    doc.addEventListener('visibilitychange', seen);
  });
}

/** The value of `key` in a fragment such as "#external=flow" or "#reauth=done"; null when it has none. */
export function fragmentValue(hash, key) {
  const m = new RegExp(`^#${key}=([a-z-]{1,32})$`).exec(typeof hash === 'string' ? hash : '');
  return m ? m[1] : null;
}
