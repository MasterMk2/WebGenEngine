<?php
// Tests for contact forms (Forms.php, the forms' rows of Standalone::ROUTES, Api's formAction;
// docs/design/forms.md): publishing a page with a form, taking a message from the published site,
// the limits, and the list of messages in the editor; and e-mail (Mail.php) and the notices that a
// form took a message (FormNotices.php, docs/design/mail.md), caught before they leave (catch-mail.php);
// and the forms' rules (FormRules.php, docs/design/rules.md).
// Usage: php packages/server/test-forms.php (WGE_TEST_MYSQL: its data in MySQL, the entry's too; test-db-open.php)

declare(strict_types=1);

require __DIR__ . '/../source/php/SourceFormat.php';
require __DIR__ . '/../source/php/Renderer.php';
require __DIR__ . '/PageStore.php';
require __DIR__ . '/test-db-open.php';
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
require __DIR__ . '/FormRules.php';
require __DIR__ . '/SiteFiles.php';

use WebGenEngine\Server\Accounts;
use WebGenEngine\Server\Api;
use WebGenEngine\Server\Blog;
use WebGenEngine\Server\Data;
use WebGenEngine\Server\FormNotices;
use WebGenEngine\Server\FormRules;
use WebGenEngine\Server\Forms;
use WebGenEngine\Server\Mail;
use WebGenEngine\Server\Outbox;
use WebGenEngine\Server\PageStore;
use WebGenEngine\Server\Plugins;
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
$db = TestDb::open('sqlite::memory:');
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
$bDb = TestDb::open('sqlite::memory:');
$bForms = new Forms($bDb, $format, $plain, $tmp . '/blog', 'https://blog.example.com/', $editor, [$editor], null, $now);
$bApi = new Api($bDb, $tmp . '/blog', $format, $plain, $now, hosts: [$host], siteUrl: 'https://blog.example.com/', blog: new Blog('合成の日記', $format, $plain, 'https://blog.example.com/'), formAction: $bForms->actionFor(...));
$call($bApi, '/api/pages/p-1/load', ['initialSource' => $contact, 'meta' => ['title' => '連絡', 'date' => '2026-12-02']]);
$call($bApi, '/api/pages/p-1/publish', ['revision' => 0]);
check(str_contains((string) file_get_contents($tmp . '/blog/p-1/index.html'), 'action="https://cms.example.com/api/forms/p-1/inquiry"'), 'a blog\'s post sends with its own id');
$oDb = TestDb::open('sqlite::memory:');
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
// All of them as a CSV file (forms.md §7.2): for those who publish, a POST with the editor's header,
// in the record of changes (its way only); the file as it is, oldest first, never kept by a cache.
[$status, $headers, $csvSend] = $req('POST', '/api/inquiries/export', [], 'editor');
// Written by the entry as it is read from its temporary file (never held as one string), its length said first.
ob_start();
if ($csvSend instanceof \Closure) {
    $csvSend();
}
$csv = (string) ob_get_clean();
check($csvSend instanceof \Closure && ($headers['Content-Length'] ?? null) === (string) strlen($csv) && strlen($csv) > 100, 'the CSV is sent as it is read, its length said: ' . json_encode([get_debug_type($csvSend), $headers['Content-Length'] ?? null, strlen($csv)]));
$csvSend = null;
$rows = explode("\r\n", substr($csv, 3));
$numbers = array_map(static fn (string $r): int => (int) trim(explode(',', $r)[0], '"'), array_slice($rows, 1, -1));
$sorted = array_column($listed['inquiries'], 'id');
sort($sorted);
check($status === 200 && $headers['Content-Type'] === 'text/csv; charset=utf-8' && preg_match('/^attachment; filename="inquiries-\d{8}-\d{4}\.csv"$/D', $headers['Content-Disposition'] ?? '') === 1
    && $headers['Cache-Control'] === 'no-store, private' && $headers['X-Content-Type-Options'] === 'nosniff' && ($headers['X-WGE-Count'] ?? null) === (string) $listed['kept'],
    'the CSV of them all: a file to save, never kept by a cache, how many said: ' . json_encode([$status, $headers['Content-Type'] ?? null, $headers['Content-Disposition'] ?? null]));
// The forms "inquiry" and "other" both have a field "name": one column, headed by the newest message's label ("名").
check($rows[0] === "\"番号\",\"受信日時\",\"ページ\",\"フォーム\",\"状態\",\"名\",\"メールアドレス\",\"電話番号\",\"種類\",\"内容\",\"同意する\"" && str_starts_with((string) $csv, "\xEF\xBB\xBF") && end($rows) === '' && $numbers === $sorted,
    'UTF-8 with its BOM, a row for each (CRLF), oldest first, a column for each field\'s name: ' . json_encode([$rows[0], $numbers], JSON_UNESCAPED_UNICODE));
check(preg_match('/^"\d+","\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}","お問い合わせ","inquiry","(?:既読|未読)"/u', $rows[1]) === 1, 'each row: its number, when it came, its page, its form, read or not: ' . $rows[1]);
[$status] = $req('POST', '/api/inquiries/export', [], 'writer');
[$status2] = $req('POST', '/api/inquiries/export', [], 'editor', ['x-wge-request' => '']);
[$status3] = $req('GET', '/api/inquiries/export', null, 'editor');
check($status === 403 && $status2 === 403 && $status3 !== 200, 'a writer may not take them out, nor a request without the editor\'s header, nor a GET: ' . json_encode([$status, $status2, $status3]));
check(str_contains((string) file_get_contents($audit), '"path":"/api/inquiries/export","status":200') && !str_contains((string) file_get_contents($audit), '合成'), 'taking them out is in the record of changes, without what they say');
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
$nDb = TestDb::open('sqlite::memory:');
$nAccounts = new Accounts($nDb, $now, hashOptions: $cheap);
$nAccounts->addUser('editor', 'editor', $pw['editor']);
$nSa = new Standalone($nAccounts, new Api($nDb, $tmp . '/none', $format, $plain, $now, hosts: [$host]), $nDb, $packages, $tmp . '/none', [$editor], null, $now);
[, $h] = $nSa->handle('POST', '/api/login', json_encode(['name' => 'editor', 'password' => $pw['editor']]), ['host' => $host, 'x-wge-request' => '1', 'content-type' => 'application/json']);
preg_match('/^__Host-wge-session=([^;]*)/', $h['Set-Cookie'], $m);
[$status] = $nSa->handle('GET', '/api/inquiries', '', ['host' => $host, 'cookie' => '__Host-wge-session=' . $m[1]]);
[$formStatus] = $nSa->handle('POST', '/api/forms/contact/inquiry', http_build_query($good), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded']);
check($status === 404 && $formStatus === 403, 'without forms: no list (404), and no form\'s way in (403)');

// ------------------------------------------------- part 5: a site in two languages (i18n.md)

$lDb = TestDb::open('sqlite::memory:');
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
check(str_contains((string) file_get_contents($tmp . '/langs/_wge/forms/sent.html'), '<title>送信しました</title>'), 'without the site\'s name given: titled as before');
// Given the site's name in each language (SiteAdmin gives Site::nameIn): after each page's title (rendering.md §5.2).
$nForms = new Forms($lDb, $format, $plain, $tmp . '/langs-named', 'https://example.com/site/', $editor, [$editor], ['ja', 'en'], $now, nameIn: (new Site('合成の祭', $schema, ['ja', 'en'], [], ['en' => 'Synthetic Fest']))->nameIn(...));
$nForms->writePages();
$nRead = static fn (string $path): string => (string) @file_get_contents($tmp . '/langs-named/_wge/forms/' . $path);
check(str_contains($nRead('sent.html'), '<title>送信しました – 合成の祭</title>') && str_contains($nRead('error-invalid.html'), '<title>送信できませんでした – 合成の祭</title>') && str_contains($nRead('en/sent.html'), '<title>Sent – Synthetic Fest</title>'), 'the pages a form answers with, titled with the site\'s name in their language');
$lSa = new Standalone(new Accounts($lDb, $now, hashOptions: $cheap), $lApi, $lDb, $packages, $tmp . '/langs', [$editor], null, $now, forms: $lForms);
$post = static fn (string $page) => $lSa->handle('POST', "/api/forms/{$page}/inquiry", http_build_query($good), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
check($post('contact-en')[1]['Location'] === 'https://example.com/site/_wge/forms/en/sent.html' && $post('contact')[1]['Location'] === 'https://example.com/site/_wge/forms/sent.html', 'the answer is in the page\'s language, under the site\'s address (a folder of its host)');

// A file there that WGE did not write is never replaced.
$xDir = $tmp . '/occupied';
mkdir($xDir . '/_wge/forms', 0775, true);
file_put_contents($xDir . '/_wge/forms/sent.html', 'the site\'s own');
$xDb = TestDb::open('sqlite::memory:');
$xForms = new Forms($xDb, $format, $plain, $xDir, 'https://example.com/', $editor, [$editor], null, $now);
$xApi = new Api($xDb, $xDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $xForms->actionFor(...));
$call($xApi, '/api/pages/top/load', ['initialSource' => $contact]);
$call($xApi, '/api/pages/top/publish', ['revision' => 0]);
$xForms->writePages();
check(file_get_contents($xDir . '/_wge/forms/sent.html') === 'the site\'s own' && is_file($xDir . '/_wge/forms/error-busy.html'), 'a page of the site\'s own where "sent" goes is left as it is; the others are written');

// ------------------------------------------------- part 6: the longest a browser sends, and pages published another way

$gDb = TestDb::open('sqlite::memory:');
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
// fixed line in the log, without what was typed. (Made to refuse by SQLite's PRAGMA query_only.)
if (TestDb::sqliteOnly('a database made to refuse writes (SQLite\'s PRAGMA query_only)')) {
    $errors = $tmp . '/php-errors.log';
    $logWas = ini_set('error_log', $errors);
    $gDb->exec('PRAGMA query_only = ON');
    $busy = $gSend('two', ['name' => 'typed-name-7341', 't1' => 'typed-text-7341', 't2' => '']);
    $gDb->exec('PRAGMA query_only = OFF');
    ini_set('error_log', $logWas === false ? '' : $logWas);
    $logged = is_file($errors) ? (string) file_get_contents($errors) : '';
    check($busy === 'https://example.com/_wge/forms/error-busy.html' && str_contains($logged, 'wge: a contact form could not take a message') && !str_contains($logged, '7341'), 'the database not writing: "try later", and the log says so without what was typed');
}

// ------------------------------------------------- part 7: behind a front (Api's noForms, forms.md §8)
// Nothing takes what a form sends there: a source with a form is neither saved nor published, by any
// way in (a page made, a draft, a publish, with a request, at a set time, by cron); a page published
// with one before is written again as before, as a form that cannot send.

require_once __DIR__ . '/Schedules.php';
require_once __DIR__ . '/SvcAuth.php';

$fDb = TestDb::open('sqlite::memory:');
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
// (The front keeps its data in SQLite: editions are out of MySQL's scope, mysql.md §3.5.)
if (TestDb::sqliteOnly('trusted-front.php, whose data is SQLite\'s (mysql.md §3.5)')) {
    $eData = $tmp . '/entry';
    mkdir($eData, 0775, true);
    $eKey = random_bytes(32);
    file_put_contents($eData . '/svc.key', bin2hex($eKey));
    $eDb = TestDb::open('sqlite:' . $eData . '/wge.sqlite');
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
}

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
$mDb = TestDb::open('sqlite::memory:');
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
// Recipients only added (the import of Contact Form 7's forms, wp-plugin-data.md §2.13; the review of
// D2c, low-1): POST …/notify/add adds to the recipients as they are when it is written, in one write,
// and changes nothing else, so that another admin's change made meanwhile is kept, not written over.
[$status, $body] = $mReq('POST', '/api/inquiries/notify/add', ['to' => ['new@example.com', 'STAFF@example.com']], 'admin');
check($status === 200 && $body['to'] === ['admin@example.jp', 'staff@example.com', 'new@example.com'] && $body['on'] === true && $body['content'] === false && ($body['added'] ?? null) === ['new@example.com'], 'recipients added: after those there, one there (letter case aside) once, on and content as they are: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
$mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['replaced@example.com'], 'content' => true], 'admin');
[$status, $body] = $mReq('POST', '/api/inquiries/notify/add', ['to' => ['owner@example.com']], 'admin');
check($status === 200 && $body['to'] === ['replaced@example.com', 'owner@example.com'] && $body['content'] === true, 'another admin\'s change meanwhile is kept (the recipients taken out stay out, content as they set it): ' . json_encode($body, JSON_UNESCAPED_UNICODE));
check(str_contains((string) file_get_contents($mAudit), '"path":"/api/inquiries/notify/add"'), 'the addition is in the record of changes');
foreach ([
    'six in all' => [['to' => ['b1@example.com', 'b2@example.com', 'b3@example.com', 'b4@example.com', 'b5@example.com']], 422, 'too-many'],
    'not an address' => [['to' => ['a@b']], 422, 'invalid-address'],
    'a header slipped in' => [['to' => ["a@example.com\r\nBcc: evil@example.com"]], 422, 'invalid-address'],
    'none' => [['to' => []], 400, 'bad-request'],
    'something more' => [['to' => ['x@example.com'], 'content' => false], 400, 'bad-request'],
] as $what => [$input, $code, $reason]) {
    [$status, $body] = $mReq('POST', '/api/inquiries/notify/add', $input, 'admin');
    check($status === $code && ($body['problem'] ?? $body['reason']) === $reason, "adding: {$what}: refused ({$status} " . json_encode($body, JSON_UNESCAPED_UNICODE) . ')');
}
[$s7] = $mReq('POST', '/api/inquiries/notify/add', ['to' => ['editor@example.com']], 'editor');
check($s7 === 403 && $mNotices->settings()['to'] === ['replaced@example.com', 'owner@example.com'], 'an editor may not add; nothing added by the refusals');
[$status] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp', 'staff@example.com'], 'content' => false], 'admin');
check($status === 200, 'and back as they were');
// The settings' screen saves with the hash it read (as the rules): an addition (or another admin's
// save) made meanwhile is not written over; it is told to read them again.
[, $read] = $mReq('GET', '/api/inquiries/notify', null, 'admin');
check(is_string($read['hash'] ?? null) && strlen($read['hash']) === 64, 'the settings come with their hash');
$mReq('POST', '/api/inquiries/notify/add', ['to' => ['added@example.com']], 'admin');
[$status, $body] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true, 'expectedHash' => $read['hash']], 'admin');
check($status === 409 && $body['reason'] === 'notify-changed' && $body['message'] !== '' && $mNotices->settings()['to'] === ['admin@example.jp', 'staff@example.com', 'added@example.com'] && $mNotices->settings()['content'] === false, 'saved with the hash read before the addition: refused (409), the addition kept: ' . json_encode($body, JSON_UNESCAPED_UNICODE));
[, $again] = $mReq('GET', '/api/inquiries/notify', null, 'admin');
[$status, $body] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp', 'staff@example.com'], 'content' => false, 'expectedHash' => $again['hash']], 'admin');
check($status === 200 && $body['to'] === ['admin@example.jp', 'staff@example.com'] && $body['hash'] !== $again['hash'], 'read again, saved; the answer has the new hash');
[$status] = $mReq('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp', 'staff@example.com'], 'content' => false, 'expectedHash' => 'x'], 'admin');
check($status === 400, 'a hash that is not one: refused');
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
$cantDb = TestDb::open('sqlite::memory:');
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
// so in a fixed line, without what was typed. (Broken by a view of SQLite's in its place.)
if (TestDb::sqliteOnly('a table broken by a view in its place (SQLite\'s CREATE VIEW)')) {
    $brokenDb = TestDb::open('sqlite::memory:');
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
}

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
$cDb = TestDb::open('sqlite:' . $cData . '/wge.sqlite');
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
    $proc = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'sendmail_path=' . $catchMail($cCaught), ...TestDb::entryArgs($cData), __DIR__ . '/standalone-entry.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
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
// The page a form answers with, as the entry wrote it (the forms given the site's name, rendering.md
// §5.2), put back as the version before 2026-12-12 wrote it: --rebuild writes it again with the name.
$cSent = $cData . '/site/_wge/forms/sent.html';
$cSentBefore = (string) @file_get_contents($cSent);
file_put_contents($cSent, str_replace('<title>送信しました – 合成の祭</title>', '<title>送信しました</title>', $cSentBefore));
$cSentOld = (string) file_get_contents($cSent);
[$code] = $entry(['--rebuild'], ['WGE_MAIL_FROM' => 'info@example.org']);
check($code === 0 && count($readCaught($cCaught)) === 1, 'another sender\'s address is taken (and --rebuild sends nothing)');
check(str_contains($cSentBefore, '<title>送信しました – 合成の祭</title>') && str_contains($cSentOld, '<title>送信しました</title>') && file_get_contents($cSent) === $cSentBefore, 'standalone-entry.php writes the pages a form answers with titled with the site\'s name, and --rebuild writes one written before again');

// ------------------------------------------------- part 11: the forms' rules (FormRules.php, docs/design/rules.md, nocode-plugins.md §5)

// The shared cases (fixtures/rules.json), run by rules-core.mjs too.
$rulesFixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/rules.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($rulesFixture['cases'] as $c) {
    [$doc, $problem] = FormRules::read($c['source']);
    check($problem === $c['error'] && ($doc === null) === ($c['error'] !== null), "rules.json: {$c['name']}: " . json_encode($problem, JSON_UNESCAPED_UNICODE));
}
foreach ($rulesFixture['refs']['cases'] as $c) {
    $found = FormRules::refs($c['rules'], $rulesFixture['refs']['forms'], $rulesFixture['refs']['types']);
    check($found === $c['problems'], "rules.json refs: {$c['name']}: " . json_encode($found, JSON_UNESCAPED_UNICODE));
}
check(count($rulesFixture['cases']) >= 60 && count($rulesFixture['refs']['cases']) >= 9, 'the shared cases are all there');

// The conditions: each comparison with each kind of field, as kept (a check box "on" or empty; a field
// the message has not is empty; the value compared without the spaces at its ends; no conditions: every message).
$kept = [
    ['name' => 'name', 'label' => 'お名前', 'type' => 'text', 'value' => '合成 花子'],
    ['name' => 'email', 'label' => 'メールアドレス', 'type' => 'email', 'value' => 'hanako@example.com'],
    ['name' => 'tel', 'label' => '電話番号', 'type' => 'tel', 'value' => ''],
    ['name' => 'kind', 'label' => '種類', 'type' => 'select', 'value' => '模擬店'],
    ['name' => 'message', 'label' => '紹介', 'type' => 'textarea', 'value' => "焼きそばを出します。\n2 行目"],
    ['name' => 'agree', 'label' => '同意する', 'type' => 'checkbox', 'value' => 'on'],
    ['name' => 'news', 'label' => 'お知らせ', 'type' => 'checkbox', 'value' => ''],
];
$c = static fn (string $field, string $is, ?string $value = null): array => ['field' => $field, 'is' => $is] + ($value === null ? [] : ['value' => $value]);
$meets = [
    'text equals' => [$c('name', 'equals', '合成 花子'), true], 'text equals another' => [$c('name', 'equals', '合成'), false],
    'text contains' => [$c('name', 'contains', '花子'), true], 'text filled' => [$c('name', 'filled'), true], 'text empty' => [$c('name', 'empty'), false],
    'e-mail equals' => [$c('email', 'equals', 'hanako@example.com'), true], 'e-mail contains the domain' => [$c('email', 'contains', '@example.com'), true],
    'e-mail equals in capitals (as typed only)' => [$c('email', 'equals', 'HANAKO@example.com'), false],
    'telephone empty' => [$c('tel', 'empty'), true], 'telephone filled' => [$c('tel', 'filled'), false], 'telephone contains' => [$c('tel', 'contains', '090'), false],
    'choice equals' => [$c('kind', 'equals', '模擬店'), true], 'choice equals another' => [$c('kind', 'equals', '展示'), false],
    'choice equals, the value with spaces round it' => [$c('kind', 'equals', ' 模擬店　'), true], 'choice contains' => [$c('kind', 'contains', '模擬'), true],
    'long text contains a word of its second line' => [$c('message', 'contains', '2 行目'), true], 'long text equals one line of it' => [$c('message', 'equals', '焼きそばを出します。'), false],
    'check box checked: filled' => [$c('agree', 'filled'), true], 'check box checked: empty' => [$c('agree', 'empty'), false],
    'check box not checked: empty' => [$c('news', 'empty'), true], 'check box not checked: filled' => [$c('news', 'filled'), false],
    'check box compared as "on"' => [$c('agree', 'equals', 'on'), true],
    'a field the message has not: empty' => [$c('age', 'empty'), true], 'a field the message has not: filled' => [$c('age', 'filled'), false],
    'a field the message has not: contains' => [$c('age', 'contains', 'x'), false],
];
foreach ($meets as $what => [$condition, $expected]) {
    check(FormRules::meets(['if' => ['all' => [$condition]]], $kept) === $expected, "a condition: {$what}");
}
check(FormRules::meets([], $kept) && FormRules::meets(['if' => ['all' => [$c('name', 'filled'), $c('kind', 'equals', '模擬店')]]], $kept) && !FormRules::meets(['if' => ['all' => [$c('name', 'filled'), $c('kind', 'equals', '展示')]]], $kept), 'no conditions: every message; all: each must');
check(FormRules::meets(['if' => ['any' => [$c('tel', 'filled'), $c('kind', 'equals', '模擬店')]]], $kept) && !FormRules::meets(['if' => ['any' => [$c('tel', 'filled'), $c('kind', 'equals', '展示')]]], $kept), 'any: one is enough');

