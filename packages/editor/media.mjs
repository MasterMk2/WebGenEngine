// Sending a picture to the server (POST /api/media, blog.md): a photo is made smaller first
// (1600 px, JPEG), so a phone's picture fits; a small PNG (a logo) and a GIF go as they are.
// Shared by the page editor (editor.mjs) and the form for things of data types (entries.mjs).

import { fitWithin } from './posts-core.mjs';

export const IMAGE_MAX = 2_500_000;

export async function imageForUpload(file) {
  if (file.type === 'image/gif' || (file.type === 'image/png' && file.size <= 1_000_000)) return file;
  const bitmap = await createImageBitmap(file);
  const { width, height } = fitWithin(bitmap.width, bitmap.height, 1600);
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  const ctx = canvas.getContext('2d');
  // JPEG has no transparency: what was transparent becomes white, not black.
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, width, height);
  ctx.drawImage(bitmap, 0, 0, width, height);
  bitmap.close?.();
  return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('encode'))), 'image/jpeg', 0.85));
}

export function base64Of(blob) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '');
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}
