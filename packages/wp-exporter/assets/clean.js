// The export screen's second line (docs/design/classic-theme-import.md §1.4.7): what a measured page must
// not take out of the screen. The server already writes the page as a visitor sees it, without the
// measuring's arguments, at an address that holds no nonce (the frame's mark, used once); what is left is
// a site's script that copies what it can read of the screen (the screen is of the same origin), such as
// the screen's own nonce, into the page. So every string of the page (its words, their parts, every
// attribute) is searched for the needles: as it is, percent-decoded (8 times at most), without its white
// space (base64 cut by line breaks), and its runs of base64 (at each of the 4 places a run can start) and
// of hex decoded, three levels down. An attribute that carries one is dropped, a word taken out (or the
// words, when no single word carries it). The search is bounded: the page has a budget of characters to
// decode (LIMITS.pageWork); past it, a string is still searched as it is and percent-decoded, no deeper.
// Pure functions, no DOM: admin.js uses them, the tests run them in node.

export const LIMITS = { pageWork: 4_000_000, runs: 8, depth: 3, decode: 8 };

// In this site's addresses, the arguments named like a nonce, or the measuring's, are taken out.
const DROP = /^wge_measure$|^wge_frame$|nonce|security/i;

/** A string percent-decoded again and again (LIMITS.decode times at most). */
export function decoded(s) {
  let out = s;
  for (let i = 0; i < LIMITS.decode; i++) {
    try {
      const next = decodeURIComponent(out);
      if (next === out) break;
      out = next;
    } catch {
      break;
    }
  }
  return out;
}

const fromBase64 = (t) => {
  const s = t.replace(/-/g, '+').replace(/_/g, '/').replace(/=+$/, '');
  const fixed = s.length % 4 === 1 ? s.slice(0, -1) : s + '='.repeat((4 - (s.length % 4)) % 4);
  try {
    return atob(fixed);
  } catch {
    return null;
  }
};

const fromHex = (h) => {
  let out = '';
  for (let i = 0; i + 1 < h.length; i += 2) out += String.fromCharCode(parseInt(h.slice(i, i + 2), 16));
  return out;
};

/**
 * Whether a string carries one of the needles (above). budget.left: the characters the page may still
 * decode; spent here.
 */
export function carries(s, needles, budget = { left: Infinity }, depth = 0) {
  if (typeof s !== 'string' || s === '') return false;
  const wanted = needles.filter((n) => typeof n === 'string' && n !== '');
  if (wanted.length === 0) return false;
  const plain = [s, decoded(s)];
  if (plain.some((v) => wanted.some((n) => v.includes(n)))) return true;
  if (depth >= LIMITS.depth || budget.left <= 0) return false;
  const forms = [...new Set([...plain, ...plain.map((v) => v.replace(/\s+/g, ''))])];
  for (const v of forms) {
    let runs = 0;
    for (const m of v.matchAll(/[A-Za-z0-9+/_-]{16,}={0,2}|[0-9a-fA-F]{32,}/g)) {
      if (++runs > LIMITS.runs) break;
      const run = m[0];
      const tries = [];
      for (let skip = 0; skip < 4; skip++) tries.push(() => fromBase64(run.slice(skip)));
      if (/^[0-9a-fA-F]+$/.test(run)) tries.push(() => fromHex(run), () => fromHex(run.slice(1)));
      for (const t of tries) {
        if (budget.left < run.length) return false;
        budget.left -= run.length;
        const text = t();
        if (text !== null && carries(text, wanted, budget, depth + 1)) return true;
      }
    }
  }
  return false;
}

/** Words without what carries a needle: the words that do, or all of them when none alone does. */
function without(text, needles, budget) {
  const kept = text.split(/(\s+)/).filter((w) => !carries(w, needles, budget)).join('').replace(/\s{2,}/g, ' ').trim();
  return carries(kept, needles, budget) ? '' : kept;
}

/**
 * A measured page with what must not leave the screen taken out. where: { needles, origin, admin,
 * login } (this site's origin, the path of its admin screens and of its log-in page); budget: the
 * page's (LIMITS.pageWork when not given).
 */
export function clean(box, { needles, origin, admin, login, budget = { left: LIMITS.pageWork } }) {
  const stack = [box.body];
  while (stack.length > 0) {
    const n = stack.pop();
    if (typeof n.text === 'string' && carries(n.text, needles, budget)) {
      n.text = without(n.text, needles, budget);
      if (n.text === '') delete n.text;
    }
    if (Array.isArray(n.texts)) {
      for (const t of n.texts) if (typeof t.text === 'string' && carries(t.text, needles, budget)) t.text = without(t.text, needles, budget);
      n.texts = n.texts.filter((t) => t.text !== '');
      if (n.texts.length === 0) delete n.texts;
    }
    for (const [name, value] of Object.entries(n.attrs ?? {})) {
      if (carries(value, needles, budget)) delete n.attrs[name];
    }
    for (const name of ['href', 'src']) {
      const value = n.attrs?.[name];
      if (typeof value !== 'string' || value.startsWith('#')) continue;
      let u;
      try {
        u = new URL(value);
      } catch {
        continue;
      }
      if (u.origin !== origin) continue;
      if (u.pathname.startsWith(admin) || u.pathname === login) {
        delete n.attrs[name];
        continue;
      }
      const names = [...new Set([...u.searchParams.keys()].filter((k) => DROP.test(k)))];
      if (names.length > 0) {
        for (const k of names) u.searchParams.delete(k);
        n.attrs[name] = u.href;
      }
    }
    if (n.attrs !== undefined && Object.keys(n.attrs).length === 0) delete n.attrs;
    for (const k of n.kids ?? []) stack.push(k);
  }
  return box;
}
