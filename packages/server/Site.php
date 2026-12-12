<?php
// A site of pages (2026-11-24): each page is written where its path says (exhibitors.html,
// en/index.html), WGE keeps a list of the files it wrote so it never removes or overwrites any
// other, and every page gets the site's header and footer. Spec: docs/design/site.md.

declare(strict_types=1);

namespace WebGenEngine\Server;

use WebGenEngine\Source\Node;

final class Site
{
    /** The site's header and footer: kept as pages, drafted and published the same way (site.md §5). */
    public const HEADER = 'part-header';
    public const FOOTER = 'part-footer';
    /**
     * Ids starting so are the site's own parts: the two above (and each language's), and since
     * 2026-12-11 the parts its people make (共通パーツ, nocode-plugins.md §2.6), part-<name>.
     */
    public const PART_PREFIX = 'part-';
    /**
     * Names a part people make may not take: the header's and footer's (each language's too, header-…
     * and footer-…), and the layouts' (classic-theme-import.md §3.7: part-post, part-posts, part-page,
     * part-front, and part-page-… and part-front-… for each other language; layoutKind).
     */
    public const RESERVED_PARTS = ['header', 'footer', 'post', 'posts', 'page', 'front'];
    /**
     * The layouts (レイアウト in the screens; source-format.md §14): a post's, the list of posts', a
     * page's and the top page's frame, each kept as a page part-<kind>, drafted and published as the
     * header is. A page and the top page have each other language's too (part-page-en, i18n.md §5);
     * the blog is in the main language only.
     */
    public const LAYOUT_KINDS = ['post', 'posts', 'page', 'front'];
    /** A part's name, as the source writes it in <Part name> (an ident, SourceFormat::IDENT and MAX_IDENT). */
    private const PART_NAME = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    private const MAX_PART_NAME = 32;
    /**
     * The page shown for an address the site does not have (site.md §11): a page as the others, with
     * an id no page of a person's can have (part-… are the site's own, and pageIdFor never makes
     * one) and its path fixed. Not one of the parts: it has a title and a file of its own.
     */
    public const NOT_FOUND = 'part-404';
    public const NOT_FOUND_PATH = '404.html';

    /** Lower-case names joined by "/", ending in .html; three folders at most (site.md §3). */
    private const PATH = '#^(?:[a-z0-9][a-z0-9-]{0,63}/){0,3}[a-z0-9][a-z0-9-]{0,63}\.html$#D';
    /** First folders WGE uses itself. */
    private const RESERVED = ['media', 'blog'];
    public const MAX_NAME = 120;

    /** The languages a site may have, with the names its language switch shows (i18n.md §1, §4). */
    public const LANG_NAMES = ['ja' => '日本語', 'en' => 'English'];

    /** @var array<string, list<string>> the attributes of type url, by component */
    private array $urlAttributes = [];

    /**
     * A past edition is written in a folder of the site (editions.md §5, §9): its addresses from the
     * root stay in that folder, but those whose first folder is one of these (the blog, other past
     * editions) mean the site's own root, $outerDepth folders up from the edition's.
     *
     * @var list<string>
     */
    private array $outerFirst = [];
    private int $outerDepth = 0;
    /**
     * Of those, the ones seen at another address (an edition at an address of its own, or the site's
     * own top seen from one; editions.md §14.11.3): by the first folder, the absolute address that
     * takes the place of "/<first>".
     *
     * @var array<string, string>
     */
    private array $outerUrls = [];

    /** The site's icon and share picture (site.md §10): a path from the site's root, or an http(s) address. */
    private const SHARED = '#^(?:https?://[^\s"<>]+|/(?!/)(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$#D';

