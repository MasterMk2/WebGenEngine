<?php
// Tests for renaming an edition's public folder on a server on its own, stage B (docs/design/edition-
// rename.md §4): POST /api/editions/<id>/rename with folder, and --edition-rename <id> --folder. Its look
// first (no confirmation needed, nothing changed); who may and what is refused (who one is confirmed
// again, the time limit, the name tag typed, the server's lock, a folder of no form or taken, a link on
// the way, one with no public folder), each changing nothing; each step made to fail and everything put
// back; a past one at the root's way renamed, its old folder sending on (pages put at each of its
// pages) or not, back to its old folder, 転送を削除; one in its own folder, past and live (the pages
// at the site's root, the page at the site's top, the site's .htaccess, another edition's link to the
// old folder still going there); a private one (its names only); the last switch no longer taken back;
// an address of its own (what the web server needs). Through the real entry over HTTP and the command line.
// Usage: php packages/server/test-edition-rename-folder.php (SQLite only: on MySQL a server keeps no editions)

declare(strict_types=1);

require __DIR__ . '/test-db-open.php';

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
    if (is_link($dir)) {
        unlink($dir);
        return;
    }
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if ($name !== '.' && $name !== '..') {
            is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? removeTree("{$dir}/{$name}") : unlink("{$dir}/{$name}");
        }
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
}

if (TestDb::onMysql()) {
    echo 'php ' . PHP_VERSION . " (edition rename, its folder): skipped on MySQL (a server keeps no editions there)\n";
    exit(0);
}

$entry = __DIR__ . '/standalone-entry.php';
$root = sys_get_temp_dir() . '/wge-test-edition-rename-folder-' . bin2hex(random_bytes(4));
$data = $root . '/data';
$siteDir = $root . '/site';
mkdir($data, 0775, true);
mkdir($siteDir, 0775, true);
$port = TestDb::freePort();
$origin = "http://127.0.0.1:{$port}";
$env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $siteDir, 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0', 'WGE_SITE_HTACCESS' => 'always']
    + array_diff_key(getenv(), array_flip(['WGE_SITE_HTACCESS', 'WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_HOME', 'WGE_EDITION_URL', 'WGE_TEST_SWITCH_FAIL', 'WGE_TEST_SWITCH_IO']));

// The entry on the command line, with $more over its environment: [exit code, stdout, stderr].
$run = static function (array $args, string $stdin = '', array $more = []) use ($entry, $data, &$env): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + $env);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
[$code] = $run(['--add-admin', 'chief'], "chief-password-1\n");
check($code === 0, 'an admin made from the command line');

// (A write waits before the shared lock while the file hold is there: the tests' own, §9.6.)
$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['WGE_TEST_WRITE_HOLD' => $root . '/hold'] + $env);
TestDb::waitForServer($server, $port);

$cookies = [];
$http = static function (string $method, string $path, ?array $input = null, ?string $who = 'chief', array $more = []) use (&$origin, &$cookies): array {
    $headers = ["Origin: {$origin}", 'Content-Type: application/json', 'X-WGE-Request: 1', ...$more];
    if ($who !== null && isset($cookies[$who])) {
        $headers[] = 'Cookie: ' . $cookies[$who];
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120]]);
    $text = @file_get_contents($origin . $path, false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    foreach ($head as $line) {
        if (preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1 && $who !== null) {
            $cookies[$who] = $m[1];
        }
    }
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? $text];
};
$section = static fn (string $title, string $more = ''): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n{$more}</Section>\n";
$publish = static function (string $prefix, string $id, string $title, string $path, ?string $source = null) use ($http, $section): int {
    $http('POST', "{$prefix}/api/pages/{$id}/load", ['initialSource' => $source ?? $section($title)]);
    $http('POST', "{$prefix}/api/pages/{$id}/meta", ['title' => $title, 'path' => $path]);
    [$status] = $http('POST', "{$prefix}/api/pages/{$id}/publish", ['revision' => 0]);
    return $status;
};
// A page of a site with a blog: its place given as it is made (else it is a post).
$sitePage = static function (string $prefix, string $id, string $title, string $path, string $source) use ($http): int {
    $http('POST', "{$prefix}/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $title, 'path' => $path]]);
    [$status] = $http('POST', "{$prefix}/api/pages/{$id}/publish", ['revision' => 0]);
    return $status;
};
$rows = static function (string $sql) use ($data): array {
    $db = new PDO('sqlite:' . $data . '/wge.sqlite');
    return $db->query($sql)->fetchAll(PDO::FETCH_NUM);
};
$tableThere = static fn (string $name): bool => $rows("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$name}'") !== [];
$table = static fn (string $name, string $order): array => $tableThere($name) ? $rows("SELECT * FROM {$name} ORDER BY {$order}") : [];
$filesOf = static function (string $dir) use (&$filesOf): array {
    $out = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (is_link("{$dir}/{$name}")) {
            $out[$name] = 'link';
        } elseif (!is_dir("{$dir}/{$name}")) {
            $out[$name] = hash_file('sha256', "{$dir}/{$name}");
        } else {
            foreach ($filesOf("{$dir}/{$name}") as $path => $hash) {
                $out["{$name}/{$path}"] = $hash;
            }
        }
    }
    return $out;
};
// The site's files and the server's tables a rename writes: what is compared when nothing may change.
$state = static fn (): array => [$filesOf($siteDir), $rows('SELECT id, label, state, dir, archive_path FROM editions ORDER BY id'), $table('edition_folders', 'id'), $table('moved_pages', 'path'),
    $table('moved_pages_hidden', 'path'), $table('top_page', 'path'), $table('folder_renames', 'old_path'), $table('edition_switches', 'n')];
$stateDiff = static function (array $a, array $b): string {
    $out = [];
    foreach ($a as $i => $part) {
        if ($part !== $b[$i]) {
            $out[] = $i === 0 ? 'files: ' . json_encode(array_merge(array_diff_assoc($part, $b[$i]), array_diff_assoc($b[$i], $part))) : 'table ' . $i;
        }
    }
    return implode('; ', $out);
};
$listed = static function () use ($http): array {
    [, $body] = $http('GET', '/api/editions');
    $out = [];
    foreach (is_array($body['editions'] ?? null) ? $body['editions'] : [] as $e) {
        $out[$e['id']] = $e;
    }
    return $out;
};
$says = static fn (mixed $body): string => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
// Where a page put sends (its refresh's address), or null.
$sendsTo = static function (string $file): ?string {
    $html = is_file($file) ? (string) file_get_contents($file) : '';
    return preg_match('#<meta http-equiv="refresh" content="0; url=([^"]*)">#', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
};
$setAside = static fn (): array => glob($data . '/switch-removed/rename-*') ?: [];
$reasons = static fn (mixed $body): array => array_map(static fn (array $p): string => (string) ($p['reason'] ?? ''), is_array($body['problems'] ?? null) ? $body['problems'] : []);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status] = $http('POST', '/api/users', ['name' => 'kaki', 'role' => 'writer', 'password' => 'writer-password-1']);
check($status === 200, 'a writer made');
$http('POST', '/api/login', ['name' => 'kaki', 'password' => 'writer-password-1'], 'kaki');

