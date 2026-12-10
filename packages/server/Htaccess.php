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
     */
    public static function site(?string $notFound = null): string
    {
        if ($notFound !== null && preg_match(self::NOT_FOUND, $notFound) !== 1) {
            throw new \InvalidArgumentException('the page for addresses not found must be /<folders>/404.html, in plain names');
        }
        return self::block([
            '# The published site: pages and files only, no script runs here.',
            'Options -Indexes',
            ...($notFound === null ? [] : ['# An address the site does not have shows its own page for that.', 'ErrorDocument 404 ' . $notFound]),
            '<FilesMatch ' . self::SCRIPTS . '>',
            'Require all denied',
            '</FilesMatch>',
            '<FilesMatch "^\.">',
            'Require all denied',
            '</FilesMatch>',
            ...explode("\n", rtrim(self::SITE_NOSNIFF, "\n")),
        ]);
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
     * $hadBlock: the block was there once and was taken away (Security::siteHadBlock(); security-status.md
     * §4.8): written again whatever scripts are there now, as when its mark is left (§4.7 N2). Callers
     * pass it by name.
     *
     * @param list<string> $skip
     * @return array{state: string, scripts?: list<string>, notFound?: string}
     */
    public static function ensureSite(string $dir, bool|string $mode, array $skip = [], string|false|null $notFound = null, bool $hadBlock = false): array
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
        if ($notFound === null) {
            return ['state' => self::write($dir, self::site())];
        }
        // The operator's own ErrorDocument stays theirs: the block says nothing of it then.
        $operator = preg_match(self::OWN_NOT_FOUND, self::outside($current)) === 1;
        $state = self::write($dir, self::site($operator ? null : $notFound));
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
