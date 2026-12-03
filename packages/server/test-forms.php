<?php
// Tests for contact forms (Forms.php, the forms' rows of Standalone::ROUTES, Api's formAction;
// docs/design/forms.md): publishing a page with a form, taking a message from the published site,
// the limits, and the list of messages in the editor.
// Usage: php packages/server/test-forms.php

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/Api.php';
require __DIR__ . '/Blog.php';
require __DIR__ . '/Site.php';
require __DIR__ . '/Data.php';
require __DIR__ . '/Plugins.php';
require __DIR__ . '/StaticFiles.php';
require __DIR__ . '/Accounts.php';
require __DIR__ . '/Htaccess.php';
require __DIR__ . '/Standalone.php';
require __DIR__ . '/Forms.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Schedules;
use WebGenEngine\Server\Site;
use WebGenEngine\Server\Standalone;
use WebGenEngine\Server\SvcAuth;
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
$schema = json_decode((string) file_get_contents($packages . '/source/schema.json'), true, 512, JSON_THROW_ON_ERROR);
$plain = Renderer::fromFiles($packages . '/source');
$clock = 1_000_000_000_000;
$now = static function () use (&$clock): int {
    return $clock;
};
$cheap = ['cost' => 4];
$pw = ['admin' => 'admin-password-1', 'editor' => 'editor-password-1', 'writer' => 'writer-password-1'];
$tmp = sys_get_temp_dir() . '/wge-test-forms-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

$contact = <<<'SRC'
<Section>
  <Heading level="1">お問い合わせ</Heading>
  <Form name="inquiry">
    <Field type="text" name="name" label="お名前" required="true" autocomplete="name" />
    <Field type="email" name="email" label="メールアドレス" required="true" autocomplete="email" />
    <Field type="tel" name="tel" label="電話番号" />
    <Field type="select" name="kind" label="種類" options="見学|出展|その他" />
    <Field type="textarea" name="message" label="内容" required="true" />
    <Field type="checkbox" name="agree" label="同意する" required="true" />
    <Submit>送信する</Submit>
  </Form>
</Section>

SRC;

// ------------------------------------------------- part 1: where a form sends, in each kind of site

// A site of pages, with the forms' styles asked of the database, as standalone-entry.php does.
$db = PageStore::openDatabase('sqlite::memory:');
$styled = $plain->withFormStyles(static fn (): bool => Forms::anyPublished($db));
$siteDir = $tmp . '/site';
$siteUrl = 'https://example.com/';
$editor = 'https://cms.example.com';
$host = 'cms.example.com';
$forms = new Forms($db, $format, $styled, $siteDir, $siteUrl, $editor, [$editor], null, $now, ['form' => 3, 'all' => 5, 'windowMs' => 600_000, 'kept' => 14]);
$site = new Site('合成の祭', $schema);
$api = new Api($db, $siteDir, $format, $styled, $now, hosts: [$host], siteUrl: $siteUrl, site: $site, formAction: $forms->actionFor(...));
$json = ['x-wge-request' => '1', 'content-type' => 'application/json', 'host' => $host];
$call = static function (Api $api, string $path, array $body) use ($json): array {
    return $api->handle('POST', $path, json_encode($body, JSON_THROW_ON_ERROR), $json);
};

$call($api, '/api/pages/top/load', ['initialSource' => "<Section>\n  <Heading level=\"1\">合成の祭</Heading>\n</Section>\n"]);
$call($api, '/api/pages/top/publish', ['revision' => 0]);
check(!str_contains((string) file_get_contents($siteDir . '/style.css'), '.wge-form'), 'a site with no form: style.css has none of the forms\' rules');
check((string) file_get_contents($siteDir . '/style.css') === $plain->stylesheet(), 'and is the stylesheet it had before forms');
check($db->query("SELECT 1 FROM sqlite_master WHERE name = 'form_messages'")->fetchColumn() === false, 'and its database has no table for messages');

$call($api, '/api/pages/contact/load', ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']]);
[$status] = $call($api, '/api/pages/contact/publish', ['revision' => 0]);
$html = (string) file_get_contents($siteDir . '/contact.html');
check($status === 200 && str_contains($html, '<form class="wge-form" method="post" action="https://cms.example.com/api/forms/contact/inquiry">'), 'a published page\'s form sends to the editor\'s address, with the page\'s id and the form\'s name');
check(str_contains($html, 'name="wge_trap" tabindex="-1" autocomplete="off"') && !str_contains($html, 'wge-form-closed') && !str_contains($html, 'disabled'), 'with the field for robots, and its button not disabled');
check(str_contains((string) file_get_contents($siteDir . '/style.css'), '.wge-form {'), 'style.css has the forms\' rules once a page has a form');
check(Forms::anyPublished($db), 'a published form is found');

// A form in the header never sends (its address is the page's).
$header = "<Form name=\"news\">\n  <Field type=\"email\" name=\"email\" label=\"お知らせ\" />\n  <Submit>登録</Submit>\n</Form>\n";
$call($api, '/api/pages/part-header/load', ['initialSource' => $header]);
$call($api, '/api/pages/part-header/publish', ['revision' => 0]);
$html = (string) file_get_contents($siteDir . '/contact.html');
check(str_contains($html, '<form class="wge-form" method="post">') && str_contains($html, '<p class="wge-form-closed">') && str_contains($html, 'action="https://cms.example.com/api/forms/contact/inquiry"'), 'the header\'s form is written as one that cannot be sent; the page\'s own still sends');
$call($api, '/api/pages/part-header/undo-publish', ['versionId' => 1, 'unpublish' => true]);

// A blog alone, and pages as they were before sites: the form's page is the post's or page's id.
$bDb = PageStore::openDatabase('sqlite::memory:');
$bForms = new Forms($bDb, $format, $plain, $tmp . '/blog', 'https://blog.example.com/', $editor, [$editor], null, $now);
$bApi = new Api($bDb, $tmp . '/blog', $format, $plain, $now, hosts: [$host], siteUrl: 'https://blog.example.com/', blog: new Blog('合成の日記', $format, $plain, 'https://blog.example.com/'), formAction: $bForms->actionFor(...));
$call($bApi, '/api/pages/p-1/load', ['initialSource' => $contact, 'meta' => ['title' => '連絡', 'date' => '2026-12-02']]);
$call($bApi, '/api/pages/p-1/publish', ['revision' => 0]);
check(str_contains((string) file_get_contents($tmp . '/blog/p-1/index.html'), 'action="https://cms.example.com/api/forms/p-1/inquiry"'), 'a blog\'s post sends with its own id');
$oDb = PageStore::openDatabase('sqlite::memory:');
$oApi = new Api($oDb, $tmp . '/old', $format, $plain, $now, hosts: [$host]);
$call($oApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($oApi, '/api/pages/top/publish', ['revision' => 0]);
$html = (string) file_get_contents($tmp . '/old/index.html');
check(str_contains($html, '<form class="wge-form" method="post">') && str_contains($html, '<button class="wge-button" type="submit" disabled="">') && str_contains($html, 'このフォームは、いまは送れません。') && !str_contains($html, 'action='), 'without a place to send (a front, no site address), a form says so and cannot be sent');

// ------------------------------------------------- part 2: publishing a page with a form (forms.md §2)

$accounts = new Accounts($db, $now, hashOptions: $cheap);
foreach (['admin', 'editor', 'writer'] as $role) {
    $accounts->addUser($role, $role, $pw[$role]);
}
$audit = $tmp . '/audit.jsonl';
$sa = new Standalone($accounts, $api, $db, $packages, $siteDir, [$editor], $audit, $now, copySamples: false, forms: $forms);
$jar = [];
$req = static function (string $method, string $target, ?array $body = null, ?string $as = null, array $headers = []) use ($sa, &$jar, $host, $editor): array {
    $h = $headers + ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => $editor, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($jar[$as])) {
        $h += ['cookie' => '__Host-wge-session=' . $jar[$as]];
    }
    [$status, $replyHeaders, $out] = $sa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), array_filter($h, static fn ($v) => $v !== null));
    if ($as !== null && preg_match('/^__Host-wge-session=([^;]*)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $jar[$as] = $m[1];
    }
    return [$status, $replyHeaders, str_starts_with($replyHeaders['Content-Type'] ?? '', 'application/json') ? json_decode($out, true) : $out];
};
foreach (['admin', 'editor', 'writer'] as $role) {
    $req('POST', '/api/login', ['name' => $role, 'password' => $pw[$role]], $role);
}
check(count($jar) === 3, 'three people signed in');

