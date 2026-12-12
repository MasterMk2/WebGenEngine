// node --test packages/editor/inquiries-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { csvDone, csvName, failedNote, failedWhy, idInAddress, keptNote, lastNote, listLine, mailStateNote, MAX_RECIPIENTS, noticeLabel, notifyLine, readRecipients, replyHref, timeLabel, titleOf, validAddress, valueText } from './inquiries-core.mjs';
import { nextPage } from './session.mjs';

test('the address opens one message, or the list', () => {
  assert.equal(idInAddress('#i=12'), 12);
  for (const hash of ['', '#', '#i=', '#i=0', '#i=01', '#i=1x', '#i=1234567890123', '#e=1']) assert.equal(idInAddress(hash), null, hash);
});

test('after signing in, the list of messages is a page to go back to', () => {
  assert.equal(nextPage('#next=inquiries.html%23i%3D3'), 'inquiries.html#i=3');
});

test('when it came, in the browser\'s time', () => {
  const d = new Date(2026, 11, 2, 9, 5);
  assert.equal(timeLabel(d.getTime()), '2026年12月2日 9:05');
});

test('values as words', () => {
  assert.equal(valueText({ type: 'checkbox', value: 'on' }), 'チェックあり');
  assert.equal(valueText({ type: 'checkbox', value: '' }), 'チェックなし');
  assert.equal(valueText({ type: 'text', value: '' }), '（未入力）');
  assert.equal(valueText({ type: 'textarea', value: '<b>a</b>\nb' }), '<b>a</b>\nb', 'as typed: the page puts it in as text');
});

test('a reply link only to a plain e-mail address', () => {
  assert.equal(replyHref([{ type: 'text', value: 'a@example.com' }, { type: 'email', value: 'taro@example.com' }]), 'mailto:taro@example.com');
  for (const value of ['', 'a@b', 'a b@example.com', 'a@example.com?cc=x@example.com', 'a@example.com&body=x', 'javascript:alert(1)//@example.com', 'a"@example.com', 'a%2Cb@example.com', 'a%0Ab@example.com', 'a%@example.com']) {
    assert.equal(replyHref([{ type: 'email', value }]), null, value);
  }
});

test('the line in the list and the title of one', () => {
  const line = listLine({ who: '', pageTitle: 'お問い合わせ', form: 'inquiry', at: new Date(2026, 0, 1, 10, 0).getTime(), summary: '内容' });
  assert.equal(line.who, '（名前やメールアドレスの欄なし）');
  assert.equal(line.where, '2026年1月1日 10:00・ページ「お問い合わせ」のフォーム「inquiry」');
  assert.equal(titleOf([{ type: 'select', value: '見学' }, { type: 'email', value: 'a@example.com' }]), 'a@example.com');
  assert.equal(titleOf([{ type: 'text', value: '' }]), 'お問い合わせ');
});

test('how many are kept, and when it is nearly or quite full', () => {
  assert.match(keptNote(3, 2000), /^3 件/);
  assert.doesNotMatch(keptNote(3, 2000), /削除/);
  assert.match(keptNote(1800, 2000), /もうすぐ/);
  assert.match(keptNote(2000, 2000), /受け付けていません/);
});

// ------------------------------------------------------------ the e-mail notices (docs/design/mail.md §4)

test('the addresses notices go to are the ones the server takes', () => {
  const shared = JSON.parse(readFileSync(new URL('../server/fixtures/mail-addresses.json', import.meta.url), 'utf8'));
  for (const address of shared.valid) assert.equal(validAddress(address), true, address);
  for (const address of shared.invalid) assert.equal(validAddress(address), false, JSON.stringify(address));
  assert.ok(shared.valid.length >= 5 && shared.invalid.length >= 29);
});

