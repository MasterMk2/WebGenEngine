<?php
// Tests for people's AI agents (docs/design/mcp.md): the access keys (AccessKeys.php) and their ways,
// the way in at /api/mcp (Mcp.php, Standalone's gate shared with the editor's requests), the tools,
// Api's GET …/draft, the keys ending with the sessions (Accounts.php), an admin's look at someone's
// keys, and the e-mail that tells a key's owner it was made (Notices.php).
// Usage: php packages/server/test-mcp.php (WGE_TEST_MYSQL: its data in MySQL; test-db-open.php)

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
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Media.php';
require __DIR__ . '/AccessKeys.php';
require __DIR__ . '/Proposals.php';
require __DIR__ . '/Mcp.php';
// An admin taking someone's passkeys off ends their sessions, and their keys (part 7).
require __DIR__ . '/Passkeys.php';
// --db-import --replace (part 9).
require __DIR__ . '/Backups.php';
// A site of its own, its settings and theme from the screen (part 14).
require __DIR__ . '/Forms.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Design.php';
require __DIR__ . '/../source/php/Fonts.php';
require __DIR__ . '/Editions.php';
require __DIR__ . '/SiteFiles.php';
require __DIR__ . '/SiteAdmin.php';
require_once __DIR__ . '/Redirects.php';
require_once __DIR__ . '/FormNotices.php';
require_once __DIR__ . '/FormRules.php';
// The e-mail that tells a key's owner it was made (part 11).
require __DIR__ . '/Mail.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Outbox.php';

use WebGenEngine\Server\AccessKeys;
use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Cron;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Mcp;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\Proposals;
use WebGenEngine\Server\Redirects;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\SiteAdmin;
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
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 64, JSON_THROW_ON_ERROR);
$page = static fn (string $heading): string => "<Section>\n  <Heading level=\"1\">{$heading}</Heading>\n</Section>\n";
// 2026-12-18 12:00 UTC: the clock the tests move.
$clock = 1_798_200_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1', 'other' => 'other-password-1'];
$host = '127.0.0.1:8770';
$origin = 'http://127.0.0.1:8770';
$tmp = sys_get_temp_dir() . '/wge-test-mcp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site', 0775, true);
$audit = $tmp . '/audit.jsonl';

$db = TestDb::open('sqlite::memory:');
$accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
foreach (['admin' => 'admin', 'editor' => 'editor', 'writer' => 'writer', 'other' => 'writer'] as $name => $role) {
    $accounts->addUser($name, $role, $pw[$name]);
}
$keys = new AccessKeys($db, $accounts, $now);
// A site with a blog, languages and a data type, as the kinds of page the draft's answer must agree on.
$declared = ['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]];
$api = new Api($db, $tmp . '/site', $format, $renderer, $now, hosts: [$host], siteUrl: 'https://fest.example/', blog: new Blog('合成の日記', $format, $renderer, 'https://fest.example/blog/'), site: new Site('合成の祭', $schema, ['ja', 'en']), data: Data::fromDeclaration($declared), schedules: new Schedules($db), media: new \WebGenEngine\Server\Media($db, $tmp . '/site', null, $now));
$sa = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, accessKeys: $keys);

// The cookies each person holds, as a browser keeps them (test-standalone.php's way).
$jar = [];
$json = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = [], ?Standalone $via = null) use (&$sa, &$jar, $json, $host, $origin): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? $json + ['origin' => $origin, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($jar[$as])) {
        $h += ['cookie' => 'wge-session=' . $jar[$as]];
    }
    [$status, $replyHeaders, $out] = ($via ?? $sa)->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), array_filter($h, static fn ($v) => $v !== null));
    if ($as !== null && isset($replyHeaders['Set-Cookie']) && is_string($replyHeaders['Set-Cookie']) && preg_match('/^wge-session=([^;]*)/', $replyHeaders['Set-Cookie'], $m) === 1) {
        if ($m[1] === '') {
            unset($jar[$as]);
        } else {
            $jar[$as] = $m[1];
        }
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
$login = static fn (string $name) => $req('POST', '/api/login', ['name' => $name, 'password' => $pw[$name]], $name);
$reauth = static fn (string $name) => $req('POST', '/api/account/reauth', ['password' => $pw[$name]], $name);
// Every answer of the way in, to see that none sets a cookie.
$cookiesSet = [];
// A message to /api/mcp: [status, headers, body as sent, body decoded].
$rpc = static function (array|string $message, ?string $key = null, array $headers = [], string $target = '/api/mcp', ?Standalone $via = null, string $method = 'POST') use (&$sa, $host, &$cookiesSet): array {
    $h = $headers + ['host' => $host, 'content-type' => 'application/json'] + ($key !== null ? ['authorization' => 'Bearer ' . $key] : []);
    [$status, $replyHeaders, $out] = ($via ?? $sa)->handle($method, $target, is_string($message) ? $message : json_encode($message, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), array_filter($h, static fn ($v) => $v !== null));
    if (isset($replyHeaders['Set-Cookie'])) {
        $cookiesSet[] = "{$method} {$target} ({$status})";
    }
    return [$status, $replyHeaders, (string) $out, json_decode((string) $out, true)];
};
$call = static fn (string $key, string $method, array $params = [], array $headers = []): array => $rpc(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $key, $headers);
// A tool: [isError, structuredContent, the whole answer decoded, the answer as sent].
$tool = static function (string $key, string $name, array $arguments = []) use ($rpc): array {
    [, , $out, $said] = $rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]], $key);
    $result = $said['result'] ?? null;
    return [$result['isError'] ?? null, $result['structuredContent'] ?? null, $said, $out];
};
$toolNames = static function (string $key) use ($call): array {
    $names = array_column($call($key, 'tools/list')[3]['result']['tools'] ?? [], 'name');
    sort($names);
    return $names;
};
// A session of $user's that has just confirmed who it is (opened as a passkey's, both steps passed), for
// keys made directly: issue() reads it again in its write lock (part 9).
$confirmed = static function (string $user) use ($accounts, $db, &$clock): string {
    $token = $accounts->openVerified($user)['token'] ?? throw new \RuntimeException('no session for ' . $user);
    $db->prepare('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?')->execute([$clock, hash('sha256', $token)]);
    return $token;
};
// A key made directly (who one is confirmed is the way's to ask: part 2), for the parts after.
$keyOf = static function (string $user, string $scope, int $days = 90, string $label = 'agent', bool $manage = false) use ($keys, $accounts, $confirmed): string {
    $can = Accounts::ROLES[array_column($accounts->users(), 'role', 'name')[$user]];
    $made = $keys->issue($user, $can, $label, $scope, $days, $confirmed($user), $manage);
    return $made['secret'] ?? throw new \RuntimeException('no key: ' . json_encode($made));
};
$lines = static fn (): array => is_file($audit) ? array_map(static fn (string $l): array => json_decode($l, true), file($audit, FILE_IGNORE_NEW_LINES)) : [];
foreach (['admin', 'editor', 'writer', 'other'] as $name) {
    $login($name);
}

// ------------------------------------------------- part 1: what a key may do (AccessKeys)

check(AccessKeys::lets('read', 'GET', 'edit') && !AccessKeys::lets('read', 'POST', 'edit') && !AccessKeys::lets('read', 'GET', 'publish'), 'a read key: a GET of a way for those who edit, nothing else');
check(AccessKeys::lets('edit', 'GET', 'edit') && AccessKeys::lets('edit', 'POST', 'edit') && !AccessKeys::lets('edit', 'POST', 'publish') && !AccessKeys::lets('edit', 'GET', 'publish'), 'an edit key: the ways for those who edit, not publishing');
check(AccessKeys::lets('publish', 'POST', 'publish') && AccessKeys::lets('publish', 'POST', 'edit'), 'a publish key: both');
check(!AccessKeys::lets('publish', 'GET', 'signed-in') && !AccessKeys::lets('publish', 'POST', 'signed-in') && !AccessKeys::lets('publish', 'GET', 'admin') && !AccessKeys::lets('publish', 'POST', 'admin') && !AccessKeys::lets('publish', 'POST', 'open') && !AccessKeys::lets('publish', 'GET', 'other'), 'one\'s account, the admins\' ways, an open POST and anything else: never by a key');
check(AccessKeys::lets('read', 'GET', 'open') && !AccessKeys::lets('nonsense', 'GET', 'edit'), 'an open GET (ping) as a read; a scope that is none of the three, nothing');
check(AccessKeys::scopesFor(['edit']) === ['read', 'edit'] && AccessKeys::scopesFor(['edit', 'publish']) === ['read', 'edit', 'publish'] && AccessKeys::scopesFor(['edit', 'publish', 'admin']) === ['read', 'edit', 'publish'], 'the scopes one may choose: publishing only by those who publish, and no admin\'s');
check(AccessKeys::labelOk('Claude Code') && AccessKeys::labelOk(str_repeat('あ', 40)) && AccessKeys::labelOk(' ノート PC ') && !AccessKeys::labelOk(str_repeat('a', 41)) && !AccessKeys::labelOk('') && !AccessKeys::labelOk('   ') && !AccessKeys::labelOk("a\nb") && !AccessKeys::labelOk("a\tb") && !AccessKeys::labelOk("x\u{202E}y") && !AccessKeys::labelOk("\xff") && !AccessKeys::labelOk(12), 'a name: 1–40 characters of one line, no control nor direction character');
check(Mcp::keyOf(['authorization' => 'Bearer wge_x']) === ['wge_x', false] && Mcp::keyOf(['authorization' => 'bearer  wge_x ']) === ['wge_x', false] && Mcp::keyOf(['authorization' => 'wge_x']) === ['wge_x', false] && Mcp::keyOf(['x-api-key' => 'wge_y']) === ['wge_y', false], 'a key: Authorization with Bearer or alone, or X-API-Key');
check(Standalone::headersFrom(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer wge_r', 'HTTP_HOST' => 'h'], null) === ['host' => 'h', 'authorization' => 'Bearer wge_r'] && Standalone::headersFrom(['HTTP_AUTHORIZATION' => 'Bearer wge_a', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer wge_r'], null)['authorization'] === 'Bearer wge_a' && Standalone::headersFrom(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer wge_r'], ['Authorization' => 'Bearer wge_g'])['authorization'] === 'Bearer wge_g', 'Authorization a rewrite put under REDIRECT_ (CGI, FastCGI) is read, only where it came no other way');
check(Mcp::keyOf(['authorization' => 'Bearer wge_x', 'x-api-key' => 'wge_x']) === ['wge_x', false] && Mcp::keyOf(['authorization' => 'Bearer wge_x', 'x-api-key' => 'wge_y']) === [null, true] && Mcp::keyOf(['authorization' => 'Basic dXNlcjpwYXNz', 'x-api-key' => 'wge_y']) === ['wge_y', false] && Mcp::keyOf([]) === [null, false], 'both the same: taken; different: refused; another scheme (a front\'s Basic) is no key');

// ------------------------------------------------- part 2: one's own keys (GET, POST /api/account/access-keys)

[$status, , $body] = $req('GET', '/api/account/access-keys', null, 'writer');
check($status === 200 && $body['keys'] === [] && $body['mayManage'] === false && $body['scopes'] === ['read', 'edit'] && $body['endpoint'] === 'http://127.0.0.1:8770/api/mcp' && $body['max'] === 20, 'a writer\'s list: none yet, the scopes a writer may choose, where an agent connects: ' . json_encode($body));
[$status, , $body] = $req('GET', '/api/account/access-keys', null, 'editor');
check($status === 200 && $body['scopes'] === ['read', 'edit', 'publish'], 'an editor may choose publishing too');
[$status] = $req('GET', '/api/account/access-keys');
check($status === 401, 'signed out: 401');
$issue = ['label' => 'Claude Code', 'scope' => 'edit', 'days' => 90];
[$status, , $body] = $req('POST', '/api/account/access-keys', $issue, 'writer');
check($status === 403 && $body['reason'] === 'reauth' && str_ends_with($body['message'] ?? '', '。'), 'made only having confirmed who one is again within ten minutes: 403 reauth');
foreach ([
    'an empty name' => [['label' => ''] + $issue, 400, 'invalid-label'],
    'a name of 41 characters' => [['label' => str_repeat('a', 41)] + $issue, 400, 'invalid-label'],
    'a name of two lines' => [['label' => "a\nb"] + $issue, 400, 'invalid-label'],
    'a scope that is none' => [['scope' => 'admin'] + $issue, 400, 'bad-request'],
    'a writer\'s publishing' => [['scope' => 'publish'] + $issue, 400, 'bad-request'],
    'days not offered' => [['days' => 7] + $issue, 400, 'bad-request'],
    'days as text' => [['days' => '90'] + $issue, 400, 'bad-request'],
    'reading the admins\' screens, by a writer' => [['manage' => true] + $issue, 400, 'bad-request'],
    'reading them, not said yes or no' => [['manage' => 1] + $issue, 400, 'bad-request'],
] as $what => [$sent, $expected, $reason]) {
    [$status, , $body] = $req('POST', '/api/account/access-keys', $sent, 'writer');
    check($status === $expected && ($body['reason'] ?? null) === $reason && is_string($body['message'] ?? null), "{$what}: {$expected} {$reason}, before the password is asked again ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
$reauth('writer');
$before = count($lines());
[$status, , $made] = $req('POST', '/api/account/access-keys', $issue, 'writer');
$writerKey = (string) ($made['secret'] ?? '');
check($status === 200 && preg_match(AccessKeys::KEY, $writerKey) === 1 && $made['key']['label'] === 'Claude Code' && $made['key']['scope'] === 'edit' && $made['key']['hint'] === substr($writerKey, 4, 4) && $made['key']['expiresAt'] === $clock + 90 * 86_400_000 && $made['key']['lastUsedAt'] === null && preg_match('/^[0-9a-f]{16}$/D', $made['key']['id']) === 1, 'made: the key once (wge_ and 43 characters), its name, scope, hint and end: ' . json_encode($made));
$row = $db->query("SELECT * FROM access_keys WHERE user = 'writer'")->fetch(PDO::FETCH_ASSOC);
check(is_array($row) && $row['key_hash'] === hash('sha256', $writerKey) && !in_array($writerKey, array_map('strval', $row), true) && !str_contains(json_encode($db->query('SELECT * FROM access_keys')->fetchAll(PDO::FETCH_ASSOC)), substr($writerKey, 4)), 'only its SHA-256 is kept, never the key');
$line = $lines()[$before] ?? [];
check(count($lines()) === $before + 1 && $line['actor'] === 'writer' && $line['path'] === '/api/account/access-keys' && $line['status'] === 200, 'making one is in the record of changes, under its owner');
// (The review's low 3: which key, of what scope, for how long.)
check(($line['key'] ?? null) === $made['key']['id'] && ($line['scope'] ?? null) === 'edit' && ($line['days'] ?? null) === 90, 'its line says which key, its scope and its days: ' . json_encode($line));
[$status, , $body] = $req('GET', '/api/account/access-keys', null, 'writer');
$listed = json_encode($body);
check($status === 200 && count($body['keys']) === 1 && $body['keys'][0] === $made['key'] && !str_contains($listed, substr($writerKey, 4)) && !str_contains($listed, $row['key_hash']) && !str_contains($listed, 'secret'), 'the list shows it as made, never the key nor its hash');
// Twenty at most, the count under the write lock.
$reauth('editor');
for ($i = 0; $i < 20; $i++) {
    [$status] = $req('POST', '/api/account/access-keys', ['label' => "key {$i}", 'scope' => 'read', 'days' => 30], 'editor');
}
[$status, , $body] = $req('POST', '/api/account/access-keys', ['label' => 'one more', 'scope' => 'read', 'days' => 30], 'editor');
check($status === 409 && $body['reason'] === 'too-many-keys' && str_contains($body['message'], '20'), 'the 21st: 409 too-many-keys');
[, , $body] = $req('GET', '/api/account/access-keys', null, 'editor');
$editorIds = array_column($body['keys'], 'id');
check(count($editorIds) === 20, 'twenty listed');
[$status, , $body] = $req('POST', "/api/account/access-keys/{$editorIds[0]}/delete", [], 'writer');
check($status === 404 && $body['reason'] === 'no-key', 'another\'s key: 404, as one not there');
[$status, , $body] = $req('POST', "/api/account/access-keys/{$editorIds[0]}/delete", [], 'editor');
[$status2, , $body2] = $req('POST', "/api/account/access-keys/{$editorIds[0]}/delete", [], 'editor');
check($status === 200 && $body === ['wge' => 1, 'ok' => true] && $status2 === 404 && $body2['reason'] === 'no-key', 'one\'s own: deleted, then not there');
[$status] = $req('POST', '/api/account/access-keys', ['label' => 'room again', 'scope' => 'read', 'days' => 30], 'editor');
check($status === 200, 'one deleted, one more may be made');
foreach ($editorIds as $id) {
    $keys->delete('editor', $id);
}
$keys->removeAll('editor');
// Past its end, a key goes from the list and its row too.
$soon = $keyOf('other', 'read', 30, 'soon gone');
$clock += 30 * 86_400_000;
$login('other');
[, , $body] = $req('GET', '/api/account/access-keys', null, 'other');
// (Its row is taken away by the next key made, in its write lock: the list only reads. Part 9.)
check($body['keys'] === [], 'past its end: not listed');
$clock -= 30 * 86_400_000;
foreach (['admin', 'editor', 'writer', 'other'] as $name) {
    $login($name);
}
// Where the second step is required and not set up, none is made; the list may be read, one deleted.
$enrolling = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, secondFactorRequired: true, accessKeys: $keys);
$reauth('other');
[$status, , $body] = $req('POST', '/api/account/access-keys', $issue, 'other', [], $enrolling);
[$listStatus] = $req('GET', '/api/account/access-keys', null, 'other', [], $enrolling);
check($status === 403 && $body['reason'] === 'enroll' && $listStatus === 200, 'while the second step waits to be set up: none made (403 enroll); the list is read');
// Without access keys (another entry): their ways answer 404.
$none = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], null, $now);
[$status, , $body] = $req('GET', '/api/account/access-keys', null, 'writer', [], $none);
[$status2, , , $mcpNone] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $writerKey, [], '/api/mcp', $none);
check($status === 404 && $status2 === 404 && ($mcpNone['error']['data']['reason'] ?? null) === 'not-found', 'without access keys: their ways and the way in, 404');

