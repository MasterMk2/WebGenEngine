<?php
// Tests for invitations (Invitations.php, the invitations' rows of Standalone::ROUTES, Notices'
// invitation mail; docs/design/invites.md): an admin invites someone by e-mail; the link, opened,
// uses nothing; the person chooses a password with it, once, before it expires; where the second
// step is required they set it up before anything else; the inviter is told, and the audit says it.
// Usage: php packages/server/test-invites.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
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
require __DIR__ . '/Mail.php';
require __DIR__ . '/Notices.php';
require __DIR__ . '/Smtp.php';
require __DIR__ . '/Outbox.php';
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/Invitations.php';
require __DIR__ . '/Schedules.php';
require __DIR__ . '/Cron.php';
require __DIR__ . '/Backups.php';
require __DIR__ . '/Media.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/SiteSource.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Backups;
use WebGenEngine\Server\Invitations;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Notices;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Passkeys;
use WebGenEngine\Server\Schema;
use WebGenEngine\Server\SiteSource;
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

function words(string $header): string
{
    return (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?= ?/', static fn (array $m): string => (string) base64_decode($m[1], true), $header);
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

$dir = sys_get_temp_dir() . '/wge-test-invites-' . bin2hex(random_bytes(4));
mkdir($dir . '/site', 0775, true);
$phpLog = $dir . '/php.log';
ini_set('error_log', $phpLog);
$packages = dirname(__DIR__);
$format = SourceFormat::fromSchemaFile($packages . '/source/schema.json');
$renderer = Renderer::fromFiles($packages . '/source');
$clock = 1_800_000_000_000;
// $onClaim runs once, just before the invitation is taken in the user's write lock (the claim, a
// closure of Invitations'): what another request might do in between (the review of #262, low 1).
$onClaim = null;
$now = static function () use (&$clock, &$onClaim): int {
    if ($onClaim !== null) {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? '') === Invitations::class && str_contains($frame['function'], '{closure')) {
                $run = $onClaim;
                $onClaim = null;
                $run();
                break;
            }
        }
    }
    return $clock;
};
$origin = 'http://127.0.0.1:8770';
$db = PageStore::openDatabase('sqlite::memory:');
$accounts = new Accounts($db, $now, hashOptions: ['cost' => 4]);
// Test passwords only.
$pw = ['chief' => 'chief-password-1', 'boss' => 'admin-password-2', 'ed' => 'editor-password-1'];
foreach (['chief' => 'admin', 'boss' => 'admin', 'ed' => 'editor'] as $name => $role) {
    $accounts->addUser($name, $role, $pw[$name]);
}
$api = new Api($db, $dir . '/site', $format, $renderer, $now, hosts: ['127.0.0.1:8770']);
// What the server's mail would have taken: one recipient a message. $mailFails: the next are not taken.
$outbox = [];
$mailFails = false;
$mail = new Mail('noreply@example.com', '合成の祭', static function (string $to, string $subject, string $body) use (&$outbox, &$mailFails): bool {
    if ($mailFails) {
        return false;
    }
    $outbox[] = ['to' => $to, 'subject' => words($subject), 'body' => (string) base64_decode(str_replace("\r\n", '', $body), true)];
    return true;
});
$newMail = static function () use (&$outbox): array {
    $got = $outbox;
    $outbox = [];
    return $got;
};
$later = new Outbox();
$audit = $dir . '/audit.jsonl';
// $required: a site where the second step is required (the invited person sets it up first).
// Answers [the site's Standalone, its Invitations].
$make = static function (bool $required, ?Mail $with = null, array $limits = []) use ($db, $accounts, $api, $packages, $dir, $origin, $now, $mail, $later, $audit): array {
    $notices = new Notices($db, $with ?? $mail, '合成の祭', $origin, 'Asia/Tokyo', $now, $limits, outbox: $later);
    $invitations = new Invitations($db, $accounts, $notices, $origin, $required, $now);
    return [new Standalone($accounts, $api, $db, $packages, $dir . '/site', [$origin], $audit, $now, copySamples: false, secondFactorRequired: $required, notices: $notices, passkeys: new Passkeys($db, $accounts, $now), invitations: $invitations), $invitations];
};
[$sa] = $make(false);
// Each browser's cookies (session and mark), by its name.
$jar = [];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null, ?Standalone $via = null) use (&$sa, &$jar, $later): array {
    $h = ['host' => '127.0.0.1:8770', 'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36'] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'http://127.0.0.1:8770'] : []);
    $cookies = [];
    foreach (['session', 'device'] as $kind) {
        if ($as !== null && isset($jar[$as][$kind])) {
            $cookies[] = "wge-{$kind}=" . $jar[$as][$kind];
        }
    }
    if ($cookies !== []) {
        $h['cookie'] = implode('; ', $cookies);
    }
    [$status, $headers, $out] = ($via ?? $sa)->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    $later->run();
    foreach ((array) ($headers['Set-Cookie'] ?? []) as $c) {
        if ($as !== null && preg_match('/^wge-(session|device)=([^;]*)/', $c, $m) === 1) {
            if ($m[2] === '') {
                unset($jar[$as][$m[1]]);
            } else {
                $jar[$as][$m[1]] = $m[2];
            }
        }
    }
    return [$status, $headers, is_string($out) ? (json_decode($out, true) ?? $out) : $out];
};
$login = static fn (string $name): array => $req('POST', '/api/login', ['name' => $name, 'password' => $pw[$name]], $name);
$reauth = static fn (string $name): array => $req('POST', '/api/account/reauth', ['password' => $pw[$name]], $name);
$tables = static fn (): array => $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$auditLines = static function () use ($audit): array {
    $lines = is_file($audit) ? array_map(static fn (string $l): array => json_decode($l, true), file($audit, FILE_IGNORE_NEW_LINES)) : [];
    @unlink($audit);
    return $lines;
};
$tokenIn = static fn (array $message): ?string => preg_match('#/editor/invite\.html\#t=([A-Za-z0-9_-]{43})#', $message['body'] ?? '', $m) === 1 ? $m[1] : null;
$row = static function (string $name) use ($db): ?array {
    $q = $db->prepare('SELECT * FROM invitations WHERE name = ?');
    $q->execute([$name]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};

// ------------------------------------------------- part 1: the admins' ways (invites.md §4)

$login('chief');
$login('ed');
[$status, , $body] = $req('GET', '/api/invites', null, 'chief');
check($status === 200 && $body['invites'] === [] && $body['hours'] === 168 && $body['mail']['ready'] === true && !in_array('invitations', $tables(), true), 'the list, empty: links work 7 days; no table is made by looking');
[$status, , $body] = $req('GET', '/api/invites', null, 'ed');
check($status === 403 && $body['need'] === 'admin', 'editors may not see invitations');
[$status] = $req('GET', '/api/invites');
check($status === 401, 'nor anyone signed out');
[$status, , $body] = $req('POST', '/api/invites', ['name' => 'hanako', 'role' => 'writer', 'address' => 'hanako@example.jp'], 'chief');
check($status === 403 && $body['reason'] === 'reauth' && $newMail() === [] && !in_array('invitations', $tables(), true), 'inviting is weighty: the admin confirms who they are first (standalone.md §10.6); nothing made or sent');
$auditLines();
$reauth('chief');
[$status, , $body] = $req('POST', '/api/invites', ['name' => ' Hanako ', 'role' => 'writer', 'address' => ' hanako@example.jp '], 'chief');
$sent = $newMail();
$token = $tokenIn($sent[0] ?? []);
check($status === 200 && $body['sent'] === true && !isset($body['link']) && $body['invite']['name'] === 'hanako' && $body['invite']['state'] === 'pending' && $body['invite']['until'] === $clock + Invitations::TTL_MS && $body['invite']['address'] === 'hanako@example.jp', 'invited: sent, no link in the answer, seven days from now (' . json_encode($body) . ')');
check(count($sent) === 1 && $sent[0]['to'] === 'hanako@example.jp' && $sent[0]['subject'] === '【合成の祭】編集画面への招待' && $token !== null, 'one message to the address, its subject fixed words and the site\'s name');
check(str_contains($sent[0]['body'], '管理者（chief）から招待されました') && str_contains($sent[0]['body'], "ユーザー名：hanako\n役割：書き手") && str_contains($sent[0]['body'], "{$origin}/editor/invite.html#t={$token}") && !str_contains($sent[0]['body'], '2 段階認証が必須') && str_contains($sent[0]['body'], 'パスワードを設定しない限り、アカウントは作られません'), 'the message: who invited, the name and role, the link after "#", what to do if unexpected');
$r = $row('hanako');
check($r !== null && $r['token_hash'] === hash('sha256', (string) $token) && !in_array((string) $token, array_map('strval', $r), true) && $r['mail'] === 'sent' && $r['invited_by'] === 'chief', 'only the token\'s SHA-256 is kept');
check($accounts->users() !== [] && !in_array('hanako', array_column($accounts->users(), 'name'), true), 'someone invited is not a user until they accept');
$line = array_values(array_filter($auditLines(), static fn (array $l): bool => $l['path'] === '/api/invites'))[0] ?? [];
check(($line['actor'] ?? '') === 'chief' && ($line['path'] ?? '') === '/api/invites' && ($line['status'] ?? 0) === 200 && ($line['invite'] ?? '') === 'hanako' && ($line['role'] ?? '') === 'writer' && ($line['sent'] ?? null) === true && !str_contains(json_encode($line), 'example.jp') && !str_contains(json_encode($line), (string) $token), 'the audit: who invited whom, as what, whether it was sent; never the address nor the token (' . json_encode($line) . ')');
foreach ([
    'a name in use' => [['name' => 'ed', 'role' => 'writer', 'address' => 'x@example.jp'], 409, 'exists'],
    'a name invited already' => [['name' => 'hanako', 'role' => 'editor', 'address' => 'y@example.jp'], 409, 'invited'],
    'a name not as names are' => [['name' => 'Hana ko', 'role' => 'writer', 'address' => 'x@example.jp'], 422, 'invalid-name'],
    'a role not one of three' => [['name' => 'taro', 'role' => "owner\u{202E}" . str_repeat('x', 2000), 'address' => 'x@example.jp'], 422, 'invalid-role'],
    'an address not as addresses are' => [['name' => 'taro', 'role' => 'writer', 'address' => "x@example.jp\r\nBcc: z@example.jp"], 422, 'notice-invalid'],
    'an address of two' => [['name' => 'taro', 'role' => 'writer', 'address' => 'x@example.jp, z@example.jp'], 422, 'notice-invalid'],
    'no address' => [['name' => 'taro', 'role' => 'writer'], 400, 'bad-request'],
    'a name not a string' => [['name' => ['taro'], 'role' => 'writer', 'address' => 'x@example.jp'], 400, 'bad-request'],
] as $what => [$input, $want, $reason]) {
    [$status, , $body] = $req('POST', '/api/invites', $input, 'chief');
    check($status === $want && ($body['reason'] ?? '') === $reason && str_ends_with((string) ($body['message'] ?? '。'), '。') && $newMail() === [], "refused: {$what} ({$status} " . json_encode($body) . ')');
}
$refusedRoles = array_values(array_filter($auditLines(), static fn (array $l): bool => $l['path'] === '/api/invites' && $l['status'] === 422 && ($l['invite'] ?? '') === 'taro'));
check(count($refusedRoles) === 3 && !isset($refusedRoles[0]['role']) && !str_contains(json_encode($refusedRoles), 'xxxx'), 'a role refused is not written into the audit, only roles that are (the review of #262, info 1): ' . json_encode(array_map(static fn (array $l): array => array_diff_key($l, ['at' => 1]), $refusedRoles)));
[$status, , $body] = $req('POST', '/api/users', ['name' => 'hanako', 'role' => 'writer', 'password' => 'another-password-1'], 'chief');
check($status === 409 && $body['reason'] === 'invited' && !in_array('hanako', array_column($accounts->users(), 'name'), true), 'the name of someone invited is not taken by adding a user with a password');
[$status, , $body] = $req('GET', '/api/invites', null, 'chief');
check($status === 200 && count($body['invites']) === 1 && $body['invites'][0]['state'] === 'pending' && $body['invites'][0]['sends'] === 1 && !str_contains(json_encode($body), (string) $token) && !str_contains(json_encode($body), hash('sha256', (string) $token)), 'the list: waiting, sent once; neither the token nor its hash');

// ------------------------------------------------- part 2: the link opened uses nothing (invites.md §3.2)

$auditLines();

[$status, $headers, $page] = $req('GET', '/editor/invite.html');
check($status === 200 && str_contains((string) $page, 'invite.mjs') && ($headers['Referrer-Policy'] ?? '') === 'no-referrer' && ($headers['X-Robots-Tag'] ?? '') === 'noindex, nofollow' && ($headers['X-Frame-Options'] ?? '') === 'DENY' && str_contains($headers['Content-Security-Policy'] ?? '', "frame-ancestors 'none'") && ($headers['Cache-Control'] ?? '') === 'no-store, private', 'the page: no referrer, not indexed, not framed, not kept');
[$status, $headers] = $req('GET', '/editor/login.html');
check($status === 200 && !isset($headers['X-Robots-Tag']) && ($headers['Referrer-Policy'] ?? '') === 'same-origin', 'the other pages\' headers are as they were');
[$status, $headers, $body] = $req('POST', '/api/invites/check', ['token' => $token]);
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'name' => 'hanako', 'role' => 'writer', 'until' => $clock + Invitations::TTL_MS, 'secondFactor' => 'optional'] && ($headers['Referrer-Policy'] ?? '') === 'no-referrer', 'checked: who and as what, until when; the second step optional here');
[$status] = $req('POST', '/api/invites/check', ['token' => $token]);
[$status2] = $req('POST', '/api/invites/check', ['token' => $token], 'chief');
check($status === 200 && $status2 === 200 && $row('hanako')['state'] === 'pending' && $auditLines() === [], 'checking again: still waiting (checking uses nothing, and is not in the audit, not even under someone signed in in that browser)');
$attempts = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM login_attempts WHERE name = '#invite'")->fetchColumn();
foreach (['a token no one has' => str_repeat('A', 43), 'one of another form' => 'short', 'not a string' => ['x'], 'none' => null] as $what => $t) {
    [$status, , $body] = $req('POST', '/api/invites/check', $t === null ? [] : ['token' => $t]);
    check($status === 404 && $body['reason'] === 'invite-invalid', "check refused: {$what} ({$status})");
}
check($attempts() === 4, 'each wrong token is counted as a failed sign-in, under a key no name can be (' . $attempts() . ')');
// More than a name's five: the right token still works (no one shuts everyone out with five tries).
[$status] = $req('POST', '/api/invites/check', ['token' => str_repeat('B', 43)]);
[$status2] = $req('POST', '/api/invites/check', ['token' => str_repeat('C', 43)]);
[$status3] = $req('POST', '/api/invites/check', ['token' => $token]);
check($status === 404 && $status2 === 404 && $status3 === 200, 'six wrong tokens do not stop the right one: there is no per-name limit on tokens (invites.md §3.4)');

