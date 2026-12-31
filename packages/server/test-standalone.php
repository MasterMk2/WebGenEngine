<?php
// Tests for running on its own: accounts, sessions, the limit on sign-ins, and the table of ways in
// (Accounts.php, Standalone.php, standalone-entry.php; docs/design/standalone.md).
// Usage: php packages/server/test-standalone.php (WGE_TEST_MYSQL: its data in MySQL, the entry's too; test-db-open.php)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Taxonomy.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
// A plugin's screen in the admin (part 40, plugin-admin-ui.md).
require __DIR__ . '/PluginUi.php';
// The site's settings, theme and data types from the screen (part 16, site-settings.md).
require __DIR__ . '/Forms.php';
// SiteAdmin::open makes the e-mail notices of the forms (mail.md).
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/FormRules.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/SiteAdmin.php';
// SiteAdmin::open gives Api the uploaded files' list (media.md).
require __DIR__ . '/Media.php';
// A plugin as a zip (part 18, nocode-plugins.md §4.3, §4.4).
require __DIR__ . '/Zip.php';
require __DIR__ . '/SiteSource.php';
require __DIR__ . '/PluginFiles.php';
require __DIR__ . '/PluginAdopt.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\SiteAdmin;
use WebGenEngine\Server\Htaccess;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Limits;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\Words;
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
$db = TestDb::open('sqlite::memory:');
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
// The second step optional here (the default of this class), and not set up: advised (standalone.md §10.3).
check(($body['account']['secondFactor'] ?? null) === 'suggested' && array_keys($body['account']) === ['name', 'role', 'can', 'secondFactor'], 'where the second step is optional and not set up, ping\'s account says it is advised');
[$status, , $body] = $req('GET', '/api/pages', null, 'admin');
check($status === 200 && $body['ok'] === true, 'signed in, the save API answers');
// No contact forms (none made here): their rules and notices are not there, 404 as before. Without the
// site's address (siteUrl) the forms are off, and the answer says why, for a screen to say it
// (classic-theme-import.md §3.12, 5: 「WordPress からインポート」 said only that the rules could not be read).
[$status, , $body] = $req('GET', '/api/rules', null, 'admin');
check($status === 404 && ($body['reason'] ?? null) === 'not-found', 'no forms here: the rules not found, as before');
$saNoUrl = new Standalone($accounts, $api, $db, $packages, $site, ['http://127.0.0.1:8770'], null, $now, formsOff: 'no-site-url');
foreach (['/api/rules', '/api/inquiries/notify'] as $path) {
    [$status, , $out] = $saNoUrl->handle('GET', $path, '', ['host' => $host, 'cookie' => 'wge-session=' . $jar['admin']]);
    $body = json_decode($out, true);
    check($status === 404 && ($body['reason'] ?? null) === 'no-site-url' && str_contains($body['message'] ?? '', '公開サイトのアドレスが設定されていない') && str_contains($body['message'] ?? '', '（設定名: settings.php の siteUrl）'), "without the site's address, {$path}: 404 and why: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}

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

// ------------------------------------------------- part 4b: by where the attempt comes from too (C22, §4.4.1)
// Each source (REMOTE_ADDR; IPv6 by its /64) has its own count: an attacker from one uses up only
// its own, and the whole's limit refuses only sources that have failed, so no one can shut everyone
// out. The limits as small as part 4's here: 5 a name, 10 a source, 30 for all.
// (Before C22, Accounts was told nothing of the source: the same checks then run without it.)
$told = true;
$from = static function (string $source, int $sourceLimit = 10, int $allLimit = 30, int $nameLimit = 5) use ($db, $now, $cheap, &$told): Accounts {
    try {
        return new Accounts(...['db' => $db, 'now' => $now, 'nameLimit' => $nameLimit, 'sourceLimit' => $sourceLimit, 'allLimit' => $allLimit, 'windowMs' => 900_000, 'hashOptions' => $cheap, 'source' => $source]);
    } catch (\Error) {
        $told = false;
        return new Accounts($db, $now, nameLimit: $nameLimit, allLimit: $allLimit, windowMs: 900_000, hashOptions: $cheap);
    }
};
$attacker = $from('203.0.113.9');
$owner = $from('198.51.100.7');
check($told, 'Accounts is told where the request comes from');
{
    for ($i = 0; $i < 40; $i++) {
        $attacker->signIn('spray-' . $i, 'guess');
    }
    check(($attacker->signIn('admin', $pw['admin'])['reason'] ?? null) === 'throttled', 'one source that failed 10 times is refused, even with the right password');
    check(($owner->signIn('writer', $pw['writer'])['ok'] ?? false) === true, 'one attacker never shuts out the others: the right person from another source signs in');
    $clock += 900_001;
    // Many sources together reach the whole's limit: those that failed are refused, a source that
    // has not failed still signs in.
    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3'] as $k => $one) {
        $many = $from($one);
        for ($i = 0; $i < 10; $i++) {
            $many->signIn("spray-{$k}-{$i}", 'guess');
        }
    }
    $typo = $from('192.0.2.50');
    $typo->signIn('editor', 'typo');
    check(($typo->signIn('editor', $pw['editor'])['reason'] ?? null) === 'throttled' && ($from('203.0.113.1')->signIn('admin', $pw['admin'])['reason'] ?? null) === 'throttled', 'the whole\'s limit reached: the sources that failed are refused');
    check(($from('192.0.2.77')->signIn('admin', $pw['admin'])['ok'] ?? false) === true, 'the whole\'s limit reached: a source with no failure still signs in');
    $clock += 900_001;
    // IPv6 by its /64: another address of the same /64 is the same source.
    $v6 = $from('2001:db8:1:2::/64');
    for ($i = 0; $i < 10; $i++) {
        $v6->signIn('v6-' . $i, 'guess');
    }
    $v6of = static fn (string $address): string => method_exists(Accounts::class, 'sourceOf') ? Accounts::sourceOf(['REMOTE_ADDR' => $address], []) : $address;
    check(($from($v6of('2001:db8:1:2:ffff::9'))->signIn('admin', $pw['admin'])['reason'] ?? null) === 'throttled' && ($from($v6of('2001:db8:1:3::9'))->signIn('admin', $pw['admin'])['ok'] ?? false) === true, 'IPv6: the same /64 is one source, the next /64 another');
    $clock += 900_001;
    // The defaults: a source has 100 tries in the window, as all names together had before, so that
    // where everyone comes through one proxy no one is refused sooner than before.
    try {
        $proxied = new Accounts(...['db' => $db, 'now' => $now, 'hashOptions' => $cheap, 'source' => '198.51.100.250']);
    } catch (\Error) {
        $proxied = new Accounts($db, $now, hashOptions: $cheap);
    }
    for ($i = 0; $i < 99; $i++) {
        $proxied->signIn('one-ip-' . $i, 'guess');
    }
    check(($proxied->signIn('writer', $pw['writer'])['ok'] ?? false) === true, 'by default, a source that failed 99 times still signs in (no sooner than the old whole\'s 100)');
    for ($i = 0; $i < 100; $i++) {
        $proxied->signIn('one-ip-more-' . $i, 'guess');
    }
    check(($proxied->signIn('writer', $pw['writer'])['reason'] ?? null) === 'throttled', 'and is refused after 100');
    // Passkeys, codes and the setup's passphrase are counted the same way (one beginAttempt): an
    // attempt from a refused source is refused.
    check($proxied->attempt('anything') === null, 'every other try (passkeys, codes, the passphrase) is counted by the source too');
    $clock += 900_001;
}
// Which address is the source (sourceOf): REMOTE_ADDR; X-Forwarded-For only from a front the operator
// named (trustedProxies), read from the right, the first address not named; IPv4 as it is, IPv6 by /64.
$sourceOf = static fn (array $server, array $trusted = []): ?string => method_exists(Accounts::class, 'sourceOf') ? Accounts::sourceOf($server, $trusted) : null;
check($sourceOf(['REMOTE_ADDR' => '192.0.2.1']) === '192.0.2.1' && $sourceOf(['REMOTE_ADDR' => '::ffff:192.0.2.1']) === '192.0.2.1', 'IPv4 is the address itself, written in IPv6 or not');
check($sourceOf(['REMOTE_ADDR' => '2001:db8:1:2::5']) === '2001:db8:1:2::/64' && $sourceOf(['REMOTE_ADDR' => '2001:DB8:1:2:abcd::1']) === '2001:db8:1:2::/64', 'IPv6 is its /64');
check($sourceOf(['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5']) === '192.0.2.1', 'X-Forwarded-For from a front no one named is not read (anyone can write it)');
$trusted = method_exists(Accounts::class, 'proxies') ? Accounts::proxies('198.51.100.0/24, 192.0.2.10') : null;
check(is_array($trusted) && $sourceOf(['REMOTE_ADDR' => '198.51.100.20', 'HTTP_X_FORWARDED_FOR' => '203.0.113.99, 203.0.113.5, 192.0.2.10'], $trusted) === '203.0.113.5', 'from a named front: the right-most address that is not one of the named fronts');
check($sourceOf(['REMOTE_ADDR' => '198.51.100.20', 'HTTP_X_FORWARDED_FOR' => 'not-an-address'], $trusted ?? []) === '198.51.100.20' && $sourceOf(['REMOTE_ADDR' => '198.51.100.20'], $trusted ?? []) === '198.51.100.20', 'a front named but nothing readable from it: REMOTE_ADDR');
check($sourceOf([]) === '' && $sourceOf(['REMOTE_ADDR' => 'nonsense']) === '', 'no address, or not one: the one unknown source');
check(method_exists(Accounts::class, 'proxies') && Accounts::proxies('') === [] && Accounts::proxies(['2001:db8::/32']) !== null && Accounts::proxies('198.51.100.0/33') === null && Accounts::proxies('example.com') === null, 'trustedProxies: addresses and CIDRs, the wrong ones refused');
// A row written without its source (an older version put back, updates.md) is taken, its source ''.
// (On MySQL too: an index on the column would make it VARCHAR without its default.)
$db->exec("INSERT INTO login_attempts (name, at) VALUES ('older-version', 1)");
check($db->query("SELECT source FROM login_attempts WHERE name = 'older-version'")->fetchColumn() === '', 'a row written without a source is taken, its source empty');
$db->exec("DELETE FROM login_attempts WHERE name = 'older-version'");
// A table made before: the column is added when it is opened.
$oldDb = TestDb::open('sqlite::memory:');
$oldDb->exec('CREATE TABLE login_attempts ( id INTEGER PRIMARY KEY, name TEXT NOT NULL, at INTEGER NOT NULL )');
new Accounts($oldDb, $now, hashOptions: $cheap);
check(in_array('source', array_column($oldDb->query('PRAGMA table_info(login_attempts)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true), 'a login_attempts made before gets its source column');
$oldDb = null;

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

// The time of use does not wait long for another's write (standalone.md §4.2.1, #383): two connections to
// one database file, the other holding the write lock as a long write would.
$lkFile = sys_get_temp_dir() . '/wge-test-lock-' . bin2hex(random_bytes(4)) . '.sqlite';
$lkClock = 1_000_000_000_000;
$lkNow = static function () use (&$lkClock): int {
    return $lkClock;
};
$lkDb = TestDb::open('sqlite:' . $lkFile);
$lkDb->exec('PRAGMA busy_timeout = ' . \WebGenEngine\Server\Db::BUSY_MS);
$lkOther = TestDb::open('sqlite:' . $lkFile);
$lkOther->exec('PRAGMA busy_timeout = ' . \WebGenEngine\Server\Db::BUSY_MS);
$lkAccounts = new Accounts($lkDb, $lkNow, hashOptions: $cheap);
check($lkAccounts->addUser('locker', 'editor', $pw['editor'])['ok'], 'lock: a user');
$lkToken = $lkAccounts->signIn('locker', $pw['editor'])['token'] ?? '';
$lkSeen = static fn (): int => (int) $lkOther->query("SELECT seen_at FROM sessions WHERE user = 'locker'")->fetchColumn();
$lkWait = static fn (): int => (int) $lkDb->query('PRAGMA busy_timeout')->fetchColumn();
$lkFirst = $lkSeen();
$lkClock += 60_000;
$lkOther->exec('BEGIN IMMEDIATE');
$lkStart = hrtime(true);
$lkAccount = $lkAccounts->session($lkToken);
$lkTook = (hrtime(true) - $lkStart) / 1e6;
// MySQL waits a second at least (innodb_lock_wait_timeout): still well short of the 5 s set.
check($lkAccount !== null && $lkAccount['name'] === 'locker' && $lkTook < (TestDb::onMysql() ? 2500 : 500), "lock: with another's write lock held, the session is answered soon ({$lkTook} ms), not after 5 s nor as an error");
check($lkSeen() === $lkFirst, 'lock: its time of use is left as it was');
check($lkWait() === \WebGenEngine\Server\Db::BUSY_MS, 'lock: the wait is put back as it was (' . $lkWait() . ' ms)');
$lkOther->exec('COMMIT');
$lkAccounts->session($lkToken);
check($lkSeen() === $lkClock, 'lock: with no lock held, the next request writes it');
$lkClock += 30_000;
$lkAccounts->session($lkToken);
check($lkSeen() === $lkClock - 30_000 && $lkWait() === \WebGenEngine\Server\Db::BUSY_MS, 'lock: and then at most once a minute, as before');
// Inside the caller's write transaction (Notices::knowIfStill) it is written: the caller holds the
// lock. (PHP 8.3's PDO does not see SQLite's BEGIN IMMEDIATE as a transaction; MysqlDb's does.)
$lkClock += 60_000;
$lkDb->exec('BEGIN IMMEDIATE');
$lkAccounts->session($lkToken);
$lkDb->exec('COMMIT');
check($lkSeen() === $lkClock && $lkWait() === \WebGenEngine\Server\Db::BUSY_MS, 'lock: inside a transaction, written');
// Over by time with the lock held: refused at once, the row taken by a later request.
$lkClock += 2 * 3_600_000;
$lkOther->exec('BEGIN IMMEDIATE');
$lkStart = hrtime(true);
$lkAccount = $lkAccounts->session($lkToken);
$lkTook = (hrtime(true) - $lkStart) / 1e6;
$lkRows = (int) $lkOther->query("SELECT COUNT(*) FROM sessions WHERE user = 'locker'")->fetchColumn();
$lkOther->exec('COMMIT');
check($lkAccount === null && $lkRows === 1 && $lkTook < (TestDb::onMysql() ? 2500 : 500), "lock: a session over 2 hours is refused at once with the lock held ({$lkTook} ms), its row left");
check($lkAccounts->session($lkToken) === null && (int) $lkDb->query("SELECT COUNT(*) FROM sessions WHERE user = 'locker'")->fetchColumn() === 0, 'lock: refused again, and removed once the lock is free');
// Any other error is thrown, the wait put back all the same (SQLite: a read-only connection).
if (!TestDb::onMysql()) {
    $lkToken = $lkAccounts->signIn('locker', $pw['editor'])['token'] ?? '';
    $lkClock += 60_000;
    $lkDb->exec('PRAGMA query_only = ON');
    $lkError = null;
    try {
        $lkAccounts->session($lkToken);
    } catch (\PDOException $e) {
        $lkError = $e;
    }
    $lkDb->exec('PRAGMA query_only = OFF');
    check($lkError !== null && ($lkError->errorInfo[1] & 0xFF) === 8 && $lkWait() === \WebGenEngine\Server\Db::BUSY_MS, 'lock: an error other than the lock\'s is thrown (' . ($lkError?->getMessage() ?? 'none') . '), the wait put back');
}
// Another request's read is waited for a little (Accounts::TOUCH_WAIT_MS): SQLite's DELETE journal
// makes a write's commit wait for every read going on, which ends in milliseconds, where a write
// may hold the lock for seconds. A read that does not end within it is given up on, as a write.
if (TestDb::sqliteOnly('the touch waits a little for a read (SQLite\'s DELETE journal)')) {
    $lkOther->exec("DELETE FROM sessions WHERE user = 'locker'"); // one session, as $lkSeen reads
    $lkToken = $lkAccounts->signIn('locker', $pw['editor'])['token'] ?? '';
    $lkFirst = $lkSeen();
    $lkClock += 60_000;
    $lkOther->exec('BEGIN');
    $lkOther->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $lkStart = hrtime(true);
    $lkAccount = $lkAccounts->session($lkToken);
    $lkTook = (hrtime(true) - $lkStart) / 1e6;
    $lkLeft = $lkSeen();
    $lkOther->exec('COMMIT');
    check($lkAccount !== null && $lkLeft === $lkFirst && Accounts::TOUCH_WAIT_MS > 0 && $lkTook >= Accounts::TOUCH_WAIT_MS / 2 && $lkTook < 500 && $lkWait() === \WebGenEngine\Server\Db::BUSY_MS, "lock: with another's read going on, the time of use waits a little ({$lkTook} ms), then is left, the wait put back");
    $lkAccounts->session($lkToken);
    check($lkSeen() === $lkClock, 'lock: and is written once the read is over');
    // A read of another process's that ends while it waits (20 ms, well within it): written by this request.
    $lkClock += 60_000;
    $lkChild = proc_open([PHP_BINARY, '-r', '$p = new PDO($argv[1]); $p->exec("BEGIN"); $p->query("SELECT COUNT(*) FROM users")->fetchColumn(); echo "ready\n"; usleep((int) $argv[2] * 1000); $p->exec("COMMIT");', '--', 'sqlite:' . $lkFile, '20'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lkPipes);
    $lkReady = trim((string) fgets($lkPipes[1]));
    $lkAccounts->session($lkToken);
    $lkWritten = $lkSeen() === $lkClock;
    $lkChildErr = stream_get_contents($lkPipes[2]);
    fclose($lkPipes[1]);
    fclose($lkPipes[2]);
    proc_close($lkChild);
    check($lkReady === 'ready' && $lkWritten && $lkChildErr === '', "lock: a read that ends within the wait is waited for, the time of use written ({$lkReady}{$lkChildErr})");
}
// Inside the caller's transaction the lock's error is the caller's to see, not let by: MySQL's
// deadlock (1213) takes back the whole transaction, which its caller must not go on without
// knowing (Accounts::writeUnlessBusy). SQLite: a transaction PDO knows of, the other holding the
// write lock. MySQL: the layer's BEGIN takes the lock row, so the other holds the row of sessions
// itself, from outside the layer, and the statement waits out innodb_lock_wait_timeout (1205).
$lkToken = $lkAccounts->signIn('locker', $pw['editor'])['token'] ?? '';
$lkClock += 60_000;
$lkError = null;
if (!TestDb::onMysql()) {
    $lkDb->exec('PRAGMA busy_timeout = 200');
    $lkOther->exec('BEGIN IMMEDIATE');
    $lkDb->beginTransaction();
    try {
        $lkAccounts->session($lkToken);
    } catch (\PDOException $e) {
        $lkError = $e;
    }
    $lkDb->rollBack();
    $lkOther->exec('COMMIT');
    $lkExpected = [5];
} else {
    $lkSettings = json_decode((string) getenv('WGE_TEST_MYSQL'), true, 4, JSON_THROW_ON_ERROR);
    $lkRaw = new PDO('mysql:host=' . $lkSettings['host'] . ';port=' . (int) ($lkSettings['port'] ?? 3306) . ';dbname=' . $lkSettings['name'] . ';charset=utf8mb4', (string) $lkSettings['user'], (string) $lkSettings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lkRaw->beginTransaction();
    $lkRaw->query('SELECT `token_hash` FROM `' . $lkDb->prefix() . 'sessions` FOR UPDATE')->fetchAll();
    $lkDb->exec('PRAGMA busy_timeout = 1000');
    $lkDb->exec('BEGIN IMMEDIATE');
    try {
        $lkAccounts->session($lkToken);
    } catch (\PDOException $e) {
        $lkError = $e;
    }
    $lkDb->exec('ROLLBACK');
    $lkRaw->rollBack();
    $lkRaw = null;
    $lkExpected = [1205, 1213];
}
$lkDb->exec('PRAGMA busy_timeout = ' . \WebGenEngine\Server\Db::BUSY_MS);
check($lkError !== null && in_array(TestDb::onMysql() ? $lkError->errorInfo[1] : $lkError->errorInfo[1] & 0xFF, $lkExpected, true), 'lock: inside the caller\'s transaction, the lock\'s error reaches the caller (' . ($lkError?->getMessage() ?? 'none') . ')');
// Only the lock's errors are let by: SQLite's BUSY and LOCKED with their extended codes, MySQL's
// lock wait timeout and deadlock.
$lkLocked = static function (int $code, string $driver): bool {
    $e = new \PDOException('a test');
    $e->errorInfo = ['HY000', $code, 'a test'];
    return (new \ReflectionMethod(Accounts::class, 'lockedOut'))->invoke(null, $e, $driver);
};
check($lkLocked(5, 'sqlite') && $lkLocked(6, 'sqlite') && $lkLocked(261, 'sqlite') && $lkLocked(262, 'sqlite') && $lkLocked(1205, 'mysql') && $lkLocked(1213, 'mysql'), 'lock: SQLite\'s BUSY (5, 261) and LOCKED (6, 262), MySQL\'s 1205 and 1213 are the lock\'s');
check(!$lkLocked(8, 'sqlite') && !$lkLocked(19, 'sqlite') && !$lkLocked(1062, 'mysql') && !$lkLocked(5, 'mysql') && !$lkLocked(1205, 'sqlite'), 'lock: other errors are not (SQLite 8, 19; MySQL 1062, 5; 1205 on SQLite)');
$lkDb = $lkOther = $lkAccounts = null;
foreach ([$lkFile, $lkFile . '-journal'] as $f) {
    is_file($f) && unlink($f);
}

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
    // The uploaded files' list, and taking one nothing uses away (media.md §2.7).
    ['GET', '/api/media', 'edit'],
    ['POST', '/api/media/0123456789abcdef.png/delete', 'publish'],
    ['POST', '/api/pages/nopage/load', 'edit'],
    ['POST', '/api/pages/nopage/draft', 'edit'],
    ['POST', '/api/pages/draft-only/meta', 'edit'],
    ['POST', '/api/pages/live/meta', 'publish'],
    ['GET', '/api/pages/nopage/versions', 'edit'],
    ['GET', '/api/pages/nopage/versions/1', 'edit'],
    // Who else has a page open (editor-ux.md §6.1): all who may open pages.
    ['POST', '/api/pages/nopage/presence', 'edit'],
    ['GET', '/api/presence', 'edit'],
    // A part's: the pages its publishing would change (nocode-plugins.md §2.6): those who publish.
    ['GET', '/api/pages/part-nopart/impact', 'publish'],
    ['POST', '/api/pages/nopage/publish', 'publish'],
    ['POST', '/api/pages/nopage/undo-publish', 'publish'],
    ['POST', '/api/pages/nopage/delete', 'publish'],
    ['POST', '/api/pages/nopage/restore', 'publish'],
    ['GET', '/api/plugins', 'admin'],
    ['POST', '/api/plugins/nothing/enable', 'admin'],
    ['POST', '/api/plugins/nothing/disable', 'admin'],
    // A plugin as a zip, taken out and added from the screen (nocode-plugins.md §4.3, §4.4).
    ['GET', '/api/plugin-files', 'admin'],
    ['POST', '/api/plugin-files/export', 'admin'],
    ['POST', '/api/plugin-files/check', 'admin'],
    ['POST', '/api/plugin-files/import', 'admin'],
    // (A plugin's zip taken into the site, nocode-plugins.md §4.9.)
    ['POST', '/api/plugin-files/adopt', 'admin'],
    ['POST', '/api/plugin-files/nothing/delete', 'admin'],
    // One's own e-mail address and notices; how this server sends (mail.md §12.2).
    ['GET', '/api/notices', 'edit'],
    ['POST', '/api/notices/address', 'edit'],
    ['POST', '/api/notices/confirm', 'edit'],
    ['POST', '/api/notices/choices', 'edit'],
    ['GET', '/api/notices/mail', 'admin'],
    // Passkeys (passkey.md §3): signing in with one, one's own, and an admin taking someone's off.
    ['POST', '/api/login/passkey/begin', 'open'],
    ['POST', '/api/login/passkey', 'open'],
    ['GET', '/api/account/passkeys', 'signed-in'],
    ['POST', '/api/account/passkeys/begin', 'signed-in'],
    ['POST', '/api/account/passkeys', 'signed-in'],
    ['POST', '/api/account/passkeys/1/delete', 'signed-in'],
    ['POST', '/api/users/nobody/passkeys', 'admin'],
    // Someone's access keys, seen and deleted by an admin (mcp.md §3.2).
    ['GET', '/api/users/nobody/access-keys', 'admin'],
    ['POST', '/api/users/nobody/access-keys/0123456789abcdef/delete', 'admin'],
    // What one's AI agents ask one to change (mcp.md §5.2).
    ['GET', '/api/agent-proposals', 'admin'],
    ['POST', '/api/agent-proposals/1/done', 'admin'],
    ['POST', '/api/agent-proposals/1/dismiss', 'admin'],
    ['GET', '/api/setup', 'open'],
    ['POST', '/api/setup/check', 'open'],
    ['POST', '/api/setup', 'open'],
    ['GET', '/api/users', 'admin'],
    ['POST', '/api/users', 'admin'],
    ['POST', '/api/users/nobody/role', 'admin'],
    ['POST', '/api/users/nobody/password', 'admin'],
    ['POST', '/api/users/nobody/disabled', 'admin'],
    ['POST', '/api/users/nobody/second-factor', 'admin'],
    ['GET', '/api/account', 'signed-in'],
    ['POST', '/api/account/second-factor/begin', 'signed-in'],
    ['POST', '/api/account/second-factor/confirm', 'signed-in'],
    ['POST', '/api/account/second-factor/recovery-codes', 'signed-in'],
    ['POST', '/api/account/second-factor/remove', 'signed-in'],
    ['POST', '/api/account/sessions/0123456789abcdef/end', 'signed-in'],
    ['POST', '/api/account/sessions/end-others', 'signed-in'],
    // The site's settings, theme and data types from the screen (site-settings.md): admins only.
    ['GET', '/api/settings', 'admin'],
    ['POST', '/api/settings', 'admin'],
    // The limits of time and memory measured again from the screen (installer.md §16.1): admins only.
    ['GET', '/api/limits', 'admin'],
    ['POST', '/api/limits/measure', 'admin'],
    ['GET', '/api/theme', 'admin'],
    ['POST', '/api/theme', 'admin'],
    ['GET', '/api/types', 'admin'],
    ['POST', '/api/types', 'admin'],
    // The theme's versions before, and one put back (site-settings.md §6): admins only, as the theme.
    ['GET', '/api/theme/history', 'admin'],
    ['POST', '/api/theme/restore', 'admin'],
    // The data types' versions before, and one put back (site-settings.md §6.2.5): admins only, as the types.
    ['GET', '/api/types/history', 'admin'],
    ['POST', '/api/types/restore', 'admin'],
    // The site's settings' versions before, and one put back (site-settings.md §6.2.6): admins only, as the settings.
    ['GET', '/api/settings/history', 'admin'],
    ['POST', '/api/settings/restore', 'admin'],
    // The editions: listed for admins; in brief, to all signed in, to choose the one to edit (edition-switcher.md §4).
    ['GET', '/api/editions', 'admin'],
    ['GET', '/api/editions/brief', 'edit'],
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
    ['GET', '/api/account/second-factor/begin'], ['POST', '/api/account'], ['POST', '/api/account/second-factor/enable'],
    ['POST', '/api/account/sessions/0123/end'], ['POST', '/api/account/sessions/0123456789ABCDEF/end'], ['GET', '/api/account/sessions'],
    ['GET', '/api/settings/name'], ['PUT', '/api/theme'], ['POST', '/api/site'], ['GET', '/api/editions/site/theme/x'], ['PUT', '/api/editions/site/settings'], ['POST', '/api/types/dry-run'],
    ['POST', '/api/theme/history'], ['GET', '/api/theme/restore'], ['POST', '/api/theme/restore/x'],
    ['POST', '/api/types/history'], ['GET', '/api/types/restore'], ['POST', '/api/types/restore/x'], ['POST', '/api/types/history/types-20000101-000000.json'],
    ['POST', '/api/settings/history'], ['GET', '/api/settings/restore'], ['POST', '/api/settings/restore/x'], ['POST', '/api/settings/history/site-20000101-000000.json'],
    // Passkeys: no GET of the sign-in, no number that is not one, no name that is not one, no list of another's.
    ['GET', '/api/login/passkey'], ['POST', '/api/account/passkeys/x/delete'], ['POST', '/api/users/Admin/passkeys'], ['GET', '/api/users/nobody/passkeys'],
    // Someone's access keys: none made for another, no name nor id that is not one, all of them never at once.
    ['POST', '/api/users/nobody/access-keys'], ['GET', '/api/users/Admin/access-keys'], ['POST', '/api/users/nobody/access-keys/0123/delete'],
    ['POST', '/api/users/nobody/access-keys/0123456789ABCDEF/delete'], ['GET', '/api/users/nobody/access-keys/0123456789abcdef'], ['POST', '/api/users/nobody/access-keys/delete'],
    // An import in steps (wp-import.md §13): POST with a mark of 32 small hex only, no GET, nothing after its cancel.
    ['GET', '/api/import/steps/' . str_repeat('0', 32)], ['POST', '/api/import/steps/xyz'], ['POST', '/api/import/steps/' . str_repeat('A', 32)],
    ['POST', '/api/import/steps/' . str_repeat('0', 31)], ['POST', '/api/import/steps/' . str_repeat('0', 32) . '/cancel/x'], ['POST', '/api/import/steps'],
    // The editions in brief: read only, by that name alone.
    ['POST', '/api/editions/brief'], ['GET', '/api/editions/brief/x'], ['GET', '/api/editions/Brief'], ['GET', '/api/editions/brief/'],
];
foreach ($outside as [$method, $path]) {
    [$status] = $req($method, $path, $method === 'POST' ? [] : null, 'admin');
    check($status === 403, "{$method} {$path} is not in the table: 403 even for an admin ({$status})");
}
foreach (['/editor/../server/Api.php', '/api/pages?x=1', '/editor/%2e%2e/server/Api.php', '//api/ping', '/editor/.hidden'] as $path) {
    [$status] = $req('GET', $path, null, 'admin');
    check($status === 404, "{$path}: not a plain path or a hidden file, 404 ({$status})");
}
// Nor a way of the types' versions with a name in it (site-settings.md §6.2.1): the name is in the body only.
foreach (['/api/types/restore/..%2F..%2Fsite.json', '/api/types/restore/../../site.json', '/api/types/history/%2e%2e', '/api/settings/restore/..%2Fsite.json', '/api/settings/history/%2e%2e'] as $path) {
    [$status] = $req('POST', $path, [], 'admin');
    check($status === 404, "POST {$path}: not a plain path, 404 ({$status})");
}

[$status, $headers, $out] = $req('GET', '/editor/');
check($status === 200 && str_contains($out, '<script type="module" src="editor.mjs">') && $headers['Cache-Control'] === 'no-store, private' && $headers['X-Content-Type-Options'] === 'nosniff', 'the editor is served before signing in, never kept by a cache');
// Never in a frame, not even a page of its own origin (a published page's Embed where the site shares
// it, rendering.md §7.2): every kind of answer, the editor's pages and files, the API's, refusals and ways on.
$framed = [];
foreach ([['GET', '/editor/', null, null], ['GET', '/editor/login.html', null, null], ['GET', '/editor/editor.mjs', null, null], ['GET', '/', null, null],
    ['GET', '/api/ping', null, null], ['GET', '/api/ping', null, 'admin'], ['GET', '/api/pages', null, 'writer'], ['GET', '/api/users', null, 'writer'],
    ['GET', '/editor/none.html', null, null], ['GET', '/site/index.html', null, null], ['POST', '/api/login', [], null]] as [$method, $path, $body, $who]) {
    [$status, $headers] = $req($method, $path, $body, $who);
    if (($headers['X-Frame-Options'] ?? null) !== 'DENY' || !in_array("frame-ancestors 'none'", array_map('trim', explode(';', $headers['Content-Security-Policy'] ?? '')), true)) {
        $framed[] = "{$method} {$path} ({$status})";
    }
}
check($framed === [], 'no answer may be put in a frame, by any page: ' . implode(', ', $framed));
// The editor's pages run this server's scripts alone (standalone.md §7.1, v1's C21): none inline, no
// handler in an attribute, no eval (editor-csp.test.mjs keeps packages/editor/ so); styles inline too
// (the previews, srcdoc frames that take this policy). Stylesheets and fonts from this server and Google
// Fonts only (the design screen's), and the hosts of the operator's font.stylesheet (below); pictures from
// https addresses as pages show them (2026-12-12, the review of #238).
[, $headers] = $req('GET', '/editor/');
$csp = array_map('trim', explode(';', $headers['Content-Security-Policy'] ?? ''));
$scriptSrc = array_values(array_filter($csp, static fn (string $d): bool => str_starts_with($d, 'script-src ')));
check($scriptSrc === ["script-src 'self'"] && in_array("default-src 'self'", $csp, true) && in_array("object-src 'none'", $csp, true) && in_array("base-uri 'none'", $csp, true)
    && in_array("connect-src 'self'", $csp, true) && in_array("form-action 'self'", $csp, true) && in_array("frame-ancestors 'none'", $csp, true), 'the editor\'s pages run this server\'s scripts alone: ' . ($headers['Content-Security-Policy'] ?? ''));
$sourceOf = static fn (string $policy, string $name): ?string => array_values(array_filter(array_map('trim', explode(';', $policy)), static fn (string $d): bool => str_starts_with($d, $name . ' ')))[0] ?? null;
$csp = $headers['Content-Security-Policy'] ?? '';
check($sourceOf($csp, 'style-src') === "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com" && $sourceOf($csp, 'font-src') === "font-src 'self' https://fonts.gstatic.com" && $sourceOf($csp, 'img-src') === "img-src 'self' blob: https:",
    'with the default theme, stylesheets from this server and Google Fonts only, fonts from this server and Google\'s, pictures from https addresses: ' . $csp);
// The Google address the design screen loads its candidates from (fonts.json) is one the policy lets in.
$googleCss = (string) (json_decode((string) file_get_contents($packages . '/source/fonts.json'), true)['google']['css'] ?? '');
check(preg_match('#^(https://[^/]+)/#', $googleCss, $gm) === 1 && str_contains((string) $sourceOf($csp, 'style-src'), ' ' . $gm[1]), 'fonts.json\'s Google stylesheets are let in: ' . $googleCss);
[, $loginHeaders] = $req('GET', '/editor/login.html');
[, $apiHeaders] = $req('GET', '/api/ping', null, 'admin');
[$s403, $otherHost] = $req('GET', '/editor/', null, null, ['host' => 'evil.example']);
[$s404, $missing] = $req('GET', '/editor/nothing.html');
[$s302, $root] = $req('GET', '/');
$same = array_map(static fn (array $h): ?string => $h['Content-Security-Policy'] ?? null, [$loginHeaders, $apiHeaders, $otherHost, $missing, $root]);
check([$s403, $s404, $s302] === [403, 404, 302] && $same === array_fill(0, 5, $csp), 'the same policy on every answer (the sign-in page, the API, another Host refused, one not found, the way to the editor)');
// The policy from the themes' font.stylesheet (Standalone::policy): each https host and port as it is
// (the path never: it may hold ";"), Google's once; with one not Google's, fonts from any https address,
// since a stylesheet names its fonts' hosts itself (standalone.md §7.1). Anything else is passed over.
$policyOf = static fn (array $themes): array => [$sourceOf(Standalone::policy($themes), 'style-src'), $sourceOf(Standalone::policy($themes), 'font-src')];
$plain = ["style-src 'self' 'unsafe-inline' https://fonts.googleapis.com", "font-src 'self' https://fonts.gstatic.com"];
check($policyOf([null]) === $plain && $policyOf([]) === $plain && $policyOf([['font' => ['body' => 'serif']]]) === $plain, 'no stylesheet: Google\'s only');
check($policyOf([['font' => ['stylesheet' => 'https://fonts.googleapis.com/css2?family=Noto+Sans+JP&display=swap']]]) === $plain, 'Google\'s own: as without');
check($policyOf([['font' => ['stylesheet' => ['https://use.typekit.net/abc.css', 'https://cdn.example:8443/f/a.css;font-src*', 'https://use.typekit.net/def.css']]], ['font' => ['stylesheet' => 'https://fonts.googleapis.com/css2?family=X']]])
    === ["style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://use.typekit.net https://cdn.example:8443", "font-src 'self' https:"], 'the operator\'s hosts, each once, in order; fonts from any https address then');
$badSheets = ['http://a.example/x.css', 'https://B.example/x.css', 'https://*.example/x.css', "https://a.example\n/x.css", 'https://a.example', 'https://a.example;font-src */x.css', 'https://a b.example/x.css', '//a.example/x.css', 1, null];
check($policyOf([['font' => ['stylesheet' => [...$badSheets, ['https://a.example/x.css']]]]]) === $plain && $policyOf(array_map(static fn (mixed $s): array => ['font' => ['stylesheet' => $s]], $badSheets)) === $plain && $policyOf([['font' => 'x'], 'x', ['font' => ['stylesheet' => []]]]) === $plain,
    'anything not an https host (a scheme, upper case, a wildcard, a line break, no path, a space, not a string, a list in the list) is passed over');
// The public site's origin, where it is http:// (the night's e2e, e2e-checks.md §1.4 の 3): the security
// screen's check of the public folder loads pictures from there, which img-src https: does not let in.
// That one origin only; an https site is in https: already, and nothing else is taken from the address.
$imgOf = static fn (?string $siteUrl): ?string => $sourceOf(Standalone::policy([], $siteUrl), 'img-src');
check($imgOf(null) === "img-src 'self' blob: https:" && $imgOf('https://example.com/fest/') === "img-src 'self' blob: https:" && $imgOf('http://site.example:8845/fest/') === "img-src 'self' blob: https: http://site.example:8845"
    && $imgOf('http://Example.COM/') === "img-src 'self' blob: https: http://example.com" && $imgOf('http://example.com:80/') === "img-src 'self' blob: https: http://example.com",
    'an http:// public site: its origin let in for pictures, one origin, as originOf gives it; https and none: as before');
foreach (['http://a.example;img-src */', 'http://[::1]:8080/', 'http://a b.example/', 'javascript:alert(1)', 'http://a.example/x y', '//a.example/', 'ftp://a.example/', ''] as $odd) {
    check(in_array($imgOf($odd), ["img-src 'self' blob: https:", "img-src 'self' blob: https: http://a.example"], true) && !str_contains((string) Standalone::policy([], $odd), ';img-src') && substr_count((string) Standalone::policy([], $odd), 'img-src') === 1,
        'an odd site address adds no more than its plain origin: ' . json_encode([$odd, $imgOf($odd)]));
}
check(Standalone::policy([]) === Standalone::policy([], null), 'without a site address, the policy as before');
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
// A featured picture (blog.md §15) is of the meta too: on a published page, the way needs publishing
// before anything else; and it is a blog post's only (this site has no blog: its pages take none).
[, , $fiUp] = $req('POST', '/api/media', ['data' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat("\5", 40))], 'writer');
$fiName = basename((string) ($fiUp['src'] ?? ''));
[$status, , $body] = $req('POST', '/api/pages/news/meta', ['title' => '公開後の題名', 'date' => '2026-11-30', 'featured' => $fiName], 'writer');
check($fiName !== '' && $status === 403 && ($body['need'] ?? null) === 'publish', 'a writer cannot set a published page\'s featured picture (the site would change at once)');
[$status, , $body] = $req('POST', '/api/pages/news/meta', ['title' => '公開後の題名', 'date' => '2026-11-30', 'featured' => $fiName], 'editor');
check($status === 422 && ($body['reason'] ?? null) === 'invalid-featured', 'an editor neither, on a page of a site with no blog: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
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

// ------------------------------------------------- part 8b: who else has a page open (D9, editor-ux.md §6.1)
// A server of its own (its clock moved freely): a beat every 30 s from each editor's tab, gone two
// minutes after the last or at once when closed; names only, to those who may open the page.
$prClock = 1_800_000_000_000;
$prNow = static function () use (&$prClock): int {
    return $prClock;
};
$prDb = TestDb::open('sqlite::memory:');
$prAccounts = new Accounts($prDb, $prNow, hashOptions: $cheap);
foreach (['chief' => 'admin', 'ed' => 'editor', 'wr' => 'writer', 'hanako-pr' => 'editor'] as $prName => $prRole) {
    $prAccounts->addUser($prName, $prRole, "{$prName}-password-12");
}
@mkdir($site . '-presence', 0775, true);
$prAudit = $site . '-presence-audit.jsonl';
// (With pages published at a set time, and no cron: a ping publishes those due, Api::catchUp.)
$prSa = new Standalone($prAccounts, new Api($prDb, $site . '-presence', $format, $renderer, $prNow, hosts: [$host], schedules: new Schedules($prDb)), $prDb, $packages, $site . '-presence', ['http://127.0.0.1:8770'], $prAudit, $prNow);
$prJar = [];
$pr = static function (string $method, string $target, ?array $body, string $as) use ($prSa, &$prJar, $json, $host): array {
    $h = ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []) + (isset($prJar[$as]) ? ['cookie' => 'wge-session=' . $prJar[$as]] : []);
    [$status, $replyHeaders, $out] = $prSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if (isset($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
        $prJar[$as] = $m[1];
    }
    return [$status, json_decode((string) $out, true)];
};
foreach (['chief', 'ed', 'wr', 'hanako-pr'] as $prName) {
    $pr('POST', '/api/login', ['name' => $prName, 'password' => "{$prName}-password-12"], $prName);
}
$pr('POST', '/api/pages/news/load', ['initialSource' => $page], 'chief');
$beat = static fn (string $as, string $tab, string $id = 'news', bool $leave = false): array => $pr('POST', "/api/pages/{$id}/presence", ['tab' => $tab] + ($leave ? ['leave' => true] : []), $as);
$tabE = str_repeat('e', 22);
$tabW = str_repeat('w', 22);
[$s1, $b1] = $beat('ed', $tabE);
check($s1 === 200 && ($b1['others'] ?? null) === [] && ($b1['elsewhere'] ?? null) === false, 'the first to open a page: no one else: ' . json_encode($b1));
[$s2, $b2] = $beat('wr', $tabW);
check($s2 === 200 && ($b2['others'] ?? null) === ['ed'] && ($b2['elsewhere'] ?? null) === false, 'the second sees the first by name (a writer an editor: every role opens every page): ' . json_encode($b2));
[, $b3] = $beat('ed', $tabE);
check(($b3['others'] ?? null) === ['wr'], 'and the first the second at its next beat');
[, $b4] = $beat('ed', str_repeat('f', 22));
check(($b4['others'] ?? null) === ['wr'] && ($b4['elsewhere'] ?? null) === true, 'one\'s own other tab is said apart, never as someone else');
[$s, $list] = $pr('GET', '/api/presence', null, 'chief');
check($s === 200 && ($list['pages'] ?? null) === ['news' => ['ed', 'wr']], 'the list: who has which page open, each name once: ' . json_encode($list));
[, $listOwn] = $pr('GET', '/api/presence', null, 'ed');
check(($listOwn['pages'] ?? null) === ['news' => ['wr']], 'never oneself in the list');
check(!str_contains((string) json_encode([$b1, $b2, $b3, $b4, $list]), str_repeat('e', 22)) && !str_contains((string) json_encode([$b2, $list]), 'token'), 'no tab nor session of anyone in an answer');
// Closed (pagehide): gone at once.
$beat('wr', $tabW, 'news', true);
[, $b5] = $beat('ed', $tabE);
check(($b5['others'] ?? null) === [], 'a tab closed is gone at once');
// No beat for two minutes: gone; within them, there.
$beat('wr', $tabW);
$prClock += 119_000;
[, $b6] = $beat('ed', $tabE);
$prClock += 2_000;
[, $b7] = $beat('ed', $tabE);
check(($b6['others'] ?? null) === ['wr'] && ($b7['others'] ?? null) === [], 'no beat for two minutes: gone (a hidden tab beats about once a minute)');
// The wall clock set back (#252): a minute, still there; more than two minutes, taken as a wrong clock's and let go.
$beat('wr', $tabW);
$prClock -= 60_000;
[, $b8] = $beat('ed', $tabE);
$prClock -= 3_600_000;
[, $b9] = $beat('ed', $tabE);
$prClock += 3_660_000;
check(($b8['others'] ?? null) === ['wr'] && ($b9['others'] ?? null) === [], 'the clock set back a minute: still there; an hour: a beat that far ahead is not counted');
// Only pages that are there; a tab's mark of its form.
[$s] = $beat('ed', $tabE, 'nopage');
[$sBad] = $pr('POST', '/api/pages/news/presence', ['tab' => 'short'], 'ed');
check($s === 404 && $sBad === 400, 'a page that is not there: 404; a tab\'s mark not of its form: 400');
// Twenty rows a session at most (the oldest go).
for ($i = 0; $i < 25; $i++) {
    $prClock += 10;
    $beat('chief', sprintf('tab%019d', $i));
}
try {
    $prRows = (int) $prDb->query("SELECT COUNT(*) FROM page_presence WHERE user = 'chief'")->fetchColumn();
} catch (\PDOException) {
    $prRows = -1;
}
check($prRows === 20, 'twenty rows a session at most (' . $prRows . ')');
// The cleaning (by seen_at) and the counting of a session's rows (by session) each go by an index of
// their own (the review of #261, information 2: the one on (page, seen_at) served neither). SQLite's plan.
if ($prDb->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $prPlan = static fn (string $sql): string => implode(' | ', array_column($prDb->query('EXPLAIN QUERY PLAN ' . $sql)->fetchAll(PDO::FETCH_ASSOC), 'detail'));
    $prPlans = [$prPlan('DELETE FROM page_presence WHERE seen_at <= 1 OR seen_at > 2'), $prPlan("SELECT id FROM page_presence WHERE session = 'x' ORDER BY seen_at DESC, id")];
    check(str_contains($prPlans[0], 'page_presence_seen') && str_contains($prPlans[1], 'page_presence_session'), 'the beats\' cleaning and a session\'s count go by indexes: ' . json_encode($prPlans));
}
// Never in the record of changes (a line every 30 s would fill it).
check(!str_contains((string) @file_get_contents($prAudit), '/presence') && str_contains((string) @file_get_contents($prAudit), '/api/pages/news/load'), 'the beats are not in the record of changes, the rest is');
// Signed out: not shown, though its last beat is fresh.
$beat('wr', $tabW);
$pr('POST', '/api/logout', [], 'wr');
[, $b10] = $beat('ed', $tabE);
// (chief's twenty tabs above are still there.)
check(($b10['others'] ?? null) === ['chief'], 'signed out: not shown: ' . json_encode($b10));
// Disabled by an admin: not shown (their sessions end with it).
$beat('hanako-pr', str_repeat('h', 22));
[, $b11] = $beat('ed', $tabE);
$prAccounts->setDisabled('hanako-pr', true);
[, $b12] = $beat('ed', $tabE);
$prAccounts->setDisabled('hanako-pr', false);
check(in_array('hanako-pr', $b11['others'] ?? [], true) && !in_array('hanako-pr', $b12['others'] ?? [], true), 'disabled: not shown');
// Beats never keep a session open (standalone.md §4.2: two hours left alone): only a beat for 2 h 1 min, and it is over.
$pr('POST', '/api/login', ['name' => 'wr', 'password' => 'wr-password-12'], 'wr');
for ($i = 0; $i < 5; $i++) {
    $prClock += 25 * 60_000;
    $beat('wr', $tabW);
}
$prClock += 60_000;
[$sIdle] = $pr('GET', '/api/pages', null, 'wr');
check($sIdle === 401, 'beats alone never keep the session open: two hours left alone, it is over (' . $sIdle . ')');
// Nor the list's reading every minute (posts.html left open): two hours of it alone, and it is over.
$pr('POST', '/api/login', ['name' => 'wr', 'password' => 'wr-password-12'], 'wr');
for ($i = 0; $i < 5; $i++) {
    $prClock += 25 * 60_000;
    $pr('GET', '/api/presence', null, 'wr');
}
$prClock += 60_000;
[$sIdleList] = $pr('GET', '/api/pages', null, 'wr');
check($sIdleList === 401, 'the list\'s reading never keeps the session open either (' . $sIdleList . ')');
// A beat is light: it never does what a ping does where cron has stopped (publishing the pages due,
// Api::catchUp), however many come; a ping does. (Signed in again: two hours have passed.)
foreach (['chief', 'hanako-pr'] as $prName) {
    $pr('POST', '/api/login', ['name' => $prName, 'password' => "{$prName}-password-12"], $prName);
}
$pr('POST', '/api/pages/later/load', ['initialSource' => $page], 'chief');
$prAt = (new DateTimeImmutable('@' . intdiv($prClock + 120_000, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i');
[$sSched] = $pr('POST', '/api/pages/later/schedule', ['revision' => 0, 'at' => $prAt], 'chief');
$prClock += 5 * 60_000;
for ($i = 0; $i < 3; $i++) {
    $beat('chief', $tabE, 'later');
}
$afterBeats = is_file($site . '-presence/later/index.html');
$pr('GET', '/api/ping', null, 'chief');
check($sSched === 200 && !$afterBeats && is_file($site . '-presence/later/index.html'), 'beats never publish the pages due (a ping does): ' . $sSched);
// Never on the public pages, never to those not signed in.
$beat('hanako-pr', str_repeat('h', 22), 'later');
$pr('POST', '/api/pages/later/publish', ['revision' => 0], 'chief');
[$sOut, , $out] = $prSa->handle('GET', '/api/presence', '', ['host' => $host]);
check(!str_contains((string) @file_get_contents($site . '-presence/later/index.html'), 'hanako-pr') && $sOut === 401 && !str_contains((string) $out, 'hanako-pr'), 'the names are on no public page, nor told to one not signed in');
$prSa = $prDb = $prAccounts = null;

// Another's write lock: a beat waits for it as every write does (Db::BUSY_MS), and the list too
// (operations.md §8.2). Before, the beat's read of the page was still open as it wrote, and SQLite
// answered "locked" at once, without waiting. SQLite, both journals; the waits short here. Another
// process holds the lock a moment and lets go: answered. One that holds it on: an error, after the wait.
if (TestDb::sqliteOnly('a beat waits for another\'s write lock (SQLite)')) {
    foreach (['DELETE', 'WAL'] as $pbJournal) {
        $pbFile = sys_get_temp_dir() . '/wge-test-beat-' . bin2hex(random_bytes(4)) . '.sqlite';
        $pbDb = TestDb::open('sqlite:' . $pbFile);
        $pbDb->exec('PRAGMA journal_mode = ' . $pbJournal);
        $pbOther = TestDb::open('sqlite:' . $pbFile);
        $pbAccounts = new Accounts($pbDb, $prNow, hashOptions: $cheap);
        $pbAccounts->addUser('ed', 'editor', 'ed-password-12');
        @mkdir($site . '-beat', 0775, true);
        $pbSa = new Standalone($pbAccounts, new Api($pbDb, $site . '-beat', $format, $renderer, $prNow, hosts: [$host], schedules: new Schedules($pbDb)), $pbDb, $packages, $site . '-beat', ['http://127.0.0.1:8770'], null, $prNow);
        $pbCookie = '';
        // [status, body, ms]; the error's code for a statement that threw (as the entry answers 500).
        $pb = static function (string $method, string $target, ?array $body) use ($pbSa, &$pbCookie, $json, $host): array {
            $h = ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []) + ($pbCookie !== '' ? ['cookie' => 'wge-session=' . $pbCookie] : []);
            $start = hrtime(true);
            try {
                [$status, $replyHeaders, $out] = $pbSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
            } catch (\PDOException $e) {
                return ['error ' . ($e->errorInfo[1] ?? '?'), $e->getMessage(), (hrtime(true) - $start) / 1e6];
            }
            if (isset($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
                $pbCookie = $m[1];
            }
            return [$status, json_decode((string) $out, true), (hrtime(true) - $start) / 1e6];
        };
        $pb('POST', '/api/login', ['name' => 'ed', 'password' => 'ed-password-12']);
        $pb('POST', '/api/pages/news/load', ['initialSource' => $page]);
        $pbWays = ['beat' => ['POST', '/api/pages/news/presence', ['tab' => str_repeat('e', 22)]], 'list' => ['GET', '/api/presence', null]];
        foreach ($pbWays as $pbWay => [$pbMethod, $pbTarget, $pbBody]) {
            // Held a moment (200 ms) by another process, within the wait: answered.
            $pbDb->exec('PRAGMA busy_timeout = 2000');
            $pbChild = proc_open([PHP_BINARY, '-r', '$p = new PDO($argv[1]); $p->exec("BEGIN IMMEDIATE"); echo "ready\n"; usleep((int) $argv[2] * 1000); $p->exec("COMMIT");', '--', 'sqlite:' . $pbFile, '200'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pbPipes);
            $pbReady = trim((string) fgets($pbPipes[1]));
            [$pbStatus, $pbOut, $pbTook] = $pb($pbMethod, $pbTarget, $pbBody);
            $pbChildErr = stream_get_contents($pbPipes[2]);
            fclose($pbPipes[1]);
            fclose($pbPipes[2]);
            proc_close($pbChild);
            check($pbReady === 'ready' && $pbChildErr === '' && $pbStatus === 200 && ($pbOut['ok'] ?? null) === true, "{$pbJournal}: the {$pbWay} waits for another's write lock held a moment, and is answered ({$pbStatus}, {$pbTook} ms): " . json_encode($pbOut) . $pbChildErr);
            // Held on: the wait used up (300 ms), not given up at once.
            $pbDb->exec('PRAGMA busy_timeout = 300');
            $pbOther->exec('BEGIN IMMEDIATE');
            [$pbStatus, $pbOut, $pbTook] = $pb($pbMethod, $pbTarget, $pbBody);
            $pbOther->exec('COMMIT');
            check($pbStatus === 'error 5' && $pbTook >= 150, "{$pbJournal}: the {$pbWay} with the lock held on: \"locked\" after the wait, not at once ({$pbStatus}, {$pbTook} ms)");
        }
        $pbSa = $pbAccounts = $pbDb = $pbOther = null;
        foreach (['', '-wal', '-shm', '-journal'] as $pbEnd) {
            @unlink($pbFile . $pbEnd);
        }
    }
    removeTree($site . '-beat');
}

// The beat's read of the page failing on another's lock is not "no such page" (operations.md §8.2).
// As after a switch of editions: the people in one file, the pages in another, so signing in is not
// stopped by the lock on the pages. Another process holds the pages' file EXCLUSIVE (DELETE: no
// reader either). Before, the read's "locked" was taken for a page not there: 404, and the editor
// stopped beating for that tab (presence-core.mjs presenceStep). Now thrown, as any write's (500).
if (TestDb::sqliteOnly('a beat\'s read of the page on another\'s lock (SQLite)')) {
    $pxPeopleFile = sys_get_temp_dir() . '/wge-test-beat-people-' . bin2hex(random_bytes(4)) . '.sqlite';
    $pxPagesFile = sys_get_temp_dir() . '/wge-test-beat-pages-' . bin2hex(random_bytes(4)) . '.sqlite';
    $pxPeople = TestDb::open('sqlite:' . $pxPeopleFile);
    $pxPages = TestDb::open('sqlite:' . $pxPagesFile);
    $pxAccounts = new Accounts($pxPeople, $prNow, hashOptions: $cheap);
    $pxAccounts->addUser('ed', 'editor', 'ed-password-12');
    @mkdir($site . '-beat-pages', 0775, true);
    $pxSa = new Standalone($pxAccounts, new Api($pxPages, $site . '-beat-pages', $format, $renderer, $prNow, hosts: [$host], schedules: new Schedules($pxPages)), $pxPages, $packages, $site . '-beat-pages', ['http://127.0.0.1:8770'], null, $prNow, people: $pxPeople);
    $pxCookie = '';
    // [status, body, ms]; the error's code for a statement that threw (as the entry answers 500).
    $px = static function (string $method, string $target, ?array $body) use ($pxSa, &$pxCookie, $json, $host): array {
        $h = ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []) + ($pxCookie !== '' ? ['cookie' => 'wge-session=' . $pxCookie] : []);
        $start = hrtime(true);
        try {
            [$status, $replyHeaders, $out] = $pxSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
        } catch (\PDOException $e) {
            return ['error ' . ($e->errorInfo[1] ?? '?'), $e->getMessage(), (hrtime(true) - $start) / 1e6];
        }
        if (isset($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
            $pxCookie = $m[1];
        }
        return [$status, json_decode((string) $out, true), (hrtime(true) - $start) / 1e6];
    };
    $px('POST', '/api/login', ['name' => 'ed', 'password' => 'ed-password-12']);
    $px('POST', '/api/pages/news/load', ['initialSource' => $page]);
    $pxBeat = ['tab' => str_repeat('p', 22)];
    [$pxStatus, $pxOut] = $px('POST', '/api/pages/news/presence', $pxBeat);
    check($pxStatus === 200 && ($pxOut['ok'] ?? null) === true, 'pages and people apart: a beat answered: ' . $pxStatus . ' ' . json_encode($pxOut));
    // Held a moment (200 ms), within the wait: the read waits, answered.
    $pxPages->exec('PRAGMA busy_timeout = 2000');
    $pxHeld = TestDb::holdLock($pxPagesFile, 200, 'EXCLUSIVE');
    [$pxStatus, $pxOut, $pxTook] = $px('POST', '/api/pages/news/presence', $pxBeat);
    $pxChildErr = TestDb::endLock($pxHeld);
    check($pxChildErr === '' && $pxStatus === 200 && ($pxOut['ok'] ?? null) === true, "the pages' file held a moment: the beat waits, and is answered ({$pxStatus}, {$pxTook} ms): " . json_encode($pxOut) . $pxChildErr);
    // Held on: the wait used up (300 ms), then "locked", never a page not there.
    $pxPages->exec('PRAGMA busy_timeout = 300');
    $pxHeld = TestDb::holdLock($pxPagesFile, 2000, 'EXCLUSIVE');
    [$pxStatus, $pxOut, $pxTook] = $px('POST', '/api/pages/news/presence', $pxBeat);
    $pxChildErr = TestDb::endLock($pxHeld);
    check($pxChildErr === '' && $pxStatus === 'error 5' && $pxTook >= 150, "the pages' file held on: \"locked\" after the wait, not 404 ({$pxStatus}, {$pxTook} ms): " . json_encode($pxOut) . $pxChildErr);
    // And a page that is not there is still 404, the lock let go.
    [$pxStatus] = $px('POST', '/api/pages/nopage/presence', $pxBeat);
    check($pxStatus === 404, 'a page not there, the lock let go: 404: ' . $pxStatus);
    $pxSa = $pxAccounts = $pxPeople = $pxPages = null;
    foreach ([$pxPeopleFile, $pxPagesFile] as $pxFile) {
        foreach (['', '-wal', '-shm', '-journal'] as $pxEnd) {
            @unlink($pxFile . $pxEnd);
        }
    }
    removeTree($site . '-beat-pages');
}

// ------------------------------------------------- part 9: plugins, turned on by admins only (plugins.md §5)

$plData = $site . '-plugins';
mkdir($plData . '/plugins/collection-filter', 0775, true);
foreach (['plugin.json', 'filter.js'] as $f) {
    copy($packages . '/plugins/collection-filter/' . $f, $plData . '/plugins/collection-filter/' . $f);
}
$plDb = TestDb::open('sqlite::memory:');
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
// Making someone, making an admin and setting a password need the admin to confirm who they are first (§10.6).
[$status, , $body] = $req('POST', '/api/users', ['name' => 'Hanako', 'role' => 'writer', 'password' => 'hanako-password'], 'admin');
check($status === 403 && $body['reason'] === 'reauth' && count($accounts->users()) === 4, 'an admin\'s open screen alone does not make anyone (403 reauth)');
[$status, , $body] = $req('POST', '/api/account/reauth', ['password' => 'not-the-password'], 'admin');
check($status === 409 && $body['reason'] === 'wrong-password', 'confirming who one is needs one\'s password');
// The window shows the server's sentence as it is: it ends as the screen's own do (third review, L4).
check(($body['message'] ?? null) === '現在のパスワードが違います。', 'a wrong password in the window is said in a sentence that ends: ' . json_encode($body['message'] ?? null, JSON_UNESCAPED_UNICODE));
// Where an exception's trace is logged with its arguments (zend.exception_ignore_args off, PHP's own
// default), it shows the first 15 characters of each: every parameter that takes a session's token, a
// password, a code or a key's secret is #[\SensitiveParameter], and so is every request's body: it goes
// from one function to the next, each a line of the trace.
require_once __DIR__ . '/AccessKeys.php';
require_once __DIR__ . '/Passkeys.php';
require_once __DIR__ . '/Notices.php';
$unmarked = [];
$markedCount = 0;
foreach ([
    [Accounts::class, ['token', 'password', 'current', 'code', 'secret']],
    [\WebGenEngine\Server\AccessKeys::class, ['token', 'secret']],
    [\WebGenEngine\Server\Passkeys::class, ['token', 'body']],
    [\WebGenEngine\Server\PreviewLinks::class, ['token']],
    [\WebGenEngine\Server\Notices::class, ['token', 'code', 'cookie', 'device', 'mine']],
    [Standalone::class, ['token', 'secret', 'body']],
] as [$class, $secret]) {
    foreach ((new \ReflectionClass($class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            if (!in_array($parameter->getName(), $secret, true) || !in_array((string) $parameter->getType(), ['string', '?string'], true)) {
                continue;
            }
            $markedCount++;
            if ($parameter->getAttributes(\SensitiveParameter::class) === []) {
                $unmarked[] = "{$class}::{$method->getName()}(\${$parameter->getName()})";
            }
        }
    }
}
check($unmarked === [] && $markedCount >= 60, 'every parameter that takes a token, a password or a code is #[\SensitiveParameter] (' . $markedCount . '): ' . json_encode($unmarked));
// Its words are in the tables (admin-english.md): each ends its sentence in Japanese and in English.
$unended = array_filter((new ReflectionClassConstant(Standalone::class, 'MESSAGES'))->getValue(), static fn (string $key): bool => !str_ends_with((new \WebGenEngine\Server\Words('ja'))->t($key), '。') || !str_ends_with((new \WebGenEngine\Server\Words('en'))->t($key), '.'));
check($unended === [], 'every refusal the server words ends with 「。」 (and "." in English): ' . json_encode(array_keys($unended)));
[$status, , $body] = $req('POST', '/api/account/reauth', ['password' => $pw['admin']], 'admin');
check($status === 200 && $body['until'] === $clock + Accounts::REAUTH_MS, 'with it, the weighty changes are open for 10 minutes');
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
$req('POST', '/api/account/reauth', ['password' => 'hanako-new-password'], 'hanako');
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
// A folder ending as an edition's way (e/<id>): its own pages would be taken for an edition's, and the
// root's ways (who one is, with the password) asked above it (edition-rename.md §9.4).
check(Standalone::base('/e/cms/') === null && Standalone::base('/site/e/2027') === null && Standalone::base('e/a-b') === null && Standalone::base('/e') === '/e'
    && Standalone::base('/e/cms/x') === '/e/cms/x' && Standalone::base('/E/cms') === '/E/cms' && Standalone::base('/e/Cms') === '/e/Cms' && Standalone::editorAt('https://cms.example/e/cms/') === null,
    'a folder ending in e/<an edition\'s id> is no folder');
check(Standalone::editorAt('https://Example.com/cms/') === ['https://example.com', '/cms'] && Standalone::editorAt('https://cms.example.com/') === ['https://cms.example.com', ''] && Standalone::editorAt('https://cms.example.com') === ['https://cms.example.com', ''], 'the editor\'s address gives its origin and folder');
check(Standalone::editorAt('http://example.com/cms/') === null && Standalone::editorAt('https://example.com/cms/?a=1') === null && Standalone::editorAt('') === null, 'not over http elsewhere than this machine, nor with a query');
check(Standalone::originOf('https://Example.com:443/blog/') === 'https://example.com' && Standalone::originOf('http://example.com:8080') === 'http://example.com:8080' && Standalone::originOf('example.com') === null, 'the origin of an address');
check(Standalone::siteApart('https://example.com/', ['https://cms.example.com']) && !Standalone::siteApart('https://example.com/', ['https://example.com']) && !Standalone::siteApart('https://EXAMPLE.com:443/x/', ['https://example.com']) && !Standalone::siteApart(null, ['https://cms.example.com']), 'the site is apart only on another origin; with no address, it is not');
check(!Standalone::siteApart('https://www.example.com/', ['https://example.com']) && !Standalone::siteApart('https://example.com/', ['https://www.example.com']) && !Standalone::siteApart('http://example.com/', ['https://example.com']) && !Standalone::siteApart('http://WWW.example.com/', ['https://example.com']) && !Standalone::siteApart('https://example.com/', ['https://cms.example.com', 'https://www.example.com']) && !Standalone::siteApart('https://example.com./', ['https://example.com']) && !Standalone::siteApart('https://www.example.com.:8443/', ['https://example.com:8443']), 'the safe side: only http or https, a "www." in front or a "." at the end of the host apart is taken as the same (one host often serves both)');
check(Standalone::siteApart('https://www.example.com/', ['https://cms.example.com']) && Standalone::siteApart('https://example.com/', ['https://example.com:8443']) && Standalone::siteApart('https://example.org/', ['https://example.com']) && Standalone::siteApart('https://wwwexample.com/', ['https://example.com']), 'another subdomain, port or domain is still apart');

// Headers from $_SERVER, for servers without getallheaders() (CGI, FastCGI).
$fromServer = Standalone::headersFrom(['HTTP_HOST' => 'cms.example.com', 'HTTP_X_WGE_REQUEST' => '1', 'HTTP_COOKIE' => 'a=b', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '2', 'REQUEST_URI' => '/x', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], null);
check($fromServer === ['host' => 'cms.example.com', 'x-wge-request' => '1', 'cookie' => 'a=b', 'sec-fetch-site' => 'same-origin', 'content-type' => 'application/json', 'content-length' => '2'], 'headers are read from $_SERVER, the body\'s type too: ' . json_encode($fromServer));
check(Standalone::headersFrom(['HTTP_HOST' => 'from-server'], ['Host' => 'cms.example.com', 'X-WGE-Request' => '1']) === ['host' => 'cms.example.com', 'x-wge-request' => '1'] && Standalone::headersFrom([], false) === [], 'getallheaders() comes first where there is one');

// The .htaccess blocks: Apache 2.4's way, ASCII only, no php_value nor php_flag, of Options only -Indexes (requirements §3.3).
foreach (['denyAll' => Htaccess::denyAll(), 'editor' => Htaccess::editor(), 'site' => Htaccess::site()] as $what => $block) {
    preg_match_all('/^\s*Options\s+(.*)$/m', $block, $options);
    check(preg_match('/^[\x0a\x20-\x7e]*$/D', $block) === 1 && !preg_match('/php_(value|flag)|Order |Deny from|Allow from/i', $block) && array_diff($options[1], ['-Indexes']) === [] && str_starts_with($block, Htaccess::BEGIN . "\n") && str_ends_with($block, Htaccess::END . "\n"), "the {$what} block keeps to the rules for .htaccess");
    // A server without mod_headers must not answer 500: every Header line is inside its <IfModule>.
    $outside = (string) preg_replace('#^<IfModule mod_headers\.c>\n(?:Header [^\n]*\n)+</IfModule>\n#m', '', $block);
    check(preg_match('/^\s*Header\s/mi', $outside) !== 1, "the {$what} block says Header only where mod_headers is");
}
check(str_contains(Htaccess::site(), "<IfModule mod_headers.c>\nHeader unset X-Content-Type-Options\nHeader always set X-Content-Type-Options nosniff\n</IfModule>\n") && str_contains(Htaccess::site('/404.html'), 'Header always set X-Content-Type-Options nosniff'), 'the site\'s block says nosniff, with the page for addresses not found too (§8.2)');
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
$fDb = TestDb::open('sqlite::memory:');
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
$fDb2 = TestDb::open('sqlite::memory:');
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
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_SECOND_FACTOR' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $data] + $env + $inherited);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out] = $run(['--add-admin', 'Chief'], "chief-password-1\n");
$made = new Accounts(TestDb::open('sqlite:' . $data . '/wge.sqlite'));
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
// The limits measured again from the command line (installer.md §16.1, 2026-12-13): the command line's
// own record (cron's PHP) in a file of its own, the web's left as it is.
$webRecord = json_encode(['v' => 1, 'at' => 1, 'php' => '8.3.0', 'sapi' => 'apache2handler', 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]);
file_put_contents($data . '/php-limits.json', $webRecord);
@unlink($data . '/php-limits-cli.json');
[$code, $out, $err] = $run(['--measure-limits'], '');
$cliRecord = json_decode((string) @file_get_contents($data . '/php-limits-cli.json'), true);
check($code === 0 && str_contains($out, 'php-limits-cli.json') && ($cliRecord['v'] ?? null) === 1 && ($cliRecord['sapi'] ?? null) === 'cli' && is_int($cliRecord['time']['limit'] ?? null) && file_get_contents($data . '/php-limits.json') === $webRecord,
    '--measure-limits writes the command line\'s record beside the web\'s: ' . trim($out . $err));
[$code, , $err] = $run(['--measure-limits', 'now'], '');
check($code === 1 && str_contains($err, 'usage') && str_contains($err, '--measure-limits'), '--measure-limits takes nothing after it');
[$code, , $err] = $run([], '');
check($code === 1 && str_contains($err, '--measure-limits'), 'the tasks said without one name it');
@unlink($data . '/php-limits.json');
@unlink($data . '/php-limits-cli.json');
// The second step (§10): required unless the operator says otherwise, and taken off from the command line.
[$code, $out] = $run(['--add-admin', 'deputy'], "deputy-password-1\n");
check($code === 0 && str_contains($out, 'sets up the second step'), '--add-admin says the second step comes next, where it is required');
[$code, $out] = $run(['--add-admin', 'third'], "third-password-12\n", ['WGE_SECOND_FACTOR' => 'optional']);
check($code === 0 && !str_contains($out, 'second step'), 'and not where it is optional');
[$code, , $err] = $run(['--add-admin', 'fourth'], "fourth-password-1\n", ['WGE_SECOND_FACTOR' => 'sometimes']);
check($code === 1 && str_contains($err, 'required') && count($made->users()) === 3, 'a setting that is neither is refused');
// The fronts trusted to say where a request comes from (§4.4.1): addresses and CIDRs, a wrong one refused.
[$code, , $err] = $run(['--rebuild'], '', ['WGE_TRUSTED_PROXIES' => '198.51.100.0/24, 192.0.2.10']);
check($code === 0, 'WGE_TRUSTED_PROXIES of addresses and CIDRs is taken (' . trim($err) . ')');
[$code, , $err] = $run(['--rebuild'], '', ['WGE_TRUSTED_PROXIES' => '198.51.100.0/33']);
check($code === 1 && str_contains($err, 'trustedProxies'), 'one that is not an address or a CIDR is refused');
$begun = $made->beginSecondFactor('chief');
$made->confirmSecondFactor('chief', 'chief-password-1', Accounts::totp((string) Accounts::base32Decode($begun['secret']), intdiv(time(), 30)));
[$code, $out] = $run(['--reset-2fa', 'Chief'], '');
check($code === 0 && str_contains($out, 'taken off') && !$made->hasSecondFactor('chief') && str_contains((string) file_get_contents($data . '/audit.jsonl'), '"actor":"#command-line","path":"/api/users/chief/second-factor"'), '--reset-2fa takes someone\'s second step off, and it is recorded');
[$code, , $err] = $run(['--reset-2fa', 'nobody'], '');
check($code === 1 && str_contains($err, 'no one'), 'not for a name that is no one\'s');
$made = null;

// settings.php's database (docs/design/mysql.md §6, PR 2): MySQL or MariaDB is refused by this version,
// before anything is made in the data folder; none, or null, keeps the data in SQLite as before.
$dbKit = $site . '-db-kit';
$runKit = static function (string $database) use ($dbKit): array {
    removeTree($dbKit);
    mkdir($dbKit . '/site', 0777, true);
    file_put_contents($dbKit . '/settings.php', "<?php\nreturn ['siteDir' => __DIR__ . '/site', 'data' => 'data'{$database}];\n");
    $inherited = array_diff_key(getenv(), ['WGE_DATA' => 1, 'WGE_SITE_DIR' => 1]);
    $code = 'define("WGE_HOME", ' . var_export($dbKit, true) . '); require ' . var_export(__DIR__ . '/standalone-entry.php', true) . ';';
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-r', $code, '--', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $inherited);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err, is_file($dbKit . '/data/wge.sqlite')];
};
[$code, $out, $err, $dbMade] = $runKit('');
check($code === 0 && str_contains($out, 'wrote 0') && $dbMade, 'settings.php without a database: the data in SQLite, as before (' . trim($err) . ')');
[$code, $out, , $dbMade] = $runKit(", 'database' => null");
check($code === 0 && str_contains($out, 'wrote 0') && $dbMade, 'settings.php with database null: the same');
[$code, , $err, $dbMade] = $runKit(", 'database' => ['driver' => 'mysql', 'host' => 'localhost', 'name' => 'example_wge', 'user' => 'example_wge', 'password' => 'change-me']");
check($code === 1 && str_contains($err, 'database') && !str_contains($err, 'change-me') && !$dbMade, 'settings.php naming MySQL: refused by this version, the password not said, no wge.sqlite made (' . trim($err) . ')');
[$code, , $err] = $runKit(", 'trustedProxies' => ['203.0.113.0/24', '2001:db8::/32']");
check($code === 0, 'settings.php\'s trustedProxies, a list of addresses and CIDRs, is taken (' . trim($err) . ')');
[$code, , $err] = $runKit(", 'trustedProxies' => 'example.com'");
check($code === 1 && str_contains($err, 'trustedProxies'), 'settings.php\'s trustedProxies that is not one is refused');
removeTree($dbKit);

// ------------------------------------------------- part 15: the second step of signing in (standalone.md §10)

// RFC 6238 appendix B (SHA-1, 8 digits), and the 6 digits the apps show; RFC 4648's base32.
$rfcKey = '12345678901234567890';
$allRight = true;
foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $t => $expected) {
    $allRight = $allRight && Accounts::totp($rfcKey, intdiv($t, 30), 8) === $expected && Accounts::totp($rfcKey, intdiv($t, 30)) === substr($expected, 2);
}
check($allRight, 'TOTP codes are those of RFC 6238 (SHA-1), in 8 digits and in the 6 the apps show');
$allRight = true;
foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $coded) {
    $allRight = $allRight && Accounts::base32Encode((string) $plain) === $coded && Accounts::base32Decode($coded) === (string) $plain;
}
check($allRight && Accounts::base32Decode('mzxw 6ytb-oi') === 'foobar' && Accounts::base32Decode('MZXW1') === null, 'base32 is RFC 4648\'s, read without case, spaces or hyphens');

$tfClock = 1_800_000_000_000;
$tfNow = static function () use (&$tfClock): int {
    return $tfClock;
};
$tfDb = TestDb::open('sqlite::memory:');
$tfAccounts = new Accounts($tfDb, $tfNow, nameLimit: 5, allLimit: 100, hashOptions: $cheap);
$tfSite = $site . '-2fa';
mkdir($tfSite, 0775, true);
$tfAudit = $tfSite . '-audit.jsonl';
$tfReset = $tfSite . '-reset.txt';
$tfApi = new Api($tfDb, $tfSite, $format, $renderer, $tfNow, hosts: [$host]);
$tfSa = new Standalone($tfAccounts, $tfApi, $tfDb, $packages, $tfSite, ['http://127.0.0.1:8770'], $tfAudit, $tfNow, secondFactorRequired: true, secondFactorResetFile: $tfReset);
$tfJar = [];
$tfReq = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($tfSa, &$tfJar, $json, $host): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($tfJar[$as])) {
        $h += ['cookie' => 'wge-session=' . $tfJar[$as]];
    }
    [$status, $replyHeaders, $out] = $tfSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if ($as !== null && isset($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
        if ($m[1] === '') {
            unset($tfJar[$as]);
        } else {
            $tfJar[$as] = $m[1];
        }
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
// The code an app shows now (or $steps steps from now) for a secret as the page gets it.
$code = static function (string $secret, int $steps = 0) use (&$tfClock): string {
    return Accounts::totp((string) Accounts::base32Decode($secret), intdiv($tfClock, 30_000) + $steps);
};
// A six-digit code that is none of those taken now.
$wrongCode = static function (string $secret) use ($code): string {
    $taken = [$code($secret, -1), $code($secret), $code($secret, 1)];
    for ($n = 0; in_array(str_pad((string) $n, 6, '0', STR_PAD_LEFT), $taken, true); $n++);
    return str_pad((string) $n, 6, '0', STR_PAD_LEFT);
};
$tfAccounts->addUser('chief', 'admin', 'chief-password-1');
$tfAccounts->addUser('deputy', 'editor', 'deputy-password-1');
$tfAccounts->addUser('pen', 'writer', 'pen-password-12');

[$status, $headers, $body] = $tfReq('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1'], 'chief', ['user-agent' => "Mozilla/5.0 (Windows NT 10.0) Chrome/140\x01"]);
check($status === 200 && ($body['enroll'] ?? null) === true && $body['account']['name'] === 'chief' && isset($tfJar['chief']), 'where it is required, the password alone signs in only to set the second step up');
[$status, , $body] = $tfReq('GET', '/api/ping', null, 'chief');
check($status === 403 && $body['reason'] === 'enroll' && $body['enroll'] === true && $body['account']['name'] === 'chief' && !isset($body['siteName']) && !isset($body['blog']), 'ping says the second step comes first, and nothing of the site');
check(!isset($body['account']['secondFactor']), 'where it is required, nothing advised (it is asked for)');
foreach ([['GET', '/api/pages'], ['POST', '/api/pages/top/load'], ['GET', '/api/users'], ['POST', '/api/users/pen/second-factor'], ['GET', '/source/theme.json'], ['POST', '/api/media'], ['GET', '/api/plugins']] as [$m, $p]) {
    [$status, , $body] = $tfReq($m, $p, $m === 'POST' ? [] : null, 'chief');
    check($status === 403 && ($body['reason'] ?? null) === 'enroll', "{$m} {$p} before the second step is set up: 403 enroll ({$status})");
}
[$status, , $body] = $tfReq('GET', '/api/account', null, 'chief');
check($status === 200 && $body['secondFactor'] === ['on' => false, 'since' => null, 'codesLeft' => 0, 'pending' => false, 'missed' => 0, 'required' => true] && count($body['sessions']) === 1 && $body['sessions'][0]['current'] === true && $body['sessions'][0]['agent'] === 'Mozilla/5.0 (Windows NT 10.0) Chrome/140', 'one\'s own page: not set up, required, this one session and what it was opened from (no control characters)');
// Another browser of chief's, signed in with the password too.
$tfReq('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1'], 'chief-phone');
[$status, , $begun] = $tfReq('POST', '/api/account/second-factor/begin', [], 'chief');
$secret = $begun['secret'] ?? '';
$issuer = 'WebGenEngine%20%28127.0.0.1%3A8770%29';
check($status === 200 && preg_match('/^[A-Z2-7]{32}$/D', $secret) === 1 && $begun['uri'] === "otpauth://totp/{$issuer}:chief?secret={$secret}&issuer={$issuer}", 'a new secret (160 bits) and the address for the app\'s QR code: ' . ($begun['uri'] ?? ''));
check(!$tfAccounts->hasSecondFactor('chief') && $tfAccounts->secondFactorState('chief')['pending'], 'it is not in use until a code confirms it');
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'not-the-password', 'code' => $code($secret)], 'chief');
check($status === 409 && $body['reason'] === 'wrong-password', 'confirming needs one\'s password');
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'chief-password-1', 'code' => $code($secret, 5)], 'chief');
check($status === 401 && $body['reason'] === 'code-failed' && !$tfAccounts->hasSecondFactor('chief'), 'a code of another time does not confirm it (a clock far off fails here, locking no one out)');
$before = $tfJar['chief'];
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'chief-password-1', 'code' => $code($secret)], 'chief');
$codes = $body['codes'] ?? [];
check($status === 200 && count($codes) === Accounts::RECOVERY_CODES && count(array_unique($codes)) === 10 && preg_match('/^[a-z2-7]{5}-[a-z2-7]{5}$/D', $codes[0]) === 1 && $tfAccounts->hasSecondFactor('chief'), 'a code from the app confirms it, and ten recovery codes are shown once');
check($tfJar['chief'] !== $before && $tfAccounts->session($before) === null && $tfAccounts->session($tfJar['chief-phone']) === null && $tfAccounts->session($tfJar['chief']) !== null, 'every session opened without it ends; this page goes on with a new one');
$stored = $tfDb->query("SELECT code_hash FROM recovery_codes WHERE user = 'chief'")->fetchAll(PDO::FETCH_COLUMN);
check(count($stored) === 10 && !in_array(str_replace('-', '', $codes[0]), $stored, true) && in_array(hash('sha256', str_replace('-', '', $codes[0])), $stored, true), 'only the recovery codes\' hashes are kept');
[$status, , $body] = $tfReq('GET', '/api/ping', null, 'chief');
check($status === 200 && $body['ok'] === true && $body['account']['name'] === 'chief', 'set up, the editor opens');
check(!isset($body['account']['secondFactor']), 'set up, nothing advised');
// The same people where it is optional: chief, who set it up, is not advised; pen, who has not, is.
$optSa = new Standalone($tfAccounts, $tfApi, $tfDb, $packages, $tfSite, ['http://127.0.0.1:8770'], null, $tfNow);
$tfReq('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-12'], 'pen');
$optPing = static fn (string $as): array => json_decode($optSa->handle('GET', '/api/ping', '', ['host' => $host, 'cookie' => 'wge-session=' . ($tfJar[$as] ?? '')])[2], true);
check(($optPing('chief')['account']['name'] ?? null) === 'chief' && !isset($optPing('chief')['account']['secondFactor']) && ($optPing('pen')['account']['secondFactor'] ?? null) === 'suggested', 'where it is optional: advised only to one who has not set it up');
$tfReq('POST', '/api/logout', [], 'pen');
$optSa = null;

$signIn = static fn (array $with, string $as = 'chief'): array => $tfReq('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1'] + $with, $as);
$tfReq('POST', '/api/logout', [], 'chief');
[$status, $headers, $body] = $signIn([]);
check($status === 401 && $body['reason'] === 'code-needed' && !isset($headers['Set-Cookie']), 'the right password asks for the code, and gives no session');
[$status, , $body] = $tfReq('POST', '/api/login', ['name' => 'chief', 'password' => 'wrong-password-1', 'code' => $code($secret, 1)], 'chief');
check($status === 401 && $body['reason'] === 'login-failed', 'a wrong password says only that, whatever the code');
[$status, , $body] = $signIn(['code' => $code($secret)]);
check($status === 401 && $body['reason'] === 'code-failed', 'the code that confirmed it is not taken again (the same time step)');
$tfClock += 30_000;
[$status, , $body] = $signIn(['code' => $code($secret)]);
check($status === 200 && !isset($body['enroll']) && isset($tfJar['chief']), 'the next code signs in');
$tfReq('POST', '/api/logout', [], 'chief');
[$status, , $body] = $signIn(['code' => $code($secret)]);
[$olderStatus] = $signIn(['code' => $code($secret, -1)]);
check($status === 401 && $body['reason'] === 'code-failed' && $olderStatus === 401, 'a code taken once is not taken again (seen over a shoulder), nor an older one');
$tfClock += 30_000;
$next = $code($secret, 1);
[$status] = $signIn(['code' => ' ' . substr($next, 0, 3) . ' ' . substr($next, 3)]);
check($status === 200, 'the code of the step after is taken too (a phone\'s clock may run ahead), typed with spaces');
$tfReq('POST', '/api/logout', [], 'chief');
$tfClock += 120_000;
[$aheadStatus] = $signIn(['code' => $code($secret, 2)]);
[$behindStatus] = $signIn(['code' => $code($secret, -2)]);
check($aheadStatus === 401 && $behindStatus === 401, 'but not two steps away, either side (a minute off)');
$tfClock += 900_000;
$signIn(['code' => $code($secret)]);
$tfReq('POST', '/api/logout', [], 'chief');
[$status] = $signIn(['code' => strtoupper($codes[0])]);
check($status === 200 && $tfAccounts->secondFactorState('chief')['codesLeft'] === 9, 'a recovery code signs in, typed in capitals too, and is used up');
$tfReq('POST', '/api/logout', [], 'chief');
[$status, , $body] = $signIn(['code' => $codes[0]]);
check($status === 401 && $body['reason'] === 'code-failed', 'a recovery code works once');
// Guessing codes counts against the limit as guessing passwords does; asking for the code does not.
for ($i = 0; $i < 8; $i++) {
    [$status, , $body] = $signIn([]);
}
check($status === 401 && $body['reason'] === 'code-needed', 'asking for the code with the right password counts for nothing');
for ($i = 0; $i < 3; $i++) {
    $signIn(['code' => $wrongCode($secret)]);
}
$signIn([]);
$signIn(['code' => $wrongCode($secret)]);
[$status, , $body] = $signIn(['code' => $code($secret)]);
check($status === 429 && $body['reason'] === 'throttled', 'five wrong codes (the right password between them clears nothing): then even the right code waits');
$tfClock += 900_000;
[$status] = $signIn(['code' => $code($secret)]);
check($status === 200, 'after the window, the right code signs in');
$tfLog = (string) file_get_contents($tfAudit);
check(substr_count($tfLog, '"actor":"chief","path":"/api/login","status":401') >= 10 && str_contains($tfLog, '"actor":"","path":"/api/login","status":401'), 'past the password, asking for the code and wrong codes are recorded under the name; a wrong password without it');

[$status, , $body] = $tfReq('POST', '/api/account/second-factor/recovery-codes', ['password' => 'not-the-password'], 'chief');
check($status === 409 && $body['reason'] === 'wrong-password', 'new recovery codes need the password');
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/recovery-codes', ['password' => 'chief-password-1'], 'chief');
check($status === 409 && $body['reason'] === 'current-code-failed', 'and a code of the one in use (a password alone does not give the codes)');
$tfClock += 30_000;
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/recovery-codes', ['password' => 'chief-password-1', 'current' => $code($secret)], 'chief');
$newCodes = $body['codes'] ?? [];
check($status === 200 && count($newCodes) === 10 && $tfAccounts->secondFactorState('chief')['codesLeft'] === 10, 'new recovery codes, all ten');
$tfReq('POST', '/api/logout', [], 'chief');
[$oldStatus] = $signIn(['code' => $codes[1]]);
[$newStatus] = $signIn(['code' => $newCodes[1]]);
check($oldStatus === 401 && $newStatus === 200, 'the old ones stop working, the new ones work');
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/remove', ['password' => 'chief-password-1'], 'chief');
check($status === 409 && $body['reason'] === 'second-factor-required' && $tfAccounts->hasSecondFactor('chief'), 'where it is required, its owner does not take it off');

// A new phone: the one in use keeps working until the new one is confirmed.
[, , $begun] = $tfReq('POST', '/api/account/second-factor/begin', [], 'chief');
$newSecret = $begun['secret'];
check($tfAccounts->hasSecondFactor('chief') && $newSecret !== $secret, 'setting it up again keeps the one in use until the new one is confirmed');
$tfClock += 30_000;
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'chief-password-1', 'code' => $code($newSecret)], 'chief');
check($status === 409 && $body['reason'] === 'current-code-failed' && $tfAccounts->secondFactorState('chief')['pending'], 'moving it to a new phone needs a code of the one in use too');
[$status] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'chief-password-1', 'code' => $code($newSecret), 'current' => $newCodes[2]], 'chief');
$tfReq('POST', '/api/logout', [], 'chief');
$tfClock += 30_000;
[$oldStatus] = $signIn(['code' => $code($secret)]);
[$newStatus] = $signIn(['code' => $code($newSecret)]);
check($status === 200 && $oldStatus === 401 && $newStatus === 200, 'with a recovery code as the code in use, it is confirmed: the new phone\'s codes work and the old one\'s do not');
$secret = $newSecret;

// One's own sessions.
$tfClock += 30_000;
$signIn(['code' => $code($secret)], 'chief-phone');
[$status, , $body] = $tfReq('GET', '/api/account', null, 'chief');
$others = array_values(array_filter($body['sessions'] ?? [], static fn (array $s): bool => !$s['current']));
check($status === 200 && count($body['sessions']) === 2 && count($others) === 1 && preg_match('/^[0-9a-f]{16}$/D', $others[0]['id']) === 1 && !str_contains(json_encode($body), $tfJar['chief-phone']) && !str_contains(json_encode($body), hash('sha256', $tfJar['chief-phone'])), 'one\'s sessions are listed by an id that is neither the token nor its whole hash');
[$status, , $body] = $tfReq('POST', '/api/account/sessions/' . substr(hash('sha256', $tfJar['chief']), 0, 16) . '/end', [], 'chief');
check($status === 409 && $body['reason'] === 'current-session', 'this one ends by signing out, not from the list');
[$status] = $tfReq('POST', '/api/account/sessions/' . $others[0]['id'] . '/end', [], 'chief');
[$phoneStatus] = $tfReq('GET', '/api/ping', null, 'chief-phone');
check($status === 200 && $phoneStatus === 401, 'another one ends from the list');
[$status, , $body] = $tfReq('POST', '/api/account/sessions/' . $others[0]['id'] . '/end', [], 'chief');
check($status === 404 && $body['reason'] === 'no-session', 'once only');
$tfClock += 30_000;
$signIn(['code' => $code($secret)], 'chief-phone');
$tfClock += 30_000;
$signIn(['code' => $code($secret)], 'chief-tablet');
[$status] = $tfReq('POST', '/api/account/sessions/end-others', [], 'chief');
check($status === 400 && $tfAccounts->session($tfJar['chief-phone']) !== null, 'ending all the others needs to be said ("all": true)');
[$status, , $body] = $tfReq('POST', '/api/account/sessions/end-others', ['all' => true], 'chief');
check($status === 200 && $body['ended'] === 2 && $tfAccounts->session($tfJar['chief-phone']) === null && $tfAccounts->session($tfJar['chief-tablet']) === null && $tfAccounts->session($tfJar['chief']) !== null, 'ほかの端末をすべてログアウト ends the others, not this one');

// Someone who lost the phone and the codes: an admin takes it off.
$enroll = static function (string $who, string $password) use ($tfReq, $code): string {
    $tfReq('POST', '/api/login', ['name' => $who, 'password' => $password], $who);
    $begun = $tfReq('POST', '/api/account/second-factor/begin', [], $who)[2];
    $tfReq('POST', '/api/account/second-factor/confirm', ['password' => $password, 'code' => $code($begun['secret'])], $who);
    return $begun['secret'];
};
$enroll('deputy', 'deputy-password-1');
$deputyId = substr(hash('sha256', $tfJar['deputy']), 0, 16);
[, , $body] = $tfReq('GET', '/api/account', null, 'chief');
[$status, , $ended] = $tfReq('POST', "/api/account/sessions/{$deputyId}/end", [], 'chief');
check(!in_array($deputyId, array_column($body['sessions'], 'id'), true) && $status === 404 && $ended['reason'] === 'no-session' && $tfAccounts->session($tfJar['deputy']) !== null, 'someone else\'s sessions are neither listed nor ended from one\'s own list');
[$status, , $body] = $tfReq('GET', '/api/users', null, 'chief');
check($status === 200 && array_column($body['users'], 'secondFactor', 'name') === ['chief' => true, 'deputy' => true, 'pen' => false], 'admins see who has it set up');
[$status] = $tfReq('POST', '/api/users/deputy/second-factor', [], 'chief');
check($status === 400 && $tfAccounts->hasSecondFactor('deputy'), 'taking it off needs "reset": true');
[$status, , $body] = $tfReq('POST', '/api/users/deputy/second-factor', ['reset' => true], 'chief');
check($status === 403 && $body['reason'] === 'reauth' && $tfAccounts->hasSecondFactor('deputy'), 'and the admin to confirm who they are first');
[$status, , $body] = $tfReq('POST', '/api/account/reauth', ['password' => 'chief-password-1'], 'chief');
check($status === 409 && $body['reason'] === 'current-code-failed', 'someone with the second step confirms with its code too');
$tfClock += 30_000;
[$status] = $tfReq('POST', '/api/account/reauth', ['password' => 'chief-password-1', 'current' => $code($secret)], 'chief');
[$roleStatus] = $tfReq('POST', '/api/users/pen/role', ['role' => 'editor'], 'chief');
check($status === 200 && $roleStatus === 200, 'confirmed with the password and the code; making someone an editor needs no confirming');
[$status, , $body] = $tfReq('POST', '/api/users/chief/second-factor', ['reset' => true], 'chief');
check($status === 409 && $body['reason'] === 'self', 'not one\'s own (that is one\'s own page, with the password)');
[$status] = $tfReq('POST', '/api/users/deputy/second-factor', ['reset' => true], 'chief');
check($status === 200 && !$tfAccounts->hasSecondFactor('deputy') && $tfAccounts->session($tfJar['deputy']) === null, 'an admin takes someone\'s off, and their sessions end');
[$status, , $body] = $tfReq('POST', '/api/login', ['name' => 'deputy', 'password' => 'deputy-password-1'], 'deputy');
check($status === 200 && ($body['enroll'] ?? null) === true, 'they sign in with the password, to set it up again');
[$status, , $body] = $tfReq('POST', '/api/users/nobody/second-factor', ['reset' => true], 'chief');
check($status === 404 && $body['reason'] === 'no-user', 'no one of that name');
$tfClock += Accounts::REAUTH_MS;
[$status, , $body] = $tfReq('POST', '/api/users/pen/role', ['role' => 'admin'], 'chief');
[$writerStatus] = $tfReq('POST', '/api/users/pen/role', ['role' => 'writer'], 'chief');
check($status === 403 && $body['reason'] === 'reauth' && $writerStatus === 200, 'ten minutes later it is closed again: making an admin needs confirming, a writer does not');

// The only admin lost both, on a server with no command line: the operator's file (§10.6).
file_put_contents($tfReset, "\xEF\xBB\xBFChief\r\nno one\r\n");
$tfReq('GET', '/editor/');
check($tfAccounts->hasSecondFactor('chief') && is_file($tfReset), 'a file just written is left for a few seconds (it may be being written)');
touch($tfReset, time() - 10);
$tfReq('GET', '/editor/');
check(!$tfAccounts->hasSecondFactor('chief') && !is_file($tfReset) && $tfAccounts->session($tfJar['chief']) === null && str_contains((string) file_get_contents($tfAudit), '"actor":"#operator","path":"/api/users/chief/second-factor","status":200'), 'the operator\'s file takes it off (written with a BOM and CRLF), goes, and is recorded');
$secret = $enroll('chief', 'chief-password-1');
file_put_contents($tfReset, "chief\n");
touch($tfReset, 1_700_000_000);
check($tfAccounts->resetFromFile($tfReset) === ['chief'], 'a file written again is acted on again');
$secret = $enroll('chief', 'chief-password-1');
file_put_contents($tfReset, "chief\n");
touch($tfReset, 1_700_000_000);
check($tfAccounts->resetFromFile($tfReset) === [] && $tfAccounts->hasSecondFactor('chief') && !is_file($tfReset), 'one left in place (the same content and time) is not acted on again');
file_put_contents($tfReset, 'chief' . str_repeat("\n", 4100));
touch($tfReset, time() - 10);
check($tfAccounts->resetFromFile($tfReset) === [] && $tfAccounts->hasSecondFactor('chief'), 'a file over 4096 bytes is not read');
file_put_contents($tfReset, "Not A Name\n../chief\n");
touch($tfReset, time() - 20);
check($tfAccounts->resetFromFile($tfReset) === [] && $tfAccounts->hasSecondFactor('chief') && !is_file($tfReset), 'lines that are no one\'s name take nothing off');

// Where it is optional (the operator's choice): the password alone signs in fully, and one may take it off.
$opSa = new Standalone($tfAccounts, $tfApi, $tfDb, $packages, $tfSite, ['http://127.0.0.1:8770'], null, $tfNow);
$opHeaders = $json + ['host' => $host, 'origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'];
[$status, , $out] = $opSa->handle('POST', '/api/login', json_encode(['name' => 'pen', 'password' => 'pen-password-12']), $opHeaders);
check($status === 200 && !isset(json_decode($out, true)['enroll']), 'where it is optional, the password alone signs in fully');
[$status, , $out] = $opSa->handle('POST', '/api/login', json_encode(['name' => 'chief', 'password' => 'chief-password-1']), $opHeaders);
check($status === 401 && json_decode($out, true)['reason'] === 'code-needed', 'and someone who set it up still needs the code');
$tfClock += 30_000;
[$status, $headers] = $opSa->handle('POST', '/api/login', json_encode(['name' => 'chief', 'password' => 'chief-password-1', 'code' => $code($secret)]), $opHeaders);
preg_match('/^wge-session=([^;]*)/', $headers['Set-Cookie'] ?? '', $m);
$opCookie = ['cookie' => 'wge-session=' . ($m[1] ?? '')];
[$status, , $out] = $opSa->handle('POST', '/api/account/second-factor/remove', json_encode(['password' => 'chief-password-1']), $opHeaders + $opCookie);
check($status === 409 && json_decode($out, true)['reason'] === 'current-code-failed' && $tfAccounts->hasSecondFactor('chief'), 'one may take one\'s own off there, but not with the password alone');
$tfClock += 30_000;
[$status, , $out] = $opSa->handle('POST', '/api/account/second-factor/remove', json_encode(['password' => 'chief-password-1', 'current' => $code($secret)]), $opHeaders + $opCookie);
check($status === 200 && !$tfAccounts->hasSecondFactor('chief'), 'with the password and a code it is taken off');
[$status, , $out] = $opSa->handle('POST', '/api/account/second-factor/recovery-codes', json_encode(['password' => 'chief-password-1']), $opHeaders + $opCookie);
check($status === 409 && json_decode($out, true)['reason'] === 'no-second-factor', 'no recovery codes for someone without it');

// The first admin from the screen, where it is required: the page is told the second step comes next.
$tfPass = $tfSite . '-first-admin.txt';
file_put_contents($tfPass, 'a passphrase that is long enough');
$suDb = TestDb::open('sqlite::memory:');
$suSa = new Standalone(new Accounts($suDb, $tfNow, hashOptions: $cheap), new Api($suDb, $tfSite, $format, $renderer, $tfNow, hosts: [$host]), $suDb, $packages, $tfSite, ['http://127.0.0.1:8770'], null, $tfNow, passphraseFile: $tfPass, siteHtaccess: false, secondFactorRequired: true);
[$status, $headers, $out] = $suSa->handle('POST', '/api/setup', json_encode(['passphrase' => 'a passphrase that is long enough', 'name' => 'first', 'password' => 'first-password-1']), $opHeaders);
preg_match('/^wge-session=([^;]*)/', $headers['Set-Cookie'] ?? '', $m);
[$pingStatus, , $ping] = $suSa->handle('GET', '/api/ping', '', ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')]);
check($status === 200 && (json_decode($out, true)['enroll'] ?? null) === true && $pingStatus === 403 && json_decode($ping, true)['reason'] === 'enroll', 'the first admin made from the screen sets the second step up before anything else');
// Every way, for someone signed in where it is required but without it: only "open" and "signed-in" pass.
$tfReq('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-12'], 'pen');
foreach ($ways as [$method, $path, $need]) {
    if ($path === '/api/account/sessions/end-others') {
        continue;
    }
    [$status, , $reply] = $tfReq($method, $path, $method === 'POST' ? [] : null, 'pen');
    $gated = $status === 403 && is_array($reply) && ($reply['reason'] ?? null) === 'enroll';
    // Ping is open, and its own answer says what comes first.
    if ($path === '/api/ping') {
        check($gated && ($reply['account']['name'] ?? null) === 'pen', 'ping before the second step is set up: 403 enroll, with who');
        continue;
    }
    check(in_array($need, ['open', 'signed-in'], true) ? !$gated && $status !== 401 : $gated, "{$method} {$path} before the second step is set up: " . ($need === 'open' || $need === 'signed-in' ? 'passes' : '403 enroll') . " ({$status})");
}
check(isset($tfJar['pen']), 'going through the table ended no session');

// Answers of setting it up: nothing begun, begun too long ago, a recovery code, bad codes.
$tfDb->exec("UPDATE second_factors SET pending = NULL, pending_at = NULL WHERE user = 'pen'");
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => '123456'], 'pen');
check($status === 409 && $body['reason'] === 'no-pending', 'confirming nothing begun');
$tfReq('POST', '/api/account/second-factor/begin', [], 'pen');
$tfClock += 16 * 60_000;
$penSecret = $tfReq('POST', '/api/account/second-factor/begin', [], 'pen')[2]['secret'];
$tfDb->exec("UPDATE second_factors SET pending_at = pending_at - 960000 WHERE user = 'pen'");
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => $code($penSecret)], 'pen');
check($status === 409 && $body['reason'] === 'no-pending', 'a secret begun more than 15 minutes ago is not confirmed');
$penSecret = $tfReq('POST', '/api/account/second-factor/begin', [], 'pen')[2]['secret'];
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => 'abcde-fghij'], 'pen');
check($status === 401 && $body['reason'] === 'code-failed', 'a recovery code\'s shape does not confirm it');
[$status] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => str_repeat('1', 65)], 'pen');
[$status2] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => 123456], 'pen');
[$status3] = $tfReq('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-12', 'code' => ['123456']]);
check($status === 400 && $status2 === 400 && $status3 === 400, 'a code over 64 characters, or not text, is a bad request');
for ($i = 0; $i < 5; $i++) {
    [$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'not-pen-password', 'code' => $code($penSecret)], 'pen');
}
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => $code($penSecret)], 'pen');
check($status === 429 && $body['reason'] === 'throttled', 'wrong passwords while setting it up are counted as at signing in');
$tfClock += 900_000;

// A session opened in a race with setting it up (password only, written after) is no session.
$penToken = $tfJar['pen'];
$penSecret = $tfReq('POST', '/api/account/second-factor/begin', [], 'pen')[2]['secret'];
$tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => $code($penSecret)], 'pen');
check($tfAccounts->hasSecondFactor('pen') && $tfAccounts->session($penToken) === null, 'setting it up ends the sessions opened before');
$late = str_repeat('L', 43);
$tfDb->prepare('INSERT INTO sessions (token_hash, user, created_at, seen_at) VALUES (?, ?, ?, ?)')->execute([hash('sha256', $late), 'pen', $tfClock, $tfClock]);
check($tfAccounts->session($late) === null && $tfDb->query("SELECT COUNT(*) FROM sessions WHERE token_hash = '" . hash('sha256', $late) . "'")->fetchColumn() === 0, 'one written after it, without the code, is no session (and goes)');
$tfDb->prepare('INSERT INTO sessions (token_hash, user, created_at, seen_at) VALUES (?, ?, ?, ?)')->execute([hash('sha256', $late), 'pen', $tfClock, $tfClock]);
$changed = $tfAccounts->changePassword('pen', 'pen-password-12', 'pen-password-123', '', $late);
check(!$changed['ok'] && $changed['reason'] === 'current-code-failed', 'changing one\'s password needs a code of the second step too');
$tfClock += 30_000;
$changed = $tfAccounts->changePassword('pen', 'pen-password-12', 'pen-password-123', '', $late, $code($penSecret));
check($changed['ok'] && $tfAccounts->session($changed['token']) === null, 'nor does changing the password from such a session make one that passed');
$tfClock += 30_000;
$tfReq('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-123', 'code' => $code($penSecret)], 'pen');
$tfClock += 30_000;
[$status, , $body] = $tfReq('POST', '/api/account/password', ['current' => 'pen-password-123', 'password' => 'pen-password-12', 'code' => $code($penSecret)], 'pen');
check($status === 200 && $tfAccounts->session($tfJar['pen']) !== null, 'from one that passed (over HTTP, with the code), the new session passed too');

// Moving it with a recovery code as the code in use: a mistyped new code does not use that up.
$penCodes = $tfAccounts->newRecoveryCodes('pen', 'pen-password-12', $code($penSecret, 1))['codes'] ?? [];
$moved = $tfReq('POST', '/api/account/second-factor/begin', [], 'pen')[2]['secret'];
[$status, , $body] = $tfReq('POST', '/api/account/second-factor/confirm', ['password' => 'pen-password-12', 'code' => $wrongCode($moved), 'current' => $penCodes[5]], 'pen');
check($status === 401 && $body['reason'] === 'code-failed' && $tfAccounts->secondFactorState('pen')['codesLeft'] === 10, 'a mistyped new code fails before the code in use is taken (the recovery code is kept)');
$tfDb->exec("UPDATE second_factors SET pending = NULL, pending_at = NULL WHERE user = 'pen'");

// Wrong codes in a row: after ten, the app's codes are not taken; a recovery code is, and clears it.
$tfReq('POST', '/api/logout', [], 'pen');
$penIn = static fn (string $with): array => $tfReq('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-12', 'code' => $with], 'pen');
for ($i = 1; $i <= 10; $i++) {
    [$status, , $body] = $penIn($wrongCode($penSecret));
    if ($i % 4 === 0) {
        $tfClock += 900_000;
    }
}
check($status === 423 && $body['reason'] === 'code-locked', 'the tenth wrong code in a row stops the app\'s codes (the limit only slowed them)');
$tfClock += 30_000;
[$status, , $body] = $penIn($code($penSecret));
check($status === 423 && $body['reason'] === 'code-locked', 'then even the right code from the app is not taken');
[$status] = $penIn($penCodes[0]);
$missed = $tfAccounts->secondFactorState('pen')['missed'];
$tfReq('POST', '/api/logout', [], 'pen');
$tfClock += 30_000;
[$after] = $penIn($code($penSecret));
check(count($penCodes) === 10 && $status === 200 && $after === 200, 'a recovery code still signs in, and clears the count');
check($missed === 11 && $tfAccounts->secondFactorState('pen')['missed'] === 0, 'the wrong codes before a right one are kept for the person\'s page (11 here), until the next right one');

// The address for the QR code stays short enough for it.
$short = Standalone::otpauth('chief', 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'cms.example.com');
$long = Standalone::otpauth(str_repeat('n', 32), 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', str_repeat('h', 60) . '.example.com:8443');
check($short['issuer'] === 'WebGenEngine (cms.example.com)' && $long['issuer'] === 'WebGenEngine' && strlen($long['uri']) <= 213, 'the QR code\'s address names the host, unless that makes it too long for the QR code');

removeTree($tfSite);
@unlink($tfAudit);
@unlink($tfPass);
@unlink($tfReset);
$tfSa = $opSa = $suSa = $tfApi = $tfAccounts = $tfDb = $suDb = null;

// ------------------------------------------------- part 16: the site's settings, theme and data types from the screen (site-settings.md)

// A site on its own in a folder of its own, opened from its files at each request as the entry opens it
// (SiteAdmin::open); $ssOperator is what settings.php (or the environment) says, by key of SiteAdmin::KEYS.
$ssOperator = [];
// The point (rebuild, write, lock) where the screen's change fails, for the tests that stop one; null: none.
$ssFail = null;
$ssPng = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$ssMake = static function (string $dir, ?Limits $limits = null) use (&$ssOperator, &$ssFail, $packages, $format, $now, $cheap, $pw, $json, $host): \Closure {
    mkdir($dir . '/site', 0775, true);
    $db = TestDb::open('sqlite:' . $dir . '/wge.sqlite');
    $accounts = new Accounts($db, $now, hashOptions: $cheap);
    $accounts->addUser('admin', 'admin', $pw['admin']);
    $accounts->addUser('editor', 'editor', $pw['editor']);
    $operator = static function (string $key) use (&$ssOperator): string {
        return $ssOperator[$key] ?? '';
    };
    $schedules = new Schedules($db);
    $cron = new Cron($db, $dir);
    $backups = new Backups($db, $dir, $dir . '/site', settingsFile: SiteAdmin::FILE);
    $origins = ['http://127.0.0.1:8770'];
    $open = static function () use ($packages, $dir, $db, $format, $operator, $origins, $host, $schedules, $cron, $backups): array|string {
        $screen = SiteAdmin::readScreen($dir . '/' . SiteAdmin::FILE);
        return is_string($screen) ? $screen : SiteAdmin::open($packages, $dir, $dir . '/site', 'http://127.0.0.1:8771/', $db, $format, SiteAdmin::merged($operator, $screen), $origins, '', [$host], $schedules, $cron, $backups);
    };
    $hook = static function (string $point) use (&$ssFail): void {
        if ($ssFail === $point) {
            throw new \RuntimeException('the test stops it at ' . $point);
        }
    };
    $jar = [];
    return static function (string $method, string $target, mixed $body = null, string $as = 'admin') use ($open, $accounts, $db, $packages, $dir, $origins, $operator, $now, &$jar, $json, $host, $pw, $hook, $limits): array {
        $opened = $open();
        if (is_string($opened)) {
            return [503, [], $opened];
        }
        // As the entry makes it: the theme with the design applied, theme.json's own fonts let in too.
        $sa = new Standalone($accounts, $opened['api'], $db, $packages, $dir . '/site', $origins, null, $now, copySamples: $opened['copySamples'], theme: $opened['design']->live() === null ? $opened['theme'] : $opened['design']->theme(), forms: $opened['forms'], siteAdmin: new SiteAdmin($dir, $operator, $open, $db, $packages . '/source', $hook), fontThemes: [$opened['theme']], limits: $limits);
        if (!isset($jar[$as])) {
            [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $pw[$as]]), ['host' => $host] + $json);
            preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
            $jar[$as] = $m[1] ?? '';
        }
        $h = ['host' => $host, 'cookie' => 'wge-session=' . $jar[$as]] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
        [$status, $headers, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
        return [$status, $headers, str_starts_with($headers['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
    };
};
$ssDir = $site . '-screen';
$ssSite = $ssDir . '/site';
$ss = $ssMake($ssDir);
// The operator's font.stylesheet (theme.json) is let in by the editor's policy (standalone.md §7.1), and
// still once a design sets every font from Google's: the theme with it applied has none of the operator's,
// but the design screen shows the theme's own fonts (design.md), so the entry gives theme.json's too.
$fontsDir = $site . '-screen-fonts';
mkdir($fontsDir, 0775, true);
$opTheme = json_decode((string) file_get_contents($packages . '/source/theme.default.json'), true);
$opTheme['font']['stylesheet'] = 'https://use.typekit.net/abc.css';
file_put_contents($fontsDir . '/theme.json', json_encode($opTheme, JSON_UNESCAPED_SLASHES));
$fontsSs = $ssMake($fontsDir);
[, $beforeDesign] = $fontsSs('GET', '/editor/');
$fontsSs('POST', '/api/design/draft', ['design' => ['fonts' => ['body' => 'noto-sans-jp', 'heading' => 'zen-maru-gothic']], 'baseRevision' => 0]);
[$designed] = $fontsSs('POST', '/api/design/publish', ['revision' => 1]);
[, $afterDesign, $applied] = $fontsSs('GET', '/source/theme.json');
$opPolicy = ["style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://use.typekit.net", "font-src 'self' https:"];
$policyIn = static fn (array $h): array => [$sourceOf($h['Content-Security-Policy'] ?? '', 'style-src'), $sourceOf($h['Content-Security-Policy'] ?? '', 'font-src')];
check($policyIn($beforeDesign) === $opPolicy && $designed === 200 && !str_contains(json_encode($applied), 'typekit') && $policyIn($afterDesign) === $opPolicy,
    'the operator\'s stylesheet host is let in, before a design and with one that leaves it out of the theme: ' . json_encode([$policyIn($beforeDesign), $designed, $policyIn($afterDesign)]));
$fontsSs = null;

// Opened without the site's address, the forms are off and why is kept for their ways' 404
// (Standalone::formsOffReply; classic-theme-import.md §3.12, 5); with it, none.
$foDir = $site . '-forms-off';
mkdir($foDir . '/site', 0775, true);
$foDb = PageStore::openDatabase('sqlite:' . $foDir . '/wge.sqlite');
$foOpen = static fn (?string $url): array|string => SiteAdmin::open($packages, $foDir, $foDir . '/site', $url, $foDb, $format, SiteAdmin::merged(static fn (string $k): string => '', []), ['http://127.0.0.1:8770'], '', [$host], new Schedules($foDb), new Cron($foDb, $foDir), new Backups($foDb, $foDir, $foDir . '/site', settingsFile: SiteAdmin::FILE));
$foOff = $foOpen(null);
$foOn = $foOpen('http://127.0.0.1:8771/');
check(is_array($foOff) && $foOff['forms'] === null && $foOff['formsOff'] === 'no-site-url' && is_array($foOn) && $foOn['forms'] !== null && $foOn['formsOff'] === null, 'without the site\'s address the forms are off, and said why; with it, on');
$foOff = $foOn = $foDb = null;

// Just set up: no kind, every kind may be chosen.
[$status, , $body] = $ss('GET', '/api/settings');
check($status === 200 && $body['kind'] === 'none' && $body['kinds'] === ['site', 'blog', 'site-blog'] && $body['fixed'] === [] && $body['hash'] === null && $body['firstTime'] === true && $body['published'] === false && $body['settings']['name'] === '' && count($body['settings']) === 12 && $body['settings']['timeZone'] === '' && $body['settings']['verification'] === '' && $body['settings']['analytics'] === '' && $body['settings']['tagManager'] === '' && $body['analyticsAllowed'] === false, 'a site just set up: no kind yet, any may be chosen, the first time (Search Console\'s token and Google Analytics too, analytics.md): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('GET', '/api/settings', null, 'editor');
check($status === 403 && $body['need'] === 'admin', 'an editor does not see the site\'s settings');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶']]);
check($status === 400 && !is_file($ssDir . '/site.json'), 'without the hash read, nothing is written');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'color' => 'red'], 'expectedHash' => null]);
check($status === 422 && $body['reason'] === 'site-settings' && $body['key'] === 'color', 'a key it does not know is refused');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'icon' => 'img/icon.png'], 'expectedHash' => null]);
check($status === 422 && $body['key'] === 'icon' && !is_file($ssDir . '/site.json'), 'a value is checked as an edition\'s is (Editions::checkSettings), and nothing is written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'langs' => 'ja,fr'], 'expectedHash' => null]);
check($status === 422 && $body['key'] === 'langs', 'languages other than ja and en are refused');
// Values the kind does not use now are checked too (2026-12-09): the operator's file may give a name
// or languages later, and a site whose settings are wrong is not served then.
foreach (['langs' => 'ja,fr', 'nameEn' => "a\nb", 'nameJa' => str_repeat('長', 121), 'icon' => 'javascript:alert(1)', 'image' => 'img/x.png', 'pageType' => 'video'] as $k => $v) {
    [$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記', $k => $v], 'expectedHash' => null]);
    check($status === 422 && $body['key'] === $k && !is_file($ssDir . '/site.json'), "a blog alone: {$k}, which it does not use, is checked too, and nothing is written (" . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'nameJa' => "x\ny"], 'expectedHash' => null]);
check($status === 422 && $body['key'] === 'nameJa' && !is_file($ssDir . '/site.json'), 'a site in one language: a name in another is checked too');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => ' 合成の喫茶 ', 'blogTitle' => '', 'langs' => ''], 'expectedHash' => null]);
$written = (string) @file_get_contents($ssDir . '/site.json');
check($status === 200 && $body['kind'] === 'site' && $body['settings']['name'] === '合成の喫茶' && $body['rewrote'] === 0 && $body['hash'] === hash('sha256', $written) && json_decode($written, true) === ['name' => '合成の喫茶'], 'a site of pages is chosen: site.json keeps the screen\'s values only: ' . $written);
check((scandir($ssSite) ?: []) === ['.', '..'], 'choosing it writes nothing in the site\'s folder');
// The saves that write every published page again (installer.md §16.1, 2026-12-13): where the record
// says a short time limit that cannot be extended, their answer says the rewrite may stop halfway.
$tlDir = $site . '-screen-time';
$tl = $ssMake($tlDir, new Limits($tlDir . '/' . Limits::FILE));
$tlRecord = static fn (bool $extend): string => json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'time' => ['limit' => 30, 'extend' => $extend], 'memory' => ['limit' => -1, 'raise' => null]]);
file_put_contents($tlDir . '/' . Limits::FILE, $tlRecord(false));
[$status, , $body] = $tl('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'color' => 'red'], 'expectedHash' => null]);
check($status === 422 && !isset($body['timeLimit']), 'a save refused: nothing said of the time');
[$status, , $body] = $tl('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
check($status === 200 && ($body['timeLimit']['seconds'] ?? null) === 30 && str_contains((string) ($body['timeLimit']['note'] ?? ''), '30 秒') && str_contains((string) ($body['timeLimit']['note'] ?? ''), '途中で止まる') && $body['kind'] === 'site',
    'a short time limit that cannot be extended: the save\'s answer says the pages\' rewrite may stop halfway: ' . json_encode($body['timeLimit'] ?? null, JSON_UNESCAPED_UNICODE));
[, , $body] = $tl('GET', '/api/settings');
[$status, , $body] = $tl('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶店'], 'expectedHash' => $body['hash']]);
check($status === 200 && ($body['timeLimit']['seconds'] ?? null) === 30, 'each save says it');
// (A record is read once a request, as the entry makes Limits for each: a new one for the next.)
$tlDir2 = $site . '-screen-time-2';
$tl2 = $ssMake($tlDir2, new Limits($tlDir2 . '/' . Limits::FILE));
file_put_contents($tlDir2 . '/' . Limits::FILE, $tlRecord(true));
[$status, , $body] = $tl2('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
check($status === 200 && !isset($body['timeLimit']), 'one that can be extended: nothing said');
$tl = null;
[$status, , $body] = $ss('GET', '/api/ping');
check($status === 200 && $body['site'] === true && $body['siteName'] === '合成の喫茶' && !isset($body['blog']), 'the next request serves a site of pages, with no settings.php');
[, , $body] = $ss('GET', '/api/settings');
check($body['firstTime'] === false && $body['kind'] === 'site' && $body['kinds'] === ['site', 'blog', 'site-blog'] && $body['published'] === false, 'nothing published yet: the kind may still change');
$hash = $body['hash'];

// The theme and the types of a site with nothing published: checked and written, nothing in the site's folder yet.
[$status, , $body] = $ss('GET', '/api/theme');
check($status === 200 && $body['theme'] === null && $body['hash'] === null && is_array($body['default']['color'] ?? null), 'the theme: none yet, and the default one');
$theme = $body['default'];
$theme['color']['primary'] = '#8a2be2';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $theme, 'expectedHash' => null]);
check($status === 200 && $body['rewrote'] === 0 && is_file($ssDir . '/theme.json') && (scandir($ssSite) ?: []) === ['.', '..'], 'a theme is written; with nothing published, nothing in the site\'s folder');
$themeHash = $body['hash'];
$bad = $theme;
$bad['color']['primary'] = 'url(x)';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $bad, 'expectedHash' => $themeHash]);
check($status === 422 && $body['reason'] === 'theme-invalid' && $body['key'] === 'color.primary', 'a theme is checked as the renderer checks it: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// A heading's size (rendering.md §4.1) goes into the stylesheet as it is written: only a size is taken.
$bad = $theme;
$bad['fontSize']['h1'] = '2rem;}body{display:none';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $bad, 'expectedHash' => $themeHash]);
check($status === 422 && $body['reason'] === 'theme-invalid' && $body['key'] === 'fontSize.h1' && hash_file('sha256', $ssDir . '/theme.json') === $themeHash, 'a heading\'s size with CSS after it is refused, the theme as it was: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$bad = $theme;
$bad['font']['stylesheet'] = 'https://fonts.googleapis.com/css2?family=Noto+Sans+JP&display=swap';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $bad, 'expectedHash' => $themeHash]);
check($status === 422 && $body['reason'] === 'theme-stylesheet', 'where fonts are loaded from is not changed here (the design screen chooses it): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $theme, 'expectedHash' => null]);
check($status === 409 && $body['reason'] === 'theme-changed' && $body['hash'] === $themeHash, 'a theme read before another\'s change is refused');
[$status, , $body] = $ss('GET', '/api/types');
check($status === 200 && $body['types'] === null && $body['pluginTypes'] === [], 'the data types: none yet');
$decl = ['version' => 1, 'types' => [['id' => 'sponsors', 'label' => '協賛', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]];
[$status, , $body] = $ss('POST', '/api/types', ['types' => $decl, 'expectedHash' => null, 'dryRun' => true]);
check($status === 200 && $body['affected'] === [] && !is_file($ssDir . '/types.json'), 'a dry run writes nothing');
check(!array_key_exists('dataPages', $body), 'with no page of a data- id, the dry run names none');
// A first declaration keeps the ids of data- for things: the pages of such ids are no longer opened
// (data.md §7). The dry run says which, so that the import of WordPress's data types asks first
// (wp-plugin-data.md §9.12; the review of D3c, low-1).
[$status] = $ss('POST', '/api/pages/data-old/load', ['initialSource' => "<Text>前からあるページ</Text>\n"]);
[$s2, , $body] = $ss('POST', '/api/types', ['types' => $decl, 'expectedHash' => null, 'dryRun' => true]);
check($status === 200 && $s2 === 200 && ($body['dataPages']['count'] ?? null) === 1 && ($body['dataPages']['pages'][0]['id'] ?? null) === 'data-old' && is_string($body['dataPages']['pages'][0]['title'] ?? null) && !is_file($ssDir . '/types.json'), 'a first declaration: the dry run names the pages of data- ids it would close: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$s3, , $body] = $ss('POST', '/api/types', ['types' => null, 'expectedHash' => null, 'dryRun' => true]);
check($s3 === 200 && !array_key_exists('dataPages', $body), 'no declaration: none named');
[$s4] = $ss('POST', '/api/pages/data-old/delete', []);
[, , $body] = $ss('POST', '/api/types', ['types' => $decl, 'expectedHash' => null, 'dryRun' => true]);
check($s4 === 200 && !array_key_exists('dataPages', $body), 'a page deleted (in the trash) is not named');
[$status, , $body] = $ss('POST', '/api/types', ['types' => ['version' => 2, 'types' => []], 'expectedHash' => null]);
check($status === 422 && $body['reason'] === 'types-invalid', 'types are checked as they are read');
[$status, , $body] = $ss('POST', '/api/types', ['types' => $decl, 'expectedHash' => null]);
check($status === 200 && is_file($ssDir . '/types.json'), 'types are written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, , $body] = $ss('GET', '/api/ping');
check(($body['types'][0]['id'] ?? null) === 'sponsors', 'and the editor is told of them at the next request');

// Published: the kind stays, but for a blog added to a site with no page without its path.
$ss('POST', '/api/pages/top/load', ['initialSource' => $page]);
[$status] = $ss('POST', '/api/pages/top/publish', ['revision' => 0]);
$top = (string) @file_get_contents($ssSite . '/index.html');
check($status === 200 && str_contains($top, '合成の喫茶') && str_contains((string) @file_get_contents($ssSite . '/style.css'), '#8a2be2'), 'the first page is published with the site\'s name and the theme chosen');
[, , $body] = $ss('GET', '/api/settings');
check($body['published'] === true && $body['kinds'] === ['site', 'site-blog'], 'once published, only a blog may be added: ' . json_encode($body['kinds']));
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['blogTitle' => 'お知らせ'], 'expectedHash' => $hash]);
check($status === 422 && $body['key'] === 'name' && str_contains($body['message'], '一度公開した') && json_decode((string) file_get_contents($ssDir . '/site.json'), true) === ['name' => '合成の喫茶'], 'a published site does not become a blog alone (its addresses would move)');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
check($status === 409 && $body['reason'] === 'settings-changed' && $body['hash'] === $hash, 'settings read before another\'s change are refused');
[, , $sent] = $ss('POST', '/api/media', ['data' => base64_encode($ssPng)]);
$icon = '/media/' . basename((string) ($sent['src'] ?? ''));
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'icon' => $icon, 'blogTitle' => 'お知らせ'], 'expectedHash' => $hash]);
check($status === 200 && $body['kind'] === 'site-blog' && $body['rewrote'] >= 1 && str_contains((string) file_get_contents($ssSite . '/index.html'), 'href="' . substr($icon, 1) . '"') && is_file($ssSite . '/blog/index.html'), 'a blog added and an icon sent from the screen: the published pages are written again with them: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$hash = $body['hash'];
// The site's name changed on the screen: every published page is written again, titled with it
// (rendering.md §5.2); then put back.
$titleIn = static fn (string $path): ?string => preg_match('#<title>([^<]*)</title>#', (string) @file_get_contents($ssSite . '/' . $path), $m) === 1 ? $m[1] : null;
$named = [$titleIn('index.html'), $titleIn('blog/index.html')];
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶店', 'icon' => $icon, 'blogTitle' => 'お知らせ'], 'expectedHash' => $hash]);
$renamed = [$titleIn('index.html'), $titleIn('blog/index.html')];
[$status2, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'icon' => $icon, 'blogTitle' => 'お知らせ'], 'expectedHash' => $body['hash'] ?? null]);
check($status === 200 && $status2 === 200 && $named === ['合成の喫茶', 'お知らせ – 合成の喫茶'] && $renamed === ['合成の喫茶店', 'お知らせ – 合成の喫茶店'] && [$titleIn('index.html'), $titleIn('blog/index.html')] === $named, 'the site\'s name changed on the screen: the published pages are written again, titled with it: ' . json_encode([$named, $renamed], JSON_UNESCAPED_UNICODE));
$hash = $body['hash'];
// Another theme, the one before kept in history/.
$theme['color']['primary'] = '#2b6cb0';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $theme, 'expectedHash' => $themeHash]);
check($status === 200 && $body['rewrote'] >= 1 && str_contains((string) file_get_contents($ssSite . '/style.css'), '#2b6cb0') && count(glob($ssDir . '/history/theme-*.json') ?: []) === 1, 'a new theme writes the published pages again, the one before kept in history/');

// The theme's versions before, listed and one put back (site-settings.md §6; v1's D4): as a save is, the
// theme now kept first (so going back is a version too), every published page written again.
$themeHash = $body['hash'];
[$status, , $body] = $ss('GET', '/api/theme/history');
$kept = $body['versions'][0] ?? [];
check($status === 200 && count($body['versions'] ?? []) === 1 && ($kept['theme']['color']['primary'] ?? null) === '#8a2be2' && $kept['current'] === false && is_int($kept['at'])
    && preg_match('/^theme-\d{8}-\d{6}(?:-\d+)?\.json$/D', (string) ($kept['name'] ?? '')) === 1 && $body['hash'] === $themeHash && $body['kept'] === 20,
    'the versions before, the newest first: each one\'s theme, when it was replaced, and whether it is the theme now: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// Names only as kept() makes them, read in history/ alone; the hash as read; a past version checked as a theme sent is.
foreach (['../theme.json', 'theme.json', 'history/' . $kept['name'], $kept['name'] . '/../../site.json', 'theme-20261212-000000.json/', '', 7] as $name) {
    [$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $name, 'expectedHash' => $themeHash]);
    check($status === 400 && $body['reason'] === 'bad-request', 'a name not of a version kept is refused before anything: ' . json_encode($name));
}
[$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => 'theme-20000101-000000.json', 'expectedHash' => $themeHash]);
check($status === 404 && $body['reason'] === 'version-unknown', 'a version not kept (gone, or never): 404');
[$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $kept['name'], 'expectedHash' => str_repeat('0', 64)]);
check($status === 409 && $body['reason'] === 'theme-changed' && $body['hash'] === $themeHash && str_contains((string) file_get_contents($ssSite . '/style.css'), '#2b6cb0'), 'read before another\'s change: refused, nothing changed');
[$status] = $ss('POST', '/api/theme/restore', ['name' => $kept['name']]);
check($status === 400, 'the hash read is needed');
// Put there by hand (or by a version of before): not a theme, one that loads its fonts from elsewhere, a link out of the folder.
$bad = $theme;
$bad['color']['primary'] = 'url(x)';
file_put_contents($ssDir . '/history/theme-20000102-000000.json', json_encode($bad));
file_put_contents($ssDir . '/history/theme-20000103-000000.json', '{"color": ');
$other = $theme;
$other['font']['stylesheet'] = 'https://fonts.googleapis.com/css2?family=Noto+Sans+JP&display=swap';
file_put_contents($ssDir . '/history/theme-20000104-000000.json', json_encode($other));
$linked = @symlink($ssDir . '/site.json', $ssDir . '/history/theme-20000105-000000.json');
[, , $body] = $ss('GET', '/api/theme/history');
$names = array_column($body['versions'], 'name');
$broken = array_values(array_filter($body['versions'], static fn (array $v): bool => $v['name'] === 'theme-20000103-000000.json'))[0] ?? [];
check($names[0] === $kept['name'] && in_array('theme-20000102-000000.json', $names, true) && !in_array('theme-20000105-000000.json', $names, true) && $broken['theme'] === null && is_string($broken['problem'] ?? null),
    'one put there by hand is listed (one that cannot be read said so); a link is not: ' . json_encode($names));
foreach ([['theme-20000102-000000.json', 422, 'theme-invalid'], ['theme-20000103-000000.json', 422, 'theme-invalid'], ['theme-20000104-000000.json', 422, 'theme-stylesheet']] + ($linked ? [3 => ['theme-20000105-000000.json', 404, 'version-unknown']] : []) as [$name, $code, $reason]) {
    [$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $name, 'expectedHash' => $themeHash]);
    check($status === $code && $body['reason'] === $reason && hash_file('sha256', $ssDir . '/theme.json') === $themeHash, "{$name}: {$code} {$reason}, nothing changed: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
foreach (['02', '03', '04', '05'] as $n) {
    @unlink($ssDir . "/history/theme-200001{$n}-000000.json");
}
// Put back: the pages written with it; the theme now kept, and the version put back now the theme.
[$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $kept['name'], 'expectedHash' => $themeHash]);
check($status === 200 && $body['restored'] === $kept['name'] && $body['rewrote'] >= 1 && $body['hash'] === $kept['hash'] && hash_file('sha256', $ssDir . '/theme.json') === $kept['hash']
    && ($body['theme']['color']['primary'] ?? null) === '#8a2be2' && str_contains((string) file_get_contents($ssSite . '/style.css'), '#8a2be2'),
    'a version put back: the theme as it was, every published page written again: ' . json_encode(array_diff_key($body, ['theme' => 1]), JSON_UNESCAPED_UNICODE));
[, , $body] = $ss('GET', '/api/theme/history');
$back = array_values(array_filter($body['versions'], static fn (array $v): bool => ($v['theme']['color']['primary'] ?? null) === '#2b6cb0'))[0] ?? null;
check(count($body['versions']) === 2 && $back !== null && ($body['versions'][1]['current'] ?? null) === true, 'going back is a version too: the theme before it is kept, the one put back is the theme now: ' . json_encode(array_column($body['versions'], 'name')));
[$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $back['name'], 'expectedHash' => $kept['hash']]);
check($status === 200 && str_contains((string) file_get_contents($ssSite . '/style.css'), '#2b6cb0'), 'and can be gone back from');
$themeHash = $body['hash'];

// The review of #196 (lows). A request that throws is said here as what it threw.
$ssTry = static function (string $method, string $target, mixed $body = null) use (&$ss): array {
    try {
        return $ss($method, $target, $body);
    } catch (\Throwable $e) {
        return [get_class($e), [], ['message' => $e->getMessage()]];
    }
};
[, , $body] = $ss('GET', '/api/theme/history');
$names = array_column($body['versions'], 'name');
// Low 1: the theme now cannot be kept (here history/ is a file; the folder full alike, below): a save or a
// version put back is refused as storage, in JSON, the theme as it was, nothing half kept.
rename($ssDir . '/history', $ssDir . '/history.kept');
file_put_contents($ssDir . '/history', 'not a folder');
$other = $theme;
$other['color']['primary'] = '#a0522d';
[$s1, , $b1] = $ssTry('POST', '/api/theme', ['theme' => $other, 'expectedHash' => $themeHash]);
[$s2, , $b2] = $ssTry('POST', '/api/theme/restore', ['name' => $names[0], 'expectedHash' => $themeHash]);
unlink($ssDir . '/history');
rename($ssDir . '/history.kept', $ssDir . '/history');
// (With no history/ folder there is no version to put back: 404. Putting one back where it cannot keep the theme now is tried below, the folder full.)
check($s1 === 500 && ($b1['reason'] ?? null) === 'storage' && $s2 === 404 && hash_file('sha256', $ssDir . '/theme.json') === $themeHash && str_contains((string) file_get_contents($ssSite . '/style.css'), '#2b6cb0'),
    'the theme now not kept: a save is refused as storage, in JSON, the theme as it was: ' . json_encode([$s1, $b1, $s2, $b2], JSON_UNESCAPED_UNICODE));
// Low 3: a version too large to be one (a theme is a few kilobytes) is not read: listed as not readable, not put back.
file_put_contents($ssDir . '/history/theme-20000106-000000.json', '{"x":"' . str_repeat('a', 70_000) . '"}');
[, , $body] = $ss('GET', '/api/theme/history');
$large = array_values(array_filter($body['versions'], static fn (array $v): bool => $v['name'] === 'theme-20000106-000000.json'))[0] ?? [];
[$status, , $refused] = $ss('POST', '/api/theme/restore', ['name' => 'theme-20000106-000000.json', 'expectedHash' => $themeHash]);
check(array_key_exists('theme', $large) && $large['theme'] === null && is_string($large['problem'] ?? null) && $large['hash'] === null && $status === 422 && $refused['reason'] === 'theme-invalid' && hash_file('sha256', $ssDir . '/theme.json') === $themeHash,
    'a version over the size a theme has: not read (listed so), not put back: ' . json_encode([$large['problem'] ?? null, $status, $refused['reason'] ?? null]));
unlink($ssDir . '/history/theme-20000106-000000.json');
// Low 2: a file of the site not written (here style.css a folder; the folder full alike): the answer says
// which, and every published page is left to write again (cron, or the editors' requests) once it can be.
$css = (string) file_get_contents($ssSite . '/style.css');
unlink($ssSite . '/style.css');
mkdir($ssSite . '/style.css/in', 0775, true);
[$s1, , $b1] = $ss('POST', '/api/theme', ['theme' => $other, 'expectedHash' => $themeHash]);
[$s2, , $b2] = $ss('POST', '/api/theme/restore', ['name' => $names[0], 'expectedHash' => $b1['hash'] ?? null]);
$queued = json_decode((string) @file_get_contents($ssDir . '/rewrite.json'), true);
check($s1 === 200 && ($b1['unsaved'] ?? null) === ['style.css'] && ($b1['later'] ?? null) === true && $s2 === 200 && ($b2['unsaved'] ?? null) === ['style.css'] && ($b2['later'] ?? null) === true
    && ($queued['queue']['why'] ?? null) === 'unsaved' && in_array('@prepare', $queued['queue']['left'] ?? [], true),
    'a file of the site not written: said (unsaved), every published page left to write again: ' . json_encode([$s1, $b1['unsaved'] ?? null, $b1['later'] ?? null, $s2, $b2['unsaved'] ?? null, $queued['queue']['why'] ?? null], JSON_UNESCAPED_UNICODE));
removeTree($ssSite . '/style.css');
[$status, , $body] = $ss('POST', '/api/theme/restore', ['name' => $names[0], 'expectedHash' => $b2['hash'] ?? null]);
check($status === 200 && !isset($body['unsaved']) && str_contains((string) file_get_contents($ssSite . '/style.css'), '#8a2be2'), 'written again once it can be: nothing said');
foreach (['', '.lock', '.step'] as $end) {
    @unlink($ssDir . '/rewrite.json' . $end);
}
$themeHash = $body['hash'];
unset($css);
// Low 1 with the data folder full (a small tmpfs at /small2, where the run has one; elsewhere, as CI, not tried):
// no version left empty or half written, the theme as it was, nothing beside it.
if (is_dir('/small2') && is_writable('/small2')) {
    $fullDir = '/small2/theme-' . bin2hex(random_bytes(3));
    $ssFull = $ssMake($fullDir);
    $ssFull('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶'], 'expectedHash' => null]);
    [, , $t] = $ssFull('GET', '/api/theme');
    $t1 = $t['default'];
    $t1['color']['primary'] = '#112233';
    [, , $r1] = $ssFull('POST', '/api/theme', ['theme' => $t1, 'expectedHash' => null]);
    $ssFull('POST', '/api/pages/top/load', ['initialSource' => $page]);
    $ssFull('POST', '/api/pages/top/publish', ['revision' => 0]);
    $t1['color']['primary'] = '#445566';
    [, , $r2] = $ssFull('POST', '/api/theme', ['theme' => $t1, 'expectedHash' => $r1['hash'] ?? null]);
    [, , $h] = $ssFull('GET', '/api/theme/history');
    $fill = fopen('/small2/filler-' . basename($fullDir), 'w');
    while (@fwrite($fill, str_repeat('x', 4096)) === 4096) {
    }
    fclose($fill);
    try {
        [$status, , $body] = $ssFull('POST', '/api/theme/restore', ['name' => $h['versions'][0]['name'] ?? '', 'expectedHash' => $r2['hash'] ?? null]);
    } catch (\Throwable $e) {
        [$status, $body] = [get_class($e), ['message' => $e->getMessage()]];
    }
    $empty = array_values(array_filter(scandir($fullDir . '/history') ?: [], static fn (string $n): bool => is_file("{$fullDir}/history/{$n}") && filesize("{$fullDir}/history/{$n}") === 0));
    $hidden = array_values(array_filter(scandir($fullDir) ?: [], static fn (string $n): bool => str_starts_with($n, '.theme.json')));
    check($status === 500 && ($body['reason'] ?? null) === 'storage' && $empty === [] && $hidden === [] && hash_file('sha256', $fullDir . '/theme.json') === ($r2['hash'] ?? ''),
        'the data folder full: refused as storage, no version left empty, the theme as it was: ' . json_encode([$status, $body, $empty, $hidden], JSON_UNESCAPED_UNICODE));
    unlink('/small2/filler-' . basename($fullDir));
    $ssFull = null;
    removeTree($fullDir);
}

// A later version's keys in theme.json (updates.md §11): the screen is given the theme without them and
// told of them (unused); a save keeps them in the file as they were, and they never reach the pages. A
// theme sent with a key this version does not know is refused, as before.
$themeBefore = (string) file_get_contents($ssDir . '/theme.json');
$withLater = json_decode($themeBefore, true);
$withLater['fontSize']['h9'] = '2rem';
$withLater['shadow'] = ['card' => '0 1px 2px #0003'];
file_put_contents($ssDir . '/theme.json', json_encode($withLater, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
[$status, , $body] = $ss('GET', '/api/theme');
check($status === 200 && !isset($body['theme']['fontSize']['h9']) && !isset($body['theme']['shadow']) && ($body['unused'] ?? null) === ['fontSize.h9', 'shadow'] && $body['hash'] === hash_file('sha256', $ssDir . '/theme.json'),
    'the screen is given the theme without the keys this version does not know, and told of them: ' . json_encode($body['unused'] ?? null));
$edited = $body['theme'];
$edited['color']['primary'] = '#3a7d44';
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => $edited, 'expectedHash' => $body['hash']]);
$saved = json_decode((string) file_get_contents($ssDir . '/theme.json'), true);
$css = (string) file_get_contents($ssSite . '/style.css');
check($status === 200 && ($saved['color']['primary'] ?? null) === '#3a7d44' && ($saved['fontSize']['h9'] ?? null) === '2rem' && ($saved['shadow'] ?? null) === ['card' => '0 1px 2px #0003']
    && $body['hash'] === hash_file('sha256', $ssDir . '/theme.json') && str_contains($css, '#3a7d44') && !str_contains($css, 'font-size-h9') && !str_contains($css, '#0003'),
    'a save keeps them in the file as they were; the pages are written without them: ' . json_encode([$status, $saved['fontSize'] ?? null], JSON_UNESCAPED_UNICODE));
$sent = $edited;
$sent['fontSize']['h9'] = '2rem';
[$status, , $refused] = $ss('POST', '/api/theme', ['theme' => $sent, 'expectedHash' => $body['hash']]);
check($status === 422 && $refused['reason'] === 'theme-invalid' && $refused['key'] === 'fontSize.h9', 'a theme sent with a key this version does not know is refused, as before');
// The version before (kept by the save, the later keys in it) is put back as it was: checked without
// them, as the entries read it.
[, , $history] = $ss('GET', '/api/theme/history');
$version = $history['versions'][0] ?? [];
$versionBytes = (string) @file_get_contents($ssDir . '/history/' . ($version['name'] ?? '-'));
[$status, , $put] = $ss('POST', '/api/theme/restore', ['name' => $version['name'] ?? '', 'expectedHash' => $body['hash']]);
$css = (string) file_get_contents($ssSite . '/style.css');
check($status === 200 && str_contains($versionBytes, '"h9"') && (string) file_get_contents($ssDir . '/theme.json') === $versionBytes && !str_contains($css, '#3a7d44') && !str_contains($css, 'font-size-h9'),
    'a version with the later keys is put back as it was, the pages written without them: ' . json_encode([$status, $put['reason'] ?? null, $put['message'] ?? null], JSON_UNESCAPED_UNICODE));
$body = $put;
// As it was, for what follows (the pages are as with it: the same keys this version knows).
[$status, , $body] = $ss('POST', '/api/theme', ['theme' => json_decode($themeBefore, true), 'expectedHash' => $body['hash']]);
file_put_contents($ssDir . '/theme.json', $themeBefore);
check($status === 200, 'the theme put back');
$themeHash = hash('sha256', $themeBefore);
unset($css, $saved, $sent, $edited, $refused, $withLater, $themeBefore);

// The data types' versions before, listed and one put back (site-settings.md §6.2; v1's D4, the latter
// half): as the theme's are, the types now kept first, every published page written again; the things
// themselves never touched.
$typesFile = $ssDir . '/types.json';
$typesHash = hash_file('sha256', $typesFile);
$ssEntry = static fn (array $fields): string => json_encode(['v' => 1, 'fields' => (object) $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$decl2 = $decl;
$decl2['types'][0]['fields'][] = ['name' => 'url', 'label' => 'サイト', 'type' => 'url'];
$decl2['types'][] = ['id' => 'stalls', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
[$status, , $body] = $ss('POST', '/api/types', ['types' => $decl2, 'expectedHash' => $typesHash]);
[$s1] = $ss('POST', '/api/pages/data-sponsors-a/load', ['initialSource' => $ssEntry(['name' => '合成の商店']), 'create' => true]);
[$s2] = $ss('POST', '/api/pages/data-stalls-b/load', ['initialSource' => $ssEntry(['name' => '合成の屋台']), 'create' => true]);
check($status === 200 && $s1 === 200 && $s2 === 200 && count(glob($ssDir . '/history/types-*.json') ?: []) === 1, 'types changed, the ones before kept in history/; things of each type: ' . json_encode([$status, $s1, $s2, $body], JSON_UNESCAPED_UNICODE));
$typesHash = $body['hash'] ?? '';
[$status, , $body] = $ss('GET', '/api/types/history');
$kept = $body['versions'][0] ?? [];
check($status === 200 && count($body['versions'] ?? []) === 1 && ($kept['summary'] ?? null) === [['id' => 'sponsors', 'label' => '協賛', 'fields' => 1]] && ($kept['current'] ?? null) === false && is_int($kept['at'] ?? null)
    && preg_match('/^types-\d{8}-\d{6}(?:-\d+)?\.json$/D', (string) ($kept['name'] ?? '')) === 1 && ($kept['hash'] ?? null) === hash_file('sha256', $ssDir . '/history/' . ($kept['name'] ?? '-')) && !array_key_exists('types', $kept)
    && ($body['hash'] ?? null) === $typesHash && ($body['kept'] ?? null) === 20,
    'the types\' versions before, the newest first: each one\'s summary (not the whole), when it was replaced, its hash, whether it is the types now: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// Names only as keep() makes them; read in history/ alone, never a path made of what was sent.
foreach (['../types.json', 'types.json', 'history/' . ($kept['name'] ?? ''), ($kept['name'] ?? '') . '/../../site.json', '..%2Ftypes.json', ($kept['name'] ?? '') . '%2F..%2F..%2Fsite.json', '%2e%2e/types.json',
    'types-20261212-000000.json/', 'theme-20261212-000000.json', 'rules-20261212-000000.json', '', 7, null] as $name) {
    [$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $name, 'expectedHash' => $typesHash]);
    [$s2] = $ss('POST', '/api/types/restore', ['name' => $name, 'expectedHash' => $typesHash, 'dryRun' => true]);
    check($status === 400 && ($body['reason'] ?? null) === 'bad-request' && $s2 === 400 && hash_file('sha256', $typesFile) === $typesHash, 'a name not of a types version is refused before anything: ' . json_encode($name));
}
// Of the form, but not in history/: never kept, in another folder (the data folder, a backup's), a link out of history/.
file_put_contents($ssDir . '/types-20000101-000001.json', json_encode($decl));
@mkdir($ssDir . '/backups/x/data/history', 0775, true);
file_put_contents($ssDir . '/backups/x/data/history/types-20000101-000002.json', json_encode($decl));
$linked = @symlink($typesFile, $ssDir . '/history/types-20000101-000003.json');
[, , $body] = $ss('GET', '/api/types/history');
check(array_column($body['versions'] ?? [], 'name') === [$kept['name'] ?? ''], 'only the versions of history/ are listed (no link, nothing of another folder): ' . json_encode(array_column($body['versions'] ?? [], 'name')));
foreach (array_merge(['types-20000101-000000.json', 'types-20000101-000001.json', 'types-20000101-000002.json'], $linked ? ['types-20000101-000003.json'] : []) as $name) {
    [$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $name, 'expectedHash' => $typesHash]);
    check($status === 404 && ($body['reason'] ?? null) === 'version-unknown' && hash_file('sha256', $typesFile) === $typesHash, "{$name} not of history/: 404, nothing changed");
}
@unlink($ssDir . '/types-20000101-000001.json');
@unlink($ssDir . '/history/types-20000101-000003.json');
removeTree($ssDir . '/backups/x');
// The hash read: needed, and as now (a dry run too); dryRun is a truth value.
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => str_repeat('0', 64)]);
[$s2, , $b2] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => null, 'dryRun' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'types-changed' && ($body['hash'] ?? null) === $typesHash && $s2 === 409 && ($b2['reason'] ?? null) === 'types-changed' && hash_file('sha256', $typesFile) === $typesHash,
    'read before another\'s change (or the look of it): 409 with the hash now, nothing changed: ' . json_encode([$body, $b2], JSON_UNESCAPED_UNICODE));
[$status] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '']);
[$s2] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash, 'dryRun' => 'yes']);
check($status === 400 && $s2 === 400, 'the hash read is needed; dryRun is true or false');
// dryRun: null is no truth value either: refused, not taken as without it (the review of #304: it put the
// version back); a save's alike.
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash, 'dryRun' => null]);
[$s2, , $b2] = $ss('POST', '/api/types', ['types' => $decl, 'expectedHash' => $typesHash, 'dryRun' => null]);
check($status === 400 && ($body['reason'] ?? null) === 'bad-request' && $s2 === 400 && ($b2['reason'] ?? null) === 'bad-request' && hash_file('sha256', $typesFile) === $typesHash && count(glob($ssDir . '/history/types-*.json') ?: []) === 1,
    'dryRun: null is refused (400), neither put back nor saved: ' . json_encode([$status, $body['reason'] ?? null, $s2, $b2['reason'] ?? null]));
// Only admins: an editor is refused at the gate (the table of ways, above, asks as a writer and without
// signing in too; the writer's password is another by now).
[$status, , $body] = $ss('GET', '/api/types/history', null, 'editor');
[$s2, , $b2] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash], 'editor');
check($status === 403 && ($body['need'] ?? null) === 'admin' && $s2 === 403 && ($b2['need'] ?? null) === 'admin' && hash_file('sha256', $typesFile) === $typesHash, "an editor neither lists nor puts back the types' versions");
// The look: nothing written; the version's declaration, and what the things would be with it.
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 200 && ($body['types'] ?? null) === $decl && ($body['affected'] ?? null) === [['type' => 'stalls', 'label' => '出展', 'reason' => 'removed', 'items' => 1, 'ids' => ['data-stalls-b']]]
    && !isset($body['restored']) && !isset($body['dataPages']) && hash_file('sha256', $typesFile) === $typesHash && count(glob($ssDir . '/history/types-*.json') ?: []) === 1,
    'the look of a version put back: its declaration and the things it leaves out, nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// Put there by hand: larger than a version may be, not of the form now, not JSON, not an object.
file_put_contents($ssDir . '/history/types-20000103-000000.json', '{"version":1,"types":[],"x":"' . str_repeat('a', 1_048_576) . '"}');
file_put_contents($ssDir . '/history/types-20000104-000000.json', json_encode(['version' => 2, 'types' => []]));
file_put_contents($ssDir . '/history/types-20000105-000000.json', '{"version": ');
file_put_contents($ssDir . '/history/types-20000106-000000.json', '[]');
$noName = $decl;
unset($noName['types'][0]['label']);
file_put_contents($ssDir . '/history/types-20000107-000000.json', json_encode($noName));
[, , $body] = $ss('GET', '/api/types/history');
$byName = array_column($body['versions'] ?? [], null, 'name');
$large = $byName['types-20000103-000000.json'] ?? [];
check(array_key_exists('summary', $large) && $large['summary'] === null && $large['hash'] === null && str_contains((string) ($large['problem'] ?? ''), '1024 KB')
    && array_key_exists('summary', $byName['types-20000105-000000.json'] ?? []) && $byName['types-20000105-000000.json']['summary'] === null && is_string($byName['types-20000105-000000.json']['problem'] ?? null)
    && array_key_exists('summary', $byName['types-20000106-000000.json'] ?? []) && $byName['types-20000106-000000.json']['summary'] === null && is_string($byName['types-20000106-000000.json']['problem'] ?? null),
    'one too large is not read (listed so); one that cannot be read is listed with why: ' . json_encode(array_map(static fn (array $v): array => array_diff_key($v, ['at' => 1]), $byName), JSON_UNESCAPED_UNICODE));
foreach (['types-20000103-000000.json', 'types-20000104-000000.json', 'types-20000105-000000.json', 'types-20000106-000000.json', 'types-20000107-000000.json'] as $name) {
    [$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $name, 'expectedHash' => $typesHash]);
    [$s2, , $b2] = $ss('POST', '/api/types/restore', ['name' => $name, 'expectedHash' => $typesHash, 'dryRun' => true]);
    check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && $s2 === 422 && ($b2['reason'] ?? null) === 'types-invalid' && hash_file('sha256', $typesFile) === $typesHash && count(glob($ssDir . '/history/types-*.json') ?: []) === 6,
        "{$name}: 422 types-invalid (the look too), nothing changed: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
foreach (['03', '04', '05', '06', '07'] as $n) {
    @unlink($ssDir . "/history/types-200001{$n}-000000.json");
}
// The review of #304. Kept with no spaces (by hand), within 1 MB, but over it as types.json is written
// (SiteFiles::encode, as a save measures it): not put back, the look neither (types.json was 2 MB). And
// one of more types than a declaration may have: listed with no summary (95,000 types' summaries, of
// three such versions, went over 128 MB), said why; one of 20 is summed up.
$bigValues = array_map(static fn (int $v): string => 'v' . $v, range(0, 49));
$bigFields = array_merge([['name' => 'name', 'label' => 'N', 'type' => 'text']],
    array_map(static fn (int $n): array => ['name' => 'f' . $n, 'label' => 'F', 'type' => 'choice', 'values' => $bigValues, 'notes' => array_fill_keys($bigValues, 'n')], range(1, 29)));
$bigTypes = array_map(static fn (int $n): array => ['id' => 't' . $n, 'label' => 'T', 'title' => 'name', 'fields' => $bigFields], range(0, 19));
$tight = json_encode(['version' => 1, 'types' => $bigTypes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents($ssDir . '/history/types-20000108-000000.json', $tight);
file_put_contents($ssDir . '/history/types-20000109-000000.json', json_encode(['version' => 1, 'types' => array_map(static fn (int $i): array => ['id' => 'k' . $i], range(1, 21))]));
[, , $body] = $ss('GET', '/api/types/history');
$byName = array_column($body['versions'] ?? [], null, 'name');
$many = $byName['types-20000109-000000.json'] ?? [];
check(array_key_exists('summary', $many) && $many['summary'] === null && str_contains((string) ($many['problem'] ?? ''), '20') && is_string($many['hash'] ?? null)
    && count($byName['types-20000108-000000.json']['summary'] ?? []) === 20,
    'a version of more types than a declaration may have: listed with no summary, said why; one of 20 summed up: ' . json_encode($many, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => 'types-20000108-000000.json', 'expectedHash' => $typesHash]);
[$s2, , $b2] = $ss('POST', '/api/types/restore', ['name' => 'types-20000108-000000.json', 'expectedHash' => $typesHash, 'dryRun' => true]);
check(strlen($tight) <= 1_048_576 && $status === 422 && ($body['reason'] ?? null) === 'types-invalid' && $s2 === 422 && ($b2['reason'] ?? null) === 'types-invalid'
    && hash_file('sha256', $typesFile) === $typesHash && count(glob($ssDir . '/history/types-*.json') ?: []) === 3,
    'a version within 1 MB as kept, over it as written: not put back, the look neither, nothing changed: ' . json_encode([strlen($tight), $status, $body['message'] ?? null, $s2], JSON_UNESCAPED_UNICODE));
@unlink($ssDir . '/history/types-20000108-000000.json');
@unlink($ssDir . '/history/types-20000109-000000.json');
unset($bigValues, $bigFields, $bigTypes, $tight, $many);
// A save is held to the same size, so that no version is kept that could not be put back (§6.2.1).
$huge = $decl2;
$huge['types'][0]['label'] = str_repeat('長', 400_000);
[$status, , $body] = $ss('POST', '/api/types', ['types' => $huge, 'expectedHash' => $typesHash]);
[$s2] = $ss('POST', '/api/types', ['types' => $huge, 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && str_contains((string) ($body['message'] ?? ''), '1 MB') && $s2 === 422 && hash_file('sha256', $typesFile) === $typesHash,
    'types larger than 1 MB are not saved: ' . json_encode([$status, mb_substr((string) ($body['message'] ?? ''), 0, 80), $s2], JSON_UNESCAPED_UNICODE));
unset($huge);
// Put back: the types as they were, the pages written again, the types now kept; the things as they were.
// The tables of the things (pages, versions, deleted_pages, schedules, the requests) are the same byte for
// byte before, after and once gone back (§6.2.2: none is touched, the published ones stay published).
[$p1, , $pub1] = $ss('POST', '/api/pages/data-sponsors-a/publish', ['revision' => 0]);
[$p2, , $pub2] = $ss('POST', '/api/pages/data-stalls-b/publish', ['revision' => 0]);
$entryTables = static function () use ($ssDir): array {
    $db = TestDb::open('sqlite:' . $ssDir . '/wge.sqlite');
    $out = [];
    foreach (['pages', 'versions', 'deleted_pages', 'schedules', 'review_requests'] as $table) {
        try {
            $out[$table] = $db->query('SELECT * FROM ' . $table . ' ORDER BY 1, 2')->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            $out[$table] = null;
        }
    }
    return $out;
};
$siteBytes = static function () use ($ssSite): array {
    $out = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($ssSite, \FilesystemIterator::SKIP_DOTS)) as $f) {
        $out[substr((string) $f, strlen($ssSite))] = hash_file('sha256', (string) $f);
    }
    ksort($out);
    return $out;
};
$tablesBefore = $entryTables();
$bytesBefore = $siteBytes();
check($p1 === 200 && $p2 === 200 && in_array('data-stalls-b', array_column($tablesBefore['pages'] ?? [], 'id'), true) && count($bytesBefore) > 0, 'a thing of each type published: ' . json_encode([$p1, $p2]));
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash]);
[, , $ping] = $ss('GET', '/api/ping');
check($status === 200 && ($body['restored'] ?? null) === $kept['name'] && ($body['hash'] ?? null) === $kept['hash'] && hash_file('sha256', $typesFile) === $kept['hash'] && ($body['types'] ?? null) === $decl && ($body['rewrote'] ?? 0) >= 1
    && ($body['affected'][0]['ids'] ?? null) === ['data-stalls-b'] && array_column($ping['types'] ?? [], 'id') === ['sponsors'] && count(glob($ssDir . '/history/types-*.json') ?: []) === 2,
    'a version put back: the types as they were, every published page written again, the types before kept: ' . json_encode(array_diff_key(is_array($body) ? $body : [], ['types' => 1]), JSON_UNESCAPED_UNICODE));
[$gone] = $ss('GET', '/api/pages/data-stalls-b/versions');
[$there] = $ss('GET', '/api/pages/data-sponsors-a/versions');
check($entryTables() === $tablesBefore && $gone === 404 && $there === 200, 'the things untouched (byte for byte); one of the type no more declared is not found while it is so: ' . json_encode([$gone, $there]));
[, , $body] = $ss('GET', '/api/types/history');
$back = $body['versions'][0] ?? [];
check(count($body['versions'] ?? []) === 2 && ($body['versions'][1]['current'] ?? null) === true && array_column($back['summary'] ?? [], 'id') === ['sponsors', 'stalls'] && ($back['hash'] ?? null) === $typesHash,
    'going back is a version too: the types before it kept, the one put back the types now: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $back['name'] ?? '', 'expectedHash' => $kept['hash'] ?? null]);
[$there] = $ss('GET', '/api/pages/data-stalls-b/versions');
$bytesAfter = $siteBytes();
check($status === 200 && hash_file('sha256', $typesFile) === $typesHash && $entryTables() === $tablesBefore && $there === 200 && $bytesAfter === $bytesBefore,
    'and can be gone back from: the types as before, the things untouched and found again, the published files the same bytes: ' . json_encode([$status, $body['reason'] ?? null, $there, array_keys(array_diff_assoc($bytesAfter, $bytesBefore) + array_diff_key($bytesBefore, $bytesAfter))]));
// Into the trash, so that the looks below have the things they make alone (the review of #312: a published
// thing is not deleted, 409 published; it is taken off the site first).
foreach (['data-stalls-b' => $pub2, 'data-sponsors-a' => $pub1] as $id => $pub) {
    [$u] = $ss('POST', '/api/pages/' . $id . '/undo-publish', ['versionId' => $pub['published']['id'] ?? 0, 'unpublish' => true]);
    [$d, , $body] = $ss('POST', '/api/pages/' . $id . '/delete', []);
    check($u === 200 && $d === 200, 'taken off the site, then deleted: ' . $id . ' ' . json_encode([$u, $d, $body]));
}
// What else the types would change (site-settings.md §6.2.3, PR 3). Things that would lack a value
// publishing needs ("incomplete", the save's look too: in the draft, the version published or what is set to
// be published at a time); how many of them are set to be published and would fail at their time
// ("scheduled": a type gone; what is set to be published lacking it); and, in the look of a version alone,
// the lists of the published pages written as empty frames with it ("collections", the first 20 of them and
// how many in all) and the forms' rules left naming what it does not have ("rules"). Only what is new: what
// is so already is said where it is.
$decl3 = $decl2;
$decl3['types'][0]['fields'][1]['required'] = true;
file_put_contents($ssDir . '/history/types-20000110-000000.json', json_encode($decl3, JSON_UNESCAPED_UNICODE));
$soon = (new DateTimeImmutable('+2 days', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d\TH:i');
[$s1] = $ss('POST', '/api/pages/data-sponsors-c/load', ['initialSource' => $ssEntry(['name' => '合成の書店']), 'create' => true]);
[$s2] = $ss('POST', '/api/pages/data-stalls-d/load', ['initialSource' => $ssEntry(['name' => '合成の焼きそば']), 'create' => true]);
$ss('POST', '/api/pages/data-sponsors-e/load', ['initialSource' => $ssEntry([]), 'create' => true]);
[$s3] = $ss('POST', '/api/pages/data-stalls-d/schedule', ['revision' => 0, 'at' => $soon]);
// Set to be published without its address, then the address written in the draft (the review of #312: what
// is set to be published is what fails at its time).
[$s5] = $ss('POST', '/api/pages/data-sponsors-f/load', ['initialSource' => $ssEntry(['name' => '合成の花屋']), 'create' => true]);
[$s6] = $ss('POST', '/api/pages/data-sponsors-f/schedule', ['revision' => 0, 'at' => $soon]);
[$s7] = $ss('POST', '/api/pages/data-sponsors-f/draft', ['source' => $ssEntry(['name' => '合成の花屋', 'url' => 'https://flowers.example/']), 'baseRevision' => 0]);
$ss('POST', '/api/pages/lists/load', ['initialSource' => "<Section>\n" . str_repeat("  <Collection type=\"stalls\" />\n", 21) . "  <Collection type=\"sponsors\" view=\"table\" />\n  <Collection type=\"gone\" />\n</Section>\n", 'meta' => ['title' => '一覧', 'path' => 'lists.html']]);
[$s4, , $listsPub] = $ss('POST', '/api/pages/lists/publish', ['revision' => 0]);
file_put_contents($ssDir . '/rules.json', json_encode(['version' => 1, 'rules' => [
    ['id' => 'stall-apply', 'label' => '出展の申し込み', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stalls', 'map' => ['name' => 'name']]]],
    ['id' => 'sponsor-apply', 'label' => '協賛の申し込み', 'on' => ['form' => 'sponsor'], 'do' => [['action' => 'entry', 'type' => 'sponsors', 'map' => ['name' => 'name', 'url' => 'site', 'nope' => 'x']]]],
    ['id' => 'notice', 'label' => '知らせ', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '申し込み']]],
]], JSON_UNESCAPED_UNICODE));
check([$s1, $s2, $s3, $s4, $s5, $s6, $s7] === [200, 200, 200, 200, 200, 200, 200], 'a thing with no address, one set to be published, one set to be published with no address, a page of lists, rules: ' . json_encode([$s1, $s2, $s3, $s4, $s5, $s6, $s7]));
$incomplete = [['type' => 'sponsors', 'label' => '協賛', 'reason' => 'incomplete', 'items' => 2, 'ids' => ['data-sponsors-c', 'data-sponsors-f'], 'scheduled' => 1]];
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => 'types-20000110-000000.json', 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === $incomplete
    && ($body['collections'] ?? null) === [] && ($body['collectionsTotal'] ?? null) === 0 && ($body['rules'] ?? null) === [] && !array_key_exists('unchecked', $body) && hash_file('sha256', $typesFile) === $typesHash,
    'a version making an item required: the things it would leave without it (not the draft empty already: data-sponsors-e; the one set to be published without it, that would fail at its time), nothing else: ' . json_encode($body['affected'] ?? $body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/types', ['types' => $decl3, 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === $incomplete
    && !array_key_exists('collections', $body) && !array_key_exists('rules', $body) && !array_key_exists('unchecked', $body), 'the save\'s look says them too (the lists and the rules are the version\'s only): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 200 && ($body['affected'] ?? null) === [
    ['type' => 'sponsors', 'label' => '協賛', 'reason' => 'invalid', 'items' => 1, 'ids' => ['data-sponsors-f']],
    ['type' => 'stalls', 'label' => '出展', 'reason' => 'removed', 'items' => 1, 'ids' => ['data-stalls-d'], 'scheduled' => 1],
], 'a version without the type: its things, and how many are set to be published (they would fail); one with a value of an item it has not: ' . json_encode($body['affected'] ?? $body, JSON_UNESCAPED_UNICODE));
check(count($body['collections'] ?? []) === 20 && ($body['collections'][0] ?? null) === ['id' => 'lists', 'title' => '一覧', 'type' => 'stalls', 'reason' => 'type']
    && array_unique(array_column($body['collections'] ?? [], 'type')) === ['stalls'] && ($body['collectionsTotal'] ?? null) === 21 && !array_key_exists('unchecked', $body),
    'the lists it would write as empty frames, the first 20 and how many (not those that are so now: a table the type does not say how, a type there is not): ' . json_encode([$body['collections'][0] ?? null, $body['collectionsTotal'] ?? null], JSON_UNESCAPED_UNICODE));
check(($body['rules'] ?? null) === [
    ['rule' => 0, 'id' => 'stall-apply', 'label' => '出展の申し込み', 'problems' => [['code' => 'no-type', 'message' => 'データの種類「stalls」がありません']]],
    ['rule' => 1, 'id' => 'sponsor-apply', 'label' => '協賛の申し込み', 'problems' => [['code' => 'no-item', 'message' => 'データの種類「協賛」に項目「url」がありません']]],
], 'the rules it would leave naming a type or an item there is not, not what is so now (the item nope) nor of the forms: ' . json_encode($body['rules'] ?? null, JSON_UNESCAPED_UNICODE));
// rules.json that cannot be read: the look says it could not look at the rules.
file_put_contents($ssDir . '/rules.json', '{');
[$status, , $body] = $ss('POST', '/api/types/restore', ['name' => $kept['name'] ?? '', 'expectedHash' => $typesHash, 'dryRun' => true]);
check($status === 200 && ($body['rules'] ?? null) === [] && ($body['unchecked'] ?? null) === ['rules'], 'rules that cannot be read: not looked at, and said so: ' . json_encode(array_diff_key(is_array($body) ? $body : [], ['types' => 1, 'collections' => 1]), JSON_UNESCAPED_UNICODE));
check(hash_file('sha256', $typesFile) === $typesHash, 'the looks write nothing');
unlink($ssDir . '/rules.json');
unlink($ssDir . '/history/types-20000110-000000.json');
[$u] = $ss('POST', '/api/pages/lists/undo-publish', ['versionId' => $listsPub['published']['id'] ?? 0, 'unpublish' => true]);
$deleted = [];
foreach (['lists', 'data-stalls-d', 'data-sponsors-c', 'data-sponsors-e', 'data-sponsors-f'] as $id) {
    [$deleted[$id]] = $ss('POST', '/api/pages/' . $id . '/delete', []);
}
check($u === 200 && array_values(array_unique($deleted)) === [200], 'taken away again: ' . json_encode([$u, $deleted]));
unset($decl3, $soon, $incomplete, $listsPub, $deleted, $pub1, $pub2);

unset($decl2, $kept, $back, $byName, $large, $noName, $tablesBefore, $bytesBefore, $bytesAfter, $entryTables, $siteBytes);

// What settings.php gives comes first, and is shown read only.
$ssOperator = ['name' => '運営者の喫茶'];
[, , $body] = $ss('GET', '/api/settings');
check($body['settings']['name'] === '運営者の喫茶' && $body['fixed'] === ['name'] && $body['kinds'] === ['site-blog'], 'the operator\'s name is the name, read only: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, , $ping] = $ss('GET', '/api/ping');
check($ping['siteName'] === '運営者の喫茶', 'and the site is served with it');
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '画面の名前', 'blogTitle' => 'お知らせ', 'icon' => $icon], 'expectedHash' => $hash]);
check($status === 422 && $body['key'] === 'name' && str_contains($body['message'], 'settings.php'), 'the screen does not change what settings.php gives');
// Sent back as it is (a read-only field's value), the operator's name is not taken as the screen's.
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '運営者の喫茶', 'blogTitle' => 'ニュース', 'icon' => $icon], 'expectedHash' => $hash]);
$kept = json_decode((string) file_get_contents($ssDir . '/site.json'), true);
check($status === 200 && $body['settings']['blogTitle'] === 'ニュース' && $kept === ['name' => '合成の喫茶', 'icon' => $icon, 'blogTitle' => 'ニュース'], 'the rest is changed; what the screen chose for the operator\'s name stays as it was: ' . json_encode($kept, JSON_UNESCAPED_UNICODE));
// A value of settings.php the kind does not use is not the screen's to check: it cannot change it.
$ssOperator = ['name' => '運営者の喫茶', 'nameEn' => "a\nb"];
[$status, , $body] = $ss('POST', '/api/settings', ['settings' => ['name' => '運営者の喫茶', 'blogTitle' => 'ニュース', 'icon' => $icon], 'expectedHash' => $body['hash']]);
check($status === 200 && json_decode((string) file_get_contents($ssDir . '/site.json'), true) === $kept, 'the operator\'s name in a language the site does not have does not stop the screen from saving: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$ssOperator = [];
// A later version's key stays as it was.
file_put_contents($ssDir . '/site.json', json_encode($kept + ['laterKey' => 'x'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
[, , $body] = $ss('GET', '/api/settings');
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'icon' => ''], 'expectedHash' => $body['hash']]);
check($status === 200 && json_decode((string) file_get_contents($ssDir . '/site.json'), true) == ['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'laterKey' => 'x'], 'a key this version does not know is kept; an icon taken away goes');

// The site's settings' versions before (site-settings.md §6.2.6; v1's D4, the latter half): each save keeps
// site.json before it in history/ (site-*.json); listed, and one put back through the checks of a save
// (the kind once published, the operator's values, Editions::checkSettings, the time zone).
$siteFile = $ssDir . '/site.json';
$siteKept = static fn (): array => array_map('basename', glob($ssDir . '/history/site-*.json') ?: []);
[, , $body] = $ss('GET', '/api/settings');
$siteHash = $body['hash'];
[$status, , $body] = $ss('GET', '/api/settings/history');
$versions = $body['versions'] ?? [];
$newest = $versions[0] ?? [];
check($status === 200 && count($versions) >= 5 && count($versions) === count($siteKept()) && ($body['hash'] ?? null) === $siteHash && ($body['kept'] ?? null) === 20
    && preg_match('/^site-\d{8}-\d{6}(?:-\d+)?\.json$/D', (string) ($newest['name'] ?? '')) === 1 && is_int($newest['at'] ?? null) && ($newest['hash'] ?? null) === hash_file('sha256', $ssDir . '/history/' . ($newest['name'] ?? '-'))
    && ($newest['settings'] ?? null) === ['name' => '合成の喫茶', 'icon' => $icon, 'blogTitle' => 'ニュース'] && ($newest['current'] ?? null) === false,
    'each save of the settings kept site.json before it; the versions listed, the newest first: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// The same bytes saved again keep nothing (the review of #311, 低-2): saves of the same settings do not push
// the older versions out of the newest 20.
$keptNow = $siteKept();
[, , $body] = $ss('GET', '/api/settings');
$same = array_filter(['name' => $body['settings']['name'] ?? '', 'blogTitle' => $body['settings']['blogTitle'] ?? '', 'icon' => $body['settings']['icon'] ?? ''], static fn (string $v): bool => $v !== '');
$codes = [];
for ($i = 0; $i < 3; $i++) {
    [$codes[]] = $ss('POST', '/api/settings', ['settings' => $same, 'expectedHash' => $siteHash]);
}
check($codes === [200, 200, 200] && hash_file('sha256', $siteFile) === $siteHash && $siteKept() === $keptNow, 'the same settings saved again: no version kept: ' . json_encode([$codes, $same, count($siteKept()), count($keptNow)], JSON_UNESCAPED_UNICODE));
// A version the same as site.json is not put back (the screen's button cannot be pressed either).
copy($siteFile, $ssDir . '/history/site-20000101-000009.json');
[, , $body] = $ss('GET', '/api/settings/history');
$byName = array_column($body['versions'] ?? [], null, 'name');
check(($byName['site-20000101-000009.json']['current'] ?? null) === true, 'a version the same as now is listed as current');
foreach ([false, true] as $dry) {
    [$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000101-000009.json', 'expectedHash' => $siteHash, 'dryRun' => $dry]);
    check($status === 409 && ($body['reason'] ?? null) === 'version-current' && hash_file('sha256', $siteFile) === $siteHash && count($siteKept()) === count($keptNow) + 1,
        'a version the same as now: 409' . ($dry ? ' (the look too)' : '') . ', nothing kept: ' . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));
}
unlink($ssDir . '/history/site-20000101-000009.json');
unset($keptNow, $same, $codes, $byName);
// Names only as keep() makes them for site.json; read in history/ alone, never a path made of what was sent.
$otherKinds = array_map('basename', array_merge(array_slice(glob($ssDir . '/history/theme-*.json') ?: [], 0, 1), array_slice(glob($ssDir . '/history/types-*.json') ?: [], 0, 1)));
foreach (array_merge(['../site.json', 'site.json', 'history/' . ($newest['name'] ?? ''), ($newest['name'] ?? '') . '/../../types.json', '..%2Fsite.json', ($newest['name'] ?? '') . '%2F..%2F..%2Fsite.json', '%2e%2e/site.json',
    'site-20261212-000000.json/', 'theme-20261212-000000.json', 'types-20261212-000000.json', 'rules-20261212-000000.json', '', 7, null], $otherKinds) as $name) {
    [$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash]);
    [$s2] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash, 'dryRun' => true]);
    check($status === 400 && ($body['reason'] ?? null) === 'bad-request' && $s2 === 400 && hash_file('sha256', $siteFile) === $siteHash, 'a name not of a settings version is refused before anything: ' . json_encode($name));
}
check(count($otherKinds) === 2, 'a theme\'s and a types\' version kept are among the names refused: ' . json_encode($otherKinds));
// Of the form, but not in history/: never kept, in the data folder, a link out of history/.
file_put_contents($ssDir . '/site-20000101-000001.json', '{"name":"合成の喫茶","blogTitle":"ニュース"}');
$linked = @symlink($siteFile, $ssDir . '/history/site-20000101-000003.json');
[, , $body] = $ss('GET', '/api/settings/history');
check(array_column($body['versions'] ?? [], 'name') === array_column($versions, 'name'), 'only the versions of history/ are listed (no link, nothing of another folder): ' . json_encode(array_column($body['versions'] ?? [], 'name')));
foreach (array_merge(['site-20000101-000000.json', 'site-20000101-000001.json'], $linked ? ['site-20000101-000003.json'] : []) as $name) {
    [$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash]);
    [$s2] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash, 'dryRun' => true]);
    check($status === 404 && ($body['reason'] ?? null) === 'version-unknown' && $s2 === 404 && hash_file('sha256', $siteFile) === $siteHash, "{$name} not of history/: 404, nothing changed");
}
@unlink($ssDir . '/site-20000101-000001.json');
@unlink($ssDir . '/history/site-20000101-000003.json');
// The hash read: needed, and as now (the look too); dryRun is a truth value (null too: refused, never put back).
$siteCount = count($siteKept());
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '', 'expectedHash' => str_repeat('0', 64)]);
[$s2, , $b2] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '', 'expectedHash' => null, 'dryRun' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'settings-changed' && ($body['hash'] ?? null) === $siteHash && $s2 === 409 && ($b2['reason'] ?? null) === 'settings-changed' && hash_file('sha256', $siteFile) === $siteHash,
    'read before another\'s change (or the look of it): 409 with the hash now, nothing changed: ' . json_encode([$body, $b2], JSON_UNESCAPED_UNICODE));
[$status] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '']);
[$s2] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '', 'expectedHash' => $siteHash, 'dryRun' => 'yes']);
[$s3, , $b3] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '', 'expectedHash' => $siteHash, 'dryRun' => null]);
check($status === 400 && $s2 === 400 && $s3 === 400 && ($b3['reason'] ?? null) === 'bad-request' && hash_file('sha256', $siteFile) === $siteHash && count($siteKept()) === $siteCount,
    'the hash read is needed; dryRun is true or false (null: 400, not put back): ' . json_encode([$status, $s2, $s3]));
// Only admins: an editor is refused at the gate.
[$status, , $body] = $ss('GET', '/api/settings/history', null, 'editor');
[$s2, , $b2] = $ss('POST', '/api/settings/restore', ['name' => $newest['name'] ?? '', 'expectedHash' => $siteHash], 'editor');
check($status === 403 && ($body['need'] ?? null) === 'admin' && $s2 === 403 && ($b2['need'] ?? null) === 'admin' && hash_file('sha256', $siteFile) === $siteHash, 'an editor neither lists nor puts back the settings\' versions');
// Published: a version of another kind (the addresses of what was published would move) is refused as a save is.
$siteOnly = array_values(array_filter($versions, static fn (array $v): bool => ($v['settings'] ?? null) === ['name' => '合成の喫茶']))[0] ?? [];
file_put_contents($ssDir . '/history/site-20000102-000000.json', json_encode(['blogTitle' => '合成の日記'], JSON_UNESCAPED_UNICODE));
foreach ([[$siteOnly['name'] ?? '-', 'blogTitle'], ['site-20000102-000000.json', 'name']] as [$name, $key]) {
    [$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash]);
    [$s2, , $b2] = $ss('POST', '/api/settings/restore', ['name' => $name, 'expectedHash' => $siteHash, 'dryRun' => true]);
    check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && ($body['key'] ?? null) === $key && str_contains((string) ($body['message'] ?? ''), '一度公開した') && $s2 === 422 && ($b2['key'] ?? null) === $key
        && hash_file('sha256', $siteFile) === $siteHash && count($siteKept()) === $siteCount + 1, "a version of another kind, once published: 422 ({$name}), nothing changed: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
// Put there by hand: not JSON, not an object, a value not a string, a value a save refuses, larger than a version may be, a time zone PHP does not know.
file_put_contents($ssDir . '/history/site-20000103-000000.json', '{"name": ');
file_put_contents($ssDir . '/history/site-20000104-000000.json', '[]');
file_put_contents($ssDir . '/history/site-20000105-000000.json', '{"name": 7}');
file_put_contents($ssDir . '/history/site-20000106-000000.json', json_encode(['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'icon' => 'javascript:alert(1)'], JSON_UNESCAPED_UNICODE));
file_put_contents($ssDir . '/history/site-20000107-000000.json', json_encode(['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'x' => str_repeat('a', 65536)], JSON_UNESCAPED_UNICODE));
file_put_contents($ssDir . '/history/site-20000108-000000.json', json_encode(['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'timeZone' => 'Mars/Base'], JSON_UNESCAPED_UNICODE));
[, , $body] = $ss('GET', '/api/settings/history');
$byName = array_column($body['versions'] ?? [], null, 'name');
$unread = array_map(static fn (string $n): array => [array_key_exists('settings', $byName[$n] ?? []) && $byName[$n]['settings'] === null, is_string($byName[$n]['problem'] ?? null)], ['site-20000103-000000.json', 'site-20000104-000000.json', 'site-20000105-000000.json', 'site-20000107-000000.json']);
check($unread === array_fill(0, 4, [true, true]) && array_key_exists('hash', $byName['site-20000107-000000.json'] ?? []) && $byName['site-20000107-000000.json']['hash'] === null && str_contains((string) ($byName['site-20000107-000000.json']['problem'] ?? ''), '64 KB')
    && ($byName['site-20000106-000000.json']['settings']['icon'] ?? null) === 'javascript:alert(1)',
    'one that cannot be read is listed with why (one too large not read); one read is listed as it is: ' . json_encode(array_map(static fn (array $v): array => array_diff_key($v, ['at' => 1]), $byName), JSON_UNESCAPED_UNICODE));
foreach (['03' => null, '04' => null, '05' => 'name', '06' => 'icon', '07' => null, '08' => 'timeZone'] as $n => $key) {
    [$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => "site-200001{$n}-000000.json", 'expectedHash' => $siteHash]);
    [$s2, , $b2] = $ss('POST', '/api/settings/restore', ['name' => "site-200001{$n}-000000.json", 'expectedHash' => $siteHash, 'dryRun' => true]);
    check($status === 422 && ($body['reason'] ?? null) === 'site-settings' && ($key === null || ($body['key'] ?? null) === $key) && $s2 === 422 && ($b2['reason'] ?? null) === 'site-settings'
        && hash_file('sha256', $siteFile) === $siteHash && count($siteKept()) === $siteCount + 7, "site-200001{$n}: 422 site-settings (the look too), nothing changed: " . json_encode($body, JSON_UNESCAPED_UNICODE));
}
foreach (['02', '03', '04', '05', '06', '07', '08'] as $n) {
    @unlink($ssDir . "/history/site-200001{$n}-000000.json");
}
// The look, and the version put back: the operator's value is never the version's (the screen's value
// for that key stays as it is now, the operator's served); the time zone the version's; the key this
// version does not know (laterKey) stays as it is now, as a save keeps it; every published page written again.
file_put_contents($ssDir . '/history/site-20000109-000000.json', json_encode(['name' => '前の喫茶', 'blogTitle' => 'お知らせ', 'icon' => $icon, 'timeZone' => 'Europe/London', 'laterKey' => 'old'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$ssOperator = ['name' => '運営者の喫茶'];
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000109-000000.json', 'expectedHash' => $siteHash, 'dryRun' => true]);
check($status === 200 && ($body['settings']['name'] ?? null) === '運営者の喫茶' && ($body['settings']['blogTitle'] ?? null) === 'お知らせ' && ($body['settings']['timeZone'] ?? null) === 'Europe/London' && ($body['fixed'] ?? null) === ['name']
    && !isset($body['restored']) && hash_file('sha256', $siteFile) === $siteHash && count($siteKept()) === $siteCount + 1,
    'the look of a version put back: the settings as they would be served, the operator\'s name first; nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000109-000000.json', 'expectedHash' => $siteHash, 'dryRun' => false]);
$siteNow = json_decode((string) file_get_contents($siteFile), true);
check($status === 200 && ($body['restored'] ?? null) === 'site-20000109-000000.json' && ($body['hash'] ?? null) === hash_file('sha256', $siteFile) && ($body['rewrote'] ?? 0) >= 1
    && $siteNow == ['name' => '合成の喫茶', 'blogTitle' => 'お知らせ', 'icon' => $icon, 'timeZone' => 'Europe/London', 'laterKey' => 'x'] && $titleIn('blog/index.html') === 'お知らせ – 運営者の喫茶'
    && count($siteKept()) === $siteCount + 2 && ($body['settings']['timeZone'] ?? null) === 'Europe/London',
    'a version put back: its values but the operator\'s, the published pages written again with them, site.json before kept: ' . json_encode([$body, $siteNow], JSON_UNESCAPED_UNICODE));
// With the operator's time zone, the version's is never used either (nor checked: one PHP does not know is not the value).
$ssOperator = ['timeZone' => 'Europe/Paris'];
file_put_contents($ssDir . '/history/site-20000108-000000.json', json_encode(['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'timeZone' => 'Mars/Base'], JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000108-000000.json', 'expectedHash' => hash_file('sha256', $siteFile), 'dryRun' => true]);
check($status === 200 && ($body['settings']['timeZone'] ?? null) === 'Europe/Paris' && ($body['settings']['blogTitle'] ?? null) === 'ニュース', 'the operator\'s time zone stays; the version\'s is not used: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
@unlink($ssDir . '/history/site-20000108-000000.json');
@unlink($ssDir . '/history/site-20000109-000000.json');
$ssOperator = [];
// Going back is a version too, and can be gone back from: the settings as before (the time zone Japan's again: the one before had none).
[, , $body] = $ss('GET', '/api/settings/history');
$back = $body['versions'][0] ?? [];
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => $back['name'] ?? '', 'expectedHash' => hash_file('sha256', $siteFile)]);
check($status === 200 && ($back['hash'] ?? null) === $siteHash && json_decode((string) file_get_contents($siteFile), true) == ['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'laterKey' => 'x'] && ($body['settings']['timeZone'] ?? null) === ''
    && $titleIn('blog/index.html') === 'ニュース – 合成の喫茶', 'and gone back from: the settings as before, the pages with them: ' . json_encode([$status, $body['reason'] ?? null, $body['message'] ?? null], JSON_UNESCAPED_UNICODE));
// With 20 versions kept already, the oldest stays when putting it back stops (prune() after replace(), the
// review of #304); once it goes through, the oldest is pruned after.
$siteHash = hash_file('sha256', $siteFile);
$siteBefore = (string) file_get_contents($siteFile);
for ($i = 1, $n = 20 - count($siteKept()); $i <= $n; $i++) {
    file_put_contents(sprintf('%s/history/site-200001%02d-000000.json', $ssDir, $i), json_encode(['name' => '合成の喫茶', 'blogTitle' => 'ニュース ' . $i], JSON_UNESCAPED_UNICODE));
}
$ssFail = 'rebuild';
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000101-000000.json', 'expectedHash' => $siteHash]);
$ssFail = null;
check($status === 500 && ($body['reason'] ?? null) === 'storage' && ($body['restored'] ?? null) === true && file_get_contents($siteFile) === $siteBefore && count($siteKept()) === 20 && in_array('site-20000101-000000.json', $siteKept(), true),
    'stopped with 20 versions kept: site.json as it was, the oldest still there: ' . json_encode([$status, $body, count($siteKept())], JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ss('POST', '/api/settings/restore', ['name' => 'site-20000101-000000.json', 'expectedHash' => $siteHash]);
check($status === 200 && ($body['restored'] ?? null) === 'site-20000101-000000.json' && count($siteKept()) === 20 && !in_array('site-20000101-000000.json', $siteKept(), true) && ($body['settings']['blogTitle'] ?? null) === 'ニュース 1',
    'put back once it goes through: the oldest pruned after: ' . json_encode([$status, $body['reason'] ?? null, $body['message'] ?? null], JSON_UNESCAPED_UNICODE));
[$status] = $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'blogTitle' => 'ニュース'], 'expectedHash' => $body['hash'] ?? null]);
check($status === 200 && json_decode((string) file_get_contents($siteFile), true) == ['name' => '合成の喫茶', 'blogTitle' => 'ニュース', 'laterKey' => 'x'], 'and saved as it was again');
unset($siteKept, $versions, $newest, $otherKinds, $siteOnly, $byName, $unread, $siteNow, $back, $siteBefore);

// The backups take site.json with theme.json and types.json; a restore does not put them back (site-settings.md §6).
// (A backup is a copy of SQLite's file, or on MySQL its tables' rows: mysql.md §4.2.)
{
    [$status, , $body] = $ss('POST', '/api/backups', []);
    $backupId = $body['backup']['id'] ?? '';
    check($status === 200 && is_file($ssDir . '/backups/' . $backupId . '/data/site.json') && is_file($ssDir . '/backups/' . $backupId . '/data/theme.json') && is_file($ssDir . '/backups/' . $backupId . '/data/types.json'), 'a backup has site.json, theme.json and types.json: ' . $backupId);
    [, , $body] = $ss('GET', '/api/settings');
    $ss('POST', '/api/settings', ['settings' => ['name' => '合成の喫茶', 'blogTitle' => '新しいお知らせ'], 'expectedHash' => $body['hash']]);
    [$status] = $ss('POST', '/api/backups/' . $backupId . '/restore', []);
    check($status === 200 && json_decode((string) file_get_contents($ssDir . '/site.json'), true)['blogTitle'] === '新しいお知らせ', 'a restore leaves the settings as they are now');
}
[$status, , $body] = $ss('GET', '/api/types', null, 'editor');
check($status === 403, 'nor does an editor see the types');

// A blog alone, chosen while nothing is published: nothing is written in its folder until a post is.
$ssBlog = $ssMake($site . '-screen-blog');
file_put_contents($site . '-screen-blog/site/index.html', "<p>the site before</p>\n");
[$status, , $body] = $ssBlog('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記'], 'expectedHash' => null]);
[, , $theme2] = $ssBlog('GET', '/api/theme');
[$status2, , $after] = $ssBlog('POST', '/api/theme', ['theme' => $theme2['default'], 'expectedHash' => null]);
check($status === 200 && $body['kind'] === 'blog' && $status2 === 200 && $after['rewrote'] === 0 && file_get_contents($site . '-screen-blog/site/index.html') === "<p>the site before</p>\n", 'a blog chosen, and a theme: the site\'s folder is as it was until a post is published');
[$status, , $body] = $ssBlog('GET', '/api/types');
check($status === 409 && $body['reason'] === 'not-a-site', 'a blog alone has no data types');
[$status, , $body] = $ssBlog('GET', '/api/types/history');
[$s2, , $b2] = $ssBlog('POST', '/api/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => null]);
check($status === 409 && ($body['reason'] ?? null) === 'not-a-site' && $s2 === 409 && ($b2['reason'] ?? null) === 'not-a-site', 'nor versions of them to list or put back');
[, , $body] = $ssBlog('GET', '/api/settings');
check($body['kinds'] === ['site', 'blog', 'site-blog'] && $body['firstTime'] === false, 'a blog with nothing published may still become a site');

// The site's time zone (site-settings.md §12, D11). The feed's dates are a post's date at midnight in
// the site's zone: the zone the site is opened with, not always Japan's.
$tzDir = $site . '-screen-zone';
mkdir($tzDir . '/site', 0775, true);
$tzDb = PageStore::openDatabase('sqlite:' . $tzDir . '/wge.sqlite');
$tzOpened = SiteAdmin::open($packages, $tzDir, $tzDir . '/site', 'http://127.0.0.1:8771/', $tzDb, $format, SiteAdmin::merged(static fn (string $k): string => $k === 'blogTitle' ? '時差の日記' : '', []), ['http://127.0.0.1:8770'], '', [$host], new Schedules($tzDb), new Cron($tzDb, $tzDir), new Backups($tzDb, $tzDir, $tzDir . '/site'), timeZone: 'America/New_York');
$tzApi = is_array($tzOpened) ? $tzOpened['api'] : null;
$tzSaid = [];
foreach ([['load', ['initialSource' => $page]], ['meta', ['title' => '東の記事', 'date' => '2026-12-01']], ['publish', ['revision' => 0]]] as [$tzWay, $tzBody]) {
    $tzSaid[] = $tzApi?->handle('POST', "/api/pages/east/{$tzWay}", json_encode($tzBody, JSON_UNESCAPED_UNICODE), ['host' => $host] + $json)[0] ?? null;
}
check(str_contains((string) @file_get_contents($tzDir . '/site/feed.xml'), '<pubDate>Tue, 01 Dec 2026 00:00:00 -0500</pubDate>'), 'the feed\'s date at midnight in the zone the site is opened with (it was always Japan\'s): ' . json_encode($tzSaid) . ' ' . (string) @file_get_contents($tzDir . '/site/feed.xml'));
$tzOpened = $tzApi = $tzDb = null;
removeTree($tzDir);
// From the screen: a post published, then the zone chosen.
$ssBlog('POST', '/api/pages/east/load', ['initialSource' => $page]);
$ssBlog('POST', '/api/pages/east/meta', ['title' => '東の記事', 'date' => '2026-12-01']);
$ssBlog('POST', '/api/pages/east/publish', ['revision' => 0]);
$ssFeed = static fn (): string => (string) @file_get_contents($site . '-screen-blog/site/feed.xml');
[, , $body] = $ssBlog('GET', '/api/settings');
check(($body['settings']['timeZone'] ?? null) === '' && in_array('Asia/Tokyo', $body['timeZones'] ?? [], true) && in_array('America/New_York', $body['timeZones'] ?? [], true) && str_contains($ssFeed(), '+0900</pubDate>'), 'none chosen: Japan\'s (the default), and the zones PHP knows to choose from: ' . json_encode($body['settings']['timeZone'] ?? null));
[$status, , $refused] = $ssBlog('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記', 'timeZone' => 'Tokyo'], 'expectedHash' => $body['hash']]);
check($status === 422 && ($refused['key'] ?? null) === 'timeZone', 'a zone PHP does not know is refused, on its field: ' . json_encode($refused));
[$status, , $saved] = $ssBlog('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記', 'timeZone' => 'America/New_York'], 'expectedHash' => $body['hash']]);
$kept = json_decode((string) file_get_contents($site . '-screen-blog/site.json'), true);
check($status === 200 && ($saved['settings']['timeZone'] ?? null) === 'America/New_York' && ($kept['timeZone'] ?? null) === 'America/New_York' && ($saved['rewrote'] ?? 0) > 0 && str_contains($ssFeed(), '<pubDate>Tue, 01 Dec 2026 00:00:00 -0500</pubDate>'), 'chosen: kept in site.json, and the pages written again in that request with it: ' . json_encode([$status, $saved['settings']['timeZone'] ?? null, $saved['rewrote'] ?? null]));
[, , $listed] = $ssBlog('GET', '/api/schedules');
check(($listed['timeZone'] ?? null) === 'America/New_York', 'the times given for publishing at a set time are read in it');
[$status, , $saved] = $ssBlog('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記', 'timeZone' => 'Asia/Tokyo'], 'expectedHash' => $saved['hash']]);
$kept = json_decode((string) file_get_contents($site . '-screen-blog/site.json'), true);
check($status === 200 && ($saved['settings']['timeZone'] ?? null) === '' && !array_key_exists('timeZone', $kept) && str_contains($ssFeed(), '+0900</pubDate>'), 'Japan\'s chosen again: the default, not kept: ' . json_encode($kept, JSON_UNESCAPED_UNICODE));
// The operator's (settings.php, or WGE_TIME_ZONE) comes first: read only here.
$ssOperator = ['timeZone' => 'Europe/London'];
[, , $body] = $ssBlog('GET', '/api/settings');
[$status, , $refused] = $ssBlog('POST', '/api/settings', ['settings' => ['blogTitle' => '合成の日記', 'timeZone' => 'UTC'], 'expectedHash' => $body['hash']]);
[, , $listed] = $ssBlog('GET', '/api/schedules');
check(in_array('timeZone', $body['fixed'], true) && $body['settings']['timeZone'] === 'Europe/London' && $status === 422 && ($refused['key'] ?? null) === 'timeZone' && ($listed['timeZone'] ?? null) === 'Europe/London', 'the operator\'s zone comes first, and the screen may not change it: ' . json_encode([$body['fixed'], $status]));
$ssOperator = [];
// One written by hand that PHP does not know: the site is served in Japan's, and the screen says none.
file_put_contents($site . '-screen-blog/site.json', json_encode(['blogTitle' => '合成の日記', 'timeZone' => 'Mars/Base'], JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ssBlog('GET', '/api/settings');
[, , $listed] = $ssBlog('GET', '/api/schedules');
check($status === 200 && $body['settings']['timeZone'] === '' && ($listed['timeZone'] ?? null) === 'Asia/Tokyo', 'a zone in site.json PHP does not know: Japan\'s, not the whole site stopped: ' . json_encode([$status, $body['settings']['timeZone'] ?? null, $listed['timeZone'] ?? null]));
// Ping says the zone, for the editor's "today" (a new post's date).
[, , $pinged] = $ssBlog('GET', '/api/ping');
check(($pinged['timeZone'] ?? null) === 'Asia/Tokyo', 'ping says the site\'s zone: ' . json_encode($pinged['timeZone'] ?? null));

// Published once with no kind (the sample page, then taken back): the kind stays as it is.
$ssPlain = $ssMake($site . '-screen-plain');
$ssPlain('POST', '/api/pages/top/load', ['initialSource' => $page]);
$ssPlain('POST', '/api/pages/top/publish', ['revision' => 0]);
$ssPlain('POST', '/api/pages/top/undo-publish', []);
[, , $body] = $ssPlain('GET', '/api/settings');
[$status, , $refused] = $ssPlain('POST', '/api/settings', ['settings' => ['name' => '合成'], 'expectedHash' => null]);
check($body['kind'] === 'none' && $body['kinds'] === [] && $body['firstTime'] === false && $status === 422 && $refused['key'] === 'name', 'a site that published with no kind keeps it (what it wrote, style.css, is not in the ledger): ' . json_encode($body['kinds']));

// A site.json that cannot be read: the site is not served (as a theme.json that cannot be).
file_put_contents($site . '-screen-plain/site.json', '{"name": 3}');
[$status, , $out] = $ssPlain('GET', '/api/ping');
check($status === 503 && str_contains((string) $out, 'name must be a string'), 'a site.json written wrong by hand stops the site, saying why');

// The entry (standalone-entry.php) reads site.json under what the environment says, for --rebuild and --cron too.
$ssEntry = $site . '-screen-entry';
mkdir($ssEntry, 0775, true);
$runIn = static function (array $args, array $env = [], string $stdin = '') use ($ssEntry): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_SECOND_FACTOR' => 1]);
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($ssEntry), __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['WGE_DATA' => $ssEntry] + $env + $inherited);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
file_put_contents($ssEntry . '/site.json', json_encode(['blogTitle' => '画面のブログ'], JSON_UNESCAPED_UNICODE));
[$code, $out] = $runIn(['--rebuild']);
check($code === 0 && str_contains((string) @file_get_contents($ssEntry . '/site/index.html'), '画面のブログ'), '--rebuild writes the blog the screen chose (its contents page): ' . $out);
[$code, $out] = $runIn(['--rebuild'], ['WGE_BLOG_TITLE' => '運営者のブログ']);
check($code === 0 && str_contains((string) file_get_contents($ssEntry . '/site/index.html'), '運営者のブログ'), 'what the environment says comes first');
[$code] = $runIn(['--cron']);
check($code === 0, '--cron runs with it');
file_put_contents($ssEntry . '/site.json', '{"blogTitle":');
[$code, , $err] = $runIn(['--rebuild']);
check($code === 1 && str_contains($err, 'site.json is not JSON'), 'a site.json that cannot be read stops it, saying so: ' . trim($err));
[$code, $out] = $runIn(['--add-admin', 'chief'], [], "chief-password-1\n");
check($code === 0 && str_contains($out, 'chief'), 'making an admin from the command line does not read it (an operator can still get in to put it right)');

// The time zone through the entry over HTTP (site-settings.md §12): the request that chooses it writes
// the published pages again with the zone chosen, Japan's again too (the entry decides the zone at the
// request's start, from the site.json before it). The built-in server runs TestDb::entryRouter: on
// MySQL with PHP 8.3, given the test database in -d auto_prepend_file, the router script took none
// and the entry took the data folder's SQLite file, where no one was (401 after signing in).
$tzWeb = $site . '-screen-web';
mkdir($tzWeb . '/site', 0775, true);
$tzPort = TestDb::freePort();
$tzOrigin = "http://127.0.0.1:{$tzPort}";
$tzEnv = ['WGE_DATA' => $tzWeb, 'WGE_SITE_DIR' => $tzWeb . '/site', 'WGE_ORIGIN' => $tzOrigin, 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_BLOG_TITLE' => '時差の日記', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0']
    + array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR']));
$tzAdd = proc_open([PHP_BINARY, ...TestDb::entryArgs($tzWeb), __DIR__ . '/standalone-entry.php', '--add-admin', 'chief'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tzPipes, null, $tzEnv);
fwrite($tzPipes[0], "chief-password-1\n");
fclose($tzPipes[0]);
stream_get_contents($tzPipes[1]);
stream_get_contents($tzPipes[2]);
proc_close($tzAdd);
$tzServer = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$tzPort}", TestDb::entryRouter($tzWeb, __DIR__ . '/standalone-entry.php')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tzPipes, null, $tzEnv);
TestDb::waitForServer($tzServer, $tzPort);
$tzCookie = '';
$tzHttp = static function (string $method, string $path, ?array $input = null) use ($tzOrigin, &$tzCookie): array {
    $headers = ["Origin: {$tzOrigin}", 'Content-Type: application/json', 'X-WGE-Request: 1'] + ($tzCookie === '' ? [] : [3 => "Cookie: {$tzCookie}"]);
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE), 'ignore_errors' => true, 'timeout' => 60]]);
    $text = @file_get_contents($tzOrigin . $path, false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    foreach ($head as $line) {
        if (preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1) {
            $tzCookie = $m[1];
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? $text];
};
$tzHttp('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
$tzFeed = static fn (): string => (string) @file_get_contents($tzWeb . '/site/feed.xml');
[, $tzRead] = $tzHttp('GET', '/api/settings');
[$tzStatus] = $tzHttp('POST', '/api/settings', ['settings' => ['timeZone' => 'America/New_York'], 'expectedHash' => $tzRead['hash'] ?? null]);
$tzHttp('POST', '/api/pages/east/load', ['initialSource' => $page]);
$tzHttp('POST', '/api/pages/east/meta', ['title' => '東の記事', 'date' => '2026-12-01']);
$tzHttp('POST', '/api/pages/east/publish', ['revision' => 0]);
check($tzStatus === 200 && str_contains($tzFeed(), '-0500</pubDate>'), 'over HTTP: a zone chosen, a post published in it: ' . $tzStatus . ' ' . substr($tzFeed(), -300));
[, $tzRead] = $tzHttp('GET', '/api/settings');
[$tzStatus, $tzSaved] = $tzHttp('POST', '/api/settings', ['settings' => ['timeZone' => ''], 'expectedHash' => $tzRead['hash'] ?? null]);
check($tzStatus === 200 && ($tzSaved['rewrote'] ?? 0) > 0 && str_contains($tzFeed(), '<pubDate>Tue, 01 Dec 2026 00:00:00 +0900</pubDate>'), 'over HTTP: Japan\'s chosen again, the request writes the pages again in Japan\'s (not the zone the request began with): ' . json_encode([$tzStatus, $tzSaved['rewrote'] ?? null]) . ' ' . substr($tzFeed(), -300));
proc_terminate($tzServer);
proc_close($tzServer);
removeTree($tzWeb);

// The data types' screen sees the plugins as the site has them (the review of 2026-12-11, low): those
// added from the screen too, so types.json takes no name of theirs while they are on (no plugins/ here).
$ssAdded = $ssMake($site . '-screen-added');
$ssAdded('POST', '/api/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '', 'langs' => ''], 'expectedHash' => null]);
$ssType = static fn (string $id): array => ['id' => $id, 'label' => $id, 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
mkdir($site . '-screen-added/plugins-added/add-ev', 0775, true);
file_put_contents($site . '-screen-added/plugins-added/add-ev/plugin.json', json_encode(['version' => 1, 'id' => 'add-ev', 'name' => '画面から入れた種類', 'permissions' => ['data-types'], 'types' => [$ssType('addev')]]));
[$status] = $ssAdded('POST', '/api/plugins/add-ev/enable', ['permissions' => ['data-types']]);
[, , $body] = $ssAdded('GET', '/api/types');
check($status === 200 && ($body['pluginTypes'] ?? null) === [['id' => 'addev', 'label' => 'addev', 'plugin' => 'add-ev']], 'the data types\' screen lists the types of one added from the screen: ' . json_encode($body['pluginTypes'] ?? $body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ssAdded('POST', '/api/types', ['types' => ['version' => 1, 'types' => [$ssType('addev')]], 'expectedHash' => null]);
[, , $list] = $ssAdded('GET', '/api/plugins');
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && (array_column($list['plugins'] ?? [], 'state', 'id')['add-ev'] ?? null) === 'on', 'and refuses a type in types.json of the name of its type while it is on: ' . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));

removeTree($ssDir);
removeTree($site . '-screen-blog');
removeTree($site . '-screen-plain');
removeTree($site . '-screen-added');
removeTree($ssEntry);
$ss = $ssBlog = $ssPlain = $ssAdded = null;
// ------------------------------------------------- part 17: the plugins that come with WGE (plugins.md §9)

// The hashes WGE keeps are those of the files it ships: every folder of packages/plugins, every file.
$shipped = [];
foreach (scandir($packages . '/plugins') ?: [] as $id) {
    if ($id[0] === '.' || !is_dir($packages . '/plugins/' . $id)) {
        continue;
    }
    foreach (scandir($packages . '/plugins/' . $id) ?: [] as $f) {
        if ($f[0] !== '.') {
            $shipped[$id][$f] = hash_file('sha256', $packages . '/plugins/' . $id . '/' . $f);
        }
    }
    ksort($shipped[$id]);
}
ksort($shipped);
$kept = Plugins::BUNDLED;
foreach ($kept as &$files) {
    ksort($files);
}
unset($files);
ksort($kept);
check($shipped === $kept, 'Plugins::BUNDLED is every file of packages/plugins, by its SHA-256 (change both together): ' . json_encode($shipped));

$bd = $site . '-bundled';
$copyPlugin = static function (string $from, string $to): void {
    mkdir($to, 0775, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f[0] !== '.') {
            copy($from . '/' . $f, $to . '/' . $f);
        }
    }
};
// WGE's folder, copied so that a byte of it can be changed here; the operator's, with a plugin of
// another's whose scripts run in the visitors' browsers.
foreach (['collection-filter', 'nav-menu'] as $id) {
    $copyPlugin($packages . '/plugins/' . $id, $bd . '/wge/' . $id);
}
mkdir($bd . '/data/plugins/ticker', 0775, true);
file_put_contents($bd . '/data/plugins/ticker/plugin.json', json_encode(['version' => 1, 'id' => 'ticker', 'name' => '合成の流れる文字', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'ticker.js', 'on' => 'nav']]], JSON_UNESCAPED_UNICODE));
file_put_contents($bd . '/data/plugins/ticker/ticker.js', "// synthetic\n");
$bdDb = TestDb::open('sqlite::memory:');
$bdAccounts = new Accounts($bdDb, $now, hashOptions: $cheap);
$bdAccounts->addUser('admin', 'admin', $pw['admin']);
$bdSite = $bd . '/site';
mkdir($bdSite);
// One request: the plugins read as the entry reads them, an Api and the entry, the site on the editor's
// origin ($apart false: only WGE's own scripts) or on its own.
$bdOpen = static function (bool $apart) use ($bd, $bdDb, $bdAccounts, $bdSite, $format, $renderer, $now, $host, $packages, $schema): array {
    $plugins = Plugins::open($bdDb, $bd . '/data/plugins', null, $bd . '/wge', !$apart);
    $api = new Api($bdDb, $bdSite, $format, $renderer, $now, hosts: [$host], siteUrl: $apart ? 'https://fest.example/' : 'http://127.0.0.1:8770/', site: new Site('合成の祭', $schema), data: $plugins->resolve()['data'], plugins: $plugins);
    $sa = new Standalone($bdAccounts, $api, $bdDb, $packages, $bdSite, ['http://127.0.0.1:8770'], null, $now, copySamples: false, viewerScripts: $apart, plugins: $plugins);
    return [$plugins, $api, $sa];
};
$bdJar = null;
$bdReq = static function (Standalone $sa, string $method, string $target, ?array $body = null, string $lang = '') use (&$bdJar, $json, $host): array {
    $h = ['host' => $host] + ($method === 'POST' ? $json : []) + ($bdJar !== null ? ['cookie' => 'wge-session=' . $bdJar . ($lang === '' ? '' : '; wge_lang=' . $lang)] : []);
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body), $h);
    if (preg_match('/^wge-session=([^;]+)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $bdJar = $m[1];
    }
    return [$status, json_decode($out, true)];
};
$byId = static fn (array $list): array => array_column($list, null, 'id');
$enable = ['permissions' => ['viewer-script']];

[, , $sa] = $bdOpen(false);
$bdReq($sa, 'POST', '/api/login', ['name' => 'admin', 'password' => $pw['admin']]);
[, $ping] = $bdReq($sa, 'GET', '/api/ping');
[$status, $body] = $bdReq($sa, 'GET', '/api/plugins');
$rows = $byId($body['plugins'] ?? []);
check(($ping['plugins'] ?? null) === true && array_keys($rows) === ['collection-filter', 'nav-menu', 'ticker'], 'WGE\'s own are listed beside the operator\'s, by id, without being copied: ' . json_encode(array_keys($rows)));
check(($rows['nav-menu']['from'] ?? null) === 'wge' && ($rows['nav-menu']['bundled'] ?? null) === true && !isset($rows['nav-menu']['sameOrigin']) && !isset($rows['ticker']['bundled']) && !isset($rows['ticker']['from']) && ($rows['ticker']['sameOrigin'] ?? null) === true, 'each says where it is from; another\'s plugin with scripts says it cannot run on this origin: ' . json_encode($rows));
// Their names and what they do, in the reader's language (admin-english.md §38); the operator's as its plugin.json says.
$bdNames = static fn (array $rows): array => array_map(static fn (array $r): array => [$r['name'], $r['description']], $rows);
$bdWords = static fn (string $lang, string $of): array => [Words::in($lang)->t("plugins.bundled.{$of}-name"), Words::in($lang)->t("plugins.bundled.{$of}-about")];
foreach (['ja', 'en'] as $lang) {
    [, $body] = $bdReq($sa, 'GET', '/api/plugins', null, $lang);
    check($bdNames($byId($body['plugins'] ?? [])) === ['collection-filter' => $bdWords($lang, 'filter'), 'nav-menu' => $bdWords($lang, 'menu'), 'ticker' => ['合成の流れる文字', '']], "WGE's own are named and described in the reader's language ({$lang}), another's as written: " . json_encode($body['plugins'] ?? null, JSON_UNESCAPED_UNICODE));
}
check($bdNames($rows)['nav-menu'] === $bdWords('ja', 'menu') && Words::now()->lang() === 'ja', 'in Japanese where no language was said, and for that request only');
foreach (['collection-filter' => 'filter', 'nav-menu' => 'menu'] as $id => $of) {
    check($bdWords('ja', $of)[0] === json_decode((string) file_get_contents("{$packages}/plugins/{$id}/plugin.json"), true)['name'], "{$id}: its name in Japanese is its plugin.json's");
}
check(array_keys((new ReflectionClassConstant(Plugins::class, 'BUNDLED_WORDS'))->getValue()) === array_keys(Plugins::BUNDLED), 'each that comes with WGE has its words');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/nav-menu/enable', $enable, 'en');
check($status === 200 && $byId($body['plugins'])['nav-menu']['name'] === 'Menu toggle' && $bdReq($sa, 'POST', '/api/plugins/nav-menu/disable', [])[0] === 200, 'the list after turning one on too');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/nav-menu/enable', $enable);
$menuJs = (string) file_get_contents($packages . '/plugins/nav-menu/menu.js');
check($status === 200 && $byId($body['plugins'])['nav-menu']['state'] === 'on' && @file_get_contents($bdSite . '/_wge/plugins/nav-menu/menu.js') === $menuJs, 'on the editor\'s origin, WGE\'s own (its bytes) is turned on, and its script is written as WGE ships it (the owner\'s decision of 2026-12-09)');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/ticker/enable', $enable);
check($status === 409 && $body['reason'] === 'same-origin' && str_contains($body['message'], 'サブドメイン'), 'another\'s plugin with scripts is refused there, as before');
check(!is_dir($bdSite . '/_wge/plugins/ticker'), 'and nothing of it is written');
// Another's plugin with a script on all pages (plugins.md §8.6): refused there as well, asked with both rights,
// and asked with the right for all pages alone (past the entry, which looks for viewer-script, Plugins refuses).
mkdir($bd . '/data/plugins/everywhere', 0775, true);
file_put_contents($bd . '/data/plugins/everywhere/plugin.json', json_encode(['version' => 1, 'id' => 'everywhere', 'name' => '合成のどのページにも', 'permissions' => ['viewer-script', 'viewer-script-all-pages'], 'scripts' => [['file' => 'all.js', 'on' => 'all']]], JSON_UNESCAPED_UNICODE));
file_put_contents($bd . '/data/plugins/everywhere/all.js', "// synthetic\n");
[, , $sa] = $bdOpen(false);
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/everywhere/enable', ['permissions' => ['viewer-script', 'viewer-script-all-pages']]);
[$status2, $body2] = $bdReq($sa, 'POST', '/api/plugins/everywhere/enable', ['permissions' => ['viewer-script-all-pages']]);
check($status === 409 && $body['reason'] === 'same-origin' && $status2 === 409 && $body2['reason'] === 'same-origin' && !is_dir($bdSite . '/_wge/plugins/everywhere'), 'another\'s plugin of a script on all pages is refused there too, however its rights are named: ' . json_encode([$status, $body['reason'] ?? null, $status2, $body2['reason'] ?? null]));
removeTree($bd . '/data/plugins/everywhere');
[, , $sa] = $bdOpen(false);
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/collection-filter/enable', $enable);
check($status === 200, 'the other of WGE\'s own too');

// The operator's copy, the same bytes: it is used in place of WGE's, and is WGE's own all the same.
$copyPlugin($packages . '/plugins/collection-filter', $bd . '/data/plugins/collection-filter');
[$plugins, , $sa] = $bdOpen(false);
$row = $byId($plugins->resolve()['list'])['collection-filter'];
check(!isset($row['from']) && $row['bundled'] === true && $row['state'] === 'on' && $plugins->isBundled('collection-filter'), 'the operator\'s copy of the same bytes is used, and counts as WGE\'s own');
check($byId($bdReq($sa, 'GET', '/api/plugins', null, 'en')[1]['plugins'])['collection-filter']['name'] === 'List filter', 'and is named in the reader\'s language');
// One byte changed: the operator's copy still wins, and is not WGE's own: turned on before, it writes nothing now.
file_put_contents($bd . '/data/plugins/collection-filter/filter.js', (string) file_get_contents($bd . '/data/plugins/collection-filter/filter.js') . ' ');
[$plugins, $api, $sa] = $bdOpen(false);
$row = $byId($plugins->resolve()['list'])['collection-filter'];
$api->rebuildSite();
check(!isset($row['from']) && $row['bundled'] === false && $row['state'] === 'held' && ($row['sameOrigin'] ?? null) === true && !$plugins->isBundled('collection-filter'), 'a copy with one byte changed is not WGE\'s own: held where only WGE\'s own may run: ' . json_encode($row));
check(!in_array('collection-filter', array_column($plugins->resolve()['scripts'], 'plugin'), true) && !is_dir($bdSite . '/_wge/plugins/collection-filter') && is_file($bdSite . '/_wge/plugins/nav-menu/menu.js'), 'its script is written no more (taken away when the site is written again); WGE\'s own stays');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/collection-filter/enable', $enable);
check($status === 409 && $body['reason'] === 'same-origin', 'and it is not turned on again');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/collection-filter/disable', []);
check($status === 200 && $byId($body['plugins'])['collection-filter']['state'] === 'off', 'it can be turned off');
// Its plugin.json changed by a byte (a word of its description) is not WGE's own either.
file_put_contents($bd . '/data/plugins/collection-filter/filter.js', (string) file_get_contents($packages . '/plugins/collection-filter/filter.js'));
file_put_contents($bd . '/data/plugins/collection-filter/plugin.json', str_replace('一覧の絞り込み', '一覧の絞り込み ', (string) file_get_contents($packages . '/plugins/collection-filter/plugin.json')));
[$plugins, , $sa] = $bdOpen(false);
[$status] = $bdReq($sa, 'POST', '/api/plugins/collection-filter/enable', $enable);
check(!$plugins->isBundled('collection-filter') && $status === 409, 'a plugin.json of other bytes: not WGE\'s own, refused');
$row = $byId($bdReq($sa, 'GET', '/api/plugins', null, 'en')[1]['plugins'])['collection-filter'];
check($row['name'] === '一覧の絞り込み ' && str_starts_with($row['description'], '「データの一覧」で'), 'and never named by WGE\'s words: what it says itself, whatever the language: ' . json_encode($row, JSON_UNESCAPED_UNICODE));
// Apart, the changed copy is any plugin of the operator's: it is turned on, as before.
[$plugins, , $sa] = $bdOpen(true);
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/collection-filter/enable', $enable);
check($status === 200 && $byId($body['plugins'])['collection-filter']['state'] === 'on' && !isset($byId($body['plugins'])['collection-filter']['sameOrigin']), 'where the site is apart, the changed copy is turned on as any plugin of the operator\'s');
[$status, $body] = $bdReq($sa, 'POST', '/api/plugins/ticker/enable', $enable);
check($status === 200, 'and another\'s too');
// Back on one origin: another's turned on before stays on (standalone.md §8.3, as before); the copy
// with WGE's id and other bytes is held.
[$plugins] = $bdOpen(false);
$rows = $byId($plugins->resolve()['list']);
check($rows['ticker']['state'] === 'on' && $rows['collection-filter']['state'] === 'held' && in_array('ticker', array_column($plugins->resolve()['scripts'], 'plugin'), true), 'back on one origin: another\'s plugin turned on before stays on, as §8.3 decided; a copy of WGE\'s with other bytes is held');
removeTree($bd . '/data/plugins/collection-filter');
$rows = $byId($bdOpen(false)[0]->resolve()['list']);
check(($rows['collection-filter']['from'] ?? null) === 'wge' && $rows['collection-filter']['bundled'] === true && $rows['collection-filter']['state'] === 'on', 'the operator\'s copy taken away, WGE\'s own is used again, on as it was approved');

// WGE's own folder changed by a byte (not as WGE ships it): not WGE's own either.
$wgeMenu = $bd . '/wge/nav-menu/menu.js';
file_put_contents($wgeMenu, str_replace('メニュー', 'めにゅー', $menuJs));
[$plugins, $api] = $bdOpen(false);
$row = $byId($plugins->resolve()['list'])['nav-menu'];
$api->rebuildSite();
check(($row['from'] ?? null) === 'wge' && $row['bundled'] === false && $row['state'] === 'held' && !is_dir($bdSite . '/_wge/plugins/nav-menu'), 'WGE\'s folder with a file changed: not WGE\'s own, held, its script taken away');
// The bytes written are those checked when the plugins were read, not what the file is by then.
file_put_contents($wgeMenu, $menuJs);
[$plugins, $api] = $bdOpen(false);
file_put_contents($wgeMenu, str_replace('メニュー', 'めにゅー', $menuJs));
$api->rebuildSite();
check(@file_get_contents($bdSite . '/_wge/plugins/nav-menu/menu.js') === $menuJs, 'the script written is the bytes checked against what WGE ships, even if the file changes after');
file_put_contents($wgeMenu, $menuJs);

// Without WGE's folder (behind a front, router.php), the list is the operator's alone, as before.
$alone = Plugins::open($bdDb, $bd . '/data/plugins', null);
check(array_column($alone->resolve()['list'], 'id') === ['ticker'] && !isset($alone->resolve()['list'][0]['from']), 'without WGE\'s folder, only the operator\'s, as before');
$alone = $plugins = $api = $sa = $bdDb = $bdAccounts = null;
removeTree($bd);

// ------------------------------------------------- part 18: a plugin as a zip (nocode-plugins.md §4.3, §4.4, §7 ④)
// The parts a site's people made and its data types taken out as a plugin, and added to another site
// from the screen: checked first (its rights in WGE's words), then added with the check's fingerprint,
// off until turned on; only the files plugin.json names are written; scripts and the ids of the
// operator's plugins and of WGE's own are refused; a plugin new here never inherits an approval.

$pzRoot = $site . '-zip';
// A site as the entry opens it: the operator's plugins/, WGE's own, plugins-added/ and the source format.
// $db given: another request to the same site (its own Plugins, read when it starts). $limits: lower
// limits of a plugin's zip and of the plugins added (PluginFiles), for the tests of them.
// $forms: the forms the site publishes (Forms::publishedForms), that a plugin's rules are checked against
// (⑤b); null: the site takes no forms.
$pzSite = static function (string $name, ?array $types = null, ?PDO $db = null, array $limits = [], ?\Closure $forms = null) use ($pzRoot, $packages, $format, $renderer, $now, $host, $json, $cheap, $pw): array {
    $dir = "{$pzRoot}/{$name}";
    @mkdir("{$dir}/data/plugins", 0775, true);
    @mkdir("{$dir}/site", 0775, true);
    $db ??= TestDb::open('sqlite::memory:');
    $accounts = new Accounts($db, $now, hashOptions: $cheap);
    if (!$accounts->hasUsers()) {
        $accounts->addUser('admin', 'admin', $pw['admin']);
        $accounts->addUser('editor', 'editor', $pw['editor']);
    }
    $declared = $types === null ? null : ['version' => 1, 'types' => $types];
    $plugins = Plugins::open($db, "{$dir}/data/plugins", $declared, $packages . '/plugins', false, "{$dir}/data/" . Plugins::ADDED, $format, true);
    $media = new \WebGenEngine\Server\Media($db, "{$dir}/site", null, $now, others: static fn (): array => Plugins::mediaOwners($plugins->resolve()['parts']));
    $schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
    $api = new Api($db, "{$dir}/site", $format, $renderer, $now, hosts: [$host], siteUrl: 'https://fest.example/', site: new Site($name, $schema), data: $plugins->resolve()['data'], plugins: $plugins, media: $media);
    $files = new \WebGenEngine\Server\PluginFiles($api, $plugins, $format, "{$dir}/site", 'Asia/Tokyo', static fn (): int => 1_765_500_000, limits: $limits, forms: $forms);
    $sa = new Standalone($accounts, $api, $db, $packages, "{$dir}/site", ['http://127.0.0.1:8770'], null, $now, copySamples: false, viewerScripts: true, plugins: $plugins, pluginFiles: $files);
    $jar = [];
    // $body: what is sent as JSON, or a body as it is (a string).
    $raw = static function (string $method, string $target, array|string|null $body, string $as, string $cookie = '') use ($sa, &$jar, $json, $host): array {
        $h = ['host' => $host] + ($method === 'POST' ? $json : []) + (isset($jar[$as]) ? ['cookie' => 'wge-session=' . $jar[$as] . $cookie] : []);
        [$status, $headers, $out] = $sa->handle($method, $target, $body === null ? '' : (is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE)), $h);
        if (preg_match('/^wge-session=([^;]+)/', $headers['Set-Cookie'] ?? '', $m) === 1) {
            $jar[$as] = $m[1];
        }
        return [$status, $headers, $out];
    };
    $raw('POST', '/api/login', ['name' => 'admin', 'password' => $pw['admin']], 'admin');
    $raw('POST', '/api/login', ['name' => 'editor', 'password' => $pw['editor']], 'editor');
    $req = static function (string $method, string $target, ?array $body = null, string $as = 'admin') use ($raw): array {
        [$status, , $out] = $raw($method, $target, $body, $as);
        return [$status, json_decode($out, true)];
    };
    return ['dir' => $dir, 'db' => $db, 'plugins' => $plugins, 'api' => $api, 'raw' => $raw, 'req' => $req, 'files' => $files, 'added' => "{$dir}/data/" . Plugins::ADDED];
};
$pzPng = "\x89PNG\r\n\x1A\n" . str_repeat("\5", 40);
$pzStall = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true]]];
$a = $pzSite('a', [$pzStall]);
[, $up] = $a['req']('POST', '/api/media', ['data' => base64_encode($pzPng)]);
$pzSrc = $up['src'] ?? '';
$pzPngName = basename($pzSrc);
$pzCard = "<Stack surface=\"card\" gap=\"sm\">\n  <Image src=\"{$pzSrc}\" alt=\"\" slot=\"photo\" />\n  <Heading level=\"3\" slot=\"name\">お名前</Heading>\n  <Text tone=\"muted\" slot=\"role\">役割</Text>\n</Stack>\n";
$a['req']('POST', '/api/pages/part-staff-card/load', ['initialSource' => $pzCard, 'meta' => ['label' => 'スタッフ紹介のカード', 'slots' => [['name' => 'name', 'label' => '名前'], ['name' => 'photo', 'label' => '写真']]]]);
check($a['req']('POST', '/api/pages/part-staff-card/publish', ['revision' => 0])[0] === 200, 'site A has a part, published');
$a['req']('POST', '/api/pages/part-draft-only/load', ['initialSource' => "<Text>下書き</Text>\n"]);

// What an export may take: admins only.
check($a['req']('GET', '/api/plugin-files', null, 'editor')[0] === 403 && $a['req']('POST', '/api/plugin-files/export', ['id' => 'x'], 'editor')[0] === 403, 'an editor neither sees nor takes an export');
[$status, $info] = $a['req']('GET', '/api/plugin-files');
check($status === 200 && ($info['adds'] ?? null) === true && array_column($info['parts'] ?? [], 'published', 'name') === ['draft-only' => false, 'staff-card' => true] && ($info['types'] ?? null) === [['id' => 'stall', 'label' => '出展']], 'an admin sees the parts (published or not) and the types an export may take: ' . json_encode($info, JSON_UNESCAPED_UNICODE));
// A published part with a draft not published (the review of #233, information 3): the export takes
// the published one, so the screen asks for the draft to be published first. Said for each part.
check(array_column($info['parts'] ?? [], 'changed', 'name') === ['draft-only' => false, 'staff-card' => false], 'nothing changed since publishing: said so for each part: ' . json_encode(array_column($info['parts'] ?? [], 'changed', 'name')));
$a['req']('POST', '/api/pages/part-staff-card/draft', ['source' => str_replace('役割', '担当', $pzCard), 'baseRevision' => 0]);
[, $changedInfo] = $a['req']('GET', '/api/plugin-files');
check(array_column($changedInfo['parts'] ?? [], 'changed', 'name') === ['draft-only' => false, 'staff-card' => true], 'a draft not published: the part says it has changes not published: ' . json_encode(array_column($changedInfo['parts'] ?? [], 'changed', 'name')));
$a['req']('POST', '/api/pages/part-staff-card/draft', ['source' => $pzCard, 'baseRevision' => 1]);
[, $changedInfo] = $a['req']('GET', '/api/plugin-files');
check((array_column($changedInfo['parts'] ?? [], 'changed', 'name')['staff-card'] ?? null) === false, 'the draft back as published: no changes');
check(($a['req']('POST', '/api/plugin-files/export', ['id' => 'staff', 'name' => 'x', 'parts' => ['draft-only']])[1]['reason'] ?? null) === 'part', 'a part never published is not taken out');
check(($a['req']('POST', '/api/plugin-files/export', ['id' => 'nav-menu', 'name' => 'x', 'parts' => ['staff-card']])[1]['problem']['key'] ?? null) === 'id', 'nor under the id of a plugin of WGE\'s own');
check(($a['req']('POST', '/api/plugin-files/export', ['id' => 'staff', 'name' => 'x'])[1]['reason'] ?? null) === 'invalid', 'nor nothing');
[$status, $headers, $zip] = $a['raw']('POST', '/api/plugin-files/export', ['id' => 'staff', 'name' => 'スタッフ紹介', 'description' => '写真・名前・役割のカード', 'parts' => ['staff-card'], 'types' => ['stall']], 'admin');
$pzEntries = $status === 200 ? array_column(\WebGenEngine\Server\Zip::read($zip), null, 'name') : [];
check($status === 200 && ($headers['Content-Type'] ?? '') === 'application/zip' && str_contains($headers['Content-Disposition'] ?? '', 'filename="staff-1.0.0.zip"') && array_keys($pzEntries) === ['staff/plugin.json', 'staff/staff-card.wge', "staff/media/{$pzPngName}", 'staff/' . \WebGenEngine\Server\PluginFiles::EXPORTED, 'README.txt'], 'the export is a zip of plugin.json, the part, its picture, the record of what each was (nocode-plugins.md §4.9) and README.txt: ' . json_encode(array_keys($pzEntries)));
$pzManifest = isset($pzEntries['staff/plugin.json']) ? json_decode(\WebGenEngine\Server\Zip::extract($zip, $pzEntries['staff/plugin.json']), true) : [];
check(($pzManifest['permissions'] ?? null) === ['data-types', 'parts'] && ($pzManifest['parts'][0]['slots'] ?? null) === [['name' => 'photo', 'label' => '写真'], ['name' => 'name', 'label' => '名前'], ['name' => 'role', 'label' => 'role']] && ($pzManifest['types'][0]['id'] ?? null) === 'stall'
    && \WebGenEngine\Server\Zip::extract($zip, $pzEntries['staff/staff-card.wge']) === $pzCard, 'its plugin.json has the rights it needs, the slots the published part marks (named as the site names them), the type; the part as published: ' . json_encode($pzManifest, JSON_UNESCAPED_UNICODE));

// Site B: an operator's plugin "ticker". The check writes nothing; the adding needs the check's fingerprint.
$b = $pzSite('b');
mkdir("{$b['dir']}/data/plugins/ticker", 0775, true);
file_put_contents("{$b['dir']}/data/plugins/ticker/plugin.json", json_encode(['version' => 1, 'id' => 'ticker', 'name' => '運営者のもの', 'permissions' => ['data-types'], 'types' => [array_merge($pzStall, ['id' => 'tick'])]], JSON_UNESCAPED_UNICODE));
$b['plugins']->reread();
$pzZip = base64_encode($zip);
check($b['req']('POST', '/api/plugin-files/check', ['zip' => $pzZip], 'editor')[0] === 403, 'an editor checks no plugin');
// In the language of the admin's cookie (admin-english.md §4.3, §30), for that request only.
$english = json_decode($b['raw']('POST', '/api/plugin-files/check', ['zip' => $pzZip], 'admin', '; wge_lang=en')[2], true)['plugin']['permissions'] ?? null;
check($english === [['id' => 'data-types', 'label' => Words::in('en')->t('plugins.right.data-types')], ['id' => 'parts', 'label' => Words::in('en')->t('plugins.right.parts')]] && Words::now()->lang() === 'ja', 'an admin reading in English is told its rights in English: ' . json_encode($english));
[$status, $checked] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $pzZip]);
check($status === 200 && ($checked['plugin']['id'] ?? null) === 'staff' && ($checked['plugin']['permissions'] ?? null) === [['id' => 'data-types', 'label' => Words::say(Plugins::RIGHTS['data-types'])], ['id' => 'parts', 'label' => Words::say(Plugins::RIGHTS['parts'])]]
    && array_column($checked['plugin']['parts'] ?? [], 'name') === ['staff-card'] && ($checked['plugin']['types'] ?? null) === [['id' => 'stall', 'label' => '出展']] && ($checked['plugin']['media'] ?? null) === 1
    && ($checked['after'] ?? null) === 'off' && ($checked['update'] ?? null) === false && ($checked['clashes'] ?? null) === [] && ($checked['ignored'] ?? null) === [] && is_string($checked['plan'] ?? null), 'the check says the plugin, its rights in WGE\'s words, its parts and types, that it stays off: ' . json_encode($checked, JSON_UNESCAPED_UNICODE));
check(!is_dir("{$b['added']}/staff"), 'and writes nothing');
check(($b['req']('POST', '/api/plugin-files/import', ['zip' => $pzZip])[0]) === 400, 'adding needs the check\'s fingerprint');
[$status, $reply] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $pzZip, 'plan' => str_repeat('0', 64)]);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && ($reply['plan'] ?? null) === $checked['plan'] && !is_dir("{$b['added']}/staff"), 'one not of this check is refused with the check as it is now, and nothing written');
[$status, $reply] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $pzZip, 'plan' => $checked['plan']]);
$pzRow = array_column($reply['plugins'] ?? [], null, 'id')['staff'] ?? null;
$pzOnDisk = array_values(array_diff(scandir("{$b['added']}/staff") ?: [], ['.', '..']));
check($status === 200 && ($pzRow['state'] ?? null) === 'off' && ($pzRow['from'] ?? null) === 'added' && $pzOnDisk === [Plugins::CHECKED, 'media', 'plugin.json', 'staff-card.wge'] && scandir("{$b['added']}/staff/media") === ['.', '..', $pzPngName], 'added: off, marked as added from the screen, with only the files plugin.json names (and the record of what was checked): ' . json_encode([$status, $pzOnDisk, $reply], JSON_UNESCAPED_UNICODE));
check(array_values(array_filter(scandir($b['added']) ?: [], static fn (string $n): bool => $n[0] !== '.')) === ['staff'], 'nothing else is left in plugins-added (no folder of its own making)');
// Turned on as any plugin, with its rights; then its part is the site's to place, and its type there.
check($b['req']('POST', '/api/plugins/staff/enable', ['permissions' => ['parts']])[0] === 409, 'turned on with the rights it declares only');
[$status] = $b['req']('POST', '/api/plugins/staff/enable', ['permissions' => ['data-types', 'parts']]);
[, $pzPages] = $b['req']('GET', '/api/pages');
check($status === 200 && ($pzPages['pluginParts'][0]['name'] ?? null) === 'staff-card' && is_file("{$b['dir']}/site/media/{$pzPngName}"), 'turned on, its part is offered to place, its picture in the site\'s media/');
$b['req']('POST', '/api/pages/team/load', ['initialSource' => "<Part name=\"staff-card\">\n  <Fill slot=\"name\">合成 一郎</Fill>\n</Part>\n", 'meta' => ['title' => 'チーム', 'path' => 'team.html']]);
check($b['req']('POST', '/api/pages/team/publish', ['revision' => 0])[0] === 200 && str_contains((string) @file_get_contents("{$b['dir']}/site/team.html"), '合成 一郎') && str_contains((string) @file_get_contents("{$b['dir']}/site/team.html"), "src=\"media/{$pzPngName}\""), 'a page of site B places it and is published with it');

// An update (the same id, the same rights): it stays on, and the pages are written with the new part.
$pzBuild = static function (string $id, array $manifest, array $files): string {
    $entries = [["{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE)]];
    foreach ($files as $name => $bytes) {
        $entries[] = [$name, $bytes];
    }
    return base64_encode(\WebGenEngine\Server\Zip::build($entries, 1_765_500_000));
};
$pzNew = str_replace('役割</Text>', '肩書き</Text>', $pzCard);
unset($pzManifest['id'], $pzManifest['version']);
$pzV2 = $pzBuild('staff', array_merge($pzManifest, ['pluginVersion' => '1.1.0']), ['staff/staff-card.wge' => $pzNew, "staff/media/{$pzPngName}" => $pzPng, 'staff/notes.txt' => 'x', 'staff/evil.php' => '<?php', 'staff/menu.js' => '//', 'staff/media/0000000000000000.png' => $pzPng]);
[$status, $checked] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $pzV2]);
check($status === 200 && $checked['update'] === true && $checked['after'] === 'on' && ($checked['previous'] ?? null) === ['name' => 'スタッフ紹介', 'version' => '1.0.0'] && $checked['stops'] === [] && $checked['ignored'] === ['staff/notes.txt', 'staff/evil.php', 'staff/menu.js', 'staff/media/0000000000000000.png'], 'a new version with the same rights stays on; files plugin.json does not name are left out: ' . json_encode($checked, JSON_UNESCAPED_UNICODE));
// What an adding stopped halfway left (a folder written, or the one before moved aside: nocode-plugins.md
// §4.7) is taken away by the next change, holding the lock: only names of the shape it makes, never
// following a link (v1's A10).
@mkdir("{$b['added']}/.new-0123456789abcdef/media", 0775, true);
file_put_contents("{$b['added']}/.new-0123456789abcdef/plugin.json", '{}');
@mkdir("{$b['added']}/.old-fedcba9876543210", 0775, true);
file_put_contents("{$b['added']}/.old-fedcba9876543210/staff-card.wge", '<Text>x</Text>');
@mkdir("{$b['dir']}/outside", 0775, true);
file_put_contents("{$b['dir']}/outside/keep.txt", 'keep');
$pzLinked = @symlink("{$b['dir']}/outside", "{$b['added']}/.old-aaaaaaaaaaaaaaaa");
@mkdir("{$b['added']}/.new-not-this-shape", 0775, true);
[$status] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $pzV2, 'plan' => $checked['plan']]);
$pzLeft = array_values(array_filter(scandir($b['added']) ?: [], static fn (string $n): bool => str_starts_with($n, '.new-') || str_starts_with($n, '.old-')));
check($status === 200 && $pzLeft === ['.new-not-this-shape'] && is_file("{$b['dir']}/outside/keep.txt"), 'what an adding stopped halfway left is taken away by the next, its own names only, a link not followed' . ($pzLinked ? '' : ' (no link made here)') . ': ' . json_encode($pzLeft));
@rmdir("{$b['added']}/.new-not-this-shape");
check($status === 200 && str_contains((string) @file_get_contents("{$b['dir']}/site/team.html"), '肩書き') && !file_exists("{$b['added']}/staff/evil.php") && !file_exists("{$b['added']}/staff/menu.js") && !file_exists("{$b['added']}/staff/notes.txt") && !file_exists("{$b['added']}/staff/media/0000000000000000.png"), 'added: the page placing its part is written with the new one; the files left out are not written');
// One whose rights change waits for an admin again: the check says which pages lose its part meanwhile.
$pzV3 = $pzBuild('staff', array_merge(array_diff_key($pzManifest, ['types' => 1]), ['permissions' => ['parts'], 'pluginVersion' => '2.0.0']), ['staff/staff-card.wge' => $pzNew, "staff/media/{$pzPngName}" => $pzPng]);
[$status, $checked] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $pzV3]);
check($status === 200 && $checked['after'] === 'changed' && ($checked['stops'] ?? null) === [['id' => 'team', 'title' => 'チーム', 'live' => true]], 'a new version asking for other rights waits; the check names the pages that lose its part: ' . json_encode($checked['stops'] ?? $checked, JSON_UNESCAPED_UNICODE));
// The page now uses another part of the site's: the plan changes, and the adding is refused.
$b['req']('POST', '/api/pages/team2/load', ['initialSource' => "<Part name=\"staff-card\" />\n", 'meta' => ['title' => 'チーム 2', 'path' => 'team2.html']]);
[$status, $reply] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $pzV3, 'plan' => $checked['plan']]);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && count($reply['stops'] ?? []) === 2, 'what the check judged by changed meanwhile (another page places its part): refused, the new check said');

// Deleting: one that is on is turned off first; then its folder and its approval go.
[$status, $reply] = $b['req']('POST', '/api/plugin-files/staff/delete', []);
check($status === 409 && ($reply['reason'] ?? null) === 'on' && is_dir("{$b['added']}/staff"), 'one that is on is not deleted');
check($b['req']('POST', '/api/plugin-files/staff/delete', [], 'editor')[0] === 403, 'an editor deletes none');
$b['req']('POST', '/api/plugins/staff/disable', []);
[$status, $reply] = $b['req']('POST', '/api/plugin-files/staff/delete', []);
check($status === 200 && !file_exists("{$b['added']}/staff") && !in_array('staff', array_column($reply['plugins'] ?? [], 'id'), true), 'one that is off is deleted, its folder gone');
check($b['req']('POST', '/api/plugin-files/ticker/delete', [])[0] === 404 && is_dir("{$b['dir']}/data/plugins/ticker") && $b['req']('POST', '/api/plugin-files/nav-menu/delete', [])[0] === 404, 'the operator\'s and WGE\'s own are never deleted here');
// An approval of the id left over (an operator's plugin of that id taken away, or the table put back):
// a plugin added anew never inherits it.
$b['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('staff', '[\"data-types\",\"parts\"]', 1)");
[, $checked] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $pzZip]);
[$status, $reply] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $pzZip, 'plan' => $checked['plan'] ?? '']);
check($checked['after'] === 'off' && $status === 200 && (array_column($reply['plugins'] ?? [], null, 'id')['staff']['state'] ?? null) === 'off' && $b['db']->query("SELECT 1 FROM plugin_state WHERE id = 'staff'")->fetchColumn() === false, 'a plugin added anew waits for an admin, whatever was approved for its id before');

// Refused: scripts, the operator's id, WGE's own id, no plugin.json, a part that does not read, not a zip.
$pzRefused = static function (string $zip) use ($b): array {
    $before = scandir($b['added']);
    [$status, $reply] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $zip]);
    [$status2] = $b['req']('POST', '/api/plugin-files/import', ['zip' => $zip, 'plan' => str_repeat('0', 64)]);
    return [$status, $reply, $status2, scandir($b['added']) === $before];
};
[$status, $reply, $status2, $same] = $pzRefused($pzBuild('ticker2', ['name' => '流れる文字', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'ticker.js', 'on' => 'nav']]], ['ticker2/ticker.js' => '//']));
check($status === 422 && ($reply['reason'] ?? null) === 'scripts' && $reply['message'] === Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['scripts']) && $status2 === 422 && $same, 'a plugin with scripts is refused, checked or added, and nothing written');
[$status, $reply, $status2, $same] = $pzRefused($pzBuild('ticker2', ['name' => '流れる文字', 'permissions' => ['viewer-script', 'parts'], 'scripts' => [['file' => 'ticker.js', 'on' => 'nav']], 'parts' => $pzManifest['parts']], ['ticker2/ticker.js' => '//', 'ticker2/staff-card.wge' => $pzCard, "ticker2/media/{$pzPngName}" => $pzPng]));
check($status === 422 && ($reply['reason'] ?? null) === 'scripts' && $same, 'and so is one with parts and scripts');
// Styles (plugins.md §12.1): placed by the operator only; a zip with them is refused, checked or added.
[$status, $reply, $status2, $same] = $pzRefused($pzBuild('cafe-css', ['name' => '色', 'permissions' => ['styles'], 'styles' => [['file' => 'card.css']]], ['cafe-css/card.css' => 'a{color:red}']));
check($status === 422 && ($reply['reason'] ?? null) === 'styles' && ($reply['message'] ?? null) === Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['styles']) && $status2 === 422 && $same, 'a plugin with styles is refused, checked or added, and nothing written: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
[$status, $reply, , $same] = $pzRefused($pzBuild('cafe-css', ['name' => '色とカード', 'permissions' => ['parts', 'styles'], 'parts' => $pzManifest['parts'], 'styles' => [['file' => 'card.css']]], ['cafe-css/card.css' => 'a{color:red}', 'cafe-css/staff-card.wge' => $pzCard, "cafe-css/media/{$pzPngName}" => $pzPng]));
check($status === 422 && ($reply['reason'] ?? null) === 'styles' && $same, 'and so is one with parts and styles');
[$status, $reply, , $same] = $pzRefused(base64_encode(\WebGenEngine\Server\Zip::build([['plugin.json', json_encode(['version' => 1, 'id' => 'Bad Id', 'name' => 'x', 'permissions' => ['styles'], 'styles' => [['file' => 'a.css']]])]], 1_765_500_000)));
check($status === 422 && ($reply['reason'] ?? null) === 'styles' && $same, 'one with styles is refused for them before its id (as one with scripts)');
// A screen in the admin (plugin-admin-ui.md §4.1): its scripts run in the browsers of those signed in;
// refused as scripts are, in their words, checked or added, before its id too.
[$status, $reply, $status2, $same] = $pzRefused($pzBuild('stall-map', ['name' => '出展の地図', 'permissions' => ['admin-ui'], 'adminUi' => ['label' => '出展の地図', 'scripts' => ['admin.mjs']]], ['stall-map/admin.mjs' => 'export {};']));
check($status === 422 && ($reply['reason'] ?? null) === 'scripts' && ($reply['message'] ?? null) === Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['scripts']) && $status2 === 422 && $same, 'a plugin with a screen in the admin is refused as one with scripts, checked or added, and nothing written: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
[$status, $reply, , $same] = $pzRefused(base64_encode(\WebGenEngine\Server\Zip::build([['plugin.json', json_encode(['version' => 1, 'id' => 'Bad Id', 'name' => 'x', 'permissions' => ['admin-ui'], 'adminUi' => ['label' => 'x', 'scripts' => ['a.mjs']]])]], 1_765_500_000)));
check($status === 422 && ($reply['reason'] ?? null) === 'scripts' && $same, 'one with a screen is refused for it before its id');
[$status, $reply, , $same] = $pzRefused($pzBuild('ticker', ['name' => '運営者と同じ id', 'permissions' => ['parts'], 'parts' => $pzManifest['parts']], ['ticker/staff-card.wge' => $pzCard, "ticker/media/{$pzPngName}" => $pzPng]));
check($status === 409 && ($reply['reason'] ?? null) === 'reserved-id' && ($reply['by'] ?? null) === 'operator' && $same, 'the id of the operator\'s plugin is refused');
[$status, $reply, , $same] = $pzRefused($pzBuild('nav-menu', ['name' => '同梱と同じ id', 'permissions' => ['parts'], 'parts' => $pzManifest['parts']], ['nav-menu/staff-card.wge' => $pzCard, "nav-menu/media/{$pzPngName}" => $pzPng]));
check($status === 409 && ($reply['reason'] ?? null) === 'reserved-id' && ($reply['by'] ?? null) === 'wge' && $same, 'and so is the id of a plugin of WGE\'s own');
[$status, $reply, , $same] = $pzRefused(base64_encode(\WebGenEngine\Server\Zip::build([['readme.txt', 'x']], 1_765_500_000)));
check($status === 422 && ($reply['reason'] ?? null) === 'manifest' && $same, 'a zip without plugin.json is refused');
[$status, $reply, , $same] = $pzRefused($pzBuild('broken', ['name' => '壊れたカード', 'permissions' => ['parts'], 'parts' => [['name' => 'card', 'label' => 'カード', 'file' => 'card.wge']]], ['broken/card.wge' => "<Stack>\n  <Heading level=\"1\">題</Heading>\n</Stack>\n"]));
check($status === 422 && ($reply['reason'] ?? null) === 'invalid' && ($reply['problem']['message'] ?? '') === 'card.wge 2 行 3 列: 共通パーツに見出し 1 は置けません。見出し 2〜6 を使ってください' && $same, 'a part that keeps no definition\'s rules is refused, with its file, line and column: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
[$status, $reply, , $same] = $pzRefused(base64_encode('PK not a zip'));
check($status === 422 && ($reply['reason'] ?? null) === 'zip' && ($reply['zip'] ?? null) === 'not-zip' && $same, 'what is not a zip is refused');
// Behind it all: the reader refuses scripts in plugins-added/ too, however a folder got there.
mkdir("{$b['added']}/sneaked", 0775, true);
file_put_contents("{$b['added']}/sneaked/plugin.json", json_encode(['version' => 1, 'id' => 'sneaked', 'name' => '置かれたもの', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'x.js', 'on' => 'nav']]]));
file_put_contents("{$b['added']}/sneaked/x.js", '//');
$b['plugins']->reread();
[$status, $reply] = $b['req']('POST', '/api/plugins/sneaked/enable', ['permissions' => ['viewer-script']]);
check($status === 422 && ($reply['problem']['key'] ?? null) === 'scripts' && !is_dir("{$b['dir']}/site/_wge"), 'a folder with scripts put in plugins-added/ by hand never turns on: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
// Nor one with styles (plugins.md §12.1).
mkdir("{$b['added']}/sneaked-css", 0775, true);
file_put_contents("{$b['added']}/sneaked-css/plugin.json", json_encode(['version' => 1, 'id' => 'sneaked-css', 'name' => '置かれた色', 'permissions' => ['styles'], 'styles' => [['file' => 'x.css']]]));
file_put_contents("{$b['added']}/sneaked-css/x.css", 'body{display:none}');
$b['plugins']->reread();
[$status, $reply] = $b['req']('POST', '/api/plugins/sneaked-css/enable', ['permissions' => ['styles']]);
check($status === 422 && ($reply['problem']['key'] ?? null) === 'styles' && $b['plugins']->styles() === [], 'a folder with styles put in plugins-added/ by hand never turns on: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));

// The review of 2026-12-11 (high): an update from the screen takes no name from a plugin that is on.
$c = $pzSite('c');
mkdir("{$c['dir']}/data/plugins/zz-op", 0775, true);
file_put_contents("{$c['dir']}/data/plugins/zz-op/plugin.json", json_encode(['version' => 1, 'id' => 'zz-op', 'name' => '運営者のカード', 'permissions' => ['parts'], 'parts' => [['name' => 'card', 'label' => 'カード', 'file' => 'card.wge']]], JSON_UNESCAPED_UNICODE));
file_put_contents("{$c['dir']}/data/plugins/zz-op/card.wge", "<Section>\n  <Heading level=\"2\">運営者の正しいカード</Heading>\n</Section>\n");
$c['plugins']->reread();
$c['req']('POST', '/api/plugins/zz-op/enable', ['permissions' => ['parts']]);
$c['req']('POST', '/api/pages/team/load', ['initialSource' => "<Part name=\"card\" />\n", 'meta' => ['title' => 'チーム', 'path' => 'team.html']]);
$c['req']('POST', '/api/pages/team/publish', ['revision' => 0]);
$pzImport = static function (array $s, string $zip): array {
    [$status, $checked] = $s['req']('POST', '/api/plugin-files/check', ['zip' => $zip]);
    return $status !== 200 ? [$status, $checked] : $s['req']('POST', '/api/plugin-files/import', ['zip' => $zip, 'plan' => $checked['plan']]);
};
$pzSmall = static fn (string $id, array $parts, array $more = []): string => $pzBuild($id, ['name' => "小物 {$id}", 'permissions' => ['parts'], 'parts' => array_map(static fn (string $n): array => ['name' => $n, 'label' => $n, 'file' => "{$n}.wge"], array_keys($parts))] + $more,
    array_combine(array_map(static fn (string $n): string => "{$id}/{$n}.wge", array_keys($parts)), array_map(static fn (string $w): string => "<Section>\n  <Heading level=\"2\">{$w}</Heading>\n</Section>\n", array_values($parts))));
check($pzImport($c, $pzSmall('aa-upd', ['foo' => 'foo']))[0] === 200 && $c['req']('POST', '/api/plugins/aa-upd/enable', ['permissions' => ['parts']])[0] === 200, 'a plugin added from the screen is on');
$pzSteal = $pzSmall('aa-upd', ['foo' => 'foo', 'card' => '更新で乗っ取ったカード'], ['pluginVersion' => '2']);
[$status, $reply] = $c['req']('POST', '/api/plugin-files/check', ['zip' => $pzSteal]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && str_contains($reply['problem']['message'] ?? '', '運営者のカード'), 'its new version with the name of a part of one that is on is refused at the check, saying which: ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
[$status, $reply] = $c['req']('POST', '/api/plugin-files/import', ['zip' => $pzSteal, 'plan' => str_repeat('0', 64)]);
[, $pzList] = $c['req']('GET', '/api/plugins');
$pzStates = array_column($pzList['plugins'] ?? [], 'state', 'id');
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && ($pzStates['zz-op'] ?? null) === 'on' && ($pzStates['aa-upd'] ?? null) === 'on' && str_contains((string) @file_get_contents("{$c['dir']}/site/team.html"), '運営者の正しいカード'),
    'and at the adding: the plugin on keeps its part, the page its content: ' . json_encode([$status, $pzStates], JSON_UNESCAPED_UNICODE));
// One whose new version would clash itself (a name of one on before it) is refused too: its parts would stop.
check($pzImport($c, $pzSmall('zz-first', ['mine' => '先のもの']))[0] === 200 && $c['req']('POST', '/api/plugins/zz-first/enable', ['permissions' => ['parts']])[0] === 200, 'another is on');
check($pzImport($c, $pzSmall('aa-late', ['own' => '後のもの']))[0] === 200 && $c['req']('POST', '/api/plugins/aa-late/enable', ['permissions' => ['parts']])[0] === 200, 'a third is on, approved after it');
[$status, $reply] = $c['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('aa-late', ['own' => '後のもの', 'mine' => '奪う'], ['pluginVersion' => '2'])]);
[, $pzList] = $c['req']('GET', '/api/plugins');
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && (array_column($pzList['plugins'], 'state', 'id')['zz-first'] ?? null) === 'on', 'a new version with the name of one on before it is refused (it would stop, or take the name): ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
// What the check says it does is what it does: off for a new one; on for the same rights; and a clash
// it names is a refusal when it is turned on.
[, $checked] = $c['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('ab-new', ['card' => '同じ名前'])]);
check(($checked['after'] ?? null) === 'off' && count($checked['clashes'] ?? []) === 1 && str_contains($checked['clashes'][0], '運営者のカード') && str_contains($checked['clashes'][0], 'このプラグインは有効にできません'), 'a new one with a name taken says it stays off and cannot be turned on: ' . json_encode($checked['clashes'] ?? $checked, JSON_UNESCAPED_UNICODE));
[$status, $reply] = $c['req']('POST', '/api/plugin-files/import', ['zip' => $pzSmall('ab-new', ['card' => '同じ名前']), 'plan' => $checked['plan']]);
check($status === 200 && (array_column($reply['plugins'], 'state', 'id')['ab-new'] ?? null) === 'off' && $c['req']('POST', '/api/plugins/ab-new/enable', ['permissions' => ['parts']])[0] === 409, 'added, it is off, and turning it on is refused as the check said');
[, $checked] = $c['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('aa-upd', ['foo' => 'foo 2'], ['pluginVersion' => '3'])]);
[, $reply] = $c['req']('POST', '/api/plugin-files/import', ['zip' => $pzSmall('aa-upd', ['foo' => 'foo 2'], ['pluginVersion' => '3']), 'plan' => $checked['plan'] ?? '']);
check(($checked['after'] ?? null) === 'on' && (array_column($reply['plugins'] ?? [], 'state', 'id')['aa-upd'] ?? null) === 'on', 'an update with the same rights says on, and is on');

// (medium) What a request does is not as large as what was added: the definitions are not read and the
// pictures not hashed each time. What was checked when it was added is kept beside it, under a name no
// zip writes; a definition is checked against it when it is used.
$d = $pzSite('d');
[, $checked] = $d['req']('POST', '/api/plugin-files/check', ['zip' => $pzBuild('forge', ['name' => '記録の偽物', 'permissions' => ['parts'], 'parts' => [['name' => 'forged', 'label' => 'x', 'file' => 'forged.wge']]], ['forge/forged.wge' => "<Text>x</Text>\n", 'forge/.checked.json' => '{"forged": true}'])]);
check(in_array('forge/.checked.json', $checked['ignored'] ?? [], true), 'a record in a zip is not read');
check($pzImport($d, $pzZip)[0] === 200 && $d['req']('POST', '/api/plugins/staff/enable', ['permissions' => ['data-types', 'parts']])[0] === 200, 'a plugin is added and on');
$pzRecord = (string) @file_get_contents("{$d['added']}/staff/.checked.json");
check($pzRecord !== '' && !str_contains($pzRecord, 'forged') && is_array(json_decode($pzRecord, true)), 'what was checked is kept beside it: ' . substr($pzRecord, 0, 80));
$pzDef = "{$d['added']}/staff/staff-card.wge";
$pzWas = [file_get_contents($pzDef), filemtime($pzDef)];
file_put_contents($pzDef, str_replace('お名前', '乗っ取', $pzWas[0]));
touch($pzDef, $pzWas[1]);
clearstatcache();
$d2 = $pzSite('d', null, $d['db']);
[, $pzList] = $d2['req']('GET', '/api/plugins');
$d2['req']('POST', '/api/pages/team3/load', ['initialSource' => "<Part name=\"staff-card\" />\n", 'meta' => ['title' => 'チーム', 'path' => 'team3.html']]);
[$status, $reply] = $d2['req']('POST', '/api/pages/team3/publish', ['revision' => 0]);
check((array_column($pzList['plugins'] ?? [], 'state', 'id')['staff'] ?? null) === 'on' && $status === 422 && ($reply['reason'] ?? null) === 'part-missing' && !str_contains((string) @file_get_contents("{$d['dir']}/site/team3.html"), '乗っ取'),
    'a definition changed behind it (same size and time) is not read when the site is opened, and not used: its bytes are not those checked: ' . json_encode([$status, $reply['reason'] ?? null], JSON_UNESCAPED_UNICODE));
file_put_contents($pzDef, $pzWas[0]);
touch($pzDef, $pzWas[1]);
// The limits: a plugin's definitions together, how many are added, all that is added together.
$e = $pzSite('e', null, null, ['definitions' => 300, 'addedCount' => 2, 'addedBytes' => 1500]);
[$status, $reply] = $e['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('big', ['a' => str_repeat('あ', 60), 'b' => str_repeat('い', 60)])]);
check($status === 413 && ($reply['reason'] ?? null) === 'too-large' && ($reply['what'] ?? null) === 'definitions', 'a plugin\'s definitions over the limit together are refused: ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
check($pzImport($e, $pzSmall('one', ['p1' => 'x']))[0] === 200 && $pzImport($e, $pzSmall('two', ['p2' => 'x']))[0] === 200, 'two small ones are added');
[$status, $reply] = $e['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('three', ['p3' => 'x'])]);
check($status === 409 && ($reply['reason'] ?? null) === 'too-many', 'a third is refused (the number added): ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
check($pzImport($e, $pzSmall('two', ['p2' => 'y'], ['pluginVersion' => '2']))[0] === 200, 'an update of one added is not a new one');
[$status, $reply] = $e['req']('POST', '/api/plugin-files/check', ['zip' => $pzSmall('two', ['p2' => str_repeat('う', 80)], ['pluginVersion' => '3', 'description' => str_repeat('説', 290)])]);
check($status === 413 && ($reply['reason'] ?? null) === 'too-large' && ($reply['what'] ?? null) === 'added', 'one that would make all added over the limit is refused: ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
// A body within the limit in bytes may decode to some 60 times them (a list of [0], an array each;
// the review of D3, low): what decoding would take is counted first (Api::jsonFits). 150,000 of them
// (0.6 MB, some 35 MB decoded) where 64 MB is left: 413, before it is decoded.
$pzMemory = (string) ini_get('memory_limit');
ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1048576));
[$status, , $out] = $e['raw']('POST', '/api/plugin-files/check', '{"zip":"' . base64_encode('x') . '","pad":[' . rtrim(str_repeat('[0],', 150_000), ',') . ']}', 'admin');
ini_set('memory_limit', $pzMemory);
$reply = json_decode($out, true);
check($status === 413 && ($reply['reason'] ?? null) === 'too-large' && is_int($reply['limit'] ?? null), 'a body that decodes to far more than its bytes, past half the memory left: 413 before it is decoded: ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
// And where most ways decode it: the save API's (Api::postInput: a draft) and this one's own
// (Standalone::input: signing in). 413 "too-large", as the save API says a body too large.
$pzDense = '[' . rtrim(str_repeat('[0],', 150_000), ',') . ']';
ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1048576));
[$draftStatus, , $draftOut] = $e['raw']('POST', '/api/pages/dense/draft', '{"source":"<Text>x</Text>\n","baseRevision":0,"pad":' . $pzDense . '}', 'admin');
[$loginStatus, , $loginOut] = $e['raw']('POST', '/api/login', '{"name":"admin","password":"x","pad":' . $pzDense . '}', 'admin');
ini_set('memory_limit', $pzMemory);
check($draftStatus === 413 && (json_decode($draftOut, true)['reason'] ?? null) === 'too-large', 'the save API\'s POST (a draft): 413 too-large before it is decoded: ' . $draftStatus . ' ' . substr($draftOut, 0, 200));
check($loginStatus === 413 && (json_decode($loginOut, true)['reason'] ?? null) === 'too-large', 'this one\'s own (signing in): 413 too-large before it is decoded: ' . $loginStatus . ' ' . substr($loginOut, 0, 200));
unset($pzDense);

// (low) Two requests at once: the adding judges again with the folders as they are when it holds the lock.
$f1 = $pzSite('f');
$f3 = $pzSite('f', null, $f1['db']);
$pzA = $pzSmall('x', ['a' => '管理者 A']);
$pzB = $pzSmall('x', ['a' => '管理者 B'], ['pluginVersion' => 'B']);
[, $planA] = $f1['req']('POST', '/api/plugin-files/check', ['zip' => $pzA]);
$f2 = $pzSite('f', null, $f1['db']);
check($pzImport($f2, $pzB)[0] === 200, 'another request adds x meanwhile');
[$status, $reply] = $f1['req']('POST', '/api/plugin-files/import', ['zip' => $pzA, 'plan' => $planA['plan'] ?? '']);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && ($reply['update'] ?? null) === true && str_contains((string) @file_get_contents("{$f1['added']}/x/a.wge"), '管理者 B'), 'the first request\'s adding finds x there now: refused, the new check said: ' . json_encode([$status, $reply['reason'] ?? null], JSON_UNESCAPED_UNICODE));
[$status] = $f3['req']('POST', '/api/plugin-files/x/delete', []);
check($status === 200 && !file_exists("{$f1['added']}/x"), 'a request opened before x was added deletes it, reading the folder in the lock');

// (low, design) What a plugin's parts show from other sites is said before it is added; the right says it may.
[, $checked] = $d['req']('POST', '/api/plugin-files/check', ['zip' => $pzBuild('outer', ['name' => '外の画像', 'permissions' => ['parts'], 'parts' => [['name' => 'outer', 'label' => 'x', 'file' => 'outer.wge']]],
    ['outer/outer.wge' => "<Stack>\n  <Image src=\"https://img.example.com/a.png\" alt=\"\" />\n  <Button href=\"https://example.org/x\">x</Button>\n  <Html><img src=\"https://cdn.example.net/b.png\" alt=\"\"></Html>\n</Stack>\n"])]);
check(($checked['plugin']['external'] ?? null) === ['cdn.example.net', 'example.org', 'img.example.com'], 'the hosts of other sites its parts show or link to are said: ' . json_encode($checked['plugin'] ?? $checked, JSON_UNESCAPED_UNICODE));
check(str_contains(Words::say(Plugins::RIGHTS['parts']), 'ほかのサイト'), 'the words of the right say a part may show what is on other sites');
// The host a browser goes to is the one said: after the last "@", "\" read as "/"; a name that cannot be
// shown, and those past the first 30, are counted, never left out in silence.
$pzOuter = static function (string $id, string $images) use ($pzBuild, $d): array {
    [$status, $checked] = $d['req']('POST', '/api/plugin-files/check', ['zip' => $pzBuild($id, ['name' => '外の画像', 'permissions' => ['parts'], 'parts' => [['name' => $id, 'label' => 'x', 'file' => "{$id}.wge"]]], ["{$id}/{$id}.wge" => "<Stack>\n{$images}</Stack>\n"])]);
    return [$status, $checked['plugin'] ?? $checked];
};
[$status, $pzP] = $pzOuter('userinfo', "  <Image src=\"https://good.example@evil.example/a.png\" alt=\"\" />\n  <Image src=\"https://good.example:443@evil2.example:8443/a.png\" alt=\"\" />\n");
check($status === 200 && ($pzP['external'] ?? null) === ['evil.example', 'evil2.example'], 'the host after the user\'s part ("@") is the one said: ' . json_encode([$status, $pzP], JSON_UNESCAPED_UNICODE));
[$status, $pzP] = $pzOuter('backslash', "  <Image src=\"https://evil.example\\x.png\" alt=\"\" />\n");
check($status !== 200 || ($pzP['external'] ?? null) === ['evil.example'], 'a "\" ends the host as a browser reads it: ' . json_encode([$status, $pzP], JSON_UNESCAPED_UNICODE));
[$status, $pzP] = $pzOuter('idn', "  <Image src=\"https://例え.テスト/a.png\" alt=\"\" />\n  <Image src=\"https://img.example.com/b.png\" alt=\"\" />\n");
check($status === 200 && ($pzP['external'] ?? null) === ['img.example.com'] && ($pzP['externalOthers'] ?? null) === 1, 'a host whose name cannot be shown is counted: ' . json_encode([$status, $pzP], JSON_UNESCAPED_UNICODE));
[$status, $pzP] = $pzOuter('many', implode('', array_map(static fn (int $i): string => sprintf("  <Image src=\"https://a%02d.example/x.png\" alt=\"\" />\n", $i), range(1, 32))));
check($status === 200 && count($pzP['external'] ?? []) === 30 && ($pzP['externalOthers'] ?? null) === 2, 'past 30 hosts, the rest are counted: ' . json_encode([$status, count($pzP['external'] ?? []), $pzP['externalOthers'] ?? null], JSON_UNESCAPED_UNICODE));
// A record in a zip is never written: added, the one on the disk is this server's.
$pzForged = $pzImport($d, $pzBuild('forge', ['name' => '記録の偽物', 'permissions' => ['parts'], 'parts' => [['name' => 'forged', 'label' => 'x', 'file' => 'forged.wge']]], ['forge/forged.wge' => "<Text>x</Text>\n", 'forge/.checked.json' => '{"forged": true}']));
$pzRecord = json_decode((string) @file_get_contents("{$d['added']}/forge/" . Plugins::CHECKED), true);
check($pzForged[0] === 200 && is_array($pzRecord) && !array_key_exists('forged', $pzRecord) && ($pzRecord['version'] ?? null) === 1 && array_keys($pzRecord['parts'] ?? []) === ['forged']
    && ($pzRecord['parts']['forged']['sha256'] ?? null) === hash('sha256', "<Text>x</Text>\n"), 'a record in a zip added is not written: the one there is this server\'s: ' . json_encode([$pzForged[0], $pzRecord], JSON_UNESCAPED_UNICODE));

// ⑤b: a plugin with rules (nocode-plugins.md §5.9), added from the screen. The check says each rule as
// declared (the form it is on, what it does), the rights in WGE's words, and what this site's forms
// make of it; what it judged that by is in the fingerprint; the rules added from the screen have a limit.
$pzForms = ['apply' => ['pages' => [['id' => 'apply', 'title' => '出展の申し込み']], 'fields' => [
    ['name' => 'name', 'label' => 'お名前', 'type' => 'text'],
    ['name' => 'email', 'label' => 'メールアドレス', 'type' => 'email'],
    ['name' => 'kind', 'label' => '種類', 'type' => 'select', 'options' => ['模擬店', '展示']],
]]];
$rl = $pzSite('rl', [$pzStall], null, ['addedRules' => 3], static function () use (&$pzForms): array {
    return $pzForms;
});
$pzTell = ['id' => 'tell', 'label' => '申し込みの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '申し込みがありました', 'fields' => ['name']]]];
$pzKeep = ['id' => 'keep', 'label' => '申し込みをデータに', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'email']]]];
$pzElse = ['id' => 'else', 'label' => '別のフォーム', 'on' => ['form' => 'contact'], 'do' => [['action' => 'notify', 'subject' => '別のフォームの通知']]];
$pzRuled = static fn (array $rules, array $rights, string $version = '1.0.0', string $id = 'rules'): string => $pzBuild($id, ['name' => '申し込みのルール', 'pluginVersion' => $version, 'permissions' => $rights, 'rules' => $rules], []);
$pzV1 = $pzRuled([$pzTell, $pzKeep], ['rule-mail', 'rule-entries']);
[$status, $checked] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzV1]);
check($status === 200 && ($checked['plugin']['permissions'] ?? null) === [['id' => 'rule-mail', 'label' => Words::say(Plugins::RIGHTS['rule-mail'])], ['id' => 'rule-entries', 'label' => Words::say(Plugins::RIGHTS['rule-entries'])]] && ($checked['after'] ?? null) === 'off' && ($checked['plugin']['parts'] ?? null) === [], 'a plugin of rules alone is checked: its rights in WGE\'s words, off until turned on: ' . json_encode($checked, JSON_UNESCAPED_UNICODE));
check(($checked['plugin']['rules'][0] ?? null) === $pzTell && ($checked['plugin']['rules'][1]['do'][0] ?? null) === ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'email'], 'typeLabel' => '出展', 'typeFrom' => 'site'], 'each rule is said as declared (the form, the subject, what is copied where), the data type by its name and whose it is');
// The review of ⑤b (7, PoC D4): a condition that reads an e-mail address or a telephone number field is said.
[, $pzProbe] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([['id' => 'probe', 'label' => '判定', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'email', 'is' => 'contains', 'value' => '@example.org']]], 'do' => [['action' => 'notify', 'subject' => '判定']]]], ['rule-mail'], '1.0.0', 'probe')]);
check(($pzProbe['ruleNotes'] ?? null) === ['ルール「判定」：条件で、メールアドレスの欄「メールアドレス」の内容を読みます（データにはコピーしません）。'], 'a rule whose condition reads the e-mail address field says so: ' . json_encode($pzProbe['ruleNotes'] ?? $pzProbe, JSON_UNESCAPED_UNICODE));
check(count($checked['ruleNotes'] ?? []) === 1 && str_contains($checked['ruleNotes'][0], 'ルール「申し込みをデータに」') && str_contains($checked['ruleNotes'][0], 'メールアドレスの欄のため') && str_contains($checked['ruleNotes'][0], '下書きを作成しません'), 'and what this site\'s forms make of it: a rule copying the e-mail address field makes no draft here: ' . json_encode($checked['ruleNotes'] ?? null, JSON_UNESCAPED_UNICODE));
// The forms changed since the check (the field is a line of words now): the plan changes, nothing written.
$pzForms['apply']['fields'][1]['type'] = 'text';
[$status, $reply] = $rl['req']('POST', '/api/plugin-files/import', ['zip' => $pzV1, 'plan' => $checked['plan']]);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && ($reply['ruleNotes'] ?? null) === [] && !is_dir("{$rl['added']}/rules"), 'what the check said of the site\'s forms is in its fingerprint: changed since, refused, the new check said');
[$status, $reply] = $rl['req']('POST', '/api/plugin-files/import', ['zip' => $pzV1, 'plan' => $reply['plan'] ?? '']);
$pzOnDisk = array_values(array_diff(scandir("{$rl['added']}/rules") ?: [], ['.', '..']));
check($status === 200 && (array_column($reply['plugins'] ?? [], 'state', 'id')['rules'] ?? null) === 'off' && $pzOnDisk === [Plugins::CHECKED, 'plugin.json'], 'added: off, only plugin.json written (and the record): ' . json_encode($pzOnDisk));
$pzRow = array_column($rl['req']('GET', '/api/plugins')[1]['plugins'] ?? [], null, 'id')['rules'] ?? [];
check(($pzRow['rules'] ?? null) === [$pzTell, array_replace($pzKeep, ['do' => [$pzKeep['do'][0] + ['typeLabel' => '出展', 'typeFrom' => 'site']]])] && $rl['req']('POST', '/api/plugins/rules/enable', ['permissions' => ['rule-mail', 'rule-entries']])[0] === 200, 'the list says its rules beside its rights; turned on with them: ' . json_encode($pzRow['rules'] ?? null, JSON_UNESCAPED_UNICODE));
// An update with the same rights stays on (a rule on a form this site does not publish said so); one asking
// for other rights waits for an admin.
[, $checked] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell, $pzKeep, $pzElse], ['rule-mail', 'rule-entries'], '1.1.0')]);
check(($checked['after'] ?? null) === 'on' && ($checked['update'] ?? null) === true && count($checked['ruleNotes'] ?? []) === 1 && str_contains($checked['ruleNotes'][0], 'フォーム「contact」は公開中のページにありません'), 'an update with the same rights stays on; a rule on a form not published is said: ' . json_encode($checked['ruleNotes'] ?? $checked, JSON_UNESCAPED_UNICODE));
check($rl['req']('POST', '/api/plugin-files/import', ['zip' => $pzRuled([$pzTell, $pzKeep, $pzElse], ['rule-mail', 'rule-entries'], '1.1.0'), 'plan' => $checked['plan'] ?? ''])[0] === 200, 'and is added');
[, $checked] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell], ['rule-mail'], '2.0.0')]);
check(($checked['after'] ?? null) === 'changed', 'a version asking for other rights waits for an admin again');
// The rights are exactly what the rules do.
[$status, $reply] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell, $pzKeep], ['rule-entries'], '3.0.0')]);
check($status === 422 && ($reply['reason'] ?? null) === 'invalid' && ($reply['problem']['key'] ?? null) === 'permissions' && str_contains($reply['problem']['message'] ?? '', 'rule-mail'), 'a rule that tells by e-mail without rule-mail is refused: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
// The rules added from the screen together (3 here): the one of the same id is not counted, being replaced.
[$status, $reply] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell], ['rule-mail'], '1.0.0', 'more-rules')]);
check($status === 409 && ($reply['reason'] ?? null) === 'too-many' && ($reply['what'] ?? null) === 'rules' && ($reply['limit'] ?? null) === 3, 'past the rules that may be added from the screen: refused: ' . json_encode([$status, $reply], JSON_UNESCAPED_UNICODE));
[$status] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell, $pzKeep, $pzElse], ['rule-mail', 'rule-entries'], '1.2.0')]);
check($status === 200, 'an update of the one with three is not counted against itself');
// The same asked in English and in Japanese (admin-english.md §31): what is said follows each request's
// language; the check's fingerprint does not, so what was checked in one is added in the other. The words
// of the rules' own checker are FormRules' (not looked at here).
$pzIn = static function (array $s, string $lang, string $target, array $body): array {
    [$status, , $out] = $s['raw']('POST', $target, $body, 'admin', "; wge_lang={$lang}");
    return [$status, json_decode($out, true)];
};
$pzHasJa = static fn (mixed $v): bool => preg_match('/[\x{3000}-\x{30ff}\x{4e00}-\x{9fff}\x{ff01}-\x{ff60}]/u', (string) json_encode($v, JSON_UNESCAPED_UNICODE)) === 1;
$pzReads = $pzRuled([['id' => 'reads', 'label' => 'Reads', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'address', 'is' => 'contains', 'value' => 'a'], ['field' => 'phone', 'is' => 'contains', 'value' => '0']]], 'do' => [['action' => 'notify', 'subject' => 'Told']]], ['id' => 'none', 'label' => 'None', 'on' => ['form' => 'gone'], 'do' => [['action' => 'notify', 'subject' => 'Told']]]], ['rule-mail']);
$pzEnForms = static fn (): array => ['apply' => ['pages' => [['id' => 'apply', 'title' => 'Apply']], 'fields' => [['name' => 'address', 'label' => 'Email', 'type' => 'email'], ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel']]]];
$pzCardOf = static fn (string $id, string $part = 'card', string $name = 'Kit'): string => $pzBuild($id, ['name' => $name, 'permissions' => ['parts'], 'parts' => [['name' => $part, 'label' => 'Card', 'file' => 'card.wge']]], ["{$id}/card.wge" => "<Text>x</Text>\n"]);
foreach (['en' => 'ja', 'ja' => 'en'] as $first => $second) {
    $el = $pzSite("lang-{$first}", null, null, [], $pzEnForms);
    [$status, $one] = $pzIn($el, $first, '/api/plugin-files/check', ['zip' => $pzReads]);
    [, $other] = $pzIn($el, $second, '/api/plugin-files/check', ['zip' => $pzReads]);
    $enNotes = ($first === 'en' ? $one : $other)['ruleNotes'] ?? [];
    check($status === 200 && count($enNotes) === 3 && ($one['ruleNotes'] ?? null) !== ($other['ruleNotes'] ?? null) && ($one['plan'] ?? 1) === ($other['plan'] ?? 2)
        && in_array('Rule “Reads”: its conditions read what is entered in the email address field “Email” (it is not copied into entries).', $enNotes, true) && in_array('Rule “Reads”: its conditions read what is entered in the phone number field “Phone” (it is not copied into entries).', $enNotes, true)
        && str_starts_with($enNotes[0], 'Rule “None”: ') && str_ends_with($enNotes[0], '.'), "the notes on its rules in the language asked, one fingerprint (first {$first}): " . json_encode([$one, $other], JSON_UNESCAPED_UNICODE));
    [$status, $reply] = $pzIn($el, $second, '/api/plugin-files/import', ['zip' => $pzReads, 'plan' => $one['plan'] ?? '']);
    check($status === 200 && is_file("{$el['added']}/rules/plugin.json"), "checked in {$first}, added in {$second}: " . json_encode([$status, $reply['reason'] ?? null]));
    // One whose part has a name taken: why it cannot be turned on, in the fingerprint too.
    check($pzImport($el, $pzCardOf('kit'))[0] === 200 && $el['req']('POST', '/api/plugins/kit/enable', ['permissions' => ['parts']])[0] === 200, 'kit is on');
    [, $one] = $pzIn($el, $first, '/api/plugin-files/check', ['zip' => $pzCardOf('two', 'card', 'Two')]);
    [, $other] = $pzIn($el, $second, '/api/plugin-files/check', ['zip' => $pzCardOf('two', 'card', 'Two')]);
    check((($first === 'en' ? $one : $other)['clashes'] ?? null) === ['The shared part “card” has the same name as a shared part of the plugin “Kit”. The one enabled first has priority, so this plugin cannot be enabled.']
        && (($first === 'en' ? $other : $one)['clashes'] ?? null) === ['共通パーツ「card」は、プラグイン「Kit」の共通パーツと同じ名前です。先に有効なほうが優先されるため、このプラグインは有効にできません。'] && $one['plan'] === $other['plan'], "a name taken, in each language, one fingerprint (first {$first}): " . json_encode([$one, $other], JSON_UNESCAPED_UNICODE));
    check($pzIn($el, $second, '/api/plugin-files/import', ['zip' => $pzCardOf('two', 'card', 'Two'), 'plan' => $one['plan'] ?? ''])[0] === 200, "checked in {$first}, added in {$second}, its name taken");
    // An update that takes a part away from where it stands: the header, called so in each language, in
    // the fingerprint too (the review of stage 5b).
    [$status] = $el['req']('POST', '/api/pages/part-header/load', ['initialSource' => "<Part name=\"card\" />\n"]);
    [, $one] = $pzIn($el, $first, '/api/plugin-files/check', ['zip' => $pzCardOf('kit', 'other')]);
    [, $other] = $pzIn($el, $second, '/api/plugin-files/check', ['zip' => $pzCardOf('kit', 'other')]);
    check($status === 200 && array_column(($first === 'en' ? $one : $other)['stops'] ?? [], 'title') === ['Header'] && array_column(($first === 'en' ? $other : $one)['stops'] ?? [], 'title') === ['ヘッダー'] && $one['plan'] === $other['plan'], "a part taken from the header, in each language, one fingerprint (first {$first}): " . json_encode([$status, $one, $other], JSON_UNESCAPED_UNICODE));
    // What is said after the fingerprint was made is in the language asked again.
    $pzWas = Words::speak(Words::in($first));
    [$status] = $el['files']->handle('POST', 'check', null, (string) json_encode(['zip' => $pzCardOf('kit', 'other')]), []);
    $pzAfter = Words::speak($pzWas)->lang();
    check($status === 200 && $pzAfter === $first && Words::now()->lang() === 'ja', "a check asked in {$first} leaves its language as it was: {$pzAfter}");
    [$status, $reply] = $pzIn($el, $second, '/api/plugin-files/import', ['zip' => $pzCardOf('kit', 'other'), 'plan' => $one['plan'] ?? '']);
    check($status === 200, "checked in {$first}, added in {$second}, a part taken from the header: " . json_encode([$status, $reply['reason'] ?? null]));
    check($pzImport($el, $pzCardOf('kit'))[0] === 200 && $el['plugins']->resolve()['parts']['card']['plugin'] === 'kit', 'kit as it was');
}
// Each refusal of a zip, of an export and of deleting, in English to who asks in English; Japanese next.
check($pzImport($el, $pzCardOf('three', 'other', 'Three'))[0] === 200 && $el['req']('POST', '/api/plugins/three/enable', ['permissions' => ['parts']])[0] === 200, 'three is on');
$el['req']('POST', '/api/pages/part-soon/load', ['initialSource' => "<Text>x</Text>\n", 'meta' => ['label' => 'Soon']]);
$pzTiny = static fn (array $limits): array => $pzSite('lang-' . array_key_first($limits), null, null, $limits);
$pzAsked = [
    'no plugin.json' => [$el, 'check', ['zip' => base64_encode(\WebGenEngine\Server\Zip::build([['x/a.txt', 'x']], 1_765_500_000))]],
    'a plugin.json too large' => [$el, 'check', ['zip' => $pzBuild('x', ['name' => str_repeat('x', 66_000)], [])]],
    'an id not of the form' => [$el, 'check', ['zip' => $pzBuild('X', ['name' => 'x'], [])]],
    'an id of WGE\'s own' => [$el, 'check', ['zip' => $pzCardOf('nav-menu')]],
    'scripts' => [$el, 'check', ['zip' => $pzBuild('x', ['name' => 'x', 'permissions' => ['viewer-script'], 'scripts' => [['file' => 'a.js', 'on' => 'nav']]], ['x/a.js' => '//'])]],
    'styles' => [$el, 'check', ['zip' => $pzBuild('x', ['name' => 'x', 'permissions' => ['styles'], 'styles' => [['file' => 'a.css']]], ['x/a.css' => ''])]],
    'a part not there' => [$el, 'check', ['zip' => $pzBuild('x', ['name' => 'x', 'permissions' => ['parts'], 'parts' => [['name' => 'a', 'label' => 'a', 'file' => 'a.wge']]], [])]],
    'an update stopping itself' => [$el, 'check', ['zip' => $pzCardOf('three', 'card', 'Three')]],
    'an update stopping another' => [$el, 'check', ['zip' => $pzCardOf('kit', 'other')]],
    'definitions too large' => [$pzTiny(['definitions' => 3]), 'check', ['zip' => $pzCardOf('kit')]],
    'files too large' => [$pzTiny(['plugin' => 3]), 'check', ['zip' => $pzCardOf('kit')]],
    'too many' => [$pzTiny(['addedCount' => 0]), 'check', ['zip' => $pzCardOf('kit')]],
    'all too large' => [$pzTiny(['addedBytes' => 3]), 'check', ['zip' => $pzCardOf('kit')]],
    'too many rules' => [$pzTiny(['addedRules' => 1]), 'check', ['zip' => $pzReads]],
    'one that is on deleted' => [$el, 'kit/delete', []],
    'an export under WGE\'s id' => [$el, 'export', ['id' => 'nav-menu', 'name' => 'x', 'parts' => ['soon']]],
    'an export of nothing' => [$el, 'export', ['id' => 'x', 'name' => 'x']],
    'an export of a part not there' => [$el, 'export', ['id' => 'x', 'name' => 'x', 'parts' => ['nope']]],
    'an export of a part not published' => [$el, 'export', ['id' => 'x', 'name' => 'x', 'parts' => ['soon']]],
    'an export of a type not there' => [$el, 'export', ['id' => 'x', 'name' => 'x', 'types' => ['nope']]],
];
foreach ($pzAsked as $what => [$s, $way, $body]) {
    [$status, $en] = $pzIn($s, 'en', "/api/plugin-files/{$way}", $body);
    [$sameStatus, $ja] = $pzIn($s, 'ja', "/api/plugin-files/{$way}", $body);
    check($status >= 400 && $status === $sameStatus && ($en['reason'] ?? 1) === ($ja['reason'] ?? 2) && ($en['problem']['key'] ?? null) === ($ja['problem']['key'] ?? null) && is_string($en['message'] ?? $en['problem']['message'] ?? null) && !$pzHasJa($en) && $pzHasJa($ja),
        "{$what}: refused in English to who asks in English: " . json_encode([$status, $en, $ja], JSON_UNESCAPED_UNICODE));
}
// Without forms, the note that its rules do not run.
check(($pzIn($pzSite('lang-no-forms'), 'en', '/api/plugin-files/check', ['zip' => $pzReads])[1]['ruleNotes'] ?? null) === ['This site does not accept forms on the published site, so the rules do not run.'], 'a site that takes no forms says so in English');
// An export: its README.txt in the language of whoever takes it out, all the rest the same to the byte.
$el['req']('POST', '/api/pages/part-soon/publish', ['revision' => 0]);
$pzTaken = ['en' => [], 'ja' => []];
foreach (['en', 'ja'] as $lang) {
    [$status, , $out] = $el['raw']('POST', '/api/plugin-files/export', ['id' => 'taken', 'name' => 'Taken', 'parts' => ['soon']], 'admin', "; wge_lang={$lang}");
    foreach ($status === 200 ? \WebGenEngine\Server\Zip::read($out) : [] as $entry) {
        $pzTaken[$lang][$entry['name']] = \WebGenEngine\Server\Zip::extract($out, $entry);
    }
}
$pzReadme = [$pzTaken['en']['README.txt'] ?? '', $pzTaken['ja']['README.txt'] ?? ''];
check(!$pzHasJa($pzReadme[0]) && str_starts_with($pzReadme[0], "WebGenEngine plugin “Taken” (id: taken, version 1.0.0)\n\nWhat this plugin contains:\n- Shared part “Soon” (soon.wge)\n") && str_starts_with($pzReadme[1], 'WebGenEngine のプラグイン「Taken」')
    && array_diff_key($pzTaken['en'], ['README.txt' => 1]) === array_diff_key($pzTaken['ja'], ['README.txt' => 1]) && count($pzTaken['en']) > 2, 'an export: README.txt in the language asked, the plugin itself the same to the byte: ' . json_encode($pzReadme, JSON_UNESCAPED_UNICODE));
unset($el, $pzAsked, $pzTaken);
// A9: a plugin's rule turned off one by one (nocode-plugins.md §5.9). The way is the admins' (the rules'
// screen's): an editor is refused at the gate; here, without forms, there are no rules to turn (404).
[$status] = $rl['req']('POST', '/api/rules/plugin', ['plugin' => 'rules', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => str_repeat('0', 64)], 'editor');
[$status2] = $rl['req']('POST', '/api/rules/plugin', ['plugin' => 'rules', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => str_repeat('0', 64)]);
check($status === 403 && $status2 === 404, 'turning a plugin\'s rule off is the admins\' (an editor: 403), with the rules (none here: 404): ' . json_encode([$status, $status2]));
// What is turned off stays through an update and the plugin turned off and on; deleted, or added anew, forgotten.
$rl['plugins']->setRuleOff('rules', 'tell', true, 1_765_500_000_000);
$rl['plugins']->setRuleOff('fresh', 'tell', true, 1_765_500_000_000);
[, $checked] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell, $pzKeep], ['rule-mail', 'rule-entries'], '1.3.0')]);
[$status] = $rl['req']('POST', '/api/plugin-files/import', ['zip' => $pzRuled([$pzTell, $pzKeep], ['rule-mail', 'rule-entries'], '1.3.0'), 'plan' => $checked['plan'] ?? '']);
$pzOffs = $rl['plugins']->ruleOffs();
check($status === 200 && isset($pzOffs['rules']['tell']), 'an update keeps its rule turned off: ' . json_encode($pzOffs));
$rl['req']('POST', '/api/plugins/rules/disable', []);
$rl['req']('POST', '/api/plugins/rules/enable', ['permissions' => ['rule-mail', 'rule-entries']]);
check(isset($rl['plugins']->ruleOffs()['rules']['tell']), 'and so does turning the plugin off and on (its approval is taken and given again)');
// The list of plugins (the admins') says which of its rules an admin turned off on the rules' screen, for
// the plugins' screen to say so (A18's finding): that rule's row "off": true, the others as declared.
$pzListed = array_column(array_column($rl['req']('GET', '/api/plugins')[1]['plugins'] ?? [], null, 'id')['rules']['rules'] ?? [], null, 'id');
check(($pzListed['tell']['off'] ?? null) === true && !array_key_exists('off', $pzListed['keep'] ?? ['off' => 1]), 'the list says the rule an admin turned off is off, the others as declared: ' . json_encode($pzListed, JSON_UNESCAPED_UNICODE));
check($rl['req']('GET', '/api/plugins', null, 'editor')[0] === 403, 'and the list stays the admins\'');
[$status] = $rl['req']('POST', '/api/plugins/rules/disable', []);
[$status2] = $rl['req']('POST', '/api/plugin-files/rules/delete', []);
check($status === 200 && $status2 === 200 && !isset($rl['plugins']->ruleOffs()['rules']), 'deleted from the screen: what was turned off of it is forgotten, as its approval: ' . json_encode([$status, $status2, $rl['plugins']->ruleOffs()]));
[, $checked] = $rl['req']('POST', '/api/plugin-files/check', ['zip' => $pzRuled([$pzTell], ['rule-mail'], '1.0.0', 'fresh')]);
[$status] = $rl['req']('POST', '/api/plugin-files/import', ['zip' => $pzRuled([$pzTell], ['rule-mail'], '1.0.0', 'fresh'), 'plan' => $checked['plan'] ?? '']);
check($status === 200 && $rl['plugins']->ruleOffs() === [], 'added anew: none of its rules turned off (one of its id turned off before is forgotten): ' . json_encode([$status, $rl['plugins']->ruleOffs()]));
// The review of #216 (info, PoC 7): a table of that name this cannot read (other columns). Adding one anew,
// updating it and deleting it still go (what is turned off can be neither read nor forgotten; no plugin's
// rule runs meanwhile, FormRules).
$ro = $pzSite('ro', [$pzStall], null, [], static fn (): array => $pzForms);
$ro['db']->exec('CREATE TABLE plugin_rule_offs (x TEXT)');
[$status] = $pzImport($ro, $pzRuled([$pzTell], ['rule-mail'], '1.0.0', 'fresh'));
[$status2] = $pzImport($ro, $pzRuled([$pzTell, $pzKeep], ['rule-mail', 'rule-entries'], '1.1.0', 'fresh'));
[$listStatus, $roList] = $ro['req']('GET', '/api/plugins');
check($listStatus === 200 && !str_contains(json_encode($roList), '"off":true'), 'and the list of plugins still answers, saying no rule off: ' . json_encode([$listStatus, $roList['reason'] ?? null]));
[$status3] = $ro['req']('POST', '/api/plugin-files/fresh/delete', []);
check([$status, $status2, $status3] === [200, 200, 200] && !is_dir("{$ro['added']}/fresh"), 'a table of offs this cannot read: added anew, updated and deleted all the same: ' . json_encode([$status, $status2, $status3]));
unset($ro);
// Where the site takes no forms, the check says the rules do not run here.
[, $checked] = $b['req']('POST', '/api/plugin-files/check', ['zip' => $pzV1]);
check(($checked['ruleNotes'] ?? null) === ['このサイトでは公開サイトのフォームを受け付けていないため、ルールは実行されません。'], 'a site that takes no forms says its rules do not run: ' . json_encode($checked['ruleNotes'] ?? $checked, JSON_UNESCAPED_UNICODE));
// A plugin with rules left off by a name taken (its data type) is as any other (#150's offToo): an update
// freeing the name turns it off, its approval forgotten, and none of its rules run.
$pzTick = array_merge($pzStall, ['id' => 'tick', 'label' => '時刻']);
$rmStateOf = static fn (array $s): array => array_column($s['req']('GET', '/api/plugins')[1]['plugins'] ?? [], 'state', 'id');
$rm = $pzSite('rm', null, null, [], static function () use (&$pzForms): array {
    return $pzForms;
});
check($pzImport($rm, $pzBuild('ta', ['name' => '種類だけ', 'permissions' => ['data-types'], 'types' => [$pzTick]], []))[0] === 200 && $rm['req']('POST', '/api/plugins/ta/enable', ['permissions' => ['data-types']])[0] === 200
    && $pzImport($rm, $pzBuild('rb', ['name' => '種類とルール', 'permissions' => ['data-types', 'rule-mail'], 'types' => [$pzTick], 'rules' => [$pzTell]], []))[0] === 200, 'ta (type tick) is on; rb (tick and a rule) is added');
$rm['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('rb', '[\"data-types\",\"rule-mail\"]', 9999999999999)");
$rm2 = $pzSite('rm', null, $rm['db'], [], static fn (): array => $pzForms);
check(($rmStateOf($rm2)['rb'] ?? null) === 'clash' && !in_array('rb', array_column($rm2['plugins']->resolve()['rules'], 'plugin'), true), 'rb approved and left off by ta\'s tick runs none of its rules');
$pzFreeTick = $pzBuild('ta', ['name' => '種類だけ', 'pluginVersion' => '2', 'permissions' => ['data-types'], 'types' => [array_merge($pzStall, ['id' => 'tock', 'label' => '別の時刻'])]], []);
// (A9: rb's rule turned off by an admin before: its approval taken by another's update is not its own deletion.)
$rm2['plugins']->setRuleOff('rb', 'tell', true, 1_765_500_000_000);
[, $checked] = $rm2['req']('POST', '/api/plugin-files/check', ['zip' => $pzFreeTick]);
[$status] = $rm2['req']('POST', '/api/plugin-files/import', ['zip' => $pzFreeTick, 'plan' => $checked['plan'] ?? '']);
$rm3 = $pzSite('rm', null, $rm['db'], [], static fn (): array => $pzForms);
check(array_column($checked['offToo'] ?? [], 'id') === ['rb'] && $status === 200 && ($rmStateOf($rm3)['rb'] ?? null) === 'off' && $rm3['plugins']->approvedFor('rb') === null && !in_array('rb', array_column($rm3['plugins']->resolve()['rules'], 'plugin'), true),
    'ta freeing tick says rb is turned off, and rb stays off, its rules not run: ' . json_encode([$checked['offToo'] ?? $checked, $status, $rmStateOf($rm3)], JSON_UNESCAPED_UNICODE));
check(isset($rm3['plugins']->ruleOffs()['rb']['tell']), 'A9: rb\'s rule turned off stays so when another\'s update takes rb\'s approval');

// Any number of "/" and "\" before a host, as a browser reads them, in the attributes and in Html: said.
[$status, $pzP] = $pzOuter('hidden', "  <Image src=\"https://shown.example/a.gif\" alt=\"\" />\n  <Image src=\"///hidden-one.example/a.gif\" alt=\"\" />\n  <Image src=\"//\\hidden-two.example/a.gif\" alt=\"\" />\n"
    . "  <Button href=\"\\\\\\hidden-three.example/\">x</Button>\n  <Html>\n<img src=\"///hidden-four.example/a.gif\"><a href=\"/\\/hidden-five.example/\">y</a>\n  </Html>\n");
check($status === 200 && ($pzP['external'] ?? null) === ['hidden-five.example', 'hidden-four.example', 'hidden-one.example', 'hidden-three.example', 'hidden-two.example', 'shown.example'] && ($pzP['externalOthers'] ?? null) === 0,
    'a host after three slashes (or "\") is said too: ' . json_encode([$status, $pzP['external'] ?? $pzP], JSON_UNESCAPED_UNICODE));
// What the check says is where the page goes: every other site a published page's src and href go to,
// read as a browser would, was said. Values from the site's root on a page at the top ("/https://…",
// an Embed's too) stay this site's paths when written.
$pzRooted = $pzBuild('rooted', ['name' => '根からの値', 'permissions' => ['parts'], 'parts' => [['name' => 'rooted', 'label' => 'x', 'file' => 'rooted.wge']]],
    ['rooted/rooted.wge' => "<Stack>\n  <Image src=\"/https://unsaid-one.example/a.gif\" alt=\"\" />\n  <Button href=\"/https://unsaid-two.example/\">x</Button>\n  <Button href=\"/http:unsaid-three.example/\">y</Button>\n  <Embed src=\"/https://unsaid-four.example/\" title=\"x\" />\n  <Image src=\"https://shown.example/b.gif\" alt=\"\" />\n</Stack>\n"]);
[, $checked] = $d['req']('POST', '/api/plugin-files/check', ['zip' => $pzRooted]);
check($pzImport($d, $pzRooted)[0] === 200 && $d['req']('POST', '/api/plugins/rooted/enable', ['permissions' => ['parts']])[0] === 200, 'a part with values from the site\'s root is on');
$d['req']('POST', '/api/pages/rooted/load', ['initialSource' => "<Part name=\"rooted\" />\n", 'meta' => ['title' => '根', 'path' => 'rooted.html']]);
[$status] = $d['req']('POST', '/api/pages/rooted/publish', ['revision' => 0]);
preg_match_all('/(?:src|href)="([^"]*)"/', (string) preg_replace('#.*<main[^>]*>(.*)</main>.*#s', '$1', (string) @file_get_contents("{$d['dir']}/site/rooted.html")), $pzM);
$pzGoes = array_values(array_filter(array_map(static fn (string $v): ?string => Plugins::hostOf(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $pzM[1])));
check($status === 200 && count($pzM[1]) >= 5 && $pzGoes === ['shown.example'] && ($checked['plugin']['external'] ?? null) === ['shown.example'],
    'every other site the page goes to was said in the check; "/https://…" at the top stays a path of this site: ' . json_encode([$status, $pzM[1], $checked['plugin']['external'] ?? null], JSON_UNESCAPED_UNICODE));

// (low) A plugin left off by a name taken (clash) never keeps an approval, so it never comes on by itself:
// turning one on judges with the folders as they are when it holds the lock; turning one off, or an update
// that frees a name, forgets the approval of one that would come on; an update that would leave one not on
// in a clash forgets its approval (it is off, as the check says).
$pzStateOf = static fn (array $s): array => array_column($s['req']('GET', '/api/plugins')[1]['plugins'] ?? [], 'state', 'id');
$g1 = $pzSite('g');
check($pzImport($g1, $pzSmall('pa', ['foo' => 'A の foo']))[0] === 200 && $g1['req']('POST', '/api/plugins/pa/enable', ['permissions' => ['parts']])[0] === 200 && $pzImport($g1, $pzSmall('pb', ['card' => 'B のカード']))[0] === 200, 'pa is on, pb is added');
$g2 = $pzSite('g', null, $g1['db']);
check($pzImport($g1, $pzSmall('pa', ['foo' => 'A の foo', 'card' => 'A のカード'], ['pluginVersion' => '2']))[0] === 200, 'a request turning pb on has begun (read the folders) when pa is updated with a part card');
[$status, $reply] = $g2['req']('POST', '/api/plugins/pb/enable', ['permissions' => ['parts']]);
check($status === 409 && ($reply['reason'] ?? null) === 'clash' && ($pzStateOf($g1)['pb'] ?? null) === 'off' && $g1['plugins']->approvedFor('pb') === null,
    'turning pb on judges with pa as it is now: refused, no approval kept: ' . json_encode([$status, $reply['reason'] ?? null, $pzStateOf($g1)], JSON_UNESCAPED_UNICODE));
// One approved and left off (as a version before let be): turning the one with the name off does not turn it on.
$g1['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('pb', '[\"parts\"]', 9999999999999)");
$g3 = $pzSite('g', null, $g1['db']);
$g3['req']('POST', '/api/pages/gteam/load', ['initialSource' => "<Part name=\"card\" />\n", 'meta' => ['title' => 'チーム', 'path' => 'gteam.html']]);
check(($pzStateOf($g3)['pb'] ?? null) === 'clash' && $g3['req']('POST', '/api/pages/gteam/publish', ['revision' => 0])[0] === 200 && str_contains((string) @file_get_contents("{$g1['dir']}/site/gteam.html"), 'A のカード'), 'pb approved is left off (pa has card); a page places pa\'s card');
[$status] = $g3['req']('POST', '/api/plugins/pa/disable', []);
$pzS = $pzStateOf($g3);
check($status === 200 && ($pzS['pa'] ?? null) === 'off' && ($pzS['pb'] ?? null) === 'off' && $g1['plugins']->approvedFor('pb') === null && str_contains((string) @file_get_contents("{$g1['dir']}/site/gteam.html"), 'A のカード'),
    'turning pa off does not turn pb on by itself: its approval is forgotten, the page is as it was: ' . json_encode([$status, $pzS], JSON_UNESCAPED_UNICODE));
// An update of the one with the name that frees it: the one left off is not turned on either, and the check says so.
check($g3['req']('POST', '/api/plugins/pa/enable', ['permissions' => ['parts']])[0] === 200, 'pa is on again');
$g1['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('pb', '[\"parts\"]', 9999999999999)");
$g4 = $pzSite('g', null, $g1['db']);
$pzFree = $pzSmall('pa', ['foo' => 'A の foo'], ['pluginVersion' => '3']);
[, $checked] = $g4['req']('POST', '/api/plugin-files/check', ['zip' => $pzFree]);
// The fingerprint has those turned off with it by their ids, never their names (WGE's own are named in the
// reader's language, admin-english.md §38.3); one that is turned off with it no more is another check.
$pzNamed = (string) file_get_contents("{$g1['added']}/pb/plugin.json");
file_put_contents("{$g1['added']}/pb/plugin.json", str_replace('小物 pb', 'ほかの名前', $pzNamed));
$g4['plugins']->reread();
[, $pzAgain] = $g4['req']('POST', '/api/plugin-files/check', ['zip' => $pzFree]);
check(($pzAgain['offToo'] ?? null) === [['id' => 'pb', 'name' => 'ほかの名前']] && is_string($checked['plan'] ?? null) && $pzAgain['plan'] === $checked['plan'], 'pb of another name: said by it, the same fingerprint: ' . json_encode([$checked['offToo'] ?? null, $pzAgain['offToo'] ?? $pzAgain], JSON_UNESCAPED_UNICODE));
file_put_contents("{$g1['added']}/pb/plugin.json", $pzNamed);
$g4['plugins']->reread();
$g4['plugins']->forget('pb');
[$status, $reply] = $g4['req']('POST', '/api/plugin-files/import', ['zip' => $pzFree, 'plan' => $checked['plan'] ?? '']);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && ($reply['offToo'] ?? null) === [], 'pb turned off with it no more since the check: refused, with the check as it is now: ' . json_encode([$status, $reply['reason'] ?? null, $reply['offToo'] ?? null]));
$g1['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('pb', '[\"parts\"]', 9999999999999)");
[$status] = $g4['req']('POST', '/api/plugin-files/import', ['zip' => $pzFree, 'plan' => $checked['plan'] ?? '']);
$pzS = $pzStateOf($g4);
check(array_column($checked['offToo'] ?? [], 'id') === ['pb'] && $status === 200 && ($pzS['pa'] ?? null) === 'on' && ($pzS['pb'] ?? null) === 'off' && $g1['plugins']->approvedFor('pb') === null,
    'updating pa without card says pb is turned off, and does not turn it on: ' . json_encode([$checked['offToo'] ?? $checked, $status, $pzS], JSON_UNESCAPED_UNICODE));
// One approved and not on (it waits for new rights) updated to a version whose name is taken: it is off, approval forgotten.
check($pzImport($g4, $pzSmall('pa', ['foo' => 'A の foo', 'card' => 'A のカード'], ['pluginVersion' => '4']))[0] === 200 && $pzImport($g4, $pzSmall('pb', ['bonly' => 'B だけ'], ['pluginVersion' => '2']))[0] === 200
    && $g4['req']('POST', '/api/plugins/pb/enable', ['permissions' => ['parts']])[0] === 200, 'pa has card again; pb (another part) is on');
check($pzImport($g4, $pzBuild('pb', ['name' => '小物 pb', 'pluginVersion' => '3', 'permissions' => ['data-types', 'parts'], 'types' => [$pzStall], 'parts' => [['name' => 'bonly', 'label' => 'bonly', 'file' => 'bonly.wge']]], ['pb/bonly.wge' => "<Text>B だけ</Text>\n"]))[0] === 200
    && ($pzStateOf($g4)['pb'] ?? null) === 'changed', 'pb\'s version with new rights waits (approved, not on)');
$pzBack = $pzSmall('pb', ['card' => 'B のカード'], ['pluginVersion' => '4']);
[, $checked] = $g4['req']('POST', '/api/plugin-files/check', ['zip' => $pzBack]);
[$status] = $g4['req']('POST', '/api/plugin-files/import', ['zip' => $pzBack, 'plan' => $checked['plan'] ?? '']);
check(($checked['after'] ?? null) === 'off' && ($checked['clashes'] ?? []) !== [] && $status === 200 && ($pzStateOf($g4)['pb'] ?? null) === 'off' && $g1['plugins']->approvedFor('pb') === null,
    'its version with the approved rights and a name taken says off, and is off with no approval: ' . json_encode([$checked['after'] ?? $checked, $status, $pzStateOf($g4)], JSON_UNESCAPED_UNICODE));
// What an update would stop is judged once those left off that it lets come on are off again: one
// approved before another that is on, and left off by a name the update frees, never stops it.
$h = $pzSite('h');
check($pzImport($h, $pzSmall('pa', ['card' => 'A のカード']))[0] === 200 && $h['req']('POST', '/api/plugins/pa/enable', ['permissions' => ['parts']])[0] === 200
    && $pzImport($h, $pzSmall('pc', ['xpart' => 'C の x']))[0] === 200 && $h['req']('POST', '/api/plugins/pc/enable', ['permissions' => ['parts']])[0] === 200 && $pzImport($h, $pzSmall('pb', ['card' => 'B のカード', 'xpart' => 'B の x']))[0] === 200, 'pa (card) and pc (xpart) are on; pb (both) is added');
$h['db']->exec("UPDATE plugin_state SET approved_at = 10 WHERE id = 'pa'");
$h['db']->exec("UPDATE plugin_state SET approved_at = 30 WHERE id = 'pc'");
$h['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('pb', '[\"parts\"]', 20)");
$h2 = $pzSite('h', null, $h['db']);
$pzS = $pzStateOf($h2);
check(($pzS['pa'] ?? null) === 'on' && ($pzS['pb'] ?? null) === 'clash' && ($pzS['pc'] ?? null) === 'on', 'pb, approved between them, is left off by pa\'s card');
$pzFree = $pzSmall('pa', ['other' => 'A の別のもの'], ['pluginVersion' => '2']);
[$status, $checked] = $h2['req']('POST', '/api/plugin-files/check', ['zip' => $pzFree]);
[$status2] = $h2['req']('POST', '/api/plugin-files/import', ['zip' => $pzFree, 'plan' => $checked['plan'] ?? '']);
$pzS = $pzStateOf($h2);
check($status === 200 && array_column($checked['offToo'] ?? [], 'id') === ['pb'] && $status2 === 200 && ($pzS['pb'] ?? null) === 'off' && ($pzS['pc'] ?? null) === 'on' && $h['plugins']->approvedFor('pb') === null,
    'pa\'s version without card is not refused for pc: pb is turned off, pc stays on: ' . json_encode([$status, $checked['reason'] ?? null, $checked['message'] ?? null, $status2, $pzS], JSON_UNESCAPED_UNICODE));
// Turning one off says which approvals it forgot (offToo), as the check before an update does (the
// review of #150, PoC 17): two of the operator's approved by a version before, the one off by a name taken.
$j = $pzSite('j');
foreach (['aa-op' => '運営者 aa', 'zz-op' => '運営者 zz'] as $pzId => $pzWord) {
    @mkdir("{$j['dir']}/data/plugins/{$pzId}", 0775, true);
    file_put_contents("{$j['dir']}/data/plugins/{$pzId}/plugin.json", json_encode(['version' => 1, 'id' => $pzId, 'name' => "名前 {$pzId}", 'permissions' => ['parts'], 'parts' => [['name' => 'card', 'label' => 'card', 'file' => 'card.wge']]]));
    file_put_contents("{$j['dir']}/data/plugins/{$pzId}/card.wge", "<Text>{$pzWord} のカード</Text>\n");
}
$j['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('zz-op', '[\"parts\"]', 1000), ('aa-op', '[\"parts\"]', 2000)");
$j2 = $pzSite('j', null, $j['db']);
[$status, $reply] = $j2['req']('POST', '/api/plugins/aa-op/disable', []);
check($status === 200 && ($reply['offToo'] ?? null) === [['id' => 'zz-op', 'name' => '名前 zz-op']] && $j['plugins']->approvedFor('zz-op') === null && (array_column($reply['plugins'] ?? [], 'state', 'id')['zz-op'] ?? null) === 'off',
    'turning one off says which approval it forgot, of one that would have come on by itself: ' . json_encode([$status, $reply['offToo'] ?? null], JSON_UNESCAPED_UNICODE));
$j['db']->exec("INSERT OR REPLACE INTO plugin_state (id, permissions, approved_at) VALUES ('zz-op', '[\"parts\"]', 1000), ('aa-op', '[\"parts\"]', 2000)");
$j3 = $pzSite('j', null, $j['db']);
[$status, $reply] = $j3['req']('POST', '/api/plugins/aa-op/disable', ['copy' => true]);
check($status === 200 && ($reply['copied'] ?? null) === ['card'] && ($reply['offToo'] ?? null) === [['id' => 'zz-op', 'name' => '名前 zz-op']] && $j['plugins']->approvedFor('zz-op') === null,
    'and so does turning one off with its parts copied to the site: ' . json_encode([$status, $reply['copied'] ?? null, $reply['offToo'] ?? null], JSON_UNESCAPED_UNICODE));
// What an editor writes on the top page (depth 0) and on the page shown at any address (from the host's
// root, "/"): no address of it leaves for another kind or another host (the review of #150, PoC 16).
$pzTop = "<Section>\n  <Heading level=\"1\">トップ</Heading>\n  <Button href=\"/javascript:alert(document.domain)\">押す</Button>\n  <Button href=\"/https://evil.example/\">外へ</Button>\n  <Button href=\"/\\evil.example/x\">裏から</Button>\n  <Embed src=\"/javascript:alert(document.domain)\" title=\"x\" />\n</Section>\n";
$j2['req']('POST', '/api/pages/top/load', ['initialSource' => $pzTop], 'editor');
$pzPub = [$j2['req']('POST', '/api/pages/top/publish', ['revision' => 0], 'editor')[0]];
$j2['req']('POST', '/api/pages/part-404/load', ['initialSource' => $pzTop]);
$pzPub[] = $j2['req']('POST', '/api/pages/part-404/publish', ['revision' => 0])[0];
$pzGone = [];
foreach (['index.html', '404.html'] as $pzFile) {
    preg_match_all('/(?:href|src)="([^"]*)"/', (string) preg_replace('#.*<main[^>]*>(.*)</main>.*#s', '$1', (string) @file_get_contents("{$j['dir']}/site/{$pzFile}")), $pzM);
    foreach ($pzM[1] as $pzV) {
        $pzV = html_entity_decode($pzV, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $pzV) === 1 || Plugins::hostOf($pzV) !== null) {
            $pzGone[] = "{$pzFile}: {$pzV}";
        }
    }
}
check($pzPub === [200, 200] && $pzGone === [], 'the top page and the page shown at any address keep every address of an editor\'s a path of this site: ' . json_encode([$pzPub, $pzGone], JSON_UNESCAPED_UNICODE));
// A page published before #150 kept "javascript:…" at the top: written again (as --rebuild and the next
// publishing do), its source is read as it is (not refused) and the file becomes a path of this site.
file_put_contents("{$j['dir']}/site/index.html", "<!doctype html>\n<main><a class=\"wge-button\" href=\"javascript:alert(document.domain)\">押す</a></main>\n");
$j2['api']->rebuildSite();
$pzIndex = (string) @file_get_contents("{$j['dir']}/site/index.html");
check(!str_contains($pzIndex, '"javascript:') && str_contains($pzIndex, 'href="./javascript:alert(document.domain)"'), 'a file of before, with "javascript:" in it, is written again as a path of this site');
// A plugin of displays as a zip (display-templates.md §4; A14 PR 3): one whose definition breaks a
// display's rules (an Html block, a picture of another site) is refused at the check, nothing written;
// a good one is checked (its displays, its right in WGE's words, the other sites it links to), added with
// its definition and picture, and read again from what was checked (.checked.json, its displays in it).
$k = $pzSite('k');
$pzLooksType = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true], ['name' => 'photo', 'label' => '写真', 'type' => 'image']]];
$pzLooksDef = "<Stack>\n  <Image src=\"sample/photo.svg\" alt=\"\" slot=\"photo\" />\n  <Heading level=\"3\" slot=\"name\">名前</Heading>\n  <Image src=\"../media/{$pzPngName}\" alt=\"しるし\" />\n  <Text><Link href=\"https://map.fest.example/hall\">会場の地図</Link></Text>\n</Stack>\n";
$pzLooks = ['name' => '出展の見せ方', 'pluginVersion' => '1.0.0', 'permissions' => ['data-types', 'displays'], 'types' => [$pzLooksType],
    'displays' => [['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall', 'file' => 'stall-card.wge', 'fields' => ['photo' => 'photo', 'name' => 'name']]]];
foreach ([
    'an Html block' => [str_replace("  <Text><Link", "  <Html><img src=\"https://cdn.example/x.png\" alt=\"\"></Html>\n  <Text><Link", $pzLooksDef), '表示の形には「HTML」（Html）は置けません'],
    'a picture of another site' => [str_replace("../media/{$pzPngName}", 'https://cdn.example/x.png', $pzLooksDef), '表示の形の画像は、プラグインの media/ の画像'],
] as $what => [$pzBad, $pzWhy]) {
    [$status, $reply] = $k['req']('POST', '/api/plugin-files/check', ['zip' => $pzBuild('looks', $pzLooks, ['looks/stall-card.wge' => $pzBad, "looks/media/{$pzPngName}" => $pzPng])]);
    check($status === 422 && ($reply['problem']['key'] ?? null) === 'displays[0].file' && str_contains($reply['problem']['message'] ?? '', $pzWhy) && !is_dir("{$k['added']}/looks"), "a zip whose display has {$what} is refused at the check, nothing written: " . json_encode($reply, JSON_UNESCAPED_UNICODE));
}
$pzLooksZip = $pzBuild('looks', $pzLooks, ['looks/stall-card.wge' => $pzLooksDef, "looks/media/{$pzPngName}" => $pzPng]);
[$status, $checked] = $k['req']('POST', '/api/plugin-files/check', ['zip' => $pzLooksZip]);
check($status === 200 && ($checked['plugin']['displays'] ?? null) === [['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall']] && in_array(['id' => 'displays', 'label' => Words::say(Plugins::RIGHTS['displays'])], $checked['plugin']['permissions'] ?? [], true)
    && ($checked['plugin']['external'] ?? null) === ['map.fest.example'] && ($checked['plugin']['media'] ?? null) === 1, 'the check says its displays, its right in WGE\'s words, the other site it links to, its picture: ' . json_encode($checked['plugin'] ?? $checked, JSON_UNESCAPED_UNICODE));
[$status, $reply] = $k['req']('POST', '/api/plugin-files/import', ['zip' => $pzLooksZip, 'plan' => $checked['plan'] ?? '']);
$pzKept = json_decode((string) @file_get_contents("{$k['added']}/looks/" . Plugins::CHECKED), true);
check($status === 200 && array_values(array_diff(scandir("{$k['added']}/looks") ?: [], ['.', '..'])) === [Plugins::CHECKED, 'media', 'plugin.json', 'stall-card.wge']
    && ($pzKept['displays']['stall-card']['sha256'] ?? null) === hash('sha256', $pzLooksDef) && ($pzKept['displays']['stall-card']['external'] ?? null) === ['map.fest.example'], 'added: its definition and picture written, what was checked of its display kept beside them');
$k2 = $pzSite('k', null, $k['db']);
$pzLooksRow = array_column($k2['plugins']->resolve()['list'], null, 'id')['looks'] ?? [];
check(($pzLooksRow['state'] ?? null) === 'off' && ($pzLooksRow['displays'] ?? null) === [['name' => 'stall-card', 'label' => '出展のカード', 'type' => 'stall']] && ($pzLooksRow['from'] ?? null) === 'added', 'another request reads it as checked, its display listed');
[$status] = $k2['req']('POST', '/api/plugins/looks/enable', ['permissions' => ['data-types', 'displays']]);
check($status === 200 && is_file("{$k2['dir']}/site/media/{$pzPngName}") && isset($k2['plugins']->resolve()['displays']['stall-card']), 'turned on, its display is the site\'s to use, its picture in the site\'s media/');
$a = $b = $c = $d = $d2 = $e = $f1 = $f2 = $f3 = $g1 = $g2 = $g3 = $g4 = $h = $h2 = $j = $j2 = $j3 = $rl = $rm = $rm2 = $rm3 = $k = $k2 = null;
removeTree($pzRoot);

// ------------------------------------------------- part 18b: a plugin's zip taken into the site (nocode-plugins.md §4.9, v1's A5)
// R1's way back: the site's part and type taken out as a plugin, changed by hand, and taken back into
// the site, each thing judged with the export's record (manifest.json) as the site's zip judges a page:
// what is as exported, or as the site has it, is not written; what changed only in the zip goes in (a
// part as a draft: the published pages do not change); what the site changed since is never written
// over. New ones go in (a rule turned off); the site's references to a type as the plugin's lose
// "plugin" (data.md §9.15); a name an enabled plugin has is refused. Admins only.
$adDir = $site . '-adopt';
mkdir($adDir . '/site', 0775, true);
mkdir($adDir . '/plugins', 0775, true);
$adDb = TestDb::open('sqlite:' . $adDir . '/wge.sqlite');
$adAccounts = new Accounts($adDb, $now, hashOptions: $cheap);
$adAccounts->addUser('admin', 'admin', $pw['admin']);
$adAccounts->addUser('editor', 'editor', $pw['editor']);
$adOperator = static fn (string $key): string => '';
$adOpen = static function () use ($packages, $adDir, $adDb, $format, $adOperator, $host): array|string {
    $screen = SiteAdmin::readScreen($adDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $adDir, $adDir . '/site', 'http://127.0.0.1:8771/', $adDb, $format, SiteAdmin::merged($adOperator, $screen), ['http://127.0.0.1:8770'], '', [$host], new Schedules($adDb), new Cron($adDb, $adDir), new Backups($adDb, $adDir, $adDir . '/site', settingsFile: SiteAdmin::FILE));
};
$adJar = [];
$ad = static function (string $method, string $target, mixed $body = null, string $as = 'admin') use ($adOpen, $adAccounts, $adDb, $packages, $adDir, $adOperator, $now, &$adJar, $json, $host, $pw, $format): array {
    $opened = $adOpen();
    if (is_string($opened)) {
        return [503, [], $opened];
    }
    $siteAdmin = new SiteAdmin($adDir, $adOperator, $adOpen, $adDb, $packages . '/source');
    $forms = $opened['forms'] === null ? null : $opened['forms']->publishedForms(...);
    $files = $opened['plugins'] === null ? null : new \WebGenEngine\Server\PluginFiles($opened['api'], $opened['plugins'], $format, $adDir . '/site', 'Asia/Tokyo', static fn (): int => 1_765_500_000, forms: $forms);
    $adopt = $files === null ? null : new \WebGenEngine\Server\PluginAdopt($files, $opened['api'], $opened['plugins'], $siteAdmin, $opened['rules'], $forms);
    $sa = new Standalone($adAccounts, $opened['api'], $adDb, $packages, $adDir . '/site', ['http://127.0.0.1:8770'], $adDir . '/audit.jsonl', $now, copySamples: $opened['copySamples'], theme: $opened['theme'], forms: $opened['forms'], siteAdmin: $siteAdmin, plugins: $opened['plugins'], rules: $opened['rules'], pluginFiles: $files, pluginAdopt: $adopt);
    if (!isset($adJar[$as])) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $pw[$as]]), ['host' => $host] + $json);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $adJar[$as] = $m[1] ?? '';
    }
    $h = ['host' => $host, 'cookie' => 'wge-session=' . $adJar[$as]] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8770'] : []);
    [$status, $headers, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $h);
    return [$status, $headers, str_starts_with($headers['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
// A zip of entries (name => bytes), and the entries of one.
$adZip = static fn (array $entries): string => base64_encode(\WebGenEngine\Server\Zip::build(array_map(static fn (string $n, string $b): array => [$n, $b], array_keys($entries), array_values($entries)), 1_765_500_000));
$adOf = static function (string $zip): array {
    $out = [];
    foreach (\WebGenEngine\Server\Zip::read($zip) as $e) {
        if (!$e['dir'] && $e['name'] !== null) {
            $out[$e['name']] = \WebGenEngine\Server\Zip::extract($zip, $e);
        }
    }
    return $out;
};
$adState = static fn (array $list, string $key = 'name'): array => array_column($list, 'state', $key);
check($ad('POST', '/api/settings', ['settings' => ['name' => '合成の祭'], 'expectedHash' => null])[0] === 200, 'a site of pages');
$adCard = "<Stack surface=\"card\" gap=\"sm\">\n  <Heading level=\"2\" slot=\"heading\">見出し</Heading>\n  <Text>固定の文</Text>\n</Stack>\n";
$ad('POST', '/api/pages/part-card/load', ['initialSource' => $adCard, 'meta' => ['label' => 'カード', 'slots' => [['name' => 'heading', 'label' => '見出し']]]]);
check($ad('POST', '/api/pages/part-card/publish', ['revision' => 0])[0] === 200, 'a part of the site, published');
$adStall = ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
[$status, , $body] = $ad('POST', '/api/types', ['types' => ['version' => 1, 'types' => [$adStall]], 'expectedHash' => null]);
check($status === 200, 'a type of the site: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$ad('POST', '/api/pages/about/load', ['initialSource' => "<Heading level=\"1\">私たち</Heading>\n<Part name=\"card\" />\n", 'meta' => ['title' => '私たち', 'path' => 'about.html']]);
check($ad('POST', '/api/pages/about/publish', ['revision' => 0])[0] === 200, 'a page with it, published');
$adAbout = (string) @file_get_contents($adDir . '/site/about.html');
[$status, , $adExported] = $ad('POST', '/api/plugin-files/export', ['id' => 'fest', 'name' => '祭のプラグイン', 'parts' => ['card'], 'types' => ['stall']]);
$adEntries = $status === 200 ? $adOf($adExported) : [];
$adRecord = json_decode($adEntries['fest/' . \WebGenEngine\Server\PluginFiles::EXPORTED] ?? 'null', true);
check(($adRecord['parts']['card'] ?? null) === hash('sha256', $adCard) && ($adRecord['types']['stall'] ?? null) === \WebGenEngine\Server\PluginFiles::typeHash($adStall), 'the export records what each part and type was: ' . json_encode($adRecord));
// Taken back as it is: all as the site has them, nothing written.
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => base64_encode($adExported)]);
check($status === 200 && $adState($body['parts'] ?? []) === ['card' => 'already'] && $adState($body['types'] ?? [], 'id') === ['stall' => 'already'] && ($body['exported'] ?? null) === true, 'taken back as exported: as the site has them already: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check($ad('POST', '/api/plugin-files/adopt', ['zip' => base64_encode($adExported)], 'editor')[0] === 403, 'an editor may not take one into the site');
// One with styles is refused as one with scripts is (plugins.md §12.1): the site keeps no CSS of its own.
$adStyled = $adEntries;
$adStyledPlugin = json_decode($adEntries['fest/plugin.json'], true);
$adStyledPlugin['permissions'][] = 'styles';
$adStyledPlugin['styles'] = [['file' => 'card.css']];
$adStyled['fest/plugin.json'] = json_encode($adStyledPlugin, JSON_UNESCAPED_UNICODE);
$adStyled['fest/card.css'] = 'a{color:red}';
$adNow = static fn (): array => [$adDb->query('SELECT id, draft_revision FROM pages ORDER BY id')->fetchAll(PDO::FETCH_NUM), (string) @file_get_contents($adDir . '/types.json')];
$adBefore = $adNow();
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adStyled)]);
check($status === 422 && ($body['reason'] ?? null) === 'styles' && ($body['message'] ?? null) === Words::say(\WebGenEngine\Server\PluginFiles::MESSAGES['styles']) && $adNow() === $adBefore,'a zip with styles is not taken into the site, nothing written: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
// Changed by hand: the part's words and the type's label; the part goes in as a draft.
$adChanged = $adEntries;
$adChanged['fest/card.wge'] = str_replace('固定の文', '手で直した文', $adCard);
$adPlugin = json_decode($adEntries['fest/plugin.json'], true);
$adPlugin['types'][0]['label'] = '出展者';
$adChanged['fest/plugin.json'] = json_encode($adPlugin, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adChanged)]);
check($status === 200 && $adState($body['parts'] ?? []) === ['card' => 'change'] && $adState($body['types'] ?? [], 'id') === ['stall' => 'change'], 'changed by hand: each to change: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$adPlan = $body['plan'] ?? '';
// Another change of the site's types meanwhile: refused, the new judgement said.
[, , $adTypes] = $ad('GET', '/api/types');
$adExtra = ['id' => 'extra', 'label' => '別', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
check($ad('POST', '/api/types', ['types' => ['version' => 1, 'types' => [$adStall, $adExtra]], 'expectedHash' => $adTypes['hash']])[0] === 200, 'the site\'s types changed meanwhile');
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adChanged), 'plan' => $adPlan]);
check($status === 409 && ($body['reason'] ?? null) === 'plan-changed' && is_string($body['plan'] ?? null) && $body['plan'] !== $adPlan && !isset($body['taken']), 'what it was judged by changed since the check: 409, nothing written, the new judgement said: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adChanged), 'plan' => $body['plan'] ?? '']);
check($status === 200 && ($body['complete'] ?? null) === true, 'taken in: ' . json_encode($body['taken'] ?? $body, JSON_UNESCAPED_UNICODE));
$adDraft = $adDb->query("SELECT draft_source FROM pages WHERE id = 'part-card'")->fetchColumn();
[, , $adTypes] = $ad('GET', '/api/types');
check($adDraft === $adChanged['fest/card.wge'] && (string) @file_get_contents($adDir . '/site/about.html') === $adAbout, 'the part\'s draft is the zip\'s; the published page is as it was (the admin publishes the part)');
check(($adTypes['types']['types'][0]['label'] ?? null) === '出展者', 'the type is the zip\'s');
// The site changes the part after that export: taken back again, its draft is not written over.
$ad('POST', '/api/pages/part-card/draft', ['source' => str_replace('手で直した文', 'サイトで直した文', $adChanged['fest/card.wge']), 'baseRevision' => (int) $adDb->query("SELECT draft_revision FROM pages WHERE id = 'part-card'")->fetchColumn()]);
$adChanged2 = $adChanged;
$adChanged2['fest/card.wge'] = str_replace('固定の文', 'もう一度手で直した文', $adCard);
[, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adChanged2)]);
check(($adState($body['parts'] ?? [])['card'] ?? null) === 'conflict', 'a part the site changed since the export: never written over (conflict): ' . json_encode($body['parts'] ?? $body, JSON_UNESCAPED_UNICODE));
// The review of #233 (low 2, PoC 2): a record naming the site's draft now (forged: the site never exported
// that one) made it a change, and the site's edit was written over. What the zip says it was is taken only
// when this site exported that very one (the server's record of its exports).
$adSiteNow = (string) $adDb->query("SELECT draft_source FROM pages WHERE id = 'part-card'")->fetchColumn();
$adForged = $adChanged2;
$adForgedRecord = json_decode($adEntries['fest/' . \WebGenEngine\Server\PluginFiles::EXPORTED], true);
$adForgedRecord['parts']['card'] = hash('sha256', $adSiteNow);
$adForged['fest/' . \WebGenEngine\Server\PluginFiles::EXPORTED] = json_encode($adForgedRecord);
[, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip($adForged)]);
check(($adState($body['parts'] ?? [])['card'] ?? null) === 'conflict', 'a record that names the site\'s draft, never exported: not taken (conflict), the site\'s edit not written over: ' . json_encode($body['parts'] ?? $body, JSON_UNESCAPED_UNICODE));
// A plugin written by hand (no record): new things go in; the site's reference to its type as the plugin's loses "plugin".
[, , $adTypes] = $ad('GET', '/api/types');
$adVisit = ['id' => 'visit', 'label' => '来場', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text'], ['name' => 'guest', 'label' => '招待客', 'type' => 'ref', 'to' => 'guest', 'plugin' => 'hand']]];
[$status, , $body] = $ad('POST', '/api/types', ['types' => ['version' => 1, 'types' => [$adTypes['types']['types'][0], $adVisit]], 'expectedHash' => $adTypes['hash']]);
check($status === 200, 'a site type referring to a plugin\'s type (data.md §9.15): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$ad('POST', '/api/pages/apply/load', ['initialSource' => "<Form name=\"apply\">\n  <Field type=\"text\" name=\"name\" label=\"お名前\" />\n  <Submit>送る</Submit>\n</Form>\n", 'meta' => ['title' => '申し込み', 'path' => 'apply.html']]);
$ad('POST', '/api/pages/apply/publish', ['revision' => 0]);
$adHand = ['version' => 1, 'id' => 'hand', 'name' => '手で書いたもの', 'permissions' => ['data-types', 'parts', 'rule-mail'],
    'types' => [['id' => 'guest', 'label' => '招待客', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]],
    'parts' => [['name' => 'badge', 'label' => '名札', 'file' => 'badge.wge', 'slots' => []]],
    'rules' => [['id' => 'tell', 'label' => '申し込みの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '申し込み']]]]];
$adHandZip = $adZip(['hand/plugin.json' => json_encode($adHand, JSON_UNESCAPED_UNICODE), 'hand/badge.wge' => "<Text>名札</Text>\n"]);
// The review of #233 (low 1, PoC 4): with a rules.json of the site's, a zip with rules was refused 500
// (the rules' screen answers them as an object). A rule of the site's own first.
[, , $adRules] = $ad('GET', '/api/rules');
check($ad('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => [['id' => 'own', 'label' => 'サイトの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => 'サイト']]]]], 'expectedHash' => $adRules['hash'] ?? null])[0] === 200, 'a rule of the site\'s own');
$adAuditBefore = is_file($adDir . '/audit.jsonl') ? count(file($adDir . '/audit.jsonl')) : 0;
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adHandZip]);
check($status === 200 && $adState($body['parts'] ?? []) === ['badge' => 'new'] && $adState($body['types'] ?? [], 'id') === ['guest' => 'new'] && $adState($body['rules'] ?? [], 'id') === ['tell' => 'new'] && ($body['exported'] ?? null) === false
    && ($body['refs'] ?? null) === [['type' => 'visit', 'typeLabel' => '来場', 'field' => 'guest', 'to' => 'guest']], 'a plugin written by hand: each new, and the reference said: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adHandZip, 'plan' => $body['plan'] ?? '']);
[, , $adTypes] = $ad('GET', '/api/types');
[, , $adRules] = $ad('GET', '/api/rules');
$adVisitNow = array_column($adTypes['types']['types'] ?? [], null, 'id')['visit'] ?? [];
check($status === 200 && ($body['complete'] ?? null) === true && in_array('guest', array_column($adTypes['types']['types'] ?? [], 'id'), true) && !array_key_exists('plugin', $adVisitNow['fields'][1] ?? ['plugin' => 1]),
    'taken in: the type in types.json, the reference the same file\'s: ' . json_encode([$body['taken'] ?? $body, $adVisitNow], JSON_UNESCAPED_UNICODE));
check((array_column($adRules['rules']['rules'] ?? [], 'enabled', 'id')['tell'] ?? null) === false && $adDb->query("SELECT draft_source FROM pages WHERE id = 'part-badge'")->fetchColumn() === "<Text>名札</Text>\n" && $adDb->query("SELECT published FROM pages WHERE id = 'part-badge'")->fetchColumn() === null,
    'the rule in rules.json turned off; the part a draft, not published: ' . json_encode($adRules['rules'] ?? $adRules, JSON_UNESCAPED_UNICODE));
check(array_column($adRules['rules']['rules'] ?? [], 'id') === ['own', 'tell'], 'the site\'s own rule kept, the zip\'s after it');
// The review of #233 (information): the audit says what went in, not only the way.
$adAudit = array_map(static fn (string $l): array => (array) json_decode($l, true), array_slice(is_file($adDir . '/audit.jsonl') ? file($adDir . '/audit.jsonl') : [], $adAuditBefore));
$adTaken = array_values(array_filter($adAudit, static fn (array $l): bool => ($l['path'] ?? null) === '/api/plugin-files/adopt' && isset($l['went'])));
check(count($adTaken) === 1 && ($adTaken[0]['plugin'] ?? null) === 'hand' && ($adTaken[0]['went'] ?? null) === ['parts' => ['badge'], 'types' => ['guest'], 'rules' => ['tell']], 'the audit\'s line of the taking-in names what went in: ' . json_encode($adAudit, JSON_UNESCAPED_UNICODE));
// A name a plugin that is on has: refused (taking it would stop that plugin).
mkdir($adDir . '/plugins/owner', 0775, true);
file_put_contents($adDir . '/plugins/owner/plugin.json', json_encode(['version' => 1, 'id' => 'owner', 'name' => '持ち主', 'permissions' => ['data-types'], 'types' => [['id' => 'owned', 'label' => '持ち物', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE));
check($ad('POST', '/api/plugins/owner/enable', ['permissions' => ['data-types']])[0] === 200, 'a plugin with the type "owned", on');
$adX = $adZip(['x/plugin.json' => json_encode(['version' => 1, 'id' => 'x', 'name' => 'x', 'permissions' => ['data-types'], 'types' => [['id' => 'owned', 'label' => '奪う', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]], JSON_UNESCAPED_UNICODE)]);
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adX]);
check($status === 200 && (array_column($body['types'] ?? [], null, 'id')['owned']['state'] ?? null) === 'refused' && (array_column($body['types'] ?? [], null, 'id')['owned']['plugin']['id'] ?? null) === 'owner', 'a type a plugin that is on has: refused, naming it: ' . json_encode($body['types'] ?? $body, JSON_UNESCAPED_UNICODE));
// Its name said, and not in the fingerprint (admin-english.md §38.3).
$adNamed = (string) file_get_contents($adDir . '/plugins/owner/plugin.json');
file_put_contents($adDir . '/plugins/owner/plugin.json', str_replace('持ち主', 'ほかの名前', $adNamed));
[, , $adAgain] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adX]);
check(($adAgain['types'][0]['plugin'] ?? null) === ['id' => 'owner', 'name' => 'ほかの名前'] && is_string($body['plan'] ?? null) && $adAgain['plan'] === $body['plan'], 'the plugin that has it of another name: said by it, the same fingerprint: ' . json_encode($adAgain['types'] ?? $adAgain, JSON_UNESCAPED_UNICODE));
file_put_contents($adDir . '/plugins/owner/plugin.json', $adNamed);
// A version of the types kept before a plugin was turned on, with a type of the same id: not put back
// (it would turn the plugin off), as a save is not (site-settings.md §6.2.1).
[, , $adTypes] = $ad('GET', '/api/types');
$adOwnedVersion = $adTypes['types'];
$adOwnedVersion['types'][] = ['id' => 'owned', 'label' => '前の持ち物', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
file_put_contents($adDir . '/history/types-20000101-000000.json', json_encode($adOwnedVersion, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $ad('POST', '/api/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $adTypes['hash']]);
[$s2, , $b2] = $ad('POST', '/api/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $adTypes['hash'], 'dryRun' => true]);
check($status === 422 && ($body['reason'] ?? null) === 'types-invalid' && str_contains((string) ($body['message'] ?? ''), '持ち主') && $s2 === 422 && hash_file('sha256', $adDir . '/types.json') === $adTypes['hash'],
    'a version with a type a plugin that is on has: not put back (nor its look): ' . json_encode([$body, $b2], JSON_UNESCAPED_UNICODE));
// One that fits: put back, and the audit's line names it (§6.2.5); then gone back from, as the theme's (whose line names it too).
$adOwnedVersion['types'][count($adOwnedVersion['types']) - 1]['id'] = 'room';
file_put_contents($adDir . '/history/types-20000101-000000.json', json_encode($adOwnedVersion, JSON_UNESCAPED_UNICODE));
$adAuditBefore = count(file($adDir . '/audit.jsonl'));
[$status, , $body] = $ad('POST', '/api/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $adTypes['hash'], 'dryRun' => true]);
[$s2, , $b2] = $ad('POST', '/api/types/restore', ['name' => 'types-20000101-000000.json', 'expectedHash' => $adTypes['hash']]);
[, , $adHistory] = $ad('GET', '/api/types/history');
[$s3] = $ad('POST', '/api/types/restore', ['name' => $adHistory['versions'][0]['name'] ?? '', 'expectedHash' => $b2['hash'] ?? null]);
$adAudit = array_map(static fn (string $l): array => (array) json_decode($l, true), array_slice(file($adDir . '/audit.jsonl'), $adAuditBefore));
check($status === 200 && $s2 === 200 && $s3 === 200 && hash_file('sha256', $adDir . '/types.json') === $adTypes['hash']
    && array_map(static fn (array $l): array => [$l['path'] ?? null, $l['status'] ?? null, $l['restored'] ?? null], $adAudit) === [['/api/types/restore', 200, null], ['/api/types/restore', 200, 'types-20000101-000000.json'], ['/api/types/restore', 200, $adHistory['versions'][0]['name'] ?? '']],
    'put back and gone back from: the audit\'s lines name the version put back (not the look\'s): ' . json_encode([$status, $s2, $s3, $adAudit], JSON_UNESCAPED_UNICODE));
unlink($adDir . '/history/types-20000101-000000.json');
unset($adOwnedVersion, $adHistory);
[, , $adTheme] = $ad('GET', '/api/theme');
$adColor = $adTheme['theme'] ?? $adTheme['default'];
[, , $adSaved] = $ad('POST', '/api/theme', ['theme' => $adColor, 'expectedHash' => $adTheme['hash']]);
$adColor['color']['primary'] = '#123456';
[, , $adSaved] = $ad('POST', '/api/theme', ['theme' => $adColor, 'expectedHash' => $adSaved['hash'] ?? null]);
[, , $adHistory] = $ad('GET', '/api/theme/history');
$adAuditBefore = count(file($adDir . '/audit.jsonl'));
[$status] = $ad('POST', '/api/theme/restore', ['name' => $adHistory['versions'][0]['name'] ?? '', 'expectedHash' => $adSaved['hash'] ?? null]);
$adAudit = array_map(static fn (string $l): array => (array) json_decode($l, true), array_slice(file($adDir . '/audit.jsonl'), $adAuditBefore));
check($status === 200 && count($adAudit) === 1 && ($adAudit[0]['restored'] ?? null) === ($adHistory['versions'][0]['name'] ?? ''), 'the theme\'s version put back is named in the audit too: ' . json_encode([$status, $adAudit], JSON_UNESCAPED_UNICODE));
unset($adTheme, $adColor, $adSaved, $adHistory);
// A version of the settings put back is named in the audit as well (site-settings.md §6.2.6); its look is not.
[, , $adSettings] = $ad('GET', '/api/settings');
$adValues = array_filter($adSettings['settings'] ?? [], static fn (string $v): bool => $v !== '');
// (Another time zone first: the same bytes saved again keep no version, the review of #311.)
$adZone = ['timeZone' => ($adValues['timeZone'] ?? '') === 'UTC' ? 'Europe/London' : 'UTC'] + $adValues;
[, , $adSaved] = $ad('POST', '/api/settings', ['settings' => $adZone, 'expectedHash' => $adSettings['hash'] ?? null]);
[, , $adSaved] = $ad('POST', '/api/settings', ['settings' => $adValues, 'expectedHash' => $adSaved['hash'] ?? null]);
[, , $adHistory] = $ad('GET', '/api/settings/history');
$adAuditBefore = count(file($adDir . '/audit.jsonl'));
[$s1] = $ad('POST', '/api/settings/restore', ['name' => $adHistory['versions'][0]['name'] ?? '', 'expectedHash' => $adSaved['hash'] ?? null, 'dryRun' => true]);
[$status] = $ad('POST', '/api/settings/restore', ['name' => $adHistory['versions'][0]['name'] ?? '', 'expectedHash' => $adSaved['hash'] ?? null]);
$adAudit = array_map(static fn (string $l): array => (array) json_decode($l, true), array_slice(file($adDir . '/audit.jsonl'), $adAuditBefore));
check($s1 === 200 && $status === 200 && array_map(static fn (array $l): array => [$l['path'] ?? null, $l['status'] ?? null, $l['restored'] ?? null], $adAudit) === [['/api/settings/restore', 200, null], ['/api/settings/restore', 200, $adHistory['versions'][0]['name'] ?? '']],
    'the settings\' version put back is named in the audit too (not the look\'s): ' . json_encode([$s1, $status, $adAudit], JSON_UNESCAPED_UNICODE));
unset($adSettings, $adValues, $adZone, $adSaved, $adHistory);
// A zip with a screen in the admin (plugin-admin-ui.md §4.1) is refused for taking in, as one with scripts.
[$status, , $body] = $ad('POST', '/api/plugin-files/adopt', ['zip' => $adZip(['ui/plugin.json' => json_encode(['version' => 1, 'id' => 'ui', 'name' => 'ui', 'permissions' => ['admin-ui'], 'adminUi' => ['label' => 'ui', 'scripts' => ['a.mjs']]]), 'ui/a.mjs' => 'export {};'])]);
check($status === 422 && ($body['reason'] ?? null) === 'scripts', 'a zip with a screen in the admin is refused for taking in too: ' . json_encode([$status, $body], JSON_UNESCAPED_UNICODE));
$adDb = null;
removeTree($adDir);

// The plugins' styles (plugins.md §12), in a file of their own.
require __DIR__ . '/test-plugin-styles.php';

// Raw HTML of admins (rendering.md §7.23), in a file of its own.
require __DIR__ . '/test-raw-html.php';

// ------------------------------------------------- part 40: a plugin's screen in the admin (plugin-admin-ui.md §1.3–§2.6, §9.1; A15, PR 2)

// Plugins with screens: for admins only (map), editors too (board), writers too and writing drafts
// (notes); one off (dark), one whose rights changed since it was approved (later), one without a
// screen (plain). The editor's packages as given here: WGE's two files of the screens and the page
// that frames one are PR 3's, made here for the test, beside an editor's page.
$uiRoot = sys_get_temp_dir() . '/wge-test-plugin-ui-' . bin2hex(random_bytes(4));
$uiPackages = "{$uiRoot}/packages";
mkdir("{$uiPackages}/editor/plugin-ui", 0775, true);
mkdir("{$uiRoot}/site", 0775, true);
file_put_contents("{$uiPackages}/editor/plugin-ui/api.mjs", "export const wge = {};\n");
file_put_contents("{$uiPackages}/editor/plugin-ui/plugin-ui.css", "body { margin: 0; }\n");
file_put_contents("{$uiPackages}/editor/plugin-ui.html", "<!doctype html>\n<title>プラグインの画面</title>\n");
file_put_contents("{$uiPackages}/editor/index.html", "<!doctype html>\n<title>WebGenEngine</title>\n");
$uiPut = static function (string $id, array $manifest, array $files) use ($uiRoot): void {
    @mkdir("{$uiRoot}/plugins/{$id}/media", 0775, true);
    file_put_contents("{$uiRoot}/plugins/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
    foreach ($files as $name => $bytes) {
        file_put_contents("{$uiRoot}/plugins/{$id}/{$name}", $bytes);
    }
};
$uiType = static fn (string $id): array => ['id' => $id, 'label' => '項目', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
$uiPng = "\x89PNG\r\n\x1A\n" . str_repeat("\1", 24);
$uiMap = ['name' => '出展の地図', 'pluginVersion' => '1.0.0', 'permissions' => ['data-types', 'admin-ui'], 'types' => [$uiType('stall')], 'adminUi' => ['label' => '出展の地図', 'scripts' => ['admin.mjs'], 'styles' => ['admin.css']]];
$uiPut('map', $uiMap, ['admin.mjs' => "export const map = 1;\n", 'admin.css' => "body { color: #222; }\n", 'other.mjs' => "export {};\n", '.hidden.mjs' => "export {};\n",
    'media/pin.png' => $uiPng, 'media/plan.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'media/plan.pdf' => "%PDF-1.4\n", 'media/.pin.png' => $uiPng, 'media/Pin.png' => $uiPng]);
symlink("{$uiRoot}/plugins/map/media/pin.png", "{$uiRoot}/plugins/map/media/link.png");
$uiPut('board', ['name' => '掲示', 'permissions' => ['admin-ui', 'admin-ui-publish'], 'adminUi' => ['label' => '掲示', 'who' => 'publish', 'scripts' => ['board.js']]], ['board.js' => "export {};\n"]);
$uiPut('notes', ['name' => '覚え書き', 'pluginVersion' => '2.1', 'permissions' => ['data-types', 'admin-ui', 'admin-ui-drafts', 'admin-ui-edit'], 'types' => [$uiType('memo')], 'adminUi' => ['label' => '覚え書き', 'who' => 'edit', 'scripts' => ['notes.mjs'], 'drafts' => true]], ['notes.mjs' => "export {};\n"]);
$uiPut('dark', ['name' => '止めたもの', 'permissions' => ['admin-ui'], 'adminUi' => ['label' => '止めたもの', 'scripts' => ['a.mjs']]], ['a.mjs' => "export {};\n"]);
$uiPut('later', ['name' => '新しい版', 'permissions' => ['admin-ui', 'admin-ui-publish'], 'adminUi' => ['label' => '新しい版', 'who' => 'publish', 'scripts' => ['a.mjs']]], ['a.mjs' => "export {};\n"]);
$uiPut('plain', ['name' => '種類だけ', 'permissions' => ['data-types'], 'types' => [$uiType('plain')]], []);
$uiDb = TestDb::open('sqlite::memory:');
$uiAccounts = new Accounts($uiDb, $now, hashOptions: $cheap);
foreach (['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer', 'gone' => 'admin'] as $name => $role) {
    $uiAccounts->addUser($name, $role, "{$name}-password-1");
}
$uiPlugins = Plugins::open($uiDb, "{$uiRoot}/plugins", null);
foreach (['map' => ['data-types', 'admin-ui'], 'board' => ['admin-ui', 'admin-ui-publish'], 'notes' => ['data-types', 'admin-ui', 'admin-ui-drafts', 'admin-ui-edit'], 'plain' => ['data-types']] as $id => $rights) {
    check($uiPlugins->enable($id, $rights, 1000) === null, "{$id} on");
}
// Approved before the version that opened it to editors too: it waits (changed).
$uiDb->exec("INSERT INTO plugin_state (id, permissions, approved_at) VALUES ('later', '[\"admin-ui\"]', 1000)");
// A site of pages: the plugins are a site's (Api::hasPlugins).
$uiApi = new Api($uiDb, "{$uiRoot}/site", $format, $renderer, $now, hosts: [$host], site: new Site('合成の祭', json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR)), plugins: $uiPlugins);
$uiAudit = "{$uiRoot}/audit.jsonl";
$o = 'http://127.0.0.1:8770';
$uiGate = static fn (string $base = '', bool $second = false, bool $withPlugins = true): Standalone => new Standalone($uiAccounts, $uiApi, $uiDb, $uiPackages, "{$uiRoot}/site", [$o], $uiAudit, $now, copySamples: false, base: $base, viewerScripts: true, secondFactorRequired: $second, plugins: $withPlugins ? $uiPlugins : null);
$uiSa = $uiGate();
$uiJar = [];
foreach (['admin', 'editor', 'writer', 'gone'] as $name) {
    [, $h] = $uiSa->handle('POST', '/api/login', json_encode(['name' => $name, 'password' => "{$name}-password-1"]), ['host' => $host] + $json);
    preg_match('/^wge-session=([^;]+)/', (string) ((array) ($h['Set-Cookie'] ?? ''))[0], $m);
    $uiJar[$name] = $m[1] ?? '';
}
check(count(array_filter($uiJar)) === 4, 'four people signed in');
// A request as the browser sends it ($headers before the Host, so that a test may give another).
$ui = static function (string $method, string $target, array $headers = [], ?string $as = null, ?Standalone $sa = null) use (&$uiSa, &$uiJar, $host): array {
    return ($sa ?? $uiSa)->handle($method, $target, '', $headers + ['host' => $host] + ($as === null ? [] : ['cookie' => 'wge-session=' . $uiJar[$as]]));
};
$frame = ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'same-origin', 'sec-fetch-mode' => 'navigate'];
$asScript = ['sec-fetch-dest' => 'script', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'cors', 'origin' => 'null'];
$asStyle = ['sec-fetch-dest' => 'style', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors'];
$asImage = ['sec-fetch-dest' => 'image', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors'];
// The headers the way's answers carry, written out here (§1.3): never computed by what is tested.
$uiHeaders = ['Content-Security-Policy' => "sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors {$o}", 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store, private'];
$ui404 = ['Content-Type' => 'text/plain; charset=utf-8'] + $uiHeaders;
$same = static function (array $got, array $want): bool {
    ksort($got);
    ksort($want);
    return $got === $want;
};
$markOf = static fn (string $html, string $id): string => preg_match('#/editor/plugin-ui/' . $id . '/(s\.[0-9]+\.[A-Za-z0-9_-]{16}\.[A-Za-z0-9_-]{43})/#', $html, $mm) === 1 ? $mm[1] : '';

// The shell, to an admin, asked by the editor's frame: as WGE makes it, its headers exactly.
[$status, $h, $html] = $ui('GET', '/editor/plugin-ui/map/', $frame, 'admin');
$mark = $markOf($html, 'map');
$files = "{$o}/editor/plugin-ui/map/{$mark}/";
$wgeWay = "{$o}/editor/plugin-ui/_wge/";
$shellHeaders = ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => "sandbox allow-scripts; default-src 'none'; script-src {$files} {$wgeWay}; style-src {$files} {$wgeWay} 'unsafe-inline'; img-src {$files}media/ data: blob:; font-src 'none'; connect-src 'none'; form-action 'none'; frame-src 'none'; worker-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors {$o}",
    'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store, private'];
check($status === 200 && $mark !== '' && $same($h, $shellHeaders), 'the shell: 200, its headers exactly (the sandbox, its files\' and WGE\'s ways only): ' . json_encode($h, JSON_UNESCAPED_SLASHES));
check($html === "<!doctype html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>出展の地図</title>\n<link rel=\"stylesheet\" href=\"/editor/plugin-ui/_wge/plugin-ui.css\">\n<link rel=\"stylesheet\" href=\"/editor/plugin-ui/map/{$mark}/admin.css\">\n<script type=\"module\" src=\"/editor/plugin-ui/map/{$mark}/admin.mjs\"></script>\n</head>\n<body></body>\n</html>\n", 'the shell as WGE makes it: ' . $html);
check(preg_match('/^s\.([0-9]+)\./', $mark, $mm) === 1 && (int) $mm[1] === $clock + 43_200_000 && !str_contains($mark, 'admin'), 'its mark: good for twelve hours, the name not in it');
// Its language is the admin's (admin-english.md §4.3): the frame's request carries the cookie and the
// browser's languages, not the editor's header. Only the lang attribute changes.
$uiLangs = [];
foreach ([['cookie' => 'wge-session=' . $uiJar['admin'] . '; wge_lang=en'], ['accept-language' => 'en-US,en;q=0.9'], ['cookie' => 'wge-session=' . $uiJar['admin'] . '; wge_lang=ja', 'accept-language' => 'en'], ['cookie' => 'wge-session=' . $uiJar['admin'] . '; wge_lang=fr']] as $uiLangHeaders) {
    [, , $uiLangHtml] = $ui('GET', '/editor/plugin-ui/map/', $uiLangHeaders + $frame, 'admin');
    $uiLangs[] = preg_match('/^<!doctype html>\n<html lang="([a-z]+)">\n/', $uiLangHtml, $mm) === 1 && str_replace("lang=\"{$mm[1]}\"", 'lang="ja"', preg_replace('#/s\.[^/]+/#', "/{$mark}/", $uiLangHtml)) === $html ? $mm[1] : null;
}
check($uiLangs === ['en', 'en', 'ja', 'ja'], 'the shell\'s lang: the cookie\'s, else the browser\'s, else Japanese; the rest as before: ' . json_encode($uiLangs));
// Its files, each asked as the shell's document asks it; WGE's two files too.
$fileCases = [
    'its module' => ["/editor/plugin-ui/map/{$mark}/admin.mjs", $asScript, 'text/javascript; charset=utf-8', "export const map = 1;\n", true],
    'its stylesheet' => ["/editor/plugin-ui/map/{$mark}/admin.css", $asStyle, 'text/css; charset=utf-8', "body { color: #222; }\n", false],
    'a picture of its media/' => ["/editor/plugin-ui/map/{$mark}/media/pin.png", $asImage, 'image/png', $uiPng, false],
    'WGE\'s module' => ['/editor/plugin-ui/_wge/api.mjs', $asScript, 'text/javascript; charset=utf-8', "export const wge = {};\n", true],
    'WGE\'s stylesheet' => ['/editor/plugin-ui/_wge/plugin-ui.css', $asStyle, 'text/css; charset=utf-8', "body { margin: 0; }\n", false],
];
foreach ($fileCases as $what => [$target, $headers, $type, $bytes, $module]) {
    [$status, $h, $out] = $ui('GET', $target, $headers);
    check($status === 200 && $out === $bytes && $same($h, ['Content-Type' => $type] + $uiHeaders + ($module ? ['Access-Control-Allow-Origin' => '*'] : [])), "{$what}: given, its headers exactly (Access-Control-Allow-Origin on modules alone): " . json_encode([$status, $h]));
}
// Refused, each the same 404 with the way's headers exactly: never the editor's, never a 3xx (§1.3, §1.5, §9.1).
$changedSignature = substr($mark, 0, -1) . (str_ends_with($mark, 'A') ? 'B' : 'A');
$refusals = [
    // The shell.
    'the shell, not signed in' => ['GET', '/editor/plugin-ui/map/', $frame, null],
    'the shell for admins, to an editor' => ['GET', '/editor/plugin-ui/map/', $frame, 'editor'],
    'the shell for editors, to a writer' => ['GET', '/editor/plugin-ui/board/', $frame, 'writer'],
    'the shell of a plugin off' => ['GET', '/editor/plugin-ui/dark/', $frame, 'admin'],
    'the shell of one waiting to be approved again' => ['GET', '/editor/plugin-ui/later/', $frame, 'admin'],
    'the shell of a plugin without a screen' => ['GET', '/editor/plugin-ui/plain/', $frame, 'admin'],
    'the shell of no plugin' => ['GET', '/editor/plugin-ui/nowhere/', $frame, 'admin'],
    'the shell without Fetch Metadata' => ['GET', '/editor/plugin-ui/map/', [], 'admin'],
    'the shell with Sec-Fetch-Dest alone' => ['GET', '/editor/plugin-ui/map/', ['sec-fetch-dest' => 'iframe'], 'admin'],
    'the shell opened at the top' => ['GET', '/editor/plugin-ui/map/', ['sec-fetch-dest' => 'document', 'sec-fetch-site' => 'none', 'sec-fetch-mode' => 'navigate'], 'admin'],
    'the shell the frame moved to (no cookie)' => ['GET', '/editor/plugin-ui/map/', ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate'], null],
    'the shell the frame moved to, a cookie besides' => ['GET', '/editor/plugin-ui/map/', ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate'], 'admin'],
    'the shell framed by another site' => ['GET', '/editor/plugin-ui/map/', ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'same-site'], 'admin'],
    'the shell without its trailing slash' => ['GET', '/editor/plugin-ui/map', $frame, 'admin'],
    'the shell posted to' => ['POST', '/editor/plugin-ui/map/', $frame + $json, 'admin'],
    'the shell asked by HEAD' => ['HEAD', '/editor/plugin-ui/map/', $frame, 'admin'],
    'the way itself' => ['GET', '/editor/plugin-ui/', $frame, 'admin'],
    'the shell with a query' => ['GET', '/editor/plugin-ui/map/?a', $frame, 'admin'],
    'the shell with an escape' => ['GET', '/editor/plugin-ui/%6dap/', $frame, 'admin'],
    'the shell to another Host' => ['GET', '/editor/plugin-ui/map/', $frame + ['host' => 'evil.example'], 'admin'],
    'an expired session\'s cookie' => ['GET', '/editor/plugin-ui/map/', $frame + ['cookie' => 'wge-session=' . str_repeat('A', 43)], null],
    // A plugin's files.
    'a file without a mark' => ['GET', '/editor/plugin-ui/map/admin.mjs', $asScript, null],
    'a module asked as a stylesheet' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", $asStyle, null],
    'a module asked without Origin null' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", array_diff_key($asScript, ['origin' => 1]), null],
    'a module asked without CORS' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", ['sec-fetch-mode' => 'no-cors'] + $asScript, null],
    'a module the frame moved to' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate'], null],
    'a module opened at the top' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", ['sec-fetch-dest' => 'document', 'sec-fetch-site' => 'none'], 'admin'],
    'a module asked from the same origin' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", ['sec-fetch-site' => 'same-origin'] + $asScript, 'admin'],
    'a module without Fetch Metadata' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", [], null],
    'a stylesheet asked with an Origin' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.css", $asStyle + ['origin' => 'null'], null],
    'a stylesheet asked as a picture' => ['GET', "/editor/plugin-ui/map/{$mark}/admin.css", $asImage, null],
    'a picture asked as a module' => ['GET', "/editor/plugin-ui/map/{$mark}/media/pin.png", $asScript, null],
    'a module it does not declare' => ['GET', "/editor/plugin-ui/map/{$mark}/other.mjs", $asScript, null],
    'a hidden file' => ['GET', "/editor/plugin-ui/map/{$mark}/.hidden.mjs", $asScript, null],
    'an SVG of its media/' => ['GET', "/editor/plugin-ui/map/{$mark}/media/plan.svg", $asImage, null],
    'a PDF of its media/' => ['GET', "/editor/plugin-ui/map/{$mark}/media/plan.pdf", $asImage, null],
    'a hidden picture' => ['GET', "/editor/plugin-ui/map/{$mark}/media/.pin.png", $asImage, null],
    'a picture of an upper-case name' => ['GET', "/editor/plugin-ui/map/{$mark}/media/Pin.png", $asImage, null],
    'a link in its media/' => ['GET', "/editor/plugin-ui/map/{$mark}/media/link.png", $asImage, null],
    'its plugin.json' => ['GET', "/editor/plugin-ui/map/{$mark}/plugin.json", $asScript, null],
    'dot segments' => ['GET', "/editor/plugin-ui/map/{$mark}/../plugin.json", $asScript, null],
    'escaped dot segments' => ['GET', "/editor/plugin-ui/map/{$mark}/%2e%2e/plugin.json", $asScript, null],
    'another plugin\'s file with this mark' => ['GET', "/editor/plugin-ui/board/{$mark}/board.js", $asScript, null],
    'a signature changed' => ['GET', "/editor/plugin-ui/map/{$changedSignature}/admin.mjs", $asScript, null],
    'a mark of another form' => ['GET', '/editor/plugin-ui/map/s.1.abc.def/admin.mjs', $asScript, null],
    'a mark with a leading zero' => ['GET', '/editor/plugin-ui/map/s.0' . substr($mark, 2) . '/admin.mjs', $asScript, null],
    // WGE's two files, and nothing else of its folder nor of the editor's.
    'WGE\'s module the frame moved to' => ['GET', '/editor/plugin-ui/_wge/api.mjs', ['sec-fetch-dest' => 'iframe', 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate'], null],
    'WGE\'s module opened at the top' => ['GET', '/editor/plugin-ui/_wge/api.mjs', ['sec-fetch-dest' => 'document', 'sec-fetch-site' => 'none'], 'admin'],
    'WGE\'s module asked as a stylesheet' => ['GET', '/editor/plugin-ui/_wge/api.mjs', $asStyle, null],
    'WGE\'s stylesheet asked as a module' => ['GET', '/editor/plugin-ui/_wge/plugin-ui.css', $asScript, null],
    'WGE\'s module without Fetch Metadata' => ['GET', '/editor/plugin-ui/_wge/api.mjs', [], null],
    'another file of WGE\'s folder' => ['GET', '/editor/plugin-ui/_wge/index.html', $asScript, null],
    'WGE\'s module by the editor\'s files\' way' => ['GET', '/editor/plugin-ui/api.mjs', $asScript, null],
    'WGE\'s module by an escape of the way' => ['GET', '/editor/plugin-ui/%61pi.mjs', $asScript, null],
];
$wrong = [];
foreach ($refusals as $what => [$method, $target, $headers, $as]) {
    [$status, $h, $out] = $ui($method, $target, $headers, $as);
    if ($status !== 404 || !$same($h, $ui404) || $out !== "Not found\n") {
        $wrong[] = "{$what}: " . json_encode([$status, $h, mb_strimwidth((string) $out, 0, 80)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
check($wrong === [], count($refusals) . ' requests under the way refused, each the same 404 with the way\'s headers exactly: ' . implode("\n  ", $wrong));
// Not under the way, as received: the editor's files' way refuses a dot segment before it ever reaches WGE's files.
[$status, $h] = $ui('GET', '/editor/./plugin-ui/api.mjs', $asScript);
check($status === 404 && ($h['X-Frame-Options'] ?? null) === 'DENY', 'the editor\'s files\' way with a dot segment: its 404 (WGE\'s module never given as an editor\'s file)');
// The shell to those it is opened to: board to an editor, notes to a writer.
[$status] = $ui('GET', '/editor/plugin-ui/board/', $frame, 'editor');
[$status2] = $ui('GET', '/editor/plugin-ui/notes/', $frame, 'writer');
[$status3] = $ui('GET', '/editor/plugin-ui/notes/', $frame, 'admin');
check([$status, $status2, $status3] === [200, 200, 200], 'board to an editor, notes to a writer and to an admin');

// In a folder ("/cms", standalone.md §8.1's B): the way judged with its base; the shell's ways and the
// page's frame-src with it.
$uiCms = $uiGate('/cms');
[$status, $h, $html] = $ui('GET', '/cms/editor/plugin-ui/map/', $frame, 'admin', $uiCms);
$cmsMark = $markOf($html, 'map');
check($status === 200 && str_contains($h['Content-Security-Policy'] ?? '', "script-src {$o}/cms/editor/plugin-ui/map/{$cmsMark}/ {$o}/cms/editor/plugin-ui/_wge/;") && str_contains($html, "src=\"/cms/editor/plugin-ui/map/{$cmsMark}/admin.mjs\""), 'in a folder: the shell, its ways with the folder: ' . json_encode($h, JSON_UNESCAPED_SLASHES));
foreach (['/cms/editor/plugin-ui/x/?a', '/cms/editor/plugin-ui/%2e%2e/editor/index.html', '/cms/editor/plugin-ui/map'] as $target) {
    [$status, $h] = $ui('GET', $target, $frame, 'admin', $uiCms);
    check($status === 404 && $same($h, $ui404), "in a folder, {$target}: the way's 404: " . json_encode($h, JSON_UNESCAPED_SLASHES));
}
[$status, $h] = $ui('GET', '/editor/plugin-ui/map/', $frame, 'admin', $uiCms);
check($status === 404 && ($h['X-Frame-Options'] ?? null) === 'DENY', 'in a folder, the way without it is not WGE\'s (the editor\'s 404)');

// The page that frames a screen (§1.2, §9.1): its frame-src the way only, with the folder; the other
// pages' policy as it was.
[, $h] = $ui('GET', '/editor/index.html');
$editorPolicy = (string) ($h['Content-Security-Policy'] ?? '');
check(substr_count($editorPolicy, "frame-src 'self'") === 1, 'the editor\'s policy has one frame-src \'self\'');
[$status, $h] = $ui('GET', '/editor/plugin-ui.html');
check($status === 200 && ($h['Content-Security-Policy'] ?? null) === str_replace("frame-src 'self'", "frame-src {$o}/editor/plugin-ui/", $editorPolicy), 'plugin-ui.html: frame-src the way only, the rest of the policy as the editor\'s: ' . ($h['Content-Security-Policy'] ?? ''));
[$status, $h] = $ui('GET', '/cms/editor/plugin-ui.html', [], null, $uiCms);
check($status === 200 && ($h['Content-Security-Policy'] ?? null) === str_replace("frame-src 'self'", "frame-src {$o}/cms/editor/plugin-ui/", $editorPolicy), 'in a folder, with it');
[, $h] = $ui('GET', '/editor/plugin-ui.html?x=1');
check(str_contains($h['Content-Security-Policy'] ?? '', "frame-src {$o}/editor/plugin-ui/;"), 'refused with a query: narrowed too');
foreach (['/editor/index.html', '/api/ping', '/editor/plugin-ui.htm', '/editor/plugin-ui.html.bak'] as $target) {
    [, $h] = $ui('GET', $target, [], 'admin');
    check(($h['Content-Security-Policy'] ?? null) === $editorPolicy, "{$target}: the editor's policy as it was");
}

// The screens one may open (§2.6): each role its own; nothing of those off, waiting or without a screen.
$screensOf = static function (?string $as, ?Standalone $sa = null) use ($ui): array {
    [$status, , $out] = $ui('GET', '/api/plugin-ui', [], $as, $sa);
    return [$status, json_decode((string) $out, true)];
};
[$status, $reply] = $screensOf('admin');
check($status === 200 && array_column($reply['screens'] ?? [], 'id') === ['board', 'map', 'notes'], 'an admin: all three screens: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
check(($reply['screens'][2] ?? null) === ['id' => 'notes', 'label' => '覚え書き', 'who' => 'edit', 'types' => ['memo'], 'name' => '覚え書き', 'pluginVersion' => '2.1', 'drafts' => true]
    && ($reply['screens'][1]['types'] ?? null) === ['stall'] && ($reply['screens'][0]['types'] ?? null) === []
    && ($reply['screens'][1]['pluginVersion'] ?? null) === '1.0.0' && ($reply['screens'][0]['pluginVersion'] ?? null) === '' && ($reply['screens'][1]['drafts'] ?? null) === false, 'each: its id, label, who may open it, its types\' ids, its name, version and whether it writes drafts; nothing else');
check(array_column($screensOf('editor')[1]['screens'] ?? [], 'id') === ['board', 'notes'] && array_column($screensOf('writer')[1]['screens'] ?? [], 'id') === ['notes'], 'an editor: board and notes; a writer: notes');
check($screensOf(null)[0] === 401 && $screensOf('admin', $uiGate(withPlugins: false))[0] === 404, 'not signed in: 401; no plugins: 404');

// A mark is good only while what made it holds (§1.3): the same person, there, not stopped, still one
// it is opened to; the plugin on and the same version; not past its time. Each refused as the 404 above.
$fileOf = static fn (string $id, string $mark, string $file): array => $ui('GET', "/editor/plugin-ui/{$id}/{$mark}/{$file}", $asScript);
[, , $html] = $ui('GET', '/editor/plugin-ui/board/', $frame, 'editor');
$editorMark = $markOf($html, 'board');
[, , $html] = $ui('GET', '/editor/plugin-ui/board/', $frame, 'gone');
$goneMark = $markOf($html, 'board');
check($fileOf('board', $editorMark, 'board.js')[0] === 200 && $fileOf('board', $goneMark, 'board.js')[0] === 200, 'an editor\'s and another admin\'s marks: given');
// Another's person part with this signature.
$swapped = implode('.', [...array_slice(explode('.', $editorMark), 0, 2), explode('.', $goneMark)[2], explode('.', $editorMark)[3]]);
check($same($fileOf('board', $swapped, 'board.js')[1], $ui404), 'a mark with another person\'s part: 404');
$uiAccounts->setDisabled('gone', true);
check($fileOf('board', $goneMark, 'board.js')[0] === 404, 'one stopped: their mark no longer good');
$uiAccounts->setRole('editor', 'writer');
check($fileOf('board', $editorMark, 'board.js')[0] === 404, 'one whose role no longer opens it: no longer good');
$uiAccounts->setRole('editor', 'editor');
check($fileOf('board', $editorMark, 'board.js')[0] === 200, 'and good again with the role back (the mark is the person\'s, checked each time)');
// A new version of the plugin (another plugin.json, the same rights): the marks of the old one are not good.
$uiPut('map', ['description' => '新しい版'] + $uiMap, []);
// (Each request reads the folders; this test keeps one Plugins, so it reads them again here.)
$uiPlugins->reread();
check($fileOf('map', $mark, 'admin.mjs')[0] === 404, 'its plugin.json changed: the old version\'s mark no longer good');
[, , $html] = $ui('GET', '/editor/plugin-ui/map/', $frame, 'admin');
$mark = $markOf($html, 'map');
check($fileOf('map', $mark, 'admin.mjs')[0] === 200, 'a new shell gives a mark of the new version');
// The plugin turned off: nothing of it.
$uiPlugins->disable('board');
check($fileOf('board', $editorMark, 'board.js')[0] === 404 && $ui('GET', '/editor/plugin-ui/board/', $frame, 'editor')[0] === 404, 'turned off: its shell and files 404');
// The second step required, not set up (§9.1): the shell refused as any way but setting it up; and the file.
$uiStep = $uiGate(second: true);
check($ui('GET', '/editor/plugin-ui/map/', $frame, 'admin', $uiStep)[0] === 404 && $same($ui('GET', '/editor/plugin-ui/map/', $frame, 'admin', $uiStep)[1], $ui404)
    && $ui('GET', "/editor/plugin-ui/map/{$mark}/admin.mjs", $asScript, null, $uiStep)[0] === 404, 'the second step required and not set up: the shell and its files refused (enroll)');
// Past its time: twelve hours.
$clock += 43_200_000;
check($fileOf('map', $mark, 'admin.mjs')[0] === 404, 'past twelve hours: no longer good');
$clock -= 43_200_000;
check($fileOf('map', $mark, 'admin.mjs')[0] === 200, 'within them: good');
// The clock set back a little after the shell (a virtual machine's steps back): still good. Set back an
// hour, its time is further ahead than any mark this server makes: not good (PluginUi::MARK_AHEAD_MS).
$clock -= 1_000;
check($fileOf('map', $mark, 'admin.mjs')[0] === 200, 'the clock a second back: still good');
$clock -= 3_600_000 - 1_000;
check($fileOf('map', $mark, 'admin.mjs')[0] === 404, 'an hour back: its time thirteen hours ahead, not good');
$clock += 3_600_000;
// The way's letters in another case (a server whose files' names take any case): still the way.
[$status, $h] = $ui('GET', '/editor/Plugin-UI/_wge/api.mjs', $asScript);
check($status === 404 && $same($h, $ui404), 'the way in capitals: the way\'s 404, never the editor\'s file: ' . json_encode($h, JSON_UNESCAPED_SLASHES));
[, $h] = $ui('GET', '/editor/PLUGIN-UI.html');
check(($h['Content-Security-Policy'] ?? null) === str_replace("frame-src 'self'", "frame-src {$o}/editor/plugin-ui/", $editorPolicy), 'the page in capitals: narrowed too');
// The plugins' list says each one's screen (§6: its row's words; for admins).
[$status, , $out] = $ui('GET', '/api/plugins', [], 'admin');
$uiRows = array_column(json_decode((string) $out, true)['plugins'] ?? [], null, 'id');
check(($uiRows['notes']['adminUi'] ?? null) === ['label' => '覚え書き', 'who' => 'edit', 'drafts' => true] && !isset($uiRows['plain']['adminUi']), 'the plugins\' list: each screen\'s label, who may open it and whether it writes drafts: ' . $status . ' ' . mb_strimwidth((string) $out, 0, 300));

// The key of the marks (§1.3): one, made with the first mark; never copied into a backup nor an export.
$uiKeys = (static function () use ($uiDb): int {
    try {
        return (int) $uiDb->query('SELECT COUNT(*) FROM plugin_ui_secrets')->fetchColumn();
    } catch (\PDOException) {
        return -1;
    }
})();
check($uiKeys === 1 && in_array('plugin_ui_secrets', Backups::NOT_COPIED, true) && in_array('plugin_ui_secrets', Backups::KEPT, true)
    && in_array('plugin_ui_secrets', Backups::EXPORT_SKIPPED, true) && (\WebGenEngine\Server\SiteSource::TABLES['plugin_ui_secrets'] ?? null) === 'left', 'its key: one row; neither copied into a backup, put back, exported, nor the site\'s source');
// The key, once made, is only read: a shell writes nothing (no write lock for a GET). A database that
// tells what it is asked, and plugins that tell when they are read.
$uiSaid = new class ('sqlite::memory:') extends \PDO {
    /** @var list<string> */
    public array $said = [];

    public function exec(string $statement): int|false
    {
        $this->said[] = $statement;
        return parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->said[] = $query;
        return parent::prepare($query, $options);
    }
};
$uiResolved = 0;
$uiDirect = new \WebGenEngine\Server\PluginUi($uiSaid, static function () use ($uiPlugins, &$uiResolved): array {
    $uiResolved++;
    return $uiPlugins->resolve()['screens'];
}, $uiAccounts, $uiPackages, $now);
$uiAsAdmin = ['name' => 'admin', 'can' => Accounts::ROLES['admin']];
$uiFirst = $uiDirect->shell('map', $uiAsAdmin, $frame, $o, '');
$uiSaid->said = [];
$uiSecond = $uiDirect->shell('map', $uiAsAdmin, $frame, $o, '');
$uiWrites = array_values(array_filter($uiSaid->said, static fn (string $s): bool => preg_match('/^\s*(?:CREATE|INSERT|UPDATE|DELETE|REPLACE)\b/i', $s) === 1));
check(($uiFirst[0] ?? 0) === 200 && ($uiSecond[0] ?? 0) === 200 && $uiWrites === [], 'the marks\' key, once made, is only read: a second shell writes nothing: ' . json_encode($uiWrites));
// A mark of the right form and time but of no one: refused before the plugins are read, whatever the
// plugin and the file, so that its time does not tell whether a plugin has a screen or declares a
// file (§9.2); through the gate, the same 404 for each.
$uiForged = 's.' . ($clock + 3_600_000) . '.' . str_repeat('A', 16) . '.' . str_repeat('B', 43);
$uiResolved = 0;
$uiForgedAnswers = [];
foreach ([['map', 'admin.mjs'], ['map', 'other.mjs'], ['nowhere', 'admin.mjs'], ['plain', 'admin.mjs']] as [$uiId, $uiFile]) {
    $uiForgedAnswers[] = $uiDirect->file($uiId, $uiForged, $uiFile, $asScript, $o);
    $uiForgedAnswers[] = $ui('GET', "/editor/plugin-ui/{$uiId}/{$uiForged}/{$uiFile}", $asScript) === [404, $ui404, "Not found\n"];
}
check($uiForgedAnswers === [null, true, null, true, null, true, null, true] && $uiResolved === 0, 'a mark of no one: refused before the plugins are read (read ' . $uiResolved . ' times), the same 404 through the gate: ' . json_encode($uiForgedAnswers));
// One's own mark: the plugins read, the file given.
$uiOwn = $uiDirect->file('map', $markOf((string) ($uiFirst[2] ?? ''), 'map'), 'admin.mjs', $asScript, $o);
check(($uiOwn[0] ?? 0) === 200 && ($uiOwn[2] ?? '') === "export const map = 1;\n" && $uiResolved === 1, 'one\'s own mark: the plugins read once, the file given');

// The record of changes says a change came from a plugin's screen (the editor's mark, X-WGE-Via): a
// plugin's id only (§2.3).
@unlink($uiAudit);
foreach (['plugin:map', 'plugin:Map', 'plugin:map/x', 'plugin:' . str_repeat('a', 33), 'plugin:', 'map', "plugin:map\n"] as $i => $via) {
    $uiSa->handle('POST', "/api/pages/via-{$i}/load", json_encode(['initialSource' => "<Text>a</Text>\n"]), ['host' => $host, 'cookie' => 'wge-session=' . $uiJar['admin'], 'x-wge-via' => $via] + $json);
}
$uiLines = array_map(static fn (string $l): array => json_decode($l, true), file($uiAudit, FILE_IGNORE_NEW_LINES) ?: []);
check(count($uiLines) === 7 && array_column($uiLines, 'via') === ['plugin:map'] && ($uiLines[0]['via'] ?? null) === 'plugin:map' && !array_key_exists('via', $uiLines[1]), 'the record: via for a plugin\'s id alone, nothing for any other value: ' . json_encode($uiLines, JSON_UNESCAPED_UNICODE));

// Through the real entry over HTTP (PHP's built-in server): what reaches the browser, line by line (the
// headers' sandbox is one of the two guards, §7 の 2): one CSP, the way's; no X-Frame-Options; no 3xx.
$uiWeb = $uiRoot . '/web';
mkdir("{$uiWeb}/site", 0775, true);
mkdir("{$uiWeb}/plugins/map", 0775, true);
file_put_contents("{$uiWeb}/plugins/map/plugin.json", json_encode(['version' => 1, 'id' => 'map'] + $uiMap, JSON_UNESCAPED_UNICODE));
file_put_contents("{$uiWeb}/plugins/map/admin.mjs", "export {};\n");
file_put_contents("{$uiWeb}/plugins/map/admin.css", "body {}\n");
$uiPort = TestDb::freePort();
$uiOrigin = "http://127.0.0.1:{$uiPort}";
$uiEnv = ['WGE_DATA' => $uiWeb, 'WGE_SITE_DIR' => "{$uiWeb}/site", 'WGE_ORIGIN' => $uiOrigin, 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional']
    + array_diff_key(getenv(), array_flip(['WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_DATA', 'WGE_HOME']));
$uiAdd = proc_open([PHP_BINARY, ...TestDb::entryArgs($uiWeb), __DIR__ . '/standalone-entry.php', '--add-admin', 'chief'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $uiPipes, null, $uiEnv);
fwrite($uiPipes[0], "chief-password-1\n");
fclose($uiPipes[0]);
stream_get_contents($uiPipes[1]);
stream_get_contents($uiPipes[2]);
proc_close($uiAdd);
$uiServer = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$uiPort}", TestDb::entryRouter($uiWeb, __DIR__ . '/standalone-entry.php')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $uiPipes, null, $uiEnv);
TestDb::waitForServer($uiServer, $uiPort);
$uiCookie = '';
/** [status, the header lines as sent, body]. */
$uiHttp = static function (string $method, string $path, array $headers = [], ?array $input = null) use ($uiOrigin, &$uiCookie): array {
    $lines = [...$headers, ...($uiCookie === '' ? [] : ["Cookie: {$uiCookie}"])];
    if ($input !== null) {
        $lines = [...$lines, "Origin: {$uiOrigin}", 'Content-Type: application/json', 'X-WGE-Request: 1'];
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $input === null ? '' : json_encode($input), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
    $text = @file_get_contents($uiOrigin . $path, false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    foreach ($head as $line) {
        if (preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1) {
            $uiCookie = $m[1];
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, $head, (string) $text];
};
$uiHttp('POST', '/api/login', [], ['name' => 'chief', 'password' => 'chief-password-1']);
[$status, , $out] = $uiHttp('POST', '/api/plugins/map/enable', [], ['permissions' => ['data-types', 'admin-ui']]);
check($status === 200, 'the real entry: the plugin with a screen turned on: ' . $status . ' ' . mb_strimwidth($out, 0, 300));
$cspOf = static fn (array $head): array => array_values(array_filter($head, static fn (string $l): bool => stripos($l, 'Content-Security-Policy:') === 0));
$xfoOf = static fn (array $head): array => array_values(array_filter($head, static fn (string $l): bool => stripos($l, 'X-Frame-Options:') === 0));
[$status, $head, $html] = $uiHttp('GET', '/editor/plugin-ui/map/', ['Sec-Fetch-Dest: iframe', 'Sec-Fetch-Site: same-origin', 'Sec-Fetch-Mode: navigate']);
$csp = $cspOf($head);
check($status === 200 && count($csp) === 1 && str_starts_with($csp[0], 'Content-Security-Policy: sandbox allow-scripts; default-src \'none\';') && $xfoOf($head) === [] && str_contains($html, '<script type="module" src="/editor/plugin-ui/map/s.'), 'the real entry: the shell with one CSP, its own sandbox, no X-Frame-Options: ' . json_encode($head));
$uiMark = preg_match('#/editor/plugin-ui/map/(s\.[^/]+)/admin\.mjs#', $html, $mm) === 1 ? $mm[1] : '';
[$status, $head] = $uiHttp('GET', "/editor/plugin-ui/map/{$uiMark}/admin.mjs", ['Sec-Fetch-Dest: script', 'Sec-Fetch-Site: cross-site', 'Sec-Fetch-Mode: cors', 'Origin: null']);
$csp = $cspOf($head);
check($status === 200 && count($csp) === 1 && str_starts_with($csp[0], 'Content-Security-Policy: sandbox; default-src \'none\';') && $xfoOf($head) === [] && in_array('Access-Control-Allow-Origin: *', $head, true), 'the real entry: its module, one CSP (sandbox), CORS open: ' . json_encode($head));
foreach (['/editor/plugin-ui/nowhere/', '/editor/plugin-ui/map', '/editor/plugin-ui/map/?a', '/editor/plugin-ui/_wge/api.mjs'] as $path) {
    [$status, $head] = $uiHttp('GET', $path);
    $csp = $cspOf($head);
    check($status === 404 && count($csp) === 1 && str_starts_with($csp[0], 'Content-Security-Policy: sandbox; default-src \'none\';') && $xfoOf($head) === [], "the real entry: {$path} refused, one CSP (sandbox), no X-Frame-Options, no 3xx: " . json_encode($head));
}
[, $head] = $uiHttp('GET', '/editor/plugin-ui.html');
$csp = $cspOf($head);
check(count($csp) === 1 && str_contains($csp[0], "frame-src {$uiOrigin}/editor/plugin-ui/;"), 'the real entry: plugin-ui.html\'s one CSP, its frame-src the way only: ' . json_encode($csp));
proc_terminate($uiServer);
proc_close($uiServer);

// The development server (router.php, §4.1): no plugin's screen, nothing of its way in any case of its
// letters, and, as Standalone and a front, no editor's or source's file by a path with "//" in it (it
// would reach the way as /editor//plugin-ui/…). Asked as sent, never made tidy by a client.
// Started on a port picked at random; when it does not answer (the port taken, a slow start under a
// loaded CI runner: every path once read 0 on a MariaDB job), it is stopped and started again on another,
// three times at most, so that what is checked below is the router, not the start.
$uiDevUp = false;
for ($try = 0; $try < 3 && !$uiDevUp; $try++) {
    $uiDevPort = TestDb::freePort();
    $uiDev = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$uiDevPort}", '-t', dirname(__DIR__), __DIR__ . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $uiPipes, null, ['WGE_DATA' => "{$uiRoot}/dev-data"] + array_diff_key(getenv(), array_flip(['WGE_DATA', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE'])));
    for ($i = 0; $i < 200 && proc_get_status($uiDev)['running'] && ($sock = @fsockopen('127.0.0.1', $uiDevPort, $errno, $errstr, 0.1)) === false; $i++) {
        usleep(50_000);
    }
    if (isset($sock) && $sock !== false) {
        fclose($sock);
        $uiDevUp = true;
    } else {
        proc_terminate($uiDev);
        proc_close($uiDev);
    }
    unset($sock);
}
check($uiDevUp, 'the development server (php -S with router.php) answers on one of three ports tried');
$uiDevStatus = [];
foreach (['/editor/index.html', '/editor//index.html', '/editor///index.html', '/source//schema.json', '/editor/%2Findex.html', '/editor//plugin-ui/api.mjs', '/editor/plugin-ui/api.mjs', '/editor/Plugin-UI/api.mjs', '/editor/plugin-ui%2Fapi.mjs'] as $path) {
    $sock = @fsockopen('127.0.0.1', $uiDevPort, $errno, $errstr, 5);
    if ($sock === false) {
        $uiDevStatus[$path] = 0;
        continue;
    }
    fwrite($sock, "GET {$path} HTTP/1.0\r\nHost: 127.0.0.1:{$uiDevPort}\r\n\r\n");
    $uiDevStatus[$path] = preg_match('#^HTTP/\S+ (\d{3})#', (string) stream_get_contents($sock), $mm) === 1 ? (int) $mm[1] : 0;
    fclose($sock);
}
if ($uiDevUp) {
    proc_terminate($uiDev);
    proc_close($uiDev);
}
check(array_values($uiDevStatus) === [200, 404, 404, 404, 404, 404, 404, 404, 404], 'the development server: the editor\'s file, and nothing by a path with "//" nor under the way: ' . json_encode($uiDevStatus));
$uiDb = null;
removeTree($uiRoot);

// ------------------------------------------------- part 19: the admin screens' language (admin-english.md §4)

$lgDb = TestDb::open('sqlite::memory:');
$lgAccounts = new Accounts($lgDb, $now, nameLimit: 50, allLimit: 500, hashOptions: $cheap);
$lgSite = $site . '-lang';
mkdir($lgSite, 0775, true);
$lgApi = new Api($lgDb, $lgSite, $format, $renderer, $now, hosts: [$host]);
$lgSa = new Standalone($lgAccounts, $lgApi, $lgDb, $packages, $lgSite, ['http://127.0.0.1:8770'], null, $now);
$lgAccounts->addUser('boss', 'admin', 'boss-password-12');
$lgAccounts->addUser('pen', 'writer', 'pen-password-123');
$lgPost = $json + ['origin' => 'http://127.0.0.1:8770', 'sec-fetch-site' => 'same-origin'];
$lgSessions = [];
// One request as [status, headers, body]: $lang the headers that say a language ("cookie" one beside the session's).
$lg = static function (string $method, string $target, ?array $body, ?string $as, array $lang = []) use ($lgSa, $host, $lgPost, &$lgSessions): array {
    $cookies = array_filter([$lang['cookie'] ?? null, $as === null ? null : 'wge-session=' . ($lgSessions[$as] ?? '')]);
    unset($lang['cookie']);
    $h = $lang + ['host' => $host] + ($cookies === [] ? [] : ['cookie' => implode('; ', $cookies)]) + ($method === 'POST' ? $lgPost : []);
    [$status, $headers, $out] = $lgSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if ($as !== null && preg_match('/^wge-session=([^;]+)/', (array) ($headers['Set-Cookie'] ?? []) === [] ? '' : ((array) $headers['Set-Cookie'])[0], $m) === 1) {
        $lgSessions[$as] = $m[1];
    }
    return [$status, $headers, json_decode($out, true)];
};
foreach (['boss' => 'boss-password-12', 'pen' => 'pen-password-123'] as $name => $password) {
    $lg('POST', '/api/login', ['name' => $name, 'password' => $password], $name);
}
check(isset($lgSessions['boss'], $lgSessions['pen']), 'two people signed in to try the languages with');

// The language picks the words only: whatever a request says it in, or says that is no language,
// the same status, the same answer but its words, the same headers; never a file named by it.
$variants = [
    'none' => [[], 'ja'], 'ja' => [['x-wge-lang' => 'ja'], 'ja'], 'en' => [['x-wge-lang' => 'en'], 'en'],
    'en cookie' => [['cookie' => 'wge_lang=en'], 'en'], 'en browser' => [['accept-language' => 'en-US,en;q=0.9'], 'en'],
    'header over cookie' => [['x-wge-lang' => 'ja', 'cookie' => 'wge_lang=en', 'accept-language' => 'en'], 'ja'],
    'a path' => [['x-wge-lang' => '../../../../etc/passwd'], 'ja'], 'a path to a table' => [['x-wge-lang' => '../words/en'], 'ja'],
    'upper case' => [['x-wge-lang' => 'EN'], 'ja'], 'long' => [['x-wge-lang' => str_repeat('e', 9000)], 'ja'],
    'NUL' => [['x-wge-lang' => "en\0"], 'ja'], 'a cookie that is a path' => [['cookie' => 'wge_lang=../en'], 'ja'],
    'not a language' => [['x-wge-lang' => 'fr', 'accept-language' => 'fr'], 'en'],
];
$japanese = static fn (string $text): bool => preg_match('/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ff01}-\x{ff60}]/u', $text) === 1;
$without = static fn (?array $body): ?array => $body === null ? null : array_diff_key($body, ['message' => true]);
$asked = [
    'ping before signing in' => ['GET', '/api/ping', null, null],
    'a wrong password' => ['POST', '/api/login', ['name' => 'pen', 'password' => 'not-the-password-1'], null],
    'a writer on the users' => ['GET', '/api/users', null, 'pen'],
    'a writer adding someone' => ['POST', '/api/users', ['name' => 'new', 'role' => 'admin', 'password' => 'new-password-123'], 'pen'],
    'an admin on the users' => ['GET', '/api/users', null, 'boss'],
    'an admin adding someone, not confirmed' => ['POST', '/api/users', ['name' => 'new', 'role' => 'writer', 'password' => 'new-password-123'], 'boss'],
    'ping signed in' => ['GET', '/api/ping', null, 'pen'],
    'a wrong current password' => ['POST', '/api/account/password', ['current' => 'not-the-password-1', 'password' => 'another-password-1'], 'pen'],
    'a body not JSON' => ['POST', '/api/account/password', null, 'pen'],
    'one\'s own account' => ['GET', '/api/account', null, 'pen'],
];
foreach ($asked as $what => [$method, $target, $body, $as]) {
    $base = $lg($method, $target, $body, $as);
    $same = true;
    $words = true;
    foreach ($variants as $name => [$lang, $expected]) {
        $got = $lg($method, $target, $body, $as, $lang);
        $same = $same && $got[0] === $base[0] && $got[1] === $base[1] && $without($got[2]) === $without($base[2]);
        if (isset($base[2]['message'])) {
            $words = $words && is_string($got[2]['message'] ?? null) && ($expected === 'ja' ? $got[2]['message'] === $base[2]['message'] : !$japanese($got[2]['message']) && $got[2]['message'] !== '');
        }
    }
    check($same, "{$what}: the same status, answer and headers in every language ({$base[0]})");
    check($words, "{$what}: the words in the language asked, Japanese for anything else");
}
check($lg('GET', '/api/ping', null, null)[2]['message'] === 'ログインしてください。しばらく操作しなかったときは、もう一度ログインしてください。' && $lg('GET', '/api/ping', null, null, ['x-wge-lang' => 'en'])[2]['message'] === 'Please sign in. If you have been away for a while, sign in again.', 'ping\'s words before signing in, in each language');
[$status, , $body] = $lg('GET', '/api/users', null, 'pen', ['x-wge-lang' => 'en']);
check($status === 403 && $body['reason'] === 'forbidden' && $body['need'] === 'admin' && $body['message'] === 'Only administrators can do this.', 'a refusal for want of a right: the same reason and need, its words in English');

// Each person's own choice (§4.1): auto at first, then Japanese or English, only those.
[$status, , $body] = $lg('GET', '/api/account', null, 'pen');
check($status === 200 && ($body['lang'] ?? null) === 'auto', 'one\'s account says the language chosen: auto at first');
[$status, , $body] = $lg('GET', '/api/ping', null, 'pen');
$penCan = $body['account']['can'] ?? null;
check($status === 200 && !array_key_exists('lang', $body['account'] ?? []), 'while it is auto, ping\'s account has no language (the browser\'s is used)');
foreach ([['lang' => 'fr'], ['lang' => 'EN'], ['lang' => '../en'], ['lang' => ['en']], ['lang' => null], [], ['lang' => 'en', 'role' => 'admin']] as $sent) {
    [$status, , $body] = $lg('POST', '/api/account/lang', $sent, 'pen');
    $ok = $sent === ['lang' => 'en', 'role' => 'admin'];
    check($ok ? $status === 200 : ($status === 400 && $body['reason'] === 'bad-request'), 'a language that is not auto, ja or en is refused: ' . json_encode($sent));
}
[$status, , $body] = $lg('GET', '/api/ping', null, 'pen');
check($status === 200 && ($body['account']['lang'] ?? null) === 'en' && $body['account']['can'] === $penCan && $body['account']['role'] === 'writer', 'chosen: ping\'s account says English; the role and the rights are as they were (a "role" beside it does nothing)');
[$status, , $body] = $lg('GET', '/api/users', null, 'pen', ['x-wge-lang' => 'en']);
check($status === 403 && $body['reason'] === 'forbidden', 'English chosen, a writer is still refused the users');
[$status, , $body] = $lg('POST', '/api/account/lang', ['lang' => 'ja'], 'pen');
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'lang' => 'ja'] && $lgAccounts->langOf('pen') === 'ja', 'Japanese chosen');
[$status, $headers, $body] = $lg('POST', '/api/account/lang', ['lang' => 'auto'], 'pen');
check($status === 200 && $lgAccounts->langOf('pen') === 'auto' && !array_key_exists('lang', $lg('GET', '/api/ping', null, 'pen')[2]['account']), 'auto again: the browser\'s');
check(!str_contains(json_encode($headers), 'wge_lang'), 'the server never sets the language\'s cookie: the screens keep it (§4.2)');
check($lg('POST', '/api/account/lang', ['lang' => 'en'], null)[0] === 401, 'not signed in: no language to keep');
check($lgAccounts->setLang('nobody', 'en') === false && $lgAccounts->setLang('pen', 'fr') === false && $lgAccounts->langOf('nobody') === 'auto', 'Accounts keeps a language only for someone, and only one WGE has');

// The language last used (for the mail sent while it is auto, §4.4): noted at each sign-in, from the
// screen's; one made by an admin starts with the admin's.
$lg('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-123'], 'pen', ['x-wge-lang' => 'en']);
check($lgAccounts->lastLangOf('pen') === 'en', 'signing in notes the language the screen was in');
$lg('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-123'], 'pen', ['x-wge-lang' => '../x', 'accept-language' => 'fr']);
check($lgAccounts->lastLangOf('pen') === 'en', 'a language that is not one WGE has notes nothing new (fr falls to English as before)');
$lg('POST', '/api/login', ['name' => 'pen', 'password' => 'not-the-password-1'], null, ['x-wge-lang' => 'ja']);
check($lgAccounts->lastLangOf('pen') === 'en', 'a failed sign-in notes nothing');
$lgAccounts->setLang('pen', 'en');
[$status, , $body] = $lg('POST', '/api/login', ['name' => 'pen', 'password' => 'pen-password-123'], 'pen');
check($status === 200 && ($body['account']['lang'] ?? null) === 'en', 'signing in says the language chosen, for the screen to follow');
$lg('POST', '/api/account/reauth', ['password' => 'boss-password-12'], 'boss');
[$status, , $body] = $lg('POST', '/api/users', ['name' => 'newcomer', 'role' => 'writer', 'password' => 'newcomer-password-1'], 'boss', ['x-wge-lang' => 'en']);
check($status === 200 && $lgAccounts->lastLangOf('newcomer') === 'en' && $lgAccounts->langOf('newcomer') === 'auto', 'one made by an admin starts with the admin\'s language as the last used, and auto');
check(in_array('account_prefs', Backups::KEPT, true) && in_array('account_prefs', Backups::WITHHELD, true) && !in_array('account_prefs', Backups::NOT_COPIED, true), 'the languages are kept as the people are when a backup is put back, and stay out of a zip taken out as they do');
// The editor's tables and the script before a page is drawn, to anyone (the sign-in page needs them); nothing beside.
[$status, $headers, $body] = $lg('GET', '/editor/words/en/nav.json', null, null);
[$bootStatus, $bootHeaders] = $lgSa->handle('GET', '/editor/words-boot.js', '', ['host' => $host]);
check($status === 200 && str_starts_with($headers['Content-Type'] ?? '', 'application/json') && ($body['nav.item.home'] ?? null) === 'Home' && $bootStatus === 200 && str_starts_with($bootHeaders['Content-Type'] ?? '', 'text/javascript'), 'the words\' tables and words-boot.js are served before signing in');
[$lookStatus, $lookHeaders] = $lgSa->handle('GET', '/editor/look-boot.js', '', ['host' => $host]);
check($lookStatus === 200 && str_starts_with($lookHeaders['Content-Type'] ?? '', 'text/javascript'), 'look-boot.js (the editor\'s look, admin-look.md) is served before signing in');
check($lgSa->handle('GET', '/editor/words/../../server/words/ja/auth.json', '', ['host' => $host])[0] === 404 && $lgSa->handle('GET', '/editor/words/en/nav.php', '', ['host' => $host])[0] === 404, 'no path out of the editor\'s folder, nor a file of another kind');
// Where the second step is required, one who has not set it up yet may still choose the language (admin-english.md §14.2 3), and nothing else is opened.
$lgReq = new Standalone($lgAccounts, $lgApi, $lgDb, $packages, $lgSite, ['http://127.0.0.1:8770'], null, $now, secondFactorRequired: true);
$lgAccounts->addUser('enrolling', 'admin', 'enrolling-password-1');
[, $h] = $lgReq->handle('POST', '/api/login', json_encode(['name' => 'enrolling', 'password' => 'enrolling-password-1']), ['host' => $host] + $lgPost);
preg_match('/^wge-session=([^;]+)/', ((array) ($h['Set-Cookie'] ?? ['']))[0], $m);
$asEnrolling = ['host' => $host, 'cookie' => 'wge-session=' . ($m[1] ?? '')];
[$status] = $lgReq->handle('POST', '/api/account/lang', json_encode(['lang' => 'en']), $asEnrolling + $lgPost);
[$pingStatus, , $ping] = $lgReq->handle('GET', '/api/ping', '', $asEnrolling);
[$usersStatus, , $users] = $lgReq->handle('GET', '/api/users', '', $asEnrolling + ['x-wge-lang' => 'en']);
check($status === 200 && $lgAccounts->langOf('enrolling') === 'en' && $pingStatus === 403 && (json_decode($ping, true)['account']['lang'] ?? null) === 'en' && $usersStatus === 403 && (json_decode($users, true)['reason'] ?? null) === 'enroll', 'before the required second step is set up: the language may be chosen (ping says it), nothing else is opened');
// Its refusals are the instance's, in the request's language: a static call another branch adds to Standalone would fail when run.
check(preg_match('/self::(?:failed|refused|result)\(/', (string) file_get_contents(__DIR__ . '/Standalone.php')) === 0, 'Standalone calls failed(), refused() and result() on $this');
$lgReq = null;
$lgDb = null;
$lgSa = null;
removeTree($lgSite);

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