// A site with a form, data of one type, the notices, and its rules. The data folder is a folder of its own (rules.json).
$rData = $tmp . '/rules-site';
mkdir($rData, 0775, true);
$rDb = TestDb::open('sqlite:' . $rData . '/wge.sqlite');
$rSite = $rData . '/site';
$rTypes = Data::fromDeclaration(['version' => 1, 'types' => [[
    'id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true, 'max' => 40],
        ['name' => 'category', 'label' => '区分', 'type' => 'choice', 'values' => ['模擬店', '展示']],
        ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
        ['name' => 'contact', 'label' => '連絡先', 'type' => 'text'],
    ],
]]]);
$rLater = new Outbox();
$rNotices = new FormNotices($rDb, new Mail('noreply@example.com', '合成の祭', $transport), '合成の祭', $listUrl, 'Asia/Tokyo', $now, ['perHour' => 3], $rLater);
$rLate = ['api' => null, 'data' => null];
$rHook = null;
$rRulesOf = static function (array $limits, ?Outbox $later) use ($rDb, $rData, $rNotices, &$rLate, &$rHook, $now): FormRules {
    return new FormRules($rDb, $rData, $rNotices, static function () use (&$rLate): array {
        return $rLate;
    }, $now, $limits, $later, static function (string $point) use (&$rHook): void {
        if ($rHook !== null) {
            ($rHook)($point);
        }
    });
};
$rRules = $rRulesOf(['entriesPerHour' => 4], $rLater);
$rForms = new Forms($rDb, $format, $plain, $rSite, 'https://example.com/', $editor, [$editor], null, $now, notices: $rNotices, rules: $rRules);
$rApi = new Api($rDb, $rSite, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), data: $rTypes, formAction: $rForms->actionFor(...));
$rLate = ['api' => $rApi, 'data' => $rTypes];
$rAccounts = new Accounts($rDb, $now, hashOptions: $cheap);
foreach (['admin', 'editor', 'writer'] as $role) {
    $rAccounts->addUser($role, $role, $pw[$role]);
}
$rAudit = $tmp . '/rules-audit.jsonl';
$rSa = new Standalone($rAccounts, $rApi, $rDb, $packages, $rSite, [$editor], $rAudit, $now, copySamples: false, forms: $rForms, rules: $rRules);
$rJar = [];
$rReq = static function (string $method, string $target, ?array $body = null, ?string $as = null, bool $again = true) use ($rSa, &$rJar, &$rReq, $host, $editor, $pw): array {
    $h = ['host' => $host] + ($method === 'POST' ? ['x-wge-request' => '1', 'content-type' => 'application/json', 'origin' => $editor, 'sec-fetch-site' => 'same-origin'] : []);
    if ($as !== null && isset($rJar[$as])) {
        $h['cookie'] = '__Host-wge-session=' . $rJar[$as];
    }
    [$status, $replyHeaders, $out] = $rSa->handle($method, $target, $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $h);
    if ($as !== null && preg_match('/^__Host-wge-session=([^;]*)/', $replyHeaders['Set-Cookie'] ?? '', $m) === 1) {
        $rJar[$as] = $m[1];
    }
    if ($status === 401 && $as !== null && $again && isset($rJar[$as])) {
        $rReq('POST', '/api/login', ['name' => $as, 'password' => $pw[$as]], $as, false);
        return $rReq($method, $target, $body, $as, false);
    }
    return [$status, json_decode($out, true) ?? $out];
};
foreach (['admin', 'editor', 'writer'] as $role) {
    $rReq('POST', '/api/login', ['name' => $role, 'password' => $pw[$role]], $role);
}
$apply = <<<'SRC'
<Section>
  <Heading level="1">出展の申し込み</Heading>
  <Form name="apply">
    <Field type="text" name="name" label="お名前" required="true" />
    <Field type="email" name="email" label="メールアドレス" required="true" />
    <Field type="tel" name="tel" label="電話番号" />
    <Field type="select" name="kind" label="種類" options="模擬店|展示|飲食" />
    <Field type="textarea" name="message" label="紹介" />
    <Field type="checkbox" name="agree" label="同意する" />
    <Field type="text" name="contact" label="連絡先" />
    <Submit>申し込む</Submit>
  </Form>
</Section>

SRC;
$rReq('POST', '/api/pages/apply/load', ['initialSource' => $apply, 'meta' => ['title' => '出展の申し込み', 'path' => 'apply.html']], 'editor');
[$status] = $rReq('POST', '/api/pages/apply/publish', ['revision' => 0], 'editor');
check($status === 200 && count($rJar) === 3, 'a site with a form to apply for a stall, data of stalls, and its admin, editor and writer signed in');
$applicant = ['wge_trap' => '', 'name' => '合成 花子', 'email' => 'hanako@example.com', 'tel' => '090-0000-0000', 'kind' => '模擬店', 'message' => "焼きそばを出します。\r\n2 行目", 'agree' => 'on', 'contact' => '本部テント'];
$typedOnSite = ['合成 花子', 'hanako@example.com', '090-0000-0000', '焼きそば', '本部テント'];
$rAtAnswer = [];
$rSendTo = static function (Standalone $sa, Outbox $later, array $fields, string $form = 'apply', string $page = 'apply') use ($host, &$rAtAnswer, &$outbox): string {
    $sentBefore = count($outbox);
    [, $replyHeaders] = $sa->handle('POST', "/api/forms/{$page}/{$form}", http_build_query($fields), ['host' => $host, 'content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
    $rAtAnswer = ['queued' => $later->count(), 'sent' => count($outbox) - $sentBefore];
    $later->run();
    return $replyHeaders['Location'] ?? '';
};
$rSend = static fn (array $fields): string => $rSendTo($rSa, $rLater, $fields);
$rCount = static fn (string $table): int => $rDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '{$table}'")->fetchColumn() === false ? -1 : (int) $rDb->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
$rNewest = static fn (): int => (int) $rDb->query('SELECT MAX(id) FROM form_messages')->fetchColumn();
$rRuns = static fn (?int $message = null): array => $rCount('rule_runs') < 0 ? [] : $rDb->query('SELECT message, rule, action, state, reason, entry FROM rule_runs' . ($message === null ? '' : ' WHERE message = ' . $message) . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$rRun = static function (int $message, string $rule, string $action) use ($rRuns): array {
    foreach ($rRuns($message) as $row) {
        if ($row['rule'] === $rule && $row['action'] === $action) {
            return $row;
        }
    }
    return ['state' => null, 'reason' => null, 'entry' => null];
};
$rEntries = static fn (): array => $rDb->query("SELECT id, draft_source, published FROM pages WHERE id LIKE 'data-%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$rMarks = static function () use ($rReq): array {
    [, $body] = $rReq('GET', '/api/inquiries', null, 'editor');
    return array_column($body['inquiries'] ?? [], 'notice', 'id') + array_fill_keys(array_column($body['inquiries'] ?? [], 'id'), null);
};
$rSave = static function (?array $rules, string $as = 'admin') use ($rReq): array {
    [, $read] = $rReq('GET', '/api/rules', null, 'admin');
    return $rReq('POST', '/api/rules', ['rules' => $rules === null ? null : ['version' => 1, 'rules' => $rules], 'expectedHash' => $read['hash'] ?? null], $as);
};

// A site that has rules but no rules.json answers, writes and tells as one without them (as main):
// a twin made without FormRules takes the same messages.
$tData = $tmp . '/twin-site';
mkdir($tData, 0775, true);
$tDb = TestDb::open('sqlite:' . $tData . '/wge.sqlite');
$tLater = new Outbox();
$tNotices = new FormNotices($tDb, new Mail('noreply@example.com', '合成の祭', $transport), '合成の祭', $listUrl, 'Asia/Tokyo', $now, ['perHour' => 3], $tLater);
$tForms = new Forms($tDb, $format, $plain, $tData . '/site', 'https://example.com/', $editor, [$editor], null, $now, notices: $tNotices);
$tApi = new Api($tDb, $tData . '/site', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), data: $rTypes, formAction: $tForms->actionFor(...));
$tSa = new Standalone(new Accounts($tDb, $now, hashOptions: $cheap), $tApi, $tDb, $packages, $tData . '/site', [$editor], null, $now, copySamples: false, forms: $tForms);
$call($tApi, '/api/pages/apply/load', ['initialSource' => $apply, 'meta' => ['title' => '出展の申し込み', 'path' => 'apply.html']]);
$call($tApi, '/api/pages/apply/publish', ['revision' => 0]);
$tables = static fn (PDO $db): array => $db->query("SELECT type || ' ' || name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$messages = static fn (PDO $db): array => $db->query('SELECT id, page, form, at, fields, read_at FROM form_messages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
// (The people signed in to the rules' site have tables of their own: compared is what is made from here.)
$rTablesBefore = $tables($rDb);
$tTablesBefore = $tables($tDb);
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true]);
$tNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true]);
$clock += 1_000;
$before = count($outbox);
$l1 = $rSend($applicant);
$l2 = $rSendTo($tSa, $tLater, $applicant);
$pair = array_slice($outbox, $before);
check($l1 === $sent && $l2 === $sent && count($pair) === 2 && $pair[0]['subject'] === $pair[1]['subject'] && $pair[0]['body'] === $pair[1]['body'] && $pair[0]['headers'] === $pair[1]['headers'], 'no rules.json: the visitor is answered as without rules, and the notice is the same mail');
$made = array_values(array_diff($tables($rDb), $rTablesBefore));
check($made === array_values(array_diff($tables($tDb), $tTablesBefore)) && in_array('table form_messages', $made, true) && $messages($rDb) === $messages($tDb) && $rCount('rule_runs') === -1, 'and the database has the same tables made and the same message; no record of rules: ' . json_encode($made));
check(array_values(array_diff(scandir($rData) ?: [], ['.', '..'])) === array_values(array_diff(scandir($tData) ?: [], ['.', '..'])) && !is_file($rData . '/rules.json'), 'and nothing more in the data folder');
$tDb = $tNotices = $tForms = $tApi = $tSa = null;

// Admins only (the notices' settings are): editors and writers neither see nor change them, nor test them.
[$s1, $b1] = $rReq('GET', '/api/rules', null, 'editor');
[$s2] = $rReq('GET', '/api/rules', null, 'writer');
[$s3] = $rReq('POST', '/api/rules', ['rules' => null, 'expectedHash' => null], 'editor');
[$s4] = $rReq('POST', '/api/rules/test', ['form' => 'apply', 'values' => []], 'editor');
[$s5] = $rReq('GET', '/api/rules');
[$s6] = $rReq('GET', '/api/rules/test', null, 'admin');
check([$s1, $s2, $s3, $s4, $s5, $s6] === [403, 403, 403, 403, 401, 403] && $b1['need'] === 'admin', 'the rules are admins\' only: editors 403, writers 403, nobody 401, no GET of the test');
// A plugin's rule turned off or back on (A9): the admins' too; here, without plugins, none to turn (404).
$a9Body = ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => str_repeat('0', 64)];
[$s1] = $rReq('POST', '/api/rules/plugin', $a9Body, 'editor');
[$s2] = $rReq('POST', '/api/rules/plugin', $a9Body, 'writer');
[$s3] = $rReq('POST', '/api/rules/plugin', $a9Body);
[$s4] = $rReq('GET', '/api/rules/plugin', null, 'admin');
[$s5] = $rReq('POST', '/api/rules/plugin', $a9Body, 'admin');
check([$s1, $s2, $s3, $s4, $s5] === [403, 403, 401, 403, 404], 'a plugin\'s rule is turned off by admins only: editors and writers 403, nobody 401, no GET; an admin, without plugins, 404: ' . json_encode([$s1, $s2, $s3, $s4, $s5]));
[$status, $body] = $rReq('GET', '/api/rules', null, 'admin');
$formShown = $body['forms'][0] ?? [];
check($status === 200 && $body['rules'] === null && $body['hash'] === null && $body['problems'] === [] && ($formShown['name'] ?? null) === 'apply' && array_column($formShown['fields'] ?? [], 'type', 'name') === ['name' => 'text', 'email' => 'email', 'tel' => 'tel', 'kind' => 'select', 'message' => 'textarea', 'agree' => 'checkbox', 'contact' => 'text'], 'an admin sees no rules yet, and the forms published with their fields');
check(($formShown['pages'] ?? null) === [['id' => 'apply', 'title' => '出展の申し込み']] && ($formShown['fields'][3]['options'] ?? null) === ['模擬店', '展示', '飲食'] && array_column($body['types'], 'id') === ['stall'] && $body['notify']['on'] === true && $body['notify']['to'] === ['admin@example.jp'], 'the page each is on, a choice\'s options, the data types, and the notices\' settings');

// Saving: the form, the rules as they are read, what they copy, and the hash read.
$stall = [
    'id' => 'stall', 'label' => '模擬店の申し込み', 'enabled' => true, 'on' => ['form' => 'apply'],
    'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '模擬店']]],
    'do' => [
        ['action' => 'notify', 'subject' => '模擬店の申し込みがありました', 'fields' => ['name', 'kind']],
        ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'category' => 'kind', 'about' => 'message', 'contact' => 'contact']],
    ],
];
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => [$stall]]], 'admin');
check($status === 400 && $body['reason'] === 'bad-request', 'without the hash read: 400');
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 2, 'rules' => [$stall]], 'expectedHash' => null], 'admin');
check($status === 422 && $body['reason'] === 'rules-invalid' && $body['at'] === 'version' && $body['message'] === '1 にしてください', 'rules that are not right: 422, where and why');
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => [['do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'about' => 'email']]]] + $stall]], 'expectedHash' => null], 'admin');
check($status === 422 && $body['code'] === 'copy-private' && $body['rule'] === 0 && $body['at'] === 'rules[0].do[0].map.about' && str_contains($body['message'], 'メールアドレスの欄のため、データにコピーできません') && !is_file($rData . '/rules.json'), 'a rule copying the e-mail address into data is refused, and nothing written');
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => [['do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['contact' => 'tel']]]] + $stall]], 'expectedHash' => null], 'admin');
check($status === 422 && $body['code'] === 'copy-private' && str_contains($body['message'], '電話番号の欄のため'), 'and the telephone number');
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => [$stall]], 'expectedHash' => null], 'admin');
$bytes = is_file($rData . '/rules.json') ? (string) file_get_contents($rData . '/rules.json') : '';
check($status === 200 && $body['hash'] === hash('sha256', $bytes) && json_decode($bytes, true) === ['version' => 1, 'rules' => [$stall]] && $body['problems'] === [] && !is_dir($rData . '/history'), 'the rules are saved to rules.json with their hash; nothing before to keep');
check(($body['forms'][0]['name'] ?? null) === 'apply' && array_column($body['types'], 'id') === ['stall'] && isset($body['notify'], $body['runs']), 'and the answer says all GET says (the screen goes on from it)');
[$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => []], 'expectedHash' => null], 'admin');
check($status === 409 && $body['reason'] === 'rules-changed' && $body['hash'] === hash('sha256', $bytes) && (string) file_get_contents($rData . '/rules.json') === $bytes, 'saved over with an old hash: 409, and the rules as they were');
check(str_contains((string) file_get_contents($rAudit), '"path":"/api/rules"'), 'the change is in the record of changes');
// The rules before cannot be kept (here history/ is a file; the folder full alike): refused as storage,
// said in JSON, the rules as they were (the review of #196). Before, the request ended in an exception.
file_put_contents($rData . '/history', 'not a folder');
try {
    [$status, $body] = $rReq('POST', '/api/rules', ['rules' => ['version' => 1, 'rules' => []], 'expectedHash' => hash('sha256', $bytes)], 'admin');
} catch (\Throwable $e) {
    [$status, $body] = [get_class($e), ['message' => $e->getMessage()]];
}
check($status === 500 && ($body['reason'] ?? null) === 'storage' && (string) file_get_contents($rData . '/rules.json') === $bytes, 'the rules before not kept: 500 storage, the rules as they were: ' . json_encode([$status, $body]));
unlink($rData . '/history');