// ------------------------------------------------- part 3: accepting (invites.md §3.3)

[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $token, 'password' => 'short'], 'hanako-pc');
check($status === 422 && $body['reason'] === 'password-short' && $row('hanako')['state'] === 'pending' && !isset($jar['hanako-pc']), 'a password too short: refused, the invitation still waiting, no session');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $token, 'password' => "two\nlines-password"], 'hanako-pc');
check($status === 422 && $body['reason'] === 'password-chars', 'a password with a line end: refused');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $token], 'hanako-pc');
check($status === 400 && $body['reason'] === 'bad-request', 'no password: a bad request');
// The inviter has an address confirmed, to be told.
$db->exec("CREATE TABLE IF NOT EXISTS user_mail ( user TEXT PRIMARY KEY REFERENCES users(name) ON DELETE CASCADE, address TEXT, confirmed_at INTEGER, pending TEXT, code_hash TEXT, pending_at INTEGER, tries INTEGER NOT NULL DEFAULT 0, login INTEGER NOT NULL DEFAULT 1, review INTEGER NOT NULL DEFAULT 1, changed_at INTEGER NOT NULL )");
$db->prepare('INSERT INTO user_mail (user, address, confirmed_at, changed_at) VALUES (?, ?, 1, 1)')->execute(['chief', 'chief@example.jp']);
// Someone else signed in in this browser: their session ends, as at signing in, and is not the actor.
$req('POST', '/api/login', ['name' => 'ed', 'password' => $pw['ed']], 'hanako-pc');
$edToken = (string) ($jar['hanako-pc']['session'] ?? '');
[$status, $headers, $body] = $req('POST', '/api/invites/accept', ['token' => $token, 'password' => 'hanako-password-1'], 'hanako-pc');
check($edToken !== '' && $accounts->session($edToken) === null && $jar['hanako-pc']['session'] !== $edToken, 'the session the browser brought (someone else\'s) ends');
check($status === 200 && $body['account'] === ['name' => 'hanako', 'role' => 'writer', 'can' => ['edit']] && isset($jar['hanako-pc']['session']) && strlen($jar['hanako-pc']['session']) === 43 && ($headers['Referrer-Policy'] ?? '') === 'no-referrer', 'accepted: the account, and a session for it (' . json_encode($body) . ')');
$users = array_column($accounts->users(), null, 'name');
check(($users['hanako']['role'] ?? '') === 'writer' && $users['hanako']['secondFactor'] === false && $accounts->signIn('hanako', 'hanako-password-1')['ok'] === true, 'the user is made with the password they chose, and signs in with it');
$r = $row('hanako');
check($r['state'] === 'accepted' && $r['token_hash'] === null && $r['accepted_at'] === $clock, 'the invitation is accepted, its token\'s hash gone');
[$status, , $body] = $req('GET', '/api/ping', null, 'hanako-pc');
check($status === 200 && ($body['account']['name'] ?? '') === 'hanako', 'the session works (optional second step: the editor at once)');
$mailRow = $db->query("SELECT address, confirmed_at, login, review FROM user_mail WHERE user = 'hanako'")->fetch(PDO::FETCH_ASSOC);
check($mailRow !== false && $mailRow['address'] === 'hanako@example.jp' && (int) $mailRow['confirmed_at'] === $clock && (int) $mailRow['login'] === 1 && (int) $mailRow['review'] === 1, 'the invitation\'s address is their notices\' address, confirmed (the owner\'s decision)');
check(isset($jar['hanako-pc']['device']) && (int) $db->query("SELECT COUNT(*) FROM login_devices WHERE user = 'hanako'")->fetchColumn() === 1, 'and this browser one known: the next sign-in from it is not "new"');
check(!$accounts->passedSecond((string) $jar['hanako-pc']['session']), 'the session is one of the password only (never marked as having passed the second step)');
check($db->query("SELECT session FROM login_devices WHERE user = 'hanako'")->fetchColumn() === hash('sha256', (string) $jar['hanako-pc']['session']), 'the browser known is tied to that session: ending it alone forgets the browser (the review of #262, low 3; mail.md §13.1)');
$told = $newMail();
check(count($told) === 1 && $told[0]['to'] === 'chief@example.jp' && $told[0]['subject'] === '【合成の祭】招待が受け入れられました' && str_contains($told[0]['body'], 'ユーザー名：hanako') && str_contains($told[0]['body'], '役割：書き手') && str_contains($told[0]['body'], '無効にしてください'), 'the inviter is told, after the answer (' . json_encode($told) . ')');
[$status] = $req('POST', '/api/login', ['name' => 'hanako', 'password' => 'hanako-password-1'], 'hanako-pc');
check($status === 200 && $newMail() === [], 'signing in again from the same browser: no "new browser" notice');
$line = array_values(array_filter($auditLines(), static fn (array $l): bool => $l['path'] === '/api/invites/accept'));
check(count($line) === 3 && $line[2]['actor'] === 'hanako' && $line[2]['status'] === 200 && $line[2]['invitedBy'] === 'chief' && $line[2]['role'] === 'writer' && $line[2]['invite'] === 'hanako' && !str_contains(json_encode($line), (string) $token), 'the audit: who accepted whose invitation, as what; refused tries without a name; not the bad request (' . json_encode($line) . ')');
check($line[0]['actor'] === '' && $line[0]['status'] === 422 && !isset($line[0]['invite']), 'a refused acceptance is in the audit without a name, as a failed sign-in (never someone else signed in in that browser)');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $token, 'password' => 'another-password-1'], 'other-pc');
check($status === 404 && $body['reason'] === 'invite-invalid' && !isset($jar['other-pc']), 'the link works once: used, it is no one\'s');
[$status, , $body] = $req('POST', '/api/invites/check', ['token' => $token]);
check($status === 404 && $body['reason'] === 'invite-invalid', 'and checking it says so');
[$status, , $body] = $req('GET', '/api/invites', null, 'chief');
check($body['invites'][0]['state'] === 'accepted' && $body['invites'][0]['acceptedAt'] === $clock, 'the list: accepted, and when');
[$status, , $body] = $req('POST', '/api/invites/hanako/resend', null, 'chief');
check($status === 404 && $body['reason'] === 'no-invite', 'an accepted invitation is not sent again');

