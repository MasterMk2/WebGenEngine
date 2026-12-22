<?php
// Fetches from Apache what test-apache.sh laid out (docs/design/standalone.md §8.6), as a browser
// would: what must be served, and what must be refused (403 or 404, never the file).
// Usage: run by test-apache.sh; with --no-headers, the checks for mod_headers turned off; with
// --no-rewrite, those for mod_rewrite turned off too.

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
                // A header said twice is read as a browser reads it, the values joined.
                $got[$name] = isset($got[$name]) ? $got[$name] . ', ' . $value : $value;
            }
        }
    }
    return [$status, $got, $out === false ? '' : $out];
}

/** Whether an answer says nosniff, once ("nosniff, nosniff" when it is said twice). */
function nosniff(array $headers): bool
{
    return ($headers['x-content-type-options'] ?? null) === 'nosniff';
}

/**
 * A file of each kind a site's media/ may have (Media::FILE) written straight into $dir, as an
 * uploaded polyglot would be: the kind's first bytes, then a page with a script (and PHP, which
 * never runs there). [name => the type Apache must serve it as].
 */
function polyglots(string $dir): array
{
    $page = '<?php echo "RAN-" . "SCRIPT"; ?><html><body><script>document.title = "SNIFFED"</script></body></html>' . "\n";
    $kinds = ['jpg' => ["\xFF\xD8\xFF\xE0", 'image/jpeg'], 'png' => ["\x89PNG\r\n\x1a\n", 'image/png'], 'gif' => ['GIF89a', 'image/gif'], 'webp' => ['RIFF0000WEBPVP8 ', 'image/webp'], 'pdf' => ["%PDF-1.4\n", 'application/pdf']];
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        chown($dir, 'www-data');
    }
    $types = [];
    foreach ($kinds as $ext => [$first, $type]) {
        $name = 'a0b1c2d3e4f5a6b7.' . $ext;
        file_put_contents("{$dir}/{$name}", $first . $page . ($ext === 'pdf' ? "%%EOF\n" : ''));
        chown("{$dir}/{$name}", 'www-data');
        $types[$name] = $type;
    }
    return $types;
}

/** Each of polyglots() from the site: its type by its name, served as it is, nosniff or not. */
function servedAs(string $site, array $types, bool $nosniff, string $what): void
{
    foreach ($types as $name => $type) {
        [$status, $headers, $body] = http('GET', "{$site}/media/{$name}");
        $said = $headers['x-content-type-options'] ?? 'none';
        check($status === 200 && ($headers['content-type'] ?? '') === $type && ($nosniff ? nosniff($headers) : $said === 'none') && str_contains($body, 'SNIFFED') && !str_contains($body, 'RAN-SCRIPT'), "{$what}: media/{$name} is served as it is, as {$type}, nosniff " . ($nosniff ? 'said' : 'not said') . " ({$status} " . ($headers['content-type'] ?? 'none') . " {$said})");
    }
}

// Refused: 403 or 404, and not the file's content (a mark, or what the file says).
function refused(string $url, string $what, string $not = 'RAN-SCRIPT'): void
{
    [$status, , $body] = http('GET', $url);
    check(in_array($status, [403, 404], true) && !str_contains($body, $not), "{$what}: {$url} is refused ({$status})");
}

require __DIR__ . '/Accounts.php';
// A software authenticator, for a passkey registered and used through Apache (passkey.md).
require __DIR__ . '/Passkeys.php';
require __DIR__ . '/test-passkey-authenticator.php';

/**
 * A passkey registered by the one whose cookie this is (with the password and a recovery code, given
 * with the begin), then a sign-in with it alone, from a browser with no session, as the kit runs under
 * Apache (passkey.md). $editor is where the editor is (with its folder).
 */
function passkeyRound(string $editor, string $origin, string $cookie, string $password, string $recovery, string $what): void
{
    $as = ['Cookie' => $cookie, 'Origin' => $origin];
    [$begun, , $body] = http('POST', "{$editor}/api/account/passkeys/begin", ['name' => 'Apache の鍵', 'password' => $password, 'current' => $recovery], $as);
    $options = json_decode($body, true)['publicKey'] ?? [];
    $rpId = (string) ($options['rp']['id'] ?? '');
    $auth = new \WebGenEngine\Server\TestAuthenticator(-7);
    [$made, , $body] = http('POST', "{$editor}/api/account/passkeys", ['name' => 'Apache の鍵'] + $auth->register($rpId, $origin, (string) ($options['challenge'] ?? '')), $as);
    check($begun === 200 && $made === 200 && $rpId === 'localhost', "{$what}: a passkey is registered with the password and a code ({$begun} {$made} {$body})");
    [$status, $headers, $body] = http('POST', "{$editor}/api/login/passkey/begin", [], ['Origin' => $origin]);
    $bound = null;
    foreach ($headers['set-cookie'] as $c) {
        if (preg_match('/^(wge-passkey=[A-Za-z0-9_-]{43})/', $c, $m) === 1) {
            $bound = $m[1];
        }
    }
    $challenge = (string) (json_decode($body, true)['publicKey']['challenge'] ?? '');
    [$status, $headers, $body] = http('POST', "{$editor}/api/login/passkey", $auth->signIn($rpId, $origin, $challenge, (string) ($options['user']['id'] ?? '')), ['Cookie' => (string) $bound, 'Origin' => $origin]);
    $session = cookieFrom($headers);
    [$ping] = http('GET', "{$editor}/api/ping", null, ['Cookie' => (string) $session]);
    check($bound !== null && $status === 200 && $session !== null && $ping === 200, "{$what}: and signs in alone, through index.php ({$status} {$ping} {$body})");
}

/**
 * Sets up the second step of signing in for the one whose cookie this is (required unless the
 * settings say otherwise, standalone.md §10), with the code an app would show; the new cookie.
 */
function enroll(string $editor, string $origin, string $cookie, string $password, string $what): string
{
    $as = ['Cookie' => $cookie, 'Origin' => $origin];
    [, , $body] = http('POST', "{$editor}/api/account/second-factor/begin", [], $as);
    $secret = (string) (json_decode($body, true)['secret'] ?? '');
    $code = \WebGenEngine\Server\Accounts::totp((string) \WebGenEngine\Server\Accounts::base32Decode($secret), intdiv(time(), 30));
    [$status, $headers, $body] = http('POST', "{$editor}/api/account/second-factor/confirm", ['password' => $password, 'code' => $code], $as);
    $codes = json_decode($body, true)['codes'] ?? [];
    $GLOBALS['recoveryCodes'] = $codes;
    $new = cookieFrom($headers);
    check($status === 200 && count($codes) === 10 && $new !== null && $new !== $cookie, "{$what}: the second step is set up, with ten recovery codes ({$status})");
    return (string) $new;
}

/** The backups' ids in a backups folder, the newest first. */
function backupsIn(string $dir): array
{
    $ids = array_values(array_filter(is_dir($dir) ? (scandir($dir) ?: []) : [], static fn (string $n): bool => preg_match('/^\d{8}-\d{6}-(?:auto|manual|restore)/', $n) === 1));
    rsort($ids);
    return $ids;
}