// ------------------------------------------------ 2026 at the root, then kept in 2026/ by a switch to 2027
[, $media] = $http('POST', '/api/media', ['data' => base64_encode($png . '2026')]);
$picture = (string) ($media['src'] ?? '');
$pictureFile = basename($picture);
check($picture !== '' && $publish('', 'top', 'トップ', '', $section('トップ', "  <Image src=\"{$picture}\" alt=\"会場\" />\n  <Text><Link href=\"/about/\">案内</Link></Text>\n")) === 200, 'the site at the root: its top page with a picture: ' . $picture);
check($publish('', 'about', '2026年の案内', 'about') === 200, 'and a page about/');
mkdir($siteDir . '/extra', 0775, true);
file_put_contents($siteDir . '/extra/note.txt', 'the operator\'s note');
[$status, $body] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => ['id' => '2026', 'label' => '2026年']]);
check($status === 200, '2027 made, the site at the root named 2026: ' . $says($body));
check($publish('/e/2027', 'news', '2027年のお知らせ', 'news') === 200, 'a page of 2027 published');
[$status, $body] = $http('POST', '/api/editions/2027/switch', ['archivePath' => '2026', 'copy' => ['extra']]);
check($status === 200 && ($body['ok'] ?? null) === true, 'switched: 2027 at the root, 2026 kept in 2026/ with the operator\'s extra/: ' . $says($body));
check(is_file($siteDir . '/2026/about/index.html') && is_file($siteDir . '/2026/media/' . $pictureFile) && is_file($siteDir . '/2026/extra/note.txt') && $sendsTo($siteDir . '/about/index.html') === '../2026/about/',
    '2026/ has its pages, its picture and the file copied; the root a page sending about/ there');
file_put_contents($siteDir . '/2026/hand.txt', 'put by hand');
mkdir($root . '/elsewhere', 0775, true);
symlink($root . '/elsewhere', $siteDir . '/linked');

// ------------------------------------------------ its look: nothing changes, no confirmation needed
$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
$before = $state();
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
$look = is_array($body['folder'] ?? null) ? $body['folder'] : [];
check($status === 200 && ($body['ready'] ?? null) === true && ($look['kind'] ?? null) === 'archive' && ($look['from'] ?? null) === '2026' && ($look['to'] ?? null) === 'y2026' && ($look['redirect'] ?? null) === true,
    'its look, signed in a moment ago (no confirmation needed): ready: ' . $status . ' ' . $says($body));
check(in_array(['kind' => 'site', 'from' => 'https://fest.example/2026/', 'to' => 'https://fest.example/y2026/'], $body['changes'] ?? [], true), 'the site\'s address said before → after');
check(($look['stubs']['count'] ?? 0) >= 2 && in_array(['path' => '2026/about/index.html', 'to' => 'y2026/about/'], $look['stubs']['sample'] ?? [], true) && ($look['moved'] ?? 0) >= 1,
    'the pages put in the old folder, and those at the root sent on anew: ' . $says($look['stubs'] ?? null));
$notes = implode("\n", is_array($look['notes'] ?? null) ? $look['notes'] : []);
check(str_contains($notes, 'Search Console') && str_contains($notes, 'https://fest.example/y2026/sitemap.xml') && str_contains($notes, '外のサイトや印刷物') && str_contains($notes, '直前の切り替え') && str_contains($notes, 'hand.txt'),
    'what to do after, the switch no longer taken back, and what stays in the old folder: ' . $notes);
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'folderRedirect' => false, 'dryRun' => true]);
check($status === 200 && ($body['folder']['redirect'] ?? null) === false && ($body['folder']['stubs']['count'] ?? null) === 0 && str_contains(implode("\n", $body['folder']['notes'] ?? []), 'リンク切れ'), 'not sending on: no page put, said to lead nowhere');
check($state() === $before, 'nothing changed by its look');

// ------------------------------------------------ who may, and what is refused: nothing changes
foreach ([
    [['folder' => 'y2026', 'confirm' => '2026年'], 'the rename itself'],
    [['folder' => null, 'confirm' => '2026年'], 'a folder of null'],
    [['folder' => 'y2026', 'dryRun' => 1], 'a look asked with 1'],
    [['folder' => 'y2026', 'dryRun' => 'true'], 'a look asked with "true"'],
    [['dropFolderRedirect' => '2026'], '転送を削除'],
] as [$input, $what]) {
    [$status, $body] = $http('POST', '/api/editions/2026/rename', $input);
    check($status === 403 && ($body['reason'] ?? null) === 'reauth', $what . ', not confirmed again: 403 reauth: ' . $status . ' ' . $says($body));
}
[$status] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'confirm' => '2026年'], 'kaki');
check($status === 403, 'a writer: 403');
[$status] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true], 'kaki');
check($status === 403, 'not even its look');
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
foreach ([
    [['folder' => 5], 400, 'bad-request'],
    [['folder' => 'y2026', 'folderRedirect' => 'no'], 400, 'bad-request'],
    [['folder' => 'y2026', 'confirm' => 3], 400, 'bad-request'],
    [['dropFolderRedirect' => '2026', 'folder' => 'x'], 400, 'bad-request'],
    [['dropFolderRedirect' => 'Bad Name'], 400, 'bad-request'],
    [['folder' => 'y2026'], 422, 'confirm-needed'],
    [['folder' => 'y2026', 'confirm' => '2027年'], 422, 'confirm-needed'],
    [['folder' => 'news', 'confirm' => '2026年'], 409, 'not-ready'],
] as [$input, $want, $reason]) {
    [$status, $body] = $http('POST', '/api/editions/2026/rename', $input);
    check($status === $want && ($body['reason'] ?? null) === $reason, 'refused: ' . $says($input) . ' → ' . $status . ' ' . $says($body));
}
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'x', 'dryRun' => true]);
check($status === 422 && ($body['reason'] ?? null) === 'folder-none' && is_string($body['message'] ?? null), 'the live one at the root has no public folder: 422 folder-none: ' . $says($body));
[$status, $body] = $http('POST', '/api/editions', ['id' => '2028', 'label' => '2028年', 'site' => ['blogTitle' => '2028年のブログ']]);
check($status === 200, '2028 made, with a blog: ' . $says($body));
[$status, $body] = $http('POST', '/api/editions/2028/rename', ['folder' => 'x', 'confirm' => '2028年']);
check($status === 422 && ($body['reason'] ?? null) === 'folder-none', 'nor one being prepared: 422 folder-none: ' . $says($body));
foreach ([
    'Bad' => 'folder-name', 'media' => 'folder-name', 'blog/x' => 'folder-name', '_wge' => 'folder-name', 'a/b/c' => 'folder-name', '-x' => 'folder-name',
    '2026/sub' => 'folder-name', 'news' => 'folder-taken', 'about' => 'folder-taken', 'linked' => 'folder-link', 'linked/in' => 'folder-link',
] as $name => $reason) {
    [$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => $name, 'dryRun' => true]);
    check($status === 200 && ($body['ready'] ?? null) === false && in_array($reason, $reasons($body), true) && is_string($body['problems'][0]['message'] ?? null), "{$name}: {$reason}: " . $says($body['problems'] ?? $body));
}
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => '2026', 'dryRun' => true]);
check($status === 200 && ($body['folder']['same'] ?? null) === true && ($body['changes'] ?? null) === [], 'the folder it is in: nothing changes');
// The time limit: where PHP's time cannot be lifted and is short, from the command line instead.
file_put_contents($data . '/php-limits.json', json_encode(['v' => 1, 'at' => 1, 'php' => PHP_VERSION, 'sapi' => 'cli-server', 'time' => ['limit' => 30, 'extend' => false], 'memory' => ['limit' => -1, 'raise' => null]]));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'confirm' => '2026年']);
check($status === 409 && ($body['reason'] ?? null) === 'edition-time-limit' && str_contains((string) ($body['message'] ?? ''), '--edition-rename 2026 --folder'), 'a short time limit: 409, the command line named: ' . $status . ' ' . $says($body));
[$status] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
[$status2, $body2] = $http('POST', '/api/editions/2028/rename', ['label' => '2028 年度']);
check($status === 200 && $status2 === 200, 'its look is not refused, nor a rename of the name tag alone');
unlink($data . '/php-limits.json');
$http('POST', '/api/editions/2028/rename', ['label' => '2028年']);
// The key of the edition the screen showed (edition-rename.md §9.5): another edition's refused, its look
// and the rename of its folder alike, checked under the lock; nothing moves.
$keys = array_map(static fn (array $e): ?string => $e['key'] ?? null, $listed());
check(is_string($keys['2026'] ?? null) && is_string($keys['2027'] ?? null) && $keys['2026'] !== $keys['2027'], 'each listed with its key: ' . $says($keys));
foreach ([['folder' => 'y2026', 'confirm' => '2026年'], ['folder' => 'y2026', 'dryRun' => true], ['folder' => 'y2026', 'folderRedirect' => false, 'id' => '2024', 'confirm' => '2026年']] as $input) {
    [$status, $body] = $http('POST', '/api/editions/2026/rename', $input, 'chief', ['X-WGE-Edition-Key: ' . $keys['2027']]);
    check($status === 409 && ($body['reason'] ?? null) === 'edition-changed' && !is_dir($siteDir . '/y2026'), 'another edition\'s key: ' . $says($input) . ' → 409 edition-changed, nothing moved: ' . $status . ' ' . $says($body));
}
[$code, $out] = $run(['--edition-rename', '2026', '--folder', 'y2026', '--dry-run']);
check($code === 0 && (json_decode($out, true)['ready'] ?? null) === true, 'the command line sends no key: as before');
// The server's lock: held by another, refused; its look waits for none.
$lock = fopen($data . '/.editions.lock', 'c');
flock($lock, LOCK_EX);
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'confirm' => '2026年']);
[$status2] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
flock($lock, LOCK_UN);
fclose($lock);
check($status === 409 && ($body['reason'] ?? null) === 'busy' && $status2 === 200, 'the server\'s lock held: 409 busy; its look as before: ' . $status . ' ' . $status2);
$now = $state();
check($now[0] === $before[0] && array_slice($now, 2) === array_slice($before, 2) && $rows("SELECT archive_path FROM editions WHERE id = '2026'") === [['2026']], 'none of them changed the site, the folders or the pages put: ' . $stateDiff($now, $before));