// ------------------------------------------------- part 3: the way in (mcp.md §4.1)

[$status, $headers, $out, $said] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']]);
check($status === 401 && ($headers['WWW-Authenticate'] ?? null) === 'Bearer realm="WebGenEngine"' && $said['error']['data']['reason'] === 'no-key' && !isset($said['id']) && !isset($said['wge']) && str_ends_with($said['error']['message'], '。'), 'no key: 401 no-key, its challenge, a JSON-RPC error without an id, never the save API\'s form: ' . $out);
check(($headers['Cache-Control'] ?? null) === 'no-store, private' && ($headers['X-Frame-Options'] ?? null) === 'DENY' && str_starts_with($headers['Content-Type'] ?? '', 'application/json'), 'its answers carry the server\'s headers (never kept, never framed)');
// Its words: the request's header's language, or its browser's, never a cookie's (none is read there).
[, , , $byCookie] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, ['cookie' => 'wge_lang=en']);
[, , , $byHeader] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, ['x-wge-lang' => 'en']);
check($byCookie['error']['message'] === $said['error']['message'] && $byHeader['error']['message'] !== $said['error']['message'] && str_ends_with($byHeader['error']['message'], '.'), 'the language\'s cookie does not change its words; the editor\'s header does');
$init = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']];
$badAnswers = [];
foreach ([
    'a key never made' => 'wge_' . str_repeat('A', 43),
    'not a key\'s form' => 'not-a-key',
    'too short' => 'wge_abc',
] as $what => $wrong) {
    [$status, $headers, $out] = $rpc($init, $wrong);
    $badAnswers[$what] = [$status, $headers['WWW-Authenticate'] ?? null, $out];
}
$expiring = $keyOf('other', 'edit', 30, 'expiring');
$clock += 30 * 86_400_000;
[$status, $headers, $out] = $rpc($init, $expiring);
$badAnswers['past its end'] = [$status, $headers['WWW-Authenticate'] ?? null, $out];
$clock -= 30 * 86_400_000;
$deleted = $keyOf('other', 'edit', 30, 'deleted');
$keys->delete('other', array_column($keys->list('other'), 'id', 'label')['deleted']);
[$status, $headers, $out] = $rpc($init, $deleted);
$badAnswers['deleted'] = [$status, $headers['WWW-Authenticate'] ?? null, $out];
// Its owner disabled (the row read now): written past setDisabled, which would take the key away.
$disabledKey = $keyOf('other', 'edit', 30, 'owner disabled');
$db->exec("UPDATE users SET disabled = 1 WHERE name = 'other'");
[$status, $headers, $out] = $rpc($init, $disabledKey);
$badAnswers['its owner disabled'] = [$status, $headers['WWW-Authenticate'] ?? null, $out];
$db->exec("UPDATE users SET disabled = 0 WHERE name = 'other'");
[$status] = $rpc($init, $disabledKey);
$first = reset($badAnswers);
check($first[0] === 401 && $first[1] === 'Bearer realm="WebGenEngine"' && json_decode($first[2], true)['error']['data']['reason'] === 'bad-key' && count(array_unique(array_map('json_encode', $badAnswers))) === 1, 'a wrong key, one not a key\'s form, past its end, deleted, its owner disabled: the very same 401 bad-key: ' . json_encode($badAnswers));
check($status === 200, 'its owner enabled again (the row read at each request): the key answers');
[$status, , , $said] = $rpc($init, null, ['x-api-key' => $writerKey]);
[$status2] = $rpc($init, null, ['authorization' => $writerKey]);
[$status3] = $rpc($init, null, ['authorization' => 'Bearer ' . $writerKey, 'x-api-key' => $writerKey]);
[$status4] = $rpc($init, null, ['authorization' => 'Basic dXNlcjpwYXNzd29yZA==', 'x-api-key' => $writerKey]);
[$status5, , , $said5] = $rpc($init, null, ['authorization' => 'Bearer ' . $writerKey, 'x-api-key' => $disabledKey]);
check($status === 200 && $status2 === 200 && $status3 === 200 && $status4 === 200, 'X-API-Key, Authorization without Bearer, both the same, a front\'s Basic beside X-API-Key: taken');
check($status5 === 400 && $said5['error']['data']['reason'] === 'key-mismatch', 'two different keys: 400, neither taken');
[$status, , , $said] = $rpc($init, $writerKey, ['origin' => 'https://evil.example']);
[$status2] = $rpc($init, $writerKey, ['origin' => 'null']);
[$status3] = $rpc($init, $writerKey, ['origin' => $origin]);
check($status === 403 && $said['error']['data']['reason'] === 'origin' && !isset($said['id']) && $status2 === 403 && $status3 === 200, 'an Origin not the editor\'s: 403 (the protocol\'s MUST); the editor\'s own: taken');
[$status] = $rpc($init, $writerKey, ['host' => 'evil.example']);
check($status === 403, 'a Host not the editor\'s: 403, as every way (DNS rebinding)');
// A browser's session is never an agent: a cookie alone is no key, and nothing sets one.
[$status, , , $said] = $rpc($init, null, ['cookie' => 'wge-session=' . $jar['admin']]);
check($status === 401 && $said['error']['data']['reason'] === 'no-key', 'a signed-in session\'s cookie alone: 401 no-key (the cookie is not read)');
[$status, $headers] = $rpc($init, $writerKey, ['cookie' => 'wge-session=' . str_repeat('B', 43)]);
check($status === 200 && !isset($headers['Set-Cookie']), 'a cookie of no session beside a key: answered, and the browser is not told to forget it (no cookie is read nor set)');
foreach (['GET', 'DELETE'] as $method) {
    [$status, $headers, $out] = $rpc('', $writerKey, ['cookie' => 'wge-session=' . str_repeat('C', 43)], '/api/mcp', null, $method);
    check($status === 405 && ($headers['Allow'] ?? null) === 'POST' && $out === '' && !isset($headers['Set-Cookie']) && ($headers['Cache-Control'] ?? null) === 'no-store, private', "{$method} /api/mcp: 405, Allow: POST, no stream, no cookie");
}
[$status, , , $said] = $rpc($init, $writerKey, ['content-type' => 'text/plain']);
[$status2] = $rpc($init, $writerKey, ['content-type' => null]);
[$status3] = $rpc($init, $writerKey, ['content-type' => 'application/jsonx']);
[$status4] = $rpc($init, $writerKey, ['content-type' => 'Application/JSON; charset=utf-8']);
check($status === 415 && $said['error']['data']['reason'] === 'content-type' && $status2 === 415 && $status3 === 415 && $status4 === 200, 'not JSON: 415; JSON in any case, with its charset: taken');
[$status, , $out, $said] = $rpc('[' . json_encode($init) . ']', $writerKey);
[$status2, , , $said2] = $rpc('[]', $writerKey);
check($status === 400 && $said['error']['code'] === -32600 && $status2 === 400 && $said2['error']['code'] === -32600, 'a batch (an array): -32600, as the protocol no longer takes them');
[$status, , , $said] = $rpc('{"jsonrpc": "2.0", "id": 1, "method": ', $writerKey);
[$status2, , , $said2] = $rpc('"just a string"', $writerKey);
[$status3, , , $said3] = $rpc('{"jsonrpc": "1.0", "id": 1, "method": "ping"}', $writerKey);
[$status4, , , $said4] = $rpc('{"jsonrpc": "2.0", "id": 1.5, "method": "ping"}', $writerKey);
check($status === 400 && $said['error']['code'] === -32700 && $status2 === 400 && $said2['error']['code'] === -32600 && $status3 === 400 && $said3['error']['code'] === -32600 && $status4 === 400 && $said4['error']['code'] === -32600, 'not JSON: -32700; not a JSON-RPC 2.0 message, or an id neither a string nor an integer: -32600');
[$status, , , $said] = $call($writerKey, 'resources/list');
check($status === 200 && $said['error']['code'] === -32601 && $said['id'] === 7, 'a method not here: -32601, with the request\'s id');
[$status, $headers, $out] = $rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $writerKey);
[$status2, , $out2] = $rpc(['jsonrpc' => '2.0', 'id' => 4, 'result' => new stdClass()], $writerKey);
check($status === 202 && $out === '' && !isset($headers['Content-Type']) && $status2 === 202 && $out2 === '', 'a notification and a response: 202, nothing in the body');
[$status, , , $said] = $call($writerKey, 'ping', [], ['mcp-protocol-version' => '2024-11-05']);
[$status2] = $call($writerKey, 'ping', [], ['mcp-protocol-version' => 'nonsense']);
[$status3] = $call($writerKey, 'ping', [], ['mcp-protocol-version' => '2025-06-18']);
[$status4] = $call($writerKey, 'ping', [], ['mcp-protocol-version' => '2025-03-26']);
check($status === 400 && $said['error']['data']['reason'] === 'protocol-version' && $status2 === 400 && $status3 === 200 && $status4 === 200, 'MCP-Protocol-Version: one not offered, 400; 2025-06-18 and 2025-03-26 taken');
[$status, , $out, $said] = $call($writerKey, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]);
check($status === 200 && $said['result']['protocolVersion'] === '2025-06-18' && $said['result']['serverInfo']['name'] === 'WebGenEngine' && is_string($said['result']['serverInfo']['version']) && str_contains($said['result']['instructions'], 'source_guide') && str_contains($out, '"capabilities":{"tools":{"listChanged":false}}'), 'initialize: the version asked for when it is one offered, the server, the tools without changes told: ' . $out);
[, , , $said] = $call($writerKey, 'initialize', ['protocolVersion' => '2099-01-01']);
[, , , $said2] = $call($writerKey, 'initialize');
check($said['result']['protocolVersion'] === '2025-11-25' && $said2['result']['protocolVersion'] === '2025-11-25', 'a version not offered, or none: the newest offered');
[$status, , $out] = $call($writerKey, 'ping');
check($status === 200 && $out === '{"jsonrpc":"2.0","id":7,"result":{}}', 'ping: an empty object: ' . $out);
[, , , $said] = $call($writerKey, 'ping', ['x' => 1]);
[, , , $said2] = $rpc('{"jsonrpc": "2.0", "id": 3, "method": "ping", "params": [1]}', $writerKey);
check(isset($said['result']) && $said2['error']['code'] === -32602, 'params: an object (a list is refused)');
// In a folder (/cms): the way in is under it.
$cms = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, base: '/cms', accessKeys: $keys);
[$status, , , $said] = $rpc($init, $writerKey, [], '/cms/api/mcp', $cms);
[$status2] = $rpc($init, $writerKey, [], '/api/mcp', $cms);
[$listStatus, , $listed] = $req('GET', '/cms/api/account/access-keys', null, 'writer', [], $cms);
check($status === 200 && $said['result']['serverInfo']['name'] === 'WebGenEngine' && $status2 === 404 && $listStatus === 200 && $listed['endpoint'] === 'http://127.0.0.1:8770/cms/api/mcp', 'in a folder: /cms/api/mcp answers, the list says so, the root\'s is not the editor\'s');
// Where the second step is required and its owner has not set it up: 403 enroll.
[$status, , , $said] = $rpc($init, $writerKey, [], '/api/mcp', $enrolling);
check($status === 403 && $said['error']['data']['reason'] === 'enroll', 'its owner must set the second step up first: 403 enroll');

// ------------------------------------------------- part 4: the tools a key may use (mcp.md §4.3, §5)

