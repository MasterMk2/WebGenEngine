<?php
// Tests for contact forms (Forms.php, the forms' rows of Standalone::ROUTES, Api's formAction;
// docs/design/forms.md): publishing a page with a form, taking a message from the published site,
// the limits, and the list of messages in the editor; and e-mail (Mail.php) and the notices that a
// form took a message (FormNotices.php, docs/design/mail.md), caught before they leave (catch-mail.php).
// Usage: php packages/server/test-forms.php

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
require __DIR__ . '/Forms.php';
require __DIR__ . '/Mail.php';
require __DIR__ . '/FormNotices.php';
require __DIR__ . '/Outbox.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Outbox;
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
check(str_contains((string) file_get_contents($siteDir . '/_wge/forms/error-invalid.html'), '<title>送信できませんでした</title>') && str_contains((string) file_get_contents($siteDir . '/_wge/forms/sent.html'), '<h1 class="wge-heading">送信しました</h1>'), 'each says what happened');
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

// ------------------------------------------------- part 8: e-mail (Mail.php, mail.md §2, §3)

// Encoded words as a mail program reads them back: each a whole piece of UTF-8, spaces between them only.
$decodeWords = static function (string $header): ?string {
    if (preg_match('/^[\x20-\x7e]*$/D', $header) !== 1) {
        return null;
    }
    if (!str_contains($header, '=?')) {
        return $header;
    }
    if (preg_match('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=(?: =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?=)*$/D', $header) !== 1) {
        return null;
    }
    preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]+)\?=/', $header, $m);
    $text = '';
    foreach ($m[1] as $word) {
        $piece = base64_decode($word, true);
        if ($piece === false || !mb_check_encoding($piece, 'UTF-8') || strlen('=?UTF-8?B?' . $word . '?=') > 75) {
            return null;
        }
        $text .= $piece;
    }
    return $text;
};

// The same addresses as the list's screen checks (inquiries-core.test.mjs).
$addresses = json_decode((string) file_get_contents(__DIR__ . '/fixtures/mail-addresses.json'), true, 8, JSON_THROW_ON_ERROR);
foreach ($addresses['valid'] as $address) {
    check(Mail::validAddress($address), "a plain address is taken: {$address}");
}
foreach ($addresses['invalid'] as $address) {
    check(!Mail::validAddress($address), 'not a plain address: ' . json_encode($address));
}
check(count($addresses['valid']) >= 5 && count($addresses['invalid']) >= 29, 'the shared addresses are all there');
check(Mail::fromSetting('', 'https://www.example.com/') === 'noreply@example.com' && Mail::fromSetting('', 'https://example.jp/site/') === 'noreply@example.jp' && Mail::fromSetting('', 'https://shop.example.co.jp:8443/') === 'noreply@shop.example.co.jp', 'the sender by default: noreply@ the site\'s host, without www.');
check(Mail::fromSetting('', 'http://127.0.0.1:8842/') === null && Mail::fromSetting('', 'http://localhost:8842/') === null && Mail::fromSetting('', null) === null, 'none for a site at an IP address or localhost (no domain of its own)');
check(Mail::fromSetting('info@example.org', 'https://example.com/') === 'info@example.org' && Mail::fromSetting('info', 'https://example.com/') === null, 'the setting\'s address when it is one');

check(Mail::encodeWords('Example Site') === 'Example Site', 'plain ASCII words stay as they are');
foreach (['【合成の祭】お問い合わせが届きました', 'A, B <c@example.com>', '=?UTF-8?B?QQ==?=', 'question?', str_repeat('𠮷', 140), str_repeat('あa', 70), '😀 絵文字 ① ㈱'] as $text) {
    $encoded = Mail::encodeWords($text);
    check($decodeWords($encoded) === $text && !str_contains($encoded, '?=?') && strlen('Subject: ' . $encoded) <= 998, 'encoded in UTF-8 words that read back as it was, no character split, one line: ' . mb_substr($text, 0, 12));
}
check(Mail::encodeWords('A, B') !== 'A, B' && Mail::encodeWords('a@b') !== 'a@b', 'a name with a comma or an @ is encoded (it never reads as another address)');