// ------------------------------------------------- part 4: where the second step is required (standalone.md §10.3)

[$saReq, $reqInvites] = $make(true);
// Made by an admin through Invitations itself: chief has no second step, so this site's gate would stop them.
[$status] = $reqInvites->invite('chief', 'jiro', 'editor', 'jiro@example.jp');
$sent = $newMail();
$jiro = $tokenIn($sent[0] ?? []);
check($jiro !== null && str_contains($sent[0]['body'], 'このサイトでは、2 段階認証が必須です'), 'the message says the second step is required');
[$status, , $body] = $req('POST', '/api/invites/check', ['token' => $jiro], null, $saReq);
check($status === 200 && $body['secondFactor'] === 'required', 'and the check says so');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $jiro, 'password' => 'jiro-password-1'], 'jiro-pc', $saReq);
check($status === 200 && $body['enroll'] === true, 'accepted: the answer says the second step comes first');
[$status, , $body] = $req('GET', '/api/ping', null, 'jiro-pc', $saReq);
check($status === 403 && $body['reason'] === 'enroll', 'the session is one of the password only: until the second step is set up, nothing but that');
[$status] = $req('GET', '/api/pages', null, 'jiro-pc', $saReq);
[$status2] = $req('GET', '/api/account', null, 'jiro-pc', $saReq);
check($status === 403 && $status2 === 200, 'the pages refused; one\'s own account open');
// A passkey for the session the link opened: refused, whatever the password (on a host passkeys take).
$begun = (new Passkeys($db, $accounts, $now))->answer('POST', '/api/account/passkeys/begin', (string) json_encode(['name' => 'phone', 'password' => 'jiro-password-1']), ['name' => 'jiro'], (string) $jar['jiro-pc']['session'], 'http://localhost:8770', [], '');
check($begun['status'] === 409 && ($begun['body']['reason'] ?? '') === 'passkey-needs-second-factor', 'the link alone adds no passkey: passkeys come after the second step (passkey.md §2.1): ' . json_encode($begun));
$newMail();
$auditLines();