// A message that meets the rule: the draft, then one notice in the rule's words. The notices do not put
// in what was typed until the setting says so, and then only the fields the rule names.
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);
$clock += 3_600_000;
$before = count($outbox);
$messagesBefore = $rCount('form_messages');
check($rSend($applicant) === $sent && $rAtAnswer === ['queued' => 1, 'sent' => 0], 'a message that meets the rule: the visitor is answered as sent, before the rule runs (' . json_encode($rAtAnswer) . ')');
$id = $rNewest();
$mail = $outbox[$before] ?? $none;
check(count($outbox) === $before + 1 && $decodeWords($mail['subject']) === '【合成の祭】模擬店の申し込みがありました' && $mail['to'] === 'admin@example.jp' && !isset($mail['headers']['Reply-To']), 'one notice, in the rule\'s words, to the notices\' recipients');
check(str_contains($mail['body'], 'ルール「模擬店の申し込み」の条件に合ったため') && str_contains($mail['body'], 'データ「出展」の下書きを作成しました（公開はしていません）。') && str_contains($mail['body'], $listUrl . '#i=' . $id), 'it says which rule, the draft it made, and links to the message');
check(array_filter($typedOnSite, static fn (string $t): bool => str_contains($mail['body'] . $mail['subject'], $t)) === [], 'and nothing of what was typed: the setting not to put it in wins over the rule\'s fields');
$entries = $rEntries();
$expected = "{\n  \"v\": 1,\n  \"fields\": {\n    \"name\": \"合成 花子\",\n    \"category\": \"模擬店\",\n    \"about\": \"焼きそばを出します。\\n2 行目\",\n    \"contact\": \"本部テント\"\n  }\n}\n";
check(count($entries) === 1 && preg_match('/^data-stall-[0-9a-f]{4}$/D', $entries[0]['id']) === 1 && $entries[0]['published'] === null && $entries[0]['draft_source'] === $expected, 'a draft of a stall, named by four hex digits, not published, its fields in the type\'s order as the editor writes them: ' . json_encode($entries));
check(count($entries) === 1 && !str_contains((string) $entries[0]['draft_source'], 'hanako') && !str_contains((string) $entries[0]['draft_source'], '090'), 'neither the e-mail address nor the telephone number is in it');
check($rRuns($id) === [['message' => $id, 'rule' => 'stall', 'action' => 'entry', 'state' => 'ok', 'reason' => null, 'entry' => $entries[0]['id'] ?? 'none'],['message' => $id, 'rule' => 'stall', 'action' => 'notify', 'state' => 'ok', 'reason' => null, 'entry' => null]], 'what the rule did is recorded: ' . json_encode($rRuns($id)));
check(array_filter($typedOnSite, static fn (string $t): bool => str_contains(json_encode($rRuns(), JSON_UNESCAPED_UNICODE), $t)) === [], 'with nothing of what was typed');
check($rCount('form_messages') === $messagesBefore + 1 && count($rRuns()) === 2, 'the draft is no message and sets off no rule (a rule never sets off another)');
check($rMarks()[$id] === 'sent' && $rDb->query('SELECT first, last, count FROM form_notices ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) === ['first' => $id, 'last' => $id, 'count' => 1], 'the list marks it told of, by the notices\' record');
// The editor's list of data has it, to be published by a person.
[$status, $listed] = $rReq('GET', '/api/pages', null, 'editor');
check($status === 200 && str_contains(json_encode($listed, JSON_UNESCAPED_UNICODE), (string) ($entries[0]['id'] ?? 'none')),'and the draft is listed for those who edit (data is everyone\'s who edits)');

// A message that does not meet it: no draft, and the built-in notice as without rules.
$clock += 1_000;
$rSend(['kind' => '展示'] + $applicant);
$mail = $outbox[$before + 1] ?? $none;
check(count($outbox) === $before + 2 && $decodeWords($mail['subject']) === '【合成の祭】お問い合わせが届きました' && count($rEntries()) === 1 && count($rRuns()) === 2, 'a message that does not meet it: the built-in notice, no draft, nothing recorded');

// What was typed, when the setting says so: only the fields the rule names; Reply-To from those only.
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => true]);
$clock += 3_600_000;
$before = count($outbox);
$rSend($applicant);
$mail = $outbox[$before] ?? $none;
check(str_contains($mail['body'], "―― お問い合わせの内容 ――\nお名前：合成 花子\n種類：模擬店\n―― ここまで ――\n") && !str_contains($mail['body'], 'hanako@example.com') && !str_contains($mail['body'], '本部テント') && !isset($mail['headers']['Reply-To']), 'with the setting on: the fields the rule names, no other; no Reply-To without the address');
$rSave([['do' => [['action' => 'notify', 'subject' => '模擬店の申し込みがありました', 'fields' => ['email', 'name']], $stall['do'][1]]] + $stall]);
$clock += 1_000;
$rSend($applicant);
$mail = $outbox[$before + 1] ?? $none;
check(($mail['headers']['Reply-To'] ?? null) === 'hanako@example.com' && str_contains($mail['body'], "お名前：合成 花子\nメールアドレス：hanako@example.com\n―― ここまで ――"), 'a rule that names the address: Reply-To, the fields in the form\'s order');
$rSave([$stall]);
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);

// One e-mail a message: the first rule's notice; a later rule's notice is not sent.
$every = ['id' => 'every', 'label' => 'すべての申し込み', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '申し込みがありました', 'fields' => []]]];
$rSave([$stall, $every]);
$clock += 3_600_000;
$before = count($outbox);
$rSend($applicant);
$id = $rNewest();
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】模擬店の申し込みがありました', 'two rules that both meet: one e-mail, the first rule\'s');
check($rRun($id, 'stall', 'notify')['state'] === 'ok' && $rRun($id, 'every', 'notify')['state'] === 'skipped' && $rRun($id, 'every', 'notify')['reason'] === 'one-mail', 'the second is recorded as not sent, one e-mail being sent already');
$clock += 1_000;
$rSend(['kind' => '展示'] + $applicant);
check(count($outbox) === $before + 2 && $decodeWords(($outbox[$before + 1] ?? $none)['subject']) === '【合成の祭】申し込みがありました', 'a message only the second meets: its notice');

// The hour's limit is the notices': the rules' notices count in it, a message past it waits, and the
// next notice tells of those that waited with it, together, without what was typed.
$clock += 1_000;
$rSend(['kind' => '展示'] + $applicant);
check(count($outbox) === $before + 3 && str_contains(($outbox[$before + 2] ?? $none)['body'], '上限（3 通）に達しました'), 'the third notice of the hour (two of them rules\') says the hour\'s are used up');
$clock += 1_000;
$entriesBefore = count($rEntries());
$rSend($applicant);
$held = $rNewest();
check(count($outbox) === $before + 3 && count($rEntries()) === $entriesBefore + 1 && $rRun($held, 'stall', 'notify')['state'] === 'skipped' && $rRun($held, 'stall', 'notify')['reason'] === 'held' && $rMarks()[$held] === 'held', 'past the hour\'s limit: the draft is made, the notice waits (held), as a message without rules would');
$clock += 3_600_000;
$rSend(['name' => '合成 次郎'] + $applicant);
$next = $rNewest();
$mail = $outbox[$before + 3] ?? $none;
check(count($outbox) === $before + 4 && $decodeWords($mail['subject']) === '【合成の祭】お問い合わせが 2 件届きました' && !str_contains($mail['body'], '合成 次郎') && !str_contains($mail['body'], '合成 花子'), 'the next message that meets the rule, with one waiting: one notice of the two, together, without what was typed');
check($rRun($next, 'stall', 'notify')['reason'] === 'together' && $rMarks()[$held] === 'sent' && $rMarks()[$next] === 'sent', 'the rule\'s notice is recorded as told together; both are marked told of');
check($rNotices->cronStep() === [], 'and cron has none left to tell of');

// The built-in notices off: a rule's notice is sent all the same, to the recipients there are, within the
// hour's limit; past it, not sent (nothing tells of it later), and not marked.
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => false, 'to' => ['admin@example.jp'], 'content' => false]);
$rSave([$stall]);
$clock += 3_600_000;
$before = count($outbox);
foreach (['一郎', '二郎', '三郎', '四郎'] as $name) {
    $clock += 1_000;
    $rSend(['name' => '合成 ' . $name] + $applicant);
}
$last = $rNewest();
check(count($outbox) === $before + 3 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】模擬店の申し込みがありました' && str_contains(($outbox[$before + 2] ?? $none)['body'], '上限が空くまで、ルールによるメール通知は送信しません'), 'off: the rules\' notices go, three in the hour, the third saying no more will');
check($rRun($last, 'stall', 'notify')['state'] === 'failed' && $rRun($last, 'stall', 'notify')['reason'] === 'limit' && $rMarks()[$last] === null && $rMarks()[$last - 1] === 'sent', 'the fourth: not sent, recorded as such, no mark (the built-in notices are off)');
$clock += 3_600_000;
check($rNotices->cronStep() === [] && count($outbox) === $before + 3, 'and cron does not send it later');
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => false, 'to' => [], 'content' => false]);
$rSend($applicant);
check(count($outbox) === $before + 3 && $rRun($rNewest(), 'stall', 'notify')['reason'] === 'no-recipients', 'no recipients: nothing sent, recorded as such');
$rNotices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);

// An e-mail address or a telephone number never goes into data: told by the field as the message
// kept it, whatever rules.json says. A field that was a line of text when the rule was saved, and
// takes an e-mail address now, is not copied.
$clock += 3_600_000;
$rReq('POST', '/api/pages/apply/draft', ['source' => str_replace('<Field type="text" name="contact"', '<Field type="email" name="contact"', $apply), 'baseRevision' => 0], 'editor');
[$status] = $rReq('POST', '/api/pages/apply/publish', ['revision' => 1], 'editor');
$entriesBefore = count($rEntries());
$rSend(['contact' => 'office@example.com'] + $applicant);
$id = $rNewest();
check($status === 200 && count($rEntries()) === $entriesBefore && $rRun($id, 'stall', 'entry')['state'] === 'failed' && $rRun($id, 'stall', 'entry')['reason'] === 'copy-private:contact', 'the field now takes an e-mail address: no draft, recorded (the copy is refused as it runs)');
check(!str_contains(json_encode($rDb->query("SELECT draft_source FROM pages WHERE id LIKE 'data-%'")->fetchAll(PDO::FETCH_COLUMN)), 'office@example.com') && $rRun($id, 'stall', 'notify')['state'] === 'ok', 'the address is in no data; the notice goes');
[, $body] = $rReq('GET', '/api/rules', null, 'admin');
check(($body['problems'][0]['code'] ?? null) === 'copy-private' && $body['problems'][0]['blocking'] === true && ($body['runs']['stall']['failed'][0]['reason'] ?? null) === 'copy-private:contact', 'the screen says the rule copies an address now, and the draft that was not made');
file_put_contents($rData . '/rules.json', json_encode(['version' => 1, 'rules' => [['do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'about' => 'email']]]] + $stall]]));
$clock += 1_000;
$rSend(['contact' => 'office@example.com'] + $applicant);
check($rRun($rNewest(), 'stall', 'entry')['reason'] === 'copy-private:email' && count($rEntries()) === $entriesBefore, 'rules.json written by hand to copy the address: no draft either');
$rReq('POST', '/api/pages/apply/draft', ['source' => $apply, 'baseRevision' => 1], 'editor');
$rReq('POST', '/api/pages/apply/publish', ['revision' => 2], 'editor');
$rSave([$stall]);

// Data as the type says: a value the type does not take makes no draft; the drafts of an hour, and the
// data there is, have their limits.
$food = ['id' => 'food', 'label' => '飲食の申し込み', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '飲食']]], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'category' => 'kind']]]];
$rSave([$stall, $food]);
$clock += 3_600_000;
$entriesBefore = count($rEntries());
$rSend(['kind' => '飲食'] + $applicant);
check($rRun($rNewest(), 'food', 'entry')['reason'] === 'invalid:category' && count($rEntries()) === $entriesBefore, 'a choice the type has not (飲食): no draft, the field named');
$clock += 1_000;
$rSend(['name' => str_repeat('長', 41)] + $applicant);
check($rRun($rNewest(), 'stall', 'entry')['reason'] === 'invalid:name' && count($rEntries()) === $entriesBefore, 'a name longer than the type takes: no draft');
foreach (range(1, 5) as $n) {
    $clock += 1_000;
    $rSend(['name' => "店 {$n}"] + $applicant);
}
check(count($rEntries()) === $entriesBefore + 4 && $rRun($rNewest(), 'stall', 'entry')['reason'] === 'limit-hour', 'four drafts an hour (here): the fifth is not made, recorded so');
$clock += 3_600_000;
$total = count($rEntries());
$rAll = $rRulesOf(['entries' => $total + 1], null);
$rAllForms = new Forms($rDb, $format, $plain, $rSite, 'https://example.com/', $editor, [$editor], null, $now, notices: $rNotices, rules: $rAll);
$rAllForms->receive('apply', 'apply', http_build_query($applicant), ['content-type' => 'application/x-www-form-urlencoded']);
$rAllForms->receive('apply', 'apply', http_build_query($applicant), ['content-type' => 'application/x-www-form-urlencoded']);
check(count($rEntries()) === $total + 1 && $rRun($rNewest(), 'stall', 'entry')['reason'] === 'limit-all', 'past the drafts the rules may leave unlooked at (all of this site\'s data is theirs): no draft');

