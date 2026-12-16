<?php
// The .htaccess blocks WebGenEngine writes for a rental server (docs/design/standalone.md §8,
// requirements §3.3): ASCII only, Apache 2.4's way (Require all denied), no php_value / php_flag,
// and of Options only -Indexes. A file that is there already keeps its own lines: only the block
// between the marks is written, so a server's own lines (some add them by themselves) stay.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Htaccess
{
    public const BEGIN = '# BEGIN WebGenEngine';
    public const END = '# END WebGenEngine';

    /** Files a web server may run, whatever their case; none runs where these blocks are. */
    private const SCRIPTS = '"(?i)\.(php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)$"';
    private const SCRIPT_NAME = '/\.(php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh)$/i';
    /** Entries looked at, at most, for scripts in a site's folder; more is "do not know". */
    private const LOOK_AT = 5000;
    /** The page for addresses not found, as ErrorDocument takes it: a path from the host's root, ASCII. */
    private const NOT_FOUND = '#^/(?:[A-Za-z0-9._~-]+/)*404\.html$#D';
    /** An ErrorDocument for 404 of the operator's own, outside WebGenEngine's block. */
    private const OWN_NOT_FOUND = '/^[ \t]*ErrorDocument[ \t]+404[ \t]/mi';
    /**
     * The lines at the end of the site's block since 2026-12-10 (site()). A block that is all the rest
     * of site() is the one written before: the security status takes it as WebGenEngine's still, and
     * the next publish writes it again (standalone.md §8.2).
     */
    public const SITE_NOSNIFF = "# A browser takes each file for the type it is served as, never for another it may look like.\n"
        . "<IfModule mod_headers.c>\nHeader unset X-Content-Type-Options\nHeader always set X-Content-Type-Options nosniff\n</IfModule>\n";
    /** Old addresses sent on with 301 in the site's block at most (as Redirects::MAX_LINES, redirects.md §4). */
    public const MAX_REDIRECTS = 1_000;
    /** An address in one of those lines at most, in bytes: the block stays far under 1 MB (Integrity::readText). */
    public const MAX_REDIRECT_PATH = 400;

    /**
     * WebGenEngine's own folder and its data: nothing is given out, wherever the folder is put.
     * Apache applies <Files> sections after the folders' own lines, so a <Files> that grants in a
     * folder above (the editor's "index.php") would win over a plain "Require all denied" here;
     * this block's own <Files> comes later and wins over it.
     */
    public static function denyAll(): string
    {
        return self::block([
            '# Nothing here is for a browser: the program, its settings and its data.',
            'Require all denied',
            '<Files "*">',
            'Require all denied',
            '</Files>',
        ]);
    }

    /**
     * The folder the editor is opened from: every request goes to index.php, the only file that
     * runs. Other files there (a WebGenEngine folder put inside, for one) are never served as they are.
     */
    public static function editor(): string
    {
        return self::block([
            '# The editor: every request goes to index.php, and no other script runs.',
            'Options -Indexes',
            'DirectoryIndex index.php',
            '<IfModule mod_rewrite.c>',
            'RewriteEngine On',
            'RewriteRule ^index\.php$ - [L]',
            'RewriteRule ^ index.php [L]',
            '</IfModule>',
            '<FilesMatch ' . self::SCRIPTS . '>',
            'Require all denied',
            '</FilesMatch>',
            '<Files "index.php">',
            'Require all granted',
            '</Files>',
            '<FilesMatch "^\.">',
            'Require all denied',
            '</FilesMatch>',
        ]);
    }

    /**
     * The published site: files only. No script runs and no folder is listed. With $notFound, the
     * address from the host's root of the site's page for addresses not found ("/fest/404.html",
     * site.md §11), which Apache then shows for them, keeping the status 404.
     *
     * Every answer says "X-Content-Type-Options: nosniff" where mod_headers is (standalone.md §8.2):
     * a browser takes an uploaded picture or PDF for what its type says, never for a page or a script
     * it may look like. "always" puts it on Apache's own answers too (403, the 404 page). The editor
     * put inside the site's folder (B, C) gets it from here and from its PHP; PHP under mod_php puts
     * its own in the other table, which the "unset" empties, so there is one, never two. Apache keeps
     * the two tables apart, so the order of the lines does not matter there; "unset" comes first for
     * a server that reads them as one list from the top, which then gives one as well.
     *
     * $redirects (Api::redirectLines, redirects.md §4): old addresses the site had, each [from, to] as
     * paths from the host's root, sent on with 301. Each matches its own address only (RedirectMatch,
     * "^...$": a Redirect would take every address below it too, a page of the site's among them), a
     * folder's with or without its last "/". mod_alias, never mod_rewrite (standalone.md §8.2).
     *
     * @param list<array{0: string, 1: string}> $redirects
     */
    public static function site(?string $notFound = null, array $redirects = []): string
    {
        if ($notFound !== null && preg_match(self::NOT_FOUND, $notFound) !== 1) {
            throw new \InvalidArgumentException('the page for addresses not found must be /<folders>/404.html, in plain names');
        }
        return self::block([
            '# The published site: pages and files only, no script runs here.',
            'Options -Indexes',
            ...($notFound === null ? [] : ['# An address the site does not have shows its own page for that.', 'ErrorDocument 404 ' . $notFound]),
            ...self::redirectLines($redirects),
            '<FilesMatch ' . self::SCRIPTS . '>',
            'Require all denied',
            '</FilesMatch>',
            '<FilesMatch "^\.">',
            'Require all denied',
            '</FilesMatch>',
            ...explode("\n", rtrim(self::SITE_NOSNIFF, "\n")),
        ]);
    }

    /**
     * The lines of the old addresses (site()): a comment, then one RedirectMatch each, in the order
     * given. Each address is a path from the host's root of plain names (letters, digits, . _ ~ -,
     * none starting with "."), at most MAX_REDIRECT_PATH bytes; an old one is never "/" alone. Anything
     * else is refused, as the page for addresses not found is: these come from a file someone sent.
     *
     * @param list<array{0: string, 1: string}> $redirects
     * @return list<string>
     */
    private static function redirectLines(array $redirects): array
    {
        if ($redirects === []) {
            return [];
        }
        if (count($redirects) > self::MAX_REDIRECTS) {
            throw new \InvalidArgumentException('at most ' . self::MAX_REDIRECTS . ' old addresses are written');
        }
        $lines = ['# Addresses the site had before go on to where they are now.'];
        foreach ($redirects as $r) {
            [$from, $to] = is_array($r) && array_is_list($r) && count($r) === 2 ? $r : [null, null];
            if (!is_string($from) || !is_string($to) || $from === '/' || !self::redirectPath($from) || !self::redirectPath($to)) {
                throw new \InvalidArgumentException('an old address and where it goes must be paths of plain names');
            }
            // "." is the one character of these that means more in a pattern.
            $pattern = str_replace('.', '\.', str_ends_with($from, '/') ? substr($from, 0, -1) : $from) . (str_ends_with($from, '/') ? '/?' : '');
            $lines[] = 'RedirectMatch 301 ^' . $pattern . '$ ' . $to;
        }
        return $lines;
    }

    private static function redirectPath(string $path): bool
    {
        return strlen($path) <= self::MAX_REDIRECT_PATH && preg_match('#^/(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*/)*(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*)?$#D', $path) === 1;
    }

    /**
     * The old addresses in a site's block as site() writes them, read back ([from, to] each, in their
     * order): the security status writes the block again from them and compares (Security.php). A
     * line of another form is not one of them, so the block then differs from what WebGenEngine writes.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function redirectsIn(string $block): array
    {
        $out = [];
        preg_match_all('/^RedirectMatch 301 \^(\S+?)(\/\?)?\$ (\S+)\r?$/m', $block, $m, PREG_SET_ORDER);
        foreach ($m as $line) {
            $out[] = [str_replace('\.', '.', $line[1]) . ($line[2] !== '' ? '/' : ''), $line[3]];
        }
        return $out;
    }

    /** $current with the block in place of the one it had, or after its own lines. */
    public static function withBlock(string $current, string $block): string
    {
        [$begin, $end] = self::blockAt($current);
        if ($begin !== null) {
            $after = substr($current, $end);
            return substr($current, 0, $begin) . rtrim($block, "\n") . (str_starts_with($after, "\n") ? $after : "\n" . ltrim($after, "\r\n"));
        }
        $current = rtrim($current, "\r\n");
        return ($current === '' ? '' : $current . "\n\n") . $block;
    }

    /**
     * Writes the block into $dir/.htaccess, keeping its other lines. Returns "written", "kept" (it
     * was there already, the same) or "failed" (the folder or the file cannot be written).
     */
    public static function write(string $dir, string $block): string
    {
        $file = $dir . '/.htaccess';
        $current = is_file($file) ? @file_get_contents($file) : '';
        if ($current === false || !is_dir($dir)) {
            return 'failed';
        }
        $next = self::withBlock($current, $block);
        if ($next === $current) {
            return 'kept';
        }
        // A half-written .htaccess stops the whole site (500), so it is written aside and renamed.
        $tmp = $dir . '/.htaccess.wge-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $next) !== strlen($next) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return 'failed';
        }
        return 'written';
    }

    /**
     * Whether site()'s block refuses $path (from the host's root) before a 301 line of it could send it
     * on: its last name is a script's (SCRIPTS), which Apache refuses before the fixups where a
     * .htaccess's RedirectMatch runs. WebGenEngine writes no such line since 2026-12-16 (Redirects::
     * refusedName); one left in a block sends nothing on.
     */
    public static function refusedName(string $path): bool
    {
        return preg_match(self::SCRIPT_NAME, rtrim($path, '/')) === 1;
    }

    /**
     * Takes WebGenEngine's block out of $dir/.htaccess, keeping the lines outside it; a file left with
     * nothing else goes (standalone-editions.md §0.7: an edition's folder whose block it no longer
     * keeps). Returns "removed", "none" (no file, a link, or no block) or "failed".
     */
    public static function takeOut(string $dir): string
    {
        $file = $dir . '/.htaccess';
        if (!is_file($file) || is_link($file)) {
            return 'none';
        }
        $current = @file_get_contents($file);
        if ($current === false) {
            return 'failed';
        }
        [$begin, $end] = self::blockAt($current);
        if ($begin === null) {
            return 'none';
        }
        $after = substr($current, $end);
        $after = str_starts_with($after, "\r\n") ? substr($after, 2) : (str_starts_with($after, "\n") ? substr($after, 1) : $after);
        $before = substr($current, 0, $begin);
        // At the end, after the file's own lines: as it was before withBlock() put it there (one line end).
        $rest = $after === '' && $before !== '' ? rtrim($before, "\r\n") . "\n" : $before . $after;
        if (trim($rest) === '') {
            return @unlink($file) ? 'removed' : 'failed';
        }
        // Written aside and renamed, as write() does: a half-written .htaccess stops the folder (500).
        $tmp = $dir . '/.htaccess.wge-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $rest) !== strlen($rest) || !@rename($tmp, $file)) {
            @unlink($tmp);
            return 'failed';
        }
        return 'removed';
    }

    /**
     * Puts the site's block in $dir/.htaccess (standalone.md §8.2) as the setting says: true always,
     * false never ("off"), "auto" only while no script is in the folder outside $skip (the editor's
     * public folder, WebGenEngine's own), so a site's own PHP (a contact form, another program) is
     * never stopped without a word: then "skipped", with the scripts found (some of them). A block
     * that is there already is written again as it should be, whatever is in the folder.
     *
     * $notFound (Api::notFoundAddress) puts ErrorDocument 404 in the block, unless the file has one of
     * the operator's own outside it, which is left to win: "notFound" says which ("block" or
     * "operator") when the block is in place. False keeps the one the block has (where the pages are
     * not known: --add-admin); null, none.
     *
     * $redirects (Api::redirectLines) puts the old addresses' 301 lines in the block (site(),
     * redirects.md §4); false keeps those the block has, as $notFound does.
     *
     * $hadBlock: the block was there once and was taken away (Security::siteHadBlock(); security-status.md
     * §4.8): written again whatever scripts are there now, as when its mark is left (§4.7 N2). Callers
     * pass it by name.
     *
     * @param list<string> $skip
     * @param list<array{0: string, 1: string}>|false $redirects
     * @return array{state: string, scripts?: list<string>, notFound?: string}
     */
    public static function ensureSite(string $dir, bool|string $mode, array $skip = [], string|false|null $notFound = null, array|false $redirects = [], bool $hadBlock = false): array
    {
        if ($mode === false) {
            return ['state' => 'off'];
        }
        // Never in a folder of WebGenEngine's or the editor's: their own block would be replaced.
        $real = realpath($dir);
        foreach ($skip as $folder) {
            if ($real !== false && $real === realpath($folder)) {
                return ['state' => 'failed'];
            }
        }
        $current = is_file($dir . '/.htaccess') ? (string) @file_get_contents($dir . '/.htaccess') : '';
        // The mark anywhere, alone on its line or not (Security::siteState says "changed" then), or the
        // block known to have been here: a block of WebGenEngine's was here, so it is written again
        // whatever is in the folder.
        if ($mode !== true && !$hadBlock && !str_contains($current, self::BEGIN)) {
            $scripts = self::scriptsIn($dir, $skip);
            if ($scripts !== []) {
                return ['state' => 'skipped', 'scripts' => $scripts ?? []];
            }
        }
        if ($notFound === false) {
            // The block's lines with CRLF as LF: an FTP client's text mode must not lose the page.
            $notFound = preg_match('/^ErrorDocument 404 (\S+)$/m', str_replace("\r\n", "\n", self::inside($current)), $m) === 1 && preg_match(self::NOT_FOUND, $m[1]) === 1 ? $m[1] : null;
        }
        if ($redirects === false) {
            $redirects = self::redirectsIn(str_replace("\r\n", "\n", self::inside($current)));
            try {
                self::site(null, $redirects);
            } catch (\InvalidArgumentException) {
                // Lines that are not as WebGenEngine writes them are not kept.
                $redirects = [];
            }
        }
        if ($notFound === null) {
            return ['state' => self::write($dir, self::site(null, $redirects))];
        }
        // The operator's own ErrorDocument stays theirs: the block says nothing of it then.
        $operator = preg_match(self::OWN_NOT_FOUND, self::outside($current)) === 1;
        $state = self::write($dir, self::site($operator ? null : $notFound, $redirects));
        return ['state' => $state] + (in_array($state, ['written', 'kept'], true) ? ['notFound' => $operator ? 'operator' : 'block'] : []);
    }

    /** A file's lines outside WebGenEngine's block. */
    private static function outside(string $current): string
    {
        [$begin, $end] = self::blockAt($current);
        return $begin === null ? $current : substr($current, 0, $begin) . substr($current, $end);
    }

    /** WebGenEngine's block in a file, "" without one. */
    private static function inside(string $current): string
    {
        [$begin, $end] = self::blockAt($current);
        return $begin === null ? '' : substr($current, $begin, $end - $begin);
    }

    /**
     * Where the block is: from the first BEGIN mark to the first END mark after it, each alone on its
     * line (a CR before the line's end at most). A mark with anything before it on its line is not
     * one: Apache reads that line as the directive it starts with, so it is the operator's line, and
     * the check reads the marks by this same rule (Integrity::block(), security-status.md §4.2).
     *
     * @return array{0: ?int, 1: ?int} where the block starts and where it ends (after its last mark)
     */
    public static function blockAt(string $current): array
    {
        if (preg_match(self::markLine(self::BEGIN), $current, $begin, PREG_OFFSET_CAPTURE) !== 1
            || preg_match(self::markLine(self::END), $current, $end, PREG_OFFSET_CAPTURE, $begin[0][1]) !== 1) {
            return [null, null];
        }
        return [$begin[0][1], $end[0][1] + strlen(self::END)];
    }

    private static function markLine(string $mark): string
    {
        return '/^' . preg_quote($mark, '/') . '\r?$/m';
    }

    /**
     * Up to five scripts in $dir and the folders below it (not $skip, nor links), by their paths
     * from $dir; null when there are too many entries to look through. Read by the security status
     * too, which says why the block is not there (security-status.md §3).
     *
     * @param list<string> $skip
     * @return list<string>|null
     */
    public static function scriptsIn(string $dir, array $skip): ?array
    {
        $root = realpath($dir);
        if ($root === false) {
            return [];
        }
        $skip = array_values(array_filter(array_map(static fn (string $s): string|false => realpath($s), $skip)));
        $found = [];
        $seen = 0;
        $stack = [$root];
        while ($stack !== []) {
            $folder = array_pop($stack);
            foreach (scandir($folder) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$seen > self::LOOK_AT) {
                    return null;
                }
                $path = $folder . '/' . $name;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    if (!in_array(realpath($path), $skip, true)) {
                        $stack[] = $path;
                    }
                } elseif (preg_match(self::SCRIPT_NAME, $name) === 1) {
                    $found[] = substr($path, strlen($root) + 1);
                    if (count($found) >= 5) {
                        return $found;
                    }
                }
            }
        }
        sort($found);
        return $found;
    }

    /** @param list<string> $lines */
    private static function block(array $lines): string
    {
        return implode("\n", [self::BEGIN, ...$lines, self::END]) . "\n";
    }
}