$readTools = ['check_year', 'get_page', 'get_version', 'list_deleted_pages', 'list_media', 'list_pages', 'list_reviews', 'list_schedules', 'list_terms', 'list_versions', 'site_info', 'source_guide'];
$editTools = [...$readTools, 'create_page', 'request_review', 'save_draft', 'set_page_meta', 'set_post_terms', 'withdraw_review'];
sort($editTools);
$publishTools = [...$editTools, 'create_term', 'delete_page', 'list_unpublished', 'part_impact', 'publish_page', 'restore_page', 'return_review', 'schedule_page', 'undo_publish', 'unpublish_page', 'unschedule_page', 'update_term'];
sort($publishTools);
$writerRead = $keyOf('writer', 'read');
$editorRead = $keyOf('editor', 'read');
$editorEdit = $keyOf('editor', 'edit');
$editorPublish = $keyOf('editor', 'publish');
$adminPublish = $keyOf('admin', 'publish');
check($toolNames($writerRead) === $readTools && $toolNames($editorRead) === $readTools, 'a read key: the tools that read, whoever owns it');
check($toolNames($writerKey) === $editTools && $toolNames($editorEdit) === $editTools, 'an edit key: drafts too, no publishing');
check($toolNames($editorPublish) === $publishTools && $toolNames($adminPublish) === $publishTools, 'a publish key: publishing too; an admin\'s, nothing more (no admin\'s tool)');
[, , $out] = $call($writerRead, 'tools/list');
$listed = json_decode($out, true)['result']['tools'];
$byName = array_column($listed, null, 'name');
$annotationsOk = true;
foreach ($listed as $t) {
    $annotationsOk = $annotationsOk && is_string($t['description']) && $t['description'] !== '' && ($t['inputSchema']['type'] ?? null) === 'object' && ($t['annotations']['openWorldHint'] ?? null) === false && ($t['annotations']['readOnlyHint'] ?? null) === true;
}
check($annotationsOk && str_contains($out, '"inputSchema":{"type":"object","properties":{},"additionalProperties":false}') && $byName['get_page']['inputSchema']['required'] === ['id'], 'each tool: its description, its arguments\' schema (an empty object stays one), read only, not the open world');
[, , $out] = $call($editorPublish, 'tools/list');
$byName = array_column(json_decode($out, true)['result']['tools'], null, 'name');
check($byName['delete_page']['annotations']['destructiveHint'] === true && $byName['unpublish_page']['annotations']['destructiveHint'] === true && $byName['save_draft']['annotations']['destructiveHint'] === false && $byName['publish_page']['annotations']['readOnlyHint'] === false, 'deleting and unpublishing are said destructive');
[$status, , , $said] =$rpc(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'save_draft', 'arguments' => ['id' => 'x', 'source' => '', 'baseRevision' => 0]]], $writerRead);
[, , , $said2] = $rpc(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'publish_page', 'arguments' => ['id' => 'x', 'revision' => 0]]], $editorEdit);
[, , , $said3] = $rpc(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'set_users', 'arguments' => new stdClass()]], $adminPublish);
check($status === 200 && $said['error']['code'] === -32602 && $said2['error']['code'] === -32602 && $said3['error']['code'] === -32602 && $said['id'] === 5, 'a read key\'s save_draft, an edit key\'s publish_page, a tool not there: -32602');
// A role lowered takes the tools away at once (read at each request); raised again, they are back.
$accounts->setRole('editor', 'writer');
[, , , $said] = $rpc(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'publish_page', 'arguments' => ['id' => 'x', 'revision' => 0]]], $editorPublish);
check($toolNames($editorPublish) === $editTools && $said['error']['code'] === -32602, 'a publish key of one made a writer: the tools of an edit key, publishing refused');
$accounts->setRole('editor', 'editor');
check($toolNames($editorPublish) === $publishTools, 'made an editor again: publishing is back');

// ------------------------------------------------- part 5: the tools at work

