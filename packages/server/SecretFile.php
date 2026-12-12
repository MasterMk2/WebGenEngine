<?php
// A secret the operator keeps in a file of its own, outside settings.php (docs/design/external-login.md
// §2.1): settings.php names the file under "<secret's name>File" (externalLogin's clientSecretFile, and
// SMTP's password in the same way), and this reads it. A copy of settings.php that leaks does not hand
// out the secret, the secret can be changed alone, and a container's secrets (mounted files) fit.
//
// What is read is one line: the newline at its end (one, as editors save it) is not part of it. The
// value is never written anywhere by this (not in a reason, a log or an exception).

declare(strict_types=1);

namespace WebGenEngine\Server;

final class SecretFile
{
    /** A secret is at most this long (a client's secret, a password): a file bigger is not one. */
    public const MAX_BYTES = 4096;

    /**
     * The secret in $path, or null with why not in $problem (words for the error log, naming the
     * setting $setting; never the value). The path must be absolute; a link is followed (a container's
     * secrets are often links).
     */
    public static function read(string $path, string $setting, ?string &$problem = null): ?string
    {
        $problem = null;
        if ($path === '' || str_contains($path, "\0") || preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $path) !== 1) {
            $problem = "{$setting} must be the absolute path of a file that holds the secret";
            return null;
        }
        // is_file follows links; a folder, a device or nothing there is not a file of a secret.
        if (!is_file($path) || !is_readable($path)) {
            $problem = "{$setting}: there is no file that can be read at that path";
            return null;
        }
        $size = @filesize($path);
        if (!is_int($size) || $size > self::MAX_BYTES + 2) {
            $problem = "{$setting}: the file is larger than a secret (" . self::MAX_BYTES . ' bytes at most)';
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 3);
        if (!is_string($text)) {
            $problem = "{$setting}: the file could not be read";
            return null;
        }
        // One newline at the end, as editors save a file (CRLF too).
        $value = (string) preg_replace('/\r?\n\z/', '', $text);
        if ($value === '') {
            $problem = "{$setting}: the file is empty";
            return null;
        }
        if (strlen($value) > self::MAX_BYTES) {
            $problem = "{$setting}: the secret is longer than " . self::MAX_BYTES . ' bytes';
            return null;
        }
        // One line of visible characters: no second line, no control characters, UTF-8.
        if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            $problem = "{$setting}: the secret must be one line, without control characters (the file has more than one line, or a character that is not text)";
            return null;
        }
        return $value;
    }
}