// Nothing of the backups is given out: the folder, a backup's database and manifest, the shared
// pictures' folder, the lock files (operations.md §3).
function refusedBackups(string $wge, string $id, string $where): void
{
    refused("{$wge}/data/backups/", "{$where}: the backups' folder", $id);
    refused("{$wge}/data/backups/{$id}/", "{$where}: a backup's folder", 'manifest');
    refused("{$wge}/data/backups/{$id}/wge.sqlite", "{$where}: a backup's database", 'SQLite format');
    refused("{$wge}/data/backups/{$id}/manifest.json", "{$where}: a backup's manifest", '"media"');
    refused("{$wge}/data/backups/media/", "{$where}: the pictures kept for the backups", 'Index of');
    refused("{$wge}/data/backups/.htaccess", "{$where}: the backups' .htaccess", 'Require');
    // The locks are empty files: only the status tells.
    refused("{$wge}/data/backups/.lock", "{$where}: the backups' lock", 'nothing-in-a-lock');
    refused("{$wge}/data/cron.lock", "{$where}: cron's lock", 'nothing-in-a-lock');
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
$homeC = (string) getenv('WGE_HOME_C');
$a = 'http://localhost:8081';
$siteA = 'http://localhost:8082';
$b = 'http://localhost:8083';
$wgeB = "{$b}/cms/{$homeB}";
$siteC = 'http://localhost:8084';
$editorC = 'http://localhost:8085';
$homeD = (string) getenv('WGE_HOME_D');
$d = 'http://localhost:8086';
$siteD = 'http://localhost:8087';
$wgeD = "{$d}/{$homeD}";

/**
 * Runs index.php from the command line as the web server's user, as an operator with SSH would
 * (standalone.md §8.5): [exit code, output].
 */
function cli(array $args, string $stdin = ''): array
{
    $proc = proc_open(['runuser', '-u', 'www-data', '--', PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

// A setting of a layout's settings.php, changed as the operator would. Seen by the next request:
// OPcache looks at a file again at every request here (opcache.revalidate_freq = 0, test-apache.sh),
// not every 2 seconds as servers have it.
function setSetting(string $file, string $from, string $to): void
{
    $text = (string) file_get_contents($file);
    file_put_contents($file, str_replace($from, $to, $text));
}
$page = "<Section>\n  <Heading level=\"1\">合成の祭へようこそ</Heading>\n</Section>\n";

// E (standalone-editions.md §0.7): an edition's folder served as a host of its own (localhost:8101 is
// /var/www/e/site/2027, localhost:8102 the site's top, /var/www/e/site; test-apache.sh). The 301 lines
// WebGenEngine writes in the folder's block send its old addresses on from that host's root, whatever
// their form; the top's block keeps scripts from running in the folder too; and the folder's lines say
// nothing of the same files at the top's /2027/. With and without mod_headers and mod_rewrite alike.
$e = 'http://localhost:8101';
$topE = 'http://localhost:8102';
foreach (['/old' => '/new/', '/old/' => '/new/'] as $from => $to) {
    [$status, $headers] = http('GET', $e . $from);
    check($status === 301 && str_ends_with((string) ($headers['location'] ?? ''), $to), "E: {$from} at the edition's own address goes on to {$to} ({$status} " . ($headers['location'] ?? '') . ')');
}
// A script's name is refused by the block before mod_alias sends it on (Require is decided before the
// fixups where a .htaccess's RedirectMatch is): its 301 line does nothing, at the site's top too.
refused("{$e}/old.php", 'E: an old address of a script\'s name, though it has a 301 line');
[$status] = http('GET', "{$e}/");
check($status === 200, "E: the folder's top page at its own address ({$status})");
refused("{$e}/evil.php", 'E: a script in the edition\'s folder, at its own address');
refused("{$topE}/2027/evil.php", 'E: and at the site\'s top');
[$status] = http('GET', "{$topE}/2027/old");
check($status !== 301, "E: the folder's lines say nothing of the top's /2027/old ({$status})");

if (in_array('--no-headers', $argv, true)) {
    // Without mod_headers the site's block skips its <IfModule> (standalone.md §8.2): everything is
    // served as before, never a 500, only without nosniff from Apache. The editor's PHP says it itself.
    foreach (["{$siteA}/", "{$b}/", "{$b}/style.css", "{$siteC}/", "{$siteD}/"] as $url) {
        [$status, $headers] = http('GET', $url);
        check($status === 200 && !isset($headers['x-content-type-options']), "without mod_headers, the site's {$url} is served, without nosniff ({$status})");
    }
    [$status, , $body] = http('GET', "{$b}/a/b/c");
    check($status === 404 && str_contains($body, '合成のページは見つかりません'), "without mod_headers, B's page for addresses not found is still shown ({$status})");
    refused("{$b}/evil.php", 'without mod_headers, a script left in the site\'s folder');
    servedAs($siteA, polyglots('/var/www/a/site/media'), false, 'without mod_headers, A');
    foreach (["{$a}/editor/", "{$a}/api/ping", "{$b}/cms/editor/", "{$b}/cms/editor/editor.mjs", "{$b}/cms/api/ping", "{$editorC}/editor/", "{$d}/editor/"] as $url) {
        [$status, $headers] = http('GET', $url);
        // (Its code alone is kept and asked again, no-cache: standalone.md §7.2.)
        check(in_array($status, [200, 401], true) && nosniff($headers) && ($headers['cache-control'] ?? '') === (str_ends_with($url, '.mjs') ? 'no-cache, private' : 'no-store, private'), "without mod_headers, the editor's {$url} says nosniff itself, its page and API never kept by a cache ({$status} " . ($headers['x-content-type-options'] ?? 'none') . ')');
    }
    report();
}

if (in_array('--no-rewrite', $argv, true)) {
    // Without mod_rewrite the editor does not open; the folders' own .htaccess still refuse everything in them.
    foreach (['data/wge.sqlite', 'data/audit.jsonl', 'data/probe.txt', 'data/first-admin.txt', 'data/plugins/collection-filter/plugin.json', 'data/', 'settings.php', 'packages/server/Accounts.php', 'packages/server/standalone-entry.php', 'packages/editor/index.html', '', '.htaccess'] as $path) {
        refused("{$wgeB}/{$path}", 'without rewrite, the WebGenEngine folder in the public one', 'WebGenEngine');
    }
    refused("{$wgeB}/data/wge.sqlite", 'the database', 'SQLite format');
    refusedBackups($wgeB, backupsIn("/var/www/b/cms/{$homeB}/data/backups")[0] ?? 'none', 'without rewrite, B');
    foreach (["{$b}/evil.php", "{$b}/evil.phtml", "{$b}/cms/evil.php", "{$b}/cms/evil.PHP", "{$wgeB}/index.php", "{$wgeB}/data/plugins/index.php", "{$siteC}/{$homeC}/index.php"] as $url) {
        refused($url, 'without rewrite, a script left in a public folder');
    }
    refused("{$siteA}/contact.php", 'without rewrite, the site\'s own form once the operator chose the block', 'FORM-RAN');
    foreach (['data/wge.sqlite', 'settings.php', 'packages/server/Accounts.php', ''] as $path) {
        refused("{$siteC}/{$homeC}/{$path}", 'without rewrite, C\'s WebGenEngine folder from the site', 'WebGenEngine');
    }
    [$status] = http('GET', "{$b}/cms/editor/");
    check($status === 404, "without rewrite, the editor does not open ({$status})");
    [$status, , $body] = http('GET', "{$b}/index.html");
    check($status === 200 && str_contains($body, '合成の祭へようこそ'), 'the published site is still served');
    // What D's screen kept in the data folder (site-settings.md §2): its folder's own .htaccess still refuses it.
    $historyD = array_map('basename', glob("/var/www/d/cms/{$homeD}/data/history/theme-*.json") ?: []);
    check($historyD !== [], 'without rewrite, D has a theme kept in history/ to look for');
    foreach (['data/site.json' => '画面で作った店', 'data/theme.json' => '7a3e9d', 'data/types.json' => 'sponsors', 'data/history/' => 'theme-', 'data/history/' . ($historyD[0] ?? 'none') => 'color'] as $path => $not) {
        refused("{$wgeD}/{$path}", 'without rewrite, what D\'s screen kept', $not);
    }
    [$status, , $body] = http('GET', "{$siteD}/");
    check($status === 200 && str_contains($body, '画面で作った店'), 'D\'s published site is still served');
    // The list of files, the last check, and a file moved aside (security-status.md): refused too.
    $keptD = array_map('basename', glob("/var/www/d/cms/{$homeD}/data/quarantine/*.bin") ?: []);
    check(count($keptD) === 1, 'without rewrite, D has a file moved aside to look for');
    foreach (['checksums.json' => 'sha256', 'data/integrity.json' => 'findings', 'data/quarantine/' => 'Index of', 'data/quarantine/' . ($keptD[0] ?? 'none') => 'RAN-', 'data/quarantine/' . str_replace('.bin', '.json', $keptD[0] ?? 'none') => 'dropped'] as $path => $not) {
        refused("{$wgeD}/{$path}", 'without rewrite, what the security status keeps', $not);
    }
    refused("{$wgeB}/checksums.json", 'without rewrite, B\'s list of files', 'sha256');
    // The page for addresses not found needs no mod_rewrite (site.md §11).
    [$status, , $body] = http('GET', "{$b}/a/b/c");
    [$cssStatus] = http('GET', "{$b}/style.css");
    check($status === 404 && str_contains($body, '合成のページは見つかりません') && str_contains($body, 'href="/style.css"') && $cssStatus === 200, "without rewrite, the site's page for addresses not found is still shown, from the site's root ({$status} {$cssStatus})");
    // Nor do the old addresses' 301s (mod_alias, redirects.md §4).
    [$status, $headers] = http('GET', "{$b}/old-place/");
    check($status === 301 && str_ends_with((string) ($headers['location'] ?? ''), '//localhost:8083/place.html'), "without rewrite, an old address still answers 301 ({$status} " . ($headers['location'] ?? '-') . ')');
    report();
}

// ------------------------------------------------- A: the editor and the site on origins of their own

[$status, $headers] = http('GET', "{$a}/");
check($status === 302 && ($headers['location'] ?? '') === '/editor/', "A: / goes to /editor/ ({$status})");
[$status, $headers, $body] = http('GET', "{$a}/editor/");
check($status === 200 && str_contains($body, 'editor.mjs') && ($headers['cache-control'] ?? '') === 'no-store, private', "A: the editor is served through index.php, never kept by a cache ({$status})");
// The theme screen's reading of a WordPress theme.json comes with the editor (docs/design/theme-import.md §6).
[$status, $headers, $body] = http('GET', "{$a}/editor/wp-theme-core.mjs");
[$importStatus, $importHeaders] = http('GET', "{$a}/editor/theme-import.mjs");
check($status === 200 && str_contains($body, 'export function convertWpTheme') && str_contains($headers['content-type'] ?? '', 'javascript') && $importStatus === 200 && str_contains($importHeaders['content-type'] ?? '', 'javascript'), "A: the theme screen's reading of WordPress themes is served ({$status} {$importStatus})");
[$status, $headers, $body] = http('GET', "{$a}/api/ping");
check($status === 401 && (json_decode($body, true)['login'] ?? null) === true && ($headers['cache-control'] ?? '') === 'no-store, private', "A: ping before signing in ({$status})");
// The admin screens' words (admin-english.md): the editor's tables in a folder of its own, the script
// run before a page is drawn, and the server's own tables (its words in the language asked).
[$status, $headers, $body] = http('GET', "{$a}/editor/words/en/nav.json");
[$bootStatus, $bootHeaders, $boot] = http('GET', "{$a}/editor/words-boot.js");
check($status === 200 && (json_decode($body, true)['nav.item.home'] ?? null) === 'Home' && str_contains($headers['content-type'] ?? '', 'json') && $bootStatus === 200 && str_contains($bootHeaders['content-type'] ?? '', 'javascript') && str_contains($boot, 'wge_lang'), "A: the words' tables and words-boot.js come with the editor ({$status}, {$bootStatus})");
[$lookStatus, $lookHeaders, $look] = http('GET', "{$a}/editor/look-boot.js");
check($lookStatus === 200 && str_contains($lookHeaders['content-type'] ?? '', 'javascript') && str_contains($look, 'wge-look'), "A: look-boot.js comes with the editor ({$lookStatus})");
[$status, , $body] = http('GET', "{$a}/api/ping", null, ['X-WGE-Lang' => 'en']);
check($status === 401 && (json_decode($body, true)['message'] ?? null) === 'Please sign in. If you have been away for a while, sign in again.', "A: the server's words in English, from its own tables ({$status})");
// The editor's answers are PHP's, each saying nosniff once (Standalone::HEADERS): its page, its files, the API.
// Its page and the API are never kept by a cache; its code is kept and asked again (standalone.md §7.2).
foreach (['/editor/' => 'no-store, private', '/editor/editor.mjs' => 'no-cache, private', '/editor/words/en.json' => 'no-cache, private', '/api/ping' => 'no-store, private'] as $path => $cache) {
    [$status, $headers] = http('GET', $a . $path);
    check(nosniff($headers) && ($headers['cache-control'] ?? '') === $cache && isset($headers['etag']) === ($cache === 'no-cache, private'), "A: the editor's {$path} says nosniff once, {$cache} ({$status} " . ($headers['x-content-type-options'] ?? 'none') . ' ' . ($headers['cache-control'] ?? '') . ')');
}
// Asked again with its ETag, as a browser asks (gzip, as mod_deflate may change the ETag it is sent
// with): 304 and no body, through index.php; another ETag, the file.
foreach (['/editor/editor.mjs', '/editor/words/ja.json'] as $path) {
    [$status, $headers] = http('GET', $a . $path, null, ['Accept-Encoding' => 'gzip']);
    [$again, $againHeaders, $againBody] = http('GET', $a . $path, null, ['Accept-Encoding' => 'gzip', 'If-None-Match' => $headers['etag'] ?? '"none"']);
    [$other] = http('GET', $a . $path, null, ['Accept-Encoding' => 'gzip', 'If-None-Match' => '"0000"']);
    // (mod_deflate adds -gzip to the ETag of what it compresses, not to a 304's.)
    check($status === 200 && $again === 304 && $againBody === '' && preg_replace('/-gzip"$/', '"', (string) ($againHeaders['etag'] ?? '')) === preg_replace('/-gzip"$/', '"', (string) ($headers['etag'] ?? '-')) && ($againHeaders['cache-control'] ?? '') === 'no-cache, private' && $other === 200, "A: {$path} asked again with its ETag " . ($headers['etag'] ?? 'none') . ": 304 ({$status} {$again} {$other})");
}
[, , $body] = http('GET', "{$a}/api/setup");
check((json_decode($body, true)['open'] ?? null) === true, 'A: the first admin can be made from the screen');
[$status, , $body] = http('POST', "{$a}/api/setup/check", ['passphrase' => (string) getenv('WGE_PASS_A')]);
check($status === 200 && json_decode($body, true)['probes'] === [], 'A: the WebGenEngine folder is outside the public folders: nothing to try from the browser');
[$status, $headers, $body] = http('POST', "{$a}/api/setup", ['passphrase' => (string) getenv('WGE_PASS_A'), 'name' => 'chief', 'password' => 'chief-password-1']);
$cookieA = cookieFrom($headers);
$made = json_decode($body, true);
check($status === 200 && $cookieA !== null && ($made['passphraseRemoved'] ?? null) === true, "A: the first admin is made, the passphrase spent: {$body}");
check(($made['siteHtaccess'] ?? null) === 'skipped' && ($made['siteScripts'] ?? null) === ['contact.php'], 'A: the site has a form of its own, so its .htaccess block is not written, and the form is named');
// The second step is required by default: the first admin sets it up before anything else.
[$status, , $body] = http('POST', "{$a}/api/pages/top/load", ['initialSource' => $page], ['Cookie' => (string) $cookieA, 'Origin' => $a]);
check(($made['enroll'] ?? null) === true && $status === 403 && (json_decode($body, true)['reason'] ?? null) === 'enroll', "A: with the default settings, nothing is done before the second step is set up ({$status})");
$cookieA = enroll($a, $a, (string) $cookieA, 'chief-password-1', 'A');
[$status, , $body] = http('POST', "{$a}/api/login", ['name' => 'chief', 'password' => 'chief-password-1'], ['Origin' => $a]);
check($status === 401 && (json_decode($body, true)['reason'] ?? null) === 'code-needed', "A: from then on, the password asks for the code ({$status})");
[$status, $headers] = http('POST', "{$a}/api/login", ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $GLOBALS['recoveryCodes'][0] ?? ''], ['Origin' => $a]);
check($status === 200 && cookieFrom($headers) !== null, "A: and the password with a code signs in (a recovery code here) ({$status})");
passkeyRound($a, $a, (string) $cookieA, 'chief-password-1', (string) ($GLOBALS['recoveryCodes'][1] ?? ''), 'A');
[$status, , $body] = http('GET', "{$siteA}/contact.php");
check($status === 200 && str_contains($body, 'FORM-RAN'), "A: the site's own form keeps running ({$status})");
check(str_contains(implode("\n", $headers['set-cookie']), 'Path=/; HttpOnly; SameSite=Strict'), 'A: the cookie is the root\'s');
$as = ['Cookie' => (string) $cookieA, 'Origin' => $a];
http('POST', "{$a}/api/pages/top/load", ['initialSource' => $page], $as);
[$status, , $body] = http('POST', "{$a}/api/pages/top/publish", ['revision' => 0], $as);
check($status === 200, "A: the top page is published ({$status} {$body})");
[$status, $headers, $body] = http('GET', "{$siteA}/");
check($status === 200 && str_contains($body, '合成の祭へようこそ'), "A: and served from the site's own origin ({$status})");
check(!isset($headers['x-content-type-options']), 'A: while the block is not written (the site\'s own form), Apache says no nosniff either (standalone.md §8.2)');
[$status, , $body] = http('GET', "{$siteA}/contact.php");
check($status === 200 && str_contains($body, 'FORM-RAN'), "A: publishing does not stop it either ({$status})");
// The operator decides to stop the site's scripts, and puts the block in place from the command line.
setSetting("/var/www/a/{$homeA}/settings.php", "'sameOriginScripts' => false,", "'sameOriginScripts' => false,\n    'siteHtaccess' => true,");
[$code, $out] = cli(['/var/www/a/cms/index.php', '--rebuild']);
check($code === 0 && str_contains($out, 'published pages again') && str_contains($out, 'no script runs there'), "A: index.php --rebuild from the command line, with the block: {$out}");
refused("{$siteA}/contact.php", 'A: with siteHtaccess true, the site\'s own form', 'FORM-RAN');
// With the block, every file of the site says nosniff, Apache's own refusal too ("always").
[$status, $headers] = http('GET', "{$siteA}/");
[$formStatus, $formHeaders] = http('GET', "{$siteA}/contact.php");
check($status === 200 && nosniff($headers) && str_starts_with($headers['content-type'] ?? '', 'text/html') && $formStatus === 403 && nosniff($formHeaders), "A: with the block, the site's page says nosniff, and so does the refusal of its form ({$status} {$formStatus})");
// An uploaded file that is a page with a script too (a polyglot): served as its name's type, nosniff.
servedAs($siteA, polyglots('/var/www/a/site/media'), true, 'A');
[$code, $out] = cli(['/var/www/a/cms/index.php', '--add-admin', 'second'], "second-password-1\n");
[$status] = http('POST', "{$a}/api/login", ['name' => 'second', 'password' => 'second-password-1'], ['Origin' => $a]);
check($code === 0 && str_contains($out, 'second can sign in now') && $status === 200, "A: index.php --add-admin from the command line, and the admin signs in ({$code} {$status})");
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
[$status, , $body] = http('GET', "{$b}/cms/editor/words/ja/common.json");
check($status === 200 && (json_decode($body, true)['common.lang.en'] ?? null) === 'English', "B: the words' tables in the folder ({$status})");
foreach (['data/wge.sqlite', 'data/audit.jsonl', 'data/first-admin.txt', 'data/plugins/collection-filter/plugin.json', 'settings.php', 'packages/server/Accounts.php', 'packages/server/words/ja/auth.json', ''] as $path) {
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
$cookieB = enroll("{$b}/cms", $b, (string) $cookieB, 'chief-password-1', 'B (in the folder)');
// The site shares the editor's origin: no passkeys unless the operator says so (passkey.md §2.4).
// (Names of their own: $body still holds the setup's answer, which the next checks read.)
[$pkStatus, , $pkBody] = http('POST', "{$b}/cms/api/account/passkeys/begin", ['name' => 'x', 'password' => 'chief-password-1', 'current' => (string) ($GLOBALS['recoveryCodes'][0] ?? '')], ['Cookie' => (string) $cookieB, 'Origin' => $b]);
[$pkStatus2] = http('POST', "{$b}/cms/api/login/passkey/begin", [], ['Origin' => $b]);
check($pkStatus === 409 && (json_decode($pkBody, true)['reason'] ?? null) === 'passkey-same-origin' && $pkStatus2 === 409, "B: the site shares the editor's origin, so no passkeys by default ({$pkStatus} {$pkStatus2})");
setSetting("/var/www/b/cms/{$homeB}/settings.php", "'sameOriginScripts' => false", "'sameOriginScripts' => false,\n    'sameOriginPasskeys' => true");
passkeyRound("{$b}/cms", $b, (string) $cookieB, 'chief-password-1', (string) ($GLOBALS['recoveryCodes'][1] ?? ''), 'B (in the folder, sameOriginPasskeys true)');
check((json_decode($body, true)['siteHtaccess'] ?? null) === 'written' && str_contains((string) @file_get_contents('/var/www/b/.htaccess'), '# BEGIN WebGenEngine'), "B: the site's .htaccess (the parent of the editor's folder) has the block; the editor's folders are not the site's scripts");
// Scripts put in the site's folder afterwards (by mistake, or by someone who could write there).
foreach (['evil.php', 'evil.phtml'] as $name) {
    file_put_contents("/var/www/b/{$name}", '<?php echo "RAN-" . "SCRIPT";' . "\n");
}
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
// The site's block says nosniff on the site's files and on the editor in its folder below, where
// PHP says it too: once, not twice, and the editor's Cache-Control as it was (requirements R6).
foreach (["{$b}/" => 'text/html', "{$b}/style.css" => 'text/css', "{$b}/evil.php" => 'text/html', "{$b}/cms/editor/" => 'text/html', "{$b}/cms/editor/editor.mjs" => 'javascript', "{$b}/cms/api/ping" => 'application/json'] as $url => $type) {
    [$status, $headers] = http('GET', $url);
    $editor = str_contains($url, '/cms/');
    check(nosniff($headers) && str_contains($headers['content-type'] ?? '', $type) && (!$editor || ($headers['cache-control'] ?? '') === (str_ends_with($url, '.mjs') ? 'no-cache, private' : 'no-store, private')), "B: {$url} says nosniff once, as {$type}" . ($editor ? ', its page and API never kept by a cache, its code asked again' : '') . " ({$status} " . ($headers['x-content-type-options'] ?? 'none') . ' ' . ($headers['cache-control'] ?? '') . ')');
}
// Cron, as registered (the web server's user), takes the day's backup in the data folder; nothing of
// it is served (docs/design/operations.md §3).
[$code, $out] = cli(['/var/www/b/cms/index.php', '--cron']);
$backupB = backupsIn("/var/www/b/cms/{$homeB}/data/backups")[0] ?? 'none';
check($code === 0 && $out === '' && $backupB !== 'none', "B: index.php --cron takes the day's backup, quietly ({$code} {$out})");
refusedBackups($wgeB, $backupB, 'B');
[$status, , $body] = http('GET', "{$b}/cms/api/cron", null, $as);
$cron = json_decode($body, true);
check($status === 200 && ($cron['state'] ?? null) === 'ok' && ($cron['lastRun']['sapi'] ?? null) === 'cli' && str_ends_with($cron['command']['command'] ?? '', '/var/www/b/cms/index.php --cron') && ($cron['command']['checked'] ?? null) === true, "B: an admin sees that cron ran, and the command to register: {$body}");
[$status, , $body] = http('GET', "{$b}/cms/api/backups", null, $as);
check($status === 200 && (json_decode($body, true)['backups'][0]['id'] ?? null) === $backupB, "B: and the backup ({$status})");
// The same origin: another's plugin whose scripts run in the visitors' browsers is refused (§8.3).
$viewer = ['permissions' => ['viewer-script']];
[$status, , $body] = http('POST', "{$b}/cms/api/plugins/ticker/enable", $viewer, $as);
check($status === 409 && (json_decode($body, true)['reason'] ?? null) === 'same-origin', "B: on one origin, another's plugin with viewer scripts is refused ({$status})");
// So is Google Analytics (docs/design/analytics.md): Google's script would run as the editor does.
[, , $body] = http('GET', "{$b}/cms/api/settings", null, $as);
$got = json_decode($body, true);
[$status, , $body] = http('POST', "{$b}/cms/api/settings", ['settings' => ['analytics' => 'G-T1ABC2DE3F'], 'expectedHash' => $got['hash'] ?? null], $as);
check(($got['analyticsAllowed'] ?? null) === false && $status === 422 && (json_decode($body, true)['key'] ?? null) === 'analytics' && str_contains($body, 'オリジン'), "B: on one origin, Google Analytics is refused too, saying why ({$status} {$body})");
// And Google Tag Manager (docs/design/tag-manager.md): the container's scripts would run as the editor does.
[$status, , $body] = http('POST', "{$b}/cms/api/settings", ['settings' => ['tagManager' => 'GTM-XXXXXXX'], 'expectedHash' => $got['hash'] ?? null], $as);
check($status === 422 && (json_decode($body, true)['key'] ?? null) === 'tagManager' && str_contains($body, 'オリジン'), "B: on one origin, Google Tag Manager is refused too, saying why ({$status} {$body})");
// WebGenEngine's own are not (the owner's decision of 2026-12-09, plugins.md §9): listed without being
// copied, and the operator's copy of the same bytes is WGE's own too.
[, , $body] = http('GET', "{$b}/cms/api/plugins", null, $as);
$listed = array_column(json_decode($body, true)['plugins'] ?? [], null, 'id');
check(($listed['nav-menu']['from'] ?? null) === 'wge' && ($listed['nav-menu']['bundled'] ?? null) === true && ($listed['collection-filter']['bundled'] ?? null) === true && !isset($listed['collection-filter']['from']) && ($listed['ticker']['sameOrigin'] ?? null) === true, "B: WGE's own are listed (nav-menu from its folder, collection-filter the operator's copy), another's says it cannot run here: {$body}");
$shipped = static fn (string $file): string => (string) file_get_contents(__DIR__ . '/../plugins/' . $file);
[$status, , $body] = http('POST', "{$b}/cms/api/plugins/collection-filter/enable", $viewer, $as);
[$scriptStatus, , $script] = http('GET', "{$b}/_wge/plugins/collection-filter/filter.js");
check($status === 200 && $scriptStatus === 200 && $script === $shipped('collection-filter/filter.js'), "B: on one origin, WGE's own (the operator's copy of the same bytes) is turned on, and its script is served as WGE ships it ({$status} {$scriptStatus})");
// One byte changed in the operator's copy: not WGE's own, held; the script goes when the site is written again.
$copied = "/var/www/b/cms/{$homeB}/data/plugins/collection-filter/filter.js";
file_put_contents($copied, $shipped('collection-filter/filter.js') . ' ');
[, , $body] = http('GET', "{$b}/cms/api/plugins", null, $as);
$listed = array_column(json_decode($body, true)['plugins'] ?? [], null, 'id');
[$code, $out] = cli(['/var/www/b/cms/index.php', '--rebuild']);
[$scriptStatus] = http('GET', "{$b}/_wge/plugins/collection-filter/filter.js");
check(($listed['collection-filter']['state'] ?? null) === 'held' && $code === 0 && $scriptStatus === 404, "B: a copy with one byte changed is held, and index.php --rebuild takes its script away ({$code} {$scriptStatus}): {$out}");
[$status, , $body] = http('POST', "{$b}/cms/api/plugins/collection-filter/enable", $viewer, $as);
check($status === 409 && (json_decode($body, true)['reason'] ?? null) === 'same-origin', "B: and it is refused when turned on again ({$status})");
file_put_contents($copied, $shipped('collection-filter/filter.js'));
// WGE's own from its folder: turned on, served as shipped, and kept by --rebuild from the command line.
[$status] = http('POST', "{$b}/cms/api/plugins/nav-menu/enable", $viewer, $as);
[$code] = cli(['/var/www/b/cms/index.php', '--rebuild']);
[$scriptStatus, , $script] = http('GET', "{$b}/_wge/plugins/nav-menu/menu.js");
check($status === 200 && $code === 0 && $scriptStatus === 200 && $script === $shipped('nav-menu/menu.js'), "B: the menu's plugin from WGE's folder is turned on on one origin, served as shipped, and --rebuild keeps it ({$status} {$code} {$scriptStatus})");
// Another's, when the operator says so in the settings (§8.3).
setSetting("/var/www/b/cms/{$homeB}/settings.php", "'sameOriginScripts' => false", "'sameOriginScripts' => true");
[$status, , $body] = http('POST', "{$b}/cms/api/plugins/ticker/enable", $viewer, $as);
[$scriptStatus, , $script] = http('GET', "{$b}/_wge/plugins/ticker/ticker.js");
check($status === 200 && $scriptStatus === 200 && str_contains($script, 'synthetic'), "B: with sameOriginScripts true, another's is turned on, and its script is served ({$status} {$scriptStatus})");
[, , $body] = http('GET', "{$b}/cms/api/settings", null, $as);
check((json_decode($body, true)['analyticsAllowed'] ?? null) === true, 'B: and Google Analytics may be on');
// A page written where the editor is: it is written, but the editor's folder answers first.
$cmsPage = "<Section>\n  <Heading level=\"1\">エディタの場所のページ</Heading>\n</Section>\n";
http('POST', "{$b}/cms/api/pages/clash/load", ['initialSource' => $cmsPage, 'meta' => ['title' => 'ぶつかるページ', 'path' => 'cms/index.html']], $as);
[$status, , $body] = http('POST', "{$b}/cms/api/pages/clash/publish", ['revision' => 0], $as);
[$editorStatus, $headers] = http('GET', "{$b}/cms/");
[$pageStatus, , $pageBody] = http('GET', "{$b}/cms/index.html");
check($editorStatus === 302 && ($headers['location'] ?? '') === '/cms/editor/' && !str_contains($pageBody, 'エディタの場所のページ'), "B: a page published at cms/index.html ({$status}) does not hide the editor; the page is not seen ({$pageStatus})");
[$status] = http('GET', "{$b}/cms/editor/");
check($status === 200, 'B: and the editor still opens');
// A page's Embed may name the editor's folder (the format does not know where the editor is), but the
// editor is put in no frame, not even by the site's pages on its origin: every answer says so, signed
// in or not (rendering.md §7.2, standalone.md §4.10).
$embedPage = "<Section>\n  <Embed src=\"/cms/editor/login.html\" title=\"合成の埋め込み\" />\n</Section>\n";
http('POST', "{$b}/cms/api/pages/embeds/load", ['initialSource' => $embedPage, 'meta' => ['title' => '埋め込み', 'path' => 'embeds.html']], $as);
[$status, , $body] = http('POST', "{$b}/cms/api/pages/embeds/publish", ['revision' => 0], $as);
[$pageStatus, , $pageBody] = http('GET', "{$b}/embeds.html");
check($status === 200 && $pageStatus === 200 && str_contains($pageBody, '<iframe class="wge-embed" src="cms/editor/login.html" title="合成の埋め込み" loading="lazy"></iframe>'), "B: a page with an Embed of the editor's folder is published ({$status} {$pageStatus} {$body})");
foreach (['/cms/editor/index.html', '/cms/editor/login.html', '/cms/editor/editor.mjs', '/cms/api/ping', '/cms/', '/cms/editor/none.html', '/cms/api/none'] as $path) {
    foreach ([[], ['Cookie' => (string) $cookieB]] as $signedIn) {
        [$status, $headers] = http('GET', $b . $path, null, $signedIn);
        // And stylesheets and fonts from the editor's server and Google Fonts only (the site's theme has no font.stylesheet; standalone.md §7.1);
        // the editor's code, answered before the theme is read, with none but the editor's own (standalone.md §7.2).
        $policy = array_map('trim', explode(';', $headers['content-security-policy'] ?? ''));
        $code = str_ends_with($path, '.mjs');
        check(in_array($code ? "style-src 'self' 'unsafe-inline'" : "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com", $policy, true) && in_array($code ? "font-src 'self'" : "font-src 'self' https://fonts.gstatic.com", $policy, true), "B: {$path}: stylesheets and fonts from the editor's server" . ($code ? '' : ' and Google Fonts') . ' only' . ($signedIn === [] ? '' : ', signed in'));
        check(($headers['x-frame-options'] ?? null) === 'DENY' && in_array("frame-ancestors 'none'", array_map('trim', explode(';', $headers['content-security-policy'] ?? '')), true), "B: {$path} is put in no frame" . ($signedIn === [] ? '' : ', signed in') ." ({$status} " . ($headers['x-frame-options'] ?? '-') . ' / ' . ($headers['content-security-policy'] ?? '-') . ')');
    }
}

// ------------------------------------------------- B: the page for addresses not found (site.md §11)

// A header with the folding menu and a picture, a page, and the page for addresses not found with a
// picture, links and the way to the top. Shown at a deep address, everything on it is found.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
[, , $body] = http('POST', "{$b}/cms/api/media", ['data' => base64_encode($png)], $as);
$picture = (string) (json_decode($body, true)['src'] ?? '');
$header = "<Section>\n  <Nav aria-label=\"合成のメニュー\" narrow=\"menu\" current=\"auto\">\n    <NavLink href=\"/\">トップ</NavLink>\n    <NavLink href=\"/exhibitors.html\">出展</NavLink>\n  </Nav>\n  <Image src=\"{$picture}\" alt=\"合成のロゴ\" />\n</Section>\n";
http('POST', "{$b}/cms/api/pages/part-header/load", ['initialSource' => $header], $as);
[$status] = http('POST', "{$b}/cms/api/pages/part-header/publish", ['revision' => 0], $as);
http('POST', "{$b}/cms/api/pages/exh/load", ['initialSource' => "<Text>合成の出展</Text>\n", 'meta' => ['title' => '出展', 'path' => 'exhibitors.html']], $as);
http('POST', "{$b}/cms/api/pages/exh/publish", ['revision' => 0], $as);
$missing = "<Section>\n  <Heading level=\"1\">合成のページは見つかりません</Heading>\n  <Text><Link href=\"/exhibitors.html\">出展</Link>・<Link href=\"/#access\">アクセス</Link></Text>\n  <Image src=\"{$picture}\" alt=\"合成の絵\" />\n  <Button href=\"/\" variant=\"primary\">トップページへ</Button>\n</Section>\n";
[$status, , $body] = http('POST', "{$b}/cms/api/pages/part-404/load", ['initialSource' => $missing], $as);
check($status === 200 && $picture !== '', "B: the page for addresses not found is made ({$status} {$picture})");
[$status] = http('GET', "{$b}/no/such/page");
check($status === 404, "B: before it is published, an address the site does not have is Apache's 404 ({$status})");
[$status, , $body] = http('POST', "{$b}/cms/api/pages/part-404/publish", ['revision' => 0], $as);
$said = json_decode($body, true)['htaccess'] ?? null;
check($status === 200 && $said === ['state' => 'written', 'notFound' => 'block'] && str_contains((string) file_get_contents('/var/www/b/.htaccess'), "\nErrorDocument 404 /404.html\n"), "B: published, the site's .htaccess shows it for addresses not found, and the answer says so: {$body}");
foreach (['/a/b/c', '/nope.html', '/a/b/c/d/e/f.html', '/media/nope.png'] as $deep) {
    [$status, $headers, $html] = http('GET', $b . $deep);
    check($status === 404 && str_contains($html, '合成のページは見つかりません') && str_contains($html, '<meta name="robots" content="noindex, nofollow">'), "B: {$deep} is the page for addresses not found, with the status 404 ({$status})");
    // Every address on it, read from where it is shown: all found, however deep the address.
    preg_match_all('~\s(?:href|src)="([^"#][^"]*)"~', $html, $m);
    $bad = [];
    foreach (array_unique($m[1]) as $ref) {
        if (preg_match('#^https?://#', $ref) === 1) {
            continue;
        }
        $url = (string) preg_replace('/#.*$/s', '', str_starts_with($ref, '/') ? $b . $ref : $b . dirname($deep . 'x') . '/' . $ref);
        [$got] = http('GET', $url);
        if ($got !== 200) {
            $bad[] = "{$ref} ({$got})";
        }
    }
    check($bad === [] && count($m[1]) >= 6, "B: at {$deep}, every address on it is found (" . count($m[1]) . '): ' . json_encode($bad));
}
[$status, $headers, $html] = http('GET', "{$b}/a/b/c");
check(str_contains($html, '/_wge/plugins/nav-menu/menu.js?v=') && str_contains($html, '/style.css') && str_contains($html, $picture === '' ? 'no picture' : '/media/' . basename($picture)), 'B: among them, the menu\'s script, the stylesheet and the picture');
[$pictureStatus, $pictureHeaders] = http('GET', "{$b}/media/" . basename($picture));
check($status === 404 && nosniff($headers) && $pictureStatus === 200 && ($pictureHeaders['content-type'] ?? '') === 'image/png' && nosniff($pictureHeaders), "B: the page for addresses not found (404) and the uploaded picture (image/png) say nosniff ({$status} {$pictureStatus})");
[$status, , $html] = http('GET', "{$b}/404.html");
check($status === 200 && str_contains($html, 'noindex'), "B: /404.html itself is served, noindex ({$status})");
[, , $map] = http('GET', "{$b}/sitemap.xml");
check(str_contains($map, '<loc>http://localhost:8083/exhibitors.html</loc>') && !str_contains($map, '404'), 'B: it is not in the sitemap');
// The editor's own answers stay its own under the site's ErrorDocument: the API's JSON, the editor's files.
[$status, , $body] = http('GET', "{$b}/cms/api/pages/exh/versions/999", null, $as);
check($status === 404 && (json_decode($body, true)['reason'] ?? null) === 'not-found', "B: the API's 404 is still its JSON ({$status} {$body})");
[$status, , $body] = http('GET', "{$b}/cms/editor/nope.html");
check($status === 404 && !str_contains($body, '合成のページは見つかりません'), "B: and the editor's own 404 is not the site's page ({$status})");
// Taken off the site: the line goes, and Apache's own 404 comes back.
[, , $body] = http('GET', "{$b}/cms/api/pages/part-404/versions", null, $as);
[$status, , $body] = http('POST', "{$b}/cms/api/pages/part-404/undo-publish", ['versionId' => json_decode($body, true)['versions'][0]['id'] ?? 0, 'unpublish' => true], $as);
[$deepStatus, , $html] = http('GET', "{$b}/a/b/c");
check($status === 200 && !str_contains((string) file_get_contents('/var/www/b/.htaccess'), 'ErrorDocument') && $deepStatus === 404 && !str_contains($html, '合成のページは見つかりません'), "B: taken off the site, the .htaccess line goes and Apache's 404 is back ({$status} {$deepStatus})");
// Published again (and left so, for the checks without mod_rewrite).
http('POST', "{$b}/cms/api/pages/part-404/publish", ['revision' => 0], $as);
[$code] = cli(['/var/www/b/cms/index.php', '--add-admin', 'third'], "third-password-12\n");
[$status, , $html] = http('GET', "{$b}/a/b/c");
check($code === 0 && $status === 404 && str_contains($html, '合成のページは見つかりません'), "B: published again; index.php --add-admin keeps the .htaccess line ({$code} {$status})");
// The header with the folding menu taken off again, so the pages after this have no script.
[, , $body] = http('GET', "{$b}/cms/api/pages/part-header/versions", null, $as);
[$status] = http('POST', "{$b}/cms/api/pages/part-header/undo-publish", ['versionId' => json_decode($body, true)['versions'][0]['id'] ?? 0, 'unpublish' => true], $as);
[, , $html] = http('GET', "{$b}/a/b/c");
check($status === 200 && !str_contains($html, '<script') && str_contains($html, '合成のページは見つかりません'), "B: the header taken off, the page for addresses not found is written again without it ({$status})");

// ------------------------------------------------- B: old addresses sent on (redirects.md)

// A page published, its path changed and published again: Apache answers the old address with a 301 to
// the new one (the line in the site's block, mod_alias), with or without a folder's last "/"; an address
// below it or next to it is not sent on; the page put at the old address is what a server that does not
// read .htaccess would serve.
http('POST', "{$b}/cms/api/pages/moving/load", ['initialSource' => "<Text>合成の移るページ</Text>\n", 'meta' => ['title' => '移るページ', 'path' => 'old-place/index.html']], $as);
http('POST', "{$b}/cms/api/pages/moving/publish", ['revision' => 0], $as);
http('POST', "{$b}/cms/api/pages/moving/meta", ['title' => '移るページ', 'path' => 'new/place.html'], $as);
[$status] = http('POST', "{$b}/cms/api/pages/moving/publish", ['revision' => 0], $as);
$htB = (string) file_get_contents('/var/www/b/.htaccess');
check($status === 200 && str_contains($htB, "\nRedirectMatch 301 ^/old-place/?$ /new/place.html\n"), "B: moved and published: its old address's line in the site's block ({$status})");
// Where it sends one is read by its end: Apache writes the host it was asked by in front of the path.
$sentTo = static fn (array $headers, string $path): bool => str_ends_with((string) ($headers['location'] ?? ''), '//localhost:8083' . $path);
foreach (['/old-place/', '/old-place'] as $old) {
    [$oldStatus, $oldHeaders] = http('GET', $b . $old);
    check($oldStatus === 301 && $sentTo($oldHeaders, '/new/place.html'), "B: {$old} answers 301 to the new address ({$oldStatus} " . ($oldHeaders['location'] ?? '-') . ')');
}
[$newStatus, , $newHtml] = http('GET', "{$b}/new/place.html");
[$belowStatus] = http('GET', "{$b}/old-place/below/");
[$nextStatus] = http('GET', "{$b}/old-place-2/");
check($newStatus === 200 && str_contains($newHtml, '合成の移るページ') && $belowStatus === 404 && $nextStatus === 404, "B: the new address is the page; an address below the old one and one next to it are not sent on ({$newStatus} {$belowStatus} {$nextStatus})");
$stubB = (string) @file_get_contents('/var/www/b/old-place/index.html');
check(str_contains($stubB, 'url=../new/place.html') && str_contains($stubB, 'rel="canonical" href="http://localhost:8083/new/place.html"'), 'B: and the page put at the old address sends on there by itself');
// Moved again: each old address goes straight to where it is now.
http('POST', "{$b}/cms/api/pages/moving/meta", ['title' => '移るページ', 'path' => 'place.html'], $as);
http('POST', "{$b}/cms/api/pages/moving/publish", ['revision' => 0], $as);
[$status, $headers] = http('GET', "{$b}/new/place.html");
[$firstStatus, $firstHeaders] = http('GET', "{$b}/old-place/");
check($status === 301 && $sentTo($headers, '/place.html') && $firstStatus === 301 && $sentTo($firstHeaders, '/place.html'), "B: moved again: both old addresses go straight to where it is now ({$status} {$firstStatus})");
[, , $body] = http('GET', "{$b}/cms/api/redirects", null, $as);
$listB = json_decode($body, true);
$fromsB = array_column($listB['redirects'] ?? [], 'from');
check(($listB['siteBlock'] ?? null) === 'on' && in_array('/old-place/', $fromsB, true) && in_array('/new/place.html', $fromsB, true), 'B: the admins\' list has both, and says the block is there: ' . $body);
[$status] = http('POST', "{$b}/cms/api/redirects/delete", ['from' => ['/new/place.html']], $as);
[$goneStatus] = http('GET', "{$b}/new/place.html");
check($status === 200 && $goneStatus === 404 && !str_contains((string) file_get_contents('/var/www/b/.htaccess'), '/new/place'), "B: deleted from the list: the address is not found again ({$status} {$goneStatus})");
// The editor's own answers are not sent anywhere by them; /old-place/ is left, for the checks without mod_rewrite.
[$status] = http('GET', "{$b}/cms/editor/");
check($status === 200, "B: the editor still opens ({$status})");

// ------------------------------------------------- C: the editor's public folder inside the site's, WebGenEngine beside it

foreach (['data/wge.sqlite', 'data/first-admin.txt', 'settings.php', 'packages/server/Accounts.php', 'index.php', ''] as $path) {
    refused("{$siteC}/{$homeC}/{$path}", 'C: the WebGenEngine folder, inside the site\'s public folder', 'WebGenEngine');
}
refused("{$siteC}/{$homeC}/index.php", 'C: a script in the WebGenEngine folder');
foreach (['/cms/', '/cms/editor/', '/cms/api/ping'] as $path) {
    [$status] = http('GET', $siteC . $path);
    check($status === 403 || $status === 404, "C: the editor's files through the site's address are not the editor ({$path}: {$status})");
}
[$status, , $body] = http('POST', "{$editorC}/api/setup/check", ['passphrase' => (string) getenv('WGE_PASS_C')]);
check($status === 200 && json_decode($body, true)['probes'] === [], 'C: outside the editor\'s public folder, so nothing is tried from the browser (the page says it may be inside another one)');
[$status, $headers, $body] = http('POST', "{$editorC}/api/setup", ['passphrase' => (string) getenv('WGE_PASS_C'), 'name' => 'chief', 'password' => 'chief-password-1']);
$made = json_decode($body, true);
$as = ['Cookie' => enroll($editorC, $editorC, (string) cookieFrom($headers), 'chief-password-1', 'C'), 'Origin' => $editorC];
check($status === 200 && ($made['siteHtaccess'] ?? null) === 'written', "C: the site's block is written; the editor's folders in it are not taken for the site's scripts ({$body})");
[$status] = http('GET', "{$editorC}/editor/");
check($status === 200, "C: under the site's block, the editor still runs ({$status})");
http('POST', "{$editorC}/api/pages/top/load", ['initialSource' => $page], $as);
[$status] = http('POST', "{$editorC}/api/pages/top/publish", ['revision' => 0], $as);
[$siteStatus, , $body] = http('GET', "{$siteC}/");
check($status === 200 && $siteStatus === 200 && str_contains($body, '合成の祭へようこそ'), "C: published and served ({$status} {$siteStatus})");
// The editor's public folder is inside the site's, under its block: nosniff once there too.
[$siteStatus, $siteHeaders] = http('GET', "{$siteC}/");
[$status, $headers] = http('GET', "{$editorC}/editor/");
check(nosniff($siteHeaders) && nosniff($headers) && ($headers['cache-control'] ?? '') === 'no-store, private', "C: the site and the editor in its folder say nosniff once ({$siteStatus} {$status} " . ($headers['x-content-type-options'] ?? 'none') . ')');
refused("{$siteC}/{$homeC}/data/wge.sqlite", 'C: the database, after publishing', 'SQLite format');
[$code] = cli(['/var/www/c/cms/index.php', '--cron']);
$backupC = backupsIn("/var/www/c/{$homeC}/data/backups")[0] ?? 'none';
check($code === 0 && $backupC !== 'none', "C: cron's backup ({$code})");
refusedBackups("{$siteC}/{$homeC}", $backupC, 'C, from the site\'s address');
// A likely mistake: the site's folder set to the editor's own public folder. Its block would take
// the editor's place and lock it out, so nothing is served until it is put right.
setSetting("/var/www/c/{$homeC}/settings.php", "'siteDir' => '/var/www/c',", "'siteDir' => '/var/www/c/cms',");
[$status, , $body] = http('GET', "{$editorC}/editor/");
check($status === 503 && trim($body) === 'not configured' && str_contains((string) file_get_contents('/var/www/c/cms/.htaccess'), 'RewriteRule ^ index.php'), "C: siteDir set to the editor's folder is refused, and the editor's block stays ({$status})");
setSetting("/var/www/c/{$homeC}/settings.php", "'siteDir' => '/var/www/c/cms',", "'siteDir' => '/var/www/c',");
[$status] = http('GET', "{$editorC}/editor/");
check($status === 200, "C: put right, the editor opens again ({$status})");

// ------------------------------------------------- D: settings.php says where things are; the rest is chosen on the screen (site-settings.md)

[$status, $headers, $body] = http('POST', "{$d}/api/setup", ['passphrase' => (string) getenv('WGE_PASS_D'), 'name' => 'chief', 'password' => 'chief-password-1']);
check($status === 200, "D: the first admin ({$status})");
$asD = ['Cookie' => enroll($d, $d, (string) cookieFrom($headers), 'chief-password-1', 'D'), 'Origin' => $d];
[$status, , $body] = http('GET', "{$d}/api/ping", null, $asD);
$ping = json_decode($body, true);
check($status === 200 && !isset($ping['site']) && !isset($ping['blog']), "D: with no name in settings.php, no kind of site yet ({$status})");
[$status, , $body] = http('GET', "{$d}/api/settings", null, $asD);
$got = json_decode($body, true);
check($status === 200 && ($got['firstTime'] ?? null) === true && ($got['kind'] ?? null) === 'none' && ($got['fixed'] ?? null) === [], "D: the screen asks for the kind, the first time: {$body}");
[$status, , $body] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店'], 'expectedHash' => null], $asD);
$got = json_decode($body, true);
check($status === 200 && ($got['kind'] ?? null) === 'site' && is_file("/var/www/d/cms/{$homeD}/data/site.json"), "D: a site of pages and its name, chosen on the screen, kept in the data folder ({$status} {$body})");
[, , $body] = http('GET', "{$d}/api/ping", null, $asD);
check((json_decode($body, true)['siteName'] ?? null) === '画面で作った店', 'D: and from the next request the editor is a site\'s');
$pngD = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
[, , $body] = http('POST', "{$d}/api/media", ['data' => base64_encode($pngD)], $asD);
$iconD = '/media/' . basename((string) (json_decode($body, true)['src'] ?? ''));
[$status, , $body] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD], 'expectedHash' => $got['hash'] ?? null], $asD);
check($status === 200, "D: an icon sent from the screen is the site's ({$status} {$body})");
[, , $body] = http('GET', "{$d}/api/theme", null, $asD);
$themeD = json_decode($body, true)['default'] ?? [];
$themeD['color']['primary'] = '#2f4f9d';
[$status, , $body] = http('POST', "{$d}/api/theme", ['theme' => $themeD, 'expectedHash' => null], $asD);
$themeHash = json_decode($body, true)['hash'] ?? null;
$themeD['color']['primary'] = '#7a3e9d';
[$status2, , $body] = http('POST', "{$d}/api/theme", ['theme' => $themeD, 'expectedHash' => $themeHash], $asD);
check($status === 200 && $status2 === 200, "D: a theme, and another (the one before kept) ({$status} {$status2} {$body})");
$declD = ['version' => 1, 'types' => [['id' => 'sponsors', 'label' => '協賛', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]];
[$status, , $body] = http('POST', "{$d}/api/types", ['types' => $declD, 'expectedHash' => null], $asD);
check($status === 200, "D: data types ({$status} {$body})");
http('POST', "{$d}/api/pages/top/load", ['initialSource' => $page], $asD);
[$status] = http('POST', "{$d}/api/pages/top/publish", ['revision' => 0], $asD);
[$siteStatus, , $html] = http('GET', "{$siteD}/");
[, , $css] = http('GET', "{$siteD}/style.css");
[$iconStatus] = http('GET', $siteD . $iconD);
check($status === 200 && $siteStatus === 200 && str_contains($html, '合成の祭へようこそ') && str_contains($html, '画面で作った店') && str_contains($html, 'href="' . substr($iconD, 1) . '"') && str_contains($css, '#7a3e9d') && $iconStatus === 200, "D: published with the name, icon and theme chosen on the screen ({$status} {$siteStatus} {$iconStatus})");
[$status, , $body] = http('GET', "{$d}/api/settings", null, $asD);
check((json_decode($body, true)['kinds'] ?? null) === ['site', 'site-blog'], "D: once published, the kind stays (a blog may be added): {$body}");
// What the screen keeps is in the data folder, inside the editor's public folder here: never served.
// (The site's settings keep their versions there too by now, site-settings.md §6.2.6: only the theme's are counted.)
$historyD = array_map('basename', glob("/var/www/d/cms/{$homeD}/data/history/theme-*.json") ?: []);
check(count($historyD) === 1, 'D: the theme before is kept in history/');
foreach (['data/site.json' => '画面で作った店', 'data/theme.json' => '7a3e9d', 'data/types.json' => 'sponsors', 'data/history/' => 'theme-', 'data/history/' . ($historyD[0] ?? 'none') => 'color', 'data/.admin.lock' => 'nothing-in-a-lock'] as $path => $not) {
    refused("{$wgeD}/{$path}", 'D: what the screen keeps in the data folder', $not);
}
// The command line (cron, --rebuild) serves the same site: the screen's settings are read there too.
[$code, $out] = cli(["/var/www/d/cms/index.php", '--rebuild']);
[, , $html] = http('GET', "{$siteD}/");
check($code === 0 && str_contains($out, 'wrote 1') && str_contains($html, '画面で作った店'), "D: index.php --rebuild writes the site the screen made: {$out}");
[$code, $out] = cli(["/var/www/d/cms/index.php", '--cron']);
check($code === 0, "D: and cron runs ({$code} {$out})");
// D's PHP runs a file before every script (auto_prepend_file): the command to register names index.php all
// the same, and the updates find index.php (updates.md §6).
[$status, , $body] = http('GET', "{$d}/api/cron", null, $asD);
check($status === 200 && str_ends_with(json_decode($body, true)['command']['command'] ?? '', '/var/www/d/cms/index.php --cron'), "D: the command to register, with a file run before index.php: {$body}");
// The uploaded files listed (docs/design/media.md), in the files for a rental server: a PDF uploaded with
// its name, listed with where each is used; one nothing uses taken away, from the site at once; the icon not.
$pdfD = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";
[$status, , $body] = http('POST', "{$d}/api/media", ['data' => base64_encode($pdfD), 'kind' => 'document', 'name' => '申込書.pdf'], $asD);
$pdfFileD = basename((string) (json_decode($body, true)['src'] ?? ''));
[$pdfStatus] = http('GET', "{$siteD}/media/{$pdfFileD}");
[$listStatus, , $body] = http('GET', "{$d}/api/media", null, $asD);
$listedD = array_column(json_decode($body, true)['files'] ?? [], null, 'file');
check($status === 200 && $pdfStatus === 200 && $listStatus === 200 && ($listedD[$pdfFileD]['name'] ?? null) === '申込書.pdf' && ($listedD[basename($iconD)]['settings'] ?? null) === ['icon'], "D: the uploaded files are listed with their names, the icon as the settings' ({$status} {$pdfStatus} {$listStatus})");
[, $pdfHeaders] = http('GET', "{$siteD}/media/{$pdfFileD}");
[, $iconHeaders] = http('GET', $siteD . $iconD);
[, $siteHeaders] = http('GET', "{$siteD}/");
check(($pdfHeaders['content-type'] ?? '') === 'application/pdf' && nosniff($pdfHeaders) && ($iconHeaders['content-type'] ?? '') === 'image/png' && nosniff($iconHeaders) && nosniff($siteHeaders), 'D: the uploaded PDF and picture are served as their types, and they and the site say nosniff (' . ($pdfHeaders['content-type'] ?? 'none') . ' ' . ($iconHeaders['content-type'] ?? 'none') . ')');
[$status, , $body] = http('POST', "{$d}/api/media/" . basename($iconD) . '/delete', [], $asD);
[$iconStatus] = http('GET', $siteD . $iconD);
check($status === 409 && (json_decode($body, true)['reason'] ?? null) === 'in-use' && $iconStatus === 200, "D: the icon in use is not taken away ({$status} {$iconStatus})");
[$status] = http('POST', "{$d}/api/media/{$pdfFileD}/delete", [], $asD);
[$pdfStatus] = http('GET', "{$siteD}/media/{$pdfFileD}");
check($status === 200 && $pdfStatus === 404, "D: the PDF nothing uses is taken away, and the site no more has it ({$status} {$pdfStatus})");
// The editor's files of the list are in the set: without them the editor loads no window, and says nothing.
foreach (['media.html', 'media-page.mjs', 'media-library.mjs', 'media-library-core.mjs'] as $file) {
    [$status, $headers] = http('GET', "{$d}/editor/{$file}");
    check($status === 200 && str_contains($headers['content-type'] ?? '', str_ends_with($file, '.html') ? 'text/html' : 'javascript'), "D: the editor's {$file} is in the set and served ({$status})");
}
// Search Console's token and Google Analytics (docs/design/analytics.md), the site on an origin of its
// own: written, and Apache serves the site's file as the pages' hash says. Taken away again after.
[, , $body] = http('GET', "{$d}/api/settings", null, $asD);
$got = json_decode($body, true);
$tokenD = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
[$status, , $body] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD, 'verification' => $tokenD, 'analytics' => 'G-T1ABC2DE3F'], 'expectedHash' => $got['hash'] ?? null], $asD);
$saved = json_decode($body, true);
[$siteStatus, , $html] = http('GET', "{$siteD}/");
[$jsStatus, $jsHeaders, $js] = http('GET', "{$siteD}/_wge/analytics.js");
check(($got['analyticsAllowed'] ?? null) === true && $status === 200 && $siteStatus === 200 && str_contains($html, '<meta name="google-site-verification" content="' . $tokenD . '">') && str_contains($html, '<script async src="https://www.googletagmanager.com/gtag/js?id=G-T1ABC2DE3F"></script>'), "D: Search Console's token and Google's tag on the top page ({$status} {$siteStatus})");
check($jsStatus === 200 && str_contains($js, "gtag('config', 'G-T1ABC2DE3F');") && str_contains($jsHeaders['content-type'] ?? '', 'javascript') && preg_match('#<script src="_wge/analytics\.js\?v=[0-9a-f]{16}" integrity="(sha384-[^"]+)" defer>#', $html, $m) === 1 && $m[1] === 'sha384-' . base64_encode(hash('sha384', $js, true)), "D: the site's file is served as a script, its hash the page's (" . $jsStatus . ' ' . ($jsHeaders['content-type'] ?? '') . ')');
[$status] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD], 'expectedHash' => $saved['hash'] ?? null], $asD);
[, , $html] = http('GET', "{$siteD}/");
[$jsStatus] = http('GET', "{$siteD}/_wge/analytics.js");
check($status === 200 && !str_contains($html, 'google') && $jsStatus === 404, "D: taken away, the page says nothing of Google and the file is gone ({$status} {$jsStatus})");
// Google Tag Manager the same way (docs/design/tag-manager.md): the site's file first, then the
// container, before the title; Apache serves the file as the page's hash says. Taken away again after.
[, , $body] = http('GET', "{$d}/api/settings", null, $asD);
$got = json_decode($body, true);
[$status, , $body] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD, 'tagManager' => 'GTM-XXXXXXX'], 'expectedHash' => $got['hash'] ?? null], $asD);
$saved = json_decode($body, true);
[$siteStatus, , $html] = http('GET', "{$siteD}/");
[$jsStatus, $jsHeaders, $js] = http('GET', "{$siteD}/_wge/tag-manager.js");
check($status === 200 && $siteStatus === 200 && $jsStatus === 200 && str_contains($jsHeaders['content-type'] ?? '', 'javascript') && preg_match('#<script src="_wge/tag-manager\.js\?v=[0-9a-f]{16}" integrity="(sha384-[^"]+)"></script>\n<script async src="https://www\.googletagmanager\.com/gtm\.js\?id=GTM-XXXXXXX"></script>\n<title>#', $html, $m) === 1 && $m[1] === 'sha384-' . base64_encode(hash('sha384', $js, true)), "D: Google Tag Manager: the site's file, then the container, before the title; the file served as a script, its hash the page's ({$status} {$siteStatus} {$jsStatus} " . ($jsHeaders['content-type'] ?? '') . ')');
[$status] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD], 'expectedHash' => $saved['hash'] ?? null], $asD);
[, , $html] = http('GET', "{$siteD}/");
[$jsStatus] = http('GET', "{$siteD}/_wge/tag-manager.js");
check($status === 200 && !str_contains($html, 'google') && $jsStatus === 404, "D: Google Tag Manager taken away, the page says nothing of Google and the file is gone ({$status} {$jsStatus})");
// A blog added to it, with a category and a tag on a post (docs/design/taxonomy.md): the kit has
// Taxonomy.php and the screens' files, and Apache serves the pages of each from blog/, as --rebuild
// writes them again.
foreach (['terms.html' => 'カテゴリー・タグ', 'terms.mjs' => 'termProblem', 'terms-core.mjs' => 'export function splitTagNames', 'terms-panel.mjs' => 'export async function termsPanel'] as $file => $mark) {
    [$status, , $body] = http('GET', "{$d}/editor/{$file}");
    check($status === 200 && str_contains($body, $mark), "D: the editor's {$file} is in the kit ({$status})");
}
[, , $body] = http('GET', "{$d}/api/settings", null, $asD);
[$status, , $body] = http('POST', "{$d}/api/settings", ['settings' => ['name' => '画面で作った店', 'icon' => $iconD, 'blogTitle' => '店のブログ'], 'expectedHash' => json_decode($body, true)['hash'] ?? null], $asD);
check($status === 200 && (json_decode($body, true)['kind'] ?? null) === 'site-blog', "D: a blog is added to the site ({$status} {$body})");
[$status, , $body] = http('POST', "{$d}/api/terms", ['kind' => 'category', 'name' => 'お知らせ'], $asD);
$catD = json_decode($body, true)['term'] ?? [];
[$status2, , $body] = http('POST', "{$d}/api/terms", ['kind' => 'tag', 'name' => 'Sale'], $asD);
$tagD = json_decode($body, true)['term'] ?? [];
check($status === 200 && $status2 === 200 && ($tagD['address'] ?? null) === 'tag/sale/', "D: a category and a tag are made ({$status} {$status2})");
http('POST', "{$d}/api/pages/20261201-d001/load", ['initialSource' => $page, 'meta' => ['title' => '店の記事', 'date' => '2026-12-01']], $asD);
[$status] = http('POST', "{$d}/api/pages/20261201-d001/terms", ['categories' => [$catD['id'] ?? 0], 'tags' => [$tagD['id'] ?? 0]], $asD);
[$status2] = http('POST', "{$d}/api/pages/20261201-d001/publish", ['revision' => 0], $asD);
[$postStatus, , $postHtml] = http('GET', "{$siteD}/blog/20261201-d001/");
[$catStatus, , $catHtml] = http('GET', "{$siteD}/blog/" . ($catD['address'] ?? 'none/'));
[$tagStatus, , $tagHtml] = http('GET', "{$siteD}/blog/tag/sale/");
[$cssStatus, , $css] = http('GET', "{$siteD}/blog/style.css");
check($status === 200 && $status2 === 200 && $postStatus === 200 && str_contains($postHtml, 'href="../' . ($catD['address'] ?? 'x') . '"') && str_contains($postHtml, 'href="../tag/sale/"'), "D: the published post links to its category and tag ({$status} {$status2} {$postStatus})");
check($catStatus === 200 && $tagStatus === 200 && str_contains($catHtml, 'href="../../20261201-d001/"') && str_contains($tagHtml, '<title>タグ：Sale – 画面で作った店</title>') && $cssStatus === 200 && str_contains($css, '.wge-posts-categories-list'), "D: Apache serves the pages of the category and the tag, with the blog's style.css ({$catStatus} {$tagStatus} {$cssStatus})");
[, , $sitemap] = http('GET', "{$siteD}/sitemap.xml");
check(str_contains($sitemap, '<loc>http://localhost:8087/blog/tag/sale/</loc>'), 'D: and lists them in the sitemap');
$before = [$catHtml, $tagHtml, $postHtml];
[$code, $out] = cli(["/var/www/d/cms/index.php", '--rebuild']);
[, , $catHtml] = http('GET', "{$siteD}/blog/" . ($catD['address'] ?? 'none/'));
[, , $tagHtml] = http('GET', "{$siteD}/blog/tag/sale/");
[, , $postHtml] = http('GET', "{$siteD}/blog/20261201-d001/");
check($code === 0 && [$catHtml, $tagHtml, $postHtml] === $before, "D: index.php --rebuild writes them the same ({$code} {$out})");
[$status] = http('POST', "{$d}/api/terms/" . ($tagD['id'] ?? 0) . '/delete', [], $asD);
[$tagStatus] = http('GET', "{$siteD}/blog/tag/sale/");
check($status === 200 && $tagStatus === 404, "D: a tag deleted, its page is gone ({$status} {$tagStatus})");
// Writers and editors are not let in (Standalone::ROUTES).
[$status] = http('GET', "{$d}/api/settings");
check($status === 401, "D: not before signing in ({$status})");
// The site's source as a zip (docs/design/site-export.md): its limit from this PHP's post_max_size,
// taken out as a file, put back untouched as nothing, and a body larger than PHP takes said so.
[$status, , $body] = http('GET', "{$d}/api/site-source", null, $asD);
$info = json_decode($body, true);
check($status === 200 && is_int($info['limit'] ?? null) && $info['limit'] > 1_000_000 && $info['limit'] <= 16_777_216 && in_array($info['kind'] ?? null, ['site', 'site-blog'], true), "D: the source's limit, from post_max_size here (" . ini_get('post_max_size') . "): {$body}");
[$status, $headers, $zipD] = http('POST', "{$d}/api/site-source/export", ['of' => 'draft', 'media' => false], $asD);
check($status === 200 && ($headers['content-type'] ?? '') === 'application/zip' && str_starts_with($headers['content-disposition'] ?? '', 'attachment; filename="webgenengine-draft-') && str_starts_with($zipD, "PK\x03\x04") && str_contains($zipD, 'pages/index.wge'), "D: the source taken out as a zip ({$status} " . ($headers['content-type'] ?? '') . ')');
[$status, , $body] = http('POST', "{$d}/api/site-source/check", ['zip' => base64_encode($zipD)], $asD);
$checked = json_decode($body, true);
check($status === 200 && array_unique(array_column($checked['items'] ?? [], 'state')) === ['same'], "D: put back untouched, every file the same ({$status})");
// PHP throws such a body away before index.php runs; where display_errors is on (this image has no
// php.ini), its warning is written first, so the status can no longer be set and stays 200 (measured
// 2026-12-10). The answer still ends with the refusal. The screen never sends one: it refuses first.
[$status, , $body] = http('POST', "{$d}/api/site-source/check", ['zip' => str_repeat('A', 9 * 1024 * 1024)], $asD);
$said = json_decode((string) preg_replace('/^.*?(?=\{"wge")/s', '', $body), true);
check(($said['reason'] ?? null) === 'too-large' && ($status === 413 || ($status === 200 && str_contains($body, 'POST Content-Length of') && ini_get('display_errors') !== '0')), "D: a body larger than post_max_size, which PHP throws away: too large ({$status} " . substr($body, 0, 80) . ')');
[$status] = http('POST', "{$d}/api/site-source/export", ['of' => 'draft']);
check($status === 403 || $status === 401, "D: not taken out before signing in ({$status})");
// Near the limit (about 6 MB here): four pages of 1.9 MB that deflate little, taken out, checked and
// put back untouched, within this PHP's own post_max_size and memory_limit.
for ($n = 1; $n <= 4; $n++) {
    http('POST', "{$d}/api/pages/big{$n}/load", ['initialSource' => '<Text>' . substr(base64_encode(random_bytes(1_425_000)), 0, 1_900_000) . "</Text>\n", 'meta' => ['title' => "big{$n}", 'path' => "big{$n}.html"]], $asD);
}
[$status, $headers, $bigZip] = http('POST', "{$d}/api/site-source/export", ['of' => 'draft', 'media' => false], $asD);
$limitD = (int) ($info['limit'] ?? 0);
check($status === 200 && strlen($bigZip) > $limitD * 0.8 && strlen($bigZip) <= $limitD, 'D: a zip near the limit is taken out (' . strlen($bigZip) . " of {$limitD} bytes, {$status})");
[$status, , $body] = http('POST', "{$d}/api/site-source/check", ['zip' => base64_encode($bigZip)], $asD);
$checked = json_decode($body, true);
check($status === 200 && array_unique(array_column($checked['items'] ?? [], 'state')) === ['same'], "D: and checked, every file the same ({$status} " . substr($body, 0, 100) . ')');
[$status, , $body] = http('POST', "{$d}/api/site-source/import", ['zip' => base64_encode($bigZip), 'plan' => $checked['plan'] ?? ''], $asD);
check($status === 200 && (json_decode($body, true)['done'] ?? null) === 0, "D: and put back, writing nothing ({$status})");