// ------------------------------------------------- part 5: expired, sent again, taken back

$req('POST', '/api/invites', ['name' => 'saburo', 'role' => 'writer', 'address' => 'saburo@example.jp'], 'chief');
$first = $tokenIn($newMail()[0] ?? []);
$clock += Invitations::TTL_MS;
// Everyone's sessions are over by then: signing in again.
$login('ed');
[$status, , $body] = $req('POST', '/api/invites/check', ['token' => $first]);
check($status === 410 && $body['reason'] === 'invite-expired' && str_contains($body['message'], '再送信を依頼'), 'seven days later: expired, ask for it to be sent again');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $first, 'password' => 'saburo-password-1'], 'saburo-pc');
check($status === 410 && !in_array('saburo', array_column($accounts->users(), 'name'), true), 'and it cannot be accepted');
$login('boss');
[$status, , $body] = $req('GET', '/api/invites', null, 'boss');
$listed = array_column($body['invites'], null, 'name');
check(($listed['saburo']['state'] ?? '') === 'expired', 'the list says it expired');
[$status, , $body] = $req('POST', '/api/invites/saburo/resend', null, 'boss');
check($status === 403 && $body['reason'] === 'reauth', 'sending again is weighty too');
$reauth('boss');
[$status, , $body] = $req('POST', '/api/invites/saburo/resend', null, 'boss');
$second = $tokenIn($newMail()[0] ?? []);
check($status === 200 && $body['sent'] === true && $body['invite']['state'] === 'pending' && $body['invite']['sends'] === 2 && $body['invite']['invitedBy'] === 'boss' && $body['invite']['until'] === $clock + Invitations::TTL_MS && $second !== null && $second !== $first, 'sent again: a new link, seven days from now; the admin who sent it is the one told');
[$status] = $req('POST', '/api/invites/check', ['token' => $first]);
[$status2] = $req('POST', '/api/invites/check', ['token' => $second]);
check($status === 404 && $status2 === 200, 'the old link works no more; the new one does');
[$status, , $body] = $req('POST', '/api/invites/saburo/revoke', null, 'ed');
check($status === 403, 'editors may not take an invitation back');
[$status, , $body] = $req('POST', '/api/invites/saburo/revoke', null, 'boss');
check($status === 200 && $row('saburo') === null, 'taken back: its row goes');
[$status] = $req('POST', '/api/invites/check', ['token' => $second]);
[$status2, , $body] = $req('POST', '/api/invites/saburo/revoke', null, 'boss');
check($status === 404 && $status2 === 404 && $body['reason'] === 'no-invite', 'its link works no more; taking it back again finds nothing');
$lines = $auditLines();
$paths = array_map(static fn (array $l): string => $l['path'] . ' ' . $l['status'], array_filter($lines, static fn (array $l): bool => str_starts_with($l['path'], '/api/invites/saburo')));
check(in_array('/api/invites/saburo/resend 200', $paths, true) && in_array('/api/invites/saburo/revoke 200', $paths, true), 'sent again and taken back are in the audit (' . json_encode(array_values($paths)) . ')');