test('the box of addresses: one a line, commas and spaces too, wide letters read as narrow', () => {
  assert.deepEqual(readRecipients('admin@example.jp\n\n  staff@example.com  \n'), { to: ['admin@example.jp', 'staff@example.com'], problem: null, message: '' });
  assert.deepEqual(readRecipients('a@example.jp, b@example.jp、c@example.jp').to, ['a@example.jp', 'b@example.jp', 'c@example.jp']);
  assert.deepEqual(readRecipients('ｉｎｆｏ＠ｅｘａｍｐｌｅ．ｊｐ').to, ['info@example.jp']);
  assert.deepEqual(readRecipients('').to, []);
  assert.equal(readRecipients('a@b').problem, 'invalid-address');
  assert.equal(readRecipients('a@b').address, 'a@b');
  assert.match(readRecipients('a@b').message, /「a@b」は宛先にできません/);
  assert.equal(readRecipients('a@example.jp\nA@Example.jp').problem, 'address-twice');
  assert.equal(readRecipients(Array.from({ length: MAX_RECIPIENTS + 1 }, (_, i) => `a${i}@example.jp`).join('\n')).problem, 'too-many');
  assert.equal(readRecipients('"a"@example.jp').problem, 'invalid-address', 'nothing that would be more than an address in a header');
});

test('what the list says of the notices', () => {
  assert.match(notifyLine(undefined), /オフ/);
  assert.match(notifyLine({ on: false, content: true }), /オフ/);
  assert.match(notifyLine({ on: true, content: false }), /届いたことだけ/);
  assert.match(notifyLine({ on: true, content: true }), /内容を含めて/);
  assert.equal(failedNote(null, true), '');
  const at = new Date(2026, 11, 9, 10, 5).getTime();
  assert.match(failedNote({ at, reason: 'mail-failed' }, true), /2026年12月9日 10:05。サーバーのメール送信機能が受け付けませんでした.*「テストメールを送信」/);
  assert.match(failedNote({ at, reason: 'not-ready' }, false), /送信できない状態.*管理者に連絡して/);
  assert.equal(failedWhy('stopped'), '送信の途中で停止しました');
  assert.equal(noticeLabel('failed'), '通知を送信できませんでした');
  assert.match(noticeLabel('held'), /通知待ち/);
  for (const state of ['sent', 'sending', undefined]) assert.equal(noticeLabel(state), '', String(state));
});

test('the settings say when the server cannot send, and how the last notice went', () => {
  assert.equal(mailStateNote({ ready: true, reason: null, from: 'noreply@example.jp' }), '');
  // The server's words for the same reason (FormNotices.php), then what it means here; the setting's name after the plain words.
  assert.equal(mailStateNote({ ready: false, reason: 'no-from', from: null }), 'このサーバーでは、現在メールを送信できません。送信者のアドレスが設定されていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレスの設定を依頼してください（設定名: settings.php の mailFrom）。通知をオンにしても届きません。');
  assert.match(mailStateNote({ ready: false, reason: 'no-sendmail-program', from: 'a@example.jp' }), /メール送信プログラムが見つかりません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）。/);
  assert.match(mailStateNote({ ready: false, reason: 'no-mail-function', from: 'a@example.jp' }), /メール送信機能が無効になっています。サーバー管理者に相談してください（詳細: PHP の mail 関数が無効）。/);
  assert.match(mailStateNote({ ready: false, reason: 'something-new', from: 'a@example.jp' }), /現在メールを送信できません/);
  const at = new Date(2026, 11, 9, 10, 5).getTime();
  assert.equal(lastNote(null), 'まだ通知を送信していません。');
  assert.match(lastNote({ at, count: 2, state: 'sent', reason: null }), /10:05（2 件分）、サーバーのメール送信機能に渡しました/);
  assert.match(lastNote({ at, count: 1, state: 'failed', reason: 'mail-failed' }), /送信できませんでした（サーバーのメール送信機能が受け付けませんでした）/);
});

test('the CSV: saved as the server names it (a plain name else), said with how many and that it holds personal data', () => {
  assert.equal(csvName('attachment; filename="inquiries-20261212-1030.csv"'), 'inquiries-20261212-1030.csv');
  for (const d of [null, '', 'attachment', 'attachment; filename="../x.csv"', 'attachment; filename="a b.csv"', 'attachment; filename="x.exe"']) assert.equal(csvName(d), 'inquiries.csv', String(d));
  assert.equal(csvDone('inquiries.csv', 3), 'ダウンロードしました（inquiries.csv・3 件）。個人情報を含むファイルのため、使い終わったら削除してください。');
  assert.equal(csvDone('inquiries.csv', Number.NaN), 'ダウンロードしました（inquiries.csv）。個人情報を含むファイルのため、使い終わったら削除してください。');
});
