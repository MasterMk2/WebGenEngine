<?php
// The editor and the save API behind a trusted front: an app that signs its users in, decides
// what each may do, and calls this server with a svc-auth/v1 signature (SvcAuth.php). Every
// request must carry a good signature; the front sends only the paths it allows. The published
// site is not served here: it is served on its own origin, apart from the front's (server.md §6).
// handle() takes the request as plain values and returns [status, headers, body], so the tests
// call it without a web server; trusted-front.php is the entry for PHP's built-in server.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Front
{
    private const NOT_FOUND = [404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'], "not found\n"];

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private readonly SvcAuth $auth,
        private readonly Api $api,
        private readonly string $packages,
        private readonly string $siteDir,
        /** One JSON line per change (time, actor, path, status); null keeps none */
        private readonly ?string $auditFile = null,
        ?\Closure $now = null,
        /** The editor's sample images beside published pages (not for a blog, whose posts start without them) */
        private readonly bool $copySamples = true,
        /** The site's theme, which the editor's preview reads as source/theme.json; null is the default one */
        private readonly ?array $theme = null,
        /**
         * The editions (editions.md §6): given an id, the edition's Api, the folder it is written
         * to, its theme, whether sample images go with it and its state; a string when it cannot be
         * served (what is wrong, for the log); null when there is no such edition (or none at all).
         * Null here: /e/… is not found, as before.
         *
         * @var (\Closure(string): (array{api: Api, siteDir: string, theme: array|null, copySamples: bool, state: string}|string|null))|null
         */
        private readonly ?\Closure $edition = null,
        /**
         * The server's own ways of the editions (/api/editions, and the switch: /api/editions/<id>/switch,
         * …/switch/preview, /api/editions/undo-switch; an edition's settings, theme and types, taking
         * one off and how it is shown: /api/editions/<id>/(settings|theme|types|remove|visibility); the
         * move to folders and the page at the site's top: /api/editions/folders, /api/editions/top;
         * editions.md §5.1, §6, §9, §14): given the method, the path,
         * the body and the headers, [status, body]; null leaves the request to the live edition's Api
         * (as before).
         *
         * @var (\Closure(string, string, string, array<string, string>): (array{0: int, 1: array<string, mixed>}|null))|null
         */
        private readonly ?\Closure $editions = null,
    ) {
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * @param string $target the request target as received (path and query, not decoded)
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public function handle(string $method, string $target, string $body, array $headers): array
    {
        $check = $this->auth->verify($method, $target, $body, $headers);
        if (!$check['ok']) {
            // The reason goes to the log only; the person never sees this answer (the front sent nothing wrong).
            error_log('wge: refused a request not signed by the front (' . $check['reason'] . ')');
            return self::json(403, ['ok' => false, 'reason' => 'forbidden']);
        }
        // The front sends plain paths: no query and no escapes.
        if (preg_match('#^/[A-Za-z0-9._/-]*$#D', $target) !== 1 || str_contains($target, '..') || str_contains($target, '//')) {
            return self::NOT_FOUND;
        }
        // The live edition, unless /e/<id> names another (editions.md §6). The signature was checked
        // on the whole path, /e/<id> with it, so an edition cannot be swapped for another on the way.
        $audit = $target;
        [$api, $siteDir, $theme, $copySamples] = [$this->api, $this->siteDir, $this->theme, $this->copySamples];
        if ($this->edition !== null && preg_match('#^/e/(' . Editions::ID . ')(/.*)$#D', $target, $m) === 1) {
            $edition = ($this->edition)($m[1]);
            if ($edition === null) {
                return self::NOT_FOUND;
            }
            if (is_string($edition)) {
                error_log('wge: the edition ' . $m[1] . ' is not served: ' . $edition);
                return [503, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'], "not configured\n"];
            }
            // A past edition is kept as it was written: it is read, never written (editions.md §6). One
            // kept in its own folder is written as a live one (§14.1 3).
            if ($edition['state'] === 'past' && ($edition['folder'] ?? null) === null && $method === 'POST' && str_starts_with($m[2], '/api/')) {
                return self::reply(409, ['ok' => false, 'reason' => 'edition-past']);
            }
            [$api, $siteDir, $theme, $copySamples] = [$edition['api'], $edition['siteDir'], $edition['theme'], $edition['copySamples']];
            $target = $m[2];
        } elseif ($this->editions !== null && preg_match('#^/api/editions(?:/' . Editions::ID . '/(?:switch(?:/preview)?|settings|theme|types|remove|visibility|settings/history|settings/restore|theme/history|theme/restore|types/history|types/restore)|/undo-switch|/folders|/top)?$#D', $target) === 1) {
            $answer = ($this->editions)($method, $target, $body, $headers);
            if ($answer !== null) {
                if ($method === 'POST') {
                    $this->record($check['actor'], $audit, $answer[0]);
                }
                return self::reply($answer[0], $answer[1]);
            }
        }
        if (str_starts_with($target, '/api/')) {
            [$status, $reply] = $api->handle($method, $target, $body, $headers);
            if ($method === 'POST') {
                $this->record($check['actor'], $audit, $status);
                if ($copySamples && $status === 200 && preg_match('#^/api/pages/[a-z0-9-]+/(publish|undo-publish)$#D', $target) === 1) {
                    $this->copySampleImages($siteDir);
                }
            }
            return [$status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        }
        // Images of the pages, for the editor's preview (posts reach them as ../media/…). Images only: never SVG.
        if ($method === 'GET' && preg_match('#^/media/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$#D', $target, $m) === 1) {
            $file = StaticFiles::read($siteDir . '/media', $m[1]);
            return $file === null ? self::NOT_FOUND : [200, ['Content-Type' => $file[0], 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], $file[1]];
        }
        if ($method === 'GET' && $target === '/source/theme.json') {
            $theme = $theme ?? json_decode((string) file_get_contents($this->packages . '/source/theme.default.json'), true, 512, JSON_THROW_ON_ERROR);
            return [200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        }
        // No plugin's screen behind a front (plugin-admin-ui.md §4.1): nothing of its way, nor WGE's files
        // for it, is given as the editor's files; in any case of its letters, as Standalone judges it (a
        // server whose files' names take any case would give /editor/Plugin-UI/… as the editor's files).
        if (str_starts_with(strtolower($target), '/editor/plugin-ui/')) {
            return self::NOT_FOUND;
        }
        if ($method === 'GET' && preg_match('#^/(editor|source)/(.*)$#D', $target, $m) === 1) {
            $file = StaticFiles::read($this->packages . '/' . $m[1], $m[2]);
            return $file === null ? self::NOT_FOUND : [200, ['Content-Type' => $file[0], 'Cache-Control' => 'no-store'], $file[1]];
        }
        return self::NOT_FOUND;
    }

    // An answer of the server's own, as the Api's are written.
    private static function reply(int $status, array $body): array
    {
        return [$status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], json_encode(['wge' => 1] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    private static function json(int $status, array $body): array
    {
        return [$status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], json_encode(['wge' => 1] + $body, JSON_THROW_ON_ERROR)];
    }

    // Who changed what, kept beside the data (not in the server's log, which others may read).
    private function record(string $actor, string $path, int $status): void
    {
        if ($this->auditFile === null) {
            return;
        }
        $line = json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z', intdiv(($this->now)(), 1000)), 'actor' => $actor, 'path' => $path, 'status' => $status], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($this->auditFile, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    // Until there is a media library, the sample page's images come from the editor's sample folder
    // (router.php serves them from there; here the site is served elsewhere, so they are copied).
    private function copySampleImages(string $siteDir): void
    {
        $dir = $siteDir . '/sample';
        foreach (glob($this->packages . '/editor/sample/*.svg') ?: [] as $image) {
            $copy = $dir . '/' . basename($image);
            if (!is_file($copy)) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                copy($image, $copy);
            }
        }
    }
}
