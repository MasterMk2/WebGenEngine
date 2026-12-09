<?php
// Uses the installer that test-installer.sh laid out under Apache as the installer's page would
// (docs/design/installer.md): the checks, the FTP check, the site's place, what the browser fetches,
// the files in a few requests, the switch; then the editor's own setting up (standalone.md §8.4) and
// what must never be served. Also what must be refused on the way: every step before the FTP check,
// another browser's cookie, a request from elsewhere, names of folders that are not plain, a changed
// file, and the installer put back after it is done.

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
 * list), body]. A JSON body is sent as the installer's page and the editor send theirs.
 *
 * @param array<string, string> $headers
 */
function http(string $method, string $url, ?array $body = null, array $headers = [], ?string $raw = null): array
{
    $lines = [];
    if ($body !== null) {
        $headers += ['Content-Type' => 'application/json', 'X-WGE-Request' => '1'];
    }
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $lines),
        'content' => $raw ?? ($body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE)),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 30,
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

/** A step of the installer: [status, the answer]. */
function step(string $url, array $body, array $browser): array
{
    [$status, $headers, $out] = http('POST', $url, $body, $browser);
    $answer = json_decode($out, true);
    return [$status, is_array($answer) ? $answer : ['raw' => $out, 'headers' => $headers]];
}

function cookieNamed(array $headers, string $name): ?string
{
    foreach ($headers['set-cookie'] as $c) {
        if (preg_match('/^(' . preg_quote($name, '/') . '=[A-Za-z0-9_-]{43})(;.*)$/', $c, $m) === 1) {
            return $m[1];
        }
    }
    return null;
}

/** A browser of its own opening an installer's address: its cookie, sent back as a browser does. */
function browser(string $url, string $origin, string $what): array
{
    [$status, $headers, $body] = http('GET', $url);
    $cookie = cookieNamed($headers, 'wge-install');
    $line = implode("\n", $headers['set-cookie']);
    check($status === 200 && $cookie !== null && str_contains($line, 'HttpOnly') && str_contains($line, 'SameSite=Strict') && ($headers['cache-control'] ?? '') === 'no-store, private'
        && str_contains($headers['content-security-policy'] ?? '', "script-src 'nonce-") && str_contains($body, 'FTP でファイル名を変更'), "{$what}: the installer's page, a cookie for this browser ({$status})");
    return ['Cookie' => (string) $cookie, 'Origin' => $origin];
}

