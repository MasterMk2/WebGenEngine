<?php
// ACF's values (Advanced Custom Fields) taken in with a WordPress export (docs/design/wp-plugin-data.md
// §9.6, §9.11; D3b): what the browser's core (acf-core.mjs) planned is sent with the export as "acf"
// (its importData) and read again here as the sender's. The values are read from the export's postmeta,
// each as WordPress reads one (PhpSerialized::readMeta) and converted at once as the core converts it
// (AcfValue: its convertValue written again, both held to packages/source/fixtures/acf/values.json),
// then let go. Of the custom post types' items, things of the site's data types are made, as drafts;
// at the end of a post's or a page's draft, a table of its values; at a type's old list's address, a
// page that lists its things. Nothing of a value is written in a report, a record or a log: codes,
// names and pictures' addresses only.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\SourceFormat;

require_once __DIR__ . '/Words.php';

/**
 * A value of ACF made a field's value: acf-core.mjs's convertValue (and its htmlToText), written
 * again. Where PHP and JavaScript differ unless written alike, this writes as JavaScript does: its
 * trim (Unicode's spaces too) and its numbers as words (1.0 is "1", -0 is "0").
 */
final class AcfValue
{
    /** Items of one value used at most, and one value's length read at most (acf-core.mjs LIMITS.list, raw). */
    public const LIST = 200;
    public const RAW = 100_000;
    private const INT_MAX = 1_000_000_000;
    private const MAX_URL = 2_000;
    private const LABEL = 40;
    /** As Data.php's (data-core.mjs's) address of a url field. */
    private const URL = '#^(?:https?://[^ "<>\\\\\x00-\x1f\x7f]+|/(?!/)[^ "<>\\\\\x00-\x1f\x7f]*)$#D';
    /** A thing's own name (Data.php's KEY). */
    private const KEY = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    /** What JavaScript's trim() takes away (ECMAScript's WhiteSpace and LineTerminator). */
    private const SPACE = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';
    /** What turns or hides the words around it (classic-theme-core.mjs's SPOOF and HIDDEN, as Plugins'). */
    private const SPOOF = '/[\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}\x{FFF9}-\x{FFFB}]/u';
    private const HIDDEN = '/[\p{Cf}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{180B}-\x{180D}\x{180F}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{17B4}\x{17B5}]/u';
    private const BLOCKS = ['p' => 1, 'div' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'blockquote' => 1, 'pre' => 1, 'ul' => 1, 'ol' => 1, 'table' => 1, 'section' => 1, 'article' => 1, 'header' => 1, 'footer' => 1, 'figure' => 1, 'hr' => 1, 'dl' => 1, 'address' => 1];
    private const LINES = ['br' => 1, 'li' => 1, 'tr' => 1, 'dt' => 1, 'dd' => 1, 'figcaption' => 1, 'caption' => 1];
    private const NAMED = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => ' ', '#39' => "'"];
    /** The "how"s whose value is read as a list of items. */
    private const MANY = ['choices', 'posts', 'terms', 'select', 'tax'];

    /** A value's note, by its key (the words are acf-core.mjs's acf.value.*), after the thing and the field; "invalid" is the server's own. */
    public const NOTES = [
        'cut' => 'import-data.value.cut',
        'not-int' => 'import-data.value.not-int',
        'not-url' => 'import-data.value.not-url',
        'not-choice' => 'import-data.value.not-choice',
        'missing' => 'import-data.value.missing',
        'elsewhere' => 'import-data.value.elsewhere',
        'old-address' => 'import-data.value.old-address',
        'unread' => 'import-data.value.unread',
        'as-is' => 'import-data.value.as-is',
        'image' => 'import-data.value.image',
        'invalid' => 'import-data.value.invalid',
    ];

    /**
     * A value read from WordPress (after PHP's serialized form is read: a string, a number, a boolean,
     * null or an array) as the value of $spec's field: {value, notes: [{code, url?}]}, as convertValue.
     * $ctx: what is known of the export's items, by their ids: {posts: {id: {title, type, key?}},
     * attachments: {id: url}, terms: {id: name}}.
     *
     * @return array{value: string|int, notes: list<array{code: string, url?: string}>}
     */
    public static function convert(array $spec, mixed $raw, array $ctx = []): array
    {
        $notes = [];
        if ($raw === null || $raw === '' || ($raw === false && ($spec['how'] ?? null) !== 'bool')) {
            return ['value' => '', 'notes' => []];
        }
        // A string's length as JavaScript counts it (UTF-16): never more than its bytes.
        if (is_string($raw) && strlen($raw) > self::RAW && intdiv(strlen((string) mb_convert_encoding($raw, 'UTF-16LE', 'UTF-8')), 2) > self::RAW) {
            return ['value' => '', 'notes' => [['code' => 'unread']]];
        }
        $how = $spec['how'] ?? null;
        $posts = is_array($ctx['posts'] ?? null) ? $ctx['posts'] : [];
        $files = is_array($ctx['attachments'] ?? null) ? $ctx['attachments'] : [];
        $terms = is_array($ctx['terms'] ?? null) ? $ctx['terms'] : [];
        // The ids of the export's other WXR files (content/links.json: id => type): a value pointing there
        // is said as such, not as missing (classic-theme-import.md §3.12, 3). Not moved: its title is not here.
        $elsewhere = is_array($ctx['elsewhere'] ?? null) ? $ctx['elsewhere'] : [];
        $notHere = static fn (?string $id): array => ['code' => $id !== null && array_key_exists($id, $elsewhere) && !array_key_exists($id, $posts) ? 'elsewhere' : 'missing'];
        $one = self::scalar($raw);
        if ($one === null && !in_array($how, self::MANY, true) && !in_array($how, ['link', 'map', 'bool'], true)) {
            return ['value' => '', 'notes' => [['code' => 'unread']]];
        }
        $unread = static fn (array $notes): array => ['value' => '', 'notes' => [...$notes, ['code' => 'unread']]];
        switch ($how) {
            case 'title':
            case 'text':
            case 'email':
            case 'color':
            case 'longtext':
                $s = $one;
                break;
            case 'other':
                $s = self::labelIn(self::labelsOf($spec), $one);
                break;
            case 'html':
            case 'body':
                $s = self::htmlToText($one);
                break;
            case 'number':
                $t = self::trim($one);
                if (($spec['kind'] ?? null) === 'int') {
                    if (preg_match('/^[-+]?[0-9]{1,10}$/D', $t) !== 1 || abs((int) $t) > self::INT_MAX) {
                        return ['value' => '', 'notes' => [['code' => 'not-int']]];
                    }
                    return ['value' => (int) $t, 'notes' => []];
                }
                $s = $t;
                break;
            case 'url':
            case 'file':
            case 'link':
                if ($how === 'link') {
                    $s = self::isObject($raw) ? self::scalar($raw['url'] ?? null) : $one;
                } elseif ($how === 'file' && self::idOf($raw) !== null) {
                    $id = self::idOf($raw);
                    $s = array_key_exists($id, $files) ? self::scalar($files[$id]) : null;
                    if ($s === null) {
                        return ['value' => '', 'notes' => [$notHere($id)]];
                    }
                } else {
                    $s = $one;
                }
                if ($s === null) {
                    return $unread([]);
                }
                $s = self::trim($s);
                break;
            case 'image':
            case 'thumbnail':
                $id = self::idOf($raw);
                $url = $id !== null && array_key_exists($id, $files) ? self::scalar($files[$id]) : null;
                return ['value' => '', 'notes' => [$url !== null ? ['code' => 'image', 'url' => $url] : ['code' => 'image']]];
            case 'select':
            case 'choices':
                $labels = self::labelsOf($spec);
                $s = implode('、', array_map(static fn (string $k): string => self::labelIn($labels, $k), self::listOf($raw, $notes)));
                break;
            case 'bool':
                if ($raw === true || $one === '1') {
                    $s = (string) ($spec['on'] ?? '');
                } elseif ($raw === false || $one === '0') {
                    $s = (string) ($spec['off'] ?? '');
                } else {
                    return $unread([]);
                }
                break;
            case 'date':
                $t = self::trim($one);
                if (preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})$/D', $t, $m) === 1) {
                    $s = "{$m[1]}-{$m[2]}-{$m[3]}";
                } elseif (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $t) === 1) {
                    $s = $t;
                } else {
                    $notes[] = ['code' => 'as-is'];
                    $s = $t;
                }
                break;
            case 'datetime':
                $t = self::trim($one);
                if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([0-9]{2}):([0-9]{2})(?::[0-9]{2})?$/D', $t, $m) === 1) {
                    $s = "{$m[1]} {$m[2]}:{$m[3]}";
                } else {
                    $notes[] = ['code' => 'as-is'];
                    $s = $t;
                }
                break;
            case 'time':
                $t = self::trim($one);
                if (preg_match('/^([0-9]{2}):([0-9]{2})(?::[0-9]{2})?$/D', $t, $m) === 1) {
                    $s = "{$m[1]}:{$m[2]}";
                } else {
                    $notes[] = ['code' => 'as-is'];
                    $s = $t;
                }
                break;
            case 'post':
                $items = is_array($raw) ? self::listOf($raw, $notes) : [$one];
                $id = count($items) === 1 ? self::idOf($items[0]) : null;
                $post = $id !== null && array_key_exists($id, $posts) && self::isObject($posts[$id]) ? $posts[$id] : null;
                if (($spec['kind'] ?? null) === 'ref') {
                    $key = $post !== null && ($post['type'] ?? null) === ($spec['target'] ?? null) && is_string($post['key'] ?? null) && self::isKeyOf((string) ($spec['to'] ?? ''), $post['key']) ? $post['key'] : null;
                    if ($key === null) {
                        return ['value' => '', 'notes' => [...$notes, $notHere($id)]];
                    }
                    return ['value' => $key, 'notes' => $notes];
                }
                if ($post !== null && self::scalar($post['title'] ?? null) !== null) {
                    $s = self::scalar($post['title']);
                } elseif ($id === null && count($items) === 1) {
                    // An address (a page link to a list, say): where the import put it; one of the old site
                    // where nothing was taken in is kept, and said (classic-theme-import.md §3.12, 4).
                    $s = $items[0];
                    $to = ($ctx['linkTo'] ?? null) instanceof \Closure && preg_match('#^https?://#i', self::trim($s)) === 1 ? $ctx['linkTo'](self::trim($s)) : null;
                    if (is_string($to)) {
                        $s = $to;
                    } elseif ($to === false) {
                        $notes[] = ['code' => 'old-address'];
                    }
                } else {
                    return ['value' => '', 'notes' => [...$notes, $notHere($id)]];
                }
                break;
            case 'posts':
            case 'terms':
                $found = [];
                $away = [];
                foreach (self::listOf($raw, $notes) as $item) {
                    $id = self::idOf($item);
                    $name = $how === 'posts'
                        ? ($id !== null && array_key_exists($id, $posts) && self::isObject($posts[$id]) ? self::scalar($posts[$id]['title'] ?? null) : null)
                        : ($id !== null && array_key_exists($id, $terms) ? self::scalar($terms[$id]) : null);
                    if ($name === null) {
                        $away[$how === 'posts' ? $notHere($id)['code'] : 'missing'] = true;
                    } else {
                        $found[] = $name;
                    }
                }
                foreach (['elsewhere', 'missing'] as $code) {
                    if (isset($away[$code])) {
                        $notes[] = ['code' => $code];
                    }
                }
                $s = implode('、', $found);
                break;
            case 'tax':
                $s = implode('、', self::listOf($raw, $notes));
                break;
            case 'map':
                $s = self::isObject($raw) ? self::scalar($raw['address'] ?? null) : $one;
                if ($s === null) {
                    return $unread($notes);
                }
                break;
            default:
                return $unread($notes);
        }
        $value = self::fit($spec, (string) $s, $notes);
        return ['value' => $value, 'notes' => $notes];
    }

    /** A value made by convert's "how" fitted to the field's kind. */
    private static function fit(array $spec, string $s, array &$notes): string
    {
        if ($s === '') {
            return '';
        }
        switch ($spec['kind'] ?? null) {
            case 'choice':
                $ignored = [];
                // The words as the core makes the choices' (plain: a taxonomy's term named with marks
                // that turn or hide words, or 「」, is the choice made of it; the review of D3c, low-2).
                $v = self::plain(self::textValue($s, 'text', self::LABEL + 1, $ignored));
                if (is_array($spec['values'] ?? null) && in_array($v, $spec['values'], true)) {
                    return $v;
                }
                $notes[] = ['code' => 'not-choice'];
                return '';
            case 'url':
                if (mb_strlen($s) <= self::MAX_URL && preg_match(self::URL, $s) === 1) {
                    return $s;
                }
                $notes[] = ['code' => 'not-url'];
                return '';
            case 'longtext':
                return self::textValue($s, 'longtext', is_int($spec['max'] ?? null) ? $spec['max'] : 5_000, $notes);
            case 'text':
                return self::textValue($s, 'text', is_int($spec['max'] ?? null) ? $spec['max'] : 500, $notes);
            default:
                $notes[] = ['code' => 'unread'];
                return '';
        }
    }

    /**
     * A value for a text field (one line): controls (tabs and line ends too) as spaces, trimmed, at
     * most $max characters (code points). A longtext's keeps its lines (\r\n and \r as \n) and tabs.
     */
    private static function textValue(string $s, string $kind, int $max, array &$notes): string
    {
        $t = $kind === 'longtext'
            ? self::trim((string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', str_replace(["\r\n", "\r"], "\n", $s)))
            : self::trim((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $s));
        if (mb_strlen($t) > $max) {
            $notes[] = ['code' => 'cut'];
            return mb_substr($t, 0, $max);
        }
        return $t;
    }

    /**
     * $s as classic-theme-core.mjs's plainLabel makes a name: what turns or hides the words around it
     * taken out, 「」 as 『』, controls as spaces, one space for a run, trimmed; '' when nothing to see is
     * left. The choices' words of ACF are made so by the core (acf-core.mjs nameOf): a value is compared
     * with them so made (values.json holds both to the same words).
     */
    public static function plain(string $s): string
    {
        $t = str_replace(['「', '」'], ['『', '』'], (string) preg_replace(self::HIDDEN, '', (string) preg_replace(self::SPOOF, ' ', $s)));
        $t = self::trim((string) preg_replace('/[ \t\r\n]+/', ' ', (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $t)));
        return preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', str_replace("\u{2800}", '', $t)) === 1 ? $t : '';
    }

    /** $s without the spaces JavaScript's trim() takes away at either end. */
    public static function trim(string $s): string
    {
        return (string) preg_replace('/^' . self::SPACE . '+|' . self::SPACE . '+$/uD', '', $s);
    }

    /** A string, or a finite number as JavaScript writes it; null for anything else. */
    private static function scalar(mixed $v): ?string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v) && is_finite($v)) {
            if ($v == 0.0) {
                return '0';
            }
            if (floor($v) === $v && abs($v) < 1e21) {
                return sprintf('%.0f', $v);
            }
            return str_replace('.0e', 'e', (string) json_encode($v));
        }
        return null;
    }

    /** Whether a value is an object of JavaScript's (an array of keys of its own here). */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** An id of a post, an attachment or a term (a whole number, or its digits), or null. */
    private static function idOf(mixed $v): ?string
    {
        if (is_int($v) && $v >= 0) {
            return (string) $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && $v >= 0) {
            return self::scalar($v);
        }
        if (is_string($v) && preg_match('/^\s*[0-9]{1,20}\s*$/D', $v) === 1) {
            return trim($v);
        }
        return null;
    }

    /** A value read as a list of items (strings and numbers): an array's values in order, or one. */
    private static function listOf(mixed $raw, array &$notes): array
    {
        $items = [];
        foreach (is_array($raw) ? $raw : [$raw] as $x) {
            $s = self::scalar($x);
            if ($s !== null) {
                $items[] = $s;
            }
        }
        if (count($items) > self::LIST) {
            $notes[] = ['code' => 'cut'];
            $items = array_slice($items, 0, self::LIST);
        }
        return $items;
    }

    /**
     * A choice's labels by key, made once of its pairs ([[key, label]]): the first pair of a key wins,
     * as the core's search (find) finds it; a pair without a label gives the key itself (null here).
     * ImportData::read makes them of each spec's map, so a value of many keys is not a search each.
     *
     * @return array<string, ?string>
     */
    public static function labels(mixed $map): array
    {
        $out = [];
        foreach (is_array($map) ? $map : [] as $p) {
            if (is_array($p) && is_string($p[0] ?? null) && !array_key_exists($p[0], $out)) {
                $out[$p[0]] = isset($p[1]) ? (string) self::scalar($p[1]) : null;
            }
        }
        return $out;
    }

    /** A spec's labels: those read made (its "labels"), or made of its map. */
    private static function labelsOf(array $spec): array
    {
        return is_array($spec['labels'] ?? null) ? $spec['labels'] : self::labels($spec['map'] ?? null);
    }

    /** A choice's value's label: its key looked up in labels(), or the key itself. */
    private static function labelIn(array $labels, string $key): string
    {
        return $labels[$key] ?? $key;
    }

    /** Whether $key may name a thing of $type (Data.php's isKeyOf). */
    private static function isKeyOf(string $type, string $key): bool
    {
        return strlen($key) <= 64 - strlen(Data::PREFIX) - strlen($type) - 1 && preg_match(self::KEY, $key) === 1;
    }

    /**
     * The words of HTML (a wysiwyg field's, a post's content), never drawn (acf-core.mjs htmlToText):
     * tags taken out, a block as an empty line, a <br> or an item as a line end, script and style with
     * what they hold taken out, the common references read. One pass from the front: every search moves
     * forward or ends the reading. The delimiters are ASCII, so bytes are read as JavaScript reads units.
     */
    public static function htmlToText(string $s): string
    {
        $out = '';
        $i = 0;
        $len = strlen($s);
        while ($i < $len) {
            $lt = strpos($s, '<', $i);
            if ($lt === false) {
                $out .= self::entities(substr($s, $i));
                break;
            }
            $out .= self::entities(substr($s, $i, $lt - $i));
            if (substr($s, $lt, 4) === '<!--') {
                $end = strpos($s, '-->', $lt + 4);
                if ($end === false) {
                    break;
                }
                $i = $end + 3;
                continue;
            }
            $gt = strpos($s, '>', $lt + 1);
            if ($gt === false) {
                $out .= self::entities(substr($s, $lt));
                break;
            }
            $named = preg_match('/^<\/?([a-zA-Z][a-zA-Z0-9]*)/', substr($s, $lt, min($gt + 1, $lt + 40) - $lt), $m) === 1;
            $name = $named ? strtolower($m[1]) : '';
            $closing = ($s[$lt + 1] ?? '') === '/';
            $i = $gt + 1;
            if (($name === 'script' || $name === 'style') && !$closing) {
                // Its end, its letters in either case (stripos looks at ASCII letters only).
                $end = stripos($s, '</' . $name, $i);
                if ($end === false) {
                    break;
                }
                $close = strpos($s, '>', $end);
                if ($close === false) {
                    break;
                }
                $i = $close + 1;
                continue;
            }
            if (isset(self::BLOCKS[$name])) {
                $out .= "\n\n";
            } elseif (isset(self::LINES[$name])) {
                $out .= $closing ? '' : "\n";
            } elseif (!$named) {
                $out .= self::entities(substr($s, $lt, $gt + 1 - $lt));
            }
        }
        $out = str_replace(["\r\n", "\r"], "\n", $out);
        $out = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $out);
        $out = (string) preg_replace('/ *\n */', "\n", $out);
        $out = (string) preg_replace('/\n{3,}/', "\n\n", $out);
        return self::trim($out);
    }

    private static function entities(string $s): string
    {
        if (!str_contains($s, '&')) {
            return $s;
        }
        return (string) preg_replace_callback('/&(#x[0-9a-fA-F]{1,6}|#[0-9]{1,7}|[a-zA-Z0-9]{2,8});/', static function (array $m): string {
            $e = $m[1];
            if ($e[0] === '#' && $e !== '#39') {
                $code = $e[1] === 'x' || $e[1] === 'X' ? (int) hexdec(substr($e, 2)) : (int) substr($e, 1);
                return $code > 0 && $code <= 0x10FFFF && ($code < 0xD800 || $code > 0xDFFF) ? (string) mb_chr($code, 'UTF-8') : '';
            }
            return self::NAMED[$e] ?? $m[0];
        }, $s);
    }
}

