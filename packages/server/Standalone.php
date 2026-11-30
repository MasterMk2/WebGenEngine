<?php
// The editor and the save API on their own, without a front (docs/design/standalone.md): people
// sign in here (Accounts.php), and one table, ROUTES, says what each way in needs. A way not in
// the table is refused (403), so a way added to Api stays closed here until a row is added for it.
// Api itself keeps no roles (foundation.md §2): this is what stands in front of it. The published
// site is not served here; where it is served from is decided with the way of setting it up on a
// rental server. handle() takes the request as plain values and returns [status, headers, body],
// so the tests call it without a web server; standalone.php is the entry for PHP's built-in server.

declare(strict_types=1);

namespace WebGenEngine\Server;

final class Standalone
{
    /** A page's id, as Api reads it. */
    private const PAGE = '[a-z0-9][a-z0-9-]{0,63}';

    /**
     * Every way in: [method, path, what it needs]. "open" is answered before signing in too,
     * "signed-in" needs anyone signed in, and the others are permissions (Accounts::ROLES).
     * A fourth value is what the way needs instead when the page is published: a published page's
     * title and date are written to the site at once (Api's "meta").
     */
    public const ROUTES = [
        ['GET', '#^/$#D', 'open'],
        // The editor's files and the source's, as in the repository; the sign-in page is one of them.
        ['GET', '#^/editor/[A-Za-z0-9._/-]*$#D', 'open'],
        // The site's theme, before the row for the source's other files.
        ['GET', '#^/source/theme\.json$#D', 'edit'],
        ['GET', '#^/source/[A-Za-z0-9._/-]*$#D', 'open'],
        // Images saved from the editor, drafts' too; images only, never SVG (as Front.php).
        ['GET', '#^/media/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$#D', 'edit'],
        // Before signing in, it says only that one must.
        ['GET', '#^/api/ping$#D', 'open'],
        ['POST', '#^/api/login$#D', 'open'],
        ['POST', '#^/api/logout$#D', 'open'],
        ['POST', '#^/api/account/password$#D', 'signed-in'],
        ['GET', '#^/api/pages$#D', 'edit'],
        ['GET', '#^/api/deleted-pages$#D', 'edit'],
        ['POST', '#^/api/media$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:load|draft)$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/meta$#D', 'edit', 'publish'],
        ['GET', '#^/api/pages/' . self::PAGE . '/versions(?:/\d{1,9})?$#D', 'edit'],
        ['POST', '#^/api/pages/' . self::PAGE . '/(?:publish|undo-publish|delete|restore)$#D', 'publish'],
        // The site's plugins, listed and turned on or off by admins (plugins.md §5).
        ['GET', '#^/api/plugins$#D', 'admin'],
        ['POST', '#^/api/plugins/' . Plugins::ID . '/(?:enable|disable)$#D', 'admin'],
        ['GET', '#^/api/users$#D', 'admin'],
        ['POST', '#^/api/users$#D', 'admin'],
        ['POST', '#^/api/users/' . Accounts::NAME . '/(?:role|password|disabled)$#D', 'admin'],
    ];