/** Everything in a folder, at any depth, by paths from it ("" for none). */
function tree(string $dir): array
{
    $out = [];
    foreach (is_dir($dir) && !is_link($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $out[] = $name;
        foreach (is_dir("{$dir}/{$name}") && !is_link("{$dir}/{$name}") ? tree("{$dir}/{$name}") : [] as $below) {
            $out[] = "{$name}/{$below}";
        }
    }
    sort($out);
    return $out;
}

function fetched(string $url): array
{
    [$status, , $body] = http('GET', $url . (str_contains($url, '?') ? '&' : '?') . 'wge-probe=' . bin2hex(random_bytes(4)));
    return [$status, $body];
}

/**
 * The checks of the server, as the page makes them (§6): [what it reports, what it fetched].
 */
function probe(string $folder, array $p): array
{
    $reads = static function (string $path, string $mark) use ($folder): bool {
        [$status, $body] = fetched($folder . $path);
        return $status >= 200 && $status < 300 && str_contains($body, $mark);
    };
    $refused = static function (string $path) use ($folder): bool {
        [$status] = fetched($folder . $path);
        return $status < 200 || $status >= 300;
    };
    [$imageStatus, $image] = fetched($p['image']);
    return [
        'control' => $reads($p['control'], $p['controlMark']),
        'editor' => $reads($p['editor'], $p['editorMark']),
        'deny' => $refused($p['deny']),
        'site' => $reads($p['site'], $p['siteMark']),
        'home' => $p['home'] === null ? true : $refused($p['home']),
        'image' => $imageStatus === 200 && str_starts_with($image, 'GIF89a'),
    ];
}

/** The rest of a setting up, from the site's place to the switch: the answer of the switch. */
function install(string $url, string $folder, array $browser, array $site, string $what, ?string $partial = null): array
{
    [$status, $got] = step($url, ['do' => 'site'] + $site, $browser);
    check($status === 200 && ($got['progress']['stage'] ?? '') === 'check', "{$what}: the site's place is taken; the checks next ({$status} " . json_encode($got, JSON_UNESCAPED_UNICODE) . ')');
    $p = $got['progress']['probes'] ?? [];
    $seen = probe($folder, $p);
    check($seen === ['control' => true, 'editor' => true, 'deny' => true, 'site' => true, 'home' => true, 'image' => true], "{$what}: from the browser, each block does as it should: " . json_encode($seen));
    [$status, $got] = step($url, ['do' => 'checked'] + $seen, $browser);
    check($status === 200 && ($got['progress']['stage'] ?? '') === 'extract', "{$what}: the checks are taken ({$status})");
    $requests = 0;
    do {
        [$status, $got] = step($url, ['do' => 'extract'], $browser);
        $requests++;
        if ($partial !== null && $requests === 1) {
            // A file written then broken (a request stopped in the middle of it): written again.
            $written = glob($partial . '/editor/*.mjs') ?: [];
            if ($written !== []) {
                file_put_contents($written[0], 'broken');
            }
            check($written !== [], "{$what}: a file of the first request is there to break");
        }
    } while ($status === 200 && ($got['done'] ?? null) === false && $requests < 20);
    check($status === 200 && ($got['done'] ?? null) === true && $requests >= 3, "{$what}: the files are put in place in {$requests} requests ({$status})");
    [$status, $got] = step($url, ['do' => 'configure'], $browser);
    check($status === 200 && ($got['preflight'] ?? '') === 'index.php', "{$what}: the settings are written ({$status} " . json_encode($got, JSON_UNESCAPED_UNICODE) . ')');
    [$seenStatus] = fetched($folder . 'index.php');
    check($seenStatus >= 400 && $seenStatus < 500, "{$what}: before the switch, index.php answers without an error of its own ({$seenStatus})");
    [$status, $got] = step($url, ['do' => 'activate', 'preflight' => $seenStatus], $browser);
    check($status === 200 && ($got['done'] ?? null) === true && preg_match('/^[0-9a-f]{32}$/D', (string) ($got['passphrase'] ?? '')) === 1 && ($got['selfDeleted'] ?? null) === true, "{$what}: switched to the editor, the installer deleted ({$status})");
    // A broken installer fails the checks above; what follows still runs and says what else broke.
    return ['passphrase' => is_string($got['passphrase'] ?? null) ? $got['passphrase'] : ''] + $got;
}

require __DIR__ . '/Accounts.php';

function enroll(string $editor, array $as, string $password, string $what): array
{
    [, , $body] = http('POST', "{$editor}/api/account/second-factor/begin", [], $as);
    $secret = (string) (json_decode($body, true)['secret'] ?? '');
    $code = \WebGenEngine\Server\Accounts::totp((string) \WebGenEngine\Server\Accounts::base32Decode($secret), intdiv(time(), 30));
    [$status, $headers] = http('POST', "{$editor}/api/account/second-factor/confirm", ['password' => $password, 'code' => $code], $as);
    $cookie = cookieNamed($headers, 'wge-session');
    check($status === 200 && $cookie !== null, "{$what}: the second step of signing in is set up ({$status})");
    return ['Cookie' => (string) $cookie, 'Origin' => $as['Origin']];
}

/** The editor's own setting up with the passphrase the installer handed over, through to a page published. */
function firstAdmin(string $editor, string $site, string $passphrase, string $what): array
{
    $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $editor);
    [$status, , $body] = http('GET', "{$editor}/api/setup");
    check($status === 200 && (json_decode($body, true)['open'] ?? null) === true, "{$what}: the editor answers, and its first admin may be made ({$status})");
    [$status, , $body] = http('POST', "{$editor}/api/setup/check", ['passphrase' => $passphrase], ['Origin' => $origin]);
    $probes = json_decode($body, true)['probes'] ?? null;
    check($status === 200 && is_array($probes), "{$what}: the passphrase from the installer is right ({$status})");
    [$status, $headers, $body] = http('POST', "{$editor}/api/setup", ['passphrase' => $passphrase, 'name' => 'chief', 'password' => 'chief-password-1'], ['Origin' => $origin]);
    $cookie = cookieNamed($headers, 'wge-session');
    check($status === 200 && $cookie !== null && (json_decode($body, true)['passphraseRemoved'] ?? null) === true, "{$what}: the first admin, the passphrase spent ({$status})");
    $as = enroll($editor, ['Cookie' => (string) $cookie, 'Origin' => $origin], 'chief-password-1', $what);
    $page = "<Section>\n  <Heading level=\"1\">インストーラーで設置した店</Heading>\n</Section>\n";
    http('POST', "{$editor}/api/pages/top/load", ['initialSource' => $page], $as);
    [$status] = http('POST', "{$editor}/api/pages/top/publish", ['revision' => 0], $as);
    [$siteStatus, , $html] = http('GET', "{$site}/");
    check($status === 200 && $siteStatus === 200 && str_contains($html, 'インストーラーで設置した店'), "{$what}: a page published shows on the site ({$status} {$siteStatus})");
    return is_array($probes) ? $probes : [];
}

