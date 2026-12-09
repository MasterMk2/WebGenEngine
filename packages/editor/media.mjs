// Sending a picture to the server (POST /api/media, blog.md §11): it is made smaller first, so a
// phone's photo or a large logo does not slow down the pages it is shown on. What is made of which
// picture is decided in media-core.mjs; here it is drawn and encoded. A picture with see-through
// pixels stays a PNG, one without becomes a JPEG, and a GIF goes as it is.
// Shared by the page editor (editor.mjs) and the form for things of data types (entries.mjs), which
// passes an image field's own longer side (data.md §9.14).

import { fitWithin } from './posts-core.mjs';
import { halvings, IMAGE_MAX, keptAsItIs, MAX_SIDE, needsAlpha, pickUpload, uploadName, uploadPlan } from './media-core.mjs';

export { IMAGE_MAX, uploadName };

/** The picture to send for `file`: the file itself, or a smaller PNG or JPEG of it (a Blob). */
export async function imageForUpload(file, maxSide = MAX_SIDE) {
  if (keptAsItIs(file.type)) return file;
  const bitmap = await createImageBitmap(file);
  try {
    const info = { type: file.type, size: file.size, width: bitmap.width, height: bitmap.height };
    const fit = fitWithin(info.width, info.height, maxSide);
    // The picture at the size it would be sent at, drawn once for reading its pixels and encoding it.
    let atFit = null;
    const drawn = (size) => (size.width === fit.width && size.height === fit.height ? (atFit ??= draw(bitmap, fit)) : draw(bitmap, size));
    const hasAlpha = needsAlpha(info, maxSide) && seeThrough(drawn(fit));
    const plan = uploadPlan({ ...info, hasAlpha }, maxSide);
    if (plan.send === 'original') return file;
    return await pickUpload(plan, file, (size) => encode(drawn(size), plan));
  } finally {
    bitmap.close?.();
  }
}

// Drawn smaller half at a time (media-core.mjs halvings), on see-through canvases: what is
// see-through stays so until a JPEG is made of it.
function draw(bitmap, size) {
  let from = bitmap;
  for (const step of halvings({ width: bitmap.width, height: bitmap.height }, size)) {
    const canvas = document.createElement('canvas');
    canvas.width = step.width;
    canvas.height = step.height;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(from, 0, 0, step.width, step.height);
    from = canvas;
  }
  return from;
}

// Whether any pixel is not fully opaque.
function seeThrough(canvas) {
  const { data } = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height);
  for (let i = 3; i < data.length; i += 4) if (data[i] < 255) return true;
  return false;
}

function encode(canvas, plan) {
  if (plan.type === 'image/jpeg') {
    // JPEG has no transparency: what was see-through becomes white, not black.
    const ctx = canvas.getContext('2d');
    ctx.globalCompositeOperation = 'destination-over';
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.globalCompositeOperation = 'source-over';
  }
  return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('encode'))), plan.type, plan.quality ?? undefined));
}

export function base64Of(blob) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '');
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}
