<?php
// A WordPress block theme's header and footer made the site's common parts (docs/design/
// theme-import.md §11): an admin chooses the theme's parts (parts/*.html) and the patterns they use
// (patterns/*.php); each is converted here (WpContent::part) and shown with what could not be made,
// nothing written (the check). Then the header and the footer become drafts, never published: one
// with something in it is replaced only when the admin said so, the draft it had kept in its history
// (PageStore::importDraft), and only while it is still what the check saw. PHP in a pattern is never
// run: its words are read from the translation calls that only print a quoted string, the rest is
// taken out and said. Answers the way in of the site on its own (Standalone, admins only).
//
// A classic theme's header, footer and top page (docs/design/classic-theme-import.md §3.6, E3a) come
// converted already: the screen infers them in the browser from the migration plugin's zip and sends
// the sources ("sources" in place of "files"). Each is checked as a draft saved from the editor is
// (Api::draftProblem), then written the same way, all or none: never published, a draft someone wrote
// in replaced only when the admin said so and kept in its history. The top page only where the site
// has pages.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;
use WebGenEngine\Source\SourceFormat;

require_once __DIR__ . '/Words.php';

final class WpThemeParts
{
    /**
     * Files chosen at once at most: a theme's folder's parts, templates and patterns (theme-import.md
     * §12.2; a theme of WordPress 6.5 on may have over a hundred patterns), the site editor's changes
     * with them. What they may weigh in all is not raised (MAX_TOTAL, limit()).
     */
    public const MAX_FILES = 300;
    /** The export's navigations sent at most (theme-import.md §14.3: the screen sends those the files name, and the newest). */
    public const MAX_NAVIGATIONS = 100;
    /**
     * The templates each layout is made of, the first there (theme-import.md §12.3, as WordPress's
     * template hierarchy chooses them: from memory, not checked against WordPress).
     */
    public const TEMPLATE_ORDER = ['post' => ['single-post', 'single', 'singular'], 'posts' => ['home', 'index', 'archive'], 'page' => ['page', 'singular'], 'front' => ['front-page']];
    /** The folders a theme keeps its templates and its parts in (and their names before WordPress 5.9). */
    private const TEMPLATE_FOLDERS = ['templates', 'block-templates'];
    private const PART_FOLDERS = ['parts', 'block-template-parts'];
    /** One file at most, as one post of an export (Wxr::MAX_CONTENT, wp-import.md §2.6). */
    public const MAX_FILE = 1_000_000;
    /** All of them at most (less where the server takes less: limit()). */
    public const MAX_TOTAL = 4_000_000;
    /** The site's pages a menu made of them lists at most (the blog after them). */
    public const MENU_PAGES = 8;
    /** The site's parts this makes, by a theme's area. */
    public const AREAS = ['header' => Site::HEADER, 'footer' => Site::FOOTER];
    /** The layouts a classic theme's sources may make (classic-theme-import.md §3.7, E3b), by their kind. */
    public const LAYOUT_AREAS = ['post' => 'part-post', 'posts' => 'part-posts', 'page' => 'part-page', 'front' => 'part-front'];
    /**
     * What a classic theme's sources may make (classic-theme-import.md §3.6): the header and footer, the
     * top page, the layouts; and (sources.parts) the parts people make its sidebars become.
     */
    public const SOURCE_AREAS = self::AREAS + ['top' => 'top'] + self::LAYOUT_AREAS;
    /**
     * The components a classic theme's conversion writes in a header, a footer, a top page or a sidebar
     * (classic-theme-core.mjs; classic-import-core.test.mjs holds every sample's to this list): no other
     * is taken in these drafts, Html, Embed and Form among them (the review of E3a, I2).
     */
    public const SOURCE_COMPONENTS = ['Section', 'Stack', 'Grid', 'Heading', 'Text', 'Button', 'Image', 'Link', 'Nav', 'NavLink', 'List', 'ListItem', 'SkipLink', 'Strong', 'Em', 'Small', 'Br', 'RecentPosts', 'TermList'];
    /** And in a layout, the layouts' own parts too, its sidebar and the part a sidebar is. */
    public const LAYOUT_COMPONENTS = ['Content', 'PostTitle', 'PostDate', 'PostTerms', 'PostPager', 'ListTitle', 'PostList', 'Aside', 'Part'];
    /** The parts people make a classic theme's import may make at once at most (its sidebars). */
    public const MAX_SOURCE_PARTS = 10;
    /** Each area's name, by its key (wording.md §3.8 for the layouts; wordsOf() says it). */
    private const AREA_WORDS = [
        'header' => 'import-theme.area.header', 'footer' => 'import-theme.area.footer', 'top' => 'import-theme.area.top',
        'post' => 'import-theme.area.post', 'posts' => 'import-theme.area.posts', 'page' => 'import-theme.area.page', 'front' => 'import-theme.area.front',
    ];
    /** A part's pictures listed at most (all are counted). */
    private const IMAGES_LISTED = 50;
    /** The PHP a pattern may print as its words: a translation call that prints, or one echoed. */
    private const PRINTS = ['esc_html_e', 'esc_attr_e', '_e', '_ex'];
    private const RETURNS = ['__', 'esc_html__', 'esc_attr__', '_x', 'esc_html_x', 'esc_attr_x'];
    /** Why a part is not made, by its key. */
    private const REFUSED = [
        'too-big' => 'import-theme.refused.too-big',
        'too-big-file' => 'import-theme.refused.too-big',
        'too-many' => 'import-theme.refused.too-many',
        'too-long' => 'import-theme.refused.too-long',
        'unconvertible' => 'import-theme.refused.unconvertible',
        'empty' => 'import-theme.refused.empty',
    ];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly PDO $db,
        private readonly Api $api,
        private readonly SourceFormat $format,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    // ------------------------------------------------------------ the way in