function refused(string $url, string $what, string $not): void
{
    [$status, $body] = fetched($url);
    check(in_array($status, [403, 404], true) && !str_contains($body, $not), "{$what}: {$url} is refused ({$status})");
}

$installer = (string) file_get_contents('/tmp/wge-install.php');

// ------------------------------------------------- E: the editor on an origin of its own
$e = 'http://localhost:8091';
$siteE = 'http://localhost:8092';
$urlE = "{$e}/wge-install.php";
$before = tree('/var/www/e');
$browserE = browser($urlE, $e, 'E');
[$status, $got] = step($urlE, ['do' => 'state'], $browserE);
$nameE = (string) ($got['name'] ?? '');
check($status === 200 && ($got['proven'] ?? null) === false && ($got['blocking'] ?? null) === false && preg_match('/^wge-install-[0-9a-f]{20}\.php$/D', $nameE) === 1, "E: before the FTP check: the checks pass, the name to rename to ({$status})");
check(!str_contains(json_encode($got), '/var/www') && !isset($got['sites']) && !isset($got['progress']), 'E: before the FTP check, no folder of the server is named');
[$status, $headers] = http('POST', $urlE, ['do' => 'state'], $browserE);
check(($headers['cache-control'] ?? '') === 'no-store, private' && str_starts_with($headers['content-type'] ?? '', 'application/json') && ($headers['x-frame-options'] ?? '') === 'DENY', 'E: the answers to the page are never kept by a cache');
[$status, $got2] = step($urlE, ['do' => 'state'], ['Cookie' => 'wge-install=' . str_repeat('a', 43), 'Origin' => $e]);
check(($got2['name'] ?? '') !== $nameE, 'E: another cookie, another name');

