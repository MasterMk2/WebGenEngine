<?php
// Tests for the words of the editions' own part of the server in English (docs/design/admin-english.md
// §33). One story — editions made, copied, set, shown otherwise, switched, renamed, moved to folders,
// each undone, and what is refused on the way — told twice from nothing: once asked in Japanese, once
// in English (X-WGE-Lang; on the command line WGE_LANG), and once more with all that is looked at or
// refused asked in English and all that is done in Japanese. The answers differ in their words only: every
// one of those in English has no Japanese left, and those in Japanese are the table's. The site's files
// are the same, byte for byte (the pages put where others were are the site's, not the admin's). And no
// word said is kept: not in the database, the audit log or any other file of the data folder.
// Usage: php packages/server/test-edition-words.php (SQLite only: on MySQL a server keeps no editions)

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
    echo 'php ' . PHP_VERSION . " (edition words): skipped on MySQL (a server keeps no editions there)\n";
    exit(0);
}

$entry = __DIR__ . '/standalone-entry.php';
$top = sys_get_temp_dir() . '/wge-test-edition-words-' . bin2hex(random_bytes(4));
mkdir($top, 0775, true);
$port = TestDb::freePort();
$origin = "http://127.0.0.1:{$port}";
$section = static fn (string $title, string $more = ''): string => "<Section>\n  <Heading level=\"1\">{$title}</Heading>\n{$more}</Section>\n";
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

/** The files under a folder, a time in them left out (the two stories are not told at the same second). */
$filesOf = static function (string $dir) use (&$filesOf): array {
    $out = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        if (is_link("{$dir}/{$name}")) {
            $out[$name] = 'link';
        } elseif (is_dir("{$dir}/{$name}")) {
            foreach ($filesOf("{$dir}/{$name}") as $path => $text) {
                $out["{$name}/{$path}"] = $text;
            }
        } else {
            $out[$name] = preg_replace(['/\d{4}-\d{2}-\d{2}(T[\d:.]+(Z|[+-]\d{2}:\d{2}))?/', '/[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} [\d:]{8}/'], '(time)', (string) file_get_contents("{$dir}/{$name}"));
        }
    }
    return $out;
};

/**
 * The story told in a language ('mixed': looked at in English, done in Japanese): what each step was answered, the site's files after each that writes,
 * and the data folder at the end (its database read as text, its other files as they are).
 *
 * @return array{answers: array<string, array{0: int|string, 1: mixed}>, sites: array<string, array<string, string>>, kept: array<string, string>}
 */
