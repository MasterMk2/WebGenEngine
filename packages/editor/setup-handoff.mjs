// The setup passphrase the installer hands over in the same tab (docs/design/installer.md §10): kept
// in sessionStorage with the time it was put there, and taken only within minutes of it, so a value
// left behind (the tab kept open, another page of the same origin opened in it) is not used later.

export const HAND_OVER_KEY = 'wge-setup-passphrase';
export const HAND_OVER_MINUTES = 10;

/** The passphrase in what the installer put, if it is one and fresh enough at $now (ms); else null. */
export function handedPassphrase(raw, now) {
  let value;
  try {
    value = JSON.parse(raw ?? '');
  } catch {
    return null;
  }
  if (value === null || typeof value !== 'object' || typeof value.passphrase !== 'string' || typeof value.at !== 'number') {
    return null;
  }
  const age = now - value.at;
  return value.passphrase !== '' && age >= -60_000 && age <= HAND_OVER_MINUTES * 60_000 ? value.passphrase : null;
}
