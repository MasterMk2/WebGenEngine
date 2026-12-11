// The previews of the screen 「WordPress からインポート」, without the DOM: a block theme's header and
// footer (theme-parts.mjs, theme-import.md §11) and a classic theme's pages (classic-import.mjs,
// classic-theme-import.md §3.8). What they show is WebGenEngine's own drawing of sources converted from
// someone else's theme; their frame is sandboxed as every other preview of the editor (no script runs
// in it; its own origin kept, so that the screen sizes it to its height), and its document starts with a
// CSP of its own: nothing is loaded but this site's own pictures (the placeholder photo), styles inline
// (the review of E3a: M1, and its information 2).

export const PREVIEW_SANDBOX = 'allow-same-origin';
export const PREVIEW_CSP = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'";
const PREVIEW_HEAD = `<!doctype html><html lang="ja"><head><meta http-equiv="Content-Security-Policy" content="${PREVIEW_CSP}">`;
// The previews' own lines: the note in place of a page's body.
const PREVIEW_CSS = '.wge-edit-raw { padding: 12px; border: 1px dashed currentColor; font: 12px ui-monospace, monospace; opacity: 0.7; } .wpi-preview-main { padding: 24px 16px; color: #6b6b6b; font: 14px/1.6 system-ui, sans-serif; text-align: center; border-block: 1px dashed #c8c8c8; margin: 0; }';
const escapeHtml = (s) => String(s).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);

/** A preview's document when it could not be drawn: the words, as text. */
export const previewFailed = (words) => `${PREVIEW_HEAD}</head><body style="font: 14px/1.6 system-ui, sans-serif; padding: 12px">${escapeHtml(words)}</body></html>`;

/**
 * A preview's document (its srcdoc): the CSP first in its head, then the stylesheet, the header, the
 * page's body (a source, or the note as text) and the footer. parts: { header, main, footer } (sources
 * or null) and note; fragment(source) draws a source (the renderer's, inert); stylesheet the renderer's.
 */
export function previewDocument(parts, { fragment, stylesheet }) {
  const block = (tag, cls, src) => (src === null ? '' : `<${tag} class="${cls}">\n${fragment(src)}</${tag}>`);
  const main = parts.main !== null ? `<main class="wge-page">\n${fragment(parts.main)}</main>` : `<main class="wge-page"><p class="wpi-preview-main">${escapeHtml(parts.note)}</p></main>`;
  return [
    `${PREVIEW_HEAD}<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">`,
    `<style>${stylesheet}${PREVIEW_CSS}</style></head><body>`,
    block('header', 'wge-site-header', parts.header),
    main,
    block('footer', 'wge-site-footer', parts.footer),
    '</body></html>',
  ].join('\n');
}