$tell = static function (string $lang) use ($entry, $top, $port, $origin, $section, $png, $filesOf): array {
    $root = $top . '/' . $lang;
    $data = $root . '/data';
    $siteDir = $root . '/site';
    mkdir($data, 0775, true);
    mkdir($siteDir, 0775, true);
    $env = ['WGE_DATA' => $data, 'WGE_SITE_DIR' => $siteDir, 'WGE_ORIGIN' => $origin, 'WGE_SITE_URL' => 'https://fest.example/', 'WGE_SITE_NAME' => 'Synthetic Fest', 'WGE_SECOND_FACTOR' => 'optional', 'WGE_BACKUPS' => '0', 'WGE_SITE_HTACCESS' => 'always']
        + array_diff_key(getenv(), array_flip(['WGE_SITE_HTACCESS', 'WGE_ORIGIN', 'WGE_BASE', 'WGE_SITE_NAME', 'WGE_BLOG_TITLE', 'WGE_SITE_URL', 'WGE_TIME_ZONE', 'WGE_SITE_DIR', 'WGE_HOME', 'WGE_EDITION_URL', 'WGE_LANG', 'WGE_TEST_SWITCH_FAIL', 'WGE_TEST_SWITCH_IO']));
    $answers = [];
    $sites = [];
    // The language of the next request.
    $speaks = $lang === 'mixed' ? 'en' : $lang;
    // The command line, in the language: what it says on its two outputs.
    $run = static function (string $name, array $args, string $stdin = '', array $more = []) use ($entry, $data, $env, $lang, &$answers): int {
        $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', ...TestDb::entryArgs($data), $entry, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $more + ['WGE_LANG' => $lang] + $env);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        $answers[$name] = ['exit ' . $code, [json_decode($out, true) ?? explode("\n", $out), explode("\n", $err)]];
        return $code;
    };
    $run('an admin', ['--add-admin', 'chief'], "chief-password-1\n");
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", TestDb::entryRouter($data, $entry)], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    TestDb::waitForServer($server, $port);
    $cookie = '';
    // A request in the language, its answer kept under $name ('' : not kept).
    $ask = static function (string $name, string $method, string $path, ?array $input = null, array $more = []) use ($origin, &$speaks, &$cookie, &$answers): array {
        $headers = ["Origin: {$origin}", 'Content-Type: application/json', 'X-WGE-Request: 1', "X-WGE-Lang: {$speaks}", ...($cookie === '' ? [] : ["Cookie: {$cookie}"]), ...$more];
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $input === null ? '' : json_encode($input, JSON_UNESCAPED_UNICODE), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120]]);
        $text = @file_get_contents($origin . $path, false, $context);
        $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        foreach ($head as $line) {
            if (preg_match('/^Set-Cookie: (wge-session=[A-Za-z0-9_-]{43})/i', $line, $m) === 1) {
                $cookie = $m[1];
            }
        }
        $answer = [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? $text];
        if ($name !== '') {
            $answers[$name] = $answer;
        }
        return $answer;
    };
    // One that must be done, and the site's files after it.
    $do = static function (string $name, string $path, array $input) use ($ask, $lang, $siteDir, $filesOf, &$speaks, &$sites): array {
        $was = $speaks;
        $speaks = $lang === 'mixed' ? 'ja' : $lang;
        [$status, $body] = $ask($name, 'POST', $path, $input);
        $speaks = $was;
        check($status === 200 && ($body['ok'] ?? null) === true, "{$lang}: {$name}: done: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
        $sites[$name] = $filesOf($siteDir);
        return is_array($body) ? $body : [];
    };
    $publish = static function (string $prefix, string $id, string $title, string $path, string $more = '') use ($ask, $section, $lang): void {
        $ask('', 'POST', "{$prefix}/api/pages/{$id}/load", ['initialSource' => $section($title, $more)] + ($path === '' ? [] : ['meta' => ['title' => $title, 'path' => $path]]));
        if ($path === '') {
            $ask('', 'POST', "{$prefix}/api/pages/{$id}/meta", ['title' => $title, 'path' => '']);
        }
        [$status, $body] = $ask('', 'POST', "{$prefix}/api/pages/{$id}/publish", ['revision' => 0]);
        check($status === 200, "{$lang}: {$prefix}/{$path} published: {$status} " . json_encode($body, JSON_UNESCAPED_UNICODE));
    };

    $ask('', 'POST', '/api/login', ['name' => 'chief', 'password' => 'chief-password-1']);
    $ask('', 'POST', '/api/account/reauth', ['password' => 'chief-password-1']);
    [, $media] = $ask('', 'POST', '/api/media', ['data' => base64_encode($png)]);
    $publish('', 'top', 'Top', '', '  <Image src="' . ($media['src'] ?? '') . "\" alt=\"会場\" />\n  <Text><Link href=\"/about/\">案内</Link>のページ</Text>\n");
    $publish('', 'about', 'About', 'about/index.html');
    $publish('', 'map', 'Map', 'map/index.html');
    file_put_contents($siteDir . '/robots.txt', "User-agent: *\n");
    mkdir($siteDir . '/extra', 0775, true);
    file_put_contents($siteDir . '/extra/note.txt', 'the operator\'s note');
    mkdir($root . '/elsewhere', 0775, true);
    symlink($root . '/elsewhere', $siteDir . '/linked');

    // ------------------------------------------------ made, and what is refused
    $first = ['id' => '2026', 'label' => 'Fest 2026'];
    $new = ['id' => '2027', 'label' => 'Fest 2027', 'first' => $first];
    $ask('made: dryRun', 'POST', '/api/editions', ['dryRun' => 1] + $new);
    $ask('made: dryRun without copy', 'POST', '/api/editions', ['dryRun' => true] + $new);
    $ask('made: id', 'POST', '/api/editions', ['id' => '20 27'] + $new);
    $ask('made: label', 'POST', '/api/editions', ['label' => str_repeat('x', 200)] + $new);
    $ask('made: first', 'POST', '/api/editions', ['first' => ['id' => '2026']] + $new);
    $ask('made: site', 'POST', '/api/editions', ['site' => 'x'] + $new);
    $ask('made: site field', 'POST', '/api/editions', ['site' => ['colour' => 'x']] + $new);
    $ask('made: site value', 'POST', '/api/editions', ['site' => ['name' => 7]] + $new);
    $ask('made: files and copy', 'POST', '/api/editions', ['filesFrom' => '2026', 'copy' => ['from' => '2026']] + $new);
    foreach (['not an object' => 'x', 'field' => ['colour' => 1], 'from' => ['pages' => true], 'pages' => ['from' => '2026', 'pages' => 'x'], 'entries' => ['from' => '2026', 'entries' => 'x'], 'an entry' => ['from' => '2026', 'entries' => [7]], 'entries, not the look' => ['from' => '2026', 'look' => false, 'entries' => ['talk']], 'a type it has not' => ['from' => '2026', 'entries' => ['talk']]] as $what => $copy) {
        $ask("copied: {$what}", 'POST', '/api/editions', ['copy' => $copy] + $new);
    }
    $do('made', '/api/editions', $new);
    $ask('copied: another kind of site', 'POST', '/api/editions', ['id' => '2028', 'label' => 'Fest 2028', 'site' => ['blogTitle' => 'Diary'], 'copy' => ['from' => '2027']]);
    mkdir($data . '/editions/2031', 0775, true);
    file_put_contents($data . '/editions/2031/left.txt', 'left');
    $ask('made: a folder left', 'POST', '/api/editions', ['id' => '2031', 'label' => 'Fest 2031']);
    $publish('/e/2027', 'news', 'News', 'news/index.html', "  <Text>お知らせです</Text>\n");
    $publish('/e/2027', 'about27', 'About 2027', 'about/index.html');
    $do('copied', '/api/editions', ['id' => '2028', 'label' => 'Fest 2028', 'copy' => ['from' => '2027']]);
    $ask('undo, looked at: none', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    $do('made to be removed', '/api/editions', ['id' => '2030', 'label' => 'Fest 2030']);
    $ask('renamed: another since it was opened', 'POST', '/api/editions/2030/rename', ['label' => 'x'], ['X-WGE-Edition-Key: 1-000000000000']);
    $do('renamed: one being prepared', '/api/editions/2030/rename', ['id' => '2030b', 'redirect' => false]);
    $ask('made: a folder of one renamed', 'POST', '/api/editions', ['id' => '2030', 'label' => 'x']);

    // ------------------------------------------------ settings, data types, taken off the list
    [, $read] = $ask('', 'GET', '/api/editions/2027/settings');
    $settings = is_array($read['settings'] ?? null) ? $read['settings'] : [];
    $hash = $read['hash'] ?? null;
    $ask('settings: hash', 'POST', '/api/editions/2027/settings', ['settings' => $settings, 'expectedHash' => 'abc']);
    $ask('settings: object', 'POST', '/api/editions/2027/settings', ['settings' => ['a', 'b'], 'expectedHash' => $hash]);
    $ask('settings: field', 'POST', '/api/editions/2027/settings', ['settings' => ['colour' => 'x'], 'expectedHash' => $hash]);
    $ask('settings: value', 'POST', '/api/editions/2027/settings', ['settings' => ['name' => 7], 'expectedHash' => $hash]);
    $ask('settings: changed since', 'POST', '/api/editions/2027/settings', ['settings' => $settings, 'expectedHash' => str_repeat('0', 64)]);
    $ask('settings: name emptied', 'POST', '/api/editions/2027/settings', ['settings' => ['name' => ''] + $settings, 'expectedHash' => $hash]);
    $ask('', 'POST', '/e/2030b/api/pages/draft/load', ['initialSource' => $section('Draft')]);
    [, $read30] = $ask('', 'GET', '/api/editions/2030b/settings');
    $ask('settings: a blog where a page has no address', 'POST', '/api/editions/2030b/settings', ['settings' => ['blogTitle' => 'Diary'] + ($read30['settings'] ?? []), 'expectedHash' => $read30['hash'] ?? null]);
    foreach (['2027', '2028'] as $id) {
        [, $readOf] = $ask('', 'GET', "/api/editions/{$id}/settings");
        $do("settings: a blog of {$id}", "/api/editions/{$id}/settings", ['settings' => ['blogTitle' => 'Diary'] + ($readOf['settings'] ?? []), 'expectedHash' => $readOf['hash'] ?? null]);
    }
    [, $readOf] = $ask('', 'GET', '/api/editions/2027/settings');
    $ask('settings: blog emptied', 'POST', '/api/editions/2027/settings', ['settings' => ['blogTitle' => ''] + ($readOf['settings'] ?? []), 'expectedHash' => $readOf['hash'] ?? null]);
    $publish('/e/2028', 'hello', 'Hello', '');
    $ask('removed: the first', 'POST', '/api/editions/2026/remove', ['confirm' => '2026']);
    $ask('removed: not confirmed', 'POST', '/api/editions/2030b/remove', []);
    $do('removed', '/api/editions/2030b/remove', ['confirm' => '2030b']);

    // ------------------------------------------------ how one is shown
    $ask('shown: what', 'POST', '/api/editions/2027/visibility', ['visibility' => 'secret']);
    $ask('shown: sweep', 'POST', '/api/editions/2027/visibility', ['visibility' => 'private', 'sweep' => 'x']);
    $ask('shown: sweep, public', 'POST', '/api/editions/2027/visibility', ['visibility' => 'public', 'sweep' => true]);
    $ask('shown: the live one stopped, not confirmed', 'POST', '/api/editions/2026/visibility', ['visibility' => 'private']);
    $do('shown: the live one stopped', '/api/editions/2026/visibility', ['visibility' => 'private', 'confirm' => 'Fest 2026']);
    $ask('switch, looked at: from a stopped one', 'POST', '/api/editions/2027/switch/preview', ['archivePath' => '2026']);
    $ask('folders, looked at: a stopped one', 'POST', '/api/editions/folders', ['folder' => '2026', 'dryRun' => true]);
    $do('shown: the live one public again', '/api/editions/2026/visibility', ['visibility' => 'noindex']);
    $do('shown: the one being prepared, not to search engines', '/api/editions/2027/visibility', ['visibility' => 'noindex']);

    // ------------------------------------------------ switched
    $look = static fn (string $name, array $input): array => $ask('switch, looked at: ' . $name, 'POST', '/api/editions/2027/switch/preview', $input);
    $look('a folder for the live one at the top', ['folder' => '2027']);
    $look('no folder', []);
    $look('a folder of no form', ['archivePath' => 'blog']);
    $look('copy', ['archivePath' => '2026', 'copy' => 'x']);
    $look('stubs', ['archivePath' => '2026', 'stubs' => 'x']);
    $look('a folder there', ['archivePath' => 'extra']);
    $look('through a link', ['archivePath' => 'linked/2026']);
    $look('a page of the new one there', ['archivePath' => 'news']);
    $look('what cannot be copied', ['archivePath' => '2026', 'copy' => ['../x', 'media', 'linked', 'nothing', 'about/index.html']]);
    $look('posts', ['archivePath' => '2026', 'keepPosts' => ['x'], 'dropPosts' => ['x']]);
    file_put_contents($siteDir . '/news.txt', 'x');
    mkdir($siteDir . '/news', 0775, true);
    file_put_contents($siteDir . '/news/index.html', 'by hand');
    $look('a file by hand in the way', ['archivePath' => '2026']);
    unlink($siteDir . '/news/index.html');
    rmdir($siteDir . '/news');
    $ask('switch: of the live one', 'POST', '/api/editions/2026/switch/preview', ['archivePath' => '2026']);
    $look('as it will be', ['archivePath' => '2026', 'copy' => ['extra']]);
    $lock = fopen($data . '/.editions.lock', 'c');
    flock($lock, LOCK_EX);
    $ask('switch: busy', 'POST', '/api/editions/2027/switch', ['archivePath' => '2026', 'copy' => ['extra']]);
    $ask('renamed: busy', 'POST', '/api/editions/2028/rename', ['label' => 'x']);
    $ask('shown: busy', 'POST', '/api/editions/2028/visibility', ['visibility' => 'public']);
    $ask('removed: busy', 'POST', '/api/editions/2028/remove', ['confirm' => '2028']);
    flock($lock, LOCK_UN);
    fclose($lock);
    $do('switched', '/api/editions/2027/switch', ['archivePath' => '2026', 'copy' => ['extra'], 'retire' => ['robots.txt']]);
    foreach (range(1, 7) as $i) {
        file_put_contents($siteDir . "/2026/hand{$i}.txt", 'put by hand');
    }
    $ask('settings: the first\'s', 'POST', '/api/editions/2026/settings', ['settings' => ['name' => 'x'], 'expectedHash' => null]);
    $next = static fn (string $name, array $input): array => $ask('the next switch, looked at: ' . $name, 'POST', '/api/editions/2028/switch/preview', $input);
    $next('over a past one', ['archivePath' => '2026']);
    $next('a page put there, a post not chosen', ['archivePath' => '2027', 'copy' => ['map/index.html']]);
    $next('posts it has not', ['archivePath' => '2027', 'keepPosts' => ['x'], 'dropPosts' => ['x', 'hello']]);
    $do('made: the one after', '/api/editions', ['id' => '2029', 'label' => 'Fest 2029']);
    $ask('removed: a past one', 'POST', '/api/editions/2027/remove', ['confirm' => '2027']);
    $ask('undo, looked at', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    // What was retired: gone from where it is kept, another put where it was.
    $retired = static function (string $name) use ($ask, $data, $siteDir): void {
        $dirs = glob($data . '/switch-retired/*') ?: [];
        $dir = (string) end($dirs);
        rename($dir, $dir . '-away');
        $ask("undo, looked at: {$name}, not kept", 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
        rename($dir . '-away', $dir);
        file_put_contents($siteDir . '/robots.txt', 'another');
        $ask("undo, looked at: {$name}, another there", 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
        unlink($siteDir . '/robots.txt');
    };
    $retired('switched');

    // ------------------------------------------------ renamed: its names and its folder
    foreach (['a field' => ['colour' => 'x'], 'dryRun' => ['label' => 'x', 'dryRun' => 1], 'dropRedirect with more' => ['dropRedirect' => '2025', 'label' => 'x'], 'dropFolderRedirect with more' => ['dropFolderRedirect' => 'x', 'label' => 'x'], 'nothing' => [], 'folder' => ['folder' => 7], 'confirm' => ['folder' => 'x', 'confirm' => 7],
        'label' => ['label' => str_repeat('x', 200)], 'id' => ['id' => 'A B'], 'an id taken' => ['id' => '2027'], 'no such redirect' => ['dropRedirect' => '2020'], 'no such folder redirect' => ['dropFolderRedirect' => 'y20'], 'not confirmed' => ['folder' => 'y2026'],
        'a folder of no form' => ['folder' => 'blog', 'dryRun' => true], 'within its own' => ['folder' => '2026/old', 'dryRun' => true], 'a page of the live one' => ['folder' => 'news', 'dryRun' => true], 'a folder there' => ['folder' => 'extra', 'dryRun' => true], 'a stub\'s' => ['folder' => 'map', 'dryRun' => true], 'through a link' => ['folder' => 'linked/x', 'dryRun' => true],
        'looked at' => ['folder' => 'y2026', 'dryRun' => true], 'looked at, not sending on' => ['folder' => 'y2026', 'folderRedirect' => false, 'dryRun' => true]] as $what => $input) {
        $ask("renamed: {$what}", 'POST', '/api/editions/2026/rename', $input);
    }
    $ask('renamed: the live one at the top', 'POST', '/api/editions/2027/rename', ['folder' => 'x', 'dryRun' => true]);
    $ask('renamed: one being prepared', 'POST', '/api/editions/2028/rename', ['folder' => 'x', 'dryRun' => true]);
    symlink($root . '/elsewhere', $siteDir . '/2026/media/linked');
    $ask('renamed: a link among its pictures', 'POST', '/api/editions/2026/rename', ['folder' => 'y2026', 'dryRun' => true]);
    unlink($siteDir . '/2026/media/linked');
    $do('renamed', '/api/editions/2026/rename', ['folder' => 'y2026', 'id' => '2026a', 'confirm' => 'Fest 2026']);
    $ask('made: an old address', 'POST', '/api/editions', ['id' => '2026', 'label' => 'x']);
    $ask('undo, looked at: renamed since', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    $ask('renamed: back, a file by hand there', 'POST', '/api/editions/2026a/rename', ['folder' => '2026', 'dryRun' => true]);
    foreach (range(1, 7) as $i) {
        unlink($siteDir . "/2026/hand{$i}.txt");
    }
    $ask('renamed: another to one sending on', 'POST', '/api/editions/2028/switch/preview', ['archivePath' => '2026']);
    $do('renamed: back', '/api/editions/2026a/rename', ['folder' => '2026', 'confirm' => 'Fest 2026']);
    $do('shown: a past one, private', '/api/editions/2026a/visibility', ['visibility' => 'private', 'confirm' => 'Fest 2026']);
    $ask('renamed: a private one, looked at', 'POST', '/api/editions/2026a/rename', ['folder' => 'z2026', 'dryRun' => true]);
    $ask('undo, looked at: private', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    if (!is_dir($siteDir . '/2026')) {
        mkdir($siteDir . '/2026', 0775, true);
    }
    file_put_contents($siteDir . '/2026/index.html', 'by hand');
    $ask('shown: a file by hand in the way', 'POST', '/api/editions/2026a/visibility', ['visibility' => 'public']);
    unlink($siteDir . '/2026/index.html');
    $do('shown: a past one, public', '/api/editions/2026a/visibility', ['visibility' => 'public']);

    // ------------------------------------------------ each to its folder, the page at the site's top
    $ask('top: not in folders yet', 'POST', '/api/editions/top', ['id' => '2027']);
    foreach (['folder' => ['folder' => 7], 'of no form' => ['folder' => 'a/b'], 'one there' => ['folder' => 'extra'], 'one used' => ['folder' => '2026'], 'as it will be' => ['folder' => 'f27']] as $what => $input) {
        $ask("folders, looked at: {$what}", 'POST', '/api/editions/folders', $input + ['dryRun' => true]);
    }
    $run('command: folders at an address each, looked at', ['--edition-folders', '--folder', 'f27', '--dry-run'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/']);
    $run('command: folders, a name that is another host', ['--edition-folders', '--folder', 'www', '--dry-run'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/', 'WGE_SITE_URL' => 'https://www.fest.example/']);
    file_put_contents($siteDir . '/robots.txt', "User-agent: *\n");
    $ask('folders: not confirmed', 'POST', '/api/editions/folders', ['folder' => 'f27']);
    $do('folders', '/api/editions/folders', ['folder' => 'f27', 'retire' => ['robots.txt'], 'confirm' => 'Fest 2027']);
    $retired('folders');
    $top = (string) file_get_contents($siteDir . '/index.html');
    file_put_contents($siteDir . '/index.html', 'by hand');
    $ask('undo, looked at: the move to folders, the top changed by hand', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    file_put_contents($siteDir . '/index.html', $top);
    $ask('folders: again', 'POST', '/api/editions/folders', ['folder' => 'g27', 'dryRun' => true]);
    $ask('top: id', 'POST', '/api/editions/top', ['id' => 7]);
    $ask('top: one being prepared', 'POST', '/api/editions/top', ['id' => '2028']);
    $ask('shown: the live one, the top\'s, not confirmed', 'POST', '/api/editions/2027/visibility', ['visibility' => 'private']);
    $ask('renamed: the live one, of no form', 'POST', '/api/editions/2027/rename', ['folder' => 'a/b', 'dryRun' => true]);
    $ask('renamed: the live one, looked at', 'POST', '/api/editions/2027/rename', ['folder' => 'g27', 'dryRun' => true]);
    $folder = static fn (string $name, array $input): array => $ask('switch in folders, looked at: ' . $name, 'POST', '/api/editions/2028/switch/preview', $input);
    $folder('no folder', []);
    $folder('what it has no use for', ['archivePath' => 'x']);
    $folder('one used', ['folder' => 'f27']);
    $folder('of no form', ['folder' => 'media']);
    $folder('a post not chosen', ['folder' => 'f28']);
    $folder('as it will be', ['folder' => 'f28', 'keepPosts' => ['hello']]);
    $do('shown: the live one in its folder, stopped', '/api/editions/2027/visibility', ['visibility' => 'private', 'confirm' => 'Fest 2027']);
    $folder('from a stopped one', ['folder' => 'f28', 'keepPosts' => ['hello']]);
    $do('shown: the live one in its folder, public again', '/api/editions/2027/visibility', ['visibility' => 'public']);
    $top = (string) file_get_contents($siteDir . '/index.html');
    file_put_contents($siteDir . '/index.html', 'by hand');
    $folder('the top changed by hand', ['folder' => 'f28']);
    $ask('top: changed by hand', 'POST', '/api/editions/top', ['id' => '2027']);
    unlink($siteDir . '/index.html');
    $folder('no top', ['folder' => 'f28']);
    file_put_contents($siteDir . '/index.html', $top);
    $do('switched in folders', '/api/editions/2028/switch', ['folder' => 'f28', 'keepPosts' => ['hello']]);
    $ask('undo in folders, looked at', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    $do('top: the past one', '/api/editions/top', ['id' => '2027']);
    $ask('shown: the past one at the top, not confirmed', 'POST', '/api/editions/2027/visibility', ['visibility' => 'private']);
    $ask('shown: the live one, not the top\'s, not confirmed', 'POST', '/api/editions/2028/visibility', ['visibility' => 'private']);
    $ask('switch in folders, looked at: the top another\'s', 'POST', '/api/editions/2029/switch/preview', ['folder' => 'f29']);
    $do('top: the live one again', '/api/editions/top', ['id' => '2028']);
    $top = (string) file_get_contents($siteDir . '/index.html');
    file_put_contents($siteDir . '/index.html', 'by hand');
    $ask('undo in folders, looked at: the top changed by hand', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    file_put_contents($siteDir . '/index.html', $top);
    $ask('renamed in folders, looked at', 'POST', '/api/editions/2028/rename', ['folder' => 'g28', 'dryRun' => true]);
    $do('renamed in folders', '/api/editions/2028/rename', ['folder' => 'g28', 'confirm' => 'Fest 2028']);
    $do('renamed in folders: back', '/api/editions/2028/rename', ['folder' => 'f28', 'confirm' => 'Fest 2028']);
    $ask('undo in folders, looked at: an old folder sending on', 'POST', '/api/editions/undo-switch', ['dryRun' => true]);
    $do('renamed in folders: the old folder no longer sending on', '/api/editions/2028/rename', ['dropFolderRedirect' => 'g28']);
    $do('undone', '/api/editions/undo-switch', []);

    // ------------------------------------------------ the same from the command line
    $run('command: switch, looked at', ['--edition-switch', '2028', '--folder', 'f28', '--dry-run']);
    $run('command: switch, no folder', ['--edition-switch', '2028', '--dry-run']);
    $run('command: rename, looked at', ['--edition-rename', '2026a', '--folder', 'z26', '--dry-run']);
    $run('command: rename, taken', ['--edition-rename', '2026a', '--folder', 'f27', '--dry-run']);
    $run('command: rename at an address each, looked at', ['--edition-rename', '2027', '--folder', 'g27', '--dry-run'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/']);
    $run('command: in folders at an address each, looked at', ['--edition-switch', '2028', '--folder', 'f28', '--keep-posts', 'hello', '--dry-run'], '', ['WGE_EDITION_URL' => 'https://{folder}.fest.example/']);
    $code = $run('command: switch', ['--edition-switch', '2028', '--folder', 'f28', '--keep-posts', 'hello']);
    $sites['command: switch'] = $filesOf($siteDir);
    check($code === 0, "{$lang}: switched from the command line: " . json_encode($answers['command: switch'], JSON_UNESCAPED_UNICODE));
    $run('command: rename', ['--edition-rename', '2026a', '--folder', 'z26']);
    $sites['command: rename'] = $filesOf($siteDir);
    $run('command: undo, renamed since', ['--edition-switch-undo', '--dry-run']);

    // The log says so much of who and what: path and status, never a sentence.
    $answers['the editions'] = $ask('', 'GET', '/api/editions');
    proc_terminate($server);
    proc_close($server);
    $kept = [];
    foreach ([$data . '/wge.sqlite', ...(glob($data . '/editions/*/wge.sqlite') ?: [])] as $file) {
        $db = new PDO('sqlite:' . $file);
        foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $kept[substr($file, strlen($data) + 1) . ' ' . $table] = implode("\n", array_map(static fn (array $r): string => implode("\n", array_map('strval', $r)), $db->query('SELECT * FROM "' . $table . '"')->fetchAll(PDO::FETCH_NUM)));
        }
        $db = null;
    }
    foreach ($filesOf($data) as $path => $text) {
        if (!str_contains(basename($path), 'wge.sqlite')) {
            $kept[$path] = $text;
        }
    }
    return ['answers' => $answers, 'sites' => $sites, 'kept' => $kept];
};

$ja = $tell('ja');
$en = $tell('en');
$mixed = $tell('mixed');

// What differs between two answers of the same step: [where, in Japanese, in English], and where the
// two are of another shape. A value made anew each time is no word.
$differ = static function (mixed $a, mixed $b, string $at = '') use (&$differ): array {
    if (is_array($a) && is_array($b)) {
        $out = array_keys($a) === array_keys($b) ? [] : [[$at . ' (another shape)', $a, $b]];
        foreach (array_intersect_key($a, $b) as $key => $_) {
            $out = array_merge($out, in_array($key, ['key', 'token', 'hash', 'viewUrl', 'viewLink', 'at', 'switchedAt', 'renamedAt', 'createdAt'], true) ? [] : $differ($a[$key], $b[$key], $at . '/' . $key));
        }
        return $out;
    }
    // (A copy's name has its time, and a number where two are made in the same second.)
    $timeless = static fn (mixed $v): mixed => is_string($v) ? preg_replace('/\d{8}-\d{6}(-manual(-\d+)?)?/', '(time)', $v) : $v;
    return $timeless($a) === $timeless($b) ? [] : [[$at, $a, $b]];
};
$japanese = static fn (mixed $s): bool => preg_match('/[\x{3000}-\x{30FF}\x{3400}-\x{9FFF}\x{FF01}-\x{FF60}]/u', (string) json_encode($s, JSON_UNESCAPED_UNICODE)) === 1;
$said = [];
check(array_keys($ja['answers']) === array_keys($en['answers']), 'the same steps');
foreach ($ja['answers'] as $name => [$status, $body]) {
    [$statusEn, $bodyEn] = $en['answers'][$name] ?? [null, null];
    check($statusEn === $status, "{$name}: the same status in both languages: {$status}, {$statusEn}");
    check(!$japanese($bodyEn), "{$name}: no Japanese in the answer in English: " . json_encode($bodyEn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $odd = [];
    foreach ($differ($body, $bodyEn) as [$at, $a, $b]) {
        if (is_string($a) && is_string($b) && $japanese($a) && !preg_match('/\{[A-Za-z]+\}|editions\.[a-z]/', $a . $b)) {
            $said[$b] = $a;
        } else {
            $odd[] = [$at, $a, $b];
        }
    }
    check($odd === [], "{$name}: the two answers differ in their words only: " . json_encode($odd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
// Which of the table's words were said: a sentence of English found by its words between its places.
$table = json_decode((string) file_get_contents(__DIR__ . '/words/en/editions.json'), true);
$heard = [];
foreach ($table as $key => $forms) {
    foreach (is_array($forms) ? $forms : [$forms] as $form) {
        $like = '/' . preg_replace('/\\\\\{[A-Za-z][A-Za-z0-9]*\\\\\}/', '.+', preg_quote($form, '/')) . '/u';
        foreach ($said as $b => $_) {
            if (strlen($form) > 8 && preg_match($like, (string) $b) === 1) {
                $heard[$key] = true;
            }
        }
    }
}
check(count($heard) >= 115, 'the story says most of the table\'s words: ' . count($heard) . ' of ' . count($table) . ', not: ' . implode(' ', array_diff(array_keys($table), array_keys($heard))));

check(array_filter($said, static fn (string $a, string|int $b): bool => str_starts_with((string) $b, '7 files ') && str_contains((string) $b, 'hand4.txt, hand5.txt, and more') && str_contains($a, '7 件: ') && str_contains($a, 'hand4.txt、hand5.txt ほか'), ARRAY_FILTER_USE_BOTH) !== [],
    'names in a row as each language puts them; past five, that there are more; how many, as the language counts');

// ------------------------------------------------ the site: the same bytes
foreach ($ja['sites'] as $name => $files) {
    $of = $en['sites'][$name] ?? [];
    $other = array_values(array_unique(array_merge(array_keys(array_diff_assoc($files, $of)), array_keys(array_diff_assoc($of, $files)))));
    check($other === [] && count($files) > 3, "{$name}: asked in English, the site's files are the same as asked in Japanese (" . count($files) . '): ' . implode(', ', $other));
}
check(count($ja['sites']) >= 15, 'the site read after each step that writes: ' . count($ja['sites']));
check(array_filter($en['sites']['switched'] ?? [], static fn (string $text): bool => str_contains($text, '移転しました') && str_contains($text, 'http-equiv="refresh"')) !== [], 'a page put where another was among them');

// ------------------------------------------------ looked at in one language, done in the other
$statuses = static fn (array $story): array => array_map(static fn (array $a): int|string => $a[0], $story['answers']);
check($statuses($mixed) === $statuses($ja), 'looked at in English and done in Japanese, each step is answered with the same status: ' . json_encode(array_diff_assoc($statuses($mixed), $statuses($ja))));
check($mixed['sites'] === $ja['sites'], 'and the site is the same to the byte after each: ' . implode(', ', array_keys(array_filter($ja['sites'], static fn (array $files, string $name): bool => ($mixed['sites'][$name] ?? null) !== $files, ARRAY_FILTER_USE_BOTH))));

// ------------------------------------------------ nothing said is kept
foreach (['ja' => $ja, 'en' => $en] as $lang => $story) {
    $held = [];
    foreach ($story['kept'] as $where => $text) {
        foreach ($said as $b => $a) {
            if (str_contains($text, $lang === 'ja' ? $a : (string) $b)) {
                $held[] = "{$where}: " . ($lang === 'ja' ? $a : $b);
            }
        }
    }
    check($held === [] && isset($story['kept']['audit.jsonl'], $story['kept']['wge.sqlite edition_switches']), "{$lang}: no sentence said is kept in the data folder: " . json_encode($held, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

removeTree($top);

foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}
echo 'php ' . PHP_VERSION . ' (edition words): ' . $passed . ' passed, ' . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
