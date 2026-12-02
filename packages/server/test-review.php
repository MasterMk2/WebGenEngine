<?php
// Tests for requests to publish (Reviews in PageStore.php, Api's request, withdraw, reject and
// publish with a request; the rows of Standalone::ROUTES for them; docs/design/review.md).
// Included by test.php, whose check(), removeTree(), $format, $renderer, $schema and $json it uses.

declare(strict_types=1);

require_once __DIR__ . '/Accounts.php';
require_once __DIR__ . '/Htaccess.php';
require_once __DIR__ . '/Standalone.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\Front;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Reviews;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\SvcAuth;

// ------------------------------------------------- a note and a reason

check(Reviews::text("  見て\nください\t ね ", false) === '見て ください ね', 'a note is one line: runs of spaces and line ends are one space, and trimmed');
check(Reviews::text('', false) === '' && Reviews::text('', true) === null && Reviews::text(" \n ", true) === null, 'a note may be empty, a reason may not');
check(Reviews::text(str_repeat('あ', 200), true) === str_repeat('あ', 200) && Reviews::text(str_repeat('あ', 201), true) === null, 'at most 200 characters (not bytes)');
check(Reviews::text("a\x00b", false) === null && Reviews::text("a\x7fb", false) === null && Reviews::text("\xff", false) === null && Reviews::text(['a'], false) === null && Reviews::text(1, false) === null, 'no control characters, broken UTF-8 nor anything but a string');

// ------------------------------------------------- the save API

$rvDir = sys_get_temp_dir() . '/wge-test-review-' . bin2hex(random_bytes(4));
mkdir($rvDir);
$rvDb = PageStore::openDatabase('sqlite::memory:');
$rvClock = 2_000_000_000_000;
$rv = new Api($rvDb, $rvDir, $format, $renderer, static function () use (&$rvClock): int {
    return $rvClock += 1000;
}, site: new Site('合成の祭', $schema));
// $as is the name Api is given in x-svc-actor (null: none).
$rvPost = static fn (string $path, array $body, ?string $as = null) => $rv->handle('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), $json + ($as === null ? [] : ['x-svc-actor' => $as]));
$rvGet = static fn (string $path, ?string $as = null) => $rv->handle('GET', $path, '', $as === null ? [] : ['x-svc-actor' => $as]);
$rvTables = static fn (): array => $rvDb->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'index') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$rvBody = static fn (string $text): string => "<Section padding=\"lg\">\n  <Heading level=\"1\">{$text}</Heading>\n</Section>\n";
$rvOf = static function (string $page, string $as = 'w1') use ($rvGet): ?array {
    [, $body] = $rvGet('/api/reviews', $as);
    foreach ($body['reviews'] as $r) {
        if ($r['page'] === $page) {
            return $r;
        }
    }
    return null;
};

$tablesBefore = $rvTables();
[$status, $body] = $rvGet('/api/reviews');
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'reviews' => []], 'where no one asked, the list of requests is empty');
$rvPost('/api/pages/about/load', ['initialSource' => $rvBody('はじめ'), 'meta' => ['title' => '概要', 'path' => 'about.html']]);
$rvPost('/api/pages/about/draft', ['source' => $rvBody('一'), 'baseRevision' => 0]);
[$status, $body] = $rvPost('/api/pages/about/request', ['revision' => 0, 'note' => '見てください'], 'w1');
check($status === 409 && $body['reason'] === 'stale' && $rvTables() === $tablesBefore, 'a request at a revision that is not the draft\'s is stale, and makes no table');
foreach (['a note not a string' => ['revision' => 1, 'note' => ['x']], 'a note too long' => ['revision' => 1, 'note' => str_repeat('あ', 201)], 'no revision' => ['note' => 'x']] as $what => $bad) {
    [$status] = $rvPost('/api/pages/about/request', $bad, 'w1');
    check($status === 400, "a request with {$what} is refused ({$status})");
}
check($rvTables() === $tablesBefore, 'nor do requests refused before the store');
[$status, $body] = $rvPost('/api/pages/nothing-here/request', ['revision' => 0], 'w1');
check($status === 404 && $body['reason'] === 'not-loaded' && $rvTables() === $tablesBefore, 'a page never opened cannot be asked for');