// ------------------------------------------------ each step made to fail (the command line): all put back
$before = $state();
foreach (['rename-folder' => null, 'rename-stubs' => null, 'rename-old' => null, 'rename-ledger' => null, 'rename-old ' => 'link,copy:2', 'copy' => 'copy:1'] as $step => $io) {
    $more = $io === null ? ['WGE_TEST_SWITCH_FAIL' => trim($step)] : ['WGE_TEST_SWITCH_IO' => $io];
    [$code, $out, $err] = $run(['--edition-rename', '2026', '--folder', 'y2026'], '', $more);
    $said = json_decode($out, true);
    check($code === 1 && ($said['reason'] ?? null) === 'rename-failed' && ($said['recovered'] ?? null) === true && is_string($said['backups']['2026'] ?? null), trim($step) . ($io === null ? '' : " ({$io})") . ' made to fail: rename-failed, recovered, a backup named: ' . $out . $err);
    check($state() === $before && !is_dir($siteDir . '/y2026') && $setAside() === [], '… and everything as it was: ' . $stateDiff($state(), $before));
}

// ------------------------------------------------ renamed, its old folder sending on (by default)
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
$switches = $table('edition_switches', 'n');
$note = (string) file_get_contents($siteDir . '/2026/extra/note.txt');
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'confirm' => '2026年'], 'chief', ['X-WGE-Edition-Key: ' . $keys['2026']]);
check($status === 200 && ($body['changed'] ?? null) === true && ($body['folder']['to'] ?? null) === 'y2026' && ($body['folderRedirect'] ?? null) === true && ($body['stubs']['count'] ?? 0) >= 2
    && ($body['leftInFolder'] ?? null) === ['hand.txt'] && ($body['folderRenamedFrom'] ?? null) === ['2026'] && ($body['edition']['archivePath'] ?? null) === 'y2026' && !isset($body['rootNotWritten']),
    'renamed y2026: ' . $status . ' ' . $says(array_diff_key((array) $body, ['editions' => 1])));
check(str_contains((string) @file_get_contents($siteDir . '/y2026/about/index.html'), '2026年の案内') && str_contains((string) @file_get_contents($siteDir . '/y2026/index.html'), 'media/' . $pictureFile)
    && is_file($siteDir . '/y2026/media/' . $pictureFile) && @file_get_contents($siteDir . '/y2026/extra/note.txt') === $note && str_contains((string) @file_get_contents($siteDir . '/y2026/about/index.html'), 'https://fest.example/y2026/about/'),
    'its pages, its picture and the operator\'s file copied at the switch, in y2026/ (its addresses there)');
$stub = (string) @file_get_contents($siteDir . '/2026/about/index.html');
check($sendsTo($siteDir . '/2026/about/index.html') === '../../y2026/about/' && str_contains($stub, '<link rel="canonical" href="https://fest.example/y2026/about/">') && str_contains($stub, 'noindex') && $sendsTo($siteDir . '/2026/index.html') === '../y2026/',
    'the old folder: a page sending each of its pages to the same page in the new one: ' . $stub);
check(is_file($siteDir . '/2026/hand.txt') && !is_dir($siteDir . '/2026/media') && !is_dir($siteDir . '/2026/extra'), 'the file put by hand stays; WGE\'s pictures and the file copied left it');
check($sendsTo($siteDir . '/about/index.html') === '../y2026/about/', 'the page at the root that sent about/ to 2026/ sends to y2026/ now');
check($rows("SELECT archive_path FROM editions WHERE id = '2026'") === [['y2026']] && $rows('SELECT old_path, new_path FROM folder_renames') === [['2026', 'y2026']]
    && $rows("SELECT archive_path, switch_n FROM moved_pages WHERE path = '2026/about/index.html'") === [['y2026', 0]] && $rows("SELECT archive_path FROM moved_pages WHERE path = 'about/index.html'") === [['y2026']],
    'the ledger, the old folder sending on, and the pages put: ' . $says([$table('folder_renames', 'old_path'), $table('moved_pages', 'path')]));
check($table('edition_switches', 'n') === $switches && $setAside() === [], 'not a switch (not recorded as one); nothing left set aside');
$list = $listed();
check(($list['2026']['archivePath'] ?? null) === 'y2026' && ($list['2026']['url'] ?? null) === 'https://fest.example/y2026/' && ($list['2026']['folderRenamedFrom'] ?? null) === ['2026'] && !isset($list['2027']['folderRenamedFrom']),
    'listed: its folder, its address, the old folder sending on to it: ' . $says($list['2026'] ?? null));
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'switch-changed', 'the switch before can no longer be taken back: ' . $says($body));
$oldFolder = $filesOf($siteDir . '/2026');
[$code, , $err] = $run(['--rebuild']);
check($code === 0 && $filesOf($siteDir . '/2026') === $oldFolder && $sendsTo($siteDir . '/2026/about/index.html') === '../../y2026/about/' && is_file($siteDir . '/y2026/about/index.html'),
    '--rebuild leaves the pages put in the old folder as they are: ' . $err);
[$status, $body] = $http('POST', '/api/editions/2028/switch/preview', ['archivePath' => '2026']);
check($status === 200 && in_array('archive-taken', $reasons($body), true), 'the old folder sending on is no other\'s (a switch may not keep one there): ' . $says($reasons($body)));

