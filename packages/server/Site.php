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
     * @param list<string>|null $langs the site's languages, the main one first (WGE_SITE_LANGS,
     *   i18n.md); null for a site in one language, as before
     */
    public function __construct(private readonly string $name, array $schema, private readonly ?array $langs = null)
    {
        foreach ($schema['components'] as $c) {
            foreach ($c['attributes'] as $a) {
                // An Embed's address of a page of this site (/map/viewer.html) is made relative too.
                if ($a['type'] === 'url' || $a['type'] === 'embed') {
                    $this->urlAttributes[$c['name']][] = $a['name'];
                }
            }
        }
    }

    public function name(): string
    {
        return $this->name;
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
                $node->props[$attr] = self::relative($value, $up);
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->relink($child, $depth, $fromRoot);
        }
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
