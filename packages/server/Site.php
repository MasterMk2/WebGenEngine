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
    /** Ids starting so are the site's own parts; only the two above exist. */
    public const PART_PREFIX = 'part-';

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

    /** The site's icon and share picture (site.md §10): a path from the site's root, or an http(s) address. */
    private const SHARED = '#^(?:https?://[^\s"<>]+|/(?!/)(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$#D';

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
     * @param list<string> $first
     */
    public function withOuter(int $depth, array $first): self
    {
        $site = clone $this;
        $site->outerDepth = max(0, $depth);
        $site->outerFirst = array_values(array_unique(array_filter($first, static fn (string $f): bool => $f !== '')));
        return $site;
    }

    /** The site's name on a page in $lang: its name in that language when it has one, else its name. */
    public function nameIn(?string $lang): string
    {
        return $lang === null ? $this->name : ($this->names[$lang] ?? $this->name);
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
    public function iconAt(int $depth): ?string
    {
        return isset($this->share['icon']) ? self::relative($this->share['icon'], str_repeat('../', $depth)) : null;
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
     * marks a link to the blog's contents (/blog/). Other menus are left as they are.
     */
    public static function markCurrent(Node $node, string $path, int $depth): void
    {
        if ($node->type === 'Nav') {
            if (($node->props['current'] ?? null) !== 'auto') {
                return;
            }
            $up = str_repeat('../', $depth);
            $here = ['/' . $path];
            if (str_ends_with('/' . $path, '/index.html')) {
                $here[] = '/' . substr($path, 0, -strlen('index.html'));
            }
            if (str_starts_with($path, 'blog/')) {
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

    /** Where a page goes when no path was given: as before sites (server.md §2.1). */
    public static function defaultPath(string $pageId): string
    {
        return $pageId === 'top' ? 'index.html' : "{$pageId}/index.html";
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
     * only its pictures are rewritten there ($fromRoot false, blog.md §8).
     */
    public function relink(Node $node, int $depth, bool $fromRoot = true): void
    {
        $up = str_repeat('../', $depth);
        foreach ($this->urlAttributes[$node->type] ?? [] as $attr) {
            $value = $node->props[$attr] ?? null;
            if (is_string($value) && ($fromRoot || str_starts_with($value, '../media/'))) {
                $node->props[$attr] = $fromRoot && $this->isOuter($value) ? str_repeat('../', $depth + $this->outerDepth) . substr($value, 1) : self::relative($value, $up);
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->relink($child, $depth, $fromRoot);
        }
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
        if (str_starts_with($value, '../media/')) {
            return $up . substr($value, 3);
        }
        if (!str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return $value;
        }
        $rest = substr($value, 1);
        // At the root, "" or "#x" alone would mean this page, not the site's first one.
        if ($up === '' && ($rest === '' || $rest[0] === '#' || $rest[0] === '?')) {
            return './' . $rest;
        }
        return $up . $rest;
    }
}
