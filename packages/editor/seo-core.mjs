// A page's or a post's title for search results, in the editor's right panel while no block is selected
// (docs/design/wp-import.md §12.9): kept as the server keeps it, and refused as it refuses it
// (Api::seoTitleOk), so that the field says so before it is sent.

export const SEO_TITLE_MAX = 120;

// The characters that turn the writing's direction (U+202A–202E, U+2066–2069) and the control ones.
const REFUSED = /[‪-‮⁦-⁩\u0000-\u001f\u007f]/;

/** The title as the server keeps it: one line (line breaks and tabs typed or pasted are spaces), trimmed. */
export function seoTitleValue(raw) {
  return String(raw ?? '').replace(/\s+/g, ' ').trim();
}

/** What is wrong with a title (as seoTitleValue gives it), or null. Counted in characters, as the server counts them. */
export function seoTitleProblem(value) {
  if ([...value].length > SEO_TITLE_MAX) return `検索結果のタイトルは ${SEO_TITLE_MAX} 文字以内にしてください`;
  if (REFUSED.test(value)) return '検索結果のタイトルに、書字方向を変える文字や表示されない文字は使えません';
  return null;
}

/**
 * The note under the field: what an empty one writes, else how many characters (the site's name is not
 * added). `top`: a site's top page or a translation of it, whose tab shows the site's name alone
 * (rendering.md §5.2; as posts-core's titleHint says it).
 */
export function seoTitleHint(value, { top = false } = {}) {
  const n = [...value].length;
  if (n > 0) return `${n} / ${SEO_TITLE_MAX} 文字（サイトの名前は付けません）`;
  return top ? '空のときは「サイトの名前」になります' : '空のときは「ページのタイトル – サイトの名前」になります';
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