// ------------------------------------------------- the security status and WGE's own files (security-status.md)

$itemOf = static function (?array $report, string $id): array {
    foreach ($report['items'] ?? [] as $item) {
        if ($item['id'] === $id) {
            return $item;
        }
    }
    return [];
};
$homeDirD = "/var/www/d/cms/{$homeD}";
// Cron (above) checked the files once, quietly: the kit as it was made, nothing found.
$stateD = json_decode((string) @file_get_contents("{$homeDirD}/data/integrity.json"), true);
check(($stateD['by'] ?? null) === 'cron' && ($stateD['findings'] ?? null) === [] && ($stateD['known'] ?? 0) > 50, 'D: cron checked the files against the kit\'s list, nothing found: ' . json_encode(array_intersect_key($stateD ?? [], ['by' => 1, 'known' => 1, 'findings' => 1])));
[$status, $headers, $body] = http('GET', "{$d}/api/security", null, $asD);
$sec = json_decode($body, true);
$files = $itemOf($sec, 'files');
check($status === 200 && ($files['level'] ?? null) === 'ok' && ($files['findings'] ?? null) === [] && ($headers['cache-control'] ?? '') === 'no-store, private', "D: the security status: the files as the kit made them ({$status}) " . json_encode($files));
check(($itemOf($sec, 'cron')['level'] ?? null) === 'ok' && ($itemOf($sec, 'https')['site'] ?? null) === 'local' && ($itemOf($sec, 'same-origin')['state'] ?? null) === 'apart' && ($itemOf($sec, 'site-scripts')['state'] ?? null) === 'ok', 'D: cron runs, the site\'s address is this machine\'s, the site is apart, its folder runs no script');
// What the screen fetches from the browser: WGE's own files inside the public folder, all refused.
$probesD = $sec['probes'] ?? [];
check(in_array("/{$homeD}/settings.php", $probesD, true) && in_array("/{$homeD}/checksums.json", $probesD, true) && in_array("/{$homeD}/packages/server/Accounts.php", $probesD, true), 'D: the screen is given the addresses to try: ' . json_encode($probesD));
foreach ($probesD as $probe) {
    refused($d . $probe, 'D: what the security screen tries from the browser', str_ends_with($probe, '.json') ? 'sha256' : 'WebGenEngine');
}
// B: the scripts this test put in its public and WebGenEngine folders are found; the same origin
// with sameOriginScripts is a notice.
$asB = ['Cookie' => (string) $cookieB, 'Origin' => $b];
[$status, , $body] = http('GET', "{$b}/cms/api/security", null, $asB);
$secB = json_decode($body, true);
$foundB = array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . ($f['what'] ?? $f['kind']), $itemOf($secB, 'files')['findings'] ?? []);
check($status === 200 && array_diff(['home:index.php:script', 'data:plugins/index.php:script', 'public:evil.php:script', 'public:evil.PHP:script'], $foundB) === [] && ($itemOf($secB, 'files')['level'] ?? null) === 'alert', "B: the scripts left in its folders are found ({$status}): " . json_encode($foundB));
check(($itemOf($secB, 'same-origin')['state'] ?? null) === 'allowed' && ($itemOf($secB, 'same-origin')['level'] ?? null) === 'notice', 'B: one origin with sameOriginScripts: a notice');
// The entry hands the operator's sameOriginPasskeys (set above for B's passkeys) to the status (passkey.md §5).
check(($itemOf($secB, 'same-origin')['passkeys'] ?? null) === true && !isset($itemOf($sec, 'same-origin')['passkeys']), 'B: and with sameOriginPasskeys, it says passkeys are let in there too (D, apart, does not)');
refused("{$wgeB}/checksums.json", 'B: the list of files, inside the public folder', 'sha256');
// D: a file of the kit changed, scripts put in the WebGenEngine folder and the public folder.
$cssD = "{$homeDirD}/packages/editor/editor.css";
$cssBytes = (string) file_get_contents($cssD);
file_put_contents($cssD, $cssBytes . "\n/* changed */\n");
file_put_contents("{$homeDirD}/packages/server/dropped.php", '<?php echo "RAN-" . "SCRIPT";' . "\n");
file_put_contents('/var/www/d/cms/dropped.phtml', '<?php echo "RAN-" . "SCRIPT";' . "\n");
[$status, , $body] = http('GET', "{$d}/api/security", null, $asD);
$files = $itemOf(json_decode($body, true), 'files');
$byPath = array_column($files['findings'] ?? [], null, 'path');
check(($files['level'] ?? null) === 'alert' && ($byPath['packages/editor/editor.css']['kind'] ?? null) === 'changed' && ($byPath['packages/server/dropped.php']['what'] ?? null) === 'script' && ($byPath['dropped.phtml']['scope'] ?? null) === 'public' && count($byPath) === 3, 'D: the changed file and the two scripts are found: ' . json_encode(array_keys($byPath)));
refused("{$d}/dropped.phtml", 'D: the script put in the public folder');
[$status, , $body] = http('GET', "{$d}/api/security/summary", null, $asD);
check($status === 200 && (json_decode($body, true)['alerts'] ?? 0) >= 1, "D: the summary for the mark counts it ({$body})");
// Moving aside asks who one is first; then the file goes where no browser reaches.
$dropId = (string) ($byPath['packages/server/dropped.php']['id'] ?? '');
[$status, , $body] = http('POST', "{$d}/api/security/quarantine", ['id' => $dropId], $asD);
check($status === 403 && (json_decode($body, true)['reason'] ?? null) === 'reauth' && is_file("{$homeDirD}/packages/server/dropped.php"), "D: moving aside asks the admin to confirm who they are first ({$status})");
[$status, , $body] = http('POST', "{$d}/api/account/reauth", ['password' => 'chief-password-1', 'current' => $GLOBALS['recoveryCodes'][0] ?? ''], $asD);
check($status === 200, "D: confirmed with the password and a recovery code ({$status} {$body})");
[$status, , $body] = http('POST', "{$d}/api/security/quarantine", ['id' => $dropId], $asD);
$qidD = (string) (json_decode($body, true)['quarantined']['id'] ?? '');
// The file was looked at above from here: PHP keeps that answer until told to forget it.
clearstatcache();
check($status === 200 && !is_file("{$homeDirD}/packages/server/dropped.php") && is_file("{$homeDirD}/data/quarantine/{$qidD}.bin"), "D: moved aside into the data folder ({$status} {$body})");
foreach (['' => 'Index of', "{$qidD}.bin" => 'RAN-', "{$qidD}.json" => 'dropped', '.htaccess' => 'Require', '.lock' => 'nothing-in-a-lock'] as $name => $not) {
    refused("{$wgeD}/data/quarantine/{$name}", 'D: the quarantine', $not);
}
refused("{$wgeD}/data/integrity.json", 'D: the last check', 'findings');
[$status, , $body] = http('POST', "{$d}/api/security/quarantine/{$qidD}/restore", [], $asD);
check($status === 200 && str_contains((string) @file_get_contents("{$homeDirD}/packages/server/dropped.php"), 'RAN-'), "D: put back where it was, the same bytes ({$status} {$body})");
[$status] = http('POST', "{$d}/api/security/quarantine", ['id' => (string) ($byPath['dropped.phtml']['id'] ?? '')], $asD);
clearstatcache();
check($status === 200 && !is_file('/var/www/d/cms/dropped.phtml'), "D: the one in the public folder is moved aside too ({$status})");
// Left as the kit made it, for what comes after (and the checks without mod_rewrite).
unlink("{$homeDirD}/packages/server/dropped.php");
file_put_contents($cssD, $cssBytes);
[, , $body] = http('GET', "{$d}/api/security", null, $asD);
$files = $itemOf(json_decode($body, true), 'files');
check(($files['findings'] ?? null) === [] && count($files['quarantined'] ?? []) === 1, 'D: put right again: nothing found, the one moved aside listed: ' . json_encode($files));
// The security review of 2026-12-10 (security-status.md §4.6), under Apache: each of these makes a file
// run, and each is found; then put back as it was.
$findingsD = static function () use ($d, $asD, $itemOf): array {
    [, , $body] = http('GET', "{$d}/api/security", null, $asD);
    return $itemOf(json_decode($body, true), 'files')['findings'] ?? [];
};
// Lines outside WebGenEngine's block of the editor's .htaccess: a picture run as PHP.
$htD = '/var/www/d/cms/.htaccess';
$htBytes = (string) file_get_contents($htD);
file_put_contents($htD, "RewriteEngine On\nRewriteRule ^logo\\.jpg$ - [L]\n" . $htBytes . "\n<Files \"logo.jpg\">\nSetHandler application/x-httpd-php\nRequire all granted\n</Files>\n");
file_put_contents('/var/www/d/cms/logo.jpg', '<?php echo "RAN-" . "SCRIPT";');
[$status, , $body] = http('GET', "{$d}/logo.jpg");
$outside = array_values(array_filter($findingsD(), static fn (array $f): bool => $f['kind'] === 'outside'));
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && ($outside[0]['path'] ?? null) === '.htaccess' && array_column($outside[0]['detail'] ?? [], 'what') === ['RewriteEngine', 'RewriteRule', 'SetHandler', '<Files> Require all granted'], "D: lines outside the block run a picture as PHP ({$status}), and they are found: " . json_encode($outside));
// And, the lines outside the block having been kept by cron's first check (security-status.md §4.8),
// the same lines are told of as added, by their bytes, whatever the directives' list says.
$changedD = array_values(array_filter($findingsD(), static fn (array $f): bool => $f['kind'] === 'outside-changed' && $f['scope'] === 'public'));
check(($changedD[0]['lines']['addedCount'] ?? null) === 6 && in_array('SetHandler application/x-httpd-php', array_column($changedD[0]['lines']['added'] ?? [], 'text'), true) && ($changedD[0]['lines']['accepted']['by'] ?? null) === '', 'D: the lines added outside the block since the first check are told of too: ' . json_encode($changedD));
// A second block of the marks after the real one, and a directive cut over two lines with "\": the
// same picture runs, and the lines are found as Apache reads them. Both turn rewriting off, so the
// editor no longer answers at all (every request went to index.php): the check that still runs is
// cron's, from the command line as the web server's user.
file_put_contents('/tmp/wge-check-d.php', "<?php\nrequire \$argv[1] . '/packages/server/Htaccess.php';\nrequire \$argv[1] . '/packages/server/Integrity.php';\n\$i = new WebGenEngine\\Server\\Integrity(\$argv[1], \$argv[2], \$argv[1] . '/data', \$argv[3]);\necho json_encode(\$i->check('cron')['findings'], JSON_INVALID_UTF8_SUBSTITUTE);\n");
foreach ([
    'a second block' => "# BEGIN WebGenEngine\nRewriteEngine Off\n<Files \"logo.jpg\">\nSetHandler application/x-httpd-php\n</Files>\n# END WebGenEngine\n",
    'a line cut with a backslash' => "RewriteEngine Off\n<Files \"logo.jpg\">\nSet\\\nHandler application/x-httpd-php\n</Files>\n",
] as $what => $added) {
    file_put_contents($htD, $htBytes . $added);
    [$status, , $body] = http('GET', "{$d}/logo.jpg");
    [, $out] = cli(['/tmp/wge-check-d.php', $homeDirD, '/var/www/d/cms', '/var/www/d/site']);
    $outside = array_values(array_filter(json_decode($out, true) ?? [], static fn (array $f): bool => $f['kind'] === 'outside'));
    check($status === 200 && str_contains($body, 'RAN-SCRIPT') && array_column($outside[0]['detail'] ?? [], 'what') === ['RewriteEngine', 'SetHandler'], "D: {$what} runs the picture ({$status}), and is found: " . json_encode($outside));
}
file_put_contents($htD, $htBytes);
unlink('/var/www/d/cms/logo.jpg');
// The site's own RewriteRule giving PHP's handler to a picture: it runs, and the site's item says so.
$siteHt = '/var/www/d/site/.htaccess';
$siteHtBytes = (string) file_get_contents($siteHt);
file_put_contents($siteHt, $siteHtBytes . "RewriteEngine On\nRewriteRule \\.jpg$ - [H=application/x-httpd-php]\n");
file_put_contents('/var/www/d/site/x.jpg', '<?php echo "RAN-" . "SCRIPT";');
[$status, , $body] = http('GET', "{$siteD}/x.jpg");
[, , $sec] = http('GET', "{$d}/api/security", null, $asD);
$siteItem = $itemOf(json_decode($sec, true), 'site-scripts');
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && ($siteItem['state'] ?? null) === 'outside' && array_column($siteItem['detail'] ?? [], 'what') === ['RewriteRule [H=]'], "D: the site's RewriteRule with [H=] runs a picture ({$status}), and the site's item says so: " . json_encode($siteItem));
$siteChangedD = array_values(array_filter($itemOf(json_decode($sec, true), 'files')['findings'] ?? [], static fn (array $f): bool => $f['kind'] === 'outside-changed' && $f['scope'] === 'site'));
check(in_array('RewriteRule \\.jpg$ - [H=application/x-httpd-php]', array_column($siteChangedD[0]['lines']['added'] ?? [], 'text'), true), "D: and the check of the files tells of the lines added outside the site's block (security-status.md §4.8): " . json_encode($siteChangedD));
file_put_contents($siteHt, $siteHtBytes);
unlink('/var/www/d/site/x.jpg');
// The second review of 2026-12-10: four ways Apache read a .htaccess otherwise than the check did.
// Each runs a file under Apache, and each is found now.
// N1: comments ending in "\ " (a space after the "\"): Apache does not join the next line to them.
file_put_contents('/var/www/d/cms/logo.jpg', '<?php echo "RAN-" . "SCRIPT";');
file_put_contents($htD, "# server settings \\ \nRewriteEngine On\n# server settings \\ \nRewriteRule ^logo\\.jpg$ - [L]\n" . $htBytes . "\n# PHP version \\ \nAddHandler application/x-httpd-php .jpg\n");
[$status, , $body] = http('GET', "{$d}/logo.jpg");
$outside = array_values(array_filter($findingsD(), static fn (array $f): bool => $f['kind'] === 'outside'));
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && array_column($outside[0]['detail'] ?? [], 'what') === ['RewriteEngine', 'RewriteRule', 'AddHandler'], "D: N1 lines after comments ending in \"\\ \" run a picture ({$status}), and are found: " . json_encode($outside));
unlink('/var/www/d/cms/logo.jpg');
// N1: the block inside <IfModule !mod_rewrite.c> opened after such a comment: the block never
// applies (and the editor no longer answers: cron's check, from the command line).
file_put_contents($htD, "# server settings \\ \n<IfModule !mod_rewrite.c>\n" . $htBytes . "\n</IfModule>\n");
file_put_contents('/var/www/d/cms/x.php', '<?php echo "RAN-" . "SCRIPT";');
[$status, , $body] = http('GET', "{$d}/x.php");
[, $out] = cli(['/tmp/wge-check-d.php', $homeDirD, '/var/www/d/cms', '/var/www/d/site']);
$got = json_decode($out, true) ?? [];
$outside = array_values(array_filter($got, static fn (array $f): bool => $f['kind'] === 'outside'));
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && array_column($outside[0]['detail'] ?? [], 'what') === ['<IfModule>'] && in_array('x.php', array_column($got, 'path'), true), "D: N1 the block switched off after a comment ending in \"\\ \" lets a script run ({$status}), and it is found: " . json_encode($outside));
unlink('/var/www/d/cms/x.php');
file_put_contents($htD, $htBytes);
// N2-N4, the site's folder: a directive before the mark on its line; a RewriteRule's flags in
// quotes; a section that grants with another Require than "all granted"; a directive's name in
// quotes, or after a form feed. N2: the mark is not alone on its line, so the item says the block
// was changed, a script in the folder or not (the block's own lines still refuse that script).
foreach ([
    'N2 a directive before the mark' => ['AddHandler application/x-httpd-php .jpg ' . $siteHtBytes, 'x.jpg', null],
    'N2 a directive before the mark, a script there too' => ['AddHandler application/x-httpd-php .jpg ' . $siteHtBytes, 'x.jpg', null, 'x.php'],
    'a name in quotes' => [$siteHtBytes . "\"AddHandler\" application/x-httpd-php .jpg\n", 'x.jpg', ['AddHandler']],
    'a form feed before a name' => [$siteHtBytes . "\fAddHandler application/x-httpd-php .jpg\n", 'x.jpg', ['AddHandler']],
    'a section in quotes' => [$siteHtBytes . "\"<Files\" \"x.php\">\nRequire all granted\n</Files>\n", 'x.php', ['<Files> Require all granted']],
    'N3 flags in quotes' => [$siteHtBytes . "RewriteEngine On\nRewriteRule \\.jpg$ - \"[H=application/x-httpd-php]\"\n", 'x.jpg', ['RewriteRule [H=]']],
    'N3 flags in single quotes' => [$siteHtBytes . "RewriteEngine On\nRewriteRule \\.jpg$ - '[H=application/x-httpd-php]'\n", 'x.jpg', ['RewriteRule [H=]']],
    'N4 Require expr true' => [$siteHtBytes . "<FilesMatch \"^x\\.php$\">\nRequire expr true\n</FilesMatch>\n", 'x.php', ['<FilesMatch> Require expr true']],
    'N4 Require method' => [$siteHtBytes . "<Files \"x.php\">\nRequire method GET POST\n</Files>\n", 'x.php', ['<Files> Require method GET']],
] as $what => $case) {
    [$text, $file, $whats, $also] = $case + [3 => null];
    file_put_contents($siteHt, $text);
    foreach (array_filter([$file, $also]) as $placed) {
        file_put_contents("/var/www/d/site/{$placed}", '<?php echo "RAN-" . "SCRIPT";');
    }
    [$status, , $body] = http('GET', "{$siteD}/{$file}");
    [, , $sec] = http('GET', "{$d}/api/security", null, $asD);
    $siteItem = $itemOf(json_decode($sec, true), 'site-scripts');
    $told = $whats === null ? ($siteItem['level'] ?? null) === 'alert' && ($siteItem['state'] ?? null) === 'changed' : ($siteItem['state'] ?? null) === 'outside' && array_column($siteItem['detail'] ?? [], 'what') === $whats;
    check($status === 200 && str_contains($body, 'RAN-SCRIPT') && $told, "D: {$what} in the site's .htaccess runs {$file} ({$status}), and the site's item says so: " . json_encode($siteItem));
    foreach (array_filter([$file, $also]) as $placed) {
        unlink("/var/www/d/site/{$placed}");
    }
}
file_put_contents($siteHt, $siteHtBytes);
// A .htaccess of one's own in the quarantine, and a script there.
$qD = "{$homeDirD}/data/quarantine";
$qhBytes = (string) file_get_contents("{$qD}/.htaccess");
file_put_contents("{$qD}/.htaccess", "RewriteEngine Off\nRequire all granted\n<Files \"*\">\nRequire all granted\n</Files>\n");
file_put_contents("{$qD}/0123456789abcdef.php", '<?php echo "RAN-" . "SCRIPT";');
[$status, , $body] = http('GET', "{$wgeD}/data/quarantine/0123456789abcdef.php");
$got = array_map(static fn (array $f): string => $f['path'] . ':' . $f['kind'], $findingsD());
sort($got);
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && $got === ['quarantine/.htaccess:changed', 'quarantine/0123456789abcdef.php:unknown'], "D: a script runs in the quarantine under a .htaccess of one's own ({$status}), and both are found: " . json_encode($got));
file_put_contents("{$qD}/.htaccess", $qhBytes);
unlink("{$qD}/0123456789abcdef.php");
// A folder that can be entered but not listed (0111): Apache serves what is in it.
mkdir('/var/www/d/cms/x');
file_put_contents('/var/www/d/cms/x/.htaccess', "RewriteEngine Off\n<Files \"evil.php\">\nRequire all granted\n</Files>\n");
file_put_contents('/var/www/d/cms/x/evil.php', '<?php echo "RAN-" . "SCRIPT";');
chmod('/var/www/d/cms/x', 0111);
[$status, , $body] = http('GET', "{$d}/x/evil.php");
$got = array_map(static fn (array $f): string => $f['scope'] . ':' . $f['path'] . ':' . $f['kind'], $findingsD());
chmod('/var/www/d/cms/x', 0755);
check($status === 200 && str_contains($body, 'RAN-SCRIPT') && $got === ['public:x:unreadable'], "D: a script runs in a folder that cannot be listed ({$status}), and the folder is found: " . json_encode($got));
foreach (['x/.htaccess', 'x/evil.php'] as $rel) {
    unlink("/var/www/d/cms/{$rel}");
}
rmdir('/var/www/d/cms/x');
check($findingsD() === [], 'D: as the kit made it again');
// Cache-Control on PHP's answers through Apache: the editor's files, the API, a redirect, refusals,
// and an error PHP answers itself (a file of the program gone: 500), and index.php's 503.
$noStore = [];
foreach ([['GET', "{$d}/"], ['GET', "{$d}/editor/"], ['GET', "{$d}/editor/nope.html"], ['GET', "{$d}/api/ping"], ['GET', "{$d}/api/nothing"], ['GET', "{$d}/api/pages"], ['POST', "{$d}/api/pages/top/publish"], ['GET', "{$d}/api/security", $asD]] as $ask) {
    [$status, $headers] = http($ask[0], $ask[1], $ask[0] === 'POST' ? [] : null, $ask[2] ?? []);
    if (($headers['cache-control'] ?? '') !== 'no-store, private') {
        $noStore[] = "{$ask[0]} {$ask[1]} ({$status})";
    }
}
check($noStore === [], 'D: every answer of PHP through Apache is never kept by a cache: missing ' . json_encode($noStore));
rename("{$homeDirD}/packages/server/Mail.php", "{$homeDirD}/packages/server/Mail.php.away");
[$status, $headers, $body] = http('GET', "{$d}/api/ping");
rename("{$homeDirD}/packages/server/Mail.php.away", "{$homeDirD}/packages/server/Mail.php");
check($status === 500 && ($headers['cache-control'] ?? '') === 'no-store, private' && !str_contains($body, '/var/www'), "D: an error nothing catches: PHP's 500, never kept by a cache, naming no path ({$status} " . ($headers['cache-control'] ?? 'none') . ')');
rename("{$homeDirD}/packages/server/standalone-entry.php", "{$homeDirD}/packages/server/standalone-entry.php.away");
[$status, $headers, $body] = http('GET', "{$d}/api/ping");
rename("{$homeDirD}/packages/server/standalone-entry.php.away", "{$homeDirD}/packages/server/standalone-entry.php");
check($status === 503 && trim($body) === 'not configured' && ($headers['cache-control'] ?? '') === 'no-store, private', "D: index.php without the program: 503, never kept by a cache ({$status})");
[$status] = http('GET', "{$d}/api/ping");
check($status === 401, "D: and back ({$status})");

