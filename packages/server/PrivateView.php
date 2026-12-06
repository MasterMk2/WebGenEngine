<?php
// The way of viewing a private edition (2026-12-07, server.md §6.5, editions.md §5.1): GET and HEAD
// only, on an origin of its own (WGE_VIEW_ORIGIN; never the front's: a site's pages may carry
// scripts), at /_view/<id>/…. Whom the front lets see it (in WGE's words: whom the front vouches
// for) is sent with a ticket the front signs with the key it shares with WGE (svc-auth):
//   /_view/<id>/_ticket/<ticket>   ticket = base64url(payload) "." hex(HMAC-SHA256(key, "wge-view/v1\n" client "\n" base64url(payload)))
//   payload = {"v":1,"e":"<id>","exp":<ms>,"actor":"<who>","nonce":"<16-64 of A-Za-z0-9_->"}
// Its time is short (at most TICKET_MS ahead), it is taken once, and only for that edition. WGE then
// sets a cookie for that origin and that edition's path only (HttpOnly, Secure, SameSite=Lax, for
// COOKIE_MS), and sends the browser on to /_view/<id>/; the edition's files are given with it while
// the edition is private. No answer of this way is for search engines nor caches. handle() takes the
// request as plain values and returns [status, headers, body], so the tests call it without a server.

declare(strict_types=1);

namespace WebGenEngine\Server;

use PDO;

final class PrivateView
{
    public const TICKET_VERSION = 'wge-view/v1';
    public const COOKIE_VERSION = 'wge-view-cookie/v1';
    /** How far ahead a ticket's end may be: the front gives one to send the browser on at once. */
    public const TICKET_MS = 300_000;
    /** How long the cookie lets one see the edition. */
    public const COOKIE_MS = 3_600_000;
    public const TICKETS = 'view_tickets';
    private const MAX_TICKET = 2048;
    /** The files given, by extension; never .php, never a name starting with ".". */
    private const TYPES = StaticFiles::TYPES + [
        'xml' => 'application/xml; charset=utf-8',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'avif' => 'image/avif',
        'csv' => 'text/csv; charset=utf-8',
    ];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly Editions $editions,
        /** The key shared with the front (svc-auth), and the client ID it signs with */
        private readonly string $key,
        private readonly string $client,
        /** The first edition's database: the tickets taken */
        private readonly PDO $db,
        /** WGE_VIEW_ORIGIN: https://host[:port] */
        private readonly string $origin,
        /** One JSON line per ticket taken (time, actor, path, status); null keeps none */
        private readonly ?string $auditFile = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** Whether WGE_VIEW_ORIGIN is an origin this way can be served on: https, a host, a port at most. */
    public static function validOrigin(string $origin): bool
    {
        return preg_match('#^https://[A-Za-z0-9.-]+(?::\d{1,5})?$#D', $origin) === 1;
    }

    /** Whether a request is for this way (the rest is the front's). */
    public static function isFor(string $target): bool
    {
        return str_starts_with($target, Editions::VIEW_PATH) || $target === rtrim(Editions::VIEW_PATH, '/');
    }

