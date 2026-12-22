// The words of what a source, a theme or an edit breaks (docs/design/admin-english.md §36): an error keeps
// its word as a key and what fills it (said()), and its message is that word said (textOf()) in the
// language of whoever set a reader (readWith(): the editor's words.mjs). With no reader, as a tool or a
// test reads a source, the Japanese of ../words/ja/source-errors.json, read when the first error is made
// and never before: a source with nothing wrong reads no table. The same table serves php/Messages.php,
// and both make the same key and values for the same error (fixtures/words, by both run-fixtures).

const PLACE = /\{([A-Za-z][A-Za-z0-9]*)\}/g;

/** What says a key with its values as text: the program's around this, or null for own(). */
let reader = null;
/** The Japanese table, once read. */
let japanese = null;

/**
 * A word as an error keeps it, in the form the server keeps its own (Words::keep): its key, and what
 * fills its {name}s: text, a number, or a word kept itself.
 */
export const said = (key, values = {}) => ({ word: key, with: values });

/** Words are said by $words(key, values) from here on; what said them before comes back (null: own()). */
export function readWith(words) {
  const before = reader;
  reader = words;
  return before;
}

/** A word said() kept, as text. */
export function textOf(kept) {
  const values = {};
  for (const [name, value] of Object.entries(kept.with)) values[name] = value !== null && typeof value === 'object' ? textOf(value) : value;
  return (reader ?? own)(kept.word, values);
}

/** A problem found, as the program is told it: its words said in its message, its other fields as they are; null for none. */
export function told(problem) {
  if (problem === null) return null;
  const { words, ...rest } = problem;
  return { ...rest, message: textOf(words) };
}

/** Names one after another in a word (「_wge・media」), each text or a word kept. */
export function listed(names) {
  const [first = '', ...rest] = names;
  return rest.length === 0 ? first : said('source-errors.list', { first, rest: listed(rest) });
}

// The Japanese word, or its key where the table cannot be read (a browser that set no reader).
function own(key, values) {
  if (japanese === null) {
    const fs = globalThis.process?.getBuiltinModule?.('node:fs');
    japanese = fs ? JSON.parse(fs.readFileSync(new URL('../words/ja/source-errors.json', import.meta.url), 'utf8')) : {};
  }
  const text = Object.hasOwn(japanese, key) ? japanese[key] : key;
  return text.replace(PLACE, (whole, name) => (Object.hasOwn(values, name) ? String(values[name]) : whole));
}
