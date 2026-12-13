// Setting up, the parts without a page (docs/design/operations.md §1.3).

import { cronWords } from './operations-core.mjs';

/**
 * Where the second step, required here, set up for the first time leads (C13): on with setting up,
 * to cron's first run (requirements R7), for an admin while cron has never run ('cron'); else the
 * home, as before ('home'). `cron` is the answer of GET /api/cron (null when not asked).
 */
export function afterEnroll(account, cron) {
  const admin = Array.isArray(account?.can) && account.can.includes('admin');
  if (!admin || cron?.ok !== true) return 'home';
  return cronWords(cron).kind === 'never' ? 'cron' : 'home';
}

/**
 * Setting up gone on to cron's first run, on the account page (C13): `draw` loads the cron panel and
 * draws it. When that throws (the panel's module not loaded: the network gone, a front that passes the
 * editor's files one by one), `home` is taken, as when cron's state is not read (afterEnroll), so that the
 * page is not left with the panel's heading over nothing. Which was taken: 'cron' or 'home'.
 */
export async function cronOrHome(draw, home) {
  try {
    await draw();
    return 'cron';
  } catch {
    home();
    return 'home';
  }
}