/**
 * What an import does with ACF's values (wp-plugin-data.md §9.11): the summary of the export's post
 * types for the browser's core (§9.5), "acf" read as the sender's, the things of the data types and
 * the lists' pages to make, the tables of the posts and pages, and what is said of them.
 */
final class ImportData
{
    /** Types sent at most, a type's fields, a table's fields, a choice's pairs and values (acf-core.mjs, Data.php). */
    public const MAX_TYPES = 20;
    public const MAX_FIELDS = 30;
    public const MAX_TABLE = 200;
    public const MAX_MAP = 1_000;
    public const MAX_VALUES = 50;
    /**
     * The choices' pairs of all the specs together (acf-core.mjs LIMITS.maps): decoded, a pair is some
     * 20 times its JSON, and "acf" is held while the file is read (the review of D3b: 380,000 pairs in
     * a body of 6 MB ran 128M out). Counted before the body is measured (countMaps).
     */
    public const MAX_MAPS = 20_000;
    /** The kinds of a field (Data.php), and those a table's may be (its cells are words; a picture is listed). */
    private const KINDS = ['text', 'longtext', 'choice', 'image', 'url', 'int', 'ref'];
    private const TABLE_KINDS = ['text', 'longtext', 'image'];
    /** What a field may be made from, and how (convertValue's "how"s). */
    private const HOWS = [
        'title' => ['title'],
        'body' => ['body'],
        'image' => ['thumbnail'],
        'tax' => ['tax'],
        'acf' => ['text', 'email', 'color', 'other', 'longtext', 'html', 'number', 'url', 'file', 'link', 'image', 'select', 'choices', 'bool', 'date', 'datetime', 'time', 'post', 'posts', 'terms', 'map'],
    ];
    private const SPEC_KEYS = ['name', 'label', 'kind', 'how', 'from', 'key', 'meta', 'taxonomy', 'max', 'map', 'on', 'off', 'values', 'to', 'target'];
    /** An ACF field's key, as ACF writes it after "field_". */
    public const FIELD_KEY = '/^field_[\x21-\x7e]{1,100}$/D';
    private const TYPE_ID = '/^[a-z][a-z0-9]{0,15}$/D';
    private const FIELD_NAME = '/^[a-z][a-z0-9_]{0,31}$/D';
    private const KEY = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    /** Statuses never taken in (as WpImport). */
    private const LEFT = ['trash', 'auto-draft', 'inherit'];
    /**
     * Post types never things (acf-core.mjs's not candidates, §9.3): those the import takes otherwise
     * (posts, pages, media, menus, reusable blocks, Contact Form 7's forms), WordPress's own data (as
     * WpImport::THEME) and ACF's own settings. Sent as a type's, refused: an item is recorded once by its
     * guid (wp_import_items), so a post made a thing too would take the post's record.
     */
    private const NOT_TYPES = ['post', 'page', 'attachment', 'nav_menu_item', 'wp_block', 'wpcf7_contact_form',
        'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'revision',
        'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page'];
    /**
     * The summary at most (it goes in the check's report, within WpImport's MAX_REPORT): post types,
     * a type's meta keys and field keys, its taxonomies, a taxonomy's terms (one past a choice's 50,
     * for the core to see it takes none; a name cut to one past a choice's 40 characters, for the
     * same), and the meta keys, field keys and terms of all the types together.
     */
    private const SUMMARY_TYPES = 200;
    private const SUMMARY_KEYS = 500;
    private const SUMMARY_FIELDS = 2_000;
    private const SUMMARY_TAXONOMIES = 20;
    private const SUMMARY_TERMS = 51;
    private const SUMMARY_TERM_NAME = 41;
    private const SUMMARY_ALL = 2_000;
    /** Things listed in a report at most (all are counted), a thing's notes and pictures. */
    private const LISTED = 200;
    private const NOTES_LISTED = 10;
    private const IMAGES_LISTED = 5;
    /**
     * A picture's old address in a report, in characters at most (cut with "…"): one attachment's
     * address (up to Wxr's 65,536 bytes) may be named by many fields of many items, each listed.
     */
    private const REPORTED_URL = 300;
    /** The lines of a table's cell at most: the rest are its last line, joined by spaces (and said). */
    private const CELL_LINES = 50;
    /** The comment before a post's table (§3.6). */
    private const TABLE_COMMENT = ' WordPress のカスタムフィールド（ACF） ';
    /**
     * What a list's page is remembered by (wp_import_items' source): the old site and the post type
     * after it. An item whose guid begins with it is a duplicate, never taken in (WpImport, things()):
     * the record of a guid is the list page's alone.
     */
    public const LIST_SOURCE = 'wge-acf-list:';