$problems = [
    'form-name-twice' => "<Form name=\"a\">\n  <Field type=\"text\" name=\"x\" label=\"x\" />\n  <Submit>送る</Submit>\n</Form>\n<Form name=\"a\">\n  <Field type=\"text\" name=\"y\" label=\"y\" />\n  <Submit>送る</Submit>\n</Form>\n",
    'field-name-twice' => "<Form name=\"a\">\n  <Field type=\"text\" name=\"x\" label=\"x\" />\n  <Field type=\"email\" name=\"x\" label=\"y\" />\n  <Submit>送る</Submit>\n</Form>\n",
    'no-fields' => "<Form name=\"a\">\n  <Text>何もない</Text>\n  <Submit>送る</Submit>\n</Form>\n",
    'no-submit' => "<Form name=\"a\">\n  <Field type=\"text\" name=\"x\" label=\"x\" />\n</Form>\n",
    'no-label' => "<Form name=\"a\">\n  <Field type=\"text\" name=\"x\" label=\" 　\" />\n  <Submit>送る</Submit>\n</Form>\n",
    'no-choices' => "<Form name=\"a\">\n  <Field type=\"select\" name=\"x\" label=\"x\" />\n  <Submit>送る</Submit>\n</Form>\n",
    'too-many-forms' => implode('', array_map(static fn (int $i): string => "<Form name=\"f{$i}\">\n  <Field type=\"text\" name=\"x\" label=\"x\" />\n  <Submit>送る</Submit>\n</Form>\n", range(1, 6))),
    'too-many-fields' => "<Form name=\"a\">\n" . implode('', array_map(static fn (int $i): string => "  <Field type=\"text\" name=\"f{$i}\" label=\"x\" />\n", range(1, 31))) . "  <Submit>送る</Submit>\n</Form>\n",
];
foreach ($problems as $problem => $source) {
    $id = 'bad-' . $problem;
    $req('POST', "/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $problem, 'path' => $id . '.html']], 'editor');
    [$status, , $body] = $req('POST', "/api/pages/{$id}/publish", ['revision' => 0], 'editor');
    check($status === 422 && $body['reason'] === 'form-invalid' && $body['problem'] === $problem && is_string($body['message']) && $body['message'] !== '' && !is_file($siteDir . "/{$id}.html"), "a page is not published: {$problem} ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
$req('POST', '/api/pages/part-footer/load', ['initialSource' => $header], 'editor');
[$status, , $body] = $req('POST', '/api/pages/part-footer/publish', ['revision' => 0], 'editor');
check($status === 422 && $body['problem'] === 'form-in-part', 'nor a footer with a form (its address would be every page\'s)');
// Nor set to be published at a time (operations.md §2): cron publishes it without coming through the check.
[$status, , $body] = $req('POST', '/api/pages/bad-no-label/schedule', ['revision' => 0, 'at' => '2030-01-01T10:00'], 'editor');
check($status === 422 && ($body['problem'] ?? null) === 'no-label', "nor set to be published at a time ({$status})");
[$status] = $req('POST', '/api/pages/bad-no-label/publish', ['revision' => 7], 'editor');
check($status === 409, 'a revision that is not the draft\'s is left to Api, which refuses it');
[$status, , $body] = $req('POST', '/api/pages/bad-no-fields/publish', ['revision' => 0], 'writer');
check($status === 403 && $body['need'] === 'publish', 'a writer is refused at the gate first');

// Publishing (again) writes the pages a form answers with, in the ledger of the site's files.
[$status] = $req('POST', '/api/pages/contact/publish', ['revision' => 0], 'editor');
check($status === 200, 'the contact page is published through the entry');
foreach (Forms::RESULTS as $name) {
    $file = $siteDir . '/_wge/forms/' . $name . '.html';
    $page = is_file($file) ? (string) file_get_contents($file) : '';
    check(str_contains($page, '<html lang="ja">') && str_contains($page, 'href="../../style.css"') && str_contains($page, '<a class="wge-button wge-variant-secondary" href="../../">トップページへ</a>'), "the page {$name} is written, in the site's look, with the way to the top");
}
check(str_contains((string) file_get_contents($siteDir . '/_wge/forms/error-invalid.html'), '<title>送れませんでした</title>') && str_contains((string) file_get_contents($siteDir . '/_wge/forms/sent.html'), '<h1 class="wge-heading">送りました</h1>'), 'each says what happened');
check(str_contains((string) file_get_contents($siteDir . '/_wge/forms/error-busy.html'), '「戻る」'), 'and how to go back to the form without losing what was typed');
check((int) $db->query("SELECT COUNT(*) FROM site_files WHERE path LIKE '_wge/forms/%' AND page = ''")->fetchColumn() === count(Forms::RESULTS), 'they are in the ledger as WGE\'s own files');
$sitemapless = $db->query("SELECT COUNT(*) FROM site_files WHERE page != '' AND path LIKE '_wge/%'")->fetchColumn();
check((int) $sitemapless === 0, 'and are no page\'s (not in the sitemap, not rewritten as pages)');

// ------------------------------------------------- part 3: a message from the published site (forms.md §3)

$send = static function (array $fields, array $headers = [], string $form = 'inquiry', string $page = 'contact', ?string $raw = null) use ($sa, $host): array {
    $h = $headers + ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com'];
    [$status, $replyHeaders, $out] = $sa->handle('POST', "/api/forms/{$page}/{$form}", $raw ?? http_build_query($fields, '', '&', PHP_QUERY_RFC1738), array_filter($h, static fn ($v) => $v !== null));
    return [$status, $replyHeaders['Location'] ?? '', $replyHeaders];
};
$good = ['wge_trap' => '', 'name' => '合成 太郎', 'email' => 'taro@example.com', 'tel' => '', 'kind' => '見学', 'message' => "1 行目\r\n2 行目", 'agree' => 'on'];
$count = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM form_messages')->fetchColumn();
$sent = 'https://example.com/_wge/forms/sent.html';
$error = static fn (string $why): string => "https://example.com/_wge/forms/error-{$why}.html";

[$status, $location, $headers] = $send($good, ['cookie' => '__Host-wge-session=' . $jar['admin']]);
check($status === 303 && $location === $sent, "a message is taken: 303 to the site's page that says so ({$status} {$location})");
check(!isset($headers['Set-Cookie']) && $headers['Cache-Control'] === 'no-store, private', 'no cookie is set (a signed-in person\'s is not even read), and the answer is never kept by a cache');
$row = $db->query('SELECT page, form, at, fields, read_at FROM form_messages')->fetch(PDO::FETCH_ASSOC);
$kept = json_decode((string) $row['fields'], true);
check($row['page'] === 'contact' && $row['form'] === 'inquiry' && (int) $row['at'] === $clock && $row['read_at'] === null, 'it is kept with its page, its form and its time, unread');
check(array_column($kept, 'name') === ['name', 'email', 'tel', 'kind', 'message', 'agree'] && $kept[0]['label'] === 'お名前' && $kept[4]['value'] === "1 行目\n2 行目" && $kept[5]['value'] === 'on' && !in_array('wge_trap', array_column($kept, 'name'), true), 'each field with its label, in the form\'s order; lines end in LF; the robots\' field is not kept');
check(!is_file($audit) || !str_contains((string) file_get_contents($audit), '/api/forms/'), 'nothing of it goes to the record of changes');

$refusals = [
    'sent as JSON' => [$good, ['content-type' => 'application/json']],
    'from another site' => [$good, ['origin' => 'https://evil.example']],
    'from a sandboxed frame (Origin: null)' => [$good, ['origin' => 'null']],
    'from another site, said by Referer only' => [$good, ['origin' => null, 'referer' => 'https://evil.example/form.html']],
    'a Referer with the site\'s name before an @' => [$good, ['origin' => null, 'referer' => 'https://example.com@evil.example/form.html']],
    'from the site over http' => [$good, ['origin' => 'http://example.com']],
    'from the site on another port' => [$good, ['origin' => 'https://example.com:8443']],
    'sent as multipart/form-data (a file)' => [$good, ['content-type' => 'multipart/form-data; boundary=x']],
    'sent as text/plain' => [$good, ['content-type' => 'text/plain']],
];
foreach ($refusals as $what => [$fields, $h]) {
    [$status, $location] = $send($fields, $h);
    check($status === 303 && $location === $error('refused'), "{$what}: refused ({$location})");
}
// Each in a window of its own: a form takes 3 in one (below).
$clock += 600_001;
[, $location] = $send($good, ['origin' => null]);
check($location === $sent, 'without Origin nor Referer (an old browser, or a robot): taken');
$clock += 600_001;
[, $location] = $send($good, ['origin' => null, 'referer' => 'https://example.com/contact.html']);
check($location === $sent, 'with the site\'s page as Referer: taken');
$clock += 600_001;
[, $location] = $send($good, ['origin' => $editor]);
check($location === $sent, 'from the editor\'s own origin (a site in the same origin): taken');
[, $location] = $send([], [], 'inquiry', 'contact', str_repeat('a', Forms::MAX_BODY + 1));
check($location === $error('refused'), 'a body over ' . Forms::MAX_BODY . ' bytes is refused');
check($count() === 4, 'four kept so far');

$clock += 600_001;
$invalid = [
    'a required field left empty' => ['name' => ' 　'] + $good,
    'a required check box left' => array_diff_key($good, ['agree' => 1]),
    'a check box with another value' => ['agree' => 'yes'] + $good,
    'an e-mail address without @' => ['email' => 'taro.example.com'] + $good,
    'an e-mail address with a space' => ['email' => 'taro @example.com'] + $good,
    'a choice the form does not have' => ['kind' => '見学会'] + $good,
    'a line break in a one-line field' => ['name' => "合成\n太郎"] + $good,
    'a control character' => ['message' => "a\x01b"] + $good,
    'a name longer than its maxlength' => ['name' => str_repeat('あ', 201)] + $good,
    'a message longer than its maxlength' => ['message' => str_repeat('x', 4001)] + $good,
];
foreach ($invalid as $what => $fields) {
    [, $location] = $send($fields);
    check($location === $error('invalid'), "{$what}: refused as invalid ({$location})");
}
[, $location] = $send([], [], 'inquiry', 'contact', 'name=a&name=b&email=a%40example.com&message=x&agree=on');
check($location === $error('invalid'), 'a name sent twice');
[, $location] = $send([], [], 'inquiry', 'contact', 'name=%FF&email=a%40example.com&message=x&agree=on');
check($location === $error('invalid'), 'bytes that are not UTF-8');
[, $location] = $send(['message' => str_repeat("あ\r\n", 2000)] + $good);
check($location === $sent, 'a message of 4,000 characters counted as maxlength counts them (a line end is one)');
[, $location] = $send(['message' => str_repeat('a', 4000), 'name' => str_repeat('b', 200), 'tel' => str_repeat('1', 30)] + $good);
check($location === $sent, 'every field at its longest');
[, $location] = $send(['email' => "a.b+c!#\$%&'*/=?^_`{|}~-@sub.example.com", 'tel' => '０３－１２３４ (内線) ', 'kind' => ''] + $good);
check($location === $sent, 'what a browser takes as an e-mail address, a telephone number as typed, and no choice where none is needed');
check($count() === 7, 'only those three kept in this window');

$clock += 600_001;
[, $location] = $send(['message' => 'https://a.example http://b.example www.c.example HTTPS://d.example'] + $good);
check($location === $error('links'), 'four addresses in a message: refused');
[, $location] = $send(['message' => 'https://a.example http://b.example www.c.example'] + $good);
check($location === $sent, 'three are taken');
$before = $count();
[, $location] = $send(['wge_trap' => 'https://spam.example'] + $good);
check($location === $sent && $count() === $before, 'the field for robots filled in: answered as sent, kept nowhere');
foreach (['a field the form does not have' => ['extra' => 'x'] + $good] as $what => $fields) {
    [, $location] = $send($fields);
    check($location === $error('changed'), "{$what}: the page was opened before the form changed ({$location})");
}
foreach ([['inquiry', 'nopage'], ['other', 'contact'], ['news', 'part-header'], ['a', 'bad-no-label']] as [$form, $page]) {
    [$status, $location] = $send($good, [], $form, $page);
    check($status === 303 && $location === $error('changed'), "a form that is not on a published page ({$page}/{$form}): changed");
}
[$status, $location] = $send($good, [], 'Inquiry');
check($status === 403 && $location === '', 'a form\'s name not as the schema writes it is no way in');
[$status] = $sa->handle('GET', '/api/forms/contact/inquiry', '', ['host' => $host]);
check($status === 403, 'nor is GET');
[$status] = $sa->handle('POST', '/api/forms/contact/inquiry', http_build_query($good), ['host' => 'evil.example', 'content-type' => 'application/x-www-form-urlencoded']);
check($status === 403, 'nor another Host (DNS rebinding)');

// The limits (here 3 for a form, 5 for all, 8 kept; forms.md §4).
$clock += 600_001;
$req('POST', '/api/pages/second/load', ['initialSource' => "<Form name=\"other\">\n  <Field type=\"text\" name=\"name\" label=\"名\" />\n  <Submit>送る</Submit>\n</Form>\n", 'meta' => ['title' => '2', 'path' => 'second.html']], 'editor');
$req('POST', '/api/pages/second/publish', ['revision' => 0], 'editor');
$results = [];
for ($i = 0; $i < 4; $i++) {
    $results[] = $send($good)[1];
}
check($results === [$sent, $sent, $sent, $error('busy')], 'a form takes 3 in its window, then says it is busy: ' . json_encode($results));
$results = [];
for ($i = 0; $i < 3; $i++) {
    $results[] = $send(['name' => 'x'], [], 'other', 'second')[1];
}
check($results === [$sent, $sent, $error('busy')], 'all forms together take 5: the other form takes the 2 left');
$clock += 600_001;
$total = $count();
$results = [];
for ($i = 0; $i < 3; $i++) {
    $results[] = $send(['name' => 'x'], [], 'other', 'second')[1];
}
check($total === 13 && $results === [$sent, $error('busy'), $error('busy')] && $count() === 14, 'at 14 kept, nothing more is taken, whatever the window');
check((int) $db->query('SELECT MIN(at) FROM form_messages')->fetchColumn() === 1_000_000_000_000, 'and the oldest is not pushed out by new ones');

// ------------------------------------------------- part 4: the messages in the editor (forms.md §7)

[$status, , $body] = $req('GET', '/api/inquiries', null, 'writer');
check($status === 403 && $body['need'] === 'publish', 'a writer may not read them (personal data)');
[$status] = $req('GET', '/api/inquiries');
check($status === 401, 'nor anyone not signed in');
[$status, , $body] = $req('GET', '/api/inquiries', null, 'editor');
check($status === 200 && count($body['inquiries']) === 14 && $body['unread'] === 14 && $body['kept'] === 14 && $body['limit'] === 14, 'an editor lists them, with how many are unread and kept, and the limit');
$first = $body['inquiries'][array_key_last($body['inquiries'])];
check($first['page'] === 'contact' && $first['pageTitle'] === 'お問い合わせ' && $first['form'] === 'inquiry' && $first['who'] === '合成 太郎' && $first['summary'] === '1 行目 2 行目' && $first['read'] === false && !isset($first['fields']), 'the oldest last, with its page\'s title, who and the first lines');
check($body['inquiries'][0]['at'] >= $body['inquiries'][1]['at'], 'the newest first');
[$status, , $one] = $req('GET', '/api/inquiries/' . $first['id'], null, 'admin');
check($status === 200 && count($one['inquiry']['fields']) === 6 && $one['inquiry']['fields'][1] === ['name' => 'email', 'label' => 'メールアドレス', 'type' => 'email', 'value' => 'taro@example.com'], 'one with every field');
[$status, , $body] = $req('POST', '/api/inquiries/' . $first['id'] . '/read', ['read' => true], 'editor');
check($status === 200 && $body['read'] === true && $body['unread'] === 13, 'marked as read');
[, , $body] = $req('GET', '/api/inquiries', null, 'editor');
check($body['unread'] === 13 && end($body['inquiries'])['read'] === true, 'and listed so');
[$status, , $body] = $req('POST', '/api/inquiries/' . $first['id'] . '/read', ['read' => false], 'editor');
check($status === 200 && $body['unread'] === 14, 'and unread again');
[$status] = $req('POST', '/api/inquiries/' . $first['id'] . '/read', ['read' => 'yes'], 'editor');
check($status === 400, 'read is true or false');
[$status] = $req('POST', '/api/inquiries/' . $first['id'] . '/read', ['read' => true], 'writer');
check($status === 403, 'a writer may not change it');
[$status, , $body] = $req('POST', '/api/inquiries/' . $first['id'] . '/delete', [], 'editor');
check($status === 200 && $body['kept'] === 13 && $req('GET', '/api/inquiries/' . $first['id'], null, 'editor')[0] === 404, 'deleted, it is gone');
check((int) $db->query('SELECT COUNT(*) FROM form_messages WHERE id = ' . (int) $first['id'])->fetchColumn() === 0, 'from the database too');
[, $location] = $send(['name' => 'y'], [], 'other', 'second');
check($location === $sent, 'with one deleted, one more is taken');
[$status] = $req('GET', '/api/inquiries/99999', null, 'editor');
[$status2] = $req('POST', '/api/inquiries/99999/delete', [], 'editor');
check($status === 404 && $status2 === 404, 'one that is not there: 404');
[$status] = $req('POST', '/api/inquiries/1/read', ['read' => true], 'editor', ['x-wge-request' => '']);
check($status === 403, 'changes to them need the editor\'s header (CSRF), as every other change');
check(str_contains((string) file_get_contents($audit), '/api/inquiries/' . $first['id'] . '/delete'), 'deleting one is in the record of changes, as every change by someone signed in');
[, , $listed] = $req('GET', '/api/inquiries', null, 'editor');
[$status, , $body] = $req('GET', '/api/inquiries/count', null, 'editor');
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'unread' => $listed['unread'], 'kept' => $listed['kept'], 'limit' => $listed['limit']], 'how many only (the list of pages asks this), as the list says');
[$status] = $req('GET', '/api/inquiries/count', null, 'writer');
check($status === 403, 'a writer may not ask how many either');
$ids = array_column($listed['inquiries'], 'id');
check($forms->manage('GET', '/api/inquiries/' . $ids[0] . '/delete', null)[0] === 405 && $req('GET', '/api/inquiries/' . $ids[0], null, 'editor')[0] === 200, 'deleting one is a POST only; any other way does nothing (405)');
$bad = [];
$shapes = [['ids' => []], ['ids' => ['1']], ['ids' => [0]], ['ids' => [1.5]], ['ids' => 1], ['all' => 'yes'], ['all' => false], [], ['ids' => range(1, Forms::MAX_DELETE + 1)],
    ['all' => true, 'upTo' => 0], ['all' => true, 'upTo' => '9'], ['all' => true, 'ids' => [$ids[0]]], ['ids' => [$ids[0]], 'upTo' => 9], ['ids' => [$ids[0]], 'all' => false]];
foreach ($shapes as $input) {
    $bad[] = $req('POST', '/api/inquiries/delete', $input, 'editor')[0];
}
check($bad === array_fill(0, count($shapes), 400) && $req('GET', '/api/inquiries/count', null, 'editor')[2]['kept'] === $listed['kept'], 'many at once: numbers (1 to ' . Forms::MAX_DELETE . ' of them), or all: true; nothing else, and nothing is deleted');
[$status] = $req('POST', '/api/inquiries/delete', ['ids' => [$ids[0]]], 'writer');
[$status2] = $req('POST', '/api/inquiries/delete', ['all' => true], 'editor', ['x-wge-request' => '']);
check($status === 403 && $status2 === 403, 'a writer may not delete them, nor a request without the editor\'s header');
[$status, , $body] = $req('POST', '/api/inquiries/delete', ['ids' => [$ids[0], $ids[1], 99999]], 'editor');
check($status === 200 && $body['deleted'] === 2 && $body['kept'] === $listed['kept'] - 2 && $req('GET', '/api/inquiries/' . $ids[1], null, 'editor')[0] === 404 && $req('GET', '/api/inquiries/' . $ids[2], null, 'editor')[0] === 200, 'the ones named are deleted; one not there is passed over');
// One more comes after the list was read: "all" up to the newest the list showed leaves it.
$clock += 600_001;
[, $location] = $send(['name' => 'late'], [], 'other', 'second');
[$status, , $body] = $req('POST', '/api/inquiries/delete', ['all' => true, 'upTo' => max($ids)], 'editor');
$left = $req('GET', '/api/inquiries', null, 'editor')[2]['inquiries'];
check($location === $sent && $status === 200 && $body === ['wge' => 1, 'ok' => true, 'deleted' => $listed['kept'] - 2, 'unread' => 1, 'kept' => 1] && count($left) === 1 && $left[0]['id'] > max($ids), 'all at once, read or not, up to the newest the list showed: one that came later is left');
[$status, , $body] = $req('POST', '/api/inquiries/delete', ['all' => true], 'editor');
check($status === 200 && $body === ['wge' => 1, 'ok' => true, 'deleted' => 1, 'unread' => 0, 'kept' => 0] && $req('GET', '/api/inquiries', null, 'editor')[2]['inquiries'] === [], 'all, without a number: every one');
check((int) $db->query('SELECT COUNT(*) FROM form_messages')->fetchColumn() === 0 && str_contains((string) file_get_contents($audit), '/api/inquiries/delete'), 'gone from the database, and in the record of changes');
[, $location] = $send(['name' => 'z'], [], 'other', 'second');
check($location === $sent, 'and the form takes messages again');
[$status, , $body] = $req('GET', '/api/ping', null, 'editor');
check($status === 200 && !isset($body['forms']) && !isset($body['inquiries']), 'ping says nothing new: the editor knows forms are sent from "account" and "siteUrl"');

// Without forms (no site address), the list is not there, and a form's way in is refused.
$nDb = PageStore::openDatabase('sqlite::memory:');
$nAccounts = new Accounts($nDb, $now, hashOptions: $cheap);
$nAccounts->addUser('editor', 'editor', $pw['editor']);
$nSa = new Standalone($nAccounts, new Api($nDb, $tmp . '/none', $format, $plain, $now, hosts: [$host]), $nDb, $packages, $tmp . '/none', [$editor], null, $now);
[, $h] = $nSa->handle('POST', '/api/login', json_encode(['name' => 'editor', 'password' => $pw['editor']]), ['host' => $host, 'x-wge-request' => '1', 'content-type' => 'application/json']);
preg_match('/^__Host-wge-session=([^;]*)/', $h['Set-Cookie'], $m);
[$status] = $nSa->handle('GET', '/api/inquiries', '', ['host' => $host, 'cookie' => '__Host-wge-session=' . $m[1]]);
[$formStatus] = $nSa->handle('POST', '/api/forms/contact/inquiry', http_build_query($good), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded']);
check($status === 404 && $formStatus === 403, 'without forms: no list (404), and no form\'s way in (403)');

// ------------------------------------------------- part 5: a site in two languages (i18n.md)

$lDb = PageStore::openDatabase('sqlite::memory:');
$lSite = new Site('合成の祭', $schema, Site::parseLangs('ja,en'));
$lForms = new Forms($lDb, $format, $plain, $tmp . '/langs', 'https://example.com/site/', $editor, [$editor], ['ja', 'en'], $now);
$lApi = new Api($lDb, $tmp . '/langs', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/site/', site: $lSite, formAction: $lForms->actionFor(...));
$call($lApi, '/api/pages/contact/load', ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']]);
$call($lApi, '/api/pages/contact/publish', ['revision' => 0]);
$call($lApi, '/api/pages/contact-en/load', ['initialSource' => str_replace('お名前', 'Name', $contact), 'meta' => ['title' => 'Contact', 'path' => 'en/contact.html', 'lang' => 'en', 'of' => 'contact']]);
[$status] = $call($lApi, '/api/pages/contact-en/publish', ['revision' => 0]);
$en = (string) file_get_contents($tmp . '/langs/en/contact.html');
check($status === 200 && str_contains($en, 'action="https://cms.example.com/api/forms/contact-en/inquiry"') && str_contains($en, 'Name <span class="wge-field-required">Required</span>') && str_contains($en, 'Leave this empty'), 'an English page\'s form: its own address and English words');
$lForms->writePages();
check(str_contains((string) file_get_contents($tmp . '/langs/_wge/forms/en/sent.html'), '<html lang="en">') && str_contains((string) file_get_contents($tmp . '/langs/_wge/forms/en/sent.html'), 'href="../../../style.css"') && str_contains((string) file_get_contents($tmp . '/langs/_wge/forms/sent.html'), '<html lang="ja">'), 'the pages a form answers with, in each language');
$lSa = new Standalone(new Accounts($lDb, $now, hashOptions: $cheap), $lApi, $lDb, $packages, $tmp . '/langs', [$editor], null, $now, forms: $lForms);
$post = static fn (string $page) => $lSa->handle('POST', "/api/forms/{$page}/inquiry", http_build_query($good), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
check($post('contact-en')[1]['Location'] === 'https://example.com/site/_wge/forms/en/sent.html' && $post('contact')[1]['Location'] === 'https://example.com/site/_wge/forms/sent.html', 'the answer is in the page\'s language, under the site\'s address (a folder of its host)');

// A file there that WGE did not write is never replaced.
$xDir = $tmp . '/occupied';
mkdir($xDir . '/_wge/forms', 0775, true);
file_put_contents($xDir . '/_wge/forms/sent.html', 'the site\'s own');
$xDb = PageStore::openDatabase('sqlite::memory:');
$xForms = new Forms($xDb, $format, $plain, $xDir, 'https://example.com/', $editor, [$editor], null, $now);
$xApi = new Api($xDb, $xDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $xForms->actionFor(...));
$call($xApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($xApi, '/api/pages/top/publish', ['revision' => 0]);
$xForms->writePages();
check(file_get_contents($xDir . '/_wge/forms/sent.html') === 'the site\'s own' && is_file($xDir . '/_wge/forms/error-busy.html'), 'a page of the site\'s own where "sent" goes is left as it is; the others are written');

// ------------------------------------------------- part 6: the longest a browser sends, and pages published another way

$gDb = PageStore::openDatabase('sqlite::memory:');
$gDir = $tmp . '/long';
$gForms = new Forms($gDb, $format, $plain, $gDir, 'https://example.com/', $editor, [$editor], null, $now);
$gApi = new Api($gDb, $gDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $gForms->actionFor(...));
$gAccounts = new Accounts($gDb, $now, hashOptions: $cheap);
$gAccounts->addUser('editor', 'editor', $pw['editor']);
$gSa = new Standalone($gAccounts, $gApi, $gDb, $packages, $gDir, [$editor], null, $now, copySamples: false, forms: $gForms);
[, $h] = $gSa->handle('POST', '/api/login', json_encode(['name' => 'editor', 'password' => $pw['editor']]), ['host' => $host, 'x-wge-request' => '1', 'content-type' => 'application/json']);
preg_match('/^__Host-wge-session=([^;]*)/', $h['Set-Cookie'], $m);
$gCall = static fn (string $path, array $body): array => $gSa->handle('POST', $path, json_encode($body), ['host' => $host, 'x-wge-request' => '1', 'content-type' => 'application/json', 'cookie' => '__Host-wge-session=' . $m[1]]);
$areas = static fn (int $n): string => "<Form name=\"long\">\n  <Field type=\"text\" name=\"name\" label=\"名\" />\n" . implode('', array_map(static fn (int $i): string => "  <Field type=\"textarea\" name=\"t{$i}\" label=\"内容 {$i}\" />\n", range(1, $n))) . "  <Submit>送る</Submit>\n</Form>\n";
$gCall('/api/pages/two/load', ['initialSource' => $areas(2), 'meta' => ['title' => '2', 'path' => 'two.html']]);
[$status] = $gCall('/api/pages/two/publish', ['revision' => 0]);
$gCall('/api/pages/three/load', ['initialSource' => $areas(3), 'meta' => ['title' => '3', 'path' => 'three.html']]);
[$threeStatus, , $threeBody] = $gCall('/api/pages/three/publish', ['revision' => 0]);
check($status === 200 && $threeStatus === 422 && json_decode($threeBody, true)['problem'] === 'too-long', 'a form whose fields take more than ' . Forms::MAX_TOTAL . ' characters together (3 multi-line fields) is not published; 2 are');
$gSend = static fn (string $page, array $fields) => $gSa->handle('POST', "/api/forms/{$page}/long", http_build_query($fields), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com'])[1]['Location'];
$full = ['name' => str_repeat('名', 200), 't1' => str_repeat("あ\r\n", 1999) . 'あい', 't2' => str_repeat('あ', 4000)];
check(strlen(http_build_query($full)) > 65_536 && $gSend('two', $full) === 'https://example.com/_wge/forms/sent.html', 'the longest a browser lets one type in it, in Japanese (' . strlen(http_build_query($full)) . ' bytes): taken');
// Published by another way than the editor's (Api alone, as a schedule might): the answer's pages
// are not there yet, and come with the first message; its forms are not checked, so the total is.
removeTree($gDir . '/_wge');
$gApi->handle('POST', '/api/pages/three/publish', json_encode(['revision' => 0]), $json);
check(!is_file($gDir . '/_wge/forms/sent.html'), 'published through Api alone, there are no answer pages yet');
check($gSend('nowhere', ['name' => 'a']) === 'https://example.com/_wge/forms/error-changed.html' && !is_file($gDir . '/_wge/forms/sent.html') && !is_file($gDir . '/_wge/forms/error-changed.html'), 'a form that is not published writes nothing (the answer\'s pages wait for a published one)');
$three = ['name' => 'a', 't1' => str_repeat('a', 4000), 't2' => str_repeat('b', 4000), 't3' => str_repeat('c', 2001)];
check($gSend('three', $three) === 'https://example.com/_wge/forms/error-invalid.html' && is_file($gDir . '/_wge/forms/error-invalid.html'), 'a message over ' . Forms::MAX_TOTAL . ' characters in all is refused; the answer\'s pages were written for it');
check($gSend('three', ['t3' => str_repeat('c', 1999)] + $three) === 'https://example.com/_wge/forms/sent.html', 'at ' . Forms::MAX_TOTAL . ', taken');
// The database refusing to write (busy, or the disk full): the page that says to try later, and a
// fixed line in the log, without what was typed.
$errors = $tmp . '/php-errors.log';
$logWas = ini_set('error_log', $errors);
$gDb->exec('PRAGMA query_only = ON');
$busy = $gSend('two', ['name' => 'typed-name-7341', 't1' => 'typed-text-7341', 't2' => '']);
$gDb->exec('PRAGMA query_only = OFF');
ini_set('error_log', $logWas === false ? '' : $logWas);
$logged = is_file($errors) ? (string) file_get_contents($errors) : '';
check($busy === 'https://example.com/_wge/forms/error-busy.html' && str_contains($logged, 'wge: a contact form could not take a message') && !str_contains($logged, '7341'), 'the database not writing: "try later", and the log says so without what was typed');

// ------------------------------------------------- part 7: behind a front (Api's noForms, forms.md §8)
// Nothing takes what a form sends there: a source with a form is neither saved nor published, by any
// way in (a page made, a draft, a publish, with a request, at a set time, by cron); a page published
// with one before is written again as before, as a form that cannot send.

require_once __DIR__ . '/Schedules.php';
require_once __DIR__ . '/SvcAuth.php';

$fDb = PageStore::openDatabase('sqlite::memory:');
$fDir = $tmp . '/front';
$fApi = new Api($fDb, $fDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), schedules: new Schedules($fDb), noForms: true);
// The same site without it, as the database was before this change (and as router.php still is).
$fBefore = new Api($fDb, $fDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), schedules: new Schedules($fDb));
$fPage = "<Section>\n  <Heading level=\"1\">合成の連絡</Heading>\n</Section>\n";
$fRevision = static fn (string $id): ?int => ($r = $fDb->query("SELECT draft_revision FROM pages WHERE id = '{$id}'")->fetchColumn()) === false ? null : (int) $r;
$closed = static fn (array $r, string $words): bool => $r[0] === 422 && ($r[1]['reason'] ?? '') === 'form-closed' && str_contains($r[1]['message'] ?? '', 'お問い合わせフォーム') && str_contains($r[1]['message'], $words);

check($closed($call($fApi, '/api/pages/c1/load', ['initialSource' => $contact, 'meta' => ['title' => '連絡', 'path' => 'c1.html']]), '保存') && $fRevision('c1') === null, 'behind a front, a new page with a contact form is not made (422 form-closed, with the words to show)');
check($call($fApi, '/api/pages/c1/load', ['initialSource' => $fPage, 'meta' => ['title' => '連絡', 'path' => 'c1.html']])[0] === 200, 'without one, it is made');
check($closed($call($fApi, '/api/pages/c1/draft', ['source' => $contact, 'baseRevision' => 0]), '保存') && $fRevision('c1') === 0, 'a draft with a contact form is not saved');
$bare = "<Section>\n  <Form name=\"x\">\n    <Field type=\"text\" name=\"a\" label=\"a\" />\n    <Submit>送る</Submit>\n  </Form>\n</Section>\n";
check($closed($call($fApi, '/api/pages/c1/draft', ['source' => $bare, 'baseRevision' => 0]), '保存'), 'nor one with a bare form');
check($closed($call($fApi, '/api/pages/c1/draft', ['source' => "<Section>\n  <Form name=\"x\">\n    <Text>準備中です。</Text>\n  </Form>\n</Section>\n", 'baseRevision' => 0]), '保存'), 'nor one with a form of no field and no button');
[$status, $reply] = $call($fApi, '/api/pages/c1/draft', ['source' => str_replace('合成の連絡', '合成の連絡（直した）', $fPage), 'baseRevision' => 0]);
check($status === 200 && $reply['revision'] === 1, 'a draft without one is saved');
check($call($fApi, '/api/pages/c1/draft', ['source' => "<Section>\n  <!-- <Form name=\"x\"> は置かない -->\n  <Text>&lt;Form name=\"x\"&gt; と書いた文</Text>\n</Section>\n", 'baseRevision' => 1])[0] === 200, 'a comment and words that only read like a form are saved');

// Made with a form before: it opens as it is (to take the form out), and is not published by any way.
$call($fBefore, '/api/pages/c2/load', ['initialSource' => $contact, 'meta' => ['title' => '連絡 2', 'path' => 'c2.html']]);
[$status, $reply] = $call($fApi, '/api/pages/c2/load', ['initialSource' => '']);
check($status === 200 && $reply['draft']['source'] === $contact, 'a page made with a form before opens as it is');
check($closed($call($fApi, '/api/pages/c2/publish', ['revision' => 0]), '公開') && !is_file($fDir . '/c2.html') && $fDb->query("SELECT published FROM pages WHERE id = 'c2'")->fetchColumn() === null, 'its draft is not published, and nothing is written');
check($call($fApi, '/api/pages/c2/publish', ['revision' => 7])[1]['reason'] === 'stale', 'a publish of another revision answers as before');
$fAt = (new Schedules($fDb))->local($clock + 7_200_000);
check($closed($call($fApi, '/api/pages/c2/schedule', ['revision' => 0, 'at' => $fAt]), '公開') && !Schedules::has($fDb, 'c2'), 'nor set to be published at a time');
[$status, $reply] = $call($fApi, '/api/pages/c2/request', ['revision' => 0, 'note' => '']);
check($status === 200 && is_int($reply['review']['id'] ?? null), 'asking for it to be published is taken (the publish is what is refused)');
check($closed($call($fApi, '/api/pages/c2/publish', ['request' => $reply['review']['id'], 'revision' => 0]), '公開') && $fDb->query("SELECT state FROM review_requests WHERE page = 'c2'")->fetchColumn() === 'open', 'nor published with the request, which stays open');
// A schedule made before: cron (and ping) leave it failed, unpublished.
check($call($fBefore, '/api/pages/c2/schedule', ['revision' => 0, 'at' => $fAt])[0] === 200, 'a schedule of it made before');
$clock += 3 * 3_600_000;
$fDone = $fApi->publishDue(5);
$clock -= 3 * 3_600_000;
check(($fDone[0]['reason'] ?? '') === 'form-closed' && $fDb->query("SELECT published FROM pages WHERE id = 'c2'")->fetchColumn() === null && $fDb->query("SELECT failed FROM schedules WHERE page = 'c2'")->fetchColumn() === 'form-closed', 'is not published at its time (form-closed)');
// Published with a form before: written again as before, as a form that cannot send.
check($call($fBefore, '/api/pages/c2/publish', ['revision' => 0])[0] === 200, 'published with a form before (without noForms)');
unlink($fDir . '/c2.html');
$fIds = $fApi->rebuildSite();
$html = (string) @file_get_contents($fDir . '/c2.html');
check(in_array('c2', $fIds, true) && str_contains($html, '<p class="wge-form-closed">') && str_contains($html, 'type="submit" disabled=""') && !str_contains($html, 'action='), 'written again (--rebuild) as a form that cannot send');
check($call($fApi, '/api/pages/c2/undo-publish', ['versionId' => (int) $fDb->query("SELECT published FROM pages WHERE id = 'c2'")->fetchColumn(), 'unpublish' => true])[0] === 200 && !is_file($fDir . '/c2.html'), 'and taken back as before');
// Without noForms nothing changes: the same draft is saved and published (as router.php does, and a
// standalone site, which checks its forms itself, part 2).
check($call($fBefore, '/api/pages/c1/draft', ['source' => $contact, 'baseRevision' => 2])[0] === 200 && $call($fBefore, '/api/pages/c1/publish', ['revision' => 3])[0] === 200, 'without noForms, a form is saved and published as before');

// trusted-front.php turns it on, and --rebuild still writes a page published with a form before.
$eData = $tmp . '/entry';
mkdir($eData, 0775, true);
$eKey = random_bytes(32);
file_put_contents($eData . '/svc.key', bin2hex($eKey));
$eDb = PageStore::openDatabase('sqlite:' . $eData . '/wge.sqlite');
$eApi = new Api($eDb, $eData . '/site', $format, $plain, $now);
$call($eApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($eApi, '/api/pages/top/publish', ['revision' => 0]);
$eDb = null;
$eApi = null;
unlink($eData . '/site/index.html');
$eEnv = ['WGE_SVC_KEY_FILE' => $eData . '/svc.key', 'WGE_SVC_CLIENT' => 'test-front', 'WGE_DATA' => $eData] + array_diff_key(getenv(), ['WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1]);
$proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', __DIR__ . '/trusted-front.php', '--rebuild'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $eEnv);
fclose($pipes[0]);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
$code = proc_close($proc);
$html = (string) @file_get_contents($eData . '/site/index.html');
check($code === 0 && str_contains($html, '<p class="wge-form-closed">') && !str_contains($html, 'action='), "trusted-front.php --rebuild writes a page published with a form as one that cannot send ({$code} {$out} {$err})");
// Over HTTP, signed as a front signs (server.md §6): a draft with a form is refused, one without saved.
$port = random_int(20000, 59999);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/trusted-front.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $eEnv);
for ($i = 0; $i < 100 && ($sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)) === false; $i++) {
    usleep(50_000);
}
if ($sock !== false) {
    fclose($sock);
}
$ask = static function (string $path, array $input) use ($port, $eKey): array {
    $body = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $ts = (string) (int) floor(microtime(true) * 1000);
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    $headers = ['x-svc-client: test-front', "x-svc-timestamp: {$ts}", "x-svc-nonce: {$nonce}", 'x-svc-actor: writer-1', 'x-svc-signature: ' . SvcAuth::sign($eKey, 'test-front', 'POST', $path, $ts, $nonce, 'writer-1', $body), 'content-type: application/json', 'x-wge-request: 1'];
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
    $text = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    return [preg_match('#^HTTP/\S+ (\d{3})#', $head[0] ?? '', $m) === 1 ? (int) $m[1] : 0, json_decode((string) $text, true) ?? []];
};
check($closed($ask('/api/pages/top/draft', ['source' => $contact . "\n", 'baseRevision' => 0]), '保存'), 'behind trusted-front.php, a draft with a form is refused (422 form-closed)');
check($closed($ask('/api/pages/top/publish', ['revision' => 0]), '公開'), 'and a draft saved with a form before is not published');
check($ask('/api/pages/top/draft', ['source' => $fPage, 'baseRevision' => 0])[0] === 200, 'a draft without one is saved');
proc_terminate($server);
proc_close($server);

removeTree($tmp);
if (is_file($audit)) {
    unlink($audit);
}

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (forms): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