// ------------------------------------------------- part 6: when the mail cannot be sent (invites.md §3.5)

$mailFails = true;
[$status, , $body] = $req('POST', '/api/invites', ['name' => 'shiro', 'role' => 'writer', 'address' => 'shiro@example.jp'], 'boss');
$mailFails = false;
$link = (string) ($body['link'] ?? '');
check($status === 200 && $body['sent'] === false && $body['reason'] === 'mail-failed' && preg_match('#^http://127\.0\.0\.1:8770/editor/invite\.html\#t=([A-Za-z0-9_-]{43})$#D', $link, $m) === 1, 'not sent: why, and the link, in this answer only (' . json_encode($body) . ')');
[$status] = $req('POST', '/api/invites/check', ['token' => $m[1] ?? '']);
check($status === 200 && $row('shiro')['mail'] === 'mail-failed', 'the link shown works; the list says it was not sent');
[$status, , $body] = $req('GET', '/api/invites', null, 'boss');
check(!str_contains(json_encode($body), $m[1] ?? 'none'), 'the link is never in the list (only its hash is kept)');
$line = array_values(array_filter($auditLines(), static fn (array $l): bool => ($l['invite'] ?? '') === 'shiro'));
check(($line[0]['sent'] ?? null) === false && !str_contains(json_encode($line), $m[1] ?? 'none'), 'the audit says it was not sent, without the link');
// Accepted with the link handed over: no mail ever reached the address, so it is no address confirmed
// (the review of #262, middle 1): the person gives one on the account page, confirmed by its code.
[$status] = $req('POST', '/api/invites/accept', ['token' => $m[1] ?? '', 'password' => 'shiro-password-1'], 'shiro-pc');
check($status === 200 && $db->query("SELECT COUNT(*) FROM user_mail WHERE user = 'shiro' AND address IS NOT NULL")->fetchColumn() === 0 && !isset($jar['shiro-pc']['device']), 'accepted with a link handed over (not sent): the address is not made theirs, no browser known (' . $status . ')');
$newMail();
// A server that cannot send at all (no sender's address): the same, before anything is tried.
[$saNoMail] = $make(false, new Mail(null, '合成の祭', static fn (): bool => true));
[$status, , $body] = $req('POST', '/api/invites', ['name' => 'goro', 'role' => 'writer', 'address' => 'goro@example.jp'], 'boss', $saNoMail);
check($status === 200 && $body['sent'] === false && $body['reason'] === 'not-ready' && str_contains($body['link'] ?? '', '#t='), 'a server that cannot send: the link to hand over');
// The hour's limit (20 a site; 3 here): refused before anything is made.
// An hour later (the earlier ones out of it), the admin confirming who they are again.
$clock += 3_600_001;
$login('boss');
$reauth('boss');
[$saLimited] = $make(false, null, ['invite' => 3]);
$results = [];
foreach (['a1', 'a2', 'a3', 'a4'] as $n) {
    [$status, , $body] = $req('POST', '/api/invites', ['name' => $n, 'role' => 'writer', 'address' => "{$n}@example.jp"], 'boss', $saLimited);
    $results[] = $status . ($body['reason'] ?? '');
}
check(array_slice($results, 0, 3) === ['200', '200', '200'] && $results[3] === '429invite-limit' && $row('a4') === null && str_contains($body['message'], '1 時間に 3 通まで'), 'the hour\'s invitations: past the limit, refused, nothing made (' . json_encode($results) . ')');
$newMail();
$auditLines();

