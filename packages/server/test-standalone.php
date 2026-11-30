<?php
// Tests for running on its own: accounts, sessions, the limit on sign-ins, and the table of ways in
// (Accounts.php, Standalone.php, standalone-entry.php; docs/design/standalone.md).
// Usage: php packages/server/test-standalone.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Source\Renderer;
use WebGenEngine\Source\SourceFormat;

$failures = [];
$passed = 0;

function check(bool $ok, string $what): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
    } else {
        $failures[] = $what;
    }
}

function removeTree(string $dir): void
{
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$page = "<Section>\n  <Heading level=\"1\">合成の喫茶</Heading>\n</Section>\n";
// Test passwords only. Cheap hashing (cost 4) keeps the tests quick.
$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1'];
$cheap = ['cost' => 4];

// ------------------------------------------------- part 1: where people open it

check(Standalone::origins('https://CMS.example.com:443') === ['https://cms.example.com'], 'an origin is kept as a browser sends it: lower case, no default port');
check(Standalone::origins('http://127.0.0.1:8770, http://localhost:8770') === ['http://127.0.0.1:8770', 'http://localhost:8770'], 'several origins, separated by commas');
check(Standalone::origins('http://[::1]:80') === ['http://[::1]'], 'http:// for [::1] too');
check(Standalone::origins('http://cms.example.com') === null, 'http:// elsewhere than this machine is refused (a password would travel unencrypted)');
check(Standalone::origins('https://a.example,http://127.0.0.1:1') === null, 'origins of two schemes are refused');
check(Standalone::origins('https://a.example/editor') === null && Standalone::origins('') === null && Standalone::origins('https://a.example:99999') === null && Standalone::origins('https://-a.example') === null, 'a path, nothing, a wrong port or a wrong name is refused');
check(Standalone::hostOf('https://cms.example.com') === 'cms.example.com' && Standalone::hostOf('http://127.0.0.1:8770') === '127.0.0.1:8770', 'the Host header of an origin');

// ------------------------------------------------- part 2: accounts

check(Accounts::passwordProblem('short-pass1') === 'password-short', 'a password needs 12 characters');
check(Accounts::passwordProblem(str_repeat('a', 72)) === null && Accounts::passwordProblem(str_repeat('a', 73)) === 'password-long', 'a password is 72 bytes at most (bcrypt reads no further)');
check(Accounts::passwordProblem(str_repeat('あ', 24)) === null && Accounts::passwordProblem(str_repeat('あ', 25)) === 'password-long', 'Japanese counts its bytes: 24 characters fit');
check(Accounts::passwordProblem("abcdefghijk\nl") === 'password-chars' && Accounts::passwordProblem("abcdefghijkl\0") === 'password-chars' && Accounts::passwordProblem("abcdefghijkl\xff") === 'password-chars', 'no line ends, NUL nor broken UTF-8');

$clock = 1_000_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$db = PageStore::openDatabase('sqlite::memory:');
$accounts = new Accounts($db, $now, idleMs: 7_200_000, lifetimeMs: 43_200_000, nameLimit: 5, allLimit: 30, windowMs: 900_000, hashOptions: $cheap);
check(!$accounts->hasUsers(), 'no users at first');
check($accounts->addUser('admin', 'admin', $pw['admin'])['ok'] && $accounts->addUser('editor', 'editor', $pw['editor'])['ok'] && $accounts->addUser('writer', 'writer', $pw['writer'])['ok'], 'users of the three roles are made');
check($accounts->addUser('admin', 'editor', 'another-password')['reason'] === 'exists', 'a name is one person');
check($accounts->addUser('Admin', 'editor', 'another-password')['reason'] === 'invalid-name' && $accounts->addUser('a b', 'editor', 'another-password')['reason'] === 'invalid-name' && $accounts->addUser('-a', 'editor', 'another-password')['reason'] === 'invalid-name', 'names are lower-case letters, digits, "-" and "_"');
check($accounts->addUser('owner', 'owner', 'another-password')['reason'] === 'invalid-role', 'roles are admin, editor and writer only');
check($accounts->addUser('weak', 'writer', 'short')['reason'] === 'password-short', 'a short password is refused when made');
$listed = $accounts->users();
check(array_column($listed, 'name') === ['admin', 'editor', 'writer'] && !str_contains(json_encode($listed), '$2'), 'users are listed by name, without their hashes');
$stored = $db->query("SELECT password_hash FROM users WHERE name = 'admin'")->fetchColumn();
check(is_string($stored) && $stored !== $pw['admin'] && password_verify($pw['admin'], $stored) && password_get_info($stored)['algo'] === PASSWORD_DEFAULT, 'only the hash is kept, made with PASSWORD_DEFAULT');

// ------------------------------------------------- part 3: signing in over HTTP

$site = sys_get_temp_dir() . '/wge-test-standalone-' . bin2hex(random_bytes(4));
mkdir($site, 0775, true);
$audit = $site . '/../' . basename($site) . '-audit.jsonl';
$host = '127.0.0.1:8770';
$api = new Api($db, $site, $format, $renderer, $now, hosts: [$host]);
$sa = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], $audit, $now);
check($sa->hosts() === [$host], 'the Host headers come from the setting');
$threw = false;
try {
    new Standalone($accounts, $api, $db, $packages, $site, ['HTTP://127.0.0.1:8770/'], null, $now);
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'origins not as origins() gives them are refused');

