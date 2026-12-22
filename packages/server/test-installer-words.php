<?php
// The words of the installer (tools/installer.php) and of the server's check (tools/diagnose.php), in
// Japanese and in English (docs/design/admin-english.md §37). Each is one file that runs alone, so each has
// its sentences in a table of its own, wgi_table() and wge_table(), and its own copy of the choice of a
// language; here they are held to what words.test.mjs holds the editor's and the server's tables to:
//   T  the tables: both languages, the same {name}s, English's forms for a number, no Japanese in
//      English, a sentence ended in both languages or in neither
//   K  the keys: every one the code names is in the table, written whole; every one of the table is named;
//      the page's script is sent the words it names; no Japanese outside the table and the comments
//   L  the language of a request: as Words::forServer() chooses it
//   F  a sentence filled: once, its form for a number, text as HTML where it goes into HTML
//   P  the installer over HTTP: one page for everyone, with both languages; its answers and the page
//      where it is installed in the language asked for
//   D  the check of the server over HTTP: its screens in either language, the switch and its cookie, the
//      rows told apart by ids that are the same in both
//   php packages/server/test-installer-words.php

declare(strict_types=1);

require __DIR__ . '/Words.php';

use WebGenEngine\Server\Words;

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

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/wge-words-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
const JAPANESE = '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ff01}-\x{ff60}]/u';
const PLACE = '/\{([A-Za-z][A-Za-z0-9]*)\}/';

/** What $code echoes as JSON after $file is read with its functions declared alone (the installer stops under the CLI; the check has a way in for that). */
function within(string $file, string $code): mixed
{
    $run = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', 'define("WGE_DIAGNOSE_ALONE", 1); register_shutdown_function(static function () { echo "\n@@", json_encode((static function () { ' . $code . ' })(), JSON_UNESCAPED_UNICODE); });'
        . (str_ends_with($file, 'diagnose.php') ? 'define("WGE_DIAGNOSE", true);' : '') . ' include ' . var_export($file, true) . ';'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($run);
    return json_decode(substr($out, (int) strrpos($out, "\n@@") + 3), true);
}

/** @return list<string> */
function placesOf(string $text): array
{
    preg_match_all(PLACE, $text, $m);
    $names = array_values(array_unique($m[1]));
    sort($names);
    return $names;
}

$files = ['installer' => ["{$root}/tools/installer.php", 'wgi'], 'diagnose' => ["{$root}/tools/diagnose.php", 'wge']];
$tables = [];
foreach ($files as $name => [$file, $prefix]) {
    $tables[$name] = within($file, "return {$prefix}_table();");
    check(is_array($tables[$name]) && count($tables[$name]) > 200, "T: {$name}: its table is read (" . (is_array($tables[$name]) ? count($tables[$name]) : 0) . ' sentences)');
}

// ------------------------------------------------- T: the tables
foreach ($tables as $name => $table) {
    $odd = [];
    foreach ((array) $table as $key => $said) {
        if (preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+){1,3}$/D', (string) $key) !== 1) {
            $odd[] = "{$key}: not a key's form";
        }
        if (!is_array($said) || array_keys($said) !== [0, 1] || !is_string($said[0]) || $said[0] === '') {
            $odd[] = "{$key}: not [Japanese, English]";
            continue;
        }
        [$ja, $en] = $said;
        $forms = is_array($en) ? $en : ['other' => $en];
        if (is_array($en) && (array_keys($en) !== ['one', 'other'] || !in_array('count', placesOf($ja), true))) {
            $odd[] = "{$key}: forms for a number, but not one and other, or no {count}";
        }
        foreach ($forms as $form => $text) {
            if (!is_string($text) || $text === '') {
                $odd[] = "{$key}: no English";
                continue;
            }
            if (placesOf($text) !== placesOf($ja)) {
                $odd[] = "{$key}: other {name}s: {$text}";
            }
            // The names on a hosting provider's own screens, which are in Japanese, follow their English in
            // ( ), as the Japanese sentence has them (admin-english.md §37.2): nowhere else.
            $plain = !str_starts_with($key, 'page.db.guide.') ? $text : (string) preg_replace_callback('/ \(([^()]+)\)/u', static fn (array $m): string => str_contains($ja, $m[1]) ? '' : $m[0], $text);
            if (preg_match(JAPANESE, $plain) === 1) {
                $odd[] = "{$key}: Japanese in English: {$text}";
            }
            // One apostrophe in English (wording-en.md §1), and its quotes “ ”.
            if (preg_match('/[A-Za-z]\'[a-z]|s\' |"/', $text) === 1) {
                $odd[] = "{$key}: a typewriter's apostrophe or quote: {$text}";
            }
            if ($key !== 'list.notes' && str_ends_with($ja, '。') !== str_ends_with($text, '.') && !str_ends_with($ja, '？')) {
                $odd[] = "{$key}: a sentence ended in one language alone: {$ja} / {$text}";
            }
        }
    }
    check($odd === [], "T: {$name}: " . implode('; ', $odd));
}