    /**
     * GET /api/import/theme-parts (whether this site takes them, its parts as they are now), POST
     * /api/import/theme-parts ({files: [{name, text}], assign: {header, footer}, dryRun}; to write,
     * dryRun false with expected: {part id: the revision the check saw, or null} and confirm: [part
     * ids whose draft may be replaced]). A classic theme's: {sources: {header, footer, top: each a
     * source or null}, dryRun, and to write expected and confirm as above}, with no files.
     *
     * @param array<string, string> $headers the request's, lower-case names (host is passed on to Api)
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $body, array $headers): array
    {
        if ($method === 'GET') {
            return [200, $this->state()];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'reason' => 'method']];
        }
        // What decoding it takes, counted before it is decoded: within the limit in bytes, a body may
        // decode to some 60 times them (Api::jsonFits).
        if (!Api::jsonFits($body)) {
            return [413, self::refusal('import-too-large', self::tooLarge(self::limit((string) ini_get('post_max_size'), (string) ini_get('memory_limit'))))];
        }
        $input = json_decode($body, true, 16);
        // A classic theme's sources, converted already (no theme files read here).
        if (is_array($input) && array_key_exists('sources', $input)) {
            return $this->fromSources($input);
        }
        if (!class_exists(\DOMDocument::class)) {
            return [503, self::refusal('import-unavailable', Words::say('import-theme.refused.unavailable'))];
        }
        $limit = self::limit((string) ini_get('post_max_size'), (string) ini_get('memory_limit'));
        // A body over the server's post_max_size arrives empty.
        if ($body === '') {
            return [413, self::refusal('import-too-large', self::tooLarge($limit))];
        }
        if (!is_array($input) || !is_bool($input['dryRun'] ?? null) || !is_array($input['files'] ?? null)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        try {
            $site = $this->site($headers);
            // The export's navigations (theme-import.md §14.3), weighed with the files.
            [$navigations, $navBytes] = self::readNavigations($input['navigations'] ?? null);
            if ($navBytes > $limit) {
                throw new ImportRefused(413, 'import-too-large', self::tooLarge($limit));
            }
            $files = self::readFiles($input['files'], $limit - $navBytes);
            $assign = self::assignOf($input['assign'] ?? null, $files);
            $plan = $this->plan($files, $assign, $site, $navigations);
            if ($input['dryRun']) {
                return [200, ['ok' => true, 'dryRun' => true] + $plan['report']];
            }
            return [200, ['ok' => true] + $this->write($plan, $input)];
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        } catch (\Throwable $e) {
            // What happened is the log's (it names files and lines), never the answer's.
            error_log('wge: a theme\'s header and footer: ' . get_class($e) . ': ' . $e->getMessage());
            return [500, self::refusal('import-failed', Words::say('import.refused.failed'))];
        }
    }

    /** What the screen is told first: whether this site takes them, the limits, its parts as they are now. */
    public function state(): array
    {
        $for = $this->api->forImport();
        $refused = self::refusedFor($for);
        $parts = [];
        foreach (self::AREAS as $area => $id) {
            $parts[] = ['id' => $id, 'area' => $area] + array_diff_key($this->partState($id), ['draft' => true]);
        }
        return ['ok' => true, 'available' => class_exists(\DOMDocument::class), 'site' => ['pages' => $for['site'], 'blog' => $for['blog']]]
            + ($refused === null ? [] : ['refused' => $refused])
            + ['limits' => ['files' => self::MAX_FILES, 'bytes' => self::MAX_FILE, 'total' => self::limit((string) ini_get('post_max_size'), (string) ini_get('memory_limit'))], 'parts' => $parts];
    }

    // ------------------------------------------------------------ the files

