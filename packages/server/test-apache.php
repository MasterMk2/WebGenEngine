<?php
// Fetches from Apache what test-apache.sh laid out (docs/design/standalone.md §8.6), as a browser
// would: what must be served, and what must be refused (403 or 404, never the file).
// Usage: run by test-apache.sh; with --no-rewrite, the checks for mod_rewrite turned off.

declare(strict_types=1);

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

/**
 * One request, without following redirects: [status, headers (lower-case names; Set-Cookie as a
 * list), body].
 *
 * @param array<string, string> $headers
 */
function http(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    if ($body !== null) {
        $lines[] = 'Content-Type: application/json';
        $lines[] = 'X-WGE-Request: 1';
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $lines),
        'content' => $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ]]);
    $out = @file_get_contents($url, false, $context);
    $status = 0;
    $got = ['set-cookie' => []];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $name = strtolower($name);
            if ($name === 'set-cookie') {
                $got['set-cookie'][] = $value;
            } else {
                $got[$name] = $value;
            }
        }
    }
    return [$status, $got, $out === false ? '' : $out];
}

// Refused: 403 or 404, and not the file's content (a mark, or what the file says).
function refused(string $url, string $what, string $not = 'RAN-SCRIPT'): void
{
    [$status, , $body] = http('GET', $url);
    check(in_array($status, [403, 404], true) && !str_contains($body, $not), "{$what}: {$url} is refused ({$status})");
}

function cookieFrom(array $headers): ?string
{
    foreach ($headers['set-cookie'] as $c) {
        if (preg_match('/^(wge-session=[A-Za-z0-9_-]{43})/', $c, $m) === 1) {
            return $m[1];
        }
    }
    return null;
}

$homeA = (string) getenv('WGE_HOME_A');
$homeB = (string) getenv('WGE_HOME_B');
$a = 'http://localhost:8081';
$siteA = 'http://localhost:8082';
$b = 'http://localhost:8083';
$wgeB = "{$b}/cms/{$homeB}";
$page = "<Section>\n  <Heading level=\"1\">合成の祭へようこそ</Heading>\n</Section>\n";

if (in_array('--no-rewrite', $argv, true)) {
    // Without mod_rewrite the editor does not open; the folders' own .htaccess still refuse everything in them.
    foreach (['data/wge.sqlite', 'data/audit.jsonl', 'data/probe.txt', 'data/first-admin.txt', 'data/plugins/collection-filter/plugin.json', 'data/', 'settings.php', 'packages/server/Accounts.php', 'packages/server/standalone-entry.php', 'packages/editor/index.html', '', '.htaccess'] as $path) {
        refused("{$wgeB}/{$path}", 'without rewrite, the WebGenEngine folder in the public one', 'WebGenEngine');
    }
    refused("{$wgeB}/data/wge.sqlite", 'the database', 'SQLite format');
    foreach (["{$b}/evil.php", "{$b}/evil.phtml", "{$b}/cms/evil.php", "{$b}/cms/evil.PHP", "{$siteA}/evil.php", "{$wgeB}/index.php", "{$wgeB}/data/plugins/index.php"] as $url) {
        refused($url, 'without rewrite, a script left in a public folder');
    }
    [$status] = http('GET', "{$b}/cms/editor/");
    check($status === 404, "without rewrite, the editor does not open ({$status})");
    [$status, , $body] = http('GET', "{$b}/index.html");
    check($status === 200 && str_contains($body, '合成の祭へようこそ'), 'the published site is still served');
    report();
}

// ------------------------------------------------- A: the editor and the site on origins of their own

