// Tests for media-core.mjs: what a picture is made into before it is sent (blog.md §11).
// Usage: node --test packages/editor/media-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { halvings, IMAGE_MAX, imageSizeProps, imageSizeWords, isAnimatedPng, JPEG_QUALITY, keptAsItIs, MAX_SIDE, needsAlpha, pickUpload, smallerSizes, uploadPlan, WEBP_QUALITY, webpAbility, webpKind } from './media-core.mjs';

const MB = 1_000_000;
const png = (width, height, size, hasAlpha) => ({ type: 'image/png', width, height, size, hasAlpha });
const encodeAs = (type, first, orOriginal) => ({
  send: 'encode',
  type,
  quality: type === 'image/jpeg' ? JPEG_QUALITY : null,
  sizes: smallerSizes(first),
  orOriginal,
});
const ORIGINAL = { send: 'original' };

// [what, picture, maxSide, plan]
const cases = [
  ['a GIF goes as it is, however large (it may move)', { type: 'image/gif', width: 4000, height: 3000, size: 5 * MB, hasAlpha: true }, MAX_SIDE, ORIGINAL],
  ['a small, light PNG goes as it is', png(800, 600, 300_000, false), MAX_SIDE, ORIGINAL],
  ['and so does one with see-through pixels', png(800, 600, 300_000, true), MAX_SIDE, ORIGINAL],
  ['a PNG as long as the limit is not over it', png(1600, 900, 500_000, false), MAX_SIDE, ORIGINAL],
  ['one pixel over is made smaller (and sent smaller, even if heavier)', png(1601, 900, 500_000, false), MAX_SIDE, encodeAs('image/jpeg', { width: 1600, height: 899 }, false)],
  // The logo of the report (shown about 300 px wide): light, but far larger than shown.
  ['a large logo under 1 MB with see-through pixels: a smaller PNG', png(2426, 2494, 470_000, true), 600, encodeAs('image/png', { width: 584, height: 600 }, false)],
  ['and without them: a smaller JPEG', png(2426, 2494, 470_000, false), 600, encodeAs('image/jpeg', { width: 584, height: 600 }, false)],
  ['the same logo with no field of its own: 1600', png(2426, 2494, 470_000, true), MAX_SIDE, encodeAs('image/png', { width: 1556, height: 1600 }, false)],
  ['an opaque PNG of 1 MB goes as it is', png(1200, 1200, MB, false), MAX_SIDE, ORIGINAL],
  ['an opaque PNG over 1 MB becomes a JPEG of the same size', png(1200, 1200, MB + 1, false), MAX_SIDE, encodeAs('image/jpeg', { width: 1200, height: 1200 }, true)],
  ['a see-through PNG over 1 MB stays as it is (it is not made white)', png(1200, 1200, 1_800_000, true), MAX_SIDE, ORIGINAL],
  ['a see-through PNG at the server\'s limit goes as it is', png(1200, 1200, IMAGE_MAX, true), MAX_SIDE, ORIGINAL],
  ['over the limit: a PNG again, smaller step by step if need be', png(1200, 1200, IMAGE_MAX + 1, true), MAX_SIDE, encodeAs('image/png', { width: 1200, height: 1200 }, false)],
  ['an opaque PNG over the limit: a JPEG, and the original is not sent', png(1200, 1200, IMAGE_MAX + 1, false), MAX_SIDE, encodeAs('image/jpeg', { width: 1200, height: 1200 }, false)],
  ['a large see-through PNG over the limit', png(3000, 2000, 6 * MB, true), MAX_SIDE, encodeAs('image/png', { width: 1600, height: 1067 }, false)],
  // A JPEG or a WebP is always drawn again: what it says of where it was taken (Exif) is left out.
  ['a phone\'s photo', { type: 'image/jpeg', width: 4032, height: 3024, size: 2_800_000, hasAlpha: false }, MAX_SIDE, encodeAs('image/jpeg', { width: 1600, height: 1200 }, false)],
  ['a phone\'s photo for a field of 960', { type: 'image/jpeg', width: 3024, height: 4032, size: 2_800_000, hasAlpha: false }, 960, encodeAs('image/jpeg', { width: 720, height: 960 }, false)],
  ['a small JPEG is drawn again at its own size', { type: 'image/jpeg', width: 800, height: 600, size: 90_000, hasAlpha: false }, MAX_SIDE, encodeAs('image/jpeg', { width: 800, height: 600 }, false)],
  ['a WebP with see-through pixels becomes a PNG', { type: 'image/webp', width: 800, height: 600, size: 60_000, hasAlpha: true }, MAX_SIDE, encodeAs('image/png', { width: 800, height: 600 }, false)],
  ['a WebP without them, a JPEG', { type: 'image/webp', width: 2000, height: 1000, size: 300_000, hasAlpha: false }, MAX_SIDE, encodeAs('image/jpeg', { width: 1600, height: 800 }, false)],
  ['a kind the server does not take (BMP) is drawn again', { type: 'image/bmp', width: 640, height: 480, size: 921_654, hasAlpha: false }, MAX_SIDE, encodeAs('image/jpeg', { width: 640, height: 480 }, false)],
  ['and one of no kind', { type: '', width: 640, height: 480, size: 50_000, hasAlpha: true }, MAX_SIDE, encodeAs('image/png', { width: 640, height: 480 }, false)],
  ['the least a field may ask for', png(1000, 500, 200_000, true), 160, encodeAs('image/png', { width: 160, height: 80 }, false)],
];