    /**
     * The files chosen: the theme's parts (.html in parts/, or in no folder, by their slug: the name
     * without .html), its templates (.html in templates/; theme-import.md §12.2) and patterns (.php, by
     * the slug their header says), and each file's line in the report (what it was read as, or why
     * not). A file the site editor changed (edited: true, taken from an export by the screen, §12.6) is
     * used before the theme's file of its name. Refused whole for too many, too large or not UTF-8.
     *
     * @return array{parts: array<string, array{name: string, markup: string, php: list<string>, edited: bool}>, templates: array<string, array{name: string, markup: string, php: list<string>, edited: bool}>, patterns: array<string, array{name: string, markup: string, php: list<string>}>, list: list<array<string, mixed>>}
     */
    private static function readFiles(array $files, int $limit): array
    {
        if ($files === [] || !array_is_list($files)) {
            throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.no-files'));
        }
        if (count($files) > self::MAX_FILES) {
            throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.too-many-files', ['max' => self::MAX_FILES]));
        }
        $out = ['parts' => [], 'templates' => [], 'patterns' => [], 'list' => []];
        foreach ($files as $file) {
            if (!is_array($file) || !is_string($file['name'] ?? null) || !is_string($file['text'] ?? null) || !is_bool($file['edited'] ?? false)) {
                throw new ImportRefused(400, 'bad-request', Words::say('import-theme.refused.bad-request'));
            }
        }
        // The site editor's first (in the order sent): a theme's file of the same name then comes after
        // it, and is not used.
        $files = [...array_values(array_filter($files, static fn (array $f): bool => ($f['edited'] ?? false) === true)), ...array_values(array_filter($files, static fn (array $f): bool => ($f['edited'] ?? false) !== true))];
        $total = 0;
        foreach ($files as $file) {
            $edited = ($file['edited'] ?? false) === true;
            $name = self::fileName($file['name']);
            $folder = self::folderOf($file['name']);
            $text = $file['text'];
            $total += strlen($text);
            if (strlen($text) > self::MAX_FILE) {
                throw new ImportRefused(413, 'import-too-large', Words::say('import-theme.refused.file-too-large', ['file' => $name, 'limit' => self::megabytes(self::MAX_FILE)]));
            }
            if ($total > $limit) {
                throw new ImportRefused(413, 'import-too-large', self::tooLarge($limit));
            }
            if (!mb_check_encoding($text, 'UTF-8')) {
                throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.file-encoding', ['file' => $name]));
            }
            $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
            $lower = strtolower(basename(str_replace('\\', '/', $name)));
            if (str_ends_with($lower, '.html')) {
                $slug = substr($lower, 0, -5);
                $what = in_array($folder, self::TEMPLATE_FOLDERS, true) ? 'template' : ($folder === null || in_array($folder, self::PART_FOLDERS, true) ? 'part' : null);
                $set = $what === 'template' ? 'templates' : 'parts';
                if ($what === null || ($edited && $folder === null)) {
                    $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say('import-theme.file.other-html')];
                } elseif (preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/D', $slug) !== 1) {
                    $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say($what === 'template' ? 'import-theme.file.template-name' : 'import-theme.file.part-name')];
                } elseif (isset($out[$set][$slug])) {
                    $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => $out[$set][$slug]['edited']
                        ? Words::say($what === 'template' ? 'import-theme.file.template-edited' : 'import-theme.file.part-edited')
                        : Words::say($what === 'template' ? 'import-theme.file.template-twice' : 'import-theme.file.part-twice')];
                } else {
                    $out[$set][$slug] = ['name' => $name, 'markup' => $text, 'php' => [], 'edited' => $edited];
                    $out['list'][] = ['name' => $name, 'kind' => $what, 'slug' => $slug] + ($edited ? ['edited' => true] : []);
                }
            } elseif ($edited) {
                $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say('import-theme.file.other-html')];
            } elseif (str_ends_with($lower, '.php')) {
                $pattern = self::readPattern($text);
                if ($pattern === null) {
                    $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say('import-theme.file.not-a-pattern')];
                } elseif (isset($out['patterns'][$pattern['slug']])) {
                    $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say('import-theme.file.pattern-twice')];
                } else {
                    $out['patterns'][$pattern['slug']] = ['name' => $name, 'markup' => $pattern['markup'], 'php' => $pattern['php']];
                    $out['list'][] = ['name' => $name, 'kind' => 'pattern', 'slug' => $pattern['slug'], 'title' => $pattern['title']];
                }
            } else {
                $out['list'][] = ['name' => $name, 'kind' => 'ignored', 'reason' => Words::say('import-theme.file.not-read')];
            }
        }
        return $out;
    }

    /**
     * The export's navigations (wp_navigation, theme-import.md §14.3) as the screen took them from it:
     * { site: { blog, link, site } (wp:base_blog_url, the channel's link, wp:base_site_url), posts: [{ id,
     * title, date, text }] }, MAX_NAVIGATIONS at most, each text a file's size at most and UTF-8; refused
     * whole for any other shape. Null where none were sent. With the newest of them (by date, then number,
     * as WordPress orders them), and the old site's hosts and folder as WpImport reads them (the blog's
     * address first). The bytes of their texts, weighed with the files.
     *
     * @return array{0: ?array{posts: array<int, array{id: int, title: string, date: string, markup: string}>, newest: ?int, hosts: list<string>, basePath: string}, 1: int}
     */
    private static function readNavigations(mixed $sent): array
    {
        if ($sent === null) {
            return [null, 0];
        }
        $bad = static fn (): ImportRefused => new ImportRefused(400, 'bad-request', Words::say('import-theme.refused.bad-request'));
        if (!is_array($sent) || !is_array($sent['site'] ?? null) || !is_array($sent['posts'] ?? null) || !array_is_list($sent['posts'])) {
            throw $bad();
        }
        if (count($sent['posts']) > self::MAX_NAVIGATIONS) {
            throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.too-many-navigations', ['max' => self::MAX_NAVIGATIONS]));
        }
        $addresses = [];
        foreach (['blog', 'link', 'site'] as $key) {
            $address = $sent['site'][$key] ?? '';
            if (!is_string($address) || strlen($address) > 2000 || ($address !== '' && preg_match('#^https?://[^\s"<>\\\\]+$#iD', $address) !== 1)) {
                throw $bad();
            }
            $addresses[$key] = $address;
        }
        $posts = [];
        $bytes = 0;
        $newest = null;
        foreach ($sent['posts'] as $p) {
            if (!is_array($p) || !is_int($p['id'] ?? null) || $p['id'] < 1 || !is_string($p['title'] ?? null) || !is_string($p['date'] ?? null) || !is_string($p['text'] ?? null)
                || isset($posts[$p['id']]) || strlen($p['title']) > 1000 || ($p['date'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $p['date']) !== 1)) {
                throw $bad();
            }
            $id = $p['id'];
            if (strlen($p['text']) > self::MAX_FILE) {
                throw new ImportRefused(413, 'import-too-large', Words::say('import-theme.refused.navigation-too-large', ['id' => $id, 'limit' => self::megabytes(self::MAX_FILE)]));
            }
            if (!mb_check_encoding($p['text'], 'UTF-8') || !mb_check_encoding($p['title'], 'UTF-8')) {
                throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.navigation-encoding', ['id' => $id]));
            }
            $bytes += strlen($p['text']);
            $posts[$id] = ['id' => $id, 'title' => $p['title'], 'date' => $p['date'], 'markup' => str_replace(["\r\n", "\r"], "\n", $p['text'])];
            if ($newest === null || [$p['date'], $id] > [$posts[$newest]['date'], $newest]) {
                $newest = $id;
            }
        }
        $base = rtrim($addresses['blog'] !== '' ? $addresses['blog'] : ($addresses['link'] !== '' ? $addresses['link'] : $addresses['site']), '/');
        $hosts = [];
        foreach ($addresses as $address) {
            $host = (string) preg_replace('/^www\./', '', strtolower((string) parse_url($address, PHP_URL_HOST)));
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }
        return [['posts' => $posts, 'newest' => $newest, 'hosts' => array_keys($hosts), 'basePath' => rtrim((string) parse_url($base, PHP_URL_PATH), '/')], $bytes];
    }

    /**
     * A pattern file of a theme (patterns/*.php), read and never run: its slug and title from the
     * header's comment, and its block markup, each piece of PHP in it put as the words it would print
     * when it is a translation call that prints one quoted string (escaped as HTML), else taken out
     * (each taken out kept in "php", one line of 120 characters, to be said). Null when the file does
     * not start with a pattern's header.
     *
     * @return array{slug: string, title: string, markup: string, php: list<string>}|null
     */
    public static function readPattern(string $text): ?array
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (preg_match('#^\s*<\?php\s*(/\*.*?\*/)(.*?)\?>#s', $text, $m) !== 1 || preg_match('/^[\s*]*Slug:[ \t]*([A-Za-z0-9_\/-]{1,200})[ \t]*$/mi', $m[1], $slug) !== 1) {
            return null;
        }
        $title = preg_match('/^[\s*]*Title:[ \t]*(.{1,200}?)[ \t]*$/mi', $m[1], $t) === 1 ? $t[1] : '';
        $php = [];
        if (trim($m[2]) !== '') {
            $php[] = self::snippet($m[2]);
        }
        $markup = preg_replace_callback('/<\?(php\b|=)(.*?)(?:\?>|$)/s', static function (array $x) use (&$php): string {
            $words = self::printed(($x[1] === '=' ? 'echo ' : '') . $x[2]);
            if ($words === null) {
                $php[] = self::snippet($x[2]);
                return '';
            }
            // As HTML's characters, "\" too: the words may be in a block's attributes (JSON) as well as in HTML.
            return str_replace('\\', '&#92;', htmlspecialchars($words, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }, substr($text, strlen($m[0])));
        return ['slug' => strtolower($slug[1]), 'title' => self::line($title), 'markup' => (string) $markup, 'php' => array_values(array_unique($php))];
    }

    /**
     * The words a piece of PHP prints when it is only a translation call of one quoted string (and its
     * text domain), "esc_html_e( 'Blog', 'x' );" or "echo esc_html__( 'Blog', 'x' );"; else null. A
     * double-quoted string with "$" or "\" in it is not read (it is PHP, not words).
     */
    private static function printed(string $code): ?string
    {
        $code = trim($code);
        if (strlen($code) > 2000) {
            return null;
        }
        $string = '(\'(?:[^\'\\\\]|\\\\.)*\'|"[^"\\\\$]*")';
        if (preg_match('/^(echo\s+)?([a-z_]+)\s*\(\s*' . $string . '(?:\s*,\s*' . $string . ')*\s*\)\s*;?$/sD', $code, $m) !== 1) {
            return null;
        }
        $echo = $m[1] !== '';
        if (!($echo ? in_array($m[2], self::RETURNS, true) : in_array($m[2], self::PRINTS, true))) {
            return null;
        }
        $quoted = $m[3];
        $inner = substr($quoted, 1, -1);
        return $quoted[0] === "'" ? strtr($inner, ["\\'" => "'", '\\\\' => '\\']) : $inner;
    }

    /** A piece of PHP said as one line, 120 characters at most. */
    private static function snippet(string $code): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', self::utf8($code)));
        return mb_strlen($line) > 120 ? mb_substr($line, 0, 119) . '…' : $line;
    }

    /**
     * Which part is the header and which the footer: as the screen said ({header, footer}, each a part's
     * file name or null), else by the names (header.html, then the first with "header" in its name; the
     * same for the footer; never one file for both).
     *
     * @return array{header: ?string, footer: ?string} slugs
     */
    private static function assignOf(mixed $said, array $files): array
    {
        return self::partsAssigned($said, $files) + self::layoutsAssigned($said, $files);
    }

    /**
     * The template each layout is made of (theme-import.md §12.3): as the screen chose it (a template's
     * name, or null for none), else the first of TEMPLATE_ORDER there. None where no template was chosen
     * (the answer to a header's and footer's files alone is as before).
     *
     * @return array<string, ?string> by kind of layout, the template's slug
     */
    private static function layoutsAssigned(mixed $said, array $files): array
    {
        if ($files['templates'] === []) {
            return [];
        }
        $byName = [];
        foreach ($files['templates'] as $slug => $template) {
            $byName[$template['name']] = $slug;
        }
        $out = [];
        foreach (self::TEMPLATE_ORDER as $kind => $order) {
            if (is_array($said) && array_key_exists($kind, $said)) {
                $name = $said[$kind];
                if ($name !== null && (!is_string($name) || !isset($byName[self::fileName($name)]))) {
                    throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.not-a-template', ['area' => self::wordsOf($kind)]));
                }
                $out[$kind] = $name === null ? null : $byName[self::fileName($name)];
                continue;
            }
            $out[$kind] = null;
            foreach ($order as $slug) {
                if (isset($files['templates'][$slug])) {
                    $out[$kind] = $slug;
                    break;
                }
            }
        }
        return $out;
    }

    /** The parts the header and the footer are (as the screen chose them, else by their names). */
    private static function partsAssigned(mixed $said, array $files): array
    {
        $byName = [];
        foreach ($files['parts'] as $slug => $part) {
            $byName[$part['name']] = $slug;
        }
        if (is_array($said)) {
            $out = [];
            foreach (array_keys(self::AREAS) as $area) {
                $name = $said[$area] ?? null;
                if ($name !== null && (!is_string($name) || !isset($byName[self::fileName($name)]))) {
                    throw new ImportRefused(422, 'import-invalid', Words::say('import-theme.refused.not-a-part', ['area' => self::wordsOf($area)]));
                }
                $out[$area] = $name === null ? null : $byName[self::fileName($name)];
            }
            return $out;
        }
        $out = ['header' => null, 'footer' => null];
        foreach (array_keys(self::AREAS) as $area) {
            if (isset($files['parts'][$area])) {
                $out[$area] = $area;
                continue;
            }
            foreach (array_keys($files['parts']) as $slug) {
                if (str_contains((string) $slug, $area) && !in_array((string) $slug, $out, true)) {
                    $out[$area] = (string) $slug;
                    break;
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ the check

    /**
     * The site as the parts say it: its name, where its name links, its pages (each page's address
     * and title, the translations left out), the menu made of them, and the theme's addresses that
     * are its pages. Refused where no part can be made (an edition, no kind of site).
     */
    private function site(array $headers): array
    {
        $for = $this->api->forImport();
        $refused = self::refusedFor($for);
        if ($refused !== null) {
            throw new ImportRefused(409, 'import-site', $refused);
        }
        [$status, $listed] = $this->api->handle('GET', '/api/pages', '', ['host' => $headers['host'] ?? '']);
        if ($status !== 200) {
            throw new \RuntimeException('the pages were not listed: ' . $status);
        }
        $pages = [];
        foreach ($for['site'] ? ($listed[$for['blog'] ? 'sitePages' : 'pages'] ?? []) : [] as $p) {
            if (isset($p['of']) || !is_string($p['path'] ?? null)) {
                continue;
            }
            $href = self::pageHref($p['path']);
            $pages[] = ['href' => $href, 'title' => (string) ($p['title'] ?? '') !== '' ? (string) $p['title'] : $href, 'key' => self::key($href)];
        }
        $menu = array_map(static fn (array $p): array => ['href' => $p['href'], 'words' => $p['title']], array_slice($pages, 0, self::MENU_PAGES));
        $blog = $for['site'] && $for['blog'];
        if ($blog) {
            $menu[] = ['href' => '/blog/', 'words' => 'ブログ'];
        }
        $paths = [];
        foreach ($pages as $p) {
            $paths[$p['key']] ??= $p['href'];
        }
        if ($blog) {
            $paths['blog'] ??= '/blog/';
        }
        $siteUrl = $for['siteUrl'];
        return [
            'siteName' => $for['site'] ? $for['siteName'] : $for['blogTitle'],
            // A blog alone keeps "/" as written (blog.md §8): its name links to its own address, where it is known.
            'home' => $for['site'] ? '/' : (is_string($siteUrl) && preg_match('#^https?://#', $siteUrl) === 1 ? $siteUrl : null),
            'pages' => $pages,
            'menu' => $menu,
            'more' => max(0, count($pages) - self::MENU_PAGES),
            'paths' => $paths,
            'kind' => ['pages' => $for['site'], 'blog' => $for['blog']],
            'langs' => array_slice($for['langs'] ?? [], 1),
        ];
    }

    /**
     * Each part converted (WpContent::part), with what it would do to the site's part: make it, replace
     * its draft (asking first where someone wrote in it or it is published), or nothing (the same).
     * The menus with the export's navigations where they were sent ($navigations, readNavigations).
     */
    private function plan(array $files, array $assign, array $site, ?array $navigations = null): array
    {
        $paths = $site['paths'];
        $linkTo = static function (string $abs) use ($paths): ?string {
            if (!str_starts_with($abs, WpContent::THEME_BASE . '/')) {
                return null;
            }
            $to = $paths[self::key(substr($abs, strlen(WpContent::THEME_BASE)))] ?? null;
            $fragment = (string) parse_url($abs, PHP_URL_FRAGMENT);
            return $to === null ? null : $to . ($fragment !== '' && preg_match('/^[A-Za-z0-9._~%-]+$/D', $fragment) === 1 ? '#' . $fragment : '');
        };
        $host = (string) parse_url(WpContent::THEME_BASE, PHP_URL_HOST);
        $content = new WpContent($this->format, WpContent::sanitizerFor($this->format), [], [], $linkTo, [$host], WpContent::THEME_BASE, WpContent::elementsFor((string) ini_get('memory_limit')));
        $theme = [
            'siteName' => $site['siteName'],
            'home' => $site['home'],
            'pages' => $site['pages'],
            'menu' => $site['menu'],
            'more' => $site['more'],
            'parts' => array_map(static fn (array $p): array => ['markup' => $p['markup'], 'php' => $p['php']], $files['parts']),
            'patterns' => array_map(static fn (array $p): array => ['markup' => $p['markup'], 'php' => $p['php']], $files['patterns']),
            // (A template's lists of posts need the site's blog.)
            'blog' => $site['kind']['blog'],
            // The export's navigations (theme-import.md §14), where they were sent.
            'navigations' => $navigations,
        ];
        $parts = [];
        $writes = [];
        foreach (self::AREAS as $area => $id) {
            $now = $this->partState($id);
            $slug = $assign[$area];
            $part = ['id' => $id, 'area' => $area, 'file' => $slug === null ? null : $files['parts'][$slug]['name'], 'now' => $now];
            if ($slug === null) {
                $parts[] = $part + ['action' => 'none'];
                continue;
            }
            try {
                $made = $content->part($files['parts'][$slug]['markup'], $area, $theme + ['self' => 'part:' . $slug]);
                $reason = $made['empty'] ? 'empty' : null;
            } catch (ContentTooBig $e) {
                [$made, $reason] = [null, $e->reason];
            } catch (\Throwable $e) {
                error_log('wge: a theme\'s ' . $area . ' was not converted: ' . get_class($e) . ': ' . $e->getMessage());
                [$made, $reason] = [null, 'unconvertible'];
            }
            $part += ['notes' => WpContent::said($made['notes'] ?? []), 'images' => array_slice($made['images'] ?? [], 0, self::IMAGES_LISTED), 'imageCount' => count($made['images'] ?? [])];
            if ($made === null || $reason !== null) {
                $parts[] = $part + ['action' => 'refused', 'reason' => $reason, 'message' => self::whyNot($reason)];
                continue;
            }
            $source = $made['source'];
            // The names read aloud, the pictures and the slots held as a classic theme's (the review of #200, L-1).
            $other = $this->componentsOutside($source, false, true);
            if ($other !== []) {
                $parts[] = $part + ['action' => 'refused', 'reason' => 'unexpected', 'message' => self::unexpected($other, self::wordsOf($area))];
                continue;
            }
            $action = match (true) {
                $now['state'] === 'none' => 'create',
                $now['draft'] === $source => 'same',
                default => 'replace',
            };
            // Someone wrote in it, or it is published: its draft is replaced only when the admin says so.
            $confirm = $action === 'replace' && $now['state'] !== 'untouched';
            $parts[] = $part + ['source' => $source, 'action' => $action, 'confirm' => $confirm];
            if ($action !== 'same') {
                $writes[$id] = ['area' => $area, 'source' => $source, 'revision' => $now['revision'], 'confirm' => $confirm];
            }
        }
        if ($files['templates'] !== []) {
            $this->planLayouts($content, $files, $assign, $theme, $parts, $writes);
        }
        $notes = 0;
        $images = 0;
        foreach ($parts as &$p) {
            $notes += count($p['notes'] ?? []);
            $images += $p['imageCount'] ?? 0;
            // The draft itself is not sent back: whether it is the one converted is said ("same").
            unset($p['now']['draft']);
        }
        unset($p);
        $report = [
            'files' => $files['list'],
            'assign' => ['header' => $assign['header'] === null ? null : $files['parts'][$assign['header']]['name'], 'footer' => $assign['footer'] === null ? null : $files['parts'][$assign['footer']]['name']]
                + array_map(static fn (?string $slug): ?string => $slug === null ? null : $files['templates'][$slug]['name'], array_diff_key($assign, self::AREAS)),
            'site' => $site['kind'] + ['name' => $site['siteName'], 'menu' => count($site['menu']), 'more' => $site['more']],
            'langs' => $site['langs'],
            'parts' => $parts,
            'counts' => ['write' => count($writes), 'notes' => $notes, 'images' => $images],
        ];
        return ['report' => $report, 'writes' => $writes];
    }

    /**
     * The layouts a block theme's templates make (theme-import.md §12), and the parts people make its
     * sidebars become, each planned as a classic theme's sources are (planOne: the same checks and
     * writing), with its file, notes and pictures. A layout this site takes none of is not converted.
     */
    private function planLayouts(WpContent $content, array $files, array $assign, array $theme, array &$parts, array &$writes): void
    {
        $for = $this->api->forImport();
        $skip = array_values(array_filter([$assign['header'], $assign['footer']], 'is_string'));
        $sidebars = [];
        $made = function (\Closure $convert, string $what) {
            try {
                $out = $convert();
                return [$out, null];
            } catch (ContentTooBig $e) {
                return [null, $e->reason];
            } catch (\Throwable $e) {
                error_log('wge: a theme\'s ' . $what . ' was not converted: ' . get_class($e) . ': ' . $e->getMessage());
                return [null, 'unconvertible'];
            }
        };
        $info = static fn (?array $out, string $file): array => ['file' => $file, 'notes' => WpContent::said($out['notes'] ?? []), 'images' => array_slice($out['images'] ?? [], 0, self::IMAGES_LISTED), 'imageCount' => count($out['images'] ?? [])];
        foreach (array_keys(self::TEMPLATE_ORDER) as $kind) {
            $id = self::LAYOUT_AREAS[$kind];
            $slug = $assign[$kind] ?? null;
            if ($slug === null) {
                $parts[] = ['id' => $id, 'area' => $kind, 'file' => null, 'now' => $this->partState($id), 'action' => 'none'];
                continue;
            }
            $file = $files['templates'][$slug]['name'];
            if ($this->api->layoutKind($id) === null) {
                $parts[] = ['id' => $id, 'area' => $kind, 'file' => $file, 'now' => $this->partState($id), 'action' => 'refused', 'reason' => 'no-layout', 'message' => Words::say('import-theme.refused.no-layout', ['area' => self::wordsOf($kind)])];
                continue;
            }
            [$out, $reason] = $made(fn (): array => $content->template($files['templates'][$slug]['markup'], $kind, $theme + ['self' => 'template:' . $slug, 'skip' => $skip]), 'layout of ' . $kind);
            $more = $info($out, $file);
            if ($out !== null && $reason === null && $out['source'] === null) {
                $reason = $out['plain'] ? 'plain' : (($out['deep'] ?? false) ? 'deep' : 'template-missing');
            }
            if ($reason !== null) {
                $parts[] = ['id' => $id, 'area' => $kind] + $more + ['now' => $this->partState($id), 'action' => 'refused', 'reason' => $reason, 'message' => self::notMade($reason, $kind, $out['missing'] ?? null)];
                continue;
            }
            $this->planOne($kind, $id, $out['source'], $more, $for, $parts, $writes, true);
            foreach ($out['sidebars'] as $name => $partSlug) {
                $sidebars[$name] ??= $partSlug;
            }
        }
        $n = 0;
        foreach ($sidebars as $name => $partSlug) {
            $id = Site::PART_PREFIX . $name;
            // The part's name to show, which is the site's own (not in the words of who imports).
            // (Numbered: a name of the theme's in the name to show could be longer than a part's name may be.)
            $label = ++$n === 1 ? 'サイドバー' : 'サイドバー ' . $n;
            // The parts people make an import may make at once, as a classic theme's (MAX_SOURCE_PARTS):
            // past them, refused, and the layouts that use them with them.
            if ($n > self::MAX_SOURCE_PARTS) {
                $parts[] = ['id' => $id, 'area' => 'part', 'name' => $name, 'label' => $label, 'file' => $files['parts'][$partSlug]['name'], 'now' => $this->partState($id), 'action' => 'refused', 'reason' => 'too-many-parts', 'message' => Words::say('import-theme.refused.too-many-parts', ['max' => self::MAX_SOURCE_PARTS])];
                continue;
            }
            [$out, $reason] = $made(fn (): array => $content->sidebar($files['parts'][$partSlug]['markup'], $theme + ['self' => 'part:' . $partSlug]), 'sidebar ' . $n);
            $more = ['name' => $name, 'label' => $label] + $info($out, $files['parts'][$partSlug]['name']);
            if ($out !== null && $reason === null && $out['empty']) {
                $reason = 'empty';
            }
            if ($reason !== null) {
                $parts[] = ['id' => $id, 'area' => 'part'] + $more + ['now' => $this->partState($id), 'action' => 'refused', 'reason' => $reason, 'message' => self::whyNot($reason)];
                continue;
            }
            $this->planOne('part', $id, $out['source'], $more, $for, $parts, $writes, true);
        }
        $this->refuseLayoutsOfRefusedParts($parts, $writes);
    }

    /** Why a part is not made, in the screen's words. */
    private static function whyNot(string $reason): string
    {
        return Words::say(self::REFUSED[$reason] ?? self::REFUSED['unconvertible']);
    }

    /** Why a template makes no layout, in the screen's words. */
    private static function notMade(string $reason, string $kind, ?string $missing): string
    {
        $area = ['area' => self::wordsOf($kind)];
        $list = $missing === 'PostList';
        return match ($reason) {
            'plain' => Words::say('import-theme.refused.plain', $area),
            'deep' => Words::say($list ? 'import-theme.refused.list-deep' : 'import-theme.refused.content-deep', $area),
            'template-missing' => Words::say($list ? 'import-theme.refused.no-list' : 'import-theme.refused.no-content', $area),
            default => self::whyNot($reason),
        };
    }

    // ------------------------------------------------------------ a classic theme's sources

    /**
     * POST with "sources" (a classic theme's header, footer and top page, classic-theme-import.md §3.6):
     * checked, or written as write() writes a block theme's parts.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function fromSources(array $input): array
    {
        if (!is_bool($input['dryRun'] ?? null) || !is_array($input['sources']) || array_key_exists('files', $input)) {
            return [400, ['ok' => false, 'reason' => 'bad-request']];
        }
        try {
            $plan = $this->planSources($input['sources']);
            if ($input['dryRun']) {
                return [200, ['ok' => true, 'dryRun' => true] + $plan['report']];
            }
            return [200, ['ok' => true] + $this->write($plan, $input)];
        } catch (ImportRefused $e) {
            return [$e->status, self::refusal($e->reason, $e->getMessage()) + $e->extra];
        } catch (\Throwable $e) {
            error_log('wge: a classic theme\'s header, footer and top page: ' . get_class($e) . ': ' . $e->getMessage());
            return [500, self::refusal('import-failed', Words::say('import.refused.failed'))];
        }
    }

    /**
     * Each source sent with what it would do, as plan() says it of a block theme's parts: make the part,
     * layout or top page, replace its draft (asking first where someone wrote in it or it is published),
     * nothing (the same), or refused (a source this site would not save as a draft, the top page of a
     * site without pages, a layout or a part of people where the site takes none). sources: {header,
     * footer, top, post, posts, page, front: a source, or null for "not this one"; parts: [{name, label,
     * source}], the parts people make (a classic theme's sidebars, part-<name>, label their name to show)}.
     */
    private function planSources(array $sources): array
    {
        $for = $this->api->forImport();
        $refused = self::refusedFor($for);
        if ($refused !== null) {
            throw new ImportRefused(409, 'import-site', $refused);
        }
        $bad = static fn () => new ImportRefused(400, 'bad-request', Words::say('import-theme.refused.bad-request'));
        if ($sources === [] || array_is_list($sources) || array_diff(array_keys($sources), [...array_keys(self::SOURCE_AREAS), 'parts']) !== []) {
            throw $bad();
        }
        $userParts = $sources['parts'] ?? [];
        unset($sources['parts']);
        if (!is_array($userParts) || !array_is_list($userParts) || count($userParts) > self::MAX_SOURCE_PARTS) {
            throw $bad();
        }
        $limit = self::limit((string) ini_get('post_max_size'), (string) ini_get('memory_limit'));
        $total = 0;
        foreach ($sources as $source) {
            if ($source !== null && !is_string($source)) {
                throw $bad();
            }
            $total += strlen((string) $source);
        }
        $names = [];
        foreach ($userParts as $p) {
            if (!is_array($p) || count($p) !== 3 || array_diff(['name', 'label', 'source'], array_keys($p)) !== [] || !is_string($p['name']) || !is_string($p['source']) || isset($names[$p['name']])) {
                throw $bad();
            }
            $names[$p['name']] = true;
            $total += strlen($p['source']);
        }
        if ($total > $limit) {
            throw new ImportRefused(413, 'import-too-large', Words::say('import-theme.refused.sources-too-large', ['limit' => self::megabytes($limit)]));
        }
        $parts = [];
        $writes = [];
        foreach (self::SOURCE_AREAS as $area => $id) {
            if (array_key_exists($area, $sources)) {
                $this->planOne($area, $id, $sources[$area], [], $for, $parts, $writes);
            }
        }
        foreach ($userParts as $p) {
            $this->planOne('part', Site::PART_PREFIX . $p['name'], $p['source'], ['name' => $p['name'], 'label' => $p['label']], $for, $parts, $writes);
        }
        $this->refuseLayoutsOfRefusedParts($parts, $writes);
        foreach ($parts as &$p) {
            unset($p['now']['draft']);
        }
        unset($p);
        $report = ['site' => ['pages' => $for['site'], 'blog' => $for['blog']], 'parts' => $parts, 'counts' => ['write' => count($writes)]];
        return ['report' => $report, 'writes' => $writes];
    }

    /**
     * One area (header, footer, top page, a layout) or part people make (area "part", with its name and
     * its name to show in $more): what it would do to the site's page (make it, replace its draft, asking
     * first where someone wrote in it or it is published, nothing for the same, or refused: refusedSource),
     * and what to write. $ours: a source converted here (a block theme's), not sent converted.
     */
    private function planOne(string $area, string $id, ?string $source, array $more, array $for, array &$parts, array &$writes, bool $ours = false): void
    {
        $now = $this->partState($id);
        $part = ['id' => $id, 'area' => $area] + $more + ['now' => $now];
        if ($source === null) {
            $parts[] = $part + ['action' => 'none'];
            return;
        }
        $why = $this->refusedSource($area, $id, $source, $for, $more['label'] ?? null, $ours);
        if ($why !== null) {
            $parts[] = $part + ['action' => 'refused', 'reason' => $why[0], 'message' => $why[1]];
            return;
        }
        $action = match (true) {
            $now['state'] === 'none' => 'create',
            $now['draft'] === $source => 'same',
            default => 'replace',
        };
        // A part people make is made with its words (「共通パーツとして保存…」), so one there is never
        // replaced without the admin saying so, even one never saved since (the review of E3b, L-2).
        $confirm = $action === 'replace' && ($area === 'part' || $now['state'] !== 'untouched');
        // (A converted source is sent back to be shown: one sent converted is the screen's already.)
        $parts[] = $part + ($ours ? ['source' => $source] : []) + ['action' => $action, 'confirm' => $confirm];
        if ($action !== 'same') {
            $writes[$id] = ['area' => $area, 'words' => self::wordsOf($area, $more['label'] ?? null), 'source' => $source, 'revision' => $now['revision'], 'confirm' => $confirm]
                + (isset($more['label']) ? ['label' => $more['label']] : []);
        }
    }

    /**
     * A layout naming a part this request's check refused is not written alone: it could not be
     * published (part-missing) until someone made the part (the review of E3b, information).
     */
    private function refuseLayoutsOfRefusedParts(array &$parts, array &$writes): void
    {
        $refusedParts = [];
        foreach ($parts as $p) {
            if ($p['area'] === 'part' && $p['action'] === 'refused') {
                $refusedParts[$p['name']] = true;
            }
        }
        foreach ($parts as &$p) {
            if ($refusedParts === [] || !isset(self::LAYOUT_AREAS[$p['area']]) || !in_array($p['action'], ['create', 'replace'], true)) {
                continue;
            }
            $named = array_values(array_filter($this->partNamesIn($writes[$p['id']]['source']), static fn (string $n): bool => isset($refusedParts[$n])));
            if ($named !== []) {
                unset($writes[$p['id']], $p['confirm']);
                $p['action'] = 'refused';
                $p['reason'] = 'part-refused';
                $p['message'] = Words::say('import-theme.refused.part-refused', ['names' => self::listed($named), 'area' => self::wordsOf($p['area'])]);
            }
        }
        unset($p);
    }

    /** An area, or a part people make (area "part") with its name to show, in the screen's words. */
    private static function wordsOf(string $area, mixed $label = null): string
    {
        return $area === 'part' ? Words::say('import-theme.area.part', ['label' => is_string($label) ? $label : '']) : Words::say(self::AREA_WORDS[$area]);
    }

    /** Names one after another, in the screen's words. */
    private static function listed(array $names): string
    {
        return implode(Words::say('import-theme.found.separator'), $names);
    }

    /** Why a classic theme's source is not written: [reason, the screen's words], or null. */
    private function refusedSource(string $area, string $id, string $source, array $for, mixed $label = null, bool $ours = false): ?array
    {
        $words = self::wordsOf($area, $label);
        // (Neither the parts nor the top page can be deleted: none is in the bin.)
        if ($area === 'top' && !$for['site']) {
            return ['no-top', Words::say('import-theme.refused.no-top')];
        }
        // A layout only where the site takes it (its own parts; a post's and a list's with its blog).
        if (isset(self::LAYOUT_AREAS[$area]) && $this->api->layoutKind($id) === null) {
            return ['no-layout', Words::say('import-theme.refused.no-layout', ['area' => $words])];
        }
        if ($area === 'part') {
            if (!Api::partLabelValid($label)) {
                return ['invalid-label', Words::say('import-theme.refused.part-label')];
            }
            $why = $this->api->userPartRefusal($id);
            if ($why !== null) {
                return $why;
            }
        }
        $problem = $this->api->draftProblem($id, $source);
        if ($problem !== null) {
            // The editor's words for it speak of what is typed in the editor: the code alone here.
            $said = $problem[1];
            return ['invalid', Words::say('import-theme.refused.not-a-draft', ['area' => $words, 'code' => (string) ($said['code'] ?? $said['reason'] ?? 'invalid')])];
        }
        // A source sent converted (a classic theme's, made in the browser) holds only what that conversion
        // writes; one converted here (a block theme's, $ours) is held by the converter's tests instead, but
        // for the names read aloud, the pictures and the slots, held to the same as a classic theme's (the
        // review of #200, L-1: a menu's name of the theme's with what turns the words around it).
        $other = $this->componentsOutside($source, isset(self::LAYOUT_AREAS[$area]), $ours);
        if ($other !== []) {
            return ['unexpected', self::unexpected($other, $words)];
        }
        return null;
    }

    /** Why a source holding what componentsOutside found is not written, in the screen's words. */
    private static function unexpected(array $other, string $words): string
    {
        return Words::say('import-theme.refused.unexpected', ['names' => self::listed($other), 'area' => $words]);
    }

    /**
     * The components of a source (one that parses) not in SOURCE_COMPONENTS (with LAYOUT_COMPONENTS in
     * a layout), each once, five at most; and what the conversion never writes in those it does (the
     * review of E3b, information): a slot (a page fills none of these), a picture other than the
     * placeholder (WpContent::PLACEHOLDER, this site's), a name read aloud (aria-label) with words that
     * turn or hide those around them (Plugins::wordsProblem). $marksOnly: those three alone, whatever the
     * components (a block theme's source, converted here: the review of #200, L-1). In the screen's words.
     *
     * @return list<string>
     */
    private function componentsOutside(string $source, bool $layout = false, bool $marksOnly = false): array
    {
        $allowed = $layout ? [...self::SOURCE_COMPONENTS, ...self::LAYOUT_COMPONENTS] : self::SOURCE_COMPONENTS;
        $out = [];
        $stack = [$this->format->parse($source)];
        while ($stack !== []) {
            $n = array_pop($stack);
            if (!in_array($n->type, ['document', 'text', 'comment'], true)) {
                if (!$marksOnly && !in_array($n->type, $allowed, true)) {
                    $out[$n->type] = $n->type;
                }
                if (array_key_exists('slot', $n->props)) {
                    $out[$n->type . ' slot'] = Words::say('import-theme.found.slot', ['part' => $n->type]);
                }
                if ($n->type === 'Image' && ($n->props['src'] ?? null) !== WpContent::PLACEHOLDER) {
                    $out['Image src'] = Words::say('import-theme.found.image');
                }
                $named = $n->props['aria-label'] ?? null;
                if (is_string($named) && $named !== '' && Plugins::wordsProblem($named) !== null) {
                    $out[$n->type . ' aria-label'] = Words::say('import-theme.found.aria-label', ['part' => $n->type]);
                }
            }
            foreach ($n->children ?? [] as $kid) {
                $stack[] = $kid;
            }
        }
        return array_slice(array_values($out), 0, 5);
    }

    /** The parts a source (one that parses) names (<Part name>), each once. @return list<string> */
    private function partNamesIn(string $source): array
    {
        $out = [];
        $stack = [$this->format->parse($source)];
        while ($stack !== []) {
            $n = array_pop($stack);
            if ($n->type === 'Part' && is_string($n->props['name'] ?? null)) {
                $out[$n->props['name']] = true;
            }
            foreach ($n->children ?? [] as $kid) {
                $stack[] = $kid;
            }
        }
        return array_keys($out);
    }

    // ------------------------------------------------------------ the import

    /**
     * The drafts written, all or none, in one transaction: each part still as the check saw it (its
     * revision, or not there; else 409 import-busy), a draft someone wrote in replaced only when the
     * admin confirmed it (else 409 import-confirm). Nothing is published.
     */
    private function write(array $plan, array $input): array
    {
        $expected = $input['expected'] ?? null;
        $confirmed = $input['confirm'] ?? [];
        if (!is_array($expected) || !is_array($confirmed)) {
            throw new ImportRefused(400, 'bad-request', Words::say('import-theme.refused.bad-request'));
        }
        foreach ($plan['writes'] as $id => $w) {
            if (array_key_exists($id, $expected) && $expected[$id] !== null && !is_int($expected[$id])) {
                throw new ImportRefused(400, 'bad-request', Words::say('import-theme.refused.bad-request'));
            }
            $words = $w['words'] ?? self::wordsOf($w['area']);
            // A part the check had nothing to write for (the same as its draft), changed since: as below.
            if (!array_key_exists($id, $expected)) {
                throw new ImportRefused(409, 'import-busy', self::busy($words));
            }
            if ($w['confirm'] && !in_array($id, $confirmed, true)) {
                throw new ImportRefused(409, 'import-confirm', Words::say('import-theme.refused.confirm', ['area' => $words]));
            }
        }
        $report = $plan['report'];
        if ($plan['writes'] === []) {
            return $report + ['written' => []];
        }
        $written = [];
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($plan['writes'] as $id => $w) {
                // Read again under the lock: another screen may have saved the part since the check.
                $now = $this->partState($id);
                if ($now['revision'] !== $expected[$id] || $now['revision'] !== $w['revision']) {
                    throw new ImportRefused(409, 'import-busy', self::busy($w['words'] ?? self::wordsOf($w['area'])));
                }
                $state = (new PageStore($this->db, $id, $this->now))->importDraft($w['source']);
                // A part people make: its name to show (as loadPart gives it), in the same transaction.
                if (isset($w['label'])) {
                    $this->api->importedPartLabel($id, $w['label']);
                }
                $written[] = ['id' => $id, 'area' => $w['area'], 'revision' => $state['draft']['revision'], 'replaced' => $now['state'] !== 'none'];
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return $report + ['written' => $written];
    }

    // ------------------------------------------------------------ the site's parts

    /**
     * A part of the site as it is now: "none" (never made), "untouched" (made, nobody wrote in it, not
     * published), "draft" (written in, not published), "published" (its draft is what is published),
     * "changed" (published, with changes not published yet); its draft's revision and source.
     *
     * @return array{state: string, revision: ?int, draft: ?string}
     */
    private function partState(string $id): array
    {
        $q = $this->db->prepare('SELECT draft_source, draft_revision, draft_saved_at, published FROM pages WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['state' => 'none', 'revision' => null, 'draft' => null];
        }
        $draft = (string) $row['draft_source'];
        $state = 'draft';
        if ($row['published'] !== null) {
            $live = $this->db->prepare('SELECT source FROM versions WHERE page = ? AND id = ?');
            $live->execute([$id, (int) $row['published']]);
            $state = $live->fetchColumn() === $draft ? 'published' : 'changed';
        } elseif ($row['draft_saved_at'] === null) {
            $state = 'untouched';
        }
        return ['state' => $state, 'revision' => (int) $row['draft_revision'], 'draft' => $draft];
    }

    // ------------------------------------------------------------ helpers

    /** Why this site cannot take a theme's parts, or null. */
    private static function refusedFor(array $for): ?string
    {
        if ($for['edition']) {
            return Words::say('import.refused.edition');
        }
        if (!$for['site'] && !$for['blog']) {
            return Words::say('import.refused.no-site-kind');
        }
        return null;
    }

    /** All the files the screen may send at most: MAX_TOTAL, or less where the server takes less (as an export's, WpImport::screenLimit). */
    public static function limit(string $postMaxSize, string $memoryLimit): int
    {
        return min(self::MAX_TOTAL, WpImport::screenLimit($postMaxSize, $memoryLimit));
    }

    /** A page's address from the site's root (Site::relink makes it relative when published). */
    private static function pageHref(string $path): string
    {
        if ($path === 'index.html') {
            return '/';
        }
        return str_ends_with($path, '/index.html') ? '/' . substr($path, 0, -10) : '/' . $path;
    }

    /** An address from the root as a key that finds it however it is written ("/about/", "/about", "/about.html", "/about/index.html"). */
    private static function key(string $href): string
    {
        $path = strtolower(rawurldecode((string) parse_url($href, PHP_URL_PATH)));
        $path = (string) preg_replace('#(?:/index)?\.html$#', '', $path);
        return trim($path, '/');
    }

    /** Words as one line: tags off, character references read, every space one space. */
    private static function line(string $raw): string
    {
        $text = html_entity_decode(strip_tags(self::utf8($raw)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/[\s\x{00A0}\x00-\x1f\x7f]+/u', ' ', $text));
    }

    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /** A file's name as said in the report: its last part, one line, 200 characters at most. */
    private static function fileName(string $name): string
    {
        $folder = self::folderOf($name);
        $name = self::line(basename(str_replace('\\', '/', $name)));
        $name = $name === '' ? Words::say('import.file.no-name') : $name;
        return mb_substr(($folder === null ? '' : $folder . '/') . $name, 0, 200);
    }

    /** The folder a file was chosen in (the last one of its name, lower case: "templates"), or null for none. */
    private static function folderOf(string $name): ?string
    {
        $segments = explode('/', str_replace('\\', '/', $name));
        if (count($segments) < 2) {
            return null;
        }
        $folder = strtolower(self::line($segments[count($segments) - 2]));
        return $folder === '' ? null : mb_substr($folder, 0, 100);
    }

    /** Bytes as the screen says them (「1 MB」, a million bytes, as the limits here are counted). */
    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1_000_000, 1, '.', ''), '0'), '.') . ' MB';
    }

    private static function tooLarge(int $limit): string
    {
        return Words::say('import-theme.refused.too-large', ['limit' => self::megabytes($limit)]);
    }

    private static function busy(string $words): string
    {
        return Words::say('import-theme.refused.busy', ['area' => $words]);
    }

    private static function refusal(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