[$status, $body] = $rvPost('/api/pages/about/request', ['revision' => 1, 'note' => " 見て\nください "], 'w1');
$asked = $body['review'] ?? [];
check($status === 200 && $body['ok'] === true && $asked['state'] === 'open' && $asked['by'] === 'w1' && $asked['note'] === '見て ください' && $asked['mine'] === true && $asked['changed'] === false && $asked['revision'] === 1 && $asked['live'] === null && $asked['decidedBy'] === null, 'a writer asks: the request is open, theirs, with the note in one line: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(in_array('review_requests', $rvTables(), true), 'the first request makes its table');
[, $versions] = $rvGet('/api/pages/about/versions');
$kept = array_values(array_filter($versions['versions'], static fn (array $v): bool => $v['kind'] === 'request'));
check(count($kept) === 1 && $kept[0]['id'] === $asked['version'] && $kept[0]['revision'] === 1 && $kept[0]['live'] === false, 'the version asked for is kept as a version of kind "request"');
[, $source] = $rvGet('/api/pages/about/versions/' . $asked['version']);
check(($source['source'] ?? null) === $rvBody('一'), 'it is the draft as it was asked for');
check($rvOf('about', 'e1')['mine'] === false && $rvOf('about', 'w1')['mine'] === true, 'the list says whose it is to whoever asks');

[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => $asked['id']], 'w2');
check($status === 403 && $body['reason'] === 'not-yours' && $rvOf('about')['state'] === 'open', 'another writer cannot take it back');
[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => $asked['id'] + 1], 'w1');
check($status === 409 && $body['reason'] === 'closed', 'taking back names the request seen');
[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => 'x'], 'w1');
check($status === 400, 'a request id is a number');
[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => $asked['id']], 'w1');
check($status === 200 && $body['review']['state'] === 'withdrawn' && $body['review']['decidedBy'] === 'w1', 'the writer takes it back');
[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => $asked['id']], 'w1');
check($status === 409 && $body['reason'] === 'closed', 'once only');

[, $before] = $rvGet('/api/pages/about/versions');
[$status, $body] = $rvPost('/api/pages/about/request', ['revision' => 1, 'note' => ''], 'w1');
[, $versions] = $rvGet('/api/pages/about/versions');
check($status === 200 && $body['review']['version'] === $asked['version'] && $versions === $before, 'asked again unchanged, the version kept is used again');
$second = $body['review'];
$rvPost('/api/pages/about/draft', ['source' => $rvBody('二'), 'baseRevision' => 1]);
check($rvOf('about')['changed'] === true && $rvOf('about')['revision'] === 2 && $rvOf('about')['state'] === 'open', 'written again after asking: the request stays on the version asked for, and says so');
[$status, $body] = $rvPost('/api/pages/about/publish', ['revision' => 2, 'request' => $second['id']], 'e1');
check($status === 409 && $body['reason'] === 'changed' && !is_file($rvDir . '/about.html'), 'what was not asked for is not published as the request');
[$status, $body] = $rvPost('/api/pages/about/request', ['revision' => 2, 'note' => '直しました'], 'w1');
$third = $body['review'];
$old = $rvDb->query('SELECT state, decided_by FROM review_requests WHERE id = ' . $second['id'])->fetch(PDO::FETCH_ASSOC);
check($status === 200 && $third['id'] !== $second['id'] && $old === ['state' => 'replaced', 'decided_by' => 'w1'], 'asked again, the request still open is replaced by the new one');
[, $list] = $rvGet('/api/reviews');
check(count($list['reviews']) === 1 && $list['reviews'][0]['id'] === $third['id'], 'the list has the latest request of each page only');

