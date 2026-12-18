<?php
// Where the editor is and where WebGenEngine's folder is, read from the settings alone: what the entry
// needs to answer a request for the editor's code (EditorFiles) before it reads anything else
// (docs/design/standalone.md §7.2). Small on purpose: the entry reads it on every request, before the
// large files. Standalone, Updates and Integrity hand their own ways of these to it, so that there is
// one of each.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class EditorPlace
{
    /**
     * The program folders an update unpacked, in the WebGenEngine folder (Updates.php, updates.md §4):
     * versions/<version>-<random>/. Integrity::VERSIONS.
     */
    public const VERSIONS = 'versions';
    /** A version folder's name: the version, "-", eight random hex digits. Integrity::VERSION_FOLDER, Updates::FOLDER. */
    public const VERSION_FOLDER = '/^(?:0|[1-9][0-9]{0,3})\.(?:0|[1-9][0-9]{0,3})\.(?:0|[1-9][0-9]{0,3})-[0-9a-f]{8}$/D';

    /**
     * WebGenEngine's folder for the program folder $home (WGE_HOME): the folder whose versions/ it
     * is in, when it is one of those, else itself. settings.php and the data are there. Updates::kitOf.
     */
    public static function kitOf(string $home): string
    {
        $parent = dirname($home);
        return basename($parent) === self::VERSIONS && preg_match(self::VERSION_FOLDER, basename($home)) === 1 && is_file(dirname($parent) . '/settings.php') ? dirname($parent) : $home;
    }

    /**
     * Where people open the editor, from a setting such as "https://cms.example.com" (several are
     * separated by commas), each as the browser sends it in Origin: lower case, no default port.
     * http:// is for this machine only (127.0.0.1, localhost, [::1]): elsewhere a password would
     * travel unencrypted. Null when the setting is not that. Standalone::origins.
     *
     * @return list<string>|null
     */
    public static function origins(string $setting): ?array
    {
        $out = [];
        foreach (explode(',', $setting) as $one) {
            $one = strtolower(trim($one));
            if (preg_match('#^(https?)://([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$#D', $one, $m) !== 1) {
                return null;
            }
            $port = isset($m[3]) ? (int) $m[3] : null;
            if ($port !== null && ($port < 1 || $port > 65535)) {
                return null;
            }
            if ($m[1] === 'http' && !in_array($m[2], ['127.0.0.1', 'localhost', '[::1]'], true)) {
                return null;
            }
            $default = $m[1] === 'https' ? 443 : 80;
            $out[] = $m[1] . '://' . $m[2] . ($port !== null && $port !== $default ? ':' . $port : '');
        }
        $schemes = array_unique(array_map(static fn (string $o): string => strstr($o, ':', true), $out));
        return $out !== [] && count($out) <= 8 && count($schemes) === 1 ? array_values(array_unique($out)) : null;
    }

    /**
     * The folder from a setting such as "/cms/" or "cms": "/cms", or "" for the root. Null when it is
     * not plain names (letters, digits, ".", "_", "-") separated by "/", or when it ends as an edition's
     * way does (e/<id>): the editor would take its own pages for an edition's, and ask the root's ways
     * (who one is again, with the password) above the folder (edition-rename.md §9.4). Standalone::base.
     */
    public static function base(string $setting): ?string
    {
        $trimmed = trim($setting, '/');
        if ($trimmed === '') {
            return '';
        }
        foreach (explode('/', $trimmed) as $part) {
            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $part) !== 1 || trim($part, '.') === '') {
                return null;
            }
        }
        // (Editions::ID, written out: the installer reads Standalone.php, and so this file, alone.)
        if (preg_match('#(?:^|/)e/[a-z0-9][a-z0-9-]{0,31}$#D', $trimmed) === 1) {
            return null;
        }
        return '/' . $trimmed;
    }

    /**
     * Where the editor is, from its address such as "https://example.com/cms/": [origin, base].
     * Null when it is not an address origins() and base() accept (no query, no fragment). Standalone::editorAt.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function editorAt(string $url): ?array
    {
        if (preg_match('#^(https?://[^/?\#]+)(/[^?\#]*)?$#D', trim($url), $m) !== 1) {
            return null;
        }
        $origin = self::origins($m[1]);
        $base = self::base($m[2] ?? '');
        return $origin === null || $base === null ? null : [$origin[0], $base];
    }

    /** The Host header a browser sends for an origin. Standalone::hostOf. */
    public static function hostOf(string $origin): string
    {
        return substr($origin, strpos($origin, '://') + 3);
    }

    /**
     * The request's headers with lower-case names, from getallheaders() where the server has it and
     * from $_SERVER where it has not (CGI and FastCGI on some servers): HTTP_X_WGE_REQUEST becomes
     * x-wge-request, and the body's type, which has no HTTP_, content-type. Standalone::headersFrom.
     *
     * @param array<string, mixed> $server
     * @param array<string, string>|false|null $all
     * @return array<string, string>
     */
    public static function headersFrom(array $server, array|false|null $all): array
    {
        $headers = is_array($all) ? array_change_key_case($all, CASE_LOWER) : [];
        foreach ($server as $key => $value) {
            if (is_string($key) && is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers += [strtolower(str_replace('_', '-', substr($key, 5))) => $value];
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($server[$key]) && is_string($server[$key])) {
                $headers += [$name => $server[$key]];
            }
        }
        // Authorization, which CGI and FastCGI hand PHP only where a rewrite put it in the environment,
        // and then under REDIRECT_ (an AI agent's access key, docs/design/mcp.md §2, §9). Only where it
        // did not come otherwise.
        if (!isset($headers['authorization']) && isset($server['REDIRECT_HTTP_AUTHORIZATION']) && is_string($server['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }
        return $headers;
    }
}
