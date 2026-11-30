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

    /** The published site: files only. No script runs and no folder is listed. */
    public static function site(): string
    {
        return self::block([
            '# The published site: pages and files only, no script runs here.',
            'Options -Indexes',
            '<FilesMatch ' . self::SCRIPTS . '>',
            'Require all denied',
            '</FilesMatch>',
            '<FilesMatch "^\.">',
            'Require all denied',
            '</FilesMatch>',
        ]);
    }

    /** $current with the block in place of the one it had, or after its own lines. */
    public static function withBlock(string $current, string $block): string
    {
        $begin = strpos($current, self::BEGIN);
        $end = $begin === false ? false : strpos($current, self::END, $begin);
        if ($begin !== false && $end !== false) {
            $after = substr($current, $end + strlen(self::END));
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

    /** @param list<string> $lines */
    private static function block(array $lines): string
    {
        return implode("\n", [self::BEGIN, ...$lines, self::END]) . "\n";
    }
}