// ------------------------------------------------- K: the keys the code names
foreach ($files as $name => [$file, $prefix]) {
    $source = (string) file_get_contents($file);
    $table = (array) $tables[$name];
    // The table's own function, and what is not code: the comments of PHP, of the page's HTML and of its script.
    $from = strpos($source, "function {$prefix}_table()");
    $to = $from === false ? false : strpos($source, "\n}\n", $from);
    check($from !== false && $to !== false, "K: {$name}: the table is a function of its own");
    $rest = '';
    $at = 0;
    foreach (token_get_all($source) as $token) {
        $text = is_array($token) ? $token[1] : $token;
        $kind = is_array($token) ? $token[0] : null;
        $inTable = $at >= $from && $at < $to;
        $at += strlen($text);
        if ($inTable || $kind === T_COMMENT || $kind === T_DOC_COMMENT) {
            continue;
        }
        if ($kind === T_INLINE_HTML || $kind === T_ENCAPSED_AND_WHITESPACE) {
            $text = (string) preg_replace(['~^\s*//.*$~m', '~\s//\s.*$~m', '~/\*.*?\*/~s', '~<!--.*?-->~s'], '', $text);
        }
        $rest .= $text;
    }
    // What stays in Japanese: the name of the language itself, and the mark before a step of the list (CSS).
    $japanese = array_filter(explode("\n", str_replace(['日本語', 'content: "・"'], '', $rest)), static fn (string $line): bool => preg_match(JAPANESE, $line) === 1);
    check($japanese === [], "K: {$name}: Japanese outside the table and the comments: " . implode(' | ', array_map('trim', $japanese)));

    preg_match_all('/\b(?:' . $prefix . '_t|' . $prefix . '_html|words|wordsParts|(?<![\w$.>])t)\(\s*([^)]*?)\s*[,)]/', $rest, $calls);
    $whole = array_filter($calls[1], static fn (string $arg): bool => preg_match('/^\'[a-z0-9.-]+\'$/D', $arg) === 1);
    // The readers' own parameters, and the page's data-words as it goes through them.
    $passed_on = ['$key', '$key, $values = array(', '$key, $html', 'key', 'key, values', 'key, values = {}', 'el.dataset.words', 'el.dataset.wordsParts', 'el.dataset.wordsAriaLabel'];
    $pieces = array_filter($calls[1], static fn (string $arg): bool => preg_match('/^\'[a-z0-9.-]+\'$/D', $arg) !== 1 && !in_array($arg, $passed_on, true));
    check($pieces === [], "K: {$name}: no key is put together from pieces: " . implode(' | ', $pieces));
    preg_match_all('/\sdata-words(?:-parts|-aria-label)?="([^"]*)"/', $rest, $inPage);
    preg_match_all('/\$table\[\'([a-z0-9.-]+)\'\]/', $rest, $taken);
    $named = array_unique(array_merge(array_map(static fn (string $arg): string => trim($arg, "'"), $whole), $inPage[1], $taken[1]));
    check(count($named) > 200, "K: {$name}: the keys are read (" . count($named) . ')');
    $gone = array_diff($named, array_map('strval', array_keys($table)));
    $idle = array_diff(array_map('strval', array_keys($table)), $named);
    check($gone === [] && $idle === [], "K: {$name}: named and not in the table: " . implode(', ', $gone) . '; in the table and not named: ' . implode(', ', $idle));
    // The script of the page has only the words sent to it.
    $script = substr($rest, (int) strpos($rest, "'use strict';"));
    preg_match_all($name === 'installer' ? '/\bwords(?:Parts)?\(\'([^\']+)\'/' : '/(?<![\w$.>])t\(\'([^\']+)\'/', $script, $sent);
    $of = $name === 'installer' ? 'page.' : 'js.';
    $keys = array_merge($sent[1], $name === 'installer' ? $inPage[1] : []);
    check(count($sent[1]) > 25 && array_filter($keys, static fn (string $key): bool => !str_starts_with($key, $of)) === [], "K: {$name}: what the page's script says is sent to it ({$of}…): " . implode(', ', array_filter($keys, static fn (string $key): bool => !str_starts_with($key, $of))));
}