// ------------------------------------------------ back to its old folder: refused while another's file is there, then done
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => '2026', 'confirm' => '2026年']);
check($status === 409 && ($body['reason'] ?? null) === 'not-ready' && in_array('folder-taken', $reasons($body), true), 'back to 2026/ while the file put by hand is there: refused: ' . $says($body['problems'] ?? $body));
unlink($siteDir . '/2026/hand.txt');
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => '2026', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true, 'with only its own pages put there: ready: ' . $says($body['problems'] ?? $body));
$before = $state();
foreach (['rename-folder', 'rename-old'] as $step) {
    [$code, $out, $err] = $run(['--edition-rename', '2026', '--folder', '2026'], '', ['WGE_TEST_SWITCH_FAIL' => $step]);
    check($code === 1 && (json_decode($out, true)['recovered'] ?? null) === true && $state() === $before && $setAside() === [], "back to 2026/, made to fail at {$step}: its own pages put there back byte for byte: " . $out . $err . ' ' . $stateDiff($state(), $before));
}
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => '2026', 'confirm' => '2026年']);
check($status === 200 && ($body['folderRenamedFrom'] ?? null) === ['y2026'] && $sendsTo($siteDir . '/2026/about/index.html') === null && str_contains((string) @file_get_contents($siteDir . '/2026/about/index.html'), '2026年の案内')
    && $sendsTo($siteDir . '/y2026/about/index.html') === '../../2026/about/' && $sendsTo($siteDir . '/about/index.html') === '../2026/about/', 'back in 2026/: its pages there again, y2026/ sending on: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
check($table('folder_renames', 'old_path') !== [] && array_column($table('folder_renames', 'old_path'), 0) === ['y2026'] && $rows("SELECT COUNT(*) FROM moved_pages WHERE path LIKE '2026/%'") === [[0]], 'its own pages put in 2026/ are gone, and 2026 sends on no more');
// Back where the switch put it: taking the switch back would take 2026/ away, where y2026/ sends.
$before = $state();
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === false && in_array('folder-renamed', $reasons($body), true) && str_contains((string) ($body['problems'][0]['message'] ?? ''), 'y2026'), 'the switch\'s undo: refused while y2026/ sends to 2026/: ' . $says($body['problems'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 409 && ($body['reason'] ?? null) === 'not-ready' && $state() === $before, 'not taken back; nothing changed');

// ------------------------------------------------ 転送を削除
$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['dropFolderRedirect' => 'y2026']);
check($status === 403 && ($body['reason'] ?? null) === 'reauth' && is_dir($siteDir . '/y2026'), 'not confirmed again: refused, nothing taken away');
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
$before = $state();
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['dropFolderRedirect' => 'y2026'], 'chief', ['X-WGE-Edition-Key: ' . $keys['2027']]);
check($status === 409 && ($body['reason'] ?? null) === 'edition-changed' && $state() === $before, '転送を削除 with another edition\'s key: 409 edition-changed, nothing taken away: ' . $status . ' ' . $says($body));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['dropFolderRedirect' => 'y2026'], 'chief', ['X-WGE-Edition-Key: ' . $keys['2026']]);
check($status === 200 && ($body['dropped'] ?? null) === 'y2026' && ($body['removed'] ?? 0) >= 2 && !file_exists($siteDir . '/y2026') && $table('folder_renames', 'old_path') === [] && !isset($listed()['2026']['folderRenamedFrom']),
    'the pages put in y2026/ taken away, the folder with them: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['dropFolderRedirect' => 'y2026']);
check($status === 404 && ($body['reason'] ?? null) === 'redirect-unknown', 'again: none to take away');
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true, 'its name free again');

