<?php
// Tests for Words.php (docs/design/admin-english.md): a word in a language, its {name}s filled once,
// its form for a number (English), the Japanese one where the language lacks it, the key where
// Japanese lacks it too; in HTML its text and its values escaped, only the code's Html as it is; and
// a request's language (its header, its cookie, its browser), taken only when it is one WGE has, so
// that nothing in it names another file. The tables themselves are checked by words.test.mjs; here,
// the editor's tables of a language put together as one (StaticFiles::words, admin-english.md §2.7).
// Usage: php packages/server/test-words.php

declare(strict_types=1);

require __DIR__ . '/Words.php';
require __DIR__ . '/StaticFiles.php';

use WebGenEngine\Server\Html;
use WebGenEngine\Server\StaticFiles;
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

// Tables of the test's own, in a folder of its own; beside it a file a path in a key or a language
// would reach, were one ever read.
$dir = sys_get_temp_dir() . '/wge-test-words-' . bin2hex(random_bytes(4));
foreach (['ja', 'en'] as $lang) {
    mkdir("{$dir}/words/{$lang}", 0775, true);
}
file_put_contents("{$dir}/words/ja/demo.json", json_encode([
    'demo.hello' => 'こんにちは、{name} さん。',
    'demo.only-ja' => '日本語だけの言葉。',
    'demo.count' => 'パスキーが {count} 個あります。',
    'demo.link' => '{link}を開きます。',
    'demo.twice' => '{a} と {a}。',
], JSON_UNESCAPED_UNICODE));
file_put_contents("{$dir}/words/en/demo.json", json_encode([
    'demo.hello' => 'Hello, {name}.',
    'demo.count' => ['one' => 'There is {count} passkey.', 'other' => 'There are {count} passkeys.'],
    'demo.link' => 'Open {link} <now> & "then".',
    'demo.twice' => '{a} and {a}.',
], JSON_UNESCAPED_UNICODE));
file_put_contents("{$dir}/words/secret.json", json_encode(['secret.x' => 'not a table']));
$tables = "{$dir}/words";

// ------------------------------------------------- part 1: a word

$ja = Words::in('ja', $tables);
$en = Words::in('en', $tables);
check($ja->lang() === 'ja' && $en->lang() === 'en', 'Words::in takes a language WGE has');
check($ja->t('demo.hello', ['name' => 'Aki']) === 'こんにちは、Aki さん。' && $en->t('demo.hello', ['name' => 'Aki']) === 'Hello, Aki.', 'a word in each language, its value filled');
check($en->t('demo.hello', ['name' => '{name}{other}']) === 'Hello, {name}{other}.', 'filled once: a value\'s own braces are not read again');
check($en->t('demo.hello') === 'Hello, {name}.', 'a value not given leaves its {name}');
check($en->t('demo.twice', ['a' => 'x']) === 'x and x.', 'a {name} twice is filled twice');
check($en->t('demo.count', ['count' => 1]) === 'There is 1 passkey.' && $en->t('demo.count', ['count' => 3]) === 'There are 3 passkeys.' && $en->t('demo.count', ['count' => 0]) === 'There are 0 passkeys.', 'English: the form for the number (one for 1, other else)');
check($ja->t('demo.count', ['count' => 1]) === 'パスキーが 1 個あります。', 'Japanese: one form');
check($en->t('demo.only-ja') === '日本語だけの言葉。', 'a word English lacks is the Japanese one');
check($en->t('demo.none') === 'demo.none' && $ja->t('demo.none') === 'demo.none' && $en->t('nogroup.x') === 'nogroup.x', 'a word Japanese lacks too is its key');

// ------------------------------------------------- part 2: in HTML

check($en->html('demo.hello', ['name' => '<script>alert(1)</script>']) === 'Hello, &lt;script&gt;alert(1)&lt;/script&gt;.', 'a value is escaped');
check($en->html('demo.link', ['link' => new Html('<a href="/x">the page</a>')]) === 'Open <a href="/x">the page</a> &lt;now&gt; &amp; &quot;then&quot;.', 'the table\'s own text is escaped; the code\'s Html goes in as it is');
check($en->html('demo.link', ['link' => '<a href="/x">']) === 'Open &lt;a href=&quot;/x&quot;&gt; &lt;now&gt; &amp; &quot;then&quot;.', 'a string that looks like HTML is text');
check($en->t('demo.link', ['link' => new Html('<b>x</b>')]) === 'Open {link} <now> & "then".', 't() never puts Html in (it is text only)');
check($en->html('demo.count', ['count' => 1]) === 'There is 1 passkey.', 'html() takes the form for the number too');