[$status] = $rvPost('/api/pages/about/reject', ['request' => $third['id']], 'e1');
[$blank] = $rvPost('/api/pages/about/reject', ['request' => $third['id'], 'reason' => " \n "], 'e1');
check($status === 400 && $blank === 400, 'sending back needs a reason');
[$status, $body] = $rvPost('/api/pages/about/reject', ['request' => $second['id'], 'reason' => '古い依頼'], 'e1');
check($status === 409 && $body['reason'] === 'closed' && $rvOf('about')['state'] === 'open', 'a request replaced is not sent back from an older screen');
[$status, $body] = $rvPost('/api/pages/about/reject', ['request' => $third['id'], 'reason' => "日付を\n直してください"], 'e1');
check($status === 200 && $body['review']['state'] === 'rejected' && $body['review']['reason'] === '日付を 直してください' && $body['review']['decidedBy'] === 'e1' && is_int($body['review']['decidedAt']), 'an editor sends it back, with the reason, who and when');
check($rvOf('about')['reason'] === '日付を 直してください' && !is_file($rvDir . '/about.html'), 'the writer sees why; nothing is published');
[$status, $body] = $rvPost('/api/pages/about/publish', ['revision' => 2, 'request' => $third['id']], 'e1');
check($status === 409 && $body['reason'] === 'closed', 'a request sent back is not published as one');

$rvPost('/api/pages/about/draft', ['source' => $rvBody('三'), 'baseRevision' => 2]);
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 3], 'w1');
$fourth = $body['review'];
[$status, $body] = $rvPost('/api/pages/about/publish', ['revision' => 2, 'request' => $fourth['id']], 'e1');
check($status === 409 && $body['reason'] === 'stale', 'publishing a request names the draft\'s revision seen');
foreach ([['revision' => 3, 'request' => '1'], ['request' => $fourth['id']]] as $bad) {
    [$status] = $rvPost('/api/pages/about/publish', $bad, 'e1');
    check($status === 400, 'publishing a request needs its id and the revision: ' . json_encode($bad));
}
[$status, $body] = $rvPost('/api/pages/about/publish', ['revision' => 3, 'request' => $fourth['id']], 'e1');
check($status === 200 && $body['ok'] === true && $body['version']['kind'] === 'publish' && $body['review']['state'] === 'published' && $body['review']['decidedBy'] === 'e1' && $body['review']['asRequested'] === true, 'an editor publishes what was asked for: ' . json_encode($body['review'] ?? null, JSON_UNESCAPED_UNICODE));
check(str_contains((string) @file_get_contents($rvDir . '/about.html'), '三'), 'it is on the site, as a publish writes it');
check($rvOf('about')['live'] === $body['version']['id'] && $rvOf('about')['changed'] === false, 'and is the version live');
[$status, $body] = $rvPost('/api/pages/about/request', ['revision' => 3], 'w1');
check($status === 409 && $body['reason'] === 'same' && $rvOf('about')['id'] === $fourth['id'], 'the version on the site is not asked for again');