// ------------------------------------------------ not sending on: the old folder taken away
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'old26', 'folderRedirect' => false, 'confirm' => '2026年']);
check($status === 200 && ($body['folderRedirect'] ?? null) === false && !file_exists($siteDir . '/2026') && is_file($siteDir . '/old26/about/index.html') && $sendsTo($siteDir . '/about/index.html') === '../old26/about/'
    && $table('folder_renames', 'old_path') === [] && !isset($body['leftInFolder']), 'renamed old26 without sending on: 2026/ is gone, the root\'s page sends to old26/: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'archive/26', 'confirm' => '2026年']);
check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/archive/26/about/index.html'), 'https://fest.example/archive/26/about/') && $sendsTo($siteDir . '/old26/about/index.html') === '../../archive/26/about/'
    && $sendsTo($siteDir . '/about/index.html') === '../archive/26/about/', 'two names: archive/26/, old26/ sending there: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'p26', 'id' => '2025', 'label' => '2025 年度', 'confirm' => '2026年', 'redirect' => false]);
check($status === 200 && ($body['edition']['id'] ?? null) === '2025' && ($body['edition']['label'] ?? null) === '2025 年度' && ($body['edition']['archivePath'] ?? null) === 'p26' && is_file($siteDir . '/p26/about/index.html')
    && in_array(['kind' => 'site', 'from' => 'https://fest.example/archive/26/', 'to' => 'https://fest.example/p26/'], $body['changes'] ?? [], true) && in_array('editor', array_column($body['changes'] ?? [], 'kind'), true),
    'its id, name tag and folder at once, in one transaction: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
check($sendsTo($siteDir . '/archive/26/about/index.html') === '../../../p26/about/' && $sendsTo($siteDir . '/old26/about/index.html') === '../../p26/about/' && $sendsTo($siteDir . '/about/index.html') === '../p26/about/'
    && $rows('SELECT old_path, new_path FROM folder_renames ORDER BY old_path') === [['archive/26', 'p26'], ['old26', 'p26']] && ($body['folderRenamedFrom'] ?? null) === ['archive/26', 'old26'],
    'a → b → c: both old folders send to p26/, each from its own depth: ' . $says($table('folder_renames', 'old_path')));
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['dropFolderRedirect' => 'archive/26']);
check($status === 200 && !file_exists($siteDir . '/archive') && $rows('SELECT old_path FROM folder_renames') === [['old26']] && $rows("SELECT COUNT(*) FROM moved_pages WHERE path LIKE 'archive/%'") === [[0]],
    '転送を削除 of archive/26: its pages put, the folder and its first folder left empty go: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
// A new place of two names whose first folder is not there (zz/ of zz/y26), made to fail once written: the
// first folder the rename made goes too, and its name stays free.
$before = $state();
[$code, $out] = $run(['--edition-rename', '2025', '--folder', 'zz/y26'], '', ['WGE_TEST_SWITCH_FAIL' => 'rename-folder']);
check($code === 1 && (json_decode($out, true)['recovered'] ?? null) === true && !file_exists($siteDir . '/zz') && $state() === $before, 'zz/y26 made to fail: recovered, and zz/ (made by it) taken away: ' . $out . ' ' . json_encode(file_exists($siteDir . '/zz')));
[$status, $body] = $http('POST', '/api/editions/2025/rename', ['folder' => 'zz', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true, 'zz free after: ' . $says($body['problems'] ?? $body));

// ------------------------------------------------ in their own folders: a past one and the live one
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/editions/folders', ['folder' => 'f27', 'confirm' => '2027年']);
check($status === 200 && $sendsTo($siteDir . '/index.html') === 'f27/' && $sendsTo($siteDir . '/news/index.html') === '../f27/news/', 'the live 2027 moved to f27/: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
check($sitePage('/e/2028', 'top', '2028年のトップ', 'index.html', $section('2028年のトップ', "  <Text><Link href=\"/f27/news/\">去年のお知らせ</Link></Text>\n")) === 200, '2028\'s top page links a page of 2027\'s folder');
$http('POST', '/e/2028/api/pages/hello/load', ['initialSource' => "<Text>2028 年のこんにちは</Text>\n", 'meta' => ['title' => 'はじめまして', 'date' => '2026-12-01']]);
[$status] = $http('POST', '/e/2028/api/pages/hello/publish', ['revision' => 0]);
check($status === 200, 'and a post of its blog');
[$status, $body] = $http('POST', '/api/editions/2028/switch', ['folder' => 'f28', 'keepPosts' => ['hello']]);
check($status === 200 && ($body['ok'] ?? null) === true && $sendsTo($siteDir . '/index.html') === 'f28/', 'switched between folders: 2028 live in f28/, 2027 past in f27/: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
check(str_contains((string) @file_get_contents($siteDir . '/f28/index.html'), 'href="../f27/news/"'), '2028\'s link to f27/ goes up to the site\'s root');
$http('POST', '/e/2028/api/pages/part-404/load', ['initialSource' => $section('ページが見つかりません')]);
[$status] = $http('POST', '/e/2028/api/pages/part-404/publish', ['revision' => 0]);
check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /f28/404.html'), 'its page for addresses not found named in the site\'s block: ' . $status);
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'g27', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true && ($body['folder']['kind'] ?? null) === 'folder' && ($body['folder']['moved'] ?? 0) >= 1 && ($body['folder']['top'] ?? null) === false, 'a past one in its folder: its look: ' . $says($body['folder'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'g27', 'confirm' => '2027年']);
check($status === 200 && is_file($siteDir . '/g27/news/index.html') && $sendsTo($siteDir . '/f27/news/index.html') === '../../g27/news/' && $sendsTo($siteDir . '/news/index.html') === '../g27/news/'
    && $rows("SELECT folder FROM edition_folders WHERE id = '2027'") === [['g27']] && $rows("SELECT archive_path FROM editions WHERE id = '2027'") === [['g27']], 'renamed g27: its folder\'s row and its archive path, the pages put: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
[$code, , $err] = $run(['--rebuild']);
check($code === 0 && str_contains((string) @file_get_contents($siteDir . '/f28/index.html'), 'href="../f27/news/"') && $sendsTo($siteDir . '/f27/news/index.html') === '../../g27/news/',
    'written again: 2028\'s link to the old folder still goes up to the root, where its page sends on: ' . $err);
foreach (['g27' => 'folder-taken', 'f27' => 'folder-taken', 'news' => 'folder-taken'] as $name => $reason) {
    [$status, $body] = $http('POST', '/api/editions/2028/rename', ['folder' => $name, 'dryRun' => true]);
    check($status === 200 && in_array($reason, $reasons($body), true), "the live one may not take {$name}/: {$reason}: " . $says($body['problems'] ?? $body));
}
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
check($status === 409 && ($body['reason'] ?? null) === 'switch-changed', 'the switch between folders can no longer be taken back: ' . $says($body));
// The live one: the page at the site's top and the site's block follow; a step made to fail puts them back.
$before = $state();
$block = (string) file_get_contents($siteDir . '/.htaccess');
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'g28'], '', ['WGE_TEST_SWITCH_FAIL' => 'rename-top']);
check($code === 1 && (json_decode($out, true)['recovered'] ?? null) === true && $state() === $before && (string) file_get_contents($siteDir . '/.htaccess') === $block, 'the live one, made to fail at the page at the top: all as it was: ' . $out . ' ' . $stateDiff($state(), $before));
[$code, $out, $err] = $run(['--edition-rename', '2028', '--folder', 'g28']);
$said = json_decode($out, true);
check($code === 0 && ($said['edition']['folder'] ?? null) === 'g28' && !isset($said['rootNotWritten']) && $sendsTo($siteDir . '/index.html') === 'g28/' && $sendsTo($siteDir . '/f28/index.html') === '../g28/' && !is_file($siteDir . '/f28/404.html') && is_file($siteDir . '/g28/404.html'),
    'the live one renamed from the command line (no name tag typed): the site\'s top sends to g28/, f28/ sends on (no page put for 404.html): ' . $out . $err);
check(str_contains((string) file_get_contents($siteDir . '/.htaccess'), 'ErrorDocument 404 /g28/404.html') && !str_contains((string) file_get_contents($siteDir . '/.htaccess'), '/f28/404.html'), 'the site\'s block names the new folder\'s 404 page');
check(str_contains((string) @file_get_contents($siteDir . '/g28/blog/hello/index.html'), '2028 年のこんにちは') && is_file($siteDir . '/g28/blog/feed.xml') && $sendsTo($siteDir . '/f28/blog/hello/index.html') === '../../../g28/blog/hello/'
    && $sendsTo($siteDir . '/f28/blog/index.html') === '../../g28/blog/' && !file_exists($siteDir . '/f28/blog/feed.xml') && !isset($said['leftInFolder']), 'its blog in g28/, a page put at each of its pages in f28/ (none for the feed), nothing left there');
check($rows('SELECT id FROM top_page') === [['2028']], 'the page at the top still the live one\'s');
$audit = (string) file_get_contents($data . '/audit.jsonl');
check(str_contains($audit, '"actor":"#command-line","path":"/api/editions/2028/rename","status":200') && str_contains($audit, '"path":"/api/editions/2026/rename","status":200'), 'recorded, the command line\'s under #command-line');

// ------------------------------------------------ a private one: its names only
$servedBefore = (string) @file_get_contents($siteDir . '/g27/news/index.html');
[$status, $body] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'private']);
check($status === 200 && !is_file($siteDir . '/g27/news/index.html') && $rows("SELECT COUNT(*) FROM moved_pages_hidden WHERE archive_path = 'g27'")[0][0] >= 1, '2027 made private: g27/ emptied, the pages sending to it kept apart: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
// What it had written where it was served, left there (put back as a backup restored by hand would: its bytes
// as WebGenEngine wrote them, visibility_written), is swept from where it is served only (edition-rename.md
// §9.8): its public folder is not renamed while it is there, and says so; the operator's file there is said
// to stay. Once swept, it may be.
mkdir($siteDir . '/g27/news', 0775, true);
file_put_contents($siteDir . '/g27/news/index.html', $servedBefore);
file_put_contents($siteDir . '/g27/own.txt', 'the operator\'s');
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'h27', 'dryRun' => true]);
$problem = array_values(array_filter($body['problems'] ?? [], static fn (array $p): bool => ($p['reason'] ?? null) === 'private-left'))[0] ?? [];
check($servedBefore !== '' && $status === 200 && ($body['ready'] ?? null) === false && ($problem['path'] ?? null) === 'g27/news/index.html' && str_contains((string) ($problem['message'] ?? ''), '残ったファイルを削除')
    && ($body['folder']['left'] ?? null) === ['own.txt'] && str_contains(implode("\n", $body['folder']['notes'] ?? []), 'own.txt'), 'a page it had written left in g27/: not ready (private-left), the operator\'s file said to stay: ' . $says([$body['problems'] ?? $body, $body['folder']['left'] ?? null]));