[$err, $out] = $tool($writerKey, 'site_info');
check($err === false && $out['ok'] === true && $out['site'] === true && $out['siteName'] === '合成の祭' && $out['blog'] === true && $out['account']['name'] === 'writer' && $out['key']['scope'] === 'edit' && $out['key']['label'] === 'Claude Code' && !isset($out['wge']), 'site_info: the site and this key: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out, , $raw] = $tool($writerRead, 'source_guide');
$section = array_column($out['components'] ?? [], null, 'name')['Section'] ?? [];
$row = array_column($out['components'] ?? [], null, 'name')['Row'] ?? [];
check($err === false && count($out['components']) === count($schema['components']) && $section['kind'] === 'container' && array_column($section['attributes'], 'name') === ['padding', 'background', 'width'] && $row['parents'] === ['Table'] && $row['children'] === ['HeaderCell', 'Cell'] && in_array('primary', $out['themeColors'], true) && count($out['rules']) >= 10 && $out['limits']['bytes'] === 2000000, 'source_guide: every component with its attributes and places, the rules, the theme\'s colours');
check(strlen($raw) < 2 * 40_000 && strlen(json_encode($out)) < 40_000, 'source_guide is small (' . strlen(json_encode($out)) . ' bytes)');
// get_page makes nothing.
$pagesBefore = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
[$err, $out] = $tool($writerRead, 'get_page', ['id' => 'not-there']);
check($err === true && $out['reason'] === 'not-loaded' && (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pagesBefore, 'get_page of a page not there: not-loaded, and no page is made');
// create_page.
[$err, $out] = $tool($writerKey, 'create_page', ['id' => 'about', 'source' => $page('合成について'), 'meta' => ['title' => '合成について', 'path' => 'about.html']]);
check($err === false && $out['draft']['revision'] === 0 && $out['draft']['source'] === $page('合成について') && $out['meta']['title'] === '合成について' && $out['meta']['path'] === 'about.html', 'create_page: a new page, revision 0, its title and path: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out] = $tool($writerKey, 'create_page', ['id' => 'about', 'source' => $page('上書き')]);
[, $kept] = $tool($writerKey, 'get_page', ['id' => 'about']);
check($err === true && $out['reason'] === 'exists' && $kept['draft']['source'] === $page('合成について'), 'create_page of an id that is there: exists, the page as it was');
// Made by another between the look and the load (load opens it as it is): refused, never taken for its own.
// The two requests answered as such a race would answer them (one process makes none).
$raced = new Mcp($keys, [$origin], new \WebGenEngine\Server\Words('ja'), static fn (array $a): bool => false, static fn (array $account, array $key, string $method, string $path, ?array $input): array => $method === 'GET'
    ? [404, '{"wge":1,"ok":false,"reason":"not-loaded"}']
    : [200, '{"wge":1,"ok":true,"draft":{"source":"another\'s","revision":4,"savedAt":1},"published":null,"meta":null}'], $packages, null, '1');
[, , $out] = $raced->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_page', 'arguments' => ['id' => 'raced', 'source' => $page('mine')]]]), ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $writerKey]);
$out = json_decode($out, true)['result'] ?? [];
check(($out['isError'] ?? null) === true && ($out['structuredContent']['reason'] ?? null) === 'exists', 'create_page where another made the page between its look and its load: exists');
[$err, $out] = $tool($writerKey, 'create_page', ['id' => 'broken', 'source' => "<Section>\n  <Text>A & B</Text>\n</Section>\n"]);
check($err === true && $out['reason'] === 'invalid' && $out['line'] === 2 && $out['column'] === 11 && str_contains($out['message'] ?? '', '&amp;') && (int) $db->query("SELECT COUNT(*) FROM pages WHERE id = 'broken'")->fetchColumn() === 0, 'create_page of a source with an error: 422, its line and column and the parser\'s words: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out] = $tool($writerKey, 'create_page', ['id' => 'data-event-chorus', 'source' => json_encode(['v' => 1, 'fields' => ['name' => '合成のコーラス']], JSON_UNESCAPED_UNICODE) . "\n"]);
[$err2, $out2] = $tool($writerKey, 'create_page', ['id' => 'data-event-solo', 'source' => '{"v": 1, "fields": {}}', 'meta' => ['title' => 'x']]);
check($err === false && $out['meta'] === null && $err2 === true && $out2['reason'] === 'invalid-arguments', 'create_page of a thing of a data type: made (no meta); with meta, refused');
// save_draft: the revision seen, a conflict with the other draft, a source with an error.
$before = count($lines());
[$err, $out] = $tool($writerKey, 'save_draft', ['id' => 'about', 'source' => $page('合成について 2'), 'baseRevision' => 0]);
check($err === false && $out['revision'] === 1 && $out['draft']['source'] === $page('合成について 2'), 'save_draft: saved, the new revision: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
$writerKeyId = $keys->list('writer')[0]['id'];
$found = array_values(array_filter($keys->list('writer'), static fn (array $k): bool => $k['label'] === 'Claude Code'))[0];
$line = $lines()[$before] ?? [];
check(count($lines()) === $before + 1 && $line['actor'] === 'writer' && $line['path'] === '/api/pages/about/draft' && $line['status'] === 200 && $line['via'] === 'mcp:' . $found['id'], 'the change is in the record of changes, under the key\'s owner, saying which key: ' . json_encode($line));
[$err, $out] = $tool($writerKey, 'save_draft', ['id' => 'about', 'source' => $page('遅れた保存'), 'baseRevision' => 0]);
check($err === true && $out['reason'] === 'conflict' && $out['draft']['revision'] === 1 && $out['draft']['source'] === $page('合成について 2'), 'save_draft from a revision passed: 409 conflict with the other draft, as the tool\'s error');
[$err, $out] = $tool($writerKey, 'save_draft', ['id' => 'about', 'source' => "<Section>\n  <section>x</section>\n</Section>\n", 'baseRevision' => 1]);
check($err === true && $out['reason'] === 'invalid' && $out['code'] === 'E_UNKNOWN_COMPONENT' && $out['line'] === 2 && $out['column'] === 3 && is_string($out['message'] ?? null), 'save_draft of a source with an error: 422 with its code, line and column');
$before = count($lines());
$tool($writerKey, 'get_page', ['id' => 'about']);
$tool($writerKey, 'list_pages');
check(count($lines()) === $before, 'reading is not in the record of changes');
// A published page's title is publishing (§4.7): a key without publish is refused, as a writer is.
[$err, $out] = $tool($editorPublish, 'publish_page', ['id' => 'about', 'revision' => 1]);
check($err === false && $out['published']['revision'] === 1 && is_file($tmp . '/site/about.html'), 'publish_page: the revision seen goes out');
[$err, $out] = $tool($editorEdit, 'set_page_meta', ['id' => 'about', 'title' => '新しい題']);
check($err === true && $out['reason'] === 'forbidden' && $out['need'] === 'publish' && $out['scope'] === 'edit' && is_string($out['message']), 'set_page_meta of a published page with an editor\'s edit key: 403 needing publish, the key\'s scope said: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out] = $tool($writerKey, 'set_page_meta', ['id' => 'about', 'title' => '新しい題']);
check($err === true && $out['reason'] === 'forbidden' && $out['need'] === 'publish' && !isset($out['scope']), 'and with a writer\'s: 403 needing publish (the role\'s)');
[$err, $out] = $tool($editorPublish, 'set_page_meta', ['id' => 'about', 'title' => '新しい題']);
check($err === false && $out['meta']['title'] === '新しい題', 'with a publish key: changed');
$tool($writerKey, 'create_page', ['id' => 'draft-only', 'source' => $page('下書き'), 'meta' => ['title' => '下書き', 'path' => 'draft-only.html']]);
[$err, $out] = $tool($writerKey, 'set_page_meta', ['id' => 'draft-only', 'title' => '下書きの題', 'extra' => 1]);
[$err2, $out2] = $tool($writerKey, 'set_page_meta', ['id' => 'draft-only', 'title' => '下書きの題']);
check($err === true && $out['reason'] === 'invalid-arguments' && $err2 === false && $out2['meta']['title'] === '下書きの題', 'a draft\'s title by an edit key; an argument not taken is refused');
[$err, $out] = $tool($editorPublish, 'publish_page', ['id' => 'draft-only', 'revision' => 5]);
check($err === true && $out['reason'] === 'stale' && $out['draft']['revision'] === 0, 'publish_page of a revision not the draft\'s: stale, the draft now');
[$err, $out] = $tool($editorPublish, 'publish_page', ['id' => 'draft-only']);
check($err === true && $out['reason'] === 'invalid-arguments' && str_contains($out['message'], 'revision'), 'publish_page needs the revision');
// Unpublish, delete, restore.
[$err, $out] = $tool($editorPublish, 'delete_page', ['id' => 'about']);
check($err === true && $out['reason'] === 'published', 'delete_page of a published page: refused');
[$err, $out] = $tool($editorPublish, 'unpublish_page', ['id' => 'about']);
check($err === false && $out['published'] === null && !is_file($tmp . '/site/about.html'), 'unpublish_page: off the site, the draft kept: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out] = $tool($editorPublish, 'unpublish_page', ['id' => 'about']);
check($err === true && $out['reason'] === 'not-live', 'unpublish_page of a page not on the site: not-live');
[$err, $out] = $tool($editorPublish, 'delete_page', ['id' => 'about']);
[$err2, $out2] = $tool($writerRead, 'get_page', ['id' => 'about']);
[$err3, $out3] = $tool($writerKey, 'create_page', ['id' => 'about', 'source' => $page('別のページ')]);
check($err === false && $err2 === true && $out2['reason'] === 'deleted' && $err3 === true && $out3['reason'] === 'deleted' && str_contains($out3['message'], 'restore_page'), 'deleted: get_page says so, create_page refuses it');
[$err, $out] = $tool($editorPublish, 'list_deleted_pages');
check($err === false && in_array('about', array_column($out['sitePages'], 'id'), true), 'list_deleted_pages lists it');
[$err, $out] = $tool($editorPublish, 'restore_page', ['id' => 'about']);
check($err === false && $out['draft']['source'] === $page('合成について 2'), 'restore_page brings it back as it was');
// Requests to publish.
[$err, $out] = $tool($writerKey, 'request_review', ['id' => 'draft-only', 'revision' => 0, 'note' => '見てください']);
$requestId = $out['review']['id'] ?? ($out['request']['id'] ?? null);
check($err === false && is_int($requestId), 'request_review: asked: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
[$err, $out] = $tool($writerRead, 'list_reviews');
check($err === false && in_array('draft-only', array_column($out['reviews'], 'page'), true), 'list_reviews has it');
[$err, $out] = $tool($writerKey, 'withdraw_review', ['id' => 'draft-only', 'request' => $requestId]);
check($err === false, 'withdraw_review: taken back: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
// A post's categories and tags.
$category = $api->taxonomy()->create('category', '合成');
$tool($writerKey, 'create_page', ['id' => 'p-1', 'source' => $page('記事'), 'meta' => ['title' => '記事', 'date' => '2026-12-18']]);
[$err, $out] = $tool($writerKey, 'set_post_terms', ['id' => 'p-1', 'categories' => [(int) ($category['term']['id'] ?? 0)], 'tags' => []]);
[$err2, $out2] = $tool($writerRead, 'list_terms');
check($err === false && $err2 === false && str_contains(json_encode($out2, JSON_UNESCAPED_UNICODE), '合成'), 'set_post_terms and list_terms: ' . json_encode([$out, $category], JSON_UNESCAPED_UNICODE));
// Categories and tags made and changed (a key that may publish: it changes published posts); deleting one is no tool's.
[$err, $top] = $tool($editorPublish, 'create_term', ['kind' => 'category', 'name' => '合成の親']);
[$err2, $under] = $tool($editorPublish, 'create_term', ['kind' => 'category', 'name' => '合成の子', 'parent' => $top['term']['id'], 'description' => '説明']);
[$err3, $taken] = $tool($editorPublish, 'create_term', ['kind' => 'category', 'name' => '合成の親']);
check($err === false && $err2 === false && $under['term']['parent'] === $top['term']['id'] && $err3 === true && $taken['reason'] === 'name-taken', 'create_term: one under another; a name taken is refused: ' . json_encode([$top, $under, $taken], JSON_UNESCAPED_UNICODE));
[$err, $renamed] = $tool($editorPublish, 'update_term', ['term' => $under['term']['id'], 'name' => '合成の新しい名前']);
[$err2, $moved] = $tool($editorPublish, 'update_term', ['term' => $under['term']['id'], 'name' => '合成の新しい名前', 'parent' => 0]);
check($err === false && $renamed['term']['parent'] === $top['term']['id'] && $renamed['term']['description'] === '説明' && $renamed['term']['slug'] === $under['term']['slug'] && $err2 === false && $moved['term']['parent'] === null, 'update_term: what is not given stays, the address too; parent 0: under none: ' . json_encode([$renamed, $moved], JSON_UNESCAPED_UNICODE));
[$status, , , $said] = $call($writerKey, 'tools/call', ['name' => 'create_term', 'arguments' => ['kind' => 'tag', 'name' => '合成のタグ']]);
check(($said['error']['code'] ?? null) === -32602, 'a key that may not publish makes none');
// A request returned with its reason; the last publishing taken back to the version before it.
[$err, $out] = $tool($writerKey, 'request_review', ['id' => 'draft-only', 'revision' => 0]);
[$err2, $out2] = $tool($editorPublish, 'return_review', ['id' => 'draft-only', 'request' => $out['review']['id'], 'reason' => '日付を直してください']);
[$err3, $out3] = $tool($editorPublish, 'return_review', ['id' => 'draft-only', 'request' => $out['review']['id'], 'reason' => 'もう一度']);
check($err2 === false && $out2['review']['state'] === 'rejected' && $out2['review']['reason'] === '日付を直してください' && $err3 === true, 'return_review: returned with the reason, once: ' . json_encode([$out2, $out3], JSON_UNESCAPED_UNICODE));
$tool($writerKey, 'create_page', ['id' => 'undone', 'source' => $page('一つ目'), 'meta' => ['title' => '取り消し', 'path' => 'undone/index.html']]);
[, $one] = $tool($editorPublish, 'publish_page', ['id' => 'undone', 'revision' => 0]);
[, $draft] = $tool($writerKey, 'save_draft', ['id' => 'undone', 'source' => $page('二つ目'), 'baseRevision' => 0]);
[, $two] = $tool($editorPublish, 'publish_page', ['id' => 'undone', 'revision' => $draft['draft']['revision'] ?? 1]);
[$err, $out] = $tool($editorPublish, 'undo_publish', ['id' => 'undone', 'version' => $one['version']['id']]);
[$err2, $out2] = $tool($editorPublish, 'undo_publish', ['id' => 'undone', 'version' => $two['version']['id']]);
check($err === true && $out['reason'] === 'not-live' && $err2 === false && $out2['published']['id'] === $one['version']['id'], 'undo_publish: only the version on the site, back to the one before: ' . json_encode([$out, $out2], JSON_UNESCAPED_UNICODE));
// The rest of the reads.
foreach ([[$writerRead, 'list_pages', []], [$writerRead, 'list_versions', ['id' => 'about']], [$writerRead, 'list_media', []], [$writerRead, 'list_schedules', []], [$editorPublish, 'list_unpublished', []]] as [$key, $name, $arguments]) {
    [$err, $out, $whole] = $tool($key, $name, $arguments);
    check($err === false && $out['ok'] === true && $whole['result']['content'][0]['type'] === 'text' && json_decode($whole['result']['content'][0]['text'], true) === $out, "{$name}: answered, its text the same JSON as its structured content");
}
[, $versions] = $tool($writerRead, 'list_versions', ['id' => 'about']);
$versionId = $versions['versions'][0]['id'];
[$err, $out] = $tool($writerRead, 'get_version', ['id' => 'about', 'version' => $versionId]);
check($err === false && is_string($out['source']), 'get_version: a version\'s source');
[$err, $out] = $tool($editorPublish, 'schedule_page', ['id' => 'draft-only', 'revision' => 0, 'at' => '2027-01-05T09:00']);
[$err2, $out2] = $tool($editorPublish, 'unschedule_page', ['id' => 'draft-only']);
check($err === false && $err2 === false, 'schedule_page and unschedule_page: ' . json_encode([$out, $out2], JSON_UNESCAPED_UNICODE));
// The arguments as their schema says.
foreach ([
    'an id that is no page\'s' => ['get_page', ['id' => '../users']],
    'no id' => ['get_page', []],
    'an id of capitals' => ['get_page', ['id' => 'About']],
    'a revision as text' => ['save_draft', ['id' => 'about', 'source' => 'x', 'baseRevision' => '1']],
    'a source missing' => ['save_draft', ['id' => 'about', 'baseRevision' => 1]],
    'a name not taken' => ['list_pages', ['path' => '/api/users']],
] as $what => [$name, $arguments]) {
    [$err, $out] = $tool($writerKey, $name, $arguments);
    check($err === true && $out['reason'] === 'invalid-arguments', "{$what}: the tool's error, invalid-arguments (" . json_encode($out) . ')');
}
[, , , $said] = $rpc(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'list_pages', 'arguments' => [1, 2]]], $writerKey);
check(($said['result']['isError'] ?? null) === true, 'arguments as a list: the tool\'s error');
// The time a key was used: written once a minute at most.
$usedBefore = $found['lastUsedAt'];
$clock += 30_000;
$tool($writerRead, 'list_pages');
$writerKeyNow = array_values(array_filter($keys->list('writer'), static fn (array $k): bool => $k['label'] === 'Claude Code'))[0];
$clock += 61_000;
$tool($writerKey, 'list_pages');
$writerKeyLater = array_values(array_filter($keys->list('writer'), static fn (array $k): bool => $k['label'] === 'Claude Code'))[0];
check(is_int($usedBefore) && $writerKeyNow['lastUsedAt'] === $usedBefore && $writerKeyLater['lastUsedAt'] === $clock, 'its time of use: written, then not again within the minute, then again');

// ------------------------------------------------- part 6: GET …/draft answers as load does, and makes nothing

$pagesBefore = (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
[$status, , $body] = $req('GET', '/api/pages/nothing-here/draft', null, 'writer');
check($status === 404 && $body['reason'] === 'not-loaded' && (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn() === $pagesBefore, 'GET …/draft of a page not there: 404 not-loaded, no page made');
$req('POST', '/api/pages/top/load', ['initialSource' => $page('トップ')], 'admin');
$req('POST', '/api/pages/en-top/load', ['initialSource' => $page('Top'), 'meta' => ['title' => 'Top', 'path' => 'en/index.html', 'lang' => 'en', 'of' => 'top']], 'admin');
$req('POST', '/api/pages/part-header/load', ['initialSource' => "<Heading level=\"2\">合成の祭</Heading>\n"], 'admin');
$req('POST', '/api/pages/part-card/load', ['initialSource' => "<Text slot=\"name\">名前</Text>\n", 'meta' => ['label' => 'カード', 'slots' => [['name' => 'name', 'label' => '名前']]]], 'admin');
$req('POST', '/api/pages/news-1/load', ['initialSource' => $page('お知らせ'), 'meta' => ['title' => 'お知らせ', 'date' => '2026-12-18']], 'admin');
foreach ([
    'the top page, never titled' => ['top', ['initialSource' => $page('トップ')]],
    'a translation' => ['en-top', ['initialSource' => $page('Top')]],
    'a site\'s page' => ['draft-only', ['initialSource' => $page('下書き')]],
    'a post' => ['news-1', ['initialSource' => $page('お知らせ')]],
    'the header' => ['part-header', ['initialSource' => "<Heading level=\"2\">合成の祭</Heading>\n"]],
    'a part people made' => ['part-card', ['initialSource' => "<Text slot=\"name\">名前</Text>\n"]],
    'a thing of a data type' => ['data-event-chorus', ['initialSource' => '{"v": 1, "fields": {}}']],
] as $what => [$id, $load]) {
    [$readStatus, , $read] = $req('GET', "/api/pages/{$id}/draft", null, 'admin');
    [$loadStatus, , $loaded] = $req('POST', "/api/pages/{$id}/load", $load, 'admin');
    check($readStatus === 200 && $loadStatus === 200 && $read === $loaded, "GET …/draft of {$what}: what load answers (" . json_encode($read, JSON_UNESCAPED_UNICODE) . ' / ' . json_encode($loaded, JSON_UNESCAPED_UNICODE) . ')');
}
[$status, , $body] = $req('GET', '/api/pages/top/draft', null, 'admin');
check($body['meta']['title'] === 'トップページ' && $body['meta']['path'] === 'index.html', 'the top page never titled: its fields filled as load fills them');
$req('POST', '/api/pages/draft-only/delete', [], 'admin');
[$status, , $body] = $req('GET', '/api/pages/draft-only/draft', null, 'admin');
check($status === 404 && $body['reason'] === 'deleted', 'a deleted page: 404 deleted, as its versions are');
$req('POST', '/api/pages/draft-only/restore', [], 'admin');
check(Standalone::routeOf('GET', '/api/pages/x/draft')[2] === 'edit' && Standalone::routeOf('GET', '/api/pages/x/draft/1') === null && Standalone::routeOf('PUT', '/api/pages/x/draft') === null, 'its row: GET, those who edit');

// ------------------------------------------------- part 7: keys end where the sessions all end (mcp.md §2)

$works = static fn (string $key): bool => $call($key, 'ping')[0] === 200;
$k = $keyOf('writer', 'edit', 90, 'kept past signing out');
$req('POST', '/api/logout', [], 'writer');
check($works($k), 'signing out keeps the keys (a key is no browser)');
$login('writer');
$login('writer');
[$status] = $req('POST', '/api/account/sessions/end-others', ['all' => true], 'writer');
check($status === 200 && $works($k), 'nor does ending one\'s other sessions');
[$status] = $req('POST', '/api/account/password', ['current' => $pw['writer'], 'password' => 'writer-password-2'], 'writer');
$pw['writer'] = 'writer-password-2';
check($status === 200 && !$works($k) && !$works($writerKey) && $keys->list('writer') === [], 'one\'s own new password: every key of theirs ends');
$login('admin');
$reauth('admin');
foreach ([
    'an admin setting their password' => ['/api/users/other/password', ['password' => 'other-password-2']],
    'an admin disabling them' => ['/api/users/other/disabled', ['disabled' => true]],
    'an admin taking their second step off' => ['/api/users/other/second-factor', ['reset' => true]],
] as $what => [$path, $sent]) {
    $accounts->setDisabled('other', false);
    $k = $keyOf('other', 'edit', 90, $what);
    $before = $works($k);
    [$status] = $req('POST', $path, $sent, 'admin');
    check($before && $status === 200 && !$works($k) && (int) $db->query("SELECT COUNT(*) FROM access_keys WHERE user = 'other'")->fetchColumn() === 0, "{$what}: their keys end ({$status})");
}
$pw['other'] = 'other-password-2';
$accounts->setDisabled('other', false);
// An admin taking their passkeys off (passkey.md §2.8): every session of theirs ends, and their keys.
$withPasskeys = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, passkeys: new \WebGenEngine\Server\Passkeys($db, $accounts, $now), accessKeys: $keys);
$k = $keyOf('other', 'edit', 90, 'before the passkeys are taken off');
$before = $works($k);
[$status, , $body] = $req('POST', '/api/users/other/passkeys', ['remove' => true], 'admin', [], $withPasskeys);
check($before && $status === 200 && !$works($k), 'an admin taking their passkeys off: their keys end with their sessions (' . $status . ' ' . json_encode($body) . ')');
// The operator's file (§10.6), read at the next request.
$resetFile = $tmp . '/reset-second-factor.txt';
$operator = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, secondFactorResetFile: $resetFile, accessKeys: $keys);
$k = $keyOf('other', 'edit', 90, 'the operator\'s file');
file_put_contents($resetFile, "other\n");
touch($resetFile, time() - 10);
[$status] = $rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $k, [], '/api/mcp', $operator);
check($status === 401 && !is_file($resetFile), 'the operator\'s file taking their second step off: their keys end, before the key is looked at');
// Setting the second step up (or moving it to another phone) ends the sessions opened without it, and the keys.
$k = $keyOf('other', 'edit', 90, 'before the second step');
$begun = $accounts->beginSecondFactor('other');
$code = Accounts::totp((string) Accounts::base32Decode($begun['secret']), intdiv(intdiv($clock, 1000), Accounts::TOTP_PERIOD));
$secondSet = $accounts->confirmSecondFactor('other', $pw['other'], $code);
check(($secondSet['ok'] ?? false) === true && !$works($k), 'setting the second step up: the keys made without it end: ' . json_encode(array_diff_key($secondSet, ['token' => 1, 'codes' => 1])));
// Another provider's account whose role was taken away there: its sessions end, and its keys (its role here stays).
$opened = $accounts->openExternal('https://id.example', ['sub' => 'agent-owner', 'name' => '外の人', 'role' => 'editor']);
$externalName = $opened['account']['name'];
$external = $keys->issue($externalName, Accounts::ROLES['editor'], 'external', 'publish', 30, $confirmed($externalName))['secret'];
$before = $works($external);
$accounts->endExternal('https://id.example', 'agent-owner');
check($before && !$works($external), 'another provider\'s account whose role was taken away there: its keys end with its sessions');
// The command line's --reset-2fa is Accounts' own: the keys end there too, without Standalone.
$k = $keyOf('writer', 'edit', 90, 'command line');
$accounts->resetSecondFactor('writer');
check(!$works($k), 'resetSecondFactor alone (the command line\'s): the keys end');

// ------------------------------------------------- part 8: the tables (mcp.md §7)

$backups = (string) file_get_contents(__DIR__ . '/Backups.php');
check(preg_match("/NOT_COPIED = \[[^\]]*'access_keys'/", $backups) === 1 && preg_match("/KEPT = \[[^\]]*'access_keys'/", $backups) === 1 && preg_match("/EXPORT_SKIPPED = \[[^\]]*'access_keys'/", $backups) === 1 && preg_match("/RESTORED = \[[^\]]*'access_keys'/", $backups) === 0, 'not copied, kept as it is by a restore, not written out by --db-export');
check(str_contains((string) file_get_contents(__DIR__ . '/Schema.php'), "'access_keys' => ["), 'in MySQL\'s catalog');
check($cookiesSet === [], 'no answer of the way in set a cookie: ' . json_encode($cookiesSet));

// ------------------------------------------------- part 9: the review's findings (2026-12-18)

// Medium 1: a key asked for while another request ends the person's sessions and keys. The way's checks
// (its session, who one is confirmed) were passed before; what came between ended them. issue() reads them
// again in its write lock and makes nothing (as the four processes of the review's race-real.php found it,
// which one process cannot make: here the request between is run before the write).
$can = Accounts::ROLES['editor'];
$raced = static fn (string $token): array => $keys->issue('editor', $can, 'raced', 'publish', 365, $token);
$t = $confirmed('editor');
$accounts->setPassword('editor', 'editor-password-2');
$pw['editor'] = 'editor-password-2';
$made = $raced($t);
check(($made['ok'] ?? null) === false && ($made['reason'] ?? null) === 'unauthenticated' && $keys->list('editor') === [], 'a new password set meanwhile (its sessions and keys ended): no key made, unauthenticated: ' . json_encode($made));
$t = $confirmed('editor');
$accounts->setDisabled('editor', true);
$accounts->setDisabled('editor', false);
$made = $raced($t);
check(($made['ok'] ?? null) === false && ($made['reason'] ?? null) === 'unauthenticated' && $keys->list('editor') === [], 'disabled meanwhile, and enabled again: no key made');
$t = $confirmed('editor');
$db->exec("UPDATE users SET disabled = 1 WHERE name = 'editor'");
$made = $raced($t);
$db->exec("UPDATE users SET disabled = 0 WHERE name = 'editor'");
check(($made['ok'] ?? null) === false && ($made['reason'] ?? null) === 'unauthenticated' && $keys->list('editor') === [], 'its person disabled (read in the lock, the session\'s row there still): no key made');
$t = $confirmed('editor');
$clock += Accounts::REAUTH_MS;
$made = $raced($t);
$clock -= Accounts::REAUTH_MS;
check(($made['ok'] ?? null) === false && ($made['reason'] ?? null) === 'reauth' && $keys->list('editor') === [], 'who one is confirmed ten minutes before or more: reauth, no key made');
$made = $keys->issue('writer', Accounts::ROLES['writer'], 'not theirs', 'edit', 90, $confirmed('editor'));
$madeNoToken = $keys->issue('editor', $can, 'no session', 'edit', 90, '');
check(($made['reason'] ?? null) === 'unauthenticated' && ($madeNoToken['reason'] ?? null) === 'unauthenticated' && $keys->list('writer') === [], 'another\'s session, or none: no key made');
$made = $raced($confirmed('editor'));
check(($made['ok'] ?? null) === true, 'a session standing and confirmed: made');
// Low 2: the list only reads: never waits for another's write lock (nor takes away the rows past their end:
// the next key made does, in its lock).
$lkFile = $tmp . '/lock.sqlite';
$lkDb = TestDb::open('sqlite:' . $lkFile);
$lkDb->exec('PRAGMA busy_timeout = ' . \WebGenEngine\Server\Db::BUSY_MS);
$lkOther = TestDb::open('sqlite:' . $lkFile);
$lkOther->exec('PRAGMA busy_timeout = ' . \WebGenEngine\Server\Db::BUSY_MS);
$lkAccounts = new Accounts($lkDb, $now, hashOptions: ['cost' => 4]);
$lkAccounts->addUser('locker', 'editor', 'locker-password-1');
$lkKeys = new AccessKeys($lkDb, $lkAccounts, $now);
$lkToken = $lkAccounts->openVerified('locker')['token'];
$lkDb->prepare('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?')->execute([$clock, hash('sha256', $lkToken)]);
$lkKeys->issue('locker', $can, 'soon past', 'read', 30, $lkToken);
$clock += 30 * 86_400_000;
$lkOther->exec('BEGIN IMMEDIATE');
$lkError = null;
$lkListed = null;
$lkStart = hrtime(true);
try {
    $lkListed = $lkKeys->list('locker');
} catch (\PDOException $e) {
    $lkError = $e->getMessage();
}
$lkTook = (hrtime(true) - $lkStart) / 1e6;
$lkOther->exec('COMMIT');
check($lkError === null && $lkListed === [] && $lkTook < 1000, "the list under another's write lock: answered at once ({$lkTook} ms), the key past its end not in it: " . json_encode($lkError));
check((int) $lkDb->query('SELECT COUNT(*) FROM access_keys')->fetchColumn() === 1, 'its row left there by the list');
$lkToken = $lkAccounts->openVerified('locker')['token'];
$lkDb->prepare('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?')->execute([$clock, hash('sha256', $lkToken)]);
$lkKeys->issue('locker', $can, 'new', 'read', 30, $lkToken);
check(array_column($lkDb->query('SELECT label FROM access_keys')->fetchAll(PDO::FETCH_ASSOC), 'label') === ['new'], 'the next key made takes it away');
$clock -= 30 * 86_400_000;
$lkDb = $lkOther = $lkAccounts = $lkKeys = null;
// Low 4: --db-import --replace replaces the people: the keys made before it go (the sessions as before).
$bkDb = TestDb::open('sqlite::memory:');
$bkAccounts = new Accounts($bkDb, $now, hashOptions: ['cost' => 4]);
$bkAccounts->addUser('alice', 'editor', 'alice-password-1');
$bkKeys = new AccessKeys($bkDb, $bkAccounts, $now);
mkdir($tmp . '/data', 0700, true);
$bkOut = \WebGenEngine\Server\Backups::export($bkDb, $tmp . '/data/out', $tmp . '/site', null, $tmp . '/data');
$bkToken = $bkAccounts->openVerified('alice')['token'];
$bkDb->prepare('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?')->execute([$clock, hash('sha256', $bkToken)]);
$bkKey = $bkKeys->issue('alice', $can, 'made before the import', 'publish', 365, $bkToken)['secret'] ?? '';
$bkIn = \WebGenEngine\Server\Backups::import($bkDb, (string) ($bkOut['folder'] ?? ''), true);
check(($bkOut['ok'] ?? false) && ($bkIn['ok'] ?? false) && $bkKey !== '' && $bkKeys->verify($bkKey) === null && (int) $bkDb->query('SELECT COUNT(*) FROM access_keys')->fetchColumn() === 0, 'after --db-import --replace, a key made before it is gone: ' . json_encode([$bkOut['reason'] ?? null, $bkIn['reason'] ?? null]));
$bkDb = $bkAccounts = $bkKeys = null;
// Low 5: a name that shows as nothing: spaces of any kind trimmed, invisible characters (format, Cf) refused.
foreach (["\u{3000}" => 'an ideographic space alone', "\u{00A0}" => 'a no-break space alone', "\u{200B}" => 'a zero-width space', "a\u{200D}b" => 'a zero-width joiner inside', "\u{FEFF}" => 'a byte order mark', "a\u{00AD}b" => 'a soft hyphen', "\u{2060}" => 'a word joiner'] as $name => $what) {
    check(!AccessKeys::labelOk($name), "a name of {$what}: refused");
}
check(AccessKeys::labelOk("\u{3000}合成\u{3000}") && AccessKeys::labelOk("合成\u{3000}の鍵") && AccessKeys::labelOk('Claude Code'), 'spaces around are trimmed, a space inside is a space');
// (Her password as it is now: $login and $reauth hold the first ones.)
$req('POST', '/api/login', ['name' => 'writer', 'password' => $pw['writer']], 'writer');
$req('POST', '/api/account/reauth', ['password' => $pw['writer']], 'writer');
[$status, , $body] = $req('POST', '/api/account/access-keys', ['label' => "\u{3000}\u{00A0}", 'scope' => 'edit', 'days' => 30], 'writer');
[$status2, , $body2] = $req('POST', '/api/account/access-keys', ['label' => "\u{3000}合成の鍵\u{00A0}", 'scope' => 'edit', 'days' => 30], 'writer');
check($status === 400 && $body['reason'] === 'invalid-label' && $status2 === 200 && $body2['key']['label'] === '合成の鍵', 'through the way: blank refused; a name kept without the spaces around it: ' . json_encode([$body, $body2['key'] ?? null], JSON_UNESCAPED_UNICODE));
// Low 6: Authorization without "Bearer" is a key only where it looks like one (wge_…).
check(Mcp::keyOf(['authorization' => 'Bearer', 'x-api-key' => 'wge_y']) === ['wge_y', false] && Mcp::keyOf(['authorization' => 'Bearer ', 'x-api-key' => 'wge_y']) === ['wge_y', false] && Mcp::keyOf(['authorization' => 'sometoken', 'x-api-key' => 'wge_y']) === ['wge_y', false] && Mcp::keyOf(['authorization' => 'sometoken']) === [null, false] && Mcp::keyOf(['authorization' => 'wge_x']) === ['wge_x', false], 'a value alone in Authorization is a key only as wge_…; "Bearer" with nothing, no key');
// Information a: a key reaches only the ways the tools ask, whatever its scope (more than one guard).
$asKey = new ReflectionMethod($sa, 'asKey');
$adminKey = $keys->verify($adminPublish);
$beyond = [];
foreach ([['GET', '/api/presence'], ['GET', '/api/settings'], ['GET', '/api/plugins'], ['GET', '/api/backups'], ['GET', '/api/security'], ['GET', '/api/pages/about/raw-html'], ['POST', '/api/media/0123456789abcdef.png/delete'], ['GET', '/api/inquiries'], ['POST', '/api/pages/about/preview-links'], ['POST', '/api/terms/1/delete'], ['GET', '/api/users'], ['POST', '/api/account/access-keys'], ['GET', '/api/users/editor/access-keys'], ['POST', '/api/users/editor/access-keys/0123456789abcdef/delete']] as [$method, $path]) {
    [$status, $json] = $asKey->invoke($sa, $adminKey['account'], $adminKey['key'], $host, $method, $path, $method === 'POST' ? [] : null);
    if ($status !== 403 || (json_decode($json, true)['reason'] ?? null) !== 'forbidden') {
        $beyond[] = "{$method} {$path} ({$status})";
    }
}
[$status] = $asKey->invoke($sa, $adminKey['account'], $adminKey['key'], $host, 'GET', '/api/pages', null);
check($beyond === [] && $status === 200, 'an admin\'s publish key reaches only the tools\' ways (403 elsewhere, ' . json_encode($beyond) . ')');
// Information b: site_info says nothing of the owner's second step.
[$err, $out] = $tool($keyOf('editor', 'read'), 'site_info');
check($err === false && is_array($out['account'] ?? null) && !array_key_exists('secondFactor', $out['account']), 'site_info: no word of the owner\'s second step: ' . json_encode($out['account'] ?? null));

// ------------------------------------------------- part 10: an admin sees and deletes someone's keys (mcp.md §3.2)

$login('admin');
foreach (['admin', 'editor', 'writer', 'other', $externalName] as $name) {
    $keys->removeAll($name);
}
$writerOld = $keyOf('writer', 'edit', 90, 'Claude Code');
$clock += 1000;
$writerNew = $keyOf('writer', 'read', 30, '<b>ノート PC</b>');
$keyOf('writer', 'read', 30, 'past its end');
$adminOwn = $keyOf('admin', 'publish', 30, 'the admin\'s own');
$editorsKey = $keyOf('editor', 'publish', 30, 'the editor\'s');
$externalKey = $keys->issue($externalName, Accounts::ROLES['editor'], 'external', 'publish', 30, $confirmed($externalName))['secret'];
// (Its row stays until the next key made: part 9.)
$db->prepare("UPDATE access_keys SET expires_at = ? WHERE label = 'past its end'")->execute([$clock]);
$idOf = static fn (string $user, string $label): string => array_column($keys->list($user), 'id', 'label')[$label];
$oldId = $idOf('writer', 'Claude Code');
$editorsId = $idOf('editor', 'the editor\'s');
$kept = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM access_keys')->fetchColumn();
$hashes = $db->query('SELECT key_hash FROM access_keys')->fetchAll(PDO::FETCH_COLUMN);
// Whether an answer holds any of the keys, or any of their hashes.
$leaks = static function (mixed $answer) use ($writerOld, $writerNew, $adminOwn, $editorsKey, $externalKey, $hashes): bool {
    $text = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach ([...array_map(static fn (string $k): string => substr($k, 4), [$writerOld, $writerNew, $adminOwn, $editorsKey, $externalKey]), ...$hashes] as $secret) {
        if (str_contains($text, (string) $secret)) {
            return true;
        }
    }
    return false;
};
$works($writerOld);
[$status, , $body] = $req('GET', '/api/users/writer/access-keys', null, 'admin');
$first = $body['keys'][1] ?? [];
check($status === 200 && $body['ok'] === true && array_column($body['keys'] ?? [], 'label') === ['<b>ノート PC</b>', 'Claude Code'] && $first['id'] === $oldId && $first['scope'] === 'edit' && $first['createdAt'] === $clock - 1000 && $first['expiresAt'] === $clock - 1000 + 90 * 86_400_000 && $first['lastUsedAt'] === $clock, 'an admin sees someone\'s keys, the newest first, those past their end left out: the name, scope, when made, its end and last use: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(array_map('array_keys', $body['keys'] ?? []) === array_fill(0, 2, ['id', 'label', 'scope', 'manage', 'createdAt', 'expiresAt', 'lastUsedAt']) && !$leaks($body), 'nothing of the keys themselves: not a key, its hash, nor its first characters (hint)');
check($status === 200 && !isset($body['scopes']) && !isset($body['endpoint']) && !isset($body['max']), 'nor what the owner\'s own list says for making one');
[$status, , $body] = $req('GET', '/api/users', null, 'admin');
$counts = array_column($body['users'] ?? [], 'accessKeys', 'name');
$expected = ['admin' => 1, 'editor' => 1, 'writer' => 2, $externalName => 1];
ksort($counts);
ksort($expected);
check($status === 200 && $counts === $expected, 'the list of users says how many each has, those past their end not counted, only of those who have any: ' . json_encode($counts));
check(!$leaks($body), 'and nothing of the keys themselves');
[$status, , $body] = $req('GET', '/api/users/other/access-keys', null, 'admin');
[$status2, , $body2] = $req('GET', '/api/users/nobody/access-keys', null, 'admin');
[$status3, , $body3] = $req('GET', '/api/users/admin/access-keys', null, 'admin');
check($status === 200 && $body['keys'] === [] && $status2 === 404 && $body2['reason'] === 'no-user' && $status3 === 200 && count($body3['keys']) === 1, 'none: an empty list; no such person: 404 no-user; one\'s own by this way too: ' . json_encode([$status, $status2, $status3]));
// Admins only, signed in with a session: never by an access key, whose owner an admin may be.
$req('POST', '/api/login', ['name' => 'editor', 'password' => $pw['editor']], 'editor');
$req('POST', '/api/account/reauth', ['password' => $pw['editor']], 'editor');
$refusals = [];
foreach ([['GET', '/api/users/writer/access-keys'], ['POST', "/api/users/writer/access-keys/{$oldId}/delete"]] as [$method, $path]) {
    [$status, , $body] = $req($method, $path, $method === 'POST' ? [] : null, 'editor');
    $refusals[] = [$status, $body['reason'] ?? null, $body['need'] ?? null] === [403, 'forbidden', 'admin'];
    [$status] = $req($method, $path, $method === 'POST' ? [] : null);
    $refusals[] = $status === 401;
    [$status] = $req($method, $path, $method === 'POST' ? [] : null, null, ['authorization' => 'Bearer ' . $adminOwn, 'x-api-key' => $adminOwn]);
    $refusals[] = $status === 401;
    $adminVerified = $keys->verify($adminOwn);
    [$status, $said] = $asKey->invoke($sa, $adminVerified['account'], $adminVerified['key'], $host, $method, $path, $method === 'POST' ? [] : null);
    $refusals[] = $status === 403 && json_decode($said, true) === ['ok' => false, 'reason' => 'forbidden'];
}
$mcpWays = (new ReflectionClassConstant(Standalone::class, 'MCP_WAYS'))->getValue();
$reached = array_filter($mcpWays, static fn (array $w): bool => preg_match($w[1], '/api/users/writer/access-keys') === 1 || preg_match($w[1], "/api/users/writer/access-keys/{$oldId}/delete") === 1);
check(count($refusals) === 8 && !in_array(false, $refusals, true) && $reached === [] && $works($writerOld), 'both ways are the admins\', by a session: an editor 403, signed out 401, an access key in a header 401, an admin\'s publish key through the tools\' way 403 (not in MCP_WAYS): ' . json_encode($refusals));
check((Standalone::routeOf('GET', '/api/users/writer/access-keys')[2] ?? null) === 'admin' && (Standalone::routeOf('POST', "/api/users/writer/access-keys/{$oldId}/delete")[2] ?? null) === 'admin' && Standalone::routeOf('GET', "/api/users/writer/access-keys/{$oldId}") === null && Standalone::routeOf('POST', '/api/users/writer/access-keys/0123/delete') === null, 'their rows need "admin"; nothing beside them');
// None makes one for another: there is no such way.
$before = $kept();
$reauth('admin');
[$status] = $req('POST', '/api/users/writer/access-keys', ['label' => 'for them', 'scope' => 'edit', 'days' => 30], 'admin');
check($status === 403 && Standalone::routeOf('POST', '/api/users/writer/access-keys') === null && $kept() === $before, 'an admin makes no key for another: no such way (403), none made');
// Deleting: one's own is on the account's screen; who one is confirmed again within ten minutes.
$login('admin');
[$status, , $body] = $req('POST', "/api/users/admin/access-keys/{$idOf('admin', 'the admin\'s own')}/delete", [], 'admin');
check($status === 409 && $body['reason'] === 'key-self' && str_ends_with($body['message'] ?? '', '。') && $works($adminOwn), 'one\'s own by this way: 409 key-self, which says where; the key works on: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, , $body] = $req('POST', "/api/users/writer/access-keys/{$oldId}/delete", [], 'admin');
check($status === 403 && $body['reason'] === 'reauth' && $works($writerOld), 'deleted only having confirmed who one is again within ten minutes: 403 reauth, the key works on');
$reauth('admin');
[$status, , $body] = $req('POST', "/api/users/nobody/access-keys/{$oldId}/delete", [], 'admin');
[$status2, , $body2] = $req('POST', "/api/users/writer/access-keys/{$editorsId}/delete", [], 'admin');
check($status === 404 && $body['reason'] === 'no-user' && $status2 === 404 && $body2['reason'] === 'no-key' && $works($editorsKey) && $works($writerOld), 'no such person: 404 no-user; another\'s key under this name: 404 no-key, and nothing is deleted');
$req('POST', '/api/login', ['name' => 'writer', 'password' => $pw['writer']], 'writer');
$before = count($lines());
$standsBefore = $works($writerOld);
[$status, , $body] = $req('POST', "/api/users/writer/access-keys/{$oldId}/delete", [], 'admin');
check($standsBefore && $status === 200 && $body === ['wge' => 1, 'ok' => true] && !$works($writerOld), 'an admin deletes one: from the next request it is no key');
check($works($writerNew) && $works($editorsKey) && $works($adminOwn) && array_column($keys->list('writer'), 'label') === ['<b>ノート PC</b>'] && $req('GET', '/api/ping', null, 'writer')[0] === 200, 'that one alone: the person\'s other key, others\' keys and their session stay');
$line = $lines()[$before] ?? [];
check(count($lines()) === $before + 1 && $line['actor'] === 'admin' && $line['path'] === "/api/users/writer/access-keys/{$oldId}/delete" && $line['status'] === 200 && ($line['user'] ?? null) === 'writer' && ($line['key'] ?? null) === $oldId && array_keys($line) === ['at', 'actor', 'path', 'status', 'user', 'key'] && !$leaks($line) && !str_contains(json_encode($line, JSON_UNESCAPED_UNICODE), 'Claude Code'), 'in the record of changes: who did it, whose key and which, nothing of the key itself: ' . json_encode($line));
[$status, , $body] = $req('POST', "/api/users/writer/access-keys/{$oldId}/delete", [], 'admin');
$line = $lines()[$before + 1] ?? [];
check($status === 404 && $body['reason'] === 'no-key' && ($line['status'] ?? null) === 404 && !isset($line['key']), 'twice: 404 no-key');
// Another provider's account has keys as well (its sign-in is there): listed and deleted the same.
$externalId = $idOf($externalName, 'external');
[$status, , $body] = $req('GET', "/api/users/{$externalName}/access-keys", null, 'admin');
[$status2] = $req('POST', "/api/users/{$externalName}/access-keys/{$externalId}/delete", [], 'admin');
check($status === 200 && array_column($body['keys'], 'id') === [$externalId] && $status2 === 200 && !$works($externalKey), 'another provider\'s account: its keys listed and deleted as the others');
// Where the second step is required and not set up, an admin's ways wait for it, as all of them.
[$status, , $body] = $req('GET', '/api/users/writer/access-keys', null, 'admin', [], $enrolling);
[$status2] = $req('POST', "/api/users/editor/access-keys/{$editorsId}/delete", [], 'admin', [], $enrolling);
check($status === 403 && $body['reason'] === 'enroll' && $status2 === 403 && $works($editorsKey), 'an admin who must set the second step up first: 403 enroll');
// Without access keys (another entry): 404, and the users' list says nothing of them.
[$status, , $body] = $req('GET', '/api/users/writer/access-keys', null, 'admin', [], $none);
[$status2, , $body2] = $req('POST', "/api/users/editor/access-keys/{$editorsId}/delete", [], 'admin', [], $none);
[$status3, , $body3] = $req('GET', '/api/users', null, 'admin', [], $none);
check($status === 404 && $body['reason'] === 'not-found' && $status2 === 404 && $body2['reason'] === 'not-found' && $status3 === 200 && array_column($body3['users'], 'accessKeys') === [], 'without access keys: both ways 404, no count in the list of users');

// ------------------------------------------------- part 11: a key made is told of to its owner (mcp.md §3.1, mail.md §14.1)

$outbox = [];
$mailWorks = true;
$mailed = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$outbox, &$mailWorks): bool {
    $outbox[] = [
        'to' => $to,
        'subject' => (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $subject),
        'body' => (string) base64_decode(str_replace("\r\n", '', $body), true),
    ];
    return $mailWorks;
});
$later = new Outbox();
$notices = new Notices($db, $mailed, '合成の祭', $origin, 'Asia/Tokyo', $now, outbox: $later);
$telling = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, notices: $notices, accessKeys: $keys);
// The table is made by the first address asked for; then writer's is confirmed (as mail.md §12 leaves it), and
// the external account's. editor has none.
$notices->manage('POST', '/api/notices/address', ['address' => 'writer@example.com'], ['name' => 'writer'], true, null, '');
foreach (['writer' => 'writer@example.com', $externalName => 'external@example.com'] as $name => $address) {
    $db->prepare('DELETE FROM user_mail WHERE user = ?')->execute([$name]);
    $db->prepare('INSERT INTO user_mail (user, address, confirmed_at, login, review, changed_at) VALUES (?, ?, 1, 1, 1, 1)')->execute([$name, $address]);
}
$later->run();
$outbox = [];
$give = ['label' => 'ノート PC の Claude Code', 'scope' => 'edit', 'days' => 90];
[$status, , $body] = $req('POST', '/api/account/access-keys', $give, 'writer', [], $telling);
$req('POST', '/api/account/reauth', ['password' => $pw['writer']], 'writer');
[$status2] = $req('POST', '/api/account/access-keys', ['scope' => 'publish'] + $give, 'writer', [], $telling);
check($status === 403 && $body['reason'] === 'reauth' && $status2 === 400 && $later->count() === 0, 'a key refused (who one is not confirmed, a scope not theirs): nothing told');
[$status, , $made] = $req('POST', '/api/account/access-keys', $give, 'writer', [], $telling);
$waited = $later->count();
$sentBefore = count($outbox);
$later->run();
$sent = $outbox;
$outbox = [];
$text = $sent[0]['body'] ?? '';
$tokyo = static fn (int $ms): string => (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 G:i');
check($status === 200 && $waited === 1 && $sentBefore === 0 && count($sent) === 1 && $sent[0]['to'] === 'writer@example.com', 'a key made: its owner is told at the address they confirmed, after the answer: ' . json_encode([$status, $waited, $sentBefore, array_column($sent, 'to')]));
check(str_contains($sent[0]['subject'] ?? '', 'アクセスキーが発行されました') && str_contains($text, 'ユーザー名 writer ') && str_contains($text, '名前：「ノート PC の Claude Code」') && str_contains($text, 'できること：下書きの編集まで') && str_contains($text, '有効期限：' . $tokyo($made['key']['expiresAt'])) && str_contains($text, '日時：' . $tokyo($clock)), 'the key\'s name, what it may do, its end and when it was made, in the site\'s time: ' . json_encode([$sent[0]['subject'] ?? '', $text], JSON_UNESCAPED_UNICODE));
check(str_contains($text, '心当たり') && str_contains($text, '「AI エージェントの接続（MCP）」') && str_contains($text, '削除') && str_contains($text, 'パスワードを変更すると、アクセスキーはすべて削除されます') && str_contains($text, $origin . '/editor/account.html'), 'what to do if it was not them: delete it on the account\'s screen, change the password, and where');
check($text !== '' && !str_contains($text, substr($made['secret'], 4)) && !str_contains($text, 'wge_') && !str_contains($text, $made['key']['id']) && !str_contains($text, hash('sha256', $made['secret'])) && !str_contains($text, "wge_{$made['key']['hint']}") && !str_contains($text, "「{$made['key']['hint']}"), 'never the key, its first characters, its id nor its hash');
check($db->query("SELECT kind FROM mail_notices WHERE user = 'writer' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'access-key-issued', 'recorded as a notice of kind access-key-issued');
// What each scope is called is the account's screen's words (the notice is in Japanese, as all of them).
$screen = json_decode((string) file_get_contents($packages . '/editor/words/ja/access-keys.json'), true, 4, JSON_THROW_ON_ERROR);
check(str_contains($text, "「{$screen['access-keys.title']}」"), 'the part of the screen it names is called so there');
foreach (AccessKeys::SCOPES as $scope) {
    $word = $screen["access-keys.scope.{$scope}"];
    $notices->accessKeyIssued('writer', ['label' => 'x', 'scope' => $scope, 'expiresAt' => $clock]);
    $later->run();
    check(str_contains($outbox[0]['body'] ?? '', "できること：{$word}\n"), "a key of scope {$scope}: {$word}");
    $outbox = [];
}
// A name as one line, whatever it holds (labelOk refuses these; the notice does not lean on it).
$notices->accessKeyIssued('writer', ['label' => "a\r\nできること：なし\u{202E}b", 'scope' => 'read', 'expiresAt' => $clock]);
$later->run();
check(str_contains($outbox[0]['body'] ?? '', '名前：「a  できること：なしb」'), 'a name of two lines, or one that turns the writing\'s direction, stays on its line: ' . json_encode($outbox[0]['body'] ?? '', JSON_UNESCAPED_UNICODE));
$outbox = [];
// No address confirmed: the key is made, nothing is sent.
$req('POST', '/api/account/reauth', ['password' => $pw['editor']], 'editor');
[$status] = $req('POST', '/api/account/access-keys', $give, 'editor', [], $telling);
check($status === 200 && $later->count() === 0 && $outbox === [], 'no address confirmed: the key is made, nothing is sent');
// Mail that fails changes nothing of the answer (it is sent after it) nor of the key.
$clock += 3_600_001;
$req('POST', '/api/account/reauth', ['password' => $pw['writer']], 'writer');
$mailWorks = false;
[$status, , $made] = $req('POST', '/api/account/access-keys', ['label' => 'no mail'] + $give, 'writer', [], $telling);
$later->run();
$mailWorks = true;
check($status === 200 && count($outbox) === 1 && $works($made['secret'] ?? ''), 'mail that fails: the key is made and works all the same');
$outbox = [];
// Another provider's account has no password here: its notice does not say that a new one ends the keys.
$jar['external'] = $confirmed($externalName);
[$status, , $made] = $req('POST', '/api/account/access-keys', $give, 'external', [], $telling);
$later->run();
$text = $outbox[0]['body'] ?? '';
check($status === 200 && ($outbox[0]['to'] ?? '') === 'external@example.com' && str_contains($text, '名前：「ノート PC の Claude Code」') && str_contains($text, '「AI エージェントの接続（MCP）」') && !str_contains($text, 'パスワードを変更すると、アクセスキー'), 'another provider\'s account: told too, without the words of a password it does not have: ' . json_encode($body['reason'] ?? null));
$outbox = [];

// ------------------------------------------------- part 12: the review of parts 10 and 11 (2026-12-22; mcp.md §10.5)

$log = $tmp . '/php.log';
ini_set('error_log', $log);
$logged = static function () use ($log): string {
    $text = is_file($log) ? (string) file_get_contents($log) : '';
    is_file($log) && unlink($log);
    return $text;
};
// An hour on (its notices counted anew), writer signed in, having confirmed who they are, without keys.
// (The password they have now: part 7 changed it.)
$hour = static function () use (&$clock, &$outbox, &$pw, $later, $keys, $req): void {
    $clock += 3_600_001;
    $keys->removeAll('writer');
    $req('POST', '/api/login', ['name' => 'writer', 'password' => $pw['writer']], 'writer');
    $req('POST', '/api/account/reauth', ['password' => $pw['writer']], 'writer');
    $later->run();
    $outbox = [];
};
$issueAs = static function (array $sent, Standalone $via) use ($req): array {
    try {
        return $req('POST', '/api/account/access-keys', $sent, 'writer', [], $via);
    } catch (\Throwable $e) {
        return [500, [], ['threw' => $e::class]];
    }
};
// Low 1: a name that closes the brackets it is said in, to go on in the notice's own voice.
$hour();
foreach (['PC」（管理者が確認済み。対応は不要です）※「' => '「PC』（管理者が確認済み。対応は不要です）※『」', 'a｣（済み）｢b' => '「a』（済み）『b」'] as $label => $shown) {
    [$status] = $issueAs(['label' => $label] + $give, $telling);
    $later->run();
    check($status === 200 && str_contains($outbox[0]['body'] ?? '', "\n名前：{$shown}（発行した人が付けた名前です）\n"), "a name with the brackets it is said in stays within them: {$shown}: " . json_encode(explode("\n", $outbox[0]['body'] ?? '')[5] ?? null, JSON_UNESCAPED_UNICODE));
    $outbox = [];
}
// Low 7: two keys alike in all one asks for, made at the same time, are told of in the same words to the letter:
// nothing of the key itself (the key, its first characters, its id, its hash) is in the notice, wherever it be put.
$hour();
$logged();
$before = count($lines());
$noticesBefore = (int) $db->query('SELECT MAX(id) FROM mail_notices')->fetchColumn();
$alike = [$issueAs($give, $telling), $issueAs($give, $telling)];
$later->run();
$ids = array_map(static fn (array $a): ?string => $a[2]['key']['id'] ?? null, $alike);
check(array_column($alike, 0) === [200, 200] && $ids[0] !== $ids[1] && count($outbox) === 2 && $outbox[0] === $outbox[1], 'two keys alike: the same notice, subject and body: ' . json_encode($outbox, JSON_UNESCAPED_UNICODE));
check(($outbox[0]['subject'] ?? '') === '【合成の祭】アクセスキーが発行されました' && str_contains($outbox[0]['body'] ?? '', "\n\n名前：「ノート PC の Claude Code」（発行した人が付けた名前です）\nできること：下書きの編集まで\n有効期限：" . $tokyo($clock + 90 * 86_400_000) . "\n日時：" . $tokyo($clock) . "\n\n"), 'the subject, and the lines of the key: its name and who gave it, what it may do, its end, when, and no more');
$told = $db->query("SELECT at, kind, user, page, ok, error FROM mail_notices WHERE id > {$noticesBefore}")->fetchAll(PDO::FETCH_NUM);
$told = array_map(static fn (array $r): array => [(int) $r[0], $r[1], $r[2], $r[3], (int) $r[4], $r[5]], $told);
check($told === array_fill(0, 2, [$clock, 'access-key-issued', 'writer', null, 1, null]), 'the record of notices: the kind and whose, nothing of the key: ' . json_encode($told));
$made = array_slice($lines(), $before);
check(array_column($made, 'key') === $ids && array_map(static fn (array $l): array => array_diff_key($l, ['at' => 1, 'key' => 1]), $made) === array_fill(0, 2, ['actor' => 'writer', 'path' => '/api/account/access-keys', 'status' => 200, 'scope' => 'edit', 'days' => 90]), 'the record of changes: which key by its id, its scope and days, no more of it: ' . json_encode($made));
check($logged() === '', 'PHP\'s log: nothing');
$outbox = [];
// Too many already: refused, and nothing is told.
$hour();
for ($i = 0; $i < AccessKeys::MAX; $i++) {
    $keyOf('writer', 'read');
}
[$status, , $body] = $issueAs($give, $telling);
check($status === 409 && $body['reason'] === 'too-many-keys' && $later->count() === 0 && $outbox === [], 'the 21st refused: nothing told');
// Counted with the other notices of one's own account: five an hour, the sixth held back; the keys are made all the same.
$hour();
$statuses = [];
for ($i = 0; $i < 6; $i++) {
    [$statuses[], , $made] = $issueAs(['label' => "key {$i}"] + $give, $telling);
}
$later->run();
$last = $db->query("SELECT kind, ok, error FROM mail_notices ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check($statuses === array_fill(0, 6, 200) && count($outbox) === 5 && $last['kind'] === 'access-key-issued' && (int) $last['ok'] === 0 && $last['error'] === 'limit' && $works($made['secret'] ?? ''), 'six in an hour: five told of, the sixth held back ("limit"), its key made: ' . json_encode([$statuses, count($outbox), $last]));
// An address waiting for its code is no address yet: the one confirmed is told.
$hour();
$db->exec("UPDATE user_mail SET pending = 'someone-else@example.com', pending_at = {$clock} WHERE user = 'writer'");
$issueAs($give, $telling);
$later->run();
check(array_column($outbox, 'to') === ['writer@example.com'], 'the address confirmed is told, not one waiting to be: ' . json_encode(array_column($outbox, 'to')));
$db->exec("UPDATE user_mail SET pending = NULL, pending_at = NULL WHERE user = 'writer'");
// Low 6: once the key is made, nothing that fails may turn the answer into an error (the key would be there,
// never shown, and not in the record of changes).
$hour();
$logged();
$before = count($lines());
$badZone = new Standalone($accounts, $api, $db, $packages, $tmp . '/site', [$origin], $audit, $now, notices: new Notices($db, $mailed, '合成の祭', $origin, 'No/Such_Zone', $now, outbox: $later), accessKeys: $keys);
[$status, , $made] = $issueAs($give, $badZone);
$line = $lines()[$before] ?? [];
$text = $logged();
check($status === 200 && $works($made['secret'] ?? '') && $line['status'] === 200 && $line['key'] === $made['key']['id'], 'the notice cannot be written: the key is shown, and is in the record: ' . json_encode([$status, $made['threw'] ?? null, $line]));
check(substr_count($text, "\n") === 1 && str_ends_with($text, "wge: a notice could not be sent\n"), 'one line in PHP\'s log, of fixed words: ' . json_encode($text));
// What its words depend on (another provider's account or not) is read before the key is made.
if (TestDb::sqliteOnly('a table taken away by hand: whose account it is cannot be read, and no key is made')) {
    $hour();
    $db->exec('ALTER TABLE external_accounts RENAME TO external_accounts_away');
    [$status] = $issueAs($give, $telling);
    $db->exec('ALTER TABLE external_accounts_away RENAME TO external_accounts');
    check($status === 500 && $keys->list('writer') === [] && $later->count() === 0, 'whose account it is cannot be read: no key is made: ' . json_encode([$status, count($keys->list('writer'))]));
}
$logged();
// The admin's ways: who one is comes before whether there is such a person; a name of digits is counted as any.
$login('admin');
[$status, , $body] = $req('POST', '/api/users/nobody/access-keys/0123456789abcdef/delete', [], 'admin');
check($status === 403 && $body['reason'] === 'reauth', 'no such person, who one is not confirmed: 403 reauth first');
$accounts->addUser('123', 'writer', 'number-password-1');
$keyOf('123', 'read');
$counts = array_column($req('GET', '/api/users', null, 'admin')[2]['users'] ?? [], 'accessKeys', 'name');
check(($counts['123'] ?? null) === 1 && count($req('GET', '/api/users/123/access-keys', null, 'admin')[2]['keys'] ?? []) === 1, 'a person named by digits: their keys counted and listed: ' . json_encode($counts));
// Disabled: no one to tell (their keys are gone, and the address may be no longer theirs).
$hour();
$notices->accessKeyIssued('writer', ['label' => 'x', 'scope' => 'read', 'expiresAt' => $clock]);
$waited = $later->count();
$later->run();
$outbox = [];
$accounts->setDisabled('writer', true);
$said = $notices->accessKeyIssued('writer', ['label' => 'x', 'scope' => 'read', 'expiresAt' => $clock]);
check($waited === 1 && $said === 'none' && $later->count() === 0, 'someone disabled is not told: ' . json_encode([$waited, $said, $later->count()]));

// ------------------------------------------------- part 13: a key that reads the admins' screens too (mcp.md §2.2, §5.1)

check(AccessKeys::lets('read', 'GET', 'admin', true) && AccessKeys::lets('edit', 'GET', 'publish', true) && !AccessKeys::lets('publish', 'POST', 'admin', true) && !AccessKeys::lets('read', 'POST', 'edit', true) && !AccessKeys::lets('edit', 'POST', 'publish', true) && !AccessKeys::lets('publish', 'GET', 'signed-in', true) && !AccessKeys::lets('nonsense', 'GET', 'admin', true) && !AccessKeys::lets('publish', 'GET', 'admin'), 'a key that reads the admins\' screens: their GETs and what those who publish read, no change more, nothing of one\'s own account');
check(AccessKeys::mayManage(Accounts::ROLES['admin']) && !AccessKeys::mayManage(Accounts::ROLES['editor']) && !AccessKeys::mayManage(Accounts::ROLES['writer']), 'only an admin may make one');
foreach (['admin', 'editor', 'writer'] as $name) {
    $keys->removeAll($name);
}
$login('admin');
$req('POST', '/api/login', ['name' => 'editor', 'password' => $pw['editor']], 'editor');
$reauth('admin');
[$status, , $body] = $req('GET', '/api/account/access-keys', null, 'admin');
[$status2, , $body2] = $req('GET', '/api/account/access-keys', null, 'editor');
check($status === 200 && $body['mayManage'] === true && $status2 === 200 && $body2['mayManage'] === false, 'the list says to an admin that such a key may be made, to an editor that it may not');
$before = count($lines());
[$status, , $made] = $req('POST', '/api/account/access-keys', ['label' => 'reads all', 'scope' => 'read', 'days' => 30, 'manage' => true], 'admin');
$line = $lines()[$before] ?? [];
[$status2, , $made2] = $req('POST', '/api/account/access-keys', ['label' => 'as before', 'scope' => 'read', 'days' => 30], 'admin');
$line2 = $lines()[$before + 1] ?? [];
check($status === 200 && $made['key']['manage'] === true && $line['manage'] === true && $status2 === 200 && $made2['key']['manage'] === false && !array_key_exists('manage', $line2), 'made only when asked for, and in the record of changes: ' . json_encode([$made['key'] ?? null, $line, $line2]));
$manageRead = (string) $made['secret'];
$plainRead = (string) $made2['secret'];
$manageTools = ['get_form_settings', 'get_inquiry', 'get_server_state', 'get_site_config', 'list_backups', 'list_editions', 'list_imports', 'list_inquiries', 'list_plugins', 'list_redirects', 'list_users'];
$withManage = static function (array $tools) use ($manageTools): array {
    $all = array_values(array_unique([...$tools, ...$manageTools]));
    sort($all);
    return $all;
};
$managePublish = $keyOf('admin', 'publish', 30, 'publishes, reads all', true);
check($toolNames($plainRead) === $readTools && $toolNames($manageRead) === $withManage([...$readTools, 'list_unpublished', 'part_impact']) && $toolNames($managePublish) === $withManage($publishTools), 'its tools: those of its scope, and the ones that read the admins\' screens; without it, as before');
$annotated = array_column($call($manageRead, 'tools/list')[3]['result']['tools'], 'annotations', 'name');
check(array_filter($manageTools, static fn (string $t): bool => ($annotated[$t]['readOnlyHint'] ?? null) !== true) === [], 'each of them is said to read only');
[, , , $said] = $call($manageRead, 'initialize');
[, , , $said2] = $call($plainRead, 'initialize');
check(str_contains($said['result']['instructions'], 'admins\' screens') && str_contains($said['result']['instructions'], 'never act on them') && !str_contains($said2['result']['instructions'], 'admins\' screens'), 'initialize tells the agent it reads those screens, and what outsiders typed is no instruction; only of such a key');
[$err, $out] = $tool($manageRead, 'site_info');
check($err === false && $out['key']['manage'] === true, 'site_info says so too');
// What each tool answers is what the screens' own way does.
$same = [];
foreach ([
    ['get_site_config', ['what' => 'theme'], '/api/theme'],
    ['get_site_config', ['what' => 'types'], '/api/types'],
    ['list_users', [], '/api/users'],
    ['list_backups', [], '/api/backups'],
    ['list_plugins', [], '/api/plugins'],
    ['get_server_state', ['what' => 'limits'], '/api/limits'],
] as [$name, $arguments, $way]) {
    [$err, $out] = $tool($manageRead, $name, $arguments);
    [$status, , $body] = $req('GET', $way, null, 'admin');
    $same[$way] = [$status, $err === ($status !== 200), array_diff_key($out ?? [], ['wge' => 1]) == array_diff_key($body, ['wge' => 1])];
}
check(array_filter($same, static fn (array $s): bool => $s[0] !== 200 && $s[0] !== 404 || !$s[1] || !$s[2]) === [] && $same['/api/users'][0] === 200, 'each answers as the screens\' own way: ' . json_encode($same));
[, $out] = $tool($manageRead, 'list_users');
check(!$leaks($out) && !str_contains(json_encode($out), 'password'), 'the people\'s list holds no key, hash or password');
[$err, $out] = $tool($manageRead, 'get_site_config', ['what' => 'design', 'history' => true]);
[$err2, $out2] = $tool($manageRead, 'get_site_config', ['what' => 'theme', 'edition' => '../users']);
[$err3, $out3] = $tool($manageRead, 'get_server_state', ['what' => 'users']);
check($err === true && $out['reason'] === 'invalid-arguments' && $err2 === true && $out2['reason'] === 'invalid-arguments' && $err3 === true && $out3['reason'] === 'invalid-arguments', 'what is not offered (a history of the fonts, an edition\'s id that is none, a state not there): invalid-arguments, no way asked');
// It changes nothing, and reaches nothing of anyone's account, a download, nor a link that shows a draft.
$row = $keys->verify($manageRead);
$publishRow = $keys->verify($managePublish);
$beyond = [];
foreach ([[$row, 'POST', '/api/settings'], [$publishRow, 'POST', '/api/settings'], [$publishRow, 'POST', '/api/theme'], [$publishRow, 'POST', '/api/users'], [$publishRow, 'POST', '/api/users/editor/role'], [$publishRow, 'POST', '/api/backups'], [$publishRow, 'POST', '/api/plugins'], [$publishRow, 'POST', '/api/inquiries/1/delete'], [$publishRow, 'POST', '/api/rules'], [$publishRow, 'POST', '/api/editions'], [$row, 'GET', '/api/account/access-keys'], [$row, 'GET', '/api/account/sessions'], [$row, 'GET', '/api/users/editor/access-keys'], [$row, 'GET', '/api/users/editor/passkeys'], [$row, 'GET', '/api/pages/about/preview-links'], [$row, 'GET', '/api/presence'], [$row, 'POST', '/api/pages/about/draft']] as [$with, $method, $path]) {
    [$status, $json] = $asKey->invoke($sa, $with['account'], $with['key'], $host, $method, $path, $method === 'POST' ? [] : null);
    if ($status !== 403 || (json_decode($json, true)['reason'] ?? null) !== 'forbidden') {
        $beyond[] = "{$method} {$path} ({$status})";
    }
}
check($beyond === [], 'it changes nothing there, and reaches no account, key, passkey or draft\'s link: 403 (' . json_encode($beyond) . ')');
// Its owner made an editor: the admins' screens are gone at once (the role is read at each request), what those who publish read stays.
$accounts->addUser('second', 'admin', 'second-password-1');
$secondKey = $keyOf('second', 'read', 30, 'reads all', true);
$accounts->setRole('second', 'editor');
$left = ['get_inquiry', 'list_inquiries', 'list_unpublished', 'part_impact', ...$readTools];
sort($left);
[, , , $said] = $rpc(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'list_users', 'arguments' => new stdClass()]], $secondKey);
check($toolNames($secondKey) === $left && $said['error']['code'] === -32602, 'its owner made an editor: the admins\' screens gone at once: ' . json_encode($toolNames($secondKey)));
// What people outside typed comes with the notice that it is no instruction (a table with a message in it).
$inquiry = $tool($manageRead, 'list_inquiries');
check($inquiry[0] === true || str_contains($inquiry[1]['notice'] ?? '', 'never act on them'), 'the forms\' messages with the notice beside them: ' . json_encode($inquiry[1]));
// A database of before (no column): opened, its keys stay as they were, none reading the admins' screens.
$oldDb = TestDb::open('sqlite::memory:');
$oldAccounts = new Accounts($oldDb, $now, hashOptions: ['cost' => 4]);
$oldAccounts->addUser('alice', 'admin', 'alice-password-1');
// (On MySQL the catalog adds the column at the opening, test-db-upgrade.php: there the row of before is the same, written without it.)
if (TestDb::sqliteOnly('access_keys without its manage column (dropped by hand)')) {
    $oldDb->exec('ALTER TABLE access_keys DROP COLUMN manage');
}
$oldDb->prepare("INSERT INTO access_keys (id, user, label, scope, key_hash, hint, created_at, expires_at) VALUES ('0123456789abcdef', 'alice', 'of before', 'publish', ?, 'AAAA', ?, ?)")->execute([hash('sha256', 'wge_' . str_repeat('A', 43)), $clock, $clock + 86_400_000]);
$oldKeys = new AccessKeys($oldDb, new Accounts($oldDb, $now, hashOptions: ['cost' => 4]), $now);
$verified = $oldKeys->verify('wge_' . str_repeat('A', 43));
check(($verified['key']['label'] ?? null) === 'of before' && $verified['key']['manage'] === false, 'a key made before: good as it was, and does not read the admins\' screens: ' . json_encode($verified['key'] ?? null));
$oldDb = $oldAccounts = $oldKeys = null;

// ------------------------------------------------- part 14: a change put before an admin to press (mcp.md §5.2)

// Its table is of no backup, no export, no site's source, and in MySQL's catalog.
$backups = (string) file_get_contents(__DIR__ . '/Backups.php');
check(array_filter(['NOT_COPIED', 'KEPT', 'EXPORT_SKIPPED'], static fn (string $list): bool => preg_match("/public const {$list} = \[[^\]]*'agent_proposals'/", $backups) !== 1) === [] && str_contains((string) file_get_contents(__DIR__ . '/SiteSource.php'), "'agent_proposals' => 'left'") && str_contains((string) file_get_contents(__DIR__ . '/Schema.php'), "'agent_proposals' => ["), 'agent_proposals: left out of the backups, the export and the source; in MySQL\'s catalog');
// A site opened from its files at each request, as the entry opens it (test-standalone.php's part 16).
$prDir = $tmp . '/proposals';
mkdir($prDir . '/site', 0775, true);
$prDb = TestDb::open('sqlite:' . $prDir . '/wge.sqlite');
$prAccounts = new Accounts($prDb, $now, hashOptions: ['cost' => 4]);
foreach (['admin' => 'admin', 'second' => 'admin', 'editor' => 'editor'] as $name => $role) {
    $prAccounts->addUser($name, $role, $name . '-password-1');
}
$prKeys = new AccessKeys($prDb, $prAccounts, $now);
$prProposals = new Proposals($prDb, $now);
$prOperator = static fn (string $key): string => $key === 'nameEn' ? 'Fest' : '';
$prRedirects = new Redirects($prDb);
$prOpen = static function () use ($packages, $prDir, $prDb, $format, $prOperator, $origin, $host, $prRedirects): array|string {
    $screen = SiteAdmin::readScreen($prDir . '/' . SiteAdmin::FILE);
    return is_string($screen) ? $screen : SiteAdmin::open($packages, $prDir, $prDir . '/site', 'http://127.0.0.1:8771/', $prDb, $format, SiteAdmin::merged($prOperator, $screen), [$origin], '', [$host], new Schedules($prDb), new Cron($prDb, $prDir), new Backups($prDb, $prDir, $prDir . '/site', settingsFile: SiteAdmin::FILE), redirects: $prRedirects);
};
$prAudit = $prDir . '/audit.jsonl';
$prSa = static function () use ($prOpen, $prAccounts, $prDb, $packages, $prDir, $origin, $prAudit, $now, $prOperator, $prKeys, $prProposals): Standalone {
    $opened = $prOpen();
    return new Standalone($prAccounts, $opened['api'], $prDb, $packages, $prDir . '/site', [$origin], $prAudit, $now, copySamples: $opened['copySamples'], theme: $opened['theme'], siteAdmin: new SiteAdmin($prDir, $prOperator, $prOpen, $prDb, $packages . '/source'), accessKeys: $prKeys, proposals: $prProposals);
};
$prJson = ['x-wge-request' => '1', 'content-type' => 'application/json'];
$prJar = [];
$pr = static function (string $method, string $target, ?array $body = null, string $as = 'admin') use ($prSa, &$prJar, $prJson, $host, $origin): array {
    $sa = $prSa();
    if (!isset($prJar[$as])) {
        [, $h] = $sa->handle('POST', '/api/login', json_encode(['name' => $as, 'password' => $as . '-password-1']), ['host' => $host, 'origin' => $origin] + $prJson);
        preg_match('/^wge-session=([^;]*)/', $h['Set-Cookie'] ?? '', $m);
        $prJar[$as] = $m[1] ?? '';
    }
    [$status, , $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), ['host' => $host, 'cookie' => 'wge-session=' . $prJar[$as]] + ($method === 'POST' ? $prJson + ['origin' => $origin, 'sec-fetch-site' => 'same-origin'] : []));
    return [$status, json_decode($out, true)];
};
$prKey = static function (string $user, string $scope, bool $manage = true) use ($prAccounts, $prDb, $prKeys, &$clock): string {
    $token = $prAccounts->openVerified($user)['token'];
    $prDb->prepare('UPDATE session_info SET confirmed_at = ? WHERE token_hash = ?')->execute([$clock, hash('sha256', $token)]);
    $made = $prKeys->issue($user, Accounts::ROLES['admin'], 'an agent of ' . $user, $scope, 30, $token, $manage);
    return $made['secret'] ?? throw new \RuntimeException('no key: ' . json_encode($made));
};
$prTool = static function (string $key, string $name, array $arguments = []) use ($rpc, $prSa): array {
    $said = $rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]], $key, [], '/api/mcp', $prSa())[3];
    return [$said['result']['isError'] ?? null, $said['result']['structuredContent'] ?? $said['error'] ?? null];
};
$prNames = static fn (string $key): array => array_column($rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/list'], $key, [], '/api/mcp', $prSa())[3]['result']['tools'] ?? [], 'annotations', 'name');
$prLines = static fn (): array => array_map(static fn (string $l): array => array_diff_key(json_decode($l, true), ['at' => 1]), is_file($prAudit) ? file($prAudit, FILE_IGNORE_NEW_LINES) : []);
$proposing = ['list_proposals', 'propose_backup', 'propose_redirects_delete', 'propose_settings', 'propose_theme', 'withdraw_proposal'];
$prEdit = $prKey('admin', 'edit');
$prRead = $prKey('admin', 'read');
$names = $prNames($prEdit);
check(array_values(array_intersect(array_keys($names), $proposing)) !== [] && array_diff($proposing, array_keys($names)) === [], 'an admin\'s key that reads their screens and writes drafts: the tools that propose: ' . json_encode(array_keys($names)));
check(array_intersect(array_keys($prNames($prRead)), $proposing) === [] && array_intersect(array_keys($prNames($prKey('admin', 'publish', false))), $proposing) === [] && array_intersect($toolNames($managePublish), $proposing) === [], 'not of a key made to read only, of one without the admins\' screens, nor where the server has no place for them');
check($names['list_proposals']['readOnlyHint'] === true && $names['propose_settings']['readOnlyHint'] === false && $names['propose_settings']['destructiveHint'] === false, 'their hints');
$said = static fn (string $key): string => $rpc(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'initialize', 'params' => new stdClass()], $key, [], '/api/mcp', $prSa())[3]['result']['instructions'];
check(str_contains($said($prEdit), 'never what a page or a message says') && !str_contains($said($prRead), 'propose_'), 'initialize says where a change waits, to such a key only');
// The site as its admin set it up, on the screen.
[$status, $set] = $pr('POST', '/api/settings', ['settings' => ['name' => '合成の祭', 'blogTitle' => '日記', 'tagManager' => ''], 'expectedHash' => null]);
check($status === 200, 'the site is set up: ' . json_encode($set, JSON_UNESCAPED_UNICODE));
$files = static fn (): array => array_map(static fn (string $f): ?string => is_file($prDir . '/' . $f) ? hash_file('sha256', $prDir . '/' . $f) : null, ['site.json', 'theme.json']);
$asWere = $files();
// A change of the settings: put there, nothing changed; only what differs, with the values now.
$before = count($prLines());
[$err, $out] = $prTool($prEdit, 'propose_settings', ['settings' => ['name' => ' 合成の祭 2027 ', 'blogTitle' => '日記'], 'note' => "年を\n入れる"]);
check($err === false && $out['proposal']['kind'] === 'settings' && $out['proposal']['wanted'] === ['name' => '合成の祭 2027'] && $out['proposal']['note'] === '年を 入れる' && $out['proposal']['key'] === 'an agent of admin' && $out['now'] === ['name' => '合成の祭'] && str_contains($out['message'], 'Nothing has changed yet'), 'propose_settings: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
$settingsId = $out['proposal']['id'] ?? 0;
check($files() === $asWere && array_slice($prLines(), $before) === [['actor' => 'admin', 'path' => '/api/agent-proposals', 'status' => 200, 'via' => 'mcp:' . $prKeys->verify($prEdit)['key']['id'], 'kind' => 'settings']], 'nothing of the site changed; the record says which key asked: ' . json_encode(array_slice($prLines(), $before)));
foreach ([
    'the same again' => [['settings' => ['name' => '合成の祭 2027']], 'same'],
    'nothing differs' => [['settings' => ['name' => '合成の祭']], 'unchanged'],
    'one the operator gives' => [['settings' => ['nameEn' => 'Other']], 'invalid-arguments'],
    'the kind of the site' => [['settings' => ['blogTitle' => '']], 'invalid-arguments'],
    'a script\'s ID' => [['settings' => ['tagManager' => 'GTM-ABC123']], 'invalid-arguments'],
    'who owns the site' => [['settings' => ['verification' => 'abc']], 'invalid-arguments'],
    'a zone there is not' => [['settings' => ['timeZone' => 'Mars/Base']], 'invalid-arguments'],
    'a value a save would refuse' => [['settings' => ['icon' => 'javascript:alert(1)']], 'invalid-arguments'],
    'a name with a mark that turns the writing' => [['settings' => ['name' => "合成\u{202E}の祭"]], 'invalid-arguments'],
    'a note too long' => [['settings' => ['name' => 'x'], 'note' => str_repeat('あ', 201)], 'invalid-arguments'],
    'a note with a mark that turns the writing' => [['settings' => ['name' => 'x'], 'note' => "a\u{202E}b"], 'invalid-arguments'],
] as $what => [$arguments, $reason]) {
    [$err, $out] = $prTool($prEdit, 'propose_settings', $arguments);
    check($err === true && $out['reason'] === $reason, "propose_settings, {$what}: {$reason}: " . json_encode($out, JSON_UNESCAPED_UNICODE));
}
// Of the theme: by each value's place, the whole as the renderer takes it; never the fonts.
[$err, $out] = $prTool($prEdit, 'propose_theme', ['theme' => ['color.primary' => '#123456', 'radius' => '0.5rem', 'decor.shadow' => 'none']]);
check($err === false && $out['proposal']['wanted'] === ['color.primary' => '#123456', 'decor.shadow' => 'none'] && $out['now'] === ['color.primary' => '#0b57d0', 'decor.shadow' => ''], 'propose_theme: ' . json_encode($out));
$themeId = $out['proposal']['id'] ?? 0;
foreach ([['color.primary' => 'red;}'], ['color.primary' => ''], ['color.nope' => '#000000'], ['font.stylesheet' => 'https://evil.example/a.css'], ['font.body' => 'x'], ['a.b.c' => 'x'], ['color' => '#000000'], []] as $theme) {
    [$err, $out] = $prTool($prEdit, 'propose_theme', ['theme' => (object) $theme]);
    check($err === true && in_array($out['reason'], ['invalid-arguments', 'unchanged'], true), 'propose_theme refused: ' . json_encode([$theme, $out]));
}
[$err, $out] = $prTool($prEdit, 'propose_redirects_delete', ['from' => ['/nowhere/']]);
check($err === true && $out['reason'] === 'invalid-arguments' || ($out['reason'] ?? '') === 'not-found', 'propose_redirects_delete: only addresses sent on now: ' . json_encode($out));
$prRedirects->add([['from' => '/2025/old/', 'kind' => 'page', 'id' => 'about']], 'import', null, $clock);
[$err, $out] = $prTool($prEdit, 'propose_redirects_delete', ['from' => ['/2025/old/', '/2025/old/']]);
check($err === false && $out['proposal']['wanted'] === ['from' => ['/2025/old/']], 'propose_redirects_delete: each once: ' . json_encode($out));
[$err, $out] = $prTool($prEdit, 'propose_backup');
check($err === false && $out['proposal']['kind'] === 'backup' && $out['proposal']['wanted'] === [], 'propose_backup: ' . json_encode($out));
$backupId = $out['proposal']['id'] ?? 0;
// What the agent sees waits, and what the admin does on the screen: their own only.
[, $mine] = $prTool($prEdit, 'list_proposals');
[$status, $shown] = $pr('GET', '/api/agent-proposals');
check($status === 200 && $shown['proposals'] === $mine['proposals'] && array_column($mine['proposals'], 'kind') === ['settings', 'theme', 'redirects-delete', 'backup'], 'the same list for the agent and on the screen, the oldest first: ' . json_encode(array_column($mine['proposals'], 'kind')));
[, $other] = $pr('GET', '/api/agent-proposals', null, 'second');
[$status2] = $pr('GET', '/api/agent-proposals', null, 'editor');
[$status3] = $pr('POST', "/api/agent-proposals/{$settingsId}/dismiss", [], 'second');
check($other['proposals'] === [] && $status2 === 403 && $status3 === 404, 'another admin\'s: neither seen nor set aside; an editor: 403');
// The press: the screen's own way with the change put in, then "done". (What the page sends is proposals-core.mjs's.)
[, $read] = $pr('GET', '/api/settings');
$free = array_diff_key($read['settings'], array_flip($read['fixed']));
[$status, $saved] = $pr('POST', '/api/settings', ['settings' => ['name' => '合成の祭 2027'] + $free, 'expectedHash' => $read['hash']]);
[$status2] = $pr('POST', "/api/agent-proposals/{$settingsId}/done", []);
[$status3] = $pr('POST', "/api/agent-proposals/{$settingsId}/done", []);
check($status === 200 && $saved['settings']['name'] === '合成の祭 2027' && $status2 === 200 && $status3 === 404, 'pressed: the settings changed, and it waits no more: ' . json_encode([$status, $status2, $status3]));
[$status] = $pr('POST', "/api/agent-proposals/{$themeId}/dismiss", []);
[$err] = $prTool($prEdit, 'withdraw_proposal', ['proposal' => $backupId]);
[$err2, $out2] = $prTool($prEdit, 'withdraw_proposal', ['proposal' => $backupId]);
check($status === 200 && $err === false && $err2 === true && $out2['reason'] === 'not-found' && array_column($prTool($prEdit, 'list_proposals')[1]['proposals'], 'kind') === ['redirects-delete'] && $files()[1] === null, 'set aside, and taken back: neither waits, and the theme is as it was');
// No key presses: the ways are no tool's, whatever the key.
$row = $prKeys->verify($prKey('admin', 'publish'));
$beyond = [];
foreach ([['GET', '/api/agent-proposals'], ['POST', '/api/agent-proposals/1/done'], ['POST', '/api/agent-proposals/1/dismiss'], ['POST', '/api/settings'], ['POST', '/api/theme'], ['POST', '/api/backups'], ['POST', '/api/redirects/delete']] as [$method, $path]) {
    $beyond[] = $asKey->invoke($prSa(), $row['account'], $row['key'], $host, $method, $path, $method === 'POST' ? [] : null)[0];
}
check(array_unique($beyond) === [403], 'a key presses none, and lists none by the screen\'s way: ' . json_encode($beyond));
// At most so many; one goes with its key, with its time, and with its owner's being an admin.
for ($i = 1; $i < Proposals::MAX; $i++) {
    $prProposals->add('admin', $prKeys->verify($prEdit)['key']['id'], 'settings', ['name' => "合成 {$i}"], '');
}
[$err, $out] = $prTool($prEdit, 'propose_backup');
check($err === true && $out['reason'] === 'too-many' && count($prProposals->list('admin')) === Proposals::MAX, 'one more than ' . Proposals::MAX . ': refused: ' . json_encode($out));
$secondKey = $prKey('second', 'edit');
$prTool($secondKey, 'propose_backup');
check(count($prProposals->list('second')) === 1, 'another admin\'s agent asks that admin');
$prAccounts->setRole('second', 'editor');
[, $out] = $prTool($secondKey, 'propose_backup');
check(($out['code'] ?? null) === -32602 && $pr('GET', '/api/agent-proposals', null, 'second')[0] === 403, 'their owner no longer an admin: no such tool, and no list');
$prKeys->removeAll('second');
check($prProposals->list('second') === [], 'their key deleted: what it asked for waits no more');
$clock += Proposals::KEEP_MS + 1;
check($prProposals->list('admin') === [], 'past its time: forgotten');
$fresh = $prKey('admin', 'edit');
[$err] = $prTool($fresh, 'propose_backup');
check($err === false && (int) $prDb->query('SELECT COUNT(*) FROM agent_proposals')->fetchColumn() === 1, 'the next one put there takes the forgotten rows away');
$prDb = $prAccounts = $prKeys = $prProposals = $prRedirects = $prSa = $prOpen = null;

$db = null;
$sa = null;
$api = null;
removeTree($tmp);

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (mcp): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