// ------------------------------------------------- part 3: the language, never a path

check(Words::langOf('ja') === 'ja' && Words::langOf('en') === 'en', 'the languages WGE has');
foreach (['EN', 'en-US', '', ' en', 'en ', '../en', '../../secret', "en\0", 'fr', str_repeat('e', 5000), null, 1, ['en']] as $bad) {
    check(Words::langOf($bad) === null, 'not a language WGE has: ' . json_encode($bad));
}
check(Words::in('../secret', $tables)->lang() === 'ja' && Words::in('../secret', $tables)->t('secret.x') === 'secret.x', 'a language that is a path is Japanese, and reads nothing beside the tables');
check($en->t('../secret.x') === '../secret.x' && $en->t('..') === '..' && $en->t('') === '' && $en->t('demo/../secret.x') === 'demo/../secret.x', 'a key that is a path reads nothing');
// Made directly too, a language is one WGE has, else Japanese (the review of #284, information 4).
$madeOdd = new Words('..', $tables);
check($madeOdd->lang() === 'ja' && $madeOdd->t('secret.x') === 'secret.x' && (new Words('EN', $tables))->lang() === 'ja' && (new Words('en', $tables))->lang() === 'en', 'new Words() takes only ja or en: anything else is Japanese, and names no folder');
// A form for a number that is not text is nothing (as words.mjs).
file_put_contents("{$dir}/words/en/odd.json", json_encode(['odd.count' => ['one' => 1, 'other' => ['x']], 'odd.half' => ['one' => 'one', 'other' => 2]]));
file_put_contents("{$dir}/words/ja/odd.json", json_encode(['odd.count' => '{count} 個', 'odd.half' => '{count} 個']));
check($en->t('odd.count', ['count' => 1]) === '' && $en->t('odd.count', ['count' => 2]) === '' && $en->t('odd.half', ['count' => 1]) === 'one' && $en->t('odd.half', ['count' => 3]) === '', 'a form for a number that is not text is nothing');

check(Words::fromBrowser('en-US,en;q=0.9,ja;q=0.8') === 'en' && Words::fromBrowser('ja,en-US;q=0.9') === 'ja', 'the browser\'s first language WGE has');
check(Words::fromBrowser('fr-FR,fr;q=0.9,ja;q=0.5') === 'ja' && Words::fromBrowser('de,ja;q=0.1,en;q=0.2') === 'en', 'the languages WGE has, by their weight');
check(Words::fromBrowser('fr,de') === 'en' && Words::fromBrowser('ja;q=0') === 'en', 'none WGE has (or refused with q=0): English');
check(Words::fromBrowser('') === 'ja', 'no Accept-Language at all: Japanese, as before (a tool, a test, cron)');
check(array_map(Words::fromBrowser(...), ['*', ' * ', '*;q=0.5', ',', 'fr,*;q=0.5', '*,en;q=0.1']) === ['ja', 'ja', 'ja', 'ja', 'en', 'en'], 'any language ("*", what Node\'s fetch sends when it is told nothing) names none: Japanese, as with no header');
check(Words::cookieLang('a=1; wge_lang=en; b=2') === 'en' && Words::cookieLang('wge_lang=../x') === null && Words::cookieLang('xwge_lang=en') === null && Words::cookieLang('') === null, 'the cookie\'s language, only one WGE has');