$before = $state();
[$code, $out] = $run(['--edition-rename', '2027', '--folder', 'h27']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'not-ready' && $state() === $before, 'not renamed from the command line either: nothing changed: ' . substr($out, 0, 300));
unlink($siteDir . '/g27/own.txt');
[$status, $body] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'private', 'sweep' => true]);
check($status === 200 && ($body['swept'] ?? null) === 1 && !file_exists($siteDir . '/g27'), 'swept where it is served: the page left there taken away, g27/ with it: ' . $says(array_diff_key((array) $body, ['editions' => 1])));
$siteNow = $filesOf($siteDir);
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'h27', 'dryRun' => true]);
check($status === 200 && ($body['folder']['private'] ?? null) === true && ($body['folder']['redirect'] ?? null) === false && str_contains(implode("\n", $body['folder']['notes'] ?? []), '非公開'), 'its look says no file moves: ' . $says($body['folder'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'h27', 'confirm' => '2027年']);
$hidden = $rows("SELECT path, archive_path, html FROM moved_pages_hidden ORDER BY path");
check($status === 200 && $filesOf($siteDir) === $siteNow && $rows("SELECT folder FROM edition_folders WHERE id = '2027'") === [['h27']] && array_unique(array_column($hidden, 1)) === ['h27']
    && str_contains((string) ($hidden[0][2] ?? ''), 'h27/') && $rows("SELECT new_path FROM folder_renames WHERE old_path = 'f27'") === [['h27']] && $rows("SELECT COUNT(*) FROM folder_renames WHERE new_path = 'g27'") === [[0]], 'renamed h27: not a file of the site moved; the pages kept apart send to h27/: ' . $says([$body['ok'] ?? null, array_column($hidden, 0), $table('folder_renames', 'old_path')]));
[$status] = $http('POST', '/api/editions/2027/visibility', ['visibility' => 'public']);
check($status === 200 && is_file($siteDir . '/h27/news/index.html') && $sendsTo($siteDir . '/news/index.html') === '../h27/news/' && $sendsTo($siteDir . '/f27/news/index.html') === '../../h27/news/', 'shown again: written in h27/, the pages put back sending there');

// ------------------------------------------------ an address of its own: what the web server needs is said
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'k28', '--dry-run'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/']);
$said = json_decode($out, true);
$notes = implode("\n", $said['folder']['notes'] ?? []);
check($code === 0 && str_contains($notes, 'https://k28.fest.example/') && str_contains($notes, 'ドキュメントルート') && str_contains($notes, '古いアドレス（https://g28.fest.example/）')
    && in_array(['path' => 'g28/index.html', 'to' => 'https://k28.fest.example/'], $said['folder']['stubs']['sample'] ?? [], true), 'at an address of its own: the new address to serve, the old one kept to send on, the pages put sending there: ' . $out);
[$code, $out, $err] = $run(['--edition-rename', '2028', '--folder', 'k28'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/']);
$said = json_decode($out, true);
$block = (string) @file_get_contents($siteDir . '/.htaccess');
check($code === 0 && !isset($said['rootNotWritten']) && $sendsTo($siteDir . '/g28/index.html') === 'https://k28.fest.example/' && $sendsTo($siteDir . '/g28/blog/hello/index.html') === 'https://k28.fest.example/blog/hello/'
    && $sendsTo($siteDir . '/index.html') === 'https://k28.fest.example/', 'renamed at an address of its own: the pages put and the site\'s top send to https://k28.fest.example/: ' . $out . $err);
check(str_contains((string) @file_get_contents($siteDir . '/k28/.htaccess'), '# BEGIN WebGenEngine') && !file_exists($siteDir . '/g28/.htaccess') && str_contains($block, '# BEGIN WebGenEngine') && !str_contains($block, 'ErrorDocument 404') && !str_contains($block, 'RedirectMatch'),
    'its new folder has the block; the site\'s block names no 404 page nor old address (the host\'s): ' . $block);
foreach ([['--edition-rename', '2028', '--folder'], ['--edition-rename', '2028', '--folder', 'a', '--folder', 'b']] as $args) {
    [$code, , $err] = $run($args);
    check($code === 1 && str_contains($err, 'usage'), implode(' ', $args) . ': usage: ' . $err);
}

// ------------------------------------------------ a write begun before the live one moved (§9.6)
// It read the ledger and opened the live one in its folder as it began, and takes the shared lock after
// the rename let its lock go: refused (409), nothing written in the old folder (which the rename took away).
$hold = $root . '/hold';
$waitFor = static function (string $file): bool {
    for ($i = 0; $i < 200 && !is_file($file); $i++) {
        usleep(50_000);
    }
    return is_file($file);
};
$mediaNow = static fn (): array => array_map(static fn (string $f): string => substr($f, strlen($siteDir) + 1), array_merge(glob($siteDir . '/*/media/*') ?: [], glob($siteDir . '/media/*') ?: []));
$client = <<<'PHP'
[, $origin, $cookie, $out] = $argv;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Origin: {$origin}
Content-Type: application/json
X-WGE-Request: 1
Cookie: {$cookie}", 'content' => json_encode(['data' => base64_encode($png . 'held')]), 'ignore_errors' => true, 'timeout' => 60]]);
$text = @file_get_contents($origin . '/api/media', false, $context);
$head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
file_put_contents($out, (preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? $m[1] : '0') . "\n" . $text);
PHP;
$picturesBefore = $mediaNow();
touch($hold);
$proc = proc_open([PHP_BINARY, '-r', $client, '--', $origin, $cookies['chief'], $root . '/held.txt'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $clientPipes);
check($waitFor($hold . '.held'), 'a picture\'s upload waits before the shared lock (the tests\' hold)');
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'm28', '--no-redirect']);
unlink($hold);
proc_close($proc);
[$answer, $text] = explode("\n", (string) @file_get_contents($root . '/held.txt'), 2) + [1 => ''];
check($code === 0 && !file_exists($siteDir . '/k28') && is_dir($siteDir . '/m28'), 'meanwhile, the live one renamed k28 → m28, not sending on: ' . $out);
check($answer === '409' && (json_decode($text, true)['reason'] ?? null) === 'edition-switching' && !file_exists($siteDir . '/k28') && $mediaNow() === $picturesBefore,
    'the upload begun before it: 409 edition-switching, the old folder not made again, no picture written: ' . $answer . ' ' . $text . ' ' . $says(array_diff($mediaNow(), $picturesBefore)));
[$status, $body] = $http('POST', '/api/media', ['data' => base64_encode($png . 'after')]);
check($status === 200 && is_file($siteDir . '/m28/media/' . basename((string) ($body['src'] ?? 'x'))), 'sent again: in the new folder m28/: ' . $status . ' ' . $says($body));
// --rebuild the same way: begun before, it writes nothing once it has the lock.
@unlink($hold . '.held');
touch($hold);
$rebuild = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $entry, '--rebuild'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rebuildPipes, null, ['WGE_TEST_WRITE_HOLD' => $hold] + $env);
check($waitFor($hold . '.held'), '--rebuild waits before the shared lock');
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'n28', '--no-redirect']);
unlink($hold);
$rebuildOut = (string) stream_get_contents($rebuildPipes[1]);
$rebuildErr = (string) stream_get_contents($rebuildPipes[2]);
$rebuildCode = proc_close($rebuild);
check($code === 0 && $rebuildCode === 1 && str_contains($rebuildErr, 'try again') && !file_exists($siteDir . '/m28') && is_file($siteDir . '/n28/index.html'),
    '--rebuild begun before the live one moved m28 → n28: it ends (1) and writes nothing in m28/: ' . $rebuildCode . ' ' . $rebuildErr . $rebuildOut);

