<?php
// The words of what a source, a theme or an edit breaks (docs/design/admin-english.md §36): an error keeps
// its word as a key and what fills it (said()), and its message is that word said (text()) in the
// language of whoever set a reader (readWith(): the server's Words.php). With no reader, as a tool or a
// test reads a source, the Japanese of ../words/ja/source-errors.json, read when the first error is made
// and never before: a source with nothing wrong reads no table. The same table serves js/messages.mjs,
// and both make the same key and values for the same error (fixtures/words, by both run-fixtures).

declare(strict_types=1);

namespace WebGenEngine\Source;

final class Messages
{
    private const PLACE = '/\{([A-Za-z][A-Za-z0-9]*)\}/';

    /** @var (\Closure(string, array<string, string|int>): string)|null what says a key with its values as text: the program's around this, or null for own() */
    private static ?\Closure $reader = null;

    /** @var array<string, string>|null the Japanese table, once read */
    private static ?array $japanese = null;

    /**
     * A word as an error keeps it, in the form the server keeps its own (Words::keep()): its key, and
     * what fills its {name}s: text, a number, or a word kept itself.
     *
     * @param array<string, string|int|array{word: string, with: array<string, mixed>}> $values
     * @return array{word: string, with: array<string, mixed>}
     */
    public static function said(string $key, array $values = []): array
    {
        return ['word' => $key, 'with' => $values];
    }

    /**
     * Words are said by $words(key, values) from here on; what said them before comes back (null: own()).
     *
     * @param (\Closure(string, array<string, string|int>): string)|null $words
     */
    public static function readWith(?\Closure $words): ?\Closure
    {
        $before = self::$reader;
        self::$reader = $words;
        return $before;
    }

    /**
     * A word said() kept, as text.
     *
     * @param array{word: string, with: array<string, mixed>} $kept
     */
    public static function text(array $kept): string
    {
        $values = array_map(static fn (mixed $v): mixed => is_array($v) ? self::text($v) : $v, $kept['with']);
        return self::$reader !== null ? (self::$reader)($kept['word'], $values) : self::own($kept['word'], $values);
    }

    /** A problem found, as the program is told it: its words said in its message, its other fields as they are; null for none. */
    public static function told(?array $problem): ?array
    {
        if ($problem === null) {
            return null;
        }
        $message = self::text($problem['words']);
        unset($problem['words']);
        return $problem + ['message' => $message];
    }

    /**
     * Names one after another in a word (「_wge・media」), each text or a word kept.
     *
     * @param list<string|array{word: string, with: array<string, mixed>}> $names
     * @return string|array{word: string, with: array<string, mixed>}
     */
    public static function listed(array $names): string|array
    {
        $rest = array_slice($names, 1);
        return $rest === [] ? $names[0] ?? '' : self::said('source-errors.list', ['first' => $names[0], 'rest' => self::listed($rest)]);
    }

    /** The Japanese word, or its key where the table cannot be read. */
    private static function own(string $key, array $values): string
    {
        self::$japanese ??= json_decode((string) @file_get_contents(__DIR__ . '/../words/ja/source-errors.json'), true) ?? [];
        return preg_replace_callback(self::PLACE, static fn (array $m): string => array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0], self::$japanese[$key] ?? $key);
    }
}
