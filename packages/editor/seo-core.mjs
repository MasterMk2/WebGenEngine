// A page's or a post's title for search results, in the editor's right panel while no block is selected
// (docs/design/wp-import.md §12.9): kept as the server keeps it, and refused as it refuses it
// (Api::seoTitleOk), so that the field says so before it is sent.

import { words } from './words.mjs';

export const SEO_TITLE_MAX = 120;

// The characters that turn the writing's direction (U+202A–202E, U+2066–2069) and the control ones.
const REFUSED = /[‪-‮⁦-⁩\u0000-\u001f\u007f]/;

/** The title as the server keeps it: one line (line breaks and tabs typed or pasted are spaces), trimmed. */
export function seoTitleValue(raw) {
  return String(raw ?? '').replace(/\s+/g, ' ').trim();
}

/** What is wrong with a title (as seoTitleValue gives it), or null. Counted in characters, as the server counts them. */
export function seoTitleProblem(value) {
  if ([...value].length > SEO_TITLE_MAX) return words('seo.problem.too-long', { max: SEO_TITLE_MAX });
  if (REFUSED.test(value)) return words('seo.problem.bad-chars');
  return null;
}

/**
 * The note under the field: what an empty one writes, else how many characters (the site's name is not
 * added). `top`: a site's top page or a translation of it, whose tab shows the site's name alone
 * (rendering.md §5.2; as posts-core's titleHint says it).
 */
export function seoTitleHint(value, { top = false } = {}) {
  const n = [...value].length;
  if (n > 0) return words('seo.hint.count', { count: n, max: SEO_TITLE_MAX });
  return words(top ? 'seo.hint.empty-top' : 'seo.hint.empty-page');
}

/**
 * What of the title for search results and noindex goes with a save of a page's names (POST …/meta):
 * only what was changed in this tab since it read them (`read`, as the server last gave them), so a
 * tab opened before does not put back what another changed meanwhile (the review of #253, I3; the
 * server keeps a key left out). `now` is what the panel has: the title as typed, noindex as ticked. A
 * title the server would refuse is left out (it keeps its own; the field says why).
 */
/**
 * After a save of a page's names the server answered (#267): `read`, what it keeps now (its `meta`; none
 * is empty and false), becomes what the next save compares with (seoChanges); `show`, what the fields
 * show: the server's where a field still has what was sent (`sent`, the panel's values when the save
 * was sent), else what it has now (`now`: typed or ticked while the save was on its way, kept, and
 * sent with the next save as a change).
 */
export function seoAfterSave(sent, answer, now) {
  const read = { seoTitle: typeof answer?.seoTitle === 'string' ? answer.seoTitle : '', noindex: answer?.noindex === true };
  return {
    read,
    show: {
      seoTitle: seoTitleValue(now.seoTitle) === seoTitleValue(sent.seoTitle) ? read.seoTitle : now.seoTitle,
      noindex: now.noindex === sent.noindex ? read.noindex : now.noindex,
    },
  };
}

export function seoChanges(now, read) {
  const out = {};
  const title = seoTitleValue(now.seoTitle);
  if (title !== seoTitleValue(read.seoTitle) && seoTitleProblem(title) === null) out.seoTitle = title;
  if (now.noindex !== read.noindex) out.noindex = now.noindex;
  return out;
}

/**
 * The right panel's two, save by save (the night's e2e, 2026-12-12; docs/design/e2e-checks.md §1.4 の 1):
 * `body(fields)` gives what goes with one save (`changes`) and that save's own mark (the fields as they
 * were sent); `saved(answer, mark, fields)` takes that save's answer with its own mark, and gives what
 * the fields show. Each answer is compared with what its own save sent, never with a later save's:
 * before, one `sent` for the panel was overwritten by a second save sent before the first answered, and
 * the first answer then unticked "not shown" (kept by the server), and the next save turned it off.
 * `meta` is the page's as the server gave it when the editor read it.
 */
export function seoState(meta) {
  let read = { seoTitle: typeof meta?.seoTitle === 'string' ? meta.seoTitle : '', noindex: meta?.noindex === true };
  return {
    body(fields) {
      const sent = { seoTitle: fields.seoTitle, noindex: fields.noindex };
      return { changes: seoChanges(sent, read), sent };
    },
    saved(answer, mark, fields) {
      const after = seoAfterSave(mark.sent, answer, fields);
      read = after.read;
      return after.show;
    },
  };
}

/**
 * The two as the request to publish tells them (review.mjs's window, review-core's askSearchNote): from
 * the right panel's fields (`fields`: the title as typed, noindex as ticked), as each save's answer has
 * set them (seoState's saved). Read from the panel that keeps them, never from the document by id: while
 * a block's settings take the right panel, the fields are out of the document (editor-ids.test.mjs). Not
 * the page's names as the editor read them either: a save since changes what the server keeps.
 */
export function seoAsked(fields) {
  return { seoTitle: seoTitleValue(fields.seoTitle), noindex: fields.noindex === true };
}

/**
 * Jobs run one at a time, each after the one before it ends (resolved or not), in the order given: the
 * saves of a page's names (POST …/meta), so the server takes them in the order they were made and each
 * is made from what the one before it left (seoState's read). Gives a function taking a job (a function
 * returning a promise) and returning the job's own promise.
 */
export function oneAtATime() {
  let last = Promise.resolve();
  return (job) => {
    const run = last.then(job, job);
    last = run.catch(() => {});
    return run;
  };
}
