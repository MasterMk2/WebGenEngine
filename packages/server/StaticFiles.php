<?php
// Files of the editor and the source packages, for router.php (development), Front.php and
// Standalone (EditorFiles). Only the listed types are given out (never .php), and no dot segments or
// hidden files. The editor's words/<language>.json is no file: it is the language's tables put
// together (words()), read in one request (admin-english.md §2.7).

declare(strict_types=1);

namespace WebGenEngine\Server;

final class StaticFiles
{
    public const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'svg' => 'image/svg+xml',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];

    // $root/$relative ("" or a path ending in "/" means its index.html) as [type, content], or null.
    // $more gives out more types there (extension => type), for a caller that serves such files.
    public static function read(string $root, string $relative, array $more = []): ?array
    {
        if (preg_match('#^words/(ja|en)\.json$#D', $relative, $m) === 1 && self::isEditor($root)) {
            $words = self::words($root . '/words/' . $m[1], dirname(__DIR__) . '/source/words/' . $m[1]);
            return $words === null ? null : ['application/json; charset=utf-8', $words];
        }
        if (str_ends_with($relative, '/') || $relative === '') {
            $relative .= 'index.html';
        }
        $type = (self::TYPES + $more)[pathinfo($relative, PATHINFO_EXTENSION)] ?? null;
        if ($type === null || preg_match('#(^|/)\.#', $relative) === 1 || !is_file($root . '/' . $relative)) {
            return null;
        }
        return [$type, (string) file_get_contents($root . '/' . $relative)];
    }

    /**
     * A language's tables of words (words/<language>/<group>.json) as one object, as words.mjs reads
     * them (admin-english.md §2.7): made from the tables each time, never kept as a file, so that it
     * cannot differ from them. A group that is not a JSON object is passed over, as the editor passes
     * over one it cannot read. No folder, or nothing read of it: null. No two groups give one key two values
     * (test-words.php), so their order does not matter. $more: folders whose groups go in after its own
     * (packages/source's, what a source breaks: §36), where there are any.
     */
    public static function words(string $dir, string ...$more): ?string
    {
        $all = self::groups($dir);
        if ($all === []) {
            // Nothing read: not an answer (the editor then reads the groups one by one), never every word lost.
            return null;
        }
        foreach ($more as $other) {
            $all = array_replace($all, self::groups($other));
        }
        // An object even when its keys are 0, 1, 2…
        $text = json_encode((object) $all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($text) ? $text : null;
    }

    /** @return array<string|int, mixed> the words of a folder's groups, each as it is written */
    private static function groups(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        // (Not glob(): a "[" in the folder's own path would be read as a pattern, and nothing found.)
        $files = array_filter(scandir($dir) ?: [], static fn (string $name): bool => str_ends_with($name, '.json') && $name[0] !== '.');
        sort($files, SORT_STRING);
        $all = [];
        foreach ($files as $file) {
            // As objects, so that a word's {one, other} and any empty object stay as they are written.
            $table = json_decode((string) file_get_contents($dir . '/' . $file), false);
            if (!$table instanceof \stdClass) {
                continue;
            }
            foreach ($table as $key => $value) {
                $all[(string) $key] = $value;
            }
        }
        return $all;
    }

    /** Whether $root is the editor's package beside this one (words/<language>.json is its alone). */
    private static function isEditor(string $root): bool
    {
        $root = realpath($root);
        return $root !== false && $root === realpath(dirname(__DIR__) . '/editor');
    }

    // Sends the file, or answers 404.
    public static function send(string $root, string $relative, array $more = []): void
    {
        $file = self::read($root, $relative, $more);
        if ($file === null) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . $file[0]);
        header('Cache-Control: no-store');
        echo $file[1];
    }
}