    /** On every answer. PHP's answers are never kept by a cache in front (requirements R6). */
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'same-origin',
    ];

    /** What the editor shows for a refusal; it shows "message" as it is. */
    private const MESSAGES = [
        'unauthenticated' => 'ログインしてください。しばらく操作しなかったときは、もう一度ログインしてください',
        'edit' => 'この操作をする権限がありません',
        'publish' => '公開・公開の取り消し・削除・元に戻すは、編集者か管理者だけができます。公開中のページの題名や日付を変えるときも同じです',
        'admin' => '管理者だけができる操作です',
        'login-failed' => '名前かパスワードが違います',
        'throttled' => 'ログインの失敗が続いたため、しばらく受け付けません。15 分ほど待ってから、もう一度試してください',
        'wrong-password' => 'いまのパスワードが違います',
        'invalid-name' => '名前は、英小文字・数字・ハイフン・下線で 32 文字までにしてください（先頭は英小文字か数字）',
        'invalid-role' => '役割は、管理者・編集者・書き手から選んでください',
        'exists' => 'その名前はもう使われています',
        'no-user' => 'その利用者はいません',
        'last-admin' => '管理者が 1 人もいなくなるため、変えられません。先にほかの人を管理者にしてください',
        'self' => '自分自身には使えません。自分のパスワードは「自分のパスワードを変える」で変えてください',
        'password-short' => 'パスワードは 12 文字以上にしてください',
        'password-long' => 'パスワードが長すぎます。72 バイト（半角で 72 文字、全角ならおよそ 24 文字）までにしてください',
        'password-chars' => 'パスワードに使えない文字（改行など）が入っています',
        'bad-request' => '要求の形が正しくありません',
    ];
    private const STATUS = ['no-user' => 404, 'exists' => 409, 'last-admin' => 409, 'self' => 409, 'wrong-password' => 409, 'throttled' => 429];

    private const NOT_FOUND = [404, ['Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, "not found\n"];

    /** @var list<string> */
    private readonly array $origins;
    /** @var list<string> */
    private readonly array $hosts;
    private readonly bool $secure;
    private readonly string $cookie;
    /** @var \Closure(): int */
    private \Closure $now;
    /** Who the change being answered is recorded under; null records nothing. */
    private ?string $actor = null;

    public function __construct(
        private readonly Accounts $accounts,
        private readonly Api $api,
        /** The pages' database, read only to tell whether a page is published */
        private readonly \PDO $db,
        private readonly string $packages,
        private readonly string $siteDir,
        /** @var list<string> where people open the editor, as origins() gives them */
        array $origins,
        /** One JSON line per change (time, actor, path, status), as Front.php; null keeps none */
        private readonly ?string $auditFile = null,
        ?\Closure $now = null,
        /** The editor's sample images beside published pages (not for a blog or a site) */
        private readonly bool $copySamples = true,
        /** The site's theme, which the editor's preview reads as source/theme.json; null is the default one */
        private readonly ?array $theme = null,
    ) {
        if ($origins === [] || self::origins(implode(',', $origins)) !== $origins) {
            throw new \InvalidArgumentException('origins must be as Standalone::origins() gives them');
        }
        $this->origins = $origins;
        $this->hosts = array_map(self::hostOf(...), $origins);
        $this->secure = str_starts_with($origins[0], 'https://');
        // __Host-: the browser keeps it only from https, for this host and path "/" (no other host sets it).
        $this->cookie = $this->secure ? '__Host-wge-session' : 'wge-session';
        $this->now = $now ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * Where people open the editor, from a setting such as "https://cms.example.com" (several are
     * separated by commas), each as the browser sends it in Origin: lower case, no default port.
     * http:// is for this machine only (127.0.0.1, localhost, [::1]): elsewhere a password would
     * travel unencrypted. Null when the setting is not that.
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

    /** The Host header a browser sends for an origin. */
    public static function hostOf(string $origin): string
    {
        return substr($origin, strpos($origin, '://') + 3);
    }

    /** @return list<string> */
    public function hosts(): array
    {
        return $this->hosts;
    }

    /**
     * @param string $target the request target as received (path and query, not decoded)
     * @param array<string, string> $headers lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public function handle(string $method, string $target, string $body, array $headers): array
    {
        $this->actor = null;
        // Only the names it is set up for: another name pointed at this server (DNS rebinding) is refused.
        if (!in_array(strtolower($headers['host'] ?? ''), $this->hosts, true)) {
            return self::refused($target, 403, 'forbidden');
        }
        // Plain paths only, as Front.php: no query, no escapes, no dot segments.
        if (preg_match('#^/[A-Za-z0-9._/-]*$#D', $target) !== 1 || str_contains($target, '..') || str_contains($target, '//')) {
            return self::NOT_FOUND;
        }
        $route = self::routeOf($method, $target);
        if ($route === null) {
            return self::refused($target, 403, 'forbidden');
        }
        // A change must come from the editor's own pages (server.md §2.2, standalone.md §4).
        if ($method === 'POST' && !$this->fromHere($headers)) {
            return self::refused($target, 403, 'forbidden');
        }
        $token = self::cookieOf($headers['cookie'] ?? '', $this->cookie);
        $account = $token === null ? null : $this->accounts->session($token);
        $need = isset($route[3]) && $this->isLive($target) ? $route[3] : $route[2];
        if ($method === 'POST' && $account !== null) {
            $this->actor = $account['name'];
        }
        if ($need !== 'open' && $account === null) {
            $reply = self::refused($target, 401, 'unauthenticated');
        } elseif ($need !== 'open' && $need !== 'signed-in' && !in_array($need, $account['can'], true)) {
            $reply = self::json(403, ['ok' => false, 'reason' => 'forbidden', 'need' => $need, 'message' => self::MESSAGES[$need]]);
        } else {
            $reply = $this->answer($method, $target, $body, $headers, $token, $account);
        }
        // A session that is over is forgotten by the browser too.
        if ($token !== null && $account === null && !isset($reply[1]['Set-Cookie'])) {
            $reply[1]['Set-Cookie'] = $this->cookieFor('');
        }
        if ($method === 'POST' && $this->actor !== null) {
            $this->record($this->actor, $target, $reply[0]);
        }
        return $reply;
    }

    private function answer(string $method, string $target, string $body, array $headers, ?string $token, ?array $account): array
    {
        if ($target === '/') {
            return [302, ['Location' => '/editor/'] + self::HEADERS, ''];
        }
        if ($target === '/api/ping') {
            if ($account === null) {
                // Nothing of the site before signing in: only that this server signs people in.
                return self::json(401, ['ok' => false, 'reason' => 'unauthenticated', 'login' => true, 'message' => self::MESSAGES['unauthenticated']]);
            }
            [$status, $reply] = $this->api->handle('GET', '/api/ping', '', $headers);
            return self::json($status, $reply + ($status === 200 ? ['account' => $account] : []));
        }
        if ($target === '/api/login') {
            return $this->login($body, $token);
        }
        if ($target === '/api/logout') {
            if ($token !== null) {
                $this->accounts->signOut($token);
            }
            return self::json(200, ['ok' => true], ['Set-Cookie' => $this->cookieFor('')]);
        }
        if ($target === '/api/account/password') {
            return $this->changePassword($body, $account);
        }
        if ($target === '/api/users' || str_starts_with($target, '/api/users/')) {
            return $this->manage($method, $target, $body, $account);
        }
        if (str_starts_with($target, '/api/')) {
            [$status, $reply] = $this->api->handle($method, $target, $body, $headers);
            if ($this->copySamples && $status === 200 && preg_match('#^/api/pages/[a-z0-9-]+/(publish|undo-publish)$#D', $target) === 1) {
                $this->copySampleImages();
            }
            return self::json($status, $reply);
        }
        return $this->file($target);
    }

    // ------------------------------------------------------------ signing in

    private function login(string $body, ?string $token): array
    {
        // Recorded only once the password is checked: refusals before that (the limit) are not.
        $this->actor = null;
        $input = self::input($body);
        if (!is_string($input['name'] ?? null) || !is_string($input['password'] ?? null)) {
            return self::failed('bad-request', 400);
        }
        $result = $this->accounts->signIn(strtolower(trim($input['name'])), $input['password']);
        if (!$result['ok']) {
            // A failure that was checked is recorded, without the name typed (it may be a password).
            if ($result['reason'] === 'login-failed') {
                $this->actor = '';
            }
            return self::failed($result['reason'], 401);
        }
        // A new session every time: one the browser brought ends here.
        if ($token !== null) {
            $this->accounts->signOut($token);
        }
        $this->actor = $result['account']['name'];
        return self::json(200, ['ok' => true, 'account' => $result['account']], ['Set-Cookie' => $this->cookieFor($result['token'])]);
    }

    private function changePassword(string $body, array $account): array
    {
        $input = self::input($body);
        if (!is_string($input['current'] ?? null) || !is_string($input['password'] ?? null)) {
            return self::failed('bad-request', 400);
        }
        $result = $this->accounts->changePassword($account['name'], $input['current'], $input['password']);
        if (!$result['ok']) {
            return self::failed($result['reason'], 422);
        }
        return self::json(200, ['ok' => true, 'account' => $result['account']], ['Set-Cookie' => $this->cookieFor($result['token'])]);
    }

    // ------------------------------------------------------------ the users (admins only)

    private function manage(string $method, string $target, string $body, array $account): array
    {
        if ($method === 'GET') {
            return self::json(200, ['ok' => true, 'users' => $this->accounts->users()]);
        }
        $input = self::input($body);
        if ($input === null) {
            return self::failed('bad-request', 400);
        }
        if ($target === '/api/users') {
            if (!is_string($input['name'] ?? null) || !is_string($input['role'] ?? null) || !is_string($input['password'] ?? null)) {
                return self::failed('bad-request', 400);
            }
            return self::result($this->accounts->addUser(strtolower(trim($input['name'])), $input['role'], $input['password']));
        }
        preg_match('#^/api/users/(' . Accounts::NAME . ')/(role|password|disabled)$#D', $target, $m);
        [, $name, $what] = $m;
        // One's own password needs the one in use (account/password), and no admin disables themselves.
        if ($name === $account['name'] && $what !== 'role') {
            return self::failed('self', 409);
        }
        $value = $input[$what] ?? null;
        if ($what === 'disabled' ? !is_bool($value) : !is_string($value)) {
            return self::failed('bad-request', 400);
        }
        return self::result(match ($what) {
            'role' => $this->accounts->setRole($name, $value),
            'password' => $this->accounts->setPassword($name, $value),
            'disabled' => $this->accounts->setDisabled($name, $value),
        });
    }

    // ------------------------------------------------------------ helpers

    /** The row of ROUTES for this request, or null. */
    public static function routeOf(string $method, string $path): ?array
    {
        foreach (self::ROUTES as $route) {
            if ($route[0] === $method && preg_match($route[1], $path) === 1) {
                return $route;
            }
        }
        return null;
    }

    // The custom header and the JSON type need a CORS preflight from another origin, which is never
    // answered (server.md §2.2). Browsers also say where a request comes from; when they do, it
    // must be one of the editor's origins.
    private function fromHere(array $headers): bool
    {
        if (($headers['x-wge-request'] ?? '') !== '1' || !str_starts_with($headers['content-type'] ?? '', 'application/json')) {
            return false;
        }
        if (isset($headers['origin']) && !in_array(strtolower($headers['origin']), $this->origins, true)) {
            return false;
        }
        return !isset($headers['sec-fetch-site']) || $headers['sec-fetch-site'] === 'same-origin';
    }

    private function isLive(string $target): bool
    {
        if (preg_match('#^/api/pages/(' . self::PAGE . ')/#', $target, $m) !== 1) {
            return false;
        }
        try {
            return (new PageStore($this->db, $m[1]))->publishedSource() !== null;
        } catch (PageNotLoaded) {
            return false;
        }
    }

    private function file(string $target): array
    {
        if (preg_match('#^/media/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$#D', $target, $m) === 1) {
            $file = StaticFiles::read($this->siteDir . '/media', $m[1]);
        } elseif ($target === '/source/theme.json') {
            $theme = $this->theme ?? json_decode((string) file_get_contents($this->packages . '/source/theme.default.json'), true, 512, JSON_THROW_ON_ERROR);
            $file = ['application/json; charset=utf-8', json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        } elseif (preg_match('#^/(editor|source)/(.*)$#D', $target, $m) === 1) {
            $file = StaticFiles::read($this->packages . '/' . $m[1], $m[2]);
        } else {
            $file = null;
        }
        return $file === null ? self::NOT_FOUND : [200, ['Content-Type' => $file[0]] + self::HEADERS, $file[1]];
    }

    private static function cookieOf(string $header, string $name): ?string
    {
        foreach (explode(';', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if ($pair[0] === $name && ($pair[1] ?? '') !== '') {
                return $pair[1];
            }
        }
        return null;
    }

    // HttpOnly: scripts never read it. SameSite=Strict: no other site's page sends it, and nothing is
    // lost by it, since the pages are served without it and only their own requests carry it
    // (standalone.md §4). No Max-Age: it goes when the browser closes; the session ends on its own
    // after its time anyway. An empty value removes it.
    private function cookieFor(string $token): string
    {
        return $this->cookie . '=' . $token . '; Path=/; HttpOnly; SameSite=Strict' . ($this->secure ? '; Secure' : '') . ($token === '' ? '; Max-Age=0' : '');
    }

    private static function input(string $body): ?array
    {
        $input = json_decode($body, true);
        return is_array($input) ? $input : null;
    }

    private static function result(array $result): array
    {
        return $result['ok'] ? self::json(200, $result) : self::failed($result['reason'], 422);
    }

    private static function failed(string $reason, int $status): array
    {
        return self::json(self::STATUS[$reason] ?? $status, ['ok' => false, 'reason' => $reason] + (isset(self::MESSAGES[$reason]) ? ['message' => self::MESSAGES[$reason]] : []));
    }

    // The save API's form for its own ways, plain text for the others.
    private static function refused(string $target, int $status, string $reason): array
    {
        if (str_starts_with($target, '/api/')) {
            return self::json($status, ['ok' => false, 'reason' => $reason] + (isset(self::MESSAGES[$reason]) ? ['message' => self::MESSAGES[$reason]] : []));
        }
        return [$status, ['Content-Type' => 'text/plain; charset=utf-8'] + self::HEADERS, $reason . "\n"];
    }

    private static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, $headers + ['Content-Type' => 'application/json; charset=utf-8'] + self::HEADERS, json_encode(['wge' => 1] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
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
    // (as Front.php: the site is served elsewhere, so they are copied beside it).
    private function copySampleImages(): void
    {
        $dir = $this->siteDir . '/sample';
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