for (const [what, picture, maxSide, plan] of cases) {
  test(`uploadPlan: ${what}`, () => {
    assert.deepEqual(uploadPlan(picture, maxSide), plan);
  });
}

test('the pixels are read only when what is sent depends on them', () => {
  assert.equal(needsAlpha({ type: 'image/gif', width: 4000, height: 3000, size: 5 * MB }), false);
  assert.equal(needsAlpha({ type: 'image/jpeg', width: 4032, height: 3024, size: 3 * MB }), false);
  assert.equal(needsAlpha(png(800, 600, MB)), false);
  assert.equal(needsAlpha(png(800, 600, MB + 1)), true);
  assert.equal(needsAlpha(png(2426, 2494, 470_000), 600), true);
  assert.equal(needsAlpha(png(1600, 1600, 470_000)), false);
  assert.equal(needsAlpha(png(1600, 1600, 470_000), 1599), true);
  assert.equal(needsAlpha({ type: 'image/webp', width: 10, height: 10, size: 100 }), true);
  assert.equal(needsAlpha({ type: '', width: 10, height: 10, size: 100 }), true);
  // Where they are not read, the plan is the same either way.
  for (const [, picture, maxSide] of cases) {
    if (needsAlpha(picture, maxSide)) continue;
    assert.deepEqual(uploadPlan({ ...picture, hasAlpha: true }, maxSide), uploadPlan({ ...picture, hasAlpha: false }, maxSide), JSON.stringify(picture));
  }
});

test('only a GIF is kept as it is before anything is read', () => {
  assert.equal(keptAsItIs('image/gif'), true);
  for (const type of ['image/png', 'image/jpeg', 'image/webp', '']) assert.equal(keptAsItIs(type), false);
});

test('when still too heavy, each try is three quarters of the last, four more times', () => {
  assert.deepEqual(smallerSizes({ width: 1600, height: 1200 }), [
    { width: 1600, height: 1200 },
    { width: 1200, height: 900 },
    { width: 900, height: 675 },
    { width: 675, height: 506 },
    { width: 506, height: 380 },
  ]);
  assert.deepEqual(smallerSizes({ width: 1, height: 1 }).at(-1), { width: 1, height: 1 });
});

// A made picture of a given size, as a Blob is (only its size is read); the sizes asked for are kept.
function encoder(...sizes) {
  const asked = [];
  return { asked, encode: async (size) => (asked.push(size), { size: sizes[asked.length - 1] }) };
}
const original = { size: 400_000 };
const plan = (orOriginal) => ({ send: 'encode', type: 'image/png', quality: null, sizes: smallerSizes({ width: 600, height: 600 }), orOriginal });

test('what is sent: the original when the plan lets it and what was made is no lighter', async () => {
  let e = encoder(500_000);
  assert.equal(await pickUpload(plan(true), original, e.encode), original);
  assert.equal(e.asked.length, 1);
  e = encoder(400_000);
  assert.equal(await pickUpload(plan(true), original, e.encode), original, 'as heavy: the original');
  e = encoder(80_000);
  assert.deepEqual(await pickUpload(plan(true), original, e.encode), { size: 80_000 });
  assert.deepEqual(e.asked, [{ width: 600, height: 600 }]);
});

test('a JPEG or a WebP (the plan does not let the original go) is sent as made, even when heavier', async () => {
  const e = encoder(500_000);
  assert.deepEqual(await pickUpload(plan(false), original, e.encode), { size: 500_000 });
});

