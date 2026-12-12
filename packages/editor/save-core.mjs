// What the editor does about a save that failed once the text is back to the one saved (editor.mjs's
// saveDraft): kept apart from the screen so that node tests it.

/**
 * The text is back to the one saved after a save failed ($failed: the editor's saving.failed, $closed:
 * the words of a refusal for what the text held). 'none': nothing failed. 'clear': what was refused
 * waits no more (the text that held it is gone). 'keep': a refusal of who saves (signed out, deleted)
 * or of the front (blocked) is still said. 'ask': the result is not known (no answer came: the request
 * may have been saved, its answer lost), so the draft on the server is read first (lostSaveFound).
 */
export function backToSaved(failed, closed = null) {
  if (failed === null || failed === undefined) return 'none';
  if (failed === 'network') return 'ask';
  if (failed === 'refused') return closed !== null ? 'clear' : 'keep';
  if (failed === 'blocked') return 'keep';
  return 'clear';
}

/**
 * After 'ask': the draft the server has now ($draft: {revision, source}, or null when it could not be
 * read) against the revision this screen last saved ($revision) and the text whose answer was lost
 * ($lost). 'retry': not read, asked again later. 'clear': nothing was saved since (the failure said no
 * more). 'adopt': the text sent was saved after all: its revision taken as saved, and the text now saved
 * over it. 'conflict': another's draft is there: saved from the revision known, which the server
 * answers as a conflict, said as one (the review of #224, low 2).
 */
export function lostSaveFound(draft, revision, lost = null) {
  if (!draft || !Number.isInteger(draft.revision)) return 'retry';
  if (draft.revision === revision) return 'clear';
  return typeof lost === 'string' && draft.source === lost ? 'adopt' : 'conflict';
}