    /**
     * Search Console's token (docs/design/analytics.md): the content of the google-site-verification
     * tag it gives, a SHA-256 in base64url: 43 letters, digits, "-" and "_" (as the renderer's check).
     */
    private const VERIFICATION = '/^[A-Za-z0-9_-]{43}$/D';
    /** Google Analytics' measurement ID (GA4): "G-" and capital letters and digits (as the renderer's check). */
    private const MEASUREMENT_ID = '/^G-[A-Z0-9]{4,20}$/D';
    /**
     * The site's own file that sets Google Analytics up (analytics.md): beside the plugins' scripts,
     * never a page's path (those start with a letter or digit). Pages load it with Google's tag.
     */
    public const ANALYTICS_FILE = '_wge/analytics.js';
    /** Its first line, by which WGE knows a file it wrote where it keeps no list of them (a blog alone). */
    public const ANALYTICS_HEADER = "// WebGenEngine: Google Analytics, from the site's settings (written by WebGenEngine; do not edit).\n";
    /** Google Tag Manager's container ID (a web container): "GTM-" and capital letters and digits (as the renderer's check). */
    private const CONTAINER_ID = '/^GTM-[A-Z0-9]{4,20}$/D';
    /**
     * The site's own file that sets Google Tag Manager's queue up (docs/design/tag-manager.md): beside
     * the plugins' scripts, as Google Analytics' is. Pages load it, then the container.
     */
    public const TAG_MANAGER_FILE = '_wge/tag-manager.js';
    /** Its first line, by which WGE knows a file it wrote where it keeps no list of them (a blog alone). */
    public const TAG_MANAGER_HEADER = "// WebGenEngine: Google Tag Manager, from the site's settings (written by WebGenEngine; do not edit).\n";

    public static function validVerification(string $token): bool
    {
        return preg_match(self::VERIFICATION, $token) === 1;
    }

    public static function validMeasurementId(string $id): bool
    {
        return preg_match(self::MEASUREMENT_ID, $id) === 1;
    }

    public static function validContainerId(string $id): bool
    {
        return preg_match(self::CONTAINER_ID, $id) === 1;
    }

    /**
     * The file that sets Google Tag Manager up: the lines Google's code runs in the page before the
     * container comes (a queue, dataLayer, and the time it began), as a file of the site's, so that no
     * script is written in a page (rendering.md §5). The same for every container (its ID is in the
     * container's address). ASCII only.
     */
    public static function tagManagerScript(): string
    {
        return self::TAG_MANAGER_HEADER
            . "window.dataLayer = window.dataLayer || [];\n"
            . "function gtag() { dataLayer.push(arguments); }\n"
            . "gtag('js', new Date());\n";
    }

    /**
     * What the head of a page $depth folders down (or at the site's path from the host's root, up())
     * says of Google Tag Manager (rendering.md §5): the container's ID, the site's file with its
     * version, and its hash.
     *
     * @return array{id: string, src: string, integrity: string}
     */
    public static function tagManagerHead(string $id, int|string $depth): array
    {
        $bytes = self::tagManagerScript();
        return [
            'id' => $id,
            'src' => self::up($depth) . self::TAG_MANAGER_FILE . '?v=' . substr(hash('sha256', $bytes), 0, 16),
            'integrity' => 'sha384-' . base64_encode(hash('sha384', $bytes, true)),
        ];
    }

    /**
     * The file that sets Google Analytics up for $id: Google's own lines (a queue, dataLayer, that
     * Google's tag reads when it comes), as a file of the site's, so that no script is written in a
     * page (rendering.md §5). ASCII only.
     */
    public static function analyticsScript(string $id): string
    {
        return self::ANALYTICS_HEADER
            . "window.dataLayer = window.dataLayer || [];\n"
            . "function gtag() { dataLayer.push(arguments); }\n"
            . "gtag('js', new Date());\n"
            . "gtag('config', '" . $id . "');\n";
    }

    /**
     * What the head of a page $depth folders down (or at the site's path from the host's root, up())
     * says of Google Analytics (rendering.md §5): the ID, the site's file with its version, and its
     * hash, so that a file changed after it was written is not run.
     *
     * @return array{id: string, src: string, integrity: string}
     */
    public static function analyticsHead(string $id, int|string $depth): array
    {
        $bytes = self::analyticsScript($id);
        return [
            'id' => $id,
            'src' => self::up($depth) . self::ANALYTICS_FILE . '?v=' . substr(hash('sha256', $bytes), 0, 16),
            'integrity' => 'sha384-' . base64_encode(hash('sha384', $bytes, true)),
        ];
    }

    /**
     * @param list<string>|null $langs the site's languages, the main one first (WGE_SITE_LANGS,
     *   i18n.md); null for a site in one language, as before
     * @param array{icon?: string, image?: string, pageType?: string} $share the site's icon, its
     *   share picture and the og:type of its pages other than a folder's index (site.md §10), as
     *   parseShare gives them; none, as before
     * @param array<string, string> $names the site's name in its other languages (WGE_SITE_NAME_EN,
     *   i18n.md §1), as parseNames gives them; none, the one name in every language as before
     */
    public function __construct(private readonly string $name, array $schema, private readonly ?array $langs = null, private readonly array $share = [], private readonly array $names = [])
    {
        $this->urlAttributes = self::urlAttributesOf($schema);
    }

