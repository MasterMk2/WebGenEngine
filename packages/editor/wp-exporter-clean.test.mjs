// The migration plugin's screen, its second line (packages/wp-exporter/assets/clean.js; the review's third
// round of 2026-12-11): what a measured page must not take out of the screen, looked for in every string
// of the page however a site's script wrote it, within a bounded amount of work.
import test from 'node:test';
import assert from 'node:assert/strict';
import { carries, clean, LIMITS } from '../wp-exporter/assets/clean.js';

const nonce = 'ab12cd34ef';
const address = `http://shop.example.com/?wge_measure=1&_wpnonce=${nonce}`;
const b64 = (s) => Buffer.from(s, 'latin1').toString('base64');
const hex = (s) => Buffer.from(s, 'latin1').toString('hex');
const pct = (s, n) => [...Array(n)].reduce((v) => encodeURIComponent(v), s);
const where = { origin: 'http://shop.example.com', admin: '/wp-admin/', login: '/wp-login.php' };

test('carries: the nonce however a script wrote it (as it is, percent-encoded 8 times, base64 in a query, in a path, cut by line breaks, three times over, hex)', () => {
  const ways = {
    plain: address,
    percent8: pct(address, 8),
    b64Query: `https://share.example.com/?b=${b64(address)}`,
    b64Path: `https://share.example.com/s/${b64(address)}`,
    b64PathOff: `https://share.example.com/abc/${b64(address)}`,
    b64Lines: b64(address).replace(/(.{8})/g, '$1\n'),
    b64Spaces: b64(address).replace(/(.{8})/g, '$1 '),
    b64Thrice: b64(b64(b64(address))),
    hex: hex(address),
    hexInWords: `poc-hex ${hex(address)}`,
  };
  for (const [name, s] of Object.entries(ways)) assert.equal(carries(s, [nonce]), true, name);
  assert.equal(carries('https://share.example.com/?b=aHR0cDovL3Nob3AuZXhhbXBsZS5jb20v', [nonce]), false);
  assert.equal(carries('hello-world-this-is-a-long-post-slug', [nonce]), false);
});

test('carries: a page at its worst (20,000 elements, 9 attributes of 2,048 characters of base64 three times over, words) is searched within the page\'s budget of work', () => {
  const deep = b64(b64(b64('x'.repeat(900)))).slice(0, 2048);
  const budget = { left: LIMITS.pageWork };
  let spent = 0;
  for (let i = 0; i < 20000 * 9; i++) {
    const before = budget.left;
    carries(deep, [nonce], budget);
    spent += before - budget.left;
  }
  assert.ok(spent <= LIMITS.pageWork, `${spent} > ${LIMITS.pageWork}`);
  // Past the budget, a string is still searched as it is and percent-decoded.
  assert.equal(carries(pct(address, 3), [nonce], { left: 0 }), true);
});

test('clean: attributes that carry the nonce are dropped, words taken out, this site\'s addresses kept without the nonce-like arguments; the rest kept', () => {
  const box = {
    body: {
      key: '0', tag: 'body', rect: { x: 0, y: 0, w: 1, h: 1 },
      kids: [
        { key: '0/0', tag: 'a', rect: { x: 0, y: 0, w: 1, h: 1 }, attrs: { href: `https://share.example.com/s/${b64(address)}`, 'aria-label': `Share ${hex(address)}` }, text: 'share' },
        { key: '0/1', tag: 'p', rect: { x: 0, y: 0, w: 1, h: 1 }, text: `words ${b64(b64(b64(address)))} stay` },
        { key: '0/2', tag: 'a', rect: { x: 0, y: 0, w: 1, h: 1 }, attrs: { href: 'http://shop.example.com/blog/?paged=2&wge_frame=0123&security=abc' }, text: 'next' },
        { key: '0/3', tag: 'a', rect: { x: 0, y: 0, w: 1, h: 1 }, attrs: { href: 'http://shop.example.com/wp-login.php?redirect_to=x' }, text: 'log in' },
      ],
    },
  };
  const out = clean(box, { needles: [nonce], ...where });
  const [share, words, next, login] = out.body.kids;
  assert.equal(share.attrs, undefined);
  assert.equal(share.text, 'share');
  assert.equal(words.text, 'words stay');
  assert.equal(next.attrs.href, 'http://shop.example.com/blog/?paged=2');
  assert.equal(login.attrs, undefined);
});