// A rule that fails never changes the visitor's answer: the message is kept, and the notice goes.
$clock += 3_600_000;
$rHook = static function (string $point): void {
    throw new \RuntimeException('a draft could not be made: typed-value-7731');
};
$errors = $tmp . '/rule-errors.log';
$logWas = ini_set('error_log', $errors);
$before = count($outbox);
$kept = $rCount('form_messages');
$location = $rSend(['name' => 'typed-value-7731'] + $applicant);
ini_set('error_log', $logWas === false ? '' : $logWas);
$rHook = null;
$logged = is_file($errors) ? (string) file_get_contents($errors) : '';
check($location === $sent && $rCount('form_messages') === $kept + 1 && count($outbox) === $before + 1 && str_contains($logged, 'wge: a form rule could not run') && !str_contains($logged, '7731'), 'a rule that throws: the visitor is told it was sent, the message is kept, the notice goes, the log a fixed line (' . trim($logged) . ')');
[, $body] = $rReq('GET', '/api/rules', null, 'admin');
check(($body['runs']['stall']['failed'][0] ?? null) === ['action' => 'entry', 'at' => $clock, 'reason' => 'error'], 'the draft cut off by an error is said to have failed (it is not left pending)');
// A draft whose request was stopped before it settled (PHP killed: here its row written as it would be left).
$rDb->prepare("INSERT INTO rule_runs (at, message, rule, action, state, reason, entry) VALUES (?, ?, 'stall', 'entry', 'pending', NULL, NULL)")->execute([$clock, $rNewest()]);
$clock += 200_000;
[, $body] = $rReq('GET', '/api/rules', null, 'admin');
check(($body['runs']['stall']['failed'][0] ?? null) === ['action' => 'entry', 'at' => $clock - 200_000, 'reason' => 'stopped'], 'a draft left pending is said to have stopped');
// Each action on its own: a draft that throws before the notice of the same rule leaves the notice to go.
$entryFirst = ['id' => 'entry-first', 'label' => '下書きが先', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']], ['action' => 'notify', 'subject' => '下書きのあとの通知', 'fields' => []]]];
$rSave([$entryFirst]);
$clock += 3_600_000;
$rHook = static function (string $point): void {
    throw new \RuntimeException('a draft could not be made');
};
$before = count($outbox);
$logWas = ini_set('error_log', $errors);
$rSend($applicant);
ini_set('error_log', $logWas === false ? '' : $logWas);
$rHook = null;
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】下書きのあとの通知' && $rRun($rNewest(), 'entry-first', 'notify')['state'] === 'ok', 'a draft that throws first: the notice after it in the same rule still goes, in its words');

// Ten actions a message at most, all its rules together: four rules of three drafts each make ten, the rest not run.
$many = array_map(static fn (int $n): array => ['id' => "many-{$n}", 'label' => "多くの下書き {$n}", 'on' => ['form' => 'apply'], 'do' => array_fill(0, 3, ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']])], range(1, 4));
$rSave($many);
$clock += 3_600_000;
$rMany = $rRulesOf(['entriesPerHour' => 60], null);
$rManyForms = new Forms($rDb, $format, $plain, $rSite, 'https://example.com/', $editor, [$editor], null, $now, notices: $rNotices, rules: $rMany);
$entriesBefore = count($rEntries());
$rManyForms->receive('apply', 'apply', http_build_query($applicant), ['content-type' => 'application/x-www-form-urlencoded']);
$states = array_count_values(array_map(static fn (array $r): string => $r['state'] . ':' . ($r['reason'] ?? ''), $rRuns($rNewest())));
// Past them nothing more is looked at, and what was not run is one row (the review of ⑤b, 6: 1,500 rows a message before).
check(count($rEntries()) === $entriesBefore + 10 && $states === ['ok:' => 10, 'skipped:too-many' => 1] && array_column(array_slice($rRuns($rNewest()), 10), 'rule') === ['many-4'], 'ten actions a message at most: ten drafts, the rest not run, recorded in one row: ' . json_encode($states));
$rSave([$stall, $food]);

// A rule never runs inside another: a message taken while a rule runs (here, from its draft) is told of
// as without rules (run at once: no Outbox).
$rNow = $rRulesOf([], null);
$rNowForms = new Forms($rDb, $format, $plain, $rSite, 'https://example.com/', $editor, [$editor], null, $now, notices: $rNotices, rules: $rNow);
$nested = null;
$rHook = static function (string $point) use (&$rHook, &$nested, $rNowForms, $applicant, $rNewest): void {
    $rHook = null;
    $rNowForms->receive('apply', 'apply', http_build_query(['name' => '入れ子'] + $applicant), ['content-type' => 'application/x-www-form-urlencoded']);
    $nested = $rNewest();
};
$clock += 3_600_000;
$before = count($outbox);
$logWas = ini_set('error_log', $errors);
$rNowForms->receive('apply', 'apply', http_build_query($applicant), ['content-type' => 'application/x-www-form-urlencoded']);
ini_set('error_log', $logWas === false ? '' : $logWas);
$outer = $nested === null ? 0 : $nested - 1;
check($nested !== null && $rRuns($nested) === [] && $rRun($outer, 'stall', 'entry')['state'] === 'ok', 'a message taken while a rule runs sets off no rule; the first message\'s rule runs through');
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが 2 件届きました' && $rRun($outer, 'stall', 'notify')['reason'] === 'together' && str_contains((string) file_get_contents($errors), 'wge: a form rule was set off inside another; not run'), 'the message inside is told of by the built-in notice (of both, as without rules), and the log says why its rules did not run');

// The test: what the rules would do with a message, from the rules saved or those on the screen. Nothing
// is sent, made or written.
$clock += 3_600_000;
$state = static fn (): array => [count($outbox), $rCount('rule_runs'), $rCount('form_notices'), $rCount('form_messages'), count($rEntries()), (string) file_get_contents($rData . '/rules.json'), $rDb->query('SELECT COUNT(*) FROM versions')->fetchColumn()];
$was = $state();
[$status, $body] = $rReq('POST', '/api/rules/test', ['form' => 'apply', 'values' => ['name' => 'テストの店', 'kind' => '模擬店', 'message' => '紹介文', 'email' => 'test@example.com']], 'admin');
check($status === 200 && $body['rules'][0]['meets'] === true && $body['rules'][0]['conditions'] === [true] && $body['rules'][1]['meets'] === false && $body['rules'][1]['conditions'] === [false], 'the test: which rules meet, and each condition');
check($body['rules'][0]['actions'] === [['action' => 'notify', 'state' => 'would', 'subject' => '模擬店の申し込みがありました'], ['action' => 'entry', 'type' => 'stall', 'typeLabel' => '出展', 'state' => 'would', 'values' => [['name' => 'name', 'label' => '名前', 'value' => 'テストの店'], ['name' => 'category', 'label' => '区分', 'value' => '模擬店'], ['name' => 'about', 'label' => '紹介', 'value' => '紹介文']]]], 'what each action would do: ' . json_encode($body['rules'][0]['actions'], JSON_UNESCAPED_UNICODE));
check($body['mail'] === ['by' => 'rule', 'rule' => '模擬店の申し込み', 'subject' => '【合成の祭】模擬店の申し込みがありました', 'on' => true, 'to' => ['admin@example.jp'], 'content' => false, 'fields' => [], 'state' => 'would'], 'and the one e-mail: ' . json_encode($body['mail'], JSON_UNESCAPED_UNICODE));
check($state() === $was, 'nothing was sent, made or written');
[$status, $body] = $rReq('POST', '/api/rules/test', ['form' => 'apply', 'values' => ['name' => 'テスト', 'kind' => '展示', 'email' => 'test@example.com'], 'rules' => ['version' => 1, 'rules' => [['do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'about' => 'email']]], 'if' => ['any' => [['field' => 'kind', 'is' => 'equals', 'value' => '展示']]]] + $stall]]], 'admin');
check($status === 200 && $body['rules'][0]['actions'][0]['state'] === 'refused' && $body['rules'][0]['actions'][0]['reason'] === 'copy-private:email' && $body['mail']['by'] === 'built-in' && $state() === $was, 'the rules on the screen, not saved: a copy of the address would be refused; the built-in notice would go; nothing written');
[$status, $body] = $rReq('POST', '/api/rules/test', ['form' => 'nothing', 'values' => []], 'admin');
[$s2] = $rReq('POST', '/api/rules/test', ['form' => 'apply', 'values' => ['name' => 1]], 'admin');
[$s3, $b3] = $rReq('POST', '/api/rules/test', ['form' => 'apply', 'values' => [], 'rules' => ['version' => 1, 'rules' => 'x']], 'admin');
check($status === 404 && $body['reason'] === 'no-form' && $s2 === 400 && $s3 === 422 && $b3['at'] === 'rules', 'a form not published: 404; a value not words: 400; rules not right: 422');

// Turned off, a rule does not run; taken away, rules.json goes and the one before stays in history/.
$rSave([['enabled' => false] + $stall]);
$clock += 1_000;
$rows = count($rRuns());
$rSend($applicant);
check(count($rRuns()) === $rows, 'a rule turned off does not run');
[$status, $body] = $rSave(null);
check($status === 200 && $body['rules'] === null && $body['hash'] === null && !is_file($rData . '/rules.json') && count(glob($rData . '/history/rules-*.json') ?: []) >= 1, 'all rules taken away: no rules.json, the one before kept in history/');

// rules.json that is not right is no rule: the visitor and the notices as without rules, the screen says what is wrong.
file_put_contents($rData . '/rules.json', '{"version": 1, "rules": [{"id": "x"}]}');
$clock += 3_600_000;
$before = count($outbox);
$rows = count($rRuns());
$logWas = ini_set('error_log', $errors);
check($rSend($applicant) === $sent && count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && count($rRuns()) === $rows, 'rules.json not right: taken as no rule; the built-in notice goes');
ini_set('error_log', $logWas === false ? '' : $logWas);
[, $body] = $rReq('GET', '/api/rules', null, 'admin');
check($body['rules'] === null && ($body['problem']['at'] ?? null) === 'rules[0].label' && is_string($body['hash']), 'and the screen says where it is wrong, with the hash to save over it');
file_put_contents($rData . '/rules.json', json_encode(['version' => 1, 'rules' => [$stall]], JSON_UNESCAPED_UNICODE));

// The independent review's findings (2026-12-11, rules.md §11), each on a small site of its own: its rules
// run at once (no Outbox), its notices off, and data with an address, a picture and a ref beside words.
$lTypes = Data::fromDeclaration(['version' => 1, 'types' => [
    ['id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text'],
        ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
        ['name' => 'link', 'label' => '案内', 'type' => 'url'],
        ['name' => 'photo', 'label' => '写真', 'type' => 'image'],
        ['name' => 'place', 'label' => '場所', 'type' => 'ref', 'to' => 'room'],
    ]],
    ['id' => 'room', 'label' => '部屋', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]],
]]);
$lSite = static function (string $name, array $limits = [], ?\Closure $hook = null) use ($tmp, $format, $plain, $editor, $host, $schema, $now, $lTypes, $call, $apply, $transport, $listUrl): array {
    $dir = $tmp . '/' . $name;
    mkdir($dir, 0775, true);
    $db = TestDb::open('sqlite:' . $dir . '/wge.sqlite');
    $notices = new FormNotices($db, new Mail('noreply@example.com', '合成の祭', $transport), '合成の祭', $listUrl, 'Asia/Tokyo', $now);
    $late = ['api' => null, 'data' => null];
    $make = static function (?\Closure $h) use ($db, $dir, $notices, &$late, $now, $limits): FormRules {
        return new FormRules($db, $dir, $notices, static function () use (&$late): array {
            return $late;
        }, $now, $limits, null, $h);
    };
    $rules = $make($hook);
    $forms = new Forms($db, $format, $plain, $dir . '/site', 'https://example.com/', $editor, [$editor], null, $now, notices: $notices, rules: $rules);
    // A second instance over the same site: a message taken by it while the first's rule runs is another request's.
    $forms2 = new Forms($db, $format, $plain, $dir . '/site', 'https://example.com/', $editor, [$editor], null, $now, notices: $notices, rules: $make(null));
    $api = new Api($db, $dir . '/site', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), data: $lTypes, formAction: $forms->actionFor(...));
    $late = ['api' => $api, 'data' => $lTypes];
    $call($api, '/api/pages/apply/load', ['initialSource' => $apply, 'meta' => ['title' => '出展の申し込み', 'path' => 'apply.html']]);
    $call($api, '/api/pages/apply/publish', ['revision' => 0]);
    $send = static fn (array $fields, ?Forms $via = null): string => ($via ?? $forms)->receive('apply', 'apply', http_build_query($fields), ['content-type' => 'application/x-www-form-urlencoded']);
    $write = static fn (array $list): int|false => file_put_contents($dir . '/rules.json', json_encode(['version' => 1, 'rules' => $list], JSON_UNESCAPED_UNICODE));
    $runs = static fn (): array => $db->query("SELECT 1 FROM sqlite_master WHERE name = 'rule_runs'")->fetchColumn() === false ? [] : $db->query('SELECT message, rule, action, state, reason, entry FROM rule_runs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $drafts = static fn (): array => $db->query("SELECT id, draft_source FROM pages WHERE id LIKE 'data-%' AND id NOT LIKE 'data-stall-own%' ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    return compact('dir', 'db', 'rules', 'forms', 'forms2', 'api', 'send', 'write', 'runs', 'drafts');
};
$copyName = ['id' => 'copy', 'label' => '名前をコピー', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]];
$lastRun = static fn (array $site): array => ($site['runs']() === [] ? ['state' => null, 'reason' => null, 'entry' => null] : array_slice($site['runs'](), -1)[0]);

// [中] 1: the drafts the rules may leave are those they made and no one has looked at (not published, not in
// the bin): the site's own data is not counted, and deleting or publishing one makes room again.
$l = $lSite('review-limit-all', ['entries' => 3, 'entriesPerHour' => 100, 'entriesPerDay' => 100]);
$l['write']([$copyName]);
foreach (range(1, 5) as $n) {
    $call($l['api'], "/api/pages/data-stall-own{$n}/load", ['initialSource' => FormRules::encodeEntry(['name' => "自分のデータ {$n}"]), 'create' => true]);
}
foreach (range(1, 4) as $n) {
    $clock += 1_000;
    $l['send'](['name' => "訪問者 {$n}"] + $applicant);
}
$made = array_keys($l['drafts']());
check(count($made) === 3 && $lastRun($l)['reason'] === 'limit-all', 'the site\'s own data (5) is not counted: three drafts, the fourth refused (' . json_encode($lastRun($l)) . ')');
$call($l['api'], '/api/pages/' . ($made[0] ?? 'none') . '/delete', []);
$clock += 1_000;
$l['send'](['name' => '削除のあと'] + $applicant);
check($lastRun($l)['state'] === 'ok', 'one moved to the bin: room for another (' . json_encode($lastRun($l)) . ')');
$call($l['api'], '/api/pages/' . ($made[1] ?? 'none') . '/publish', ['revision' => 0]);
$clock += 1_000;
$l['send'](['name' => '公開のあと'] + $applicant);
check($lastRun($l)['state'] === 'ok', 'one published (a person looked at it): room for another');
$clock += 1_000;
$l['send'](['name' => 'もう 1 件'] + $applicant);
check($lastRun($l)['reason'] === 'limit-all', 'and three not looked at again: refused');

// [低] 3: a draft being made (its row pending) is counted for all the data too, so two at once do not pass the limit.
$pHook = null;
$p = $lSite('review-pending', ['entries' => 1, 'entriesPerHour' => 100, 'entriesPerDay' => 100], static function (string $point) use (&$pHook): void {
    if ($pHook !== null) {
        $h = $pHook;
        $pHook = null;
        $h();
    }
});
$p['write']([$copyName]);
$pHook = static function () use (&$p, $applicant): void {
    $p['send'](['name' => '同時の 2 件目'] + $applicant, $p['forms2']);
};
$clock += 1_000;
$p['send'](['name' => '同時の 1 件目'] + $applicant);
check(count($p['drafts']()) === 1 && array_column($p['runs'](), 'reason') === [null, 'limit-all'], 'a message taken while another\'s draft is being made: refused, the limit of one kept (' . json_encode($p['runs']()) . ')');

// A day's drafts have a limit too.
$d = $lSite('review-day', ['entries' => 100, 'entriesPerHour' => 100, 'entriesPerDay' => 2]);
$d['write']([$copyName]);
foreach (range(1, 3) as $n) {
    $clock += 3_600_000;
    $d['send'](['name' => "一日の {$n} 件目"] + $applicant);
}
check(count($d['drafts']()) === 2 && $lastRun($d)['reason'] === 'limit-day', 'two drafts a day (here): the third in the day refused');
$clock += 86_400_000;
$d['send'](['name' => '次の日'] + $applicant);
check($lastRun($d)['state'] === 'ok', 'and the next day another');

// [低] 2: what a visitor typed never goes into an address, a picture or a ref item, whatever rules.json says.
$k = $lSite('review-item-kind');
$k['write'](array_map(static fn (string $item): array => ['id' => "to-{$item}", 'label' => $item, 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', $item => 'contact']]]], ['link', 'photo', 'place']));
foreach (['https://phish.example/login', '../media/0123456789abcdef.png', 'room-1'] as $typed) {
    $clock += 1_000;
    $k['send'](['contact' => $typed] + $applicant);
}
$reasons = array_count_values(array_map(static fn (?string $r): string => (string) $r, array_column($k['runs'](), 'reason')));
check($k['drafts']() === [] && $reasons === ['item-kind:link' => 3, 'item-kind:photo' => 3, 'item-kind:place' => 3], 'into an address, a picture or a ref item: no draft, recorded (' . json_encode($reasons) . ')');

// [低] 5: a field of one name that is an e-mail address or a telephone number anywhere is never copied.
$stallType = $lTypes->type('stall');
$twice = [['name' => 'contact', 'label' => '連絡先', 'type' => 'text', 'value' => 'victim@example.com'], ['name' => 'contact', 'label' => '連絡先', 'type' => 'email', 'value' => 'victim@example.com']];
check(FormRules::draft($stallType, ['about' => 'contact'], $twice) === [null, 'copy-private:contact'] && FormRules::draft($stallType, ['about' => 'contact'], array_reverse($twice)) === [null, 'copy-private:contact'], 'two fields of one name, one of them an e-mail address: refused, whichever comes first');

// [低] 8: a long answer's tabs, copied into a one-line item, are spaces too.
check(FormRules::draft($stallType, ['name' => 'message'], [['name' => 'message', 'label' => '紹介', 'type' => 'textarea', 'value' => "一\t二\n\t三"]]) === [FormRules::encodeEntry(['name' => '一 二 三']), null], 'a long answer with tabs, into a one-line item: lines and tabs become spaces');

// [低] 6: something other than the database failing between the reservation and the draft: the row is not left pending.
$e = $lSite('review-throw', ['entriesPerHour' => 1, 'entries' => 100, 'entriesPerDay' => 100], static function (string $point): void {
    throw new \RuntimeException('not the database');
});
$e['write']([$copyName]);
$logWas = ini_set('error_log', $errors);
$clock += 1_000;
$e['send'](['name' => '一'] + $applicant);
ini_set('error_log', $logWas === false ? '' : $logWas);
check($lastRun($e)['state'] === 'failed' && $lastRun($e)['reason'] === 'error', 'a draft cut off by an error: recorded as failed, not left pending (' . json_encode($lastRun($e)) . ')');

// [低] 7: the runs by rule are an object, also with none (a rule named "constructor" finds nothing there on the screen).
$o = $lSite('review-runs');
[, $reply] = $o['rules']->manage('GET', '/api/rules', '', $o['forms']->publishedForms());
check(str_contains(json_encode($reply, JSON_UNESCAPED_SLASHES), '"runs":{}'), 'no runs: {} (not [])');

// Backups: rules.json is copied with theme.json and types.json; what the rules did is not (it is about
// the messages, which are not copied either), and a restore keeps it as it is.
require_once __DIR__ . '/Schedules.php';
// (A backup is a copy of SQLite's file, or on MySQL its tables' rows: mysql.md §4.2.)
{
    $rBackups = new \WebGenEngine\Server\Backups($rDb, $rData, $rSite);
    $taken = $rBackups->take('manual');
    // The tables it holds, as its manifest lists them.
    $copied = array_keys($rBackups->manifest($taken['id'])['tables'] ?? []);
    check(is_file($rBackups->dir() . '/' . $taken['id'] . '/data/rules.json') && !in_array('rule_runs', $copied, true) && in_array('pages', $copied, true), 'a backup has rules.json, and no record of the rules');
}
check(in_array('rule_runs', \WebGenEngine\Server\Backups::KEPT, true) && in_array('rule_runs', \WebGenEngine\Server\Backups::NOT_COPIED, true), 'a restore keeps the record as it is');
check(in_array('rule_entries', \WebGenEngine\Server\Backups::RESTORED, true) && !in_array('rule_entries', \WebGenEngine\Server\Backups::NOT_COPIED, true), 'which data the rules made goes back with the pages');
check(!str_contains($front, 'FormRules') && !str_contains((string) file_get_contents(__DIR__ . '/router.php'), 'FormRules'), 'behind a front and with router.php there are no rules (no forms)');
$rDb = null;

// ------------------------------------------------- part 12: a plugin's rules (Plugins.php, FormRules.php, nocode-plugins.md §5.9, ⑤b)
// A plugin may bring rules (plugin.json's "rules", with the rights rule-mail and rule-entries). They run
// only while it is on, after the site's own rules.json, in the order the plugins take names (the
// operator's first, then those added from the screen as they were approved), under the guards and the
// limits of the site's own: one e-mail a message, ten actions, the drafts' limits, no address copied.

$psDecl = ['version' => 1, 'types' => [[
    'id' => 'stall', 'label' => '出展', 'title' => 'name', 'fields' => [
        ['name' => 'name', 'label' => '名前', 'type' => 'text', 'required' => true, 'max' => 40],
        ['name' => 'about', 'label' => '紹介', 'type' => 'longtext'],
        ['name' => 'link', 'label' => '案内', 'type' => 'url'],
    ],
]]];
// A site as a request opens it (SiteAdmin::open): its plugins read then, with the data types they make,
// given late to its rules. $withRules false: no FormRules at all, as a site before ⑤a.
$psSite = static function (string $name, array $limits = [], bool $withRules = true) use ($tmp, $format, $plain, $editor, $host, $schema, $now, $call, $apply, $transport, $listUrl, $psDecl): \stdClass {
    $s = new \stdClass();
    $s->dir = $tmp . '/' . $name;
    mkdir($s->dir . '/plugins', 0775, true);
    mkdir($s->dir . '/' . Plugins::ADDED, 0775, true);
    $s->db = TestDb::open('sqlite:' . $s->dir . '/wge.sqlite');
    $s->notices = new FormNotices($s->db, new Mail('noreply@example.com', '合成の祭', $transport), '合成の祭', $listUrl, 'Asia/Tokyo', $now, ['perHour' => 100]);
    $s->notices->manage('POST', '/api/inquiries/notify', ['on' => true, 'to' => ['admin@example.jp'], 'content' => false]);
    $s->late = ['api' => null, 'data' => null, 'plugins' => null];
    $s->rules = $withRules ? new FormRules($s->db, $s->dir, $s->notices, static fn (): array => $s->late, $now, $limits + ['entriesPerHour' => 100, 'entriesPerDay' => 100]) : null;
    $s->forms = new Forms($s->db, $format, $plain, $s->dir . '/site', 'https://example.com/', $editor, [$editor], null, $now, notices: $s->notices, rules: $s->rules);
    $s->open = static function () use ($s, $format, $plain, $now, $host, $schema, $psDecl): void {
        $s->plugins = Plugins::open($s->db, $s->dir . '/plugins', $psDecl, null, false, $s->dir . '/' . Plugins::ADDED, $format, true);
        $data = $s->plugins->resolve()['data'];
        $s->api = new Api($s->db, $s->dir . '/site', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('合成の祭', $schema), data: $data, plugins: $s->plugins, formAction: $s->forms->actionFor(...));
        $s->late = ['api' => $s->api, 'data' => $data, 'plugins' => $s->plugins];
    };
    ($s->open)();
    $call($s->api, '/api/pages/apply/load', ['initialSource' => $apply, 'meta' => ['title' => '出展の申し込み', 'path' => 'apply.html']]);
    $call($s->api, '/api/pages/apply/publish', ['revision' => 0]);
    // A plugin's folder written (by the operator, or as an import writes one), then the site opened again.
    $s->put = static function (string $where, string $id, array $manifest) use ($s): void {
        @mkdir("{$s->dir}/{$where}/{$id}", 0775, true);
        file_put_contents("{$s->dir}/{$where}/{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id] + $manifest, JSON_UNESCAPED_UNICODE));
        ($s->open)();
    };
    $s->enable = static function (string $id, array $rights) use ($s, $call): int {
        [$status] = $call($s->api, "/api/plugins/{$id}/enable", ['permissions' => $rights]);
        ($s->open)();
        return $status;
    };
    $s->send = static fn (array $fields): string => $s->forms->receive('apply', 'apply', http_build_query($fields), ['content-type' => 'application/x-www-form-urlencoded']);
    $s->write = static fn (array $list): int|false => file_put_contents($s->dir . '/rules.json', json_encode(['version' => 1, 'rules' => $list], JSON_UNESCAPED_UNICODE));
    $s->runs = static fn (): array => $s->db->query("SELECT 1 FROM sqlite_master WHERE name = 'rule_runs'")->fetchColumn() === false ? [] : $s->db->query('SELECT message, rule, action, state, reason FROM rule_runs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $s->drafts = static fn (): array => $s->db->query("SELECT id, draft_source FROM pages WHERE id LIKE 'data-%' ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $s->newest = static fn (): int => (int) $s->db->query('SELECT MAX(id) FROM form_messages')->fetchColumn();
    return $s;
};
// What the runs of the newest message were, as "rule action state reason".
$psRan = static function (\stdClass $s): array {
    $id = ($s->newest)();
    return array_values(array_map(static fn (array $r): string => trim("{$r['rule']} {$r['action']} {$r['state']} {$r['reason']}"), array_filter(($s->runs)(), static fn (array $r): bool => (int) $r['message'] === $id)));
};
$psTell = ['id' => 'tell', 'label' => '申し込みの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => 'プラグインの通知', 'fields' => ['name']]]];
$psKeep = ['id' => 'keep', 'label' => '申し込みをデータに', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'about' => 'message']]]];
$psOther = ['id' => 'other', 'label' => '別のフォーム', 'on' => ['form' => 'contact'], 'do' => [['action' => 'notify', 'subject' => '別のフォームの通知']]];
$psIdle = ['id' => 'idle', 'label' => '止めてあるルール', 'enabled' => false, 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '止めてあるルールの通知']]];
$psNotes = ['name' => '申し込みのルール', 'permissions' => ['rule-mail', 'rule-entries'], 'rules' => [$psIdle, $psOther, $psTell, $psKeep]];

// A site whose plugins have no rules answers, tells and writes as one without the rules at all (as main).
$psTwinA = $psSite('plugin-rules-twin-a');
$psTwinB = $psSite('plugin-rules-twin-b', [], false);
foreach ([$psTwinA, $psTwinB] as $s) {
    ($s->put)('plugins', 'ticks', ['name' => '型だけ', 'permissions' => ['data-types'], 'types' => [['id' => 'tick', 'label' => '時刻', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]]]]);
    ($s->enable)('ticks', ['data-types']);
}
$clock += 600_001;
$before = count($outbox);
$psL1 = ($psTwinA->send)($applicant);
$psL2 = ($psTwinB->send)($applicant);
$pair = array_slice($outbox, $before);
check($psL1 === $sent && $psL2 === $sent && count($pair) === 2 && $pair[0]['subject'] === $pair[1]['subject'] && $pair[0]['body'] === $pair[1]['body'] && $pair[0]['headers'] === $pair[1]['headers'], 'a plugin without rules: the visitor is answered and told of as on a site without rules');
check($tables($psTwinA->db) === $tables($psTwinB->db) && !in_array('table rule_runs', $tables($psTwinA->db), true) && ($psTwinA->drafts)() === [] && scandir($psTwinA->dir) === scandir($psTwinB->dir), 'and the database has the same tables (no record of rules), no data, the same files: ' . json_encode(array_values(array_diff($tables($psTwinA->db), $tables($psTwinB->db)))));
$psTwinA = $psTwinB = null;

$ps = $psSite('plugin-rules');
($ps->put)('plugins', 'notes', $psNotes);
// Off (as it is put): its rules do not run; the built-in notice goes.
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && ($ps->runs)() === [] && ($ps->drafts)() === [], 'a plugin\'s rules do not run while it is off: the built-in notice, nothing recorded, no draft');
// On, with its rights: its notice in its words, its draft; recorded under the plugin's name for the rule.
check(($ps->enable)('notes', ['rule-mail', 'rule-entries']) === 200, 'turned on with its rights');
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
$mail = $outbox[$before] ?? $none;
$psDrafts = ($ps->drafts)();
check(count($outbox) === $before + 1 && $decodeWords($mail['subject']) === '【合成の祭】プラグインの通知' && $mail['to'] === 'admin@example.jp' && str_contains($mail['body'], 'プラグイン「申し込みのルール」のルール「申し込みの通知」の条件に合ったため') && str_contains($mail['body'], 'データ「出展」の下書きを作成しました')
    && str_contains($mail['body'], '「プラグイン」の画面でプラグインを無効にしてください') && !str_contains($mail['body'], '「フォームのルール」の画面から'), 'on: one notice in the plugin\'s rule\'s words, to the notices\' recipients, saying whose rule and where it is stopped: ' . $mail['body']);
check(count($psDrafts) === 1 && str_contains((string) array_values($psDrafts)[0], '"name": "合成 花子"') && !str_contains((string) array_values($psDrafts)[0], 'hanako'), 'and its draft, without the e-mail address');
check($psRan($ps) === ['notes:keep entry ok', 'notes:tell notify ok'], 'recorded as the plugin\'s (the rule on another form and the one off do not run): ' . json_encode($psRan($ps)));
check($ps->db->query("SELECT rule FROM rule_entries")->fetchAll(PDO::FETCH_COLUMN) === ['notes:keep'], 'the draft is marked as the plugin\'s rule\'s');

// The site's own rules run first: its notice is the one e-mail; the plugin's draft is still made.
$psSiteTell = ['id' => 'tell', 'label' => 'サイトの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => 'サイトのルールの通知']]];
($ps->write)([$psSiteTell]);
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】サイトのルールの通知' && $psRan($ps) === ['notes:tell notify skipped one-mail', 'notes:keep entry ok', 'tell notify ok'] && count(($ps->drafts)()) === 2, 'with a site rule of the same id: the site\'s notice wins (one e-mail), the plugin\'s draft is made, neither record taken for the other: ' . json_encode($psRan($ps)));

// Ten actions a message, the site's and the plugins' together: the site's nine drafts first, the plugin's
// notice the tenth, its draft not run.
($ps->write)(array_map(static fn (int $n): array => ['id' => "many-{$n}", 'label' => "多くの下書き {$n}", 'on' => ['form' => 'apply'], 'do' => array_fill(0, 3, ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']])], range(1, 3)));
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
$psStates = $psRan($ps);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】プラグインの通知' && array_slice($psStates, -2) === ['notes:keep entry skipped too-many', 'notes:tell notify ok'] && count(array_filter($psStates, static fn (string $r): bool => str_ends_with($r, 'entry ok'))) === 9, 'ten actions a message, the site\'s and the plugins\' together: ' . json_encode($psStates));
($ps->write)([]);
unlink($ps->dir . '/rules.json');

// The guards of a draft as the site's: an e-mail address is never copied, nor anything into an address item.
($ps->put)('plugins', 'notes', ['rules' => [$psTell, array_merge($psKeep, ['do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'about' => 'email']]]]), array_merge($psKeep, ['id' => 'link', 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name', 'link' => 'contact']]]])]] + $psNotes);
$clock += 600_001;
$draftsBefore = count(($ps->drafts)());
($ps->send)(['contact' => 'https://phish.example/login'] + $applicant);
check($psRan($ps) === ['notes:keep entry failed copy-private:email', 'notes:link entry failed item-kind:link', 'notes:tell notify ok'] && count(($ps->drafts)()) === $draftsBefore && !str_contains(json_encode(($ps->drafts)()), 'hanako@example.com'), 'a plugin\'s rule copying the e-mail address, or into an address item: no draft (as the site\'s): ' . json_encode($psRan($ps)));

// GET /api/rules says the plugins' rules that run, read only, with what they name that is not there (a
// blocking one too: the site's own rules still save), and their runs by the plugin's name for them.
($ps->write)([$psSiteTell]);
[$status, $shown] = $ps->rules->manage('GET', '/api/rules', '', $ps->forms->publishedForms());
$psShown = array_column($shown['pluginRules'] ?? [], null, 'id');
check($status === 200 && array_keys($psShown) === ['notes:tell', 'notes:keep', 'notes:link'] && ($psShown['notes:tell']['plugin'] ?? null) === ['id' => 'notes', 'name' => '申し込みのルール'] && ($psShown['notes:tell']['ruleId'] ?? null) === 'tell' && ($psShown['notes:tell']['label'] ?? null) === '申し込みの通知', 'the rules screen has the rules of the plugins that are on, each with its plugin and its own id: ' . json_encode(array_keys($psShown)));
check(($psShown['notes:keep']['problems'][0]['code'] ?? null) === 'copy-private' && ($psShown['notes:link']['problems'][0]['code'] ?? null) === 'item-kind' && isset($shown['runs']->{'notes:tell'}) && ($shown['rules']->rules[0]->id ?? null) === 'tell', 'with what they name that this site has not, and their runs, beside the site\'s own rules: ' . json_encode($psShown['notes:keep']['problems'] ?? null, JSON_UNESCAPED_UNICODE));
[$status] = $ps->rules->manage('POST', '/api/rules', json_encode(['rules' => ['version' => 1, 'rules' => [$psSiteTell]], 'expectedHash' => $shown['hash']]), $ps->forms->publishedForms());
check($status === 200, 'a plugin\'s rule that copies an address does not keep the site\'s own rules from being saved');
// The test runs the plugins' rules after the site's, and sends and makes nothing.
$psWas = [count($outbox), count(($ps->runs)()), count(($ps->drafts)())];
[$status, $tested] = $ps->rules->manage('POST', '/api/rules/test', json_encode(['form' => 'apply', 'values' => ['name' => 'テストの店']]), $ps->forms->publishedForms());
$psTested = array_column($tested['rules'] ?? [], null, 'id');
check($status === 200 && array_keys($psTested) === ['tell', 'notes:tell', 'notes:keep', 'notes:link'] && ($psTested['notes:tell']['plugin']['name'] ?? null) === '申し込みのルール' && !isset($psTested['tell']['plugin']) && ($psTested['notes:tell']['actions'][0] ?? null) === ['action' => 'notify', 'state' => 'skipped', 'reason' => 'one-mail']
    && ($psTested['notes:keep']['actions'][0]['reason'] ?? null) === 'copy-private:email' && ($psTested['notes:link']['actions'][0]['reason'] ?? null) === 'item-kind:link' && ($tested['mail']['rule'] ?? null) === 'サイトの通知', 'the test: the site\'s rules, then the plugin\'s, each marked, refused as they would be; the site\'s notice is the one: ' . json_encode($tested['rules'] ?? $tested, JSON_UNESCAPED_UNICODE));
check([count($outbox), count(($ps->runs)()), count(($ps->drafts)())] === $psWas, 'and nothing was sent, recorded or made');
unlink($ps->dir . '/rules.json');

// A9: an admin turns a plugin's rule off one by one, on the rules' screen (POST /api/rules/plugin, against the
// pluginHash read): it runs no more (no e-mail, no draft, nothing recorded), the test says so, and it runs
// again once turned back on. One the plugin turned off stays off. Refused: a hash not now's, a rule no plugin
// that is on has, a body not of the form.
($ps->put)('plugins', 'notes', ['rules' => [$psIdle, $psTell, $psKeep]] + $psNotes);
$psRead = static fn (): array => $ps->rules->manage('GET', '/api/rules', '', $ps->forms->publishedForms())[1];
$psTurn = static fn (array $body): array => $ps->rules->manage('POST', '/api/rules/plugin', json_encode($body), $ps->forms->publishedForms());
$a9Read = $psRead();
$a9Listed = array_column($a9Read['pluginRules'] ?? [], null, 'ruleId');
check(is_string($a9Read['pluginHash'] ?? null) && ($a9Listed['tell']['enabled'] ?? null) === true && ($a9Listed['tell']['off'] ?? null) === false && ($a9Listed['tell']['pluginEnabled'] ?? null) === true
    && ($a9Listed['idle']['enabled'] ?? null) === false && ($a9Listed['idle']['pluginEnabled'] ?? null) === false && ($a9Listed['idle']['off'] ?? null) === false, 'the screen says of each plugin\'s rule whether it runs, whether an admin turned it off, what the plugin says, and the hash to turn one against: ' . json_encode($a9Listed, JSON_UNESCAPED_UNICODE));
[$status, $reply] = $psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $a9Read['pluginHash']]);
$a9After = array_column($reply['pluginRules'] ?? [], null, 'ruleId');
check($status === 200 && ($a9After['tell']['enabled'] ?? null) === false && ($a9After['tell']['off'] ?? null) === true && ($a9After['tell']['pluginEnabled'] ?? null) === true && isset($reply['forms']) && ($reply['pluginHash'] ?? null) !== $a9Read['pluginHash'],
    'turned off: said as GET says it, the rule off by an admin, a new hash: ' . json_encode([$status, $a9After['tell'] ?? $reply], JSON_UNESCAPED_UNICODE));
$clock += 600_001;
$before = count($outbox);
$draftsBefore = count(($ps->drafts)());
($ps->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && $psRan($ps) === ['notes:keep entry ok'] && count(($ps->drafts)()) === $draftsBefore + 1,
    'a message: the rule turned off sends nothing (the built-in notice goes), is not recorded; the other makes its draft: ' . json_encode($psRan($ps)));
[, $tested] = $ps->rules->manage('POST', '/api/rules/test', json_encode(['form' => 'apply', 'values' => ['name' => 'テストの店']]), $ps->forms->publishedForms());
$a9Tested = array_column($tested['rules'] ?? [], null, 'id');
check(($a9Tested['notes:tell']['enabled'] ?? null) === false && ($a9Tested['notes:tell']['actions'][0]['state'] ?? null) === 'none' && ($tested['mail']['by'] ?? null) === 'built-in', 'the test says it does not run, the built-in notice goes: ' . json_encode($a9Tested['notes:tell'] ?? $tested, JSON_UNESCAPED_UNICODE));
// Turned off after a message's rules were chosen, before they run (afterKept, once the visitor is answered): not run.
check($psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => true, 'expectedHash' => $psRead()['pluginHash']])[0] === 200, 'turned back on');
$a9Chosen = $ps->rules->for('apply');
check(in_array('notes:tell', array_column($a9Chosen, 'id'), true), 'chosen for a message while on');
check($psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $psRead()['pluginHash']])[0] === 200, 'turned off again before they run');
$a9Last = (int) $ps->db->query('SELECT MAX(id) FROM rule_runs')->fetchColumn();
$ps->rules->afterKept(($ps->newest)(), [['name' => 'name', 'label' => 'お名前', 'type' => 'text', 'value' => '合成 次郎'], ['name' => 'message', 'label' => 'ご用件', 'type' => 'longtext', 'value' => '二度目']], $a9Chosen);
$a9Ran = $ps->db->query('SELECT rule || \' \' || action || \' \' || state FROM rule_runs WHERE id > ' . $a9Last . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check($a9Ran === ['notes:keep entry ok'], 'a rule turned off after it was chosen, before it runs, does not run (read again just before): ' . json_encode($a9Ran));
// Refused.
$a9Hash = $psRead()['pluginHash'];
[$status, $reply] = $psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => true, 'expectedHash' => $a9Read['pluginHash']]);
check($status === 409 && ($reply['reason'] ?? null) === 'plugin-rules-changed' && str_contains($reply['message'] ?? '', '再読み込み'), 'a hash not now\'s: 409, nothing changed: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
[$status] = $psTurn(['plugin' => 'notes', 'rule' => 'nothing', 'enabled' => false, 'expectedHash' => $a9Hash]);
[$status2] = $psTurn(['plugin' => 'other', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $a9Hash]);
check($status === 404 && $status2 === 404 && $ps->plugins->ruleOffs() === ['notes' => ['tell' => $ps->plugins->ruleOffs()['notes']['tell'] ?? 0]], 'a rule no plugin that is on has: 404, nothing kept of it: ' . json_encode($ps->plugins->ruleOffs()));
$a9Bad = [];
foreach ([
    ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false],
    ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => 'no', 'expectedHash' => $a9Hash],
    ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => 0, 'expectedHash' => $a9Hash],
    ['plugin' => 'Notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $a9Hash],
    ['plugin' => '../notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $a9Hash],
    ['plugin' => 'notes', 'rule' => 'notes:tell', 'enabled' => false, 'expectedHash' => $a9Hash],
    ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => 'abc'],
    ['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $a9Hash, 'as' => 'admin'],
    ['notes', 'tell', false, $a9Hash],
] as $body) {
    [$status] = $psTurn($body);
    if ($status !== 400) {
        $a9Bad[] = json_encode($body) . " {$status}";
    }
}
check($a9Bad === [], 'a body not of the form: 400: ' . implode(', ', $a9Bad));
// Each refusal's words end as the screens' do (wording.md §3.6).
$a9Said = [$psTurn(['plugin' => 'notes'])[1]['message'] ?? '', $psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => true, 'expectedHash' => $a9Read['pluginHash']])[1]['message'] ?? '', $psTurn(['plugin' => 'notes', 'rule' => 'nothing', 'enabled' => true, 'expectedHash' => $psRead()['pluginHash']])[1]['message'] ?? ''];
check(array_filter($a9Said, static fn (string $m): bool => !str_ends_with($m, '。')) === [], 'the refusals\' words end with "。": ' . json_encode($a9Said, JSON_UNESCAPED_UNICODE));
// One the plugin turned off: turned "on" here, it still does not run (an admin only takes back an admin's).
[$status, $reply] = $psTurn(['plugin' => 'notes', 'rule' => 'idle', 'enabled' => true, 'expectedHash' => $a9Hash]);
$a9Idle = array_column($reply['pluginRules'] ?? [], null, 'ruleId')['idle'] ?? [];
check($status === 200 && ($a9Idle['enabled'] ?? null) === false && ($a9Idle['pluginEnabled'] ?? null) === false && ($a9Idle['off'] ?? null) === false, 'a rule the plugin turned off stays off when turned on here: ' . json_encode($a9Idle, JSON_UNESCAPED_UNICODE));
// Turned back on: it runs again, its notice saying where it is turned off.
check($psTurn(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => true, 'expectedHash' => $psRead()['pluginHash']])[0] === 200 && $ps->plugins->ruleOffs() === [], 'turned back on: nothing kept as off');
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
$mail = $outbox[$before] ?? $none;
check($decodeWords($mail['subject']) === '【合成の祭】プラグインの通知' && $psRan($ps) === ['notes:keep entry ok', 'notes:tell notify ok'] && str_contains($mail['body'], '「フォームのルール」の画面でこのルールを無効にするか'),
    'and runs again: its notice, its draft; the notice says it may be turned off on the rules\' screen: ' . json_encode($psRan($ps)) . $mail['body']);