    /**
     * What is said, by kind, by its key: a page's notes (acf-table, acf-value, acf-table-left) and the
     * refusals. All of it is kept in the import's report (Words::keep), and read there (WpImport::said).
     */
    public const MESSAGES = [
        'acf-table' => 'import-data.note.acf-table',
        'acf-table-left' => 'import-data.note.acf-table-left',
        'acf-lines' => 'import-data.note.acf-lines',
        'acf-value' => 'import-data.note.acf-value',
        'no-pages' => 'import-data.refused.no-pages',
        'no-pages-published' => 'import-data.refused.no-pages-published',
        'not-saved' => 'import-data.refused.not-saved',
        'changed' => 'import-data.refused.changed',
        'plugin' => 'import-data.refused.plugin',
        'duplicate' => 'import-data.skip.duplicate',
        'exists' => 'import-data.skip.exists',
        'no-name' => 'import-data.skip.no-name',
        'unconvertible' => 'import-data.skip.unconvertible',
        'too-big-file' => 'import-data.skip.too-big-file',
    ];

    /** @var array<string, array{title: string, type: string, key?: string}> what is known of the items, by WordPress's id (convertValue's ctx.posts) */
    private array $posts = [];
    /** @var array<string, string> attachments' addresses, by id */
    private array $files = [];
    /** @var array<string, string> a long address as a report lists it (shown()), made once */
    private array $cut = [];
    /** @var array<string, string> terms' names, by id */
    private array $terms = [];
    /** @var list<array<string, mixed>> each type sent, with whether it is taken and the type it is checked against */
    private array $types = [];
    /** @var list<array<string, mixed>> the things listed, and what is counted */
    private array $entries = [];
    private array $counts = ['create' => 0, 'exists' => 0, 'skip' => 0, 'notes' => 0, 'images' => 0, 'unread' => []];
    private int $tables = 0;
    /** @var array{code: string, message: string}|null why no type is taken (a blog alone) */
    private ?array $refused = null;
    /** @var array{count: int, pages: list<array{id: string, title: string}>}|null pages a first declaration keeps for things (data.md §7) */
    private ?array $dataPages = null;
    /** @var \Closure(string): (string|false|null) what an address of a value becomes (addressesWith) */
    private \Closure $addresses;

