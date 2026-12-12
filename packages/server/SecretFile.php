<?php
// A secret the operator keeps in a file of its own, outside settings.php: settings.php names the file
// under "<secret's name>File" (smtp's passwordFile, mail.md §16.5; externalLogin's clientSecretFile,
// external-login.md §2.1), and this reads it, the same way for each. A copy of settings.php (or of
// WebGenEngine's folder) that leaks does not hand out the secret, the secret can be changed alone,
// and a container's secrets (mounted files) fit.
//
// What is read is the file's text: a UTF-8 BOM at its start and one line end at its end (LF or CRLF,
// as editors leave them) taken off. Whether that text is a good secret (one line, its length) is the
// caller's to say. Read on every start, so a file changed is used at once. The value is never written
// anywhere by this (not in a reason, a log or an exception's arguments).

declare(strict_types=1);

namespace WebGenEngine\Server;

final class SecretFile
{
    /** A file larger than this is not read: no secret is so long, with a BOM and a line end. */
    public const MAX_BYTES = 4096;

    /**
     * The text of the file $file names, or [why not] (for the log: never the value, nor a part of it).
     * $setting names the setting in the reason ("smtp: passwordFile"), $holds what the file holds ("the
     * password"), $example a path such a file may have, $noun and $most what is said of one too large
     * ("a password", 512). A file inside one of $served (folders the web server hands out as they are,
     * the site's) is refused.
     *
     * @param list<string> $served
     * @return string|array{0: string}
     */
    public static function read(#[\SensitiveParameter] mixed $file, string $setting, string $holds, string $example, array $served = [], string $noun = 'a secret', int $most = self::MAX_BYTES): string|array
    {
        // Absolute: cron and the web run from different folders, and a relative path would be read from
        // each. A drive's letter on Windows only: elsewhere "C:/…" is a folder named "C:" wherever PHP
        // runs (the review of #257, info 5).
        $absolute = PHP_OS_FAMILY === 'Windows' ? '#^(?:/|[A-Za-z]:[\\\\/])#' : '#^/#';
        if (!is_string($file) || strlen($file) > 4096 || str_contains($file, "\0") || preg_match($absolute, $file) !== 1) {
            return ["{$setting} must be the absolute path of a file that holds {$holds}, such as {$example}"];
        }
        $unread = "{$setting} cannot be read (no such file, a folder, or not readable by PHP: its rights or open_basedir)";
        $large = "{$setting} is larger than {$noun} can be (at most {$most} bytes)";
        clearstatcache(true, $file);
        // A folder (Docker makes one where the file it is to mount is missing), a link to nothing, a
        // file PHP may not read (its rights, open_basedir): all the same reason, said without a value.
        if (!@is_file($file) || !@is_readable($file)) {
            return [$unread];
        }
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            return [$large];
        }
        // A file anyone may fetch from the site is no place for it: the site's folder is served as it is.
        if (self::inside($file, $served)) {
            return ["{$setting} is inside the site's folder (siteDir), which the web server hands out as it is; put it outside"];
        }
        // No further than a secret can be: a file may say it is empty and hold more (those of /proc),
        // or grow after its size was read (the review of #257, low 1).
        $text = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($text)) {
            return [$unread];
        }
        if (strlen($text) > self::MAX_BYTES) {
            return [$large];
        }
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        $text = str_ends_with($text, "\r\n") ? substr($text, 0, -2) : (str_ends_with($text, "\n") ? substr($text, 0, -1) : $text);
        if ($text === '') {
            return ["{$setting} is empty"];
        }
        return $text;
    }

    /** Whether $text is one line of at most $bytes bytes in UTF-8, with no control characters. */
    public static function oneLine(#[\SensitiveParameter] string $text, int $bytes): bool
    {
        return $text !== '' && strlen($text) <= $bytes && preg_match('/[\x00-\x1f\x7f]/', $text) !== 1 && mb_check_encoding($text, 'UTF-8');
    }

    /**
     * Whether $file is in one of $folders, by where it leads (its real path) and where it is itself
     * (its folder's real path and its own name: a link in the site's folder is served there whatever
     * it leads to; the review of #257, low 2). Each place's folders are walked up to the root and
     * compared by their device and inode, so that a folder written in other letters where case is not
     * told apart, or seen at another path through a mount, is the same folder (low 3); where a system
     * gives no inodes (0), by their real paths, letters' case aside on Windows. A folder that is not
     * there refuses nothing.
     *
     * @param list<string> $folders
     */
    public static function inside(string $file, array $folders): bool
    {
        $marks = [];
        $paths = [];
        foreach ($folders as $folder) {
            $top = @realpath($folder);
            $stat = $top === false ? false : @stat($top);
            if ($stat === false) {
                continue;
            }
            if ((int) $stat['ino'] > 0) {
                $marks[$stat['dev'] . ':' . $stat['ino']] = true;
            }
            $paths[] = rtrim($top, '/\\') . DIRECTORY_SEPARATOR;
        }
        $dir = @realpath(dirname($file));
        $places = array_unique(array_filter([@realpath($file), $dir === false ? false : rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . basename($file)], 'is_string'));
        $fold = static fn (string $p): string => PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
        foreach ($places as $place) {
            foreach ($paths as $path) {
                if (str_starts_with($fold($place), $fold($path))) {
                    return true;
                }
            }
            for ($up = dirname($place); $marks !== []; $up = dirname($up)) {
                $stat = @stat($up);
                if ($stat !== false && (int) $stat['ino'] > 0 && isset($marks[$stat['dev'] . ':' . $stat['ino']])) {
                    return true;
                }
                if (dirname($up) === $up) {
                    break;
                }
            }
        }
        return false;
    }
}
