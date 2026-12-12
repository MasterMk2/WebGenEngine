<?php
// A plugin's screen in the admin (docs/design/plugin-admin-ui.md): what the server gives under the way
// /editor/plugin-ui/ — the shell WGE makes (§1.4), the plugin's files by a signed mark (§1.3), WGE's two
// files (§2.2) — and the headers every answer under that way carries, whatever it is (§1.3, §1.5).
//
// The screen runs in a frame with sandbox="allow-scripts" (the editor's, plugin-ui.html) and with the
// shell's own CSP sandbox, so its code runs in an opaque origin, apart from the editor's cookies,
// storage and API. Each request is given only to what asks it as a browser does for that use (Fetch
// Metadata, §1.5): the shell to the editor's frame, the modules, stylesheets and pictures to that
// shell's document. Nothing here is ever a 3xx.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class PluginUi
{
    /** The way, under the editor's folder (Standalone's base before it). */
    public const WAY = '/editor/plugin-ui/';
    /** The editor's page that frames a screen: its answer's frame-src is this way only (§1.2). */
    public const PAGE = '/editor/plugin-ui.html';
    /** How long a mark lets its files be read: as long as a session at most (§1.3). */
    public const MARK_MS = 43_200_000;
    /**
     * How far a clock set back since a mark was made may leave its time ahead of the twelve hours (a
     * virtual machine's clock steps back a little now and then): as Security's look at the site's scripts.
     * A mark further ahead is not one this server made lately.
     */
    public const MARK_AHEAD_MS = 300_000;
    /** The shell: /editor/plugin-ui/<id>/ (a trailing slash; nothing else is moved to it). */
    public const SHELL = '#^/editor/plugin-ui/(' . Plugins::ID . ')/$#D';
    /** A file of the plugin's: /editor/plugin-ui/<id>/s.<until>.<who>.<signature>/<file> */
    public const FILE = '#^/editor/plugin-ui/(' . Plugins::ID . ')/(s\.[0-9]{1,20}\.[A-Za-z0-9_-]{1,64}\.[A-Za-z0-9_-]{1,64})/((?:media/)?[A-Za-z0-9._-]{1,128})$#D';
    /** WGE's own two files (packages/editor/plugin-ui/), as a module and as a stylesheet. */
    public const WGE = '#^/editor/plugin-ui/_wge/(api\.mjs|plugin-ui\.css)$#D';
    /** A mark as made: until (ms, no leading zero), the person's mark, the signature (base64url, no padding). */
    private const MARK = '/^s\.([1-9][0-9]{12,15})\.([A-Za-z0-9_-]{16})\.([A-Za-z0-9_-]{43})$/D';
    /** The pictures of the plugin's media/ a screen may show: raster ones only (never SVG nor PDF). */
    private const PICTURE = '#^media/([a-z0-9][a-z0-9_-]{0,63})\.(png|jpg|jpeg|gif|webp)$#D';
    private const PICTURE_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    /** A file's size at most, by its kind (a module and a stylesheet as Plugins reads them; a picture as Api keeps one). */
    private const MAX_BYTES = ['script' => 262_144, 'style' => 65_536, 'image' => 2_500_000];
    /** The key of the marks (§1.3): made when a mark is first made; never copied into a backup nor an export. */
    public const SECRETS = 'CREATE TABLE IF NOT EXISTS plugin_ui_secrets ( name TEXT PRIMARY KEY, value TEXT NOT NULL )';

    /**
     * @param \Closure(): list<array<string, mixed>> $screens the screens of the plugins that are on (Plugins::resolve()'s)
     * @param \Closure(): int $now
     */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $screens,
        private readonly Accounts $accounts,
        /** The editor's packages: WGE's own two files are in editor/plugin-ui/ */
        private readonly string $packages,
        private readonly \Closure $now,
        /** Whether the second step is required: one who has not set it up is given no file either */
        private readonly bool $secondFactorRequired = false,
    ) {
    }

    /** The editor's CSP for the page that frames a screen: its frame-src this way only (§1.2), or null when it has no frame-src 'self' to narrow. */
    public static function pagePolicy(string $policy, string $origin, string $base): ?string
    {
        $narrowed = str_replace("frame-src 'self'", 'frame-src ' . $origin . $base . self::WAY, $policy, $count);
        return $count === 1 ? $narrowed : null;
    }

    /** The headers of every answer under the way but the shell's: nothing runs in it, whatever frames it (§1.3). */
    public static function headers(string $origin): array
    {
        return [
            'Content-Security-Policy' => "sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors {$origin}",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ];
    }

    /** The shell's: its scripts and stylesheets from its files and WGE's only, nothing fetched, framed nor posted (§1.3). */
    public static function shellHeaders(string $origin, string $base, string $id, string $mark): array
    {
        $files = $origin . $base . self::WAY . $id . '/' . $mark . '/';
        $wge = $origin . $base . self::WAY . '_wge/';
        return [
            'Content-Security-Policy' => "sandbox allow-scripts; default-src 'none'; script-src {$files} {$wge}; style-src {$files} {$wge} 'unsafe-inline'; img-src {$files}media/ data: blob:; font-src 'none'; connect-src 'none'; form-action 'none'; frame-src 'none'; worker-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors {$origin}",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ];
    }

    /** What every refusal under the way is: the same 404, plain text, with the headers above (§1.5). */
    public static function notFound(string $origin): array
    {
        return [404, ['Content-Type' => 'text/plain; charset=utf-8'] + self::headers($origin), "Not found\n"];
    }

    /** Whether one with these rights (Accounts::ROLES's) may open a screen opened to $who (§2.4, §4.2). */
    public static function mayOpen(string $who, array $can): bool
    {
        return in_array(['admin' => 'admin', 'publish' => 'publish', 'edit' => 'edit'][$who] ?? 'admin', $can, true);
    }

    /**
     * The screens one may open (GET /api/plugin-ui, §2.6): each one's id, label, who may open it, the ids
     * of its own types (the editor reads them in ping's types, as the server resolved them, limits and
     * all), its plugin's name and version, and whether it writes drafts. Nothing else.
     *
     * @return list<array<string, mixed>>
     */
    public function screensFor(array $can): array
    {
        $out = [];
        foreach (($this->screens)() as $s) {
            if (self::mayOpen($s['who'], $can)) {
                $out[] = ['id' => $s['id'], 'label' => $s['label'], 'who' => $s['who'], 'types' => array_column($s['types'], 'id'), 'name' => $s['name'], 'pluginVersion' => $s['pluginVersion'], 'drafts' => $s['drafts']];
            }
        }
        return $out;
    }

    /**
     * The shell (§1.4), to one signed in (Standalone checked that, the second step too) who may open it,
     * asked by the editor's frame: Sec-Fetch-Dest iframe and Sec-Fetch-Site same-origin, else null (a
     * 404). Its files' paths carry a mark made for this person, this plugin and its version. Its lang is
     * the request's language (Words::forRequest: the admin's cookie, else the browser's).
     *
     * @param array<string, mixed> $account Accounts' (name, can)
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public function shell(string $id, array $account, array $headers, string $origin, string $base, string $lang = 'ja'): ?array
    {
        $lang = Words::langOf($lang) ?? 'ja';
        if (($headers['sec-fetch-dest'] ?? '') !== 'iframe' || ($headers['sec-fetch-site'] ?? '') !== 'same-origin') {
            return null;
        }
        $screen = $this->screen($id);
        if ($screen === null || !self::mayOpen($screen['who'], $account['can'])) {
            return null;
        }
        $key = $this->key(true);
        if ($key === null) {
            return null;
        }
        $until = ($this->now)() + self::MARK_MS;
        $mark = 's.' . $until . '.' . self::whoMark($key, (string) $account['name']) . '.' . self::signature($key, $until, (string) $account['name'], $id, $screen['version']);
        $files = $base . self::WAY . $id . '/' . $mark . '/';
        $wge = $base . self::WAY . '_wge/';
        $html = "<!doctype html>\n<html lang=\"{$lang}\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . htmlspecialchars($screen['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</title>\n"
            . "<link rel=\"stylesheet\" href=\"{$wge}plugin-ui.css\">\n";
        foreach ($screen['styles'] as $file) {
            $html .= "<link rel=\"stylesheet\" href=\"{$files}{$file}\">\n";
        }
        foreach ($screen['scripts'] as $file) {
            $html .= "<script type=\"module\" src=\"{$files}{$file}\"></script>\n";
        }
        $html .= "</head>\n<body></body>\n</html>\n";
        return [200, ['Content-Type' => 'text/html; charset=utf-8'] + self::shellHeaders($origin, $base, $id, $mark), $html];
    }

    /**
     * A file of the plugin's (§1.3): asked as its kind is (a module, a stylesheet, a picture: Fetch
     * Metadata), with a mark still good, made for one who is still there, not stopped, still may open
     * the screen, for this plugin as it is now (on, approved, the same plugin.json); a file it declares,
     * or a raster picture of its media/, a file of the folder (no link), within its size. Else null.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public function file(string $id, string $mark, string $file, array $headers, string $origin): ?array
    {
        $kind = match (true) {
            preg_match(Plugins::ADMIN_UI_SCRIPT, $file) === 1 => 'script',
            preg_match('/^[a-z0-9][a-z0-9_-]{0,63}\.css$/D', $file) === 1 => 'style',
            preg_match(self::PICTURE, $file) === 1 => 'image',
            default => null,
        };
        // The cheap checks first: as asked, the mark's form and time.
        if ($kind === null || !self::askedAs($kind, $headers) || preg_match(self::MARK, $mark, $m) !== 1) {
            return null;
        }
        $until = (int) $m[1];
        $now = ($this->now)();
        if ($until <= $now || $until > $now + self::MARK_MS + self::MARK_AHEAD_MS) {
            return null;
        }
        // Then whose mark it is, which needs neither the plugin nor the file: a mark of no one is refused
        // before the plugins are read, so that its time does not tell whether a plugin has a screen or
        // declares a file (§9.2). The signature, over the plugin's version, after.
        $key = $this->key(false);
        if ($key === null) {
            return null;
        }
        $who = null;
        foreach ($this->accounts->users() as $u) {
            if (hash_equals(self::whoMark($key, $u['name']), $m[2])) {
                $who = $u;
                break;
            }
        }
        $screen = $who === null ? null : $this->screen($id);
        if ($screen === null || !hash_equals(self::signature($key, $until, $who['name'], $id, $screen['version']), $m[3])) {
            return null;
        }
        if (($kind === 'script' && !in_array($file, $screen['scripts'], true)) || ($kind === 'style' && !in_array($file, $screen['styles'], true))) {
            return null;
        }
        if ($who['disabled'] || !self::mayOpen($screen['who'], Accounts::ROLES[$who['role']] ?? [])
            || ($this->secondFactorRequired && !$who['secondFactor'] && !isset($who['external']))) {
            return null;
        }
        $dir = $screen['dir'];
        $path = $dir . '/' . $file;
        if (is_link($dir) || ($kind === 'image' && is_link($dir . '/media')) || is_link($path) || !is_file($path)) {
            return null;
        }
        $real = realpath($path);
        $root = realpath($dir);
        $size = filesize($path);
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || $size === false || $size > self::MAX_BYTES[$kind]) {
            return null;
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return null;
        }
        $type = match ($kind) {
            'script' => 'text/javascript; charset=utf-8',
            'style' => 'text/css; charset=utf-8',
            default => self::PICTURE_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))],
        };
        return [200, ['Content-Type' => $type] + self::headers($origin) + ($kind === 'script' ? ['Access-Control-Allow-Origin' => '*'] : []), $bytes];
    }

    /**
     * WGE's own module or stylesheet (§2.2): to the shell's document only, asked as its kind is; no sign-in
     * nor mark (WGE's files, as the editor's). Null when not so, or not there.
     *
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public function wgeFile(string $name, array $headers, string $origin): ?array
    {
        $kind = $name === 'api.mjs' ? 'script' : 'style';
        if (!self::askedAs($kind, $headers)) {
            return null;
        }
        $path = $this->packages . '/editor/plugin-ui/' . $name;
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return null;
        }
        return [200, ['Content-Type' => $kind === 'script' ? 'text/javascript; charset=utf-8' : 'text/css; charset=utf-8'] + self::headers($origin) + ($kind === 'script' ? ['Access-Control-Allow-Origin' => '*'] : []), $bytes];
    }

    /**
     * Whether a request is one a screen's document makes for this kind (§1.5's table): from no origin of
     * a site (cross-site: the shell's opaque one), a module by CORS with Origin null, a stylesheet or a
     * picture without one. A request without Fetch Metadata is refused (§1.5 (a)).
     *
     * @param array<string, string> $headers lower-case names
     */
    private static function askedAs(string $kind, array $headers): bool
    {
        if (($headers['sec-fetch-site'] ?? '') !== 'cross-site' || ($headers['sec-fetch-dest'] ?? '') !== $kind) {
            return false;
        }
        if ($kind === 'script') {
            return ($headers['sec-fetch-mode'] ?? '') === 'cors' && ($headers['origin'] ?? '') === 'null';
        }
        return !isset($headers['origin']);
    }

    /** The screen of an id among those on, or null. @return array<string, mixed>|null */
    private function screen(string $id): ?array
    {
        foreach (($this->screens)() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /** The person's part of a mark: their name's HMAC, cut (the name itself never in a path, §1.3). */
    private static function whoMark(string $key, string $name): string
    {
        return substr(self::base64url(hash_hmac('sha256', 'user:' . $name, $key, true)), 0, 16);
    }

    /** A mark's signature: over until, the name, the plugin and its version, with a use of its own (§9.1). */
    private static function signature(string $key, int $until, string $name, string $id, string $version): string
    {
        return self::base64url(hash_hmac('sha256', 'sig:' . json_encode([$until, $name, $id, $version], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $key, true));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * The marks' key (32 bytes): made when a shell first makes one ($make); none before (a file is then
     * never given). Once made it is only read: a shell's GET takes no write lock.
     */
    private function key(bool $make): ?string
    {
        $key = null;
        if ($this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'plugin_ui_secrets'")->fetchColumn() !== false) {
            $q = $this->db->prepare("SELECT value FROM plugin_ui_secrets WHERE name = 'marks'");
            $q->execute();
            $hex = $q->fetchColumn();
            $q->closeCursor();
            $key = is_string($hex) && preg_match('/^[0-9a-f]{64}$/D', $hex) === 1 ? (string) hex2bin($hex) : null;
        }
        if ($key !== null || !$make) {
            return $key;
        }
        $this->db->exec(self::SECRETS);
        $this->db->prepare("INSERT OR IGNORE INTO plugin_ui_secrets (name, value) VALUES ('marks', ?)")->execute([bin2hex(random_bytes(32))]);
        return $this->key(false);
    }
}