    /**
     * Makes a ticket as the front does (for the tests and the fixtures; the front has its own).
     */
    public static function ticket(string $key, string $client, string $id, int $exp, string $actor, string $nonce): string
    {
        $payload = self::b64(json_encode(['v' => 1, 'e' => $id, 'exp' => $exp, 'actor' => $actor, 'nonce' => $nonce], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $payload . '.' . hash_hmac('sha256', self::TICKET_VERSION . "\n" . $client . "\n" . $payload, $key);
    }

    /**
     * @param string $target the request target as received (path and query, not decoded)
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public function handle(string $method, string $target, array $headers): array
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return self::answer(405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'], "method not allowed\n", $method);
        }
        // Never through the front: what it relays is signed, and is never shown on its origin.
        foreach (array_keys($headers) as $name) {
            if (str_starts_with((string) $name, 'x-svc-')) {
                error_log('wge: refused a view of an edition sent with a front\'s signature');
                return self::refused($method);
            }
        }
        // Only on its own origin, as the entrance passes it on (the Host as the browser sent it).
        $host = strtolower($headers['host'] ?? '');
        if ($host === '' || $host !== strtolower((string) substr($this->origin, strlen('https://')))) {
            error_log('wge: refused a view of an edition for another host');
            return self::notFound($method);
        }
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        if (preg_match('#^/_view/(' . Editions::ID . ')(/[A-Za-z0-9._/-]*)?$#D', $path, $m) !== 1
            || preg_match('#^[A-Za-z0-9=&._-]*$#D', $query) !== 1
            || str_contains($path, '//') || preg_match('#/\.#', $path) === 1) {
            return self::notFound($method);
        }
        $id = $m[1];
        $rest = isset($m[2]) ? substr($m[2], 1) : null;
        $base = Editions::VIEW_PATH . $id . '/';
        if ($rest === null) {
            return self::answer(301, ['Location' => $base], '', $method);
        }
        $row = $this->editions->find($id);
        if ($row === null || !Editions::isPrivate($row)) {
            return self::notFound($method);
        }
        if (preg_match('#^_ticket/([A-Za-z0-9_.-]{1,' . self::MAX_TICKET . '})$#D', $rest, $t) === 1) {
            return $this->enter($method, $row, $t[1]);
        }
        if (!$this->vouched($row, $headers['cookie'] ?? '')) {
            return self::refused($method);
        }
        return $this->file($method, $row, $rest, $base);
    }

    /** A ticket taken: the cookie set, and the browser sent on to the edition. */
    private function enter(string $method, array $row, string $ticket): array
    {
        $actor = $this->take($row['id'], $ticket);
        if ($actor === null) {
            return self::refused($method);
        }
        $exp = ($this->now)() + self::COOKIE_MS;
        $payload = self::b64(json_encode(['e' => $row['id'], 'c' => $row['created_at'], 'exp' => $exp, 'actor' => $actor], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $value = $payload . '.' . $this->cookieMac($payload);
        $this->record($actor, Editions::VIEW_PATH . $row['id'] . '/_ticket', 303);
        return self::answer(303, [
            'Location' => Editions::VIEW_PATH . $row['id'] . '/',
            'Set-Cookie' => self::cookieName($row['id']) . '=' . $value . '; Path=' . Editions::VIEW_PATH . $row['id'] . '/; Max-Age=' . intdiv(self::COOKIE_MS, 1000) . '; Secure; HttpOnly; SameSite=Lax',
            'Content-Type' => 'text/plain; charset=utf-8',
        ], '', $method);
    }

    /**
     * Checks a ticket for edition $id: signed by the front, of the version, for this edition, not
     * ended, not too far ahead, not taken before. The actor it names, or null.
     */
    public function take(string $id, string $ticket): ?string
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || preg_match('/^[0-9a-f]{64}$/D', $parts[1]) !== 1 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1) {
            return self::why('form');
        }
        if (!hash_equals(hash_hmac('sha256', self::TICKET_VERSION . "\n" . $this->client . "\n" . $parts[0], $this->key), $parts[1])) {
            return self::why('signature');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $payload = $json === false ? null : json_decode($json, true, 4);
        if (!is_array($payload) || array_is_list($payload) || array_diff(array_keys($payload), ['v', 'e', 'exp', 'actor', 'nonce']) !== [] || count($payload) !== 5) {
            return self::why('payload');
        }
        if ($payload['v'] !== 1 || $payload['e'] !== $id) {
            return self::why('edition');
        }
        $now = ($this->now)();
        if (!is_int($payload['exp']) || $payload['exp'] <= $now || $payload['exp'] > $now + self::TICKET_MS + SvcAuth::MAX_SKEW_MS) {
            return self::why('time');
        }
        if (!is_string($payload['actor']) || preg_match('/^[\x21-\x7e]{1,128}$/D', $payload['actor']) !== 1) {
            return self::why('actor');
        }
        if (!is_string($payload['nonce']) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $payload['nonce']) !== 1) {
            return self::why('nonce');
        }
        // Taken once: kept until it ends (checked last, so a ticket not signed cannot use one up).
        $this->db->exec('CREATE TABLE IF NOT EXISTS view_tickets (nonce TEXT PRIMARY KEY, until INTEGER NOT NULL)');
        $this->db->prepare('DELETE FROM ' . self::TICKETS . ' WHERE until < ?')->execute([$now]);
        $q = $this->db->prepare('INSERT OR IGNORE INTO ' . self::TICKETS . ' (nonce, until) VALUES (?, ?)');
        $q->execute([$payload['nonce'], $payload['exp']]);
        if ($q->rowCount() !== 1) {
            return self::why('replay');
        }
        return $payload['actor'];
    }

    /** Whether the request carries this edition's cookie, made by WGE for it, not ended. */
    private function vouched(array $row, string $cookies): bool
    {
        $name = self::cookieName($row['id']);
        foreach (explode(';', $cookies) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($k !== $name) {
                continue;
            }
            $parts = explode('.', $v);
            if (count($parts) !== 2 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1 || !hash_equals($this->cookieMac($parts[0]), $parts[1])) {
                continue;
            }
            $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
            $payload = $json === false ? null : json_decode($json, true, 4);
            if (is_array($payload) && ($payload['e'] ?? null) === $row['id'] && ($payload['c'] ?? null) === $row['created_at'] && is_int($payload['exp'] ?? null) && $payload['exp'] > ($this->now)()) {
                return true;
            }
        }
        return false;
    }

    /** A file of the edition's private place: never through a link, never out of it. */
    private function file(string $method, array $row, string $rest, string $base): array
    {
        $dir = $this->editions->privateDirOf($row);
        $real = realpath($dir);
        if ($real === false) {
            return self::notFound($method);
        }
        $at = $dir;
        foreach ($rest === '' ? [] : explode('/', rtrim($rest, '/')) as $part) {
            $at .= '/' . $part;
            if (is_link($at)) {
                return self::notFound($method);
            }
        }
        $relative = $rest;
        if ($relative !== '' && !str_ends_with($relative, '/') && is_dir($dir . '/' . $relative)) {
            return self::answer(301, ['Location' => $base . $relative . '/'], '', $method);
        }
        if ($relative === '' || str_ends_with($relative, '/')) {
            $relative .= 'index.html';
        }
        $file = $dir . '/' . $relative;
        $type = self::TYPES[strtolower(pathinfo($relative, PATHINFO_EXTENSION))] ?? null;
        $full = realpath($file);
        if ($type === null || is_link($file) || !is_file($file) || $full === false || !str_starts_with($full, $real . DIRECTORY_SEPARATOR)) {
            return self::notFound($method);
        }
        return self::answer(200, ['Content-Type' => $type], (string) file_get_contents($file), $method);
    }

    private function cookieMac(string $payload): string
    {
        return hash_hmac('sha256', $this->client . "\n" . $payload, hash_hmac('sha256', self::COOKIE_VERSION, $this->key, true));
    }

    public static function cookieName(string $id): string
    {
        return '__Secure-wge-view-' . $id;
    }

    private function record(string $actor, string $path, int $status): void
    {
        if ($this->auditFile === null) {
            return;
        }
        $line = json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z', intdiv(($this->now)(), 1000)), 'actor' => $actor, 'path' => $path, 'status' => $status], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($this->auditFile, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Logs why a ticket was refused (the person sees only that it was), and says so with null. */
    private static function why(string $reason): ?string
    {
        error_log('wge: refused a ticket to view an edition (' . $reason . ')');
        return null;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Every answer: not for search engines, nor kept by caches; the body left out for HEAD. */
    private static function answer(int $status, array $headers, string $body, string $method): array
    {
        return [$status, $headers + [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
        ], $method === 'HEAD' ? '' : $body];
    }

    private static function notFound(string $method): array
    {
        return self::answer(404, ['Content-Type' => 'text/plain; charset=utf-8'], "not found\n", $method);
    }

    /** No ticket or cookie that lets one see it: a short page that says where to open it from. */
    private static function refused(string $method): array
    {
        $html = "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<title>このサイトは非公開です</title>\n<meta name=\"robots\" content=\"noindex, nofollow\">\n</head>\n<body>\n"
            . "<p>このサイトは非公開です。見るには、編集の画面（ログインしたあとの画面）のリンクから開き直してください。リンクには期限があります。</p>\n"
            . "<p lang=\"en\">This site is private. Open it again from the link on the editing screen, after signing in.</p>\n"
            . "</body>\n</html>\n";
        return self::answer(403, ['Content-Type' => 'text/html; charset=utf-8'], $html, $method);
    }
}
