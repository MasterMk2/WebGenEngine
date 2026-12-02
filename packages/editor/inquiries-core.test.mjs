// node --test packages/editor/inquiries-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { idInAddress, keptNote, listLine, replyHref, timeLabel, titleOf, valueText } from './inquiries-core.mjs';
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
  assert.equal(valueText({ type: 'text', value: '' }), '（書かれていません）');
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
  assert.equal(line.where, '2026年1月1日 10:00・ページ「お問い合わせ」のフォーム inquiry');
  assert.equal(titleOf([{ type: 'select', value: '見学' }, { type: 'email', value: 'a@example.com' }]), 'a@example.com');
  assert.equal(titleOf([{ type: 'text', value: '' }]), 'お問い合わせ');
});

test('how many are kept, and when it is nearly or quite full', () => {
  assert.match(keptNote(3, 2000), /^3 件/);
  assert.doesNotMatch(keptNote(3, 2000), /削除/);
  assert.match(keptNote(1800, 2000), /もうすぐ/);
  assert.match(keptNote(2000, 2000), /受け付けていません/);
});