// ------------------------------------------------- contact forms (forms.md §10), in A and B

/**
 * As a browser's plain HTML form sends it (no script): urlencoded, with no cookie unless given, and
 * without following the answer. [status, headers, body] as http().
 */
function sendForm(string $url, array $fields, array $headers = []): array
{
    $lines = ['Content-Type: application/x-www-form-urlencoded'];
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => http_build_query($fields), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]);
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
$contact = "<Section>\n  <Heading level=\"1\">お問い合わせ</Heading>\n  <Form name=\"inquiry\">\n    <Field type=\"text\" name=\"name\" label=\"お名前\" required=\"true\" autocomplete=\"name\" />\n    <Field type=\"email\" name=\"email\" label=\"メールアドレス\" required=\"true\" autocomplete=\"email\" />\n    <Field type=\"textarea\" name=\"message\" label=\"内容\" required=\"true\" />\n    <Submit>送信する</Submit>\n  </Form>\n</Section>\n";
$message = ['wge_trap' => '', 'name' => '合成 花子', 'email' => 'hanako@example.com', 'message' => "見学したいです。\r\n2 行目"];
foreach (['A' => [$a, $siteA, (string) $cookieA, "/var/www/a/{$homeA}/data"], 'B' => ["{$b}/cms", $b, (string) $cookieB, "/var/www/b/cms/{$homeB}/data"]] as $layout => [$editorAt, $siteAt, $cookie, $dataDir]) {
    $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $editorAt);
    $as = ['Cookie' => $cookie, 'Origin' => $origin];
    http('POST', "{$editorAt}/api/pages/contact/load", ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']], $as);
    [$status, , $body] = http('POST', "{$editorAt}/api/pages/contact/publish", ['revision' => 0], $as);
    [$pageStatus, , $page] = http('GET', "{$siteAt}/contact.html");
    check($status === 200 && $pageStatus === 200 && str_contains($page, "<form class=\"wge-form\" method=\"post\" action=\"{$editorAt}/api/forms/contact/inquiry\">") && !str_contains($page, 'wge-form-closed') && !str_contains($page, '<script'), "{$layout}: the published page's form sends to the editor's address, with no script ({$status} {$pageStatus} {$body})");
    [, , $css] = http('GET', "{$siteAt}/style.css");
    [$sentStatus, , $sentPage] = http('GET', "{$siteAt}/_wge/forms/sent.html");
    check(str_contains($css, '.wge-form {') && $sentStatus === 200 && str_contains($sentPage, '送信しました'), "{$layout}: the site's style.css has the forms' rules, and the page that says it was sent is served ({$sentStatus})");
    // A visitor's browser: no cookie of the site's, the site's page as where it comes from.
    [$status, $headers] = sendForm("{$editorAt}/api/forms/contact/inquiry", $message, ['Origin' => $siteAt]);
    $location = $headers['location'] ?? '';
    check($status === 303 && $location === "{$siteAt}/_wge/forms/sent.html" && $headers['set-cookie'] === [] && ($headers['cache-control'] ?? '') === 'no-store, private', "{$layout}: a message from the site's page, without a cookie or a script: 303 to the site's page ({$status} {$location})");
    [$status, , $landed] = http('GET', $location);
    check($status === 200 && str_contains($landed, '<title>送信しました – 合成の祭</title>'), "{$layout}: which the site serves, titled with the site's name ({$status})");
    // In B a signed-in person's browser sends the editor's cookie with it: it is not read, nor set.
    [$status, $headers] = sendForm("{$editorAt}/api/forms/contact/inquiry", ['name' => '合成 次郎'] + $message, ['Origin' => $siteAt, 'Cookie' => $cookie]);
    check($status === 303 && ($headers['location'] ?? '') === "{$siteAt}/_wge/forms/sent.html" && $headers['set-cookie'] === [], "{$layout}: with the editor's cookie too, the same, and no cookie in the answer ({$status})");
    [$status, $headers] = sendForm("{$editorAt}/api/forms/contact/inquiry", $message, ['Origin' => 'http://evil.example']);
    check($status === 303 && ($headers['location'] ?? '') === "{$siteAt}/_wge/forms/error-refused.html", "{$layout}: from another site's page: refused (" . ($headers['location'] ?? '') . ')');
    [$status, $headers] = sendForm("{$editorAt}/api/forms/contact/inquiry", ['email' => 'not-an-address'] + $message, ['Origin' => $siteAt]);
    [$errorStatus, , $errorPage] = http('GET', $headers['location'] ?? '');
    check($status === 303 && ($headers['location'] ?? '') === "{$siteAt}/_wge/forms/error-invalid.html" && $errorStatus === 200 && str_contains($errorPage, '「戻る」'), "{$layout}: a wrong e-mail address: the site's page that says so, and how to go back ({$errorStatus})");
    [$status, , $body] = http('GET', "{$editorAt}/api/inquiries", null, ['Cookie' => $cookie]);
    $list = json_decode($body, true)['inquiries'] ?? [];
    check($status === 200 && array_column($list, 'who') === ['合成 次郎', '合成 花子'], "{$layout}: the two messages are in the editor's list, newest first ({$status})");
    [$status, , $body] = http('GET', "{$editorAt}/api/inquiries/" . ($list[1]['id'] ?? 0), null, ['Cookie' => $cookie]);
    check($status === 200 && (json_decode($body, true)['inquiry']['fields'][2]['value'] ?? null) === "見学したいです。\n2 行目", "{$layout}: one of them as it was written, lines in LF");
    check(!str_contains((string) @file_get_contents("{$dataDir}/audit.jsonl"), '/api/forms/'), "{$layout}: nothing of the messages in the record of changes");
    refused("{$siteAt}/_wge/forms/", "{$layout}: no folder is listed");
    // The e-mail notices through mod_php's mail() (mail.md §6): test-apache.sh points sendmail_path
    // at catch-mail.php, which keeps each message in /tmp/wge-mail; nothing is sent.
    [$status] = http('POST', "{$editorAt}/api/inquiries/notify", ['on' => true, 'to' => ['admin@example.jp'], 'content' => false], $as);
    $before = glob('/tmp/wge-mail/*.eml') ?: [];
    [, $headers] = sendForm("{$editorAt}/api/forms/contact/inquiry", ['name' => '合成 三郎'] + $message, ['Origin' => $siteAt]);
    $new = array_values(array_diff(glob('/tmp/wge-mail/*.eml') ?: [], $before));
    $raw = $new === [] ? '' : (string) file_get_contents($new[0]);
    $mailBody = (string) base64_decode((string) preg_replace('/\s+/', '', preg_split('/\r?\n\r?\n/', $raw, 2)[1] ?? ''), true);
    check($status === 200 && ($headers['location'] ?? '') === "{$siteAt}/_wge/forms/sent.html" && count($new) === 1 && preg_match('/^To: admin@example\.jp\r?$/m', $raw) === 1 && str_contains($mailBody, "{$editorAt}/editor/inquiries.html#i=") && !str_contains($raw . $mailBody, '三郎'), "{$layout}: notices on, a message is told of through mail() under Apache, linking to the editor, without what was typed ({$status} " . count($new) . ')');
}