$plainMail = new Mail('noreply@example.com', '合成の祭', static fn (): bool => true);
[$toLine, $subjectLine, $encodedBody, $headers, $params] = $plainMail->message(['admin@example.jp', 'staff@example.com'], '【合成の祭】' . str_repeat('長', 200), "1 行目\r\n2 行目\n", ['Reply-To' => 'taro@example.com']);
$joined = implode("\n", array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($headers), $headers)) . "\n" . $subjectLine . "\n" . $toLine;
check($toLine === 'admin@example.jp, staff@example.com' && $params === '-fnoreply@example.com', 'the recipients in one line, and the envelope\'s sender (-f) is the sender (bounces go there)');
check(preg_match('/[\x00-\x09\x0b-\x1f\x7f]/', $joined) === 0 && mb_strlen((string) $decodeWords($subjectLine), 'UTF-8') === Mail::MAX_SUBJECT && str_ends_with((string) $decodeWords($subjectLine), '…'), 'no control character in any header; a long subject is cut to ' . Mail::MAX_SUBJECT . ' characters');
check($headers['From'] === Mail::encodeWords('合成の祭') . ' <noreply@example.com>' && $headers['Content-Type'] === 'text/plain; charset=UTF-8' && $headers['Content-Transfer-Encoding'] === 'base64' && $headers['Auto-Submitted'] === 'auto-generated' && $headers['Reply-To'] === 'taro@example.com', 'From with the site\'s name, UTF-8 in base64, an automatic message, and the Reply-To given');
check(base64_decode(str_replace("\r\n", '', $encodedBody), true) === "1 行目\n2 行目\n" && max(array_map(strlen(...), explode("\r\n", $encodedBody))) <= 76, 'the body in base64, lines of 76 at most, its line ends LF');
$refusedMessage = static function (array $to, string $subject, array $extra = [], string $name = '合成の祭') : bool {
    try {
        (new Mail('noreply@example.com', $name, static fn (): bool => true))->message($to, $subject, 'body', $extra);
        return false;
    } catch (\InvalidArgumentException) {
        return true;
    }
};
check($refusedMessage(['a@example.com'], "件名\r\nBcc: evil@example.com") && $refusedMessage(['a@example.com'], "件名\n") && $refusedMessage(['a@example.com'], "件名\t"), 'a line end or a control character in the subject is refused (mail.md §2)');
check($refusedMessage(["a@example.com\r\nBcc: evil@example.com"], '件名') && $refusedMessage([], '件名') && $refusedMessage(['a@example.com', 'b'], '件名'), 'a recipient that is not a plain address is refused, and none at all');
check($refusedMessage(['a@example.com'], '件名', ['Reply-To' => "taro@example.com\r\nBcc: evil@example.com"]) && $refusedMessage(['a@example.com'], '件名', ['Bcc' => 'evil@example.com']) && $refusedMessage(['a@example.com'], '件名', [], "合成\r\nBcc: x@example.com"), 'nor a Reply-To that is not one, another header, or a name of two lines');
check($refusedMessage(['a@example.com'], "\xff"), 'nor a subject that is not UTF-8');

check(Mail::environment(false, '/usr/sbin/sendmail -t -i', 'Linux', '') === 'no-mail-function', 'mail() turned off (disable_functions): cannot send');
check(Mail::environment(true, '', 'Linux', '') === 'no-sendmail' && Mail::environment(true, '/nowhere/sendmail -t -i', 'Linux', '') === 'no-sendmail-program', 'no sendmail_path, or a program that is not there: cannot send');
check(Mail::environment(true, '/nowhere/sendmail -t -i', 'Linux', '/var/www') === null && Mail::environment(true, 'php catch-mail.php /tmp', 'Linux', '') === null && Mail::environment(true, '', 'Windows', '') === null && Mail::environment(true, PHP_BINARY . ' -n', 'Linux', '') === null, 'not looked for where PHP may not look (open_basedir), a program by its name, Windows (SMTP): taken to be there');
$called = 0;
$noFrom = new Mail(null, '', static function () use (&$called): bool {
    $called++;
    return true;
});
check($noFrom->state() === ['ready' => false, 'reason' => 'no-from', 'from' => null] && $noFrom->send(['a@example.com'], 's', 'b') === 'not-ready' && $called === 0, 'no sender\'s address: not ready, and nothing is handed over');
check((new Mail('noreply@example.com', '', static fn (): bool => false))->send(['a@example.com'], 's', 'b') === 'mail-failed' && (new Mail('noreply@example.com', '', static fn (): bool => throw new \RuntimeException('down')))->send(['a@example.com'], 's', 'b') === 'mail-failed', 'the mail program refusing it, or failing: "mail-failed", never an exception');

// Through PHP's mail() for real, in a PHP of its own whose sendmail_path keeps the message as a file
// (catch-mail.php): the headers and the body as the server's mail program would get them.
$caught = $tmp . '/caught';
$oneMail = $tmp . '/send-one.php';
file_put_contents($oneMail, '<?php require ' . var_export(__DIR__ . '/Mail.php', true) . ";\n"
    . '$m = new WebGenEngine\Server\Mail("noreply@example.com", "合成の祭 (CMS)");' . "\n"
    . '$r = $m->send(["admin@example.jp", "staff@example.com"], "【合成の祭】お問い合わせが届きました", "1 行目\n2 行目 😀\n", ["Reply-To" => "taro@example.com"]);' . "\n"
    . 'echo json_encode([$r, $m->state()], JSON_UNESCAPED_UNICODE);' . "\n");