[$status, $headers] = http('GET', "{$a}/");
check($status === 302 && ($headers['location'] ?? '') === '/editor/', "A: / goes to /editor/ ({$status})");
[$status, $headers, $body] = http('GET', "{$a}/editor/");
check($status === 200 && str_contains($body, 'editor.mjs') && ($headers['cache-control'] ?? '') === 'no-store, private', "A: the editor is served through index.php, never kept by a cache ({$status})");
[$status, $headers, $body] = http('GET', "{$a}/api/ping");
check($status === 401 && (json_decode($body, true)['login'] ?? null) === true && ($headers['cache-control'] ?? '') === 'no-store, private', "A: ping before signing in ({$status})");
[, , $body] = http('GET', "{$a}/api/setup");
check((json_decode($body, true)['open'] ?? null) === true, 'A: the first admin can be made from the screen');
[$status, , $body] = http('POST', "{$a}/api/setup/check", ['passphrase' => (string) getenv('WGE_PASS_A')]);
check($status === 200 && json_decode($body, true)['probes'] === [], 'A: the WebGenEngine folder is outside the public folders: nothing to try from the browser');
[$status, $headers, $body] = http('POST', "{$a}/api/setup", ['passphrase' => (string) getenv('WGE_PASS_A'), 'name' => 'chief', 'password' => 'chief-password-1']);
$cookieA = cookieFrom($headers);
$made = json_decode($body, true);
check($status === 200 && $cookieA !== null && ($made['passphraseRemoved'] ?? null) === true && ($made['siteHtaccess'] ?? null) === 'written', "A: the first admin is made, the passphrase spent, the site's .htaccess written: {$body}");
check(str_contains(implode("\n", $headers['set-cookie']), 'Path=/; HttpOnly; SameSite=Strict'), 'A: the cookie is the root\'s');
$as = ['Cookie' => (string) $cookieA, 'Origin' => $a];
http('POST', "{$a}/api/pages/top/load", ['initialSource' => $page], $as);
[$status, , $body] = http('POST', "{$a}/api/pages/top/publish", ['revision' => 0], $as);
check($status === 200, "A: the top page is published ({$status} {$body})");
[$status, , $body] = http('GET', "{$siteA}/");
check($status === 200 && str_contains($body, '合成の祭へようこそ'), "A: and served from the site's own origin ({$status})");
refused("{$siteA}/evil.php", 'A: a script left in the site\'s folder');
refused("{$siteA}/.htaccess", 'A: the site\'s .htaccess', 'WebGenEngine');
[$status] = http('GET', "{$siteA}/_wge/");
check($status === 403 || $status === 404, "A: no folder is listed ({$status})");
refused("{$a}/index.php", 'A: index.php by its name');
refused("{$a}/.htaccess", 'A: the editor\'s .htaccess', 'WebGenEngine');
// The site is on another origin: its plugins' scripts may be turned on.
[$status, , $body] = http('POST', "{$a}/api/plugins/collection-filter/enable", ['permissions' => ['viewer-script']], $as);
check($status === 200, "A: a plugin with viewer scripts can be turned on where the site is apart ({$status} {$body})");
[$status, , $body] = http('GET', "{$siteA}/_wge/plugins/collection-filter/filter.js");
check($status === 200 && str_contains($body, 'wge-collection'), "A: its script is served from the site's folder ({$status})");

// ------------------------------------------------- B: one origin, the editor in /cms/ with WebGenEngine inside