// ------------------------------------------------- A: a WordPress export taken in (wp-import.md), through index.php

// A synthetic export: a page and a post (A is a site without a blog: the post is said not to be taken in).
$wxr = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>合成</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://old.example.com</wp:base_blog_url>'
    . '<item><title>合成の会社案内</title><link>https://old.example.com/company/</link><guid>https://old.example.com/?page_id=2</guid><content:encoded><![CDATA[<!-- wp:paragraph --><p>会社の<strong>案内</strong>。</p><!-- /wp:paragraph --><!-- wp:image --><figure class="wp-block-image"><img src="https://old.example.com/wp-content/uploads/a.jpg" alt="外観"/></figure><!-- /wp:image -->]]></content:encoded><wp:post_id>2</wp:post_id><wp:post_date>2024-01-01 00:00:00</wp:post_date><wp:post_name>company</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>page</wp:post_type></item>'
    . '<item><title>合成の記事</title><link>https://old.example.com/2024/01/01/a/</link><guid>https://old.example.com/?p=3</guid><content:encoded><![CDATA[本文]]></content:encoded><wp:post_id>3</wp:post_id><wp:post_date>2024-01-01 00:00:00</wp:post_date><wp:status>publish</wp:status><wp:post_type>post</wp:post_type></item>'
    . '</channel></rss>';