test('over the server\'s limit: smaller, until it is within it', async () => {
  const e = encoder(IMAGE_MAX + 1, IMAGE_MAX);
  assert.deepEqual(await pickUpload(plan(false), { size: 6 * MB }, e.encode), { size: IMAGE_MAX });
  assert.deepEqual(e.asked, [{ width: 600, height: 600 }, { width: 450, height: 450 }]);
});

test('and when no size is, the last made, which is refused as too large', async () => {
  const e = encoder(...Array(5).fill(IMAGE_MAX + 1));
  assert.deepEqual(await pickUpload(plan(false), { size: 6 * MB }, e.encode), { size: IMAGE_MAX + 1 });
  assert.equal(e.asked.length, 5);
});

test('a picture is drawn smaller half at a time, then at the size it is sent at', () => {
  assert.deepEqual(halvings({ width: 2426, height: 2494 }, { width: 584, height: 600 }), [
    { width: 1213, height: 1247 },
    { width: 607, height: 624 },
    { width: 584, height: 600 },
  ]);
  assert.deepEqual(halvings({ width: 4032, height: 3024 }, { width: 1600, height: 1200 }), [{ width: 2016, height: 1512 }, { width: 1600, height: 1200 }]);
  assert.deepEqual(halvings({ width: 3200, height: 2400 }, { width: 1600, height: 1200 }), [{ width: 1600, height: 1200 }], 'twice as large: one step');
  assert.deepEqual(halvings({ width: 800, height: 600 }, { width: 800, height: 600 }), [{ width: 800, height: 600 }], 'its own size: drawn once');
});

test('an Image block\'s own size, from what was read, as the source takes it (media.md §4.5)', () => {
  assert.deepEqual(imageSizeProps(800, 450), { width: '800', height: '450' });
  assert.deepEqual(imageSizeProps(1, 20000), { width: '1', height: '20000' });
  // A picture not loaded (0), none read, beyond the range, or one side only: none.
  for (const [w, h] of [[0, 0], [800, 0], [undefined, undefined], [800, undefined], [20001, 10], [12.5, 10], ['800', '450'], [-1, 5]]) {
    assert.equal(imageSizeProps(w, h), null, `${w}×${h}`);
  }
  // What it gives is what the source takes.
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  const doc = sf.parse('<Image src="a.png" alt="" />\n');
  for (const [k, v] of Object.entries(imageSizeProps(20000, 1))) sf.edit.setProp(doc, [0], k, v);
  assert.equal(sf.serialize(doc), '<Image src="a.png" alt="" width="20000" height="1" />\n');
  assert.equal(imageSizeWords({ width: '800', height: '450' }), '800 × 450 px');
  assert.equal(imageSizeWords({ width: '800' }), null);
  assert.equal(imageSizeWords(undefined), null);
});

// ------------------------------------------------------------ WebP made in the browser (media.md §10)

// What the browser can make: lossy and lossless WebP (Chromium), lossy only, or none (as before).
const BOTH = { webp: true, webpLossless: true };
const LOSSY = { webp: true, webpLossless: false };
const lossyWebp = (first, orOriginal) => ({ send: 'encode', type: 'image/webp', quality: WEBP_QUALITY, sizes: smallerSizes(first), orOriginal });
const losslessWebp = (first, orOriginal) => ({ send: 'encode', type: 'image/webp', quality: 1, sizes: smallerSizes(first), orOriginal });