// The cookies each person holds, as a browser keeps them.
$jar = [];
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
// $as names whose cookie goes with the request (null: none). Answers [status, headers, body].
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($sa, &$jar, $json, $host): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($jar[$as])) {
        $h += ['cookie' => 'other=1; wge-session=' . $jar[$as]];
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), array_filter($h, static fn ($v) => $v !== null));
    if ($as !== null && isset($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
        if ($m[1] === '') {
            unset($jar[$as]);
        } else {
            $jar[$as] = $m[1];
        }
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
$login = static fn (string $name, string $password, ?string $as = null): array => $req('POST', '/api/login', ['name' => $name, 'password' => $password], $as ?? $name);

[$status, , $body] = $req('GET', '/api/ping');
check($status === 401 && $body === ['wge' => 1, 'ok' => false, 'reason' => 'unauthenticated', 'login' => true, 'message' => $body['message']], 'before signing in, ping says only that one must: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $req('GET', '/api/pages');
check($status === 401 && $body['reason'] === 'unauthenticated' && !isset($body['login']), 'the save API is closed before signing in');

[$wrongStatus, $wrongHeaders, $wrong] = $login('admin', 'not-the-password');
[$noneStatus, $noneHeaders, $none] = $login('nobody', 'not-the-password');
check($wrongStatus === 401 && $wrong['reason'] === 'login-failed' && !isset($wrongHeaders['Set-Cookie']), 'a wrong password is refused, with no cookie');
check([$noneStatus, $none] === [$wrongStatus, $wrong], 'a name that is no one\'s gets the very same answer');
$accounts->addUser('away', 'editor', 'away-password-12');
$accounts->setDisabled('away', true);
check($login('away', 'away-password-12') === [$wrongStatus, $wrongHeaders, $wrong], 'a disabled account with its right password gets the very same answer too');

[$status, $headers, $body] = $login('admin', $pw['admin']);
$cookie = $headers['Set-Cookie'] ?? '';
check($status === 200 && $body['account'] === ['name' => 'admin', 'role' => 'admin', 'can' => ['edit', 'publish', 'admin']], 'the right password signs in, and says who and what they may do');
check(preg_match('/^wge-session=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Strict$/D', $cookie) === 1, 'the cookie is HttpOnly and SameSite=Strict, and not Secure over http: ' . $cookie);
$token = $jar['admin'];
$rows = $db->query('SELECT token_hash FROM sessions')->fetchAll(PDO::FETCH_COLUMN);
check($rows === [hash('sha256', $token)], 'only the token\'s hash is kept');
[$status, $headers, $body] = $req('GET', '/api/ping', null, 'admin');
check($status === 200 && $body['ok'] === true && $body['account']['name'] === 'admin' && !isset($headers['Set-Cookie']), 'signed in, ping is the API\'s with the account');
[$status, , $body] = $req('GET', '/api/pages', null, 'admin');
check($status === 200 && $body['ok'] === true, 'signed in, the save API answers');

$first = $jar['admin'];
$login('admin', $pw['admin']);
check($jar['admin'] !== $first && $accounts->session($first) === null && $accounts->session($jar['admin']) !== null, 'signing in again makes a new session and ends the one the browser brought');
[$status, , $body] = $login('EDITOR', $pw['editor'], 'editor');
check($status === 200 && $body['account']['name'] === 'editor', 'the name may be typed in capitals');
$login('writer', $pw['writer']);
[$status, $headers, $body] = $req('GET', '/api/ping', null, null, ['cookie' => 'wge-session=' . str_repeat('A', 43)]);
check($status === 401 && str_contains($headers['Set-Cookie'] ?? '', 'Max-Age=0'), 'a cookie of no session is refused and removed');

[$status, , $body] = $req('POST', '/api/login', ['name' => 'admin']);
check($status === 400, 'a sign-in needs a name and a password');

// ------------------------------------------------- part 4: the limit on sign-ins

for ($i = 0; $i < 5; $i++) {
    $login('editor', 'guess-' . $i, 'guesser');
}
[$status, , $body] = $login('editor', $pw['editor'], 'guesser');
check($status === 429 && $body['reason'] === 'throttled', 'after 5 failures for a name, even the right password is refused');
for ($i = 0; $i < 5; $i++) {
    $login('no-such-name', 'guess-' . $i, 'guesser');
}
check($login('no-such-name', 'guess', 'guesser') === $login('editor', 'guess', 'guesser'), 'a name that is no one\'s is limited the same way, with the same answer');
check($accounts->session($jar['editor']) !== null, 'a session already open is not ended by the limit');
$clock += 900_001;
[$status] = $login('editor', $pw['editor'], 'guesser');
check($status === 200, 'when the window has passed, the right password signs in again');
check((int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = 'no-such-name'")->fetchColumn() === 0, 'failures older than the window are cleared');
for ($i = 0; $i < 4; $i++) {
    $login('editor', 'typo-' . $i, 'guesser');
}
$login('editor', $pw['editor'], 'guesser');
for ($i = 0; $i < 4; $i++) {
    $login('editor', 'typo-' . $i, 'guesser');
}
[$status] = $login('editor', $pw['editor'], 'guesser');
check($status === 200, 'signing in clears the failures of that name');
$clock += 900_001;
for ($i = 0; $i < 30; $i++) {
    $login('spray-' . $i, 'guess', 'guesser');
}
[$status, , $body] = $login('writer', $pw['writer'], 'guesser');
check($status === 429 && $body['reason'] === 'throttled', 'after 30 failures for all names together, everyone is refused for a while');
$clock += 900_001;
[$status] = $login('writer', $pw['writer'], 'guesser');
check($status === 200, 'and signs in again when the window has passed');
$failed = (int) $db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
$login('admin', str_repeat('x', 5000), 'guesser');
check((int) $db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() === $failed + 1, 'a password too long to be anyone\'s is a failure like any other');
unset($jar['guesser']);
$clock += 900_001;

// ------------------------------------------------- part 5: how long a session lasts

$login('editor', $pw['editor']);
$clock += 7_200_000;
[$status, $headers] = $req('GET', '/api/ping', null, 'editor');
check($status === 401 && !isset($jar['editor']) && (int) $db->query("SELECT COUNT(*) FROM sessions WHERE user = 'editor'")->fetchColumn() === 0, 'a session unused for 2 hours is over, and removed');
$login('editor', $pw['editor']);
for ($i = 0; $i < 11; $i++) {
    $clock += 3_600_000;
    $req('GET', '/api/ping', null, 'editor');
}
check(isset($jar['editor']) && $req('GET', '/api/ping', null, 'editor')[0] === 200, 'used every hour, it goes on for 11 hours');
$clock += 3_600_000;
check($req('GET', '/api/ping', null, 'editor')[0] === 401, 'but any session is over 12 hours after signing in');
$login('editor', $pw['editor']);
$seen = (int) $db->query("SELECT seen_at FROM sessions WHERE user = 'editor'")->fetchColumn();
$clock += 30_000;
$req('GET', '/api/ping', null, 'editor');
check((int) $db->query("SELECT seen_at FROM sessions WHERE user = 'editor'")->fetchColumn() === $seen, 'its time of use is written at most once a minute');
$clock += 30_000;
$req('GET', '/api/ping', null, 'editor');
check((int) $db->query("SELECT seen_at FROM sessions WHERE user = 'editor'")->fetchColumn() === $clock, 'and then written');

$login('admin', $pw['admin']);
$login('editor', $pw['editor']);
$login('writer', $pw['writer']);

// ------------------------------------------------- part 6: changes come from the editor's pages only (CSRF)

$csrf = [
    'without the custom header' => ['x-wge-request' => ''],
    'as a form' => ['content-type' => 'application/x-www-form-urlencoded'],
    'from another origin' => ['origin' => 'https://evil.example'],
    'from another site (Sec-Fetch-Site)' => ['sec-fetch-site' => 'cross-site'],
    'from a sibling of the same site' => ['sec-fetch-site' => 'same-site'],
];
foreach ($csrf as $what => $h) {
    [$status, , $body] = $req('POST', '/api/pages/csrf/load', ['initialSource' => $page], 'admin', $h);
    check($status === 403 && $body['reason'] === 'forbidden', "a change {$what} is refused");
    [$status] = $req('POST', '/api/login', ['name' => 'admin', 'password' => $pw['admin']], 'csrf', $h);
    check($status === 403, "a sign-in {$what} is refused (no one is signed in from elsewhere)");
}
[$status] = $req('POST', '/api/pages/csrf/load', ['initialSource' => $page], 'admin', ['origin' => null, 'sec-fetch-site' => null]);
check($status === 200, 'a change without Origin nor Sec-Fetch-Site (not from a browser) passes on its headers');
foreach (['evil.example:8770', 'localhost:8770', ''] as $other) {
    [$status] = $req('GET', '/api/ping', null, 'admin', ['host' => $other]);
    [$fileStatus] = $req('GET', '/editor/', null, null, ['host' => $other]);
    check($status === 403 && $fileStatus === 403, "Host \"{$other}\" is not one set up, for the API and the files (DNS rebinding)");
}

// ------------------------------------------------- part 7: the table of ways in

$req('POST', '/api/pages/live/load', ['initialSource' => $page], 'admin');
$req('POST', '/api/pages/live/publish', ['revision' => 0], 'admin');
$req('POST', '/api/pages/draft-only/load', ['initialSource' => $page], 'admin');
// Each way, with what it needs, written out here (not read from the table, so a wrong row shows).
// The bodies are refused by what is behind the gate, so nothing changes: only the gate is seen.
$ways = [
    ['GET', '/', 'open'],
    ['GET', '/editor/', 'open'],
    ['GET', '/editor/login.html', 'open'],
    ['GET', '/source/schema.json', 'open'],
    ['GET', '/source/theme.json', 'edit'],
    ['GET', '/media/0123456789abcdef.png', 'edit'],
    ['GET', '/api/ping', 'open'],
    ['POST', '/api/login', 'open'],
    ['POST', '/api/account/password', 'signed-in'],
    ['GET', '/api/pages', 'edit'],
    ['GET', '/api/deleted-pages', 'edit'],
    ['POST', '/api/media', 'edit'],
    ['POST', '/api/pages/nopage/load', 'edit'],
    ['POST', '/api/pages/nopage/draft', 'edit'],
    ['POST', '/api/pages/draft-only/meta', 'edit'],
    ['POST', '/api/pages/live/meta', 'publish'],
    ['GET', '/api/pages/nopage/versions', 'edit'],
    ['GET', '/api/pages/nopage/versions/1', 'edit'],
    ['POST', '/api/pages/nopage/publish', 'publish'],
    ['POST', '/api/pages/nopage/undo-publish', 'publish'],
    ['POST', '/api/pages/nopage/delete', 'publish'],
    ['POST', '/api/pages/nopage/restore', 'publish'],
    ['GET', '/api/plugins', 'admin'],
    ['POST', '/api/plugins/nothing/enable', 'admin'],
    ['POST', '/api/plugins/nothing/disable', 'admin'],
    ['GET', '/api/setup', 'open'],
    ['POST', '/api/setup/check', 'open'],
    ['POST', '/api/setup', 'open'],
    ['GET', '/api/users', 'admin'],
    ['POST', '/api/users', 'admin'],
    ['POST', '/api/users/nobody/role', 'admin'],
    ['POST', '/api/users/nobody/password', 'admin'],
    ['POST', '/api/users/nobody/disabled', 'admin'],
];
$can = ['admin' => ['edit', 'publish', 'admin'], 'editor' => ['edit', 'publish'], 'writer' => ['edit']];
foreach ($ways as [$method, $path, $need]) {
    $body = $method === 'POST' ? [] : null;
    [$status, , $reply] = $req($method, $path, $body);
    // Ping's own answer before signing in says so (login: true); the gate's does not.
    $gated = $status === 401 && (is_array($reply) ? $reply['reason'] === 'unauthenticated' && !isset($reply['login']) : trim($reply) === 'unauthenticated');
    check($need === 'open' ? !$gated && $status !== 403 : $gated, "{$method} {$path} before signing in: " . ($need === 'open' ? 'answered' : '401') . " ({$status})");
    foreach ($can as $role => $permissions) {
        [$status, , $reply] = $req($method, $path, $body, $role);
        $refused = $status === 403 && is_array($reply) && ($reply['need'] ?? null) === $need;
        $allowed = in_array($need, ['open', 'signed-in'], true) || in_array($need, $permissions, true);
        check($allowed ? $status !== 401 && $status !== 403 : $refused, "{$method} {$path} as {$role}: " . ($allowed ? 'passes the gate' : "403 needing {$need}") . " ({$status} " . json_encode($reply, JSON_UNESCAPED_UNICODE) . ')');
    }
}
check(isset($jar['admin'], $jar['editor'], $jar['writer']), 'no session was ended by going through the table');
// Every way Api answers has its row (read from Api.php, so a new way there shows here until a row is added).
$apiSource = (string) file_get_contents(__DIR__ . '/Api.php');
preg_match_all("#\\\$path === '(/api/[a-z/-]+)'#", $apiSource, $paths);
preg_match_all("#^\s*case '([a-z-]+)':#m", substr($apiSource, (int) strpos($apiSource, 'private function route('), (int) strpos($apiSource, 'private function loadEntry(') - (int) strpos($apiSource, 'private function route(')), $actions);
$apiWays = array_merge(
    array_map(static fn (string $p): array => [$p === '/api/media' ? 'POST' : 'GET', $p], array_unique($paths[1])),
    array_map(static fn (string $a): array => ['POST', "/api/pages/p/{$a}"], $actions[1]),
    [['GET', '/api/pages/p/versions'], ['GET', '/api/pages/p/versions/3']],
);
$missing = array_filter($apiWays, static fn (array $w): bool => Standalone::routeOf($w[0], $w[1]) === null);
check(count($apiWays) >= 13 && $missing === [], 'every way Api answers has a row in the table: missing ' . json_encode(array_values($missing)));
// Ways Api reads with a pattern (such as /api/plugins…): each has a row naming it.
preg_match_all("#preg_match\('\\#\\^(/api/[a-z-]+)#", $apiSource, $patterns);
$rows = implode("\n", array_column(Standalone::ROUTES, 1));
$unlisted = array_filter(array_unique($patterns[1]), static fn (string $p): bool => !str_contains($rows, '#^' . $p . '/') && !str_contains($rows, '#^' . $p . '$'));
check(in_array('/api/plugins', $patterns[1], true) && $unlisted === [], 'every way Api reads by a pattern has a row: missing ' . json_encode(array_values($unlisted)));
foreach (Standalone::ROUTES as $route) {
    check(in_array($route[2], ['open', 'signed-in', 'edit', 'publish', 'admin'], true) && (!isset($route[3]) || $route[3] === 'publish'), 'each row needs one of the five: ' . $route[1]);
}

$outside = [
    ['GET', '/site/'], ['GET', '/site/index.html'], ['GET', '/api/nothing'], ['GET', '/api/login'], ['POST', '/api/ping'],
    ['PUT', '/api/pages/live/draft'], ['DELETE', '/api/pages/live'], ['HEAD', '/editor/'], ['OPTIONS', '/api/login'],
    ['GET', '/media/0123456789abcdef.svg'], ['GET', '/media/0123456789abcdef.pdf'], ['GET', '/editor'], ['GET', '/index.php'],
    ['GET', '/server/Api.php'], ['GET', '/data/wge.sqlite'], ['POST', '/api/pages/live/versions'], ['GET', '/api/pages/live/publish'],
    ['POST', '/api/users/Admin/role'], ['POST', '/api/users/admin/delete'],
];
foreach ($outside as [$method, $path]) {
    [$status] = $req($method, $path, $method === 'POST' ? [] : null, 'admin');
    check($status === 403, "{$method} {$path} is not in the table: 403 even for an admin ({$status})");
}
foreach (['/editor/../server/Api.php', '/api/pages?x=1', '/editor/%2e%2e/server/Api.php', '//api/ping', '/editor/.hidden'] as $path) {
    [$status] = $req('GET', $path, null, 'admin');
    check($status === 404, "{$path}: not a plain path or a hidden file, 404 ({$status})");
}

[$status, $headers, $out] = $req('GET', '/editor/');
check($status === 200 && str_contains($out, '<script type="module" src="editor.mjs">') && $headers['Cache-Control'] === 'no-store, private' && $headers['X-Frame-Options'] === 'SAMEORIGIN' && $headers['X-Content-Type-Options'] === 'nosniff', 'the editor is served before signing in, never kept by a cache, framed only by itself');
[$status, $headers] = $req('GET', '/');
check($status === 302 && $headers['Location'] === '/editor/', '/ goes to the editor');
[$status, , $theme] = $req('GET', '/source/theme.json', null, 'writer');
check($status === 200 && isset($theme['color'], $theme['space']), 'the theme is the default one for the preview, once signed in');
[$status] = $req('GET', '/source/theme.json');
check($status === 401, 'and not before');

// ------------------------------------------------- part 8: editing and publishing by role

[$status] = $req('POST', '/api/pages/news/load', ['initialSource' => $page], 'writer');
check($status === 200, 'a writer opens a new page');
[$status, , $body] = $req('POST', '/api/pages/news/draft', ['source' => str_replace('合成の喫茶', '合成の喫茶 新店', $page), 'baseRevision' => 0], 'writer');
check($status === 200 && $body['revision'] === 1, 'a writer saves a draft');
[$status, , $body] = $req('POST', '/api/pages/news/meta', ['title' => '書き手の題名', 'date' => '2026-11-30'], 'writer');
check($status === 200, 'a writer names a page that is not published');
[$status, , $body] = $req('POST', '/api/pages/news/publish', ['revision' => 1], 'writer');
check($status === 403 && $body['reason'] === 'forbidden' && $body['need'] === 'publish' && $body['message'] !== '' && !is_file($site . '/news/index.html'), 'a writer cannot publish, and nothing is written');
[$status, , $body] = $req('POST', '/api/pages/news/publish', ['revision' => 1], 'editor');
check($status === 200 && str_contains((string) @file_get_contents($site . '/news/index.html'), '合成の喫茶 新店'), 'an editor publishes, and the page is written');
[$status, , $body] = $req('POST', '/api/pages/news/meta', ['title' => '公開後の題名', 'date' => '2026-11-30'], 'writer');
check($status === 403 && $body['need'] === 'publish', 'a writer cannot rename a published page (it would change the site at once)');
[$status] = $req('POST', '/api/pages/news/meta', ['title' => '公開後の題名', 'date' => '2026-11-30'], 'editor');
check($status === 200, 'an editor can');
[$status] = $req('POST', '/api/pages/news/undo-publish', ['versionId' => 2, 'unpublish' => true], 'writer');
check($status === 403 && is_file($site . '/news/index.html'), 'a writer cannot take a page off the site');
[$status, , $body] = $req('POST', '/api/pages/news/undo-publish', ['versionId' => 2, 'unpublish' => true], 'editor');
check($status === 200 && !is_file($site . '/news/index.html'), 'an editor can');
[$status] = $req('POST', '/api/pages/news/delete', [], 'writer');
check($status === 403, 'a writer cannot delete');
[$status] = $req('POST', '/api/pages/news/delete', [], 'editor');
[$restore] = $req('POST', '/api/pages/news/restore', [], 'writer');
[$restored] = $req('POST', '/api/pages/news/restore', [], 'admin');
check($status === 200 && $restore === 403 && $restored === 200, 'an editor deletes, a writer cannot restore, an admin can');
check(count(glob($site . '/sample/*.svg') ?: []) === count(glob($packages . '/editor/sample/*.svg') ?: []) && is_file($site . '/sample/cake.svg'), 'the sample images are copied beside published pages, as Front.php does');

// ------------------------------------------------- part 9: plugins, turned on by admins only (plugins.md §5)

$plData = $site . '-plugins';
mkdir($plData . '/plugins/collection-filter', 0775, true);
foreach (['plugin.json', 'filter.js'] as $f) {
    copy($packages . '/plugins/collection-filter/' . $f, $plData . '/plugins/collection-filter/' . $f);
}
$plDb = PageStore::openDatabase('sqlite::memory:');
$plAccounts = new Accounts($plDb, $now, hashOptions: $cheap);
$plAccounts->addUser('admin', 'admin', $pw['admin']);
$plAccounts->addUser('editor', 'editor', $pw['editor']);
$plugins = Plugins::open($plDb, $plData . '/plugins', null);
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$plApi = new Api($plDb, $plData . '/site', $format, $renderer, $now, hosts: [$host], siteUrl: 'https://fest.example/', site: new Site('合成の祭', $schema), data: $plugins->resolve()['data'], plugins: $plugins);
// The site (fest.example) is on an origin of its own here, so its scripts may be turned on (§8.3).
$plSa = new Standalone($plAccounts, $plApi, $plDb, $packages, $plData . '/site', ['http://127.0.0.1:8770'], null, $now, copySamples: false, viewerScripts: true);
$plJar = [];
$plReq = static function (string $method, string $target, ?array $body, string $as) use ($plSa, &$plJar, $json, $host): array {
    $h = ['host' => $host] + ($method === 'POST' ? $json : []) + (isset($plJar[$as]) ? ['cookie' => 'wge-session=' . $plJar[$as]] : []);
    [$status, $replyHeaders, $out] = $plSa->handle($method, $target, $body === null ? '' : json_encode($body), $h);
    if (preg_match('/^wge-session=([^;]+)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $plJar[$as] = $m[1];
    }
    return [$status, json_decode($out, true)];
};
$plReq('POST', '/api/login', ['name' => 'admin', 'password' => $pw['admin']], 'admin');
$plReq('POST', '/api/login', ['name' => 'editor', 'password' => $pw['editor']], 'editor');
[, $body] = $plReq('GET', '/api/ping', null, 'editor');
check(($body['plugins'] ?? null) === true, 'ping says there are plugins (the editor shows the link to admins only)');
[$status, $body] = $plReq('GET', '/api/plugins', null, 'editor');
check($status === 403 && $body['need'] === 'admin', 'an editor cannot list the plugins');
[$status, $body] = $plReq('GET', '/api/plugins', null, 'admin');
check($status === 200 && array_column($body['plugins'], 'id') === ['collection-filter'] && $body['plugins'][0]['state'] === 'off', 'an admin lists them, off until turned on');
[$status] = $plReq('POST', '/api/plugins/collection-filter/enable', ['permissions' => ['viewer-script']], 'editor');
check($status === 403, 'an editor cannot turn one on');
[$status, $body] = $plReq('POST', '/api/plugins/collection-filter/enable', ['permissions' => ['viewer-script']], 'admin');
check($status === 200 && $body['plugins'][0]['state'] === 'on', 'an admin turns it on, with the rights shown');
[$status] = $plReq('POST', '/api/plugins/collection-filter/disable', [], 'editor');
[$adminStatus, $body] = $plReq('POST', '/api/plugins/collection-filter/disable', [], 'admin');
check($status === 403 && $adminStatus === 200 && $body['plugins'][0]['state'] === 'off', 'and off: an admin only');
// Where the site shares the editor's origin, a plugin with scripts is not turned on (§8.3), even by an admin.
$plSame = new Standalone($plAccounts, $plApi, $plDb, $packages, $plData . '/site', ['http://127.0.0.1:8770'], null, $now, copySamples: false);
[$status, , $out] = $plSame->handle('POST', '/api/plugins/collection-filter/enable', json_encode(['permissions' => ['viewer-script']]), ['host' => $host, 'cookie' => 'wge-session=' . $plJar['admin']] + $json);
$body = json_decode($out, true);
check($status === 409 && $body['reason'] === 'same-origin' && str_contains($body['message'], 'サブドメイン'), 'on a shared origin, a plugin with viewer scripts is refused, with why');
[, $body] = $plReq('GET', '/api/plugins', null, 'admin');
check($body['plugins'][0]['state'] === 'off', 'and it stays off');
[$status] = $plSame->handle('POST', '/api/plugins/collection-filter/disable', '{}', ['host' => $host, 'cookie' => 'wge-session=' . $plJar['admin']] + $json);
check($status === 200, 'turning one off is never refused for that');
$plSame = null;
$plSa = null;
$plApi = null;
$plugins = null;
$plDb = null;
removeTree($plData);

// ------------------------------------------------- part 10: the users, by an admin

[$status, , $body] = $req('GET', '/api/users', null, 'editor');
check($status === 403 && $body['need'] === 'admin', 'only an admin lists the users');
[$status, , $body] = $req('GET', '/api/users', null, 'admin');
check($status === 200 && array_column($body['users'], 'name') === ['admin', 'away', 'editor', 'writer'] && $body['users'][1]['disabled'] === true, 'an admin lists them, the disabled marked');
[$status, , $body] = $req('POST', '/api/users', ['name' => 'Hanako', 'role' => 'writer', 'password' => 'hanako-password'], 'admin');
check($status === 200 && $body['user']['name'] === 'hanako' && $body['user']['role'] === 'writer', 'an admin adds someone (the name in lower case)');
[$status, , $body] = $req('POST', '/api/users', ['name' => 'hanako', 'role' => 'writer', 'password' => 'hanako-password'], 'admin');
check($status === 409 && $body['reason'] === 'exists', 'not twice');
[$status, , $body] = $req('POST', '/api/users', ['name' => 'taro', 'role' => 'writer', 'password' => 'short'], 'admin');
check($status === 422 && $body['reason'] === 'password-short' && $body['message'] !== '', 'a short password is refused, with what to do');
[$status, , $body] = $req('POST', '/api/users', ['name' => 'taro', 'role' => 'boss', 'password' => 'taro-password-1'], 'admin');
check($status === 422 && $body['reason'] === 'invalid-role', 'an unknown role is refused');
$login('hanako', 'hanako-password');
[$status] = $req('POST', '/api/pages/news/publish', ['revision' => 1], 'hanako');
check($status === 403, 'hanako, a writer, cannot publish');
[$status, , $body] = $req('POST', '/api/users/hanako/role', ['role' => 'editor'], 'admin');
check($status === 200 && $body['user']['role'] === 'editor', 'an admin makes her an editor');
[$status] = $req('POST', '/api/pages/news/publish', ['revision' => 1], 'hanako');
check($status === 200, 'and her session may publish at once (the role is read on every request)');
[$status, , $body] = $req('POST', '/api/users/hanako/password', ['password' => 'hanako-new-password'], 'admin');
check($status === 200 && $req('GET', '/api/ping', null, 'hanako')[0] === 401, 'a new password set by an admin ends her sessions');
check($login('hanako', 'hanako-password')[0] === 401 && $login('hanako', 'hanako-new-password')[0] === 200, 'the old password no longer signs in, the new one does');
[$status] = $req('POST', '/api/users/hanako/disabled', ['disabled' => true], 'admin');
check($status === 200 && $req('GET', '/api/ping', null, 'hanako')[0] === 401, 'disabling her ends her session at once');
check($login('hanako', 'hanako-new-password')[2]['reason'] === 'login-failed', 'and she cannot sign in');
$req('POST', '/api/users/hanako/disabled', ['disabled' => false], 'admin');
check($login('hanako', 'hanako-new-password')[0] === 200, 'enabled again, she can');
[$status] = $req('POST', '/api/users/hanako/disabled', ['disabled' => 'yes'], 'admin');
check($status === 400, 'disabled is true or false');
[$status, , $body] = $req('POST', '/api/users/nobody/role', ['role' => 'editor'], 'admin');
check($status === 404 && $body['reason'] === 'no-user', 'someone who is not there');

[$status, , $body] = $req('POST', '/api/users/admin/disabled', ['disabled' => true], 'admin');
check($status === 409 && $body['reason'] === 'self', 'an admin cannot disable themselves');
[$status, , $body] = $req('POST', '/api/users/admin/password', ['password' => 'admin-new-password'], 'admin');
check($status === 409 && $body['reason'] === 'self', 'nor set their own password without the one in use');
[$status, , $body] = $req('POST', '/api/users/admin/role', ['role' => 'editor'], 'admin');
check($status === 409 && $body['reason'] === 'last-admin' && $body['message'] !== '', 'the last admin cannot stop being one');
$req('POST', '/api/users/hanako/role', ['role' => 'admin'], 'admin');
[$status, , $body] = $req('POST', '/api/users/admin/role', ['role' => 'editor'], 'admin');
check($status === 200 && $body['user']['role'] === 'editor', 'with another admin, an admin can step down');
[$status, , $body] = $req('POST', '/api/users/hanako/role', ['role' => 'writer'], 'hanako');
check($status === 409 && $body['reason'] === 'last-admin', 'and then the other is the last');
$req('POST', '/api/users/admin/role', ['role' => 'admin'], 'hanako');
[$status] = $req('POST', '/api/users/hanako/disabled', ['disabled' => true], 'admin');
check($status === 200, 'an admin disables another admin');
$accounts->setDisabled('hanako', false);
$accounts->setDisabled('admin', true);
check($accounts->setRole('hanako', 'writer')['reason'] === 'last-admin' && $accounts->setDisabled('hanako', true)['reason'] === 'last-admin', 'a disabled admin is not counted: the one enabled is the last');
$accounts->setDisabled('admin', false);
$accounts->setRole('hanako', 'writer');
$login('admin', $pw['admin']);

// ------------------------------------------------- part 11: one's own password

$login('writer', $pw['writer']);
$login('writer', $pw['writer'], 'writer-elsewhere');
[$status, , $body] = $req('POST', '/api/account/password', ['current' => 'not-it', 'password' => 'writer-password-2'], 'writer');
check($status === 409 && $body['reason'] === 'wrong-password', 'one\'s own new password needs the one in use');
[$status, , $body] = $req('POST', '/api/account/password', ['current' => $pw['writer'], 'password' => 'short'], 'writer');
check($status === 422 && $body['reason'] === 'password-short', 'and a good new one');
$before = $jar['writer'];
[$status, $headers, $body] = $req('POST', '/api/account/password', ['current' => $pw['writer'], 'password' => 'writer-password-2'], 'writer');
check($status === 200 && isset($headers['Set-Cookie']) && $jar['writer'] !== $before && $req('GET', '/api/ping', null, 'writer')[0] === 200, 'changed, the one asking gets a new session');
check($accounts->session($before) === null && $req('GET', '/api/ping', null, 'writer-elsewhere')[0] === 401, 'and every other session of theirs ends');
check($login('writer', $pw['writer'], 'x')[0] === 401 && $login('writer', 'writer-password-2')[0] === 200, 'the new password signs in, the old does not');
for ($i = 0; $i < 5; $i++) {
    $req('POST', '/api/account/password', ['current' => 'guess-' . $i, 'password' => 'writer-password-3'], 'writer');
}
[$status, , $body] = $req('POST', '/api/account/password', ['current' => 'writer-password-2', 'password' => 'writer-password-3'], 'writer');
check($status === 429 && $body['reason'] === 'throttled', 'guessing it from an open session is limited as signing in is');
$clock += 900_001;
$login('writer', 'writer-password-2');

// ------------------------------------------------- part 12: signing out, and the record of changes

$login('editor', $pw['editor']);
$editorToken = $jar['editor'];
[$status, $headers] = $req('POST', '/api/logout', [], 'editor');
check($status === 200 && str_contains($headers['Set-Cookie'], 'Max-Age=0') && !isset($jar['editor']) && $accounts->session($editorToken) === null, 'signing out ends the session and removes the cookie');
[$status] = $req('POST', '/api/logout', []);
check($status === 200, 'signing out without a session is no error');

$lines = array_map(static fn (string $l): array => json_decode($l, true), file($audit, FILE_IGNORE_NEW_LINES) ?: []);
$byPath = static fn (string $path, ?int $status = null): array => array_values(array_filter($lines, static fn (array $l): bool => $l['path'] === $path && ($status === null || $l['status'] === $status)));
check($lines !== [] && array_keys($lines[0]) === ['at', 'actor', 'path', 'status'], 'one line per change, as Front.php writes: ' . json_encode($lines[0] ?? null));
check(in_array('admin', array_column($byPath('/api/login', 200), 'actor'), true) && array_unique(array_column($byPath('/api/login', 401), 'actor')) === [''], 'signing in is recorded under the name, a failure without the name typed');
check($byPath('/api/login', 429) === [] && $byPath('/api/login', 403) === [], 'refusals before the password is checked are not recorded (no one can fill the record)');
check(array_column($byPath('/api/pages/news/publish', 403), 'actor') !== [] && in_array('writer', array_column($byPath('/api/pages/news/publish', 403), 'actor'), true), 'a writer\'s refused publish is recorded');
check(in_array('editor', array_column($byPath('/api/pages/news/publish', 200), 'actor'), true) && in_array('admin', array_column($byPath('/api/users/hanako/role', 200), 'actor'), true), 'publishing and managing users are recorded under who did it');
check(array_filter($lines, static fn (array $l): bool => $l['path'] === '/api/ping' || $l['path'] === '/api/pages') === [], 'reading is not recorded');
check(count($byPath('/api/pages/nopage/load')) === 3, 'a change refused before signing in is not recorded; one signed in is');

// ------------------------------------------------- part 13: on a rental server (standalone.md §8)

// Where the editor is: an origin, and a folder on it.
check(Standalone::base('/cms/') === '/cms' && Standalone::base('cms') === '/cms' && Standalone::base('/') === '' && Standalone::base('') === '' && Standalone::base('/a/b.c/') === '/a/b.c', 'a folder is read as /name');
check(Standalone::base('/a/../b') === null && Standalone::base('/c m/') === null && Standalone::base('/./') === null && Standalone::base('/%2e/') === null, 'dot segments, spaces and escapes are no folder');
check(Standalone::editorAt('https://Example.com/cms/') === ['https://example.com', '/cms'] && Standalone::editorAt('https://cms.example.com/') === ['https://cms.example.com', ''] && Standalone::editorAt('https://cms.example.com') === ['https://cms.example.com', ''], 'the editor\'s address gives its origin and folder');
check(Standalone::editorAt('http://example.com/cms/') === null && Standalone::editorAt('https://example.com/cms/?a=1') === null && Standalone::editorAt('') === null, 'not over http elsewhere than this machine, nor with a query');
check(Standalone::originOf('https://Example.com:443/blog/') === 'https://example.com' && Standalone::originOf('http://example.com:8080') === 'http://example.com:8080' && Standalone::originOf('example.com') === null, 'the origin of an address');
check(Standalone::siteApart('https://example.com/', ['https://cms.example.com']) && !Standalone::siteApart('https://example.com/', ['https://example.com']) && !Standalone::siteApart('https://EXAMPLE.com:443/x/', ['https://example.com']) && !Standalone::siteApart(null, ['https://cms.example.com']), 'the site is apart only on another origin; with no address, it is not');

// Headers from $_SERVER, for servers without getallheaders() (CGI, FastCGI).
$fromServer = Standalone::headersFrom(['HTTP_HOST' => 'cms.example.com', 'HTTP_X_WGE_REQUEST' => '1', 'HTTP_COOKIE' => 'a=b', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2', 'REQUEST_URI' => '/x', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], null);
check($fromServer === ['host' => 'cms.example.com', 'x-wge-request' => '1', 'cookie' => 'a=b', 'sec-fetch-site' => 'same-origin', 'content-type' => 'application/json', 'content-length' => '2'], 'headers are read from $_SERVER, the body\'s type too: ' . json_encode($fromServer));
check(Standalone::headersFrom(['HTTP_HOST' => 'from-server'], ['Host' => 'cms.example.com', 'X-WGE-Request' => '1']) === ['host' => 'cms.example.com', 'x-wge-request' => '1'] && Standalone::headersFrom([], false) === [], 'getallheaders() comes first where there is one');

// The .htaccess blocks: Apache 2.4's way, ASCII only, no php_value nor php_flag, of Options only -Indexes (requirements §3.3).
foreach (['denyAll' => Htaccess::denyAll(), 'editor' => Htaccess::editor(), 'site' => Htaccess::site()] as $what => $block) {
    preg_match_all('/^\s*Options\s+(.*)$/m', $block, $options);
    check(preg_match('/^[\x0a\x20-\x7e]*$/D', $block) === 1 && !preg_match('/php_(value|flag)|Order |Deny from|Allow from/i', $block) && array_diff($options[1], ['-Indexes']) === [] && str_starts_with($block, Htaccess::BEGIN . "\n") && str_ends_with($block, Htaccess::END . "\n"), "the {$what} block keeps to the rules for .htaccess");
}
check(str_contains(Htaccess::denyAll(), "Require all denied\n") && str_contains(Htaccess::site(), '(?i)\.(php[0-9]*|phtml') && str_contains(Htaccess::editor(), "RewriteRule ^ index.php [L]") && str_contains(Htaccess::editor(), "<Files \"index.php\">\nRequire all granted"), 'what each block says');
check(Htaccess::withBlock('', "B\n") === "B\n", 'a new file is the block');
$theirs = "# the server's own line\nAddHandler x-php .php\n";
$once = Htaccess::withBlock($theirs, Htaccess::site());
check($once === $theirs . "\n" . Htaccess::site(), 'the block goes after the lines there, which stay');
$changed = str_replace(Htaccess::site(), Htaccess::BEGIN . "\nold\n" . Htaccess::END . "\n# after\n", $once);
check(Htaccess::withBlock($changed, Htaccess::site()) === $theirs . "\n" . Htaccess::site() . "# after\n" && Htaccess::withBlock($once, Htaccess::site()) === $once, 'the block is written in its own place only; the same block changes nothing');
$htDir = $site . '-htaccess';
mkdir($htDir);
check(Htaccess::write($htDir, Htaccess::site()) === 'written' && Htaccess::write($htDir, Htaccess::site()) === 'kept' && file_get_contents($htDir . '/.htaccess') === Htaccess::site() && Htaccess::write($htDir . '/none', Htaccess::site()) === 'failed', 'written, kept when the same, failed where there is no folder');
check(count(scandir($htDir)) === 3, 'nothing is left beside it');
removeTree($htDir);
// The site's block over a site's own scripts: "auto" does not stop them without a word.
mkdir($htDir . '/form', 0775, true);
mkdir($htDir . '/cms/wge-x', 0775, true);
file_put_contents($htDir . '/cms/index.php', "<?php\n");
file_put_contents($htDir . '/cms/wge-x/Api.php', "<?php\n");
file_put_contents($htDir . '/index.html', "<p>\n");
check(Htaccess::ensureSite($htDir, 'auto', [$htDir . '/cms']) === ['state' => 'written'], 'auto: no script outside the editor\'s folders, so the block is written');
unlink($htDir . '/.htaccess');
file_put_contents($htDir . '/form/send.PHP', "<?php\n");
check(Htaccess::ensureSite($htDir, 'auto', [$htDir . '/cms']) === ['state' => 'skipped', 'scripts' => ['form/send.PHP']] && !is_file($htDir . '/.htaccess'), 'auto: a script of the site\'s own (any case) is not stopped; it is named instead');
check(Htaccess::ensureSite($htDir, 'auto', [])['scripts'] === ['cms/index.php', 'cms/wge-x/Api.php', 'form/send.PHP'], 'the editor\'s folders are looked into unless they are said to be skipped');
check(Htaccess::ensureSite($htDir, false, []) === ['state' => 'off'] && !is_file($htDir . '/.htaccess'), 'false: never written');
check(Htaccess::ensureSite($htDir, true, []) === ['state' => 'written'] && file_get_contents($htDir . '/.htaccess') === Htaccess::site(), 'true: written over the site\'s scripts too');
check(Htaccess::ensureSite($htDir, 'auto', []) === ['state' => 'kept'], 'a block there already is kept, scripts or not');
file_put_contents($htDir . '/cms/.htaccess', Htaccess::editor());
check(Htaccess::ensureSite($htDir . '/cms', true, [$htDir . '/cms']) === ['state' => 'failed'] && file_get_contents($htDir . '/cms/.htaccess') === Htaccess::editor(), 'never in the editor\'s own folder, whose block would be replaced');
removeTree($htDir);

// In a folder, over https: the cookie keeps to the folder, and __Secure- (no __Host-, which needs the path "/").
$fDb = PageStore::openDatabase('sqlite::memory:');
$fAccounts = new Accounts($fDb, $now, hashOptions: $cheap);
$fSite = $site . '-folder';
mkdir($fSite);
$fApi = new Api($fDb, $fSite, $format, $renderer, $now, hosts: ['example.com']);
$fPass = $site . '-first-admin.txt';
$fSa = new Standalone($fAccounts, $fApi, $fDb, $packages, $fSite, ['https://example.com'], null, $now, base: '/cms', passphraseFile: $fPass, probes: ['/cms/wge-x/data/probe.txt']);
$fReq = static function (string $method, string $target, ?array $body = null, ?string $cookie = null) use ($fSa, $json): array {
    $h = ['host' => 'example.com'] + ($method === 'POST' ? $json + ['origin' => 'https://example.com'] : []) + ($cookie === null ? [] : ['cookie' => $cookie]);
    [$status, $headers, $out] = $fSa->handle($method, $target, $body === null ? '' : json_encode($body), $h);
    return [$status, $headers, str_starts_with($headers['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
[$status, $headers] = $fReq('GET', '/cms');
[$status2, $headers2] = $fReq('GET', '/cms/');
check($status === 302 && $headers['Location'] === '/cms/editor/' && $status2 === 302 && $headers2['Location'] === '/cms/editor/', '/cms and /cms/ go to the editor in the folder');
check($fReq('GET', '/editor/')[0] === 404 && $fReq('GET', '/cmsx/editor/')[0] === 404 && $fReq('GET', '/index.html')[0] === 404, 'nothing outside the folder is the editor\'s');
[$status, , $out] = $fReq('GET', '/cms/editor/login.html');
check($status === 200 && str_contains($out, 'login.mjs'), 'the editor\'s files are under the folder');
[$status, , $body] = $fReq('GET', '/cms/api/ping');
check($status === 401 && $body['login'] === true, 'and the API');

// The first admin from the screen, with the operator's passphrase.
[$status, , $body] = $fReq('GET', '/cms/api/setup');
check($status === 200 && $body['open'] === false && $body['reason'] === 'no-passphrase', 'without the passphrase file, no first admin from the screen');
[$status, , $body] = $fReq('POST', '/cms/api/setup', ['passphrase' => '', 'name' => 'chief', 'password' => 'chief-password-1']);
check($status === 409 && $body['reason'] === 'no-passphrase' && !$fAccounts->hasUsers(), 'nor with an empty one');
file_put_contents($fPass, "short-phrase\n");
[, , $body] = $fReq('GET', '/cms/api/setup');
check($body['open'] === false && $body['reason'] === 'passphrase-short', 'a passphrase under ' . Standalone::MIN_PASSPHRASE . ' characters is not taken');
// As Notepad writes it: a BOM, and CRLF.
$phrase = 'まつりの合言葉-' . bin2hex(random_bytes(8));
file_put_contents($fPass, "\xEF\xBB\xBF" . $phrase . "\r\n");
[, , $body] = $fReq('GET', '/cms/api/setup');
check($body === ['wge' => 1, 'ok' => true, 'open' => true], 'with a passphrase file, one can be made (and nothing else is said)');
[$status, , $body] = $fReq('POST', '/cms/api/setup/check', ['passphrase' => 'not-it']);
check($status === 401 && $body['reason'] === 'wrong-passphrase' && !isset($body['probes']), 'a wrong passphrase is refused, and the addresses are not shown');
[$status, , $body] = $fReq('POST', '/cms/api/setup/check', ['passphrase' => $phrase]);
check($status === 200 && $body['probes'] === ['/cms/wge-x/data/probe.txt'], 'the right one (without the BOM and the line end) shows the addresses to try from the browser');
[$status, , $body] = $fReq('POST', '/cms/api/setup', ['passphrase' => $phrase, 'name' => 'chief', 'password' => 'short']);
check($status === 422 && $body['reason'] === 'password-short' && !$fAccounts->hasUsers() && is_file($fPass), 'a short password makes no one, and the passphrase stays');
[$status, $headers, $body] = $fReq('POST', '/cms/api/setup', ['passphrase' => $phrase, 'name' => 'Chief', 'password' => 'chief-password-1']);
check($status === 200 && $body['account'] === ['name' => 'chief', 'role' => 'admin', 'can' => ['edit', 'publish', 'admin']] && $body['passphraseRemoved'] === true && !is_file($fPass), 'the first admin is made, and the passphrase file goes');
check(preg_match('/^__Secure-wge-session=[A-Za-z0-9_-]{43}; Path=\/cms\/; HttpOnly; SameSite=Strict; Secure$/D', $headers['Set-Cookie'] ?? '') === 1, 'signed in at once, the cookie kept to the folder: ' . ($headers['Set-Cookie'] ?? ''));
check($body['siteHtaccess'] === 'written' && file_get_contents($fSite . '/.htaccess') === Htaccess::site(), 'the published site\'s folder gets its .htaccess block');
$chief = explode(';', substr($headers['Set-Cookie'], strlen('__Secure-wge-session=')))[0];
[$status, , $body] = $fReq('GET', '/cms/api/ping', null, '__Secure-wge-session=' . $chief);
check($status === 200 && $body['account']['name'] === 'chief', 'and the session works under the folder');
// However the first admin came (--add-admin too), publishing puts the site's block back in place.
unlink($fSite . '/.htaccess');
$fReq('POST', '/cms/api/pages/top/load', ['initialSource' => $page], '__Secure-wge-session=' . $chief);
[$status] = $fReq('POST', '/cms/api/pages/top/publish', ['revision' => 0], '__Secure-wge-session=' . $chief);
check($status === 200 && is_file($fSite . '/index.html') && file_get_contents($fSite . '/.htaccess') === Htaccess::site(), 'publishing writes the site\'s block where it is missing');
file_put_contents($fPass, $phrase);
[, , $body] = $fReq('GET', '/cms/api/setup');
[$status, , $again] = $fReq('POST', '/cms/api/setup', ['passphrase' => $phrase, 'name' => 'second', 'password' => 'second-password-1']);
check($body['open'] === false && $body['reason'] === 'done' && $status === 409 && $again['reason'] === 'done' && count($fAccounts->users()) === 1, 'once there is someone, the passphrase makes no one again, even if its file comes back');
check($fAccounts->addFirstAdmin('third', 'third-password-1')['reason'] === 'done', 'nor does anything else make a "first" admin');
unlink($fPass);
$fDb2 = PageStore::openDatabase('sqlite::memory:');
$fSa2 = new Standalone(new Accounts($fDb2, $now, hashOptions: $cheap), new Api($fDb2, $fSite, $format, $renderer, $now, hosts: ['example.com']), $fDb2, $packages, $fSite, ['https://example.com'], null, $now, passphraseFile: $fPass);
file_put_contents($fPass, $phrase);
for ($i = 0; $i < 5; $i++) {
    $fSa2->handle('POST', '/api/setup/check', json_encode(['passphrase' => 'guess-' . $i]), ['host' => 'example.com'] + $json);
}
[$status, $headers, $out] = $fSa2->handle('POST', '/api/setup/check', json_encode(['passphrase' => $phrase]), ['host' => 'example.com'] + $json);
check($status === 429 && json_decode($out, true)['reason'] === 'throttled', 'guessing the passphrase is limited as signing in is');
[, $headers] = $fSa2->handle('GET', '/', '', ['host' => 'example.com']);
check($headers['Location'] === '/editor/', 'at the root, / goes to /editor/');
$fSa2 = null;
$fDb2 = null;
$fSa = null;
$fApi = null;
$fDb = null;
@unlink($fPass);
removeTree($fSite);

// ------------------------------------------------- part 14: the entry (standalone-entry.php)

$data = $site . '-data';
$run = static function (array $args, string $stdin, array $env = []) use ($data): array {
    // The environment as it is (CI's PHP may need its own), with this data folder and no origin.
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $data] + $env + $inherited);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out] = $run(['--add-admin', 'Chief'], "chief-password-1\n");
$made = new Accounts(PageStore::openDatabase('sqlite:' . $data . '/wge.sqlite'));
check($code === 0 && str_contains($out, 'chief') && $made->users()[0]['role'] === 'admin' && $made->signIn('chief', 'chief-password-1')['ok'], '--add-admin makes an admin, the password from standard input');
[$code, , $err] = $run(['--add-admin', 'chief'], "chief-password-1\n");
check($code === 1 && str_contains($err, 'already'), 'not twice');
[$code, , $err] = $run(['--add-admin', 'deputy'], "short\n");
check($code === 1 && str_contains($err, '12') && count($made->users()) === 1, 'a short password makes no one');
[$code] = $run(['--add-admin', 'deputy', 'deputy-password'], '');
check($code === 1 && count($made->users()) === 1, 'a password is never taken as an argument');
[$code] = $run(['--add-admin', 'bad name'], "chief-password-1\n");
check($code === 1, 'a name that cannot be used is refused');
[$code, , $err] = $run([], '');
check($code === 1 && str_contains($err, 'php -S'), 'without a task, it says how to run it');
[$code, $out] = $run(['--rebuild'], '');
check($code === 0 && str_contains($out, 'wrote 0'), '--rebuild writes the published pages again');
$made = null;

$db = null;
$sa = null;
$api = null;
removeTree($site);
removeTree($data);
@unlink($audit);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (standalone): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