// Published from the editor at once, without the request: the request is done all the same.
$rvPost('/api/pages/about/draft', ['source' => $rvBody('四'), 'baseRevision' => 3]);
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 4], 'w1');
$fifth = $body['review'];
check($fifth['live'] !== null && $fifth['changed'] === false, 'a request for a page on the site says which version is live');
[$status, $published] = $rvPost('/api/pages/about/publish', ['revision' => 4], 'e1');
$done = $rvOf('about');
check($status === 200 && $done['id'] === $fifth['id'] && $done['state'] === 'published' && $done['decidedBy'] === null && $done['decidedAt'] === $published['version']['at'] && $done['asRequested'] === true, 'an editor publishing the page at once answers the request: ' . json_encode($done, JSON_UNESCAPED_UNICODE));
[$status, $body] = $rvPost('/api/pages/about/withdraw', ['request' => $fifth['id']], 'w1');
check($status === 409 && $body['reason'] === 'closed', 'it is not taken back after');
$rvPost('/api/pages/about/draft', ['source' => $rvBody('五'), 'baseRevision' => 4]);
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 5], 'w1');
$sixth = $body['review'];
$rvPost('/api/pages/about/draft', ['source' => $rvBody('六'), 'baseRevision' => 5]);
$rvPost('/api/pages/about/publish', ['revision' => 6], 'e1');
check($rvOf('about')['state'] === 'published' && $rvOf('about')['asRequested'] === false, 'another version published at once answers it too, and says it was not the one asked for');
[, $versions] = $rvGet('/api/pages/about/versions');
$rvPost('/api/pages/about/undo-publish', ['versionId' => $versions['versions'][0]['id'], 'unpublish' => true], 'e1');
check($rvOf('about')['state'] === 'published' && $rvOf('about')['live'] === null, 'taken off the site after, the request stays answered (review.md §4)');

// Sent back, then published from the editor: published.
$rvPost('/api/pages/about/draft', ['source' => $rvBody('七'), 'baseRevision' => 6]);
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 7], 'w1');
$rvPost('/api/pages/about/reject', ['request' => $body['review']['id'], 'reason' => 'まだです'], 'e1');
$rvPost('/api/pages/about/publish', ['revision' => 7], 'e1');
check($rvOf('about')['state'] === 'published' && $rvOf('about')['reason'] === null, 'sent back and then published from the editor, it is published');

// No one named (a front that names no one): anyone may take it back.
$rvPost('/api/pages/about/draft', ['source' => $rvBody('八'), 'baseRevision' => 7]);
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 8], " bad\tname ");
check($body['review']['by'] === '' && $rvOf('about', 'w2')['mine'] === true, 'a name not of the form is no one, and a request of no one is anyone\'s to take back');
[$status] = $rvPost('/api/pages/about/withdraw', ['request' => $body['review']['id']], 'w2');
check($status === 200, 'so it is taken back by whoever asks');
[, $body] = $rvPost('/api/pages/about/request', ['revision' => 8], str_repeat('a', 129));
check($body['review']['by'] === '', 'a name longer than 128 characters is no one too');

// A deleted page's request is not waiting; restored, it is again.
$rvPost('/api/pages/other/load', ['initialSource' => $rvBody('別'), 'meta' => ['title' => '別のページ', 'path' => 'other.html']]);
$rvPost('/api/pages/other/draft', ['source' => $rvBody('別二'), 'baseRevision' => 0]);
[, $body] = $rvPost('/api/pages/other/request', ['revision' => 1], 'w2');
$otherId = $body['review']['id'];
$rvPost('/api/pages/other/delete', [], 'e1');
check($rvOf('other') === null, 'a deleted page\'s request leaves the list');
[$status, $body] = $rvPost('/api/pages/other/withdraw', ['request' => $otherId], 'w2');
[$publishStatus] = $rvPost('/api/pages/other/publish', ['revision' => 1, 'request' => $otherId], 'e1');
check($status === 404 && $body['reason'] === 'deleted' && $publishStatus === 404, 'and is not answered while deleted');
$rvPost('/api/pages/other/restore', [], 'e1');
check(($rvOf('other')['state'] ?? null) === 'open', 'restored, it waits again');

// The header and footer may be asked for too: publishing them writes every page again.
$rvPost('/api/pages/part-header/load', ['initialSource' => $rvBody('ヘッダー')]);
$rvPost('/api/pages/part-header/draft', ['source' => $rvBody('新しいヘッダー'), 'baseRevision' => 0]);
[$status, $body] = $rvPost('/api/pages/part-header/request', ['revision' => 1], 'w1');
[$publishStatus] = $rvPost('/api/pages/part-header/publish', ['revision' => 1, 'request' => $body['review']['id'] ?? 0], 'e1');
check($status === 200 && $publishStatus === 200 && $rvOf('part-header')['state'] === 'published', 'the header is asked for and published as a page is');