// ------------------------------------------------- part 7: two at once, one goes through

$req('POST', '/api/invites', ['name' => 'rokuro', 'role' => 'writer', 'address' => 'rokuro@example.jp'], 'boss');
$rokuro = $tokenIn($newMail()[0] ?? []);
$claimed = 0;
$made = $accounts->addInvited('rokuro', 'writer', 'rokuro-password-1', static function () use (&$claimed): bool {
    $claimed++;
    return false;
});
check($made === ['ok' => false, 'reason' => 'invite-invalid'] && $claimed === 1 && !in_array('rokuro', array_column($accounts->users(), 'name'), true), 'an invitation taken meanwhile: no user is made');
// The name taken meanwhile (made with a password by another admin between check and accept).
$accounts->addUser('rokuro', 'admin', 'admin-password-9');
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $rokuro, 'password' => 'rokuro-password-1'], 'rokuro-pc');
check($status === 409 && $body['reason'] === 'exists' && $row('rokuro')['state'] === 'pending' && array_column($accounts->users(), 'role', 'name')['rokuro'] === 'admin', 'a name made a user meanwhile: the acceptance is refused, the user as made');
$auditLines();

// ------------------------------------------------- part 8: the limit on tries (invites.md §3.4)

$tight = new Accounts($db, $now, hashOptions: ['cost' => 4], sourceLimit: 3, source: '198.51.100.7');
$tightInvites = new Invitations($db, $tight, null, $origin, false, $now);
$codes = [];
for ($i = 0; $i < 4; $i++) {
    $codes[] = $tightInvites->check(str_repeat('Z', 43))[0];
}
check($codes === [404, 404, 404, 429], 'wrong tokens from one source: refused once past its limit (' . json_encode($codes) . ')');