// The review of #216 (中-1, PoC 4): an update from the screen that renamed a rule an admin turned off (tell →
// tell-2) came in on with the same rights, the check saying nothing, and the notice turned off went again.
// Now the check says what becomes of the rules turned off (kept, gone), and a plugin with any turned off has
// its new rules come in off until an admin turns them on; one with none turned off is updated as before.
require_once __DIR__ . '/Zip.php';
require_once __DIR__ . '/PluginFiles.php';
$psr = $psSite('plugin-rules-renamed');
$psrZip = static fn (string $id, array $rules, string $version, array $rights = ['rule-mail', 'rule-entries']): string => base64_encode(\WebGenEngine\Server\Zip::build([[
    "{$id}/plugin.json", json_encode(['version' => 1, 'id' => $id, 'name' => $id === 'notes' ? '申し込みのルール' : '控えのルール', 'pluginVersion' => $version, 'permissions' => $rights, 'rules' => $rules], JSON_UNESCAPED_UNICODE),
]], 1_765_500_000));
// As a request opens it: the plugins and the site's API read anew each time.
$psrFiles = static fn (): \WebGenEngine\Server\PluginFiles => new \WebGenEngine\Server\PluginFiles($psr->api, $psr->plugins, $format, $psr->dir . '/site', 'Asia/Tokyo', static fn (): int => 1_765_500_000, 4_000_000, forms: $psr->forms->publishedForms(...));
$psrCheck = static fn (string $zip): array => $psrFiles()->handle('POST', 'check', null, json_encode(['zip' => $zip]), []);
$psrAdd = static function (string $zip) use ($psr, $psrFiles, $psrCheck): int {
    [$status, $checked] = $psrCheck($zip);
    if ($status === 200) {
        [$status] = $psrFiles()->handle('POST', 'import', null, json_encode(['zip' => $zip, 'plan' => $checked['plan']]), []);
    }
    ($psr->open)();
    return $status;
};
$psrRead = static fn (): array => $psr->rules->manage('GET', '/api/rules', '', $psr->forms->publishedForms())[1];
$psrTurn = static fn (string $rule, bool $on, string $plugin = 'notes'): int => $psr->rules->manage('POST', '/api/rules/plugin', json_encode(['plugin' => $plugin, 'rule' => $rule, 'enabled' => $on, 'expectedHash' => $psrRead()['pluginHash'] ?? '']), $psr->forms->publishedForms())[0];
$psrStates = static fn (): array => array_column($psrRead()['pluginRules'] ?? [], 'enabled', 'id');
$psTell2 = ['id' => 'tell-2'] + $psTell;
$psTell3 = ['id' => 'tell-3', 'label' => '二通目の通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '二通目の通知']]];
check($psrAdd($psrZip('notes', [$psTell, $psKeep], '1')) === 200 && ($psr->enable)('notes', ['rule-mail', 'rule-entries']) === 200 && $psrTurn('tell', false) === 200, 'added from the screen, turned on, its notice turned off by an admin');
[$status, $checked] = $psrCheck($psrZip('notes', [$psTell2, $psKeep], '2'));
check($status === 200 && ($checked['after'] ?? null) === 'on' && ($checked['ruleOffs'] ?? null) === ['kept' => [], 'gone' => [['id' => 'tell', 'label' => '申し込みの通知']], 'new' => [['id' => 'tell-2', 'label' => '申し込みの通知']]],
    'the check of a version renaming it says the rule turned off goes, and the new one comes in off: ' . json_encode($checked['ruleOffs'] ?? $checked, JSON_UNESCAPED_UNICODE));
check(array_column($checked['plugin']['rules'] ?? [], 'off', 'id') === ['tell-2' => true], 'and the line of the rule that comes in off says so: ' . json_encode($checked['plugin']['rules'] ?? null, JSON_UNESCAPED_UNICODE));
check($psrAdd($psrZip('notes', [$psTell2, $psKeep], '2')) === 200 && $psrStates() === ['notes:tell-2' => false, 'notes:keep' => true], 'added: the renamed rule is off, the other as it was: ' . json_encode($psrStates()));
$clock += 600_001;
$before = count($outbox);
($psr->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && $psRan($psr) === ['notes:keep entry ok'],
    'a message: the notice turned off does not go again under a new id (the built-in notice goes): ' . json_encode($psRan($psr)));
// The same id stays off (said so), a rule new in this version comes in off too, until an admin turns it on.
[, $checked] = $psrCheck($psrZip('notes', [$psTell2, $psKeep, $psTell3], '3'));
check(($checked['ruleOffs'] ?? null) === ['kept' => [['id' => 'tell-2', 'label' => '申し込みの通知']], 'gone' => [], 'new' => [['id' => 'tell-3', 'label' => '二通目の通知']]], 'the check says the one turned off stays off, the new one comes in off: ' . json_encode($checked['ruleOffs'] ?? $checked, JSON_UNESCAPED_UNICODE));
check($psrAdd($psrZip('notes', [$psTell2, $psKeep, $psTell3], '3')) === 200 && $psrStates() === ['notes:tell-2' => false, 'notes:keep' => true, 'notes:tell-3' => false] && $psrTurn('tell-2', true) === 200, 'added as said; the admin turns the renamed one on: ' . json_encode($psrStates()));
$clock += 600_001;
($psr->send)($applicant);
check($psRan($psr) === ['notes:keep entry ok', 'notes:tell-2 notify ok'], 'what the admin turned on runs; the new rule does not until turned on: ' . json_encode($psRan($psr)));
// A plugin with none of its rules turned off: updated as before (nothing said, its new rule on).
$psCopy = ['id' => 'copy', 'label' => '控えの通知', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '控え']]];
$psCopy2 = ['id' => 'copy-2', 'label' => '控えの通知 2', 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '控え 2']]];
check($psrAdd($psrZip('extra', [$psCopy], '1', ['rule-mail'])) === 200 && ($psr->enable)('extra', ['rule-mail']) === 200, 'another plugin, none of its rules turned off, on');
// One turned off after the check, before the adding: refused (what is turned off is in the fingerprint),
// the new check said, nothing written.
[, $checked] = $psrCheck($psrZip('extra', [$psCopy, $psCopy2], '2', ['rule-mail']));
check($psrTurn('copy', false, 'extra') === 200, 'an admin turns its rule off meanwhile');
[$status, $reply] = $psrFiles()->handle('POST', 'import', null, json_encode(['zip' => $psrZip('extra', [$psCopy, $psCopy2], '2', ['rule-mail']), 'plan' => $checked['plan'] ?? '']), []);
$psrOnDisk = json_decode((string) @file_get_contents("{$psr->dir}/" . Plugins::ADDED . '/extra/plugin.json'), true);
check($status === 409 && ($reply['reason'] ?? null) === 'plan-changed' && ($reply['ruleOffs'] ?? null) === ['kept' => [['id' => 'copy', 'label' => '控えの通知']], 'gone' => [], 'new' => [['id' => 'copy-2', 'label' => '控えの通知 2']]] && ($psrOnDisk['pluginVersion'] ?? null) === '1',
    'the adding with the check before it: 409, the new check says the rules turned off, the version before stays: ' . json_encode([$status, $reply['reason'] ?? null, $reply['ruleOffs'] ?? null, $psrOnDisk['pluginVersion'] ?? null], JSON_UNESCAPED_UNICODE));
