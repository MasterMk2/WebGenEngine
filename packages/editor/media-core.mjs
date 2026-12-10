// What a picture is made into before it is sent (POST /api/media, docs/design/blog.md §11): the
// decisions only, with no DOM, so node can test them. media.mjs draws and encodes by them.

import { fitWithin } from './posts-core.mjs';

/** The server's limit on a picture (Api::MAX_IMAGE). */
export const IMAGE_MAX = 2_500_000;
/** An opaque picture heavier than this is made a JPEG even when it is small enough. */
export const RECODE_OVER = 1_000_000;
/** The longer side a picture is made at most: an Image block's, and an image field's without its own. */
export const MAX_SIDE = 1600;
/** The longest a data type's image field may ask for (data.md §9.14), as Data.php takes it. */
export const MAX_SIDE_MIN = 160;
export const MAX_SIDE_MAX = 4000;
export const JPEG_QUALITY = 0.85;
/** When what was made is still over the limit: this much smaller each time, at most this often. */
const STEP = 0.75;
const STEPS = 4;

/**
 * The name a file is uploaded with ("name" of POST /api/media, media.md §2.2): its own name as the
 * computer gave it, composed (a Mac gives "が" as two characters), so that the list finds it by the
 * name typed. The server keeps what follows the last / or \, in one line.
 */
export const uploadName = (file) => String(file?.name ?? '').normalize('NFC');

/** A GIF goes as it is, so that one that moves keeps moving (and over the limit, is refused). */
export const keptAsItIs = (type) => type === 'image/gif';

/**
 * Whether what is sent depends on the picture having see-through pixels, so they need to be read:
 * not for a GIF (sent as it is) nor a JPEG (which has none), nor for a PNG that is sent as it is
 * either way (small enough and light enough).
 */
export function needsAlpha({ type, size, width, height }, maxSide = MAX_SIDE) {
  if (keptAsItIs(type) || type === 'image/jpeg') return false;
  return !(type === 'image/png' && !over(width, height, maxSide) && size <= RECODE_OVER);
}

/**
 * What to send for a picture: `{ send: 'original' }`, or `{ send: 'encode', type, quality, sizes,
 * orOriginal }` — encode it as `type` at the first of `sizes` (the next ones, each smaller, when the
 * last was over the server's limit), and send the original instead when `orOriginal` and what was
 * made is no lighter.
 *
 * `type` and `size` are the file's, `width` and `height` the picture's, `hasAlpha` whether a pixel
 * is not fully opaque (never, for a JPEG). Only a PNG may go as it is: a JPEG or a WebP may say where
 * it was taken (Exif), which drawing it again leaves out. And only one within `maxSide`, so the
 * longer side is never over it: a browser decodes a PNG at its full size however small it is shown,
 * so a page of many large logos may be slow even when their files are light (not measured). What is
 * made may then be heavier than the original (blog.md §11).
 */
export function uploadPlan({ type, size, width, height, hasAlpha }, maxSide = MAX_SIDE) {
  if (keptAsItIs(type)) return { send: 'original' };
  const alpha = hasAlpha === true && type !== 'image/jpeg';
  const sendable = type === 'image/png' && size <= IMAGE_MAX && !over(width, height, maxSide);
  if (sendable && (alpha || size <= RECODE_OVER)) return { send: 'original' };
  return {
    send: 'encode',
    // A JPEG has no transparency: what is see-through would become white, so such a picture stays a PNG.
    type: alpha ? 'image/png' : 'image/jpeg',
    quality: alpha ? null : JPEG_QUALITY,
    sizes: smallerSizes(fitWithin(width, height, maxSide)),
    orOriginal: sendable,
  };
}

/** The size to make a picture at, then the ones to try when that is still too heavy. */
export function smallerSizes(first) {
  const sizes = [first];
  for (let i = 1; i <= STEPS; i++) {
    const scale = STEP ** i;
    sizes.push({ width: Math.max(1, Math.round(first.width * scale)), height: Math.max(1, Math.round(first.height * scale)) });
  }
  return sizes;
}

/**
 * What to send, by a plan to encode (uploadPlan): `encode(size)` makes the picture at a size and
 * gives it (a Blob; anything with a `size`). The original when the plan lets it and what was made is
 * no lighter; else the first made that is within the server's limit; else the last made, which the
 * caller refuses as too large.
 */
export async function pickUpload(plan, original, encode) {
  let made = null;
  for (const size of plan.sizes) {
    made = await encode(size);
    if (plan.orOriginal && original.size <= made.size) return original;
    if (made.size <= IMAGE_MAX) return made;
  }
  return made;
}

/**
 * The sizes to draw at on the way from a picture's own size down to `to`: halving while it is more
 * than twice as large, then `to`. A thin line (a logo's) breaks up less than when drawn in one step.
 */
export function halvings(from, to) {
  const sizes = [];
  let { width, height } = from;
  while (width > to.width * 2 && height > to.height * 2) {
    width = Math.round(width / 2);
    height = Math.round(height / 2);
    sizes.push({ width, height });
  }
  sizes.push({ width: to.width, height: to.height });
  return sizes;
}

function over(width, height, maxSide) {
  return Math.max(width, height) > maxSide;
}

// ------------------------------------------------------------ an Image block's own size (media.md §4.5)

/** The most an Image block's width and height may be (schema.json: 1 to 20000). */
const SIZE_MAX = 20000;

/**
 * A picture's own size as an Image block writes it ({ width, height } as the source's words), from
 * what the server read (POST /api/media) or the browser loaded (naturalWidth); null when either is not
 * a size there (none, 0 for a picture not loaded, or beyond the source's range).
 */
export function imageSizeProps(width, height) {
  const ok = (v) => Number.isInteger(v) && v >= 1 && v <= SIZE_MAX;
  return ok(width) && ok(height) ? { width: String(width), height: String(height) } : null;
}

/** An Image block's own size in words ("800 × 450 px"), or null when it has not both. */
export function imageSizeWords(props) {
  return typeof props?.width === 'string' && typeof props?.height === 'string' ? `${props.width} × ${props.height} px` : null;
}
