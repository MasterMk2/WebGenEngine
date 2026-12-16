<?php
// The way of viewing a private edition (2026-12-07, server.md §6.5, editions.md §5.1): GET and HEAD
// only, on an origin of its own (WGE_VIEW_ORIGIN; never the front's: a site's pages may carry
// scripts), at /_view/<id>/…. Whom the front lets see it (in WGE's words: whom the front vouches
// for) is sent with a ticket the front signs with the key it shares with WGE (svc-auth):
//   /_view/<id>/_ticket/<ticket>   ticket = base64url(payload) "." hex(HMAC-SHA256(key, "wge-view/v1\n" client "\n" base64url(payload)))
//   payload = {"v":1,"e":"<id>","c":<the edition's createdAt>,"o":"<WGE_VIEW_ORIGIN>","exp":<ms>,"actor":"<who>","nonce":"<16-64 of A-Za-z0-9_->"}
// Its time is short (at most TICKET_MS ahead), it is taken once, and only for that edition (made
// then) on that origin. WGE then sets a cookie for that origin and that edition's path only
// (HttpOnly, Secure, SameSite=Lax, for COOKIE_MS), of the time the edition was made private (made
// private again, those given before are no longer taken), and sends the browser on to /_view/<id>/;
// the edition's files are given with it while the edition is private. Whatever fails (no such
// edition, not private, a ticket or a cookie not taken, none), the answer is one and the same for any
// id, a page that says where to open it from. No answer of this way is for search
// engines nor caches, nor may be framed or read from another origin. handle() takes the request as
// plain values and returns [status, headers, body], so the tests call it without a server.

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
    /** A reason of refusal is logged once in this time, with how many more there were since. */
    public const LOG_MS = 600_000;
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
        /** Where the refusals are counted, so the log says each reason once in LOG_MS with how many more; null logs each */
        private readonly ?string $logFile = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /** Whether WGE_VIEW_ORIGIN is an origin this way can be served on: https, a host, a port at most. */
    public static function validOrigin(string $origin): bool
    {
        return preg_match('#^https://[A-Za-z0-9.-]+(?::\d{1,5})?$#D', $origin) === 1;
    }

    /**
     * An address's host and port, to tell whether two are served by the same host: lower-case, the
     * scheme left out (http and https of one host are one host), and the port left out when it is a
     * scheme's own (80, 443). Null for none.
     */
    public static function hostOf(?string $url): ?string
    {
        $parts = $url === null ? false : parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $port = $parts['port'] ?? null;
        return strtolower($parts['host']) . ($port === null || $port === 80 || $port === 443 ? '' : ':' . $port);
    }

    /** Whether a request is for this way (the rest is the front's). */
    public static function isFor(string $target): bool
    {
        return str_starts_with($target, Editions::VIEW_PATH) || $target === rtrim(Editions::VIEW_PATH, '/');
    }

    /**
     * Makes a ticket as the front does (for the tests and the fixtures; the front has its own).
     */
    public static function ticket(string $key, string $client, string $id, int $created, string $origin, int $exp, string $actor, string $nonce): string
    {
        $payload = self::b64(json_encode(['v' => 1, 'e' => $id, 'c' => $created, 'o' => $origin, 'exp' => $exp, 'actor' => $actor, 'nonce' => $nonce], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
                $this->note('a view sent with a front\'s signature');
                return self::closed($method);
            }
        }
        // Only on its own origin, as the entrance passes it on (the Host as the browser sent it).
        $host = strtolower($headers['host'] ?? '');
        if ($host === '' || $host !== strtolower((string) substr($this->origin, strlen('https://')))) {
            $this->note('a view for another host');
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
        // Whatever fails here (no such edition, not private, a ticket or a cookie not taken, none),
        // the answer is one and the same, for any id: it never tells whether there is such an edition.
        $row = $this->editions->find($id);
        $private = $row !== null && Editions::isPrivate($row);
        if (preg_match('#^_ticket/([A-Za-z0-9_.-]{1,' . self::MAX_TICKET . '})$#D', $rest, $t) === 1) {
            if (!$private) {
                $this->note('a ticket for no private edition');
                return self::closed($method);
            }
            return $this->enter($method, $row, $t[1]);
        }
        if (!$private || $this->vouched($row, $headers['cookie'] ?? '') !== true) {
            return self::closed($method);
        }
        return $this->file($method, $row, $rest, $base);
    }

    /** A ticket taken: the cookie set, and the browser sent on to the edition. */
    private function enter(string $method, array $row, string $ticket): array
    {
        $actor = $this->take($row['id'], (int) $row['created_at'], $ticket);
        if ($actor === null) {
            return self::closed($method);
        }
        $exp = ($this->now)() + self::COOKIE_MS;
        $payload = self::b64(json_encode(['e' => $row['id'], 'c' => $row['created_at'], 'g' => $row['visibility_since'] ?? null, 'exp' => $exp, 'actor' => $actor], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $value = $payload . '.' . $this->cookieMac($payload);
        $this->record($actor, Editions::VIEW_PATH . $row['id'] . '/_ticket', 303);
        return self::answer(303, [
            'Location' => Editions::VIEW_PATH . $row['id'] . '/',
            'Set-Cookie' => self::cookieName($row['id']) . '=' . $value . '; Path=' . Editions::VIEW_PATH . $row['id'] . '/; Max-Age=' . intdiv(self::COOKIE_MS, 1000) . '; Secure; HttpOnly; SameSite=Lax',
            'Content-Type' => 'text/plain; charset=utf-8',
        ], '', $method);
    }

    /**
     * Checks a ticket for edition $id (made at $created): signed by the front, of the version, for
     * this edition and this origin, not ended, not too far ahead, not taken before. The actor it
     * names, or null.
     */
    public function take(string $id, int $created, string $ticket): ?string
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || preg_match('/^[0-9a-f]{64}$/D', $parts[1]) !== 1 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1) {
            return $this->why('form');
        }
        if (!hash_equals(hash_hmac('sha256', self::TICKET_VERSION . "\n" . $this->client . "\n" . $parts[0], $this->key), $parts[1])) {
            return $this->why('signature');
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $payload = $json === false ? null : json_decode($json, true, 4);
        if (!is_array($payload) || array_is_list($payload) || array_diff(array_keys($payload), ['v', 'e', 'c', 'o', 'exp', 'actor', 'nonce']) !== [] || count($payload) !== 7) {
            return $this->why('payload');
        }
        if ($payload['v'] !== 1 || $payload['e'] !== $id || $payload['c'] !== $created) {
            return $this->why('edition');
        }
        if ($payload['o'] !== $this->origin) {
            return $this->why('origin');
        }
        $now = ($this->now)();
        if (!is_int($payload['exp']) || $payload['exp'] <= $now || $payload['exp'] > $now + self::TICKET_MS + SvcAuth::MAX_SKEW_MS) {
            return $this->why('time');
        }
        if (!is_string($payload['actor']) || preg_match('/^[\x21-\x7e]{1,128}$/D', $payload['actor']) !== 1) {
            return $this->why('actor');
        }
        if (!is_string($payload['nonce']) || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $payload['nonce']) !== 1) {
            return $this->why('nonce');
        }
        // Taken once: kept until it ends (checked last, so a ticket not signed cannot use one up).
        $this->db->exec('CREATE TABLE IF NOT EXISTS view_tickets (nonce TEXT PRIMARY KEY, until INTEGER NOT NULL)');
        $this->db->prepare('DELETE FROM ' . self::TICKETS . ' WHERE until < ?')->execute([$now]);
        $q = $this->db->prepare('INSERT OR IGNORE INTO ' . self::TICKETS . ' (nonce, until) VALUES (?, ?)');
        $q->execute([$payload['nonce'], $payload['exp']]);
        if ($q->rowCount() !== 1) {
            return $this->why('replay');
        }
        return $payload['actor'];
    }

    /**
     * Whether the request carries this edition's cookie, made by WGE for it while it is private as it
     * is now (of the same time), not ended. Null when it carries none.
     */
    private function vouched(array $row, string $cookies): ?bool
    {
        $name = self::cookieName($row['id']);
        $seen = false;
        foreach (explode(';', $cookies) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($k !== $name) {
                continue;
            }
            $seen = true;
            $parts = explode('.', $v);
            if (count($parts) !== 2 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1 || !hash_equals($this->cookieMac($parts[0]), $parts[1])) {
                continue;
            }
            $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
            $payload = $json === false ? null : json_decode($json, true, 4);
            if (is_array($payload) && ($payload['e'] ?? null) === $row['id'] && ($payload['c'] ?? null) === $row['created_at'] && array_key_exists('g', $payload) && $payload['g'] === ($row['visibility_since'] ?? null) && is_int($payload['exp'] ?? null) && $payload['exp'] > ($this->now)()) {
                return true;
            }
        }
        if ($seen) {
            $this->note('a cookie not taken');
        }
        return $seen ? false : null;
    }

    /** A file of the edition's private place: never through a link, never out of it. */
    private function file(string $method, array $row, string $rest, string $base): array
    {
        return self::fileOf($this->editions, $method, $row, $rest, $base);
    }

    /**
     * A file of a private edition's folder, by the rest of the way after its base (a folder's
     * index.html; a folder without its "/" sent on to it): none through a link, none outside the
     * folder, none of a kind not served. Also a server on its own's (standalone-editions.md §3).
     *
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function fileOf(Editions $editions, string $method, array $row, string $rest, string $base): array
    {
        $dir = $editions->privateDirOf($row);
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
    private function why(string $reason): ?string
    {
        $this->note('a ticket (' . $reason . ')');
        return null;
    }

    /**
     * Logs a refusal: each reason once in LOG_MS, with how many more there were since, so requests
     * from outside cannot fill the log (logFile counts them, under its lock).
     */
    private function note(string $what): void
    {
        self::logOnce($this->logFile, 'refused ' . $what . ' (the way of viewing)', ($this->now)());
    }

    /**
     * Logs "wge: $line" once in LOG_MS, with how many more there were since (counted in $file, under
     * its lock); without $file, each time.
     */
    public static function logOnce(?string $file, string $line, int $now): void
    {
        $handle = $file === null ? false : @fopen($file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            error_log('wge: ' . $line);
            return;
        }
        try {
            $seen = json_decode((string) stream_get_contents($handle), true);
            $seen = is_array($seen) ? $seen : [];
            $was = $seen[$line] ?? null;
            if (!is_array($was) || $now - (int) ($was['at'] ?? 0) >= self::LOG_MS) {
                $more = is_array($was) ? (int) ($was['more'] ?? 0) : 0;
                error_log('wge: ' . $line . ($more > 0 ? '; ' . $more . ' more of it since it was last said' : ''));
                $seen[$line] = ['at' => $now, 'more' => 0];
            } else {
                $seen[$line]['more'] = (int) ($was['more'] ?? 0) + 1;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($seen, JSON_UNESCAPED_SLASHES));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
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
            // Never framed, nor opened beside a page of another origin, nor read by one.
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ], $method === 'HEAD' ? '' : $body];
    }

    private static function notFound(string $method): array
    {
        return self::answer(404, ['Content-Type' => 'text/plain; charset=utf-8'], "not found\n", $method);
    }

    /**
     * Nothing to see here without a ticket or a cookie that lets one in: one answer for every id
     * (there or not, private or not) and every reason, a short page that says where to open a private
     * site from (the cookie may have ended).
     */
    private static function closed(string $method): array
    {
        $html = "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<title>このページは表示できません</title>\n<meta name=\"robots\" content=\"noindex, nofollow\">\n</head>\n<body>\n"
            . "<p>このページは表示できません。非公開のサイトを見るには、編集画面（ログインしたあとの画面）のリンクから開き直してください。リンクと、開いたあとに閲覧できる時間には期限があります。</p>\n"
            . "<p lang=\"en\">This page cannot be seen. To see a private site, open it again from the link on the editing screen, after signing in.</p>\n"
            . "</body>\n</html>\n";
        return self::answer(404, ['Content-Type' => 'text/html; charset=utf-8'], $html, $method);
    }
}