check($psrTurn('copy', true, 'extra') === 200 && !isset($psr->plugins->ruleOffs()['extra']), 'turned back on: none of its rules turned off');
[, $checked] = $psrCheck($psrZip('extra', [$psCopy, $psCopy2], '2', ['rule-mail']));
check(($checked['update'] ?? null) === true && !array_key_exists('ruleOffs', $checked) && array_column($checked['plugin']['rules'] ?? [], 'off', 'id') === [], 'its update\'s check says nothing of rules turned off: ' . json_encode($checked, JSON_UNESCAPED_UNICODE));
check($psrAdd($psrZip('extra', [$psCopy, $psCopy2], '2', ['rule-mail'])) === 200 && ($psrStates()['extra:copy-2'] ?? null) === true && !isset($psr->plugins->ruleOffs()['extra']), 'and its new rule comes in on, as before: ' . json_encode([$psrStates(), $psr->plugins->ruleOffs()]));
$psr = null;
// Out of this (decided by recommendation, nocode-plugins.md §5.10): the operator's folder replaced on the
// server is no update through the check, and a rule it renames comes in on (the operator's doing).
$pso = $psSite('plugin-rules-operator');
($pso->put)('plugins', 'notes', ['rules' => [$psTell, $psKeep]] + $psNotes);
($pso->enable)('notes', ['rule-mail', 'rule-entries']);
[, $psoRead] = $pso->rules->manage('GET', '/api/rules', '', $pso->forms->publishedForms());
[$status] = $pso->rules->manage('POST', '/api/rules/plugin', json_encode(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $psoRead['pluginHash'] ?? '']), $pso->forms->publishedForms());
($pso->put)('plugins', 'notes', ['rules' => [$psTell2, $psKeep]] + $psNotes);
$psoStates = array_column($pso->rules->manage('GET', '/api/rules', '', $pso->forms->publishedForms())[1]['pluginRules'] ?? [], 'enabled', 'id');
check($status === 200 && $psoStates === ['notes:tell-2' => true, 'notes:keep' => true], 'the operator\'s folder renaming a rule turned off: the new id comes in on (out of the check\'s way): ' . json_encode($psoStates));
$pso = null;
// The second review of #216 (低-1, PoC 8): a rule the plugin had off (no switch on the screen, so an admin
// cannot turn it off beforehand), turned on by an update that drops the one the admin turned off, came in
// on. A rule that did not run in the version before and runs in this one comes in off as a new one does;
// one the plugin has off in both is left as it is.
$psw = $psSite('plugin-rules-woken');
$psLater = ['id' => 'later', 'label' => 'あとで使う通知', 'enabled' => false, 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => '眠っていた通知']]];
$pswFiles = static fn (): \WebGenEngine\Server\PluginFiles => new \WebGenEngine\Server\PluginFiles($psw->api, $psw->plugins, $format, $psw->dir . '/site', 'Asia/Tokyo', static fn (): int => 1_765_500_000, 4_000_000, forms: $psw->forms->publishedForms(...));
$pswCheck = static fn (string $zip): array => $pswFiles()->handle('POST', 'check', null, json_encode(['zip' => $zip]), []);
$pswAdd = static function (string $zip) use ($psw, $pswFiles, $pswCheck): int {
    [$status, $checked] = $pswCheck($zip);
    if ($status === 200) {
        [$status] = $pswFiles()->handle('POST', 'import', null, json_encode(['zip' => $zip, 'plan' => $checked['plan']]), []);
    }
    ($psw->open)();
    return $status;
};
$pswRead = static fn (): array => $psw->rules->manage('GET', '/api/rules', '', $psw->forms->publishedForms())[1];
$pswStates = static fn (): array => array_column($pswRead()['pluginRules'] ?? [], 'enabled', 'id');
check($pswAdd($psrZip('notes', [$psTell, $psKeep, $psLater], '1')) === 200 && ($psw->enable)('notes', ['rule-mail', 'rule-entries']) === 200
    && (array_column($pswRead()['pluginRules'] ?? [], 'pluginEnabled', 'id')['notes:later'] ?? null) === false, 'a plugin with a rule it has off (no switch on the screen), on');
[$status] = $psw->rules->manage('POST', '/api/rules/plugin', json_encode(['plugin' => 'notes', 'rule' => 'tell', 'enabled' => false, 'expectedHash' => $pswRead()['pluginHash'] ?? '']), $psw->forms->publishedForms());
check($status === 200, 'an admin turns its notice off');
$pswV2 = $psrZip('notes', [$psKeep, ['enabled' => true] + $psLater, $psIdle], '2');
[, $checked] = $pswCheck($pswV2);
check(($checked['ruleOffs'] ?? null) === ['kept' => [], 'gone' => [['id' => 'tell', 'label' => '申し込みの通知']], 'new' => [['id' => 'later', 'label' => 'あとで使う通知', 'wasOff' => true]]]
    && array_column($checked['plugin']['rules'] ?? [], 'off', 'id') === ['later' => true], 'the check of a version dropping it and turning the plugin\'s own off on: that one comes in off, said as off before by the plugin (one the plugin has off still is not): ' . json_encode($checked['ruleOffs'] ?? $checked, JSON_UNESCAPED_UNICODE));
check($pswAdd($pswV2) === 200 && $pswStates() === ['notes:keep' => true, 'notes:later' => false, 'notes:idle' => false] && !isset($psw->plugins->ruleOffs()['notes']['idle']), 'added: it is off until an admin turns it on: ' . json_encode([$pswStates(), $psw->plugins->ruleOffs()]));
$clock += 600_001;
$before = count($outbox);
($psw->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && $psRan($psw) === ['notes:keep entry ok'],
    'a message: the rule the plugin had off sends nothing (the built-in notice goes): ' . json_encode($psRan($psw)));
$psw = null;

// A new version asking for other rights waits for an admin: none of its rules run meanwhile.
($ps->put)('plugins', 'notes', ['permissions' => ['rule-mail'], 'rules' => [$psTell]] + $psNotes);
$clock += 600_001;
$before = count($outbox);
$draftsBefore = count(($ps->drafts)());
($ps->send)($applicant);
check((array_column($ps->plugins->resolve()['list'], 'state', 'id')['notes'] ?? null) === 'changed' && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】お問い合わせが届きました' && $psRan($ps) === [] && count(($ps->drafts)()) === $draftsBefore, 'a version asking for other rights: changed, none of its rules run (the built-in notice)');
// Turned off: none run.
check(($ps->enable)('notes', ['rule-mail']) === 200, 'approved again');
$call($ps->api, '/api/plugins/notes/disable', []);
($ps->open)();
$clock += 600_001;
($ps->send)($applicant);
check($psRan($ps) === [], 'turned off: none of its rules run');

// Added from the screen: the one approved first is first, whatever its id; one whose plugin.json is
// changed behind it (a notice added, without rule-mail) does not read, and none of its rules run.
($ps->put)(Plugins::ADDED, 'zz-first', ['name' => '先に承認', 'permissions' => ['rule-mail'], 'rules' => [array_merge($psTell, ['do' => [['action' => 'notify', 'subject' => '先に承認したプラグインの通知']]])]]);
($ps->put)(Plugins::ADDED, 'aa-second', ['name' => '後に承認', 'permissions' => ['rule-mail', 'rule-entries'], 'rules' => [array_merge($psTell, ['do' => [['action' => 'notify', 'subject' => '後に承認したプラグインの通知']]]), $psKeep]]);
$clock += 1_000;
check(($ps->enable)('zz-first', ['rule-mail']) === 200, 'zz-first approved first');
$clock += 1_000;
check(($ps->enable)('aa-second', ['rule-mail', 'rule-entries']) === 200, 'aa-second approved after it');
$clock += 600_001;
$before = count($outbox);
($ps->send)($applicant);
check(count($outbox) === $before + 1 && $decodeWords(($outbox[$before] ?? $none)['subject']) === '【合成の祭】先に承認したプラグインの通知' && $psRan($ps) === ['aa-second:tell notify skipped one-mail', 'aa-second:keep entry ok', 'zz-first:tell notify ok'], 'two added from the screen: the one approved first sends the one e-mail, whatever the ids say: ' . json_encode($psRan($ps)));
file_put_contents($ps->dir . '/' . Plugins::ADDED . '/aa-second/plugin.json', json_encode(['version' => 1, 'id' => 'aa-second', 'name' => '後に承認', 'permissions' => ['rule-entries'], 'rules' => [$psKeep, array_merge($psTell, ['id' => 'sneak'])]], JSON_UNESCAPED_UNICODE));
($ps->open)();
$clock += 600_001;
$draftsBefore = count(($ps->drafts)());
($ps->send)($applicant);
$psRow = array_column($ps->plugins->resolve()['list'], null, 'id')['aa-second'] ?? [];
check(($psRow['state'] ?? null) === 'broken' && ($psRow['problem']['key'] ?? null) === 'permissions' && $psRan($ps) === ['zz-first:tell notify ok'] && count(($ps->drafts)()) === $draftsBefore, 'its plugin.json changed by hand to add a notice without rule-mail: it does not read, none of its rules run: ' . json_encode([$psRow['problem'] ?? null, $psRan($ps)], JSON_UNESCAPED_UNICODE));

// The drafts' limits are the site's, the plugins' drafts counted in them.
$psl = $psSite('plugin-rules-limit', ['entriesPerHour' => 1]);
($psl->put)('plugins', 'notes', ['permissions' => ['rule-entries'], 'rules' => [$psKeep]] + $psNotes);
($psl->enable)('notes', ['rule-entries']);
($psl->write)([['id' => 'own', 'label' => 'サイトの下書き', 'on' => ['form' => 'apply'], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]]]);
$clock += 600_001;
($psl->send)($applicant);
check($psRan($psl) === ['own entry ok', 'notes:keep entry failed limit-hour'] && count(($psl->drafts)()) === 1, 'one draft an hour (here): the site\'s is made, the plugin\'s refused: ' . json_encode($psRan($psl)));

// The review of ⑤b (中-1, PoC D5・F2・G2): the drafts made in a data type that is gone (its plugin turned off
// or deleted) cannot be seen nor deleted, so they are not counted as not looked at: the site's own rule
// makes its drafts again. Back on, they are seen and counted again.
// (As PoC G2: the site's own rule makes them in the plugin's type, out of the plugins' share; a plugin's
// own rule in its own type, PoC D5, is counted the same way.)
$psZz = ['id' => 'zz', 'label' => '名簿', 'title' => 'name', 'fields' => [['name' => 'name', 'label' => '名前', 'type' => 'text']]];
$psu = $psSite('plugin-rules-unseen', ['entries' => 3]);
($psu->put)('plugins', 'roster', ['name' => '名簿', 'permissions' => ['data-types'], 'types' => [$psZz]]);
($psu->enable)('roster', ['data-types']);
($psu->write)([
    ['id' => 'roster', 'label' => '名簿に', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '模擬店']]], 'do' => [['action' => 'entry', 'type' => 'zz', 'map' => ['name' => 'name']]]],
    ['id' => 'own', 'label' => 'サイトの下書き', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '展示']]], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]],
]);
foreach (range(1, 3) as $n) {
    $clock += 600_001;
    ($psu->send)(['name' => "名簿 {$n}"] + $applicant);
}
[, $psList] = $psu->api->handle('GET', '/api/plugins', '', ['host' => $host]);
check((array_column($psList['plugins'] ?? [], 'ruleDrafts', 'id')['roster'] ?? null) === 3, 'the list says how many drafts the rules left in its types not looked at yet, to say before it is turned off: ' . json_encode(array_column($psList['plugins'] ?? [], 'ruleDrafts', 'id')));
$call($psu->api, '/api/plugins/roster/disable', []);
($psu->open)();
[, $psList] = $psu->api->handle('GET', '/api/plugins', '', ['host' => $host]);
check((array_column($psList['plugins'] ?? [], 'ruleDrafts', 'id')['roster'] ?? null) === 3 && count(array_filter($psList['plugins'] ?? [], static fn (array $p): bool => isset($p['ruleDrafts']))) === 1, 'and still when it is off (they are kept, seen again when it is on); none on a plugin without such drafts');
[, $psShown] = $psu->rules->manage('GET', '/api/rules', '', $psu->forms->publishedForms());
$clock += 600_001;
($psu->send)(['kind' => '展示'] + $applicant);
check(count(($psu->drafts)()) === 4 && ($psShown['unseen'] ?? null) === 0 && $psRan($psu) === ['own entry ok'], 'the plugin turned off: its type\'s three drafts are not counted, the site\'s rule makes its draft: ' . json_encode([$psShown['unseen'] ?? null, $psRan($psu)]));
($psu->enable)('roster', ['data-types']);
[, $psShown] = $psu->rules->manage('GET', '/api/rules', '', $psu->forms->publishedForms());
$clock += 600_001;
($psu->send)(['kind' => '展示'] + $applicant);
check(($psShown['unseen'] ?? null) === 4 && $psRan($psu) === ['own entry failed limit-all'], 'on again: they are counted again (4 of 3), and the next is refused: ' . json_encode([$psShown['unseen'] ?? null, $psRan($psu)]));

// The review of ⑤b (低-3, PoC D2): the plugins' rules may take half of each of the drafts' limits at most, so
// a plugin's rule that meets every message never leaves the site's own rules none.
$psh = $psSite('plugin-rules-share', ['entriesPerHour' => 5]);
($psh->put)('plugins', 'greedy', ['name' => '全部を下書きに', 'permissions' => ['rule-entries'], 'rules' => [['id' => 'all', 'label' => 'すべて', 'on' => ['form' => 'apply'], 'do' => array_fill(0, 3, ['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']])]]]);
($psh->enable)('greedy', ['rule-entries']);
($psh->write)([['id' => 'own', 'label' => '展示の申し込み', 'on' => ['form' => 'apply'], 'if' => ['all' => [['field' => 'kind', 'is' => 'equals', 'value' => '展示']]], 'do' => [['action' => 'entry', 'type' => 'stall', 'map' => ['name' => 'name']]]]]);
$psShare = [];
foreach (['模擬店', '模擬店', '展示'] as $kind) {
    $clock += 1_000;
    ($psh->send)(['kind' => $kind] + $applicant);
    $psShare[] = $psRan($psh);
}
check($psShare[0] === ['greedy:all entry ok', 'greedy:all entry ok', 'greedy:all entry failed limit-hour'] && $psShare[1] === array_fill(0, 3, 'greedy:all entry failed limit-hour') && ($psShare[2][0] ?? null) === 'own entry ok' && count(($psh->drafts)()) === 3,
    'a plugin\'s rules take two of the hour\'s five (half), the site\'s rule still makes its draft: ' . json_encode($psShare));

// The review of ⑤b (6, PoC E2): of the notices not sent, one e-mail being sent already, one row a message.
$psw = $psSite('plugin-rules-wide');
($psw->put)('plugins', 'wide', ['name' => '多くの通知', 'permissions' => ['rule-mail'], 'rules' => array_map(static fn (int $n): array => ['id' => "tell-{$n}", 'label' => "通知 {$n}", 'on' => ['form' => 'apply'], 'do' => [['action' => 'notify', 'subject' => "通知 {$n}"]]], range(1, 6))]);
($psw->enable)('wide', ['rule-mail']);
$clock += 600_001;
($psw->send)($applicant);
check($psRan($psw) === ['wide:tell-2 notify skipped one-mail', 'wide:tell-1 notify ok'], 'six notices that meet: one sent, the rest one row: ' . json_encode($psRan($psw)));
$ps = $psl = $psu = $psh = $psw = null;

// ------------------------------------------------- part 13: the CSV of the messages (forms.md §7.2)

// The CSV of an answer of Forms::manage, read from its temporary file.
$csvOf = static fn (array $reply): ?string => is_resource($reply['file'] ?? null) ? (string) stream_get_contents($reply['file'], -1, 0) : null;
// Two forms on a page, a field of each with the same label; what anyone types starts as a formula does.
$cDb = TestDb::open('sqlite::memory:');
$cDir = $tmp . '/csv';
$cForms = new Forms($cDb, $format, $plain, $cDir, 'https://example.com/', $editor, [$editor], null, $now, timeZone: 'UTC');
$cApi = new Api($cDb, $cDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $cForms->actionFor(...));
$cPage = static fn (string $nameLabel): string => "<Form name=\"a\">\n  <Field type=\"text\" name=\"name\" label=\"{$nameLabel}\" />\n  <Field type=\"textarea\" name=\"note\" label=\"内容\" />\n  <Field type=\"checkbox\" name=\"agree\" label=\"同意\" />\n  <Submit>送る</Submit>\n</Form>\n"
    . "<Form name=\"b\">\n  <Field type=\"text\" name=\"who\" label=\"お名前\" />\n  <Submit>送る</Submit>\n</Form>\n";
