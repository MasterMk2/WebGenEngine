// The editor's look (docs/design/admin-look.md): automatic (the device's), light or dark, chosen on the
// account's screen and kept on this browser (localStorage), not on the server: a look belongs to a
// device as much as to a person (a phone dark at night, a desktop light). look-boot.js puts it on each
// page before it is drawn, with the same key and values.

export const LOOK_KEY = 'wge-look';
export const LOOKS = ['auto', 'light', 'dark'];

const storageOf = (storage) => {
  try {
    return storage ?? globalThis.localStorage ?? null;
  } catch {
    return null;
  }
};

/** The look chosen on this browser: 'light', 'dark', or 'auto' (none chosen, or storage refused). */
export function readLook(storage) {
  try {
    const value = storageOf(storage)?.getItem(LOOK_KEY);
    return value === 'light' || value === 'dark' ? value : 'auto';
  } catch {
    return 'auto';
  }
}

/** Puts a look on the page now: data-look for light and dark, none for automatic (as look-boot.js). */
export function applyLook(choice, root = globalThis.document?.documentElement) {
  if (!root) return;
  if (choice === 'light' || choice === 'dark') root.setAttribute('data-look', choice);
  else root.removeAttribute('data-look');
}

/**
 * Keeps a look on this browser and puts it on the page. True when kept; false when the browser refused
 * its storage (the page still takes it, until it is left).
 */
export function keepLook(choice, { storage, root } = {}) {
  const look = LOOKS.includes(choice) ? choice : 'auto';
  applyLook(look, root);
  try {
    const s = storageOf(storage);
    if (s === null) return false;
    if (look === 'auto') s.removeItem(LOOK_KEY);
    else s.setItem(LOOK_KEY, look);
    return true;
  } catch {
    return false;
  }
}