    /**
     * The attributes that hold addresses, by component: those of type url, and an Embed's (the address
     * of a page of this site, /map/viewer.html, is made relative too).
     *
     * @return array<string, list<string>>
     */
    public static function urlAttributesOf(array $schema): array
    {
        $out = [];
        foreach ($schema['components'] as $c) {
            foreach ($c['attributes'] as $a) {
                if ($a['type'] === 'url' || $a['type'] === 'embed') {
                    $out[$c['name']][] = $a['name'];
                }
            }
        }
        return $out;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The same site written $depth folders below the site's root (a past edition, editions.md §9):
     * an address from the root whose first folder is one of $first is written to the site's root,
     * every other one stays in the edition's folder.
     *
     * Those named in $absolute (by the first folder, an absolute address without its last "/") are
     * written as that address instead, whatever the page's depth (editions.md §14.11.3).
     *
     * @param list<string> $first
     * @param array<string, string> $absolute
     */
    public function withOuter(int $depth, array $first, array $absolute = []): self
    {
        $site = clone $this;
        $site->outerDepth = max(0, $depth);
        $site->outerFirst = array_values(array_unique(array_filter($first, static fn (string $f): bool => $f !== '')));
        $site->outerUrls = array_filter($absolute, static fn (string $url, string|int $f): bool => in_array((string) $f, $site->outerFirst, true) && preg_match('#^https?://[^\s"<>]+$#D', $url) === 1, ARRAY_FILTER_USE_BOTH);
        return $site;
    }

    /** The site's name on a page in $lang: its name in that language when it has one, else its name. */
    public function nameIn(?string $lang): string
    {
        return $lang === null ? $this->name : ($this->names[$lang] ?? $this->name);
    }

    /**
     * A page's title in the browser's tab and the search results (rendering.md §5.2): its own title,
     * " – " and the site's $name; the name alone when the title is the name or empty; without a name,
     * the title as it is.
     */
    public static function titled(string $title, string $name): string
    {
        if ($name === '') {
            return $title;
        }
        return $title === '' || $title === $name ? $name : $title . ' – ' . $name;
    }

    /**
     * $head for the renderer, with the <title> of a page titled $title (head.documentTitle, rendering.md
     * §5) when it says other than the title: the title with $name (titled), or $name alone on a top
     * page ($top). og:title and the structured data keep $title.
     *
     * @param array<string, mixed> $head
     * @return array<string, mixed>
     */
    public static function titledHead(array $head, string $title, string $name, bool $top = false): array
    {
        $shown = $top && $name !== '' ? $name : self::titled($title, $name);
        return $shown === $title ? $head : $head + ['documentTitle' => $shown];
    }

    /**
     * The site's name in its languages other than the main one (i18n.md §1), each read by $read from
     * its own setting (WGE_SITE_NAME_EN; siteNameEn on a rental server): one line, as WGE_SITE_NAME;
     * "" leaves it out. The main language's name is WGE_SITE_NAME, and a language the site does not
     * have is not read. A string says what is wrong.
     *
     * @param list<string>|null $langs the site's languages, the main one first
     * @param \Closure(string): string $read a language's setting, "" when there is none
     * @return array<string, string>|string
     */
    public static function parseNames(?array $langs, \Closure $read): array|string
    {
        $names = [];
        foreach (array_slice($langs ?? [], 1) as $lang) {
            $name = trim($read($lang));
            if ($name === '') {
                continue;
            }
            if (!self::validName($name)) {
                return "the site's name in {$lang} must be one line of " . self::MAX_NAME . ' characters or fewer';
            }
            $names[$lang] = $name;
        }
        return $names;
    }

    public static function isPart(string $pageId): bool
    {
        return $pageId === self::HEADER || $pageId === self::FOOTER;
    }

    /**
     * Whether $pageId is a part people make (nocode-plugins.md §2.6): part-<name>, the name one a
     * source may name (<Part name>) and none of RESERVED_PARTS, nor header-… or footer-….
     */
    public static function isUserPart(string $pageId): bool
    {
        if (!str_starts_with($pageId, self::PART_PREFIX)) {
            return false;
        }
        $name = substr($pageId, strlen(self::PART_PREFIX));
        // Nor a layout's in another language (page-en, front-en; layoutKind).
        foreach (array_keys(self::LANG_NAMES) as $lang) {
            if ($name === 'page-' . $lang || $name === 'front-' . $lang) {
                return false;
            }
        }
        return strlen($name) <= self::MAX_PART_NAME && preg_match(self::PART_NAME, $name) === 1 && !in_array($name, self::RESERVED_PARTS, true)
            && !str_starts_with($name, 'header-') && !str_starts_with($name, 'footer-');
    }

    /** The name of the part $pageId (part-<name>) as a source writes it. */
    public static function partName(string $pageId): string
    {
        return substr($pageId, strlen(self::PART_PREFIX));
    }

    /** @return list<string>|null the site's languages, the main one first; null without WGE_SITE_LANGS */
    public function langs(): ?array
    {
        return $this->langs;
    }

    /**
     * WGE_SITE_LANGS read (i18n.md §1): language codes joined by ",", the main one first, each
     * once, two at least, and only those WGE has words for (ja, en). Null when it is not that.
     *
     * @return list<string>|null
     */
    public static function parseLangs(string $value): ?array
    {
        $langs = array_map('trim', explode(',', $value));
        foreach ($langs as $lang) {
            if (!array_key_exists($lang, self::LANG_NAMES)) {
                return null;
            }
        }
        return count($langs) >= 2 && count(array_unique($langs)) === count($langs) ? $langs : null;
    }

    /**
     * WGE_SITE_ICON, WGE_SITE_IMAGE and WGE_SITE_PAGE_TYPE read (site.md §10): the icon and the share
     * picture each a path from the site's root (/img/icon.png) or an http(s) address, the type
     * "website" or "article"; "" leaves one out. A string says what is wrong.
     *
     * @return array{icon?: string, image?: string, pageType?: string}|string
     */
    public static function parseShare(string $icon, string $image, string $pageType): array|string
    {
        $share = [];
        foreach (['icon' => $icon, 'image' => $image] as $key => $value) {
            if ($value === '') {
                continue;
            }
            if (strlen($value) > 2000 || preg_match(self::SHARED, $value) !== 1) {
                return "the site's {$key} must be a path from the site's root (/img/x.png) or an http(s) address";
            }
            $share[$key] = $value;
        }
        if ($pageType !== '' && $pageType !== 'website' && $pageType !== 'article') {
            return 'the type of the site\'s pages must be website or article';
        }
        if ($pageType === 'article') {
            $share['pageType'] = $pageType;
        }
        return $share;
    }

    /** The site's icon as a page $depth folders down links it, or null without one (site.md §10). */
    public function iconAt(int|string $depth): ?string
    {
        return isset($this->share['icon']) ? self::relative($this->share['icon'], self::up($depth)) : null;
    }

    /**
     * What goes before an address from the site's root on a page: "../" for each folder the page is
     * down ($at, a number), or the site's own path from the host's root ($at, a string such as
     * "/fest/"), for the page shown at any address (site.md §11).
     */
    public static function up(int|string $at): string
    {
        return is_string($at) ? $at : str_repeat('../', $at);
    }

    /**
     * The path of the site's address from its host's root, "/" or "/fest/", for the page shown at any
     * address (site.md §11); null without an address, or when a folder of it is not plain letters,
     * digits and . _ ~ - (it is written in .htaccess too, which takes ASCII only).
     */
    public static function rootOf(?string $siteUrl): ?string
    {
        if ($siteUrl === null || preg_match('#^https?://[^/?\#\s"<>]+(/[^?\#]*)?$#D', $siteUrl, $m) !== 1) {
            return null;
        }
        $path = rtrim($m[1] ?? '', '/') . '/';
        return preg_match('#^/(?:[A-Za-z0-9._~-]+/)*$#D', $path) === 1 && preg_match('#(^|/)\.{1,2}/#', $path) !== 1 ? $path : null;
    }

    /** The site's share picture as written in its settings (a path from the root or an address), or null. */
    public function image(): ?string
    {
        return $this->share['image'] ?? null;
    }

    /** The og:type of the page at $path: "article" for one not a folder's index when the site says so. */
    public function typeOf(string $path): string
    {
        return ($this->share['pageType'] ?? 'website') === 'article' && preg_match('#(^|/)index\.html$#D', $path) !== 1 ? 'article' : 'website';
    }

    /**
     * Marks, in place, the page being written in its menus that ask for it (Nav current="auto",
     * rendering.md §7.13): in such a menu, a link to the page at $path (as seen from it, after
     * relink) gets aria-current="page" and every other link loses one. A page of the blog (blog/…)
     * marks a link to the blog's contents (/blog/). Other menus are left as they are. A null $path
     * is no page of the site (the page for addresses not found, §11): no link is marked.
     */
    public static function markCurrent(Node $node, ?string $path, int|string $depth): void
    {
        if ($node->type === 'Nav') {
            if (($node->props['current'] ?? null) !== 'auto') {
                return;
            }
            $up = self::up($depth);
            $here = $path === null ? [] : ['/' . $path];
            if ($path !== null && str_ends_with('/' . $path, '/index.html')) {
                $here[] = '/' . substr($path, 0, -strlen('index.html'));
            }
            if ($path !== null && str_starts_with($path, 'blog/')) {
                array_push($here, '/blog/', '/blog/index.html');
            }
            $here = array_map(static fn (string $p): string => self::relative($p, $up), $here);
            foreach ($node->children ?? [] as $link) {
                if ($link->type !== 'NavLink') {
                    continue;
                }
                if (in_array($link->props['href'] ?? null, $here, true)) {
                    $link->props['aria-current'] = 'page';
                } else {
                    unset($link->props['aria-current']);
                }
            }
            return;
        }
        foreach ($node->children ?? [] as $child) {
            self::markCurrent($child, $path, $depth);
        }
    }

    /** A language's own header or footer (i18n.md §5): part-header-en for part-header and en. */
    public static function partIn(string $part, string $lang): string
    {
        return $part . '-' . $lang;
    }

    /** The id of the layout of $kind (LAYOUT_KINDS), in $lang when it is one of the site's other languages. */
    public static function layoutId(string $kind, ?string $lang = null): string
    {
        return self::PART_PREFIX . $kind . ($lang === null ? '' : '-' . $lang);
    }

    /**
     * The kind of layout $pageId is: "post", "posts", "page" or "front" (part-<kind>), or "page" and
     * "front" in one of the site's other languages (part-page-en); null for any other id.
     */
    public function layoutKind(string $pageId): ?string
    {
        foreach (self::LAYOUT_KINDS as $kind) {
            if ($pageId === self::layoutId($kind)) {
                return $kind;
            }
            if ($kind === 'page' || $kind === 'front') {
                foreach (array_slice($this->langs ?? [], 1) as $lang) {
                    if ($pageId === self::layoutId($kind, $lang)) {
                        return $kind;
                    }
                }
            }
        }
        return null;
    }

    /** The language of a layout of one of the site's other languages (part-page-en: "en"); null for the main one's. */
    public function layoutLang(string $pageId): ?string
    {
        foreach (array_slice($this->langs ?? [], 1) as $lang) {
            if (str_ends_with($pageId, '-' . $lang) && $this->layoutKind($pageId) !== null) {
                return $lang;
            }
        }
        return null;
    }

    /** Whether $pageId is the header or footer of one of the site's other languages. */
    public function isLangPart(string $pageId): bool
    {
        foreach (array_slice($this->langs ?? [], 1) as $lang) {
            if ($pageId === self::partIn(self::HEADER, $lang) || $pageId === self::partIn(self::FOOTER, $lang)) {
                return true;
            }
        }
        return false;
    }

    public static function validName(string $name): bool
    {
        return $name !== '' && mb_check_encoding($name, 'UTF-8') && mb_strlen($name) <= self::MAX_NAME && preg_match('/[\x00-\x1f\x7f]/', $name) !== 1;
    }

    public static function validPath(mixed $path): bool
    {
        return is_string($path) && preg_match(self::PATH, $path) === 1 && !in_array(explode('/', $path)[0], self::RESERVED, true);
    }

    /** Where a page goes when no path was given: as before sites (server.md §2.1). The page for
     *  addresses not found has its path fixed (§11). */
    public static function defaultPath(string $pageId): string
    {
        return $pageId === 'top' ? 'index.html' : ($pageId === self::NOT_FOUND ? self::NOT_FOUND_PATH : "{$pageId}/index.html");
    }

    /** Folders below the site's root: index.html is 0, en/index.html is 1. */
    public static function depth(string $path): int
    {
        return substr_count($path, '/');
    }

    /** The page's address under the site's URL: a last index.html is left off (en/index.html → en/). */
    public static function addressOf(string $path): string
    {
        return (string) preg_replace('#(^|/)index\.html$#D', '$1', $path);
    }

    /**
     * Rewrites, in place, the url attributes written from the site's root (/x) and the pictures the
     * editor puts in (../media/x) as addresses relative to a page $depth folders down (site.md §3.1).
     * A blog is a folder of a larger site, so its /x mean that site's root and stay as they are;
     * only its pictures are rewritten there ($fromRoot false, blog.md §8). $depth may be the site's
     * path from its host's root instead ("/fest/", up()): the page shown at any address (§11).
     */
    public function relink(Node $node, int|string $depth, bool $fromRoot = true): void
    {
        $up = self::up($depth);
        foreach ($this->urlAttributes[$node->type] ?? [] as $attr) {
            $value = $node->props[$attr] ?? null;
            if (is_string($value) && ($fromRoot || str_starts_with($value, '../media/'))) {
                $node->props[$attr] = $fromRoot && $this->isOuter($value) ? $this->outerOf($value, $depth) : self::relative($value, $up);
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->relink($child, $depth, $fromRoot);
        }
    }

    // An address from the root that leaves the edition's folder: at another address where it is seen
    // at one (§14.11.3), else up to the site's root.
    private function outerOf(string $value, int|string $depth): string
    {
        $first = $this->firstOf($value);
        if (isset($this->outerUrls[$first])) {
            // What follows the first folder starts with "/", "?", "#" or nothing: the tabs and line
            // breaks a browser drops, dropped (as relative() does).
            return $this->outerUrls[$first] . str_replace(["\t", "\n", "\r"], '', substr($value, 1 + strlen($first)));
        }
        return $this->outerUp($depth) . substr($value, 1);
    }

    /** The first folder of an address from the root, its query and fragment left off. */
    private function firstOf(string $value): string
    {
        return explode('/', (string) preg_replace('/[?#].*$/s', '', substr($value, 1)))[0];
    }

    // The site's root seen from a page of a past edition's folder: up from the page and the folder,
    // or the edition's path from the host's root with its last folders taken off.
    private function outerUp(int|string $depth): string
    {
        if (is_int($depth)) {
            return str_repeat('../', $depth + $this->outerDepth);
        }
        $parts = array_values(array_filter(explode('/', $depth), static fn (string $p): bool => $p !== ''));
        $kept = array_slice($parts, 0, max(0, count($parts) - $this->outerDepth));
        return '/' . ($kept === [] ? '' : implode('/', $kept) . '/');
    }

    /** Whether $value, an address from the root, leaves a past edition's folder for the site's root. */
    private function isOuter(string $value): bool
    {
        if ($this->outerDepth === 0 || !str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return false;
        }
        $first = explode('/', (string) preg_replace('/[?#].*$/s', '', substr($value, 1)))[0];
        return in_array($first, $this->outerFirst, true);
    }

    public static function relative(string $value, string $up): string
    {
        // Judged as a browser reads it: the tabs and line breaks it drops, dropped first (the review of
        // #150; the source's checks let none through, this is for what comes another way).
        $value = str_replace(["\t", "\n", "\r"], '', $value);
        if (str_starts_with($value, '../media/')) {
            return $up . substr($value, 3);
        }
        if (!str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return $value;
        }
        $rest = substr($value, 1);
        // At the root, "" or "#x" alone would mean this page, not the site's first one. And a path that,
        // its "/" taken off, a browser would read as another site's address (a scheme before the first
        // "/": "/https://x", "/http:x"; a "\", read as "/": "/\\x") stays this site's path with "./"
        // (site.md §3.1; the second review of the plugins' parts, 2026-12-11): an Embed's too. So does one
        // that starts with a space or a control character, which a browser drops from the front (the
        // review of #150: " javascript:x" would be javascript:).
        if ($up === '' && ($rest === '' || $rest[0] === '#' || $rest[0] === '?' || $rest[0] === '\\' || ord($rest[0]) <= 0x20 || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $rest) === 1)) {
            return './' . $rest;
        }
        // From the host's root ("/", a page shown at any address of a site at its host's root, §11), a
        // "\" after it would make "/\", another host: "./" between keeps it a path (the review of #150).
        if ($up === '/' && $rest !== '' && $rest[0] === '\\') {
            return '/./' . $rest;
        }
        return $up . $rest;
    }
}