$cCall = static function (string $path, array $body) use ($cApi, $call): array {
    return $call($cApi, $path, $body);
};
$cCall('/api/pages/top/load', ['initialSource' => $cPage('お名前')]);
$cCall('/api/pages/top/publish', ['revision' => 0]);
$cSend = static fn (string $form, array $fields): string => $cForms->receive('top', $form, http_build_query($fields, '', '&', PHP_QUERY_RFC1738), ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
$clock = 1_800_000_000_000;
$cAt = static function () use (&$clock): string {
    return gmdate('Y-m-d H:i:s', intdiv($clock, 1000));
};
$sentAll = [$cSend('a', ['name' => '=1+2', 'note' => "\"引用\", カンマ\r\n2 行目", 'agree' => 'on'])];
$t1 = $cAt();
$clock += 61_000;
$sentAll[] = $cSend('b', ['who' => '＠全角']);
$t2 = $cAt();
$clock += 61_000;
$sentAll[] = $cSend('a', ['name' => '-5', 'note' => "\tタブ"]);
$t3 = $cAt();
$cForms->manage('POST', '/api/inquiries/1/read', ['read' => true]);
[$status, $out] = $cForms->manage('POST', '/api/inquiries/export', []);
$want = "\xEF\xBB\xBF" . '"番号","受信日時","ページ","フォーム","状態","お名前（name）","内容","同意","お名前（who）"' . "\r\n"
    . "\"1\",\"{$t1}\",\"トップページ\",\"a\",\"既読\",\"'=1+2\",\"\"\"引用\"\", カンマ\n2 行目\",\"チェックあり\",\"\"\r\n"
    . "\"2\",\"{$t2}\",\"トップページ\",\"b\",\"未読\",\"\",\"\",\"\",\"'＠全角\"\r\n"
    . "\"3\",\"{$t3}\",\"トップページ\",\"a\",\"未読\",\"'-5\",\"'\tタブ\",\"チェックなし\",\"\"\r\n";
check($sentAll === array_fill(0, 3, 'https://example.com/_wge/forms/sent.html') && $status === 200 && $csvOf($out) === $want && $out['length'] === strlen($want) && $out['count'] === 3 && $out['filename'] === 'inquiries-' . gmdate('Ymd-Hi', intdiv($clock, 1000)) . '.csv',
    'the CSV: oldest first, times in the site\'s zone, a column a field name (labels alike told apart by the name), quotes doubled, line ends in a cell kept, a check box in words, and what starts as a formula starts with \' : ' . json_encode([$csvOf($out)], JSON_UNESCAPED_UNICODE));
// The label a field has now heads its column; a message whose fields cannot be read is a row of its own still.
[, $saved] = $cCall('/api/pages/top/draft', ['source' => $cPage('氏名'), 'baseRevision' => 0]);
[$status] = $cCall('/api/pages/top/publish', ['revision' => $saved['revision'] ?? -1]);
$clock += 61_000;
$cSend('a', ['name' => '合成 花子']);
$cDb->prepare("INSERT INTO form_messages (page, form, at, fields, read_at) VALUES ('top', 'a', ?, 'not json', NULL)")->execute([$clock + 1]);
[, $out] = $cForms->manage('POST', '/api/inquiries/export', []);
$lines = explode("\r\n", (string) $csvOf($out));
check($status === 200 && $lines[0] === "\xEF\xBB\xBF" . '"番号","受信日時","ページ","フォーム","状態","氏名","内容","同意","お名前"' && str_ends_with($lines[4], '"未読","合成 花子","","チェックなし",""') && str_ends_with($lines[5], '"a","未読","","","",""') && $out['count'] === 5,
    'the newest label heads the column; a message that cannot be read is a row with its cells empty: ' . json_encode(array_slice($lines, 0, 6), JSON_UNESCAPED_UNICODE));
// Each cell: quoted; what a spreadsheet would take for a formula made words (=, +, -, @, |, a tab, a line end, the wide ones).
$cells = [];
foreach (['=A1', '+1', '-1', '@x', "\tx", "\rx", "\nx", '＝1', '＋1', '－1', '＠x', 'a=b', '', '"', '合成'] as $v) {
    $cells[] = Forms::csvCell($v);
}
check($cells === ['"\'=A1"', '"\'+1"', '"\'-1"', '"\'@x"', "\"'\tx\"", "\"'\rx\"", "\"'\nx\"", '"\'＝1"', '"\'＋1"', '"\'－1"', '"\'＠x"', '"a=b"', '""', '""""', '"合成"'],
    'a cell: quoted, its quotes doubled, a formula\'s start made words: ' . json_encode($cells, JSON_UNESCAPED_UNICODE));
// Past spaces and marks not seen, the pipe, the small ＝＋ and the minus sign (the review of #240, low 1), and bytes
// not UTF-8 (its info 1: the test cannot read them): made words too. Spaces before words stay as they are.
$guarded = [' =1+1', '  +1', "\u{00A0}=1+1", "\u{3000}=1+1", "\u{200B}=1+1", "\u{FEFF}=1+1", "\u{202E}=1+1", "\u{2066}@x", "\x0B=1", "\x00=1", "\u{0085}+1", "\u{00AD}=1", "\u{061C}=1", "\u{2060}-1", "\u{202F}=1", "\t =1",
    '|cmd', "\u{2212}1+1", "\u{FE66}1", "\u{FE62}1", "=1+1\xFF", "\xFF=1", "a\xFF"];
$cells = array_map(Forms::csvCell(...), $guarded);
$notGuarded = array_map(Forms::csvCell(...), [' 合成', "\u{3000}花子", ' ', 'a|b', '1−2']);
check($cells === array_map(static fn (string $v): string => '"\'' . $v . '"', $guarded) && $notGuarded === ['" 合成"', "\"\u{3000}花子\"", '" "', '"a|b"', '"1−2"'],
    'a formula past spaces or marks not seen, a pipe, the small and the minus sign, bytes not UTF-8: made words; spaces before words kept as they are: '
    . json_encode([$cells, $notGuarded], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
// None kept: the header only.
$eForms = new Forms(TestDb::open('sqlite::memory:'), $format, $plain, $tmp . '/csv-none', 'https://example.com/', $editor, [$editor], null, $now);
check($csvOf($eForms->manage('POST', '/api/inquiries/export', [])[1]) === "\xEF\xBB\xBF\"番号\",\"受信日時\",\"ページ\",\"フォーム\",\"状態\"\r\n", 'none kept (no table yet): the header only');
// Not made (here: a table without a column the second read asks for): a 500 that says so, so the record of
// changes has it (the review's info 7). (On MySQL the table made so still had the column: SQLite's only.)
if (TestDb::sqliteOnly('a table made without a column (SQLite\'s CREATE TABLE as written)')) {
    $fDb = TestDb::open('sqlite::memory:');
    $fDb->exec('CREATE TABLE form_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, page TEXT NOT NULL, form TEXT NOT NULL, at INTEGER NOT NULL, fields TEXT NOT NULL)');
    $fDb->exec("INSERT INTO form_messages (page, form, at, fields) VALUES ('top', 'a', 1, '[]')");
    $fForms = new Forms($fDb, $format, $plain, $tmp . '/csv-failed', 'https://example.com/', $editor, [$editor], null, $now);
    $logged = ini_set('error_log', $tmp . '/csv-failed.log');
    [$status, $failed] = $fForms->manage('POST', '/api/inquiries/export', []);
    ini_set('error_log', (string) $logged);
    check($status === 500 && $failed['reason'] === 'export-failed' && !isset($failed['file']) && str_contains($failed['message'] ?? '', 'CSV ファイルを作成できませんでした'), 'a CSV not made: a 500 that says so: ' . json_encode([$status, array_diff_key($failed, ['file' => 1])], JSON_UNESCAPED_UNICODE));
    $fForms = $fDb = $failed = null;
}
$cDb = $cForms = $cApi = $eForms = null;

// Made a few rows at a time and never held whole (the review of #240, middle 1: 2,000 messages of
// 10,000 four-byte characters took a CSV of some 80 MB at once, and a server of 128 MB stopped): 300 such
// messages (a CSV of some 12 MB) take a few MB more than none, not the CSV's size and more.
$mDbig = TestDb::open('sqlite::memory:');
$mBig = new Forms($mDbig, $format, $plain, $tmp . '/csv-big', 'https://example.com/', $editor, [$editor], null, $now, ['form' => 1000, 'all' => 1000, 'windowMs' => 600_000, 'kept' => 2000], timeZone: 'UTC');
$mApi = new Api($mDbig, $tmp . '/csv-big', $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $mBig->actionFor(...));
$call($mApi, '/api/pages/top/load', ['initialSource' => "<Form name=\"a\">\n  <Field type=\"textarea\" name=\"note\" label=\"内容\" />\n  <Submit>送る</Submit>\n</Form>\n"]);
$call($mApi, '/api/pages/top/publish', ['revision' => 0]);
$mBig->receive('top', 'a', 'note=x', ['content-type' => 'application/x-www-form-urlencoded']);
$bigFields = json_encode([['name' => 'note', 'label' => '内容', 'type' => 'textarea', 'value' => str_repeat("\u{1F600}", 10_000)]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$insert = $mDbig->prepare("INSERT INTO form_messages (page, form, at, fields, read_at) VALUES ('top', 'a', ?, ?, NULL)");
$mDbig->exec('BEGIN');
for ($i = 0; $i < 300; $i++) {
    $insert->execute([$clock + 1 + $i, $bigFields]);
}
$mDbig->exec('COMMIT');
gc_collect_cycles();
memory_reset_peak_usage();
$before = memory_get_usage();
[$status, $big] = $mBig->manage('POST', '/api/inquiries/export', []);
$grew = memory_get_peak_usage() - $before;
check($status === 200 && $big['count'] === 301 && $big['length'] > 12_000_000 && $grew < 8 * 1048576, 'a CSV of some 12 MB (300 messages of 10,000 4-byte characters) made with a few MB, never held whole: ' . round($grew / 1048576, 1) . ' MB more at the most');
// And sent as it is read (as the entry sends it, Forms::sendCsv; PHP's output passed on a piece at a time): its bytes all, in a few MB.
$sentBytes = 0;
$hash = hash_init('sha256');
memory_reset_peak_usage();
$before = memory_get_usage();
ob_start(static function (string $piece) use (&$sentBytes, $hash): string {
    $sentBytes += strlen($piece);
    hash_update($hash, $piece);
    return '';
}, 65_536);
Forms::sendCsv($big['file']);
ob_end_clean();
$grew = memory_get_peak_usage() - $before;
// (What was sent is what was written: its last row the last message's.)
$whole = (string) stream_get_contents($big['file'], -1, 0);
check($sentBytes === $big['length'] && $grew < 8 * 1048576 && hash_final($hash) === hash('sha256', $whole) && str_ends_with($whole, '"a","未読","' . str_repeat("\u{1F600}", 10_000) . "\"\r\n") && substr_count($whole, "\r\n") === 302,
    'the CSV sent a piece at a time, every byte of it, in a few MB: ' . json_encode([$sentBytes, $big['length'], round($grew / 1048576, 1)]));
Forms::csvDone($big['file'], $big['path']);
$big = $whole = $insert = $mBig = $mApi = $mDbig = $hash = null;

// Its temporary file (the review of #240's second look, low 1): in WGE's data folder, 0600, its name gone
// at once where the system lets it (so a process killed while it sends leaves nothing); one a request cut
// off left is taken away at the next CSV, nothing else of the folder, a link neither followed nor written.
$lDir = $tmp . '/csv-data';
mkdir($lDir, 0700, true);
$lDb = TestDb::open('sqlite::memory:');
$lForms = new Forms($lDb, $format, $plain, $tmp . '/csv-data-site', 'https://example.com/', $editor, [$editor], null, $now, dataDir: $lDir);
file_put_contents($lDir . '/.csv-0123456789abcdef.tmp', "\xEF\xBB\xBF\"番号\" left by a request cut off");
file_put_contents($lDir . '/.csv-keep.tmp', 'not of the name');
file_put_contents($lDir . '/wge.json', '{}');
$target = $tmp . '/csv-link-target.txt';
file_put_contents($target, 'never written');
$linked = DIRECTORY_SEPARATOR === '/' && @symlink($target, $lDir . '/.csv-fedcba9876543210.tmp');
[$status, $lOut] = $lForms->manage('POST', '/api/inquiries/export', []);
$meta = is_resource($lOut['file'] ?? null) ? stream_get_meta_data($lOut['file']) : [];
$mode = is_resource($lOut['file'] ?? null) ? fstat($lOut['file'])['mode'] & 0777 : -1;
$during = array_values(array_filter(scandir($lDir) ?: [], static fn (string $f): bool => str_starts_with($f, '.csv-')));
Forms::csvDone($lOut['file'], $lOut['path']);
$after = array_values(array_filter(scandir($lDir) ?: [], static fn (string $f): bool => str_starts_with($f, '.csv-')));
check($status === 200 && dirname((string) ($meta['uri'] ?? '')) === $lDir && (DIRECTORY_SEPARATOR !== '/' || ($mode === 0600 && $lOut['path'] === null))
    && $during === array_values(array_filter(['.csv-fedcba9876543210.tmp', '.csv-keep.tmp'], static fn (string $f): bool => $f !== '.csv-fedcba9876543210.tmp' || $linked))
    && $after === $during && is_file($lDir . '/wge.json') && file_get_contents($target) === 'never written',
    'the CSV\'s temporary file: in the data folder, 0600, its name gone while it is held; the one left before taken away, nothing else, the link left as it is: ' . json_encode([$meta['uri'] ?? null, decoct($mode), $lOut['path'] ?? null, $during, $after]));
$lForms = $lDb = $lOut = null;

// ------------------------------------------------- part 14: radio buttons, a group of check boxes, a date, a number (forms.md §2.2)

$tDb = TestDb::open('sqlite::memory:');
$tDir = $tmp . '/kinds';
$tForms = new Forms($tDb, $format, $plain, $tDir, 'https://example.com/', $editor, [$editor], null, $now, timeZone: 'UTC');
$tApi = new Api($tDb, $tDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $tForms->actionFor(...));
$tSource = static fn (string $fields): string => "<Form name=\"apply\">\n  <Field type=\"text\" name=\"name\" label=\"お名前\" />\n{$fields}  <Submit>送る</Submit>\n</Form>\n";
$kinds = "  <Field type=\"radio\" name=\"style\" label=\"参加の形\" options=\"見学|出展 &amp; 協賛\" required=\"true\" />\n"
    . "  <Field type=\"checkboxes\" name=\"days\" label=\"参加する日\" options=\"1 日目|2 日目|3 日目\" />\n"
    . "  <Field type=\"date\" name=\"day\" label=\"希望日\" required=\"true\" />\n"
    . "  <Field type=\"number\" name=\"people\" label=\"人数\" />\n";
// Publishing: choices for radio buttons and a group; a group is never required; the longest each lets one type counted.
$tProblem = static function (string $id, string $fields) use ($tDb, $tForms, $call, $tApi, $tSource): ?string {
    $call($tApi, "/api/pages/{$id}/load", ['initialSource' => $tSource($fields), 'meta' => ['title' => $id, 'path' => "{$id}.html"]]);
    return $tForms->publishProblem($id, 0)['problem'] ?? null;
};
check($tProblem('p1', $kinds) === null, 'a form of radio buttons, a group of check boxes, a date and a number is published');
check($tProblem('p2', "  <Field type=\"radio\" name=\"r\" label=\"R\" />\n") === 'no-choices' && $tProblem('p3', "  <Field type=\"checkboxes\" name=\"c\" label=\"C\" />\n") === 'no-choices', 'radio buttons and a group without choices: refused');
$call($tApi, '/api/pages/p4/load', ['initialSource' => $tSource("  <Field type=\"checkboxes\" name=\"c\" label=\"C\" options=\"a|b\" required=\"true\" />\n")]);
$required = $tForms->publishProblem('p4', 0);
// Since 2026-12-13 (forms.md §2.3): a group required is published; the server refuses one sent with none checked.
check($required === null, 'a group of check boxes required: published (the server checks "one at least"): ' . json_encode($required, JSON_UNESCAPED_UNICODE));
$many = implode('|', array_map(static fn (int $i): string => sprintf('%02d', $i) . str_repeat('あ', 98), range(1, 30)));
check($tProblem('p5', "  <Field type=\"textarea\" name=\"t1\" label=\"T\" />\n  <Field type=\"textarea\" name=\"t2\" label=\"T\" />\n  <Field type=\"checkboxes\" name=\"c\" label=\"C\" options=\"{$many}\" />\n") === 'too-long',
    'a group counts all its choices, one to a line (2 × 4,000 + 30 × 100 + 29 > 10,000): too long to take');
check($tProblem('p6', "  <Field type=\"textarea\" name=\"t1\" label=\"T\" />\n  <Field type=\"textarea\" name=\"t2\" label=\"T\" />\n  <Field type=\"radio\" name=\"c\" label=\"C\" options=\"{$many}\" />\n") === null, 'radio buttons count their longest choice only');
$call($tApi, '/api/pages/p1/publish', ['revision' => 0]);
$html = (string) file_get_contents($tDir . '/p1.html');
check(str_contains($html, '<fieldset class="wge-field" id="wge-apply_style">') && str_contains($html, 'type="date" id="wge-apply_day" name="day" max="9999-12-31" required=""') && str_contains($html, 'inputmode="numeric" pattern="[0-9]*" id="wge-apply_people"'), 'published as fieldsets, a date field and a field of digits');
// Taking them: what a browser sends, kept; anything else refused as invalid.
$tSend = static function (string $body) use ($tForms): string {
    return basename($tForms->receive('p1', 'apply', $body, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']), '.html');
};
$enc = static fn (string $s): string => rawurlencode($s);
$base = 'name=a&style=' . $enc('見学') . '&day=2026-12-24';
$taken = [$tSend($base . '&days=' . $enc('3 日目') . '&days=' . $enc('1 日目') . '&people=0042'), $tSend('style=' . $enc('出展 & 協賛') . '&day=2028-02-29'), $tSend($base . '&people=')];
$kept = array_map(static fn (string $f): array => array_column(json_decode($f, true), 'value', 'name'), $tDb->query('SELECT fields FROM form_messages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
check($taken === ['sent', 'sent', 'sent'] && $kept[0] === ['name' => 'a', 'style' => '見学', 'days' => "1 日目\n3 日目", 'day' => '2026-12-24', 'people' => '0042'] && $kept[1]['days'] === '' && $kept[1]['style'] === '出展 & 協賛' && $kept[2]['people'] === '',
    'taken: a radio button\'s choice, the boxes checked (in the field\'s order, one to a line), a date that is, digits as typed; none checked, none typed, empty: ' . json_encode([$taken, $kept], JSON_UNESCAPED_UNICODE));
$refused = [];
foreach ([
    'a choice the radio buttons do not have' => 'name=a&style=' . $enc('飲食') . '&day=2026-12-24',
    'radio buttons left (required)' => 'name=a&day=2026-12-24',
    'a radio button twice' => $base . '&style=' . $enc('見学'),
    'a box the group does not have' => $base . '&days=' . $enc('4 日目'),
    'more boxes than the group has' => $base . str_repeat('&days=' . $enc('1 日目'), 4),
    'a day there is not' => 'name=a&style=' . $enc('見学') . '&day=2026-02-30',
    'a date of another shape' => 'name=a&style=' . $enc('見学') . '&day=2026%2F12%2F24',
    'a year of five digits' => 'name=a&style=' . $enc('見学') . '&day=12026-12-24',
    'the year 0' => 'name=a&style=' . $enc('見学') . '&day=0000-01-01',
    'a date left (required)' => 'name=a&style=' . $enc('見学') . '&day=',
    'a number with a letter' => $base . '&people=12a',
    'a number below zero' => $base . '&people=-1',
    'wide digits' => $base . '&people=' . $enc('１２'),
    'a number of 16 digits' => $base . '&people=' . str_repeat('9', 16),
    'a decimal' => $base . '&people=1.5',
    'a one-line field twice' => $base . '&name=b',
] as $what => $body) {
    $refused[$what] = $tSend($body);
}
check(array_unique(array_values($refused)) === ['error-invalid'], 'refused as invalid: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
check($tSend($base . '&people=' . str_repeat('9', 15)) === 'sent' && $tSend('name=a&style=' . $enc('見学') . '&day=9999-12-31') === 'sent', '15 digits, and the last day of the year 9999: taken');
// A group since taken out of the form, two of its boxes sent from a page opened before: the page changed (not invalid).
check($tSend($base . '&gone=a&gone=b') === 'error-changed', 'a name the form no longer has, sent twice: changed, so the visitor opens the page again');
// In the CSV and the e-mail notice, the boxes checked: one to a line in the CSV's cell, on one line in the notice.
$csv = (string) $csvOf($tForms->manage('POST', '/api/inquiries/export', [])[1]);
$field = new ReflectionMethod(FormNotices::class, 'field');
check(str_contains($csv, "\"1 日目\n3 日目\"") && $field->invoke(null, ['name' => 'days', 'label' => '参加する日', 'type' => 'checkboxes', 'value' => "1 日目\n3 日目"]) === ['参加する日：1 日目、3 日目'] && $field->invoke(null, ['name' => 'days', 'label' => '参加する日', 'type' => 'checkboxes', 'value' => '']) === ['参加する日：（未入力）'],
    'the boxes checked: in the CSV one to a line, in the notice on one line');
// A rule's "contains" of a group is one of its choices whole; a radio's "equals" as a select's (rules.md).
check(FormRules::meets(['if' => ['all' => [['field' => 'days', 'is' => 'contains', 'value' => '1 日目']]]], [['name' => 'days', 'type' => 'checkboxes', 'value' => "1 日目\n3 日目"]])
    && !FormRules::meets(['if' => ['all' => [['field' => 'days', 'is' => 'contains', 'value' => '日目']]]], [['name' => 'days', 'type' => 'checkboxes', 'value' => "1 日目\n3 日目"]])
    && FormRules::meets(['if' => ['all' => [['field' => 'days', 'is' => 'contains', 'value' => '日目']]]], [['name' => 'days', 'type' => 'text', 'value' => '1 日目']]),
    'a group\'s "contains": one of its choices whole, never part of one (another kind of field: part of its words, as before)');
$tDb = $tForms = $tApi = null;

// ------------------------------------------------- part 15: the page after sending, ranges, decimals, a group required (forms.md §2.3, §5.1)

$uDb = TestDb::open('sqlite::memory:');
$uDir = $tmp . '/after';
$uForms = new Forms($uDb, $format, $plain, $uDir, 'https://example.com/', $editor, [$editor], null, $now);
$uApi = new Api($uDb, $uDir, $format, $plain, $now, hosts: [$host], siteUrl: 'https://example.com/', site: new Site('x', $schema), formAction: $uForms->actionFor(...));
$uPage = static function (string $id, string $source, ?string $path = null, bool $publish = true) use ($uApi, $call): void {
    $call($uApi, "/api/pages/{$id}/load", ['initialSource' => $source, 'meta' => ['title' => $id] + ($path === null ? [] : ['path' => $path])]);
    if ($publish) {
        $call($uApi, "/api/pages/{$id}/publish", ['revision' => 0]);
    }
};
$uText = "<Section>\n  <Heading level=\"1\">ありがとうございました</Heading>\n</Section>\n";
$uPage('thanks', $uText, 'thanks.html');
$uPage('sub', $uText);
$uPage('draft-only', $uText, 'draft-only.html', false);
$uPage('later-off', $uText, 'later-off.html');
$uPage('later-gone', $uText, 'later-gone.html');
$uPage('part-header', "<Section>\n  <Text>ヘッダー</Text>\n</Section>\n");
$uForm = static fn (string $thanks): string => '<Form name="apply" thanks="' . htmlspecialchars($thanks, ENT_QUOTES) . "\">\n  <Field type=\"text\" name=\"name\" label=\"お名前\" required=\"true\" />\n  <Submit>送る</Submit>\n</Form>\n";
$uAfter = [
    'to-thanks' => 'thanks',
    'to-sub' => 'sub',
    'to-draft' => 'draft-only',
    'to-off' => 'later-off',
    'to-gone' => 'later-gone',
    'to-none' => 'no-such-page',
    'to-part' => 'part-header',
    'to-evil' => 'https://evil.example/',
    'to-slashes' => '//evil.example',
    'to-script' => 'javascript:alert(1)',
    'to-up' => '../thanks',
    'to-self' => 'to-self',
];
foreach ($uAfter as $page => $thanks) {
    $uPage($page, $uForm($thanks), "{$page}.html");
}
check(is_file($uDir . '/to-evil.html') && !str_contains((string) file_get_contents($uDir . '/to-evil.html'), 'evil.example') && !str_contains((string) file_get_contents($uDir . '/to-thanks.html'), 'thanks='), 'the page after sending is not written in the published page (the server alone reads it)');
$call($uApi, '/api/pages/later-off/undo-publish', ['versionId' => 1, 'unpublish' => true]);
$call($uApi, '/api/pages/later-gone/undo-publish', ['versionId' => 1, 'unpublish' => true]);
[$goneStatus] = $call($uApi, '/api/pages/later-gone/delete', []);
$uSend = static fn (string $page, string $body = 'name=a'): string => $uForms->receive($page, 'apply', $body, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']);
$uSent = 'https://example.com/_wge/forms/sent.html';
$went = [];
foreach (array_keys($uAfter) as $page) {
    $went[$page] = $uSend($page);
}
check($went['to-thanks'] === 'https://example.com/thanks.html' && $went['to-sub'] === 'https://example.com/sub/',
    'sent, the form names a published page: the answer goes to that page, its address made from the site\'s and the page\'s path: ' . json_encode($went));
check($went['to-self'] === 'https://example.com/to-self.html', 'the form\'s own page may be the one after sending');
check($goneStatus === 200 && $went['to-draft'] === $uSent && $went['to-off'] === $uSent && $went['to-gone'] === $uSent && $went['to-none'] === $uSent && $went['to-part'] === $uSent,
    "a page never published, taken off the site, deleted ({$goneStatus}), not there, the header: the fixed page that says it was sent: " . json_encode($went));
check($went['to-evil'] === $uSent && $went['to-slashes'] === $uSent && $went['to-script'] === $uSent && $went['to-up'] === $uSent,
    'an address elsewhere, //, javascript:, ../ written as the page: never followed, the fixed page: ' . json_encode($went));
// What the request says never chooses the page: a field the form does not have is the page changed.
check($uSend('to-evil', 'name=a&thanks=' . rawurlencode('https://evil.example/')) === 'https://example.com/_wge/forms/error-changed.html' && $uSend('to-thanks', 'name=a&thanks=sub') === 'https://example.com/_wge/forms/error-changed.html',
    'a "thanks" sent with the message: not a field of the form (changed), never where the answer goes');
check($uSend('to-thanks', 'name=') === 'https://example.com/_wge/forms/error-invalid.html', 'refused, it still goes to the page that says why');
check($uSend('to-thanks', 'wge_trap=x&name=a') === 'https://example.com/thanks.html' && $uSend('to-evil', 'wge_trap=x&name=a') === $uSent, 'a robot that filled the hidden field goes where a person goes (so it cannot tell)');
check((int) $uDb->query('SELECT COUNT(*) FROM form_messages')->fetchColumn() === 12, 'the twelve messages sent are kept (not the robots\'): ' . $uDb->query('SELECT COUNT(*) FROM form_messages')->fetchColumn());
// The page's address moved: the answer follows it.
[$metaStatus] = $call($uApi, '/api/pages/thanks/meta', ['title' => 'thanks', 'path' => 'done/index.html']);
[$movedStatus] = $call($uApi, '/api/pages/thanks/publish', ['revision' => 0]);
$moved = $uSend('to-thanks');
check($moved === 'https://example.com/done/', "the page moved to another address: the answer goes to the new one ({$metaStatus} {$movedStatus} {$moved})");
check($uForms->publishProblem('to-evil', 0) === null, 'a page after sending that is not one is no reason to refuse publishing (the fixed page is used)');

// Ranges: a date's first and last day, a number's least and most and its step (decimals, below zero).
$vSource = "<Form name=\"apply\">\n"
    . "  <Field type=\"date\" name=\"day\" label=\"希望日\" min=\"2026-12-01\" max=\"2027-01-31\" />\n"
    . "  <Field type=\"number\" name=\"temp\" label=\"気温\" min=\"-20\" max=\"40.5\" step=\"0.1\" />\n"
    . "  <Field type=\"number\" name=\"people\" label=\"人数\" required=\"true\" min=\"1\" max=\"10\" />\n"
    . "  <Field type=\"number\" name=\"weight\" label=\"重さ\" step=\"0.25\" />\n"
    . "  <Field type=\"number\" name=\"count\" label=\"個数\" />\n"
    . "  <Field type=\"number\" name=\"wide\" label=\"幅\" min=\"-9999999999.999999\" max=\"9999999999.999999\" step=\"0.000001\" />\n"
    . "  <Field type=\"checkboxes\" name=\"days\" label=\"参加する日\" required=\"true\" options=\"1 日目|2 日目\" />\n"
    . "  <Submit>送る</Submit>\n</Form>\n";
$uPage('ranges', $vSource, 'ranges.html', false);
check($uForms->publishProblem('ranges', 0) === null, 'a form with ranges, a step, and a group of check boxes required is published: ' . json_encode($uForms->publishProblem('ranges', 0), JSON_UNESCAPED_UNICODE));
$call($uApi, '/api/pages/ranges/publish', ['revision' => 0]);
$html = (string) file_get_contents($uDir . '/ranges.html');
check(str_contains($html, '<input class="wge-field-input" type="date" id="wge-apply_day" name="day" min="2026-12-01" max="2027-01-31">')
    && str_contains($html, '<input class="wge-field-input" type="number" id="wge-apply_temp" name="temp" min="-20" max="40.5" step="0.1">')
    && str_contains($html, '<input class="wge-field-input" type="number" id="wge-apply_people" name="people" min="1" max="10" required="">')
    && str_contains($html, '<input class="wge-field-input" type="number" id="wge-apply_weight" name="weight" step="0.25">')
    && str_contains($html, 'inputmode="numeric" pattern="[0-9]*" id="wge-apply_count"')
    && str_contains($html, '<legend class="wge-field-label">参加する日 <span class="wge-field-required">必須</span></legend>') && !str_contains($html, 'name="days" value="1 日目" required'),
    'published: a date with its range, numbers with theirs (a number box), digits as before without; a group required says so (its boxes are not each required)');
$vSend = static fn (string $body): string => basename($uForms->receive('ranges', 'apply', $body, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']), '.html');
$vOk = 'people=3&days=' . rawurlencode('1 日目');
$taken = [];
foreach ([
    'the first day' => '&day=2026-12-01',
    'the last day' => '&day=2027-01-31',
    'below zero, a decimal' => '&temp=-12.5',
    'the least' => '&temp=-20',
    'the most' => '&temp=40.5',
    'a decimal of the step\'s' => '&temp=0.1',
    'a trailing zero' => '&temp=1.50',
    'a point first' => '&temp=.5',
    'a step from zero (no least)' => '&weight=-0.75',
    'many steps' => '&weight=1000000',
    'an exponent, as a browser lets one type' => '&weight=1e2',
    'digits as before' => '&count=0042',
    'both boxes' => '&days=' . rawurlencode('2 日目'),
    // The longest a range is written in (sign, ten digits, point, six), and with an exponent (review D26, low 1).
    'the most of the widest range (17 characters)' => '&wide=9999999999.999999',
    'the least of the widest range (18 characters)' => '&wide=-9999999999.999999',
    'sixteen characters' => '&wide=123456789.123456',
    'the least with an exponent (20 characters)' => '&wide=-9.999999999999999e9',
] as $what => $more) {
    $taken[$what] = $vSend($vOk . $more);
}
check(array_unique(array_values($taken)) === ['sent'], 'taken: ' . json_encode($taken, JSON_UNESCAPED_UNICODE));
$refused = [];
foreach ([
    'a day before the first' => $vOk . '&day=2026-11-30',
    'a day after the last' => $vOk . '&day=2027-02-01',
    'below the least' => $vOk . '&temp=-20.1',
    'above the most' => $vOk . '&temp=40.6',
    'more decimals than the step' => $vOk . '&temp=1.25',
    'off the step' => $vOk . '&weight=0.3',
    'a decimal where the step is 1 (least and most only)' => 'people=2.5&days=' . rawurlencode('1 日目'),
    'above the most where the step is 1' => 'people=11&days=' . rawurlencode('1 日目'),
    'a number of another shape' => $vOk . '&temp=1.2.3',
    'a plus sign' => $vOk . '&temp=%2B1',
    'a comma' => $vOk . '&temp=1%2C5',
    'a point last' => $vOk . '&temp=1.',
    'a point alone' => $vOk . '&temp=.',
    'a minus alone' => $vOk . '&temp=-',
    'wide digits' => $vOk . '&temp=' . rawurlencode('１'),
    'spaces inside' => $vOk . '&temp=1%20000',
    'Infinity' => $vOk . '&weight=Infinity',
    'NaN' => $vOk . '&weight=NaN',
    'hex' => $vOk . '&weight=0x10',
    'an exponent past the range' => $vOk . '&temp=1e3',
    'a tiny exponent off the step' => $vOk . '&weight=1e-300',
    'a huge exponent' => $vOk . '&weight=1e300',
    'too long' => $vOk . '&weight=' . str_repeat('1', 16),
    'above the widest range' => $vOk . '&wide=10000000000',
    'longer than a range\'s number is written (zeros first)' => $vOk . '&wide=' . str_repeat('0', 22) . '1',
    'a negative where the field takes digits' => $vOk . '&count=-1',
    'a decimal where the field takes digits' => $vOk . '&count=1.5',
    'required, left' => 'days=' . rawurlencode('1 日目'),
    'a group required, none checked' => 'people=3',
    'a group required, an empty value' => 'people=3&days=',
] as $what => $body) {
    $refused[$what] = $vSend($body);
}
check(array_unique(array_values($refused)) === ['error-invalid'], 'refused as invalid: ' . json_encode($refused, JSON_UNESCAPED_UNICODE));
// Publishing refuses a range written wrong: the shape for its kind, the least above the most, a step not above zero.
$vProblem = static function (string $id, string $field) use ($uPage, $uForms): ?array {
    $uPage($id, "<Form name=\"apply\">\n{$field}  <Submit>送る</Submit>\n</Form>\n", "{$id}.html", false);
    return $uForms->publishProblem($id, 0);
};
$bad = [];
foreach ([
    'a date of another shape' => "  <Field type=\"date\" name=\"d\" label=\"D\" min=\"2026/12/01\" />\n",
    'a day there is not' => "  <Field type=\"date\" name=\"d\" label=\"D\" max=\"2026-02-30\" />\n",
    'the first after the last' => "  <Field type=\"date\" name=\"d\" label=\"D\" min=\"2027-01-01\" max=\"2026-12-31\" />\n",
    'a date with a step' => "  <Field type=\"date\" name=\"d\" label=\"D\" step=\"7\" />\n",
    'a number not one' => "  <Field type=\"number\" name=\"n\" label=\"N\" min=\"ten\" />\n",
    'an exponent' => "  <Field type=\"number\" name=\"n\" label=\"N\" max=\"1e3\" />\n",
    'too many digits' => "  <Field type=\"number\" name=\"n\" label=\"N\" max=\"12345678901\" />\n",
    'too many decimals' => "  <Field type=\"number\" name=\"n\" label=\"N\" step=\"0.0000001\" />\n",
    'the least above the most' => "  <Field type=\"number\" name=\"n\" label=\"N\" min=\"5\" max=\"-5\" />\n",
    'a step of zero' => "  <Field type=\"number\" name=\"n\" label=\"N\" step=\"0\" />\n",
    'a step below zero' => "  <Field type=\"number\" name=\"n\" label=\"N\" step=\"-1\" />\n",
    'a range on a one-line field' => "  <Field type=\"text\" name=\"t\" label=\"T\" min=\"1\" />\n",
] as $what => $field) {
    $p = $vProblem('bad-' . substr(md5($what), 0, 8), $field);
    $bad[$what] = ($p['problem'] ?? 'none') . (isset($p['field']) && str_contains($p['message'] ?? '', '「' . $p['field'] . '」') ? '' : ' (no field)');
}
check(array_unique(array_values($bad)) === ['bad-range'], 'a range written wrong: not published (bad-range, with the field): ' . json_encode($bad, JSON_UNESCAPED_UNICODE));
// What a number with a range lets one type counts as Forms::RANGE_LENGTH towards the total (review D26, low 1):
// two textareas (8,000), nine one-line fields (1,800) and ten numbers with a range (220) are too long.
$vMany = static fn (int $numbers): string => "  <Field type=\"textarea\" name=\"m1\" label=\"M\" />\n  <Field type=\"textarea\" name=\"m2\" label=\"M\" />\n"
    . implode('', array_map(static fn (int $i): string => "  <Field type=\"text\" name=\"t{$i}\" label=\"T\" />\n", range(1, 9)))
    . implode('', array_map(static fn (int $i): string => "  <Field type=\"number\" name=\"n{$i}\" label=\"N\" max=\"5\" />\n", range(1, $numbers)));
check(defined(Forms::class . '::RANGE_LENGTH') && ($vProblem('many-9', $vMany(9))['problem'] ?? null) === null && ($vProblem('many-10', $vMany(10))['problem'] ?? null) === 'too-long',
    'numbers with a range count Forms::RANGE_LENGTH characters each towards the total');
// A form published without publishProblem (Api alone: the forms off then, review D26 info 1): a range not written
// right is not used (the field takes what it takes without one), and a step of zero divides nothing.
$uPage('unchecked', "<Form name=\"f\">\n  <Field type=\"number\" name=\"a\" label=\"A\" step=\"0\" />\n  <Field type=\"number\" name=\"b\" label=\"B\" min=\"abc\" max=\"10\" />\n  <Field type=\"date\" name=\"c\" label=\"C\" max=\"2026-1-5\" />\n  <Submit>s</Submit>\n</Form>\n", 'unchecked.html');
$wSend = static fn (string $body): string => basename($uForms->receive('unchecked', 'f', $body, ['content-type' => 'application/x-www-form-urlencoded', 'origin' => 'https://example.com']), '.html');
$unchecked = [];
foreach (['a=1', 'a=1.5', 'b=5', 'b=1e3', 'b=50', 'c=2026-01-10', 'c=2026-12-01', 'c=2026-1-10'] as $body) {
    try {
        $unchecked[$body] = $wSend($body);
    } catch (Throwable $e) {
        $unchecked[$body] = get_class($e);
    }
}
check($unchecked === ['a=1' => 'sent', 'a=1.5' => 'error-invalid', 'b=5' => 'sent', 'b=1e3' => 'error-invalid', 'b=50' => 'sent', 'c=2026-01-10' => 'sent', 'c=2026-12-01' => 'sent', 'c=2026-1-10' => 'error-invalid'],
    'a range not written right, published past publishProblem: not used; digits and days as without one: ' . json_encode($unchecked));
$onStep = new ReflectionMethod(Forms::class, 'onStep');
$zero = [];
foreach ([['step' => '0'], ['step' => '-1'], ['step' => '0.0000001']] as $props) {
    try {
        $zero[] = $onStep->invoke(null, '1', $props);
    } catch (Throwable $e) {
        $zero[] = get_class($e);
    }
}
check($zero === [false, false, false], 'a step not above zero (or finer than is written) is no step: nothing taken, nothing divided by zero: ' . json_encode($zero));
$uDb = $uForms = $uApi = null;


removeTree($tmp);
if (is_file($audit)) {
    unlink($audit);
}

foreach ($failures as $f) {
    echo "FAIL {$f}\n";
}
echo 'php ' . PHP_VERSION . " (forms): {$passed} passed, " . count($failures) . " failed\n";
exit($failures === [] ? 0 : 1);