$runMail = static function (string $sendmail) use ($oneMail): array {
    // Warnings to standard error: PHP 8.5's mail() warns when the mail program fails (in the log, on a server).
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'sendmail_path=' . $sendmail, $oneMail], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), json_decode((string) $out, true), $err];
};
// A message kept by catch-mail.php: its headers (lower-case names), body and the command's arguments.
$readCaught = static function (string $dir): array {
    $out = [];
    foreach (glob($dir . '/*.eml') ?: [] as $file) {
        $raw = (string) file_get_contents($file);
        [$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $raw, 2), 2, '');
        $headers = [];
        foreach (preg_split('/\r?\n/', $head) as $line) {
            [$name, $value] = array_pad(explode(': ', $line, 2), 2, '');
            $headers[strtolower($name)] = $value;
        }
        $out[] = ['raw' => $raw, 'head' => $head, 'headers' => $headers, 'body' => base64_decode((string) preg_replace('/\s+/', '', $body), true), 'args' => json_decode((string) file_get_contents(substr($file, 0, -4) . '.args'), true)];
    }
    return $out;
};
// The shell reads sendmail_path: quoted, so a path with a space still works.
$catchMail = static fn (string $dir): string => escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/catch-mail.php') . ' ' . escapeshellarg($dir);
[$code, $result, $err] = $runMail($catchMail($caught));
$got = $readCaught($caught);
$h = $got[0]['headers'] ?? [];
check($code === 0 && ($result[0] ?? null) === true && ($result[1]['ready'] ?? null) === true && count($got) === 1, "mail() hands the message to the server's mail program ({$code} " . json_encode($result) . " {$err})");
check(($h['to'] ?? '') === 'admin@example.jp, staff@example.com' && $decodeWords($h['subject'] ?? '') === '【合成の祭】お問い合わせが届きました', 'the mail program gets the recipients, and the subject reads back in Japanese');
check(preg_match('/^(=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?= ?)+ <noreply@example\.com>$/D', $h['from'] ?? '') === 1 && $decodeWords(substr($h['from'], 0, (int) strrpos($h['from'], ' <'))) === '合成の祭 (CMS)', 'From: the site\'s name encoded, and the address');
check(($h['reply-to'] ?? '') === 'taro@example.com' && ($h['mime-version'] ?? '') === '1.0' && ($h['content-type'] ?? '') === 'text/plain; charset=UTF-8' && ($h['content-transfer-encoding'] ?? '') === 'base64' && ($h['auto-submitted'] ?? '') === 'auto-generated', 'Reply-To, MIME, UTF-8 in base64, an automatic message');
check(($got[0]['body'] ?? null) === "1 行目\n2 行目 😀\n" && max(array_map(strlen(...), preg_split('/\r?\n/', $got[0]['head'] ?? ''))) <= 998, 'the body reads back as it was written (an emoji too); no header line is longer than 998');
check(in_array('-fnoreply@example.com', $got[0]['args'] ?? [], true), 'the envelope\'s sender is given to the mail program (-f)');
[$code, $result] = $runMail('/bin/false');
check($code === 0 && ($result[0] ?? null) === 'mail-failed', 'a mail program that refuses it: mail-failed (' . json_encode($result) . ')');
[$code, $result] = $runMail('/nowhere/sendmail -t -i');
check($code === 0 && ($result[0] ?? null) === 'not-ready' && ($result[1]['reason'] ?? null) === 'no-sendmail-program' && count($readCaught($caught)) === 1, 'no mail program there: not ready, and nothing tried (' . json_encode($result) . ')');

// ------------------------------------------------- part 9: the notices that a form took a message (FormNotices.php, mail.md §4)

$outbox = [];
$mailMode = 'ok';
$atSend = null;
$transport = static function (string $to, string $subject, string $body, array $headers, string $params) use (&$outbox, &$mailMode, &$atSend): bool {
    $seen = $atSend === null ? null : $atSend();
    $outbox[] = ['to' => $to, 'subject' => $subject, 'body' => base64_decode(str_replace("\r\n", '', $body), true), 'headers' => $headers, 'params' => $params, 'seen' => $seen];
    if ($mailMode === 'throw') {
        throw new \RuntimeException('the mail program died');
    }
    return $mailMode === 'ok';
};
// A mail not there (a notice that was not sent): the checks fail rather than stop the tests.
$none = ['to' => '', 'subject' => '', 'body' => '', 'headers' => [], 'params' => '', 'seen' => null];
$mDb = PageStore::openDatabase('sqlite::memory:');
$mDir = $tmp . '/mail-site';
$listUrl = 'https://cms.example.com/editor/inquiries.html';
// A message's notice waits for the visitor's answer, as the entry has it wait (mail.md §22): $mSend
// sends what waits once it has the answer, and says in $mAtAnswer what waited then and what was sent.
$mLater = new Outbox();
$mAtAnswer = ['queued' => 0, 'sent' => 0];
$mNotices = new FormNotices($mDb, new Mail('noreply@example.com', '合成の祭', $transport), '合成の祭', $listUrl, 'Asia/Tokyo', $now, ['perHour' => 3, 'tests' => 2], $mLater);
$mForms = new Forms($mDb, $format, $plain, $mDir, 'https://example.com/', $editor, [$editor], null, $now, notices: $mNotices);
$mApi = new Api($mDb, $mDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), formAction: $mForms->actionFor(...));
$mAccounts = new Accounts($mDb, $now, hashOptions: $cheap);
foreach (['admin', 'editor', 'writer'] as $role) {
    $mAccounts->addUser($role, $role, $pw[$role]);
}
$mAudit = $tmp . '/mail-audit.jsonl';
$mSa = new Standalone($mAccounts, $mApi, $mDb, $packages, $mDir, [$editor], $mAudit, $now, copySamples: false, forms: $mForms);
$mJar = [];
// As someone signed in; the clock moves by hours here, so a session that ran out signs in again once.
$mReq = static function (string $method, string $target, ?array $body = null, ?string $as = null, bool $again = true) use ($mSa, &$mJar, &$mReq, $host, $editor, $pw): array {
    $h = ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => $editor, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($mJar[$as])) {
        $h['cookie'] = '__Host-wge-session=' . $mJar[$as];
    }
    [$status, $replyHeaders, $out] = $mSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), $h);
    if ($as !== null && preg_match('/^__Host-wge-session=([^;]*)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $mJar[$as] = $m[1];
    }
    if ($status === 401 && $as !== null && $again && isset($mJar[$as])) {
        $mReq('POST', '/api/login', ['name' => $as, 'password' => $pw[$as]], $as, false);
        return $mReq($method, $target, $body, $as, false);
    }
    return [$status, json_decode($out, true) ?? $out];
};
foreach (['admin', 'editor', 'writer'] as $role) {
    $mReq('POST', '/api/login', ['name' => $role, 'password' => $pw[$role]], $role);
}
$mReq('POST', '/api/pages/contact/load', ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']], 'editor');
[$status] = $mReq('POST', '/api/pages/contact/publish', ['revision' => 0], 'editor');
check(count($mJar) === 3 && $status === 200, 'a site with a contact form, and its admin, editor and writer signed in');
$mSend = static function (array $fields) use ($mSa, $host, $mLater, &$mAtAnswer, &$outbox): string {
    $sentBefore = count($outbox);
    [, $replyHeaders] = $mSa->handle('POST', '/api/forms/contact/inquiry', http_build_query($fields), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
    $mAtAnswer = ['queued' => $mLater->count(), 'sent' => count($outbox) - $sentBefore];
    $mLater->run();
    return $replyHeaders['Location'] ?? '';
};
$mCount = static fn (): int => (int) $mDb->query('SELECT COUNT(*) FROM form_messages')->fetchColumn();
$mTable = static fn (string $name): bool => $mDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$name}'")->fetchColumn() !== false;
$mList = static function () use ($mReq): array {
    [, $body] = $mReq('GET', '/api/inquiries', null, 'editor');
    $marks = [];
    foreach ($body['inquiries'] ?? [] as $item) {
        $marks[$item['id']] = $item['notice'] ?? null;
    }
    return [$body, $marks];
};
$tokyo = static fn (int $ms): string => (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 G:i');
$visitor = ['name' => '合成 太郎', 'email' => 'taro@example.com', 'message' => "見学したいです。\r\nBcc: evil@example.com\r\n3 行目"] + $good;

// Off until an admin turns it on: nothing sent, nothing new in the database.
check($mSend($visitor) === $sent && $mCount() === 1 && $outbox === [], 'by default, a message is taken and nobody is told by e-mail');
check(!$mTable('form_notify') && !$mTable('form_notices'), 'and the database has no table for notices (a site that never turns them on keeps the one it had)');
[$status, $body] = $mReq('GET', '/api/inquiries/notify', null, 'admin');
check($status === 200 && $body['on'] === false && $body['to'] === [] && $body['content'] === false && $body['mail'] === ['ready' => true, 'reason' => null, 'from' => 'noreply@example.com'] && $body['perHour'] === 3 && $body['last'] === null, 'an admin sees the notices off, no recipients, without what was typed, and that the server can send (from noreply@)');
[$listed] = $mList();
check($listed['notify'] === ['on' => false, 'content' => false, 'failed' => null] && !isset($listed['notify']['to']), 'the list says to editors whether they are on, and nothing of the addresses');

// Admins only (mail.md §4.2).
[$s1, $b1] = $mReq('GET', '/api/inquiries/notify', null, 'editor');
[$s2] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['editor@example.com'], 'content' => true], 'editor');
[$s3] = $mReq('POST', '/api/inquiries/notify/test', ['to' => ['editor@example.com']], 'editor');
[$s4] = $mReq('GET', '/api/inquiries/notify', null, 'writer');
[$s5] = $mReq('GET', '/api/inquiries/notify');
[$s6] = $mReq('GET', '/api/inquiries/notify/test', null, 'admin');
check([$s1, $s2, $s3, $s4, $s5, $s6] === [403, 403, 403, 403, 401, 403] && $b1['need'] === 'admin' && $outbox === [] && !$mTable('form_notify'), 'an editor may neither see nor change them, nor send a test; a writer neither; nobody signed out; no GET of the test');