// ------------------------------------------------- L: the language of a request
$requests = [[]];
foreach ([null, 'en', 'ja', 'fr', '', 'EN', "en\n", '../en'] as $header) {
    foreach ([null, 'wge_lang=en', 'wge_lang=ja', 'a=1; wge_lang=en; b=2', 'wge_lang=../en', 'wge_lang=', 'wge_lang', 'xwge_lang=en', 'wge_lang=fr; wge_lang=en', 'wge_lang=ja; wge_lang=en', ' wge_lang=en '] as $cookie) {
        foreach ([null, 'en-US,en;q=0.9', 'ja', 'fr-FR,fr;q=0.9', '*', '', 'fr;q=0.9,ja;q=0.3,en;q=0.2', 'en;q=0,ja;q=0', 'ja;q=0.5,en;q=0.5', 'en;q=0.5, ja;q=0.5', 'EN-gb', 'ja_JP', 'en;level=1;q=0.4,ja;q=0.6', '*;q=0.5,ja;q=0.1', 'en;q=9', ';;,,'] as $accept) {
            $requests[] = array_filter(['HTTP_X_WGE_LANG' => $header, 'HTTP_COOKIE' => $cookie, 'HTTP_ACCEPT_LANGUAGE' => $accept], static fn (?string $v): bool => $v !== null);
        }
    }
}
$requests[] = ['HTTP_X_WGE_LANG' => ['en'], 'HTTP_COOKIE' => ['wge_lang' => 'en'], 'HTTP_ACCEPT_LANGUAGE' => 1];
$want = array_map(static fn (array $server): string => Words::forServer($server)->lang(), $requests);
file_put_contents("{$tmp}/requests.json", json_encode($requests));
foreach ($files as $name => [$file, $prefix]) {
    $got = within($file, 'return array_map("' . $prefix . '_lang_of", json_decode(file_get_contents(' . var_export("{$tmp}/requests.json", true) . '), true));');
    $differ = array_filter(array_keys($requests), static fn (int $i): bool => ($got[$i] ?? null) !== $want[$i]);
    check(count($requests) > 1000 && $differ === [], "L: {$name}: the language of a request as Words::forServer() has it: " . json_encode(array_slice(array_map(static fn (int $i): array => [$requests[$i], $want[$i], $got[$i] ?? null], $differ), 0, 5)));
}
check(array_count_values($want)['en'] > 100 && array_count_values($want)['ja'] > 100, 'L: both languages are among the answers: ' . json_encode(array_count_values($want)));

// ------------------------------------------------- F: a sentence filled
$filled = within($files['installer'][0], '$_SERVER["HTTP_X_WGE_LANG"] = "en"; return array(wgi_t("check.kit", array("count" => 1)), wgi_t("check.kit", array("count" => 90)), wgi_t("notice.other.fix", array("said" => "{said} {name} $1 \\\\1")), wgi_t("plain.php.now"), wgi_t("no.such"));');
check($filled === ['Installer file (1 file verified)', 'Installer file (90 files verified)', 'You can continue the installation. If this concerns you, contact your hosting provider (details: {said} {name} $1 \\1).', 'This server runs PHP {version}. WebGenEngine needs PHP 8.3 or later.', 'no.such'], 'F: installer: the form for a number, a value filled once as it is: ' . json_encode($filled, JSON_UNESCAPED_UNICODE));
$filled = within($files['diagnose'][0], 'wge_lang("en"); $a = array(wge_t("age.minutes", array("count" => 1)), wge_t("age.minutes", array("count" => 5)), wge_t("files.inside.no", array("names" => "{names} <b>")), wge_html("page.login", array("key" => "<code>K</code>"))); wge_lang("fr"); $a[] = wge_t("value.none"); return $a;');
check($filled === ['1 minute ago', '5 minutes ago', 'No: {names} <b>', 'Enter the <code>K</code> you set in this script.', 'なし'], 'F: diagnose: the same, HTML of the code alone in HTML, and no language but the two: ' . json_encode($filled, JSON_UNESCAPED_UNICODE));