    /**
     * @param array{types: list<array<string, mixed>>, posts: list<array<string, mixed>>, pages: list<array<string, mixed>>, derived: ?Data} $acf read()'s
     * @param array{data: ?Data, plugins: list<string>} $declared the site's types (Api::dataTypes)
     * @param array<string, string> $known what was taken in before (wp_import_items: source → page)
     * @param array<string, string> $knownKind and as what
     * @param bool $check the check before the import (the summary said; the types not saved yet checked by the specs' own)
     * @param array<string, string> $elsewhere the ids of the export's other files (content/links.json: id => type)
     * @param ?\Closure(string): ?string $linkTo the import's: an old address to where it is now (WpImport::linkToOf)
     * @param list<string> $hosts the old site's hosts
     */
    public function __construct(
        private readonly PDO $db,
        private readonly SourceFormat $format,
        private readonly array $acf,
        private readonly array $wxr,
        private readonly array $site,
        array $declared,
        private readonly string $base,
        private readonly array $known,
        private readonly array $knownKind,
        private readonly bool $check,
        private readonly array $elsewhere = [],
        private readonly ?\Closure $linkTo = null,
        private readonly array $hosts = [],
    ) {
        $this->addresses = $this->addressesWith([]);
        // What a value may name (convertValue's ctx), of this file only: the export's other files
        // (content/links.json) list their items without titles (§9.11). A value naming one of them is
        // said as such ($elsewhere; classic-theme-import.md §3.12, 3).
        foreach ($wxr['items'] as $it) {
            $id = (string) $it['id'];
            if ($it['type'] === 'attachment') {
                $this->files[$id] = $it['attachmentUrl'] !== '' ? $it['attachmentUrl'] : $it['guid'];
            }
            $this->posts[$id] = ['title' => self::line($it['title']), 'type' => $it['type']];
        }
        foreach ($wxr['termIds'] ?? [] as $id => $name) {
            $this->terms[(string) $id] = $name;
        }
        $this->decide($declared);
    }

    // ------------------------------------------------------------ what is sent (acf)