// [what, picture, maxSide, what the browser can make, plan]
const webpCases = [
  ['a GIF still goes as it is', { type: 'image/gif', width: 4000, height: 3000, size: 5 * MB, hasAlpha: true }, MAX_SIDE, BOTH, ORIGINAL],
  ['a small, light PNG: a lossless WebP, or itself when that is no lighter', png(800, 600, 300_000, false), MAX_SIDE, BOTH, losslessWebp({ width: 800, height: 600 }, true)],
  ['and one with see-through pixels the same', png(800, 600, 300_000, true), MAX_SIDE, BOTH, losslessWebp({ width: 800, height: 600 }, true)],
  ['an opaque PNG over the limit of its side: a lossy WebP', png(1601, 900, 500_000, false), MAX_SIDE, BOTH, lossyWebp({ width: 1600, height: 899 }, false)],
  ['a large logo with see-through pixels: a smaller lossless WebP', png(2426, 2494, 470_000, true), 600, BOTH, losslessWebp({ width: 584, height: 600 }, false)],
  ['and without them: a smaller lossy WebP', png(2426, 2494, 470_000, false), 600, BOTH, lossyWebp({ width: 584, height: 600 }, false)],
  ['an opaque PNG over 1 MB: a lossy WebP, or itself when that is no lighter', png(1200, 1200, MB + 1, false), MAX_SIDE, BOTH, lossyWebp({ width: 1200, height: 1200 }, true)],
  ['a see-through PNG over 1 MB: a lossless WebP, or itself', png(1200, 1200, 1_800_000, true), MAX_SIDE, BOTH, losslessWebp({ width: 1200, height: 1200 }, true)],
  ['a see-through PNG over the server\'s limit: a lossless WebP, smaller step by step if need be', png(1200, 1200, IMAGE_MAX + 1, true), MAX_SIDE, BOTH, losslessWebp({ width: 1200, height: 1200 }, false)],
  ['a phone\'s photo: a lossy WebP (where it was taken left out, as before)', { type: 'image/jpeg', width: 4032, height: 3024, size: 2_800_000, hasAlpha: false }, MAX_SIDE, BOTH, lossyWebp({ width: 1600, height: 1200 }, false)],
  ['a small JPEG is drawn again at its own size', { type: 'image/jpeg', width: 800, height: 600, size: 90_000, hasAlpha: false }, MAX_SIDE, BOTH, lossyWebp({ width: 800, height: 600 }, false)],
  ['a WebP with see-through pixels: a lossless WebP', { type: 'image/webp', width: 800, height: 600, size: 60_000, hasAlpha: true }, MAX_SIDE, BOTH, losslessWebp({ width: 800, height: 600 }, false)],
  ['a WebP without them: a lossy WebP', { type: 'image/webp', width: 2000, height: 1000, size: 300_000, hasAlpha: false }, MAX_SIDE, BOTH, lossyWebp({ width: 1600, height: 800 }, false)],
  ['an AVIF the browser reads, without see-through pixels: a lossy WebP', { type: 'image/avif', width: 3000, height: 2000, size: 400_000, hasAlpha: false }, MAX_SIDE, BOTH, lossyWebp({ width: 1600, height: 1067 }, false)],
  // A browser whose WebP at quality 1 is not lossless: what has see-through pixels stays a PNG, as before.
  ['lossy only: a see-through PNG over the limit is a PNG again', png(1200, 1200, IMAGE_MAX + 1, true), MAX_SIDE, LOSSY, encodeAs('image/png', { width: 1200, height: 1200 }, false)],
  ['lossy only: a small, light PNG goes as it is', png(800, 600, 300_000, false), MAX_SIDE, LOSSY, ORIGINAL],
  ['lossy only: a photo is a lossy WebP', { type: 'image/jpeg', width: 4032, height: 3024, size: 2_800_000, hasAlpha: false }, MAX_SIDE, LOSSY, lossyWebp({ width: 1600, height: 1200 }, false)],
  // None (Safari, say; or a picture for sharing, which stays a JPEG or a PNG): as before.
  ['none: a photo is a JPEG', { type: 'image/jpeg', width: 4032, height: 3024, size: 2_800_000, hasAlpha: false }, MAX_SIDE, { webp: false, webpLossless: false }, encodeAs('image/jpeg', { width: 1600, height: 1200 }, false)],
  ['lossless alone is not taken as making WebP', { type: 'image/jpeg', width: 800, height: 600, size: 90_000, hasAlpha: false }, MAX_SIDE, { webp: false, webpLossless: true }, encodeAs('image/jpeg', { width: 800, height: 600 }, false)],
];

for (const [what, picture, maxSide, can, plan] of webpCases) {
  test(`uploadPlan with WebP: ${what}`, () => {
    assert.deepEqual(uploadPlan(picture, maxSide, can), plan);
  });
}

test('with WebP too, the pixels are read only when what is sent depends on them', () => {
  for (const can of [BOTH, LOSSY]) {
    for (const [, picture, maxSide] of [...cases, ...webpCases]) {
      if (needsAlpha(picture, maxSide)) continue;
      assert.deepEqual(uploadPlan({ ...picture, hasAlpha: true }, maxSide, can), uploadPlan({ ...picture, hasAlpha: false }, maxSide, can), JSON.stringify([picture, can]));
    }
  }
});