$asA = ['Cookie' => (string) $cookieA, 'Origin' => $a];
[$status, , $body] = http('GET', "{$a}/api/import", null, $asA);
check($status === 200 && (json_decode($body, true)['available'] ?? null) === true, "A: the import's way in answers through index.php, XMLReader and DOM there ({$status} {$body})");
[$status, , $body] = http('POST', "{$a}/api/import", ['name' => 'export.xml', 'data' => base64_encode($wxr), 'dryRun' => true], $asA);
$counts = json_decode($body, true)['report']['counts'] ?? [];
check($status === 200 && ($counts['create'] ?? null) === 1 && ($counts['skip'] ?? null) === 1 && ($counts['images'] ?? null) === 1, "A: the check: one page to make, the post not, one picture ({$status})");
[$status, , $body] = http('POST', "{$a}/api/import", ['name' => 'export.xml', 'data' => base64_encode($wxr), 'dryRun' => false], $asA);
check($status === 200 && (json_decode($body, true)['run'] ?? null) === 1, "A: taken in ({$status} " . substr($body, 0, 200) . ')');
[, , $body] = http('GET', "{$a}/api/pages", null, $asA);
$made = array_values(array_filter(json_decode($body, true)['pages'] ?? [], static fn (array $p): bool => ($p['path'] ?? '') === 'company/index.html'));
check(count($made) === 1 && $made[0]['published'] === false && $made[0]['title'] === '合成の会社案内', 'A: the page is a draft at its WordPress address');
[$status] = http('GET', "{$siteA}/company/");
check($status === 404, "A: and nothing of it is on the site ({$status})");
file_put_contents('/tmp/wge-export.xml', $wxr);
chmod('/tmp/wge-export.xml', 0644);
[$code, $out] = cli(['/var/www/a/cms/index.php', '--import-wxr', '/tmp/wge-export.xml', '--dry-run']);
check($code === 0 && str_contains($out, 'would make 0 drafts') && str_contains($out, '1 taken in before'), "A: index.php --import-wxr from the command line: the same file again makes nothing: {$out}");
// ------------------------------------------------- the people's e-mail notices, then SMTP (mail.md §12–§16), in D

