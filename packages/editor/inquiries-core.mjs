// What the list of messages from the site's forms shows (inquiries.html, docs/design/forms.md §7),
// apart from the DOM so that node can test it. Everything shown here was typed by anyone on the
// published site: the page puts it in with textContent only, never as HTML.

/** The message the address asks for (#i=<number>), or null for the list. */
export function idInAddress(hash) {
  const m = /^#i=([1-9][0-9]{0,11})$/.exec(hash);
  return m ? Number(m[1]) : null;
}

const pad = (n) => String(n).padStart(2, '0');

/** When it came, in the browser's own time: 2026年12月2日 14:05. */
export function timeLabel(ms) {
  const d = new Date(ms);
  return `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日 ${d.getHours()}:${pad(d.getMinutes())}`;
}

/** A field's value as words: a check box's as checked or not, an empty one as such. */
export function valueText(field) {
  if (field.type === 'checkbox') return field.value === 'on' ? 'チェックあり' : 'チェックなし';
  return field.value === '' ? '（書かれていません）' : field.value;
}

// An e-mail address plain enough to put in a mailto: link as it is (the server took it as the
// browser does; this is narrower, so an address with other signs gets no link rather than a wrong one).
// No "%": in a mailto: link "%2C" is another address and "%0A" a new line (RFC 6068).
const PLAIN_EMAIL = /^[A-Za-z0-9._+-]{1,64}@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/;

/** A mailto: link to the first e-mail address written, or null. */
export function replyHref(fields) {
  const email = fields.find((f) => f.type === 'email' && PLAIN_EMAIL.test(f.value ?? ''));
  return email ? `mailto:${email.value}` : null;
}

/** The line a message has in the list: who (or that no name was written) and where it came from. */
export function listLine(item) {
  return {
    who: item.who !== '' ? item.who : '（名前やメールアドレスの欄なし）',
    where: `${timeLabel(item.at)}・ページ「${item.pageTitle}」のフォーム ${item.form}`,
    summary: item.summary,
  };
}

/** The name a message is shown under: the first line or e-mail address written, else the form's. */
export function titleOf(fields) {
  const first = fields.find((f) => (f.type === 'text' || f.type === 'email') && f.value !== '');
  return first ? first.value : 'お問い合わせ';
}

/** What is said of how many are kept: and, near the limit, that new ones will be refused. */
export function keptNote(kept, limit) {
  const base = `${kept} 件（未読を含む）。保存できるのは ${limit} 件までです。`;
  if (kept >= limit) return `${base}いっぱいのため、新しいお問い合わせを受け付けていません。済んだものを削除してください。`;
  if (kept >= limit * 0.9) return `${base}もうすぐいっぱいになります。済んだものを削除してください。`;
  return base;
}