$of = static fn (array $headers): string => Words::forRequest($headers, $tables)->lang();
check($of(['x-wge-lang' => 'en', 'cookie' => 'wge_lang=ja', 'accept-language' => 'ja']) === 'en', 'the header first');
check($of(['cookie' => 'wge_lang=en', 'accept-language' => 'ja']) === 'en', 'then the cookie');
check($of(['accept-language' => 'en-GB']) === 'en', 'then the browser\'s');
check($of([]) === 'ja', 'none of them: Japanese');
check($of(['x-wge-lang' => '../../secret', 'cookie' => 'wge_lang=en']) === 'en' && $of(['x-wge-lang' => 'EN', 'cookie' => 'wge_lang=../x', 'accept-language' => 'en']) === 'en', 'a header or a cookie that is not a language WGE has is passed over');
check(Words::HEADER === 'x-wge-lang' && Words::COOKIE === 'wge_lang' && Words::LANGS === ['ja', 'en'], 'the header, the cookie and the languages as admin-english.md names them');

// ------------------------------------------------- part 4: the tables WGE has

$real = new Words('en');
$jaReal = new Words('ja');
check($jaReal->t('auth.login-failed') === 'ユーザー名かパスワードが違います。' && $real->t('auth.login-failed') !== 'auth.login-failed' && $real->t('auth.login-failed') !== $jaReal->t('auth.login-failed'), 'the server\'s own tables are read beside this file');
check($jaReal->t('auth.passphrase-short', ['min' => 16]) === 'セットアップ用パスフレーズが短すぎます（16 文字以上）。サーバー管理者がファイルを書き直してください。', 'a word with a value from the code');

// ------------------------------------------------- part 4b: the words of now, and words kept (§30)

check(Words::now()->lang() === 'ja' && Words::say('auth.login-failed') === $jaReal->t('auth.login-failed'), 'no entry set a language: Japanese');
$before = Words::speak($real);
check($before instanceof Words && $before->lang() === 'ja' && Words::say('auth.login-failed') === $real->t('auth.login-failed') && Words::say('auth.passphrase-short', ['min' => 16]) === $real->t('auth.passphrase-short', ['min' => 16]), 'the language set, and the one before given back');
check(Words::speak($before) === $real && Words::now()->lang() === 'ja', 'put back');
Words::speak(null);
check(Words::now()->lang() === 'ja', 'none: Japanese again');
$server = static fn (array $of): string => Words::forServer($of)->lang();
check($server(['HTTP_X_WGE_LANG' => 'en', 'HTTP_COOKIE' => 'wge_lang=ja']) === 'en' && $server(['HTTP_COOKIE' => 'wge_lang=en', 'HTTP_ACCEPT_LANGUAGE' => 'ja']) === 'en' && $server(['HTTP_ACCEPT_LANGUAGE' => 'en-GB']) === 'en' && $server([]) === 'ja' && $server(['HTTP_COOKIE' => ['wge_lang=en']]) === 'ja', 'from $_SERVER, as from the headers');
$kept = json_decode(json_encode(Words::keep('auth.passphrase-short', ['min' => 16])), true);
check($jaReal->read($kept) === $jaReal->t('auth.passphrase-short', ['min' => 16]) && $real->read($kept) === $real->t('auth.passphrase-short', ['min' => 16]), 'a word kept is said in the language of whoever reads it');
$inner = json_decode(json_encode(Words::keep('auth.passphrase-short', ['min' => Words::keep('auth.external-label')])), true);
check($real->read($inner) === $real->t('auth.passphrase-short', ['min' => $real->t('auth.external-label')]), 'a word kept in a word kept');
check($real->read('前に残した文') === '前に残した文' && $real->read(7) === '7', 'a string kept before there was keep(): as it is');
check($real->read(null) === '' && $real->read(['word' => 7, 'with' => []]) === '' && $real->read(['word' => 'auth.x']) === '' && $real->read(['a']) === '', 'what keep() did not make: nothing');
check($real->read(['word' => '../../secret.x', 'with' => []]) === '../../secret.x', 'a key that is a path reads no file');
check($real->read(Words::keep('auth.passphrase-short', ['min' => '{min}<b>'])) === $real->t('auth.passphrase-short', ['min' => '{min}<b>']), 'a value\'s own braces are not read');

// ------------------------------------------------- part 5: the editor's tables of a language as one (§2.7)