    /**
     * "acf" of POST /api/import, checked as the sender's: {v: 1, types, posts, pages} and nothing more;
     * each type {cpt, id, label, isNew, archive, fields}, its fields specs of the core's form (the
     * title's first among them), the posts' and pages' specs of a table's. The types read as a
     * declaration (Data::fromDeclaration) of their specs: a ref names one of them. Null when none was
     * sent. Refused: 422, code "acf", saying where.
     *
     * @return array{types: list<array<string, mixed>>, posts: list<array<string, mixed>>, pages: list<array<string, mixed>>, derived: ?Data}|null
     */
    public static function read(mixed $acf): ?array
    {
        if ($acf === null) {
            return null;
        }
        $wrong = static function (string $where): never {
            self::refuse($where);
        };
        if (!self::isMap($acf) || array_diff(array_keys($acf), ['v', 'types', 'posts', 'pages']) !== []) {
            $wrong('acf');
        }
        if (($acf['v'] ?? null) !== 1) {
            $wrong('acf.v');
        }
        foreach (['types' => self::MAX_TYPES, 'posts' => self::MAX_TABLE, 'pages' => self::MAX_TABLE] as $k => $max) {
            if (!is_array($acf[$k] ?? null) || !array_is_list($acf[$k]) || count($acf[$k]) > $max) {
                $wrong('acf.' . $k);
            }
        }
        $types = [];
        $ids = [];
        $cpts = [];
        foreach ($acf['types'] as $i => $t) {
            $at = "acf.types[{$i}]";
            if (!self::isMap($t) || array_diff(array_keys($t), ['cpt', 'id', 'label', 'isNew', 'archive', 'fields']) !== []) {
                $wrong($at);
            }
            if (!is_string($t['cpt'] ?? null) || $t['cpt'] === '' || strlen($t['cpt']) > 200 || !mb_check_encoding($t['cpt'], 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $t['cpt']) === 1 || isset($cpts[$t['cpt']]) || in_array($t['cpt'], self::NOT_TYPES, true)) {
                $wrong($at . '.cpt');
            }
            if (!is_string($t['id'] ?? null) || preg_match(self::TYPE_ID, $t['id']) !== 1 || isset($ids[$t['id']])) {
                $wrong($at . '.id');
            }
            if (!self::label($t['label'] ?? null)) {
                $wrong($at . '.label');
            }
            if (!is_bool($t['isNew'] ?? null)) {
                $wrong($at . '.isNew');
            }
            $archive = $t['archive'] ?? null;
            if ($archive !== null && (!self::isMap($archive) || array_diff(array_keys($archive), ['path', 'known']) !== [] || !is_string($archive['path'] ?? null) || strlen($archive['path']) > 300 || !is_bool($archive['known'] ?? null))) {
                $wrong($at . '.archive');
            }
            if (!is_array($t['fields'] ?? null) || !array_is_list($t['fields']) || $t['fields'] === [] || count($t['fields']) > self::MAX_FIELDS) {
                $wrong($at . '.fields');
            }
            $names = [];
            $keys = [];
            foreach ($t['fields'] as $j => $f) {
                self::spec($f, "{$at}.fields[{$j}]", false, $wrong);
                if (isset($names[$f['name']])) {
                    $wrong("{$at}.fields[{$j}].name");
                }
                // One spec a field key in a list (the core makes no other): never one value read many times.
                if (isset($f['key']) && isset($keys[$f['key']])) {
                    $wrong("{$at}.fields[{$j}].key");
                }
                $names[$f['name']] = true;
                $keys[$f['key'] ?? ''] = true;
            }
            $title = $t['fields'][0];
            if ($title['name'] !== 'title' || $title['from'] !== 'title' || $title['kind'] !== 'text') {
                $wrong($at . '.fields[0]');
            }
            $ids[$t['id']] = true;
            $cpts[$t['cpt']] = true;
            $types[] = $t;
        }
        foreach (['posts', 'pages'] as $k) {
            $keys = [];
            foreach ($acf[$k] as $j => $f) {
                self::spec($f, "acf.{$k}[{$j}]", true, $wrong);
                if (isset($f['key']) && isset($keys[$f['key']])) {
                    $wrong("acf.{$k}[{$j}].key");
                }
                $keys[$f['key'] ?? ''] = true;
            }
        }
        // A ref points to the things of the type whose post type it names (the core's: "to" is that
        // type's id): never a type's id with another's post type (its things would be named otherwise).
        $byCpt = array_column($types, 'id', 'cpt');
        foreach ($types as $i => $t) {
            foreach ($t['fields'] as $j => $f) {
                if ($f['kind'] === 'ref' && ($byCpt[$f['target']] ?? null) !== $f['to']) {
                    $wrong("acf.types[{$i}].fields[{$j}].target");
                }
            }
        }
        self::countMaps($acf);
        // The types as a declaration of their own specs: what the check holds the things to while
        // the types are not saved (§3.7), and a ref to a type not sent refused here.
        $declaration = ['version' => 1, 'types' => array_map(static fn (array $t): array => [
            'id' => $t['id'],
            'label' => $t['label'],
            'title' => 'title',
            'fields' => array_map(static fn (array $f): array => ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['kind']]
                + (isset($f['max']) ? ['max' => $f['max']] : []) + ($f['kind'] === 'choice' ? ['values' => $f['values']] : []) + ($f['kind'] === 'ref' ? ['to' => $f['to']] : []), $t['fields']),
        ], $types)];
        $derived = null;
        if ($types !== []) {
            try {
                $derived = Data::fromDeclaration($declaration);
            } catch (DataError $e) {
                $wrong('acf.' . $e->key);
            }
        }
        // Each choice's pairs as a table of labels, made once (AcfValue::labels): a value of many keys is
        // then no search each, and the pairs read are let go.
        $labelled = static fn (array $specs): array => array_map(static fn (array $f): array => isset($f['map']) ? ['labels' => AcfValue::labels($f['map'])] + array_diff_key($f, ['map' => true]) : $f, $specs);
        foreach ($types as $i => $t) {
            $types[$i]['fields'] = $labelled($t['fields']);
        }
        return ['types' => $types, 'posts' => $labelled($acf['posts']), 'pages' => $labelled($acf['pages']), 'derived' => $derived];
    }

    /**
     * The choices' pairs of what is sent, counted in the order the core counts them (the types'
     * fields, the posts', the pages'): past MAX_MAPS refused (422, saying the spec where they pass
     * it). Of anything sent: WpImport counts them before the body is measured (as JSON again).
     */
    public static function countMaps(mixed $acf): void
    {
        if (!is_array($acf)) {
            return;
        }
        $lists = [];
        foreach (is_array($acf['types'] ?? null) ? $acf['types'] : [] as $i => $t) {
            $lists["acf.types[{$i}].fields"] = is_array($t) && is_array($t['fields'] ?? null) ? $t['fields'] : [];
        }
        $lists['acf.posts'] = is_array($acf['posts'] ?? null) ? $acf['posts'] : [];
        $lists['acf.pages'] = is_array($acf['pages'] ?? null) ? $acf['pages'] : [];
        $pairs = 0;
        foreach ($lists as $at => $specs) {
            foreach ($specs as $j => $f) {
                $pairs += is_array($f) && is_array($f['map'] ?? null) ? count($f['map']) : 0;
                if ($pairs > self::MAX_MAPS) {
                    self::refuse("{$at}[{$j}].map");
                }
            }
        }
    }

    /** "acf" refused as not of its form: 422, code "acf", saying where. */
    private static function refuse(string $where): never
    {
        throw new ImportRefused(422, 'import-invalid', Words::say('import-data.refused.wrong', ['detail' => $where]), ['code' => 'acf']);
    }

    /** One spec (a field's, or a table's row's) checked; refused by $wrong, saying where. */
    private static function spec(mixed $f, string $at, bool $table, \Closure $wrong): void
    {
        if (!self::isMap($f) || array_diff(array_keys($f), self::SPEC_KEYS) !== []) {
            $wrong($at);
        }
        $from = $f['from'] ?? null;
        $how = $f['how'] ?? null;
        $kind = $f['kind'] ?? null;
        if (!is_string($from) || !isset(self::HOWS[$from])) {
            $wrong($at . '.from');
        }
        if (!is_string($how) || !in_array($how, self::HOWS[$from], true)) {
            $wrong($at . '.how');
        }
        if (!is_string($kind) || !in_array($kind, $table ? self::TABLE_KINDS : self::KINDS, true)
            || ($kind === 'int' && $how !== 'number') || ($kind === 'ref' && $how !== 'post') || ($kind === 'image' && !in_array($how, ['image', 'thumbnail'], true))) {
            $wrong($at . '.kind');
        }
        if (!self::label($f['label'] ?? null)) {
            $wrong($at . '.label');
        }
        if ($table ? array_key_exists('name', $f) : (!is_string($f['name'] ?? null) || preg_match(self::FIELD_NAME, $f['name']) !== 1)) {
            $wrong($at . '.name');
        }
        $acf = $from === 'acf';
        if ($acf !== array_key_exists('key', $f) || ($acf && (!is_string($f['key']) || preg_match(self::FIELD_KEY, $f['key']) !== 1))) {
            $wrong($at . '.key');
        }
        if ($acf !== array_key_exists('meta', $f) || ($acf && (!is_string($f['meta']) || strlen($f['meta']) > 200))) {
            $wrong($at . '.meta');
        }
        $tax = $from === 'tax';
        if ($tax !== array_key_exists('taxonomy', $f) || ($tax && (!is_string($f['taxonomy']) || $f['taxonomy'] === '' || strlen($f['taxonomy']) > 200))) {
            $wrong($at . '.taxonomy');
        }
        $max = ['text' => 500, 'longtext' => 5_000][$kind] ?? null;
        if (($max !== null) !== array_key_exists('max', $f) || ($max !== null && (!is_int($f['max']) || $f['max'] < 1 || $f['max'] > $max))) {
            $wrong($at . '.max');
        }
        if (($kind === 'choice') !== array_key_exists('values', $f)) {
            $wrong($at . '.values');
        }
        if ($kind === 'choice' && (!is_array($f['values']) || !array_is_list($f['values']) || $f['values'] === [] || count($f['values']) > self::MAX_VALUES
            || array_filter($f['values'], static fn (mixed $v): bool => !self::label($v)) !== [] || count(array_unique($f['values'])) !== count($f['values']))) {
            $wrong($at . '.values');
        }
        if (array_key_exists('map', $f)) {
            if (!in_array($how, ['select', 'choices', 'other'], true) || !is_array($f['map']) || !array_is_list($f['map']) || count($f['map']) > self::MAX_MAP) {
                $wrong($at . '.map');
            }
            foreach ($f['map'] as $p) {
                if (!is_array($p) || !array_is_list($p) || count($p) !== 2 || !is_string($p[0]) || !is_string($p[1]) || strlen($p[0]) > 4_000 || strlen($p[1]) > 4_000) {
                    $wrong($at . '.map');
                }
            }
        }
        foreach (['on', 'off'] as $k) {
            if (($how === 'bool') !== array_key_exists($k, $f) || ($how === 'bool' && !self::label($f[$k]))) {
                $wrong($at . '.' . $k);
            }
        }
        $ref = $kind === 'ref';
        if ($ref !== array_key_exists('to', $f) || ($ref && (!is_string($f['to']) || preg_match(self::TYPE_ID, $f['to']) !== 1))) {
            $wrong($at . '.to');
        }
        if ($ref !== array_key_exists('target', $f) || ($ref && (!is_string($f['target']) || $f['target'] === '' || strlen($f['target']) > 200))) {
            $wrong($at . '.target');
        }
    }

    /** The field keys whose values the export's reading keeps (Wxr's $fields): those of the specs sent. Null without acf. */
    public static function wanted(?array $acf): ?array
    {
        if ($acf === null) {
            return null;
        }
        $keys = [];
        foreach ([...array_merge(...array_map(static fn (array $t): array => $t['fields'], $acf['types'] ?: [['fields' => []]])), ...$acf['posts'], ...$acf['pages']] as $f) {
            if (isset($f['key'])) {
                $keys[$f['key']] = true;
            }
        }
        return $keys;
    }

    /** The words of 413 when acf comes with the file (there is no command line for it). */
    public static function tooLarge(string $limit): string
    {
        return Words::say('import-data.refused.too-large', ['limit' => $limit]);
    }

    // ------------------------------------------------------------ the summary (§9.5)

    /**
     * The export's post types for the core (§9.5): of each, in the order first seen, the items taken
     * in (not those of LEFT), those with a body and with a featured picture, the meta keys' names, the
     * terms of each taxonomy (their names; the most one item has) and, by ACF's field key, the longest
     * value (in characters, as stored) and how many are not whole numbers. Never a value. A type whose
     * meta keys were not all kept (SUMMARY_KEYS, SUMMARY_ALL, an item's own cap) has "metaKeysCut" (true;
     * wp-plugin-data.md §10.6): its keys of people's details may be among those left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function summary(array $wxr): array
    {
        $by = [];
        $all = ['keys' => 0, 'terms' => 0, 'fields' => 0];
        foreach ($wxr['items'] as $it) {
            if (in_array($it['status'], self::LEFT, true)) {
                continue;
            }
            $type = mb_substr($it['type'], 0, 200);
            if (!isset($by[$type])) {
                if (count($by) >= self::SUMMARY_TYPES) {
                    continue;
                }
                $by[$type] = ['type' => $type, 'count' => 0, 'label' => '', 'bodies' => 0, 'images' => 0, 'metaKeys' => [], 'taxonomies' => [], 'fields' => []];
            }
            $s = &$by[$type];
            $s['count']++;
            $s['bodies'] += $it['tooLong'] || trim($it['content']) !== '' ? 1 : 0;
            $s['images'] += ($it['meta']['_thumbnail_id'] ?? '') !== '' ? 1 : 0;
            // A key past the type's or the file's cap, or one the item did not keep (Wxr::fieldMeta): the
            // type's keys are no longer all known, said (the core then does not choose it at first, §10.6).
            $s['keysCut'] = ($s['keysCut'] ?? false) || ($it['metaKeysCut'] ?? false) === true;
            foreach ($it['metaKeys'] ?? [] as $k) {
                if (isset($s['metaKeys'][$k])) {
                    continue;
                }
                if (count($s['metaKeys']) < self::SUMMARY_KEYS && $all['keys'] < self::SUMMARY_ALL) {
                    $s['metaKeys'][$k] = true;
                    $all['keys']++;
                } else {
                    $s['keysCut'] = true;
                }
            }
            $here = [];
            foreach ($it['terms'] as $t) {
                $tax = mb_substr($t['taxonomy'], 0, 200);
                if (!isset($s['taxonomies'][$tax]) && count($s['taxonomies']) >= self::SUMMARY_TAXONOMIES) {
                    continue;
                }
                $s['taxonomies'][$tax] ??= ['taxonomy' => $tax, 'label' => '', 'terms' => [], 'most' => 0];
                $name = mb_substr($t['name'], 0, self::SUMMARY_TERM_NAME);
                if (!isset($s['taxonomies'][$tax]['terms'][$name]) && count($s['taxonomies'][$tax]['terms']) < self::SUMMARY_TERMS && $all['terms'] < self::SUMMARY_ALL) {
                    $s['taxonomies'][$tax]['terms'][$name] = true;
                    $all['terms']++;
                }
                $here[$tax] = ($here[$tax] ?? 0) + 1;
            }
            foreach ($here as $tax => $n) {
                $s['taxonomies'][$tax]['most'] = max($s['taxonomies'][$tax]['most'], $n);
            }
            foreach ($it['fieldStats'] ?? [] as $key => [$longest, $notInt]) {
                if (!isset($s['fields'][$key]) && (count($s['fields']) >= self::SUMMARY_FIELDS || $all['fields'] >= self::SUMMARY_ALL)) {
                    continue;
                }
                $all['fields'] += isset($s['fields'][$key]) ? 0 : 1;
                $was = $s['fields'][$key] ?? ['longest' => 0, 'notInt' => 0];
                $s['fields'][$key] = ['longest' => max($was['longest'], $longest), 'notInt' => $was['notInt'] + $notInt];
            }
            unset($s);
        }
        return array_values(array_map(static fn (array $s): array => [
            'type' => $s['type'], 'count' => $s['count'], 'label' => '', 'bodies' => $s['bodies'], 'images' => $s['images'],
            'metaKeys' => array_map('strval', array_keys($s['metaKeys'])),
            'taxonomies' => array_values(array_map(static fn (array $t): array => ['taxonomy' => $t['taxonomy'], 'label' => '', 'terms' => array_map('strval', array_keys($t['terms'])), 'most' => $t['most']], $s['taxonomies'])),
            'fields' => $s['fields'] === [] ? new \stdClass() : $s['fields'],
        ] + (($s['keysCut'] ?? false) ? ['metaKeysCut' => true] : []), $by));
    }

    // ------------------------------------------------------------ the types taken

    /**
     * Which types are taken, each checked against: a site of pages only (types are a site's, data.md
     * §2); never a plugin's type; one saved (types.json) when its fields take what the specs make (the
     * same names and kinds, the values and the length within its own, a ref to the same type), as the
     * check said; else, at the check only, the specs' own (read()'s derived). The import makes none of
     * a type not saved or saved otherwise (§3.7): the posts and pages are made all the same (§4).
     */
    private function decide(array $declared): void
    {
        $data = $declared['data'] ?? null;
        $plugins = $declared['plugins'] ?? [];
        if (!$this->site['site'] && $this->acf['types'] !== []) {
            $this->refused = ['code' => 'no-pages', 'message' => Words::keep(self::MESSAGES[$this->neverPublished() ? 'no-pages' : 'no-pages-published'])];
        }
        foreach ($this->acf['types'] as $t) {
            $refused = null;
            $type = null;
            if ($this->refused !== null) {
                $refused = $this->refused;
            } elseif (in_array($t['id'], $plugins, true)) {
                $refused = ['code' => 'import-types', 'message' => Words::keep(self::MESSAGES['plugin'], ['label' => $t['id']])];
            } elseif ($data !== null && $data->has($t['id'])) {
                $type = $data->type($t['id']);
                $wrong = self::takes($type, $t['fields']);
                if ($wrong !== null) {
                    [$type, $refused] = [null, ['code' => 'import-types', 'message' => Words::keep(self::MESSAGES['changed'], ['label' => $t['label'], 'field' => $wrong])]];
                }
            } elseif ($this->check) {
                $type = $this->acf['derived']->type($t['id']);
            } else {
                $refused = ['code' => 'import-types', 'message' => Words::keep(self::MESSAGES['not-saved'], ['label' => $t['label']])];
            }
            $this->types[] = ['spec' => $t, 'type' => $type, 'refused' => $refused, 'create' => 0, 'exists' => 0, 'skip' => 0, 'archive' => null];
        }
        // A first declaration keeps the ids of data- for things: pages of such ids are no longer opened
        // (data.md §7), said before.
        if ($data === null && $this->site['site'] && $this->acf['types'] !== []) {
            $rows = $this->db->query("SELECT p.id, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id WHERE p.id LIKE 'data-%' AND p.id NOT IN (SELECT id FROM deleted_pages) ORDER BY p.id")->fetchAll(PDO::FETCH_NUM);
            if ($rows !== []) {
                $this->dataPages = ['count' => count($rows), 'pages' => array_map(static fn (array $r): array => ['id' => (string) $r[0], 'title' => mb_substr((string) $r[1], 0, 200)], array_slice($rows, 0, 20))];
            }
        }
    }

    /** The first field of $specs a saved type does not take as they make it (its name), or null. */
    private static function takes(array $type, array $specs): ?string
    {
        if (($type['title'] ?? null) !== 'title') {
            return 'title';
        }
        foreach ($specs as $f) {
            $d = $type['fields'][$f['name']] ?? null;
            $ok = $d !== null && $d['type'] === $f['kind']
                && (!isset($f['max']) || (int) ($d['max'] ?? 0) >= $f['max'])
                && ($f['kind'] !== 'choice' || array_diff($f['values'], $d['values'] ?? []) === [])
                && ($f['kind'] !== 'ref' || ($d['to'] ?? null) === $f['to']);
            if (!$ok) {
                return $f['name'];
            }
        }
        return null;
    }

    /** Whether nothing of the site was ever published (as SiteAdmin's): no version published, no file written, none waiting for its time. */
    private function neverPublished(): bool
    {
        if ($this->db->query("SELECT 1 FROM versions WHERE kind = 'publish' LIMIT 1")->fetchColumn() !== false) {
            return false;
        }
        foreach (['site_files', 'schedules'] as $table) {
            if ($this->hasTable($table) && $this->db->query('SELECT 1 FROM ' . $table . ' LIMIT 1')->fetchColumn() !== false) {
                return false;
            }
        }
        return true;
    }

    private function hasTable(string $table): bool
    {
        $q = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $q->execute([$table]);
        return $q->fetchColumn() !== false;
    }

    /**
     * The lists' pages that will be at their old addresses, as things() decides them below (the ids and
     * paths the posts and pages take, $ids and $paths, known before any value is made), and those an
     * import made before, where they are now (moved or not; $paths has them by path): a value's
     * address of one of them goes there, in the posts' and pages' tables and in the things alike
     * (classic-theme-import.md §3.12, 4). Called once, before table() and things(). A list left for the
     * file's size (too-big-file) is not foreseen: its address is still given.
     *
     * @param array<string, true> $ids
     * @param array<string, string> $paths
     */
    public function planLists(array $ids, array $paths): void
    {
        $lists = [];
        foreach ($this->types as $t) {
            $archive = $t['spec']['archive'];
            if ($t['type'] === null || $archive === null) {
                continue;
            }
            $was = $this->known[self::LIST_SOURCE . $this->base . ':' . $t['spec']['cpt']] ?? null;
            $old = rtrim($archive['path'], '/') . '/';
            if ($was !== null && isset($ids[$was])) {
                // The list made before, where it is now: the editor may have moved it, and put another
                // page at the old list's place (#214's review, low 1).
                $now = array_search($was, $paths, true);
                $lists[$old] = WpImport::pageHref(is_string($now) ? $now : Site::defaultPath($was));
                continue;
            }
            $path = self::listPath($archive['path']);
            if ($path !== null && !isset($paths[$path]) && !Data::reserved(WpImport::pageIdFor($path, $ids))) {
                $lists[$old] = '/' . substr($path, 0, -strlen('index.html'));
            }
        }
        $this->addresses = $this->addressesWith($lists);
    }

    // ------------------------------------------------------------ a post's or a page's table (§3.6)

    /**
     * The table at the end of a post's or a page's draft: the comment, then a row a value (the specs'
     * order; a value of none, none), each value made as the core makes it; a picture's not in it, its
     * old address listed. Null when the item has no value to show. Notes as a page's (kind, message,
     * detail, near).
     *
     * Its parts are counted as they are made (as SourceFormat counts a page's: elements and comments,
     * not words): past $most (the elements of a page at this memory, WpContent::elementsFor) or the
     * format's own limit, the table is not made (acf-table-left), the values still read for their
     * pictures. A cell has CELL_LINES lines at most.
     *
     * @return array{nodes: list<array<string, mixed>>, notes: list<array<string, mixed>>, images: list<array<string, string>>}|null
     */
    public function table(array $it, string $kind, int $most = PHP_INT_MAX): ?array
    {
        $specs = $kind === 'post' ? $this->acf['posts'] : $this->acf['pages'];
        if ($specs === []) {
            return null;
        }
        $most = min($most, (int) $this->format->schema()['limits']['nodes']);
        $rows = [];
        $images = [];
        $lost = [];
        // The comment and the table, then each row's.
        $parts = 2;
        $left = false;
        $joined = [];
        foreach ($specs as $spec) {
            [$value, $notes] = $this->value($spec, $it);
            foreach ($notes as $n) {
                if ($n['code'] === 'image') {
                    if (isset($n['url'])) {
                        $images[] = ['url' => $n['url'], 'alt' => '', 'where' => 'acf', 'near' => $spec['label']];
                    }
                } else {
                    $lost[] = Words::keep('import-data.detail.field', ['field' => $spec['label'], 'note' => Words::keep(AcfValue::NOTES[$n['code']])]);
                }
            }
            if ($spec['how'] === 'image' || $value === '' || $left) {
                continue;
            }
            $lines = preg_split('/\n+/', (string) $value) ?: [];
            if (count($lines) > self::CELL_LINES) {
                // A line end in a word is not a page's (it would not read back): the rest joined by spaces.
                $lines = [...array_slice($lines, 0, self::CELL_LINES - 1), implode(' ', array_slice($lines, self::CELL_LINES - 1))];
                $joined[] = $spec['label'];
            }
            // The row, its header and its cell, and a line break between two lines.
            $parts += 2 + count($lines);
            if ($parts > $most) {
                $left = true;
                $rows = [];
                continue;
            }
            $cell = [];
            foreach ($lines as $k => $line) {
                if ($k > 0) {
                    $cell[] = ['type' => 'Br'];
                }
                $cell[] = ['type' => 'text', 'value' => $line];
            }
            $rows[] = ['type' => 'Row', 'children' => [
                ['type' => 'HeaderCell', 'props' => ['scope' => 'row'], 'children' => [['type' => 'text', 'value' => $spec['label']]]],
                ['type' => 'Cell', 'children' => $cell],
            ]];
        }
        if ($rows === [] && $images === [] && $lost === [] && !$left) {
            return null;
        }
        $notes = [];
        if ($left) {
            $notes[] = self::tableLeft();
        } elseif ($rows !== []) {
            $this->tables++;
            $notes[] = self::note('acf-table', Words::keep('import-data.detail.fields', ['count' => count($rows)]));
            if ($joined !== []) {
                $notes[] = self::note('acf-lines', WpContent::listed($joined, 'import-data.detail.separator'));
            }
        }
        foreach (array_slice($lost, 0, 10) as $detail) {
            $notes[] = self::note('acf-value', $detail);
        }
        return ['nodes' => $rows === [] ? [] : [['type' => 'comment', 'value' => self::TABLE_COMMENT], ['type' => 'Table', 'children' => $rows]], 'notes' => $notes, 'images' => $images];
    }

    /** What is said of a page's table that would make it too large: its table left out. */
    public static function tableLeft(): array
    {
        return self::note('acf-table-left');
    }

    private static function note(string $kind, string|array $detail = ''): array
    {
        return ['kind' => $kind, 'message' => Words::keep(self::MESSAGES[$kind]), 'detail' => WpContent::cut($detail), 'near' => ''];
    }

    /**
     * One value of an item for a spec: read as WordPress reads it (a serialized one by
     * PhpSerialized::readMeta, refused ones left empty and counted by why), converted at once, let go.
     *
     * @return array{0: string|int, 1: list<array{code: string, url?: string}>}
     */
    private function value(array $spec, array $it): array
    {
        $raw = null;
        switch ($spec['from']) {
            case 'title':
                $raw = $it['title'];
                break;
            case 'body':
                if ($it['tooLong']) {
                    $this->counts['unread']['too-big'] = ($this->counts['unread']['too-big'] ?? 0) + 1;
                    return ['', [['code' => 'unread']]];
                }
                $raw = $it['content'];
                break;
            case 'image':
                $raw = $it['meta']['_thumbnail_id'] ?? null;
                break;
            case 'tax':
                $names = [];
                foreach ($it['terms'] as $t) {
                    if ($t['taxonomy'] === $spec['taxonomy']) {
                        $names[] = $t['name'];
                    }
                }
                $raw = $names === [] ? null : $names;
                break;
            default:
                $stored = $it['fields'][$spec['key']] ?? null;
                if ($stored === false) {
                    // Longer than a value read (Wxr::MAX_FIELD): not read.
                    $this->counts['unread']['too-big'] = ($this->counts['unread']['too-big'] ?? 0) + 1;
                    return ['', [['code' => 'unread']]];
                }
                if ($stored !== null) {
                    $read = PhpSerialized::readMeta($stored);
                    if (!$read['ok']) {
                        $this->counts['unread'][$read['reason']] = ($this->counts['unread'][$read['reason']] ?? 0) + 1;
                        return ['', [['code' => 'unread']]];
                    }
                    $raw = $read['value'];
                    unset($read);
                }
        }
        $made = AcfValue::convert($spec, $raw, ['posts' => $this->posts, 'attachments' => $this->files, 'terms' => $this->terms, 'elsewhere' => $this->elsewhere, 'linkTo' => $this->addresses]);
        unset($raw);
        foreach ($made['notes'] as $n => $note) {
            if (isset($note['url'])) {
                $made['notes'][$n]['url'] = $this->shown($note['url']);
            }
        }
        return [$made['value'], $made['notes']];
    }

    /** A picture's old address as a report lists it: REPORTED_URL characters at most, each address cut once (its copies one string). */
    private function shown(string $url): string
    {
        if (strlen($url) <= self::REPORTED_URL) {
            return $url;
        }
        return $this->cut[$url] ??= mb_strlen($url) > self::REPORTED_URL ? mb_substr($url, 0, self::REPORTED_URL - 1) . '…' : $url;
    }

    // ------------------------------------------------------------ the things, and the lists' pages

    /**
     * The things to make of the types taken, and their lists' pages: each item of a type's post type
     * (not of LEFT, the first of a guid) a thing, named after the item (its post name when it may name
     * one, else four hexadecimal digits from what it is in WordPress), remembered by its guid as the
     * posts are (wp_import_items, "entry"); its values as the specs say, checked by its type
     * (Data::checkEntry), a value refused left empty and said. A list's page where its address is
     * free. $ids and $paths are the site's with what this import makes; $room the sources' budget left.
     *
     * One record a guid (wp_import_items): an item whose guid this file's posts and pages take
     * ($taken), or one taken in before as a post or a page, is a duplicate; so is one whose guid is of
     * a list's page's form (LIST_SOURCE).
     *
     * @param array<string, true> $ids
     * @param array<string, string> $paths
     * @param array<string, true> $taken the guids of this file's posts and pages
     * @return list<array{id: string, kind: string, key: string, wp: int, source: string, meta?: array<string, string>}>
     */
    public function things(array $ids, array $paths, int $room, array $taken = []): array
    {
        $writes = [];
        $used = 0;
        $full = false;
        // The names first: a ref names the thing another item becomes.
        $plan = [];
        $seen = $taken;
        foreach ($this->types as $n => $t) {
            if ($t['type'] === null) {
                continue;
            }
            $spec = $t['spec'];
            foreach ($this->wxr['items'] as $index => $it) {
                if ($it['type'] !== $spec['cpt'] || in_array($it['status'], self::LEFT, true)) {
                    continue;
                }
                $key = $it['guid'] !== '' ? $it['guid'] : $this->base . '/?p=' . $it['id'];
                $entry = ['wp' => $it['id'], 'cpt' => $spec['cpt'], 'type' => $spec['id'], 'title' => mb_substr(self::line($it['title']), 0, 200)];
                if (isset($seen[$key]) || str_starts_with($key, self::LIST_SOURCE)) {
                    $plan[] = [$n, $index, $key, $entry + ['action' => 'skip', 'reason' => 'duplicate']];
                    continue;
                }
                $seen[$key] = true;
                $was = $this->known[$key] ?? null;
                if ($was !== null && isset($ids[$was])) {
                    if (($this->knownKind[$key] ?? '') !== 'entry') {
                        $plan[] = [$n, $index, $key, $entry + ['action' => 'skip', 'reason' => 'duplicate']];
                        continue;
                    }
                    $prefix = Data::PREFIX . $spec['id'] . '-';
                    if (str_starts_with($was, $prefix)) {
                        $this->posts[(string) $it['id']]['key'] = substr($was, strlen($prefix));
                    }
                    $plan[] = [$n, $index, $key, $entry + ['action' => 'exists', 'reason' => 'exists', 'id' => $was]];
                    continue;
                }
                $name = self::nameFor($spec['id'], $it, $key, $ids);
                if ($name === null) {
                    $plan[] = [$n, $index, $key, $entry + ['action' => 'skip', 'reason' => 'no-name']];
                    continue;
                }
                $id = Data::PREFIX . $spec['id'] . '-' . $name;
                $ids[$id] = true;
                $this->posts[(string) $it['id']]['key'] = $name;
                $plan[] = [$n, $index, $key, $entry + ['action' => 'create', 'id' => $id]];
            }
        }
        foreach ($plan as [$n, $index, $key, $entry]) {
            $t = $this->types[$n];
            $it = $this->wxr['items'][$index];
            $notes = [];
            $images = [];
            if ($entry['action'] === 'create' && $full) {
                $entry = ['action' => 'skip', 'reason' => 'too-big-file'] + array_diff_key($entry, ['id' => true]);
            }
            if ($entry['action'] === 'create') {
                foreach (['private' => 'was-private', 'future' => 'was-future'] as $status => $code) {
                    if ($it['status'] === $status) {
                        $notes[] = ['field' => '', 'label' => '', 'code' => $code, 'message' => Words::keep(WpImport::MESSAGES[$code])];
                    }
                }
                if ($it['protected']) {
                    $notes[] = ['field' => '', 'label' => '', 'code' => 'was-protected', 'message' => Words::keep(WpImport::MESSAGES['was-protected'])];
                }
                $values = [];
                foreach ($t['spec']['fields'] as $spec) {
                    [$value, $said] = $this->value($spec, $it);
                    foreach ($said as $s) {
                        $notes[] = ['field' => $spec['name'], 'label' => $spec['label'], 'code' => $s['code'], 'message' => Words::keep(AcfValue::NOTES[$s['code']])] + (isset($s['url']) ? ['url' => $s['url']] : []);
                        if ($s['code'] === 'image' && isset($s['url'])) {
                            $images[] = ['url' => $s['url'], 'alt' => '', 'where' => 'acf', 'near' => $spec['label']];
                        }
                    }
                    if ($value !== '') {
                        $values[$spec['name']] = $value;
                    }
                }
                [$source, $refused] = self::entrySource($t['type'], $values);
                foreach ($refused as $name) {
                    $label = '';
                    foreach ($t['spec']['fields'] as $spec) {
                        $label = $spec['name'] === $name ? $spec['label'] : $label;
                    }
                    $notes[] = ['field' => $name, 'label' => $label, 'code' => 'invalid', 'message' => Words::keep(AcfValue::NOTES['invalid'])];
                }
                if ($source === null) {
                    $entry = ['action' => 'skip', 'reason' => 'unconvertible'] + array_diff_key($entry, ['id' => true]);
                } elseif ($used + strlen($source) > $room) {
                    $full = true;
                    $entry = ['action' => 'skip', 'reason' => 'too-big-file'] + array_diff_key($entry, ['id' => true]);
                } else {
                    $used += strlen($source);
                    $writes[] = ['id' => $entry['id'], 'kind' => 'entry', 'key' => $key, 'wp' => $it['id'], 'source' => $source];
                }
            }
            $action = $entry['action'];
            $this->types[$n][$action]++;
            $this->counts[$action]++;
            if ($action !== 'create') {
                $notes = [];
                $images = [];
                $entry += ['message' => Words::keep(self::MESSAGES[$entry['reason']])];
            }
            $this->counts['notes'] += count($notes);
            $this->counts['images'] += count($images);
            if (count($this->entries) < self::LISTED) {
                $this->entries[] = $entry + ['notes' => array_slice($notes, 0, self::NOTES_LISTED), 'images' => array_slice($images, 0, self::IMAGES_LISTED)];
            }
        }
        // The lists' pages (§3.5, the owner's choice 11): at the old list's address when it is free.
        foreach ($this->types as $n => $t) {
            $archive = $t['spec']['archive'];
            if ($t['type'] === null || $archive === null) {
                continue;
            }
            $source = self::LIST_SOURCE . $this->base . ':' . $t['spec']['cpt'];
            $path = self::listPath($archive['path']);
            $was = $this->known[$source] ?? null;
            if ($was !== null && isset($ids[$was])) {
                $this->types[$n]['archive'] = ['path' => $archive['path'], 'state' => 'exists', 'id' => $was];
                continue;
            }
            if ($path === null) {
                $this->types[$n]['archive'] = ['path' => $archive['path'], 'state' => 'invalid'];
                continue;
            }
            $id = WpImport::pageIdFor($path, $ids);
            if (isset($paths[$path]) || Data::reserved($id)) {
                $this->types[$n]['archive'] = ['path' => $archive['path'], 'state' => 'taken'];
                continue;
            }
            $list = $this->listSource($t['spec']['label'], $t['spec']['id']);
            if ($used + strlen($list) > $room) {
                $this->types[$n]['archive'] = ['path' => $archive['path'], 'state' => 'too-big-file'];
                continue;
            }
            $used += strlen($list);
            $ids[$id] = true;
            $paths[$path] = $id;
            $this->types[$n]['archive'] = ['path' => $archive['path'], 'state' => 'create', 'id' => $id];
            $writes[] = ['id' => $id, 'kind' => 'page', 'key' => $source, 'wp' => 0, 'source' => $list, 'meta' => ['title' => $t['spec']['label'], 'path' => $path]];
        }
        return $writes;
    }

    /**
     * A thing's content as the editor writes it, checked by its type: a value the type refuses is
     * left out, and said, until it takes the rest. [source, the fields left out]; source null when
     * it still refuses (a content not of the form at all).
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private static function entrySource(array $type, array $values): array
    {
        $ordered = [];
        foreach (array_keys($type['fields']) as $name) {
            if (array_key_exists($name, $values)) {
                $ordered[$name] = $values[$name];
            }
        }
        $left = [];
        for ($guard = 0; $guard <= count($type['fields']); $guard++) {
            $source = self::encode($ordered);
            $problem = Data::checkEntry($type, $source);
            if ($problem === null) {
                return [$source, $left];
            }
            $field = $problem['field'] ?? null;
            if (!is_string($field) || !array_key_exists($field, $ordered)) {
                break;
            }
            unset($ordered[$field]);
            $left[] = $field;
        }
        return [null, $left];
    }

    /** A thing's content as the editor writes it (data-core.mjs's encode, FormRules::encodeEntry: two spaces, a line end after). */
    private static function encode(array $fields): string
    {
        $json = json_encode(['v' => 1, 'fields' => (object) $fields], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";
    }

    /** A thing's name: the item's post name when it may name one and is free, else four hexadecimal digits from its guid, the next ones where taken. */
    private static function nameFor(string $type, array $it, string $key, array $taken): ?string
    {
        $max = 64 - strlen(Data::PREFIX) - strlen($type) - 1;
        $name = $it['name'];
        if (preg_match(self::KEY, $name) === 1 && strlen($name) <= $max && !isset($taken[Data::PREFIX . $type . '-' . $name])) {
            return $name;
        }
        for ($i = 0; $i < 64; $i++) {
            $hex = substr(hash('sha256', $key . '#' . $i), 0, 4);
            if (!isset($taken[Data::PREFIX . $type . '-' . $hex])) {
                return $hex;
            }
        }
        return null;
    }

    /**
     * What an address in a value becomes (convert's ctx linkTo): the address of the list's page made at
     * the old list's ($lists: old path => new address), else the import's (a page, a post), else false
     * for an address of the old site where nothing was taken in and null for another site's.
     *
     * @param array<string, string> $lists
     * @return \Closure(string): (string|false|null)
     */
    private function addressesWith(array $lists): \Closure
    {
        $basePath = rtrim((string) parse_url($this->base, PHP_URL_PATH), '/');
        // A host as the import compares them (WpImport::host: lower case, no "www.", no port).
        $hostOf = static fn (string $u): string => (string) preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST)));
        $hosts = $this->hosts !== [] ? $this->hosts : [$hostOf($this->base)];
        $linkTo = $this->linkTo;
        return static function (string $url) use ($lists, $basePath, $hosts, $hostOf, $linkTo): string|false|null {
            if (!in_array($hostOf($url), $hosts, true)) {
                return null;
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            // An old site in a folder: only an address in it can be one of its lists (#214's review, info 2).
            $inside = $basePath === '' || $path === $basePath || str_starts_with($path, $basePath . '/');
            if ($basePath !== '' && $inside) {
                $path = substr($path, strlen($basePath));
            }
            $path = rtrim($path, '/') . '/';
            if ($inside && isset($lists[$path])) {
                return $lists[$path];
            }
            $to = $linkTo === null ? null : $linkTo($url);
            return is_string($to) ? $to : false;
        };
    }

    /** A list's page's path from the old list's address ("/product/" → product/index.html), as a page's is made (WpImport::pagePath); null when none can be made of it. */
    private static function listPath(string $address): ?string
    {
        $segments = array_values(array_filter(explode('/', $address), static fn (string $s): bool => $s !== ''));
        if (!str_starts_with($address, '/') || $segments === [] || count($segments) > 4) {
            return null;
        }
        $clean = [];
        foreach ($segments as $s) {
            $name = trim(str_replace('_', '-', strtolower(rawurldecode($s))), '-');
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $name) !== 1) {
                return null;
            }
            $clean[] = $name;
        }
        $path = implode('/', $clean) . '/index.html';
        return Site::validPath($path) && $path !== Site::NOT_FOUND_PATH ? $path : null;
    }

    /** A list's page: its type's name as its heading, then its things' list (Collection), in the page's frame as an import's pages have it. */
    private function listSource(string $label, string $type): string
    {
        $doc = $this->format->parse('');
        $this->format->insert($doc, [], 0, ['type' => 'Section', 'props' => ['padding' => 'lg', 'width' => 'normal'], 'children' => [['type' => 'Stack', 'props' => ['gap' => 'md'], 'children' => [
            ['type' => 'Heading', 'props' => ['level' => '1'], 'children' => [['type' => 'text', 'value' => $label]]],
            ['type' => 'Collection', 'props' => ['type' => $type]],
        ]]]]);
        return $this->format->serializeCanonical($doc);
    }

    // ------------------------------------------------------------ the import's own part

    /**
     * Under the import's write lock: whether another screen made a page of an id or a path these take,
     * or another import took an item in, meanwhile (409, as the posts and pages are counted again).
     *
     * @param array<string, true> $ids the site's pages now
     * @param array<string, string> $paths the paths taken now
     */
    public static function busy(array $writes, array $ids, array $paths, \PDOStatement $taken): bool
    {
        foreach ($writes as $w) {
            $taken->execute([$w['key']]);
            if (isset($ids[$w['id']]) || (isset($w['meta']) && isset($paths[$w['meta']['path']])) || $taken->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    /** The things and the lists' pages written (in the import's transaction): as drafts, remembered with the run. */
    public static function write(PDO $db, array $writes, int $run, string $sha256): void
    {
        $meta = $db->prepare('INSERT INTO page_meta (id, title, date, description, path) VALUES (?, ?, ?, ?, ?)');
        $item = $db->prepare('INSERT OR REPLACE INTO ' . WpImport::ITEMS . ' (source, page, run, wp_id, kind, terms, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($writes as $w) {
            // As a thing is made from the editor (revision 0, no versions, not published): a thing has no meta (data.md §3).
            (new PageStore($db, $w['id']))->load($w['source']);
            if (isset($w['meta'])) {
                $meta->execute([$w['id'], $w['meta']['title'], '', '', $w['meta']['path']]);
            }
            $item->execute([$w['key'], $w['id'], $run, $w['wp'], $w['kind'], '[]', $sha256]);
        }
    }

    /** What the report says (§9.11): the summary at the check, the types and their things, the tables, why none were taken. */
    public function report(): array
    {
        ksort($this->counts['unread']);
        $out = [];
        if ($this->check) {
            $out['summary'] = self::summary($this->wxr);
        }
        $out['types'] = array_map(static fn (array $t): array => ['cpt' => $t['spec']['cpt'], 'id' => $t['spec']['id'], 'label' => $t['spec']['label'], 'state' => $t['refused'] === null ? 'ok' : 'refused']
            + ($t['refused'] === null ? [] : ['reason' => $t['refused']['code'], 'message' => $t['refused']['message']])
            + ['create' => $t['create'], 'exists' => $t['exists'], 'skip' => $t['skip'], 'archive' => $t['archive']], $this->types);
        $out['entries'] = $this->entries;
        if ($this->counts['create'] + $this->counts['exists'] + $this->counts['skip'] > count($this->entries)) {
            $out['entriesTrimmed'] = true;
        }
        $out['counts'] = $this->counts + ['tables' => $this->tables];
        $out['counts']['unread'] = $this->counts['unread'] === [] ? new \stdClass() : $this->counts['unread'];
        if ($this->refused !== null) {
            $out['refused'] = $this->refused;
        }
        if ($this->dataPages !== null) {
            $out['dataPages'] = $this->dataPages;
        }
        return $out;
    }

    // ------------------------------------------------------------ small things

    /** A JSON object (decoded as an array): an empty one decodes as [] and passes too. */
    private static function isMap(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** A label as Data.php takes one: one line of 1 to 40 characters. */
    private static function label(mixed $v): bool
    {
        return is_string($v) && trim($v) !== '' && mb_check_encoding($v, 'UTF-8') && mb_strlen($v) <= 40 && preg_match('/[\x00-\x1f\x7f]/', $v) !== 1;
    }

    /** One line of words (as WpImport's line). */
    private static function line(string $raw): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $raw));
    }
}