// ------------------------------------------------- part 10: what the review of #262 found

$clock += 3_600_001;
$login('chief');
$reauth('chief');
$login('boss');
$reauth('boss');
$newMail();
$auditLines();
$invite = static function (string $by, string $name, string $role = 'writer') use ($req, $newMail, $tokenIn): ?string {
    $req('POST', '/api/invites', ['name' => $name, 'role' => $role, 'address' => "{$name}@example.jp"], $by);
    return $tokenIn($newMail()[0] ?? []);
};
$users = static fn (): array => array_column($accounts->users(), 'role', 'name');
// Low 1: the claim's own conditions, with another request in between (find, then the claim).
$d1 = $invite('chief', 'd1');
$onClaim = static function () use ($db): void {
    // Sent again meanwhile: the link in hand is the old one.
    $db->exec("UPDATE invitations SET token_hash = 'another' WHERE name = 'd1'");
};
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $d1, 'password' => 'd1-password-123'], 'd1-pc');
check($status === 404 && $body['reason'] === 'invite-invalid' && !isset($users()['d1']), 'sent again between the check and the claim: the old link makes no one');
$d3 = $invite('chief', 'd3');
$onClaim = static function () use (&$clock): void {
    // Expired meanwhile.
    $clock += Invitations::TTL_MS;
};
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $d3, 'password' => 'd3-password-123'], 'd3-pc');
$clock -= Invitations::TTL_MS;
check($status === 404 && !isset($users()['d3']), 'expired between the check and the claim: no one is made (' . $status . ')');
// Middle 2: an invitation lives no longer than its sender is an enabled admin.
$m2a = $invite('boss', 'mallory', 'admin');
$accounts->setDisabled('boss', true);
[$status, , $body] = $req('POST', '/api/invites/accept', ['token' => $m2a, 'password' => 'mallory-password-1'], 'm-pc');
check($status === 404 && $body['reason'] === 'invite-invalid' && !isset($users()['mallory']), 'the inviter disabled: the invitation makes no one (the review of #262, middle 2)');
$accounts->setDisabled('boss', false);
// (Disabling ended boss's sessions: signed in again to invite.)
$login('boss');
$reauth('boss');
$m2b = $invite('boss', 'trent', 'admin');
check($m2b !== null, 'boss invites trent');
$accounts->setRole('boss', 'writer');
[$status] = $req('POST', '/api/invites/accept', ['token' => $m2b, 'password' => 'trent-password-12'], 't-pc');
check($status === 404 && !isset($users()['trent']), 'the inviter no admin any more: the invitation makes no one');
$accounts->setRole('boss', 'admin');
// And the admins' ways that clean an admin's account up take their invitations away with it.
$login('boss');
$reauth('boss');
foreach ([
    'disabled' => ['/api/users/boss/disabled', ['disabled' => true]],
    'made a writer' => ['/api/users/boss/role', ['role' => 'writer']],
    'given a password by another admin' => ['/api/users/boss/password', ['password' => 'admin-password-3']],
] as $what => [$path, $input]) {
    $accounts->setDisabled('boss', false);
    $accounts->setRole('boss', 'admin');
    $login('boss');
    $reauth('boss');
    $invite('boss', 'left-' . strlen($what));
    $before = $row('left-' . strlen($what));
    [$status] = $req('POST', $path, $input, 'chief');
    check($before !== null && $status === 200 && $row('left-' . strlen($what)) === null, "boss {$what}: their invitations waiting are taken away ({$status})");
}
$accounts->setDisabled('boss', false);
$accounts->setRole('boss', 'admin');
// Each of the two guards alone (the re-review of #262, low B): the claim's own condition, the inviter
// disabled between the check and the claim (no clean-up in between)...
$n2 = $invite('chief', 'n2', 'admin');
$onClaim = static function () use ($db): void {
    // (Inside the user's write lock: as another request's change would be, already there.)
    $db->exec("UPDATE users SET disabled = 1 WHERE name = 'chief'");
};
[$status] = $req('POST', '/api/invites/accept', ['token' => $n2, 'password' => 'n2-password-123'], 'n2-pc');
$accounts->setDisabled('chief', false);
check($status === 404 && !isset($users()['n2']), 'the inviter disabled between the check and the claim: no one is made (' . $status . ')');
// ...and the check's, the inviter disabled without the admins' way (which would take the invitation away).
$login('chief');
$reauth('chief');
$n1 = $invite('chief', 'n1');
$accounts->setDisabled('chief', true);
[$status, , $body] = $req('POST', '/api/invites/check', ['token' => $n1]);
$accounts->setDisabled('chief', false);
check($status === 404 && ($body['reason'] ?? '') === 'invite-invalid' && $row('n1') !== null, 'the inviter disabled (the row still there): checking says the link is no one\'s');
// An admin cleaning their own account up (a new password of their own), or another taking their second
// step off, takes their invitations away too (the re-review of #262, low A).
// (The loop above gave boss another password: theirs again.)
$accounts->setPassword('boss', $pw['boss']);
$login('chief');
$reauth('chief');
$login('boss');
$reauth('boss');
[$status, , $body] = $req('POST', '/api/invites', ['name' => 'own-pw', 'role' => 'writer', 'address' => 'own-pw@example.jp'], 'boss');
$newMail();
check($row('own-pw') !== null, 'boss invites own-pw (' . $status . ' ' . json_encode($body) . ')');
$req('POST', '/api/account/password', ['current' => $pw['boss'], 'password' => 'boss-password-new1'], 'boss');
check($row('own-pw') === null, 'boss changed their own password: their invitations waiting are taken away');
$accounts->setPassword('boss', $pw['boss']);
$login('boss');
$reauth('boss');
$bossKey = (string) Accounts::base32Decode($accounts->beginSecondFactor('boss')['secret']);
$accounts->confirmSecondFactor('boss', $pw['boss'], Accounts::totp($bossKey, intdiv($clock, 30_000)));
$clock += 30_000;
$req('POST', '/api/login', ['name' => 'boss', 'password' => $pw['boss'], 'code' => Accounts::totp($bossKey, intdiv($clock, 30_000))], 'boss');
$clock += 30_000;
$req('POST', '/api/account/reauth', ['password' => $pw['boss'], 'current' => Accounts::totp($bossKey, intdiv($clock, 30_000))], 'boss');
$invite('boss', 'two-off');
check($row('two-off') !== null, 'boss (with the second step now) invites two-off');
$req('POST', '/api/users/boss/second-factor', ['reset' => true], 'chief');
check($row('two-off') === null, 'chief took boss\'s second step off: boss\'s invitations waiting are taken away');
// M13: an accepted invitation is not taken back (its row stays in the list).
[$status, , $body] = $req('POST', '/api/invites/hanako/revoke', null, 'chief');
check($status === 404 && $body['reason'] === 'no-invite' && $row('hanako')['state'] === 'accepted', 'an accepted invitation is not taken back');
// M8: the inviter disabled is not told.
$accounts->setDisabled('boss', true);
$noticesOnly = new Notices($db, $mail, '合成の祭', $origin, 'Asia/Tokyo', $now);
$db->prepare('INSERT OR REPLACE INTO user_mail (user, address, confirmed_at, changed_at) VALUES (?, ?, 1, 1)')->execute(['boss', 'boss@example.jp']);
check($noticesOnly->inviteAccepted('boss', 'x', 'writer') === 'none' && $newMail() === [], 'an inviter disabled is not told');
$accounts->setDisabled('boss', false);
// M5: the hour's invitations are counted for the whole site in sending too, not by the name invited.
$siteHour = new Notices($db, $mail, '合成の祭', $origin, 'Asia/Tokyo', $now, ['invite' => 2]);
$clock += 3_600_001;
$sentNow = [];
foreach (['w1', 'w2', 'w3'] as $n) {
    $sentNow[] = $siteHour->invite($n, "{$n}@example.jp", 'https://x.example/', 'writer', $clock, 'chief', false);
}
check($sentNow[2] === ['sent' => false, 'reason' => 'limit'] && count($newMail()) === 2, 'past the hour\'s invitations, another name is not sent to either (' . json_encode($sentNow) . ')');
// Low 2: a body too large for check and accept is never recorded under someone signed in in that browser.
$login('chief');
$auditLines();
$huge = str_repeat('[', 2_000_000);
// Too large is measured against memory_limit (Api::jsonFits): a finite one here, whatever this PHP has (CI's has none).
$memory = (string) ini_get('memory_limit');
ini_set('memory_limit', '128M');
foreach (['/api/invites/check', '/api/invites/accept'] as $path) {
    [$status] = $sa->handle('POST', $path, $huge, ['host' => '127.0.0.1:8770', 'x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => 'http://127.0.0.1:8770', 'cookie' => 'wge-session=' . $jar['chief']['session']]);
    check($status === 413, "{$path}: a body too large is refused ({$status})");
}
ini_set('memory_limit', $memory);
check($auditLines() === [], 'and is not in the audit under the one signed in (the review of #262, low 2)');

// ------------------------------------------------- part 9: the tables and the lists that sort them

check(in_array('invitations', Backups::NOT_COPIED, true) && in_array('invitations', Backups::KEPT, true) && in_array('invitations', Backups::EXPORT_SKIPPED, true) && (SiteSource::TABLES['invitations'] ?? '') === 'left', 'the invitations are of the moment: not copied, not put back, not exported, not in the site\'s source');
check(isset(Schema::TABLES['invitations']), 'MySQL\'s catalog has the table');
$log = is_file($phpLog) ? (string) file_get_contents($phpLog) : '';
check(!str_contains($log, (string) $token) && !str_contains($log, 'example.jp'), 'the log has no token and no address');

removeTree($dir);
$total = $passed + count($failures);
echo 'php ' . PHP_VERSION . " (invites): {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) {
    echo "  FAILED: {$f}\n";
}
exit($failures === [] ? 0 : 1);