// ------------------------------------------------ links in the old folder's pictures (§9.2)
rename($siteDir . '/n28/media', $root . '/media-elsewhere');
symlink($root . '/media-elsewhere', $siteDir . '/n28/media');
[$status, $body] = $http('POST', '/api/editions/2028/rename', ['folder' => 'q28', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === false && in_array('folder-link', $reasons($body), true), 'its media/ a link: folder-link (no picture read through it): ' . $says($body['problems'] ?? $body));
unlink($siteDir . '/n28/media');
rename($root . '/media-elsewhere', $siteDir . '/n28/media');
// A picture a page uses, made a link (the operator's, to the same bytes elsewhere): refused, named (§9.7).
[$status, $body] = $http('POST', '/e/2028/api/media', ['data' => base64_encode($png . '2028')]);
$used = basename((string) ($body['src'] ?? ''));
check($status === 200 && $sitePage('/e/2028', 'pic', '会場の写真', 'pic/index.html', $section('会場の写真', "  <Image src=\"{$body['src']}\" alt=\"会場\" />\n")) === 200 && str_contains((string) @file_get_contents($siteDir . '/n28/pic/index.html'), 'media/' . $used), 'a page of 2028 uses a picture: ' . $used);
copy($siteDir . '/n28/media/' . $used, $root . '/picture-elsewhere.png');
unlink($siteDir . '/n28/media/' . $used);
symlink($root . '/picture-elsewhere.png', $siteDir . '/n28/media/' . $used);
$before = $state();
[$status, $body] = $http('POST', '/api/editions/2028/rename', ['folder' => 'q28', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === false && in_array('folder-link', $reasons($body), true) && str_contains(implode("\n", array_column($body['problems'] ?? [], 'message')), $used), 'that picture a link: folder-link, the picture named: ' . $says($body['problems'] ?? $body));
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'q28']);
check($code === 1 && (json_decode($out, true)['reason'] ?? null) === 'not-ready' && !file_exists($siteDir . '/q28') && $state() === $before, 'not renamed: nothing moved: ' . substr($out, 0, 300));
unlink($siteDir . '/n28/media/' . $used);
rename($root . '/picture-elsewhere.png', $siteDir . '/n28/media/' . $used);
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'q28']);
check($code === 0 && is_file($siteDir . '/q28/media/' . $used) && !is_link($siteDir . '/q28/media/' . $used) && str_contains((string) @file_get_contents($siteDir . '/q28/pic/index.html'), 'media/' . $used), 'the picture a file again: renamed, the picture with its page: ' . substr($out, 0, 300));
// ------------------------------------------------ 転送を削除 that fails: the pages taken away put back
$port2 = TestDb::freePort();
$origin2 = "http://127.0.0.1:{$port2}";
$failing = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port2}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $failingPipes, null, ['WGE_TEST_SWITCH_FAIL' => 'rename-drop', 'WGE_ORIGIN' => $origin2] + $env);
TestDb::waitForServer($failing, $port2);
$origin1 = $origin;
$origin = $origin2;
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
$before = $state();
[$status, $body] = $http('POST', '/api/editions/2028/rename', ['dropFolderRedirect' => 'n28']);
$origin = $origin1;
proc_terminate($failing);
proc_close($failing);
check($status === 500 && ($body['reason'] ?? null) === 'rename-failed' && ($body['recovered'] ?? null) === true && $state() === $before && $sendsTo($siteDir . '/n28/index.html') === '../q28/',
    '転送を削除 made to fail once its pages were taken away: 500 rename-failed, recovered, every page and row as it was: ' . $status . ' ' . $says($body) . ' ' . $stateDiff($state(), $before));
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
[$status, $body] = $http('POST', '/api/editions/2028/rename', ['dropFolderRedirect' => 'n28']);
check($status === 200 && $sendsTo($siteDir . '/n28/index.html') === null, 'then done: ' . $status);