// Nothing before the FTP check, whatever is asked.
foreach (['site', 'checked', 'extract', 'configure', 'activate', 'reset'] as $do) {
    [$status, $got] = step($urlE, ['do' => $do, 'editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => ['path' => 'e/public_html'], 'preflight' => 403, 'control' => true], $browserE);
    check($status === 403 && ($got['reason'] ?? '') === 'not-proven', "E: \"{$do}\" before the FTP check is refused ({$status})");
}
// Only the page's own requests.
[$status] = http('POST', $urlE, null, $browserE + ['Content-Type' => 'application/json'], '{"do":"state"}');
check($status === 403, "E: without X-WGE-Request ({$status})");
[$status] = http('POST', $urlE, ['do' => 'state'], ['Cookie' => $browserE['Cookie'], 'Origin' => 'http://localhost:8092']);
check($status === 403, "E: from another origin ({$status})");
[$status] = http('POST', $urlE, ['do' => 'state'], $browserE + ['Sec-Fetch-Site' => 'same-site']);
check($status === 403, "E: Sec-Fetch-Site other than same-origin ({$status})");
[$status] = http('POST', $urlE, null, $browserE + ['Content-Type' => 'text/plain', 'X-WGE-Request' => '1'], '{"do":"state"}');
check($status === 403, "E: not JSON ({$status})");
[$status] = http('POST', $urlE, null, $browserE + ['Content-Type' => 'application/json', 'X-WGE-Request' => '1'], json_encode(['do' => 'state', 'pad' => str_repeat('x', 20000)]));
check($status === 413, "E: a body too large ({$status})");
[$status] = http('PUT', $urlE, ['do' => 'state'], $browserE);
check($status === 405, "E: another method ({$status})");
check(tree('/var/www/e') === $before, 'E: nothing was written before the FTP check');

// The FTP check: the file renamed (as FTP does), the old address gone.
rename('/var/www/e/cms/wge-install.php', "/var/www/e/cms/{$nameE}");
chown("/var/www/e/cms/{$nameE}", 'www-data');
[$status] = http('GET', $urlE);
check($status === 404, "E: the old address is gone ({$status})");
$urlE = "{$e}/{$nameE}";
// Another browser at the new address (one who saw the name in a listing): not through.
$otherE = browser($urlE, $e, 'E (another browser)');
[$status, $got] = step($urlE, ['do' => 'state'], $otherE);
check(($got['proven'] ?? null) === false && ($got['name'] ?? '') !== $nameE, 'E: another browser at the renamed file is not through the FTP check');
[$status, $got] = step($urlE, ['do' => 'site', 'editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => ['path' => 'e/public_html']], $otherE);
check($status === 403 && ($got['reason'] ?? '') === 'not-proven', "E: nor may it choose the site ({$status})");

[$status, $got] = step($urlE, ['do' => 'state'], $browserE);
$siteChoice = null;
foreach ($got['sites'] ?? [] as $s) {
    if ($s['label'] === 'e/public_html') {
        $siteChoice = $s['id'];
    }
}
check(($got['proven'] ?? null) === true && ($got['base'] ?? '') === '/var/www' && $siteChoice !== null && ($got['siteDefault'] ?? null) === null && ($got['siteInFolder'] ?? null) === false
    && ($got['progress']['stage'] ?? '') === 'site', 'E: through the FTP check: the site\'s folder offered (e/public_html), the editor at the root of its host: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
check(!in_array('e/cms', array_column($got['sites'] ?? [], 'label'), true) && !in_array('e/ro', array_column($got['sites'] ?? [], 'label'), true), 'E: the editor\'s own folder and one PHP may not write are not offered');

// Names of folders that are not plain, and addresses not allowed.
$bad = [
    'site-path' => ['path' => '../www/e/public_html'],
    'site-path ' => ['path' => '/var/www/e/public_html'],
    'site-path  ' => ['path' => 'e/./site'],
    'site-link' => ['path' => 'e/linked'],
    'site-editor' => ['path' => 'e/cms'],
    'site-unwritable' => ['path' => 'e/ro'],
    'site-missing' => ['path' => 'e/nothing'],
    'site-choice' => ['id' => 'abcdefabcdef'],
];
foreach ($bad as $reason => $pick) {
    [$status, $got] = step($urlE, ['do' => 'site', 'editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => $pick], $browserE);
    check($status === 400 && ($got['reason'] ?? '') === trim($reason), "E: the site's folder " . json_encode($pick) . " is refused ({$status} " . ($got['reason'] ?? '') . ')');
}
foreach (['http://example.com/', 'javascript:alert(1)', 'https://example.com/a b/', 'https://example.com/../x/', ''] as $url) {
    [$status, $got] = step($urlE, ['do' => 'site', 'editorUrl' => "{$e}/", 'siteUrl' => $url, 'site' => ['id' => $siteChoice]], $browserE);
    check($status === 400 && ($got['reason'] ?? '') === 'site-url', "E: the site's address {$url} is refused ({$status})");
}
foreach (['http://evil.example/', "{$e}/cms/", 'http://localhost:8092/'] as $url) {
    [$status, $got] = step($urlE, ['do' => 'site', 'editorUrl' => $url, 'siteUrl' => "{$siteE}/", 'site' => ['id' => $siteChoice]], $browserE);
    check($status === 400 && ($got['reason'] ?? '') === 'editor-url', "E: an editor's address not this one ({$url}) is refused ({$status})");
}
check(glob('/var/www/e/wge-*') === [] && glob('/var/www/e/cms/wge-install-check-*') === [], 'E: nothing of WebGenEngine was made for the refused ones');

// The steps in their order only, and the check of the site's address may be passed over by choice.
[$status, $got] = step($urlE, ['do' => 'site', 'editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => ['id' => $siteChoice]], $browserE);
$homesE = glob('/var/www/e/wge-*') ?: [];
check($status === 200 && count($homesE) === 1 && ($got['progress']['inside'] ?? null) === false, "E: WebGenEngine's folder goes outside, beside the editor's and the site's ({$status})");
$homeE = $homesE[0] ?? '/nowhere';
check(is_file("{$homeE}/.htaccess") && str_contains((string) file_get_contents("{$homeE}/.htaccess"), 'Require all denied') && is_file("{$homeE}/data/.htaccess") && is_file("{$homeE}/.wge-installing"), 'E: its .htaccess refusing everything is there first, and the mark');
[$status, $got] = step($urlE, ['do' => 'extract'], $browserE);
check($status === 409 && ($got['reason'] ?? '') === 'not-checked', "E: no files before the checks ({$status})");
$pE = step($urlE, ['do' => 'state'], $browserE)[1]['progress']['probes'] ?? [];
$seen = probe("{$e}/", $pE);
[$status, $got] = step($urlE, ['do' => 'checked', 'image' => false] + $seen, $browserE);
check($status === 409 && ($got['reason'] ?? '') === 'site-image', "E: the site's address not seen showing the folder: asked before going on ({$status})");
check($seen['image'] && is_dir('/var/www/e/cms/' . dirname($pE['control'] ?? 'x/y')), 'E: the browser did see it; the checks stay for another try');
foreach (['control' => 'control', 'editor' => 'editor', 'deny' => 'deny', 'site' => 'site-block'] as $key => $reason) {
    [$status, $got] = step($urlE, ['do' => 'checked'] + [$key => false] + $seen, $browserE);
    check($status === 409 && ($got['reason'] ?? '') === $reason, "E: a check that failed ({$key}) stops it ({$status})");
}
// Starting again takes away what was made, and only that.
[$status] = step($urlE, ['do' => 'reset'], $browserE);
check($status === 200 && glob('/var/www/e/wge-*') === [] && glob('/var/www/e/cms/wge-install-check-*') === [] && glob('/var/www/e/public_html/wge-install-check-*') === [] && !is_file('/var/www/e/cms/' . basename($nameE, '.php') . '.state.php') && is_file('/var/www/e/public_html/index.html'), "E: starting again leaves nothing of it ({$status})");

$doneE = install($urlE, "{$e}/", $browserE, ['editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => ['id' => $siteChoice]], 'E', '/var/www/e/wge-*/packages.partial');
$homesE = glob('/var/www/e/wge-*') ?: [];
$homeE = $homesE[0] ?? '/nowhere';
check(count($homesE) === 1 && is_dir("{$homeE}/packages") && !is_dir("{$homeE}/packages.partial") && !is_file("{$homeE}/.wge-installing"), 'E: the program in place, nothing half done, the mark gone');
check(tree('/var/www/e/cms') === ['.htaccess', 'index.html', 'index.php'], 'E: the editor\'s folder has index.php and .htaccess (and the server\'s page), nothing of the installer: ' . json_encode(tree('/var/www/e/cms')));
$htaccessE = (string) file_get_contents('/var/www/e/cms/.htaccess');
check(str_starts_with($htaccessE, "# a line the server put here\n") && str_contains($htaccessE, '# BEGIN WebGenEngine') && str_contains($htaccessE, 'RewriteRule ^ index.php [L]'), 'E: the server\'s own line kept, the editor\'s block after it');
check(tree('/var/www/e/public_html') === ['index.html'], 'E: nothing left in the site\'s folder');

// What the installer put in place is build-rental's kit: the same bytes, but settings.php's three
// values, index.php's way to the folder, and the folder's name.
$kitHome = (glob('/tmp/kit/wge-*') ?: ['/nowhere'])[0];
$same = true;
foreach (tree($kitHome) as $rel) {
    if (is_dir("{$kitHome}/{$rel}")) {
        continue;
    }
    $want = (string) file_get_contents("{$kitHome}/{$rel}");
    if ($rel === 'settings.php') {
        $want = str_replace(["'editorUrl' => '',", "'siteUrl' => '',", "'siteDir' => '',"], ["'editorUrl' => 'http://localhost:8091/',", "'siteUrl' => 'http://localhost:8092/',", "'siteDir' => '/var/www/e/public_html',"], $want);
    }
    $same = $same && is_file("{$homeE}/{$rel}") && (string) file_get_contents("{$homeE}/{$rel}") === $want;
}
$extra = array_values(array_filter(array_diff(tree($homeE), tree($kitHome)), static fn (string $r): bool => !str_starts_with($r, 'data/')));
check($same && $extra === [], 'E: the folder put in place is build-rental\'s, but settings.php\'s three values' . ($extra === [] ? '' : ': more ' . json_encode($extra)));
$index = str_replace("'/wge-installer-home'", "'/../" . basename($homeE) . "'", (string) file_get_contents('/tmp/kit/public/index.php'));
check((string) file_get_contents('/var/www/e/cms/index.php') === $index, 'E: index.php is build-rental\'s, with the way to the folder');
check(is_file("{$homeE}/data/first-admin.txt") && trim((string) file_get_contents("{$homeE}/data/first-admin.txt")) === $doneE['passphrase'], 'E: the passphrase handed over is the one in first-admin.txt');

// After: the installer is no more, put back or not.
[$status, , $body] = http('GET', $urlE);
check($status !== 200 || !str_contains($body, 'FTP でファイル名を変更'), "E: the installer's address no longer runs it ({$status})");
file_put_contents("/var/www/e/cms/{$nameE}", $installer);
chown("/var/www/e/cms/{$nameE}", 'www-data');
[$status, , $body] = http('GET', $urlE);
check($status !== 200 || !str_contains($body, 'FTP でファイル名を変更'), "E: put back by FTP, the editor's .htaccess runs it not ({$status})");
[$status, , $body] = http('POST', $urlE, ['do' => 'site', 'editorUrl' => "{$e}/", 'siteUrl' => "{$siteE}/", 'site' => ['id' => $siteChoice]], $browserE);
check((json_decode($body, true)['ok'] ?? null) !== true && count(glob('/var/www/e/wge-*') ?: []) === 1, "E: nor does it set up again ({$status})");
// I: where .htaccess is not read, the installer itself sees WebGenEngine set up and does nothing.
[$status, $headers, $body] = http('GET', "http://localhost:8097/{$nameE}");
check($status === 410 && str_contains($body, '設置済み') && ($headers['cache-control'] ?? '') === 'no-store, private', "I: with .htaccess not read, the installer put back answers 410 and does nothing ({$status})");
check(!is_file("/var/www/e/cms/{$nameE}"), 'I: and it deleted itself');
check(tree('/var/www/e/cms') === ['.htaccess', 'index.html', 'index.php'], 'I: nothing else changed in the editor\'s folder');

// The editor's own setting up, with what the installer handed over.
$probesE = firstAdmin($e, $siteE, $doneE['passphrase'], 'E');
check($probesE === [], 'E: WebGenEngine\'s folder is outside the public folders: nothing for the editor to try either');
[$status, $headers, $body] = http('GET', "{$e}/editor/");
check($status === 200 && str_contains($body, 'editor.mjs') && ($headers['cache-control'] ?? '') === 'no-store, private', "E: the editor is served through index.php ({$status})");
[$status, , $body] = http('GET', "{$e}/index.html");
check(!str_contains($body, 'the server default page'), "E: the server's default page is not served any more ({$status})");
refused("{$e}/.htaccess", 'E: the editor\'s .htaccess', 'BEGIN');
refused("{$e}/index.php", 'E: index.php by its name', 'WGE_HOME');

// ------------------------------------------------- F: one origin, the editor in /cms/, nothing above writable
$f = 'http://localhost:8093';
$urlF = "{$f}/cms/wge-install.php";
$browserF = browser($urlF, $f, 'F');
[, $got] = step($urlF, ['do' => 'state'], $browserF);
$nameF = (string) ($got['name'] ?? '');
rename('/var/www/f/cms/wge-install.php', "/var/www/f/cms/{$nameF}");
$urlF = "{$f}/cms/{$nameF}";
[$status, $got] = step($urlF, ['do' => 'state'], $browserF);
$siteF = null;
foreach ($got['sites'] ?? [] as $s) {
    if ($s['label'] === 'f') {
        $siteF = $s['id'];
    }
}
check(($got['proven'] ?? null) === true && $siteF !== null && ($got['siteDefault'] ?? null) === $siteF && ($got['siteInFolder'] ?? null) === true, 'F: the editor in a folder of its host: the host\'s public folder is offered first: ' . json_encode($got['sites'] ?? null));
$doneF = install($urlF, "{$f}/cms/", $browserF, ['editorUrl' => "{$f}/cms/", 'siteUrl' => "{$f}/", 'site' => ['id' => $siteF]], 'F');
$homesF = glob('/var/www/f/cms/wge-*') ?: [];
$homeF = basename($homesF[0] ?? '/nowhere');
check(count($homesF) === 1 && ($doneF['inside'] ?? null) === true && glob('/var/www/wge-*') === [], 'F: nothing above may be written: WebGenEngine\'s folder is inside the editor\'s');
check(tree('/var/www/f/cms') !== [] && array_values(array_filter(tree('/var/www/f/cms'), static fn (string $r): bool => !str_starts_with($r, $homeF))) === ['.htaccess', 'index.php'], 'F: the editor\'s folder has index.php, .htaccess and WebGenEngine\'s folder: ' . json_encode(array_slice(tree('/var/www/f/cms'), 0, 6)));
$probesF = firstAdmin("{$f}/cms", $f, $doneF['passphrase'], 'F');
check(count($probesF) === 3, 'F: the editor tries its own files in the public folder too: ' . json_encode($probesF));
foreach ($probesF as $path) {
    refused("{$f}{$path}", 'F: a file the editor tries', 'WebGenEngine');
}
foreach (['data/wge.sqlite' => 'SQLite format', 'data/probe.txt' => 'WebGenEngine', 'data/first-admin.txt' => (string) ($doneF['passphrase'] ?? 'none'), 'data/audit.jsonl' => 'actor', 'settings.php' => 'editorUrl', 'packages/server/Accounts.php' => 'namespace', 'packages/server/standalone-entry.php' => 'WGE_HOME', '' => 'Index of', 'data/' => 'Index of', '.htaccess' => 'Require'] as $path => $not) {
    refused("{$f}/cms/{$homeF}/{$path}", 'F: WebGenEngine\'s folder in the public one', $not);
}
refused("{$f}/cms/{$nameF}", 'F: the installer', 'FTP');
[$status, , $html] = http('GET', "{$f}/");
check($status === 200 && str_contains($html, 'インストーラーで設置した店'), "F: the site at the root of the same host ({$status})");

// ------------------------------------------------- G: a changed file, and another program's file beside it
$g = 'http://localhost:8094';
$beforeG = tree('/var/www/g');
$browserG = browser("{$g}/wge-install.php", $g, 'G');
[$status, $got] = step("{$g}/wge-install.php", ['do' => 'state'], $browserG);
$ids = array_column($got['checks'] ?? [], 'state', 'id');
check(($got['blocking'] ?? null) === true && ($ids['kit'] ?? '') === 'ng' && ($ids['others'] ?? '') === 'ng', 'G: the changed file and the other program are both told: ' . json_encode($ids));
$othersG = array_values(array_filter($got['checks'] ?? [], static fn (array $c): bool => $c['id'] === 'others'))[0]['title'] ?? '';
check(str_contains($othersG, '1 件') && !str_contains($othersG, 'old-site.php'), "G: before the FTP check, how many other files, not their names: {$othersG}");
$nameG = (string) ($got['name'] ?? '');
rename('/var/www/g/cms/wge-install.php', "/var/www/g/cms/{$nameG}");
[$status, $got] = step("{$g}/{$nameG}", ['do' => 'state'], $browserG);
$othersG = array_values(array_filter($got['checks'] ?? [], static fn (array $c): bool => $c['id'] === 'others'))[0]['title'] ?? '';
check(str_contains($othersG, 'old-site.php'), "G: after it, their names: {$othersG}");
foreach (['site', 'extract', 'configure', 'activate'] as $do) {
    [$status, $got] = step("{$g}/{$nameG}", ['do' => $do, 'editorUrl' => "{$g}/", 'siteUrl' => 'http://localhost:8094/', 'site' => ['path' => 'g/cms']], $browserG);
    check($status === 409 && ($got['reason'] ?? '') === 'kit', "G: \"{$do}\" with the changed file is refused ({$status})");
}
check(array_values(array_diff(tree('/var/www/g'), $beforeG)) === ["cms/{$nameG}"] && glob('/var/www/g/cms/*.state.php') === [], 'G: nothing was written: ' . json_encode(array_values(array_diff(tree('/var/www/g'), $beforeG))));

// ------------------------------------------------- H: sent as text (CRLF), and set up all the same
$h = 'http://localhost:8095';
$browserH = browser("{$h}/wge-install.php", $h, 'H');
[$status, $got] = step("{$h}/wge-install.php", ['do' => 'state'], $browserH);
$ids = array_column($got['checks'] ?? [], 'state', 'id');
check(($got['blocking'] ?? null) === false && ($ids['kit'] ?? '') === 'ok', 'H: with CRLF line ends, the packed files are whole: ' . json_encode($ids));
$nameH = (string) ($got['name'] ?? '');
rename('/var/www/h/cms/wge-install.php', "/var/www/h/cms/{$nameH}");
$doneH = install("{$h}/{$nameH}", "{$h}/", $browserH, ['editorUrl' => "{$h}/", 'siteUrl' => 'http://localhost:8096/', 'site' => ['path' => 'h/site']], 'H');
$homeH = (glob('/var/www/h/wge-*') ?: ['/nowhere'])[0];
check(hash_file('sha256', "{$homeH}/packages/server/Api.php") === hash_file('sha256', __DIR__ . '/Api.php'), 'H: a file put in place has the bytes it was built from (no line end changed)');
firstAdmin($h, 'http://localhost:8096', (string) ($doneH['passphrase'] ?? ''), 'H');

$apache = trim((string) shell_exec('apache2 -v 2>/dev/null | head -n 1'));
fwrite(STDOUT, sprintf("installer (%s, php %s): %d passed, %d failed\n", $apache === '' ? 'apache' : $apache, PHP_VERSION, $passed, count($failures)));
foreach ($failures as $f) {
    fwrite(STDOUT, "  FAIL: {$f}\n");
}
exit($failures === [] ? 0 : 1);