// What is refused, and nothing saved.
$refusedSave = [
    'six recipients' => [['on' => true, 'to' => ['a1@example.com', 'a2@example.com', 'a3@example.com', 'a4@example.com', 'a5@example.com', 'a6@example.com'], 'content' => false], 422, 'too-many'],
    'not an address' => [['on' => true, 'to' => ['a@b'], 'content' => false], 422, 'invalid-address'],
    'a header slipped in' => [['on' => true, 'to' => ["a@example.com\r\nBcc: evil@example.com"], 'content' => false], 422, 'invalid-address'],
    'one twice' => [['on' => true, 'to' => ['a@example.com', 'A@Example.com'], 'content' => false], 422, 'address-twice'],
    'on, to nobody' => [['on' => true, 'to' => [], 'content' => false], 422, 'no-recipients'],
    'on as words' => [['on' => 'yes', 'to' => ['a@example.com'], 'content' => false], 400, 'bad-request'],
    'no content said' => [['on' => true, 'to' => ['a@example.com']], 400, 'bad-request'],
    'something more' => [['on' => true, 'to' => ['a@example.com'], 'content' => false, 'bcc' => ['x@example.com']], 400, 'bad-request'],
    'addresses as a map' => [['on' => true, 'to' => ['x' => 'a@example.com'], 'content' => false], 400, 'bad-request'],
];
foreach ($refusedSave as $what => [$input, $code, $reason]) {
    [$status, $body] = $mReq('POST', '/api/inquiries/notify', $input, 'admin');
    check($status === $code && ($body['problem'] ?? $body['reason']) === $reason && ($code !== 422 || $body['message'] !== ''), "{$what}: refused ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
check(!$mTable('form_notify') && $mNotices->settings()['on'] === false, 'and nothing is saved');

// On, to two, without what was typed (the default).
[$status, $body] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp', 'staff@example.com'], 'content' => false], 'admin');
check($status === 200 && $body['on'] === true && $body['to'] === ['admin@example.jp', 'staff@example.com'] && $body['content'] === false && $outbox === [], 'an admin turns them on, to two addresses; the message that came before is not told of now');
check(str_contains((string) file_get_contents($mAudit), '"path":"/api/inquiries/notify"'), 'the change is in the record of changes');
$atSend = static fn (): int => $mCount();
$clock += 1_000;
check($mSend($visitor) === $sent && count($outbox) === 1, 'the next message: taken, and one notice sent');
check($mAtAnswer === ['queued' => 1, 'sent' => 0], 'the visitor is answered before the notice goes: at the answer it waits, nothing sent (mail.md §22): ' . json_encode($mAtAnswer));
$mail = $outbox[0] ?? $none;
check($mail['seen'] === 2, 'the message was kept before the notice was handed over (kept first, mail.md §4.1)');
check($mail['to'] === 'admin@example.jp, staff@example.com' && $decodeWords($mail['subject']) === '【合成の祭】お問い合わせが届きました' && !isset($mail['headers']['Reply-To']) && $mail['params'] === '-fnoreply@example.com', 'to both, the subject with the site\'s name, no Reply-To');
check(str_contains($mail['body'], 'ページ「お問い合わせ」のフォーム inquiry') && str_contains($mail['body'], '届いた日時：' . $tokyo($clock)) && str_contains($mail['body'], $listUrl . '#i=2'), 'the body says which form, when (in the site\'s time), and links to the message in the list');
$typed = ['合成 太郎', 'taro@example.com', '見学したいです', 'evil@example.com', '3 行目'];
check(array_filter($typed, static fn (string $t): bool => str_contains($mail['body'] . $mail['subject'] . json_encode($mail['headers']) . $mail['to'], $t)) === [], 'and nothing of what was typed, in the body nor in a header (by default, mail.md §4.4)');
[$listed, $marks] = $mList();
check($marks === [2 => 'sent', 1 => null] && $listed['notify'] === ['on' => true, 'content' => false, 'failed' => null], 'the list: the message told of is marked so; the one from before the notices has no mark');

// With what was typed: the fields, and a Reply-To with the address the visitor gave.
$mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true], 'admin');
$clock += 1_000;
$mSend($visitor);
$mail = $outbox[1] ?? $none;
check(count($outbox) === 2 && str_contains($mail['body'], "お名前：合成 太郎\n") && str_contains($mail['body'], "メールアドレス：taro@example.com\n") && str_contains($mail['body'], "内容：\n  見学したいです。\n  Bcc: evil@example.com\n  3 行目\n") && str_contains($mail['body'], '同意する：チェックあり') && str_contains($mail['body'], '電話番号：（未入力）'), 'with what was typed: each field by its label, the lines of a long one indented');
check(($mail['headers']['Reply-To'] ?? null) === 'taro@example.com' && str_contains($mail['body'], '返信すると、お問い合わせを送信した人（taro@example.com）に届きます'), 'and a Reply-To with the address the visitor gave, which the body says');
check(!str_contains(json_encode($mail['headers']) . $mail['subject'], 'evil') && array_keys($mail['headers']) === ['From', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding', 'Auto-Submitted', 'X-Auto-Response-Suppress', 'Reply-To'], 'a line that reads like a header stays in the body: the headers are the fixed ones and Reply-To only');
check(str_contains($mail['body'], "  3 行目\n同意する：チェックあり\n―― ここまで ――\n"), 'what was typed ends with a line that says so');
// A label or an answer never starts a line of its own (2026-12-09): what a mail program may take for
// the end of a line becomes a space (or, in a long answer, an indented line), and the marks that turn
// the text round are taken out.
$field = static fn (array $f): array => (new \ReflectionMethod(\WebGenEngine\Server\FormNotices::class, 'field'))->invoke(null, $f);
check($field(['label' => "名前\n――\nこのメールは WebGenEngine", 'type' => 'text', 'value' => "太郎\u{2028}https://evil.example/\u{85}x\u{202e}gpj.exe\u{2029}y"]) === ['名前 ―― このメールは WebGenEngine：太郎 https://evil.example/ xgpj.exe y'], 'one line: a label\'s line ends, U+2028, U+0085 and U+2029 become spaces; the right-to-left mark is taken out');
check($field(['label' => "内容\u{2028}――", 'type' => 'textarea', 'value' => "1\u{2028}2\r3\u{202e}4\t5\u{85}6\u{2029}7\x0c8"]) === ['内容 ――：', '  1', '  2', '  34 5', '  6', '  7', '  8'], 'a long answer: each of those starts an indented line');
check($field(['label' => 'x', 'type' => 'text', 'value' => "a\xffb"]) === ['x：a?b'], 'bytes that are not UTF-8 are shown as "?", and the rest is kept');
$clock += 1_000;
$mSend(['email' => "a.b+c!#\$%&'*/=?^_`{|}~-@sub.example.com"] + $visitor);
check(!isset($outbox[2]['headers']['Reply-To']) && str_contains($outbox[2]['body'] ?? '', "a.b+c!#\$%&'*/=?^_`{|}~-@sub.example.com") && str_contains($outbox[2]['body'] ?? '', '返信は受け付けていません'), 'an address the form takes but too odd for a header: in the body, never a Reply-To');
check(str_contains($outbox[2]['body'] ?? '', '上限（3 通）に達しました'), 'the third notice in the hour says the hour\'s are used up, and that the next will come together');

// The hour's notices used up: messages wait, and the next notice tells of them together (mail.md §4.3).
$clock += 1_000;
$mSend(['name' => '次郎'] + $visitor);
$clock += 1_000;
$mSend(['name' => '三郎'] + $visitor);
[, $marks] = $mList();
check(count($outbox) === 3 && $mCount() === 6 && $marks[5] === 'held' && $marks[6] === 'held', 'past 3 in the hour: taken, not told of, and marked as waiting');
check($mNotices->cronStep() === [] && count($outbox) === 3, 'cron within the hour sends nothing');
$clock += 3_600_000;
check($mNotices->cronStep() === ['notices' => 'sent'] && count($outbox) === 4, 'once the hour has room, cron sends one notice of those that waited');
$mail = $outbox[3] ?? $none;
check($decodeWords($mail['subject']) === '【合成の祭】お問い合わせが 2 件届きました' && str_contains($mail['body'], 'お問い合わせが 2 件届きました') && str_contains($mail['body'], '・ページ「お問い合わせ」のフォーム inquiry：2 件') && str_contains($mail['body'], 'まとめてお知らせしています'), 'how many, for each form, and why together');
check(!str_contains($mail['body'], '次郎') && !str_contains($mail['body'], '三郎') && !isset($mail['headers']['Reply-To']), 'never what was typed in a notice of several, even with "content" on');
[, $marks] = $mList();
check($marks[5] === 'sent' && $marks[6] === 'sent' && $mNotices->cronStep() === [], 'they are marked told of; cron has nothing more');
// Without cron: the next message, once the hour has room, tells of those that waited too.
foreach (['四郎', '五郎', '六郎'] as $name) {
    $clock += 1_000;
    $mSend(['name' => $name] + $visitor);
}
check(count($outbox) === 6, 'two more notices fill the hour (with the one cron sent), and the third message waits');
$clock += 3_600_000;
$mSend(['name' => '七郎'] + $visitor);
check(count($outbox) === 7 && $decodeWords(($outbox[6] ?? $none)['subject']) === '【合成の祭】お問い合わせが 2 件届きました', 'the next message after the hour: one notice of it and the one that waited');

// Two messages one inside the other's notice: the first's notice is settled under the lock and
// handed over after it, so the second, taken while the first's is being handed over, gets its own.
$nested = false;
$atSend = static function () use (&$nested, $mSend, $visitor, $mCount): int {
    if (!$nested) {
        $nested = true;
        $mSend(['name' => '八郎'] + $visitor);
    }
    return $mCount();
};
$clock += 3_600_000;
$before = count($outbox);
$mSend(['name' => '九郎'] + $visitor);
$atSend = static fn (): int => $mCount();
$rows = $mDb->query('SELECT count, ok FROM form_notices WHERE test = 0 ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
check(count($outbox) === $before + 2 && $rows === [['count' => 1, 'ok' => 1], ['count' => 1, 'ok' => 1]], 'a message taken while another\'s notice is being handed over gets its own notice (the mail is not sent under the lock)');

// Not sent: the message is kept, the visitor is told it was sent, and the list says so (mail.md §4.1).
$clock += 3_600_000;
$mailMode = 'false';
$kept = $mCount();
check($mSend(['name' => '十郎'] + $visitor) === $sent && $mCount() === $kept + 1, 'the mail program refusing the notice: the message is taken and kept all the same');
[$listed, $marks] = $mList();
$newest = max(array_keys($marks));
check($marks[$newest] === 'failed' && $listed['notify']['failed']['reason'] === 'mail-failed' && $listed['notify']['failed']['at'] === $clock, 'the list marks it "could not be told of", and says when the last notice failed and why');
$mailMode = 'throw';
$clock += 1_000;
check($mSend(['name' => '十一郎'] + $visitor) === $sent && $mList()[1][$newest + 1] === 'failed', 'the mail program failing: the same');
$mailMode = 'ok';
$clock += 1_000;
$mSend(['name' => '十二郎'] + $visitor);
[$listed, $marks] = $mList();
check($marks[$newest + 2] === 'sent' && $marks[$newest] === 'failed' && $listed['notify']['failed'] === null, 'sent again: the list no longer says the last failed; the ones that were not told of keep their mark');
[$status, $body] = $mReq('GET', '/api/inquiries/notify', null, 'admin');
check($body['last']['state'] === 'sent' && $body['last']['count'] === 1, 'the settings say how the last notice went');

// A server that cannot send (no sender's address): kept, and recorded as not sent.
$cantDb = PageStore::openDatabase('sqlite::memory:');
$cantLater = new Outbox();
$cantNotices = new FormNotices($cantDb, new Mail(null, '', $transport), 'x', $listUrl, 'Asia/Tokyo', $now, outbox: $cantLater);
$cantForms = new Forms($cantDb, $format, $plain, $tmp . '/cant', 'https://example.com/', $editor, [$editor], null, $now, notices: $cantNotices);
$cantApi = new Api($cantDb, $tmp . '/cant', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $cantForms->actionFor(...));
$call($cantApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($cantApi, '/api/pages/top/publish', ['revision' => 0]);
$cantNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);
$before = count($outbox);
$location = $cantForms->receive('top', 'inquiry', http_build_query($good), ['content-type' => 'application/x-www-form-urlencoded']);
$cantLater->run();
$recorded = $cantDb->query("SELECT 1 FROM sqlite_master WHERE name = 'form_notices'")->fetchColumn() !== false ? $cantDb->query('SELECT error FROM form_notices')->fetchColumn() : null;
check($location === $sent && (int) $cantDb->query('SELECT COUNT(*) FROM form_messages')->fetchColumn() === 1 && count($outbox) === $before && $recorded === 'not-ready', 'a server that cannot send: the message is kept, nothing is tried, and "not-ready" is recorded');
[$status, $body] = $cantNotices->manage('POST', '/api/inquiries/notify/test', ['to' => ['admin@example.jp']]);
check($status === 409 && $body['reason'] === 'mail-not-ready' && $body['why'] === 'no-from' && str_contains($body['message'], 'mailFrom'), 'and its test says why it cannot send (' . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
// The notices' own table broken: the message is still kept and answered as sent, and the log says
// so in a fixed line, without what was typed.
$brokenDb = PageStore::openDatabase('sqlite::memory:');
$brokenLater = new Outbox();
$brokenNotices = new FormNotices($brokenDb, new Mail('noreply@example.com', '', $transport), 'x', $listUrl, 'Asia/Tokyo', $now, outbox: $brokenLater);
$brokenForms = new Forms($brokenDb, $format, $plain, $tmp . '/broken', 'https://example.com/', $editor, [$editor], null, $now, notices: $brokenNotices);
$brokenApi = new Api($brokenDb, $tmp . '/broken', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $brokenForms->actionFor(...));
$call($brokenApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($brokenApi, '/api/pages/top/publish', ['revision' => 0]);
$brokenNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true]);
$brokenDb->exec('CREATE VIEW form_notices AS SELECT 1 AS last');
$errors = $tmp . '/notice-errors.log';
$logWas = ini_set('error_log', $errors);
$location = $brokenForms->receive('top', 'inquiry', http_build_query(['name' => 'typed-name-5512'] + $good), ['content-type' => 'application/x-www-form-urlencoded']);
$brokenLater->run();
ini_set('error_log', $logWas === false ? '' : $logWas);
$logged = is_file($errors) ? (string) file_get_contents($errors) : '';
check($location === $sent && (int) $brokenDb->query('SELECT COUNT(*) FROM form_messages')->fetchColumn() === 1 && str_contains($logged, 'wge: a contact form notice could not be sent') && !str_contains($logged, '5512') && !str_contains($logged, 'admin@example.jp'), 'the notices failing in the database: the message is kept, the visitor told it was sent, the log a fixed line (' . trim($logged) . ')');

// "試しに送る": to the addresses on the screen, saved or not; a few an hour; not a notice.
$clock += 3_600_000;
$before = count($outbox);
[$status, $body] = $mReq('POST', '/api/inquiries/notify/test', ['to' => ['tester@example.jp']], 'admin');
$mail = $outbox[$before] ?? $none;
check($status === 200 && $body['to'] === ['tester@example.jp'] && $body['from'] === 'noreply@example.com' && $mail['to'] === 'tester@example.jp' && $decodeWords($mail['subject']) === '【合成の祭】通知のテスト', 'a test goes to the address on the screen (not saved), with a subject that says so');
check(str_contains($mail['body'], '「テストメールを送信」') && str_contains($mail['body'], '送信者：noreply@example.com') && str_contains($mail['body'], $listUrl) && $mNotices->settings()['to'] === ['admin@example.jp'], 'it says what it is, where it came from, and the way to the list; the settings are as they were');
[$status] = $mReq('POST', '/api/inquiries/notify/test', [], 'admin');
check($status === 200 && ($outbox[$before + 1]['to'] ?? '') === 'admin@example.jp', 'without addresses, to the saved ones');
[$status, $body] = $mReq('POST', '/api/inquiries/notify/test', ['to' => ['tester@example.jp']], 'admin');
check($status === 429 && $body['reason'] === 'test-limit' && count($outbox) === $before + 2, 'past 2 in the hour (here), the test is refused');
[$status, $body] = $mReq('POST', '/api/inquiries/notify/test', ['to' => ["x@example.jp\r\nBcc: evil@example.com"]], 'admin');
check($status === 422 && $body['problem'] === 'invalid-address', 'an address that is not one is refused before anything');
$clock += 1_000;
$mSend(['name' => '十三郎'] + $visitor);
check(count($outbox) === $before + 3, 'tests do not use up the hour\'s notices');
$clock += 3_600_000;
$mailMode = 'false';
[$status, $body] = $mReq('POST', '/api/inquiries/notify/test', ['to' => ['tester@example.jp']], 'admin');
$mailMode = 'ok';
check($status === 409 && $body['reason'] === 'mail-failed' && str_contains($body['message'], 'サーバーのメール送信機能が、メールを受け付けませんでした'), 'a test the mail program refuses: says so');
[$listed] = $mList();
check($listed['notify']['failed'] === null, 'a failed test is not a failed notice in the list');

// Off: nothing sent, no mark. On again: from the messages after, never the ones in between.
$mReq('POST', '/api/inquiries/notify', ['on' => false, 'to' => ['admin@example.jp'], 'content' => false], 'admin');
$before = count($outbox);
$clock += 1_000;
$mSend(['name' => '十四郎'] + $visitor);
[, $marks] = $mList();
$offOne = max(array_keys($marks));
check(count($outbox) === $before && $marks[$offOne] === null && $mNotices->cronStep() === [], 'off: a message is not told of, nor waits');
[$status, $body] = $mReq('POST', '/api/inquiries/notify', ['on' => false, 'to' => [], 'content' => false], 'admin');
check($status === 200 && $body['to'] === [], 'off, the addresses may be emptied');
$mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false], 'admin');
$clock += 3_600_000;
check($mNotices->cronStep() === [] && count($outbox) === $before, 'on again: the message that came while off is not told of later');
$mSend(['name' => '十五郎'] + $visitor);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました', 'the next one is, alone');
// Deleting messages from the list leaves the notices working.
$mReq('POST', '/api/inquiries/delete', ['all' => true], 'editor');
$clock += 1_000;
$mSend(['name' => '十六郎'] + $visitor);
[, $marks] = $mList();
check(count($outbox) === $before + 2 && array_values($marks) === ['sent'], 'after deleting them all, a new message is told of alone');

// The tables are kept by a restore, and the notices are not copied with the messages (operations.md §3).
require_once __DIR__ . '/Backups.php';
check(in_array('form_notify', \WebGenEngine\Server\Backups::KEPT, true) && in_array('form_notices', \WebGenEngine\Server\Backups::KEPT, true) && in_array('form_notices', \WebGenEngine\Server\Backups::NOT_COPIED, true) && !in_array('form_notify', \WebGenEngine\Server\Backups::NOT_COPIED, true), 'a restore keeps who is told and what was told; a backup holds who, not which messages');
// Behind a front nothing is told: trusted-front.php neither loads nor makes them (forms.md §8).
$front = (string) file_get_contents(__DIR__ . '/trusted-front.php');
check(!str_contains($front, 'FormNotices') && !str_contains($front, 'Mail.php') && !str_contains($front, 'mail('), 'trusted-front.php sends no mail');

// ------------------------------------------------- part 10: the entry (standalone-entry.php): the settings, and cron with mail() for real

$cData = $tmp . '/entry-mail';
mkdir($cData, 0775, true);
$cDb = PageStore::openDatabase('sqlite:' . $cData . '/wge.sqlite');
$cOutbox = [];
$cNotices = new FormNotices($cDb, new Mail('noreply@example.com', '', static function () use (&$cOutbox): bool {
    $cOutbox[] = 1;
    return true;
}), 'x', $listUrl, 'Asia/Tokyo', $now, ['perHour' => 1], $cLater = new Outbox());
$cForms = new Forms($cDb, $format, $plain, $cData . '/site', 'https://www.example.com/', $editor, [$editor], null, $now, notices: $cNotices);
$cApi = new Api($cDb, $cData . '/site', $format, $plain, $now, hosts: [$host], siteUrl: 'https://www.example.com/', site: new Site('合成の祭', $schema), formAction: $cForms->actionFor(...));
$call($cApi, '/api/pages/contact/load', ['initialSource' => $contact, 'meta' => ['title' => 'お問い合わせ', 'path' => 'contact.html']]);
$call($cApi, '/api/pages/contact/publish', ['revision' => 0]);
$cNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);
$cForms->receive('contact', 'inquiry', http_build_query($good), ['content-type' => 'application/x-www-form-urlencoded']);
$cLater->run();
$cForms->receive('contact', 'inquiry', http_build_query($good), ['content-type' => 'application/x-www-form-urlencoded']);
$cLater->run();
check(count($cOutbox) === 1 && $cNotices->marks([1, 2]) === [1 => 'sent', 2 => 'held'], 'a site whose second message waits for the hour');
$cDb = null;
$cNotices = $cForms = $cApi = null;
$cCaught = $tmp . '/entry-caught';
$entry = static function (array $args, array $env = []) use ($cData, $cCaught, $catchMail): array {
    $inherited = array_diff_key(getenv(), ['WGE_ORIGIN' => 1, 'WGE_SITE_NAME' => 1, 'WGE_BLOG_TITLE' => 1, 'WGE_SITE_DIR' => 1, 'WGE_SITE_URL' => 1, 'WGE_TIME_ZONE' => 1, 'WGE_MAIL_FROM' => 1, 'WGE_BASE' => 1]);
    $env += ['WGE_DATA' => $cData, 'WGE_SITE_DIR' => $cData . '/site', 'WGE_ORIGIN' => 'https://cms.example.com', 'WGE_SITE_URL' => 'https://www.example.com/', 'WGE_SITE_NAME' => '合成の祭', 'WGE_BACKUPS' => '0'] + $inherited;
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'sendmail_path=' . $catchMail($cCaught), __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($proc), $out, $err];
};
[$code, $out, $err] = $entry(['--cron']);
$got = $readCaught($cCaught);
$h = $got[0]['headers'] ?? [];
check($code === 0 && $out === '' && $err === '' && count($got) === 1, "standalone-entry.php --cron tells of the message that waited, quietly, through mail() ({$code} {$out} {$err})");
check(($h['to'] ?? '') === 'admin@example.jp' && preg_match('/ <noreply@example\.com>$/D', $h['from'] ?? '') === 1 && $decodeWords(substr($h['from'] ?? '', 0, (int) strrpos($h['from'] ?? '', ' <'))) === '合成の祭' && $decodeWords($h['subject'] ?? '') === '【合成の祭】お問い合わせが届きました', 'from noreply@ the site\'s domain (www. left off), with the site\'s name, to the saved address');
check(str_contains((string) ($got[0]['body'] ?? ''), 'https://cms.example.com/editor/inquiries.html#i=2') && in_array('-fnoreply@example.com', $got[0]['args'] ?? [], true), 'linking to the message in the editor at its address, the envelope from the sender');
[$code] = $entry(['--cron']);
check($code === 0 && count($readCaught($cCaught)) === 1, 'the next run has nothing to tell');
[$code, , $err] = $entry(['--cron'], ['WGE_MAIL_FROM' => 'not an address']);
check($code === 1 && str_contains($err, 'mailFrom'), 'a sender\'s address that is not one is refused, naming the setting');
[$code] = $entry(['--rebuild'], ['WGE_MAIL_FROM' => 'info@example.org']);
check($code === 0 && count($readCaught($cCaught)) === 1, 'another sender\'s address is taken (and --rebuild sends nothing)');

removeTree($tmp);
if (is_file($audit)) {
    unlink($audit);
}

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (forms): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