$editor = dirname(__DIR__) . '/editor';
foreach (['ja', 'en'] as $lang) {
    // Each key in one group only, or with the same value in each: the order of the groups never matters.
    $groups = [];
    $clash = [];
    $expected = [];
    foreach (glob("{$editor}/words/{$lang}/*.json") ?: [] as $file) {
        $table = json_decode((string) file_get_contents($file), true);
        check(is_array($table) && !array_is_list($table) || $table === [], "{$lang}/" . basename($file) . ' is an object');
        foreach (is_array($table) ? $table : [] as $key => $value) {
            if (array_key_exists($key, $expected) && $expected[$key] !== $value) {
                $clash[] = "{$key} (" . basename($file) . ', ' . $groups[$key] . ')';
            }
            $expected[$key] = $value;
            $groups[$key] ??= basename($file);
        }
    }
    check($clash === [], "{$lang}: no key has two values in two groups: " . json_encode($clash));
    $read = StaticFiles::read($editor, "words/{$lang}.json");
    $all = $read === null ? null : json_decode($read[1], true);
    check($read !== null && $read[0] === 'application/json; charset=utf-8' && $all === $expected && count($expected) > 1000, "words/{$lang}.json: every group's words, as they are (" . count($expected) . ' keys)');
    check(!file_exists("{$editor}/words/{$lang}.json"), "words/{$lang}.json is made each time, never a file beside the groups (it could differ from them)");
    check(StaticFiles::read($editor, "words/{$lang}.json") === $read, "words/{$lang}.json: the same each time (its ETag stays)");
}
check(StaticFiles::read($editor, 'words/fr.json') === null && StaticFiles::read($editor, 'words/JA.json') === null && StaticFiles::read($editor, 'words/ja.json/') === null && StaticFiles::read($editor, 'words/../words/ja.json') === null, 'only ja and en, as written');
check(StaticFiles::read(dirname(__DIR__) . '/source', 'words/ja.json') === null && StaticFiles::read($tables . '/..', 'words/ja.json') === null, 'only the editor\'s own: another folder\'s words/ja.json is no table of WGE\'s');
// Put together as written: a word's forms, an empty object, keys of digits or none, non-ASCII; a group
// that is no object passed over (as the editor passes over one it cannot read).
mkdir("{$dir}/odd/ja", 0775, true);
file_put_contents("{$dir}/odd/ja/a.json", '{"0":"zero","1":"one","":"none","x.count":{"one":"{count} item","other":"{count} items"},"x.empty":{},"x.list":[1,2],"x.ja":"日本語 / \\\\ \"q\""}');
file_put_contents("{$dir}/odd/ja/b.json", '["not", "an", "object"]');
file_put_contents("{$dir}/odd/ja/c.json", '{broken');
file_put_contents("{$dir}/odd/ja/d.json", '{"y":"why"}');
$odd = StaticFiles::words("{$dir}/odd/ja");
check($odd === '{"0":"zero","1":"one","":"none","x.count":{"one":"{count} item","other":"{count} items"},"x.empty":{},"x.list":[1,2],"x.ja":"日本語 / \\\\ \\"q\\"","y":"why"}', 'put together as written: ' . $odd);
mkdir("{$dir}/odd/en", 0775, true);
check(StaticFiles::words("{$dir}/odd/en") === null && StaticFiles::words("{$dir}/odd/fr") === null, 'no group read, no folder: none (the editor then reads the groups one by one)');
mkdir("{$dir}/odd/[a] b", 0775, true);
file_put_contents("{$dir}/odd/[a] b/a.json", '{"z":"zed"}');
check(StaticFiles::words("{$dir}/odd/[a] b") === '{"z":"zed"}', 'a folder whose path has "[": read all the same');
@unlink("{$dir}/odd/[a] b/a.json");
@rmdir("{$dir}/odd/[a] b");
foreach (['a', 'b', 'c', 'd'] as $f) {
    @unlink("{$dir}/odd/ja/{$f}.json");
}
foreach (['odd/ja', 'odd/en', 'odd'] as $d) {
    @rmdir("{$dir}/{$d}");
}

foreach (['words/ja/demo.json', 'words/en/demo.json', 'words/ja/odd.json', 'words/en/odd.json', 'words/secret.json'] as $f) {
    @unlink("{$dir}/{$f}");
}
foreach (['words/ja', 'words/en', 'words', ''] as $d) {
    @rmdir("{$dir}/{$d}");
}

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (words): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