// D's settings.php is the kit's as it comes: its site is localhost, so a sender of a domain is written,
// as an operator would; later, its smtp. The admin signs in with recovery codes (one each): those
// after the first, which the security status's section above used.
$settingsD = "/var/www/d/cms/{$homeD}/settings.php";
setSetting($settingsD, "'mailFrom' => '',", "'mailFrom' => 'noreply@example.com',");
$codesD = array_slice($GLOBALS['recoveryCodes'] ?? [], 1);
$windows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';
$caughtText = static fn (string $raw): string => (string) base64_decode((string) preg_replace('/\s+/', '', preg_split('/\r?\n\r?\n/', $raw, 2)[1] ?? ''), true);
[$status, $headers] = http('POST', "{$d}/api/login", ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $codesD[0] ?? ''], ['Origin' => $d, 'User-Agent' => $windows]);
$asMail = ['Cookie' => (string) cookieFrom($headers), 'Origin' => $d];
check($status === 200 && count($headers['set-cookie']) === 1, "D: signed in, one cookie while no address is given ({$status})");
http('POST', "{$d}/api/account/reauth", ['password' => 'chief-password-1', 'current' => $codesD[1] ?? ''], $asMail);
$before = glob('/tmp/wge-mail/*.eml') ?: [];
[$status] = http('POST', "{$d}/api/notices/address", ['address' => 'chief@example.jp'], $asMail);
$new = array_values(array_diff(glob('/tmp/wge-mail/*.eml') ?: [], $before));
$raw = $new === [] ? '' : (string) file_get_contents($new[0]);
$codeD = preg_match('/確認コード：(\d{6})/u', $caughtText($raw), $m) === 1 ? $m[1] : '';
check($status === 200 && count($new) === 1 && preg_match('/^To: chief@example\.jp\r?$/m', $raw) === 1 && $codeD !== '', "D: an address given; its code through mod_php's mail() ({$status})");
[$status, $headers] = http('POST', "{$d}/api/notices/confirm", ['code' => $codeD], $asMail);
check($status === 200 && preg_grep('/^wge-device=[A-Za-z0-9_-]{43}; Path=\/; HttpOnly; SameSite=Strict; Max-Age=34560000$/', $headers['set-cookie']) !== [], "D: confirmed, this browser's mark set ({$status})");
$before = glob('/tmp/wge-mail/*.eml') ?: [];
[$status, $headers] = http('POST', "{$d}/api/login", ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $codesD[2] ?? ''], ['Origin' => $d, 'User-Agent' => $windows]);
$new = array_values(array_diff(glob('/tmp/wge-mail/*.eml') ?: [], $before));
$text = $new === [] ? '' : $caughtText((string) file_get_contents($new[0]));
check($status === 200 && count($headers['set-cookie']) === 2 && cookieFrom($headers) !== null && preg_grep('/^wge-device=/', $headers['set-cookie']) !== [], 'D: a sign-in from a new browser: the session and the mark, each its own Set-Cookie line through Apache');
check(count($new) === 1 && str_contains($text, '新しい端末からログインがありました') && str_contains($text, '端末：Windows の Chrome') && str_contains($text, "{$d}/editor/account.html"), 'D: and its notice through mail()');
// Passkeys, as the entry wires them to the notices (passkey.md §6): a passkey added is told of to
// chief, whose address is confirmed, in fixed words without its name; signing in with it from a
// browser not seen before is told of too, and the browser gets its mark.
$asD = ['Cookie' => (string) cookieFrom($headers), 'Origin' => $d];
$before = glob('/tmp/wge-mail/*.eml') ?: [];
[$begun, , $body] = http('POST', "{$d}/api/account/passkeys/begin", ['password' => 'chief-password-1', 'current' => $codesD[4] ?? ''], $asD);
$optionsD = json_decode($body, true)['publicKey'] ?? [];
$authD = new \WebGenEngine\Server\TestAuthenticator(-7);
[$made] = http('POST', "{$d}/api/account/passkeys", ['name' => 'D の鍵'] + $authD->register('localhost', $d, (string) ($optionsD['challenge'] ?? '')), $asD);
$new = caughtSince($before);
$text = $new === [] ? '' : $caughtText((string) file_get_contents($new[0]));
check($begun === 200 && $made === 200 && count($new) === 1 && str_contains($text, 'このアカウントにパスキーが追加されました') && !str_contains($text, 'D の鍵'), "D: a passkey added is told of through mail(), in fixed words without its name ({$begun} {$made} " . count($new) . ')');
[, $headers, $body] = http('POST', "{$d}/api/login/passkey/begin", [], ['Origin' => $d]);
$boundD = (string) (preg_replace('/;.*$/s', '', (string) (array_values(preg_grep('/^wge-passkey=/', $headers['set-cookie']))[0] ?? '')));
$before = glob('/tmp/wge-mail/*.eml') ?: [];
[$status, $headers] = http('POST', "{$d}/api/login/passkey", $authD->signIn('localhost', $d, (string) (json_decode($body, true)['publicKey']['challenge'] ?? ''), (string) ($optionsD['user']['id'] ?? '')), ['Cookie' => $boundD, 'Origin' => $d, 'User-Agent' => $iphone]);
$new = caughtSince($before);
$text = $new === [] ? '' : $caughtText((string) file_get_contents($new[0]));
check($status === 200 && count($headers['set-cookie']) === 2 && cookieFrom($headers) !== null && preg_grep('/^wge-device=/', $headers['set-cookie']) !== [] && count($new) === 1 && str_contains($text, '新しい端末からログインがありました') && str_contains($text, '端末：iPhone の Safari'), "D: signing in with the passkey from a browser not seen before: told of through mail(), the session and the mark each its own Set-Cookie line ({$status} " . count($new) . ')');
// The operator writes smtp in settings.php: the next notice goes through it, encrypted and signed into.
$fakeLog = '/tmp/wge-smtp/heard.jsonl';
$fake = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fake-smtp.php', $fakeLog, (string) json_encode(['cert' => '/tmp/wge-smtp/localhost.pem', 'auth' => ['noreply@example.jp', 'smtp-secret-1'], 'connections' => 1, 'wait' => 60])], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $fakePipes);
$fakePort = (int) trim((string) fgets($fakePipes[1]));
setSetting($settingsD, "'smtp' => null,", "'smtp' => ['host' => 'localhost', 'port' => {$fakePort}, 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1'],");
$before = glob('/tmp/wge-mail/*.eml') ?: [];
[$status] = http('POST', "{$d}/api/login", ['name' => 'chief', 'password' => 'chief-password-1', 'code' => $codesD[3] ?? ''], ['Origin' => $d, 'User-Agent' => $iphone]);
for ($i = 0; $i < 200 && proc_get_status($fake)['running']; $i++) {
    usleep(100_000);
}
if (proc_get_status($fake)['running']) {
    proc_terminate($fake);
}
proc_close($fake);
$heard = json_decode((string) (file($fakeLog)[0] ?? 'null'), true) ?? [];
[$head, $smtpBody] = array_pad(explode("\r\n\r\n", (string) ($heard['data'] ?? ''), 2), 2, '');
$smtpText = (string) base64_decode((string) preg_replace('/\s+/', '', $smtpBody), true);
check($status === 200 && ($heard['tls'] ?? false) && ($heard['auth']['tls'] ?? false) && in_array('tls MAIL FROM:<noreply@example.com>', $heard['lines'] ?? [], true) && in_array('tls RCPT TO:<chief@example.jp>', $heard['lines'] ?? [], true) && ($heard['ended'] ?? '') === 'quit', "D: with smtp in settings.php, the sign-in notice goes through the SMTP server under mod_php, encrypted and signed into ({$status})");
check(str_contains($smtpText, '端末：iPhone の Safari') && (glob('/tmp/wge-mail/*.eml') ?: []) === $before, 'D: the notice as written, and nothing through mail() any more');
[$status, , $body] = http('GET', "{$d}/api/notices/mail", null, $asMail);
$overview = json_decode($body, true) ?? [];
check($status === 200 && ($overview['mail']['via'] ?? '') === 'smtp' && ($overview['mail']['smtp']['port'] ?? 0) === $fakePort && !str_contains($body, 'smtp-secret-1'), "D: admins see that it sends through SMTP, never the password ({$status})");
refused("{$wgeD}/settings.php", 'D: the settings with the SMTP password', 'smtp-secret-1');
setSetting($settingsD, "'smtp' => ['host' => 'localhost', 'port' => {$fakePort}, 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1'],", "'smtp' => null,");

