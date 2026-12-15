// What the save state adds about the site (editor-ux.md §3.20): whether what is saved is what the
// public site shows. Apart from the DOM so that node can test it.

/**
 * 'changed' when the page is published and what is saved is not on the site, 'same' when it is,
 * 'never' when the page has never been published, and null where there is no site to compare with
 * (the editor working on a file, not with a server). `moving` and `behind` (a new address, a
 * translation behind its original) are changes the site does not show yet either.
 */
export function liveStateOf({ serverMode, source, publishedSource, moving = false, behind = false }) {
  if (!serverMode) return null;
  if (publishedSource === null || publishedSource === undefined) return 'never';
  return moving || behind || source !== publishedSource ? 'changed' : 'same';
}

/** The words key of each state, or null. */
export const liveStateKey = (state) =>
  ({ changed: 'editor.save-state.live.changed', same: 'editor.save-state.live.same', never: 'editor.save-state.live.never' })[state] ?? null;