// Things of data types have no way to ask yet (review.md §7).
$dataDir = sys_get_temp_dir() . '/wge-test-review-data-' . bin2hex(random_bytes(4));
mkdir($dataDir);
$withData = new Api(PageStore::openDatabase('sqlite::memory:'), $dataDir, $format, $renderer, site: new Site('合成の祭', $schema), data: Data::fromDeclaration(['version' => 1, 'types' => [['id' => 'event', 'label' => '企画', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]]));
$withData->handle('POST', '/api/pages/data-event-a/load', json_encode(['initialSource' => "{\"v\":1,\"fields\":{\"name\":\"合成\"}}\n", 'create' => true]), $json);
[$status, $body] = $withData->handle('POST', '/api/pages/data-event-a/request', json_encode(['revision' => 0]), $json);
check($status === 409 && $body['reason'] === 'entry', 'a thing of a data type cannot be asked for yet');
$withData = null;
removeTree($dataDir);

// Behind a front, the request is the front's actor's (signed, Front.php unchanged).
$frontKey = random_bytes(32);
$frontDir = sys_get_temp_dir() . '/wge-test-review-front-' . bin2hex(random_bytes(4));
mkdir($frontDir);
$frontDb = PageStore::openDatabase('sqlite::memory:');
$frontClock = 1_795_431_331_287;
$frontApi = new Api($frontDb, $frontDir, $format, $renderer);
$reviewFront = new Front(new SvcAuth($frontKey, 'front-app', $frontDb, static function () use (&$frontClock): int {
    return $frontClock;
}), $frontApi, dirname(__DIR__), $frontDir, null, copySamples: false);
$frontCall = static function (string $path, array $body, string $actor) use ($reviewFront, $frontKey, &$frontClock, $json): array {
    $raw = json_encode($body);
    $h = ['x-svc-client' => 'front-app', 'x-svc-timestamp' => (string) $frontClock, 'x-svc-nonce' => bin2hex(random_bytes(12)), 'x-svc-actor' => $actor];
    $h['x-svc-signature'] = SvcAuth::sign($frontKey, 'front-app', 'POST', $path, $h['x-svc-timestamp'], $h['x-svc-nonce'], $actor, $raw);
    [$status, , $out] = $reviewFront->handle('POST', $path, $raw, $h + $json);
    return [$status, json_decode($out, true)];
};
$frontCall('/api/pages/top/load', ['initialSource' => $rvBody('前段')], '21000002');
[$status, $body] = $frontCall('/api/pages/top/request', ['revision' => 0, 'note' => '前段から'], '21000002');
check($status === 200 && $body['review']['by'] === '21000002', 'behind a front, the request is its signed actor\'s');
[$status, $body] = $frontCall('/api/pages/top/withdraw', ['request' => $body['review']['id']], '21000003');
check($status === 403 && $body['reason'] === 'not-yours', 'and another actor of the front cannot take it back');
$reviewFront = null;
$frontApi = null;
removeTree($frontDir);

// ------------------------------------------------- no request: everything as before

// The same steps as a site without requests takes: the tables are those of before, and the
// versions of autosaves and publishes only (the answers and files are compared with main by hand,
// review.md §6).
$plainDir = sys_get_temp_dir() . '/wge-test-review-plain-' . bin2hex(random_bytes(4));
mkdir($plainDir);
$plainDb = PageStore::openDatabase('sqlite::memory:');
$plainTables = $plainDb->query("SELECT name FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$plain = new Api($plainDb, $plainDir, $format, $renderer, site: new Site('合成の祭', $schema));
$plain->handle('POST', '/api/pages/top/load', json_encode(['initialSource' => $rvBody('a'), 'meta' => ['title' => '合成', 'path' => 'index.html']]), $json);
$plain->handle('POST', '/api/pages/top/draft', json_encode(['source' => $rvBody('b'), 'baseRevision' => 0]), $json);
[$status, $body] = $plain->handle('POST', '/api/pages/top/publish', json_encode(['revision' => 1]), $json);
check($status === 200 && !array_key_exists('review', $body), 'a publish without a request answers as before');
$plain->handle('GET', '/api/reviews', '', []);
[, $listed] = $plain->handle('GET', '/api/pages', '', []);
check($plainDb->query("SELECT name FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) === $plainTables, 'where no one asked, the database has the tables of before, even after the list of requests is read');
check(!str_contains(json_encode($listed), 'review'), 'the list of pages says nothing of requests');
check(array_diff(array_column($plain->handle('GET', '/api/pages/top/versions', '', [])[1]['versions'], 'kind'), ['auto', 'publish']) === [], 'and the versions are autosaves and publishes only');
$plain = null;
removeTree($plainDir);

// ------------------------------------------------- on its own: the table of ways in, and who

$rsDb = PageStore::openDatabase('sqlite::memory:');
$rsClock = 2_000_000_000_000;
$rsNow = static function () use (&$rsClock): int {
    return $rsClock += 1000;
};
// Test passwords only. Cheap hashing (cost 4) keeps the tests quick.
$rsAccounts = new Accounts($rsDb, $rsNow, hashOptions: ['cost' => 4]);
$rsPw = ['boss' => 'boss-password-12', 'ed' => 'ed-password-1234', 'wr' => 'wr-password-1234', 'wr2' => 'wr2-password-123'];
$rsAccounts->addUser('boss', 'admin', $rsPw['boss']);
$rsAccounts->addUser('ed', 'editor', $rsPw['ed']);
$rsAccounts->addUser('wr', 'writer', $rsPw['wr']);
$rsAccounts->addUser('wr2', 'writer', $rsPw['wr2']);
$rsSite = sys_get_temp_dir() . '/wge-test-review-sa-' . bin2hex(random_bytes(4));
mkdir($rsSite);
$rsAudit = $rsSite . '-audit.jsonl';
$rsHost = '127.0.0.1:8772';
$rsApi = new Api($rsDb, $rsSite, $format, $renderer, $rsNow, hosts: [$rsHost]);
$rsSa = new Standalone($rsAccounts, $rsApi, $rsDb, dirname(__DIR__), $rsSite, ['http://127.0.0.1:8772'], $rsAudit, $rsNow, copySamples: false);
$rsJar = [];
$rsReq = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($rsSa, &$rsJar, $json, $rsHost): array {
    $h = $headers + ['host' => $rsHost] + ($method === 'POST' ? $json + ['origin' => 'http://127.0.0.1:8772', 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($rsJar[$as])) {
        $h += ['cookie' => 'wge-session=' . $rsJar[$as]];
    }
    [$status, $replyHeaders, $out] = $rsSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE), $h);
    if ($as !== null && preg_match('/^wge-session=([^;]+)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $rsJar[$as] = $m[1];
    }
    return [$status, json_decode($out, true) ?? $out];
};
foreach ($rsPw as $name => $password) {
    $rsReq('POST', '/api/login', ['name' => $name, 'password' => $password], $name);
}
check(count($rsJar) === 4, 'the four sign in');

// The rows, by role (written out here, not read from the table).
$rsReq('POST', '/api/pages/news/load', ['initialSource' => $rvBody('お知らせ')], 'boss');
$rsWays = [
    ['GET', '/api/reviews', 'edit'],
    ['POST', '/api/pages/news/request', 'edit'],
    ['POST', '/api/pages/news/withdraw', 'edit'],
    ['POST', '/api/pages/news/reject', 'publish'],
];
foreach ($rsWays as [$method, $path, $need]) {
    [$status, $body] = $rsReq($method, $path, $method === 'POST' ? [] : null);
    check($status === 401, "{$method} {$path} before signing in: 401 ({$status})");
    foreach (['boss' => true, 'ed' => true, 'wr' => $need === 'edit'] as $who => $allowed) {
        [$status, $body] = $rsReq($method, $path, $method === 'POST' ? [] : null, $who);
        check($allowed ? $status !== 401 && $status !== 403 : $status === 403 && ($body['need'] ?? null) === $need, "{$method} {$path} as {$who}: " . ($allowed ? 'passes the gate' : "403 needing {$need}") . " ({$status})");
    }
}

// A writer asks, saying in a header to be someone else: the request is theirs all the same.
$rsReq('POST', '/api/pages/news/draft', ['source' => $rvBody('お知らせ二'), 'baseRevision' => 0], 'wr');
[$status, $body] = $rsReq('POST', '/api/pages/news/request', ['revision' => 1, 'note' => '確認をお願いします'], 'wr', ['x-svc-actor' => 'ed']);
$rsAsked = $body['review'] ?? [];
check($status === 200 && $rsAsked['by'] === 'wr', 'the request is the name signed in, never one the browser sends: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[$status, $body] = $rsReq('POST', '/api/pages/news/withdraw', ['request' => $rsAsked['id']], 'wr2', ['x-svc-actor' => 'wr']);
check($status === 403 && $body['reason'] === 'not-yours', 'another writer cannot take it back, whatever header they send');
[$status, $body] = $rsReq('POST', '/api/pages/news/publish', ['revision' => 1, 'request' => $rsAsked['id']], 'wr');
check($status === 403 && $body['need'] === 'publish' && !is_file($rsSite . '/news/index.html'), 'a writer cannot publish their own request (it is "publish")');
[$status, $body] = $rsReq('POST', '/api/pages/news/reject', ['request' => $rsAsked['id'], 'reason' => '写真を足して'], 'ed');
check($status === 200 && $body['review']['decidedBy'] === 'ed' && $body['review']['reason'] === '写真を足して', 'an editor sends it back, under their name');
[, $body] = $rsReq('GET', '/api/reviews', null, 'wr');
check(($body['reviews'][0]['state'] ?? null) === 'rejected' && $body['reviews'][0]['mine'] === true, 'the writer sees it sent back, as theirs');
$rsReq('POST', '/api/pages/news/draft', ['source' => $rvBody('お知らせ三'), 'baseRevision' => 1], 'wr');
[, $body] = $rsReq('POST', '/api/pages/news/request', ['revision' => 2], 'wr');
$rsAgain = $body['review'];
@unlink($rsSite . '/.htaccess');
[$status, $body] = $rsReq('POST', '/api/pages/news/publish', ['revision' => 2, 'request' => $rsAgain['id']], 'ed');
check($status === 200 && $body['review']['state'] === 'published' && $body['review']['decidedBy'] === 'ed' && str_contains((string) @file_get_contents($rsSite . '/news/index.html'), 'お知らせ三'), 'an editor publishes it, under their name');
check(is_file($rsSite . '/.htaccess'), 'published as a request, the site\'s .htaccess block is written as for any publish (standalone.md §8.2)');
$rsLines = array_map(static fn (string $l): array => json_decode($l, true), file($rsAudit, FILE_IGNORE_NEW_LINES));
$rsPaths = array_map(static fn (array $l): string => $l['actor'] . ' ' . $l['path'] . ' ' . $l['status'], $rsLines);
check(in_array('wr /api/pages/news/request 200', $rsPaths, true) && in_array('ed /api/pages/news/reject 200', $rsPaths, true) && in_array('wr2 /api/pages/news/withdraw 403', $rsPaths, true) && in_array('ed /api/pages/news/publish 200', $rsPaths, true), 'each request, sending back and publishing is in the record of changes, with who');

$rsSa = null;
$rsApi = null;
$rsDb = null;
removeTree($rsSite);
@unlink($rsAudit);
removeTree($rvDir);
