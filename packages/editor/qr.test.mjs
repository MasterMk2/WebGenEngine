// Tests for qr.mjs. Whether a reader reads what it makes was checked apart, with OpenCV's two QR
// readers on 62 texts (each version's shortest and longest) with each of the 8 masks
// (docs/design/standalone.md §10.8); these keep the parts that check pinned down.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formatBits, MAX_VERSION, qrCode, rsEncode, versionBits, versionFor } from './qr.mjs';

test('Reed-Solomon: the standard example of 1-M ("HELLO WORLD")', () => {
  const data = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
  assert.deepEqual(rsEncode(data, 10), [196, 35, 39, 119, 235, 215, 231, 226, 93, 23]);
});

test('format bits of level M, every mask, as the standard lists them', () => {
  const listed = ['101010000010010', '101000100100101', '101111001111100', '101101101001011', '100010111111001', '100000011001110', '100111110010111', '100101010100000'];
  listed.forEach((bits, mask) => assert.equal(formatBits(mask), parseInt(bits, 2), `mask ${mask}`));
});

test('version bits of versions 7 to 10', () => {
  assert.deepEqual([7, 8, 9, 10].map(versionBits), [0x07c94, 0x085bc, 0x09a99, 0x0a4d3]);
});

test('the smallest version that holds the bytes, up to 10', () => {
  const most = [14, 26, 42, 62, 84, 106, 122, 152, 180, 213];
  most.forEach((n, i) => {
    assert.equal(versionFor(n), i + 1, `${n} bytes`);
    assert.equal(versionFor(n + 1), i + 2 <= MAX_VERSION ? i + 2 : null, `${n + 1} bytes`);
  });
  assert.throws(() => qrCode('x'.repeat(214)), RangeError);
});

test('an authenticator app\'s address: its size, finders, timing and dark module', () => {
  const uri = 'otpauth://totp/WebGenEngine%20%28cms.example.com%29:hanako?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=WebGenEngine%20%28cms.example.com%29';
  const q = qrCode(uri);
  assert.equal(uri.length, 142);
  assert.equal(q.version, 8);
  assert.equal(q.size, 49);
  assert.equal(q.modules.length, 49);
  const finder = (x0, y0) => {
    for (let y = 0; y < 7; y++) {
      for (let x = 0; x < 7; x++) {
        const ring = Math.max(Math.abs(x - 3), Math.abs(y - 3));
        assert.equal(q.modules[y0 + y][x0 + x], ring !== 2, `finder at ${x0},${y0}`);
      }
    }
  };
  finder(0, 0);
  finder(q.size - 7, 0);
  finder(0, q.size - 7);
  for (let i = 8; i < q.size - 8; i++) {
    assert.equal(q.modules[6][i], i % 2 === 0);
    assert.equal(q.modules[i][6], i % 2 === 0);
  }
  assert.equal(q.modules[q.size - 8][8], true);
  // The same text makes the same code (the mask is chosen, not random).
  assert.deepEqual(qrCode(uri).modules, q.modules);
});

test('Japanese is sent as UTF-8 bytes', () => {
  assert.equal(qrCode('あ'.repeat(4)).version, 1);
  assert.equal(qrCode('あ'.repeat(5)).version, 2);
});