[$status, $headers] = http('GET', "{$b}/cms");
check(in_array($status, [301, 302], true) && str_ends_with($headers['location'] ?? '', '/cms/'), "B: /cms goes to /cms/ ({$status} " . ($headers['location'] ?? '') . ')');
[$status, $headers] = http('GET', "{$b}/cms/");
check($status === 302 && ($headers['location'] ?? '') === '/cms/editor/', "B: /cms/ goes to the editor ({$status})");
[$status, , $body] = http('GET', "{$b}/cms/editor/");
check($status === 200 && str_contains($body, 'editor.mjs'), "B: the editor in the folder ({$status})");
foreach (['data/wge.sqlite', 'data/audit.jsonl', 'data/first-admin.txt', 'data/plugins/collection-filter/plugin.json', 'settings.php', 'packages/server/Accounts.php', ''] as $path) {
    refused("{$wgeB}/{$path}", 'B: the WebGenEngine folder in the public one', 'WebGenEngine');
}
refused("{$wgeB}/data/wge.sqlite", 'B: the database', 'SQLite format');
[$status, , $body] = http('POST', "{$b}/cms/api/setup/check", ['passphrase' => 'not-it']);
check($status === 401, "B: a wrong passphrase ({$status})");
[$status, , $body] = http('POST', "{$b}/cms/api/setup/check", ['passphrase' => (string) getenv('WGE_PASS_B')]);
$probes = json_decode($body, true)['probes'] ?? [];
check($status === 200 && in_array("/cms/{$homeB}/data/probe.txt", $probes, true) && in_array("/cms/{$homeB}/settings.php", $probes, true), 'B: the passphrase (written with a BOM and CRLF) shows the addresses to try: ' . json_encode($probes));
foreach ($probes as $probe) {
    refused($b . $probe, 'B: what the setup page tries', 'WebGenEngine');
}
[$status, $headers, $body] = http('POST', "{$b}/cms/api/setup", ['passphrase' => (string) getenv('WGE_PASS_B'), 'name' => 'chief', 'password' => 'chief-password-1']);
$cookieB = cookieFrom($headers);
check($status === 200 && $cookieB !== null && str_contains(implode("\n", $headers['set-cookie']), 'Path=/cms/;'), "B: the first admin, the cookie kept to /cms/ ({$status})");
check(is_string(@file_get_contents('/var/www/b/.htaccess')) && str_contains((string) file_get_contents('/var/www/b/.htaccess'), '# BEGIN WebGenEngine'), "B: the site's .htaccess (the parent of the editor's folder) has the block");
$as = ['Cookie' => (string) $cookieB, 'Origin' => $b];
[$status] = http('GET', "{$b}/cms/editor/");
check($status === 200, "B: under the site's block that refuses scripts, the editor's index.php still runs ({$status})");
foreach (["{$b}/evil.php", "{$b}/evil.phtml", "{$b}/cms/evil.php", "{$b}/cms/evil.PHP", "{$wgeB}/index.php", "{$wgeB}/data/plugins/index.php"] as $url) {
    refused($url, 'B: a script left in a public folder');
}
http('POST', "{$b}/cms/api/pages/top/load", ['initialSource' => $page], $as);
[$status] = http('POST', "{$b}/cms/api/pages/top/publish", ['revision' => 0], $as);
[$siteStatus, , $body] = http('GET', "{$b}/");
check($status === 200 && $siteStatus === 200 && str_contains($body, '合成の祭へようこそ'), "B: published, and served at the root of the same origin ({$status} {$siteStatus})");
// The same origin: a plugin whose scripts run in the visitors' browsers is refused (§8.3).
[$status, , $body] = http('POST', "{$b}/cms/api/plugins/collection-filter/enable", ['permissions' => ['viewer-script']], $as);
check($status === 409 && (json_decode($body, true)['reason'] ?? null) === 'same-origin', "B: on one origin, a plugin with viewer scripts is refused ({$status})");
// A page written where the editor is: it is written, but the editor's folder answers first.
$cmsPage = "<Section>\n  <Heading level=\"1\">エディタの場所のページ</Heading>\n</Section>\n";
http('POST', "{$b}/cms/api/pages/clash/load", ['initialSource' => $cmsPage, 'meta' => ['title' => 'ぶつかるページ', 'path' => 'cms/index.html']], $as);
[$status, , $body] = http('POST', "{$b}/cms/api/pages/clash/publish", ['revision' => 0], $as);
[$editorStatus, $headers] = http('GET', "{$b}/cms/");
[$pageStatus, , $pageBody] = http('GET', "{$b}/cms/index.html");
check($editorStatus === 302 && ($headers['location'] ?? '') === '/cms/editor/' && !str_contains($pageBody, 'エディタの場所のページ'), "B: a page published at cms/index.html ({$status}) does not hide the editor; the page is not seen ({$pageStatus})");
[$status] = http('GET', "{$b}/cms/editor/");
check($status === 200, 'B: and the editor still opens');

report();

function report(): never
{
    global $failures, $passed;
    foreach ($failures as $f) {
        echo "FAIL {$f}\n";
    }
    echo 'apache (' . (in_array('--no-rewrite', $GLOBALS['argv'], true) ? 'no rewrite' : 'rewrite') . ', php ' . PHP_VERSION . "): {$passed} passed, " . count($failures) . " failed\n";
    exit($failures === [] ? 0 : 1);
}