// ------------------------------------------------ a ping that publishes a page at its time (§9.7)
// Where cron does not run, a ping publishes the pages whose time has come (Api::catchUp), with the site
// opened as the request began. Begun before the live one moved (q28 → r28, not sending on), it publishes
// nothing: no page in the old folder (made again); the next ping does, in the new one.
$due = time() + 3;
$http('POST', '/api/pages/later/load', ['initialSource' => $section('あとで公開'), 'meta' => ['title' => 'あとで公開', 'path' => 'later/index.html']]);
[$status, $body] = $http('POST', '/api/pages/later/schedule', ['revision' => 0, 'at' => (new DateTimeImmutable('@' . $due))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i:s')]);
check($status === 200, 'a page of the live one set to be published in 3 seconds: ' . $status . ' ' . $says($body));
while (time() <= $due) {
    usleep(200_000);
}
$pinger = <<<'PHP'
[, $origin, $cookie, $out] = $argv;
$context = stream_context_create(['http' => ['method' => 'GET', 'header' => "Origin: {$origin}\r\nX-WGE-Request: 1\r\nCookie: {$cookie}", 'ignore_errors' => true, 'timeout' => 60]]);
@file_get_contents($origin . '/api/ping', false, $context);
$head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
file_put_contents($out, $head[0] ?? '?');
PHP;
@unlink($hold . '.held');
touch($hold);
$proc = proc_open([PHP_BINARY, '-r', $pinger, '--', $origin, $cookies['chief'], $root . '/pinged.txt'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pingPipes);
check($waitFor($hold . '.held'), 'the ping waits (the tests\' hold) after the site was opened');
[$code, $out] = $run(['--edition-rename', '2028', '--folder', 'r28', '--no-redirect']);
unlink($hold);
proc_close($proc);
check($code === 0 && str_contains((string) @file_get_contents($root . '/pinged.txt'), ' 200') && !file_exists($siteDir . '/q28') && !file_exists($siteDir . '/r28/later/index.html'),
    'renamed q28 → r28 meanwhile: the ping answers 200, publishes nothing, and q28/ is not made again: ' . (string) @file_get_contents($root . '/pinged.txt') . ' ' . json_encode([file_exists($siteDir . '/q28'), glob($siteDir . '/q28/*') ?: []]));
[$status] = $http('GET', '/api/ping');
check($status === 200 && str_contains((string) @file_get_contents($siteDir . '/r28/later/index.html'), 'あとで公開') && !file_exists($siteDir . '/q28'), 'the next ping publishes it, in the new folder r28/');

// ------------------------------------------------ the pages a switch wrote over, sending to a folder renamed since (§9.8)
// Another server of its own: 2026 kept in 2026/ by a switch to 2027 (the root's about/ a page sending there),
// then a switch to 2028, whose about/ is written over that page (kept in its record, stubsReplaced, to be put
// back by its undo). 2026's public folder renamed after: taking the switch back would put back a page sending
// to a folder no edition has. Refused (folder-renamed) until 2026's folder has its name again; then taken back
// as before. The same for the move to folders, over the page a switch had put at the site's top.
$root2 = $root . '/second';
$data2 = $root2 . '/data';
$site2 = $root2 . '/site';
mkdir($data2, 0775, true);
mkdir($site2, 0775, true);
$port2 = TestDb::freePort();
$origin2 = "http://127.0.0.1:{$port2}";
$env2 = ['WGE_DATA' => $data2, 'WGE_SITE_DIR' => $site2, 'WGE_ORIGIN' => $origin2] + $env;
$run2 = static function (array $args) use ($entry, $data2, $env2): array {
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data2), $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env2);
    fwrite($pipes[0], "chief-password-1\n");
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};
[$code] = $run2(['--add-admin', 'chief']);
$server2 = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port2}", TestDb::entryRouter($data2, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes2, null, $env2);
TestDb::waitForServer($server2, $port2);
$origin = $origin2;
$rows2 = static function (string $sql) use ($data2): array {
    return (new PDO('sqlite:' . $data2 . '/wge.sqlite'))->query($sql)->fetchAll(PDO::FETCH_NUM);
};
$state2 = static fn (): array => [$filesOf($site2), $rows2('SELECT id, state, archive_path FROM editions ORDER BY id'), $rows2('SELECT * FROM moved_pages ORDER BY path'), $rows2('SELECT n, undone_at FROM edition_switches ORDER BY n'), $rows2("SELECT name FROM sqlite_master WHERE name = 'folder_renames'") === [] ? [] : $rows2('SELECT old_path, new_path FROM folder_renames ORDER BY old_path')];
$http('POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
$http('POST', '/api/account/reauth', ['password' => 'chief-password-1']);
check($code === 0 && $publish('', 'top', 'トップ', '') === 200 && $publish('', 'about', '2026年の案内', 'about') === 200, 'another server: its site at the root, with about/');
[$status] = $http('POST', '/api/editions', ['id' => '2027', 'label' => '2027年', 'first' => ['id' => '2026', 'label' => '2026年']]);
check($status === 200 && $publish('/e/2027', 'top', '2027年のトップ', '') === 200 && $publish('/e/2027', 'news', '2027年のお知らせ', 'news') === 200, '2027 made, its top page and news/');
[$status, $body] = $http('POST', '/api/editions/2027/switch', ['archivePath' => '2026']);
check($status === 200 && $sendsTo($site2 . '/about/index.html') === '../2026/about/', 'switched to 2027: about/ at the root sends to 2026/: ' . $says($body['reason'] ?? $body['ok'] ?? $body));
[$status] = $http('POST', '/api/editions', ['id' => '2028', 'label' => '2028年']);
check($status === 200 && $publish('/e/2028', 'about', '2028年の案内', 'about') === 200, '2028 made: its own about/, no top page');
[$status, $body] = $http('POST', '/api/editions/2028/switch', ['archivePath' => '2027']);
$record = json_decode((string) ($rows2('SELECT record FROM edition_switches WHERE n = 2')[0][0] ?? ''), true);
check($status === 200 && $sendsTo($site2 . '/about/index.html') === null && str_contains((string) @file_get_contents($site2 . '/about/index.html'), '2028年の案内') && $sendsTo($site2 . '/index.html') === '2027/'
    && array_column($record['stubsReplaced'] ?? [], 'archive_path', 'path') === ['about/index.html' => '2026'], 'switched to 2028: its about/ written over the page sending to 2026/ (kept in the record), the site\'s top sending to 2027/: ' . $says([$body['reason'] ?? $body['ok'] ?? null, $record['stubsReplaced'] ?? null]));
// 2026 renamed y2026 (sending on): the switch to 2028 is no longer taken back, and its look said so.
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true && str_contains(implode("\n", $body['folder']['notes'] ?? []), '直前の切り替え'), '2026\'s look: the last switch (to 2028, wrote over a page sending to 2026/) said to be no longer taken back: ' . $says($body['folder']['notes'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'confirm' => '2026年']);
check($status === 200 && ($body['changed'] ?? null) === true && is_file($site2 . '/y2026/about/index.html'), '2026 renamed y2026: ' . $says($body['reason'] ?? $body['ok'] ?? $body));
$before = $state2();
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
$problem = array_values(array_filter($body['problems'] ?? [], static fn (array $p): bool => ($p['reason'] ?? null) === 'folder-renamed'))[0] ?? [];
check($status === 200 && ($body['ready'] ?? null) === false && ($problem['path'] ?? null) === 'about/index.html' && str_contains((string) ($problem['message'] ?? ''), '2026/') && str_contains((string) ($problem['message'] ?? ''), 'y2026'),
    'its undo: refused (folder-renamed), the page and the folder named: ' . $says($body['problems'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 409 && ($body['reason'] ?? null) === 'not-ready' && $state2() === $before, 'not taken back: nothing changed: ' . $status . ' ' . $says($body['reason'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2026/rename', ['folder' => '2026', 'confirm' => '2026年']);
[$status2, $body2] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
check($status === 200 && $status2 === 200 && ($body2['ready'] ?? null) === true, '2026 back in 2026/: the undo ready again: ' . $says([$body['reason'] ?? null, $body2['problems'] ?? $body2]));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 200 && ($body['ok'] ?? null) === true && $sendsTo($site2 . '/about/index.html') === '../2026/about/' && $rows2("SELECT archive_path FROM moved_pages WHERE path = 'about/index.html'") === [['2026']] && str_contains((string) @file_get_contents($site2 . '/news/index.html'), '2027年のお知らせ'),
    'taken back: 2027 at the root again, about/ sending to 2026/ as before: ' . $says($body['reason'] ?? $body['ok'] ?? $body));
// The move to folders over the page a switch put at the site's top (2028 again, without a top page), then
// 2027's folder renamed without sending on: the move no longer taken back until 2027's name is its again.
[$status] = $http('POST', '/api/editions/2028/switch', ['archivePath' => '2027']);
[$status2, $body] = $http('POST', '/api/editions/folders', ['folder' => 'f28', 'confirm' => '2028年']);
$record = json_decode((string) ($rows2('SELECT record FROM edition_switches ORDER BY n DESC LIMIT 1')[0][0] ?? ''), true);
check($status === 200 && $status2 === 200 && $sendsTo($site2 . '/index.html') === 'f28/' && array_column($record['stubsReplaced'] ?? [], 'archive_path', 'path') === ['index.html' => '2027'],
    '2028 switched to again, then moved to f28/: the page at the top written over the page sending to 2027/ (kept in the record): ' . $says([$body['reason'] ?? $body['ok'] ?? null, $record['stubsReplaced'] ?? null]));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'y2027', 'folderRedirect' => false, 'dryRun' => true]);
check($status === 200 && ($body['ready'] ?? null) === true && str_contains(implode("\n", $body['folder']['notes'] ?? []), '直前の切り替え'), '2027\'s look: the move to folders said to be no longer taken back: ' . $says($body['folder']['notes'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => 'y2027', 'folderRedirect' => false, 'confirm' => '2027年']);
check($status === 200 && !file_exists($site2 . '/2027'), '2027 renamed y2027, not sending on: 2027/ gone: ' . $says($body['reason'] ?? $body['ok'] ?? $body));
$before = $state2();
[$status, $body] = $http('POST', '/api/editions/undo-switch', ['dryRun' => true]);
$problem = array_values(array_filter($body['problems'] ?? [], static fn (array $p): bool => ($p['reason'] ?? null) === 'folder-renamed'))[0] ?? [];
check($status === 200 && ($body['ready'] ?? null) === false && ($problem['path'] ?? null) === 'index.html' && str_contains((string) ($problem['message'] ?? ''), '2027/'), 'the move\'s undo: refused (folder-renamed): ' . $says($body['problems'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/undo-switch', []);
check($status === 409 && ($body['reason'] ?? null) === 'not-ready' && $state2() === $before, 'not taken back: nothing changed: ' . $status . ' ' . $says($body['reason'] ?? $body));
[$status, $body] = $http('POST', '/api/editions/2027/rename', ['folder' => '2027', 'folderRedirect' => false, 'confirm' => '2027年']);
[$status2, $body2] = $http('POST', '/api/editions/undo-switch', []);
check($status === 200 && $status2 === 200 && ($body2['ok'] ?? null) === true && $sendsTo($site2 . '/index.html') === '2027/' && $rows2("SELECT archive_path FROM moved_pages WHERE path = 'index.html'") === [['2027']],
    '2027 back in 2027/: the move taken back, the site\'s top sending to 2027/ again: ' . $says([$body['reason'] ?? null, $body2['reason'] ?? $body2['problems'] ?? null]));
proc_terminate($server2);
proc_close($server2);

proc_terminate($server);
proc_close($server);
removeTree($root);

foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}
echo 'php ' . PHP_VERSION . ' (edition rename, its folder): ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