// ------------------------------------------------- over HTTP
/** One request: [status, headers, body]. */
function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = "{$name}: {$value}";
    }
    $out = @file_get_contents($url, false, stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body ?? '', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]));
    $head = $http_response_header ?? [];
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, implode("\n", $head), (string) $out];
}

/** PHP's own server on a free port, for $dir: [process, origin]. */
function serve(string $dir): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $null = ['file', '/dev/null', 'w'];
    $run = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $dir], [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes);
    for ($i = 0; $i < 50 && ($socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2)) === false; $i++) {
        usleep(100_000);
    }
    if (isset($socket) && $socket !== false) {
        fclose($socket);
    }
    return [$run, "http://127.0.0.1:{$port}"];
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                removeTree("{$path}/{$name}");
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/** The page's text as a reader sees it: no script, no style, no comment, no tag; the language's own name left out. */
function shown(string $page): string
{
    $page = (string) preg_replace(['~<(script|style)\b.*?</\1>~s', '~<!--.*?-->~s'], '', $page);
    preg_match_all('/\s(?:aria-label|placeholder|title)="([^"]*)"/', $page, $names);
    return html_entity_decode(str_replace('日本語', '', (string) preg_replace('~<[^>]*>~', ' ', $page) . ' ' . implode(' ', $names[1])), ENT_QUOTES);
}

// ------------------------------------------------- P: the installer
mkdir("{$tmp}/web/cms", 0755, true);
mkdir("{$tmp}/web/public_html", 0755);
copy($files['installer'][0], "{$tmp}/web/cms/wge-install.php");
[$installer, $origin] = serve("{$tmp}/web/cms");
$url = "{$origin}/wge-install.php";
$pages = array_map(static function (array $headers) use ($url): array {
    [$status, $head, $body] = http('GET', $url, $headers);
    return [$status, stripos($head, "\nset-cookie:") === false && stripos($head, 'no-store') !== false, preg_replace('/nonce="[^"]+"/', 'nonce=""', $body)];
}, [[], ['Accept-Language' => 'en-US'], ['Accept-Language' => 'ja'], ['Cookie' => 'wge_lang=en'], ['Cookie' => 'wge_lang=ja', 'X-WGE-Lang' => 'en']]);
check($pages[0][0] === 200 && $pages[0][1] && count(array_unique(array_column($pages, 2))) === 1, 'P: the page is the same for everyone, whatever language was asked for, with no cookie');
$page = $pages[0][2];
$sent = preg_match('~<script type="application/json" id="words">(.*?)</script>~s', $page, $m) === 1 ? json_decode($m[1], true) : null;
check($sent === array_filter($tables['installer'], static fn (string $key): bool => str_starts_with($key, 'page.'), ARRAY_FILTER_USE_KEY) && preg_match('/[<>&]/', $m[1] ?? '<') === 0, 'P: the page has its words in both languages, as JSON that ends no script');
check(str_contains($page, '<main id="main" hidden>') && preg_match(JAPANESE, shown((string) preg_replace('~<noscript>.*?</noscript>~s', '', $page))) === 0 && preg_match('~<noscript><p lang="ja">[^<]+JavaScript[^<]+</p><p lang="en">[^<]+JavaScript[^<]+</p></noscript>~', $page) === 1, 'P: without scripts, one line in each language and nothing else');
$ask = static function (array $headers, array $body = ['do' => 'state']) use ($url, $origin): array {
    [$status, , $out] = http('POST', $url, $headers + ['Content-Type' => 'application/json', 'X-WGE-Request' => '1', 'Origin' => $origin], (string) json_encode($body));
    return [$status, json_decode($out, true), $out];
};
$states = [];
foreach (['ja' => [], 'en' => ['X-WGE-Lang' => 'en'], 'cookie' => ['Cookie' => 'wge_lang=en'], 'browser' => ['Accept-Language' => 'en-US,en;q=0.9'], 'header first' => ['X-WGE-Lang' => 'ja', 'Cookie' => 'wge_lang=en', 'Accept-Language' => 'en']] as $what => $headers) {
    $states[$what] = $ask($headers);
}
$titles = static fn (array $state): array => array_column($state[1]['checks'] ?? [], 'title', 'id');
check($titles($states['ja']) !== [] && array_keys($titles($states['ja'])) === array_keys($titles($states['en'])) && preg_match(JAPANESE, implode('', $titles($states['ja']))) === 1, 'P: the checks, by the same ids in both languages: ' . json_encode($titles($states['ja']), JSON_UNESCAPED_UNICODE));
check(preg_match(JAPANESE, $states['en'][2]) === 0 && $titles($states['en']) === $titles($states['cookie']) && $titles($states['en']) === $titles($states['browser']) && $titles($states['header first']) === $titles($states['ja']), 'P: the checks in English for the header, the cookie and the browser, the header first: ' . $states['en'][2]);
$refused = [$ask(['X-WGE-Lang' => 'en'], ['do' => 'site']), $ask(['X-WGE-Lang' => 'en', 'X-WGE-Request' => '0']), $ask(['X-WGE-Lang' => 'ja'], ['do' => 'site'])];
check($refused[0][0] === 403 && str_ends_with((string) $refused[0][1]['message'], '.') && $refused[1][0] === 403 && preg_match(JAPANESE, $refused[0][2] . $refused[1][2]) === 0 && $refused[2][1]['reason'] === $refused[0][1]['reason'] && preg_match(JAPANESE, $refused[2][2]) === 1, 'P: a refusal: the same reason, said in the language: ' . json_encode(array_column($refused, 1), JSON_UNESCAPED_UNICODE));
[$status, , $body] = http('PUT', $url, ['Accept-Language' => 'en']);
check($status === 405 && preg_match(JAPANESE, $body) === 0, "P: another method is refused in English too: {$body}");
// Installed: the page that says so, where the file deletes itself.
file_put_contents("{$tmp}/web/cms/index.php", "<?php\ndefine('WGE_HOME', '/nowhere');\n");
file_put_contents("{$tmp}/web/cms/.htaccess", "# BEGIN WebGenEngine\n# END WebGenEngine\n");
foreach (['en' => ['Accept-Language' => 'en'], 'ja' => []] as $lang => $headers) {
    copy($files['installer'][0], "{$tmp}/web/cms/wge-install.php");
    [$status, $head, $body] = http('GET', $url, $headers);
    check($status === 410 && str_contains($body, "<html lang=\"{$lang}\">") && (preg_match(JAPANESE, $body) === 1) === ($lang === 'ja') && !is_file("{$tmp}/web/cms/wge-install.php"), "P: where it is installed, the page says so in the browser's language ({$lang}): {$body}");
}