// ------------------------------------------------- answered before the notices are sent (mail.md §22), in D

/**
 * One request as a browser makes it (HTTP/1.1, keep-alive, asking for gzip), read only as far as the
 * answer says it goes (its Content-Length, or its last chunk), as a browser does: not until the
 * connection closes, as PHP's own http:// does (that waits for PHP to end). [status, headers by
 * lower-case name, body, seconds to the answer's end].
 *
 * @param list<string> $headers
 * @return array{0: int, 1: array<string, string>, 2: string, 3: float}
 */
function asBrowser(string $method, string $url, array $headers = [], string $body = ''): array
{
    $u = parse_url($url);
    $t0 = microtime(true);
    $fp = @stream_socket_client('tcp://' . $u['host'] . ':' . ($u['port'] ?? 80), $errno, $errstr, 10);
    if ($fp === false) {
        return [0, [], '', microtime(true) - $t0];
    }
    stream_set_timeout($fp, 60);
    $lines = ["{$method} " . ($u['path'] ?? '/') . ' HTTP/1.1', 'Host: ' . $u['host'] . ':' . ($u['port'] ?? 80), 'Accept-Encoding: gzip, deflate, br', 'Connection: keep-alive', ...$headers];
    if ($body !== '') {
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    fwrite($fp, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && !feof($fp)) {
        $head .= (string) fgets($fp);
    }
    $status = preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) === 1 ? (int) $m[1] : 0;
    $got = [];
    foreach (array_slice(explode("\r\n", trim($head)), 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $got[strtolower($name)] = $value;
        }
    }
    $out = '';
    if (isset($got['content-length'])) {
        $want = (int) $got['content-length'];
        while (strlen($out) < $want && !feof($fp)) {
            $out .= (string) fread($fp, $want - strlen($out));
        }
    } elseif (str_contains(strtolower($got['transfer-encoding'] ?? ''), 'chunked')) {
        while (!feof($fp)) {
            $size = hexdec(trim((string) fgets($fp)));
            if ($size === 0) {
                fgets($fp);
                break;
            }
            $out .= (string) fread($fp, (int) $size);
            fgets($fp);
        }
    } else {
        $out = (string) stream_get_contents($fp);
    }
    $took = microtime(true) - $t0;
    fclose($fp);
    return [$status, $got, $out, $took];
}

/**
 * The messages mail() kept since $before (catch-mail.php's files), once there are any: the notices are
 * sent after the answer (mail.md §22), so they are waited for, up to 10 seconds. http() reads until the
 * connection closes, which is after them already; this does not count on it.
 *
 * @param list<string> $before
 * @return list<string>
 */
function caughtSince(array $before): array
{
    $new = [];
    waitFor(static function () use ($before, &$new): bool {
        $new = array_values(array_diff(glob('/tmp/wge-mail/*.eml') ?: [], $before));
        return $new !== [];
    }, 10);
    return $new;
}

/** Asks $ask() again until it says yes, for $seconds at most. */
function waitFor(callable $ask, float $seconds): bool
{
    $until = microtime(true) + $seconds;
    do {
        if ($ask()) {
            return true;
        }
        usleep(250_000);
    } while (microtime(true) < $until);
    return false;
}

// What it needs: a writer (who sets up the second step, as D requires), a contact page with the
// notices on, and the admin's address confirmed (above). The admin's recovery codes are kept aside.
$codesKept = $GLOBALS['recoveryCodes'] ?? [];
http('POST', "{$d}/api/account/reauth", ['password' => 'chief-password-1', 'current' => $codesD[5] ?? ''], $asMail);
[$status] = http('POST', "{$d}/api/users", ['name' => 'wd', 'role' => 'writer', 'password' => 'writer-password-d1'], $asMail);
[, $headers] = http('POST', "{$d}/api/login", ['name' => 'wd', 'password' => 'writer-password-d1'], ['Origin' => $d]);
$asWriter = ['Cookie' => enroll($d, $d, (string) cookieFrom($headers), 'writer-password-d1', 'D: the writer'), 'Origin' => $d];
$GLOBALS['recoveryCodes'] = $codesKept;
http('POST', "{$d}/api/pages/asked/load", ['initialSource' => "<Section>\n  <Heading level=\"1\">依頼のページ</Heading>\n</Section>\n", 'meta' => ['title' => '依頼のページ', 'path' => 'asked.html']], $asWriter);
http('POST', "{$d}/api/pages/contact/load", ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']], $asMail);
[$publishStatus] = http('POST', "{$d}/api/pages/contact/publish", ['revision' => 0], $asMail);
[$notifyStatus] = http('POST', "{$d}/api/inquiries/notify", ['on' => true, 'to' => ['admin@example.jp'], 'content' => false], $asMail);
check($status === 200 && $publishStatus === 200 && $notifyStatus === 200, "D: a writer, a contact page and its notices on ({$status} {$publishStatus} {$notifyStatus})");
// An SMTP server that takes the connection and says nothing; settings.php gives it 6 seconds.
$silentLog = '/tmp/wge-smtp/silent.jsonl';
$silent = proc_open([PHP_BINARY, __DIR__ . '/fixtures/fake-smtp.php', $silentLog, (string) json_encode(['silent' => 'greeting', 'connections' => 3, 'wait' => 90])], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $silentPipes);
$silentPort = (int) trim((string) fgets($silentPipes[1]));
$silentSmtp = "'smtp' => ['host' => 'localhost', 'port' => {$silentPort}, 'security' => 'starttls', 'user' => 'noreply@example.jp', 'password' => 'smtp-secret-1', 'timeout' => 6],";
setSetting($settingsD, "'smtp' => null,", $silentSmtp);
$lastFailed = static function (string $kind) use ($d, $asMail): bool {
    [, , $body] = http('GET', "{$d}/api/notices/mail", null, $asMail);
    $last = json_decode($body, true)['lastFailed'] ?? [];
    return ($last['kind'] ?? '') === $kind && ($last['reason'] ?? '') === 'smtp-timeout';
};
$times = [];
// A sign-in from a new browser.
[$status, $got, , $times['login']] = asBrowser('POST', "{$d}/api/login", ["Origin: {$d}", 'User-Agent: Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Content-Type: application/json', 'X-WGE-Request: 1'], (string) json_encode(['name' => 'chief', 'password' => 'chief-password-1', 'code' => $codesD[6] ?? '']));
check($status === 200 && $times['login'] < 2.0, sprintf("D: an SMTP server saying nothing (its timeout 6 s): a sign-in from a new browser is answered without waiting for it, under mod_php (%.2f s, {$status})", $times['login']));
check(($got['connection'] ?? '') === 'close' && isset($got['content-length']) && !isset($got['content-encoding']), 'D: that answer says its length and that the connection closes, uncompressed though gzip was asked: ' . json_encode(array_intersect_key($got, array_flip(['connection', 'content-length', 'content-encoding', 'transfer-encoding']))));
check(waitFor(static fn (): bool => $lastFailed('login'), 25), 'D: then the notice is tried after the answer, and recorded as not sent (smtp-timeout), as admins see');
// A visitor's message from the site's page.
[$status, $got, , $times['form']] = asBrowser('POST', "{$d}/api/forms/contact/inquiry", ["Origin: {$siteD}", 'Content-Type: application/x-www-form-urlencoded'], http_build_query(['name' => '合成 四郎'] + $message));
check($status === 303 && ($got['location'] ?? '') === "{$siteD}/_wge/forms/sent.html" && $times['form'] < 2.0, sprintf("D: a visitor's message is answered (303) without waiting for the SMTP server (%.2f s, {$status})", $times['form']));
check(waitFor(static function () use ($d, $asMail): bool {
    [, , $body] = http('GET', "{$d}/api/inquiries", null, $asMail);
    return (json_decode($body, true)['notify']['failed']['reason'] ?? '') === 'smtp-timeout';
}, 25), 'D: then its notice is tried after the answer, and the list says it was not sent (smtp-timeout)');
// A writer's request to publish, which tells the admin.
[$status, , , $times['request']] = asBrowser('POST', "{$d}/api/pages/asked/request", ["Origin: {$d}", 'Cookie: ' . $asWriter['Cookie'], 'Content-Type: application/json', 'X-WGE-Request: 1'], (string) json_encode(['revision' => 0, 'note' => '']));
check($status === 200 && $times['request'] < 2.0, sprintf("D: a request to publish is answered without waiting for the SMTP server (%.2f s, {$status})", $times['request']));
check(waitFor(static fn (): bool => $lastFailed('review-request'), 25), 'D: then its notice is tried after the answer, and recorded as not sent (smtp-timeout)');
echo sprintf("D: seconds to the answer with an SMTP server saying nothing (timeout 6 s): sign-in %.2f, contact form %.2f, request to publish %.2f\n", $times['login'], $times['form'], $times['request']);
setSetting($settingsD, $silentSmtp, "'smtp' => null,");
proc_terminate($silent);
proc_close($silent);

report();

function report(): never
{
    global $failures, $passed;
    foreach ($failures as $f) {
        echo "FAIL {$f}\n";
    }
    $mode = in_array('--no-rewrite', $GLOBALS['argv'], true) ? 'no rewrite, no headers' : (in_array('--no-headers', $GLOBALS['argv'], true) ? 'rewrite, no headers' : 'rewrite, headers');
    echo "apache ({$mode}, php " . PHP_VERSION . "): {$passed} passed, " . count($failures) . " failed\n";
    exit($failures === [] ? 0 : 1);
}