test('a moving PNG (APNG) is planned as before: drawn on a canvas it would keep one frame only', () => {
  assert.deepEqual(uploadPlan({ ...png(800, 600, 300_000, true), animated: true }, MAX_SIDE, BOTH), ORIGINAL);
  assert.deepEqual(uploadPlan({ ...png(2426, 2494, 470_000, true), animated: true }, 600, BOTH), encodeAs('image/png', { width: 584, height: 600 }, false));
  // A PNG's bytes say so: an acTL chunk before its first IDAT.
  const pngChunk = (name, n) => [0, 0, (n >> 8) & 255, n & 255, ...[...name].map((c) => c.charCodeAt(0)), ...new Array(n + 4).fill(1)];
  const sign = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];
  assert.equal(isAnimatedPng(Uint8Array.from([...sign, ...pngChunk('IHDR', 13), ...pngChunk('acTL', 8), ...pngChunk('IDAT', 20)])), true);
  assert.equal(isAnimatedPng(Uint8Array.from([...sign, ...pngChunk('IHDR', 13), ...pngChunk('IDAT', 20), ...pngChunk('acTL', 8)])), false);
  assert.equal(isAnimatedPng(Uint8Array.from([...sign, ...pngChunk('IHDR', 13), ...pngChunk('IDAT', 20)])), false);
  assert.equal(isAnimatedPng(Uint8Array.from([0xff, 0xd8, 0xff])), false);
  assert.equal(isAnimatedPng(Uint8Array.from([...sign, 0, 0, 0xff, 0xff, 0x49, 0x48])), false);
});

test('without saying what the browser can make, the plans are as before', () => {
  for (const [, picture, maxSide, plan] of cases) assert.deepEqual(uploadPlan(picture, maxSide, {}), plan);
});

// A WebP's bytes as a browser writes them: RIFF, its length, WEBP, then chunks (each a name, a length and
// the data, padded to an even length).
const chunk = (name, n) => [...name].map((c) => c.charCodeAt(0)).concat([n & 255, (n >> 8) & 255, 0, 0], new Array(n + (n & 1)).fill(7));
const webpBytes = (...chunks) => {
  const body = [...'WEBP'].map((c) => c.charCodeAt(0)).concat(...chunks);
  return Uint8Array.from([...[...'RIFF'].map((c) => c.charCodeAt(0)), body.length & 255, (body.length >> 8) & 255, 0, 0, ...body]);
};

test('webpKind: lossless (VP8L) or lossy (VP8), alone or after VP8X and a colour profile; else null', () => {
  assert.equal(webpKind(webpBytes(chunk('VP8L', 20))), 'lossless');
  assert.equal(webpKind(webpBytes(chunk('VP8 ', 21))), 'lossy');
  assert.equal(webpKind(webpBytes(chunk('VP8X', 10), chunk('ICCP', 33), chunk('VP8L', 20))), 'lossless');
  assert.equal(webpKind(webpBytes(chunk('VP8X', 10), chunk('ICCP', 33), chunk('ALPH', 9), chunk('VP8 ', 40))), 'lossy');
  // Not a still WebP: an animated one, a PNG (what a browser that cannot make WebP gives), too short, nothing.
  assert.equal(webpKind(webpBytes(chunk('VP8X', 10), chunk('ANIM', 6), chunk('ANMF', 30))), null);
  assert.equal(webpKind(Uint8Array.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0, 0, 0, 0, 0, 0, 0])), null);
  assert.equal(webpKind(Uint8Array.from([0x52, 0x49, 0x46, 0x46])), null);
  assert.equal(webpKind(new Uint8Array(0)), null);
  // A chunk's length running past the end is not read past it.
  assert.equal(webpKind(Uint8Array.from([...webpBytes(chunk('VP8X', 10)).slice(0, 20), 0x56, 0x50, 0x38, 0x4c])), null);
});

test('what the browser can make, from a 2×2 picture made at 0.85 and at 1 (media.md §10.2 の 2)', () => {
  const lossy = { type: 'image/webp', bytes: webpBytes(chunk('VP8X', 10), chunk('ALPH', 9), chunk('VP8 ', 40)) };
  const lossless = { type: 'image/webp', bytes: webpBytes(chunk('VP8X', 10), chunk('VP8L', 20)) };
  const asPng = { type: 'image/png', bytes: Uint8Array.from([0x89, 0x50, 0x4e, 0x47]) };
  assert.deepEqual(webpAbility(lossy, lossless), { webp: true, webpLossless: true });
  assert.deepEqual(webpAbility(lossy, lossy), { webp: true, webpLossless: false });
  assert.deepEqual(webpAbility(asPng, asPng), { webp: false, webpLossless: false });
  assert.deepEqual(webpAbility(null, null), { webp: false, webpLossless: false });
  // A "WebP" whose bytes are not one is not taken.
  assert.deepEqual(webpAbility({ type: 'image/webp', bytes: asPng.bytes }, { type: 'image/webp', bytes: asPng.bytes }), { webp: false, webpLossless: false });
});