// ------------------------------------------------- D: the check of the server
mkdir("{$tmp}/check/root", 0755, true);
$script = "{$tmp}/check/root/diagnose.php";
[$checking, $origin] = serve("{$tmp}/check/root");
$url = "{$origin}/diagnose.php";
copy($files['diagnose'][0], $script);
foreach (['en' => ['Accept-Language' => 'en'], 'ja' => []] as $lang => $headers) {
    [, , $body] = http('GET', $url, $headers);
    check(str_contains($body, "<html lang=\"{$lang}\">") && str_contains($body, '<code>ACCESS_KEY</code>') && (preg_match(JAPANESE, shown($body)) === 1) === ($lang === 'ja'), "D: with no key: the screen that asks for one ({$lang}): " . shown($body));
}
$key = bin2hex(random_bytes(12));
file_put_contents($script, str_replace("const ACCESS_KEY = '';", "const ACCESS_KEY = '{$key}';", (string) file_get_contents($files['diagnose'][0])));
touch($script, time() - 60); // PHP's own server reads a changed file again by its time.
[, $head, $body] = http('GET', "{$url}?lang=en", ['Accept-Language' => 'ja']);
$cookie = preg_match('/^set-cookie: (wge_lang=[^\n]*)$/im', $head, $m) === 1 ? $m[1] : '';
check(preg_match('/^wge_lang=en; Max-Age=31536000; SameSite=Lax; Path=\/diagnose\.php$/D', trim($cookie)) === 1 && str_contains($body, '<html lang="en">') && preg_match(JAPANESE, shown($body)) === 0, "D: the switch: English at once, kept in a cookie of this file's alone: {$cookie}");
check(preg_match('~<a href="diagnose\.php\?lang=ja" lang="ja" hreflang="ja">日本語</a><a href="diagnose\.php\?lang=en" lang="en" hreflang="en" aria-current="true">English</a>~', $body) === 1, 'D: the switch says which one is in use');
foreach (['fr', '../en', '<b>', '', 'en%0d%0aX: 1'] as $odd) {
    [, $head, $body] = http('GET', "{$url}?lang=" . rawurlencode($odd));
    check(stripos($head, "\nset-cookie:") === false && str_contains($body, '<html lang="ja">'), "D: no other language is taken or kept: {$odd}");
}
$post = static function (array $fields, string $cookie, string $lang) use ($url): array {
    return http('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => trim("wge_lang={$lang}; {$cookie}", '; ')], http_build_query($fields));
};
[, , $body] = $post(['op' => 'login', 'key' => 'wrong'], '', 'en');
check(str_contains($body, 'The key is wrong.') && preg_match(JAPANESE, shown($body)) === 0, 'D: a wrong key, in English');
[$status, $head] = $post(['op' => 'login', 'key' => $key], '', 'en');
$session = preg_match('/^set-cookie: (wge_diag=[^;]+); Max-Age=3600; HttpOnly; SameSite=Strict; Path=\/diagnose\.php/im', $head, $m) === 1 ? $m[1] : '';
check($status === 303 && $session !== '', "D: the key opens it, its cookie as before: {$head}");
$reports = [];
foreach (['ja', 'en'] as $lang) {
    [, , $body] = http('GET', $url, ['Cookie' => "wge_lang={$lang}; {$session}"]);
    $config = preg_match('~id="wge-config">(.*?)</script>~s', $body, $m) === 1 ? json_decode($m[1], true) : null;
    $reports[$lang] = [$body, $config, is_array($config) ? $config['server'] : []];
}
$ids = static fn (array $rows): array => array_column($rows, 'id');
check(count($reports['en'][2]) > 40 && $ids($reports['ja'][2]) === $ids($reports['en'][2]) && array_column($reports['ja'][2], 'status', 'id') === array_column($reports['en'][2], 'status', 'id') && count(array_unique($ids($reports['ja'][2]))) === count($reports['ja'][2]), 'D: the rows to share: the same ids and results in both languages, each id once: ' . json_encode($ids($reports['en'][2])));
$said = (string) json_encode(array_map(static fn (array $row): string => "{$row['group']} {$row['item']} {$row['value']} {$row['note']}", $reports['en'][2]), JSON_UNESCAPED_UNICODE);
check(preg_match(JAPANESE, $said . shown($reports['en'][0]) . json_encode($reports['en'][1]['words'] ?? 'なし', JSON_UNESCAPED_UNICODE)) === 0, 'D: no Japanese in the report in English: ' . (preg_match('/.{0,40}' . substr(JAPANESE, 1, -2) . '.{0,40}/u', $said . shown($reports['en'][0]), $m) === 1 ? $m[0] : ''));
check(array_keys($reports['ja'][1]['words'] ?? []) === array_values(array_filter(array_keys($tables['diagnose']), static fn (string $k): bool => str_starts_with($k, 'js.'))) && preg_match('/^(?:php|db|ext|images|ini|files|out|request|cron)\/[A-Za-z0-9$_\[\]. -]+$/D', implode('', array_slice($ids($reports['ja'][2]), 0, 1))) === 1, 'D: the script is sent its words');
$odd = array_filter($ids($reports['ja'][2]), static fn (string $id): bool => preg_match('/^[a-z]+\/[A-Za-z0-9$_\[\].-]+$/D', $id) !== 1);
check($odd === [], 'D: an id has no words of a language in it: ' . implode(', ', $odd));
$csrf = preg_match('/name="csrf" value="([0-9a-f]+)"/', $reports['en'][0], $m) === 1 ? $m[1] : '';
[, , $body] = $post(['op' => 'cleanup', 'csrf' => $csrf], $session, 'en');
check(str_contains($body, 'The test files have been deleted.') && preg_match(JAPANESE, $body) === 0 && !str_contains($body, '?lang='), 'D: after cleaning up, no switch: it would make the test files again');
[, , $body] = $post(['op' => 'selfdelete', 'csrf' => $csrf], $session, 'en');
check(str_contains($body, 'and this script have been deleted.') && !is_file($script) && !str_contains($body, '?lang='), 'D: the script deleted, in English');

foreach ([$installer, $checking] as $run) {
    proc_terminate($run);
    proc_close($run);
}
removeTree($tmp);

echo 'installer-words (php ' . PHP_VERSION . '): ' . $passed . ' passed, ' . count($failures) . " failed\n";
foreach ($failures as $failure) {
    echo '  FAIL: ' . mb_substr($failure, 0, 900) . "\n";
}
exit($failures === [] ? 0 : 1);
